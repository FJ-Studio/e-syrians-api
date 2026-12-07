<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\IdentityVerificationAttempt;
use App\Models\IdentityVerificationBinding;
use App\Services\IdentityVerificationMatching;
use App\Services\IdentityVerificationMatchPolicy;
use App\Services\IdentityVerificationBindingLifecycle;

/** Synthetic reader proofs only; actual provider/matching flows have separate tests. */
final class IdentityEligibilityFixture
{
    public static function observe(IdentityVerificationAttempt $attempt): void
    {
        $attempt = $attempt->fresh();
        if ($attempt->last_synced_at !== null && $attempt->provider_status !== null) {
            $attempt->forceFill(['decision_revision' => $attempt->decision_revision + 1])->save();
            if ($attempt->approved_at !== null && $attempt->provider_status !== 'Approved' && ! $attempt->statusChanges()->exists()) {
                $attempt->statusChanges()->create([
                    'provider_status' => 'Approved', 'provider_decision' => 'approved', 'source' => 'manual_refresh',
                    'observed_at' => $attempt->approved_at->min($attempt->last_synced_at),
                ]);
            }
            $attempt->statusChanges()->create([
                'provider_status' => $attempt->provider_status, 'provider_decision' => $attempt->providerDecision(),
                'source' => 'manual_refresh', 'observed_at' => $attempt->last_synced_at,
            ]);
        }
    }

    public static function bind(IdentityVerificationAttempt $attempt): IdentityVerificationBinding
    {
        $attempt = $attempt->fresh();
        $user = $attempt->user()->firstOrFail();
        if ($user->birth_date === null) {
            $user->forceFill(['birth_date' => '1990-04-12'])->saveQuietly();
        }
        $attempt->forceFill(['identity_evidence_status' => 'available', 'identity_document_node_id' => 'synthetic-reader-document',
            'identity_evidence_revision' => $attempt->decision_revision,
            'verified_identity' => ['given_names' => $user->name, 'family_name' => $user->surname, 'birth_date' => $user->birth_date]])->save();
        $binding = IdentityVerificationBinding::query()->where('user_id', $user->id)->first();
        if ($binding !== null && $binding->attempt_id !== $attempt->id) {
            $current = $binding->attempt;
            if ($current->created_at > $attempt->created_at || ($current->created_at == $attempt->created_at && $current->id > $attempt->id)) {
                return $binding;
            }
            $binding->forceFill(['attempt_id' => $attempt->id])->save();
        }
        $binding ??= IdentityVerificationBinding::query()->create(['user_id' => $user->id, 'attempt_id' => $attempt->id]);
        $binding->forceFill([
            'status' => 'active', 'match_status' => 'matched', 'matching_policy_version' => IdentityVerificationMatchPolicy::VERSION,
            'profile_fingerprint' => resolve(IdentityVerificationMatching::class)->fingerprint($user),
            'matched_at' => now(), 'last_evaluated_at' => now(), 'reason_code' => 'identity_fields_agree',
            'matched_decision_revision' => $attempt->decision_revision,
            'lifecycle_policy_version' => IdentityVerificationBindingLifecycle::VERSION, 'lifecycle_status' => 'active',
            'lifecycle_reason_code' => 'approved_profile_matched', 'lifecycle_evaluated_at' => now(),
        ])->save();

        return $binding->fresh();
    }
}
