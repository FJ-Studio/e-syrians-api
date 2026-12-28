<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('identity_verification_attempts', function (Blueprint $table): void {
            // Separate provenance from document expiry: a valid ID result may
            // have no expiration date. No existing evidence is backfilled.
            $table->string('identity_document_node_id', 128)->nullable();
            $table->string('identity_evidence_status', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('identity_verification_attempts', function (Blueprint $table): void {
            $table->dropColumn(['identity_document_node_id', 'identity_evidence_status']);
        });
    }
};
