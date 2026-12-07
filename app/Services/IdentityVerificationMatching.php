<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Models\IdentityVerificationAttempt;
use App\Models\IdentityVerificationBinding;
use App\Enums\IdentityVerificationMatchStatus as MatchStatus;
use App\Enums\IdentityVerificationEvidenceStatus as EvidenceStatus;

/** Private comparisons; the separate lifecycle orchestrates selection and state. */
final class IdentityVerificationMatching
{
    public function __construct(private readonly IdentityVerificationMatchPolicy $policy)
    {
    }

    public static function enabled(): bool
    {
        return config('identity-verification.matching.enabled', false) === true;
    }

    /** Fail closed even if a later post-save comparison or profile audit fails. */
    public function invalidateProfile(int $userId): void
    {
        resolve(IdentityVerificationBindingLifecycle::class)->refreshAccount($userId, invalidate: true);
    }

    /**
     * Caller holds user -> credit -> attempt locks, after an authenticated GET.
     * Only the account's explicit current selection may receive a match result.
     */
    public function recordSelected(User $user, IdentityVerificationAttempt $attempt): void
    {
        if (! self::enabled() || $attempt->user_id !== $user->id || $user->trashed()
            || $user->deletion_requested_at !== null || $user->deletion_scheduled_for !== null) {
            return;
        }
        $binding = IdentityVerificationBinding::query()->where('user_id', $user->id)
            ->where('attempt_id', $attempt->id)->lockForUpdate()->first();
        if ($binding === null) {
            return;
        }
        $profile = $this->profile($user);
        $result = match ($attempt->identity_evidence_status) {
            EvidenceStatus::Available => $attempt->identity_document_node_id !== null && $attempt->verified_identity !== null
                ? $this->policy->compare($profile, $attempt->verified_identity)
                : ['status' => MatchStatus::NeedsReview, 'reason_code' => 'identity_evidence_invalid'],
            EvidenceStatus::Missing => ['status' => MatchStatus::MissingInformation, 'reason_code' => 'identity_document_missing'],
            EvidenceStatus::Invalid => ['status' => MatchStatus::NeedsReview, 'reason_code' => 'identity_document_invalid'],
            EvidenceStatus::Ambiguous => ['status' => MatchStatus::NeedsReview, 'reason_code' => 'identity_document_ambiguous'],
            null => ['status' => MatchStatus::Unchecked, 'reason_code' => 'identity_evidence_unavailable'],
        };
        // Domain-separated, account-specific keyed fingerprint. Never a public
        // or brute-forceable plain hash of the names/date of birth.
        $fingerprint = $this->fingerprint($user);
        $matchedAt = $result['status'] === MatchStatus::Matched
            ? ($binding->match_status === MatchStatus::Matched && $binding->profile_fingerprint === $fingerprint
                && $binding->matching_policy_version === IdentityVerificationMatchPolicy::VERSION ? $binding->matched_at ?? now() : now())
            : null;
        $binding->forceFill([
            'match_status' => $result['status'], 'reason_code' => $result['reason_code'],
            'matching_policy_version' => IdentityVerificationMatchPolicy::VERSION,
            'profile_fingerprint' => $fingerprint, 'matched_at' => $matchedAt, 'last_evaluated_at' => now(),
            // A profile-only recheck covers the stored evidence, not a newer
            // provider decision whose identity report was never processed.
            'matched_decision_revision' => $attempt->identity_evidence_revision,
        ])->save();
    }

    /** Recompare stored minimal evidence only; a profile save never calls Didit. */
    public function profileChanged(int $userId): void
    {
        resolve(IdentityVerificationBindingLifecycle::class)->refreshAccount($userId);
    }

    public function fingerprint(User $user): string
    {
        return hash_hmac('sha256', 'identity-profile:v1:'.serialize([$user->id, $this->profile($user)]), resolve('encrypter')->getKey());
    }

    /** @return array<string, mixed> */
    private function profile(User $user): array
    {
        return ['name' => $user->getRawOriginal('name'), 'surname' => $user->getRawOriginal('surname'),
            'birth_date' => $user->getRawOriginal('birth_date')];
    }
}
