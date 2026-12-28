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

        $review = require database_path('migrations/2026_12_19_000004_add_promise_review_publication_storage.php');
        $review->up();
        expect(Schema::hasTable('promise_review_directory_maps'))->toBeTrue()
            ->and(Schema::hasTable('promise_summary_refresh_requests'))->toBeTrue()
            ->and(Schema::hasColumn('promise_update_revisions', 'source'))->toBeTrue();
        $review->down();
        expect(Schema::hasTable('promise_review_directory_maps'))->toBeFalse()
            ->and(Schema::hasTable('promise_summary_refresh_requests'))->toBeFalse()
            ->and(Schema::hasColumn('promise_update_revisions', 'source'))->toBeFalse()
            ->and(Schema::hasTable('promise_update_revisions'))->toBeTrue()
            ->and(Schema::hasTable('promise_contribution_events'))->toBeTrue();
        $review->up();
        expect(Schema::hasColumn('promise_update_revisions', 'source'))->toBeTrue();

        $takedown = require database_path('migrations/2026_12_19_000005_add_promise_takedown_storage.php');
        $takedown->up();
        expect(Schema::hasColumn('promise_public_versions', 'takedown_update_id'))->toBeTrue()
            ->and(Schema::hasColumn('promise_summary_refresh_requests', 'cancelled_at'))->toBeTrue();

        $takedown->down();
        expect(Schema::hasColumn('promise_public_versions', 'takedown_update_id'))->toBeFalse()
            ->and(Schema::hasColumn('promise_summary_refresh_requests', 'cancelled_at'))->toBeFalse()
            ->and(Schema::hasColumn('promise_update_revisions', 'source'))->toBeTrue();
        $takedown->up();
        expect(Schema::hasColumn('promise_public_versions', 'takedown_update_id'))->toBeTrue()
            ->and(Schema::hasColumn('promise_summary_refresh_requests', 'cancelled_at'))->toBeTrue();

        $deadlines = require database_path('migrations/2026_12_19_000006_create_promise_deadline_changes.php');
        $deadlines->up();
        expect(Schema::hasTable('promise_deadline_changes'))->toBeTrue()
            ->and(Schema::hasColumn('promise_sources', 'is_deadline_evidence'))->toBeTrue();
        $deadlines->down();
        expect(Schema::hasTable('promise_deadline_changes'))->toBeFalse()
            ->and(Schema::hasColumn('promise_sources', 'is_deadline_evidence'))->toBeFalse()
            ->and(Schema::hasColumn('promise_public_versions', 'takedown_update_id'))->toBeTrue();
        $deadlines->up();
        expect(Schema::hasTable('promise_deadline_changes'))->toBeTrue()
            ->and(Schema::hasColumn('promise_sources', 'is_deadline_evidence'))->toBeTrue();

        $assessments = require database_path('migrations/2026_12_19_000007_create_promise_formal_assessments.php');
        $assessments->up();
        expect(Schema::hasTable('promise_formal_assessments'))->toBeTrue()
            ->and(Schema::hasTable('promise_formal_assessment_evidence'))->toBeTrue();
        $assessments->down();
        expect(Schema::hasTable('promise_formal_assessments'))->toBeFalse()
            ->and(Schema::hasTable('promise_formal_assessment_evidence'))->toBeFalse()
            ->and(Schema::hasTable('promise_assessments'))->toBeTrue()
            ->and(Schema::hasTable('promise_deadline_changes'))->toBeTrue();
        $assessments->up();
        expect(Schema::hasTable('promise_formal_assessment_evidence'))->toBeTrue();
    } finally {
        Schema::swap($original);
        $connection->disconnect();
    }
});
