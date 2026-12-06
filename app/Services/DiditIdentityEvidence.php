<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\IdentityVerificationEvidenceStatus as EvidenceStatus;

/** Only call with a correlated, authenticated Didit decision, never a webhook body. */
final class DiditIdentityEvidence
{
    /**
     * @param array<string, mixed> $data
     * @return ?array{identity_document_node_id: ?string, identity_evidence_status: EvidenceStatus, verified_identity: ?array<string, ?string>}
     */
    public static function extract(array $data, ?string $documentNode = null): ?array
    {
        // A withdrawal/pending result is not a new identity assertion. Preserve
        // historical matching; provider validity is an independent decision.
        if (($data['status'] ?? null) !== 'Approved') {
            return null;
        }
        $result = ['identity_document_node_id' => $documentNode,
            'identity_evidence_status' => EvidenceStatus::Missing, 'verified_identity' => null];
        $reports = $data['id_verifications'] ?? null;
        if ($reports === null || $reports === []) {
            return $result;
        }
        if (! is_array($reports) || ! array_is_list($reports) || array_any($reports, static fn (mixed $report): bool => ! is_array($report))) {
            return [...$result, 'identity_evidence_status' => EvidenceStatus::Invalid];
        }
        if ($documentNode !== null) {
            $reports = array_values(array_filter($reports, static fn (array $report): bool => ($report['node_id'] ?? null) === $documentNode));
        }
        if (count($reports) !== 1) {
            return [...$result, 'identity_evidence_status' => EvidenceStatus::Ambiguous];
        }
        $report = $reports[0];
        $node = $report['node_id'] ?? null;
        if (! is_string($node) || trim($node) === '' || strlen($node) > 128 || preg_match('/[\p{C}\p{Z}]/u', $node) !== 0
            || ($report['status'] ?? null) !== 'Approved' || ($report['verification_method'] ?? 'document') !== 'document') {
            return [...$result, 'identity_evidence_status' => EvidenceStatus::Invalid];
        }
        $claims = [];
        foreach (['given_names' => 'first_name', 'family_name' => 'last_name', 'birth_date' => 'date_of_birth'] as $target => $source) {
            $value = $report[$source] ?? null;
            if ($value !== null && (! is_string($value) || strlen($value) > 1024 || ! mb_check_encoding($value, 'UTF-8'))) {
                return [...$result, 'identity_evidence_status' => EvidenceStatus::Invalid];
            }
            $claims[$target] = $value;
        }

        // No full_name splitting, MRZ century guessing, expected_details,
        // metadata, alternate documents, or undocumented bilingual aliases.
        return ['identity_document_node_id' => $node,
            'identity_evidence_status' => EvidenceStatus::Available, 'verified_identity' => $claims];
    }
}
