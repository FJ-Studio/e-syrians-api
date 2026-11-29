<?php

declare(strict_types=1);

use Tests\TestCase;
use App\Models\User;
use Illuminate\Support\Str;
use App\Jobs\ProcessDiditWebhook;
use App\Models\DiditWebhookEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Illuminate\Support\Facades\Queue;
use App\Services\DiditWebhookProcessor;
use App\Services\DiditWebhookSignature;
use Illuminate\Contracts\Bus\Dispatcher;
use App\Models\IdentityVerificationCredit;
use App\Models\IdentityVerificationAttempt;
use App\Models\IdentityVerificationBinding;
use App\Services\IdentityVerificationService;
use App\Enums\IdentityVerificationBindingStatus;
use App\Contracts\AccountDeletionServiceContract;

const DIDIT_TEST_PATH = '/webhooks/didit/identity-verification';
const DIDIT_TEST_APP = '11111111-2222-4333-8444-555555555555';
const DIDIT_TEST_WORKFLOW = '22222222-3333-4444-8555-666666666666';
const DIDIT_TEST_SECRET = 'synthetic-didit-webhook-secret-not-a-real-credential';

beforeEach(function (): void {
    $this->freezeSecond();
    Http::preventStrayRequests();
    app()->instance('didit-test-real-queue', Queue::getFacadeRoot());
    Queue::fake([ProcessDiditWebhook::class]);
    config([
        'queue.default' => 'database',
        'identity-verification.enabled' => true,
        'identity-verification.didit.key' => 'synthetic-live-key',
        'identity-verification.didit.workflow' => DIDIT_TEST_WORKFLOW,
        'identity-verification.didit.application_id' => DIDIT_TEST_APP,
        'identity-verification.didit.webhooks_enabled' => true,
        'identity-verification.didit.webhook_secret' => DIDIT_TEST_SECRET,
        'identity-verification.didit.webhook_rate_limit' => 1200,
    ]);
});

function diditWebhookAttempt(array $attributes = [], ?User $user = null): IdentityVerificationAttempt
{
    $user ??= User::factory()->create(['verified_at' => null]);
    $credit = IdentityVerificationCredit::query()->forceCreate([
        'uuid' => (string) Str::uuid(), 'owner_id' => $user->id,
        'source' => IdentityVerificationCredit::SOURCE_PURCHASE,
        'status' => 'pending', 'attempt_uuid' => (string) Str::uuid(),
        'provider_session_id' => (string) Str::uuid(),
    ]);

    return IdentityVerificationAttempt::query()->create([
        'uuid' => $credit->attempt_uuid, 'user_id' => $user->id, 'credit_id' => $credit->id,
        'provider_session_id' => $credit->provider_session_id,
        'workflow_id' => DIDIT_TEST_WORKFLOW, 'application_id' => DIDIT_TEST_APP,
        ...$attributes,
    ]);
}

function diditWebhookPayload(IdentityVerificationAttempt $attempt, array $attributes = []): array
{
    return [
        'event_id' => (string) Str::uuid(), 'webhook_type' => 'status.updated',
        'timestamp' => now()->timestamp, 'created_at' => now()->subSecond()->timestamp,
        'session_id' => $attempt->provider_session_id, 'vendor_data' => $attempt->uuid,
        'application_id' => DIDIT_TEST_APP, 'workflow_id' => DIDIT_TEST_WORKFLOW,
        'environment' => 'live', 'status' => 'Approved',
        'decision' => ['session_kind' => 'user', 'full_report' => 'PRIVATE WEBHOOK REPORT'],
        ...$attributes,
    ];
}

function postDiditWebhook(TestCase $test, array $payload, array $headers = [], ?string $raw = null): TestResponse
{
    $raw ??= json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    return $test->call('POST', DIDIT_TEST_PATH, [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_TIMESTAMP' => (string) ($payload['timestamp'] ?? now()->timestamp),
        'HTTP_X_SIGNATURE' => hash_hmac('sha256', $raw, DIDIT_TEST_SECRET),
        ...$headers,
    ], $raw);
}

function fakeDiditDecision(IdentityVerificationAttempt $attempt, array $changes = [], int $httpStatus = 200): void
{
    app()->instance('didit-test-decision-response', [
        'body' => [
            'session_id' => $attempt->provider_session_id, 'vendor_data' => $attempt->uuid,
            'session_kind' => 'user', 'environment' => 'live', 'workflow_id' => $attempt->workflow_id,
            'status' => 'Approved', 'session_url' => 'https://verify.didit.me/session/synthetic',
            'id_verifications' => [['full_name' => 'PRIVATE API IDENTITY', 'document_number' => 'PRIVATE DOCUMENT']],
            ...$changes,
        ],
        'status' => $httpStatus,
    ]);
    Http::fake([
        'https://verification.didit.me/v3/session/*/decision/' => static function () {
            $fixture = resolve('didit-test-decision-response');

            return Http::response($fixture['body'], $fixture['status']);
        },
    ]);
}

function processDiditEvent(DiditWebhookEvent $event): void
{
    (new ProcessDiditWebhook($event->id))->handle(resolve(DiditWebhookProcessor::class));
}

it('accepts a signed unauthenticated delivery, stores only metadata and queues after persistence', function (): void {
    $attempt = diditWebhookAttempt();
    $payload = diditWebhookPayload($attempt);
    postDiditWebhook($this, $payload)->assertNoContent();

    $event = DiditWebhookEvent::query()->sole();
    expect($event->event_id)->toBe($payload['event_id'])
        ->and($event->attempt_id)->toBe($attempt->id)
        ->and($event->status)->toBe('pending')
        ->and($event->provider_updated_at->timestamp)->toBe($payload['created_at']);
    Queue::assertPushed(ProcessDiditWebhook::class, fn (ProcessDiditWebhook $job): bool => $job->eventId === $event->id);
    expect(json_encode(DB::table('didit_webhook_events')->first()))->not->toContain('PRIVATE WEBHOOK REPORT', 'decision', 'webhook_secret');
    expect($event->load('attempt')->toArray())->not->toHaveKeys(['event_id', 'attempt_id', 'session_id', 'attempt']);
    Http::assertNothingSent();
});

it('writes a real durable database job containing only its inbox identifier', function (): void {
    Queue::swap(resolve('didit-test-real-queue'));
    $attempt = diditWebhookAttempt();
    postDiditWebhook($this, diditWebhookPayload($attempt))->assertNoContent();

    $this->assertDatabaseCount('jobs', 1);
    $job = DB::table('jobs')->sole();
    expect($job->payload)->toContain('ProcessDiditWebhook', 'eventId')
        ->not->toContain('PRIVATE WEBHOOK REPORT', $attempt->uuid, $attempt->provider_session_id, DIDIT_TEST_SECRET);
    Http::assertNothingSent();
});

it('verifies V2 canonical JSON independently of key order, empty objects and Unicode', function (string $header): void {
    $this->travelTo(Date::createFromTimestampUTC(1806235200));
    $raw = '{"webhook_type":"unsupported","timestamp":1806235200,"metadata":{"url":"https://example.test/a","score":100.0,"name":"يوسف José","empty":{},"array":[2,1],"9":"nine","10":"ten"}}';
    // Literal canonical bytes from the provider contract, not the implementation under test.
    $canonical = '{"metadata":{"10":"ten","9":"nine","array":[2,1],"empty":{},"name":"يوسف José","score":100,"url":"https://example.test/a"},"timestamp":1806235200,"webhook_type":"unsupported"}';
    postDiditWebhook($this, ['timestamp' => 1806235200], [
        'HTTP_X_SIGNATURE' => '', $header => hash_hmac('sha256', $canonical, DIDIT_TEST_SECRET),
    ], $raw)->assertNoContent();
    Queue::assertNothingPushed();
})->with(['current' => ['HTTP_X_SIGNATURE_V2'], 'rotating secret' => ['HTTP_X_SIGNATURE_V2_PREVIOUS']]);

it('accepts the previous raw signature during destination secret rotation', function (): void {
    $attempt = diditWebhookAttempt();
    $payload = diditWebhookPayload($attempt);
    $raw = json_encode($payload, JSON_THROW_ON_ERROR);
    postDiditWebhook($this, $payload, [
        'HTTP_X_SIGNATURE' => '', 'HTTP_X_SIGNATURE_PREVIOUS' => hash_hmac('sha256', $raw, DIDIT_TEST_SECRET),
    ], $raw)->assertNoContent();
});

it('rejects missing, tampered and deprecated envelope-only signatures', function (string $case): void {
    $attempt = diditWebhookAttempt();
    $payload = diditWebhookPayload($attempt);
    $headers = ['HTTP_X_SIGNATURE' => $case === 'tampered' ? str_repeat('0', 64) : ''];
    if ($case === 'simple') {
        $headers['HTTP_X_SIGNATURE_SIMPLE'] = hash_hmac('sha256', implode(':', [
            $payload['timestamp'], $payload['session_id'], $payload['status'], $payload['webhook_type'],
        ]), DIDIT_TEST_SECRET);
    }
    postDiditWebhook($this, $payload, $headers)->assertUnauthorized();
    $this->assertDatabaseCount('didit_webhook_events', 0);
    Queue::assertNothingPushed();
})->with(['missing', 'tampered', 'simple']);

it('rejects stale or future signed timestamps and replay with a fresh unsigned header', function (int $offset, bool $replaceHeader): void {
    $payload = diditWebhookPayload(diditWebhookAttempt(), ['timestamp' => now()->addSeconds($offset)->timestamp]);
    postDiditWebhook($this, $payload, $replaceHeader ? ['HTTP_X_TIMESTAMP' => (string) now()->timestamp] : [])->assertUnauthorized();
    $this->assertDatabaseCount('didit_webhook_events', 0);
})->with(['stale' => [-301, false], 'future' => [301, false], 'fresh header replay' => [-301, true]]);

it('rejects a string dispatch timestamp even when its signature is valid', function (): void {
    $payload = diditWebhookPayload(diditWebhookAttempt(), ['timestamp' => (string) now()->timestamp]);
    postDiditWebhook($this, $payload)->assertUnauthorized();
});

it('fails closed for disabled or incomplete configuration and non-durable queues', function (array $configuration): void {
    config($configuration);
    postDiditWebhook($this, diditWebhookPayload(diditWebhookAttempt()))->assertStatus(503);
    $this->assertDatabaseCount('didit_webhook_events', 0);
    Queue::assertNothingPushed();
})->with([
    'disabled' => [['identity-verification.didit.webhooks_enabled' => false]],
    'missing secret' => [['identity-verification.didit.webhook_secret' => null]],
    'missing app' => [['identity-verification.didit.application_id' => null]],
    'missing live key' => [['identity-verification.didit.key' => null]],
    'sync queue' => [['queue.default' => 'sync']],
    'null queue' => [['queue.default' => 'null']],
]);

it('bounds the body and rejects invalid JSON or non-JSON content', function (string $case): void {
    $raw = match ($case) {
        'oversize' => str_repeat('x', DiditWebhookSignature::MAX_BYTES + 1),
        'malformed' => '{invalid',
        'array' => '[]',
        default => '{}',
    };
    $status = match ($case) {
        'oversize' => 413, 'content type' => 415, default => 400
    };
    postDiditWebhook($this, [], $case === 'content type' ? ['CONTENT_TYPE' => 'text/plain'] : [], $raw)->assertStatus($status);
    Queue::assertNothingPushed();
})->with(['oversize', 'malformed', 'array', 'content type']);

it('rejects wrong application environment workflow and session bindings', function (array $changes): void {
    $attempt = diditWebhookAttempt();
    postDiditWebhook($this, diditWebhookPayload($attempt, $changes))->assertStatus(400);
    $this->assertDatabaseCount('didit_webhook_events', 0);
    Http::assertNothingSent();
})->with([
    'sandbox' => [['environment' => 'sandbox']],
    'wrong app' => [['application_id' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee']],
    'wrong workflow' => [['workflow_id' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee']],
    'wrong session' => [['session_id' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee']],
    'KYB' => [['session_kind' => 'business']],
    'nested KYB' => [['decision' => ['session_kind' => 'business']]],
    'business reference' => [['business_session_id' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee']],
]);

it('accepts a workflow in the signed nested decision when the envelope omits it', function (): void {
    $attempt = diditWebhookAttempt();
    $payload = diditWebhookPayload($attempt, ['decision' => ['workflow_id' => DIDIT_TEST_WORKFLOW]]);
    unset($payload['workflow_id']);
    postDiditWebhook($this, $payload)->assertNoContent();
    $this->assertDatabaseCount('didit_webhook_events', 1);
});

it('does not correlate by email or adopt another account session', function (): void {
    $first = diditWebhookAttempt();
    $second = diditWebhookAttempt();
    postDiditWebhook($this, diditWebhookPayload($first, ['vendor_data' => $second->uuid]))->assertStatus(400);
    postDiditWebhook($this, diditWebhookPayload($first, ['vendor_data' => $first->user->email]))->assertUnprocessable();
    $this->assertDatabaseCount('didit_webhook_events', 0);
    Http::assertNothingSent();
});

it('ignores unknown attempts and signed console test deliveries without creating accounts', function (string $case): void {
    $payload = diditWebhookPayload(diditWebhookAttempt());
    $users = User::count();
    if ($case === 'unknown') {
        $payload['vendor_data'] = (string) Str::uuid();
    }
    postDiditWebhook($this, $payload, $case === 'test' ? ['HTTP_X_DIDIT_TEST_WEBHOOK' => 'true'] : [])->assertNoContent();
    expect(User::count())->toBe($users);
    $this->assertDatabaseCount('didit_webhook_events', 0);
    Queue::assertNothingPushed();
})->with(['unknown', 'test']);

it('deduplicates retry dispatch timestamps and rejects event identifiers reused for other attempts', function (): void {
    $attempt = diditWebhookAttempt();
    $payload = diditWebhookPayload($attempt);
    postDiditWebhook($this, $payload)->assertNoContent();
    $this->travel(5)->seconds();
    postDiditWebhook($this, [...$payload, 'timestamp' => now()->timestamp])->assertNoContent();
    $other = diditWebhookAttempt();
    postDiditWebhook($this, diditWebhookPayload($other, ['event_id' => $payload['event_id']]))->assertStatus(409);
    $this->assertDatabaseCount('didit_webhook_events', 1);
});

it('retains the inbox row and returns non-2xx when queue dispatch fails', function (): void {
    $dispatcher = resolve(Dispatcher::class);
    $this->mock(Dispatcher::class)->shouldReceive('dispatch')->once()->andThrow(new RuntimeException('PRIVATE QUEUE DETAILS'));
    $payload = diditWebhookPayload(diditWebhookAttempt());
    postDiditWebhook($this, $payload)->assertStatus(503)->assertDontSee('PRIVATE QUEUE DETAILS');
    expect(DiditWebhookEvent::query()->sole()->last_error_code)->toBe('queue_unavailable');
    app()->instance(Dispatcher::class, $dispatcher);
    postDiditWebhook($this, $payload)->assertNoContent();
    $this->assertDatabaseCount('didit_webhook_events', 1);
    Queue::assertPushed(ProcessDiditWebhook::class);
});

it('records only the authenticated current decision, once, without changing badges credits or bindings', function (): void {
    $attempt = diditWebhookAttempt();
    $binding = IdentityVerificationBinding::query()->create(['user_id' => $attempt->user_id, 'attempt_id' => $attempt->id]);
    $payload = diditWebhookPayload($attempt, ['status' => 'Declined']);
    postDiditWebhook($this, $payload)->assertNoContent();
    fakeDiditDecision($attempt);
    $event = DiditWebhookEvent::query()->sole();
    processDiditEvent($event);
    processDiditEvent($event);
    postDiditWebhook($this, $payload)->assertNoContent();

    expect($attempt->fresh()->provider_status)->toBe('Approved')
        ->and($attempt->fresh()->approved_at)->not->toBeNull()
        ->and($attempt->fresh()->verified_identity)->toBeNull()
        ->and($attempt->credit->fresh()->status)->toBe('pending')
        ->and($binding->fresh()->status)->toBe(IdentityVerificationBindingStatus::Pending)
        ->and($attempt->user->fresh()->verified_at)->toBeNull()
        ->and($attempt->user->approvedIdentityChecks()->exists())->toBeFalse();
    $this->assertDatabaseCount('identity_verification_status_changes', 1);
    $this->assertDatabaseCount('identity_verification_credit_events', 0);
    expect($event->fresh()->status)->toBe('processed');
    Queue::assertPushed(ProcessDiditWebhook::class, 1);
    Http::assertSentCount(1);
    expect(json_encode($attempt->fresh()->getAttributes()))->not->toContain('PRIVATE API IDENTITY', 'PRIVATE DOCUMENT');
});

it('observes data corrections even when the provider status stays approved', function (): void {
    $attempt = diditWebhookAttempt(['provider_status' => 'Approved']);
    fakeDiditDecision($attempt);
    postDiditWebhook($this, diditWebhookPayload($attempt, ['webhook_type' => 'data.updated']))->assertNoContent();
    processDiditEvent(DiditWebhookEvent::query()->sole());
    expect($attempt->fresh()->provider_status)->toBe('Approved')
        ->and($attempt->statusChanges()->count())->toBe(1)
        ->and($attempt->fresh()->verified_identity)->toBeNull();
    $this->assertDatabaseCount('identity_verification_bindings', 0);
});

it('does not overwrite a newer observation when an older delivery arrives later', function (): void {
    $attempt = diditWebhookAttempt();
    fakeDiditDecision($attempt, ['status' => 'Declined']);
    postDiditWebhook($this, diditWebhookPayload($attempt))->assertNoContent();
    processDiditEvent(DiditWebhookEvent::query()->sole());
    postDiditWebhook($this, diditWebhookPayload($attempt, ['created_at' => now()->subHour()->timestamp]))->assertNoContent();
    processDiditEvent(DiditWebhookEvent::query()->latest('id')->first());

    expect($attempt->fresh()->provider_status)->toBe('Declined')
        ->and(DiditWebhookEvent::query()->latest('id')->first()->status)->toBe('ignored');
    $this->assertDatabaseCount('identity_verification_status_changes', 1);
    Http::assertSentCount(1);
});

it('refetches equal-second events rather than trusting their announced status', function (): void {
    $attempt = diditWebhookAttempt();
    fakeDiditDecision($attempt, ['status' => 'Kyc Expired']);
    $payload = diditWebhookPayload($attempt);
    postDiditWebhook($this, $payload)->assertNoContent();
    processDiditEvent(DiditWebhookEvent::query()->sole());
    postDiditWebhook($this, [...$payload, 'event_id' => (string) Str::uuid()])->assertNoContent();
    processDiditEvent(DiditWebhookEvent::query()->latest('id')->first());
    expect($attempt->fresh()->provider_status)->toBe('Kyc Expired');
    Http::assertSentCount(2);
});

it('retries decision outages and mismatched decision responses without applying their data', function (array $changes, int $status): void {
    $attempt = diditWebhookAttempt();
    postDiditWebhook($this, diditWebhookPayload($attempt))->assertNoContent();
    fakeDiditDecision($attempt, $changes, $status);
    $event = DiditWebhookEvent::query()->sole();
    expect(fn () => processDiditEvent($event))->toThrow(RuntimeException::class, 'could not be recorded');
    expect($event->fresh()->processed_at)->toBeNull()
        ->and($event->fresh()->last_error_code)->toBe('decision_observation_failed')
        ->and($attempt->fresh()->provider_status)->toBeNull();
    $this->assertDatabaseCount('identity_verification_status_changes', 0);
    fakeDiditDecision($attempt);
    processDiditEvent($event);
    expect($event->fresh()->status)->toBe('processed');
})->with([
    'unavailable' => [[], 503], 'rate limit' => [[], 429], 'not found' => [[], 404],
    'sandbox decision' => [['environment' => 'sandbox'], 200],
    'wrong vendor' => [['vendor_data' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee'], 200],
    'wrong session' => [['session_id' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee'], 200],
    'wrong workflow' => [['workflow_id' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee'], 200],
    'wrong kind' => [['session_kind' => 'business'], 200],
    'missing status' => [['status' => null], 200],
]);

it('rolls back attempt updates when recording the observation fails', function (): void {
    if (DB::getDriverName() !== 'sqlite') {
        $this->markTestSkipped('This failure-injection trigger is SQLite-specific.');
    }
    $attempt = diditWebhookAttempt();
    postDiditWebhook($this, diditWebhookPayload($attempt))->assertNoContent();
    fakeDiditDecision($attempt);
    DB::statement("CREATE TRIGGER fail_didit_observation BEFORE INSERT ON identity_verification_status_changes BEGIN SELECT RAISE(ABORT, 'synthetic failure'); END");
    $event = DiditWebhookEvent::query()->sole();
    expect(fn () => processDiditEvent($event))->toThrow(RuntimeException::class);
    expect($attempt->fresh()->provider_status)->toBeNull()
        ->and($attempt->fresh()->last_synced_at)->toBeNull()
        ->and($event->fresh()->processed_at)->toBeNull();
    DB::statement('DROP TRIGGER fail_didit_observation');
    processDiditEvent($event);
    expect($event->fresh()->status)->toBe('processed');
});

it('records unknown future statuses without promoting credits or granting a badge', function (): void {
    $attempt = diditWebhookAttempt();
    fakeDiditDecision($attempt, ['status' => 'Future Provider Status']);
    postDiditWebhook($this, diditWebhookPayload($attempt))->assertNoContent();
    processDiditEvent(DiditWebhookEvent::query()->sole());
    expect($attempt->fresh()->provider_status)->toBe('Future Provider Status')
        ->and($attempt->credit->fresh()->status)->toBe('pending')
        ->and($attempt->user->approvedIdentityChecks()->exists())->toBeFalse();
});

it('never resurrects a refunded credit and continues observing when new sales are disabled', function (): void {
    $attempt = diditWebhookAttempt();
    $attempt->credit->forceFill(['status' => 'revoked'])->save();
    config(['identity-verification.enabled' => false]);
    fakeDiditDecision($attempt);
    postDiditWebhook($this, diditWebhookPayload($attempt))->assertNoContent();
    processDiditEvent(DiditWebhookEvent::query()->sole());
    expect($attempt->fresh()->provider_status)->toBe('Approved')
        ->and($attempt->credit->fresh()->status)->toBe('revoked')
        ->and($attempt->user->approvedIdentityChecks()->exists())->toBeFalse();
});

it('does not fetch or recreate data for deleted or pending-deletion accounts', function (string $state): void {
    $attempt = diditWebhookAttempt();
    $payload = diditWebhookPayload($attempt);
    postDiditWebhook($this, $payload)->assertNoContent();
    $event = DiditWebhookEvent::query()->sole();
    $user = $attempt->user;
    match ($state) {
        'permanent' => $user->forceDelete(),
        'soft' => $user->delete(),
        default => $user->forceFill(['deletion_requested_at' => now(), 'deletion_scheduled_for' => now()->addDays(15)])->save(),
    };
    processDiditEvent($event);
    postDiditWebhook($this, $payload)->assertNoContent();
    $this->assertDatabaseCount('identity_verification_status_changes', 0);
    if ($state === 'permanent') {
        $this->assertDatabaseCount('didit_webhook_events', 0);
        $this->assertDatabaseMissing('users', ['id' => $user->id]);
    } else {
        expect($event->fresh()->status)->toBe('ignored');
    }
    Http::assertNothingSent();
})->with(['permanent', 'soft', 'pending']);

it('recovers a reserved session only after validating the authenticated decision', function (): void {
    $attempt = diditWebhookAttempt(['provider_session_id' => null, 'session_creation_started_at' => now()]);
    $attempt->credit->forceFill(['status' => 'creating', 'provider_session_id' => null])->save();
    $session = (string) Str::uuid();
    fakeDiditDecision($attempt, ['session_id' => $session, 'status' => 'Not Started']);
    postDiditWebhook($this, diditWebhookPayload($attempt, ['session_id' => $session]))->assertNoContent();
    expect($attempt->fresh()->provider_session_id)->toBeNull();
    processDiditEvent(DiditWebhookEvent::query()->sole());
    expect($attempt->fresh()->provider_session_id)->toBe($session)
        ->and($attempt->credit->fresh()->provider_session_id)->toBe($session)
        ->and($attempt->credit->fresh()->status)->toBe('creating');
    $url = resolve(IdentityVerificationService::class)->start($attempt->user, $attempt->credit->uuid, 'en');
    expect($url)->toBe('https://verify.didit.me/session/synthetic');
    Http::assertSentCount(2);
});

it('records retry exhaustion without retaining exception text', function (): void {
    postDiditWebhook($this, diditWebhookPayload(diditWebhookAttempt()))->assertNoContent();
    $event = DiditWebhookEvent::query()->sole();
    (new ProcessDiditWebhook($event->id))->failed(new RuntimeException('PRIVATE PROVIDER REPORT'));
    expect($event->fresh()->last_error_code)->toBe('retries_exhausted')
        ->and($event->fresh()->processed_at)->toBeNull();
    expect(json_encode($event->fresh()->getAttributes()))->not->toContain('PRIVATE PROVIDER REPORT');
});

it('does not adopt a session for a record that was never reserved for creation', function (): void {
    $attempt = diditWebhookAttempt(['provider_session_id' => null]);
    postDiditWebhook($this, diditWebhookPayload($attempt, ['session_id' => (string) Str::uuid()]))->assertStatus(400);
    $this->assertDatabaseCount('didit_webhook_events', 0);
    Http::assertNothingSent();
});

it('uses the authenticated delivery application rather than mutable worker configuration', function (): void {
    $attempt = diditWebhookAttempt(['application_id' => null]);
    postDiditWebhook($this, diditWebhookPayload($attempt))->assertNoContent();
    config(['identity-verification.didit.application_id' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee']);
    fakeDiditDecision($attempt);
    processDiditEvent(DiditWebhookEvent::query()->sole());
    expect($attempt->fresh()->application_id)->toBe(DIDIT_TEST_APP);
});

it('does not open unsafe provider URLs while recovering a reservation', function (string $url): void {
    $attempt = diditWebhookAttempt(['provider_session_id' => null, 'session_creation_started_at' => now()]);
    $attempt->credit->forceFill(['status' => 'creating', 'provider_session_id' => null])->save();
    $session = (string) Str::uuid();
    fakeDiditDecision($attempt, ['session_id' => $session, 'session_url' => $url]);
    postDiditWebhook($this, diditWebhookPayload($attempt, ['session_id' => $session]))->assertNoContent();
    processDiditEvent(DiditWebhookEvent::query()->sole());
    expect($attempt->credit->fresh()->provider_url)->toBeNull()
        ->and($attempt->credit->fresh()->status)->toBe('creating');
})->with(['http://verify.didit.me/session/test', 'https://evil.example.test/session/test', 'https://user:pass@verify.didit.me/session/test']);

it('checks and erases inbox-only session references before deleting their account', function (string $case): void {
    $attempt = diditWebhookAttempt(['provider_session_id' => null, 'session_creation_started_at' => now()]);
    $attempt->credit->forceFill(['status' => 'creating', 'provider_session_id' => null])->save();
    $session = (string) Str::uuid();
    postDiditWebhook($this, diditWebhookPayload($attempt, ['session_id' => $session]))->assertNoContent();
    postDiditWebhook($this, diditWebhookPayload($attempt, ['session_id' => $session]))->assertNoContent();
    $event = DiditWebhookEvent::query()->first();
    $user = $attempt->user;
    $user->forceFill(['deletion_scheduled_for' => now()->subDay()])->save();
    config(['identity-verification.enabled' => false]);
    fakeDiditDecision($attempt, [
        'session_id' => $session,
        'vendor_data' => $case === 'wrong owner' ? (string) Str::uuid() : $attempt->uuid,
    ], match ($case) {
        'already erased' => 404, 'outage' => 503, default => 200
    });
    Http::fake(['https://verification.didit.me/v3/session/*/delete/' => Http::response([], 200)]);
    $service = resolve(AccountDeletionServiceContract::class);
    if (in_array($case, ['wrong owner', 'outage'], true)) {
        expect(fn () => $service->hardDeleteAccount($user))->toThrow(RuntimeException::class);
        expect($attempt->fresh())->not->toBeNull()->and($event->fresh())->not->toBeNull();
        Http::assertSentCount(1);
    } else {
        $service->hardDeleteAccount($user);
        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        $this->assertDatabaseCount('didit_webhook_events', 0);
        processDiditEvent($event);
        Http::assertSentCount($case === 'already erased' ? 1 : 2);
    }
})->with(['confirmed', 'wrong owner', 'outage', 'already erased']);

it('accepts legitimate webhook bursts above the old shared IP budget', function (): void {
    $attempt = diditWebhookAttempt();
    for ($index = 0; $index < 125; $index++) {
        postDiditWebhook($this, diditWebhookPayload($attempt))->assertNoContent();
    }
    $this->assertDatabaseCount('didit_webhook_events', 125);
    Queue::assertPushed(ProcessDiditWebhook::class, 125);
    Http::assertNothingSent();
});

it('returns retryable overload instead of losing excess webhook deliveries', function (): void {
    config(['identity-verification.didit.webhook_rate_limit' => 2]);
    $attempt = diditWebhookAttempt();
    postDiditWebhook($this, diditWebhookPayload($attempt))->assertNoContent();
    postDiditWebhook($this, diditWebhookPayload($attempt))->assertNoContent();
    $retry = diditWebhookPayload($attempt);
    $response = postDiditWebhook($this, $retry)->assertStatus(503)
        ->assertJsonPath('messages.0', 'didit_webhook_overloaded');
    expect((int) $response->headers->get('Retry-After'))->toBeGreaterThan(0);
    $this->assertDatabaseCount('didit_webhook_events', 2);
    $this->travel(61)->seconds();
    postDiditWebhook($this, [...$retry, 'timestamp' => now()->timestamp])->assertNoContent();
    $this->assertDatabaseCount('didit_webhook_events', 3);
    Queue::assertPushed(ProcessDiditWebhook::class, 3);
});

it('retains late create references during deletion grace without processing identity data', function (bool $softDeleted): void {
    $attempt = diditWebhookAttempt(['provider_session_id' => null, 'session_creation_started_at' => now()]);
    $attempt->credit->forceFill(['status' => 'creating', 'provider_session_id' => null])->save();
    $user = $attempt->user;
    if ($softDeleted) {
        $user->delete();
    } else {
        $user->forceFill(['deletion_requested_at' => now(), 'deletion_scheduled_for' => now()->addDays(15)])->save();
    }
    $session = (string) Str::uuid();
    postDiditWebhook($this, diditWebhookPayload($attempt, ['session_id' => $session]))->assertNoContent();
    $event = DiditWebhookEvent::query()->sole();
    expect($event->session_id)->toBe($session);
    processDiditEvent($event);
    expect($event->fresh()->status)->toBe('ignored')
        ->and($attempt->fresh()->provider_status)->toBeNull()
        ->and($attempt->fresh()->verified_identity)->toBeNull();
    $this->assertDatabaseCount('identity_verification_status_changes', 0);
    Http::assertNothingSent();

    $user->forceFill(['deletion_scheduled_for' => now()->subDay()])->save();
    fakeDiditDecision($attempt, ['session_id' => $session]);
    Http::fake(['https://verification.didit.me/v3/session/*/delete/' => Http::response([], 200)]);
    resolve(AccountDeletionServiceContract::class)->hardDeleteAccount($user);
    $this->assertDatabaseMissing('users', ['id' => $user->id]);
    $this->assertDatabaseCount('didit_webhook_events', 0);
    processDiditEvent($event);
    Http::assertSentCount(2);
})->with(['scheduled deletion' => [false], 'legacy soft deletion' => [true]]);
