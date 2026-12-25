<?php

declare(strict_types=1);

namespace App\Services;

use Throwable;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Date;
use Illuminate\Database\Eloquent\Builder;
use App\Models\IdentityVerificationCredit;
use App\Models\IdentityVerificationAttempt;
use App\Models\IdentityVerificationBinding;
use App\Enums\IdentityVerificationMatchStatus;
use App\Enums\IdentityVerificationBindingStatus;
use App\Enums\IdentityVerificationEvidenceStatus;
use Illuminate\Database\Query\Builder as QueryBuilder;
use App\Enums\IdentityVerificationProviderDecision as Decision;

/**
 * Read-only effective identity eligibility. Never match, select, repair or activate
 * records on a read; participation/community permissions remain independent.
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
                ->get(['id', 'name', 'surname', 'birth_date', 'deletion_requested_at', 'deletion_scheduled_for'])->keyBy('id');
            $bindings = IdentityVerificationBinding::query()->whereIn('user_id', $accounts->modelKeys())
                ->select(['id', 'user_id', 'attempt_id', 'status', 'match_status', 'matching_policy_version',
                    'profile_fingerprint', 'matched_at', 'last_evaluated_at', 'valid_until',
                    'lifecycle_status', 'lifecycle_policy_version', 'lifecycle_reason_code', 'lifecycle_evaluated_at', 'matched_decision_revision'])
                ->selectSub(DB::table('identity_verification_binding_changes')->selectRaw('1')
                    ->whereColumn('binding_id', 'identity_verification_bindings.id')
                    ->whereColumn('to_attempt_id', 'identity_verification_bindings.attempt_id')
                    ->where('reason_code', 'credit_revoked')->limit(1), 'credit_revocation_observed')
                ->get()->keyBy('user_id');
            $latestObservation = DB::table('identity_verification_status_changes')
                ->whereColumn('attempt_id', 'identity_verification_attempts.id')->whereIn('source', self::AUTHENTICATED_SOURCES)
                ->latest('observed_at')->orderByDesc('id')->limit(1);
            $attempts = IdentityVerificationAttempt::query()->whereIn('user_id', $accounts->modelKeys())
                ->where('provider', 'didit')->where('environment', 'live')
                ->where(function (Builder $query) use ($bindings): void {
                    $query->whereIn('id', $bindings->pluck('attempt_id')->all())
                        ->orWhere('id', $this->latestCandidate(true))
                        ->orWhere('id', $this->latestCandidate(false));
                })->latest()->orderByDesc('id')
                ->select(['id', 'uuid', 'user_id', 'credit_id', 'provider_session_id', 'workflow_id',
                    'provider_status', 'last_synced_at', 'approved_at', 'created_at', 'identity_evidence_status', 'identity_document_node_id',
                    'decision_revision', 'identity_evidence_revision'])
                ->selectRaw('verified_identity IS NOT NULL as identity_claims_recorded')
                ->selectSub((clone $latestObservation)->select('provider_status'), 'authenticated_provider_status')
                ->selectSub((clone $latestObservation)->select('provider_decision'), 'authenticated_provider_decision')
                ->selectSub((clone $latestObservation)->select('observed_at'), 'authenticated_observed_at')
                ->withExists(['statusChanges as identity_basis_observed' => static fn (Builder $query): Builder =>
                    $query->whereIn('provider_decision', [Decision::Approved->value, Decision::Expired->value])->whereIn('source', self::AUTHENTICATED_SOURCES)])
                ->get();
            $credits = IdentityVerificationCredit::query()->whereKey($attempts->pluck('credit_id')->all())
                ->get(['id', 'owner_id', 'status', 'attempt_uuid', 'provider_session_id'])->keyBy('id');
            $legacy = IdentityVerificationCredit::query()->whereIn('owner_id', $accounts->modelKeys())
                ->where('status', 'approved')->whereNotNull('provider_session_id')->whereDoesntHave('attempt')
                ->distinct()->pluck('owner_id')->map(static fn ($id): int => (int) $id)->all();
            $byAccount = $attempts->groupBy('user_id');
            foreach ($chunk as $id) {
                try {
                    $results[$id] = $this->evaluateSnapshot(
                        $accounts->get($id),
                        $bindings->get($id),
                        $byAccount->get($id, collect()),
                        $credits,
                        in_array($id, $legacy, true)
                    );
                } catch (Throwable) {
                    // A corrupt private cast must not grant a badge or break
                    // every author in a batch. Database query failures still
                    // propagate above, rather than falling back to approval.
                    $results[$id] = $this->result(Decision::Unknown, 'eligibility_data_invalid');
                }
            }
        }

        return $results;
    }

    private function latestCandidate(bool $established): QueryBuilder
    {
        return DB::table('identity_verification_attempts as candidate')->select('candidate.id')
            ->whereColumn('candidate.user_id', 'identity_verification_attempts.user_id')
            ->where('candidate.provider', 'didit')->where('candidate.environment', 'live')
            ->when($established, static fn (QueryBuilder $query): QueryBuilder => $query->whereExists(static function (QueryBuilder $history): void {
                $history->selectRaw('1')->from('identity_verification_status_changes')
                    ->whereColumn('attempt_id', 'candidate.id')
                    ->whereIn('provider_decision', [Decision::Approved->value, Decision::Expired->value])->whereIn('source', self::AUTHENTICATED_SOURCES);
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
                (bool) $attempt->getAttribute('identity_basis_observed'));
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
        if ($credit->status === 'revoked' || (bool) $binding?->getAttribute('credit_revocation_observed')) {
            return $this->result($decision, 'credit_revoked', $attempt);
        }
        if (! in_array($credit->status, ['creating', 'pending', 'in_review', 'approved', 'declined', 'expired'], true)) {
            return $this->result($decision, 'credit_unavailable', $attempt);
        }
        // A local negative binding cannot be overridden by provider approval.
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

        if ($decision !== Decision::Approved) {
            return $this->result($decision, 'provider_'.$decision->value, $attempt);
        }
        if ($binding === null) {
            return $this->result($decision, 'binding_missing', $attempt);
        }
        if ($bindingStatus !== IdentityVerificationBindingStatus::Active) {
            return $this->result($decision, 'binding_not_active', $attempt);
        }
        // Matching may be paused while provider observations continue. Never
        // keep projecting an older managed binding over a newer known basis.
        $newestEstablished = $attempts->first(static fn (IdentityVerificationAttempt $candidate): bool =>
            (bool) $candidate->getAttribute('identity_basis_observed'));
        if ($newestEstablished !== null && $newestEstablished->id !== $attempt->id
            && ($newestEstablished->created_at > $attempt->created_at
                || ($newestEstablished->created_at == $attempt->created_at && $newestEstablished->id > $attempt->id))) {
            return $this->result($decision, 'binding_selection_stale', $attempt);
        }
        return $this->bindingResult($account, $binding, $attempt);
    }

    /** @return array{eligible: bool, decision: Decision, reason_code: string, attempt_id: ?int} */
    private function bindingResult(User $account, IdentityVerificationBinding $binding, IdentityVerificationAttempt $attempt): array
    {
        $reason = 'binding_evaluation_invalid';
        try {
            if ($binding->valid_until !== null && $binding->valid_until->lte(now())) {
                $reason = 'binding_deadline_expired';
            } elseif ($binding->lifecycle_policy_version !== IdentityVerificationBindingLifecycle::VERSION
                || $binding->getRawOriginal('lifecycle_status') !== IdentityVerificationBindingStatus::Active->value
                || $binding->lifecycle_reason_code !== 'approved_profile_matched') {
                $reason = 'binding_lifecycle_unconfirmed';
            } elseif ($binding->getRawOriginal('match_status') !== IdentityVerificationMatchStatus::Matched->value
                || $binding->matching_policy_version !== IdentityVerificationMatchPolicy::VERSION
                || blank($account->getRawOriginal('name')) || blank($account->getRawOriginal('surname'))
                || blank($account->getRawOriginal('birth_date'))) {
                $reason = 'profile_not_matched';
            } elseif (! is_string($binding->profile_fingerprint)
                || ! hash_equals(resolve(IdentityVerificationMatching::class)->fingerprint($account), $binding->profile_fingerprint)) {
                $reason = 'profile_fingerprint_stale';
            } elseif ($attempt->getRawOriginal('identity_evidence_status') !== IdentityVerificationEvidenceStatus::Available->value
                || blank($attempt->identity_document_node_id) || ! (bool) $attempt->getAttribute('identity_claims_recorded')) {
                $reason = 'identity_evidence_unavailable';
            } elseif ($attempt->decision_revision < 1 || $binding->matched_decision_revision !== $attempt->decision_revision
                || $attempt->identity_evidence_revision !== $attempt->decision_revision) {
                $reason = 'binding_observation_stale';
            } elseif ($attempt->getAttribute('authenticated_provider_status') !== $attempt->provider_status
                || $attempt->getAttribute('authenticated_provider_decision') !== Decision::Approved->value
                || ! is_string($attempt->getAttribute('authenticated_observed_at'))
                || preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{1,6})?$/D', $attempt->getAttribute('authenticated_observed_at')) !== 1
                || Date::parse($attempt->getAttribute('authenticated_observed_at'))->gt($attempt->last_synced_at)) {
                $reason = 'provider_observation_unconfirmed';
            } elseif ($binding->matched_at === null || $binding->last_evaluated_at === null || $binding->lifecycle_evaluated_at === null
                || $binding->matched_at->gt($binding->last_evaluated_at) || $binding->last_evaluated_at->gt($binding->lifecycle_evaluated_at)
                || $binding->last_evaluated_at->lt($attempt->last_synced_at) || $binding->lifecycle_evaluated_at->gt(now())
                || $attempt->last_synced_at->gt(now())) {
                $reason = 'binding_evaluation_stale';
            } else {
                return $this->result(Decision::Approved, 'approved_binding_current', $attempt, true);
            }
        } catch (Throwable) {
            // Malformed private casts/key configuration fail closed, never a
            // provider-only fallback or an exception disclosing evidence.
        }

        return $this->result(Decision::Approved, $reason, $attempt);
    }

    /** @return array{eligible: bool, decision: Decision, reason_code: string, attempt_id: ?int} */
    private function result(Decision $decision, string $reason, ?IdentityVerificationAttempt $attempt = null, bool $eligible = false): array
    {
        return ['eligible' => $eligible, 'decision' => $decision, 'reason_code' => $reason, 'attempt_id' => $attempt?->id];
    }
}
