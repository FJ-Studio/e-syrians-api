<?php

declare(strict_types=1);

use Tests\TestCase;
use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use App\Models\Promises\Promise;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use App\Enums\Promises\PublicationEvent;
use Tests\Support\PromiseFoundationFixture;
use App\Models\Promises\PromiseClassification;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Queue::fake();
    config(['app.fallback_locale' => 'ar']);
});

function publicReadSource(): array
{
    return ['url' => 'https://example.org/demo-citation', 'publisher' => 'Fictional archive', 'source_language' => 'en'];
}

function publicReadApprove(TestCase $test, User $reviewer, string $input, int $version = 1): array
{
    Sanctum::actingAs($reviewer);

    return $test->postJson("/editorial/promise-contributions/$input/approve", [
        'expected_version' => $version,
        'reason' => 'Private approval reason for the review queue.',
    ])->assertOk()->json('data');
}

function publicReadPublish(TestCase $test, User $author, User $reviewer, array $extras = []): Promise
{
    Sanctum::actingAs($author);
    $uuid = $test->postJson('/promise-submissions', [
        'original_title' => 'Fictional water network — 100% capacity',
        'original_text' => 'The fictional office promises to expand the demonstration water network.',
        'original_language' => 'en',
        'statement_on' => '2026-12-01',
        'deadline' => ['type' => 'month', 'value' => '2027-06'],
        'directory_proposals' => [
            ['ref' => 'director', 'type' => 'official', 'name' => 'Fictional director', 'language' => 'en',
                'name_translations' => ['ar' => 'المدير الخيالي', 'ku' => 'Birêveberê xeyalî']],
            ['ref' => 'office', 'type' => 'institution', 'name' => 'Fictional water office', 'language' => 'en',
                'name_translations' => ['ar' => 'مكتب المياه الخيالي', 'ku' => 'Ofîsa avê ya xeyalî']],
            ['ref' => 'term', 'type' => 'office_term', 'role' => 'Director', 'language' => 'en',
                'official_proposal_ref' => 'director', 'institution_proposal_ref' => 'office', 'starts_on' => '2026-01-01'],
        ],
        'responsibles' => [['office_term_proposal_ref' => 'term']],
        'sources' => [publicReadSource()],
        ...$extras,
    ])->assertCreated()->json('data.id');
    $test->postJson("/promise-contributions/$uuid/submit", ['expected_version' => 1])->assertOk();
    $published = publicReadApprove($test, $reviewer, $uuid);

    return Promise::query()->where('uuid', $published['promise_id'])->firstOrFail();
}

it('lets guests browse only approved published promises, and separates responsibility from public attribution', function (): void {
    $author = User::factory()->create(['verified_at' => now(), 'name' => 'hidden-name@example.test']);
    $reviewer = User::factory()->create()->assignRole('admin');
    $promise = publicReadPublish($this, $author, $reviewer);
    $draft = Promise::factory()->for($author, 'submitter')->create();
    Sanctum::actingAs($author);
    $pending = $this->postJson('/promises/'.$promise->uuid.'/updates', [
        'body' => 'Unreviewed private update content.',
        'original_language' => 'en',
    ])->assertCreated()->json('data.id');
    auth()->forgetGuards();

    $this->getJson('/promises')->assertOk()->assertJsonPath('data.total', 1)
        ->assertJsonPath('data.promises.0.id', $promise->uuid)
        ->assertJsonPath('data.promises.0.update_count', 0)
        ->assertJsonPath('data.promises.0.assessment_status', 'not_assessed');
    $this->getJson('/promises/'.$draft->uuid)->assertNotFound();
    $this->getJson("/promise-contributions/$pending")->assertUnauthorized();
    $path = '/promises/'.$promise->uuid;
    $detail = $this->getJson($path, ['Accept-Language' => ''])->assertOk()
        ->assertHeader('Content-Language', 'ar')->assertHeader('Vary', 'Accept-Language')
        ->assertJsonPath('data.original.language', 'en')
        ->assertJsonPath('data.original.title', 'Fictional water network — 100% capacity')
        ->assertJsonPath('data.original.text', 'The fictional office promises to expand the demonstration water network.')
        ->assertJsonPath('data.deadlines.current.type', 'month')
        ->assertJsonPath('data.deadlines.original.value', '2027-06')
        ->assertJsonPath('data.sources.0.url', publicReadSource()['url'])
        ->assertJsonPath('data.responsibilities.0.official_name', 'المدير الخيالي')
        ->assertJsonPath('data.responsibilities.0.official_language', 'ar')
        ->assertJsonPath('data.attribution.contributor.id', (string) $author->uuid)
        ->assertJsonPath('data.attribution.approver.id', (string) $reviewer->uuid)
        ->assertJsonPath('data.attribution.editor', null)
        ->assertJsonPath('data.current_summary.fallback', 'original')
        ->assertJsonPath('data.current_summary.text', null)
        ->assertJsonMissingPath('data.attribution.contributor.email')
        ->assertJsonMissingPath('data.approved_review_id')
        ->assertDontSee('Private approval reason')
        ->assertDontSee('hidden-name@example.test')
        ->assertDontSee($reviewer->email);
    expect($detail->headers->get('Cache-Control'))->toContain('no-store');
    $author->delete();
    $this->getJson($path, ['Accept-Language' => 'ar'])->assertOk()
        ->assertJsonPath('data.attribution.contributor.name', 'مستخدم محذوف')
        ->assertJsonPath('data.attribution.contributor.id', null)
        ->assertJsonPath('data.attribution.contributor.is_deleted', true)
        ->assertJsonPath('data.attribution.editor', null);
});

it('combines bounded search and filters with a deterministic publication-order tie breaker', function (): void {
    $this->freezeTime();
    $author = User::factory()->create(['verified_at' => now()]);
    $reviewer = User::factory()->create()->assignRole('admin');
    $subject = PromiseClassification::query()->create(['kind' => 'subject', 'code' => 'water', 'labels' => ['en' => 'Water']]);
    $area = PromiseClassification::query()->create(['kind' => 'area', 'code' => 'somewhere', 'labels' => ['en' => 'Somewhere']]);
    $promise = publicReadPublish($this, $author, $reviewer, ['subject_ids' => [$subject->uuid], 'area_ids' => [$area->uuid]]);
    $other = PromiseFoundationFixture::published($author, $reviewer)->promise;
    $this->travel(1)->day();
    $newest = PromiseFoundationFixture::published($author, $reviewer)->promise;
    $this->travelBack();
    $parties = $promise->revisions()->sole()->responsibilities()->sole();
    $sorted = [$promise->uuid, $other->uuid];
    sort($sorted);
    auth()->forgetGuards();

    $this->getJson('/promises?per_page=1')->assertOk()->assertJsonPath('data.total', 3)
        ->assertJsonPath('data.promises.0.id', $newest->uuid);
    $this->getJson('/promises?sort=oldest&per_page=1&page=2')->assertOk()
        ->assertJsonPath('data.promises.0.id', $sorted[1])->assertJsonPath('data.current_page', 2);
    $filters = [
        'q' => 'WATER NETWORK',
        'official_id' => strtoupper($parties->official->uuid),
        'institution_id' => $parties->institution->uuid,
        'subject_id' => $subject->uuid,
        'area_id' => $area->uuid,
        'assessment' => 'not_assessed',
        'deadline_state' => 'dated',
    ];
    $this->getJson('/promises?'.http_build_query($filters))->assertOk()->assertJsonPath('data.total', 1)
        ->assertJsonPath('data.promises.0.id', $promise->uuid);
    $this->getJson('/promises?'.http_build_query([...$filters, 'subject_id' => $area->uuid]))
        ->assertOk()->assertJsonPath('data.total', 0);
    $this->getJson('/promises?'.http_build_query([...$filters, 'deadline_state' => 'undated']))
        ->assertOk()->assertJsonPath('data.total', 0);
    $this->getJson('/promises?q=%25')->assertOk()->assertJsonPath('data.total', 1);
    $this->getJson('/promises?q=_')->assertOk()->assertJsonPath('data.total', 0);
    $this->getJson('/promises?q='.str_repeat('a', 121))->assertUnprocessable();
    $this->getJson('/promises?official_id=1&per_page=101&sort=random')->assertUnprocessable()
        ->assertJsonValidationErrors(['official_id', 'per_page', 'sort'], 'messages');
    $this->call('GET', '/promises?per_page=1&page=1', server: [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
    ], content: json_encode(['per_page' => 101, 'page' => 10001], JSON_THROW_ON_ERROR))->assertOk()
        ->assertJsonPath('data.per_page', 1)->assertJsonPath('data.current_page', 1);
    $this->getJson('/promises?from=2027-01-01')->assertUnprocessable();
    $this->getJson('/promises/calendar')->assertUnprocessable();
});

it('lists only approved directory records and their office terms, and localizes bounded options', function (): void {
    $author = User::factory()->create(['verified_at' => now()]);
    $reviewer = User::factory()->create()->assignRole('admin');
    $promise = publicReadPublish($this, $author, $reviewer);
    $parties = $promise->revisions()->sole()->responsibilities()->sole();
    Sanctum::actingAs($author);
    $proposal = $this->postJson('/promise-directory-submissions', [
        'type' => 'official', 'name' => 'Private proposed official', 'language' => 'en',
    ])->assertCreated()->json('data.id');
    $this->postJson("/promise-contributions/$proposal/submit", ['expected_version' => 1])->assertOk();
    PromiseClassification::query()->create(['kind' => 'subject', 'code' => 'one', 'labels' => ['ar' => 'المياه', 'en' => 'Water']]);
    PromiseClassification::query()->create(['kind' => 'subject', 'code' => 'two', 'labels' => ['en' => 'Health']]);
    PromiseClassification::query()->create(['kind' => 'area', 'code' => 'test', 'labels' => ['ku' => 'Herêm']]);
    auth()->forgetGuards();

    $this->getJson('/promises/officials?q=director')->assertOk()->assertJsonPath('data.total', 1)
        ->assertJsonPath('data.officials.0.id', $parties->official->uuid)->assertDontSee('Private proposed official');
    $this->getJson('/promises/institutions')->assertOk()->assertJsonPath('data.total', 1)
        ->assertJsonPath('data.institutions.0.id', $parties->institution->uuid);
    $this->getJson('/promises/officials/'.$parties->official->uuid, ['Accept-Language' => 'ku'])->assertOk()
        ->assertJsonPath('data.office_terms.0.role', 'Director')
        ->assertJsonPath('data.office_terms.0.official.name', 'Birêveberê xeyalî')
        ->assertJsonPath('data.office_terms.0.institution.id', $parties->institution->uuid)
        ->assertJsonPath('data.office_terms.0.institution.name', 'Ofîsa avê ya xeyalî')
        ->assertJsonPath('data.attribution.approver.id', (string) $reviewer->uuid);
    $this->getJson('/promises/institutions/'.$parties->institution->uuid.'?per_page=1&page=2')
        ->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.office_terms', []);
    $this->getJson('/promises/officials/'.Str::uuid())->assertNotFound();
    $this->getJson('/promises/options?per_page=1', ['Accept-Language' => 'fr, ku-TR;q=0.9'])
        ->assertOk()->assertHeader('Content-Language', 'ku')->assertJsonPath('data.subjects.total', 2)
        ->assertJsonPath('data.subjects.items.0.label', 'المياه')->assertJsonPath('data.subjects.items.0.label_language', 'ar')
        ->assertJsonPath('data.areas.items.0.label', 'Herêm')->assertJsonPath('data.areas.items.0.label_language', 'ku')
        ->assertJsonMissingPath('data.contribution_states');
    $this->getJson('/promises/options?subject_page=2&per_page=1', ['Accept-Language' => 'en-US'])
        ->assertOk()->assertJsonPath('data.subjects.items.0.label', 'Health')->assertJsonPath('data.areas.current_page', 1);
});

it('paginates currently approved timeline items and removes taken-down content from every public read', function (): void {
    $this->freezeTime();
    $author = User::factory()->create(['verified_at' => now()]);
    $reviewer = User::factory()->create()->assignRole('admin');
    $base = PromiseFoundationFixture::published($author, $reviewer);
    $promise = $base->promise;
    $path = '/promises/'.$promise->uuid;
    $updates = [];
    foreach (['First fictional timeline update.', 'Second fictional timeline update.', 'Rejected fictional timeline update.'] as $body) {
        Sanctum::actingAs($author);
        $updates[] = $this->postJson($path.'/updates', [
            'body' => $body, 'original_language' => 'en', 'source' => publicReadSource(),
        ])->assertCreated()->json('data.id');
    }
    $first = publicReadApprove($this, $reviewer, $updates[0])['update_id'];
    $second = publicReadApprove($this, $reviewer, $updates[1])['update_id'];
    $this->postJson('/editorial/promise-contributions/'.$updates[2].'/reject', [
        'expected_version' => 1, 'reason' => 'Private rejection note.',
    ])->assertOk();
    Sanctum::actingAs($author);
    $this->patchJson('/promise-contributions/'.$updates[0], [
        'expected_version' => 1, 'body' => 'Pending replacement wording.',
    ])->assertOk();

    auth()->forgetGuards();
    $this->getJson($path.'/updates?per_page=1')->assertOk()
        ->assertJsonPath('data.total', 2)->assertJsonPath('data.updates.0.id', $first)
        ->assertJsonPath('data.updates.0.source.url', publicReadSource()['url'])
        ->assertJsonPath('data.updates.0.attribution.contributor.id', (string) $author->uuid)
        ->assertJsonPath('data.updates.0.attribution.approver.id', (string) $reviewer->uuid)
        ->assertDontSee('Pending replacement wording')->assertDontSee('Private rejection note');
    $this->getJson($path.'/updates?per_page=1&page=2')->assertOk()->assertJsonPath('data.updates.0.id', $second);
    publicReadApprove($this, $reviewer, $updates[0], 2);
    auth()->forgetGuards();
    $this->getJson($path.'/updates')->assertOk()->assertJsonPath('data.total', 2)
        ->assertJsonPath('data.updates.1.version', 2)->assertJsonPath('data.updates.1.body', 'Pending replacement wording.')
        ->assertJsonPath('data.updates.1.attribution.editor.id', (string) $author->uuid)->assertDontSee('First fictional timeline update.');
    Sanctum::actingAs($reviewer);
    $this->postJson('/editorial/promise-updates/'.$second.'/unpublish', [
        'expected_public_version' => 4, 'reason' => 'Private timeline takedown note.',
    ])->assertOk();
    auth()->forgetGuards();
    $this->getJson($path.'/updates')->assertOk()->assertJsonPath('data.total', 1)->assertDontSee('Second fictional timeline update.');
    $this->getJson($path)->assertOk()->assertJsonPath('data.update_count', 1);
    $this->getJson('/promises')->assertOk()->assertJsonPath('data.promises.0.update_count', 1);
    $this->getJson($path.'/history')->assertOk()->assertJsonPath('data.total', 1)->assertDontSee('Private timeline takedown note.');
    Sanctum::actingAs($reviewer);
    $this->postJson('/editorial'.$path.'/unpublish', ['expected_public_version' => 5, 'reason' => 'Private promise takedown note.'])->assertOk();
    auth()->forgetGuards();
    $this->getJson($path)->assertNotFound();
    $this->getJson($path.'/updates')->assertNotFound();
    $this->getJson($path.'/history')->assertNotFound();
    $this->getJson('/promises')->assertOk()->assertJsonPath('data.total', 0);
});

it('reads approved deadline corrections and formal assessments as separate evidence-backed history events', function (): void {
    $author = User::factory()->create(['verified_at' => now()]);
    $editor = User::factory()->create()->assignRole('admin');
    $reviewer = User::factory()->create()->assignRole('admin');
    $promise = publicReadPublish($this, $author, $reviewer);
    $path = '/promises/'.$promise->uuid;
    Sanctum::actingAs($editor);
    $correction = $this->postJson('/editorial'.$path.'/deadline-revisions', [
        'expected_public_version' => 1, 'kind' => 'correction', 'reason' => 'Private deadline correction note.',
        'deadline' => ['type' => 'exact', 'value' => '2027-06-21', 'source_text' => 'by 21 June', 'source_language' => 'en'],
        'source' => publicReadSource(),
    ])->assertCreated()->json('data.id');
    publicReadApprove($this, $reviewer, $correction);
    Sanctum::actingAs($editor);
    $assessment = $this->postJson('/editorial'.$path.'/assessments', [
        'expected_public_version' => 2, 'status' => 'in_progress', 'rationale' => 'The fictional work has started.',
        'new_sources' => [[...publicReadSource(), 'url' => 'https://example.org/progress']],
    ])->assertCreated()->json('data.id');
    auth()->forgetGuards();
    $this->getJson($path)->assertOk()->assertJsonPath('data.assessment.status', 'not_assessed')->assertDontSee('The fictional work has started.');
    publicReadApprove($this, $reviewer, $assessment);
    auth()->forgetGuards();
    $this->getJson($path)->assertOk()->assertJsonPath('data.version', 3)
        ->assertJsonPath('data.deadlines.original.value', '2027-06')->assertJsonPath('data.deadlines.current.value', '2027-06-21')
        ->assertJsonPath('data.assessment.status', 'in_progress')
        ->assertJsonPath('data.assessment.assessor.id', (string) $reviewer->uuid)
        ->assertJsonPath('data.assessment.evidence.0.url', 'https://example.org/progress')
        ->assertJsonPath('data.attribution.contributor.id', (string) $author->uuid)
        ->assertJsonPath('data.attribution.editor.id', (string) $editor->uuid)
        ->assertDontSee('Private deadline correction note.');
    $this->getJson('/promises?assessment=in_progress')->assertOk()->assertJsonPath('data.total', 1)
        ->assertJsonPath('data.promises.0.assessment_status', 'in_progress');
    $this->getJson($path.'/history?per_page=1')->assertOk()
        ->assertJsonPath('data.total', 3)
        ->assertJsonPath('data.history.0.event', 'assessment_published')
        ->assertJsonPath('data.history.0.assessment.rationale', 'The fictional work has started.')
        ->assertJsonPath('data.history.0.attribution.contributor.id', (string) $editor->uuid);
    $this->getJson($path.'/history?per_page=1&page=2')->assertOk()
        ->assertJsonPath('data.history.0.event', 'deadline_corrected')
        ->assertJsonPath('data.history.0.deadline_change.based_on_version', 1)
        ->assertJsonPath('data.history.0.deadline_change.evidence.url', publicReadSource()['url'])
        ->assertDontSee('Private deadline correction note.')->assertDontSee('Private approval reason');
});

it('reads localized saved summaries without queuing work and hides coverage based on replaced or removed content', function (): void {
    $author = User::factory()->create();
    $reviewer = User::factory()->create()->assignRole('admin');
    $base = PromiseFoundationFixture::published($author, $reviewer);
    $promise = $base->promise;
    $path = '/promises/'.$promise->uuid;
    $saved = ['language' => 'en', 'status' => 'current', 'text' => 'Saved first summary.',
        'input_fingerprint' => str_repeat('f', 64), 'policy_version' => 'private-policy', 'generated_at' => now()];
    $base->summaries()->create($saved);
    $this->getJson($path, ['Accept-Language' => 'en-GB'])->assertOk()
        ->assertJsonPath('data.current_summary.text', 'Saved first summary.')
        ->assertJsonPath('data.current_summary.state', 'current')
        ->assertJsonPath('data.current_summary.based_on_version', 1)
        ->assertJsonPath('data.current_summary.is_ai_generated', true)
        ->assertJsonMissingPath('data.current_summary.input_fingerprint')->assertDontSee('private-policy');
    $this->getJson($path, ['Accept-Language' => 'ku'])->assertOk()->assertJsonPath('data.current_summary.state', 'unavailable')
        ->assertJsonPath('data.current_summary.fallback', 'original')->assertDontSee('Saved first summary.');

    $add = PromiseFoundationFixture::advance($base->revision, 2, PublicationEvent::UpdatePublished, $reviewer);
    $update = $promise->updates()->create(['submitted_by' => $author->id]);
    $old = PromiseFoundationFixture::timelineUpdate($update, $add, $author, $reviewer, 1, 'Original timeline wording.');
    $this->getJson($path, ['Accept-Language' => 'en'])->assertOk()
        ->assertJsonPath('data.current_summary.state', 'stale')->assertJsonPath('data.current_summary.based_on_version', 1);
    $add->summaries()->create([...$saved, 'text' => 'Summary of the original timeline wording.']);
    $replacement = PromiseFoundationFixture::advance($base->revision, 3, PublicationEvent::UpdatePublished, $reviewer);
    $old->update(['visible_until_version' => 3]);
    PromiseFoundationFixture::timelineUpdate($update, $replacement, $author, $reviewer, 2, 'Revised timeline wording.');
    $replacement->summaries()->create([...$saved, 'status' => 'failed', 'text' => null]);
    $this->getJson($path, ['Accept-Language' => 'en'])->assertOk()
        ->assertJsonPath('data.current_summary.state', 'stale')->assertJsonPath('data.current_summary.based_on_version', 1)
        ->assertDontSee('Summary of the original timeline wording.');
    $replacement->summaries()->create([...$saved, 'language' => 'ar', 'status' => 'failed', 'text' => null]);
    $this->getJson($path, ['Accept-Language' => 'ar'])->assertOk()->assertJsonPath('data.current_summary.state', 'failed')
        ->assertJsonPath('data.current_summary.text', null);
    $this->assertDatabaseCount('promise_summaries', 4);
    $this->assertDatabaseCount('promise_summary_refresh_requests', 0);

    Sanctum::actingAs($reviewer);
    $this->postJson('/editorial/promise-updates/'.$update->uuid.'/unpublish', [
        'expected_public_version' => 3, 'reason' => 'Take down fictional update.',
    ])->assertOk();
    auth()->forgetGuards();
    $this->getJson($path, ['Accept-Language' => 'en'])->assertOk()
        ->assertJsonPath('data.current_summary.state', 'unavailable')
        ->assertJsonPath('data.current_summary.text', null)->assertDontSee('Saved first summary.');
    $this->assertDatabaseCount('promise_summary_refresh_requests', 1);
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});
