<?php

declare(strict_types=1);

use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use App\Services\DiditDecisionBudget;
use Illuminate\Support\Facades\Cache;
use App\Exceptions\DiditDecisionDeferred;

beforeEach(function (): void {
    $this->freezeSecond();
    Http::preventStrayRequests();
    config([
        'cache.default' => 'array',
        'cache.stores.didit_isolation_test' => ['driver' => 'array', 'serialize' => false],
        'identity-verification.didit.key' => 'synthetic-isolated-provider-key',
        'identity-verification.reconciliation.cache_store' => 'didit_isolation_test',
        'identity-verification.reconciliation.requests_per_minute' => 1,
        'identity-verification.reconciliation.enabled' => false,
        'identity-verification.matching.enabled' => false,
        'identity-verification.enforcement.enabled' => false,
    ]);
});

it('isolates counters from unsafe application cache and HTTP limiter stores', function (): void {
    config(['cache.default' => 'database', 'cache.limiter' => 'file']);
    DB::enableQueryLog();
    try {
        DB::flushQueryLog();
        expect(DiditDecisionBudget::available())->toBeTrue();
        resolve(DiditDecisionBudget::class)->reserve();
        expect(fn () => resolve(DiditDecisionBudget::class)->reserve())->toThrow(DiditDecisionDeferred::class)
            ->and(DB::getQueryLog())->toBe([]);
    } finally {
        DB::disableQueryLog();
    }
    expect(config('cache.default'))->toBe('database')->and(config('cache.limiter'))->toBe('file');
    Http::assertNothingSent();
});

it('uses the selected store for locks and global pauses without touching application cache', function (): void {
    $key = 'didit-decision:'.hash('sha256', 'synthetic-isolated-provider-key');
    $applicationLock = Cache::store('array')->lock($key.':lock', 5);
    expect($applicationLock->get())->toBeTrue();
    try {
        $budget = resolve(DiditDecisionBudget::class);
        $budget->reserve();
        $budget->defer(200);
        expect(Cache::store('array')->get($key.':blocked'))->toBeNull()
            ->and((new RateLimiter(Cache::store('array')))->attempts($key))->toBe(0);
        try {
            resolve(DiditDecisionBudget::class)->reserve();
            $this->fail('A separate caller must see the selected store pause.');
        } catch (DiditDecisionDeferred $deferred) {
            expect($deferred->retryAfter)->toBe(200);
        }
    } finally {
        $applicationLock->release();
    }
    Http::assertNothingSent();
});

it('validates explicit Redis configuration without opening a connection or relying on global cache', function (): void {
    config(['identity-verification.reconciliation.cache_store' => 'redis', 'cache.default' => 'database', 'cache.limiter' => 'file']);
    Cache::shouldReceive('store')->never();
    expect(DiditDecisionBudget::available())->toBeTrue();
});

it('does not resolve a provider cache store while reconciliation is disabled', function (): void {
    config(['identity-verification.reconciliation.cache_store' => 'undefined-store']);
    // Resolving this undefined store would throw. The console kernel may still
    // initialize the application's own cache/HTTP limiter, which is unrelated.
    $this->artisan('identity:reconcile-verifications')->assertSuccessful();
    $this->artisan('identity:reconcile-verifications --dry-run')->assertSuccessful();
    Http::assertNothingSent();
});

it('does not fall back to application cache if the dedicated Redis store fails', function (): void {
    config(['identity-verification.reconciliation.cache_store' => 'redis', 'cache.default' => 'database']);
    Cache::shouldReceive('store')->once()->with('redis')->andThrow(new RuntimeException('Synthetic Redis unavailable'));
    expect(fn () => resolve(DiditDecisionBudget::class)->reserve())->toThrow(RuntimeException::class);
    Http::assertNothingSent();
});
