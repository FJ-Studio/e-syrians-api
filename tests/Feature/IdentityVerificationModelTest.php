<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Database\QueryException;
use App\Models\IdentityVerificationCredit;
use App\Models\IdentityVerificationAttempt;
use App\Models\IdentityVerificationBinding;
use App\Enums\IdentityVerificationMatchStatus;
use App\Enums\IdentityVerificationBindingStatus;

beforeEach(function (): void {
    $this->freezeSecond();
    Http::preventStrayRequests();
});

function verificationModelCredit(User $user, array $attributes = []): IdentityVerificationCredit
{
    return IdentityVerificationCredit::query()->forceCreate([
        'uuid' => (string) Str::uuid(),
        'owner_id' => $user->id,
        'source' => IdentityVerificationCredit::SOURCE_PURCHASE,
        ...$attributes,
    ]);
}

function verificationModelAttempt(User $user, array $attributes = []): IdentityVerificationAttempt
{
    return IdentityVerificationAttempt::query()->create([
        'user_id' => $user->id,
        'credit_id' => verificationModelCredit($user)->id,
        ...$attributes,
    ]);
}

it('stores multiple account attempts without consuming or mutating credits', function (): void {
    $user = User::factory()->create();
    $first = verificationModelAttempt($user);
    $second = verificationModelAttempt($user);

    expect($first->uuid)->not->toBe($second->uuid)
        ->and(Str::isUuid($first->uuid))->toBeTrue()
        ->and($user->identityVerificationAttempts()->count())->toBe(2)
        ->and($first->user->is($user))->toBeTrue()
        ->and($first->credit->status)->toBe('available')
        ->and($first->credit->attempt->is($first))->toBeTrue()
        ->and($first->provider_status)->toBeNull()
        ->and($first->environment)->toBe('live')
        ->and($user->identityVerificationBinding)->toBeNull();
    $this->assertDatabaseCount('identity_verification_credit_events', 0);
    Http::assertNothingSent();
});

it('keeps one attempt per credit so retries cannot spend the same credit twice', function (): void {
    $user = User::factory()->create();
    $first = verificationModelAttempt($user);

    expect(fn () => IdentityVerificationAttempt::query()->create([
        'user_id' => $user->id,
        'credit_id' => $first->credit_id,
    ]))->toThrow(QueryException::class);
});

it('rejects another account credit', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $credit = verificationModelCredit($other);

    expect(fn () => IdentityVerificationAttempt::query()->create([
        'user_id' => $user->id,
        'credit_id' => $credit->id,
    ]))->toThrow(LogicException::class, 'credit must belong');
    $this->assertDatabaseCount('identity_verification_attempts', 0);
});

it('rejects sandbox or other providers in the live verification model', function (array $attributes): void {
    $user = User::factory()->create();

    expect(fn () => verificationModelAttempt($user, $attributes))
        ->toThrow(LogicException::class, 'Didit live sessions');
})->with([
    'sandbox' => [['environment' => 'sandbox']],
    'unknown environment' => [['environment' => 'unknown']],
    'other provider' => [['provider' => 'other']],
]);

it('allows session references to be attached once but never reassigned', function (string $field): void {
    $user = User::factory()->create();
    $attempt = verificationModelAttempt($user);
    $reference = (string) Str::uuid();
    $attempt->update([$field => $reference]);
    expect($attempt->fresh()->getAttribute($field))->toBe($reference);

    expect(fn () => $attempt->update([$field => (string) Str::uuid()]))
        ->toThrow(LogicException::class, 'cannot be reassigned');
    expect(fn () => $attempt->fresh()->update([$field => null]))
        ->toThrow(LogicException::class, 'cannot be reassigned');
})->with(['provider_session_id', 'workflow_id', 'application_id']);

it('does not allow attempt ownership or its opaque identifier to change', function (string $field): void {
    $user = User::factory()->create();
    $attempt = verificationModelAttempt($user);
    $replacement = match ($field) {
        'uuid' => (string) Str::uuid(),
        'user_id' => User::factory()->create()->id,
        'credit_id' => verificationModelCredit($user)->id,
    };

    expect(fn () => $attempt->update([$field => $replacement]))->toThrow(LogicException::class);
})->with(['uuid', 'user_id', 'credit_id']);

it('enforces unique attempt and session identifiers', function (string $field): void {
    $user = User::factory()->create();
    $first = verificationModelAttempt($user, [$field => (string) Str::uuid()]);

    expect(fn () => verificationModelAttempt($user, [$field => $first->getAttribute($field)]))
        ->toThrow(QueryException::class);
})->with(['uuid', 'provider_session_id']);

it('encrypts minimal claims and hides claims and references including eager loaded relations', function (): void {
    $user = User::factory()->create();
    $claims = ['given_names' => 'اسم اختباري', 'family_name' => 'Synthetic Family', 'birth_date' => '1990-04-12'];
    $attempt = verificationModelAttempt($user, [
        'provider_session_id' => (string) Str::uuid(),
        'workflow_id' => (string) Str::uuid(),
        'application_id' => (string) Str::uuid(),
        'verified_identity' => $claims,
        'consented_at' => now(),
    ]);
    $ciphertext = DB::table('identity_verification_attempts')->where('id', $attempt->id)->value('verified_identity');

    expect($ciphertext)->not->toContain('Synthetic Family', '1990-04-12', 'اسم اختباري')
        ->and($attempt->fresh()->verified_identity)->toBe($claims);
    $serialized = $attempt->load('user', 'credit', 'statusChanges')->toArray();
    foreach (['uuid', 'user_id', 'credit_id', 'provider_session_id', 'workflow_id', 'application_id', 'verified_identity', 'consented_at', 'user', 'credit', 'status_changes'] as $field) {
        expect($serialized)->not->toHaveKey($field);
    }
});

it('rejects full reports and unapproved identity claims', function (array $claims): void {
    $user = User::factory()->create();

    expect(fn () => verificationModelAttempt($user, ['verified_identity' => $claims]))
        ->toThrow(LogicException::class, 'minimal verified identity claims');
})->with([
    'document number' => [['document_number' => 'synthetic-document']],
    'report' => [['decision' => ['id_verifications' => []]]],
    'biometrics' => [['face_image' => 'synthetic-image']],
    'invalid scalar' => [['given_names' => ['unexpected']]],
]);

it('preserves exact provider statuses and separate expiry dates without changing credit state', function (string $status): void {
    $user = User::factory()->create();
    $attempt = verificationModelAttempt($user, [
        'provider_status' => $status,
        'approved_at' => now()->subMonth(),
        'provider_updated_at' => now()->subMinute(),
        'last_synced_at' => now(),
        'provider_expires_at' => now()->addYear(),
        'document_expires_on' => '2030-06-15',
    ])->fresh();

    expect($attempt->provider_status)->toBe($status)
        ->and($attempt->approved_at->equalTo(now()->subMonth()))->toBeTrue()
        ->and($attempt->provider_updated_at->equalTo(now()->subMinute()))->toBeTrue()
        ->and($attempt->last_synced_at->equalTo(now()))->toBeTrue()
        ->and($attempt->provider_expires_at->equalTo(now()->addYear()))->toBeTrue()
        ->and($attempt->document_expires_on->toDateString())->toBe('2030-06-15')
        ->and($attempt->credit->status)->toBe('available');
})->with(['Approved', 'In Review', 'Declined', 'Expired', 'Abandoned', 'Kyc Expired', 'Future Provider Status']);

it('records repeated provider changes separately from the credit ledger in observation order', function (): void {
    $user = User::factory()->create();
    $attempt = verificationModelAttempt($user);
    foreach (['Approved', 'In Review', 'Approved', 'Kyc Expired'] as $index => $status) {
        $attempt->statusChanges()->create([
            'provider_status' => $status,
            'source' => 'manual_refresh',
            'provider_updated_at' => now()->subMinutes(5 - $index),
            'observed_at' => now()->addSeconds($index),
        ]);
    }

    expect($attempt->statusChanges()->pluck('provider_status')->all())
        ->toBe(['Approved', 'In Review', 'Approved', 'Kyc Expired'])
        ->and($attempt->statusChanges()->first()->attempt->is($attempt))->toBeTrue()
        ->and($attempt->fresh()->provider_status)->toBeNull();
    $this->assertDatabaseCount('identity_verification_credit_events', 0);
});

it('keeps status observations append-only', function (string $operation): void {
    $user = User::factory()->create();
    $change = verificationModelAttempt($user)->statusChanges()->create([
        'provider_status' => 'Approved', 'source' => 'manual_refresh', 'observed_at' => now(),
    ]);

    expect(fn () => $operation === 'update' ? $change->update(['provider_status' => 'Declined']) : $change->delete())
        ->toThrow(LogicException::class);
    expect($change->fresh()->provider_status)->toBe('Approved');
})->with(['update', 'delete']);

it('does not imply profile matching or activation from provider approval', function (): void {
    $user = User::factory()->create(['verified_at' => null]);
    $attempt = verificationModelAttempt($user, ['provider_status' => 'Approved']);
    $binding = $user->identityVerificationBinding()->create(['attempt_id' => $attempt->id])->fresh();

    expect($binding->status)->toBe(IdentityVerificationBindingStatus::Pending)
        ->and($binding->match_status)->toBe(IdentityVerificationMatchStatus::Unchecked)
        ->and($binding->matched_at)->toBeNull()
        ->and($binding->valid_until)->toBeNull()
        ->and($binding->matching_policy_version)->toBeNull()
        ->and($binding->profile_fingerprint)->toBeNull()
        ->and($user->fresh()->verified_at)->toBeNull();
    $this->getJson('/users/me', authHeader($user))->assertOk()
        ->assertJsonPath('data.id_verification_approved', false);
});

it('keeps the current binding independent from updates to old attempts', function (): void {
    $user = User::factory()->create();
    $old = verificationModelAttempt($user, ['provider_status' => 'Approved']);
    $current = verificationModelAttempt($user, ['provider_status' => 'In Review']);
    $binding = $user->identityVerificationBinding()->create([
        'attempt_id' => $old->id,
        'status' => IdentityVerificationBindingStatus::Revoked,
        'match_status' => IdentityVerificationMatchStatus::NeedsReview,
        'reason_code' => 'provider_decision_changed',
    ]);
    $binding->update(['attempt_id' => $current->id]);
    $old->update(['provider_status' => 'Kyc Expired']);
    $old->update(['provider_status' => 'Approved']);

    expect($binding->fresh()->attempt->is($current))->toBeTrue()
        ->and($binding->fresh()->status)->toBe(IdentityVerificationBindingStatus::Revoked)
        ->and($binding->fresh()->match_status)->toBe(IdentityVerificationMatchStatus::NeedsReview)
        ->and($binding->user->is($user))->toBeTrue()
        ->and($old->credit->status)->toBe('available');
});

it('allows only one current binding per account at database level', function (): void {
    $user = User::factory()->create();
    $first = verificationModelAttempt($user);
    $second = verificationModelAttempt($user);
    $user->identityVerificationBinding()->create(['attempt_id' => $first->id]);

    expect(fn () => $user->identityVerificationBinding()->create(['attempt_id' => $second->id]))
        ->toThrow(QueryException::class);
});

it('rejects a binding to another account attempt in the model and database', function (bool $bypassModel): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $attempt = verificationModelAttempt($other);
    $attributes = ['user_id' => $user->id, 'attempt_id' => $attempt->id];

    expect(fn () => $bypassModel
        ? DB::table('identity_verification_bindings')->insert($attributes)
        : IdentityVerificationBinding::query()->create($attributes))
        ->toThrow($bypassModel ? QueryException::class : LogicException::class);
})->with(['model' => [false], 'database' => [true]]);

it('cannot transfer a binding to a different account even with its own attempt', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $attempt = verificationModelAttempt($user);
    $otherAttempt = verificationModelAttempt($other);
    $binding = $user->identityVerificationBinding()->create(['attempt_id' => $attempt->id]);

    expect(fn () => $binding->update(['user_id' => $other->id, 'attempt_id' => $otherAttempt->id]))
        ->toThrow(LogicException::class, 'cannot be transferred');
});

it('casts binding evaluation fields but never serializes comparison fingerprints or account relations', function (): void {
    $user = User::factory()->create();
    $attempt = verificationModelAttempt($user);
    $binding = $user->identityVerificationBinding()->create([
        'attempt_id' => $attempt->id,
        'match_status' => IdentityVerificationMatchStatus::Matched,
        'matching_policy_version' => 1,
        'profile_fingerprint' => str_repeat('a', 64),
        'matched_at' => now(),
        'valid_until' => now()->addYear(),
        'last_evaluated_at' => now(),
    ])->fresh();

    expect($binding->matched_at->equalTo(now()))->toBeTrue()
        ->and($binding->valid_until->equalTo(now()->addYear()))->toBeTrue()
        ->and($binding->last_evaluated_at->equalTo(now()))->toBeTrue()
        ->and($binding->matching_policy_version)->toBe(1);
    $serialized = $binding->load('user', 'attempt')->toArray();
    foreach (['user_id', 'attempt_id', 'profile_fingerprint', 'matching_policy_version', 'reason_code', 'user', 'attempt'] as $field) {
        expect($serialized)->not->toHaveKey($field);
    }
});

it('retains records during soft deletion and erases them on permanent database deletion', function (): void {
    $user = User::factory()->create();
    $attempt = verificationModelAttempt($user, ['verified_identity' => ['given_names' => 'Synthetic Name']]);
    $user->identityVerificationBinding()->create(['attempt_id' => $attempt->id]);
    $attempt->statusChanges()->create([
        'provider_status' => 'Approved', 'source' => 'manual_refresh', 'observed_at' => now(),
    ]);

    $user->delete();
    $this->assertDatabaseHas('identity_verification_attempts', ['id' => $attempt->id]);
    $user->forceDelete();

    $this->assertDatabaseMissing('identity_verification_attempts', ['id' => $attempt->id]);
    $this->assertDatabaseMissing('identity_verification_status_changes', ['attempt_id' => $attempt->id]);
    $this->assertDatabaseMissing('identity_verification_bindings', ['user_id' => $user->id]);
    Http::assertNothingSent();
});

it('rolls the additive schema back and forward without rewriting historical approvals or badges', function (): void {
    $user = User::factory()->create(['verified_at' => null]);
    $session = (string) Str::uuid();
    $credit = verificationModelCredit($user, ['status' => 'approved', 'provider_session_id' => $session]);
    $migration = require database_path('migrations/2026_11_29_000001_create_identity_verification_model.php');
    $migration->down();
    $migration->up();

    expect($credit->fresh()->status)->toBe('approved')
        ->and($credit->fresh()->provider_session_id)->toBe($session)
        ->and($user->fresh()->identityVerificationBinding)->toBeNull();
    $this->assertDatabaseCount('identity_verification_attempts', 0);
    $this->assertDatabaseCount('identity_verification_status_changes', 0);
    $this->getJson('/users/me', authHeader($user))->assertOk()
        ->assertJsonPath('data.id_verification_approved', true)
        ->assertJsonPath('data.verification_badge', 'identity')
        ->assertJsonMissingPath('data.identity_verification_binding')
        ->assertJsonMissingPath('data.identity_verification_attempts');
    Http::assertNothingSent();
});
