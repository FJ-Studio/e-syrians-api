<?php

declare(strict_types=1);

namespace App\Cache;

use Closure;
use Illuminate\Support\Sleep;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Database\QueryException;
use Illuminate\Database\DetectsConcurrencyErrors;

/** Retry only a failed database-cache operation, not repository events or HTTP controllers. */
final class RetryingRateLimitStore implements Store
{
    use DetectsConcurrencyErrors;

    private const MAX_ATTEMPTS = 3;

    public function __construct(private readonly DatabaseStore $store)
    {
    }

    public function get($key): mixed
    {
        return $this->retry(fn () => $this->store->get($key));
    }

    public function many(array $keys): array
    {
        return $this->retry(fn () => $this->store->many($keys));
    }

    public function add($key, $value, $seconds): bool
    {
        return $this->retry(fn () => $this->store->add($key, $value, $seconds));
    }

    public function put($key, $value, $seconds): bool
    {
        return $this->retry(fn () => $this->store->put($key, $value, $seconds));
    }

    public function putMany(array $values, $seconds): bool
    {
        return $this->retry(fn () => $this->store->putMany($values, $seconds));
    }

    public function increment($key, $value = 1): int|false
    {
        return $this->retry(fn () => $this->store->increment($key, $value));
    }

    public function decrement($key, $value = 1): int|false
    {
        return $this->retry(fn () => $this->store->decrement($key, $value));
    }

    public function forever($key, $value): bool
    {
        return $this->retry(fn () => $this->store->forever($key, $value));
    }

    public function forget($key): bool
    {
        return $this->retry(fn () => $this->store->forget($key));
    }

    public function touch($key, $seconds): bool
    {
        return $this->retry(fn () => $this->store->touch($key, $seconds));
    }

    public function flush(): bool
    {
        return $this->retry(fn () => $this->store->flush());
    }

    public function getPrefix(): string
    {
        return $this->store->getPrefix();
    }

    private function retry(Closure $operation): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $operation();
            } catch (QueryException $exception) {
                if ($attempt >= self::MAX_ATTEMPTS || ! $this->causedByConcurrencyError($exception)) {
                    throw $exception;
                }

                Sleep::usleep(random_int(1000, 5000) * $attempt);
            }
        }
    }
}
