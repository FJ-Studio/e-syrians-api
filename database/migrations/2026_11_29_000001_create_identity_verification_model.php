<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;
use App\Enums\IdentityVerificationMatchStatus;
use App\Enums\IdentityVerificationBindingStatus;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('identity_verification_attempts', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('credit_id')->unique()->constrained('identity_verification_credits', indexName: 'idv_attempt_credit_fk')->cascadeOnDelete();
            $table->string('provider', 32)->default('didit');
            $table->string('environment', 16)->default('live');
            $table->uuid('provider_session_id')->nullable()->unique();
            $table->uuid('workflow_id')->nullable();
            $table->uuid('application_id')->nullable();
            // Preserve the provider's exact status, including future unknown values.
            $table->string('provider_status', 64)->nullable();
            $table->timestamp('consented_at')->nullable();
            $table->timestamp('provider_updated_at')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('provider_expires_at')->nullable();
            $table->date('document_expires_on')->nullable();
            $table->text('verified_identity')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'created_at'], 'idv_attempt_user_time');
            $table->index(['provider_status', 'last_synced_at'], 'idv_attempt_sync');
            $table->unique(['id', 'user_id'], 'idv_attempt_user_pair');
        });

        Schema::create('identity_verification_status_changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('attempt_id')->constrained('identity_verification_attempts', indexName: 'idv_status_attempt_fk')->cascadeOnDelete();
            $table->string('provider_status', 64);
            $table->string('source', 32);
            $table->timestamp('provider_updated_at')->nullable();
            $table->timestamp('observed_at');
            $table->index(['attempt_id', 'observed_at', 'id'], 'idv_status_timeline');
        });

        Schema::create('identity_verification_bindings', function (Blueprint $table): void {
            $table->id();
            // A single current binding; previous attempts and observations remain separate.
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('attempt_id');
            $table->foreign(['attempt_id', 'user_id'], 'idv_binding_attempt_user_fk')
                ->references(['id', 'user_id'])->on('identity_verification_attempts')->cascadeOnDelete();
            $table->string('status', 32)->default(IdentityVerificationBindingStatus::Pending->value);
            $table->string('match_status', 32)->default(IdentityVerificationMatchStatus::Unchecked->value);
            $table->unsignedInteger('matching_policy_version')->nullable();
            // Reserved for a keyed comparison fingerprint, not a plain hash of personal data.
            $table->string('profile_fingerprint', 64)->nullable();
            $table->string('reason_code', 64)->nullable();
            $table->timestamp('matched_at')->nullable();
            $table->timestamp('valid_until')->nullable();
            $table->timestamp('last_evaluated_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('identity_verification_bindings');
        Schema::dropIfExists('identity_verification_status_changes');
        Schema::dropIfExists('identity_verification_attempts');
    }
};
