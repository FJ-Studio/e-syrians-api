<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\CacheManager;
use Illuminate\Cache\DatabaseStore;
use App\Cache\RetryingRateLimitStore;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Routing\Middleware\ThrottleRequests;

/** Retains Laravel's normal limit, keys and headers; other route limiters are untouched. */
final class ThrottlePromisePublicReads extends ThrottleRequests
{
    public function __construct(CacheManager $cache, Repository $config)
    {
        // Honour a dedicated limiter store when configured, otherwise use the existing default.
        $repository = $cache->store($config->get('cache.limiter'));
        $store = $repository->getStore();

        if ($store instanceof DatabaseStore) {
            $retrying = new CacheRepository(new RetryingRateLimitStore($store));
            if ($events = $repository->getEventDispatcher()) {
                $retrying->setEventDispatcher($events);
            }
            $repository = $retrying;
        }

        parent::__construct(new RateLimiter($repository));
    }
}
