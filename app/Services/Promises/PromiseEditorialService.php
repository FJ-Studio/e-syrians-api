<?php

declare(strict_types=1);

namespace App\Services\Promises;

use LogicException;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use App\Enums\Promises\ReviewOutcome;
use App\Enums\Promises\ContributionStatus;
use App\Models\Promises\PromiseContribution;
use App\Exceptions\PromiseContributionConflict;
use App\Contracts\PromiseEditorialServiceContract;

final readonly class PromiseEditorialService implements PromiseEditorialServiceContract
{
    public function __construct(private ContributionPayload $payloads, private PromisePublisher $publisher)
    {
    }

    public function decide(
        User $editor,
        string $uuid,
        int $expectedVersion,
        ReviewOutcome $outcome,
        ?string $reason,
        array $resolutions,
        array $names = [],
    ): PromiseContribution {
        abort_unless($editor->hasRole('admin') && ! $editor->hasPendingDeletion(), 403);

        return DB::transaction(function () use ($editor, $uuid, $expectedVersion, $outcome, $reason, $resolutions, $names): PromiseContribution {
            // Authors use the same contribution-row lock when editing or submitting.
            $contribution = PromiseContribution::query()->where('uuid', $uuid)->lockForUpdate()->first();
            abort_if($contribution === null, 404);

            $revision = $contribution->revisions()->latest('version')->lockForUpdate()->first();
            if ($revision === null || $revision->getAttribute('version') !== $expectedVersion) {
                throw new PromiseContributionConflict('promise_revision_conflict');
            }
            if ($contribution->getAttribute('status') !== ContributionStatus::PendingReview
                || $revision->getAttribute('submitted_at') === null
                || $revision->decision()->lockForUpdate()->first() !== null) {
                throw new PromiseContributionConflict('promise_invalid_review_transition');
            }

            $previous = null;
            $payload = [];
            if ($outcome === ReviewOutcome::Approve) {
                $previous = $contribution->revisions()
                    ->whereHas('decision', fn ($query) => $query->where('outcome', ReviewOutcome::Approve->value))
                    ->latest('version')->first()?->decision;

                $payload = $this->payloads->validate(
                    $contribution->getAttribute('kind'),
                    $revision->getAttribute('payload'),
                    complete: true,
                );
            }

            // The decision is the immutable editorial audit for this exact submission.
            $review = $revision->decision()->create([
                'reviewed_by' => $editor->getKey(),
                'outcome' => $outcome,
                'private_reason' => $reason,
                'decided_at' => now(),
            ]);
            if (! $review->exists) {
                throw new LogicException('The editorial decision was not saved.');
            }

            if ($outcome === ReviewOutcome::Approve) {
                $this->publisher->publish($contribution, $review, $payload, $resolutions, $previous, $names);
            }

            $status = match ($outcome) {
                ReviewOutcome::Approve => ContributionStatus::Approved,
                ReviewOutcome::Reject => ContributionStatus::Rejected,
                ReviewOutcome::RequestChanges => ContributionStatus::ChangesRequested,
            };
            if (! $contribution->update(['status' => $status])) {
                throw new LogicException('The contribution review state was not saved.');
            }

            $revision->setRelation('decision', $review);
            $contribution->setRelation('latestRevision', $revision);

            return $contribution->loadMissing([
                'submitter', 'promise', 'updateTarget', 'latestRevision.editor',
                'latestRevision.decision.publishedPromiseRevision.promise',
                'latestRevision.decision.publishedUpdateRevision.timelineUpdate',
                'latestRevision.decision.directoryMap',
            ]);
        }, attempts: 3);
    }
}
