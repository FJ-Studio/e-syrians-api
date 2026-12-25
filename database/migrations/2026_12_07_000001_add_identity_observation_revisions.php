<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('identity_verification_attempts', function (Blueprint $table): void {
            $table->unsignedBigInteger('decision_revision')->default(0);
            $table->unsignedBigInteger('identity_evidence_revision')->nullable();
        });
        Schema::table('identity_verification_bindings', function (Blueprint $table): void {
            // No old comparison is silently claimed to cover a new observation.
            $table->unsignedBigInteger('matched_decision_revision')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('identity_verification_bindings', function (Blueprint $table): void {
            $table->dropColumn('matched_decision_revision');
        });
        Schema::table('identity_verification_attempts', function (Blueprint $table): void {
            $table->dropColumn(['decision_revision', 'identity_evidence_revision']);
        });
    }
};
