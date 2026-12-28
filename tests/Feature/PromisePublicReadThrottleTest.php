<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Sleep;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Cache\RateLimiter;
use Illuminate\Events\Dispatcher;
use Illuminate\Cache\CacheManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Support\Facades\Http;
use App\Cache\RetryingRateLimitStore;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Database\QueryException;
use App\Http\Middleware\ThrottlePromisePublicReads;

beforeEach(function (): void {
    $this->freezeSecond();
    Http::preventStrayRequests();
    Sleep::fake();
});

afterEach(function (): void {
    Sleep::fake(false);
});

function promiseCacheDeadlock(): QueryException
{
    return new QueryException(
        'testing',
        'insert ignore into cache (key, value, expiration) values (?, ?, ?)',
        [],
        new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock', 40001)
    );
}

/** Faults precede the operation, like a statement/transaction rolled back by the database. */
function promiseRateLimitFixture(array $failures = [], ?Throwable $error = null): array
{
    $prefix = 'promise-retry-test-'.Str::uuid().':';
    $real = new DatabaseStore(DB::connection(), 'cache', $prefix);
    $state = (object) ['remaining' => $failures, 'calls' => [], 'error' => $error ?? promiseCacheDeadlock()];
    $store = Mockery::mock(DatabaseStore::class, [DB::connection(), 'cache', $prefix])->makePartial();
    foreach (['get', 'add', 'put', 'increment', 'forget'] as $method) {
        $store->shouldReceive($method)->andReturnUsing(function (...$arguments) use ($real, $state, $method) {
            $state->calls[$method][] = $arguments;
            if (($state->remaining[$method] ?? 0) > 0) {
                $state->remaining[$method]--;
                throw $state->error;
            }

            return $real->{$method}(...$arguments);
        });
    }

    return [new Repository($store), $state, $real];
}

function promiseRateLimitStore(Repository $repository): void
{
    config([
        'cache.default' => 'array',
        'cache.limiter' => 'promise_retry_fixture',
        'cache.stores.promise_retry_fixture' => ['driver' => 'promise_retry_fixture'],
    ]);
    resolve(CacheManager::class)->extend('promise_retry_fixture', fn () => $repository);
}

function promiseThrottleRequest(): Request
{
    $request = Request::create('https://api.example.test/promises/options', 'GET');
    $request->setRouteResolver(fn () => new Route(['GET'], 'promises/options', fn () => null));

    return $request;
}

it('retries the failed cache operation without duplicating the counter mutation', function (string $method, mixed $expected): void {
    [$repository, $state, $real] = promiseRateLimitFixture([$method => 2]);
    if ($method !== 'add') {
        $real->put('counter', 1, 60);
    }
    $retrying = new Repository(new RetryingRateLimitStore($repository->getStore()));
    $result = match ($method) {
        'get' => $retrying->get('counter'),
        'add' => $retrying->add('counter', 1, 60),
        'put' => $retrying->put('counter', 2, 60),
        'increment' => $retrying->increment('counter'),
        'forget' => $retrying->forget('counter'),
    };
    expect($result)->toBe($expected)->and($state->calls[$method])->toHaveCount(3);
    if ($method === 'increment') {
        expect($real->get('counter'))->toBe(2);
    }
})->with([
    ['get', 1], ['add', true], ['put', true], ['increment', 2], ['forget', true],
]);

it('recovers cold database counters on the real filter routes and keeps their quota shared', function (): void {
    [$repository, $state] = promiseRateLimitFixture(['add' => 2]);
    promiseRateLimitStore($repository);

    $this->getJson('/promises/options?per_page=100')->assertOk()->assertHeader('X-RateLimit-Limit', 60)
        ->assertHeader('X-RateLimit-Remaining', 59)->assertJsonStructure(['data' => ['subjects', 'areas']]);
    $this->getJson('/promises/officials?per_page=100')->assertOk()->assertHeader('X-RateLimit-Remaining', 58);
    $this->getJson('/promises/institutions?per_page=100')->assertOk()->assertHeader('X-RateLimit-Remaining', 57);
    $key = $state->calls['increment'][0][0];
    expect($key)->toStartWith('promise_public_reads')
        ->and((new RateLimiter($repository))->attempts($key))->toBe(3)
        ->and(resolve(CacheManager::class)->store('array')->get($key))->toBeNull();

    for ($request = 4; $request <= 60; $request++) {
        $this->getJson('/promises/options')->assertOk();
    }
    $this->getJson('/promises/options')->assertStatus(429);
    expect((new RateLimiter($repository))->attempts($key))->toBe(60);
    $this->travel(61)->seconds();
    $this->getJson('/promises/options')->assertOk()->assertHeader('X-RateLimit-Remaining', 59);
    expect(config('cache.default'))->toBe('array')->and(config('cache.limiter'))->toBe('promise_retry_fixture');
    Http::assertNothingSent();
});

it('fails closed after bounded retries and never executes a controller while counters are unavailable', function (): void {
    [$repository, $state] = promiseRateLimitFixture(['add' => 20]);
    promiseRateLimitStore($repository);
    $executions = 0;
    $next = function () use (&$executions) {
        $executions++;

        return response()->json(['ok' => true]);
    };
    expect(fn () => resolve(ThrottlePromisePublicReads::class)->handle(promiseThrottleRequest(), $next, 60, 1, 'promise_public_reads'))
        ->toThrow(QueryException::class);
    expect($state->calls['add'])->toHaveCount(3)->and($executions)->toBe(0)
        ->and($state->calls['increment'] ?? [])->toBe([]);
});

it('does not retry unrelated database or transport failures', function (Throwable $error): void {
    [$repository, $state] = promiseRateLimitFixture(['add' => 20], $error);
    $retrying = new Repository(new RetryingRateLimitStore($repository->getStore()));
    expect(fn () => $retrying->add('counter', 1, 60))->toThrow($error::class);
    expect($state->calls['add'])->toHaveCount(1);
})->with([
    fn () => new QueryException('testing', 'insert into cache', [], new PDOException('Integrity constraint violation', 23000)),
    fn () => new RuntimeException('Synthetic cache connection unavailable'),
]);

it('never replays a controller even if its own database read deadlocks', function (): void {
    [$repository] = promiseRateLimitFixture();
    promiseRateLimitStore($repository);
    $executions = 0;
    $next = function () use (&$executions): never {
        $executions++;
        throw promiseCacheDeadlock();
    };
    expect(fn () => resolve(ThrottlePromisePublicReads::class)->handle(promiseThrottleRequest(), $next, 60, 1, 'promise_public_reads'))
        ->toThrow(QueryException::class);
    expect($executions)->toBe(1);
});

it('does not replay a completed cache write when a repository event listener fails', function (): void {
    [$repository, $state, $real] = promiseRateLimitFixture();
    $retrying = new Repository(new RetryingRateLimitStore($repository->getStore()));
    $events = new Dispatcher();
    $events->listen(KeyWritten::class, fn () => throw promiseCacheDeadlock());
    $retrying->setEventDispatcher($events);
    expect(fn () => $retrying->put('counter', 2, 60))->toThrow(QueryException::class);
    expect($state->calls['put'])->toHaveCount(1)->and($real->get('counter'))->toBe(2);
});

it('recovers response-header counter reads without replaying an already successful controller', function (): void {
    [$repository, $state] = promiseRateLimitFixture();
    promiseRateLimitStore($repository);
    $executions = 0;
    $response = resolve(ThrottlePromisePublicReads::class)->handle(promiseThrottleRequest(), function () use (&$executions, $state) {
        $executions++;
        $state->remaining['get'] = 2;

        return response()->json(['ok' => true]);
    }, 60, 1, 'promise_public_reads');
    expect($response->headers->get('X-RateLimit-Remaining'))->toBe('59')->and($executions)->toBe(1);
});

it('leaves non-database stores and all unrelated route limiters unchanged', function (): void {
    $repository = Mockery::mock(Repository::class, [new ArrayStore()])->makePartial();
    $repository->shouldReceive('add')->once()->andThrow(promiseCacheDeadlock());
    promiseRateLimitStore($repository);
    expect(fn () => resolve(ThrottlePromisePublicReads::class)->handle(promiseThrottleRequest(), fn () => response('ok'), 60, 1, 'promise_public_reads'))
        ->toThrow(QueryException::class);
    $routes = resolve('router')->getRoutes();
    expect($routes->getByName('promise-tracker.public.options')->gatherMiddleware())
        ->toContain(ThrottlePromisePublicReads::class.':60,1,promise_public_reads');
    expect($routes->getByName('webhooks.didit.identity-verification')->gatherMiddleware())
        ->toContain('throttle:didit-webhooks')->not->toContain(ThrottlePromisePublicReads::class);
    expect(resolve(RateLimiter::class)::class)->toBe(RateLimiter::class);
});
