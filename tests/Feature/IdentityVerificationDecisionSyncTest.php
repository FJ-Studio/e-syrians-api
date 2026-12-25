<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Str;
use App\Models\DiditWebhookEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use App\Services\DiditWebhookProcessor;
use Illuminate\Database\QueryException;
use App\Models\IdentityVerificationCredit;
use App\Models\IdentityVerificationAttempt;
use App\Models\IdentityVerificationBinding;
use App\Services\IdentityVerificationService;
use App\Services\IdentityVerificationDecisionSync;
use Symfony\Component\HttpKernel\Exception\HttpException;

const DECISION_SYNC_WORKFLOW = '22222222-3333-4444-8555-666666666666';
const DECISION_SYNC_APP = '11111111-2222-4333-8444-555555555555';

beforeEach(function (): void {
    $this->freezeSecond();
    Http::preventStrayRequests();
    config([
        'identity-verification.enabled' => true,
        'identity-verification.didit.key' => 'synthetic-live-key',
        'identity-verification.didit.workflow' => DECISION_SYNC_WORKFLOW,
        'identity-verification.didit.application_id' => DECISION_SYNC_APP,
    ]);
});

function decisionSyncAttempt(string $creditStatus = 'pending', array $attributes = []): IdentityVerificationAttempt
{
    $user = User::factory()->create(['verified_at' => null]);
    $credit = IdentityVerificationCredit::query()->forceCreate([
        'uuid' => (string) Str::uuid(), 'owner_id' => $user->id,
        'source' => IdentityVerificationCredit::SOURCE_PURCHASE, 'status' => $creditStatus,
        'attempt_uuid' => (string) Str::uuid(), 'provider_session_id' => (string) Str::uuid(),
        'provider_url' => 'https://verify.didit.me/session/synthetic', 'consented_at' => now(),
    ]);

    return IdentityVerificationAttempt::query()->create([
        'uuid' => $credit->attempt_uuid, 'user_id' => $user->id, 'credit_id' => $credit->id,
        'provider_session_id' => $credit->provider_session_id,
        'workflow_id' => DECISION_SYNC_WORKFLOW, 'application_id' => DECISION_SYNC_APP,
        ...$attributes,
    ])->fresh();
}

function decisionSyncResponse(IdentityVerificationAttempt $attempt, string $status = 'Approved', array $changes = [], int $httpStatus = 200): void
{
    $registered = app()->bound('decision-sync-fixture');
    app()->instance('decision-sync-fixture', [
        'body' => [
            'session_id' => $attempt->provider_session_id, 'vendor_data' => $attempt->uuid,
            'session_kind' => 'user', 'environment' => 'live', 'workflow_id' => $attempt->workflow_id,
            'status' => $status, 'session_url' => 'https://verify.didit.me/session/synthetic',
            'id_verifications' => [['full_name' => 'PRIVATE VERIFIED NAME', 'document_number' => 'PRIVATE DOCUMENT']],
            ...$changes,
        ], 'status' => $httpStatus,
    ]);
    if ($registered) {
        return;
    }
    Http::fake(['https://verification.didit.me/v3/session/*/decision/' => static function () {
        expect(DB::transactionLevel())->toBeGreaterThan(0);
        $fixture = resolve('decision-sync-fixture');

        return Http::response($fixture['body'], $fixture['status']);
    }]);
}

function decisionSyncEvent(IdentityVerificationAttempt $attempt, int $ageSeconds = 1): DiditWebhookEvent
{
    return DiditWebhookEvent::query()->create([
        'event_id' => (string) Str::uuid(), 'attempt_id' => $attempt->id,
        'session_id' => $attempt->provider_session_id, 'application_id' => DECISION_SYNC_APP,
        'event_type' => 'status.updated', 'announced_status' => 'Declined',
        'provider_updated_at' => now()->subSeconds($ageSeconds), 'received_at' => now(),
    ]);
}

it('shares authenticated status-only observation across manual and future reconciliation callers', function (string $source): void {
    $attempt = decisionSyncAttempt();
    $binding = IdentityVerificationBinding::query()->create(['user_id' => $attempt->user_id, 'attempt_id' => $attempt->id]);
    $bindingBefore = $binding->fresh()->getAttributes();
    $creditBefore = $attempt->credit->getAttributes();
    $profileBefore = $attempt->user->getAttributes();
    decisionSyncResponse($attempt);

    expect(resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, $source))->toBe('Approved');
    $fresh = $attempt->fresh();
    expect($fresh->provider_status)->toBe('Approved')
        ->and($fresh->last_synced_at->equalTo(now()))->toBeTrue()
        ->and($fresh->provider_updated_at)->toBeNull()
        ->and($fresh->approved_at->equalTo(now()))->toBeTrue()
        ->and($fresh->verified_identity)->toBeNull()
        ->and($fresh->provider_expires_at)->toBeNull()
        ->and($fresh->document_expires_on)->toBeNull()
        ->and($fresh->credit->getAttributes())->toBe($creditBefore)
        ->and($fresh->user->getAttributes())->toBe($profileBefore)
        ->and($binding->fresh()->getAttributes())->toBe($bindingBefore);
    expect($fresh->statusChanges()->sole()->source)->toBe($source)
        ->and($fresh->statusChanges()->sole()->provider_updated_at)->toBeNull();
    $this->assertDatabaseCount('identity_verification_credit_events', 0);
    expect(json_encode($fresh->getAttributes()))->not->toContain('PRIVATE VERIFIED NAME', 'PRIVATE DOCUMENT');
    Http::assertSentCount(1);
})->with(['manual_refresh', 'reconciliation']);

it('preserves existing pending wallet transitions while atomically recording manual observations', function (string $initial, string $raw, string $expected): void {
    $attempt = decisionSyncAttempt($initial);
    decisionSyncResponse($attempt, $raw);
    $this->postJson('/users/identity-verification/'.$attempt->credit->uuid.'/refresh', [], authHeader($attempt->user))
        ->assertOk()->assertJsonPath('data.credits.0.status', $expected)->assertDontSee('PRIVATE VERIFIED NAME');

    expect($attempt->fresh()->provider_status)->toBe($raw)
        ->and($attempt->statusChanges()->sole()->source)->toBe('manual_refresh')
        ->and($attempt->credit->fresh()->provider_session_id)->toBe($attempt->provider_session_id)
        ->and($attempt->credit->fresh()->provider_url)->toBe(in_array($expected, ['pending', 'in_review'], true)
            ? 'https://verify.didit.me/session/synthetic' : null);
    $this->assertDatabaseCount('identity_verification_credit_events', 0);
    Http::assertSentCount(1);
})->with([
    ['pending', 'Approved', 'approved'], ['in_review', 'Declined', 'declined'],
    ['pending', 'In Review', 'in_review'], ['pending', 'Resubmitted', 'pending'],
    ['pending', 'Expired', 'expired'], ['in_review', 'Kyc Expired', 'expired'], ['pending', 'Abandoned', 'expired'],
]);

it('refreshes decided and revoked attempts without changing their credits badges or matching', function (string $initial, string $raw): void {
    $attempt = decisionSyncAttempt($initial, ['provider_status' => 'Approved', 'approved_at' => now()->subDay()]);
    $binding = IdentityVerificationBinding::query()->create(['user_id' => $attempt->user_id, 'attempt_id' => $attempt->id]);
    $creditBefore = $attempt->credit->getAttributes();
    $bindingBefore = $binding->fresh()->getAttributes();
    $approvedAt = $attempt->approved_at;
    decisionSyncResponse($attempt, $raw);
    $headers = authHeader($attempt->user);
    $this->postJson('/users/identity-verification/'.$attempt->credit->uuid.'/refresh', [], $headers)->assertOk()
        ->assertJsonPath('data.account_approved', $initial === 'approved')
        ->assertJsonPath('data.credits.0.status', $initial);
    $this->getJson('/users/me', $headers)->assertOk()
        ->assertJsonPath('data.id_verification_approved', $initial === 'approved')
        ->assertJsonPath('data.verification_badge', $initial === 'approved' ? 'identity' : null);
    expect($attempt->fresh()->provider_status)->toBe($raw)
        ->and($attempt->fresh()->approved_at->equalTo($approvedAt))->toBeTrue()
        ->and($attempt->credit->fresh()->getAttributes())->toBe($creditBefore)
        ->and($binding->fresh()->getAttributes())->toBe($bindingBefore)
        ->and($attempt->fresh()->verified_identity)->toBeNull()
        ->and($attempt->user->fresh()->verified_at)->toBeNull();
    Http::assertSentCount(1);
})->with([
    ['approved', 'Declined'], ['approved', 'Kyc Expired'], ['declined', 'Approved'],
    ['expired', 'Approved'], ['revoked', 'Approved'],
]);

it('updates freshness without duplicating history for unchanged decisions across all entry points', function (): void {
    $attempt = decisionSyncAttempt('approved');
    decisionSyncResponse($attempt);
    $sync = resolve(IdentityVerificationDecisionSync::class);
    $sync->sync($attempt->id, 'reconciliation');
    $approvedAt = $attempt->fresh()->approved_at;
    $this->travel(10)->minutes();
    resolve(IdentityVerificationService::class)->refresh($attempt->user, $attempt->credit->uuid);
    $event = decisionSyncEvent($attempt);
    resolve(DiditWebhookProcessor::class)->process($event->id);
    resolve(DiditWebhookProcessor::class)->process($event->id);
    $this->travel(10)->minutes();
    resolve(DiditWebhookProcessor::class)->process(decisionSyncEvent($attempt)->id);
    expect($attempt->statusChanges()->count())->toBe(1)
        ->and($attempt->fresh()->last_synced_at->equalTo(now()))->toBeTrue()
        ->and($attempt->fresh()->approved_at->equalTo($approvedAt))->toBeTrue()
        ->and($event->fresh()->status)->toBe('processed');
    Http::assertSentCount(4);
});

it('preserves event watermarks during polling and ignores older deliveries without fetching', function (): void {
    $attempt = decisionSyncAttempt('approved');
    decisionSyncResponse($attempt, 'Approved');
    $event = decisionSyncEvent($attempt);
    resolve(DiditWebhookProcessor::class)->process($event->id);
    $this->travel(10)->minutes();
    decisionSyncResponse($attempt, 'Declined');
    resolve(IdentityVerificationService::class)->refresh($attempt->user, $attempt->credit->uuid);
    expect($attempt->fresh()->provider_updated_at->equalTo($event->provider_updated_at))->toBeTrue()
        ->and($attempt->statusChanges()->reorder('id', 'desc')->first()->provider_updated_at)->toBeNull();
    $old = decisionSyncEvent($attempt, 3600);
    resolve(DiditWebhookProcessor::class)->process($old->id);
    expect($old->fresh()->status)->toBe('ignored')->and($attempt->fresh()->provider_status)->toBe('Declined');
    // A newer event re-fetches current state; its announced Declined is not the decision.
    decisionSyncResponse($attempt, 'Approved');
    resolve(DiditWebhookProcessor::class)->process(decisionSyncEvent($attempt)->id);
    expect($attempt->fresh()->provider_status)->toBe('Approved')
        ->and($attempt->statusChanges()->count())->toBe(3);
    Http::assertSentCount(3);
});

it('retains first approval across withdrawal and reapproval without projecting either to the wallet', function (): void {
    $attempt = decisionSyncAttempt();
    $sync = resolve(IdentityVerificationDecisionSync::class);
    foreach (['Approved', 'Declined', 'Approved'] as $status) {
        decisionSyncResponse($attempt, $status);
        $sync->sync($attempt->id, 'reconciliation');
        $this->travel(5)->minutes();
    }
    $history = $attempt->statusChanges()->get();
    expect($history->pluck('provider_status')->all())->toBe(['Approved', 'Declined', 'Approved'])
        ->and($attempt->fresh()->approved_at->equalTo($history->first()->observed_at))->toBeTrue()
        ->and($attempt->credit->fresh()->status)->toBe('pending');
    Http::assertSentCount(3);
});

it('does not mutate observations or wallets on invalid or unavailable manual decision responses', function (array $changes, int $status): void {
    $attempt = decisionSyncAttempt('in_review');
    decisionSyncResponse($attempt, 'Approved', $changes, $status);
    $before = $attempt->getAttributes();
    $creditBefore = $attempt->credit->getAttributes();
    $this->postJson('/users/identity-verification/'.$attempt->credit->uuid.'/refresh', [], authHeader($attempt->user))->assertStatus(502);
    expect($attempt->fresh()->getAttributes())->toBe($before)
        ->and($attempt->credit->fresh()->getAttributes())->toBe($creditBefore);
    $this->assertDatabaseCount('identity_verification_status_changes', 0);
})->with([
    'outage' => [[], 503], 'rate limit' => [[], 429], 'missing' => [[], 404],
    'wrong session' => [['session_id' => (string) Str::uuid()], 200],
    'wrong account' => [['vendor_data' => (string) Str::uuid()], 200],
    'wrong workflow' => [['workflow_id' => (string) Str::uuid()], 200],
    'sandbox' => [['environment' => 'sandbox'], 200], 'business' => [['session_kind' => 'business'], 200],
    'missing status' => [['status' => null], 200],
]);

it('keeps the last confirmed observation on a connection failure', function (): void {
    $attempt = decisionSyncAttempt('approved', ['provider_status' => 'Approved', 'last_synced_at' => now()->subHour()]);
    Http::fake(['https://verification.didit.me/v3/session/*/decision/' => Http::failedConnection()]);
    $before = $attempt->getAttributes();
    expect(fn () => resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, 'reconciliation'))->toThrow(HttpException::class);
    expect($attempt->fresh()->getAttributes())->toBe($before)->and($attempt->credit->fresh()->status)->toBe('approved');
    $this->assertDatabaseCount('identity_verification_status_changes', 0);
});

it('rolls back both history and manual wallet changes when either write fails', function (string $table): void {
    if (DB::getDriverName() !== 'sqlite') {
        $this->markTestSkipped('This failure-injection trigger is SQLite-specific.');
    }
    $attempt = decisionSyncAttempt();
    decisionSyncResponse($attempt);
    $operation = $table === 'identity_verification_credits' ? 'UPDATE' : 'INSERT';
    DB::statement("CREATE TRIGGER fail_decision_sync BEFORE {$operation} ON {$table} BEGIN SELECT RAISE(ABORT, 'synthetic failure'); END");
    $service = resolve(IdentityVerificationService::class);
    expect(fn () => $service->refresh($attempt->user, $attempt->credit->uuid))->toThrow(QueryException::class);
    expect($attempt->fresh()->provider_status)->toBeNull()
        ->and($attempt->fresh()->last_synced_at)->toBeNull()
        ->and($attempt->fresh()->approved_at)->toBeNull()
        ->and($attempt->credit->fresh()->status)->toBe('pending');
    $this->assertDatabaseCount('identity_verification_status_changes', 0);
    DB::statement('DROP TRIGGER fail_decision_sync');
    $service->refresh($attempt->user, $attempt->credit->uuid);
    expect($attempt->fresh()->provider_status)->toBe('Approved')
        ->and($attempt->credit->fresh()->status)->toBe('approved');
    $this->assertDatabaseCount('identity_verification_status_changes', 1);
})->with(['identity_verification_status_changes', 'identity_verification_credits']);

it('never observes pending soft-deleted or permanently deleted accounts', function (string $state): void {
    $attempt = decisionSyncAttempt();
    $user = $attempt->user;
    match ($state) {
        'permanent' => $user->forceDelete(), 'soft' => $user->delete(),
        default => $user->forceFill(['deletion_requested_at' => now(), 'deletion_scheduled_for' => now()->addDays(15)])->save(),
    };
    expect(resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, 'reconciliation'))->toBeNull();
    $this->assertDatabaseCount('identity_verification_status_changes', 0);
    Http::assertNothingSent();
})->with(['pending', 'soft', 'permanent']);

it('rejects manual refresh of another account credit without making a provider request', function (): void {
    $attempt = decisionSyncAttempt();
    $this->postJson('/users/identity-verification/'.$attempt->credit->uuid.'/refresh', [], authHeader(User::factory()->create()))->assertNotFound();
    Http::assertNothingSent();
});

it('skips mismatched credit references instead of adopting another session', function (string $field): void {
    $attempt = decisionSyncAttempt();
    $attempt->credit->forceFill([$field => (string) Str::uuid()])->save();
    expect(resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, 'reconciliation'))->toBeNull();
    Http::assertNothingSent();
})->with(['attempt_uuid', 'provider_session_id']);

it('uses the workflow pinned to the attempt rather than mutable current configuration', function (): void {
    $attempt = decisionSyncAttempt();
    decisionSyncResponse($attempt);
    config(['identity-verification.didit.workflow' => (string) Str::uuid()]);
    expect(resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, 'reconciliation'))->toBe('Approved');
    Http::assertSentCount(1);
});

it('records future raw statuses without interpreting them as approval or expiry', function (): void {
    $attempt = decisionSyncAttempt();
    decisionSyncResponse($attempt, 'Future Provider Status');
    resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, 'reconciliation');
    expect($attempt->fresh()->provider_status)->toBe('Future Provider Status')
        ->and($attempt->fresh()->approved_at)->toBeNull()
        ->and($attempt->credit->fresh()->status)->toBe('pending');
});

it('does not consume another attempt inbox row or accept an invalid sync source', function (): void {
    $attempt = decisionSyncAttempt();
    $other = decisionSyncAttempt();
    $event = decisionSyncEvent($other);
    $sync = resolve(IdentityVerificationDecisionSync::class);
    expect($sync->sync($attempt->id, 'webhook', $event->id))->toBeNull()
        ->and($event->fresh()->processed_at)->toBeNull();
    expect(fn () => $sync->sync($attempt->id, 'webhook'))->toThrow(InvalidArgumentException::class);
    expect(fn () => $sync->sync($attempt->id, 'manual_refresh', $event->id))->toThrow(InvalidArgumentException::class);
    expect(fn () => $sync->sync($attempt->id, 'legacy_import'))->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();
});

it('keeps legacy manual refresh working without manufacturing attempt records', function (string $initial): void {
    $attempt = decisionSyncAttempt($initial);
    $credit = $attempt->credit;
    decisionSyncResponse($attempt);
    $attempt->delete();
    resolve(IdentityVerificationService::class)->refresh($attempt->user, $credit->uuid);
    expect($credit->fresh()->status)->toBe($initial === 'pending' ? 'approved' : $initial);
    $this->assertDatabaseCount('identity_verification_attempts', 0);
    $this->assertDatabaseCount('identity_verification_status_changes', 0);
    Http::assertSentCount($initial === 'pending' ? 1 : 0);
})->with(['pending', 'approved']);
