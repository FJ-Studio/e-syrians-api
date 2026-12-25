<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;

it('adds nullable metadata without backfilling or changing existing decisions and safely rolls back', function (): void {
    // Isolate DDL from application tables and RefreshDatabase's transaction.
    $connection = DB::build([
        ...config('database.connections.'.config('database.default')),
        'prefix' => 'idv_metadata_'.bin2hex(random_bytes(4)).'_',
    ]);
    $originalSchema = Schema::getFacadeRoot();
    Schema::swap($connection->getSchemaBuilder());
    try {
        Schema::create('identity_verification_attempts', function (Blueprint $table): void {
            $table->id();
            $table->string('provider_status')->nullable();
            $table->timestamp('provider_expires_at')->nullable();
            $table->date('document_expires_on')->nullable();
        });
        Schema::create('identity_verification_status_changes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('attempt_id');
            $table->string('provider_status');
        });
        $connection->table('identity_verification_attempts')->insert([
            'id' => 1, 'provider_status' => 'Approved', 'provider_expires_at' => '2030-06-15 12:00:00',
            'document_expires_on' => '2030-06-15',
        ]);
        $connection->table('identity_verification_status_changes')->insert(['id' => 1, 'attempt_id' => 1, 'provider_status' => 'Approved']);
        $migration = require database_path('migrations/2026_11_29_000003_add_identity_verification_decision_metadata.php');
        $migration->up();
        $upgraded = $connection->table('identity_verification_attempts')->where('id', 1)->first();
        expect($upgraded->provider_status)->toBe('Approved')
            ->and($upgraded->provider_expires_at)->toBe('2030-06-15 12:00:00')
            ->and($upgraded->document_expires_on)->toBe('2030-06-15')
            ->and($upgraded->provider_expiry_metadata_status)->toBeNull()
            ->and($upgraded->document_expiry_metadata_status)->toBeNull()
            ->and($upgraded->document_expiry_node_id)->toBeNull()
            ->and($connection->table('identity_verification_status_changes')->where('id', 1)->value('provider_decision'))->toBeNull();
        // A future document deadline must work on MySQL too, not fail at 2038.
        $connection->table('identity_verification_attempts')->where('id', 1)->update(['provider_expires_at' => '2042-06-15 12:00:00']);
        $connection->table('identity_verification_status_changes')->insert([
            'id' => 2, 'attempt_id' => 1, 'provider_status' => 'Approved',
            'provider_expires_at' => '2042-06-15 12:00:00', 'provider_decision' => 'approved',
        ]);
        $migration->down();
        expect($connection->table('identity_verification_attempts')->where('id', 1)->value('provider_expires_at'))->toBe('2042-06-15 12:00:00')
            ->and($connection->table('identity_verification_status_changes')->count())->toBe(2)
            ->and($connection->table('identity_verification_status_changes')->where('id', 2)->value('provider_status'))->toBe('Approved');
        expect(Schema::hasColumn('identity_verification_attempts', 'provider_expires_at'))->toBeTrue()
            ->and(Schema::hasColumn('identity_verification_attempts', 'document_expiry_node_id'))->toBeFalse()
            ->and(Schema::hasColumn('identity_verification_status_changes', 'provider_decision'))->toBeFalse();
        $migration->up();
        expect($connection->table('identity_verification_attempts')->where('id', 1)->value('provider_expires_at'))->toBe('2042-06-15 12:00:00');
    } finally {
        Schema::dropIfExists('identity_verification_status_changes');
        Schema::dropIfExists('identity_verification_attempts');
        Schema::swap($originalSchema);
        $connection->disconnect();
    }
});
