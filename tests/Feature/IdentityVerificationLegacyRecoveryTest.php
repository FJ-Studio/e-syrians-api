<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Illuminate\Support\Facades\Http;
use App\Models\IdentityVerificationCredit;
use App\Models\IdentityVerificationAttempt;
use App\Models\IdentityVerificationBinding;
use Tests\Support\IdentityEligibilityFixture;

beforeEach(function (): void {
    $this->freezeSecond();
    Http::preventStrayRequests();
    config([
        'identity-verification.enabled' => true,
        'identity-verification.matching.enabled' => true,
        'identity-verification.enforcement.enabled' => true,
        'identity-verification.reconciliation.enabled' => false,
        'identity-verification.didit.key' => 'synthetic-recovery-live-key',
        'identity-verification.didit.workflow' => '22222222-3333-4444-8555-666666666666',
    ]);
});

function legacyRecoveryCredit(?User $user = null, array $attributes = []): IdentityVerificationCredit
{
    $user ??= User::factory()->create(['name' => 'Salma', 'surname' => 'Example', 'birth_date' => '1990-04-12', 'verified_at' => null]);

    return IdentityVerificationCredit::query()->forceCreate([
        'uuid' => (string) Str::uuid(), 'owner_id' => $user->id, 'status' => 'approved',
        'source' => IdentityVerificationCredit::SOURCE_PURCHASE, 'attempt_uuid' => (string) Str::uuid(),
        'provider_session_id' => (string) Str::uuid(), 'consented_at' => now()->subMonth(),
        'created_at' => now()->subMonth(), ...$attributes,
    ])->setRelation('owner', $user);
}

function legacyRecoveryResponse(IdentityVerificationCredit $credit, array $overrides = [], int $httpStatus = 200): void
{
    Http::fake(['https://verification.didit.me/v3/session/*/decision/' => Http::response([
        'session_id' => $credit->provider_session_id, 'session_kind' => 'user',
        'vendor_data' => $credit->attempt_uuid, 'environment' => 'live',
        'workflow_id' => config('identity-verification.didit.workflow'), 'status' => 'Approved',
        'id_verifications' => [['node_id' => 'synthetic-recovery-document', 'status' => 'Approved',
            'first_name' => 'Salma', 'last_name' => 'Example', 'date_of_birth' => '1990-04-12']],
        ...$overrides,
    ], $httpStatus)]);
}

it('offers owner initiated recovery without repairing records on a read', function (): void {
    $credit = legacyRecoveryCredit();
    $this->getJson('/users/identity-verification', authHeader($credit->owner))
        ->assertOk()->assertJsonPath('data.account_approved', false)
        ->assertJsonPath('data.account_verification.state', 'sync_required')
        ->assertJsonPath('data.account_verification.refresh_credit', $credit->uuid);
    $this->assertDatabaseCount('identity_verification_attempts', 0);
    Http::assertNothingSent();
});

it('recovers the original paid check through authenticated matching without creating a credit or payment', function (): void {
    $credit = legacyRecoveryCredit();
    $before = $credit->fresh()->getAttributes();
    legacyRecoveryResponse($credit);
    $path = '/users/identity-verification/'.$credit->uuid.'/refresh';
    foreach ([1, 2] as $retry) {
        $this->postJson($path, [], authHeader($credit->owner))->assertOk()
            ->assertJsonPath('data.account_approved', true)->assertJsonPath('data.account_verification.state', 'verified');
    }
    $attempt = IdentityVerificationAttempt::query()->sole();
    expect($attempt->uuid)->toBe($credit->attempt_uuid)
        ->and($attempt->provider_session_id)->toBe($credit->provider_session_id)
        ->and($attempt->created_at->equalTo($credit->consented_at))->toBeTrue()
        ->and($attempt->statusChanges()->sole()->source)->toBe('manual_refresh')
        ->and(IdentityVerificationBinding::query()->sole()->status->value)->toBe('active')
        ->and($credit->fresh()->getAttributes())->toBe($before);
    $this->getJson('/users/me', authHeader($credit->owner))->assertOk()->assertJsonPath('data.id_verification_approved', true);
    $this->assertDatabaseCount('identity_verification_credits', 1);
    $this->assertDatabaseCount('identity_verification_credit_events', 0);
    $this->assertDatabaseCount('identity_store_purchases', 0);
    Http::assertSentCount(2);
});

it('rolls recovery back when the existing provider reference cannot be authenticated', function (array $changes, int $status): void {
    $credit = legacyRecoveryCredit();
    legacyRecoveryResponse($credit, $changes, $status);
    $this->postJson('/users/identity-verification/'.$credit->uuid.'/refresh', [], authHeader($credit->owner))->assertStatus(502);
    $this->assertDatabaseCount('identity_verification_attempts', 0);
    $this->assertDatabaseCount('identity_verification_bindings', 0);
    $this->assertDatabaseCount('identity_verification_status_changes', 0);
    expect($credit->fresh()->status)->toBe('approved');
})->with([
    'wrong session' => [['session_id' => 'another-session'], 200],
    'wrong owner correlation' => [['vendor_data' => 'another-attempt'], 200],
    'wrong workflow' => [['workflow_id' => 'another-workflow'], 200],
    'sandbox evidence' => [['environment' => 'sandbox'], 200],
    'unavailable provider' => [[], 503],
]);

it('does not grant a badge for missing mismatched or withdrawn evidence', function (array $changes): void {
    $credit = legacyRecoveryCredit();
    legacyRecoveryResponse($credit, $changes);
    $this->postJson('/users/identity-verification/'.$credit->uuid.'/refresh', [], authHeader($credit->owner))
        ->assertOk()->assertJsonPath('data.account_approved', false);
    $this->getJson('/users/me', authHeader($credit->owner))->assertOk()->assertJsonPath('data.id_verification_approved', false);
    expect(IdentityVerificationBinding::query()->sole()->status->value)->not->toBe('active');
})->with([
    'missing identity' => [['id_verifications' => []]],
    'different identity' => [['id_verifications' => [['node_id' => 'synthetic-document', 'status' => 'Approved',
        'first_name' => 'Other', 'last_name' => 'Example', 'date_of_birth' => '1990-04-12']]]],
    'withdrawn' => [['status' => 'Declined']],
]);

it('never fabricates correlation when older records lack the original attempt reference', function (): void {
    $credit = legacyRecoveryCredit(attributes: ['attempt_uuid' => null]);
    $this->getJson('/users/identity-verification', authHeader($credit->owner))->assertOk()
        ->assertJsonPath('data.account_verification.state', 'review_required')
        ->assertJsonPath('data.account_verification.refresh_credit', null);
    $this->postJson('/users/identity-verification/'.$credit->uuid.'/refresh', [], authHeader($credit->owner))->assertConflict();
    $this->assertDatabaseCount('identity_verification_attempts', 0);
    Http::assertNothingSent();
});

it('does not recover another account credit or a pending deletion account', function (): void {
    $credit = legacyRecoveryCredit();
    $this->postJson('/users/identity-verification/'.$credit->uuid.'/refresh', [], authHeader(User::factory()->create()))->assertNotFound();
    $credit->owner->forceFill(['deletion_requested_at' => now(), 'deletion_scheduled_for' => now()->addDays(15)])->save();
    Sanctum::actingAs($credit->owner->fresh());
    $this->postJson('/users/identity-verification/'.$credit->uuid.'/refresh', [], authHeader($credit->owner->fresh()))->assertForbidden();
    $this->assertDatabaseCount('identity_verification_attempts', 0);
    Http::assertNothingSent();
});

it('does not let a late import of an older approval replace a newer verification', function (): void {
    $legacy = legacyRecoveryCredit();
    $newer = legacyRecoveryCredit($legacy->owner, ['created_at' => now()->subDay(), 'consented_at' => now()->subDay()]);
    $attempt = IdentityVerificationAttempt::query()->create([
        'uuid' => $newer->attempt_uuid, 'user_id' => $newer->owner_id, 'credit_id' => $newer->id,
        'provider_session_id' => $newer->provider_session_id, 'workflow_id' => config('identity-verification.didit.workflow'),
        'provider_status' => 'Approved', 'approved_at' => now(), 'last_synced_at' => now(), 'created_at' => $newer->consented_at,
    ]);
    IdentityEligibilityFixture::observe($attempt);
    IdentityEligibilityFixture::bind($attempt);
    legacyRecoveryResponse($legacy);
    $this->postJson('/users/identity-verification/'.$legacy->uuid.'/refresh', [], authHeader($legacy->owner))->assertOk();
    expect(IdentityVerificationBinding::query()->sole()->attempt_id)->toBe($attempt->id);
});
