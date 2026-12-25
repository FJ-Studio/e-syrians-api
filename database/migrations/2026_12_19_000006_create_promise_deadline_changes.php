<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('promise_sources', function (Blueprint $table): void {
            $table->boolean('is_deadline_evidence')->default(false);
        });

        Schema::create('promise_deadline_changes', function (Blueprint $table): void {
            $table->foreignId('promise_revision_id')->primary()->constrained('promise_revisions');
            $table->foreignId('base_public_version_id')->constrained('promise_public_versions');
            // The last regular promise revision; deadline-only changes do not
            // replace the editorial baseline for the rest of the promise.
            $table->foreignId('content_base_revision_id')->constrained('promise_revisions');
            $table->string('kind', 16);
            $table->date('announced_on')->nullable();
            $table->unsignedBigInteger('evidence_source_id');
            $table->foreign(['promise_revision_id', 'evidence_source_id'], 'promise_deadline_evidence_fk')
                ->references(['promise_revision_id', 'id'])->on('promise_sources')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('promise_deadline_changes');
        Schema::table('promise_sources', function (Blueprint $table): void {
            $table->dropColumn('is_deadline_evidence');
        });
    }
};
