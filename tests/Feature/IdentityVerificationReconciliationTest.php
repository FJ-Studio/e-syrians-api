<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Support\Sleep;
use App\Models\DiditWebhookEvent;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use App\Services\DiditDecisionBudget;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use App\Services\DiditWebhookProcessor;
use Illuminate\Support\Facades\Schedule;
use App\Exceptions\DiditDecisionDeferred;
use Illuminate\Database\Schema\Blueprint;
use App\Models\IdentityVerificationCredit;
use App\Jobs\ReconcileIdentityVerification;
use App\Models\IdentityVerificationAttempt;
use App\Models\IdentityVerificationBinding;
use App\Services\IdentityVerificationService;
use App\Services\IdentityVerificationDecisionSync;
use App\Services\IdentityVerificationReconciliation;

beforeEach(function (): void {
    $this->freezeSecond();
    Http::preventStrayRequests();
    Cache::flush();
    Queue::fake([ReconcileIdentityVerification::class]);
    config([
        'queue.default' => 'database', 'cache.default' => 'array',
        'identity-verification.enabled' => true,
        'identity-verification.didit.key' => 'synthetic-live-key',
        'identity-verification.didit.workflow' => '22222222-3333-4444-8555-666666666666',
        'identity-verification.didit.application_id' => '11111111-2222-4333-8444-555555555555',
        'identity-verification.reconciliation.enabled' => true,
        'identity-verification.reconciliation.cache_store' => 'array',
    ]);
});

function reconciliationAttempt(?string $status = 'Approved', ?User $user = null, array $attributes = []): IdentityVerificationAttempt
{
    $user ??= User::factory()->create(['verified_at' => null]);
    $credit = IdentityVerificationCredit::query()->forceCreate([
        'uuid' => (string) Str::uuid(), 'owner_id' => $user->id, 'source' => IdentityVerificationCredit::SOURCE_PURCHASE,
        'status' => $status === 'Approved' ? 'approved' : 'pending',
        'attempt_uuid' => (string) Str::uuid(), 'provider_session_id' => array_key_exists('provider_session_id', $attributes) ? $attributes['provider_session_id'] : (string) Str::uuid(),
    ]);

    return IdentityVerificationAttempt::query()->create([
        'uuid' => $credit->attempt_uuid, 'user_id' => $user->id, 'credit_id' => $credit->id,
        'provider_session_id' => $credit->provider_session_id, 'workflow_id' => config('identity-verification.didit.workflow'),
        'application_id' => config('identity-verification.didit.application_id'), 'provider_status' => $status,
        'approved_at' => $status === 'Approved' ? now()->subDay() : null,
        ...$attributes,
    ])->fresh();
}

function reconciliationResponse(IdentityVerificationAttempt $attempt, string $status = 'Approved', int $httpStatus = 200, array $changes = [], array $headers = []): void
{
    $registered = app()->bound('reconciliation-fixture');
    app()->instance('reconciliation-fixture', [
        'body' => [
            'session_id' => $attempt->provider_session_id, 'session_kind' => 'user', 'vendor_data' => $attempt->uuid,
            'workflow_id' => $attempt->workflow_id, 'environment' => 'live', 'status' => $status,
            'id_verifications' => [['full_name' => 'PRIVATE VERIFIED NAME', 'document_number' => 'PRIVATE DOCUMENT']],
            ...$changes,
        ], 'status' => $httpStatus, 'headers' => $headers,
    ]);
    if (! $registered) {
        Http::fake(['https://verification.didit.me/v3/session/*/decision/' => static function () {
            $fixture = resolve('reconciliation-fixture');

            return Http::response($fixture['body'], $fixture['status'], $fixture['headers']);
        }]);
    }
}

function reconciliationJob(IdentityVerificationAttempt $attempt): ReconcileIdentityVerification
{
    return Queue::pushed(ReconcileIdentityVerification::class)->last(static fn (ReconcileIdentityVerification $job): bool => $job->attemptId === $attempt->id);
}

function runReconciliation(ReconcileIdentityVerification $job): void
{
    $job->handle(resolve(IdentityVerificationReconciliation::class), resolve(IdentityVerificationDecisionSync::class));
}

function reconciliationInbox(IdentityVerificationAttempt $attempt, int $age = 1801, ?string $error = null): DiditWebhookEvent
{
    return DiditWebhookEvent::query()->create([
        'event_id' => (string) Str::uuid(), 'attempt_id' => $attempt->id,
        'session_id' => $attempt->provider_session_id ?? (string) Str::uuid(), 'application_id' => $attempt->application_id,
        'event_type' => 'status.updated', 'announced_status' => 'Approved',
        'provider_updated_at' => now()->subMinute(), 'received_at' => now()->subSeconds($age), 'last_error_code' => $error,
    ]);
}

it('does no work while disabled, including explicit and dry-run commands', function (): void {
    $attempt = reconciliationAttempt();
    $before = $attempt->getAttributes();
    config(['identity-verification.reconciliation.enabled' => false]);
    $this->artisan('identity:reconcile-verifications')->assertSuccessful();
    $this->artisan('identity:reconcile-verifications --dry-run')->assertSuccessful();
    expect(resolve(IdentityVerificationReconciliation::class)->dispatchDue())->toBe(['queued' => 0, 'failed' => 0])
        ->and($attempt->fresh()->getAttributes())->toBe($before);
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

it('fails closed for missing provider configuration, unsafe queues and non-shared cache', function (array $changes): void {
    $attempt = reconciliationAttempt();
    config($changes);
    $this->artisan('identity:reconcile-verifications')->assertFailed();
    expect(resolve(IdentityVerificationReconciliation::class)->dispatchDue())->toBe(['queued' => 0, 'failed' => 0])
        ->and($attempt->fresh()->reconciliation_lease_token)->toBeNull();
    Queue::assertNothingPushed();
    Http::assertNothingSent();
})->with([
    [['queue.default' => 'sync']], [['queue.default' => 'null']],
    [['identity-verification.didit.key' => null]],
    [['identity-verification.reconciliation.cache_store' => 'file']],
    [['identity-verification.reconciliation.cache_store' => 'missing-store']],
    [['identity-verification.reconciliation.cache_store' => null]],
    [['identity-verification.reconciliation.cache_store' => 'database']],
]);

it('previews without leases, queued jobs or outbound calls', function (): void {
    $attempt = reconciliationAttempt();
    $this->artisan('identity:reconcile-verifications --dry-run')->expectsOutput('Due attempts: 1. Preview only.')->assertSuccessful();
    expect($attempt->fresh()->reconciliation_lease_token)->toBeNull();
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

it('dispatches bounded durable leases without inline provider calls or duplicate sweeps', function (): void {
    config(['identity-verification.reconciliation.batch_size' => 2]);
    $first = reconciliationAttempt();
    reconciliationAttempt();
    reconciliationAttempt();
    $service = resolve(IdentityVerificationReconciliation::class);
    expect($service->dispatchDue())->toBe(['queued' => 2, 'failed' => 0])
        ->and($first->fresh()->reconciliation_lease_expires_at->isFuture())->toBeTrue();
    expect($service->dispatchDue())->toBe(['queued' => 1, 'failed' => 0]);
    expect($service->dispatchDue())->toBe(['queued' => 0, 'failed' => 0]);
    Queue::assertPushed(ReconcileIdentityVerification::class, 3);
    expect(reconciliationJob($first)->connection)->toBe('database');
    $payload = serialize(reconciliationJob($first));
    expect($payload)->not->toContain($first->uuid, $first->provider_session_id, $first->user->email, 'synthetic-live-key');
    Http::assertNothingSent();
});

it('uses the shared observer once and preserves badges bindings credits and profile data', function (): void {
    $attempt = reconciliationAttempt();
    $binding = IdentityVerificationBinding::query()->create(['user_id' => $attempt->user_id, 'attempt_id' => $attempt->id])->fresh();
    $credit = $attempt->credit->getAttributes();
    $user = $attempt->user->getAttributes();
    $bindingBefore = $binding->getAttributes();
    reconciliationResponse($attempt, 'Declined');
    resolve(IdentityVerificationReconciliation::class)->dispatchDue();
    $job = reconciliationJob($attempt);
    runReconciliation($job);
    runReconciliation($job);
    expect($attempt->fresh()->provider_status)->toBe('Declined')
        ->and($attempt->statusChanges()->sole()->source)->toBe('reconciliation')
        ->and($attempt->fresh()->reconciliation_lease_token)->toBeNull()
        ->and($attempt->fresh()->reconciliation_due_at->equalTo(now()->addDay()))->toBeTrue()
        ->and($attempt->credit->fresh()->getAttributes())->toBe($credit)
        ->and($attempt->user->fresh()->getAttributes())->toBe($user)
        ->and($binding->fresh()->getAttributes())->toBe($bindingBefore)
        ->and($attempt->user->approvedIdentityChecks()->exists())->toBeTrue()
        ->and($attempt->fresh()->verified_identity)->toBeNull();
    $this->assertDatabaseCount('identity_verification_credit_events', 0);
    Http::assertSentCount(1);
});

it('waits for the configured cadence rather than polling every scheduler minute', function (?string $status, int $interval): void {
    $attempt = reconciliationAttempt($status);
    $attempt->forceFill(['last_synced_at' => now()->subSeconds($interval - 1)])->save();
    $service = resolve(IdentityVerificationReconciliation::class);
    expect($service->dispatchDue()['queued'])->toBe(0);
    $this->travel(1)->seconds();
    expect($service->dispatchDue()['queued'])->toBe(1);
    Http::assertNothingSent();
})->with([[null, 300], ['Not Started', 300], ['In Review', 300], ['Approved', 3600], ['Declined', 86400], ['Kyc Expired', 86400], ['Future Provider Status', 86400]]);

it('does not endlessly poll superseded history and retains a current approval during renewal', function (): void {
    $old = reconciliationAttempt();
    $old->forceFill(['approved_at' => now()->subDays(3)])->save();
    $current = reconciliationAttempt('Approved', $old->user);
    $current->forceFill(['approved_at' => now()->subDay()])->save();
    $superseded = reconciliationAttempt('Declined', $old->user);
    $superseded->forceFill(['approved_at' => now()->subDays(4)])->save();
    $renewal = reconciliationAttempt('In Progress', $old->user);
    IdentityVerificationBinding::query()->create(['user_id' => $old->user_id, 'attempt_id' => $old->id]);
    $ids = resolve(IdentityVerificationReconciliation::class)->due()->orderBy('id')->pluck('id')->all();
    expect($ids)->toBe([$old->id, $current->id, $renewal->id])->not->toContain($superseded->id);
    reconciliationInbox($superseded);
    expect(resolve(IdentityVerificationReconciliation::class)->due()->whereKey($superseded->id)->exists())->toBeTrue();
});

it('reclaims an expired lease while discarding a late job carrying the old token', function (): void {
    $attempt = reconciliationAttempt();
    reconciliationResponse($attempt);
    $service = resolve(IdentityVerificationReconciliation::class);
    $service->dispatchDue();
    $old = reconciliationJob($attempt);
    $this->travel(301)->seconds();
    $service->dispatchDue();
    $new = reconciliationJob($attempt);
    expect($new->leaseToken)->not->toBe($old->leaseToken);
    runReconciliation($old);
    Http::assertNothingSent();
    runReconciliation($new);
    Http::assertSentCount(1);
});

it('invalidates queued work when an authenticated manual or webhook observation already refreshed it', function (string $source): void {
    $attempt = reconciliationAttempt();
    reconciliationResponse($attempt);
    resolve(IdentityVerificationReconciliation::class)->dispatchDue();
    $job = reconciliationJob($attempt);
    $event = $source === 'webhook' ? reconciliationInbox($attempt) : null;
    resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, $source, $event?->id);
    expect($attempt->fresh()->reconciliation_lease_token)->toBeNull();
    runReconciliation($job);
    Http::assertSentCount(1);
})->with(['manual_refresh', 'webhook']);

it('recovers stalled or undispatched webhook entries including an uncertain create without another POST', function (bool $dispatchFailed): void {
    $attempt = reconciliationAttempt(null, null, ['provider_session_id' => null, 'session_creation_started_at' => now()->subHour()]);
    $attempt->credit->forceFill(['status' => 'creating', 'provider_session_id' => null])->save();
    $event = reconciliationInbox($attempt, $dispatchFailed ? 61 : 1801, $dispatchFailed ? 'queue_unavailable' : 'retries_exhausted');
    reconciliationResponse($attempt, 'Not Started', 200, ['session_id' => $event->session_id, 'session_url' => 'https://verify.didit.me/session/synthetic']);
    config(['identity-verification.enabled' => false]);
    resolve(IdentityVerificationReconciliation::class)->dispatchDue();
    runReconciliation(reconciliationJob($attempt));
    expect($event->fresh()->status)->toBe('processed')
        ->and($attempt->fresh()->provider_session_id)->toBe($event->session_id)
        ->and($attempt->credit->fresh()->status)->toBe('creating')
        ->and($attempt->statusChanges()->sole()->source)->toBe('webhook');
    Http::assertSentCount(1);
    Http::assertSent(static fn ($request): bool => $request->method() === 'GET');
})->with([false, true]);

it('does not race a recent normal webhook retry', function (): void {
    $attempt = reconciliationAttempt(null, null, ['provider_session_id' => null, 'session_creation_started_at' => now()]);
    reconciliationInbox($attempt, 100);
    expect(resolve(IdentityVerificationReconciliation::class)->dispatchDue()['queued'])->toBe(0);
    Http::assertNothingSent();
});

it('does not repeatedly poll an irreversibly expired unopened link but can still drain its inbox', function (): void {
    $attempt = reconciliationAttempt('Expired');
    $service = resolve(IdentityVerificationReconciliation::class);
    expect($service->dispatchDue()['queued'])->toBe(0);
    reconciliationInbox($attempt);
    expect($service->dispatchDue()['queued'])->toBe(1);
    Http::assertNothingSent();
});

it('backs off dispatch failures instead of stranding a lease or flooding the inbox', function (): void {
    $attempt = reconciliationAttempt();
    reconciliationInbox($attempt, 61, 'queue_unavailable');
    Bus::shouldReceive('dispatch')->once()->andThrow(new RuntimeException('PRIVATE QUEUE DETAILS'));
    $service = resolve(IdentityVerificationReconciliation::class);
    expect($service->dispatchDue())->toBe(['queued' => 0, 'failed' => 1])
        ->and($attempt->fresh()->reconciliation_lease_token)->toBeNull()
        ->and($attempt->fresh()->reconciliation_failures)->toBe(1)
        ->and($attempt->fresh()->reconciliation_last_error_code)->toBe('queue_unavailable');
    expect($service->dispatchDue()['queued'])->toBe(0);
    expect(json_encode($attempt->fresh()->getAttributes()))->not->toContain('PRIVATE QUEUE DETAILS');
    Http::assertNothingSent();
});

it('bounds failures and allows a genuine successful observation to rearm a paused check', function (): void {
    config(['identity-verification.reconciliation.max_failures' => 2]);
    $attempt = reconciliationAttempt();
    reconciliationResponse($attempt, 'Approved', 503);
    $service = resolve(IdentityVerificationReconciliation::class);
    $service->dispatchDue();
    $old = reconciliationJob($attempt);
    runReconciliation($old);
    expect($attempt->fresh()->reconciliation_failures)->toBe(1)->and($attempt->fresh()->provider_status)->toBe('Approved');
    $this->travel(76)->seconds();
    $service->dispatchDue();
    runReconciliation(reconciliationJob($attempt));
    expect($attempt->fresh()->reconciliation_failures)->toBe(2)
        ->and($attempt->fresh()->reconciliation_last_error_code)->toBe('retries_exhausted')
        ->and($attempt->fresh()->reconciliation_due_at)->toBeNull();
    $this->travel(7)->days();
    expect($service->dispatchDue()['queued'])->toBe(0);
    reconciliationResponse($attempt);
    resolve(IdentityVerificationService::class)->refresh($attempt->user, $attempt->credit->uuid);
    $old->failed(new RuntimeException('PRIVATE FAILED JOB REPORT'));
    expect($attempt->fresh()->reconciliation_failures)->toBe(0)
        ->and($attempt->fresh()->reconciliation_last_error_code)->toBeNull();
    $this->assertDatabaseCount('identity_verification_status_changes', 1);
    Http::assertSentCount(3);
});

it('respects provider Retry-After globally without misclassifying or exhausting the attempt', function (): void {
    $attempt = reconciliationAttempt();
    reconciliationResponse($attempt, 'Approved', 429, [], ['Retry-After' => '137']);
    $service = resolve(IdentityVerificationReconciliation::class);
    $service->dispatchDue();
    runReconciliation(reconciliationJob($attempt));
    expect($attempt->fresh()->reconciliation_failures)->toBe(0)
        ->and($attempt->fresh()->reconciliation_due_at->timestamp)->toBeGreaterThanOrEqual(now()->addSeconds(137)->timestamp)
        ->and($attempt->fresh()->provider_status)->toBe('Approved');
    $other = reconciliationAttempt();
    expect(fn () => resolve(IdentityVerificationDecisionSync::class)->sync($other->id, 'manual_refresh'))->toThrow(DiditDecisionDeferred::class);
    Http::assertSentCount(1);
    $this->travel(153)->seconds();
    reconciliationResponse($attempt);
    $service->dispatchDue();
    runReconciliation(reconciliationJob($attempt));
    Http::assertSentCount(2);
});

it('shares the GET budget across manual webhook and background observations', function (): void {
    config(['identity-verification.reconciliation.requests_per_minute' => 1]);
    $attempt = reconciliationAttempt();
    reconciliationResponse($attempt);
    resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, 'manual_refresh');
    $event = reconciliationInbox($attempt);
    expect(fn () => resolve(DiditWebhookProcessor::class)->process($event->id))->toThrow(RuntimeException::class);
    resolve(IdentityVerificationReconciliation::class)->dispatchDue();
    runReconciliation(reconciliationJob($attempt));
    expect($attempt->fresh()->reconciliation_failures)->toBe(0)
        ->and($attempt->fresh()->reconciliation_last_error_code)->toBe('provider_backoff');
    Http::assertSentCount(1);
});

it('fails closed if the shared budget lock is busy and never shortens a provider pause', function (): void {
    $budget = resolve(DiditDecisionBudget::class);
    $key = 'didit-decision:'.hash('sha256', 'synthetic-live-key').':lock';
    $lock = Cache::lock($key, 5);
    $lock->get();
    expect(fn () => $budget->reserve())->toThrow(DiditDecisionDeferred::class);
    $lock->release();
    $budget->defer(200);
    $budget->defer(10);
    try {
        $budget->reserve();
        $this->fail('Expected the provider pause to remain active.');
    } catch (DiditDecisionDeferred $deferred) {
        expect($deferred->retryAfter)->toBe(200);
    }
    Http::assertNothingSent();
});

it('persists a global provider pause after budget-lock contention without shortening an earlier pause', function (int $previous): void {
    $budget = resolve(DiditDecisionBudget::class);
    if ($previous > 0) {
        $budget->defer($previous);
    }
    $key = 'didit-decision:'.hash('sha256', 'synthetic-live-key').':lock';
    $holder = Cache::lock($key, 5);
    expect($holder->get())->toBeTrue();
    Sleep::fake();
    $waits = 0;
    Sleep::whenFakingSleep(function () use ($holder, &$waits): void {
        $waits++;
        // Another request completes its short critical section while defer waits.
        $holder->release();
    });
    try {
        $budget->defer(200);
        expect($waits)->toBe(1);
        try {
            $budget->reserve();
            $this->fail('The provider pause must be visible to every later caller.');
        } catch (DiditDecisionDeferred $deferred) {
            expect($deferred->retryAfter)->toBe(max(200, $previous));
        }
    } finally {
        Sleep::fake(false);
        $holder->release();
    }
    Http::assertNothingSent();
})->with([0, 300]);

it('preserves Retry-After and the API envelope for start and refresh deferrals', function (string $action, bool $providerLimited): void {
    $attempt = reconciliationAttempt('Not Started');
    if ($action === 'start') {
        $attempt->credit->forceFill(['status' => 'creating', 'provider_url' => 'https://verify.didit.me/session/synthetic'])->save();
    }
    if ($providerLimited) {
        reconciliationResponse($attempt, 'Approved', 429, [], ['Retry-After' => '137']);
        $expectedDelay = '137';
    } else {
        config(['identity-verification.reconciliation.requests_per_minute' => 1]);
        resolve(DiditDecisionBudget::class)->reserve();
        $expectedDelay = '60';
    }
    $creditBefore = $attempt->credit->fresh()->getAttributes();
    $this->postJson(
        '/users/identity-verification/'.$attempt->credit->uuid.'/'.$action,
        $action === 'start' ? ['consent' => true] : [],
        authHeader($attempt->user)
    )
        ->assertStatus(503)->assertHeader('Retry-After', $expectedDelay)
        ->assertJsonPath('success', false)
        ->assertJsonPath('messages.0', 'identity_verification_provider_backoff')
        ->assertJsonPath('data', null);
    expect($attempt->fresh()->last_synced_at)->toBeNull()
        ->and($attempt->credit->fresh()->getAttributes())->toBe($creditBefore);
    $this->assertDatabaseCount('identity_verification_status_changes', 0);
    Http::assertSentCount($providerLimited ? 1 : 0);
})->with([
    ['start', false], ['start', true], ['refresh', false], ['refresh', true],
]);

it('skips late jobs for deleted or pending-deletion users and does not recreate their records', function (string $state): void {
    $attempt = reconciliationAttempt();
    resolve(IdentityVerificationReconciliation::class)->dispatchDue();
    $job = reconciliationJob($attempt);
    $user = $attempt->user;
    match ($state) {
        'permanent' => $user->forceDelete(), 'soft' => $user->delete(),
        default => $user->forceFill(['deletion_requested_at' => now(), 'deletion_scheduled_for' => now()->addDays(15)])->save(),
    };
    runReconciliation($job);
    $this->assertDatabaseCount('identity_verification_status_changes', 0);
    if ($state === 'permanent') {
        $this->assertDatabaseMissing('identity_verification_attempts', ['id' => $attempt->id]);
    }
    Http::assertNothingSent();
})->with(['pending', 'soft', 'permanent']);

it('stops queued work when the kill switch is turned off', function (): void {
    $attempt = reconciliationAttempt();
    resolve(IdentityVerificationReconciliation::class)->dispatchDue();
    config(['identity-verification.reconciliation.enabled' => false]);
    runReconciliation(reconciliationJob($attempt));
    Http::assertNothingSent();
    $this->assertDatabaseCount('identity_verification_status_changes', 0);
});

it('registers one non-overlapping minute dispatcher that remains inert with the flag off', function (): void {
    $this->artisan('schedule:list')->assertSuccessful();
    $events = collect(Schedule::events())->filter(static fn ($event): bool => str_contains((string) $event->command, 'identity:reconcile-verifications'));
    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('* * * * *')
        ->and($events->first()->withoutOverlapping)->toBeTrue();
    config(['identity-verification.reconciliation.enabled' => false]);
    $this->artisan('identity:reconcile-verifications')->assertSuccessful();
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

it('does not lose a database-backed budget when the surrounding account transaction rolls back', function (): void {
    config([
        'database.connections.reconciliation_cache_test' => ['driver' => 'sqlite', 'database' => ':memory:'],
        'cache.default' => 'database',
        'cache.limiter' => 'file',
        'identity-verification.reconciliation.cache_store' => 'reconciliation_cache_test',
        'cache.stores.reconciliation_cache_test' => [
            'driver' => 'database', 'connection' => 'reconciliation_cache_test', 'table' => 'cache',
            'lock_connection' => null, 'lock_table' => 'cache_locks',
        ],
        'identity-verification.reconciliation.requests_per_minute' => 1,
    ]);
    Schema::connection('reconciliation_cache_test')->create('cache', static function (Blueprint $table): void {
        $table->string('key')->primary();
        $table->mediumText('value');
        $table->integer('expiration');
    });
    Schema::connection('reconciliation_cache_test')->create('cache_locks', static function (Blueprint $table): void {
        $table->string('key')->primary();
        $table->string('owner');
        $table->integer('expiration');
    });
    $budget = resolve(DiditDecisionBudget::class);
    try {
        expect(DiditDecisionBudget::available())->toBeTrue();
        expect(fn () => DB::transaction(function () use ($budget): void {
            $budget->reserve();
            throw new RuntimeException('Synthetic account transaction rollback');
        }))->toThrow(RuntimeException::class);
        expect(fn () => $budget->reserve())->toThrow(DiditDecisionDeferred::class);
        expect(fn () => DB::transaction(function () use ($budget): void {
            $budget->defer(200);
            throw new RuntimeException('Synthetic provider rollback');
        }))->toThrow(RuntimeException::class);
        try {
            $budget->reserve();
            $this->fail('Global provider pause must survive rollback.');
        } catch (DiditDecisionDeferred $deferred) {
            expect($deferred->retryAfter)->toBe(200);
        }
    } finally {
        Cache::purge('reconciliation_cache_test');
        DB::purge('reconciliation_cache_test');
    }
});

it('rolls back an observation and inbox completion before scheduling a controlled retry', function (): void {
    if (DB::getDriverName() !== 'sqlite') {
        $this->markTestSkipped('This failure-injection trigger is SQLite-specific.');
    }
    $attempt = reconciliationAttempt();
    $event = reconciliationInbox($attempt);
    reconciliationResponse($attempt, 'Declined');
    DB::statement("CREATE TRIGGER fail_reconciliation_audit BEFORE INSERT ON identity_verification_status_changes BEGIN SELECT RAISE(ABORT, 'PRIVATE SYNTHETIC REPORT'); END");
    try {
        resolve(IdentityVerificationReconciliation::class)->dispatchDue();
        runReconciliation(reconciliationJob($attempt));
        expect($attempt->fresh()->provider_status)->toBe('Approved')
            ->and($attempt->fresh()->last_synced_at)->toBeNull()
            ->and($attempt->fresh()->reconciliation_failures)->toBe(1)
            ->and($event->fresh()->processed_at)->toBeNull()
            ->and($event->fresh()->last_error_code)->toBe('decision_observation_failed');
        $this->assertDatabaseCount('identity_verification_status_changes', 0);
        expect(json_encode($attempt->fresh()->getAttributes()))->not->toContain('PRIVATE SYNTHETIC REPORT');
    } finally {
        DB::statement('DROP TRIGGER fail_reconciliation_audit');
    }
});
