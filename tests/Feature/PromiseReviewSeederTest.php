<?php

declare(strict_types=1);

use App\Models\User;
use App\Models\Promises\Promise;
use Illuminate\Support\Facades\Http;
use App\Models\Promises\PromiseUpdate;
use App\Models\Promises\PromiseRevision;
use Database\Seeders\PromiseReviewSeeder;
use App\Models\Promises\PromiseContribution;

it('adds fictional public scenarios through the real approval lifecycle without AI calls', function (): void {
    Http::preventStrayRequests()->fake([]);
    $this->travelTo(now()->setDate(2026, 12, 24));
    $this->seed(PromiseReviewSeeder::class);
    $this->getJson('/promises')->assertOk()->assertJsonPath('data.total', 9);
    $this->getJson('/promises/calendar?from=2026-12-09&to=2026-12-09')->assertOk()->assertJsonPath('data.total', 4);
    $this->getJson('/promises/options')->assertOk()->assertJsonPath('data.subjects.total', 1)->assertJsonPath('data.areas.total', 1);
    $this->getJson('/promises/officials', ['Accept-Language' => 'ar'])->assertOk()->assertJsonPath('data.officials.0.name', 'سلمى المثال — شخصية خيالية');
    $this->getJson('/promises/institutions')->assertOk()->assertJsonPath('data.total', 1);
    expect(PromiseContribution::where('status', 'draft')->count())->toBe(1)
        ->and(PromiseContribution::where('status', 'changes_requested')->count())->toBe(1);
    $relative = PromiseRevision::where('original_title', 'like', '%Deliver the fictional%')->firstOrFail()->promise;
    $this->getJson('/promises/'.$relative->uuid)->assertOk()->assertJsonPath('data.deadlines.current.type', 'relative')->assertJsonPath('data.deadlines.current.value.anchor_on', '2026-12-13');
    $extended = PromiseRevision::where('original_title', 'like', '%Extend the fictional%')->firstOrFail()->promise;
    $this->getJson('/promises/'.$extended->uuid)->assertOk()->assertJsonPath('data.deadlines.original.value', '2026-11')->assertJsonPath('data.deadlines.current.value', '2026-12');
    $assessed = PromiseRevision::where('original_title', 'like', '%children reading%')->firstOrFail()->promise;
    $this->getJson('/promises/'.$assessed->uuid)->assertOk()->assertJsonPath('data.assessment.status', 'in_progress');
    $update = PromiseUpdate::firstOrFail()->promise;
    $this->getJson('/promises/'.$update->uuid.'/updates')->assertOk()->assertJsonPath('data.total', 1);
    $this->assertDatabaseCount('promise_summaries', 0);
    Http::assertNothingSent();
});

it('is additive and idempotent without changing existing accounts or promises', function (): void {
    $user = User::factory()->create(['name' => 'Untouched', 'verified_at' => null]);
    $this->seed(PromiseReviewSeeder::class);
    $counts = [User::count(), Promise::count(), PromiseRevision::count(), PromiseUpdate::count()];
    $this->seed(PromiseReviewSeeder::class);
    expect([User::count(), Promise::count(), PromiseRevision::count(), PromiseUpdate::count()])->toBe($counts)
        ->and($user->fresh()->name)->toBe('Untouched')->and($user->fresh()->verified_at)->toBeNull();
});

it('refuses production before writing any fixtures', function (): void {
    $before = User::count();
    $environment = resolve('env');
    app()->instance('env', 'production');
    try {
        expect(fn () => $this->seed(PromiseReviewSeeder::class))->toThrow(LogicException::class);
    } finally {
        app()->instance('env', $environment);
    }
    expect(User::count())->toBe($before);
    $this->assertDatabaseCount('promises', 0);
});
