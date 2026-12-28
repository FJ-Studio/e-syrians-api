<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use App\Models\IdentitySandboxCredit;
use App\Models\IdentityVerificationCredit;
use App\Models\IdentityVerificationAttempt;
use App\Models\IdentityVerificationBinding;
use Tests\Support\IdentityEligibilityFixture;
use App\Enums\IdentityVerificationMatchStatus;
use App\Enums\IdentityVerificationBindingStatus;
use App\Services\IdentityVerificationEligibility;
use App\Services\IdentityVerificationDecisionSync;
use Symfony\Component\HttpKernel\Exception\HttpException;
use App\Enums\IdentityVerificationProviderDecision as Decision;

beforeEach(function (): void {
    $this->freezeSecond();
    Http::preventStrayRequests();
    Bus::fake();
    config([
        'identity-verification.reconciliation.enabled' => false,
        'identity-verification.enabled' => true,
        'identity-verification.didit.key' => 'synthetic-live-key',
        'identity-verification.didit.workflow' => '22222222-3333-4444-8555-666666666666',
    ]);
});

function eligibilityAttempt(?User $user = null, ?string $status = 'Approved', array $attributes = [], string $creditStatus = 'approved', bool $bound = true): IdentityVerificationAttempt
{
    $user ??= User::factory()->create(['verified_at' => null]);
    $credit = IdentityVerificationCredit::query()->forceCreate([
        'uuid' => (string) Str::uuid(), 'owner_id' => $user->id, 'status' => $creditStatus,
        'source' => IdentityVerificationCredit::SOURCE_PURCHASE, 'attempt_uuid' => (string) Str::uuid(),
        'provider_session_id' => (string) Str::uuid(),
    ]);

    $attempt = IdentityVerificationAttempt::query()->create([
        'uuid' => $credit->attempt_uuid, 'user_id' => $user->id, 'credit_id' => $credit->id,
        'provider_session_id' => $credit->provider_session_id,
        'workflow_id' => config('identity-verification.didit.workflow'),
        'provider_status' => $status, 'last_synced_at' => now(),
        'approved_at' => $status === 'Approved' ? now() : null,
        ...$attributes,
    ])->fresh();
    IdentityEligibilityFixture::observe($attempt);
    if ($bound && ($attempt->approved_at !== null || in_array($status, ['Approved', 'Kyc Expired'], true))) {
        IdentityEligibilityFixture::bind($attempt);
    }

    return $attempt->fresh();
}

it('evaluates exact provider decisions without mutating their meaning', function (?string $status, bool $previouslyApproved, Decision $decision, bool $eligible): void {
    $attempt = eligibilityAttempt(status: $status, attributes: ['approved_at' => $previouslyApproved ? now()->subDay() : null]);
    $result = resolve(IdentityVerificationEligibility::class)->evaluate($attempt->user);
    expect($result)->toBe([
        'eligible' => $eligible, 'decision' => $decision,
        'reason_code' => $status === 'Approved' ? ($previouslyApproved ? 'approved_binding_current' : 'approval_unrecorded') : 'provider_'.$decision->value,
        'attempt_id' => $attempt->id,
    ]);
    Http::assertNothingSent();
})->with([
    ['Approved', true, Decision::Approved, true], ['Approved', false, Decision::Approved, false],
    ['Declined', true, Decision::Withdrawn, false], ['Declined', false, Decision::Declined, false],
    ['In Review', true, Decision::Suspended, false], ['Resubmitted', true, Decision::Suspended, false],
    ['Not Started', true, Decision::Suspended, false], ['In Progress', true, Decision::Suspended, false],
    ['Awaiting User', true, Decision::Suspended, false], ['In Review', false, Decision::Pending, false],
    ['Kyc Expired', true, Decision::Expired, false], ['Expired', true, Decision::Incomplete, false],
    ['Abandoned', true, Decision::Incomplete, false], ['approved', true, Decision::Unknown, false],
    ['KYC Expired', true, Decision::Unknown, false], ['Future Status', true, Decision::Unknown, false],
    [null, false, Decision::Unknown, false],
]);

it('does not fall back to an older approval when the current verification stops qualifying', function (string $status, string $creditStatus, string $reason): void {
    $old = eligibilityAttempt(attributes: ['created_at' => now()->subMonth()]);
    $current = eligibilityAttempt($old->user, $status, ['approved_at' => now()->subDay()], $creditStatus);
    $result = resolve(IdentityVerificationEligibility::class)->evaluate($old->user);
    expect($result['eligible'])->toBeFalse()
        ->and($result['attempt_id'])->toBe($current->id)
        ->and($result['reason_code'])->toBe($reason);
})->with([
    ['Declined', 'approved', 'provider_withdrawn'], ['Kyc Expired', 'approved', 'provider_expired'],
    ['In Review', 'approved', 'provider_suspended'], ['Approved', 'revoked', 'credit_revoked'],
    ['Future Status', 'approved', 'provider_unknown'],
]);

it('keeps the current approval during a separate unfinished renewal', function (string $status): void {
    $current = eligibilityAttempt(attributes: ['created_at' => now()->subMonth()]);
    eligibilityAttempt($current->user, $status, ['approved_at' => null]);
    $result = resolve(IdentityVerificationEligibility::class)->evaluate($current->user);
    expect($result['eligible'])->toBeTrue()->and($result['attempt_id'])->toBe($current->id);
})->with(['Not Started', 'In Progress', 'In Review', 'Resubmitted', 'Declined', 'Expired', 'Abandoned']);

it('uses stable local attempt order rather than late first approval or observation times', function (): void {
    $old = eligibilityAttempt(attributes: [
        'created_at' => now()->subMonth(), 'approved_at' => now(), 'provider_updated_at' => now(),
    ]);
    $current = eligibilityAttempt($old->user, 'Declined', [
        'created_at' => now()->subWeek(), 'approved_at' => now()->subDay(), 'last_synced_at' => now()->subHour(),
    ]);
    $service = resolve(IdentityVerificationEligibility::class);
    expect($service->evaluate($old->user)['attempt_id'])->toBe($current->id)
        ->and($service->evaluate($old->user)['eligible'])->toBeFalse();
    $this->travel(1)->minutes();
    $old->update(['last_synced_at' => now(), 'provider_updated_at' => now()]);
    expect($service->evaluate($old->user)['attempt_id'])->toBe($current->id);
});

it('selects a newly approved renewal and does not let a later callback on the old attempt replace it', function (): void {
    $old = eligibilityAttempt();
    $new = eligibilityAttempt($old->user, 'In Review', ['approved_at' => null]);
    $service = resolve(IdentityVerificationEligibility::class);
    expect($service->evaluate($old->user)['attempt_id'])->toBe($old->id);
    $new->update(['provider_status' => 'Approved', 'approved_at' => now()]);
    IdentityEligibilityFixture::observe($new);
    IdentityEligibilityFixture::bind($new);
    $old->update(['provider_status' => 'Kyc Expired', 'last_synced_at' => now()]);
    expect($service->evaluate($old->user)['attempt_id'])->toBe($new->id)
        ->and($service->evaluate($old->user)['eligible'])->toBeTrue();
    $old->update(['provider_status' => 'Approved']);
    expect($service->evaluate($old->user)['attempt_id'])->toBe($new->id);
});

it('honors an existing explicit binding without selecting or activating another attempt', function (): void {
    $selected = eligibilityAttempt(status: 'Declined', attributes: ['approved_at' => now()->subDay()], bound: false);
    $new = eligibilityAttempt($selected->user, bound: false);
    $binding = IdentityVerificationBinding::query()->create([
        'user_id' => $selected->user_id, 'attempt_id' => $selected->id,
    ])->fresh();
    $before = $binding->getAttributes();
    $result = resolve(IdentityVerificationEligibility::class)->evaluate($selected->user);
    expect($result['attempt_id'])->toBe($selected->id)->not->toBe($new->id)
        ->and($result['eligible'])->toBeFalse()
        ->and($binding->fresh()->getAttributes())->toBe($before);
});

it('does not override a negative local binding with provider approval', function (IdentityVerificationBindingStatus $status): void {
    $attempt = eligibilityAttempt(bound: false);
    $binding = IdentityVerificationBinding::query()->create([
        'user_id' => $attempt->user_id, 'attempt_id' => $attempt->id, 'status' => $status,
    ]);
    $result = resolve(IdentityVerificationEligibility::class)->evaluate($attempt->user);
    expect($result['eligible'])->toBeFalse()->and($result['reason_code'])->toBe('binding_'.$status->value)
        ->and($binding->fresh()->status)->toBe($status);
})->with([IdentityVerificationBindingStatus::Suspended, IdentityVerificationBindingStatus::Revoked, IdentityVerificationBindingStatus::Expired]);

it('restores provider eligibility on confirmed reapproval but never restores a revoked entitlement', function (bool $revoked): void {
    $attempt = eligibilityAttempt(status: 'Declined', attributes: ['approved_at' => now()->subDay()], creditStatus: $revoked ? 'revoked' : 'declined');
    $service = resolve(IdentityVerificationEligibility::class);
    expect($service->evaluate($attempt->user)['eligible'])->toBeFalse();
    $attempt->update(['provider_status' => 'Approved', 'last_synced_at' => now()]);
    IdentityEligibilityFixture::observe($attempt);
    IdentityEligibilityFixture::bind($attempt);
    $result = $service->evaluate($attempt->user);
    expect($result['eligible'])->toBe(! $revoked)
        ->and($attempt->credit->fresh()->status)->toBe($revoked ? 'revoked' : 'declined');
})->with([false, true]);

it('accepts an observed approval independently of the old terminal wallet projection', function (string $status): void {
    $attempt = eligibilityAttempt(creditStatus: $status);
    expect(resolve(IdentityVerificationEligibility::class)->evaluate($attempt->user)['eligible'])->toBeTrue();
})->with(['creating', 'pending', 'in_review', 'approved', 'declined', 'expired']);

it('does not grant eligibility from an available or unknown entitlement state', function (string $status): void {
    $attempt = eligibilityAttempt(creditStatus: $status);
    $result = resolve(IdentityVerificationEligibility::class)->evaluate($attempt->user);
    expect($result['eligible'])->toBeFalse()->and($result['reason_code'])->toBe('credit_unavailable');
})->with(['available', 'unknown']);

it('does not infer expiry from past metadata or the age of an approval', function (): void {
    $attempt = eligibilityAttempt(attributes: [
        'approved_at' => now()->subYears(3), 'last_synced_at' => now()->subYears(2),
        'provider_expires_at' => now()->subDay(), 'document_expires_on' => now()->toDateString(),
    ]);
    $service = resolve(IdentityVerificationEligibility::class);
    expect($service->evaluate($attempt->user)['eligible'])->toBeTrue();
    $this->travel(2)->days();
    expect($service->evaluate($attempt->user)['eligible'])->toBeTrue();
    $attempt->update(['provider_status' => 'Kyc Expired', 'last_synced_at' => now()]);
    expect($service->evaluate($attempt->user)['eligible'])->toBeFalse()
        ->and($service->evaluate($attempt->user)['reason_code'])->toBe('provider_expired');
});

it('requires a correlated live observation rather than a raw approval string', function (array $attemptChanges, array $creditChanges, string $reason): void {
    $attempt = eligibilityAttempt();
    if ($attemptChanges !== []) {
        DB::table('identity_verification_attempts')->where('id', $attempt->id)->update($attemptChanges);
    }
    if ($creditChanges !== []) {
        DB::table('identity_verification_credits')->where('id', $attempt->credit_id)->update($creditChanges);
    }
    $result = resolve(IdentityVerificationEligibility::class)->evaluate($attempt->user);
    expect($result['eligible'])->toBeFalse()->and($result['reason_code'])->toBe($reason);
})->with([
    [['last_synced_at' => null], [], 'unobserved_attempt'],
    [['provider_session_id' => null], [], 'uncorrelated_attempt'],
    [['workflow_id' => null], [], 'uncorrelated_attempt'],
    [[], ['attempt_uuid' => '11111111-2222-4333-8444-555555555555'], 'uncorrelated_attempt'],
    [[], ['provider_session_id' => '11111111-2222-4333-8444-555555555555'], 'uncorrelated_attempt'],
]);

it('does not accept a credit now owned by another account', function (): void {
    $attempt = eligibilityAttempt();
    $attempt->credit()->update(['owner_id' => User::factory()->create()->id]);
    $result = resolve(IdentityVerificationEligibility::class)->evaluate($attempt->user);
    expect($result['eligible'])->toBeFalse()->and($result['reason_code'])->toBe('uncorrelated_attempt');
});

it('isolates sandbox and other-provider records from live eligibility', function (string $provider, string $environment): void {
    $attempt = eligibilityAttempt(bound: false);
    DB::table('identity_verification_attempts')->where('id', $attempt->id)->update(compact('provider', 'environment'));
    $result = resolve(IdentityVerificationEligibility::class)->evaluate($attempt->user);
    expect($result['eligible'])->toBeFalse()->and($result['reason_code'])->toBe('no_attempt');
})->with([['didit', 'sandbox'], ['other', 'live']]);

it('does not use a sandbox wallet approval as live evidence', function (): void {
    $user = User::factory()->create();
    IdentitySandboxCredit::query()->forceCreate([
        'uuid' => (string) Str::uuid(), 'owner_id' => $user->id, 'status' => 'approved',
        'source' => IdentitySandboxCredit::SOURCE_SELF_CLAIM, 'provider_session_id' => (string) Str::uuid(),
    ]);
    expect(resolve(IdentityVerificationEligibility::class)->evaluate($user)['reason_code'])->toBe('no_attempt');
});

it('never falls back when an explicit selection no longer references an eligible live attempt', function (): void {
    $old = eligibilityAttempt(bound: false);
    $selected = eligibilityAttempt($old->user, bound: false);
    IdentityVerificationBinding::query()->create(['user_id' => $old->user_id, 'attempt_id' => $selected->id]);
    DB::table('identity_verification_attempts')->where('id', $selected->id)->update(['environment' => 'sandbox']);
    $result = resolve(IdentityVerificationEligibility::class)->evaluate($old->user);
    expect($result['eligible'])->toBeFalse()->and($result['reason_code'])->toBe('binding_attempt_unavailable');
});

it('does not create or activate a binding or claim matching from provider eligibility', function (bool $bound): void {
    $attempt = eligibilityAttempt(bound: false);
    $binding = $bound ? IdentityVerificationBinding::query()->create([
        'user_id' => $attempt->user_id, 'attempt_id' => $attempt->id,
    ])->fresh() : null;
    $before = $binding?->getAttributes();
    expect(resolve(IdentityVerificationEligibility::class)->evaluate($attempt->user)['eligible'])->toBeFalse()
        ->and($binding?->fresh()->getAttributes())->toBe($before);
    $this->assertDatabaseCount('identity_verification_bindings', $bound ? 1 : 0);
    if ($binding !== null) {
        expect($binding->fresh()->status)->toBe(IdentityVerificationBindingStatus::Pending)
            ->and($binding->fresh()->match_status)->toBe(IdentityVerificationMatchStatus::Unchecked);
    }
})->with([false, true]);

it('marks legacy approval unresolved instead of silently importing or invalidating it', function (bool $renewal): void {
    $user = User::factory()->create(['verified_at' => null]);
    $credit = IdentityVerificationCredit::query()->forceCreate([
        'uuid' => (string) Str::uuid(), 'owner_id' => $user->id, 'status' => 'approved',
        'source' => IdentityVerificationCredit::SOURCE_PURCHASE, 'provider_session_id' => (string) Str::uuid(),
    ]);
    if ($renewal) {
        eligibilityAttempt($user, 'In Review');
    }
    $result = resolve(IdentityVerificationEligibility::class)->evaluate($user);
    expect($result)->toBe(['eligible' => false, 'decision' => Decision::Unknown,
        'reason_code' => 'legacy_approval_unresolved', 'attempt_id' => null]);
    expect($credit->fresh()->status)->toBe('approved');
    $this->assertDatabaseCount('identity_verification_attempts', $renewal ? 1 : 0);
    $this->getJson('/users/me', authHeader($user))->assertOk()->assertJsonPath('data.id_verification_approved', true);
})->with([false, true]);

it('does not let an unresolved legacy approval mask a modern withdrawal', function (): void {
    $attempt = eligibilityAttempt(status: 'Declined', attributes: ['approved_at' => now()->subDay()]);
    IdentityVerificationCredit::query()->forceCreate([
        'uuid' => (string) Str::uuid(), 'owner_id' => $attempt->user_id, 'status' => 'approved',
        'source' => IdentityVerificationCredit::SOURCE_PURCHASE, 'provider_session_id' => (string) Str::uuid(),
    ]);
    $result = resolve(IdentityVerificationEligibility::class)->evaluate($attempt->user);
    expect($result['reason_code'])->toBe('provider_withdrawn')->and($result['eligible'])->toBeFalse();
});

it('rechecks account deletion and credit state even when caller relations are cached', function (string $state): void {
    $attempt = eligibilityAttempt();
    $user = $attempt->user->load('identityVerificationAttempts.credit', 'identityVerificationBinding');
    $service = resolve(IdentityVerificationEligibility::class);
    expect($service->evaluate($user)['eligible'])->toBeTrue();
    match ($state) {
        'requested' => $user->newQuery()->whereKey($user->id)->update(['deletion_requested_at' => now()]),
        'scheduled' => $user->newQuery()->whereKey($user->id)->update(['deletion_scheduled_for' => now()->addDays(30)]),
        'soft_deleted' => $user->newQuery()->whereKey($user->id)->delete(),
        'hard_deleted' => $user->newQuery()->whereKey($user->id)->forceDelete(),
        'credit_revoked' => $attempt->credit()->update(['status' => 'revoked']),
    };
    $result = $service->evaluate($user);
    expect($result['eligible'])->toBeFalse()
        ->and($result['reason_code'])->toBe($state === 'credit_revoked' ? 'credit_revoked' : 'account_unavailable');
})->with(['requested', 'scheduled', 'soft_deleted', 'hard_deleted', 'credit_revoked']);

it('preserves the last confirmed eligibility when an authenticated refresh fails', function (string $status, int $httpStatus): void {
    $attempt = eligibilityAttempt(status: $status, attributes: ['approved_at' => now()->subDay()]);
    $service = resolve(IdentityVerificationEligibility::class);
    $before = $service->evaluate($attempt->user);
    Http::fake(['https://verification.didit.me/v3/session/*/decision/' => Http::response([], $httpStatus)]);
    expect(fn () => resolve(IdentityVerificationDecisionSync::class)->sync($attempt->id, 'manual_refresh'))->toThrow(HttpException::class);
    expect($service->evaluate($attempt->user))->toBe($before);
    Http::assertSentCount(1);
})->with([['Approved', 503], ['Approved', 429], ['Declined', 503], ['Kyc Expired', 503]]);

it('is read only and leaves matching bindings entitlements community permissions and API badges untouched', function (): void {
    $attempt = eligibilityAttempt(status: 'Declined', attributes: ['approved_at' => now()->subDay()], bound: false);
    $user = $attempt->user;
    $binding = IdentityVerificationBinding::query()->create(['user_id' => $user->id, 'attempt_id' => $attempt->id])->fresh();
    $before = [$user->getAttributes(), $attempt->getAttributes(), $attempt->credit->getAttributes(), $binding->getAttributes()];
    $writes = [];
    DB::listen(function ($query) use (&$writes): void {
        if (preg_match('/^\s*(insert|update|delete|create|alter|drop)\b/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });
    $service = resolve(IdentityVerificationEligibility::class);
    expect($service->evaluate($user)['eligible'])->toBeFalse();
    expect($service->evaluate($user)['eligible'])->toBeFalse();
    expect($writes)->toBe([])
        ->and([$user->fresh()->getAttributes(), $attempt->fresh()->getAttributes(), $attempt->credit->fresh()->getAttributes(), $binding->fresh()->getAttributes()])->toBe($before)
        ->and($binding->fresh()->match_status)->toBe(IdentityVerificationMatchStatus::Unchecked)
        ->and($binding->fresh()->status)->toBe(IdentityVerificationBindingStatus::Pending)
        ->and(config('identity-verification.reconciliation.enabled', false))->toBeFalse();
    $this->assertDatabaseCount('identity_verification_status_changes', 2);
    $this->assertDatabaseCount('identity_verification_credit_events', 0);
    Http::assertNothingSent();
    Bus::assertNothingDispatched();
    // The API still uses the old credit projection until checkpoint 2 is reviewed.
    $this->getJson('/users/me', authHeader($user))->assertOk()
        ->assertJsonPath('data.id_verification_approved', true)
        ->assertJsonPath('data.verification_badge', 'identity')
        ->assertJsonPath('data.community_verified_at', null);
    $this->getJson('/users/identity-verification', authHeader($user))->assertOk()->assertJsonPath('data.account_approved', true);
    $this->postJson('/polls', [], authHeader($user))->assertForbidden()->assertJsonPath('messages.0', 'you_are_not_verified');
});
