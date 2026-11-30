<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use App\Exceptions\DiditDecisionDeferred;
use Illuminate\Support\Facades\RateLimiter;

class DiditDecisionBudget
{
    public static function available(): bool
    {
        // Explicit null means "use the default", not an unusable named store.
        $limiterStore = config('cache.limiter');
        $limiterStore ??= config('cache.default');
        foreach ([config('cache.default'), $limiterStore] as $store) {
            $driver = is_string($store) ? config('cache.stores.'.$store.'.driver') : null;
            if (! in_array($driver, ['database', 'redis'], true) && ! (app()->environment('testing') && $driver === 'array')) {
                return false;
            }
            if ($driver === 'database') {
                // Cache counters and global 429 pauses must survive rollback of
                // the user/credit/attempt transaction that surrounds a GET.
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
        }

        return true;
    }

    public function reserve(): void
    {
        if (! self::available()) {
            throw new DiditDecisionDeferred(60);
        }
        $reserved = Cache::lock($this->key().':lock', 5)->get(function (): bool {
            $blockedUntil = (int) Cache::get($this->key().':blocked', 0);
            if ($blockedUntil > now()->timestamp) {
                throw new DiditDecisionDeferred($blockedUntil - now()->timestamp);
            }
            $limit = max(1, min(500, (int) config('identity-verification.reconciliation.requests_per_minute', 120)));
            if (RateLimiter::tooManyAttempts($this->key(), $limit)) {
                throw new DiditDecisionDeferred(max(1, RateLimiter::availableIn($this->key())));
            }
            RateLimiter::hit($this->key(), 60);

            return true;
        });
        if ($reserved !== true) {
            throw new DiditDecisionDeferred(2);
        }
    }

    public function defer(int $seconds): void
    {
        // Reserve callers hold this lock only around cache operations. Wait a
        // bounded interval beyond its five-second lease rather than dropping a
        // provider pause simply because another caller is updating its budget.
        // A shorter later response must not truncate an existing provider pause.
        $lock = Cache::lock($this->key().':lock', 5);
        $lock->block(6, function () use ($seconds): void {
            $until = max((int) Cache::get($this->key().':blocked', 0), now()->timestamp + $seconds);
            Cache::put($this->key().':blocked', $until, max(1, $until - now()->timestamp));
        });
    }

    private function key(): string
    {
        // Shared across callers, but neither the credential nor session is a cache key.
        return 'didit-decision:'.hash('sha256', (string) config('identity-verification.didit.key'));
    }
}
