<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use App\Enums\Promises\ContributionKind;
use App\Models\Promises\PromiseOfficial;
use App\Models\Promises\PromiseOfficeTerm;
use App\Models\Promises\PromiseInstitution;
use Tests\Support\PromiseFoundationFixture;
use App\Models\Promises\PromiseContribution;
use App\Models\Promises\PromiseReviewDecision;
use App\Models\Promises\PromiseContributionRevision;
use App\Services\Promises\PromiseResponsibilityLabels;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Queue::fake();
    config(['app.fallback_locale' => 'ar']);
    $this->member = User::factory()->create(['verified_at' => now()]);
    $this->editor = User::factory()->create()->assignRole('admin');
    $input = PromiseContributionRevision::factory()->submitted()->create([
        'contribution_id' => PromiseContribution::factory()->create([
            'kind' => ContributionKind::Promise, 'submitted_by' => $this->member->id,
        ])->id,
    ]);
    $this->review = PromiseFoundationFixture::approve($input, $this->editor);
    $this->official = PromiseOfficial::query()->create([
        'name' => 'Fictional Salma', 'language' => 'en',
        'approved_review_id' => $this->review->id, 'names_review_id' => $this->review->id,
        'name_translations' => ['ar' => 'سلمى الخيالية', 'ku' => 'Selma Xeyalî'],
    ]);
    $this->institution = PromiseInstitution::query()->create([
        'name' => 'Fictional Library', 'language' => 'en',
        'approved_review_id' => $this->review->id, 'names_review_id' => $this->review->id,
        'name_translations' => ['ar' => 'المكتبة الخيالية', 'ku' => 'Pirtûkxaneya Xeyalî'],
    ]);
    $this->term = PromiseOfficeTerm::query()->create([
        'official_id' => $this->official->id, 'institution_id' => $this->institution->id,
        'role' => 'Fictional director', 'language' => 'en', 'approved_review_id' => $this->review->id,
    ]);
    Sanctum::actingAs($this->member);
});

it('adds localized read-only labels to the exact saved references on private detail and write receipts', function (string $locale, string $official, string $institution, string $expectedLocale): void {
    $references = [
        ['office_term_id' => $this->term->uuid],
        ['official_id' => $this->official->uuid],
        ['institution_id' => $this->institution->uuid],
        ['official_id' => $this->official->uuid, 'institution_id' => $this->institution->uuid],
    ];
    $headers = ['Accept-Language' => $locale];
    $response = $this->postJson('/promise-submissions', ['responsibles' => $references], $headers)
        ->assertCreated()->assertHeader('Content-Language', $expectedLocale)->assertHeader('Vary', 'Accept-Language')
        ->assertJsonPath('data.responsibility_labels.0', ['reference' => $references[0], 'label' => "$official · Fictional director · $institution"])
        ->assertJsonPath('data.responsibility_labels.1.label', $official)
        ->assertJsonPath('data.responsibility_labels.2.label', $institution)
        ->assertJsonPath('data.responsibility_labels.3.label', "$official · $institution")
        ->assertJsonPath('data.payload.responsibles', $references)
        ->assertJsonMissingPath('data.payload.responsibility_labels');
    $id = $response->json('data.id');
    $saved = PromiseContribution::query()->where('uuid', $id)->firstOrFail()->latestRevision;
    $payload = $saved->payload;
    $this->getJson("/promise-contributions/$id", $headers)->assertOk()
        ->assertJsonPath('data.responsibility_labels', $response->json('data.responsibility_labels'))
        ->assertJsonPath('data.version', 1);
    expect($saved->fresh()->payload)->toBe($payload);

    Sanctum::actingAs($this->editor);
    $this->getJson("/editorial/promise-contributions/$id", $headers)->assertOk()
        ->assertJsonPath('data.responsibility_labels', $response->json('data.responsibility_labels'));
})->with([
    ['en', 'Fictional Salma', 'Fictional Library', 'en'],
    ['ar-EG', 'سلمى الخيالية', 'المكتبة الخيالية', 'ar'],
    ['ku-TR', 'Selma Xeyalî', 'Pirtûkxaneya Xeyalî', 'ku'],
    ['fr', 'سلمى الخيالية', 'المكتبة الخيالية', 'ar'],
]);

it('keeps labels private, out of list responses, and rejects client-authored label metadata', function (): void {
    $id = $this->postJson('/promise-submissions', ['responsibles' => [['office_term_id' => $this->term->uuid]]])
        ->assertCreated()->json('data.id');
    $this->getJson('/users/promise-contributions')->assertOk()->assertJsonMissingPath('data.contributions.0.responsibility_labels');
    $this->patchJson("/promise-contributions/$id", [
        'expected_version' => 1, 'responsibility_labels' => [['label' => 'Forged label']],
    ])->assertUnprocessable()->assertJsonValidationErrors('payload', 'messages');
    $this->getJson("/promise-contributions/$id")->assertOk()->assertJsonPath('data.version', 1);
    Sanctum::actingAs(User::factory()->create(['verified_at' => now()]));
    $this->getJson("/promise-contributions/$id")->assertNotFound();
    auth()->forgetGuards();
    $this->getJson("/promise-contributions/$id")->assertUnauthorized();
});

it('returns null for unresolved or unapproved references without disclosing pending names', function (): void {
    $references = [
        ['office_term_id' => (string) Str::uuid()],
        ['official_proposal_ref' => 'unpublished-person'],
        ['institution_id' => (string) Str::uuid()],
    ];
    // Simulate a previously saved reference whose related record is no longer approved.
    DB::table('promise_review_decisions')->where('id', $this->review->id)->update(['outcome' => 'request_changes']);
    $references[] = ['office_term_id' => $this->term->uuid];
    $references[] = ['official_id' => $this->official->uuid];
    $contribution = PromiseContribution::factory()->create(['submitted_by' => $this->member->id]);
    PromiseContributionRevision::factory()->create([
        'contribution_id' => $contribution->id, 'payload' => ['responsibles' => $references],
    ]);
    $response = $this->getJson("/promise-contributions/{$contribution->uuid}")->assertOk();
    foreach ($references as $index => $reference) {
        $response->assertJsonPath("data.responsibility_labels.$index", ['reference' => $reference, 'label' => null]);
    }
    expect($response->getContent())->not->toContain('Fictional Salma', 'Fictional Library', 'Fictional director');
});

it('does not expose an approved term whose person or institution is no longer approved', function (string $relation): void {
    $record = $this->term->$relation;
    $input = PromiseContributionRevision::factory()->submitted()->create();
    $unapproved = PromiseReviewDecision::factory()->for($input, 'revision')->for($this->editor, 'reviewer')->create([
        'outcome' => 'request_changes', 'private_reason' => 'Fictional unapproved replacement.',
    ]);
    DB::table($record->getTable())->where('id', $record->id)->update(['approved_review_id' => $unapproved->id]);
    expect(PromiseResponsibilityLabels::resolve([['office_term_id' => $this->term->uuid]], 'en')[0]['label'])->toBeNull();
})->with(['official', 'institution']);

it('batches label lookups and retains source names when a translation is missing', function (): void {
    DB::table('promise_officials')->where('id', $this->official->id)->update(['name_translations' => null]);
    DB::enableQueryLog();
    DB::flushQueryLog();
    $references = array_fill(0, 20, ['office_term_id' => $this->term->uuid]);
    $labels = PromiseResponsibilityLabels::resolve($references, 'ku');
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();
    expect($labels)->toHaveCount(20)
        ->and($labels[19]['label'])->toBe('Fictional Salma · Fictional director · Pirtûkxaneya Xeyalî')
        ->and($queries)->toBeLessThanOrEqual(5)
        ->and(PromiseResponsibilityLabels::resolve([], 'en'))->toBe([]);
});

it('does not label an inconsistent composite reference and resolves case-insensitive saved UUIDs', function (): void {
    $reference = ['office_term_id' => strtoupper($this->term->uuid), 'official_id' => $this->official->uuid];
    expect(PromiseResponsibilityLabels::resolve([$reference], 'en')[0]['label'])
        ->toBe('Fictional Salma · Fictional director · Fictional Library');
    $reference['institution_id'] = (string) Str::uuid();
    expect(PromiseResponsibilityLabels::resolve([$reference], 'en')[0]['label'])->toBeNull();
});

it('retains labels and exact references through changes-requested editing, resubmission and approval without storing display metadata', function (): void {
    $payload = [
        'original_title' => 'A fictional reading stop',
        'original_text' => 'The fictional library will add a weekly reading stop.',
        'original_language' => 'en', 'deadline' => ['type' => 'none'],
        'sources' => [['url' => 'https://example.org/fictional', 'publisher' => 'Fictional source', 'source_language' => 'en']],
        'responsibles' => [['office_term_id' => $this->term->uuid]],
    ];
    $headers = ['Accept-Language' => 'ar'];
    $id = $this->postJson('/promise-submissions', $payload, $headers)->assertCreated()->json('data.id');
    $this->postJson("/promise-contributions/$id/submit", ['expected_version' => 1], $headers)->assertOk();
    Sanctum::actingAs($this->editor);
    $this->postJson("/editorial/promise-contributions/$id/request-changes", [
        'expected_version' => 1, 'reason' => 'Clarify the fictional weekly day.',
    ], $headers)->assertOk();
    Sanctum::actingAs($this->member);
    $this->patchJson("/promise-contributions/$id", [
        'expected_version' => 1, 'original_text' => $payload['original_text'].' It runs on Tuesday.',
    ], $headers)->assertOk()->assertJsonPath('data.version', 2)
        ->assertJsonPath('data.responsibility_labels.0.label', 'سلمى الخيالية · Fictional director · المكتبة الخيالية')
        ->assertJsonPath('data.payload.responsibles', $payload['responsibles']);
    $this->postJson("/promise-contributions/$id/submit", ['expected_version' => 2], $headers)->assertOk()
        ->assertJsonPath('data.state', 'pending_review')->assertJsonCount(1, 'data.responsibility_labels');
    Sanctum::actingAs($this->editor);
    $this->postJson("/editorial/promise-contributions/$id/approve", ['expected_version' => 2], $headers)->assertOk()
        ->assertJsonPath('data.state', 'approved')
        ->assertJsonPath('data.responsibility_labels.0.label', 'سلمى الخيالية · Fictional director · المكتبة الخيالية');
    $revisions = PromiseContribution::query()->where('uuid', $id)->firstOrFail()->revisions;
    expect($revisions)->toHaveCount(2);
    foreach ($revisions as $revision) {
        expect($revision->payload)->not->toHaveKey('responsibility_labels')
            ->and($revision->payload['responsibles'])->toBe($payload['responsibles']);
    }
});
