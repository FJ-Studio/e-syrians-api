<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Str;
use App\Models\DiditWebhookEvent;
use Illuminate\Support\Facades\DB;
use App\Models\IdentityVerificationCredit;
use App\Models\IdentityVerificationAttempt;
use App\Exceptions\DiditSessionCreateRejected;

class IdentityVerificationService extends IdentitySandboxService
{
    private readonly DiditLive $liveDidit;

    public function __construct(DiditLive $didit, private readonly IdentityVerificationDecisionSync $decisions)
    {
        $this->liveDidit = $didit;
        parent::__construct($didit);
    }

    public function allowed(User $user): bool
    {
        return config('identity-verification.enabled') === true && ! $user->trashed() && ! $user->hasPendingDeletion();
    }

    public function mode(): string
    {
        return 'live';
    }

    public function refresh(User $user, string $credit): void
    {
        DB::transaction(function () use ($user, $credit): void {
            $this->lockUser($user);
            $entry = IdentityVerificationCredit::query()->where('owner_id', $user->id)->where('uuid', $credit)->lockForUpdate()->firstOrFail();
            $attempt = IdentityVerificationAttempt::query()->where('credit_id', $entry->id)->first();
            if ($attempt === null && $entry->status === 'approved'
                && (IdentityVerificationMatching::enabled() || IdentityVerificationStatus::enabled())) {
                // Explicit, owner-initiated recovery only. The shared sync below
                // authenticates the original session/vendor reference/workflow
                // before this transaction can commit any attempt or binding.
                abort_unless(
                    Str::isUuid($entry->attempt_uuid ?? '')
                    && Str::isUuid($entry->provider_session_id ?? '')
                    && filled(config('identity-verification.didit.workflow')),
                    409,
                    'identity_verification_legacy_recovery_unavailable'
                );
                $attempt = IdentityVerificationAttempt::query()->create([
                    'uuid' => $entry->attempt_uuid, 'user_id' => $user->id, 'credit_id' => $entry->id,
                    'provider_session_id' => $entry->provider_session_id,
                    'workflow_id' => config('identity-verification.didit.workflow'),
                    'application_id' => config('identity-verification.didit.application_id') ?: null,
                    'consented_at' => $entry->consented_at,
                    // Import time must not make an older check supersede a renewal.
                    'created_at' => $entry->consented_at ?? $entry->created_at,
                ]);
            }
            if ($attempt === null) {
                // Preserve the legacy wallet flow, without inventing/backfilling
                // an attempt or treating an email as provider correlation.
                parent::refresh($user, $credit);

                return;
            }

            // The outer transaction holds user -> credit before the shared sync
            // locks them again. History + the existing wallet projection commit
            // or roll back together, including a failure saving the credit.
            $status = $this->decisions->sync($attempt->id, 'manual_refresh');
            if ($status !== null && in_array($entry->status, ['pending', 'in_review'], true)) {
                $this->applyDecision($entry, $this->liveDidit->creditStatus($status));
            }
            // Approved/declined/expired/revoked credits can be observed again,
            // but their old badge/entitlement behaviour is unchanged here.
        });
    }

    public function start(User $user, string $credit, string $locale): string
    {
        abort_unless($this->didit->configured(), 503, 'identity_sandbox_not_configured');
        $create = DB::transaction(function () use ($user, $credit): bool {
            $this->lockUser($user);
            $entry = IdentityVerificationCredit::query()->where('owner_id', $user->id)->where('uuid', $credit)->lockForUpdate()->firstOrFail();
            if ($entry->status === 'available') {
                abort_if(IdentityVerificationCredit::query()->where('owner_id', $user->id)
                    ->whereIn('status', ['creating', 'pending', 'in_review'])->exists(), 409, 'identity_sandbox_attempt_already_active');
                $entry->forceFill(['status' => 'creating', 'attempt_uuid' => (string) Str::uuid(), 'consented_at' => now()])->save();
            }
            abort_unless(in_array($entry->status, ['creating', 'pending'], true) && $entry->attempt_uuid !== null, 409, 'identity_sandbox_credit_unavailable');
            $attempt = IdentityVerificationAttempt::query()->firstOrCreate(['credit_id' => $entry->id], [
                'uuid' => $entry->attempt_uuid, 'user_id' => $user->id,
                'workflow_id' => config('identity-verification.didit.workflow'),
                'application_id' => config('identity-verification.didit.application_id') ?: null,
                'provider_session_id' => $entry->provider_session_id,
                'consented_at' => $entry->consented_at,
            ]);
            abort_unless($attempt->uuid === $entry->attempt_uuid && $attempt->user_id === $user->id
                && $attempt->workflow_id === config('identity-verification.didit.workflow'), 409, 'identity_sandbox_credit_unavailable');
            if ($entry->provider_session_id !== null) {
                return false;
            }

            // An uncertain POST must not create a second remote session. A
            // correlated webhook can recover its reference; otherwise ops must
            // resolve the reservation before another create can be attempted.
            abort_if($attempt->session_creation_started_at !== null, 503, 'identity_verification_session_confirmation_pending');
            $attempt->forceFill(['session_creation_started_at' => now()])->save();

            return true;
        });

        if ($create) {
            try {
                DB::transaction(function () use ($user, $credit, $locale): void {
                    $this->lockUser($user);
                    $entry = IdentityVerificationCredit::query()->where('owner_id', $user->id)->where('uuid', $credit)->lockForUpdate()->firstOrFail();
                    $attempt = IdentityVerificationAttempt::query()->where('credit_id', $entry->id)->lockForUpdate()->sole();
                    abort_unless($entry->status === 'creating' && $entry->attempt_uuid === $attempt->uuid, 409, 'identity_sandbox_credit_unavailable');
                    if ($entry->provider_session_id !== null) {
                        return;
                    }
                    $session = $this->liveDidit->createSession($attempt->uuid, $locale);
                    $attempt->forceFill(['provider_session_id' => $session['id']])->save();
                    $entry->forceFill(['provider_session_id' => $session['id'], 'provider_url' => $session['url']])->save();
                });
            } catch (DiditSessionCreateRejected $rejection) {
                // The intent was committed before the POST. Clear it in a new
                // transaction, not in the transaction the rejection rolled back.
                $this->releaseRejectedCreate($user, $credit);
                // Return the envelope directly so the generic HttpException
                // renderer does not discard the provider's backoff header.
                abort(ApiService::error($rejection->httpStatus === 429 ? 503 : 502, 'identity_sandbox_provider_start_failed')
                    ->withHeaders($rejection->retryAfter === null ? [] : ['Retry-After' => (string) $rejection->retryAfter]));
            }
        }

        return DB::transaction(function () use ($user, $credit): string {
            $this->lockUser($user);
            $entry = IdentityVerificationCredit::query()->where('owner_id', $user->id)->where('uuid', $credit)->lockForUpdate()->firstOrFail();
            if ($entry->status === 'pending' && $entry->provider_url !== null) {
                return $entry->provider_url;
            }
            abort_unless($entry->status === 'creating' && $entry->attempt_uuid !== null
                && $entry->provider_session_id !== null && $entry->provider_url !== null, 409, 'identity_sandbox_credit_unavailable');
            // Retain the references even if environment/decision validation fails.
            $this->didit->decision($entry->provider_session_id, $entry->attempt_uuid);
            $entry->forceFill(['status' => 'pending'])->save();

            return $entry->provider_url;
        });
    }

    private function releaseRejectedCreate(User $user, string $credit): void
    {
        DB::transaction(function () use ($user, $credit): void {
            // This only releases a definitively refused intent; it must not
            // reactivate the account or restore a concurrently revoked credit.
            if (User::withTrashed()->lockForUpdate()->find($user->id) === null) {
                return;
            }
            $entry = IdentityVerificationCredit::query()->where('owner_id', $user->id)->where('uuid', $credit)->lockForUpdate()->first();
            if ($entry === null || $entry->status !== 'creating' || $entry->provider_session_id !== null) {
                return;
            }
            $attempt = IdentityVerificationAttempt::query()->where('credit_id', $entry->id)->lockForUpdate()->first();
            if ($attempt !== null && $attempt->uuid === $entry->attempt_uuid && $attempt->provider_session_id === null
                && ! DiditWebhookEvent::query()->where('attempt_id', $attempt->id)->exists()) {
                $attempt->forceFill(['session_creation_started_at' => null])->save();
            }
        });
    }

    public function eraseSessions(User $user): void
    {
        // Erasure is part of permanent deletion, including legacy soft-deleted
        // accounts. Normal verification actions still use active-only lookups.
        User::withTrashed()->lockForUpdate()->findOrFail($user->id);
        $credits = IdentityVerificationCredit::query()->where('owner_id', $user->id)
            ->whereNotNull('provider_session_id')->lockForUpdate()->pluck('provider_session_id');
        $attempts = IdentityVerificationAttempt::query()->where('user_id', $user->id)->lockForUpdate()->get();
        $confirmed = $credits->merge($attempts->pluck('provider_session_id')->filter())->unique();
        $didit = $this->liveDidit;
        foreach ($confirmed as $session) {
            $didit->erase($session);
        }
        $candidates = DiditWebhookEvent::query()->whereIn('attempt_id', $attempts->modelKeys())
            ->whereNotIn('session_id', $confirmed)->lockForUpdate()->get()->unique('session_id');
        foreach ($candidates as $candidate) {
            $attempt = $attempts->find($candidate->attempt_id);
            if ($attempt !== null && $attempt->workflow_id !== null) {
                $didit->eraseCandidate($candidate->session_id, $attempt->uuid, $attempt->workflow_id);
            }
        }
    }

    protected function lockUser(User $user): void
    {
        $current = User::query()->lockForUpdate()->findOrFail($user->id);
        abort_unless($this->allowed($current), 404);
    }

    protected function canClaim(User $user): bool
    {
        return false;
    }

    protected function newCredit(): IdentityVerificationCredit
    {
        return new IdentityVerificationCredit();
    }

    protected function ledgerTable(): string
    {
        return 'identity_verification_credit_events';
    }

    protected function giftTable(): string
    {
        return 'identity_verification_gift_codes';
    }
}
