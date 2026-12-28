<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Bus;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Crypt;
use App\Models\IdentityVerificationCredit;
use App\Models\IdentityVerificationAttempt;
use App\Models\IdentityVerificationBinding;
use App\Services\IdentityVerificationStatus;
use Tests\Support\IdentityEligibilityFixture;
use App\Models\IdentityVerificationBindingChange;
use App\Services\IdentityVerificationEligibility;
use App\Services\IdentityVerificationDecisionSync;
use App\Services\IdentityVerificationBindingLifecycle;
use App\Enums\IdentityVerificationProviderDecision as Decision;

beforeEach(function (): void {
    $this->freezeSecond();
    Http::preventStrayRequests();
    Bus::fake();
    config([
        'identity-verification.enabled' => true,
        'identity-verification.matching.enabled' => false,
        'identity-verification.enforcement.enabled' => false,
        'identity-verification.reconciliation.enabled' => false,
        'identity-verification.didit.key' => 'synthetic-effective-key',
        'identity-verification.didit.workflow' => '22222222-3333-4444-8555-666666666666',
    ]);
});

function effectiveAttempt(?User $user = null, bool $ready = true, array $attributes = []): IdentityVerificationAttempt
{
    $user ??= User::factory()->create(['name' => 'Feras', 'surname' => 'Jobeir', 'birth_date' => '1990-04-12', 'verified_at' => null]);
    $credit = IdentityVerificationCredit::query()->forceCreate([
        'uuid' => (string) Str::uuid(), 'owner_id' => $user->id, 'status' => 'approved', 'source' => 'purchased',
        'attempt_uuid' => (string) Str::uuid(), 'provider_session_id' => (string) Str::uuid(),
    ]);
    $attempt = IdentityVerificationAttempt::query()->create([
        'uuid' => $credit->attempt_uuid, 'user_id' => $user->id, 'credit_id' => $credit->id,
        'provider_session_id' => $credit->provider_session_id, 'workflow_id' => config('identity-verification.didit.workflow'),
        'provider_status' => $ready ? 'Approved' : null, 'last_synced_at' => $ready ? now() : null,
        'approved_at' => $ready ? now() : null, ...$attributes,
    ])->fresh();
    if ($ready) {
        IdentityEligibilityFixture::observe($attempt);
        IdentityEligibilityFixture::bind($attempt);
    }

    return $attempt->fresh();
}

function effectiveBinding(IdentityVerificationAttempt $attempt): IdentityVerificationBinding
{
    return IdentityVerificationBinding::query()->where('user_id', $attempt->user_id)->sole();
}

function effectiveResponse(IdentityVerificationAttempt $attempt, string $status = 'Approved', array $changes = []): void
{
    $registered = app()->bound('effective-eligibility-fixture');
    app()->instance('effective-eligibility-fixture', [
        'session_id' => $attempt->provider_session_id, 'vendor_data' => $attempt->uuid,
        'workflow_id' => $attempt->workflow_id, 'session_kind' => 'user', 'environment' => 'live', 'status' => $status,
        'id_verifications' => [['node_id' => 'verified-ID', 'status' => 'Approved', 'first_name' => 'Feras',
            'last_name' => 'Jobeir', 'date_of_birth' => '1990-04-12']], ...$changes,
    ]);
    if (! $registered) {
        Http::fake(['https://verification.didit.me/v3/session/*/decision/' => static fn () =>
            Http::response(resolve('effective-eligibility-fixture'))]);
    }
}

it('requires a current active matched binding even when the matching writer is paused', function (): void {
    $attempt = effectiveAttempt();
    $result = resolve(IdentityVerificationEligibility::class)->evaluate($attempt->user);
    expect($result)->toBe(['eligible' => true, 'decision' => Decision::Approved,
        'reason_code' => 'approved_binding_current', 'attempt_id' => $attempt->id])
        ->and(config('identity-verification.matching.enabled'))->toBeFalse()
        ->and(config('identity-verification.enforcement.enabled'))->toBeFalse();
    Http::assertNothingSent();
});

it('rejects missing unconfirmed stale or malformed binding proofs without repairing them', function (array $changes, string $reason): void {
    $attempt = effectiveAttempt();
    DB::table('identity_verification_bindings')->where('user_id', $attempt->user_id)->update($changes);
    $before = effectiveBinding($attempt)->getAttributes();
    $result = resolve(IdentityVerificationEligibility::class)->evaluate($attempt->user);
    expect($result['eligible'])->toBeFalse()->and($result['reason_code'])->toBe($reason)
        ->and(effectiveBinding($attempt)->getAttributes())->toBe($before);
    Http::assertNothingSent();
})->with([
    [['status' => 'pending'], 'binding_not_active'],
    [['status' => 'suspended'], 'binding_suspended'],
    [['status' => 'revoked'], 'binding_revoked'],
    [['status' => 'expired'], 'binding_expired'],
    [['status' => 'future-status'], 'binding_status_unknown'],
    [['lifecycle_policy_version' => null], 'binding_lifecycle_unconfirmed'],
    [['lifecycle_policy_version' => IdentityVerificationBindingLifecycle::VERSION + 1], 'binding_lifecycle_unconfirmed'],
    [['lifecycle_status' => 'pending'], 'binding_lifecycle_unconfirmed'],
    [['lifecycle_status' => 'future-status'], 'binding_lifecycle_unconfirmed'],
    [['lifecycle_reason_code' => 'account_unavailable'], 'binding_lifecycle_unconfirmed'],
    [['match_status' => 'unchecked'], 'profile_not_matched'],
    [['match_status' => 'missing_information'], 'profile_not_matched'],
    [['match_status' => 'needs_review'], 'profile_not_matched'],
    [['match_status' => 'future-status'], 'profile_not_matched'],
    [['matching_policy_version' => null], 'profile_not_matched'],
    [['matching_policy_version' => 999], 'profile_not_matched'],
    [['profile_fingerprint' => null], 'profile_fingerprint_stale'],
    [['profile_fingerprint' => 'unkeyed-or-malformed-hash'], 'profile_fingerprint_stale'],
    [['matched_decision_revision' => null], 'binding_observation_stale'],
    [['matched_decision_revision' => 999], 'binding_observation_stale'],
    [['matched_at' => null], 'binding_evaluation_stale'],
    [['last_evaluated_at' => null], 'binding_evaluation_stale'],
    [['lifecycle_evaluated_at' => null], 'binding_evaluation_stale'],
    [['valid_until' => '2000-01-01 00:00:00'], 'binding_deadline_expired'],
]);

it('checks fresh persisted profile data rather than caller fields or cached relations', function (array $changes): void {
    $attempt = effectiveAttempt();
    $user = $attempt->user->load('identityVerificationBinding', 'identityVerificationAttempts');
    $service = resolve(IdentityVerificationEligibility::class);
    expect($service->evaluate($user)['eligible'])->toBeTrue();
    DB::table('users')->where('id', $user->id)->update($changes);
    expect($service->evaluate($user)['eligible'])->toBeFalse()
        ->and($service->evaluateMany([$user])[$user->id]['eligible'])->toBeFalse();
    config(['identity-verification.enforcement.enabled' => true]);
    $this->getJson('/users/me', authHeader($user))->assertOk()->assertJsonPath('data.id_verification_approved', false);
})->with([
    [['name' => 'Different']], [['surname' => 'Different']], [['birth_date' => '1991-04-12']],
    [['birth_date' => null]], [['name' => '']],
]);

it('invalidates mismatched copied fingerprints and encryption-key changes without decrypting evidence', function (): void {
    $a = effectiveAttempt();
    $b = effectiveAttempt();
    $service = resolve(IdentityVerificationEligibility::class);
    DB::table('identity_verification_bindings')->where('user_id', $a->user_id)->update([
        'profile_fingerprint' => effectiveBinding($b)->profile_fingerprint,
    ]);
    expect($service->evaluate($a->user)['reason_code'])->toBe('profile_fingerprint_stale');
    $original = resolve('encrypter');
    Crypt::swap(new Encrypter(str_repeat('x', 32), 'AES-256-CBC'));
    try {
        expect($service->evaluate($b->user)['reason_code'])->toBe('profile_fingerprint_stale');
    } finally {
        Crypt::swap($original);
    }
});

it('rejects absent or changed evidence metadata without reading identity claims', function (array $changes): void {
    $attempt = effectiveAttempt();
    DB::table('identity_verification_attempts')->where('id', $attempt->id)->update($changes);
    expect(resolve(IdentityVerificationEligibility::class)->evaluate($attempt->user)['reason_code'])->toBe('identity_evidence_unavailable');
})->with([
    [['identity_evidence_status' => null]], [['identity_evidence_status' => 'missing']],
    [['identity_evidence_status' => 'ambiguous']], [['identity_evidence_status' => 'future-status']],
    [['identity_document_node_id' => null]], [['verified_identity' => null]],
]);

it('requires the latest authenticated provider assertion rather than a raw approval or legacy import', function (string $mutation): void {
    $attempt = effectiveAttempt();
    $query = DB::table('identity_verification_status_changes')->where('attempt_id', $attempt->id);
    match ($mutation) {
        'missing' => $query->delete(),
        'legacy_import' => $query->update(['source' => 'legacy_import']),
        'withdrawn' => $query->update(['provider_status' => 'Declined', 'provider_decision' => 'withdrawn']),
        'unknown_decision' => $query->update(['provider_decision' => 'future-status']),
        'newer_timestamp' => $query->update(['observed_at' => now()->addSecond()->format('Y-m-d H:i:s')]),
        'malformed_timestamp' => $query->update(['observed_at' => 'today']),
    };
    expect(resolve(IdentityVerificationEligibility::class)->evaluate($attempt->user)['reason_code'])->toBe('provider_observation_unconfirmed');
})->with(['missing', 'legacy_import', 'withdrawn', 'unknown_decision', 'newer_timestamp', 'malformed_timestamp']);

it('requires match and lifecycle evaluation to cover the current observation with coherent timestamps', function (string $mutation): void {
    $attempt = effectiveAttempt();
    $changes = match ($mutation) {
        'old_match' => ['last_evaluated_at' => now()->subSecond()],
        'old_lifecycle' => ['lifecycle_evaluated_at' => now()->subSecond()],
        'future_match' => ['matched_at' => now()->addSecond()],
        'future_lifecycle' => ['lifecycle_evaluated_at' => now()->addSecond()],
    };
    DB::table('identity_verification_bindings')->where('user_id', $attempt->user_id)->update($changes);
    expect(resolve(IdentityVerificationEligibility::class)->evaluate($attempt->user)['reason_code'])->toBe('binding_evaluation_stale');
})->with(['old_match', 'old_lifecycle', 'future_match', 'future_lifecycle']);

it('does not fabricate validity deadlines or expire an otherwise current binding based on metadata age', function (): void {
    $attempt = effectiveAttempt(attributes: ['approved_at' => now()->subYears(3), 'last_synced_at' => now()->subYears(2),
        'provider_expires_at' => now()->subDay(), 'document_expires_on' => '2000-01-01']);
    expect(resolve(IdentityVerificationEligibility::class)->evaluate($attempt->user)['eligible'])->toBeTrue();
    effectiveBinding($attempt)->update(['valid_until' => now()->addDay()]);
    expect(resolve(IdentityVerificationEligibility::class)->evaluate($attempt->user)['eligible'])->toBeTrue();
    $this->travel(1)->days();
    expect(resolve(IdentityVerificationEligibility::class)->evaluate($attempt->user)['reason_code'])->toBe('binding_deadline_expired');
});

it('honors financial revocation history even if raw credit and binding status strings were restored', function (): void {
    $attempt = effectiveAttempt();
    $binding = effectiveBinding($attempt);
    IdentityVerificationBindingChange::query()->create([
        'binding_id' => $binding->id, 'from_attempt_id' => $attempt->id, 'to_attempt_id' => $attempt->id,
        'from_status' => 'active', 'to_status' => 'revoked', 'match_status' => 'matched', 'matching_policy_version' => 1,
        'lifecycle_policy_version' => 1, 'reason_code' => 'credit_revoked', 'source' => 'credit_change', 'observed_at' => now(),
    ]);
    expect(resolve(IdentityVerificationEligibility::class)->evaluate($attempt->user)['reason_code'])->toBe('credit_revoked');
});

it('does not retain an older active selection over a newer established check while selection writes are paused', function (string $status): void {
    $old = effectiveAttempt(attributes: ['created_at' => now()->subMonth()]);
    $new = effectiveAttempt($old->user, ready: false);
    $new->update(['provider_status' => $status, 'approved_at' => $status === 'Approved' ? now() : null, 'last_synced_at' => now()]);
    IdentityEligibilityFixture::observe($new);
    $before = effectiveBinding($old)->getAttributes();
    $result = resolve(IdentityVerificationEligibility::class)->evaluate($old->user);
    expect($result['eligible'])->toBeFalse()->and($result['reason_code'])->toBe('binding_selection_stale')
        ->and(effectiveBinding($old)->getAttributes())->toBe($before);
})->with(['Approved', 'Kyc Expired']);

it('keeps the current binding during an unfinished renewal and ignores older late approval observations', function (): void {
    $old = effectiveAttempt(ready: false, attributes: ['created_at' => now()->subMonth()]);
    $current = effectiveAttempt($old->user);
    $new = effectiveAttempt($old->user, ready: false);
    $new->update(['provider_status' => 'In Review', 'last_synced_at' => now()]);
    IdentityEligibilityFixture::observe($new);
    $old->update(['provider_status' => 'Approved', 'approved_at' => now(), 'last_synced_at' => now()]);
    IdentityEligibilityFixture::observe($old);
    $result = resolve(IdentityVerificationEligibility::class)->evaluate($current->user);
    expect($result['eligible'])->toBeTrue()->and($result['attempt_id'])->toBe($current->id);
});

it('keeps legacy display unchanged while disabled but has no legacy match bypass when enabled', function (): void {
    $user = User::factory()->create(['verified_at' => null]);
    IdentityVerificationCredit::query()->forceCreate(['uuid' => (string) Str::uuid(), 'owner_id' => $user->id,
        'status' => 'approved', 'source' => 'purchased', 'provider_session_id' => (string) Str::uuid()]);
    $headers = authHeader($user);
    foreach ([false, true, false] as $enabled) {
        config(['identity-verification.enforcement.enabled' => $enabled]);
        $this->getJson('/users/me', $headers)->assertOk()->assertJsonPath('data.id_verification_approved', ! $enabled);
    }
    $this->assertDatabaseCount('identity_verification_attempts', 0);
    $this->assertDatabaseCount('identity_verification_bindings', 0);
});

it('connects authenticated lifecycle matching and API eligibility without changing community permissions or money', function (): void {
    config(['identity-verification.enforcement.enabled' => true, 'identity-verification.matching.enabled' => true]);
    $attempt = effectiveAttempt(ready: false);
    $headers = authHeader($attempt->user);
    foreach ([['Approved', true], ['Declined', false], ['Approved', true], ['Kyc Expired', false], ['Resubmitted', false], ['Approved', true]] as [$status, $expected]) {
        $this->travel(1)->seconds();
        effectiveResponse($attempt, $status);
        $this->postJson('/users/identity-verification/'.$attempt->credit->uuid.'/refresh', [], $headers)
            ->assertOk()->assertJsonPath('data.account_approved', $expected);
        $this->getJson('/users/me', $headers)->assertOk()->assertJsonPath('data.id_verification_approved', $expected)
            ->assertJsonPath('data.community_verified_at', null)->assertJsonMissingPath('data.profile_fingerprint')
            ->assertJsonMissingPath('data.lifecycle_reason_code')->assertJsonMissingPath('data.verified_identity');
    }
    $this->postJson('/polls', [], $headers)->assertForbidden()->assertJsonPath('messages.0', 'you_are_not_verified');
    expect($attempt->credit->fresh()->status)->toBe('approved')->and($attempt->user->fresh()->verified_at)->toBeNull();
    $this->assertDatabaseCount('identity_verification_credit_events', 0);
    Http::assertSentCount(6);
});

it('does not reuse old matching after new observations arrive while matching writes are paused', function (): void {
    config(['identity-verification.matching.enabled' => true]);
    $attempt = effectiveAttempt(ready: false);
    effectiveResponse($attempt);
    resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, 'manual_refresh');
    $service = resolve(IdentityVerificationEligibility::class);
    expect($service->evaluate($attempt->user)['eligible'])->toBeTrue();
    config(['identity-verification.matching.enabled' => false]);
    $this->travel(1)->seconds();
    resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, 'manual_refresh');
    expect($service->evaluate($attempt->user)['reason_code'])->toBe('binding_observation_stale');
    config(['identity-verification.matching.enabled' => true]);
    resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, 'manual_refresh');
    expect($service->evaluate($attempt->user)['eligible'])->toBeTrue();
});

it('is a bounded read-only snapshot with no identity decryption repair dispatch or provider calls', function (): void {
    $a = effectiveAttempt();
    $b = effectiveAttempt();
    $users = collect([$a->user, $b->user]);
    $before = [effectiveBinding($a)->getAttributes(), effectiveBinding($b)->getAttributes()];
    $retrieved = [];
    IdentityVerificationAttempt::retrieved(function (IdentityVerificationAttempt $attempt) use (&$retrieved): void {
        $retrieved[] = $attempt->getAttributes();
    });
    DB::enableQueryLog();
    try {
        DB::flushQueryLog();
        $results = resolve(IdentityVerificationEligibility::class)->evaluateMany($users);
        $queries = DB::getQueryLog();
        expect($results[$a->user_id]['eligible'])->toBeTrue()->and($results[$b->user_id]['eligible'])->toBeTrue()
            ->and($queries)->toHaveCount(5);
        foreach ($queries as $query) {
            expect(preg_match('/^\s*(insert|update|delete|create|alter|drop)\b/i', $query['query']))->toBe(0);
        }
        foreach ($retrieved as $attributes) {
            expect($attributes)->not->toHaveKey('verified_identity');
        }
        config(['identity-verification.enforcement.enabled' => true]);
        resolve(IdentityVerificationStatus::class)->preload($users);
        DB::flushQueryLog();
        foreach ($users as $user) {
            expect(resolve(IdentityVerificationStatus::class)->approved($user))->toBeTrue()
                ->and($user->toArray())->not->toHaveKey(IdentityVerificationStatus::ATTRIBUTE);
        }
        expect(DB::getQueryLog())->toBe([]);
    } finally {
        DB::disableQueryLog();
    }
    expect([effectiveBinding($a)->getAttributes(), effectiveBinding($b)->getAttributes()])->toBe($before);
    $privateModels = json_encode([$a->fresh()->toArray(), effectiveBinding($a)->toArray()]);
    expect($privateModels)->not->toContain('decision_revision', 'identity_evidence_revision', 'matched_decision_revision');
    Http::assertNothingSent();
    Bus::assertNothingDispatched();
});

it('fences same-second observations and cannot reuse old evidence through a later profile-only recheck', function (): void {
    config(['identity-verification.matching.enabled' => true]);
    $attempt = effectiveAttempt(ready: false);
    effectiveResponse($attempt);
    $sync = resolve(IdentityVerificationDecisionSync::class);
    $reader = resolve(IdentityVerificationEligibility::class);
    $sync->sync($attempt->id, 'manual_refresh');
    expect($reader->evaluate($attempt->user)['eligible'])->toBeTrue();
    $observedAt = $attempt->fresh()->last_synced_at;
    config(['identity-verification.matching.enabled' => false]);
    // Both switches are paused and the second observation shares the exact
    // timestamp. Only the durable revision, not a timestamp, distinguishes it.
    effectiveResponse($attempt, changes: ['id_verifications' => [[
        'node_id' => 'verified-ID', 'status' => 'Approved', 'first_name' => 'Other',
        'last_name' => 'Jobeir', 'date_of_birth' => '1990-04-12',
    ]]]);
    $sync->sync($attempt->id, 'manual_refresh');
    expect($attempt->fresh()->last_synced_at->equalTo($observedAt))->toBeTrue()
        ->and($attempt->fresh()->decision_revision)->toBe(2)
        ->and($attempt->fresh()->identity_evidence_revision)->toBe(1)
        ->and($reader->evaluate($attempt->user)['reason_code'])->toBe('binding_observation_stale');
    config(['identity-verification.matching.enabled' => true]);
    $attempt->user->update(['name' => 'FERAS']);
    expect(effectiveBinding($attempt)->matched_decision_revision)->toBe(1)
        ->and($reader->evaluate($attempt->user)['eligible'])->toBeFalse();
    $sync->sync($attempt->id, 'manual_refresh');
    expect($reader->evaluate($attempt->user)['eligible'])->toBeFalse();
    effectiveResponse($attempt);
    $sync->sync($attempt->id, 'manual_refresh');
    expect($reader->evaluate($attempt->user)['eligible'])->toBeTrue()
        ->and($attempt->fresh()->identity_evidence_revision)->toBe(4)
        ->and(effectiveBinding($attempt)->matched_decision_revision)->toBe(4);
});

it('denies a malformed private timestamp without breaking other users in the batch', function (): void {
    $a = effectiveAttempt();
    $b = effectiveAttempt();
    DB::table('identity_verification_attempts')->where('id', $a->id)->update(['approved_at' => 'invalid-private-timestamp']);
    $results = resolve(IdentityVerificationEligibility::class)->evaluateMany([$a->user, $b->user]);
    expect($results[$a->user_id]['eligible'])->toBeFalse()->and($results[$b->user_id]['eligible'])->toBeTrue();
});
