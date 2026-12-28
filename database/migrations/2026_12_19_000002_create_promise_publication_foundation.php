<?php

declare(strict_types=1);

use App\Enums\Promises\DeadlineType;
use App\Enums\Promises\SummaryStatus;
use Illuminate\Support\Facades\Schema;
use App\Enums\Promises\AssessmentStatus;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('promise_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('promise_id')->constrained()->restrictOnDelete();
            $table->foreignId('approved_review_id')->unique('promise_revision_review_once')
                ->constrained('promise_review_decisions', indexName: 'promise_revision_review_fk')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->string('original_title', 160);
            $table->text('original_text');
            $table->string('original_language', 63);
            $table->date('statement_on')->nullable();
            $table->string('deadline_type', 16)->default(DeadlineType::None->value);
            $table->date('deadline_start_on')->nullable();
            $table->date('deadline_end_on')->nullable();
            // Source wording, precision, relative anchor and correction/extension metadata.
            $table->json('deadline_details')->nullable();
            $table->text('change_reason')->nullable();
            $table->timestamp('published_at');
            $table->timestamps();
            $table->unique(['promise_id', 'version']);
            $table->unique(['promise_id', 'id'], 'promise_revision_owner_pair');
            $table->index(['deadline_start_on', 'deadline_end_on'], 'promise_revision_deadline');
        });

        Schema::create('promise_sources', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('promise_revision_id')->constrained()->restrictOnDelete();
            $table->string('url', 2048);
            $table->string('publisher', 160);
            $table->string('language', 63);
            $table->text('excerpt')->nullable();
            $table->unsignedInteger('video_offset_seconds')->nullable();
            $table->date('published_on')->nullable();
            $table->timestamp('captured_at');
            $table->timestamps();
            $table->unique(['promise_revision_id', 'id'], 'promise_source_revision_pair');
        });

        Schema::create('promise_responsibilities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('promise_revision_id')->constrained()->restrictOnDelete();
            $table->foreignId('official_id')->nullable()->constrained('promise_officials')->restrictOnDelete();
            $table->foreignId('institution_id')->nullable()->constrained('promise_institutions')->restrictOnDelete();
            $table->foreignId('office_term_id')->nullable()->constrained('promise_office_terms')->restrictOnDelete();
            // Historical public directory labels, never contributor/reviewer account data.
            $table->json('attribution_snapshot');
            $table->timestamps();
        });

        Schema::create('promise_classifications', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('kind', 16);
            $table->string('code', 80);
            $table->json('labels');
            $table->timestamps();
            $table->unique(['kind', 'code']);
        });

        Schema::create('promise_revision_classification', function (Blueprint $table): void {
            $table->foreignId('promise_revision_id')->constrained(indexName: 'promise_classification_revision_fk')->restrictOnDelete();
            $table->foreignId('promise_classification_id')->constrained(indexName: 'promise_classification_item_fk')->restrictOnDelete();
            $table->primary(['promise_revision_id', 'promise_classification_id'], 'promise_classification_pair');
        });

        Schema::create('promise_assessments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('promise_revision_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('assessed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 24)->default(AssessmentStatus::NotAssessed->value);
            $table->text('reason')->nullable();
            $table->timestamp('assessed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('promise_assessment_sources', function (Blueprint $table): void {
            $table->unsignedBigInteger('promise_revision_id');
            $table->unsignedBigInteger('promise_source_id');
            $table->primary(['promise_revision_id', 'promise_source_id'], 'promise_assessment_source_pair');
            $table->foreign('promise_revision_id', 'promise_evidence_assessment_fk')
                ->references('promise_revision_id')->on('promise_assessments')->restrictOnDelete();
            $table->foreign(['promise_revision_id', 'promise_source_id'], 'promise_evidence_source_fk')
                ->references(['promise_revision_id', 'id'])->on('promise_sources')->restrictOnDelete();
        });

        Schema::create('promise_public_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('promise_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->unsignedBigInteger('promise_revision_id');
            $table->foreign(['promise_id', 'promise_revision_id'], 'promise_public_revision_fk')
                ->references(['promise_id', 'id'])->on('promise_revisions')->restrictOnDelete();
            $table->string('event', 24);
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('private_reason')->nullable();
            $table->timestamp('published_at');
            $table->timestamps();
            $table->unique(['promise_id', 'version']);
        });

        Schema::create('promise_update_revisions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('promise_id');
            $table->unsignedBigInteger('promise_update_id');
            $table->foreign(['promise_id', 'promise_update_id'], 'promise_update_revision_owner_fk')
                ->references(['promise_id', 'id'])->on('promise_updates')->restrictOnDelete();
            $table->foreignId('approved_review_id')->unique('promise_update_review_once')
                ->constrained('promise_review_decisions', indexName: 'promise_update_review_fk')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->text('body');
            $table->string('original_language', 63);
            // Half-open validity interval in the promise's public history.
            $table->unsignedInteger('visible_from_version');
            $table->unsignedInteger('visible_until_version')->nullable();
            $table->foreign(['promise_id', 'visible_from_version'], 'promise_update_from_fk')
                ->references(['promise_id', 'version'])->on('promise_public_versions')->restrictOnDelete();
            $table->foreign(['promise_id', 'visible_until_version'], 'promise_update_until_fk')
                ->references(['promise_id', 'version'])->on('promise_public_versions')->restrictOnDelete();
            $table->timestamp('published_at');
            $table->timestamps();
            $table->unique(['promise_update_id', 'version'], 'promise_update_revision_once');
            $table->index(['promise_id', 'visible_from_version', 'visible_until_version'], 'promise_update_public_window');
        });

        Schema::create('promise_summaries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('public_version_id')->constrained('promise_public_versions')->restrictOnDelete();
            $table->string('language', 8);
            $table->string('status', 16)->default(SummaryStatus::Pending->value);
            $table->text('text')->nullable();
            $table->char('input_fingerprint', 64);
            $table->string('model_identifier', 120)->nullable();
            $table->string('policy_version', 40);
            $table->timestamp('generated_at')->nullable();
            $table->timestamp('invalidated_at')->nullable();
            $table->timestamps();
            $table->unique(['public_version_id', 'language'], 'promise_summary_version_locale');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('promise_summaries');
        Schema::dropIfExists('promise_update_revisions');
        Schema::dropIfExists('promise_public_versions');
        Schema::dropIfExists('promise_assessment_sources');
        Schema::dropIfExists('promise_assessments');
        Schema::dropIfExists('promise_revision_classification');
        Schema::dropIfExists('promise_classifications');
        Schema::dropIfExists('promise_responsibilities');
        Schema::dropIfExists('promise_sources');
        Schema::dropIfExists('promise_revisions');
    }
};
