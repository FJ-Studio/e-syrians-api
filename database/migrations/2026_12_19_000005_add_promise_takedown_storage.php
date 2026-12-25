<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('promise_public_versions', function (Blueprint $table): void {
            $table->unsignedBigInteger('takedown_update_id')->nullable();
            $table->unique('takedown_update_id', 'promise_single_update_takedown');
            $table->foreign(['promise_id', 'takedown_update_id'])
                ->references(['promise_id', 'id'])->on('promise_updates')->restrictOnDelete();
        });

        Schema::table('promise_summary_refresh_requests', function (Blueprint $table): void {
            $table->timestamp('cancelled_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('promise_summary_refresh_requests', function (Blueprint $table): void {
            $table->dropColumn('cancelled_at');
        });

        Schema::table('promise_public_versions', function (Blueprint $table): void {
            $table->dropForeign(['promise_id', 'takedown_update_id']);
            $table->dropUnique('promise_single_update_takedown');
            $table->dropColumn('takedown_update_id');
        });
    }
};
