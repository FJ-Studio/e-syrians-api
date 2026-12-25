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
use App\Enums\Promises\ContributionKind;
use App\Enums\Promises\PublicationEvent;
use App\Enums\Promises\ContributionStatus;
use App\Enums\Promises\DeadlineChangeKind;
use Tests\Support\PromiseFoundationFixture;
use App\Models\Promises\PromiseContribution;
use App\Models\Promises\PromiseClassification;
use App\Models\Promises\PromiseSummaryRefreshRequest;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Queue::fake();
});

function deadlineEditor(): User
{
    return User::factory()->create()->assignRole('admin');
}

function deadlineSource(): array
{
    return [
        'url' => 'https://example.org/fictional-deadline-statement',
        'publisher' => 'Fictional news archive',
        'source_language' => 'en',
        'excerpt' => 'The fictional official stated the completion deadline in the announcement.',
    ];
}

function deadlineProposal(string $kind = 'correction', array $deadline = ['type' => 'exact', 'value' => '2027-06-21']): array
{
    return [
        'expected_public_version' => 1,
        'kind' => $kind,
        'deadline' => $deadline,
        'source' => deadlineSource(),
        'reason' => 'A private explanation of the sourced date change.',
        ...($kind === 'extension' ? ['announced_on' => '2027-05-01'] : []),
    ];
}

/** @return array{Promise, string, User} */
function deadlinePublish(
    TestCase $test,
    User $editor,
    array $deadline = ['type' => 'month', 'value' => '2027-06'],
    array $extra = [],
): array {
    $author = User::factory()->create(['verified_at' => now()]);
    Sanctum::actingAs($author);
    $uuid = $test->postJson('/promise-submissions', [
        'original_title' => 'Fictional centre reopening',
        'original_text' => 'A fictional institution promises to reopen the demonstration centre.',
        'original_language' => 'en',
        'statement_on' => '2026-12-01',
        'deadline' => $deadline,
        'directory_proposals' => [[
            'ref' => 'centre', 'type' => 'institution', 'name' => 'Fictional institution', 'language' => 'en',
            'name_translations' => ['ar' => 'المؤسسة الخيالية', 'ku' => 'Saziya xeyalî'],
        ]],
        'responsibles' => [['institution_proposal_ref' => 'centre']],
        'sources' => [[...deadlineSource(), 'url' => 'https://example.org/fictional-original']],
        ...$extra,
    ])->assertCreated()->json('data.id');
    $test->postJson("/promise-contributions/$uuid/submit", ['expected_version' => 1])->assertOk();
    Sanctum::actingAs($editor);
    $promiseId = $test->postJson("/editorial/promise-contributions/$uuid/approve", ['expected_version' => 1])
        ->assertOk()->json('data.promise_id');

    return [Promise::query()->where('uuid', $promiseId)->firstOrFail(), $uuid, $author];
}

it('publishes only an approved deadline correction and preserves the original promise, evidence and timeline', function (): void {
    $editor = deadlineEditor();
    $subject = PromiseClassification::query()->create(['kind' => 'subject', 'code' => 'civic', 'labels' => ['en' => 'Civic services']]);
    [$promise, , $author] = deadlinePublish($this, $editor, extra: ['subject_ids' => [$subject->uuid]]);
    $base = $promise->latestPublicVersion()->firstOrFail();
    $update = $promise->updates()->create(['submitted_by' => $author->id]);
    $timeline = PromiseFoundationFixture::timelineUpdate($update, $base, $author, $editor, 1, 'A fictional member update stays visible.');
    $summary = $base->summaries()->create([
        'language' => 'en', 'status' => SummaryStatus::Current, 'text' => 'The old reported deadline is June 2027.',
        'input_fingerprint' => str_repeat('a', 64), 'policy_version' => 'test-1', 'generated_at' => now(),
    ]);
    $inFlight = PromiseSummaryRefreshRequest::query()->findOrFail($base->id);
    $proposal = deadlineProposal('correction', [
        'type' => 'exact', 'value' => '2027-06-21', 'source_text' => 'by 21 June', 'source_language' => 'en',
    ]);
    $path = '/editorial/promises/'.$promise->uuid.'/deadline-revisions';
    $uuid = $this->postJson($path, $proposal)->assertCreated()->assertJsonPath('data.kind', 'deadline_revision')
        ->assertJsonPath('data.state', 'pending_review')->assertJsonPath('data.version', 1)
        ->assertJsonPath('data.payload.base_public_version', 1)->json('data.id');

    expect($promise->latestPublicVersion()->firstOrFail()->id)->toBe($base->id)
        ->and($summary->fresh()->text)->not->toBeNull()
        ->and($inFlight->fresh()->cancelled_at)->toBeNull();
    $this->assertDatabaseCount('promise_deadline_changes', 0);
    $this->assertDatabaseCount('promise_summary_refresh_requests', 1);
    $this->getJson('/editorial/promise-contributions?kind=deadline_revision')->assertOk()
        ->assertJsonPath('data.contributions.0.id', $uuid);
    $this->patchJson("/promise-contributions/$uuid", ['expected_version' => 1, 'reason' => 'Replace reviewed input.'])->assertConflict();
    $approve = "/editorial/promise-contributions/$uuid/approve";
    $this->postJson($approve, ['expected_version' => 1, 'directory_resolutions' => ['centre' => null]])->assertUnprocessable();
    $this->postJson($approve, ['expected_version' => 1, 'reason' => 'Source confirmed.'])->assertOk()
        ->assertJsonPath('data.state', 'approved')->assertJsonPath('data.promise_id', $promise->uuid);

    $head = $promise->latestPublicVersion()->firstOrFail();
    $revision = $head->revision;
    $change = $revision->deadlineChange;
    expect($head->event)->toBe(PublicationEvent::DeadlineCorrected)
        ->and($head->version)->toBe(2)
        ->and($head->getAttribute('private_reason'))->toBe($proposal['reason'])
        ->and($head->toArray())->not->toHaveKey('private_reason')
        ->and($change->kind)->toBe(DeadlineChangeKind::Correction)
        ->and($change->basePublicVersion->id)->toBe($base->id)
        ->and($change->evidence->getAttribute('url'))->toBe($proposal['source']['url'])
        ->and($revision->approvedReview->getAttribute('reviewed_by'))->toBe($editor->id)
        ->and($revision->approvedReview->revision->getAttribute('version'))->toBe(1)
        ->and($revision->getAttribute('original_text'))->toBe($base->revision->getAttribute('original_text'))
        ->and($revision->getAttribute('deadline_details'))->toEqual($proposal['deadline'])
        ->and($revision->getAttribute('deadline_end_on')->toDateString())->toBe('2027-06-21')
        ->and($revision->getAttribute('statement_on')->toDateString())->toBe('2026-12-01')
        ->and($base->revision->getAttribute('deadline_details')['value'])->toBe('2027-06')
        ->and($revision->sources()->count())->toBe(2)
        ->and($revision->responsibilities()->firstOrFail()->getAttribute('attribution_snapshot'))
        ->toEqual($base->revision->responsibilities()->firstOrFail()->getAttribute('attribution_snapshot'))
        ->and($revision->classifications()->firstOrFail()->id)->toBe($subject->id)
        ->and($head->timeline()->firstOrFail()->id)->toBe($timeline->id);
    expect($summary->fresh()->text)->toBeNull()
        ->and($summary->fresh()->invalidated_at)->not->toBeNull()
        ->and($inFlight->fresh()->cancelled_at)->not->toBeNull()
        ->and($inFlight->withCurrentPublication(fn () => throw new LogicException('Superseded work must not publish.')))->toBeFalse()
        ->and(PromiseSummaryRefreshRequest::query()->ready()->sole()->getKey())->toBe($head->id);

    // Even an old worker bypassing the write fence cannot make obsolete text public.
    $summary->update(['text' => 'Late summary with the wrong date.', 'status' => SummaryStatus::Current, 'invalidated_at' => null]);
    expect(PromiseSummary::query()->publiclyDisplayable()->whereKey($summary)->exists())->toBeFalse();
    $this->assertDatabaseCount('promise_assessments', 0);
    $this->assertDatabaseCount('promise_institutions', 1);
    $this->postJson($approve, ['expected_version' => 1])->assertConflict();
    Http::assertNothingSent();
    Queue::assertNothingPushed();
});

it('records dated extensions as later commitments while keeping the prior deadlines and their precision', function (): void {
    $editor = deadlineEditor();
    [$promise] = deadlinePublish($this, $editor);
    $root = '/editorial/promises/'.$promise->uuid.'/deadline-revisions';
    $first = $this->postJson($root, deadlineProposal('extension', [
        'type' => 'month', 'value' => '2027-08', 'source_text' => 'by the end of August', 'source_language' => 'en',
    ]))->assertCreated()->json('data.id');
    $this->postJson("/editorial/promise-contributions/$first/approve", ['expected_version' => 1])->assertOk();
    $head = $promise->latestPublicVersion()->firstOrFail();
    expect($head->getAttribute('event'))->toBe(PublicationEvent::DeadlineExtended)
        ->and($head->revision->deadlineChange->kind)->toBe(DeadlineChangeKind::Extension)
        ->and($head->revision->deadlineChange->announced_on->toDateString())->toBe('2027-05-01')
        ->and($head->revision->getAttribute('deadline_details')['type'])->toBe('month');

    $second = [
        ...deadlineProposal('extension', ['type' => 'range', 'value' => ['from' => '2027-09-01', 'to' => '2027-09-30']]),
        'source' => [...deadlineSource(), 'url' => 'https://example.org/fictional-second-extension'],
        'expected_public_version' => 2,
        'announced_on' => '2027-07-15',
    ];
    $this->postJson($root, [...$second, 'announced_on' => '2027-04-30'])->assertUnprocessable()
        ->assertJsonValidationErrors('announced_on', 'messages');
    $uuid = $this->postJson($root, $second)->assertCreated()->json('data.id');
    $this->postJson("/editorial/promise-contributions/$uuid/approve", ['expected_version' => 1])->assertOk();

    $final = $promise->latestPublicVersion()->firstOrFail();
    expect($final->revision->deadlineChange->basePublicVersion->id)->toBe($head->id)
        ->and($final->revision->getAttribute('deadline_details')['value'])->toEqual(['from' => '2027-09-01', 'to' => '2027-09-30'])
        ->and($final->revision->sources()->where('is_deadline_evidence', true)->sole()->getAttribute('url'))->toBe($second['source']['url'])
        ->and($head->revision->deadlineChange->evidence->getAttribute('url'))->toBe(deadlineSource()['url'])
        ->and($head->revision->getAttribute('deadline_details')['value'])->toBe('2027-08')
        ->and($head->revision->deadlineChange->basePublicVersion->revision->getAttribute('deadline_details')['value'])->toBe('2027-06');
    $this->assertDatabaseCount('promise_deadline_changes', 2);
});

it('keeps negative decisions private and refuses approval if another publication advanced the pinned public version', function (): void {
    $editor = deadlineEditor();
    [$promise] = deadlinePublish($this, $editor);
    $root = '/editorial/promises/'.$promise->uuid.'/deadline-revisions';
    $approved = $this->postJson($root, deadlineProposal())->assertCreated()->json('data.id');
    $stale = $this->postJson($root, deadlineProposal('extension', ['type' => 'year', 'value' => '2027']))->assertCreated()->json('data.id');
    $revisionRequested = $this->postJson($root, deadlineProposal())->assertCreated()->json('data.id');
    $this->postJson("/editorial/promise-contributions/$revisionRequested/request-changes", [
        'expected_version' => 1, 'reason' => 'Please clarify the cited source.',
    ])->assertOk()->assertJsonPath('data.state', 'changes_requested');
    $this->postJson("/promise-contributions/$revisionRequested/submit", ['expected_version' => 1])->assertConflict();
    $this->assertDatabaseCount('promise_public_versions', 1);
    $this->assertDatabaseCount('promise_summary_refresh_requests', 1);

    $this->postJson("/editorial/promise-contributions/$approved/approve", ['expected_version' => 1])->assertOk();
    $this->postJson("/editorial/promise-contributions/$stale/approve", ['expected_version' => 1])->assertConflict()
        ->assertJsonPath('data.code', 'promise_publication_conflict');
    $this->getJson("/editorial/promise-contributions/$stale")->assertOk()
        ->assertJsonPath('data.state', 'pending_review')->assertJsonPath('data.review', null);
    $this->postJson("/editorial/promise-contributions/$stale/reject", [
        'expected_version' => 1, 'reason' => 'A newer revision replaced this base.',
    ])->assertOk()->assertJsonPath('data.state', 'rejected');
    $this->postJson($root, deadlineProposal())->assertConflict();
    $this->assertDatabaseCount('promise_public_versions', 2);
    $this->assertDatabaseCount('promise_deadline_changes', 1);
    $this->assertDatabaseCount('promise_summary_refresh_requests', 2);
});

it('prevents ordinary promise approvals from changing or restoring a deadline while allowing properly rebased body edits', function (): void {
    $editor = deadlineEditor();
    [$promise, $original, $author] = deadlinePublish($this, $editor);
    $ordinary = "/editorial/promise-contributions/$original/approve";
    Sanctum::actingAs($author);
    $this->patchJson("/promise-contributions/$original", [
        'expected_version' => 1, 'deadline' => ['type' => 'year', 'value' => '2028'],
    ])->assertOk();
    Sanctum::actingAs($editor);
    $this->postJson($ordinary, ['expected_version' => 2])->assertConflict()->assertJsonPath('data.code', 'promise_deadline_review_required');

    $proposal = deadlineProposal();
    $uuid = $this->postJson('/editorial/promises/'.$promise->uuid.'/deadline-revisions', $proposal)->assertCreated()->json('data.id');
    $this->postJson("/editorial/promise-contributions/$uuid/approve", ['expected_version' => 1])->assertOk();
    $this->postJson($ordinary, ['expected_version' => 2])->assertConflict()->assertJsonPath('data.code', 'promise_deadline_review_required');

    Sanctum::actingAs($author);
    $this->patchJson("/promise-contributions/$original", [
        'expected_version' => 2, 'deadline' => $proposal['deadline'], 'original_title' => 'Updated fictional centre report',
    ])->assertOk();
    Sanctum::actingAs($editor);
    $this->postJson($ordinary, ['expected_version' => 3])->assertOk();

    $head = $promise->latestPublicVersion()->firstOrFail();
    expect($head->revision->getAttribute('version'))->toBe(3)
        ->and($head->revision->getAttribute('deadline_details'))->toEqual($proposal['deadline'])
        ->and($head->revision->sources()->where('is_deadline_evidence', true)->sole()->getAttribute('url'))->toBe($proposal['source']['url'])
        ->and($head->revision->getAttribute('original_title'))->toBe('Updated fictional centre report');
    $this->assertDatabaseCount('promises', 1);
    $this->assertDatabaseCount('promise_deadline_changes', 1);
});

it('only allows active administrators to propose deadline changes for published promises', function (): void {
    $editor = deadlineEditor();
    [$promise, , $author] = deadlinePublish($this, $editor);
    $root = '/editorial/promises/'.$promise->uuid.'/deadline-revisions';
    auth()->forgetGuards();
    $this->postJson($root, deadlineProposal())->assertUnauthorized();
    Sanctum::actingAs($author);
    $this->postJson($root, deadlineProposal())->assertForbidden();
    Sanctum::actingAs($editor);
    $draft = Promise::factory()->create();
    $this->postJson('/editorial/promises/'.$draft->uuid.'/deadline-revisions', deadlineProposal())->assertConflict();
    $editor->forceFill(['deletion_requested_at' => now(), 'deletion_scheduled_for' => now()->addDays(15)])->save();
    $this->postJson($root, deadlineProposal())->assertForbidden();
    $this->assertDatabaseCount('promise_deadline_changes', 0);
});

it('rejects incomplete, forged or non-extending deadline proposals before the review queue', function (array $changes, string $field): void {
    $editor = deadlineEditor();
    [$promise] = deadlinePublish($this, $editor);
    $root = '/editorial/promises/'.$promise->uuid.'/deadline-revisions';
    $this->postJson($root, [...deadlineProposal('extension', ['type' => 'month', 'value' => '2027-07']), ...$changes])
        ->assertUnprocessable()->assertJsonValidationErrors($field, 'messages');
    $this->assertDatabaseCount('promise_contributions', 1);
})->with([
    'required reason' => [['reason' => ' '], 'reason'],
    'dated evidence for extension' => [['announced_on' => null], 'announced_on'],
    'required source' => [['source' => null], 'source'],
    'bad evidence URL' => [['source' => [...deadlineSource(), 'url' => 'not-a-link']], 'source.url'],
    'protected expected base' => [['base_public_version' => 2], 'payload'],
    'earlier date' => [['deadline' => ['type' => 'month', 'value' => '2027-05']], 'deadline'],
    'same end at different precision' => [['deadline' => ['type' => 'exact', 'value' => '2027-06-30']], 'deadline'],
    'invalid exact date' => [['deadline' => ['type' => 'exact', 'value' => '2027-02-29']], 'deadline.value'],
    'extension to no deadline' => [['deadline' => ['type' => 'none']], 'deadline'],
]);

it('extends a grounded relative deadline without replacing its recorded value with a date', function (): void {
    $editor = deadlineEditor();
    $relative = ['type' => 'relative', 'value' => ['amount' => 30, 'unit' => 'day', 'anchor_on' => '2027-01-01']];
    [$promise] = deadlinePublish($this, $editor, $relative);
    $root = '/editorial/promises/'.$promise->uuid.'/deadline-revisions';
    $changedAnchor = ['type' => 'relative', 'value' => [...$relative['value'], 'amount' => 45, 'anchor_on' => '2027-02-01']];
    $this->postJson($root, deadlineProposal('extension', $changedAnchor))->assertUnprocessable()
        ->assertJsonValidationErrors('deadline', 'messages');
    $proposal = ['type' => 'relative', 'value' => [...$relative['value'], 'amount' => 45]];
    $uuid = $this->postJson($root, deadlineProposal('extension', $proposal))->assertCreated()->json('data.id');
    $this->postJson("/editorial/promise-contributions/$uuid/approve", ['expected_version' => 1])->assertOk();

    $published = $promise->latestPublicVersion()->firstOrFail()->revision;
    expect($published->getAttribute('deadline_details'))->toEqual($proposal)
        ->and($published->getAttribute('deadline_end_on')->toDateString())->toBe('2027-02-15');
});

it('rolls back the review, publication, evidence and summary changes when saving the verdict state fails', function (): void {
    $editor = deadlineEditor();
    [$promise] = deadlinePublish($this, $editor);
    $base = $promise->latestPublicVersion()->firstOrFail();
    $summary = $base->summaries()->create([
        'language' => 'en', 'status' => SummaryStatus::Current, 'text' => 'Original fictional summary.',
        'input_fingerprint' => str_repeat('b', 64), 'policy_version' => 'test-1', 'generated_at' => now(),
    ]);
    $uuid = $this->postJson('/editorial/promises/'.$promise->uuid.'/deadline-revisions', deadlineProposal())
        ->assertCreated()->json('data.id');
    PromiseContribution::updating(function (PromiseContribution $contribution): void {
        if ($contribution->getAttribute('kind') === ContributionKind::DeadlineRevision
            && $contribution->getAttribute('status') === ContributionStatus::Approved) {
            throw new RuntimeException('Fictional editorial verdict storage failure.');
        }
    });
    $this->postJson("/editorial/promise-contributions/$uuid/approve", ['expected_version' => 1])->assertServerError();
    $this->getJson("/editorial/promise-contributions/$uuid")->assertOk()
        ->assertJsonPath('data.state', 'pending_review')->assertJsonPath('data.review', null);
    expect($promise->latestPublicVersion()->firstOrFail()->id)->toBe($base->id)
        ->and($summary->fresh()->text)->toBe('Original fictional summary.')
        ->and($summary->fresh()->invalidated_at)->toBeNull()
        ->and(PromiseSummaryRefreshRequest::query()->findOrFail($base->id)->cancelled_at)->toBeNull();
    $this->assertDatabaseCount('promise_deadline_changes', 0);
    $this->assertDatabaseCount('promise_sources', 1);
    $this->assertDatabaseCount('promise_summary_refresh_requests', 1);
});
