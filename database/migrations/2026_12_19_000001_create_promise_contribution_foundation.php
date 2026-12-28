<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use App\Enums\Promises\PublicationStatus;
use Illuminate\Database\Schema\Blueprint;
use App\Enums\Promises\ContributionStatus;
use Illuminate\Database\Migrations\Migration;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('promises', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('publication_status', 24)->default(PublicationStatus::Draft->value);
            $table->timestamps();
        });

        Schema::create('promise_updates', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('promise_id')->constrained()->restrictOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['promise_id', 'id'], 'promise_update_owner_pair');
        });

        Schema::create('promise_contributions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('kind', 24);
            $table->string('status', 24)->default(ContributionStatus::Draft->value);
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('promise_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('promise_update_id')->nullable();
            $table->foreign(['promise_id', 'promise_update_id'], 'promise_contribution_update_fk')
                ->references(['promise_id', 'id'])->on('promise_updates')->restrictOnDelete();
            $table->timestamps();
            $table->index(['status', 'created_at', 'id'], 'promise_contribution_queue');
            $table->index(['submitted_by', 'created_at', 'id'], 'promise_contribution_mine');
        });

        Schema::create('promise_contribution_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('contribution_id')->constrained('promise_contributions', indexName: 'promise_input_contribution_fk')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->foreignId('edited_by')->nullable()->constrained('users')->nullOnDelete();
            // Private, exact submitted version, including any proposed directory records.
            $table->json('payload');
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();
            $table->unique(['contribution_id', 'version'], 'promise_input_version');
        });

        Schema::create('promise_review_decisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('contribution_revision_id')->unique('promise_review_once')
                ->constrained('promise_contribution_revisions', indexName: 'promise_review_input_fk')->restrictOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('outcome', 24);
            $table->text('private_reason')->nullable();
            $table->timestamp('decided_at');
            $table->timestamps();
        });

        Schema::create('promise_review_checks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('contribution_revision_id')->constrained('promise_contribution_revisions', indexName: 'promise_check_input_fk')->restrictOnDelete();
            $table->string('state', 24);
            $table->unsignedInteger('context_version')->nullable();
            $table->string('relevance', 16)->nullable();
            $table->json('language_flags')->nullable();
            $table->string('model_identifier', 120)->nullable();
            $table->string('policy_version', 40);
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('promise_officials', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('name', 160);
            $table->string('language', 63);
            $table->foreignId('approved_review_id')->constrained('promise_review_decisions', indexName: 'promise_official_review_fk')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('promise_institutions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('name', 160);
            $table->string('language', 63);
            $table->foreignId('approved_review_id')->constrained('promise_review_decisions', indexName: 'promise_institution_review_fk')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('promise_office_terms', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('official_id')->constrained('promise_officials')->restrictOnDelete();
            $table->foreignId('institution_id')->constrained('promise_institutions')->restrictOnDelete();
            $table->foreignId('approved_review_id')->constrained('promise_review_decisions', indexName: 'promise_term_review_fk')->restrictOnDelete();
            $table->string('role', 160);
            $table->string('language', 63);
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->timestamps();
            $table->index(['official_id', 'starts_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('promise_office_terms');
        Schema::dropIfExists('promise_institutions');
        Schema::dropIfExists('promise_officials');
        Schema::dropIfExists('promise_review_checks');
        Schema::dropIfExists('promise_review_decisions');
        Schema::dropIfExists('promise_contribution_revisions');
        Schema::dropIfExists('promise_contributions');
        Schema::dropIfExists('promise_updates');
        Schema::dropIfExists('promises');
    }
};
