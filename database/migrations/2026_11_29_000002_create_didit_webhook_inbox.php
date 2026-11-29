<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('identity_verification_attempts', function (Blueprint $table): void {
            $table->timestamp('session_creation_started_at')->nullable();
        });

        Schema::create('didit_webhook_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('event_id')->unique();
            $table->foreignId('attempt_id')->constrained('identity_verification_attempts', indexName: 'didit_event_attempt_fk')->cascadeOnDelete();
            $table->uuid('session_id');
            $table->uuid('application_id');
            $table->string('event_type', 32);
            $table->string('announced_status', 64);
            $table->timestamp('provider_updated_at');
            $table->timestamp('received_at');
            $table->string('status', 16)->default('pending');
            $table->timestamp('processed_at')->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->index(['status', 'received_at'], 'didit_event_pending');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('didit_webhook_events');
        Schema::table('identity_verification_attempts', function (Blueprint $table): void {
            $table->dropColumn('session_creation_started_at');
        });
    }
};
