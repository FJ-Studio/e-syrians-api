<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('promise_review_directory_maps', function (Blueprint $table): void {
            $table->json('approved_names')->nullable();
        });
        foreach (['promise_officials', 'promise_institutions'] as $table) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->json('name_translations')->nullable();
                $blueprint->foreignId('names_review_id')->nullable()->constrained('promise_review_decisions')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::table('promise_review_directory_maps', fn (Blueprint $table) => $table->dropColumn('approved_names'));
        foreach (['promise_officials', 'promise_institutions'] as $table) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->dropConstrainedForeignId('names_review_id');
                $blueprint->dropColumn('name_translations');
            });
        }
    }
};
