<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Str;
use App\Models\Promises\Promise;
use Illuminate\Support\Facades\DB;
use App\Enums\Promises\DeadlineType;
use App\Enums\Promises\ReviewOutcome;
use App\Enums\Promises\SummaryLocale;
use App\Enums\Promises\SummaryStatus;
use App\Enums\Promises\ReviewRelevance;
use Illuminate\Database\QueryException;
use App\Enums\Promises\AssessmentStatus;
use App\Enums\Promises\ContributionKind;
use App\Enums\Promises\PublicationEvent;
use App\Enums\Promises\ReviewCheckState;
use App\Models\Promises\PromiseOfficial;
use App\Models\Promises\PromiseRevision;
use App\Enums\Promises\PublicationStatus;
use App\Enums\Promises\ClassificationKind;
use App\Enums\Promises\ContributionStatus;
use App\Models\Promises\PromiseOfficeTerm;
use App\Models\Promises\PromiseContribution;
use App\Models\Promises\PromisePublicVersion;
use App\Models\Promises\PromiseClassification;
use App\Models\Promises\PromiseReviewDecision;
use App\Models\Promises\PromiseUpdateRevision;
use App\Models\Promises\PromiseContributionRevision;
use Tests\Support\PromiseFoundationFixture as Fixture;

it('stores a bundle privately and keeps the original language independent of display locales', function (): void {
    $promise = Promise::factory()->create();
    $input = PromiseContributionRevision::factory()->submitted()->create([
        'payload' => [
            'original_language' => 'fr',
            'original_title' => 'Centre de démonstration fictif',
            'directory_proposals' => [['ref' => 'i1', 'type' => 'institution', 'name' => 'Institution fictive']],
            'responsibles' => [['institution_proposal_ref' => 'i1']],
            'sources' => [['url' => 'https://example.org/fictional']],
        ],
    ])->refresh();

    expect(Str::isUuid($promise->uuid))->toBeTrue()
        ->and($promise->refresh()->publication_status)->toBe(PublicationStatus::Draft)
        ->and($promise->latestPublicVersion)->toBeNull()
        ->and($input->payload['original_language'])->toBe('fr')
        ->and($input->contribution->kind)->toBe(ContributionKind::Promise)
        ->and($input->contribution->status)->toBe(ContributionStatus::PendingReview)
        ->and($input->contribution->latestRevision->is($input))->toBeTrue()
        ->and($input->toArray())->not->toHaveKey('payload')
        ->and(DB::table('promise_institutions')->count())->toBe(0)
        ->and(PromiseRevision::query()->count())->toBe(0);
});

it('retains precisely the reviewed version while a replacement is pending', function (): void {
    $published = Fixture::published(User::factory()->create(), User::factory()->create());
    $revision = $published->revision;
    $approved = $revision->approvedReview->revision;
    $pending = $approved->contribution->revisions()->forceCreate([
        'version' => 2,
        'payload' => ['original_title' => 'Not published', 'original_language' => 'ku'],
        'submitted_at' => now(),
    ]);

    expect($approved->contribution->latestRevision()->first()->is($pending))->toBeTrue()
        ->and($pending->decision)->toBeNull()
        ->and($revision->promise->latestPublicVersion->revision->is($revision))->toBeTrue()
        ->and($revision->approvedReview->revision->version)->toBe(1)
        ->and($revision->original_title)->toBe('Fictional demonstration centre')
        ->and($revision->load('approvedReview.revision')->toArray())->not->toHaveKey('approved_review');

    expect(fn () => $approved->forceFill(['payload' => ['original_title' => 'Silently replaced']])->save())
        ->toThrow(LogicException::class, 'Contribution revision content is immutable.');
    expect(fn () => $revision->forceFill(['original_title' => 'Silently replaced'])->save())
        ->toThrow(LogicException::class, 'Published content must be changed through a new revision.');
});

it('rejects a draft review a repeat decision and publication of a rejection', function (): void {
    $reviewer = User::factory()->create();
    $draft = PromiseContributionRevision::factory()->create();
    expect(fn () => Fixture::approve($draft, $reviewer))
        ->toThrow(LogicException::class, 'A review must refer to a submitted revision.');

    $submitted = PromiseContributionRevision::factory()->submitted()->create();
    expect(fn () => PromiseReviewDecision::factory()->for($submitted, 'revision')->create(['reviewed_by' => null]))
        ->toThrow(LogicException::class, 'A new review decision requires a reviewer account.');
    expect(fn () => PromiseReviewDecision::factory()->for($submitted, 'revision')->create(['outcome' => ReviewOutcome::Reject]))
        ->toThrow(LogicException::class, 'A rejection or changes request needs a private reason.');
    $rejection = PromiseReviewDecision::factory()->for($submitted, 'revision')->create([
        'outcome' => ReviewOutcome::Reject,
        'private_reason' => 'Fictional private moderation explanation.',
    ]);
    expect(fn () => Fixture::approve($submitted, $reviewer))->toThrow(QueryException::class);
    expect(fn () => PromiseRevision::forceCreate([
        'promise_id' => Promise::factory()->create()->id,
        'approved_review_id' => $rejection->id,
        'version' => 1,
        'published_at' => now(),
        'original_title' => 'Rejected example',
        'original_text' => 'This content must remain private.',
        'original_language' => 'en',
    ]))->toThrow(LogicException::class, 'This record requires a compatible approved review.');
});

it('selects only approved timeline revisions in the version window', function (): void {
    $author = User::factory()->create();
    $reviewer = User::factory()->create();
    $first = Fixture::published($author, $reviewer);
    $promise = $first->promise;
    $update = $promise->updates()->forceCreate(['submitted_by' => $author->id]);
    $pending = PromiseContributionRevision::factory()->submitted()->create([
        'contribution_id' => $promise->contributions()->forceCreate([
            'kind' => ContributionKind::TimelineUpdate,
            'status' => ContributionStatus::PendingReview,
            'submitted_by' => $author->id,
        ])->id,
        'payload' => ['body' => 'Unapproved information.', 'original_language' => 'en'],
    ]);
    expect($pending->decision)->toBeNull()->and($first->timeline()->count())->toBe(0);

    $second = Fixture::advance($first->revision, 2, PublicationEvent::UpdatePublished, $reviewer);
    $initial = Fixture::timelineUpdate($update, $second, $author, $reviewer, 1, 'Approved fictional report.');
    $third = Fixture::advance($first->revision, 3, PublicationEvent::UpdatePublished, $reviewer);
    $initial->forceFill(['visible_until_version' => 3])->save();
    $replacement = Fixture::timelineUpdate($update, $third, $author, $reviewer, 2, 'Approved fictional correction.');

    expect($first->timeline()->count())->toBe(0)
        ->and($second->timeline()->pluck('id')->all())->toBe([$initial->id])
        ->and($third->timeline()->pluck('id')->all())->toBe([$replacement->id])
        ->and($promise->latestPublicVersion()->first()->version)->toBe(3)
        ->and($replacement->approvedReview->reviewer->is($reviewer))->toBeTrue()
        ->and($replacement->timelineUpdate->submitter->is($author))->toBeTrue()
        ->and($first->revision->assessment)->toBeNull();
    expect(fn () => $initial->forceFill(['visible_until_version' => null])->save())
        ->toThrow(LogicException::class, 'A closed visibility window cannot be changed.');
});

it('rejects cross-promise public and timeline references at the database boundary', function (): void {
    $author = User::factory()->create();
    $reviewer = User::factory()->create();
    $left = Fixture::published($author, $reviewer);
    $right = Fixture::published($author, $reviewer);
    $update = $right->promise->updates()->forceCreate(['submitted_by' => $author->id]);
    expect(fn () => PromisePublicVersion::forceCreate([
        'promise_id' => $left->promise_id,
        'promise_revision_id' => $right->promise_revision_id,
        'version' => 2,
        'event' => PublicationEvent::PromisePublished,
        'published_at' => now(),
    ]))->toThrow(QueryException::class);
    expect(fn () => PromiseContribution::factory()->create([
        'kind' => ContributionKind::TimelineUpdate,
        'promise_id' => $left->promise_id,
        'promise_update_id' => $update->id,
    ]))->toThrow(QueryException::class);

    $input = PromiseContributionRevision::factory()->submitted()->create([
        'contribution_id' => PromiseContribution::factory()->create([
            'kind' => ContributionKind::TimelineUpdate,
            'promise_id' => $right->promise_id,
        ])->id,
    ]);
    $review = Fixture::approve($input, $reviewer);
    expect(fn () => PromiseUpdateRevision::forceCreate([
        'promise_id' => $right->promise_id,
        'promise_update_id' => $update->id,
        'approved_review_id' => $review->id,
        'version' => 1,
        'body' => 'Fictional body.',
        'original_language' => 'en',
        'visible_from_version' => 2, // No such public version for this promise.
        'published_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('retains office-at-statement attribution and unlinks deleted member and reviewer accounts', function (): void {
    $author = User::factory()->create();
    $reviewer = User::factory()->create();
    $published = Fixture::published($author, $reviewer);
    $revision = $published->revision;
    $institution = $revision->responsibilities->first()->institution;
    $official = PromiseOfficial::forceCreate([
        'approved_review_id' => $revision->approved_review_id,
        'name' => 'Fictional official',
        'language' => 'en',
    ]);
    $term = PromiseOfficeTerm::forceCreate([
        'official_id' => $official->id,
        'institution_id' => $institution->id,
        'approved_review_id' => $revision->approved_review_id,
        'role' => 'Fictional director',
        'language' => 'en',
        'starts_on' => '2026-01-01',
    ]);
    $responsibility = $revision->responsibilities()->forceCreate([
        'official_id' => $official->id,
        'institution_id' => $institution->id,
        'office_term_id' => $term->id,
        'attribution_snapshot' => ['role' => 'Fictional director', 'official_name' => 'Fictional official'],
    ]);
    $termReview = Fixture::approve(PromiseContributionRevision::factory()->submitted()->create([
        'contribution_id' => PromiseContribution::factory()->create(['kind' => ContributionKind::OfficeTerm])->id,
    ]), $reviewer);
    $term->forceFill(['approved_review_id' => $termReview->id, 'ends_on' => '2026-11-30'])->save();

    DB::table('users')->whereIn('id', [$author->id, $reviewer->id])->delete();
    expect($published->refresh()->actor)->toBeNull()
        ->and($published->promise->submitter)->toBeNull()
        ->and($published->revision->approvedReview->reviewer)->toBeNull()
        ->and($published->revision->approvedReview->revision->editor)->toBeNull()
        ->and($published->revision->approvedReview->revision->contribution->submitter)->toBeNull()
        ->and($responsibility->refresh()->attribution_snapshot['role'])->toBe('Fictional director')
        ->and($responsibility->officeTerm->ends_on->toDateString())->toBe('2026-11-30')
        ->and($responsibility->official->name)->toBe('Fictional official');
});

it('stores assessment evidence only against sources in the same promise revision', function (): void {
    $author = User::factory()->create();
    $reviewer = User::factory()->create();
    $left = Fixture::published($author, $reviewer)->revision;
    $right = Fixture::published($author, $reviewer)->revision;
    $assessment = $left->assessment()->forceCreate([
        'status' => AssessmentStatus::InProgress,
        'reason' => 'Fictional progress evidence.',
        'assessed_by' => $reviewer->id,
        'assessed_at' => now(),
    ]);
    $assessment->evidence()->attach($left->sources->first()->id);
    expect($assessment->refresh()->status)->toBe(AssessmentStatus::InProgress)
        ->and($assessment->evidence->first()->is($left->sources->first()))->toBeTrue()
        ->and($left->deadline_type)->toBe(DeadlineType::None);
    expect(fn () => $assessment->evidence()->attach($right->sources->first()->id))->toThrow(QueryException::class);

    $subject = PromiseClassification::forceCreate([
        'kind' => ClassificationKind::Subject,
        'code' => 'fictional-infrastructure',
        'labels' => ['en' => 'Fictional infrastructure'],
    ]);
    $left->classifications()->attach($subject->id);
    expect($left->classifications->first()->is($subject))->toBeTrue();
});

it('keeps AI check data private and separate from human approval', function (): void {
    $input = PromiseContributionRevision::factory()->submitted()->create();
    $check = $input->reviewChecks()->forceCreate([
        'state' => ReviewCheckState::Completed,
        'relevance' => ReviewRelevance::Related,
        'context_version' => 3,
        'language_flags' => [['span' => 'Private sample', 'code' => 'review_required']],
        'policy_version' => 'fictional-v1',
        'checked_at' => now(),
    ]);
    expect($check->refresh()->relevance)->toBe(ReviewRelevance::Related)
        ->and($check->language_flags[0]['span'])->toBe('Private sample')
        ->and($check->toArray())->not->toHaveKey('language_flags')
        ->and($input->load('reviewChecks')->toArray())->not->toHaveKey('review_checks')
        ->and($input->decision)->toBeNull()
        ->and($input->contribution->status)->toBe(ContributionStatus::PendingReview);
});

it('uniquely persists summaries per approved public version and locale', function (): void {
    $reviewer = User::factory()->create();
    $first = Fixture::published(User::factory()->create(), $reviewer);
    $attributes = ['input_fingerprint' => hash('sha256', 'fictional input v1'), 'policy_version' => 'test-v1'];
    foreach (SummaryLocale::cases() as $locale) {
        $summary = $first->summaries()->forceCreate($attributes + ['language' => $locale->value]);
        expect($summary->refresh()->status)->toBe(SummaryStatus::Pending)
            ->and($summary->publicVersion->is($first))->toBeTrue()
            ->and($summary->toArray())->not->toHaveKey('input_fingerprint');
    }
    expect(fn () => $first->summaries()->forceCreate($attributes + ['language' => SummaryLocale::English->value]))
        ->toThrow(QueryException::class);
    $next = Fixture::advance($first->revision, 2, PublicationEvent::UpdatePublished, $reviewer);
    $new = $next->summaries()->forceCreate([
        'input_fingerprint' => hash('sha256', 'fictional input v2'),
        'policy_version' => 'test-v1',
        'language' => SummaryLocale::English->value,
    ]);
    expect($first->summaries()->count())->toBe(3)
        ->and($first->promise->latestPublicVersion->summaries->first()->is($new))->toBeTrue();
});
