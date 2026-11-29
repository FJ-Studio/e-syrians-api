<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('polls', function (Blueprint $table): void {
            $table->unsignedBigInteger('created_by')->nullable()->change();
            // Minimal access rules copied from a removed creator's saved list.
            // Typed identifier hashes only; never raw contacts or user IDs.
            $table->json('retained_audience')->nullable();
        });
        Schema::table('poll_options', function (Blueprint $table): void {
            $table->unsignedBigInteger('created_by')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Restoring attribution or discarding retained access rules cannot be
        // done losslessly. Never fabricate an author or open a restricted poll.
        if (DB::table('polls')->whereNull('created_by')->orWhereNotNull('retained_audience')->exists()
            || DB::table('poll_options')->whereNull('created_by')->exists()) {
            throw new RuntimeException('Retained poll data prevents a lossless rollback.');
        }
        Schema::table('poll_options', fn (Blueprint $table) => $table->unsignedBigInteger('created_by')->nullable(false)->change());
        Schema::table('polls', function (Blueprint $table): void {
            $table->unsignedBigInteger('created_by')->nullable(false)->change();
            $table->dropColumn('retained_audience');
        });
    }
};
