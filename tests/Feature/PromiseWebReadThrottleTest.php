<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->freezeSecond();
    Http::preventStrayRequests();
    config([
        'cache.default' => 'array',
        'cache.limiter' => 'array',
        'promises.read_proxy_secret' => 'fixture-only-promises-proxy-secret-0123456789',
    ]);
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.40']);
});

/** @return array<string, string> */
function signedPromiseWebRead(string $target, string $ip = '203.0.113.5', ?int $time = null): array
{
    $secret = 'fixture-only-promises-proxy-secret-0123456789';
    $reader = hash_hmac('sha256', "promise-reader-v1\n".$ip, $secret);
    $timestamp = (string) ($time ?? now()->timestamp);
    $message = implode("\n", ['promise-read-v1', 'GET', $target, $timestamp, $reader]);

    return [
        'X-Promise-Reader' => $reader,
        'X-Promise-Reader-Timestamp' => $timestamp,
        'X-Promise-Reader-Signature' => hash_hmac('sha256', $message, $secret),
    ];
}

it('gives separate web visitors the full quota behind the same proxy without removing their limits', function (): void {
    $target = '/promises/options';
    $first = signedPromiseWebRead($target);
    $second = signedPromiseWebRead($target, '203.0.113.6');
    for ($request = 1; $request <= 60; $request++) {
        $this->getJson($target, $first)->assertOk()->assertHeader('X-RateLimit-Remaining', 60 - $request);
        $this->getJson($target, $second)->assertOk()->assertHeader('X-RateLimit-Remaining', 60 - $request);
    }
    $this->getJson($target, $first)->assertStatus(429);
    $this->getJson($target, $second)->assertStatus(429);
    Http::assertNothingSent();
});

it('shares a visitor quota across routes locales proxy instances and renewed signatures', function (): void {
    $this->getJson('/promises/options', signedPromiseWebRead('/promises/options'))
        ->assertOk()->assertHeader('X-RateLimit-Remaining', 59);
    $this->travel(30)->seconds();
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.41']);
    $this->getJson('/promises/officials?per_page=100', [
        ...signedPromiseWebRead('/promises/officials?per_page=100'), 'Accept-Language' => 'ar',
    ])->assertOk()->assertHeader('X-RateLimit-Remaining', 58);
    $this->getJson('/promises/institutions', signedPromiseWebRead('/promises/institutions'))
        ->assertOk()->assertHeader('X-RateLimit-Remaining', 57);
    $this->travel(31)->seconds();
    $this->getJson('/promises/options', signedPromiseWebRead('/promises/options'))
        ->assertOk()->assertHeader('X-RateLimit-Remaining', 59);
});

it('matches the web protocol test vector and never returns proxy identity in the public response', function (): void {
    $this->travelTo(now()->setTimestamp(1800000000));
    $target = '/promises/options?per_page=100';
    $headers = [
        'X-Promise-Reader' => 'ee079c250cc14fb2a484f309b3aa0f620e41d9e8a0a81deda7404cc768467f36',
        'X-Promise-Reader-Timestamp' => '1800000000',
        'X-Promise-Reader-Signature' => 'adb99ad7dc1f90d85efa51186157fab20f528b1d196c86b0f36311db36b59672',
    ];
    expect(signedPromiseWebRead($target))->toBe($headers);
    $this->getJson($target, $headers)->assertOk()->assertHeader('X-RateLimit-Remaining', 59);
    // A direct request has an independent IP quota, proving the signature was accepted.
    $direct = $this->getJson($target)->assertOk()->assertHeader('X-RateLimit-Remaining', 59);
    expect($direct->getContent())->not->toContain($headers['X-Promise-Reader'], $headers['X-Promise-Reader-Signature']);
});

it('uses the unchanged direct IP bucket for missing invalid expired or misbound proxy signatures', function (string $variant): void {
    $headers = signedPromiseWebRead('/promises/options');
    switch ($variant) {
        case 'missing': $headers = [];
            break;
        case 'bad-signature': $headers['X-Promise-Reader-Signature'] = str_repeat('0', 64);
            break;
        case 'missing-timestamp': unset($headers['X-Promise-Reader-Timestamp']);
            break;
        case 'malformed-reader': $headers['X-Promise-Reader'] = 'browser-supplied';
            break;
        case 'tampered-reader': $headers['X-Promise-Reader'] = str_repeat('1', 64);
            break;
        case 'malformed-time': $headers['X-Promise-Reader-Timestamp'] = '1e9';
            break;
        case 'expired': $headers = signedPromiseWebRead('/promises/options', time: now()->timestamp - 61);
            break;
        case 'future': $headers = signedPromiseWebRead('/promises/options', time: now()->timestamp + 61);
            break;
        case 'wrong-path': $headers = signedPromiseWebRead('/promises/officials');
            break;
        case 'wrong-query': $headers = signedPromiseWebRead('/promises/options?per_page=100');
            break;
        case 'unconfigured': config(['promises.read_proxy_secret' => null]);
            break;
        case 'short-key': config(['promises.read_proxy_secret' => 'short']);
            break;
    }
    $this->getJson('/promises/options', $headers)->assertOk()->assertHeader('X-RateLimit-Remaining', 59);
    $this->getJson('/promises/options')->assertOk()->assertHeader('X-RateLimit-Remaining', 58);
})->with([
    'missing', 'bad-signature', 'missing-timestamp', 'malformed-reader', 'tampered-reader', 'malformed-time',
    'expired', 'future', 'wrong-path', 'wrong-query', 'unconfigured', 'short-key',
]);

it('cannot rotate unsigned or forged forwarding headers to evade the direct-client quota', function (): void {
    for ($request = 1; $request <= 60; $request++) {
        $headers = signedPromiseWebRead('/promises/options', '203.0.113.'.($request + 10));
        $headers['X-Promise-Reader-Signature'] = str_repeat('0', 64);
        $headers['X-Forwarded-For'] = '198.51.100.'.$request;
        $headers['X-Real-IP'] = '198.51.100.'.$request;
        $this->getJson('/promises/options', $headers)->assertOk();
    }
    $this->getJson('/promises/options', signedPromiseWebRead('/promises/officials'))->assertStatus(429);
});

it('does not authenticate a signed GET identity for a HEAD request or private routes', function (): void {
    $this->call('HEAD', '/promises/options', server: [
        'REMOTE_ADDR' => '203.0.113.40',
        'HTTP_X_PROMISE_READER' => signedPromiseWebRead('/promises/options')['X-Promise-Reader'],
        'HTTP_X_PROMISE_READER_TIMESTAMP' => (string) now()->timestamp,
        'HTTP_X_PROMISE_READER_SIGNATURE' => signedPromiseWebRead('/promises/options')['X-Promise-Reader-Signature'],
    ])->assertOk()->assertHeader('X-RateLimit-Remaining', 59);
    $this->getJson('/promises/options')->assertOk()->assertHeader('X-RateLimit-Remaining', 58);
    $this->getJson('/users/promise-contributions', signedPromiseWebRead('/users/promise-contributions'))->assertUnauthorized();
});
