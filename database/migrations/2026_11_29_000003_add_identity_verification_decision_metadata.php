<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('identity_verification_attempts', function (Blueprint $table): void {
            // Document-related deadlines can exceed MySQL TIMESTAMP's 2038 limit.
            $table->dateTime('provider_expires_at')->nullable()->change();
            // Nullable for existing observations: no backfill or inferred policy.
            $table->string('provider_expiry_metadata_status', 32)->nullable();
            $table->string('document_expiry_metadata_status', 32)->nullable();
            $table->string('document_expiry_node_id', 128)->nullable();
        });
        Schema::table('identity_verification_status_changes', function (Blueprint $table): void {
            $table->string('provider_decision', 32)->nullable();
            $table->dateTime('provider_expires_at')->nullable();
            $table->date('document_expires_on')->nullable();
            $table->string('provider_expiry_metadata_status', 32)->nullable();
            $table->string('document_expiry_metadata_status', 32)->nullable();
            $table->string('document_expiry_node_id', 128)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('identity_verification_status_changes', function (Blueprint $table): void {
            $table->dropColumn(['provider_decision', 'provider_expires_at', 'document_expires_on', 'provider_expiry_metadata_status', 'document_expiry_metadata_status', 'document_expiry_node_id']);
        });
        Schema::table('identity_verification_attempts', function (Blueprint $table): void {
            $table->dropColumn(['provider_expiry_metadata_status', 'document_expiry_metadata_status', 'document_expiry_node_id']);
            // Do not narrow the pre-existing deadline back to TIMESTAMP: dates
            // beyond 2038 written after upgrade must survive a code rollback.
        });
    }
};
