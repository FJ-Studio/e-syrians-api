<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;

it('adds inert observation fences without claiming old matches and rolls back without losing identity data', function (): void {
    $connection = DB::build(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'idv_revision_'.bin2hex(random_bytes(4)).'_']);
    $original = Schema::getFacadeRoot();
    Schema::swap($connection->getSchemaBuilder());
    try {
        Schema::create('identity_verification_attempts', function (Blueprint $table): void {
            $table->id();
            $table->string('provider_status');
            $table->text('verified_identity');
        });
        Schema::create('identity_verification_bindings', function (Blueprint $table): void {
            $table->id();
            $table->string('status');
            $table->string('match_status');
        });
        $connection->table('identity_verification_attempts')->insert(['id' => 1, 'provider_status' => 'Approved', 'verified_identity' => 'existing-ciphertext']);
        $connection->table('identity_verification_bindings')->insert(['id' => 1, 'status' => 'active', 'match_status' => 'matched']);
        $migration = require database_path('migrations/2026_12_07_000001_add_identity_observation_revisions.php');
        $migration->up();
        $attempt = $connection->table('identity_verification_attempts')->first();
        $binding = $connection->table('identity_verification_bindings')->first();
        expect($attempt->decision_revision)->toBe(0)->and($attempt->identity_evidence_revision)->toBeNull()
            ->and($binding->matched_decision_revision)->toBeNull()
            ->and($binding->status)->toBe('active')->and($binding->match_status)->toBe('matched')
            ->and($attempt->verified_identity)->toBe('existing-ciphertext');
        $migration->down();
        expect(Schema::hasColumn('identity_verification_attempts', 'decision_revision'))->toBeFalse()
            ->and(Schema::hasColumn('identity_verification_bindings', 'matched_decision_revision'))->toBeFalse()
            ->and($connection->table('identity_verification_attempts')->first()->verified_identity)->toBe('existing-ciphertext');
        $migration->up();
        expect($connection->table('identity_verification_bindings')->first()->matched_decision_revision)->toBeNull();
    } finally {
        Schema::dropIfExists('identity_verification_bindings');
        Schema::dropIfExists('identity_verification_attempts');
        Schema::swap($original);
        $connection->disconnect();
    }
});
