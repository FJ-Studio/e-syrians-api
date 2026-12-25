<?php

declare(strict_types=1);

use Tests\TestCase;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use App\Models\Promises\Promise;
use Illuminate\Support\Facades\Http;
use App\Enums\Promises\SummaryStatus;
use Illuminate\Support\Facades\Queue;
use App\Models\Promises\PromiseSummary;
use Illuminate\Database\QueryException;
use App\Enums\Promises\AssessmentStatus;
use App\Enums\Promises\ContributionKind;
use App\Enums\Promises\PublicationEvent;
use App\Enums\Promises\PublicationStatus;
use App\Enums\Promises\ContributionStatus;
use Tests\Support\PromiseFoundationFixture;
use App\Models\Promises\PromiseContribution;
use App\Models\Promises\PromiseSummaryRefreshRequest;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Queue::fake();
});

function assessmentEditor(): User
{
    return User::factory()->create()->assignRole('admin');
}

function assessmentEvidence(): array
{
    return [
        'url' => 'https://example.org/fictional-inspection',
        'publisher' => 'Fictional inspection archive',
        'source_language' => 'en',
        'excerpt' => 'A fictional inspection records the opening of the demonstration centre.',
        'published_on' => '2027-05-01',
    ];
}

function assessmentProposal(string $status = 'in_progress', int $base = 1): array
{
    return [
        'expected_public_version' => $base,
        'status' => $status,
        'rationale' => 'The cited record details progress on the fictional commitment.',
        'new_sources' => [assessmentEvidence()],
    ];
}

function assessmentStage(TestCase $test, Promise $promise, array $payload): string
{
    return $test->postJson('/editorial/promises/'.$promise->uuid.'/assessments', $payload)->assertCreated()->json('data.id');
}

function assessmentApprove(TestCase $test, string $uuid): void
{
    $test->postJson("/editorial/promise-contributions/$uuid/approve", ['expected_version' => 1])
        ->assertOk()->assertJsonPath('data.state', 'approved');
}

it('publishes the exact reviewed rationale and evidence without rewriting the promise or leaking private review notes', function (): void {
    $author = User::factory()->create();
    $proposer = assessmentEditor();
    $reviewer = assessmentEditor();
    $base = PromiseFoundationFixture::published($author, $reviewer);
    $promise = $base->promise;
    $revision = $base->revision;
    $source = $revision->sources()->sole();
    $timeline = PromiseFoundationFixture::timelineUpdate(
        $promise->updates()->create(['submitted_by' => $author->id]),
        $base,
        $author,
        $reviewer,
        1,
        'A fictional report stays on the timeline.',
    );
    $proposal = [...assessmentProposal(), 'evidence_source_ids' => [$source->uuid]];
    Sanctum::actingAs($proposer);
    $uuid = assessmentStage($this, $promise, $proposal);
    $this->getJson('/editorial/promise-contributions?kind=assessment')->assertOk()
        ->assertJsonPath('data.contributions.0.id', $uuid)->assertJsonPath('data.contributions.0.version', 1);
    $this->getJson("/editorial/promise-contributions/$uuid")->assertOk()
        ->assertJsonPath('data.payload.base_public_version', 1)->assertJsonPath('data.state', 'pending_review');
    expect($base->assessmentStatus())->toBe(AssessmentStatus::NotAssessed);
    $this->assertDatabaseCount('promise_formal_assessments', 0);
    $this->assertDatabaseCount('promise_public_versions', 1);

    Sanctum::actingAs($reviewer);
    $path = "/editorial/promise-contributions/$uuid/approve";
    $this->postJson($path, ['expected_version' => 1, 'directory_resolutions' => ['x' => null]])->assertUnprocessable();
    $this->postJson($path, ['expected_version' => 1, 'reason' => 'A private approval note.'])->assertOk()
        ->assertJsonPath('data.state', 'approved')->assertJsonPath('data.promise_id', $promise->uuid);
    $head = $promise->latestPublicVersion()->firstOrFail();
    $assessment = $head->formalAssessment()->sole();
    expect($head->getAttribute('event'))->toBe(PublicationEvent::AssessmentPublished)
        ->and($head->getAttribute('version'))->toBe(2)
        ->and($head->revision->id)->toBe($revision->id)
        ->and($head->timeline()->sole()->id)->toBe($timeline->id)
        ->and($base->assessmentStatus())->toBe(AssessmentStatus::NotAssessed)
        ->and($head->assessmentStatus())->toBe(AssessmentStatus::InProgress)
        ->and($assessment->basePublicVersion->id)->toBe($base->id)
        ->and($assessment->getAttribute('assessed_by'))->toBe($reviewer->id)
        ->and($assessment->approvedReview->revision->getAttribute('edited_by'))->toBe($proposer->id)
        ->and($assessment->approvedReview->getAttribute('private_reason'))->toBe('A private approval note.')
        ->and($assessment->toArray())->not->toHaveKeys(['assessed_by', 'approved_review_id', 'private_reason'])
        ->and($assessment->getAttribute('rationale'))->toBe($proposal['rationale']);
    $evidence = $assessment->evidence()->get();
    expect($evidence->pluck('url')->all())->toBe([$source->url, assessmentEvidence()['url']])
        ->and($evidence[0]->getAttribute('promise_source_id'))->toBe($source->id)
        ->and($evidence[1]->getAttribute('promise_source_id'))->toBeNull()
        ->and($evidence[1]->getAttribute('published_on')->toDateString())->toBe('2027-05-01');
    $this->assertDatabaseCount('promise_revisions', 1);
    $this->assertDatabaseCount('promise_sources', 1);
    $this->assertDatabaseCount('promise_assessments', 0);
    $this->assertDatabaseHas('promise_summary_refresh_requests', ['public_version_id' => $head->id]);
    $this->postJson($path, ['expected_version' => 1])->assertConflict();
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

it('appends decisions on the same revision and keeps timeline posts and withdrawal separate from publication visibility', function (): void {
    $editor = assessmentEditor();
    $author = User::factory()->create(['verified_at' => now()]);
    $base = PromiseFoundationFixture::published($author, $editor);
    $promise = $base->promise;
    Sanctum::actingAs($editor);
    assessmentApprove($this, assessmentStage($this, $promise, assessmentProposal('partially_fulfilled')));
    $partial = $promise->latestPublicVersion()->firstOrFail();
    assessmentApprove($this, assessmentStage($this, $promise, assessmentProposal('withdrawn', 2)));
    $withdrawn = $promise->latestPublicVersion()->firstOrFail();
    expect($partial->assessmentStatus())->toBe(AssessmentStatus::PartiallyFulfilled)
        ->and($withdrawn->assessmentStatus())->toBe(AssessmentStatus::Withdrawn)
        ->and($promise->fresh()->getAttribute('publication_status'))->toBe(PublicationStatus::Published);
    $this->assertDatabaseCount('promise_revisions', 1);
    $this->assertDatabaseCount('promise_formal_assessments', 2);
    expect(fn () => $partial->formalAssessment->update(['rationale' => 'Rewrite the prior finding.']))->toThrow(LogicException::class);
    expect(fn () => $partial->formalAssessment->evidence()->sole()->update(['excerpt' => 'Rewrite the prior citation.']))->toThrow(LogicException::class);

    Sanctum::actingAs($author);
    $update = $this->postJson('/promises/'.$promise->uuid.'/updates', [
        'body' => 'A fictional member claims the promise was fulfilled.', 'original_language' => 'en',
    ])->assertCreated()->json('data.id');
    Sanctum::actingAs($editor);
    assessmentApprove($this, $update);
    $withUpdate = $promise->latestPublicVersion()->firstOrFail();
    expect($withUpdate->assessmentStatus())->toBe(AssessmentStatus::Withdrawn)
        ->and($withUpdate->timeline()->count())->toBe(1)
        ->and($withUpdate->formalAssessment()->exists())->toBeFalse();
    $this->assertDatabaseCount('promise_formal_assessments', 2);
});

it('requires a fresh assessment after a deadline revision and never infers failure from an elapsed deadline', function (): void {
    $editor = assessmentEditor();
    $start = PromiseFoundationFixture::published(User::factory()->create(), $editor);
    $promise = $start->promise;
    Sanctum::actingAs($editor);
    assessmentApprove($this, assessmentStage($this, $promise, assessmentProposal('fulfilled')));
    $assessed = $promise->latestPublicVersion()->firstOrFail();

    $deadline = $this->postJson('/editorial/promises/'.$promise->uuid.'/deadline-revisions', [
        'expected_public_version' => 2, 'kind' => 'correction',
        'deadline' => ['type' => 'exact', 'value' => '2020-01-01'],
        'reason' => 'The archived announcement stated an earlier date.',
        'source' => assessmentEvidence(),
    ])->assertCreated()->json('data.id');
    assessmentApprove($this, $deadline);
    $head = $promise->latestPublicVersion()->firstOrFail();
    expect($head->revision->getAttribute('deadline_details')['value'])->toBe('2020-01-01')
        ->and($head->assessmentStatus())->toBe(AssessmentStatus::NotAssessed)
        ->and($assessed->assessmentStatus())->toBe(AssessmentStatus::Fulfilled)
        ->and($head->formalAssessment()->exists())->toBeFalse();
    $this->postJson('/editorial/promises/'.$promise->uuid.'/assessments', [
        ...assessmentProposal('in_progress', 3),
        'evidence_source_ids' => [$start->revision->sources()->sole()->uuid],
    ])->assertUnprocessable()->assertJsonValidationErrors('evidence_source_ids', 'messages');
    $this->assertDatabaseCount('promise_formal_assessments', 1);
});

it('keeps legacy assessment rows and taken-down formal verdicts outside public status', function (): void {
    $editor = assessmentEditor();
    $base = PromiseFoundationFixture::published(User::factory()->create(), $editor);
    $base->revision->assessment()->create([
        'status' => AssessmentStatus::Fulfilled, 'reason' => 'An old foundation record.', 'assessed_by' => $editor->id,
    ]);
    expect($base->assessmentStatus())->toBe(AssessmentStatus::NotAssessed);
    Sanctum::actingAs($editor);
    assessmentApprove($this, assessmentStage($this, $base->promise, assessmentProposal('fulfilled')));
    $assessed = $base->promise->latestPublicVersion()->firstOrFail();
    $this->postJson('/editorial/promises/'.$base->promise->uuid.'/unpublish', [
        'expected_public_version' => 2, 'reason' => 'Fictional editorial takedown.',
    ])->assertOk();

    expect($assessed->assessmentAsOf()->exists())->toBeFalse()
        ->and($assessed->formalAssessment()->sole()->getAttribute('status'))->toBe(AssessmentStatus::Fulfilled);
    $this->assertDatabaseCount('promise_assessments', 1);
    $this->assertDatabaseCount('promise_formal_assessments', 1);
});

it('does not carry a verdict or its old summaries across a new promise body revision', function (): void {
    $editor = assessmentEditor();
    $author = User::factory()->create(['verified_at' => now()]);
    $initial = PromiseFoundationFixture::published($author, $editor);
    $promise = $initial->promise;
    $authorContribution = $initial->revision->approvedReview->revision->contribution;
    Sanctum::actingAs($editor);
    assessmentApprove($this, assessmentStage($this, $promise, assessmentProposal('in_progress')));
    $assessed = $promise->latestPublicVersion()->firstOrFail();
    $summary = $assessed->summaries()->create([
        'language' => 'en', 'status' => SummaryStatus::Current, 'text' => 'The original fictional commitment is in progress.',
        'input_fingerprint' => str_repeat('a', 64), 'policy_version' => 'test-1', 'generated_at' => now(),
    ]);
    $inFlight = PromiseSummaryRefreshRequest::query()->findOrFail($assessed->id);

    Sanctum::actingAs($author);
    $this->patchJson('/promise-contributions/'.$authorContribution->uuid, [
        'expected_version' => 1, 'original_title' => 'Changed fictional promise',
        'original_text' => 'A fictional institution promises a materially different outcome for the demonstration centre.',
        'original_language' => 'en', 'deadline' => ['type' => 'none'],
        'responsibles' => [['institution_id' => $initial->revision->responsibilities()->sole()->institution->uuid]],
        'sources' => [assessmentEvidence()],
    ])->assertOk();
    Sanctum::actingAs($editor);
    $this->postJson('/editorial/promise-contributions/'.$authorContribution->uuid.'/approve', ['expected_version' => 2])->assertOk();

    $current = $promise->latestPublicVersion()->firstOrFail();
    expect($current->assessmentStatus())->toBe(AssessmentStatus::NotAssessed)
        ->and($assessed->assessmentStatus())->toBe(AssessmentStatus::InProgress)
        ->and($summary->fresh()->invalidated_at)->not->toBeNull()
        ->and($inFlight->fresh()->cancelled_at)->not->toBeNull();
    $summary->update(['invalidated_at' => null, 'status' => SummaryStatus::Current, 'text' => 'A late older status.']);
    expect(PromiseSummary::query()->publiclyDisplayable()->whereKey($summary)->exists())->toBeFalse();
    $this->assertDatabaseCount('promise_formal_assessments', 1);
});

it('leaves the published record alone on rejection, requests for changes, and conflicts against a stale head', function (): void {
    $editor = assessmentEditor();
    $base = PromiseFoundationFixture::published(User::factory()->create(), $editor);
    $promise = $base->promise;
    Sanctum::actingAs($editor);
    $first = assessmentStage($this, $promise, assessmentProposal());
    $stale = assessmentStage($this, $promise, assessmentProposal('not_fulfilled'));
    $changes = assessmentStage($this, $promise, assessmentProposal('fulfilled'));
    $this->postJson("/editorial/promise-contributions/$changes/request-changes", [
        'expected_version' => 1, 'reason' => 'The evidence needs more context.',
    ])->assertOk()->assertJsonPath('data.state', 'changes_requested');
    $this->postJson("/promise-contributions/$changes/submit", ['expected_version' => 1])->assertConflict();
    $this->patchJson("/promise-contributions/$changes", ['expected_version' => 1, 'rationale' => 'Edited before resubmitting.'])->assertConflict();
    $this->assertDatabaseCount('promise_formal_assessments', 0);

    assessmentApprove($this, $first);
    $this->postJson("/editorial/promise-contributions/$stale/approve", ['expected_version' => 1])->assertConflict()
        ->assertJsonPath('data.code', 'promise_publication_conflict');
    $this->getJson("/editorial/promise-contributions/$stale")->assertOk()->assertJsonPath('data.review', null);
    $this->postJson("/editorial/promise-contributions/$stale/reject", [
        'expected_version' => 1, 'reason' => 'A newer assessment is public.',
    ])->assertOk();
    expect($promise->latestPublicVersion()->firstOrFail()->assessmentStatus())->toBe(AssessmentStatus::InProgress);
    $this->assertDatabaseCount('promise_formal_assessments', 1);
    $this->assertDatabaseCount('promise_public_versions', 2);
    $this->assertDatabaseCount('promise_summary_refresh_requests', 1);
});

it('requires active admin access and only accepts published promises and their own existing evidence', function (): void {
    $author = User::factory()->create(['verified_at' => now()]);
    $editor = assessmentEditor();
    $initial = PromiseFoundationFixture::published($author, $editor);
    $other = PromiseFoundationFixture::published($author, $editor);
    $root = '/editorial/promises/'.$initial->promise->uuid.'/assessments';
    $this->postJson($root, assessmentProposal())->assertUnauthorized();
    Sanctum::actingAs($author);
    $this->postJson($root, assessmentProposal())->assertForbidden();
    $this->postJson('/promises/'.$initial->promise->uuid.'/updates', [
        'body' => 'Fictional report.', 'original_language' => 'en', 'status' => 'fulfilled',
    ])->assertUnprocessable();

    Sanctum::actingAs($editor);
    $this->postJson($root, [...assessmentProposal(), 'evidence_source_ids' => [$other->revision->sources()->sole()->uuid]])
        ->assertUnprocessable()->assertJsonValidationErrors('evidence_source_ids', 'messages');
    $this->postJson('/editorial/promises/'.Promise::factory()->create()->uuid.'/assessments', assessmentProposal())->assertConflict();
    $editor->forceFill(['deletion_requested_at' => now(), 'deletion_scheduled_for' => now()->addDays(15)])->save();
    $this->postJson($root, assessmentProposal())->assertForbidden();
    $this->assertDatabaseCount('promise_formal_assessments', 0);
});

it('rejects missing evidence, invalid outcomes and protected fields before staging', function (array $changes, string $field): void {
    $editor = assessmentEditor();
    $base = PromiseFoundationFixture::published(User::factory()->create(), $editor);
    Sanctum::actingAs($editor);
    $this->postJson('/editorial/promises/'.$base->promise->uuid.'/assessments', [...assessmentProposal(), ...$changes])
        ->assertUnprocessable()->assertJsonValidationErrors($field, 'messages');
    $this->assertDatabaseCount('promise_contributions', 1);
})->with([
    'no evidence' => [['new_sources' => []], 'evidence_source_ids'],
    'invalid source' => [['new_sources' => [[...assessmentEvidence(), 'url' => 'invalid link']]], 'new_sources.0.url'],
    'missing rationale' => [['rationale' => ' '], 'rationale'],
    'default is not a verdict' => [['status' => 'not_assessed'], 'status'],
    'overdue is not a verdict' => [['status' => 'overdue'], 'status'],
    'protected publication base' => [['base_public_version' => 2], 'payload'],
    'protected actor' => [['assessed_by' => 1], 'payload'],
]);

it('invalidates earlier summaries on a new assessment and blocks a late result from resurfacing the old finding', function (): void {
    $editor = assessmentEditor();
    $base = PromiseFoundationFixture::published(User::factory()->create(), $editor);
    Sanctum::actingAs($editor);
    assessmentApprove($this, assessmentStage($this, $base->promise, assessmentProposal('in_progress')));
    $first = $base->promise->latestPublicVersion()->firstOrFail();
    $summary = $first->summaries()->create([
        'language' => 'ar', 'status' => SummaryStatus::Current, 'text' => 'Fictional old assessment summary.',
        'input_fingerprint' => str_repeat('a', 64), 'policy_version' => 'test-1', 'generated_at' => now(),
    ]);
    $inFlight = PromiseSummaryRefreshRequest::query()->findOrFail($first->id);
    assessmentApprove($this, assessmentStage($this, $base->promise, assessmentProposal('fulfilled', 2)));
    $head = $base->promise->latestPublicVersion()->firstOrFail();
    expect($summary->fresh()->text)->toBeNull()
        ->and($inFlight->fresh()->cancelled_at)->not->toBeNull()
        ->and($inFlight->withCurrentPublication(fn () => throw new LogicException('Outdated assessment.')))->toBeFalse()
        ->and(PromiseSummaryRefreshRequest::query()->ready()->sole()->getKey())->toBe($head->id);
    $summary->update(['text' => 'A late obsolete status.', 'status' => SummaryStatus::Current, 'invalidated_at' => null]);
    expect(PromiseSummary::query()->publiclyDisplayable()->whereKey($summary)->exists())->toBeFalse();
});

it('rolls back the assessment, citations, publication and refresh changes if the review state cannot be saved', function (): void {
    $editor = assessmentEditor();
    $base = PromiseFoundationFixture::published(User::factory()->create(), $editor);
    Sanctum::actingAs($editor);
    assessmentApprove($this, assessmentStage($this, $base->promise, assessmentProposal()));
    $oldHead = $base->promise->latestPublicVersion()->firstOrFail();
    $uuid = assessmentStage($this, $base->promise, assessmentProposal('fulfilled', 2));
    PromiseContribution::updating(function (PromiseContribution $contribution): void {
        if ($contribution->getAttribute('kind') === ContributionKind::Assessment
            && $contribution->getAttribute('status') === ContributionStatus::Approved) {
            throw new RuntimeException('Fictional review storage failure.');
        }
    });

    $this->postJson("/editorial/promise-contributions/$uuid/approve", ['expected_version' => 1])->assertServerError();
    $this->getJson("/editorial/promise-contributions/$uuid")->assertOk()
        ->assertJsonPath('data.state', 'pending_review')->assertJsonPath('data.review', null);
    expect($base->promise->latestPublicVersion()->firstOrFail()->id)->toBe($oldHead->id)
        ->and(PromiseSummaryRefreshRequest::query()->findOrFail($oldHead->id)->cancelled_at)->toBeNull();
    $this->assertDatabaseCount('promise_public_versions', 2);
    $this->assertDatabaseCount('promise_formal_assessments', 1);
    $this->assertDatabaseCount('promise_formal_assessment_evidence', 1);
    $this->assertDatabaseCount('promise_summary_refresh_requests', 1);
});

it('enforces the same-revision evidence link at the database level', function (): void {
    $editor = assessmentEditor();
    $author = User::factory()->create();
    $base = PromiseFoundationFixture::published($author, $editor);
    $foreign = PromiseFoundationFixture::published($author, $editor);
    Sanctum::actingAs($editor);
    assessmentApprove($this, assessmentStage($this, $base->promise, assessmentProposal()));
    $verdict = $base->promise->latestPublicVersion()->firstOrFail()->formalAssessment()->sole();

    expect(fn () => $verdict->evidence()->create([
        'promise_revision_id' => $base->revision->id,
        'promise_source_id' => $foreign->revision->sources()->sole()->id,
        'position' => 2,
        'url' => 'https://example.org/fictional-cross-promise-source',
        'publisher' => 'Fictional source',
        'language' => 'en',
        'captured_at' => now(),
    ]))->toThrow(QueryException::class);
});
