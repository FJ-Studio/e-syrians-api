<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('promise_update_revisions', function (Blueprint $table): void {
            $table->json('source')->nullable();
        });

        Schema::create('promise_review_directory_maps', function (Blueprint $table): void {
            $table->foreignId('review_id')->primary()->constrained('promise_review_decisions')->restrictOnDelete();
            $table->json('resolved_uuids');
        });

        Schema::create('promise_summary_refresh_requests', function (Blueprint $table): void {
            $table->foreignId('public_version_id')->primary()->constrained('promise_public_versions')->restrictOnDelete();
            $table->timestamp('requested_at');
            $table->index('requested_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('promise_summary_refresh_requests');
        Schema::dropIfExists('promise_review_directory_maps');
        Schema::table('promise_update_revisions', function (Blueprint $table): void {
            $table->dropColumn('source');
        });
    }
};
