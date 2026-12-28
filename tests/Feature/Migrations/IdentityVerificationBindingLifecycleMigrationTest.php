<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;

it('adds inert lifecycle metadata and private history without adopting existing holds and rolls back safely', function (): void {
    // Foreign-key names are schema-global on MySQL: a table prefix alone
    // cannot isolate this DDL from the application's already-migrated tables.
    $connection = DB::build(['driver' => 'sqlite', 'database' => ':memory:',
        'foreign_key_constraints' => true, 'prefix' => 'idv_binding_'.bin2hex(random_bytes(4)).'_']);
    $original = Schema::getFacadeRoot();
    Schema::swap($connection->getSchemaBuilder());
    try {
        Schema::create('identity_verification_attempts', function (Blueprint $table): void {
            $table->id();
        });
        Schema::create('identity_verification_bindings', function (Blueprint $table): void {
            $table->id();
            $table->string('status');
            $table->string('match_status');
        });
        $connection->table('identity_verification_attempts')->insert(['id' => 1]);
        $connection->table('identity_verification_bindings')->insert(['id' => 1, 'status' => 'revoked', 'match_status' => 'needs_review']);
        $migration = require database_path('migrations/2026_12_06_000002_add_identity_binding_lifecycle.php');
        $migration->up();
        $row = $connection->table('identity_verification_bindings')->first();
        expect($row->status)->toBe('revoked')->and($row->match_status)->toBe('needs_review')
            ->and($row->lifecycle_status)->toBeNull()->and($row->lifecycle_policy_version)->toBeNull()
            ->and($row->lifecycle_reason_code)->toBeNull()->and($row->lifecycle_evaluated_at)->toBeNull()
            ->and($connection->table('identity_verification_binding_changes')->count())->toBe(0);
        $connection->table('identity_verification_binding_changes')->insert([
            'binding_id' => 1, 'from_attempt_id' => 1, 'to_attempt_id' => 1,
            'from_status' => 'active', 'to_status' => 'revoked', 'match_status' => 'matched',
            'matching_policy_version' => 1, 'lifecycle_policy_version' => 1,
            'reason_code' => 'provider_withdrawn', 'source' => 'webhook', 'observed_at' => '2026-12-06 00:00:00',
        ]);
        $connection->table('identity_verification_attempts')->where('id', 1)->delete();
        $change = $connection->table('identity_verification_binding_changes')->first();
        expect($change->from_attempt_id)->toBeNull()->and($change->to_attempt_id)->toBeNull();
        $migration->down();
        expect(Schema::hasTable('identity_verification_binding_changes'))->toBeFalse()
            ->and(Schema::hasColumn('identity_verification_bindings', 'lifecycle_status'))->toBeFalse()
            ->and($connection->table('identity_verification_bindings')->first()->status)->toBe('revoked');
        $migration->up();
        expect($connection->table('identity_verification_bindings')->first()->lifecycle_policy_version)->toBeNull();
    } finally {
        Schema::dropIfExists('identity_verification_binding_changes');
        Schema::dropIfExists('identity_verification_bindings');
        Schema::dropIfExists('identity_verification_attempts');
        Schema::swap($original);
        $connection->disconnect();
    }
});
