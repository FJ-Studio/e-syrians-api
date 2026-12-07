<?php

declare(strict_types=1);

use App\Models\Poll;
use App\Models\User;
use Illuminate\Support\Str;
use App\Models\FeatureRequest;
use App\Models\DiditWebhookEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use App\Services\DiditWebhookProcessor;
use App\Models\IdentityVerificationCredit;
use App\Models\IdentityVerificationAttempt;
use App\Models\IdentityVerificationBinding;
use App\Contracts\FileUploadServiceContract;
use App\Services\IdentityVerificationStatus;
use Tests\Support\IdentityEligibilityFixture;
use App\Services\IdentityVerificationEligibility;

beforeEach(function (): void {
    $this->freezeSecond();
    Http::preventStrayRequests();
    Bus::fake();
    config([
        'identity-verification.enforcement.enabled' => true,
        'identity-verification.reconciliation.enabled' => false,
        'identity-verification.enabled' => true,
        'identity-verification.didit.key' => 'synthetic-live-key',
        'identity-verification.didit.workflow' => '22222222-3333-4444-8555-666666666666',
    ]);
    Cache::forget('verified_first_registrant_uuids');
});

function enforcementAttempt(?User $user = null, string $status = 'Approved', array $attributes = [], string $creditStatus = 'approved', bool $bound = true): IdentityVerificationAttempt
{
    $user ??= User::factory()->create(['verified_at' => null]);
    $credit = IdentityVerificationCredit::query()->forceCreate([
        'uuid' => (string) Str::uuid(), 'owner_id' => $user->id, 'status' => $creditStatus,
        'source' => IdentityVerificationCredit::SOURCE_PURCHASE, 'attempt_uuid' => (string) Str::uuid(),
        'provider_session_id' => (string) Str::uuid(),
    ]);

    $attempt = IdentityVerificationAttempt::query()->create([
        'uuid' => $credit->attempt_uuid, 'user_id' => $user->id, 'credit_id' => $credit->id,
        'provider_session_id' => $credit->provider_session_id, 'workflow_id' => (string) Str::uuid(),
        'application_id' => '11111111-2222-4333-8444-555555555555',
        'provider_status' => $status, 'last_synced_at' => now(), 'approved_at' => now()->subDay(),
        ...$attributes,
    ])->fresh();
    IdentityEligibilityFixture::observe($attempt);
    if ($bound && ($attempt->approved_at !== null || in_array($status, ['Approved', 'Kyc Expired'], true))) {
        IdentityEligibilityFixture::bind($attempt);
    }

    return $attempt->fresh();
}

function enforcementDecision(IdentityVerificationAttempt $attempt, string $status, int $httpStatus = 200): void
{
    $registered = app()->bound('enforcement-provider-fixture');
    app()->instance('enforcement-provider-fixture', ['body' => [
        'session_id' => $attempt->provider_session_id, 'session_kind' => 'user',
        'workflow_id' => $attempt->workflow_id, 'vendor_data' => $attempt->uuid,
        'environment' => 'live', 'status' => $status,
        'id_verifications' => [['node_id' => 'synthetic-reader-document', 'status' => 'Approved',
            'first_name' => $attempt->user->name, 'last_name' => $attempt->user->surname, 'date_of_birth' => $attempt->user->birth_date]],
    ], 'status' => $httpStatus]);
    if (! $registered) {
        Http::fake(['https://verification.didit.me/v3/session/*/decision/' => static function () {
            $fixture = resolve('enforcement-provider-fixture');

            return Http::response($fixture['body'], $fixture['status']);
        }]);
    }
}

it('keeps enforcement off in shipped configuration and does not evaluate observations while disabled', function (): void {
    $configuration = require base_path('config/identity-verification.php');
    expect($configuration['enforcement']['enabled'])->toBeFalse();
    config(['identity-verification.enforcement.enabled' => false]);
    $attempt = enforcementAttempt(status: 'Declined');
    $reads = [];
    DB::listen(function ($query) use (&$reads): void {
        if (preg_match('/identity_verification_(attempts|bindings)/', $query->sql) === 1) {
            $reads[] = $query->sql;
        }
    });
    $this->getJson('/users/me', authHeader($attempt->user))->assertOk()
        ->assertJsonPath('data.id_verification_approved', true)->assertJsonPath('data.verification_badge', 'identity');
    $this->getJson('/users/identity-verification', authHeader($attempt->user))->assertOk()
        ->assertJsonPath('data.account_approved', true);
    expect($reads)->toBe([]);
});

it('projects the same current eligibility into public owner bootstrap and wallet responses', function (string $status, bool $approved): void {
    $attempt = enforcementAttempt(status: $status);
    $this->getJson('/users/verify/'.$attempt->user->uuid)->assertOk()
        ->assertJsonPath('data.verification_badge', $approved ? 'identity' : null)
        ->assertJsonMissingPath('data.id_verification_approved');
    $headers = authHeader($attempt->user);
    foreach (['/users/me', '/users/session-bootstrap'] as $path) {
        $this->getJson($path, $headers)->assertOk()
            ->assertJsonPath('data.id_verification_approved', $approved)
            ->assertJsonPath('data.verification_badge', $approved ? 'identity' : null)
            ->assertJsonPath('data.community_verified_at', null)
            ->assertJsonMissingPath('data.reason_code')->assertJsonMissingPath('data.attempt_id')
            ->assertJsonMissingPath('data.identity_verification_eligibility_exists');
    }
    $this->getJson('/users/identity-verification', $headers)->assertOk()->assertJsonPath('data.account_approved', $approved);
    expect($attempt->credit->fresh()->status)->toBe('approved');
    Http::assertNothingSent();
    Bus::assertNothingDispatched();
})->with([
    ['Approved', true], ['Declined', false], ['Kyc Expired', false], ['In Review', false],
    ['Resubmitted', false], ['Expired', false], ['Abandoned', false], ['Future Status', false],
]);

it('updates all public author surfaces without changing community verification or exposing private state', function (): void {
    $this->mock(FileUploadServiceContract::class)->shouldReceive('temporaryUrl')->andReturn('https://example.test/avatar.png');
    $user = User::factory()->create([
        'verified_at' => now(), 'verification_reason' => 'first_registrant',
        'avatar' => 'avatars/synthetic.png', 'website' => 'https://example.test',
    ]);
    $attempt = enforcementAttempt($user, 'Kyc Expired');
    $communityBefore = $user->fresh()->getRawOriginal('verified_at');
    $poll = Poll::forceCreate([
        'question' => 'Synthetic enforcement poll?', 'created_by' => $user->id,
        'start_date' => now()->subDay(), 'end_date' => now()->addDay(), 'max_selections' => 1,
        'reveal_results' => 'before-voting',
    ]);
    $feature = FeatureRequest::forceCreate([
        'title' => 'Synthetic enforcement feature', 'description' => 'Check current author badges.', 'created_by' => $user->id,
    ]);
    foreach ([
        ['/users/first', 'data.0'], ['/polls', 'data.polls.0.user'], ['/polls/'.$poll->id, 'data.user'],
        ['/feature-requests', 'data.feature_requests.0.user'], ['/feature-requests/'.$feature->id, 'data.user'],
    ] as [$path, $prefix]) {
        $this->getJson($path)->assertOk()->assertJsonPath($prefix.'.uuid', (string) $user->uuid)
            ->assertJsonPath($prefix.'.verification_badge', 'community')
            ->assertJsonMissingPath($prefix.'.id_verification_approved')
            ->assertJsonMissingPath($prefix.'.provider_session_id')->assertJsonMissingPath($prefix.'.attempt_id')
            ->assertJsonMissingPath($prefix.'.reason_code')->assertJsonMissingPath($prefix.'.approved_identity_checks_exists')
            ->assertJsonMissingPath($prefix.'.identity_verification_eligibility_exists');
    }
    $this->getJson('/users/my-polls', authHeader($user))->assertOk()
        ->assertJsonPath('data.polls.0.user', null);
    expect($user->fresh()->getRawOriginal('verified_at'))->toBe($communityBefore)
        ->and($attempt->credit->fresh()->status)->toBe('approved');
    Cache::forget('verified_first_registrant_uuids');
});

it('can show an authenticated approval before the old wallet status is manually refreshed', function (string $creditStatus): void {
    $attempt = enforcementAttempt(creditStatus: $creditStatus);
    $this->getJson('/users/verify/'.$attempt->user->uuid)->assertOk()->assertJsonPath('data.verification_badge', 'identity');
    $headers = authHeader($attempt->user);
    $this->getJson('/users/me', $headers)->assertOk()->assertJsonPath('data.id_verification_approved', true);
    $this->getJson('/users/identity-verification', $headers)->assertOk()->assertJsonPath('data.account_approved', true);
    expect($attempt->credit->fresh()->status)->toBe($creditStatus);
})->with(['pending', 'in_review', 'declined', 'expired']);

it('does not fall back to older approval and supports suspension reapproval and financial revocation', function (): void {
    $old = enforcementAttempt(attributes: ['created_at' => now()->subMonth()]);
    $current = enforcementAttempt($old->user);
    $headers = authHeader($old->user);
    foreach ([['Declined', false], ['In Review', false], ['Approved', true], ['Kyc Expired', false], ['Approved', true]] as [$status, $approved]) {
        $current->update(['provider_status' => $status]);
        IdentityEligibilityFixture::observe($current);
        IdentityEligibilityFixture::bind($current);
        $this->getJson('/users/me', $headers)->assertOk()->assertJsonPath('data.id_verification_approved', $approved);
        $this->getJson('/users/identity-verification', $headers)->assertOk()->assertJsonPath('data.account_approved', $approved);
    }
    $current->credit()->update(['status' => 'revoked']);
    $this->getJson('/users/me', $headers)->assertOk()->assertJsonPath('data.id_verification_approved', false);
    $this->getJson('/users/identity-verification', $headers)->assertOk()->assertJsonPath('data.account_approved', false);
});

it('requires legacy approvals to establish a matched binding when enforcement is enabled', function (): void {
    $user = User::factory()->create(['verified_at' => null]);
    IdentityVerificationCredit::query()->forceCreate([
        'uuid' => (string) Str::uuid(), 'owner_id' => $user->id, 'status' => 'approved',
        'source' => IdentityVerificationCredit::SOURCE_PURCHASE, 'provider_session_id' => (string) Str::uuid(),
    ]);
    $service = resolve(IdentityVerificationEligibility::class);
    expect($service->evaluate($user)['reason_code'])->toBe('legacy_approval_unresolved')
        ->and($service->evaluate($user)['eligible'])->toBeFalse();
    $headers = authHeader($user);
    $this->getJson('/users/me', $headers)->assertOk()->assertJsonPath('data.id_verification_approved', false);
    $this->assertDatabaseCount('identity_verification_attempts', 0);
    enforcementAttempt($user, 'Declined');
    $this->getJson('/users/me', $headers)->assertOk()->assertJsonPath('data.id_verification_approved', false);
});

it('keeps pending-deletion bootstrap reachable without projecting identity eligibility', function (): void {
    $attempt = enforcementAttempt();
    $user = $attempt->user;
    $headers = authHeader($user);
    $user->update(['deletion_requested_at' => now(), 'deletion_scheduled_for' => now()->addDays(30)]);
    $this->getJson('/users/session-bootstrap', $headers)->assertOk()->assertJsonPath('data.id_verification_approved', false);
    $this->getJson('/users/me', $headers)->assertForbidden();
});

it('has an immediate disabled-flag rollback without retaining a decision cache', function (): void {
    $attempt = enforcementAttempt(status: 'Declined');
    $headers = authHeader($attempt->user);
    foreach ([false, true, false] as $enabled) {
        config(['identity-verification.enforcement.enabled' => $enabled]);
        $this->getJson('/users/me', $headers)->assertOk()->assertJsonPath('data.id_verification_approved', ! $enabled);
    }
});

it('keeps community participation independent from a matched identity badge', function (): void {
    $attempt = enforcementAttempt();
    $binding = IdentityVerificationBinding::query()->where('user_id', $attempt->user_id)->sole();
    $before = $binding->getAttributes();
    $headers = authHeader($attempt->user);
    $this->getJson('/users/me', $headers)->assertOk()->assertJsonPath('data.id_verification_approved', true);
    foreach (['/polls', '/polls/vote', '/polls/react', '/feature-requests', '/feature-requests/vote'] as $path) {
        $this->postJson($path, [], $headers)->assertForbidden()->assertJsonPath('messages.0', 'you_are_not_verified');
    }
    expect($binding->fresh()->getAttributes())->toBe($before)
        ->and(config('identity-verification.reconciliation.enabled'))->toBeFalse();
    $this->assertDatabaseCount('identity_verification_status_changes', 1);
    $this->assertDatabaseCount('identity_verification_credit_events', 0);
});

it('fails closed for an unknown local binding status rather than causing an API error', function (): void {
    $attempt = enforcementAttempt();
    $binding = IdentityVerificationBinding::query()->where('user_id', $attempt->user_id)->sole();
    DB::table('identity_verification_bindings')->where('id', $binding->id)->update(['status' => 'future_status']);
    $this->getJson('/users/me', authHeader($attempt->user))->assertOk()->assertJsonPath('data.id_verification_approved', false);
});

it('shares exact single and batch decisions with bounded candidate reads and query count', function (): void {
    $users = collect();
    foreach (range(1, 8) as $index) {
        $user = User::factory()->create(['verified_at' => null]);
        $users->push($user);
        foreach (range(1, 7) as $age) {
            enforcementAttempt($user, attributes: ['created_at' => now()->subDays($age)]);
        }
        enforcementAttempt($user, $index % 2 === 0 ? 'Kyc Expired' : 'Approved');
        enforcementAttempt($user, 'In Review', ['approved_at' => null]);
    }
    $service = resolve(IdentityVerificationEligibility::class);
    $expected = $users->mapWithKeys(fn (User $user): array => [$user->id => $service->evaluate($user)])->all();
    $retrieved = [];
    IdentityVerificationAttempt::retrieved(function (IdentityVerificationAttempt $attempt) use (&$retrieved): void {
        $retrieved[] = $attempt->id;
    });
    DB::enableQueryLog();
    try {
        DB::flushQueryLog();
        $batch = $service->evaluateMany($users);
        expect($batch)->toBe($expected)->and(DB::getQueryLog())->toHaveCount(5)
            ->and(count($retrieved))->toBeLessThanOrEqual(3 * $users->count());
        DB::flushQueryLog();
        expect($service->evaluateMany([]))->toBe([])->and(DB::getQueryLog())->toBe([]);
        resolve(IdentityVerificationStatus::class)->preload($users);
        DB::flushQueryLog();
        foreach ($users as $user) {
            expect(resolve(IdentityVerificationStatus::class)->approved($user))->toBe($expected[$user->id]['eligible'])
                ->and($user->isDirty(IdentityVerificationStatus::ATTRIBUTE))->toBeFalse()
                ->and($user->toArray())->not->toHaveKey(IdentityVerificationStatus::ATTRIBUTE);
        }
        expect(DB::getQueryLog())->toBe([]);
    } finally {
        DB::disableQueryLog();
    }
    // A later read must overwrite a preloaded value rather than retaining it.
    IdentityVerificationCredit::query()->where('owner_id', $users->first()->id)->update(['status' => 'revoked']);
    resolve(IdentityVerificationStatus::class)->preload($users);
    expect(resolve(IdentityVerificationStatus::class)->approved($users->first()))->toBeFalse();
});

it('keeps identity queries bounded on actual multi-author list responses', function (): void {
    foreach (range(1, 6) as $index) {
        $attempt = enforcementAttempt(status: $index % 2 === 0 ? 'Declined' : 'Approved');
        Poll::forceCreate([
            'question' => 'Synthetic list poll '.$index, 'created_by' => $attempt->user_id,
            'start_date' => now()->subDay(), 'end_date' => now()->addDay(), 'max_selections' => 1,
            'reveal_results' => 'before-voting',
        ]);
        FeatureRequest::forceCreate([
            'title' => 'Synthetic list feature '.$index, 'description' => 'Check batch author status.', 'created_by' => $attempt->user_id,
        ]);
    }
    DB::enableQueryLog();
    try {
        foreach ([['/polls', 'data.polls'], ['/feature-requests', 'data.feature_requests']] as [$path, $prefix]) {
            DB::flushQueryLog();
            $response = $this->getJson($path)->assertOk()->assertJsonCount(6, $prefix);
            $queries = collect(DB::getQueryLog())->filter(static fn (array $query): bool =>
                preg_match('/identity_verification_(attempts|bindings)/', $query['query']) === 1);
            expect($queries->count())->toBe(3);
            foreach ($response->json($prefix) as $item) {
                $expected = str_ends_with($item['question'] ?? $item['title'], '2')
                    || str_ends_with($item['question'] ?? $item['title'], '4')
                    || str_ends_with($item['question'] ?? $item['title'], '6');
                expect($item['user']['verification_badge'] ?? null)->toBe($expected ? null : 'identity');
            }
        }
    } finally {
        DB::disableQueryLog();
    }
});

it('chunks large batches and handles duplicate unsaved and missing accounts without extra per-user queries', function (): void {
    $users = User::factory()->count(101)->create(['verified_at' => null]);
    $missing = User::factory()->create();
    $missing->forceDelete();
    $input = $users->concat([$users->first(), new User(), $missing]);
    DB::enableQueryLog();
    try {
        DB::flushQueryLog();
        $results = resolve(IdentityVerificationEligibility::class)->evaluateMany($input);
        expect($results)->toHaveCount(102)->and(count(DB::getQueryLog()))->toBeLessThanOrEqual(10)
            ->and($results[$users->first()->id]['reason_code'])->toBe('no_attempt')
            ->and($results[$users->last()->id]['reason_code'])->toBe('no_attempt')
            ->and($results[$missing->id]['reason_code'])->toBe('account_unavailable');
    } finally {
        DB::disableQueryLog();
    }
});

it('does not regrant on new observations while the matching writer is paused', function (string $source): void {
    $attempt = enforcementAttempt();
    $binding = IdentityVerificationBinding::query()->where('user_id', $attempt->user_id)->sole();
    $beforeBinding = $binding->getAttributes();
    $beforeCredit = $attempt->credit->getAttributes();
    $headers = authHeader($attempt->user);
    foreach ([['Declined', false], ['Approved', false], ['Kyc Expired', false], ['Approved', false], ['Resubmitted', false]] as [$status, $approved]) {
        $this->travel(1)->seconds();
        enforcementDecision($attempt, $status);
        if ($source === 'manual_refresh') {
            $this->postJson('/users/identity-verification/'.$attempt->credit->uuid.'/refresh', [], $headers)
                ->assertOk()->assertJsonPath('data.account_approved', $approved);
        } else {
            $event = DiditWebhookEvent::query()->create([
                'event_id' => (string) Str::uuid(), 'attempt_id' => $attempt->id,
                'session_id' => $attempt->provider_session_id, 'application_id' => $attempt->application_id,
                'event_type' => 'status.updated', 'announced_status' => 'Approved',
                'provider_updated_at' => now(), 'received_at' => now(),
            ]);
            resolve(DiditWebhookProcessor::class)->process($event->id);
            resolve(DiditWebhookProcessor::class)->process($event->id);
            expect($event->fresh()->status)->toBe('processed');
        }
        $this->getJson('/users/me', $headers)->assertOk()->assertJsonPath('data.id_verification_approved', $approved);
        $this->getJson('/users/identity-verification', $headers)->assertOk()->assertJsonPath('data.account_approved', $approved);
    }
    if ($source === 'webhook') {
        $stale = DiditWebhookEvent::query()->create([
            'event_id' => (string) Str::uuid(), 'attempt_id' => $attempt->id,
            'session_id' => $attempt->provider_session_id, 'application_id' => $attempt->application_id,
            'event_type' => 'status.updated', 'announced_status' => 'Approved',
            'provider_updated_at' => now()->subHour(), 'received_at' => now(),
        ]);
        resolve(DiditWebhookProcessor::class)->process($stale->id);
        expect($stale->fresh()->status)->toBe('ignored');
        $this->getJson('/users/me', $headers)->assertOk()->assertJsonPath('data.id_verification_approved', false);
    }
    expect($binding->fresh()->getAttributes())->toBe($beforeBinding)
        ->and($attempt->credit->fresh()->getAttributes())->toBe($beforeCredit);
    $this->assertDatabaseCount('identity_verification_status_changes', 6);
    $this->assertDatabaseCount('identity_verification_credit_events', 0);
    Http::assertSentCount(5);
})->with(['manual_refresh', 'webhook']);

it('keeps the last confirmed API status when a real refresh fails instead of treating an outage as withdrawal', function (string $status, bool $approved): void {
    $attempt = enforcementAttempt(status: $status);
    $before = $attempt->getAttributes();
    $headers = authHeader($attempt->user);
    enforcementDecision($attempt, 'Declined', 503);
    $response = $this->postJson('/users/identity-verification/'.$attempt->credit->uuid.'/refresh', [], $headers);
    expect($response->status())->toBeGreaterThanOrEqual(500);
    $this->getJson('/users/me', $headers)->assertOk()->assertJsonPath('data.id_verification_approved', $approved);
    $this->getJson('/users/identity-verification', $headers)->assertOk()->assertJsonPath('data.account_approved', $approved);
    expect($attempt->fresh()->getAttributes())->toBe($before);
    $this->assertDatabaseCount('identity_verification_status_changes', $status === 'Approved' ? 1 : 2);
    Http::assertSentCount(1);
})->with([['Approved', true], ['Kyc Expired', false]]);

it('keeps total My Polls queries bounded without serializing its owner for every row', function (bool $enabled): void {
    config(['identity-verification.enforcement.enabled' => $enabled]);
    $attempt = enforcementAttempt();
    foreach (range(1, 25) as $index) {
        Poll::forceCreate([
            'question' => 'Synthetic owner poll '.$index, 'created_by' => $attempt->user_id,
            'start_date' => now()->subDay(), 'end_date' => now()->addDay(), 'max_selections' => 1,
            'reveal_results' => 'before-voting',
        ]);
    }
    $headers = authHeader($attempt->user);
    DB::enableQueryLog();
    try {
        DB::flushQueryLog();
        $response = $this->getJson('/users/my-polls', $headers)->assertOk()->assertJsonCount(25, 'data.polls');
        // Whole endpoint budget: the old repeated owner resources alone added
        // at least 150 count queries, even when enforcement was disabled.
        expect(count(DB::getQueryLog()))->toBeLessThanOrEqual(90);
        foreach ($response->json('data.polls') as $poll) {
            expect($poll['user'])->toBeNull();
        }
    } finally {
        DB::disableQueryLog();
    }
})->with([false, true]);

it('does not let an earlier approval mask a first authenticated identity expiry', function (bool $legacy): void {
    config(['identity-verification.matching.enabled' => true]);
    $user = User::factory()->create(['name' => 'Feras', 'surname' => 'Jobeir', 'birth_date' => '1990-04-12', 'verified_at' => null]);
    if ($legacy) {
        IdentityVerificationCredit::query()->forceCreate([
            'uuid' => (string) Str::uuid(), 'owner_id' => $user->id, 'status' => 'approved',
            'source' => IdentityVerificationCredit::SOURCE_PURCHASE, 'provider_session_id' => (string) Str::uuid(),
        ]);
    } else {
        enforcementAttempt($user, attributes: ['created_at' => now()->subMonth()]);
    }
    $expired = enforcementAttempt($user, 'Not Started', ['approved_at' => null, 'last_synced_at' => null], 'pending');
    $headers = authHeader($user);
    enforcementDecision($expired, 'Kyc Expired');
    $this->postJson('/users/identity-verification/'.$expired->credit->uuid.'/refresh', [], $headers)
        ->assertOk()->assertJsonPath('data.account_approved', false);
    expect($expired->fresh()->approved_at)->toBeNull();
    $service = resolve(IdentityVerificationEligibility::class);
    expect($service->evaluate($user)['attempt_id'])->toBe($expired->id)
        ->and($service->evaluate($user)['reason_code'])->toBe('binding_expired');

    // A later unfinished renewal or reversible provider status must not erase
    // the known expiry and cause the old legacy/modern approval to reappear.
    $renewal = enforcementAttempt($user, 'In Progress', ['approved_at' => null, 'last_synced_at' => null], 'pending');
    enforcementDecision($expired, 'Resubmitted');
    $this->postJson('/users/identity-verification/'.$expired->credit->uuid.'/refresh', [], $headers)
        ->assertOk()->assertJsonPath('data.account_approved', false);
    $this->getJson('/users/me', $headers)->assertOk()->assertJsonPath('data.id_verification_approved', false);
    expect($service->evaluateMany([$user])[$user->id]['attempt_id'])->toBe($expired->id);

    enforcementDecision($renewal, 'Approved');
    $this->postJson('/users/identity-verification/'.$renewal->credit->uuid.'/refresh', [], $headers)
        ->assertOk()->assertJsonPath('data.account_approved', true);
    enforcementDecision($expired, 'Kyc Expired');
    $this->postJson('/users/identity-verification/'.$expired->credit->uuid.'/refresh', [], $headers)
        ->assertOk()->assertJsonPath('data.account_approved', true);
    expect($service->evaluate($user)['attempt_id'])->toBe($renewal->id);
})->with([true, false]);

it('does not treat an unobserved expiry or legacy approval as a current matched identity', function (): void {
    $user = User::factory()->create(['verified_at' => null]);
    IdentityVerificationCredit::query()->forceCreate([
        'uuid' => (string) Str::uuid(), 'owner_id' => $user->id, 'status' => 'approved',
        'source' => IdentityVerificationCredit::SOURCE_PURCHASE, 'provider_session_id' => (string) Str::uuid(),
    ]);
    enforcementAttempt($user, 'Kyc Expired', ['approved_at' => null, 'last_synced_at' => null], bound: false);
    $this->getJson('/users/me', authHeader($user))->assertOk()->assertJsonPath('data.id_verification_approved', false);
    expect(resolve(IdentityVerificationEligibility::class)->evaluate($user)['reason_code'])->toBe('legacy_approval_unresolved');
});
