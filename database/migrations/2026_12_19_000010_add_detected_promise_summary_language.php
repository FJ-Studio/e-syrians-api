<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('promise_summary_refresh_requests', function (Blueprint $table): void {
            $table->string('detected_language', 3)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('promise_summary_refresh_requests', function (Blueprint $table): void {
            $table->dropColumn('detected_language');
        });
    }
};
