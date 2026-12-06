<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use App\Models\IdentityVerificationAttempt;
use App\Models\IdentityVerificationBinding;
use App\Enums\IdentityVerificationMatchStatus as MatchStatus;
use App\Enums\IdentityVerificationEvidenceStatus as EvidenceStatus;

/** Private matching metadata only. Never select/activate a binding or grant a badge. */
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
        if (self::enabled()) {
            IdentityVerificationBinding::query()->where('user_id', $userId)->whereNotNull('matching_policy_version')->update([
                'match_status' => MatchStatus::Unchecked->value, 'reason_code' => 'matching_profile_changed',
                'matched_at' => null, 'profile_fingerprint' => null, 'last_evaluated_at' => null,
            ]);
        }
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
        $profile = ['name' => $user->getRawOriginal('name'), 'surname' => $user->getRawOriginal('surname'),
            'birth_date' => $user->getRawOriginal('birth_date')];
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
        $fingerprint = hash_hmac('sha256', 'identity-profile:v1:'.serialize([$user->id, $profile]), resolve('encrypter')->getKey());
        $matchedAt = $result['status'] === MatchStatus::Matched
            ? ($binding->match_status === MatchStatus::Matched && $binding->profile_fingerprint === $fingerprint
                && $binding->matching_policy_version === IdentityVerificationMatchPolicy::VERSION ? $binding->matched_at ?? now() : now())
            : null;
        $binding->forceFill([
            'match_status' => $result['status'], 'reason_code' => $result['reason_code'],
            'matching_policy_version' => IdentityVerificationMatchPolicy::VERSION,
            'profile_fingerprint' => $fingerprint, 'matched_at' => $matchedAt, 'last_evaluated_at' => now(),
        ])->save();
    }

    /** Recompare stored minimal evidence only; a profile save never calls Didit. */
    public function profileChanged(int $userId): void
    {
        if (! self::enabled()) {
            return;
        }
        DB::transaction(function () use ($userId): void {
            $user = User::query()->lockForUpdate()->find($userId);
            if ($user === null) {
                return;
            }
            $attemptId = IdentityVerificationBinding::query()->where('user_id', $userId)->value('attempt_id');
            $attempt = $attemptId === null ? null : IdentityVerificationAttempt::query()->lockForUpdate()->find($attemptId);
            if ($attempt !== null) {
                $this->recordSelected($user, $attempt);
            }
        });
    }
}
