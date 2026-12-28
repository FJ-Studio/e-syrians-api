<?php

declare(strict_types=1);

namespace App\Services;

use LogicException;
use App\Models\User;
use InvalidArgumentException;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Builder;
use App\Models\IdentityVerificationCredit;
use App\Models\IdentityVerificationAttempt;
use App\Models\IdentityVerificationBinding;
use App\Enums\IdentityVerificationMatchStatus as MatchStatus;
use App\Enums\IdentityVerificationProviderDecision as Decision;
use App\Enums\IdentityVerificationBindingStatus as BindingStatus;

/** Internal selection/state only. Matching's disabled switch gates every writer. */
final class IdentityVerificationBindingLifecycle
{
    public const VERSION = 1;

    private const OBSERVATION_SOURCES = ['manual_refresh', 'webhook', 'reconciliation'];

    /** Called after an authenticated observation/history save, within the user mutex. */
    public function observed(User $user, IdentityVerificationAttempt $observed, string $source): void
    {
        if (! IdentityVerificationMatching::enabled()) {
            return;
        }
        if (! in_array($source, self::OBSERVATION_SOURCES, true) || DB::transactionLevel() === 0 || $observed->user_id !== $user->id) {
            throw new InvalidArgumentException('Binding selection requires an owned transactional observation.');
        }
        if ($this->unavailable($user)) {
            return;
        }
        $binding = IdentityVerificationBinding::query()->where('user_id', $user->id)->first();
        if ($binding !== null && $this->manualHold($binding)) {
            // Preserve explicit negative selections. An approved document may
            // refresh historical matching, but cannot clear or bypass the hold.
            if ($binding->attempt_id === $observed->id) {
                $this->evaluateLocked($user, (int) $binding->attempt_id, $source, false);
            }

            return;
        }
        $candidate = $this->candidates((int) $user->id)->whereHas('statusChanges', static fn (Builder $query): Builder => $query
            ->whereIn('source', self::OBSERVATION_SOURCES)->whereIn('provider_decision', [Decision::Approved->value, Decision::Expired->value]))
            ->first(['id', 'created_at']);
        if ($candidate === null) {
            // Do not replace unresolved legacy approval with an unfinished
            // modern check or fabricate a legacy account-to-document match.
            if ($binding === null && IdentityVerificationCredit::query()->where('owner_id', $user->id)
                ->where('status', 'approved')->whereNotNull('provider_session_id')->whereDoesntHave('attempt')->exists()) {
                return;
            }
            $candidate = $this->candidates((int) $user->id)->first(['id', 'created_at']);
        }
        if ($candidate === null) {
            return;
        }
        if ($binding !== null && $candidate->id !== $binding->attempt_id) {
            $current = $binding->attempt()->first(['id', 'created_at']);
            if ($current === null || $current->created_at === null || $candidate->created_at === null
                || $candidate->created_at->lt($current->created_at)
                || ($candidate->created_at->equalTo($current->created_at) && $candidate->id < $current->id)) {
                $candidate = $current;
            }
        }
        if ($candidate === null || ($binding !== null && $candidate->id === $binding->attempt_id && $candidate->id !== $observed->id)) {
            return;
        }
        $this->evaluateLocked($user, (int) $candidate->id, $source, true);
    }

    /** Existing current binding only; these events must never choose a renewal. */
    public function refreshAccount(int $userId, string $source = 'profile_change', bool $invalidate = false): void
    {
        if (! IdentityVerificationMatching::enabled()) {
            return;
        }
        if (! in_array($source, ['profile_change', 'account_change', 'credit_change'], true)) {
            throw new InvalidArgumentException('Unknown verification binding evaluation source.');
        }
        DB::transaction(function () use ($userId, $source, $invalidate): void {
            $user = User::withTrashed()->lockForUpdate()->find($userId);
            $attemptId = $user === null ? null : IdentityVerificationBinding::query()->where('user_id', $userId)->value('attempt_id');
            if ($attemptId !== null) {
                $this->evaluateLocked($user, (int) $attemptId, $source, false, $invalidate);
            }
        });
    }

    /** Financial writers call this BEFORE their credit UPDATE, inside their transaction. */
    public function lockCreditAccount(int $creditId): void
    {
        if (! IdentityVerificationMatching::enabled()) {
            return;
        }
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Credit mutation requires a transaction before binding evaluation.');
        }
        $ownerId = IdentityVerificationCredit::query()->whereKey($creditId)->value('owner_id');
        if ($ownerId !== null) {
            User::withTrashed()->whereKey($ownerId)->lockForUpdate()->first();
        }
    }

    public function creditChanged(int $creditId): void
    {
        if (! IdentityVerificationMatching::enabled()) {
            return;
        }
        $attempt = IdentityVerificationAttempt::query()->where('credit_id', $creditId)->first(['id', 'user_id']);
        if ($attempt !== null && IdentityVerificationBinding::query()->where('user_id', $attempt->user_id)->where('attempt_id', $attempt->id)->exists()) {
            $this->refreshAccount((int) $attempt->user_id, 'credit_change');
        }
    }

    /** @return Builder<IdentityVerificationAttempt> */
    private function candidates(int $userId): Builder
    {
        return IdentityVerificationAttempt::query()->where('user_id', $userId)->where('provider', 'didit')->where('environment', 'live')
            ->whereNotNull('last_synced_at')->whereHas('statusChanges', static fn (Builder $query): Builder => $query->whereIn('source', self::OBSERVATION_SOURCES))
            ->latest('created_at')->orderByDesc('id');
    }

    private function evaluateLocked(User $user, int $attemptId, string $source, bool $select, bool $invalidate = false): void
    {
        // The account mutex serializes observation/profile/credit evaluation.
        // Follow user -> credit -> attempt -> binding for all remaining locks.
        $creditId = IdentityVerificationAttempt::query()->whereKey($attemptId)->value('credit_id');
        $credit = $creditId === null ? null : IdentityVerificationCredit::query()->lockForUpdate()->find($creditId);
        $attempt = IdentityVerificationAttempt::query()->where('user_id', $user->id)->lockForUpdate()->find($attemptId);
        if ($attempt === null) {
            return;
        }
        $binding = IdentityVerificationBinding::query()->where('user_id', $user->id)->lockForUpdate()->first();
        if ($binding !== null && BindingStatus::tryFrom((string) $binding->getRawOriginal('status')) === null) {
            return;
        }
        if (! $select && ($binding === null || $binding->attempt_id !== $attemptId)) {
            return;
        }
        $before = $binding?->getAttributes();
        $held = $binding !== null && $this->manualHold($binding);
        $binding ??= IdentityVerificationBinding::query()->create(['user_id' => $user->id, 'attempt_id' => $attemptId]);
        if ($binding->attempt_id !== $attemptId) {
            $binding->forceFill(['attempt_id' => $attemptId, 'valid_until' => null])->save();
        }
        if ($invalidate) {
            $binding->forceFill(['match_status' => MatchStatus::Unchecked, 'profile_fingerprint' => null,
                'matched_at' => null, 'last_evaluated_at' => null, 'matched_decision_revision' => null, 'reason_code' => 'matching_profile_changed'])->save();
        } elseif (! $this->unavailable($user) && $this->correlated($user, $attempt, $credit)
            && ($source === 'profile_change' || $attempt->providerDecision() === Decision::Approved)) {
            resolve(IdentityVerificationMatching::class)->recordSelected($user, $attempt);
            $binding->refresh();
        }
        if ($held) {
            // Preserve the manual state, but invalidate/recompare profile
            // metadata even when this account is already under a hold.
            $this->audit($binding, $before, $source, 'manual_binding_hold');

            return;
        }
        [$status, $reason] = $this->state($user, $attempt, $credit, $binding, $invalidate);
        $binding->forceFill(['status' => $status, 'lifecycle_status' => $status,
            'lifecycle_policy_version' => self::VERSION, 'lifecycle_reason_code' => $reason, 'lifecycle_evaluated_at' => now()])->save();
        $this->audit($binding, $before, $source);
    }

    /** @return array{BindingStatus, string} */
    private function state(User $user, IdentityVerificationAttempt $attempt, ?IdentityVerificationCredit $credit, IdentityVerificationBinding $binding, bool $invalidated): array
    {
        if ($this->unavailable($user)) {
            return [BindingStatus::Suspended, 'account_unavailable'];
        }
        if (! $this->correlated($user, $attempt, $credit)) {
            return [BindingStatus::Suspended, 'attempt_uncorrelated'];
        }
        if ($credit->status === 'revoked' || $binding->lifecycle_reason_code === 'credit_revoked'
            || $binding->lifecycleChanges()->where('to_attempt_id', $attempt->id)->where('reason_code', 'credit_revoked')->exists()) {
            return [BindingStatus::Revoked, 'credit_revoked'];
        }
        if (! in_array($credit->status, ['creating', 'pending', 'in_review', 'approved', 'declined', 'expired'], true)) {
            return [BindingStatus::Suspended, 'credit_unavailable'];
        }
        if ($binding->valid_until !== null && $binding->valid_until->lte(now())) {
            return [BindingStatus::Expired, 'binding_deadline_expired'];
        }
        $decision = $attempt->providerDecision();
        $lastAuthenticated = $attempt->statusChanges()->whereIn('source', self::OBSERVATION_SOURCES)
            ->reorder()->latest('observed_at')->orderByDesc('id')->first(['provider_status', 'provider_decision', 'observed_at']);
        if ($lastAuthenticated === null || $lastAuthenticated->provider_status !== $attempt->provider_status
            || $lastAuthenticated->provider_decision !== $decision || $lastAuthenticated->observed_at->gt($attempt->last_synced_at)) {
            return [BindingStatus::Suspended, 'provider_observation_unconfirmed'];
        }
        if ($decision === Decision::Expired) {
            return [BindingStatus::Expired, 'provider_identity_expired'];
        }
        if ($decision === Decision::Withdrawn) {
            return [BindingStatus::Revoked, 'provider_withdrawn'];
        }
        $established = $attempt->statusChanges()->whereIn('source', self::OBSERVATION_SOURCES)
            ->whereIn('provider_decision', [Decision::Approved->value, Decision::Expired->value])->exists();
        if ($decision !== Decision::Approved) {
            return [$established ? BindingStatus::Suspended : BindingStatus::Pending, 'provider_'.$decision->value];
        }
        if ($attempt->approved_at === null || ! $established) {
            return [BindingStatus::Suspended, 'approval_unrecorded'];
        }
        $matching = resolve(IdentityVerificationMatching::class);
        if ($invalidated || $binding->match_status !== MatchStatus::Matched
            || $binding->matching_policy_version !== IdentityVerificationMatchPolicy::VERSION
            || $attempt->decision_revision < 1 || $binding->matched_decision_revision !== $attempt->decision_revision
            || $attempt->identity_evidence_revision !== $attempt->decision_revision
            || $binding->profile_fingerprint === null || ! hash_equals($matching->fingerprint($user), $binding->profile_fingerprint)) {
            return [$binding->status === BindingStatus::Active || $binding->lifecycle_status === BindingStatus::Active || $invalidated
                || $binding->lifecycleChanges()->where('to_attempt_id', $attempt->id)->where('to_status', BindingStatus::Active->value)->exists()
                ? BindingStatus::Suspended : BindingStatus::Pending, 'profile_not_matched'];
        }

        return [BindingStatus::Active, 'approved_profile_matched'];
    }

    private function correlated(User $user, IdentityVerificationAttempt $attempt, ?IdentityVerificationCredit $credit): bool
    {
        return $credit !== null && $credit->owner_id === $user->id && $attempt->user_id === $user->id
            && $attempt->provider === 'didit' && $attempt->environment === 'live'
            && $credit->attempt_uuid === $attempt->uuid && $attempt->provider_session_id !== null
            && $credit->provider_session_id === $attempt->provider_session_id && $attempt->workflow_id !== null
            && $attempt->last_synced_at !== null;
    }

    private function unavailable(User $user): bool
    {
        return $user->trashed() || $user->deletion_requested_at !== null || $user->deletion_scheduled_for !== null;
    }

    private function manualHold(IdentityVerificationBinding $binding): bool
    {
        $status = BindingStatus::tryFrom((string) $binding->getRawOriginal('status'));

        return $status === null || (in_array($status, [BindingStatus::Suspended, BindingStatus::Revoked, BindingStatus::Expired], true)
            && ($binding->lifecycle_policy_version !== self::VERSION || $binding->getRawOriginal('lifecycle_status') !== $status->value));
    }

    /** @param ?array<string, mixed> $before */
    private function audit(IdentityVerificationBinding $binding, ?array $before, string $source, ?string $reasonOverride = null): void
    {
        $fields = ['attempt_id', 'status', 'match_status', 'matching_policy_version', 'profile_fingerprint', 'lifecycle_reason_code'];
        $after = $binding->getAttributes();
        if ($before !== null && ! array_any($fields, static fn (string $field): bool => ($before[$field] ?? null) !== ($after[$field] ?? null))) {
            return;
        }
        $binding->lifecycleChanges()->create([
            'from_attempt_id' => $before['attempt_id'] ?? null, 'to_attempt_id' => $binding->attempt_id,
            'from_status' => $before['status'] ?? null, 'to_status' => $binding->status->value,
            'match_status' => $binding->match_status->value, 'matching_policy_version' => $binding->matching_policy_version,
            'lifecycle_policy_version' => self::VERSION, 'reason_code' => $reasonOverride ?? $binding->lifecycle_reason_code ?? 'manual_binding_hold',
            'match_reason_code' => $binding->reason_code, 'source' => $source, 'observed_at' => now(),
        ]);
    }
}
