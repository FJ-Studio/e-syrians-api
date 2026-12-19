<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;

it('upgrades rolls back and reapplies only the additive promise tables', function (): void {
    $connection = DB::build(['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true]);
    $original = Schema::getFacadeRoot();
    Schema::swap($connection->getSchemaBuilder());

    try {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        $connection->table('users')->insert(['id' => 1, 'name' => 'Existing fictional account']);
        $contributions = require database_path('migrations/2026_12_19_000001_create_promise_contribution_foundation.php');
        $publications = require database_path('migrations/2026_12_19_000002_create_promise_publication_foundation.php');
        $contributions->up();
        $publications->up();
        expect(Schema::hasTable('promise_summaries'))->toBeTrue()
            ->and(Schema::hasTable('promise_review_decisions'))->toBeTrue();

        $publications->down();
        $contributions->down();
        expect(Schema::getTableListing())->toBe(['main.users'])
            ->and($connection->table('users')->where('id', 1)->value('name'))->toBe('Existing fictional account');

        $contributions->up();
        $publications->up();
        expect(Schema::hasTable('promise_update_revisions'))->toBeTrue()
            ->and($connection->table('users')->count())->toBe(1);

        $audit = require database_path('migrations/2026_12_19_000003_create_promise_contribution_events.php');
        $audit->up();
        expect(Schema::hasTable('promise_contribution_events'))->toBeTrue();
        $audit->down();
        expect(Schema::hasTable('promise_contribution_events'))->toBeFalse()
            ->and(Schema::hasTable('promise_contribution_revisions'))->toBeTrue();
        $audit->up();
        expect(Schema::hasTable('promise_contribution_events'))->toBeTrue()
            ->and($connection->table('users')->count())->toBe(1);
    } finally {
        Schema::swap($original);
        $connection->disconnect();
    }
});
