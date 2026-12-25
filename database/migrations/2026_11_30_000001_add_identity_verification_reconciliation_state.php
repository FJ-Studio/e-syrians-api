<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('identity_verification_attempts', function (Blueprint $table): void {
            $table->dateTime('reconciliation_due_at')->nullable();
            $table->uuid('reconciliation_lease_token')->nullable();
            $table->dateTime('reconciliation_lease_expires_at')->nullable();
            $table->unsignedSmallInteger('reconciliation_failures')->default(0);
            $table->string('reconciliation_last_error_code', 64)->nullable();
            $table->index(['reconciliation_due_at', 'reconciliation_lease_expires_at'], 'idv_reconciliation_due');
        });
    }

    public function down(): void
    {
        Schema::table('identity_verification_attempts', function (Blueprint $table): void {
            $table->dropIndex('idv_reconciliation_due');
            $table->dropColumn(['reconciliation_due_at', 'reconciliation_lease_token', 'reconciliation_lease_expires_at', 'reconciliation_failures', 'reconciliation_last_error_code']);
        });
    }
};
