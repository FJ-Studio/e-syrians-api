<?php

declare(strict_types=1);

namespace App\Services;

use stdClass;
use JsonException;
use Illuminate\Http\Request;

class DiditWebhookSignature
{
    public const MAX_BYTES = 1048576;

    /** @return array<string, mixed> */
    public function verify(Request $request): array
    {
        $secret = config('identity-verification.didit.webhook_secret');
        abort_unless(is_string($secret) && $secret !== '', 503, 'didit_webhook_unavailable');
        $raw = $request->getContent();
        abort_if(strlen($raw) > self::MAX_BYTES, 413, 'didit_webhook_too_large');
        abort_unless($request->isJson(), 415, 'didit_webhook_requires_json');
        try {
            $object = json_decode($raw, false, 64, JSON_THROW_ON_ERROR);
            $payload = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
            abort_unless($object instanceof stdClass && is_array($payload), 400, 'didit_webhook_invalid_payload');
            $canonical = json_encode($this->canonicalize($object), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS);
        } catch (JsonException) {
            abort(400, 'didit_webhook_invalid_payload');
        }

        $timestamp = $request->header('X-Timestamp');
        abort_unless(is_string($timestamp) && preg_match('/^\d{1,12}$/D', $timestamp) === 1
            && is_int($payload['timestamp'] ?? null) && (int) $timestamp === $payload['timestamp']
            && abs(now()->timestamp - $payload['timestamp']) <= 300, 401, 'didit_webhook_invalid_signature');

        foreach (['X-Signature-V2' => $canonical, 'X-Signature' => $raw] as $header => $message) {
            $expected = hash_hmac('sha256', $message, $secret);
            foreach ([$header, $header.'-Previous'] as $name) {
                $signature = $request->header($name);
                if (is_string($signature) && preg_match('/^[a-fA-F0-9]{64}$/D', $signature) === 1
                    && hash_equals($expected, strtolower($signature))) {
                    return $payload;
                }
            }
        }

        // The deprecated Simple signature does not authenticate the full body.
        abort(401, 'didit_webhook_invalid_signature');
    }

    private function canonicalize(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $properties = get_object_vars($value);
            ksort($properties, SORT_STRING);
            $sorted = new stdClass();
            foreach ($properties as $key => $item) {
                $sorted->{$key} = $this->canonicalize($item);
            }

            return $sorted;
        }

        return is_array($value) ? array_map($this->canonicalize(...), $value) : $value;
    }
}
