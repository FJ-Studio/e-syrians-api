<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Cache\Repository;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use App\Exceptions\DiditDecisionDeferred;
use Illuminate\Contracts\Cache\LockProvider;

class DiditDecisionBudget
{
    public static function available(): bool
    {
        $store = config('identity-verification.reconciliation.cache_store', 'redis');
        $driver = is_string($store) ? config('cache.stores.'.$store.'.driver') : null;
        if (! in_array($driver, ['database', 'redis'], true) && ! (app()->environment('testing') && $driver === 'array')) {
            return false;
        }
        if ($driver === 'database') {
            // An explicitly selected database store still needs independent
            // connections: account rollback must not erase counters or pauses.
            $connection = config('cache.stores.'.$store.'.connection');
            $lockConnection = config('cache.stores.'.$store.'.lock_connection');
            $lockConnection ??= $connection;
            if (! is_string($connection) || $connection === '' || $connection === config('database.default')
                || ! is_array(config('database.connections.'.$connection))
                || ! is_string($lockConnection) || $lockConnection === '' || $lockConnection === config('database.default')
                || ! is_array(config('database.connections.'.$lockConnection))) {
                return false;
            }
        }

        return true;
    }

    public function reserve(): void
    {
        if (! self::available()) {
            throw new DiditDecisionDeferred(60);
        }
        $cache = $this->repository();
        // Do not resolve the global limiter: its repository may be different
        // from this store, even when global cache.limiter is explicitly set.
        $limiter = new RateLimiter($cache);
        $reserved = $this->lock($cache)->get(function () use ($cache, $limiter): bool {
            $blockedUntil = (int) $cache->get($this->key().':blocked', 0);
            if ($blockedUntil > now()->timestamp) {
                throw new DiditDecisionDeferred($blockedUntil - now()->timestamp);
            }
            $limit = max(1, min(500, (int) config('identity-verification.reconciliation.requests_per_minute', 120)));
            if ($limiter->tooManyAttempts($this->key(), $limit)) {
                throw new DiditDecisionDeferred(max(1, $limiter->availableIn($this->key())));
            }
            $limiter->hit($this->key(), 60);

            return true;
        });
        if ($reserved !== true) {
            throw new DiditDecisionDeferred(2);
        }
    }

    public function defer(int $seconds): void
    {
        if (! self::available()) {
            throw new DiditDecisionDeferred(60);
        }
        // Reserve callers hold this lock only around cache operations. Wait a
        // bounded interval beyond its five-second lease rather than dropping a
        // provider pause simply because another caller is updating its budget.
        // A shorter later response must not truncate an existing provider pause.
        $cache = $this->repository();
        $lock = $this->lock($cache);
        $lock->block(6, function () use ($seconds, $cache): void {
            $until = max((int) $cache->get($this->key().':blocked', 0), now()->timestamp + $seconds);
            $cache->put($this->key().':blocked', $until, max(1, $until - now()->timestamp));
        });
    }

    private function repository(): Repository
    {
        $cache = Cache::store((string) config('identity-verification.reconciliation.cache_store', 'redis'));
        if (! $cache instanceof Repository) {
            throw new DiditDecisionDeferred(60);
        }

        return $cache;
    }

    private function lock(Repository $cache): Lock
    {
        $store = $cache->getStore();
        if (! $store instanceof LockProvider) {
            throw new DiditDecisionDeferred(60);
        }

        return $store->lock($this->key().':lock', 5);
    }

    private function key(): string
    {
        // Shared across callers, but neither the credential nor session is a cache key.
        return 'didit-decision:'.hash('sha256', (string) config('identity-verification.didit.key'));
    }
}
