<?php

declare(strict_types=1);

use App\Models\User;
use Laravel\Sanctum\Sanctum;
use App\Models\Promises\Promise;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use App\Models\Promises\PromiseUpdate;
use App\Enums\Promises\PublicationStatus;
use App\Models\Promises\PromiseInstitution;
use Tests\Support\PromiseFoundationFixture;
use App\Models\Promises\PromiseContribution;
use App\Models\Promises\PromiseClassification;
use App\Models\Promises\PromiseSummaryRefreshRequest;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Queue::fake();
});

function editorialMember(): User
{
    return User::factory()->create(['verified_at' => now()]);
}

function editorialAdmin(): User
{
    return User::factory()->create(['verified_at' => null])->assignRole('admin');
}

function editorialBundle(): array
{
    return [
        'original_title' => 'Equip a fictional service centre',
        'original_text' => 'A fictional institution promises to equip a demonstration service centre.',
        'original_language' => 'en',
        'statement_on' => '2026-12-01',
        'deadline' => ['type' => 'month', 'value' => '2027-06'],
        'directory_proposals' => [
            ['ref' => 'term', 'type' => 'office_term', 'role' => 'Director', 'language' => 'en',
                'official_proposal_ref' => 'person', 'institution_proposal_ref' => 'office', 'starts_on' => '2026-01-01'],
            ['ref' => 'person', 'type' => 'official', 'name' => 'Fictional director', 'language' => 'en',
                'name_translations' => ['ar' => 'المدير الخيالي', 'ku' => 'Birêveberê xeyalî']],
            ['ref' => 'office', 'type' => 'institution', 'name' => 'Fictional institution', 'language' => 'en',
                'name_translations' => ['ar' => 'المؤسسة الخيالية', 'ku' => 'Saziya xeyalî']],
        ],
        'responsibles' => [['office_term_proposal_ref' => 'term']],
        'sources' => [[
            'url' => 'https://example.org/statement',
            'publisher' => 'Fictional source',
            'source_language' => 'en',
            'excerpt' => 'The centre will be equipped.',
            'published_on' => '2026-12-01',
        ]],
    ];
}

function editorialContribution(string $uuid): PromiseContribution
{
    return PromiseContribution::query()->where('uuid', $uuid)->firstOrFail();
}

it('publishes exactly the approved promise version with its evidence, attributed office, and durable refresh request', function (): void {
    $member = editorialMember();
    $admin = editorialAdmin();
    $subject = PromiseClassification::query()->create(['kind' => 'subject', 'code' => 'service', 'labels' => ['en' => 'Services']]);
    $input = [...editorialBundle(), 'subject_ids' => [$subject->uuid]];
    Sanctum::actingAs($member);
    $uuid = $this->postJson('/promise-submissions', $input)->assertCreated()->json('data.id');
    $this->postJson("/promise-contributions/$uuid/submit", ['expected_version' => 1])->assertOk();
    $this->patchJson("/promise-contributions/$uuid", ['expected_version' => 1, 'original_title' => 'Revised fictional commitment'])
        ->assertOk()->assertJsonPath('data.version', 2);
    $path = "/editorial/promise-contributions/$uuid/approve";
    $this->postJson($path, ['expected_version' => 2])->assertForbidden();

    Sanctum::actingAs($admin);
    $this->postJson($path, ['expected_version' => 1])->assertConflict()
        ->assertJsonPath('data.code', 'promise_revision_conflict');
    $this->assertDatabaseCount('promise_review_decisions', 0);
    $this->assertDatabaseCount('promises', 0);
    $this->postJson($path, ['expected_version' => 2, 'original_title' => 'Unreviewed edit'])->assertUnprocessable();

    $publicId = $this->postJson($path, ['expected_version' => 2, 'reason' => 'Compared with the source.'])
        ->assertOk()->assertJsonPath('data.state', 'approved')->assertJsonPath('data.version', 2)
        ->assertJsonPath('data.review.outcome', 'approve')->json('data.promise_id');

    $promise = Promise::query()->where('uuid', $publicId)->firstOrFail();
    $public = $promise->latestPublicVersion()->firstOrFail();
    $revision = $public->revision;
    expect($promise->getAttribute('publication_status'))->toBe(PublicationStatus::Published)
        ->and($promise->getAttribute('submitted_by'))->toBe($member->id)
        ->and($revision->getAttribute('original_title'))->toBe('Revised fictional commitment')
        ->and($revision->getAttribute('deadline_details')['value'])->toBe('2027-06')
        ->and($revision->getAttribute('deadline_end_on')->toDateString())->toBe('2027-06-30')
        ->and($revision->approvedReview->revision->getAttribute('version'))->toBe(2)
        ->and($revision->approvedReview->getAttribute('reviewed_by'))->toBe($admin->id)
        ->and($revision->sources()->firstOrFail()->getAttribute('url'))->toBe($input['sources'][0]['url'])
        ->and($revision->classifications()->firstOrFail()->getKey())->toBe($subject->id);
    $snapshot = $revision->responsibilities()->firstOrFail()->getAttribute('attribution_snapshot');
    expect($snapshot['official_name'])->toBe('Fictional director')
        ->and($snapshot['institution_name'])->toBe('Fictional institution')
        ->and($snapshot['role'])->toBe('Director')
        ->and($snapshot['starts_on'])->toBe('2026-01-01');
    $this->assertDatabaseHas('promise_summary_refresh_requests', ['public_version_id' => $public->id]);
    $this->assertDatabaseCount('promise_summaries', 0);
    $this->getJson('/promises')->assertOk()->assertJsonPath('data.total', 1);
    $this->postJson($path, ['expected_version' => 2])->assertConflict()
        ->assertJsonPath('data.code', 'promise_invalid_review_transition');
    $this->assertDatabaseCount('promise_review_decisions', 1);
    $this->assertDatabaseCount('promise_summary_refresh_requests', 1);
    Sanctum::actingAs($member);
    $this->getJson("/promise-contributions/$uuid")->assertOk()->assertJsonPath('data.promise_id', $publicId)
        ->assertJsonPath('data.review.reason', 'Compared with the source.');
    Http::assertNothingSent();
    Queue::assertNothingPushed();
});

it('requires explicit editorial access and a reason for negative decisions, and never publishes them', function (): void {
    $member = editorialMember();
    Sanctum::actingAs($member);
    $uuid = $this->postJson('/promise-submissions', editorialBundle())->assertCreated()->json('data.id');
    $draft = "/editorial/promise-contributions/$uuid";

    Sanctum::actingAs(editorialAdmin());
    $this->postJson("$draft/approve", ['expected_version' => 1])->assertConflict();
    $this->postJson("$draft/reject", ['expected_version' => 1])->assertUnprocessable();
    Sanctum::actingAs($member);
    $this->postJson("/promise-contributions/$uuid/submit", ['expected_version' => 1])->assertOk();

    $admin = editorialAdmin();
    Sanctum::actingAs($admin);
    $this->postJson("$draft/request-changes", ['expected_version' => 1, 'reason' => 'Please clarify the report.'])
        ->assertOk()->assertJsonPath('data.state', 'changes_requested');
    $this->postJson("$draft/approve", ['expected_version' => 1])->assertConflict();
    Sanctum::actingAs($member);
    $this->patchJson("/promise-contributions/$uuid", ['expected_version' => 1, 'original_title' => 'An updated fictional title'])->assertOk();
    $this->postJson("/promise-contributions/$uuid/submit", ['expected_version' => 2])->assertOk();

    Sanctum::actingAs($admin);
    $this->postJson("$draft/reject", [
        'expected_version' => 2, 'reason' => 'The evidence was insufficient.', 'directory_resolutions' => [],
    ])->assertUnprocessable();
    $this->postJson("$draft/reject", ['expected_version' => 2, 'reason' => 'The evidence was insufficient.'])
        ->assertOk()->assertJsonPath('data.state', 'rejected');
    expect(editorialContribution($uuid)->revisions()->orderBy('version')->get()
        ->map(fn ($revision) => $revision->decision?->getAttribute('outcome')->value)->all())->toBe(['request_changes', 'reject']);
    foreach (['promises', 'promise_officials', 'promise_institutions', 'promise_summary_refresh_requests'] as $table) {
        $this->assertDatabaseCount($table, 0);
    }

    $admin->update(['deletion_requested_at' => now(), 'deletion_scheduled_for' => now()->addDays(15)]);
    $this->postJson("$draft/approve", ['expected_version' => 2])->assertForbidden();
});

it('resolves an approved standalone entry and a bundled proposal to existing directory records without renaming them', function (): void {
    $member = editorialMember();
    $admin = editorialAdmin();
    Sanctum::actingAs($member);
    $entry = $this->postJson('/promise-directory-submissions', [
        'type' => 'institution', 'name' => 'Canonical fictional office', 'language' => 'en',
        'name_translations' => ['ar' => 'المكتب الخيالي', 'ku' => 'Ofîsa xeyalî'],
    ])->assertCreated()->json('data.id');
    $this->postJson("/promise-contributions/$entry/submit", ['expected_version' => 1])->assertOk();
    Sanctum::actingAs($admin);
    $this->postJson("/editorial/promise-contributions/$entry/approve", ['expected_version' => 1])
        ->assertOk()->assertJsonPath('data.state', 'approved')
        ->assertJsonPath('data.resolved_directory.entry', fn ($value): bool => is_string($value));
    $institution = PromiseInstitution::query()->sole();
    $map = editorialContribution($entry)->latestRevision->decision->directoryMap;
    expect($map->getAttribute('resolved_uuids')['entry'])->toBe($institution->uuid);
    $this->assertDatabaseCount('promise_summary_refresh_requests', 0);

    Sanctum::actingAs($member);
    $duplicate = $this->postJson('/promise-directory-submissions', [
        'type' => 'institution', 'name' => 'A translated label for the canonical office', 'language' => 'en',
    ])->assertCreated()->json('data.id');
    $this->postJson("/promise-contributions/$duplicate/submit", ['expected_version' => 1])->assertOk();
    $uuid = $this->postJson('/promise-submissions', editorialBundle())->assertCreated()->json('data.id');
    $this->postJson("/promise-contributions/$uuid/submit", ['expected_version' => 1])->assertOk();
    Sanctum::actingAs($admin);
    $this->postJson("/editorial/promise-contributions/$duplicate/approve", [
        'expected_version' => 1, 'directory_resolutions' => ['entry' => $institution->uuid],
    ])->assertOk();
    $path = "/editorial/promise-contributions/$uuid/approve";
    $this->postJson($path, ['expected_version' => 1, 'directory_resolutions' => ['unknown-ref' => null]])->assertUnprocessable();
    $this->postJson($path, ['expected_version' => 1, 'directory_resolutions' => ['person' => $institution->uuid]])->assertUnprocessable();
    $this->assertDatabaseCount('promises', 0);
    $this->postJson($path, ['expected_version' => 1, 'directory_resolutions' => ['office' => $institution->uuid]])->assertOk();
    $this->assertDatabaseCount('promise_institutions', 1);
    $this->assertDatabaseHas('promise_office_terms', ['institution_id' => $institution->id]);
    expect($institution->fresh()->getAttribute('name'))->toBe('Canonical fictional office');
});

it('keeps the previous public promise until replacement approval and reuses unchanged directory resolutions', function (): void {
    $member = editorialMember();
    $admin = editorialAdmin();
    Sanctum::actingAs($member);
    $uuid = $this->postJson('/promise-submissions', editorialBundle())->assertCreated()->json('data.id');
    $this->postJson("/promise-contributions/$uuid/submit", ['expected_version' => 1])->assertOk();

    Sanctum::actingAs($admin);
    $path = "/editorial/promise-contributions/$uuid/approve";
    $publicUuid = $this->postJson($path, ['expected_version' => 1])->assertOk()->json('data.promise_id');
    $promise = Promise::query()->where('uuid', $publicUuid)->firstOrFail();
    $first = $promise->latestPublicVersion()->firstOrFail();

    Sanctum::actingAs($member);
    $this->patchJson("/promise-contributions/$uuid", ['expected_version' => 1, 'original_title' => 'Replacement fictional title'])
        ->assertOk()->assertJsonPath('data.state', 'pending_review');
    expect($promise->latestPublicVersion()->firstOrFail()->id)->toBe($first->id);

    $update = $this->postJson("/promises/$publicUuid/updates", [
        'body' => 'A fictional member report between promise revisions.', 'original_language' => 'en',
    ])->assertCreated()->json('data.id');
    Sanctum::actingAs($admin);
    $this->postJson("/editorial/promise-contributions/$update/approve", ['expected_version' => 1])->assertOk();
    $this->postJson($path, ['expected_version' => 2])->assertOk()->assertJsonPath('data.promise_id', $publicUuid);
    $this->assertDatabaseCount('promises', 1);
    $this->assertDatabaseCount('promise_officials', 1);
    $this->assertDatabaseCount('promise_institutions', 1);
    $this->assertDatabaseCount('promise_office_terms', 1);
    $head = $promise->latestPublicVersion()->firstOrFail();
    expect($head->getAttribute('version'))->toBe(3)
        ->and($head->timeline()->count())->toBe(1)
        ->and($head->revision->getAttribute('original_title'))->toBe('Replacement fictional title')
        ->and($first->revision->getAttribute('original_title'))->toBe(editorialBundle()['original_title']);
    $this->assertDatabaseCount('promise_summary_refresh_requests', 3);

    Sanctum::actingAs($member);
    $proposals = editorialBundle()['directory_proposals'];
    $proposals[0]['role'] = 'Another director position';
    $this->patchJson("/promise-contributions/$uuid", ['expected_version' => 2, 'directory_proposals' => $proposals])->assertOk();
    Sanctum::actingAs($admin);
    $this->postJson($path, ['expected_version' => 3])->assertUnprocessable()
        ->assertJsonValidationErrors('directory_resolutions.term', 'messages');
    $this->postJson($path, ['expected_version' => 3, 'directory_resolutions' => ['term' => null]])->assertOk();
    $this->assertDatabaseCount('promise_office_terms', 2);
    expect($first->revision->responsibilities()->firstOrFail()->getAttribute('attribution_snapshot')['role'])->toBe('Director');
});

it('publishes timeline text and optional sources, and closes only the previous version when a replacement is approved', function (): void {
    $author = editorialMember();
    $admin = editorialAdmin();
    $initial = PromiseFoundationFixture::published($author, $admin);
    $promise = $initial->promise;
    Sanctum::actingAs($author);

    $source = editorialBundle()['sources'][0];
    $text = 'A member reports that preparations have started.';
    $uuid = $this->postJson("/promises/$promise->uuid/updates", [
        'body' => $text, 'original_language' => 'en', 'source' => $source,
    ])->assertCreated()->json('data.id');
    $this->assertDatabaseCount('promise_update_revisions', 0);
    Sanctum::actingAs($admin);
    $path = "/editorial/promise-contributions/$uuid/approve";
    $updateUuid = $this->postJson($path, ['expected_version' => 1])->assertOk()
        ->assertJsonPath('data.state', 'approved')->assertJsonPath('data.published_at', fn ($value): bool => is_string($value))
        ->json('data.update_id');
    $firstUpdateVersion = $promise->latestPublicVersion()->firstOrFail();
    $update = PromiseUpdate::query()->where('uuid', $updateUuid)->firstOrFail();
    expect($initial->timeline()->count())->toBe(0)
        ->and($firstUpdateVersion->timeline()->firstOrFail()->getAttribute('source')['url'])->toBe($source['url']);

    Sanctum::actingAs($author);
    $this->patchJson("/promise-contributions/$uuid", [
        'expected_version' => 1, 'body' => 'A revised fictional member report.', 'source' => null,
    ])->assertOk()->assertJsonPath('data.published_at', null);
    expect($promise->latestPublicVersion()->firstOrFail()->timeline()->firstOrFail()->getAttribute('body'))->toBe($text);
    Sanctum::actingAs($admin);
    $this->postJson($path, ['expected_version' => 2])->assertOk()->assertJsonPath('data.update_id', $updateUuid);
    $head = $promise->latestPublicVersion()->firstOrFail();
    expect($firstUpdateVersion->timeline()->firstOrFail()->getAttribute('body'))->toBe($text)
        ->and($head->timeline()->sole()->getAttribute('body'))->toBe('A revised fictional member report.')
        ->and($head->timeline()->sole()->getAttribute('source'))->toBeNull()
        ->and($head->getAttribute('promise_revision_id'))->toBe($initial->getAttribute('promise_revision_id'))
        ->and($update->revisions()->where('version', 1)->firstOrFail()->getAttribute('visible_until_version'))->toBe(3);
    $this->assertDatabaseCount('promise_updates', 1);
    $this->assertDatabaseCount('promise_summary_refresh_requests', 2);
});

it('does not publish a pending update after the target stops being public', function (): void {
    $author = editorialMember();
    $admin = editorialAdmin();
    $initial = PromiseFoundationFixture::published($author, $admin);
    $promise = $initial->promise;
    Sanctum::actingAs($author);
    $uuid = $this->postJson("/promises/$promise->uuid/updates", [
        'body' => 'A fictional report from a member.', 'original_language' => 'en',
    ])->assertCreated()->json('data.id');
    $promise->update(['publication_status' => PublicationStatus::Unpublished]);

    Sanctum::actingAs($admin);
    $this->postJson("/editorial/promise-contributions/$uuid/approve", ['expected_version' => 1])
        ->assertConflict()->assertJsonPath('data.code', 'promise_publication_conflict');
    $this->assertDatabaseCount('promise_review_decisions', 1); // Only the fixture's original promise approval.
    $this->assertDatabaseCount('promise_update_revisions', 0);
    $this->assertDatabaseCount('promise_summary_refresh_requests', 0);
    $this->postJson("/editorial/promise-contributions/$uuid/reject", ['expected_version' => 1, 'reason' => 'Parent was taken down.'])
        ->assertOk();
});

it('rolls back the decision, directory, and publication if durable refresh storage fails', function (): void {
    Sanctum::actingAs(editorialMember());
    $uuid = $this->postJson('/promise-submissions', editorialBundle())->assertCreated()->json('data.id');
    $this->postJson("/promise-contributions/$uuid/submit", ['expected_version' => 1])->assertOk();

    Sanctum::actingAs(editorialAdmin());
    PromiseSummaryRefreshRequest::creating(fn () => throw new RuntimeException('Fictional outbox storage failure.'));
    $this->postJson("/editorial/promise-contributions/$uuid/approve", ['expected_version' => 1])->assertServerError();
    $this->getJson("/editorial/promise-contributions/$uuid")->assertOk()->assertJsonPath('data.state', 'pending_review')
        ->assertJsonPath('data.review', null);
    foreach ([
        'promise_review_decisions', 'promise_review_directory_maps', 'promises', 'promise_revisions', 'promise_public_versions',
        'promise_officials', 'promise_institutions', 'promise_office_terms', 'promise_sources', 'promise_responsibilities',
        'promise_summary_refresh_requests',
    ] as $table) {
        $this->assertDatabaseCount($table, 0);
    }
});
