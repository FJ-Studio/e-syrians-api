<?php

declare(strict_types=1);

namespace App\Services;

use Laravel\Nightwatch\Records\Request;

class DiditWebhookTelemetry
{
    public static function redact(Request $record): void
    {
        $path = rawurldecode((string) parse_url($record->url, PHP_URL_PATH));
        if (rtrim($path, '/') !== '/webhooks/didit/identity-verification') {
            return;
        }

        // Reports can contain arbitrary extracted identity fields. Redact the
        // entire telemetry copy, not just today's known field names. The actual
        // HTTP request/raw bytes remain untouched for signature verification.
        $record->payload->replace([]);
        $record->files->replace([]);
        $record->headers->replace([]);
        $record->url = explode('?', $record->url, 2)[0];
    }
}
