<?php

declare(strict_types=1);

use App\Services\DiditDecisionMetadata;
use App\Enums\IdentityVerificationProviderDecision as Decision;
use App\Enums\IdentityVerificationExpiryMetadataStatus as MetadataStatus;

it('interprets exact provider statuses independently of account matching and funds', function (?string $status, bool $approved, Decision $expected): void {
    expect(Decision::fromStatus($status, $approved))->toBe($expected);
})->with([
    ['Approved', false, Decision::Approved], ['Approved', true, Decision::Approved],
    ['Declined', false, Decision::Declined], ['Declined', true, Decision::Withdrawn],
    ['In Review', false, Decision::Pending], ['In Review', true, Decision::Suspended],
    ['Resubmitted', false, Decision::Pending], ['Resubmitted', true, Decision::Suspended],
    ['Not Started', false, Decision::Pending], ['Not Started', true, Decision::Suspended],
    ['In Progress', false, Decision::Pending], ['In Progress', true, Decision::Suspended],
    ['Awaiting User', false, Decision::Pending], ['Awaiting User', true, Decision::Suspended],
    ['Kyc Expired', true, Decision::Expired], ['Kyc Expired', false, Decision::Expired],
    ['Expired', false, Decision::Incomplete], ['Expired', true, Decision::Incomplete],
    ['Abandoned', false, Decision::Incomplete], ['Abandoned', true, Decision::Incomplete],
    [null, false, Decision::Unknown], ['Future Provider Status', true, Decision::Unknown],
    ['APPROVED', true, Decision::Unknown], [' approved ', true, Decision::Unknown],
    ['KYC Expired', true, Decision::Unknown], ['Revoked', true, Decision::Unknown],
]);

it('normalizes explicit provider deadlines to UTC without manufacturing identity validity', function (string $deadline, string $expected): void {
    $metadata = DiditDecisionMetadata::extract(['expires_at' => $deadline]);
    expect($metadata['provider_expires_at']->toIso8601String())->toBe($expected)
        ->and($metadata['provider_expiry_metadata_status'])->toBe(MetadataStatus::Available)
        ->and($metadata['document_expires_on'])->toBeNull();
})->with([
    ['2030-06-15T12:00:00Z', '2030-06-15T12:00:00+00:00'],
    ['2030-06-15T15:00:00+03:00', '2030-06-15T12:00:00+00:00'],
    ['2030-06-15T07:00:00.123456-05:00', '2030-06-15T12:00:00+00:00'],
    ['2042-06-15T12:00:00Z', '2042-06-15T12:00:00+00:00'],
]);

it('flags malformed optional deadlines without accepting relative or timezone-less dates', function (mixed $deadline): void {
    $metadata = DiditDecisionMetadata::extract(['expires_at' => $deadline]);
    expect($metadata['provider_expires_at'])->toBeNull()
        ->and($metadata['provider_expiry_metadata_status'])->toBe(MetadataStatus::Invalid);
})->with([
    ['tomorrow'], [''], [false], [123456789], [['unexpected']], ['2030-02-30T00:00:00Z'],
    ['2030-06-15'], ['2030-06-15T12:00:00'], ['2030-06-15T24:00:00Z'], ['0000-01-01T00:00:00Z'],
    ['2030-06-15T12:00:00+99:99'],
    ['1000-01-01T00:00:00+14:00'], ['9999-12-31T23:59:59-14:00'],
]);

it('keeps absent expiry unknown instead of assuming indefinite validity', function (): void {
    $metadata = DiditDecisionMetadata::extract([]);
    expect($metadata['provider_expires_at'])->toBeNull()
        ->and($metadata['document_expires_on'])->toBeNull()
        ->and($metadata['provider_expiry_metadata_status'])->toBe(MetadataStatus::Missing)
        ->and($metadata['document_expiry_metadata_status'])->toBe(MetadataStatus::Missing);
});

it('reads only an unambiguous current ID-document report and keeps the date as a calendar date', function (): void {
    $metadata = DiditDecisionMetadata::extract([
        'id_verifications' => [['node_id' => 'primary_id', 'verification_method' => 'document', 'expiration_date' => '2032-02-29']],
        'resubmissions' => [['results' => ['id_verifications' => [['expiration_date' => '2000-01-01']]]]],
        'poa_verifications' => [['expiration_date' => '1999-01-01']],
        'document_ai_documents' => [['expiration_date' => '1998-01-01']],
    ]);
    expect($metadata['document_expires_on'])->toBe('2032-02-29')
        ->and($metadata['document_expiry_node_id'])->toBe('primary_id')
        ->and($metadata['document_expiry_metadata_status'])->toBe(MetadataStatus::Available);
});

it('rejects invalid calendar dates without rolling them into another month', function (mixed $expiry): void {
    $metadata = DiditDecisionMetadata::extract(['id_verifications' => [['node_id' => 'primary_id', 'expiration_date' => $expiry]]]);
    expect($metadata['document_expires_on'])->toBeNull()
        ->and($metadata['document_expiry_metadata_status'])->toBe(MetadataStatus::Invalid);
})->with([['2030-02-29'], ['2030-13-01'], ['0000-00-00'], ['next year'], ['2030-1-01'], [''], [false], [['date' => '2030-01-01']]]);

it('does not guess a node or choose the first expiry when several ID checks exist', function (bool $reverse): void {
    $reports = [
        ['node_id' => 'primary_id', 'expiration_date' => '2032-01-01'],
        ['node_id' => 'step_up_id', 'expiration_date' => '2033-01-01'],
    ];
    $metadata = DiditDecisionMetadata::extract(['id_verifications' => $reverse ? array_reverse($reports) : $reports]);
    expect($metadata['document_expires_on'])->toBeNull()
        ->and($metadata['document_expiry_node_id'])->toBeNull()
        ->and($metadata['document_expiry_metadata_status'])->toBe(MetadataStatus::Ambiguous);
})->with([false, true]);

it('uses a pinned node regardless of report order and never falls back to a different node', function (): void {
    $reports = [
        ['node_id' => 'step_up_id', 'expiration_date' => '2033-01-01'],
        ['node_id' => 'primary_id', 'expiration_date' => '2032-01-01'],
    ];
    $metadata = DiditDecisionMetadata::extract(['id_verifications' => $reports], 'primary_id');
    expect($metadata['document_expires_on'])->toBe('2032-01-01');
    $missing = DiditDecisionMetadata::extract(['id_verifications' => [$reports[0]]], 'primary_id');
    expect($missing['document_expires_on'])->toBeNull()
        ->and($missing['document_expiry_node_id'])->toBe('primary_id')
        ->and($missing['document_expiry_metadata_status'])->toBe(MetadataStatus::Missing);
    $duplicate = DiditDecisionMetadata::extract(['id_verifications' => [$reports[1], $reports[1]]], 'primary_id');
    expect($duplicate['document_expires_on'])->toBeNull()
        ->and($duplicate['document_expiry_metadata_status'])->toBe(MetadataStatus::Ambiguous);
});

it('does not attribute document expiry to a missing or invalid source node', function (mixed $node): void {
    $metadata = DiditDecisionMetadata::extract(['id_verifications' => [['node_id' => $node, 'expiration_date' => '2030-01-01']]]);
    expect($metadata['document_expires_on'])->toBeNull()
        ->and($metadata['document_expiry_metadata_status'])->toBe(MetadataStatus::Ambiguous);
})->with([[null], [''], [['node']], [str_repeat('x', 129)], ["node\nprivate"]]);

it('does not treat a wallet or registry credential as an expiring document', function (string $method): void {
    $metadata = DiditDecisionMetadata::extract(['id_verifications' => [[
        'node_id' => 'primary_id', 'verification_method' => $method, 'expiration_date' => '2000-01-01',
    ]]]);
    expect($metadata['document_expires_on'])->toBeNull()
        ->and($metadata['document_expiry_metadata_status'])->toBe(MetadataStatus::NotApplicable);
})->with(['wallet', 'id_lookup']);

it('handles missing non-expiring and malformed document reports without failing the decision', function (mixed $reports, MetadataStatus $expected): void {
    $metadata = DiditDecisionMetadata::extract(['id_verifications' => $reports]);
    expect($metadata['document_expires_on'])->toBeNull()->and($metadata['document_expiry_metadata_status'])->toBe($expected);
})->with([
    [null, MetadataStatus::Missing], [[], MetadataStatus::Missing],
    [[['node_id' => 'primary_id', 'expiration_date' => null]], MetadataStatus::Missing],
    ['malformed', MetadataStatus::Invalid], [[['node_id' => 'primary_id'], 'bad'], MetadataStatus::Invalid],
    [['node_id' => 'not_an_array'], MetadataStatus::Invalid],
    [[['node_id' => 'primary_id', 'verification_method' => 'future']], MetadataStatus::Invalid],
]);
