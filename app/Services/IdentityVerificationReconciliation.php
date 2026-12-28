<?php

declare(strict_types=1);

namespace App\Services;

use Throwable;
use App\Models\User;
use Illuminate\Support\Str;
use App\Models\DiditWebhookEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Bus;
use App\Exceptions\DiditDecisionDeferred;
use Illuminate\Database\Eloquent\Builder;
use App\Models\IdentityVerificationCredit;
use App\Jobs\ReconcileIdentityVerification;
use App\Models\IdentityVerificationAttempt;
use Illuminate\Database\Query\Builder as Query;

class IdentityVerificationReconciliation
{
    public function __construct(private readonly DiditLive $didit)
    {
    }

    public static function enabled(): bool
    {
        return config('identity-verification.reconciliation.enabled') === true;
    }

    public function ready(): bool
    {
        $connection = config('queue.default');
        $driver = is_string($connection) ? config('queue.connections.'.$connection.'.driver') : null;

        return self::enabled() && $this->didit->configured() && DiditDecisionBudget::available()
            && in_array($driver, ['database', 'redis', 'sqs', 'beanstalkd'], true);
    }

    public static function interval(?string $status): int
    {
        $kind = match ($status) {
            null, 'Not Started', 'In Progress', 'Awaiting User', 'Resubmitted', 'In Review' => 'pending',
            'Approved' => 'approved',
            default => 'decided',
        };
        $default = ['pending' => 300, 'approved' => 3600, 'decided' => 86400][$kind];

        return max(60, min(604800, (int) config('identity-verification.reconciliation.'.$kind.'_interval', $default)));
    }

    /** @return Builder<IdentityVerificationAttempt> */
    public function due(bool $excludeLeased = true): Builder
    {
        $query = IdentityVerificationAttempt::query()->where('provider', 'didit')->where('environment', 'live')
            ->whereNotNull('workflow_id')->where('reconciliation_failures', '<', self::maxFailures())
            ->whereHas('user', static fn (Builder $user) => $user->whereNull('deletion_requested_at')->whereNull('deletion_scheduled_for'))
            ->where(function (Builder $work): void {
                $work->where(function (Builder $poll): void {
                    $poll->whereNotNull('provider_session_id')
                        ->where(static fn (Builder $status) => $status->whereNull('provider_status')->orWhere('provider_status', '!=', 'Expired'))
                        ->where(function (Builder $selected): void {
                            // Poll the newest started check, newest historically approved
                            // check, and any explicitly selected binding. Never select a
                            // binding or infer that a pending renewal revokes an approval.
                            $selected->whereNotExists(function (Query $newer): void {
                                $this->newerAttempt($newer)->whereColumn('newer.id', '>', 'identity_verification_attempts.id');
                            })->orWhere(function (Builder $approved): void {
                                $approved->whereNotNull('approved_at')->whereNotExists(function (Query $newer): void {
                                    $this->newerAttempt($newer)->whereNotNull('newer.approved_at')->where(function (Query $order): void {
                                        $order->whereColumn('newer.approved_at', '>', 'identity_verification_attempts.approved_at')
                                            ->orWhere(function (Query $tie): void {
                                                $tie->whereColumn('newer.approved_at', 'identity_verification_attempts.approved_at')
                                                    ->whereColumn('newer.id', '>', 'identity_verification_attempts.id');
                                            });
                                    });
                                });
                            })->orWhereExists(static function (Query $binding): void {
                                $binding->selectRaw('1')->from('identity_verification_bindings')
                                    ->whereColumn('attempt_id', 'identity_verification_attempts.id');
                            });
                        })->where(function (Builder $due): void {
                            $due->where('reconciliation_due_at', '<=', now())
                                ->orWhere(function (Builder $initial): void {
                                    $initial->whereNull('reconciliation_due_at')->where(function (Builder $stale): void {
                                        $stale->whereNull('last_synced_at');
                                        $stale->orWhere(static fn (Builder $unknown) => $unknown->whereNull('provider_status')
                                            ->where('last_synced_at', '<=', now()->subSeconds(self::interval(null))));
                                        foreach ([
                                            ['Approved'],
                                            ['Not Started', 'In Progress', 'Awaiting User', 'Resubmitted', 'In Review'],
                                        ] as $statuses) {
                                            $stale->orWhere(static fn (Builder $group) => $group->whereIn('provider_status', $statuses)
                                                ->where('last_synced_at', '<=', now()->subSeconds(self::interval($statuses[0]))));
                                        }
                                        $stale->orWhere(static fn (Builder $other) => $other->where('last_synced_at', '<=', now()->subSeconds(self::interval('Declined'))));
                                    });
                                });
                        });
                })->orWhereExists(function (Query $inbox): void {
                    $inbox->selectRaw('1')->from('didit_webhook_events')->whereColumn('attempt_id', 'identity_verification_attempts.id');
                    $this->stalledInbox($inbox);
                    // Failure backoff also governs inbox recovery, not only polling.
                    $inbox->where(function (Query $backoff): void {
                        $backoff->whereNull('identity_verification_attempts.reconciliation_last_error_code')
                            ->orWhereNull('identity_verification_attempts.reconciliation_due_at')
                            ->orWhere('identity_verification_attempts.reconciliation_due_at', '<=', now());
                    });
                });
            });
        if ($excludeLeased) {
            $query->where(static fn (Builder $lease) => $lease->whereNull('reconciliation_lease_expires_at')
                ->orWhere('reconciliation_lease_expires_at', '<=', now()));
        }

        return $query;
    }

    /** @return array{queued: int, failed: int} */
    public function dispatchDue(): array
    {
        $result = ['queued' => 0, 'failed' => 0];
        if (! $this->ready()) {
            return $result;
        }
        $limit = max(1, min(200, (int) config('identity-verification.reconciliation.batch_size', 50)));
        $ids = $this->due()->oldest('reconciliation_due_at')->orderBy('id')->limit($limit)->pluck('id');
        foreach ($ids as $id) {
            $token = (string) Str::uuid();
            // Keep the CAS update free of self-referencing subqueries (MySQL
            // target-table restriction). The worker rechecks eligibility under locks.
            $leased = IdentityVerificationAttempt::query()->whereKey($id)
                ->where(static fn (Builder $lease) => $lease->whereNull('reconciliation_lease_expires_at')
                    ->orWhere('reconciliation_lease_expires_at', '<=', now()))->update([
                'reconciliation_lease_token' => $token,
                'reconciliation_lease_expires_at' => now()->addSeconds(max(120, min(3600, (int) config('identity-verification.reconciliation.lease_seconds', 300)))),
            ]);
            if ($leased !== 1) {
                continue;
            }
            try {
                Bus::dispatch((new ReconcileIdentityVerification($id, $token))->onConnection(config('queue.default')));
                $result['queued']++;
            } catch (Throwable) {
                $this->fail($id, $token, 'queue_unavailable');
                $result['failed']++;
            }
        }

        return $result;
    }

    public function run(int $attemptId, string $token, IdentityVerificationDecisionSync $decisions): void
    {
        if (! $this->ready()) {
            return;
        }
        $candidate = IdentityVerificationAttempt::query()->find($attemptId);
        if ($candidate === null) {
            return;
        }
        $eventId = null;
        try {
            DB::transaction(function () use ($candidate, $token, $decisions, &$eventId): void {
                $user = User::query()->lockForUpdate()->find($candidate->user_id);
                $credit = IdentityVerificationCredit::query()->lockForUpdate()->find($candidate->credit_id);
                $attempt = IdentityVerificationAttempt::query()->lockForUpdate()->find($candidate->id);
                if ($attempt === null || $attempt->reconciliation_lease_token !== $token
                    || $attempt->reconciliation_lease_expires_at === null || ! $attempt->reconciliation_lease_expires_at->isFuture()) {
                    return;
                }
                if ($user === null || $user->trashed() || $user->deletion_requested_at !== null || $user->deletion_scheduled_for !== null
                    || $credit === null || $credit->owner_id !== $user->id || ! $this->due(false)->whereKey($attempt->id)->exists()) {
                    $this->release($attempt, $token);

                    return;
                }
                $events = DiditWebhookEvent::query()->where('attempt_id', $attempt->id);
                $this->stalledInbox($events);
                $event = $events->latest('provider_updated_at')->orderByDesc('id')->first();
                $eventId = $event?->id;
                $decisions->sync($attempt->id, $event === null ? 'reconciliation' : 'webhook', $eventId);
                // A successful observation already clears the lease atomically.
                // Ignored/stale events still release it without another GET.
                $this->release($attempt, $token);
            });
        } catch (DiditDecisionDeferred $deferred) {
            $this->fail($attemptId, $token, 'provider_backoff', $deferred->retryAfter);
        } catch (Throwable) {
            // Only controlled codes reach operational state; no raw reports/errors.
            if ($eventId !== null) {
                DiditWebhookEvent::query()->whereKey($eventId)->whereNull('processed_at')->update(['last_error_code' => 'decision_observation_failed']);
            }
            $this->fail($attemptId, $token, 'decision_failed');
        }
    }

    public function fail(int $attemptId, string $token, string $code, ?int $deferSeconds = null): void
    {
        DB::transaction(function () use ($attemptId, $token, $code, $deferSeconds): void {
            $attempt = IdentityVerificationAttempt::query()->lockForUpdate()->find($attemptId);
            if ($attempt === null || $attempt->reconciliation_lease_token !== $token) {
                return;
            }
            $failures = $attempt->reconciliation_failures + ($deferSeconds === null ? 1 : 0);
            $seconds = $deferSeconds ?? min(3600, 60 * (2 ** min(6, $failures - 1)));
            $attempt->forceFill([
                'reconciliation_lease_token' => null, 'reconciliation_lease_expires_at' => null,
                'reconciliation_failures' => min(self::maxFailures(), $failures),
                'reconciliation_last_error_code' => $failures >= self::maxFailures() ? 'retries_exhausted' : $code,
                'reconciliation_due_at' => $failures >= self::maxFailures() ? null : now()->addSeconds($seconds + random_int(0, 15)),
            ])->save();
        });
    }

    private function release(IdentityVerificationAttempt $attempt, string $token): void
    {
        IdentityVerificationAttempt::query()->whereKey($attempt->id)->where('reconciliation_lease_token', $token)->update([
            'reconciliation_lease_token' => null, 'reconciliation_lease_expires_at' => null,
            'reconciliation_due_at' => now()->addSeconds(self::interval($attempt->provider_status)),
        ]);
    }

    private static function maxFailures(): int
    {
        return max(1, min(10, (int) config('identity-verification.reconciliation.max_failures', 5)));
    }

    private function newerAttempt(Query $query): Query
    {
        return $query->selectRaw('1')->from('identity_verification_attempts as newer')
            ->whereColumn('newer.user_id', 'identity_verification_attempts.user_id')
            ->where('newer.provider', 'didit')->where('newer.environment', 'live')->whereNotNull('newer.workflow_id')
            ->where(static fn (Query $started) => $started->whereNotNull('newer.provider_session_id')->orWhereNotNull('newer.session_creation_started_at'));
    }

    private function stalledInbox(Builder|Query $query): void
    {
        $age = max(1200, min(86400, (int) config('identity-verification.reconciliation.inbox_stale_seconds', 1800)));
        $query->whereNull('processed_at')->where(static function (Builder|Query $stale) use ($age): void {
            $stale->where('received_at', '<=', now()->subSeconds($age))
                ->orWhere(static fn (Builder|Query $failed) => $failed->where('last_error_code', 'queue_unavailable')->where('received_at', '<=', now()->subMinute()));
        });
    }
}
