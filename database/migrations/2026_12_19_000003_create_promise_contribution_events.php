<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('promise_contribution_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('contribution_revision_id')
                ->constrained('promise_contribution_revisions', indexName: 'promise_event_input_fk')->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event', 16);
            $table->timestamp('recorded_at');
            $table->unique(['contribution_revision_id', 'event'], 'promise_event_per_revision');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('promise_contribution_events');
    }
};
