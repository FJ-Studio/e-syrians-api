<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use App\Models\Promises\Promise;
use App\Models\Promises\PromiseUpdate;
use App\Enums\Promises\ContributionKind;
use App\Enums\Promises\PublicationEvent;
use App\Models\Promises\PromiseRevision;
use App\Enums\Promises\PublicationStatus;
use App\Enums\Promises\ContributionStatus;
use App\Models\Promises\PromiseInstitution;
use App\Models\Promises\PromiseContribution;
use App\Models\Promises\PromisePublicVersion;
use App\Models\Promises\PromiseReviewDecision;
use App\Models\Promises\PromiseUpdateRevision;
use App\Models\Promises\PromiseContributionRevision;

final class PromiseFoundationFixture
{
    public static function approve(PromiseContributionRevision $input, User $reviewer): PromiseReviewDecision
    {
        return PromiseReviewDecision::factory()->for($input, 'revision')->for($reviewer, 'reviewer')->create();
    }

    /** @param array{original_title?: string, original_text?: string, original_language?: string} $original */
    public static function published(User $author, User $reviewer, array $original = []): PromisePublicVersion
    {
        $promise = Promise::factory()->for($author, 'submitter')->create([
            'publication_status' => PublicationStatus::Published,
        ]);
        $input = PromiseContributionRevision::factory()->submitted()->create([
            'contribution_id' => PromiseContribution::factory()->for($author, 'submitter')->create([
                'status' => ContributionStatus::Approved,
            ])->id,
            'edited_by' => $author->id,
        ]);
        $review = self::approve($input, $reviewer);
        $revision = PromiseRevision::forceCreate($original + [
            'promise_id' => $promise->id,
            'approved_review_id' => $review->id,
            'version' => 1,
            'original_title' => 'Fictional demonstration centre',
            'original_text' => 'A fictional institution promises to equip a demonstration centre.',
            'original_language' => 'en',
            'published_at' => now(),
        ]);
        $revision->sources()->forceCreate([
            'url' => 'https://example.org/fictional-announcement',
            'publisher' => 'Fictional source',
            'language' => 'en',
            'captured_at' => now(),
        ]);
        $institution = PromiseInstitution::forceCreate([
            'approved_review_id' => $review->id,
            'name' => 'Fictional demonstration institution',
            'language' => 'en',
        ]);
        $revision->responsibilities()->forceCreate([
            'institution_id' => $institution->id,
            'attribution_snapshot' => ['institution_name' => 'Fictional demonstration institution', 'language' => 'en'],
        ]);

        return self::advance($revision, 1, PublicationEvent::PromisePublished, $reviewer);
    }

    public static function advance(PromiseRevision $revision, int $version, PublicationEvent $event, User $reviewer): PromisePublicVersion
    {
        return PromisePublicVersion::forceCreate([
            'promise_id' => $revision->getAttribute('promise_id'),
            'promise_revision_id' => $revision->id,
            'version' => $version,
            'event' => $event,
            'changed_by' => $reviewer->id,
            'published_at' => now(),
        ]);
    }

    public static function timelineUpdate(
        PromiseUpdate $update,
        PromisePublicVersion $publicVersion,
        User $author,
        User $reviewer,
        int $revisionVersion,
        string $body,
    ): PromiseUpdateRevision {
        $input = PromiseContributionRevision::factory()->submitted()->create([
            'contribution_id' => $update->promise->contributions()->forceCreate([
                'kind' => ContributionKind::TimelineUpdate,
                'status' => ContributionStatus::Approved,
                'promise_update_id' => $update->id,
                'submitted_by' => $author->id,
            ])->id,
            'payload' => ['body' => $body, 'original_language' => 'en'],
        ]);
        $review = self::approve($input, $reviewer);

        return $update->revisions()->forceCreate([
            'promise_id' => $update->getAttribute('promise_id'),
            'approved_review_id' => $review->id,
            'version' => $revisionVersion,
            'body' => $body,
            'original_language' => 'en',
            'visible_from_version' => $publicVersion->getAttribute('version'),
            'published_at' => now(),
        ]);
    }
}
