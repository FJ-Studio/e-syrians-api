<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Builder;
use App\Models\IdentityVerificationCredit;
use App\Models\IdentityVerificationAttempt;
use App\Models\IdentityVerificationBinding;
use App\Enums\IdentityVerificationBindingStatus;
use Illuminate\Database\Query\Builder as QueryBuilder;
use App\Enums\IdentityVerificationProviderDecision as Decision;

/**
 * Read-only provider/entitlement eligibility, not profile matching or authorization.
 * Staged API readers may project its result, but it never activates a binding.
 */
final class IdentityVerificationEligibility
{
    private const AUTHENTICATED_SOURCES = ['manual_refresh', 'webhook', 'reconciliation'];

    /** @return array{eligible: bool, decision: Decision, reason_code: string, attempt_id: ?int} */
    public function evaluate(User $user): array
    {
        return $this->evaluateMany([$user])[(int) $user->getKey()]
            ?? $this->result(Decision::Unknown, 'account_unavailable');
    }

    /**
     * One policy for single-account and list reads. Each chunk performs at most
     * five queries and loads at most three candidate attempts per account, not
     * every historical attempt. No request/global cache can retain old decisions.
     *
     * @param iterable<User> $users
     * @return array<int, array{eligible: bool, decision: Decision, reason_code: string, attempt_id: ?int}>
     */
    public function evaluateMany(iterable $users): array
    {
        $ids = collect($users)->map(static fn (User $user): int => (int) $user->getKey())
            ->filter(static fn (int $id): bool => $id > 0)->unique()->values();
        $results = [];
        foreach ($ids->chunk(100) as $chunk) {
            $accounts = User::query()->whereKey($chunk->all())
                ->get(['id', 'deletion_requested_at', 'deletion_scheduled_for'])->keyBy('id');
            $bindings = IdentityVerificationBinding::query()->whereIn('user_id', $accounts->modelKeys())
                ->get(['id', 'user_id', 'attempt_id', 'status'])->keyBy('user_id');
            $attempts = IdentityVerificationAttempt::query()->whereIn('user_id', $accounts->modelKeys())
                ->where('provider', 'didit')->where('environment', 'live')
                ->where(function (Builder $query) use ($bindings): void {
                    $query->whereIn('id', $bindings->pluck('attempt_id')->all())
                        ->orWhere('id', $this->latestCandidate(true))
                        ->orWhere('id', $this->latestCandidate(false));
                })->latest()->orderByDesc('id')
                ->select(['id', 'uuid', 'user_id', 'credit_id', 'provider_session_id', 'workflow_id',
                    'provider_status', 'last_synced_at', 'approved_at', 'created_at'])
                ->withExists(['statusChanges as identity_expiry_observed' => static fn (Builder $query): Builder =>
                    $query->where('provider_decision', Decision::Expired->value)->whereIn('source', self::AUTHENTICATED_SOURCES)])
                ->get();
            $credits = IdentityVerificationCredit::query()->whereKey($attempts->pluck('credit_id')->all())
                ->get(['id', 'owner_id', 'status', 'attempt_uuid', 'provider_session_id'])->keyBy('id');
            $legacy = IdentityVerificationCredit::query()->whereIn('owner_id', $accounts->modelKeys())
                ->where('status', 'approved')->whereNotNull('provider_session_id')->whereDoesntHave('attempt')
                ->distinct()->pluck('owner_id')->map(static fn ($id): int => (int) $id)->all();
            $byAccount = $attempts->groupBy('user_id');
            foreach ($chunk as $id) {
                $results[$id] = $this->evaluateSnapshot(
                    $accounts->get($id),
                    $bindings->get($id),
                    $byAccount->get($id, collect()),
                    $credits,
                    in_array($id, $legacy, true)
                );
            }
        }

        return $results;
    }

    private function latestCandidate(bool $established): QueryBuilder
    {
        return DB::table('identity_verification_attempts as candidate')->select('candidate.id')
            ->whereColumn('candidate.user_id', 'identity_verification_attempts.user_id')
            ->where('candidate.provider', 'didit')->where('candidate.environment', 'live')
            ->when($established, static fn (QueryBuilder $query): QueryBuilder => $query->where(static function (QueryBuilder $basis): void {
                $basis->whereNotNull('candidate.approved_at')->orWhereExists(static function (QueryBuilder $history): void {
                    $history->selectRaw('1')->from('identity_verification_status_changes')
                        ->whereColumn('attempt_id', 'candidate.id')
                        ->where('provider_decision', Decision::Expired->value)->whereIn('source', self::AUTHENTICATED_SOURCES);
                });
            }))
            ->latest('candidate.created_at')->orderByDesc('candidate.id')->limit(1);
    }

    /**
     * @param Collection<int, IdentityVerificationAttempt> $attempts
     * @param Collection<int, IdentityVerificationCredit> $credits
     * @return array{eligible: bool, decision: Decision, reason_code: string, attempt_id: ?int}
     */
    private function evaluateSnapshot(?User $account, ?IdentityVerificationBinding $binding, Collection $attempts, Collection $credits, bool $legacy): array
    {
        // Do not trust a caller's cached relations or stale account/deletion state.
        if ($account === null || $account->deletion_requested_at !== null || $account->deletion_scheduled_for !== null) {
            return $this->result(Decision::Unknown, 'account_unavailable');
        }

        if ($binding !== null) {
            // Existing explicit selection is authoritative, including withdrawal.
            // Never fall back to another approval when this selection is invalid.
            $attempt = $attempts->firstWhere('id', $binding->attempt_id);
            if ($attempt === null) {
                return $this->result(Decision::Unknown, 'binding_attempt_unavailable');
            }
        } else {
            // Select the newest established verification, NOT the newest currently
            // Approved status. An authenticated identity expiry also establishes
            // this basis when the preceding approval was never observed locally.
            // Retain that evidence through later pending/unknown provider states.
            // Local creation order is stable across late callbacks and reapproval;
            // provider_updated_at, last_synced_at and first observation time are not.
            $attempt = $attempts->first(static fn (IdentityVerificationAttempt $attempt): bool =>
                $attempt->approved_at !== null || (bool) $attempt->getAttribute('identity_expiry_observed'));
            if ($attempt === null) {
                if ($legacy) {
                    // No silent legacy import, grant, or bulk removal. The eventual
                    // API projection must keep this compatibility case explicit.
                    return $this->result(Decision::Unknown, 'legacy_approval_unresolved');
                }
                $attempt = $attempts->first();
            }
        }
        if ($attempt === null) {
            return $this->result(Decision::Unknown, 'no_attempt');
        }

        $credit = $credits->get($attempt->credit_id);
        if ($credit === null || $credit->owner_id !== $account->id
            || $credit->attempt_uuid !== $attempt->uuid || $attempt->provider_session_id === null
            || $credit->provider_session_id !== $attempt->provider_session_id || $attempt->workflow_id === null) {
            return $this->result(Decision::Unknown, 'uncorrelated_attempt', $attempt);
        }
        if ($attempt->last_synced_at === null) {
            return $this->result(Decision::Unknown, 'unobserved_attempt', $attempt);
        }

        $decision = $attempt->providerDecision();
        if ($credit->status === 'revoked') {
            return $this->result($decision, 'credit_revoked', $attempt);
        }
        if (! in_array($credit->status, ['creating', 'pending', 'in_review', 'approved', 'declined', 'expired'], true)) {
            return $this->result($decision, 'credit_unavailable', $attempt);
        }
        // A local negative binding cannot be overridden by provider approval.
        // Pending/active alone cannot grant eligibility or imply a profile match.
        $bindingStatus = $binding === null ? null : IdentityVerificationBindingStatus::tryFrom((string) $binding->getRawOriginal('status'));
        if ($binding !== null && $bindingStatus === null) {
            return $this->result($decision, 'binding_status_unknown', $attempt);
        }
        if (in_array($bindingStatus, [
            IdentityVerificationBindingStatus::Suspended, IdentityVerificationBindingStatus::Revoked,
            IdentityVerificationBindingStatus::Expired,
        ], true)) {
            return $this->result($decision, 'binding_'.$bindingStatus->value, $attempt);
        }
        if ($decision === Decision::Approved && $attempt->approved_at === null) {
            return $this->result($decision, 'approval_unrecorded', $attempt);
        }

        // Dates are metadata, not an invented TTL or an account valid_until.
        // Only an authenticated Kyc Expired decision establishes provider expiry.
        return $this->result($decision, 'provider_'.$decision->value, $attempt, $decision === Decision::Approved);
    }

    /** @return array{eligible: bool, decision: Decision, reason_code: string, attempt_id: ?int} */
    private function result(Decision $decision, string $reason, ?IdentityVerificationAttempt $attempt = null, bool $eligible = false): array
    {
        return ['eligible' => $eligible, 'decision' => $decision, 'reason_code' => $reason, 'attempt_id' => $attempt?->id];
    }
}
