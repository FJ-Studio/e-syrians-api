<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use App\Models\IdentityVerificationCredit;
use App\Models\IdentityVerificationAttempt;
use App\Services\IdentityVerificationService;
use App\Contracts\AccountDeletionServiceContract;

beforeEach(function (): void {
    $this->freezeSecond();
    Http::preventStrayRequests();
    config([
        'identity-verification.enabled' => true,
        'identity-verification.didit.key' => 'synthetic-live-key',
        'identity-verification.didit.workflow' => '22222222-3333-4444-8555-666666666666',
        'identity-verification.didit.application_id' => '11111111-2222-4333-8444-555555555555',
    ]);
});

function attemptFlowCredit(User $owner): IdentityVerificationCredit
{
    return IdentityVerificationCredit::query()->forceCreate([
        'uuid' => (string) Str::uuid(), 'owner_id' => $owner->id,
        'source' => IdentityVerificationCredit::SOURCE_PURCHASE,
    ]);
}

function attemptFlowProvider(string $session, string &$environment, bool $failDecision = false): void
{
    Http::fake([
        'https://verification.didit.me/v3/session/' => function (Request $request) use ($session) {
            $attempt = IdentityVerificationAttempt::query()->where('uuid', $request['vendor_data'])->sole();
            expect($attempt->session_creation_started_at)->not->toBeNull()
                ->and($attempt->credit->status)->toBe('creating');

            return Http::response([
                'session_id' => $session, 'session_kind' => 'user', 'vendor_data' => $attempt->uuid,
                'workflow_id' => $attempt->workflow_id, 'url' => 'https://verify.didit.me/session/synthetic',
            ]);
        },
        "https://verification.didit.me/v3/session/{$session}/decision/" => function () use ($session, &$environment, $failDecision) {
            $attempt = IdentityVerificationAttempt::query()->where('provider_session_id', $session)->sole();
            // These pointers must already be durable before environment validation.
            expect($attempt->credit->provider_session_id)->toBe($session);

            return Http::response([
                'session_id' => $session, 'session_kind' => 'user', 'vendor_data' => $attempt->uuid,
                'workflow_id' => $attempt->workflow_id, 'environment' => $environment, 'status' => 'Not Started',
            ], $failDecision ? 503 : 200);
        },
    ]);
}

it('atomically reserves a recipient attempt and reuses its session on repeated starts', function (): void {
    $user = User::factory()->create(['verified_at' => null]);
    $credit = attemptFlowCredit($user);
    Sanctum::actingAs($user);
    $session = (string) Str::uuid();
    $environment = 'live';
    attemptFlowProvider($session, $environment);
    $path = '/users/identity-verification/'.$credit->uuid.'/start';
    $this->postJson($path, ['consent' => true])->assertOk();
    $this->postJson($path, ['consent' => true])->assertOk();

    $attempt = IdentityVerificationAttempt::query()->sole();
    expect($attempt->uuid)->toBe($credit->fresh()->attempt_uuid)
        ->and($attempt->user_id)->toBe($user->id)
        ->and($attempt->consented_at->equalTo($credit->fresh()->consented_at))->toBeTrue()
        ->and($attempt->provider_session_id)->toBe($session)
        ->and($credit->fresh()->status)->toBe('pending')
        ->and($user->fresh()->verified_at)->toBeNull();
    $this->assertDatabaseCount('identity_verification_bindings', 0);
    $this->assertDatabaseCount('identity_verification_status_changes', 0);
    Http::assertSentCount(2);
});

it('retains references after a decision failure and retries validation without another create', function (): void {
    $user = User::factory()->create();
    $credit = attemptFlowCredit($user);
    $environment = 'sandbox';
    $session = (string) Str::uuid();
    attemptFlowProvider($session, $environment);
    Sanctum::actingAs($user);
    $path = '/users/identity-verification/'.$credit->uuid.'/start';
    $this->postJson($path, ['consent' => true])->assertStatus(502);
    expect($credit->fresh()->provider_session_id)->toBe($session)
        ->and($credit->fresh()->status)->toBe('creating');
    $environment = 'live';
    $this->postJson($path, ['consent' => true])->assertOk();
    $this->assertDatabaseCount('identity_verification_attempts', 1);
    Http::assertSentCount(3);
});

it('does not blindly create a second provider session after an ambiguous timeout', function (): void {
    $user = User::factory()->create();
    $credit = attemptFlowCredit($user);
    Http::fake(['https://verification.didit.me/v3/session/' => Http::failedConnection()]);
    Sanctum::actingAs($user);
    $path = '/users/identity-verification/'.$credit->uuid.'/start';
    $this->postJson($path, ['consent' => true])->assertStatus(502);
    $uuid = $credit->fresh()->attempt_uuid;
    $this->postJson($path, ['consent' => true])->assertStatus(503)
        ->assertJsonPath('messages.0', 'identity_verification_session_confirmation_pending');
    expect($credit->fresh()->attempt_uuid)->toBe($uuid)
        ->and($credit->fresh()->status)->toBe('creating');
    $this->assertDatabaseCount('identity_verification_attempts', 1);
    Http::assertSentCount(1);
});

it('requires consent and never reserves another account credit', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $credit = attemptFlowCredit($other);
    Sanctum::actingAs($user);
    $path = '/users/identity-verification/'.$credit->uuid.'/start';
    $this->postJson($path)->assertUnprocessable();
    $this->postJson($path, ['consent' => true])->assertNotFound();
    $this->assertDatabaseCount('identity_verification_attempts', 0);
    Http::assertNothingSent();
});

it('erases all distinct attempt and legacy session references before permanently deleting the account', function (bool $failure): void {
    $user = User::factory()->create(['deletion_scheduled_for' => now()->subDay()]);
    $credit = attemptFlowCredit($user);
    $legacy = (string) Str::uuid();
    $recorded = (string) Str::uuid();
    $credit->forceFill(['status' => 'creating', 'provider_session_id' => $legacy])->save();
    $attempt = IdentityVerificationAttempt::query()->create([
        'user_id' => $user->id, 'credit_id' => $credit->id, 'provider_session_id' => $recorded,
    ]);
    config(['identity-verification.enabled' => false]);
    Http::fake([
        "https://verification.didit.me/v3/session/{$legacy}/delete/" => Http::response([], 200),
        "https://verification.didit.me/v3/session/{$recorded}/delete/" => Http::response([], $failure ? 503 : 200),
    ]);
    $service = resolve(AccountDeletionServiceContract::class);
    if ($failure) {
        expect(fn () => $service->hardDeleteAccount($user))->toThrow(RuntimeException::class);
        expect(User::withTrashed()->find($user->id))->not->toBeNull()
            ->and($attempt->fresh()->provider_session_id)->toBe($recorded)
            ->and($credit->fresh()->provider_session_id)->toBe($legacy);
    } else {
        $service->hardDeleteAccount($user);
        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        $this->assertDatabaseMissing('identity_verification_attempts', ['id' => $attempt->id]);
    }
    Http::assertSentCount(2);
})->with(['success' => [false], 'retryable failure' => [true]]);

it('deduplicates privacy erasure for a session referenced by both credit and attempt', function (): void {
    $user = User::factory()->create();
    $credit = attemptFlowCredit($user);
    $session = (string) Str::uuid();
    $credit->forceFill(['provider_session_id' => $session])->save();
    IdentityVerificationAttempt::query()->create([
        'user_id' => $user->id, 'credit_id' => $credit->id, 'provider_session_id' => $session,
    ]);
    Http::fake(['https://verification.didit.me/v3/session/*/delete/' => Http::response([], 200)]);
    DB::transaction(fn () => resolve(IdentityVerificationService::class)->eraseSessions($user));
    Http::assertSentCount(1);
});
