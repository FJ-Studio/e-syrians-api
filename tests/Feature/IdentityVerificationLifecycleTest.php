<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Str;
use App\Models\DiditWebhookEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use App\Services\DiditWebhookProcessor;
use Illuminate\Database\QueryException;
use App\Models\IdentityVerificationCredit;
use App\Models\IdentityVerificationAttempt;
use App\Models\IdentityVerificationBinding;
use App\Services\IdentityVerificationService;
use App\Services\IdentityVerificationDecisionSync;
use Symfony\Component\HttpKernel\Exception\HttpException;
use App\Enums\IdentityVerificationProviderDecision as Decision;
use App\Enums\IdentityVerificationExpiryMetadataStatus as MetadataStatus;

beforeEach(function (): void {
    $this->travelTo(Date::parse('2030-06-15T23:59:59Z'));
    Http::preventStrayRequests();
    config([
        'identity-verification.enabled' => true, 'identity-verification.didit.key' => 'synthetic-live-key',
        'identity-verification.didit.workflow' => '22222222-3333-4444-8555-666666666666',
        'identity-verification.didit.application_id' => '11111111-2222-4333-8444-555555555555',
    ]);
});

function lifecycleAttempt(?User $user = null, string $status = 'approved'): IdentityVerificationAttempt
{
    $user ??= User::factory()->create(['verified_at' => null]);
    $credit = IdentityVerificationCredit::query()->forceCreate([
        'uuid' => (string) Str::uuid(), 'owner_id' => $user->id, 'status' => $status,
        'source' => IdentityVerificationCredit::SOURCE_PURCHASE, 'attempt_uuid' => (string) Str::uuid(),
        'provider_session_id' => (string) Str::uuid(),
    ]);

    return IdentityVerificationAttempt::query()->create([
        'uuid' => $credit->attempt_uuid, 'user_id' => $user->id, 'credit_id' => $credit->id,
        'provider_session_id' => $credit->provider_session_id, 'workflow_id' => config('identity-verification.didit.workflow'),
        'application_id' => config('identity-verification.didit.application_id'),
    ])->fresh();
}

function lifecycleResponse(IdentityVerificationAttempt $attempt, string $status = 'Approved', array $changes = [], int $httpStatus = 200): void
{
    $registered = app()->bound('lifecycle-fixture');
    app()->instance('lifecycle-fixture', [
        'body' => [
            'session_id' => $attempt->provider_session_id, 'session_kind' => 'user',
            'workflow_id' => $attempt->workflow_id, 'vendor_data' => $attempt->uuid, 'environment' => 'live',
            'status' => $status, 'expires_at' => '2042-06-15T12:00:00Z',
            'id_verifications' => [[
                'node_id' => 'primary_id', 'verification_method' => 'document', 'status' => 'Approved',
                'expiration_date' => '2042-06-15', 'full_name' => 'PRIVATE VERIFIED NAME',
                'document_number' => 'PRIVATE DOCUMENT', 'face_image' => 'PRIVATE PHOTO',
            ]],
            ...$changes,
        ], 'status' => $httpStatus,
    ]);
    if (! $registered) {
        Http::fake(['https://verification.didit.me/v3/session/*/decision/' => static function () {
            $fixture = resolve('lifecycle-fixture');

            return Http::response($fixture['body'], $fixture['status']);
        }]);
    }
}

function lifecycleEvent(IdentityVerificationAttempt $attempt, int $age = 1): DiditWebhookEvent
{
    return DiditWebhookEvent::query()->create([
        'event_id' => (string) Str::uuid(), 'attempt_id' => $attempt->id,
        'session_id' => $attempt->provider_session_id, 'application_id' => $attempt->application_id,
        'event_type' => 'data.updated', 'announced_status' => 'Approved',
        'provider_updated_at' => now()->subSeconds($age), 'received_at' => now(),
    ]);
}

it('records allowlisted expiry metadata and auditable provider decisions without changing API badges profiles or bindings', function (): void {
    $attempt = lifecycleAttempt();
    $binding = IdentityVerificationBinding::query()->create(['user_id' => $attempt->user_id, 'attempt_id' => $attempt->id])->fresh();
    $beforeBinding = $binding->getAttributes();
    $beforeUser = $attempt->user->getAttributes();
    $beforeCredit = $attempt->credit->getAttributes();
    lifecycleResponse($attempt);
    resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, 'reconciliation');
    $fresh = $attempt->fresh();
    expect($fresh->provider_expires_at->toIso8601String())->toBe('2042-06-15T12:00:00+00:00')
        ->and($fresh->document_expires_on->toDateString())->toBe('2042-06-15')
        ->and($fresh->document_expiry_node_id)->toBe('primary_id')
        ->and($fresh->provider_expiry_metadata_status)->toBe(MetadataStatus::Available)
        ->and($fresh->document_expiry_metadata_status)->toBe(MetadataStatus::Available)
        ->and($fresh->providerDecision())->toBe(Decision::Approved)
        ->and($fresh->statusChanges()->sole()->provider_decision)->toBe(Decision::Approved)
        ->and($fresh->statusChanges()->sole()->document_expires_on->toDateString())->toBe('2042-06-15')
        ->and($fresh->verified_identity)->toBeNull()
        ->and($binding->fresh()->getAttributes())->toBe($beforeBinding)
        ->and($fresh->user->getAttributes())->toBe($beforeUser)
        ->and($fresh->credit->getAttributes())->toBe($beforeCredit);
    $serialized = json_encode([$fresh->getAttributes(), $fresh->statusChanges()->sole()->getAttributes()]);
    expect($serialized)->not->toContain('PRIVATE VERIFIED NAME', 'PRIVATE DOCUMENT', 'PRIVATE PHOTO');
    foreach (['document_expiry_node_id', 'provider_expiry_metadata_status', 'document_expiry_metadata_status', 'provider_decision'] as $field) {
        expect($fresh->toArray())->not->toHaveKey($field)
            ->and($fresh->statusChanges()->sole()->toArray())->not->toHaveKey($field);
    }
    $this->getJson('/users/me', authHeader($fresh->user))->assertOk()
        ->assertJsonPath('data.id_verification_approved', true)->assertJsonPath('data.verification_badge', 'identity');
    $this->assertDatabaseCount('identity_verification_credit_events', 0);
    Http::assertSentCount(1);
});

it('audits decline suspension withdrawal expiry and reapproval without rewriting their historical meaning', function (): void {
    $attempt = lifecycleAttempt();
    $sync = resolve(IdentityVerificationDecisionSync::class);
    $sequence = [
        ['Declined', Decision::Declined], ['Approved', Decision::Approved], ['In Review', Decision::Suspended],
        ['Resubmitted', Decision::Suspended], ['Declined', Decision::Withdrawn], ['Kyc Expired', Decision::Expired],
        ['Approved', Decision::Approved], ['Future Provider Status', Decision::Unknown],
    ];
    $approvedAt = null;
    foreach ($sequence as [$status, $expected]) {
        lifecycleResponse($attempt, $status);
        $sync->sync($attempt->id, 'reconciliation');
        $approvedAt ??= $attempt->fresh()->approved_at;
        expect($attempt->fresh()->providerDecision())->toBe($expected);
        $this->travel(5)->minutes();
    }
    expect($attempt->statusChanges()->get()->pluck('provider_decision')->all())->toBe(array_column($sequence, 1))
        ->and($attempt->fresh()->approved_at->equalTo($approvedAt))->toBeTrue()
        ->and($attempt->credit->fresh()->status)->toBe('approved');
    Http::assertSentCount(count($sequence));
});

it('does not equate a passed deadline or document date with provider withdrawal even across midnight', function (): void {
    $attempt = lifecycleAttempt();
    lifecycleResponse($attempt, 'Approved', [
        'expires_at' => '2030-06-01T00:00:00Z',
        'id_verifications' => [['node_id' => 'primary_id', 'expiration_date' => '2030-06-15']],
    ]);
    $sync = resolve(IdentityVerificationDecisionSync::class);
    $sync->sync($attempt->id, 'reconciliation');
    $this->travel(2)->seconds();
    $sync->sync($attempt->id, 'reconciliation');
    expect($attempt->fresh()->providerDecision())->toBe(Decision::Approved)
        ->and($attempt->fresh()->document_expires_on->toDateString())->toBe('2030-06-15')
        ->and($attempt->statusChanges()->count())->toBe(1);
    // A provider-side Allow expired policy or reviewer approval remains authoritative.
    lifecycleResponse($attempt, 'Kyc Expired');
    $sync->sync($attempt->id, 'reconciliation');
    expect($attempt->fresh()->providerDecision())->toBe(Decision::Expired)
        ->and($attempt->credit->fresh()->status)->toBe('approved');
});

it('distinguishes incomplete session expiry from expired verified identity', function (string $status, Decision $expected): void {
    $attempt = lifecycleAttempt();
    lifecycleResponse($attempt, $status, ['expires_at' => null, 'id_verifications' => null]);
    resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, 'reconciliation');
    expect($attempt->fresh()->providerDecision())->toBe($expected)
        ->and($attempt->fresh()->document_expires_on)->toBeNull()
        ->and($attempt->fresh()->document_expiry_metadata_status)->toBe(MetadataStatus::Missing)
        ->and($attempt->credit->fresh()->status)->toBe('approved');
})->with([['Expired', Decision::Incomplete], ['Abandoned', Decision::Incomplete], ['Kyc Expired', Decision::Expired]]);

it('audits same-status metadata corrections and deduplicates semantically equal timestamps', function (): void {
    $attempt = lifecycleAttempt();
    lifecycleResponse($attempt);
    $sync = resolve(IdentityVerificationDecisionSync::class);
    $sync->sync($attempt->id, 'reconciliation');
    $this->travel(1)->minutes();
    lifecycleResponse($attempt, 'Approved', ['expires_at' => '2042-06-15T15:00:00.123+03:00']);
    $sync->sync($attempt->id, 'reconciliation');
    expect($attempt->statusChanges()->count())->toBe(1);
    lifecycleResponse($attempt, 'Approved', [
        'expires_at' => '2043-07-01T00:00:00Z',
        'id_verifications' => [['node_id' => 'primary_id', 'expiration_date' => '2043-07-01']],
    ]);
    $event = lifecycleEvent($attempt);
    resolve(DiditWebhookProcessor::class)->process($event->id);
    $sync->sync($attempt->id, 'reconciliation');
    $history = $attempt->statusChanges()->get();
    expect($history->count())->toBe(2)
        ->and($history[0]->document_expires_on->toDateString())->toBe('2042-06-15')
        ->and($history[1]->document_expires_on->toDateString())->toBe('2043-07-01')
        ->and($history[1]->source)->toBe('webhook')
        ->and($event->fresh()->status)->toBe('processed');
});

it('records confirmed withdrawal even when optional metadata is malformed and does not silently retain stale dates', function (): void {
    $attempt = lifecycleAttempt();
    lifecycleResponse($attempt);
    $sync = resolve(IdentityVerificationDecisionSync::class);
    $sync->sync($attempt->id, 'reconciliation');
    lifecycleResponse($attempt, 'Declined', [
        'expires_at' => 'tomorrow',
        'id_verifications' => [['node_id' => 'primary_id', 'expiration_date' => '2030-02-30']],
    ]);
    $sync->sync($attempt->id, 'reconciliation');
    expect($attempt->fresh()->providerDecision())->toBe(Decision::Withdrawn)
        ->and($attempt->fresh()->provider_expires_at)->toBeNull()
        ->and($attempt->fresh()->document_expires_on)->toBeNull()
        ->and($attempt->fresh()->provider_expiry_metadata_status)->toBe(MetadataStatus::Invalid)
        ->and($attempt->fresh()->document_expiry_metadata_status)->toBe(MetadataStatus::Invalid)
        ->and($attempt->fresh()->document_expiry_node_id)->toBe('primary_id')
        ->and($attempt->statusChanges()->count())->toBe(2)
        ->and($attempt->credit->fresh()->status)->toBe('approved');
});

it('keeps a previously recorded expiry node stable as the current report set changes', function (): void {
    $attempt = lifecycleAttempt();
    $sync = resolve(IdentityVerificationDecisionSync::class);
    $primary = ['node_id' => 'primary_id', 'expiration_date' => '2042-06-15'];
    $other = ['node_id' => 'step_up_id', 'expiration_date' => '2043-01-01'];
    lifecycleResponse($attempt, 'Approved', ['id_verifications' => [$other, $primary]]);
    $sync->sync($attempt->id, 'reconciliation');
    expect($attempt->fresh()->document_expiry_metadata_status)->toBe(MetadataStatus::Ambiguous)
        ->and($attempt->fresh()->document_expiry_node_id)->toBeNull();
    lifecycleResponse($attempt, 'Approved', ['id_verifications' => [$primary]]);
    $sync->sync($attempt->id, 'reconciliation');
    lifecycleResponse($attempt, 'Approved', ['id_verifications' => [$other, $primary]]);
    $sync->sync($attempt->id, 'reconciliation');
    expect($attempt->fresh()->document_expiry_node_id)->toBe('primary_id')
        ->and($attempt->fresh()->document_expires_on->toDateString())->toBe('2042-06-15');
    lifecycleResponse($attempt, 'Approved', ['id_verifications' => [$other]]);
    $sync->sync($attempt->id, 'reconciliation');
    expect($attempt->fresh()->document_expiry_node_id)->toBe('primary_id')
        ->and($attempt->fresh()->document_expires_on)->toBeNull()
        ->and($attempt->fresh()->document_expiry_metadata_status)->toBe(MetadataStatus::Missing);
});

it('preserves last-known expiry metadata on failed or mismatched provider responses', function (bool $mismatch): void {
    $attempt = lifecycleAttempt();
    lifecycleResponse($attempt);
    $sync = resolve(IdentityVerificationDecisionSync::class);
    $sync->sync($attempt->id, 'reconciliation');
    $before = $attempt->fresh()->getAttributes();
    $this->travel(1)->minutes();
    lifecycleResponse($attempt, 'Declined', ['expires_at' => null, 'vendor_data' => $mismatch ? (string) Str::uuid() : $attempt->uuid], $mismatch ? 200 : 503);
    expect(fn () => $sync->sync($attempt->id, 'reconciliation'))->toThrow(HttpException::class);
    expect($attempt->fresh()->getAttributes())->toBe($before);
    $this->assertDatabaseCount('identity_verification_status_changes', 1);
})->with([false, true]);

it('keeps attempts independent and never selects an old approval or invalidates a newer binding', function (): void {
    $old = lifecycleAttempt();
    $new = lifecycleAttempt($old->user);
    $binding = IdentityVerificationBinding::query()->create(['user_id' => $new->user_id, 'attempt_id' => $new->id])->fresh();
    $before = $binding->getAttributes();
    $sync = resolve(IdentityVerificationDecisionSync::class);
    lifecycleResponse($new);
    $sync->sync($new->id, 'reconciliation');
    lifecycleResponse($old, 'Kyc Expired');
    $sync->sync($old->id, 'reconciliation');
    expect($binding->fresh()->getAttributes())->toBe($before)
        ->and($new->fresh()->providerDecision())->toBe(Decision::Approved);
    lifecycleResponse($old, 'Approved');
    $sync->sync($old->id, 'reconciliation');
    expect($binding->fresh()->attempt_id)->toBe($new->id);
    // An unfinished renewal also cannot replace the current binding.
    $renewal = lifecycleAttempt($old->user, 'pending');
    lifecycleResponse($renewal, 'In Progress');
    $sync->sync($renewal->id, 'reconciliation');
    expect($binding->fresh()->getAttributes())->toBe($before);
});

it('cannot resurrect a refunded credit by recording reapproval or an expiry correction', function (): void {
    $attempt = lifecycleAttempt(null, 'revoked');
    lifecycleResponse($attempt);
    resolve(IdentityVerificationService::class)->refresh($attempt->user, $attempt->credit->uuid);
    expect($attempt->fresh()->providerDecision())->toBe(Decision::Approved)
        ->and($attempt->credit->fresh()->status)->toBe('revoked')
        ->and($attempt->user->approvedIdentityChecks()->exists())->toBeFalse();
    $this->assertDatabaseCount('identity_verification_credit_events', 0);
});

it('rolls back expiry metadata and audit changes together when audit insertion fails', function (): void {
    if (DB::getDriverName() !== 'sqlite') {
        $this->markTestSkipped('This failure-injection trigger is SQLite-specific.');
    }
    $attempt = lifecycleAttempt();
    lifecycleResponse($attempt);
    $sync = resolve(IdentityVerificationDecisionSync::class);
    $sync->sync($attempt->id, 'reconciliation');
    $before = $attempt->fresh()->getAttributes();
    lifecycleResponse($attempt, 'Kyc Expired', ['expires_at' => null]);
    $event = lifecycleEvent($attempt);
    DB::statement("CREATE TRIGGER fail_lifecycle_audit BEFORE INSERT ON identity_verification_status_changes BEGIN SELECT RAISE(ABORT, 'synthetic failure'); END");
    expect(fn () => $sync->sync($attempt->id, 'webhook', $event->id))->toThrow(QueryException::class);
    expect($attempt->fresh()->getAttributes())->toBe($before)
        ->and($event->fresh()->processed_at)->toBeNull();
    $this->assertDatabaseCount('identity_verification_status_changes', 1);
    DB::statement('DROP TRIGGER fail_lifecycle_audit');
});

it('rejects an older event before it can overwrite expiry metadata', function (): void {
    $attempt = lifecycleAttempt();
    lifecycleResponse($attempt);
    $processor = resolve(DiditWebhookProcessor::class);
    $processor->process(lifecycleEvent($attempt)->id);
    $before = $attempt->fresh()->getAttributes();
    lifecycleResponse($attempt, 'Kyc Expired', ['expires_at' => null]);
    $old = lifecycleEvent($attempt, 3600);
    $processor->process($old->id);
    expect($old->fresh()->status)->toBe('ignored')->and($attempt->fresh()->getAttributes())->toBe($before);
    Http::assertSentCount(1);
});

it('does not permit the recorded document expiry node to be reassigned', function (): void {
    $attempt = lifecycleAttempt();
    lifecycleResponse($attempt);
    resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, 'reconciliation');
    expect(fn () => $attempt->fresh()->update(['document_expiry_node_id' => 'other_id']))->toThrow(LogicException::class);
});
