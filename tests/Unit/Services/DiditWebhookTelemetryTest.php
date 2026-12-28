<?php

declare(strict_types=1);

use App\Services\DiditWebhookTelemetry;
use Laravel\Nightwatch\Records\Request;
use Symfony\Component\HttpFoundation\FileBag;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\HeaderBag;

it('removes complete webhook payloads headers and query strings from the telemetry copy only', function (bool $didit): void {
    $path = $didit ? '/webhooks/didit/identity-verification' : '/ping';
    $record = new Request(
        method: 'POST',
        url: 'https://api.example.test'.$path.'?private=SECRET',
        routeName: '',
        routeMethods: ['POST'],
        routeDomain: '',
        routePath: $path,
        routeAction: '',
        ip: '127.0.0.1',
        duration: 1,
        statusCode: 204,
        requestSize: 100,
        responseSize: 0,
        headers: new HeaderBag(['X-Signature' => 'SECRET SIGNATURE', 'X-Arbitrary' => 'SECRET HEADER']),
        payload: new InputBag(['decision' => ['full_name' => 'PRIVATE IDENTITY'], 'unexpected' => 'SECRET']),
        files: new FileBag(),
    );
    DiditWebhookTelemetry::redact($record);

    if ($didit) {
        expect($record->payload->all())->toBe([])
            ->and($record->headers->all())->toBe([])
            ->and($record->files->all())->toBe([])
            ->and($record->url)->toBe('https://api.example.test'.$path);
        foreach ([$path.'/', '/webhooks/%64idit/identity-verification'] as $variant) {
            $record->url = 'https://api.example.test'.$variant.'?private=SECRET';
            $record->payload->set('unexpected', 'PRIVATE IDENTITY');
            $record->headers->set('X-Signature', 'SECRET SIGNATURE');
            DiditWebhookTelemetry::redact($record);
            expect($record->payload->all())->toBe([])
                ->and($record->headers->all())->toBe([])
                ->and($record->url)->not->toContain('?private=SECRET');
        }
    } else {
        expect($record->payload->get('unexpected'))->toBe('SECRET')
            ->and($record->headers->get('X-Signature'))->toBe('SECRET SIGNATURE')
            ->and($record->url)->toContain('?private=SECRET');
    }
})->with(['Didit webhook' => [true], 'other routes unchanged' => [false]]);
