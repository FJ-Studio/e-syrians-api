<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Str;
use App\Models\DiditWebhookEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Crypt;
use App\Models\IdentityVerificationCredit;
use App\Models\IdentityVerificationAttempt;
use App\Models\IdentityVerificationBinding;
use App\Services\IdentityVerificationMatching;
use App\Services\IdentityVerificationDecisionSync;
use Illuminate\Contracts\Encryption\DecryptException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use App\Enums\IdentityVerificationMatchStatus as MatchStatus;
use App\Enums\IdentityVerificationBindingStatus as BindingStatus;
use App\Enums\IdentityVerificationEvidenceStatus as EvidenceStatus;

beforeEach(function (): void {
    $this->freezeSecond();
    Http::preventStrayRequests();
    config([
        'identity-verification.enabled' => true,
        'identity-verification.matching.enabled' => true,
        'identity-verification.enforcement.enabled' => false,
        'identity-verification.reconciliation.enabled' => false,
        'identity-verification.didit.key' => 'synthetic-matching-key',
        'identity-verification.didit.workflow' => '22222222-3333-4444-8555-666666666666',
    ]);
});

function profileMatchingAttempt(?User $user = null): IdentityVerificationAttempt
{
    $user ??= User::factory()->create(['name' => 'Feras', 'surname' => 'Jobeir', 'birth_date' => '1990-04-12', 'verified_at' => now()]);
    $credit = IdentityVerificationCredit::query()->forceCreate([
        'uuid' => (string) Str::uuid(), 'owner_id' => $user->id,
        'source' => IdentityVerificationCredit::SOURCE_PURCHASE, 'status' => 'approved',
        'attempt_uuid' => (string) Str::uuid(), 'provider_session_id' => (string) Str::uuid(), 'consented_at' => now(),
    ]);

    return IdentityVerificationAttempt::query()->create([
        'uuid' => $credit->attempt_uuid, 'user_id' => $user->id, 'credit_id' => $credit->id,
        'provider_session_id' => $credit->provider_session_id,
        'workflow_id' => config('identity-verification.didit.workflow'),
    ])->fresh();
}

function profileMatchingDocument(array $changes = []): array
{
    return ['node_id' => 'document-A', 'status' => 'Approved', 'first_name' => 'Feras',
        'last_name' => 'Jobeir', 'date_of_birth' => '1990-04-12',
        'document_number' => 'PRIVATE-DOCUMENT', 'front_image' => 'PRIVATE-PHOTO', ...$changes];
}

function profileMatchingResponse(IdentityVerificationAttempt $attempt, array $changes = [], int $status = 200): void
{
    $alreadyRegistered = app()->bound('profile-matching-fixture');
    app()->instance('profile-matching-fixture', ['status' => $status, 'body' => [
        'session_id' => $attempt->provider_session_id, 'vendor_data' => $attempt->uuid,
        'session_kind' => 'user', 'environment' => 'live', 'workflow_id' => $attempt->workflow_id,
        'status' => 'Approved', 'id_verifications' => [profileMatchingDocument()],
        'expected_details' => ['first_name' => 'UNTRUSTED-HINT'], ...$changes,
    ]]);
    if (! $alreadyRegistered) {
        Http::fake(['https://verification.didit.me/v3/session/*/decision/' => static function () {
            expect(DB::transactionLevel())->toBeGreaterThan(0);
            $fixture = resolve('profile-matching-fixture');

            return Http::response($fixture['body'], $fixture['status']);
        }]);
    }
}

function profileMatchingBinding(IdentityVerificationAttempt $attempt, array $changes = []): IdentityVerificationBinding
{
    return IdentityVerificationBinding::query()->create([
        'user_id' => $attempt->user_id, 'attempt_id' => $attempt->id, ...$changes,
    ])->fresh();
}

it('records a private match and internal activation without changing financial state or community verification', function (): void {
    $attempt = profileMatchingAttempt();
    $binding = profileMatchingBinding($attempt);
    $credit = $attempt->credit->getAttributes();
    $user = $attempt->user->getAttributes();
    profileMatchingResponse($attempt);
    resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, 'manual_refresh');

    $binding->refresh();
    $attempt->refresh();
    expect($binding->match_status)->toBe(MatchStatus::Matched)
        ->and($binding->status)->toBe(BindingStatus::Active)
        ->and($binding->valid_until)->toBeNull()
        ->and($binding->matching_policy_version)->toBe(1)
        ->and($binding->reason_code)->toBe('identity_fields_agree')
        ->and($binding->matched_at->equalTo(now()))->toBeTrue()
        ->and($binding->last_evaluated_at->equalTo(now()))->toBeTrue()
        ->and($binding->profile_fingerprint)->toHaveLength(64)
        ->and($attempt->identity_document_node_id)->toBe('document-A')
        ->and($attempt->identity_evidence_status)->toBe(EvidenceStatus::Available)
        ->and($attempt->document_expiry_node_id)->toBeNull()
        ->and($attempt->verified_identity)->toBe(['given_names' => 'Feras', 'family_name' => 'Jobeir', 'birth_date' => '1990-04-12'])
        ->and($attempt->credit->fresh()->getAttributes())->toBe($credit)
        ->and($attempt->user->fresh()->getAttributes())->toBe($user)
        ->and(config('identity-verification.enforcement.enabled'))->toBeFalse()
        ->and(config('identity-verification.reconciliation.enabled'))->toBeFalse();
    $raw = json_encode($attempt->getAttributes());
    expect($raw)->not->toContain('Feras', 'Jobeir', '1990-04-12', 'PRIVATE-DOCUMENT', 'PRIVATE-PHOTO', 'UNTRUSTED-HINT');
    $payload = json_encode([$attempt->toArray(), $binding->load('attempt')->toArray()]);
    expect($payload)->not->toContain('Feras', 'Jobeir', '1990-04-12', 'profile_fingerprint', 'document-A', 'reason_code', 'verified_identity');
    $this->getJson('/users/me', authHeader($attempt->user))->assertOk()
        ->assertDontSee('identity_fields_agree')->assertDontSee('profile_fingerprint')->assertDontSee('document-A');
    $this->assertDatabaseCount('identity_verification_credit_events', 0);
    Http::assertSentCount(1);
});

it('selects and activates a matching approved attempt when the staged lifecycle is enabled in tests', function (): void {
    $attempt = profileMatchingAttempt();
    profileMatchingResponse($attempt);
    resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, 'manual_refresh');
    expect($attempt->fresh()->verified_identity)->not->toBeNull();
    expect(IdentityVerificationBinding::query()->sole()->status)->toBe(BindingStatus::Active);
});

it('uses the same matching policy for authenticated webhook and reconciliation observations', function (string $source): void {
    $attempt = profileMatchingAttempt();
    $binding = profileMatchingBinding($attempt);
    $event = $source === 'webhook' ? DiditWebhookEvent::query()->create([
        'event_id' => (string) Str::uuid(), 'attempt_id' => $attempt->id,
        'session_id' => $attempt->provider_session_id, 'application_id' => (string) Str::uuid(),
        'event_type' => 'status.updated', 'announced_status' => 'Declined',
        'provider_updated_at' => now(), 'received_at' => now(),
    ]) : null;
    profileMatchingResponse($attempt);
    resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, $source, $event?->id);
    expect($binding->fresh()->match_status)->toBe(MatchStatus::Matched)
        ->and($binding->fresh()->status)->toBe(BindingStatus::Active)
        ->and(config('identity-verification.reconciliation.enabled'))->toBeFalse();
    Http::assertSentCount(1);
})->with(['webhook', 'reconciliation']);

it('keeps manual wallet transitions separate from the private matching result', function (): void {
    $attempt = profileMatchingAttempt();
    $attempt->credit->update(['status' => 'pending']);
    $binding = profileMatchingBinding($attempt);
    profileMatchingResponse($attempt, ['id_verifications' => [profileMatchingDocument(['first_name' => 'Other'])]]);
    $this->postJson('/users/identity-verification/'.$attempt->credit->uuid.'/refresh', [], authHeader($attempt->user))
        ->assertOk()->assertJsonPath('data.credits.0.status', 'approved')->assertDontSee('given_names_mismatch');
    expect($binding->fresh()->match_status)->toBe(MatchStatus::NeedsReview)
        ->and($binding->fresh()->status)->toBe(BindingStatus::Pending)
        ->and($attempt->user->fresh()->verified_at)->not->toBeNull();
});

it('rolls back identity evidence with the observation if recording the match fails', function (): void {
    $attempt = profileMatchingAttempt();
    profileMatchingBinding($attempt);
    profileMatchingResponse($attempt);
    // Existing encrypted evidence that cannot be decrypted causes Eloquent's
    // encrypted-attribute comparison to fail, inside the shared transaction.
    DB::table('identity_verification_attempts')->where('id', $attempt->id)->update(['verified_identity' => 'invalid-ciphertext']);
    expect(fn () => resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, 'manual_refresh'))
        ->toThrow(DecryptException::class);
    expect($attempt->fresh()->provider_status)->toBeNull()
        ->and($attempt->fresh()->identity_document_node_id)->toBeNull();
    $this->assertDatabaseCount('identity_verification_status_changes', 0);
});

it('leaves the previous status-only flow unchanged when matching is disabled', function (): void {
    config(['identity-verification.matching.enabled' => false]);
    $attempt = profileMatchingAttempt();
    $binding = profileMatchingBinding($attempt);
    $before = $binding->getAttributes();
    profileMatchingResponse($attempt);
    resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, 'manual_refresh');
    $attempt->user->update(['name' => 'Changed']);
    expect($binding->fresh()->getAttributes())->toBe($before)
        ->and($attempt->fresh()->verified_identity)->toBeNull()
        ->and($attempt->fresh()->identity_document_node_id)->toBeNull();
});

it('updates the private result for corrected or incomplete approved evidence', function (array $reportChanges, MatchStatus $expected): void {
    $attempt = profileMatchingAttempt();
    $binding = profileMatchingBinding($attempt);
    profileMatchingResponse($attempt);
    resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, 'manual_refresh');
    $this->travel(1)->minutes();
    profileMatchingResponse($attempt, ['id_verifications' => [profileMatchingDocument($reportChanges)]]);
    resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, 'manual_refresh');
    expect($binding->fresh()->match_status)->toBe($expected)
        ->and($binding->fresh()->matched_at)->toBeNull()
        ->and($binding->fresh()->status)->toBe(BindingStatus::Suspended)
        ->and($binding->fresh()->last_evaluated_at->equalTo(now()))->toBeTrue();
})->with([
    [['first_name' => 'Firas'], MatchStatus::NeedsReview],
    [['date_of_birth' => '1991-04-12'], MatchStatus::NeedsReview],
    [['date_of_birth' => null], MatchStatus::MissingInformation],
    [['first_name' => null, 'full_name' => 'Feras Jobeir'], MatchStatus::MissingInformation],
    [['first_name' => ['Feras']], MatchStatus::NeedsReview],
]);

it('refreshes evaluation time without continually resetting the original match time', function (): void {
    $attempt = profileMatchingAttempt();
    $binding = profileMatchingBinding($attempt);
    profileMatchingResponse($attempt);
    resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, 'manual_refresh');
    $original = $binding->fresh()->matched_at;
    $this->travel(2)->minutes();
    resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, 'manual_refresh');
    expect($binding->fresh()->matched_at->equalTo($original))->toBeTrue()
        ->and($binding->fresh()->last_evaluated_at->equalTo(now()))->toBeTrue();
});

it('does not erase a previous match on provider outage or a response for another session', function (array $changes, int $httpStatus): void {
    $attempt = profileMatchingAttempt();
    $binding = profileMatchingBinding($attempt);
    profileMatchingResponse($attempt);
    resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, 'manual_refresh');
    $before = [$attempt->fresh()->getAttributes(), $binding->fresh()->getAttributes()];
    profileMatchingResponse($attempt, $changes, $httpStatus);
    expect(fn () => resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, 'manual_refresh'))->toThrow(HttpException::class);
    expect([$attempt->fresh()->getAttributes(), $binding->fresh()->getAttributes()])->toBe($before);
})->with([
    'outage' => [[], 503],
    'another session' => [['session_id' => '11111111-2222-4333-8444-555555555555'], 200],
    'another attempt' => [['vendor_data' => 'another-attempt'], 200],
    'another workflow' => [['workflow_id' => '11111111-2222-4333-8444-555555555555'], 200],
    'sandbox' => [['environment' => 'sandbox'], 200],
    'business session' => [['session_kind' => 'business'], 200],
]);

it('preserves historical matching across non-approved decisions without reactivating the binding', function (string $status): void {
    $attempt = profileMatchingAttempt();
    $binding = profileMatchingBinding($attempt, ['status' => BindingStatus::Revoked]);
    profileMatchingResponse($attempt);
    resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, 'manual_refresh');
    $before = $binding->fresh()->getAttributes();
    $identity = $attempt->fresh()->getRawOriginal('verified_identity');
    $this->travel(1)->minutes();
    profileMatchingResponse($attempt, ['status' => $status]);
    resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, 'manual_refresh');
    expect($binding->fresh()->getAttributes())->toBe($before)
        ->and($attempt->fresh()->getRawOriginal('verified_identity'))->toBe($identity)
        ->and($attempt->fresh()->provider_status)->toBe($status);
})->with(['In Review', 'Kyc Expired', 'Declined', 'Revoked', 'New Unknown Status']);

it('cannot let an old attempt replace the selected matching result', function (): void {
    $old = profileMatchingAttempt();
    $selected = profileMatchingAttempt($old->user);
    $binding = profileMatchingBinding($selected);
    profileMatchingResponse($selected);
    resolve(IdentityVerificationDecisionSync::class)->sync($selected->id, 'manual_refresh');
    $before = $binding->fresh()->getAttributes();
    profileMatchingResponse($old, ['id_verifications' => [profileMatchingDocument(['first_name' => 'Other'])]]);
    resolve(IdentityVerificationDecisionSync::class)->sync($old->id, 'manual_refresh');
    expect($binding->fresh()->getAttributes())->toBe($before);
});

it('keeps the chosen source fixed and refuses a replacement matching document', function (): void {
    $attempt = profileMatchingAttempt();
    $binding = profileMatchingBinding($attempt);
    profileMatchingResponse($attempt);
    resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, 'manual_refresh');
    profileMatchingResponse($attempt, ['id_verifications' => [profileMatchingDocument(['node_id' => 'document-B'])]]);
    resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, 'manual_refresh');
    expect($attempt->fresh()->identity_document_node_id)->toBe('document-A')
        ->and($binding->fresh()->match_status)->toBe(MatchStatus::NeedsReview)
        ->and($binding->fresh()->reason_code)->toBe('identity_document_ambiguous');
    expect(fn () => $attempt->fresh()->update(['identity_document_node_id' => 'document-B']))->toThrow(LogicException::class);
});

it('uses an already pinned expiry-document source rather than silently choosing a different ID', function (): void {
    $attempt = profileMatchingAttempt();
    $attempt->update(['document_expiry_node_id' => 'document-original']);
    $binding = profileMatchingBinding($attempt);
    profileMatchingResponse($attempt);
    resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, 'manual_refresh');
    expect($binding->fresh()->match_status)->toBe(MatchStatus::NeedsReview)
        ->and($attempt->fresh()->verified_identity)->toBeNull();
});

it('does not invent a claim of matching from approval or legacy stored values without provenance', function (): void {
    $attempt = profileMatchingAttempt();
    $attempt->update(['provider_status' => 'Approved', 'approved_at' => now(),
        'verified_identity' => ['given_names' => 'Feras', 'family_name' => 'Jobeir', 'birth_date' => '1990-04-12']]);
    $binding = profileMatchingBinding($attempt);
    resolve(IdentityVerificationMatching::class)->profileChanged($attempt->user_id);
    expect($binding->fresh()->match_status)->toBe(MatchStatus::Unchecked);
});

it('rechecks compared profile fields without provider calls and never leaves a stale match', function (array $change, MatchStatus $expected): void {
    $attempt = profileMatchingAttempt();
    $binding = profileMatchingBinding($attempt);
    profileMatchingResponse($attempt);
    resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, 'manual_refresh');
    $fingerprint = $binding->fresh()->profile_fingerprint;
    $attempt->user->update($change);
    expect($binding->fresh()->match_status)->toBe($expected)
        ->and($binding->fresh()->matched_at)->toBeNull()
        ->and($binding->fresh()->profile_fingerprint)->not->toBe($fingerprint)
        ->and($binding->fresh()->status)->toBe(BindingStatus::Suspended);
    Http::assertSentCount(1);
})->with([
    [['name' => 'Other'], MatchStatus::NeedsReview],
    [['surname' => 'Other'], MatchStatus::NeedsReview],
    [['birth_date' => '1991-04-12'], MatchStatus::NeedsReview],
    [['birth_date' => null], MatchStatus::MissingInformation],
]);

it('ignores unrelated profile changes including optional father name and address', function (): void {
    $attempt = profileMatchingAttempt();
    $binding = profileMatchingBinding($attempt);
    profileMatchingResponse($attempt);
    resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, 'manual_refresh');
    $before = $binding->fresh()->getAttributes();
    $this->travel(1)->minutes();
    $attempt->user->update(['address' => 'New street', 'country' => 'TR', 'middle_name' => 'Mohammad', 'skills' => 'PHP']);
    expect($binding->fresh()->getAttributes())->toBe($before);
    Http::assertSentCount(1);
});

it('leaves a match unchecked if a profile comparison fails after the profile write', function (): void {
    $attempt = profileMatchingAttempt();
    $binding = profileMatchingBinding($attempt);
    profileMatchingResponse($attempt);
    resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, 'manual_refresh');
    DB::table('identity_verification_attempts')->where('id', $attempt->id)->update(['verified_identity' => 'invalid-ciphertext']);
    expect(fn () => $attempt->user->update(['name' => 'Other']))->toThrow(DecryptException::class);
    expect($binding->fresh()->match_status)->toBe(MatchStatus::Unchecked)
        ->and($binding->fresh()->matched_at)->toBeNull()
        ->and($binding->fresh()->profile_fingerprint)->toBeNull()
        ->and($binding->fresh()->reason_code)->toBe('matching_profile_changed');
});

it('uses keyed account-specific fingerprints rather than plain identity hashes', function (): void {
    $first = profileMatchingAttempt();
    $second = profileMatchingAttempt();
    $a = profileMatchingBinding($first);
    $b = profileMatchingBinding($second);
    foreach ([$first, $second] as $attempt) {
        profileMatchingResponse($attempt);
        resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, 'manual_refresh');
    }
    $old = $a->fresh()->profile_fingerprint;
    expect($old)->not->toBe($b->fresh()->profile_fingerprint)
        ->and($old)->not->toBe(hash('sha256', 'FerasJobeir1990-04-12'));
    $original = resolve('encrypter');
    $claims = $first->fresh()->verified_identity;
    $ciphertext = $first->fresh()->getRawOriginal('verified_identity');
    Crypt::swap(new Encrypter(str_repeat('x', 32), 'AES-256-CBC'));
    try {
        // Re-encrypt the synthetic evidence to isolate key-dependent fingerprint
        // behavior, not the separately configured key-rotation/decryption policy.
        DB::table('identity_verification_attempts')->where('id', $first->id)->update([
            'verified_identity' => resolve('encrypter')->encryptString(json_encode($claims, JSON_THROW_ON_ERROR)),
        ]);
        resolve(IdentityVerificationMatching::class)->profileChanged($first->user_id);
        expect($a->fresh()->profile_fingerprint)->not->toBe($old)
            ->and($a->fresh()->match_status)->toBe(MatchStatus::Matched);
    } finally {
        Crypt::swap($original);
        DB::table('identity_verification_attempts')->where('id', $first->id)->update(['verified_identity' => $ciphertext]);
    }
});

it('clears comparison metadata if the current binding is deliberately repointed', function (): void {
    $attempt = profileMatchingAttempt();
    $other = profileMatchingAttempt($attempt->user);
    $binding = profileMatchingBinding($attempt);
    profileMatchingResponse($attempt);
    resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, 'manual_refresh');
    $binding->refresh()->update(['attempt_id' => $other->id]);
    expect($binding->fresh()->match_status)->toBe(MatchStatus::Unchecked)
        ->and($binding->fresh()->profile_fingerprint)->toBeNull()
        ->and($binding->fresh()->matched_at)->toBeNull()
        ->and($binding->fresh()->matching_policy_version)->toBeNull();
});
