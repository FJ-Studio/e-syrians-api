<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('promise_summary_refresh_requests', function (Blueprint $table): void {
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->uuid('lease_token')->nullable();
            $table->timestamp('lease_expires_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->index(['finished_at', 'cancelled_at', 'requested_at'], 'promise_summary_due');
        });

        Schema::table('promise_summaries', function (Blueprint $table): void {
            $table->unsignedInteger('updates_total')->nullable();
            $table->unsignedTinyInteger('updates_included')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('promise_summaries', function (Blueprint $table): void {
            $table->dropColumn(['updates_total', 'updates_included']);
        });

        Schema::table('promise_summary_refresh_requests', function (Blueprint $table): void {
            $table->dropIndex('promise_summary_due');
            $table->dropColumn(['attempts', 'next_attempt_at', 'lease_token', 'lease_expires_at', 'finished_at']);
        });
    }
};
