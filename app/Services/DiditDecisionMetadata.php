<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use App\Enums\IdentityVerificationExpiryMetadataStatus as MetadataStatus;

final class DiditDecisionMetadata
{
    /**
     * Extract only lifecycle dates and their provenance, never identity claims.
     * A missing/invalid optional date must not suppress a confirmed withdrawal.
     *
     * @param array<string, mixed> $data
     * @return array{provider_expires_at: ?Carbon, provider_expiry_metadata_status: MetadataStatus, document_expires_on: ?string, document_expiry_node_id: ?string, document_expiry_metadata_status: MetadataStatus}
     */
    public static function extract(array $data, ?string $documentNode = null): array
    {
        $deadline = $data['expires_at'] ?? null;
        $parsed = self::timestamp($deadline);
        $metadata = [
            // Didit may use expires_at for link TTL or computed KYC expiry.
            // Keep it as provider metadata, NOT an account valid_until.
            'provider_expires_at' => $parsed,
            'provider_expiry_metadata_status' => $deadline === null ? MetadataStatus::Missing
                : ($parsed === null ? MetadataStatus::Invalid : MetadataStatus::Available),
            'document_expires_on' => null,
            'document_expiry_node_id' => $documentNode,
            'document_expiry_metadata_status' => MetadataStatus::Missing,
        ];

        $reports = $data['id_verifications'] ?? null;
        if ($reports === null || $reports === []) {
            return $metadata;
        }
        if (! is_array($reports) || ! array_is_list($reports) || array_any($reports, static fn (mixed $report): bool => ! is_array($report))) {
            return [...$metadata, 'document_expiry_metadata_status' => MetadataStatus::Invalid];
        }
        if ($documentNode !== null) {
            $reports = array_values(array_filter($reports, static fn (array $report): bool => ($report['node_id'] ?? null) === $documentNode));
        }
        if (count($reports) !== 1) {
            return [...$metadata, 'document_expiry_metadata_status' => $reports === [] ? MetadataStatus::Missing : MetadataStatus::Ambiguous];
        }
        $report = $reports[0];
        // Wallet / registry methods need not have a document expiry at all.
        $method = $report['verification_method'] ?? 'document';
        if (in_array($method, ['wallet', 'id_lookup'], true)) {
            return [...$metadata, 'document_expiry_metadata_status' => MetadataStatus::NotApplicable];
        }
        if ($method !== 'document') {
            return [...$metadata, 'document_expiry_metadata_status' => MetadataStatus::Invalid];
        }
        $node = $report['node_id'] ?? null;
        $expiry = $report['expiration_date'] ?? null;
        if ($expiry === null) {
            return $metadata;
        }
        if (! is_string($node) || trim($node) === '' || strlen($node) > 128 || preg_match('/[\x00-\x1F\x7F]/', $node) === 1) {
            return [...$metadata, 'document_expiry_metadata_status' => MetadataStatus::Ambiguous];
        }
        if (! self::calendarDate($expiry)) {
            return [...$metadata, 'document_expiry_metadata_status' => MetadataStatus::Invalid];
        }

        return [...$metadata, 'document_expires_on' => $expiry, 'document_expiry_node_id' => $node,
            'document_expiry_metadata_status' => MetadataStatus::Available];
    }

    private static function timestamp(mixed $value): ?Carbon
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-](?:0\d|1[0-4]):[0-5]\d)$/D', $value) !== 1) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat(str_contains($value, '.') ? '!Y-m-d\TH:i:s.uP' : '!Y-m-d\TH:i:sP', $value);
        $errors = DateTimeImmutable::getLastErrors();
        if ($date === false || (int) $date->format('Y') < 1000
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }

        // The schema stores seconds; normalize before dirty/history comparison.
        $normalized = Date::instance($date)->utc()->startOfSecond();

        return $normalized->year >= 1000 && $normalized->year <= 9999 ? $normalized : null;
    }

    private static function calendarDate(mixed $value): bool
    {
        return is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts) === 1
            && (int) $parts[1] >= 1000 && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }
}
