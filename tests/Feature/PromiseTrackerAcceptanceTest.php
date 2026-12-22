<?php

declare(strict_types=1);

use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;

it('takes a fictional promise from private submission through public tracking, summary refresh, and takedown', function (): void {
    Http::preventStrayRequests()->fake([]);
    config(['queue.default' => 'sync', 'cache.default' => 'array']);
    $this->travelTo(Date::parse('2028-02-28T18:00:00Z'));

    $member = User::factory()->create(['name' => 'Fictional Contributor', 'email' => 'contributor@example.test', 'verified_at' => now()]);
    $reviewer = User::factory()->create(['name' => 'Fictional Reviewer', 'email' => 'reviewer@example.test'])->assignRole('admin');
    $other = User::factory()->create(['email' => 'other-member@example.test', 'verified_at' => null]);
    $source = [
        'url' => 'https://example.org/fictional-mobile-library',
        'publisher' => 'Fictional town archive',
        'source_language' => 'fr',
        'published_on' => '2028-01-10',
    ];
    $february = 'from=2028-02-29&to=2028-02-29';
    $march = 'from=2028-03-31&to=2028-03-31';
    $updateText = 'Le premier véhicule de la bibliothèque fictive est arrivé.';
    $checkPreview = function (string $path, int $version, int $updates): void {
        $this->artisan('promises:refresh-summaries', ['--mock' => true, '--limit' => 1])->assertSuccessful();
        foreach (['ar', 'en', 'ku'] as $locale) {
            $this->getJson($path, ['Accept-Language' => $locale])->assertOk()
                ->assertHeader('Content-Language', $locale)
                ->assertJsonPath('data.original.language', 'fr')
                ->assertJsonPath('data.current_summary.language', $locale)
                ->assertJsonPath('data.current_summary.state', 'current')
                ->assertJsonPath('data.current_summary.is_preview', true)
                ->assertJsonPath('data.current_summary.is_ai_generated', false)
                ->assertJsonPath('data.current_summary.based_on_version', $version)
                ->assertJsonPath('data.current_summary.coverage.updates_included', $updates)
                ->assertJsonPath('data.current_summary.coverage.updates_total', $updates)
                ->assertJsonMissingPath('data.current_summary.input_fingerprint');
        }
    };

    // A private, versioned submission cannot be seen or approved by another member.
    $this->postJson('/promise-submissions')->assertUnauthorized();
    Sanctum::actingAs($other);
    $this->postJson('/promise-submissions')->assertForbidden()
        ->assertJsonPath('messages.0', 'you_are_not_verified');
    Sanctum::actingAs($member);
    $draft = $this->postJson('/promise-submissions', [
        'original_language' => 'fr',
        'original_title' => 'Une bibliothèque fictive',
        'original_text' => 'La commune fictive promet de lancer une bibliothèque mobile avant la fin de février.',
        'statement_on' => '2028-01-10',
        'deadline' => ['type' => 'month', 'value' => '2028-02', 'source_text' => 'Avant la fin de février', 'source_language' => 'fr'],
        'sources' => [$source],
        'directory_proposals' => [
            ['ref' => 'director', 'type' => 'official', 'name' => 'Fictional Library Director', 'language' => 'en',
                'name_translations' => ['ar' => 'مدير المكتبة الخيالية', 'ku' => 'Birêveberê pirtûkxaneya xeyalî']],
            ['ref' => 'library', 'type' => 'institution', 'name' => 'Fictional Library Service', 'language' => 'en',
                'name_translations' => ['ar' => 'خدمة المكتبة الخيالية', 'ku' => 'Xizmeta pirtûkxaneya xeyalî']],
            ['ref' => 'term', 'type' => 'office_term', 'role' => 'Director', 'language' => 'en',
                'official_proposal_ref' => 'director', 'institution_proposal_ref' => 'library', 'starts_on' => '2028-01-01'],
        ],
        'responsibles' => [['office_term_proposal_ref' => 'term']],
    ])->assertCreated()->assertJsonPath('success', true)
        ->assertJsonPath('data.state', 'draft')->assertJsonPath('data.version', 1)->json('data.id');
    $title = 'Une bibliothèque mobile fictive';
    $this->patchJson("/promise-contributions/$draft", ['expected_version' => 1, 'original_title' => $title])
        ->assertOk()->assertJsonPath('data.version', 2);
    $this->postJson("/promise-contributions/$draft/submit", ['expected_version' => 2])
        ->assertOk()->assertJsonPath('data.state', 'pending_review');
    $approve = "/editorial/promise-contributions/$draft/approve";
    $this->postJson($approve, ['expected_version' => 2])->assertForbidden();
    Sanctum::actingAs($other);
    $this->getJson("/promise-contributions/$draft")->assertNotFound();
    auth()->forgetGuards();
    $this->getJson('/promises')->assertOk()->assertJsonPath('data.total', 0);
    $this->getJson('/promises/calendar?'.$february)->assertOk()->assertJsonPath('data.total', 0);

    // The first public version is created only by approving the exact submission.
    Sanctum::actingAs($reviewer);
    $this->getJson('/editorial/promise-contributions?kind=promise')->assertOk()
        ->assertJsonPath('data.contributions.0.id', $draft)->assertJsonPath('data.contributions.0.version', 2);
    $this->postJson($approve, ['expected_version' => 1])->assertConflict()
        ->assertJsonPath('data.code', 'promise_revision_conflict');
    $published = $this->postJson($approve, ['expected_version' => 2, 'reason' => 'Private approval note.'])
        ->assertOk()->assertJsonPath('data.state', 'approved')->json('data');
    $uuid = $published['promise_id'];
    $path = "/promises/$uuid";
    expect($uuid)->not->toBe($draft);
    $official = $published['resolved_directory']['director'];
    $institution = $published['resolved_directory']['library'];
    auth()->forgetGuards();
    $this->getJson($path)->assertOk()->assertJsonPath('data.version', 1)
        ->assertJsonPath('data.original.title', $title)
        ->assertJsonPath('data.statement_on', '2028-01-10')
        ->assertJsonPath('data.attribution.contributor.id', (string) $member->uuid)
        ->assertJsonPath('data.attribution.approver.id', (string) $reviewer->uuid)
        ->assertJsonPath('data.responsibilities.0.official_id', $official)
        ->assertJsonPath('data.current_summary.fallback', 'original')
        ->assertDontSee('Private approval note.')->assertDontSee($member->email)->assertDontSee($reviewer->email);
    $this->getJson('/promises/officials/'.$official)->assertOk()
        ->assertJsonPath('data.office_terms.0.institution.id', $institution);
    $this->getJson('/promises?'.$february.'&official_id='.$official)->assertOk()
        ->assertJsonPath('data.promises.0.id', $uuid)->assertJsonPath('data.total', 1);
    $this->getJson('/promises/calendar?'.$february.'&official_id='.$official)->assertOk()
        ->assertJsonPath('data.entries.0.id', $uuid)->assertJsonPath('data.total', 1)
        ->assertJsonPath('data.entries.0.deadline.type', 'month')
        ->assertJsonPath('data.entries.0.deadline.period.end_on', '2028-02-29');

    // Community updates remain private until approved. Mock summaries follow
    // the current public version through the real dispatcher and sync queue.
    Sanctum::actingAs($member);
    $update = $this->postJson($path.'/updates', ['body' => $updateText, 'original_language' => 'fr'])
        ->assertCreated()->assertJsonPath('data.state', 'pending_review')->assertJsonPath('data.update_id', null)->json('data.id');
    auth()->forgetGuards();
    $this->getJson($path.'/updates')->assertOk()->assertJsonPath('data.total', 0)->assertDontSee($updateText);
    Sanctum::actingAs($reviewer);
    $updateUuid = $this->postJson("/editorial/promise-contributions/$update/approve", ['expected_version' => 1])
        ->assertOk()->assertJsonPath('data.state', 'approved')->json('data.update_id');
    auth()->forgetGuards();
    $this->getJson($path.'/updates')->assertOk()
        ->assertJsonPath('data.total', 1)->assertJsonPath('data.updates.0.id', $updateUuid)
        ->assertJsonPath('data.updates.0.body', $updateText);
    $this->travel(119)->seconds();
    $this->artisan('promises:refresh-summaries', ['--mock' => true])->assertSuccessful();
    $this->assertDatabaseCount('promise_summaries', 0);
    $this->travel(1)->second();
    $checkPreview($path, 2, 1);
    $this->assertDatabaseCount('promise_summaries', 3);

    // An approved extension and assessment are independent events. The
    // original deadline remains in history while the current calendar moves.
    Sanctum::actingAs($reviewer);
    $extension = $this->postJson('/editorial'.$path.'/deadline-revisions', [
        'expected_public_version' => 2,
        'kind' => 'extension',
        'deadline' => ['type' => 'month', 'value' => '2028-03'],
        'source' => [...$source, 'url' => 'https://example.org/fictional-extension', 'published_on' => '2028-02-26'],
        'reason' => 'Private extension note.',
        'announced_on' => '2028-02-26',
    ])->assertCreated()->assertJsonPath('data.state', 'pending_review')->json('data.id');
    $this->getJson('/promises/calendar?'.$february)->assertOk()->assertJsonPath('data.total', 1);
    $this->postJson("/editorial/promise-contributions/$extension/approve", ['expected_version' => 1])->assertOk();
    $evidence = $this->getJson($path)->assertOk()
        ->assertJsonPath('data.version', 3)->assertJsonPath('data.current_summary.fallback', 'original')
        ->json('data.sources.0.id');
    $assessment = $this->postJson('/editorial'.$path.'/assessments', [
        'expected_public_version' => 3, 'status' => 'in_progress',
        'rationale' => 'The fictional library has begun preparation.',
        'evidence_source_ids' => [$evidence],
    ])->assertCreated()->assertJsonPath('data.state', 'pending_review')->json('data.id');
    $this->postJson("/editorial/promise-contributions/$assessment/approve", ['expected_version' => 1])->assertOk();
    auth()->forgetGuards();
    $this->getJson('/promises/calendar?'.$february)->assertOk()->assertJsonPath('data.total', 0);
    $this->getJson('/promises/calendar?'.$march.'&assessment=in_progress')->assertOk()
        ->assertJsonPath('data.total', 1)->assertJsonPath('data.entries.0.version', 4);
    $this->getJson($path)->assertOk()->assertJsonPath('data.assessment.status', 'in_progress')
        ->assertJsonPath('data.deadlines.original.value', '2028-02')->assertJsonPath('data.deadlines.current.value', '2028-03');
    $this->getJson($path.'/history')->assertOk()->assertJsonPath('data.total', 3)
        ->assertJsonPath('data.history.0.event', 'assessment_published')
        ->assertJsonPath('data.history.1.event', 'deadline_extended')
        ->assertJsonPath('data.history.1.deadline_change.evidence.url', 'https://example.org/fictional-extension')
        ->assertJsonPath('data.history.2.deadline.value', '2028-02')->assertDontSee('Private extension note.');
    $this->travel(2)->minutes();
    $checkPreview($path, 4, 1);

    // An update takedown invalidates the old coverage; refreshed summaries
    // reflect the remaining public content. A whole-promise takedown hides it.
    Sanctum::actingAs($reviewer);
    $this->postJson("/editorial/promise-updates/$updateUuid/unpublish", [
        'expected_public_version' => 4, 'reason' => 'Private update takedown note.',
    ])->assertOk()->assertJsonPath('data.public_version', 5)->assertJsonPath('data.event', 'update_unpublished');
    auth()->forgetGuards();
    $this->getJson($path.'/updates')->assertOk()->assertJsonPath('data.total', 0)->assertDontSee($updateText);
    $this->getJson($path)->assertOk()->assertJsonPath('data.update_count', 0)
        ->assertJsonPath('data.assessment.status', 'in_progress')
        ->assertJsonPath('data.current_summary.text', null)->assertDontSee('Private update takedown note.');
    $this->travel(2)->minutes();
    $checkPreview($path, 5, 0);

    Sanctum::actingAs($reviewer);
    $this->postJson('/editorial'.$path.'/unpublish', ['expected_public_version' => 5, 'reason' => 'Private promise takedown note.'])
        ->assertOk()->assertJsonPath('data.public_version', 6)->assertJsonPath('data.event', 'promise_unpublished');
    auth()->forgetGuards();
    foreach ([$path, $path.'/updates', $path.'/history'] as $removed) {
        $this->getJson($removed)->assertNotFound();
    }
    $this->getJson('/promises')->assertOk()->assertJsonPath('data.total', 0);
    $this->getJson('/promises/calendar?'.$march)->assertOk()->assertJsonPath('data.total', 0);
    $this->getJson('/promises/institutions/'.$institution)->assertOk();
    $this->assertDatabaseCount('promise_summaries', 9);
    $this->assertDatabaseMissing('promise_summaries', ['status' => 'current']);
    Http::assertNothingSent();
});
