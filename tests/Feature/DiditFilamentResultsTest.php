<?php

declare(strict_types=1);

use App\Models\User;
use Livewire\Livewire;
use Illuminate\Support\Str;
use Filament\Facades\Filament;
use App\Models\DiditWebhookEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use App\Models\IdentityVerificationCredit;
use App\Models\IdentityVerificationAttempt;
use App\Models\IdentityVerificationBinding;
use App\Enums\IdentityVerificationMatchStatus;
use App\Enums\IdentityVerificationBindingStatus;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Filament\Resources\IdentityVerificationAttempts\IdentityVerificationAttemptResource;
use App\Filament\Resources\IdentityVerificationAttempts\Pages\ViewIdentityVerificationAttempt;
use App\Filament\Resources\Users\RelationManagers\IdentityVerificationAttemptsRelationManager;
use App\Filament\Resources\IdentityVerificationAttempts\Pages\ListIdentityVerificationAttempts;
use App\Filament\Resources\IdentityVerificationAttempts\RelationManagers\StatusChangesRelationManager;
use App\Filament\Resources\IdentityVerificationAttempts\RelationManagers\WebhookEventsRelationManager;

beforeEach(function (): void {
    $this->freezeSecond();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(User::factory()->create()->assignRole('admin'));
    Http::preventStrayRequests();
    Bus::fake();
    config([
        'identity-verification.matching.enabled' => false,
        'identity-verification.enforcement.enabled' => false,
        'identity-verification.reconciliation.enabled' => false,
    ]);
});

function filamentDiditAttempt(?User $user = null, array $attributes = []): IdentityVerificationAttempt
{
    $user ??= User::factory()->create();
    $credit = IdentityVerificationCredit::query()->forceCreate([
        'uuid' => (string) Str::uuid(), 'owner_id' => $user->id,
        'source' => IdentityVerificationCredit::SOURCE_ADMIN_GRANT,
    ]);

    return IdentityVerificationAttempt::query()->create([
        'user_id' => $user->id, 'credit_id' => $credit->id,
        'provider_session_id' => (string) Str::uuid(),
        'provider_status' => 'Approved', 'approved_at' => now(), 'last_synced_at' => now(),
        ...$attributes,
    ]);
}

it('lists and filters stored Didit results without exposing identity claims or unrelated account credentials', function (): void {
    $approved = filamentDiditAttempt(attributes: ['verified_identity' => ['given_names' => 'PRIVATE VERIFIED NAME']]);
    $declined = filamentDiditAttempt(attributes: ['provider_status' => 'Declined']);

    Livewire::test(ListIdentityVerificationAttempts::class)
        ->assertSuccessful()->assertCanSeeTableRecords([$approved, $declined])
        ->assertTableColumnDoesNotExist('verified_identity')->assertTableColumnDoesNotExist('user.email')
        ->assertDontSee('PRIVATE VERIFIED NAME')
        ->filterTable('provider_status', 'Declined')
        ->assertCanSeeTableRecords([$declined])->assertCanNotSeeTableRecords([$approved]);

    Livewire::test(ListIdentityVerificationAttempts::class)->searchTable($approved->provider_session_id)
        ->assertCanSeeTableRecords([$approved])->assertCanNotSeeTableRecords([$declined]);
    Http::assertNothingSent();
    Bus::assertNothingDispatched();
});

it('shows minimal saved claims and separates provider approval from a selected binding and matching outcome', function (): void {
    $attempt = filamentDiditAttempt(attributes: [
        'verified_identity' => ['given_names' => 'Synthetic Given', 'family_name' => 'Synthetic Family', 'birth_date' => '1990-04-12'],
        'provider_expires_at' => now()->addYear(), 'document_expires_on' => '2030-04-12',
        'reconciliation_last_error_code' => 'provider_unavailable',
    ]);
    $binding = IdentityVerificationBinding::query()->create([
        'user_id' => $attempt->user_id, 'attempt_id' => $attempt->id,
        'status' => IdentityVerificationBindingStatus::Suspended,
        'match_status' => IdentityVerificationMatchStatus::NeedsReview,
        'profile_fingerprint' => 'PRIVATE FINGERPRINT', 'reason_code' => 'name_ambiguous',
    ]);
    $before = $attempt->fresh()->getRawOriginal();
    $bindingBefore = $binding->fresh()->getRawOriginal();

    Livewire::test(ViewIdentityVerificationAttempt::class, ['record' => $attempt->uuid])
        ->assertSuccessful()->assertSee('Exact Didit status')->assertSee('Approved')
        ->assertSee('suspended')->assertSee('needs_review')->assertSee('name_ambiguous')
        ->assertSee('Synthetic Given')->assertSee('Synthetic Family')->assertSee('1990-04-12')
        ->assertSee('provider_unavailable')->assertDontSee('PRIVATE FINGERPRINT')
        ->assertActionDoesNotExist('edit')->assertActionDoesNotExist('delete');

    expect($attempt->fresh()->getRawOriginal())->toBe($before)
        ->and($binding->fresh()->getRawOriginal())->toBe($bindingBefore)
        ->and(config('identity-verification.matching.enabled'))->toBeFalse()
        ->and(config('identity-verification.enforcement.enabled'))->toBeFalse()
        ->and(config('identity-verification.reconciliation.enabled'))->toBeFalse();
    Http::assertNothingSent();
    Bus::assertNothingDispatched();
});

it('handles missing evidence, no binding and an unknown future Didit status honestly', function (): void {
    $attempt = filamentDiditAttempt(attributes: ['provider_status' => 'Future provider decision', 'approved_at' => null, 'last_synced_at' => null]);

    Livewire::test(ViewIdentityVerificationAttempt::class, ['record' => $attempt->uuid])
        ->assertSuccessful()->assertSee('Future provider decision')->assertSee('unknown')
        ->assertSee('Not selected')->assertSee('Not collected')->assertSee('Never');
    $this->assertDatabaseCount('identity_verification_bindings', 0);
    Http::assertNothingSent();
    Bus::assertNothingDispatched();
});

it('shows only the selected attempts own binding and scopes the user results tab to its account', function (): void {
    $user = User::factory()->create();
    $old = filamentDiditAttempt($user);
    $current = filamentDiditAttempt($user);
    $other = filamentDiditAttempt();
    IdentityVerificationBinding::query()->create(['user_id' => $user->id, 'attempt_id' => $current->id]);

    Livewire::test(ViewIdentityVerificationAttempt::class, ['record' => $old->uuid])
        ->assertSuccessful()->assertSee('Not selected');
    Livewire::test(IdentityVerificationAttemptsRelationManager::class, ['ownerRecord' => $user, 'pageClass' => ViewUser::class])
        ->assertSuccessful()->assertCanSeeTableRecords([$old, $current])->assertCanNotSeeTableRecords([$other])
        ->assertTableActionDoesNotExist('edit')->assertTableActionDoesNotExist('delete');
    Livewire::test(ViewUser::class, ['record' => $user->uuid])->assertSuccessful()
        ->assertSeeLivewire(IdentityVerificationAttemptsRelationManager::class);
});

it('paginates attempt scoped status history and webhook processing without mutation actions', function (): void {
    $attempt = filamentDiditAttempt();
    $other = filamentDiditAttempt();
    $observations = collect();
    $events = collect();
    foreach (range(1, 12) as $index) {
        $observations->push($attempt->statusChanges()->create([
            'provider_status' => 'Approved', 'source' => 'webhook', 'observed_at' => now()->addSeconds($index),
        ]));
        $events->push($attempt->webhookEvents()->create([
            'event_id' => (string) Str::uuid(), 'session_id' => $attempt->provider_session_id,
            'application_id' => (string) Str::uuid(), 'event_type' => 'status.updated',
            'announced_status' => 'Approved', 'status' => 'failed', 'last_error_code' => 'provider_unavailable',
            'provider_updated_at' => now(), 'received_at' => now()->addSeconds($index),
        ]));
    }
    $foreignObservation = $other->statusChanges()->create([
        'provider_status' => 'Declined', 'source' => 'manual_refresh', 'observed_at' => now(),
    ]);
    $foreignEvent = DiditWebhookEvent::query()->create([
        ...$events->first()->getAttributes(), 'id' => null, 'attempt_id' => $other->id,
        'session_id' => $other->provider_session_id, 'event_id' => (string) Str::uuid(),
    ]);

    foreach ([StatusChangesRelationManager::class => $observations, WebhookEventsRelationManager::class => $events] as $manager => $records) {
        $foreign = $manager === StatusChangesRelationManager::class ? $foreignObservation : $foreignEvent;
        $page = Livewire::test($manager, ['ownerRecord' => $attempt, 'pageClass' => ViewIdentityVerificationAttempt::class])
            ->assertSuccessful()->set('tableRecordsPerPage', 5)
            ->assertCanSeeTableRecords($records->slice(7))->assertCanNotSeeTableRecords([$records->first(), $foreign]);
        $page->call('gotoPage', 3, $page->instance()->getTablePaginationPageName())->assertCanSeeTableRecords($records->slice(0, 2))
            ->assertCanNotSeeTableRecords([$records->last(), $foreign])
            ->assertTableActionDoesNotExist('edit')->assertTableActionDoesNotExist('delete');
    }
    $this->assertDatabaseCount('identity_verification_status_changes', 13);
    $this->assertDatabaseCount('didit_webhook_events', 13);
    Http::assertNothingSent();
    Bus::assertNothingDispatched();
});

it('denies results and relation managers to non administrators including direct Livewire access', function (): void {
    $attempt = filamentDiditAttempt();
    $this->actingAs(User::factory()->create());

    expect(IdentityVerificationAttemptResource::canViewAny())->toBeFalse();
    Livewire::test(ListIdentityVerificationAttempts::class)->assertForbidden();
    Livewire::test(ViewIdentityVerificationAttempt::class, ['record' => $attempt->uuid])->assertForbidden();
    foreach ([StatusChangesRelationManager::class, WebhookEventsRelationManager::class, IdentityVerificationAttemptsRelationManager::class] as $manager) {
        Livewire::test($manager, [
            'ownerRecord' => $manager === IdentityVerificationAttemptsRelationManager::class ? $attempt->user : $attempt,
            'pageClass' => ViewIdentityVerificationAttempt::class,
        ])->assertForbidden();
    }
    $this->get(IdentityVerificationAttemptResource::getUrl('index'))->assertForbidden();
});

it('offers no create update delete restore replication or bulk mutation permissions even to administrators', function (): void {
    $attempt = filamentDiditAttempt();
    expect(IdentityVerificationAttemptResource::canView($attempt))->toBeTrue()
        ->and(IdentityVerificationAttemptResource::canCreate())->toBeFalse()
        ->and(IdentityVerificationAttemptResource::canEdit($attempt))->toBeFalse()
        ->and(IdentityVerificationAttemptResource::canDelete($attempt))->toBeFalse()
        ->and(IdentityVerificationAttemptResource::canDeleteAny())->toBeFalse()
        ->and(IdentityVerificationAttemptResource::canForceDelete($attempt))->toBeFalse()
        ->and(IdentityVerificationAttemptResource::canForceDeleteAny())->toBeFalse()
        ->and(IdentityVerificationAttemptResource::canRestore($attempt))->toBeFalse()
        ->and(IdentityVerificationAttemptResource::canRestoreAny())->toBeFalse()
        ->and(IdentityVerificationAttemptResource::canReplicate($attempt))->toBeFalse()
        ->and(IdentityVerificationAttemptResource::canReorder())->toBeFalse()
        ->and(array_keys(IdentityVerificationAttemptResource::getPages()))->toBe(['index', 'view']);
});

it('rechecks administrator access on later relation requests', function (): void {
    $attempt = filamentDiditAttempt();
    $page = Livewire::test(WebhookEventsRelationManager::class, [
        'ownerRecord' => $attempt, 'pageClass' => ViewIdentityVerificationAttempt::class,
    ])->assertSuccessful();
    auth()->user()->removeRole('admin');
    $page->call('$refresh')->assertForbidden();
});

it('requires authentication for both the list and detail routes', function (): void {
    $attempt = filamentDiditAttempt();
    auth()->logout();
    expect(IdentityVerificationAttemptResource::canViewAny())->toBeFalse();
    $this->get(IdentityVerificationAttemptResource::getUrl('index'))
        ->assertRedirect(Filament::getLoginUrl());
    $this->get(IdentityVerificationAttemptResource::getUrl('view', ['record' => $attempt->uuid]))
        ->assertRedirect(Filament::getLoginUrl());
});

it('escapes provider supplied statuses and stored claims instead of rendering them as markup', function (): void {
    $untrusted = '<script>alert("synthetic")</script>';
    $attempt = filamentDiditAttempt(attributes: ['provider_status' => $untrusted, 'verified_identity' => ['given_names' => $untrusted]]);
    Livewire::test(ViewIdentityVerificationAttempt::class, ['record' => $attempt->uuid])
        ->assertSuccessful()->assertSee($untrusted)->assertDontSeeHtml($untrusted);
});

it('keeps new admin relations and verified claims out of model serialization and shows an empty state', function (): void {
    Livewire::test(ListIdentityVerificationAttempts::class)->assertSuccessful()->assertSee('No Didit results yet');
    $attempt = filamentDiditAttempt();
    IdentityVerificationBinding::query()->create(['user_id' => $attempt->user_id, 'attempt_id' => $attempt->id]);
    expect($attempt->load('selectedBinding', 'webhookEvents')->toArray())
        ->not->toHaveKeys(['selected_binding', 'webhook_events', 'verified_identity']);
    expect(DB::table('identity_verification_bindings')->count())->toBe(1);
});
