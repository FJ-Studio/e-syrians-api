<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;

it('adds inert reconciliation state without changing provider observations and rolls back safely', function (): void {
    $configuration = config('database.connections.'.config('database.default'));
    if (($configuration['driver'] ?? null) === 'sqlite') {
        // Named indexes are database-global in SQLite. A table prefix alone
        // cannot isolate DDL when CI runs against a file-backed application DB.
        $configuration['database'] = ':memory:';
        $configuration['url'] = null;
    }
    $connection = DB::build([
        ...$configuration,
        'prefix' => 'idv_reconcile_'.bin2hex(random_bytes(4)).'_',
    ]);
    $original = Schema::getFacadeRoot();
    Schema::swap($connection->getSchemaBuilder());
    try {
        Schema::create('identity_verification_attempts', static function (Blueprint $table): void {
            $table->id();
            $table->string('provider_status')->nullable();
        });
        $connection->table('identity_verification_attempts')->insert(['id' => 1, 'provider_status' => 'Approved']);
        $migration = require database_path('migrations/2026_11_30_000001_add_identity_verification_reconciliation_state.php');
        $migration->up();
        $row = $connection->table('identity_verification_attempts')->first();
        expect($row->provider_status)->toBe('Approved')
            ->and($row->reconciliation_failures)->toBe(0)
            ->and($row->reconciliation_due_at)->toBeNull()
            ->and($row->reconciliation_lease_token)->toBeNull()
            ->and($row->reconciliation_last_error_code)->toBeNull();
        $connection->table('identity_verification_attempts')->where('id', 1)->update([
            'reconciliation_due_at' => '2042-06-15 00:00:00',
        ]);
        $migration->down();
        expect($connection->table('identity_verification_attempts')->first()->provider_status)->toBe('Approved')
            ->and(Schema::hasColumn('identity_verification_attempts', 'reconciliation_due_at'))->toBeFalse()
            ->and($original->hasIndex('identity_verification_attempts', 'idv_reconciliation_due'))->toBeTrue();
        $migration->up();
        expect($connection->table('identity_verification_attempts')->first()->reconciliation_due_at)->toBeNull();
    } finally {
        Schema::dropIfExists('identity_verification_attempts');
        Schema::swap($original);
        $connection->disconnect();
    }
});
