<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;

it('adds nullable private source metadata without importing old approvals and rolls back safely', function (): void {
    $configuration = config('database.connections.'.config('database.default'));
    if (($configuration['driver'] ?? null) === 'sqlite') {
        $configuration['database'] = ':memory:';
        $configuration['url'] = null;
    }
    $connection = DB::build([...$configuration, 'prefix' => 'idv_matching_'.bin2hex(random_bytes(4)).'_']);
    $original = Schema::getFacadeRoot();
    Schema::swap($connection->getSchemaBuilder());
    try {
        Schema::create('identity_verification_attempts', function (Blueprint $table): void {
            $table->id();
            $table->string('provider_status')->nullable();
            $table->text('verified_identity')->nullable();
        });
        $connection->table('identity_verification_attempts')->insert([
            'id' => 1, 'provider_status' => 'Approved', 'verified_identity' => 'existing-ciphertext',
        ]);
        $migration = require database_path('migrations/2026_12_06_000001_add_identity_matching_evidence_metadata.php');
        $migration->up();
        $row = $connection->table('identity_verification_attempts')->first();
        expect($row->identity_document_node_id)->toBeNull()
            ->and($row->identity_evidence_status)->toBeNull()
            ->and($row->provider_status)->toBe('Approved')
            ->and($row->verified_identity)->toBe('existing-ciphertext');
        $migration->down();
        expect(Schema::hasColumn('identity_verification_attempts', 'identity_document_node_id'))->toBeFalse()
            ->and(Schema::hasColumn('identity_verification_attempts', 'identity_evidence_status'))->toBeFalse()
            ->and($connection->table('identity_verification_attempts')->first()->verified_identity)->toBe('existing-ciphertext');
        $migration->up();
        expect($connection->table('identity_verification_attempts')->first()->identity_evidence_status)->toBeNull();
    } finally {
        Schema::dropIfExists('identity_verification_attempts');
        Schema::swap($original);
        $connection->disconnect();
    }
});
