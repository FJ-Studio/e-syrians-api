<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Str;
use App\Models\DiditWebhookEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use App\Models\IdentitySandboxCredit;
use App\Models\IdentityStorePurchase;
use App\Services\IdentityStoreGateway;
use App\Services\IdentityStoreCheckout;
use App\Models\IdentityVerificationOrder;
use App\Models\IdentityVerificationCredit;
use App\Models\IdentityVerificationAttempt;
use App\Models\IdentityVerificationBinding;
use App\Services\IdentityVerificationCheckout;
use App\Models\IdentityVerificationBindingChange;
use App\Services\IdentityVerificationDecisionSync;
use App\Services\IdentityVerificationBindingLifecycle;
use Symfony\Component\HttpKernel\Exception\HttpException;
use App\Enums\IdentityVerificationMatchStatus as MatchStatus;
use App\Enums\IdentityVerificationBindingStatus as BindingStatus;

beforeEach(function (): void {
    $this->freezeSecond();
    Http::preventStrayRequests();
    config([
        'identity-verification.enabled' => true,
        'identity-verification.matching.enabled' => true,
        'identity-verification.enforcement.enabled' => false,
        'identity-verification.reconciliation.enabled' => false,
        'identity-verification.didit.key' => 'synthetic-lifecycle-key',
        'identity-verification.didit.workflow' => '22222222-3333-4444-8555-666666666666',
    ]);
});

function bindingAttempt(?User $user = null, array $attributes = [], string $creditStatus = 'pending'): IdentityVerificationAttempt
{
    $user ??= User::factory()->create(['name' => 'Feras', 'surname' => 'Jobeir', 'birth_date' => '1990-04-12', 'verified_at' => null]);
    $credit = IdentityVerificationCredit::query()->forceCreate([
        'uuid' => (string) Str::uuid(), 'owner_id' => $user->id,
        'source' => IdentityVerificationCredit::SOURCE_PURCHASE, 'status' => $creditStatus,
        'attempt_uuid' => (string) Str::uuid(), 'provider_session_id' => (string) Str::uuid(),
    ]);

    return IdentityVerificationAttempt::query()->create([
        'uuid' => $credit->attempt_uuid, 'user_id' => $user->id, 'credit_id' => $credit->id,
        'provider_session_id' => $credit->provider_session_id, 'workflow_id' => config('identity-verification.didit.workflow'),
        ...$attributes,
    ])->fresh();
}

function bindingResponse(IdentityVerificationAttempt $attempt, string $status = 'Approved', array $changes = [], int $httpStatus = 200): void
{
    $registered = app()->bound('binding-lifecycle-fixture');
    app()->instance('binding-lifecycle-fixture', ['status' => $httpStatus, 'body' => [
        'session_id' => $attempt->provider_session_id, 'vendor_data' => $attempt->uuid,
        'session_kind' => 'user', 'environment' => 'live', 'workflow_id' => $attempt->workflow_id,
        'status' => $status, 'id_verifications' => [[
            'node_id' => 'identity-A', 'status' => 'Approved', 'first_name' => 'Feras', 'last_name' => 'Jobeir',
            'date_of_birth' => '1990-04-12', 'document_number' => 'PRIVATE-DOCUMENT', 'front_image' => 'PRIVATE-IMAGE',
        ]], ...$changes,
    ]]);
    if (! $registered) {
        Http::fake(['https://verification.didit.me/v3/session/*/decision/' => static function () {
            expect(DB::transactionLevel())->toBeGreaterThan(0);
            $fixture = resolve('binding-lifecycle-fixture');

            return Http::response($fixture['body'], $fixture['status']);
        }]);
    }
}

function observeBinding(IdentityVerificationAttempt $attempt, string $status = 'Approved', array $changes = []): void
{
    bindingResponse($attempt, $status, $changes);
    resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, 'manual_refresh');
}

function currentBinding(IdentityVerificationAttempt $attempt): IdentityVerificationBinding
{
    return IdentityVerificationBinding::query()->where('user_id', $attempt->user_id)->sole();
}

it('creates one internally active binding only after authenticated approval and complete matching', function (): void {
    $attempt = bindingAttempt();
    $profile = $attempt->user->getAttributes();
    $credit = $attempt->credit->getAttributes();
    observeBinding($attempt);
    $binding = currentBinding($attempt);
    expect($binding->attempt_id)->toBe($attempt->id)
        ->and($binding->status)->toBe(BindingStatus::Active)
        ->and($binding->match_status)->toBe(MatchStatus::Matched)
        ->and($binding->lifecycle_policy_version)->toBe(1)
        ->and($binding->lifecycle_status)->toBe(BindingStatus::Active)
        ->and($binding->lifecycle_reason_code)->toBe('approved_profile_matched')
        ->and($binding->valid_until)->toBeNull()
        ->and($attempt->credit->fresh()->getAttributes())->toBe($credit)
        ->and($attempt->user->fresh()->getAttributes())->toBe($profile);
    $change = $binding->lifecycleChanges()->sole();
    expect($change->from_attempt_id)->toBeNull()->and($change->from_status)->toBeNull()
        ->and($change->to_attempt_id)->toBe($attempt->id)->and($change->to_status)->toBe('active');
    // Internal active state is NOT a badge/permission rollout.
    $this->getJson('/users/me', authHeader($attempt->user))->assertOk()
        ->assertJsonPath('data.id_verification_approved', false)->assertJsonPath('data.verification_badge', null);
    $this->assertDatabaseCount('identity_verification_credit_events', 0);
    Http::assertSentCount(1);
});

it('records initial non-approved or ambiguous decisions without inventing matching or activation', function (string $status, BindingStatus $expected): void {
    $attempt = bindingAttempt();
    observeBinding($attempt, $status);
    expect(currentBinding($attempt)->status)->toBe($expected)
        ->and(currentBinding($attempt)->match_status)->toBe(MatchStatus::Unchecked);
})->with([
    ['Not Started', BindingStatus::Pending], ['In Progress', BindingStatus::Pending], ['In Review', BindingStatus::Pending],
    ['Declined', BindingStatus::Pending], ['Expired', BindingStatus::Pending], ['Abandoned', BindingStatus::Pending],
    ['Kyc Expired', BindingStatus::Expired], ['Unknown Future Decision', BindingStatus::Pending],
]);

it('leaves approved but missing mismatched or ambiguous identity pending', function (array $changes, MatchStatus $expected): void {
    $attempt = bindingAttempt();
    observeBinding($attempt, changes: $changes);
    expect(currentBinding($attempt)->status)->toBe(BindingStatus::Pending)
        ->and(currentBinding($attempt)->match_status)->toBe($expected);
})->with([
    [['id_verifications' => []], MatchStatus::MissingInformation],
    [['id_verifications' => [
        ['node_id' => 'A', 'status' => 'Approved', 'first_name' => 'Other', 'last_name' => 'Jobeir', 'date_of_birth' => '1990-04-12'],
    ]], MatchStatus::NeedsReview],
    [['id_verifications' => [
        ['node_id' => 'A', 'status' => 'Approved'], ['node_id' => 'B', 'status' => 'Approved'],
    ]], MatchStatus::NeedsReview],
]);

it('applies provider withdrawal suspension and expiry and restores only on confirmed matching reapproval', function (string $status, BindingStatus $expected): void {
    $attempt = bindingAttempt();
    observeBinding($attempt);
    observeBinding($attempt, $status);
    expect(currentBinding($attempt)->status)->toBe($expected)
        ->and(currentBinding($attempt)->match_status)->toBe(MatchStatus::Matched);
    observeBinding($attempt);
    expect(currentBinding($attempt)->status)->toBe(BindingStatus::Active)
        ->and($attempt->credit->fresh()->status)->toBe('pending');
})->with([
    ['In Review', BindingStatus::Suspended], ['Resubmitted', BindingStatus::Suspended],
    ['Declined', BindingStatus::Revoked], ['Kyc Expired', BindingStatus::Expired],
    ['Expired', BindingStatus::Suspended], ['Abandoned', BindingStatus::Suspended],
    ['Unknown Future Decision', BindingStatus::Suspended],
]);

it('preserves the established binding while a separate renewal has never established approval or identity expiry', function (string $status): void {
    $old = bindingAttempt(attributes: ['created_at' => now()->subMonth()]);
    observeBinding($old);
    $before = currentBinding($old)->getAttributes();
    $new = bindingAttempt($old->user);
    observeBinding($new, $status);
    expect(currentBinding($old)->getAttributes())->toBe($before)
        ->and(currentBinding($old)->attempt_id)->toBe($old->id);
})->with(['Not Started', 'In Progress', 'In Review', 'Declined', 'Expired', 'Abandoned']);

it('selects the newest established renewal even if it fails matching and never falls back to an older match', function (): void {
    $old = bindingAttempt(attributes: ['created_at' => now()->subMonth()]);
    observeBinding($old);
    $new = bindingAttempt($old->user);
    $new->user->update(['surname' => 'Changed']);
    observeBinding($new);
    expect(currentBinding($new)->attempt_id)->toBe($new->id)
        ->and(currentBinding($new)->status)->toBe(BindingStatus::Pending)
        ->and(currentBinding($new)->match_status)->toBe(MatchStatus::NeedsReview);
    $before = currentBinding($new)->getAttributes();
    $this->travel(1)->minutes();
    observeBinding($old);
    expect(currentBinding($new)->getAttributes())->toBe($before);
});

it('keeps stable local creation order rather than callback time and breaks equal timestamps by ID', function (bool $sameTimestamp): void {
    $old = bindingAttempt(attributes: ['created_at' => now()->subMonth()]);
    $new = bindingAttempt($old->user, ['created_at' => $sameTimestamp ? $old->created_at : now()->subWeek()]);
    observeBinding($new);
    $before = currentBinding($new)->getAttributes();
    $this->travel(1)->hours();
    observeBinding($old);
    expect(currentBinding($new)->attempt_id)->toBe($new->id)->and(currentBinding($new)->getAttributes())->toBe($before);
})->with([true, false]);

it('establishes first-observed identity expiry and does not restore an older approval during later resubmission', function (): void {
    $old = bindingAttempt(attributes: ['created_at' => now()->subMonth()]);
    observeBinding($old);
    $new = bindingAttempt($old->user);
    observeBinding($new, 'Kyc Expired');
    expect(currentBinding($new)->attempt_id)->toBe($new->id)
        ->and(currentBinding($new)->status)->toBe(BindingStatus::Expired)
        ->and($new->fresh()->approved_at)->toBeNull();
    observeBinding($new, 'In Review');
    observeBinding($old);
    expect(currentBinding($new)->attempt_id)->toBe($new->id)
        ->and(currentBinding($new)->status)->not->toBe(BindingStatus::Active);
    observeBinding($new);
    expect(currentBinding($new)->status)->toBe(BindingStatus::Active);
});

it('keeps manual negative holds and explicit selection authoritative across reapproval and renewal', function (BindingStatus $status): void {
    $attempt = bindingAttempt(attributes: ['created_at' => now()->subMonth()]);
    $binding = IdentityVerificationBinding::query()->create(['user_id' => $attempt->user_id, 'attempt_id' => $attempt->id, 'status' => $status]);
    observeBinding($attempt);
    expect($binding->fresh()->status)->toBe($status)->and($binding->fresh()->lifecycle_policy_version)->toBeNull();
    expect($binding->lifecycleChanges()->sole()->reason_code)->toBe('manual_binding_hold');
    $new = bindingAttempt($attempt->user);
    observeBinding($new);
    expect($binding->fresh()->status)->toBe($status)->and($binding->fresh()->attempt_id)->toBe($attempt->id);
    $attempt->user->update(['name' => 'Different']);
    expect($binding->fresh()->status)->toBe($status)->and($binding->fresh()->match_status)->toBe(MatchStatus::NeedsReview);
})->with([BindingStatus::Suspended, BindingStatus::Revoked, BindingStatus::Expired]);

it('recognizes a manual override of a managed state rather than silently reversing it', function (): void {
    $attempt = bindingAttempt();
    observeBinding($attempt);
    currentBinding($attempt)->update(['status' => BindingStatus::Revoked]);
    observeBinding($attempt);
    expect(currentBinding($attempt)->status)->toBe(BindingStatus::Revoked)
        ->and(currentBinding($attempt)->lifecycle_status)->toBe(BindingStatus::Active);
});

it('does not clear unknown binding states or reinterpret them as managed holds', function (): void {
    $attempt = bindingAttempt();
    observeBinding($attempt);
    DB::table('identity_verification_bindings')->where('user_id', $attempt->user_id)->update(['status' => 'future-manual-state']);
    observeBinding($attempt);
    expect(currentBinding($attempt)->getRawOriginal('status'))->toBe('future-manual-state');
});

it('keeps financial revocation sticky for the same attempt and allows only a genuinely newer check to replace it', function (): void {
    $attempt = bindingAttempt(attributes: ['created_at' => now()->subMonth()]);
    observeBinding($attempt);
    $attempt->credit->forceFill(['status' => 'revoked'])->save();
    expect(currentBinding($attempt)->status)->toBe(BindingStatus::Revoked);
    $attempt->user->forceFill(['deletion_requested_at' => now(), 'deletion_scheduled_for' => now()->addDays(15)])->save();
    $attempt->user->forceFill(['deletion_requested_at' => null, 'deletion_scheduled_for' => null])->save();
    $attempt->credit->forceFill(['status' => 'approved'])->save();
    observeBinding($attempt);
    expect(currentBinding($attempt)->status)->toBe(BindingStatus::Revoked);
    $renewal = bindingAttempt($attempt->user);
    observeBinding($renewal);
    expect(currentBinding($renewal)->status)->toBe(BindingStatus::Active)
        ->and(currentBinding($renewal)->attempt_id)->toBe($renewal->id);
    $before = currentBinding($renewal)->getAttributes();
    $attempt->credit->forceFill(['status' => 'revoked'])->save();
    expect(currentBinding($renewal)->getAttributes())->toBe($before);
});

it('fails closed on correlation or entitlement problems without choosing a different approval', function (array $changes, string $reason): void {
    $attempt = bindingAttempt();
    observeBinding($attempt);
    DB::table('identity_verification_credits')->where('id', $attempt->credit_id)->update($changes);
    resolve(IdentityVerificationBindingLifecycle::class)->refreshAccount($attempt->user_id, 'credit_change');
    expect(currentBinding($attempt)->status)->toBe(BindingStatus::Suspended)
        ->and(currentBinding($attempt)->lifecycle_reason_code)->toBe($reason);
})->with([
    [['provider_session_id' => null], 'attempt_uncorrelated'],
    [['attempt_uuid' => (string) Str::uuid()], 'attempt_uncorrelated'],
    [['status' => 'available'], 'credit_unavailable'],
    [['status' => 'unknown'], 'credit_unavailable'],
]);

it('rechecks actual profile data after bulk edits instead of trusting a stale matched flag or fingerprint', function (): void {
    $attempt = bindingAttempt();
    observeBinding($attempt);
    DB::table('users')->where('id', $attempt->user_id)->update(['birth_date' => '1991-04-12']);
    resolve(IdentityVerificationBindingLifecycle::class)->refreshAccount($attempt->user_id);
    expect(currentBinding($attempt)->status)->toBe(BindingStatus::Suspended)
        ->and(currentBinding($attempt)->match_status)->toBe(MatchStatus::NeedsReview);
    resolve(IdentityVerificationBindingLifecycle::class)->refreshAccount($attempt->user_id);
    expect(currentBinding($attempt)->status)->toBe(BindingStatus::Suspended);
    Http::assertSentCount(1);
});

it('suspends compared profile edits and restores only after genuine agreement without provider calls', function (): void {
    $attempt = bindingAttempt();
    observeBinding($attempt);
    $attempt->user->update(['surname' => 'Changed']);
    expect(currentBinding($attempt)->status)->toBe(BindingStatus::Suspended);
    $attempt->user->update(['surname' => 'Jobeir']);
    expect(currentBinding($attempt)->status)->toBe(BindingStatus::Active);
    $before = currentBinding($attempt)->getAttributes();
    $attempt->user->update(['address' => 'New street', 'country' => 'TR', 'middle_name' => 'Different father']);
    expect(currentBinding($attempt)->getAttributes())->toBe($before);
    Http::assertSentCount(1);
});

it('suspends deletion requests and soft-deletion without importing a different binding', function (string $kind): void {
    $attempt = bindingAttempt();
    observeBinding($attempt);
    $user = $attempt->user;
    if ($kind === 'soft') {
        $user->delete();
    } else {
        $user->forceFill(['deletion_requested_at' => now(), 'deletion_scheduled_for' => now()->addDays(15)])->save();
    }
    expect(currentBinding($attempt)->status)->toBe(BindingStatus::Suspended)
        ->and(currentBinding($attempt)->lifecycle_reason_code)->toBe('account_unavailable');
    if ($kind === 'soft') {
        $user->restore();
    } else {
        $user->forceFill(['deletion_requested_at' => null, 'deletion_scheduled_for' => null])->save();
    }
    expect(currentBinding($attempt)->status)->toBe(BindingStatus::Active);
    Http::assertSentCount(1);
})->with(['soft', 'scheduled']);

it('honors explicit binding deadlines but does not invent expiry from provider link TTL or document dates', function (): void {
    $attempt = bindingAttempt();
    observeBinding($attempt, changes: ['expires_at' => now()->subDay()->toIso8601String(), 'id_verifications' => [[
        'node_id' => 'identity-A', 'status' => 'Approved', 'first_name' => 'Feras', 'last_name' => 'Jobeir',
        'date_of_birth' => '1990-04-12', 'expiration_date' => '2000-01-01',
    ]]]);
    expect(currentBinding($attempt)->status)->toBe(BindingStatus::Active)->and(currentBinding($attempt)->valid_until)->toBeNull();
    currentBinding($attempt)->update(['valid_until' => now()]);
    observeBinding($attempt);
    expect(currentBinding($attempt)->status)->toBe(BindingStatus::Expired)
        ->and(currentBinding($attempt)->lifecycle_reason_code)->toBe('binding_deadline_expired');
});

it('does not silently bind an unfinished renewal to a legacy approved credit without an attempt', function (): void {
    $attempt = bindingAttempt();
    IdentityVerificationCredit::query()->forceCreate(['uuid' => (string) Str::uuid(), 'owner_id' => $attempt->user_id,
        'status' => 'approved', 'source' => 'purchased', 'provider_session_id' => (string) Str::uuid()]);
    observeBinding($attempt, 'In Review');
    $this->assertDatabaseCount('identity_verification_bindings', 0);
    observeBinding($attempt);
    expect(currentBinding($attempt)->attempt_id)->toBe($attempt->id)->and(currentBinding($attempt)->status)->toBe(BindingStatus::Active);
});

it('requires authenticated history rather than importing raw legacy status or claims', function (): void {
    $attempt = bindingAttempt(attributes: ['provider_status' => 'Approved', 'approved_at' => now(), 'last_synced_at' => now()]);
    $attempt->statusChanges()->create(['source' => 'legacy_import', 'provider_status' => 'Approved', 'observed_at' => now()]);
    $service = resolve(IdentityVerificationBindingLifecycle::class);
    $service->refreshAccount($attempt->user_id);
    $this->assertDatabaseCount('identity_verification_bindings', 0);
    observeBinding($attempt);
    expect($attempt->statusChanges()->where('source', 'manual_refresh')->count())->toBe(1)
        ->and(currentBinding($attempt)->status)->toBe(BindingStatus::Active);
});

it('records only meaningful private transitions and keeps duplicate observations idempotent', function (): void {
    $attempt = bindingAttempt();
    observeBinding($attempt);
    $this->travel(1)->minutes();
    observeBinding($attempt);
    $this->assertDatabaseCount('identity_verification_binding_changes', 1);
    observeBinding($attempt, 'Declined');
    observeBinding($attempt, 'Declined');
    $this->assertDatabaseCount('identity_verification_binding_changes', 2);
    $payload = json_encode(currentBinding($attempt)->load('attempt', 'lifecycleChanges')->toArray());
    $auditPayload = json_encode(currentBinding($attempt)->lifecycleChanges()->get()->toArray());
    expect($payload.$auditPayload)->not->toContain(
        'Feras',
        'Jobeir',
        '1990-04-12',
        'PRIVATE-DOCUMENT',
        'PRIVATE-IMAGE',
        'profile_fingerprint',
        'lifecycle_policy_version',
        'provider_withdrawn',
        'identity-A'
    );
});

it('preserves the current binding on provider outages and uncorrelated responses', function (): void {
    $attempt = bindingAttempt();
    observeBinding($attempt);
    $before = currentBinding($attempt)->getAttributes();
    foreach ([[[], 503], [['vendor_data' => 'not-this-attempt'], 200]] as [$changes, $code]) {
        bindingResponse($attempt, changes: $changes, httpStatus: $code);
        expect(fn () => resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, 'manual_refresh'))->toThrow(HttpException::class);
        expect(currentBinding($attempt)->getAttributes())->toBe($before);
    }
    $this->assertDatabaseCount('identity_verification_binding_changes', 1);
});

it('rolls back the observation evidence binding and processed event together when transition audit fails', function (): void {
    $attempt = bindingAttempt();
    $event = DiditWebhookEvent::query()->create(['event_id' => (string) Str::uuid(), 'attempt_id' => $attempt->id,
        'session_id' => $attempt->provider_session_id, 'application_id' => (string) Str::uuid(),
        'event_type' => 'status.updated', 'announced_status' => 'Approved', 'provider_updated_at' => now(), 'received_at' => now()]);
    // Boot original append-only listeners before cloning the dispatcher.
    new IdentityVerificationBindingChange();
    $original = IdentityVerificationBindingChange::getEventDispatcher();
    $copy = clone $original;
    $copy->listen('eloquent.creating: '.IdentityVerificationBindingChange::class, static function (): never {
        throw new RuntimeException('synthetic transition audit failure');
    });
    IdentityVerificationBindingChange::setEventDispatcher($copy);
    bindingResponse($attempt);
    try {
        expect(fn () => resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, 'webhook', $event->id))->toThrow(RuntimeException::class);
    } finally {
        IdentityVerificationBindingChange::setEventDispatcher($original);
    }
    expect($attempt->fresh()->provider_status)->toBeNull()->and($attempt->fresh()->verified_identity)->toBeNull()
        ->and($event->fresh()->processed_at)->toBeNull();
    $this->assertDatabaseCount('identity_verification_bindings', 0);
    $this->assertDatabaseCount('identity_verification_status_changes', 0);
    $this->assertDatabaseCount('identity_verification_binding_changes', 0);
});

it('keeps lifecycle history append-only and removes it with permanent account deletion', function (): void {
    $attempt = bindingAttempt();
    observeBinding($attempt);
    $change = currentBinding($attempt)->lifecycleChanges()->sole();
    expect(fn () => $change->update(['reason_code' => 'rewritten']))->toThrow(LogicException::class);
    expect(fn () => $change->delete())->toThrow(LogicException::class);
    $attempt->user->forceDelete();
    $this->assertDatabaseCount('identity_verification_binding_changes', 0);
    $this->assertDatabaseCount('identity_verification_bindings', 0);
});

it('keeps every new writer inert when matching is disabled', function (): void {
    config(['identity-verification.matching.enabled' => false]);
    $attempt = bindingAttempt();
    observeBinding($attempt);
    $attempt->user->update(['name' => 'Changed']);
    $attempt->credit->forceFill(['status' => 'revoked'])->save();
    resolve(IdentityVerificationBindingLifecycle::class)->refreshAccount($attempt->user_id);
    $this->assertDatabaseCount('identity_verification_bindings', 0);
    $this->assertDatabaseCount('identity_verification_binding_changes', 0);
    expect(config('identity-verification.enforcement.enabled'))->toBeFalse()
        ->and(config('identity-verification.reconciliation.enabled'))->toBeFalse();
    Http::assertSentCount(1);
});

it('syncs gifted-credit Stripe revocation to the recipient binding without changing completed-check refund policy', function (bool $completed): void {
    config(['identity-verification.stripe.key' => 'sk_test_example', 'identity-verification.stripe.webhook_secret' => 'whsec_lifecycle']);
    $buyer = User::factory()->create();
    $attempt = bindingAttempt(creditStatus: $completed ? 'approved' : 'pending');
    observeBinding($attempt);
    $order = IdentityVerificationOrder::query()->forceCreate([
        'uuid' => (string) Str::uuid(), 'user_id' => $buyer->id, 'credit_id' => $attempt->credit_id,
        'amount_minor' => 300, 'currency' => 'eur', 'locale' => 'en', 'livemode' => false,
        'status' => 'paid', 'stripe_payment_intent' => 'pi_lifecycle',
    ]);
    $body = json_encode(['type' => 'charge.refunded', 'livemode' => false, 'data' => ['object' => [
        'amount_refunded' => 300, 'payment_intent' => 'pi_lifecycle',
        'metadata' => ['source' => 'e-syrians-id-verification', 'order' => $order->uuid],
    ]]], JSON_THROW_ON_ERROR);
    $signature = 't='.now()->timestamp.',v1='.hash_hmac('sha256', now()->timestamp.'.'.$body, 'whsec_lifecycle');
    resolve(IdentityVerificationCheckout::class)->webhook($body, $signature);
    expect($order->fresh()->status)->toBe('reversed')
        ->and($attempt->credit->fresh()->status)->toBe($completed ? 'approved' : 'revoked')
        ->and(currentBinding($attempt)->status)->toBe($completed ? BindingStatus::Active : BindingStatus::Revoked)
        ->and($buyer->identityVerificationBinding)->toBeNull();
    $this->assertDatabaseCount('identity_verification_credit_events', 0);
    Http::assertSentCount(1);
})->with([false, true]);

it('syncs native-store bulk revocation without changing the completed-check policy or sandbox isolation', function (bool $completed): void {
    $buyer = User::factory()->create();
    $attempt = bindingAttempt(creditStatus: $completed ? 'approved' : 'pending');
    observeBinding($attempt);
    $purchase = IdentityStorePurchase::query()->forceCreate([
        'user_id' => $buyer->id, 'credit_id' => $attempt->credit_id, 'platform' => 'android', 'environment' => 'production',
        'product_id' => 'identity_verification_credit', 'proof' => 'synthetic-refund-proof',
        'proof_hash' => hash('sha256', 'synthetic-refund-proof'), 'check_after' => now()->subMinute(),
    ]);
    $gateway = Mockery::mock(IdentityStoreGateway::class);
    $gateway->shouldReceive('environment')->andReturn('production');
    $gateway->shouldReceive('configured')->with('ios')->andReturn(false);
    $gateway->shouldReceive('configured')->with('android')->andReturn(true);
    $gateway->shouldReceive('lookup')->once()->with('android', 'identity_verification_credit', 'synthetic-refund-proof')
        ->andReturn(['state' => 'reversed']);
    (new IdentityStoreCheckout($gateway))->reconcile();
    expect($purchase->fresh()->reversed_at)->not->toBeNull()
        ->and($attempt->credit->fresh()->status)->toBe($completed ? 'approved' : 'revoked')
        ->and(currentBinding($attempt)->status)->toBe($completed ? BindingStatus::Active : BindingStatus::Revoked)
        ->and($buyer->identityVerificationBinding)->toBeNull();
    $this->assertDatabaseCount('identity_verification_credit_events', 0);
    Http::assertSentCount(1);
})->with([false, true]);

it('can progress from an initial unsuccessful check to a newer pending check without returning to an older callback', function (): void {
    $old = bindingAttempt(attributes: ['created_at' => now()->subMonth()]);
    observeBinding($old, 'Expired');
    $new = bindingAttempt($old->user);
    observeBinding($new, 'In Review');
    expect(currentBinding($new)->attempt_id)->toBe($new->id)->and(currentBinding($new)->status)->toBe(BindingStatus::Pending);
    observeBinding($old);
    expect(currentBinding($new)->attempt_id)->toBe($new->id)->and(currentBinding($new)->status)->toBe(BindingStatus::Pending);
});

it('uses the same private lifecycle for signed webhook and explicit reconciliation callers', function (string $source): void {
    $attempt = bindingAttempt();
    $event = $source === 'webhook' ? DiditWebhookEvent::query()->create([
        'event_id' => (string) Str::uuid(), 'attempt_id' => $attempt->id,
        'session_id' => $attempt->provider_session_id, 'application_id' => (string) Str::uuid(),
        'event_type' => 'status.updated', 'announced_status' => 'Declined', 'provider_updated_at' => now(), 'received_at' => now(),
    ]) : null;
    bindingResponse($attempt);
    resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, $source, $event?->id);
    expect(currentBinding($attempt)->status)->toBe(BindingStatus::Active)
        ->and(currentBinding($attempt)->lifecycleChanges()->sole()->source)->toBe($source)
        ->and(config('identity-verification.reconciliation.enabled'))->toBeFalse();
    if ($event !== null) {
        $before = currentBinding($attempt)->getAttributes();
        resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, $source, $event->id);
        expect(currentBinding($attempt)->getAttributes())->toBe($before);
    }
})->with(['webhook', 'reconciliation']);

it('keeps malformed callback metadata from claiming another account selection', function (): void {
    $attempt = bindingAttempt();
    $other = bindingAttempt();
    expect(fn () => resolve(IdentityVerificationBindingLifecycle::class)->observed($other->user, $attempt, 'webhook'))
        ->toThrow(InvalidArgumentException::class);
    $this->assertDatabaseCount('identity_verification_bindings', 0);
    Http::assertNothingSent();
});

it('does not reactivate from an unauthenticated raw status rewrite after a confirmed withdrawal', function (): void {
    $attempt = bindingAttempt();
    observeBinding($attempt);
    observeBinding($attempt, 'Declined');
    $attempt->refresh()->update(['provider_status' => 'Approved']);
    resolve(IdentityVerificationBindingLifecycle::class)->refreshAccount($attempt->user_id);
    expect(currentBinding($attempt)->status)->toBe(BindingStatus::Suspended)
        ->and(currentBinding($attempt)->lifecycle_reason_code)->toBe('provider_observation_unconfirmed');
    observeBinding($attempt);
    expect(currentBinding($attempt)->status)->toBe(BindingStatus::Active);
});

it('never lets a sandbox purchase reversal change the live binding for the same account', function (): void {
    $attempt = bindingAttempt();
    observeBinding($attempt);
    $before = currentBinding($attempt)->getAttributes();
    $credit = IdentitySandboxCredit::query()->forceCreate(['uuid' => (string) Str::uuid(),
        'owner_id' => $attempt->user_id, 'status' => 'pending', 'source' => 'purchased']);
    $purchase = IdentityStorePurchase::query()->forceCreate([
        'user_id' => $attempt->user_id, 'sandbox_credit_id' => $credit->id, 'platform' => 'android', 'environment' => 'sandbox',
        'product_id' => 'identity_verification_credit', 'proof' => 'synthetic-sandbox-proof',
        'proof_hash' => hash('sha256', 'synthetic-sandbox-proof'), 'check_after' => now()->subMinute(),
    ]);
    $gateway = Mockery::mock(IdentityStoreGateway::class);
    $gateway->shouldReceive('environment')->andReturn('sandbox');
    $gateway->shouldReceive('configured')->with('ios')->andReturn(false);
    $gateway->shouldReceive('configured')->with('android')->andReturn(true);
    $gateway->shouldReceive('lookup')->once()->andReturn(['state' => 'reversed']);
    (new IdentityStoreCheckout($gateway))->reconcile();
    expect($purchase->fresh()->reversed_at)->not->toBeNull()->and($credit->fresh()->status)->toBe('revoked')
        ->and(currentBinding($attempt)->getAttributes())->toBe($before);
    Http::assertSentCount(1);
});

it('preserves an explicitly supplied manual hold while clearing prior activation on reselection', function (): void {
    $attempt = bindingAttempt();
    observeBinding($attempt);
    $new = bindingAttempt($attempt->user);
    $binding = currentBinding($attempt);
    $binding->update(['attempt_id' => $new->id, 'status' => BindingStatus::Revoked]);
    observeBinding($new);
    expect($binding->fresh()->status)->toBe(BindingStatus::Revoked)
        ->and($binding->fresh()->lifecycle_policy_version)->toBeNull();
});
