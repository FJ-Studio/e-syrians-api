<?php

declare(strict_types=1);

use App\Services\DiditIdentityEvidence;
use App\Enums\IdentityVerificationEvidenceStatus as EvidenceStatus;

function identityDocument(array $changes = []): array
{
    return ['node_id' => 'document-A', 'status' => 'Approved', 'first_name' => 'Feras',
        'last_name' => 'Jobeir', 'date_of_birth' => '1990-04-12', ...$changes];
}

it('extracts only structured minimal identity claims from one approved document', function (): void {
    $data = ['status' => 'Approved', 'expected_details' => ['first_name' => 'Untrusted'],
        'metadata' => ['birth_date' => '1991-01-01'], 'id_verifications' => [identityDocument([
            'document_number' => 'PRIVATE-DOCUMENT', 'front_image' => 'PRIVATE-IMAGE',
            'full_name' => 'IGNORED-FULL-NAME', 'expiration_date' => '2030-01-01',
        ])]];
    expect(DiditIdentityEvidence::extract($data))->toBe([
        'identity_document_node_id' => 'document-A', 'identity_evidence_status' => EvidenceStatus::Available,
        'verified_identity' => ['given_names' => 'Feras', 'family_name' => 'Jobeir', 'birth_date' => '1990-04-12'],
    ]);
});

it('does not split full names or use submitted hints or MRZ fallback dates', function (): void {
    $result = DiditIdentityEvidence::extract(['status' => 'Approved',
        'expected_details' => ['first_name' => 'Feras', 'last_name' => 'Jobeir', 'date_of_birth' => '1990-04-12'],
        'id_verifications' => [identityDocument(['first_name' => null, 'last_name' => null, 'date_of_birth' => null,
            'full_name' => 'Feras Jobeir', 'mrz' => ['birth_date' => '900412']])]]);
    expect($result['verified_identity'])->toBe(['given_names' => null, 'family_name' => null, 'birth_date' => null]);
});

it('does not extract new assertions from non-approved or unknown decisions', function (string $status): void {
    expect(DiditIdentityEvidence::extract(['status' => $status, 'id_verifications' => [identityDocument()]]))->toBeNull();
})->with(['Not Started', 'In Review', 'Declined', 'Kyc Expired', 'Revoked', 'approved', 'future-status']);

it('rejects malformed unapproved or unsupported evidence without retaining claims', function (mixed $reports, EvidenceStatus $expected): void {
    $result = DiditIdentityEvidence::extract(['status' => 'Approved', 'id_verifications' => $reports]);
    expect($result['identity_evidence_status'])->toBe($expected)->and($result['verified_identity'])->toBeNull();
})->with([
    'no reports' => [null, EvidenceStatus::Missing],
    'empty list' => [[], EvidenceStatus::Missing],
    'map not list' => [identityDocument(), EvidenceStatus::Invalid],
    'bad entry' => [['not-an-object'], EvidenceStatus::Invalid],
    'duplicate approved docs' => [[identityDocument(), identityDocument(['node_id' => 'document-B'])], EvidenceStatus::Ambiguous],
    'never select whichever doc matches' => [[identityDocument(['first_name' => 'Other']), identityDocument(['node_id' => 'document-B'])], EvidenceStatus::Ambiguous],
    'unapproved report' => [[identityDocument(['status' => 'In Review'])], EvidenceStatus::Invalid],
    'wallet needs reviewed mapping' => [[identityDocument(['verification_method' => 'wallet'])], EvidenceStatus::Invalid],
    'lookup needs reviewed mapping' => [[identityDocument(['verification_method' => 'id_lookup'])], EvidenceStatus::Invalid],
    'missing source' => [[identityDocument(['node_id' => null])], EvidenceStatus::Invalid],
    'unsafe source' => [[identityDocument(['node_id' => "document\0A"])], EvidenceStatus::Invalid],
    'invalid claim type' => [[identityDocument(['first_name' => ['Feras']])], EvidenceStatus::Invalid],
    'oversized claim' => [[identityDocument(['first_name' => str_repeat('x', 1025)])], EvidenceStatus::Invalid],
]);

it('pins the document result rather than mixing fields or switching to a better match', function (): void {
    $data = ['status' => 'Approved', 'id_verifications' => [
        identityDocument(['first_name' => 'Other', 'date_of_birth' => null]),
        identityDocument(['node_id' => 'document-B']),
    ]];
    $result = DiditIdentityEvidence::extract($data, 'document-A');
    expect($result['verified_identity'])->toBe(['given_names' => 'Other', 'family_name' => 'Jobeir', 'birth_date' => null])
        ->and($result['identity_document_node_id'])->toBe('document-A');
    $data['id_verifications'] = [identityDocument(['node_id' => 'document-B'])];
    expect(DiditIdentityEvidence::extract($data, 'document-A')['identity_evidence_status'])->toBe(EvidenceStatus::Ambiguous);
    $data['id_verifications'] = [identityDocument(), identityDocument()];
    expect(DiditIdentityEvidence::extract($data, 'document-A')['identity_evidence_status'])->toBe(EvidenceStatus::Ambiguous);
});
