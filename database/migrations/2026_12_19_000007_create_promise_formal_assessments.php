<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('promise_public_versions', function (Blueprint $table): void {
            $table->unique(['promise_revision_id', 'id'], 'promise_public_version_revision_pair');
        });

        // Separate history from the foundation's one-assessment-per-revision
        // slot. Existing rows are preserved and never treated as editorial verdicts.
        Schema::create('promise_formal_assessments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('promise_revision_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('base_public_version_id');
            $table->unsignedBigInteger('public_version_id')->unique();
            $table->foreignId('approved_review_id')->unique()->constrained('promise_review_decisions')->restrictOnDelete();
            $table->foreignId('assessed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 24);
            $table->text('rationale');
            $table->timestamp('assessed_at');
            $table->foreign(['promise_revision_id', 'base_public_version_id'], 'promise_assessment_base_version_fk')
                ->references(['promise_revision_id', 'id'])->on('promise_public_versions')->restrictOnDelete();
            $table->foreign(['promise_revision_id', 'public_version_id'], 'promise_assessment_public_version_fk')
                ->references(['promise_revision_id', 'id'])->on('promise_public_versions')->restrictOnDelete();
            $table->unique(['promise_revision_id', 'id'], 'promise_formal_assessment_revision_pair');
        });

        Schema::create('promise_formal_assessment_evidence', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('formal_assessment_id');
            $table->unsignedBigInteger('promise_revision_id');
            $table->unsignedBigInteger('promise_source_id')->nullable();
            $table->unsignedTinyInteger('position');
            $table->string('url', 2048);
            $table->string('publisher', 160);
            $table->string('language', 63);
            $table->text('excerpt')->nullable();
            $table->unsignedInteger('video_offset_seconds')->nullable();
            $table->date('published_on')->nullable();
            $table->timestamp('captured_at');
            $table->foreign(['promise_revision_id', 'formal_assessment_id'], 'promise_formal_evidence_assessment_fk')
                ->references(['promise_revision_id', 'id'])->on('promise_formal_assessments')->restrictOnDelete();
            $table->foreign(['promise_revision_id', 'promise_source_id'], 'promise_formal_evidence_source_fk')
                ->references(['promise_revision_id', 'id'])->on('promise_sources')->restrictOnDelete();
            $table->unique(['formal_assessment_id', 'position'], 'promise_formal_evidence_order');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('promise_formal_assessment_evidence');
        Schema::dropIfExists('promise_formal_assessments');
        Schema::table('promise_public_versions', function (Blueprint $table): void {
            $table->dropUnique('promise_public_version_revision_pair');
        });
    }
};
