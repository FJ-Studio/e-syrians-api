<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('identity_verification_bindings', function (Blueprint $table): void {
            // Nullable ownership markers: existing manual holds are not adopted.
            $table->unsignedInteger('lifecycle_policy_version')->nullable();
            $table->string('lifecycle_status', 32)->nullable();
            $table->string('lifecycle_reason_code', 64)->nullable();
            $table->timestamp('lifecycle_evaluated_at')->nullable();
        });
        Schema::create('identity_verification_binding_changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('binding_id')->constrained('identity_verification_bindings', indexName: 'idv_binding_change_fk')->cascadeOnDelete();
            $table->foreignId('from_attempt_id')->nullable()->constrained('identity_verification_attempts', indexName: 'idv_binding_from_fk')->nullOnDelete();
            $table->foreignId('to_attempt_id')->nullable()->constrained('identity_verification_attempts', indexName: 'idv_binding_to_fk')->nullOnDelete();
            $table->string('from_status', 32)->nullable();
            $table->string('to_status', 32);
            $table->string('match_status', 32);
            $table->unsignedInteger('matching_policy_version')->nullable();
            $table->unsignedInteger('lifecycle_policy_version');
            $table->string('reason_code', 64);
            $table->string('match_reason_code', 64)->nullable();
            $table->string('source', 32);
            $table->timestamp('observed_at');
            $table->index(['binding_id', 'observed_at', 'id'], 'idv_binding_timeline');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('identity_verification_binding_changes');
        Schema::table('identity_verification_bindings', function (Blueprint $table): void {
            $table->dropColumn(['lifecycle_policy_version', 'lifecycle_status', 'lifecycle_reason_code', 'lifecycle_evaluated_at']);
        });
    }
};
