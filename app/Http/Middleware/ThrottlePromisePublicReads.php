<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\CacheManager;
use Illuminate\Cache\DatabaseStore;
use App\Cache\RetryingRateLimitStore;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Routing\Middleware\ThrottleRequests;

/** Retains the normal quota and direct-client keys; only signed web reads get visitor keys. */
final class ThrottlePromisePublicReads extends ThrottleRequests
{
    private readonly ?string $proxySecret;

    public function __construct(CacheManager $cache, Repository $config)
    {
        $secret = $config->get('promises.read_proxy_secret');
        $this->proxySecret = is_string($secret) && strlen($secret) >= 32 ? $secret : null;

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

    /** @param Request $request */
    protected function resolveRequestSignature($request): string
    {
        $reader = $request->header('X-Promise-Reader');
        $timestamp = $request->header('X-Promise-Reader-Timestamp');
        $signature = $request->header('X-Promise-Reader-Signature');
        if ($this->proxySecret !== null && $request->isMethod('GET')
            && is_string($reader) && preg_match('/\A[a-f0-9]{64}\z/', $reader) === 1
            && is_string($timestamp) && preg_match('/\A[1-9][0-9]{0,10}\z/', $timestamp) === 1
            && abs(now()->timestamp - (int) $timestamp) <= 60
            && is_string($signature) && preg_match('/\A[a-f0-9]{64}\z/', $signature) === 1) {
            $message = implode("\n", ['promise-read-v1', 'GET', $request->getRequestUri(), $timestamp, $reader]);
            if (hash_equals(hash_hmac('sha256', $message, $this->proxySecret), $signature)) {
                // Stable across routes, locales, web instances and signature renewal.
                // Neither a user credential nor a raw visitor IP is forwarded.
                return 'web:'.$reader;
            }
        }

        // Never trust caller-supplied forwarding headers or unsigned visitor IDs.
        return parent::resolveRequestSignature($request);
    }
}
