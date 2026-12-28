<?php

declare(strict_types=1);

namespace App\Services\Promises;

use LogicException;
use App\Models\User;
use App\Models\Promises\Promise;
use Illuminate\Support\Facades\DB;
use App\Enums\Promises\ContributionKind;
use App\Enums\Promises\ContributionEvent;
use App\Enums\Promises\PublicationStatus;
use App\Enums\Promises\ContributionStatus;
use App\Models\Promises\PromiseContribution;
use App\Exceptions\PromiseContributionConflict;
use App\Models\Promises\PromiseContributionEvent;
use App\Models\Promises\PromiseContributionRevision;
use App\Contracts\PromiseContributionServiceContract;

final readonly class PromiseContributionService implements PromiseContributionServiceContract
{
    public function __construct(
        private ContributionPayload $payloads,
        private PromiseDeadlinePolicy $deadlines,
        private PromiseAssessmentEvidence $assessmentEvidence,
    ) {
    }

    public function create(User $actor, ContributionKind $kind, array $input): PromiseContribution
    {
        if ($kind->isEditorialProposal()) {
            throw new LogicException('An editorial proposal must be staged against a published version.');
        }

        return DB::transaction(fn (): PromiseContribution => $this->createContribution($actor, $kind, $input));
    }

    public function createDirectoryProposal(User $actor, array $input): PromiseContribution
    {
        return $this->create($actor, $this->payloads->directoryKind($input), $input);
    }

    public function addTimelineUpdate(User $actor, string $promiseUuid, array $input): PromiseContribution
    {
        return DB::transaction(function () use ($actor, $promiseUuid, $input): PromiseContribution {
            // Serialize against publication changes on the target root.
            $promise = Promise::query()->where('uuid', $promiseUuid)->lockForUpdate()->first();
            $this->requirePublishedTarget($promise);
            return $this->createContribution($actor, ContributionKind::TimelineUpdate, $input, $promise);
        });
    }

    public function stageDeadlineRevision(User $actor, string $promiseUuid, int $expectedPublicVersion, array $input): PromiseContribution
    {
        return $this->stageEditorialProposal($actor, $promiseUuid, $expectedPublicVersion, ContributionKind::DeadlineRevision, $input);
    }

    public function stageAssessment(User $actor, string $promiseUuid, int $expectedPublicVersion, array $input): PromiseContribution
    {
        return $this->stageEditorialProposal($actor, $promiseUuid, $expectedPublicVersion, ContributionKind::Assessment, $input);
    }

    /** @param array<string, mixed> $input */
    private function stageEditorialProposal(
        User $actor,
        string $promiseUuid,
        int $expectedPublicVersion,
        ContributionKind $kind,
        array $input,
    ): PromiseContribution {
        abort_unless($actor->hasRole('admin') && ! $actor->hasPendingDeletion(), 403);

        return DB::transaction(function () use ($actor, $promiseUuid, $expectedPublicVersion, $kind, $input): PromiseContribution {
            $promise = Promise::query()->where('uuid', $promiseUuid)->lockForUpdate()->firstOrFail();
            $current = $promise->publicVersions()->latest('version')->lockForUpdate()->first();
            if ($promise->getAttribute('publication_status') !== PublicationStatus::Published
                || $current === null || $current->getAttribute('version') !== $expectedPublicVersion) {
                throw new PromiseContributionConflict('promise_publication_conflict');
            }

            $payload = $this->payloads->validate($kind, [...$input, 'base_public_version' => $expectedPublicVersion], complete: true);
            $revision = $current->revision()->sharedLock()->firstOrFail();
            match ($kind) {
                ContributionKind::DeadlineRevision => $this->deadlines->validateChange($revision, $payload),
                ContributionKind::Assessment => $this->assessmentEvidence->existing($revision, $payload['evidence_source_ids'] ?? []),
                default => throw new LogicException('Unsupported editorial proposal.'),
            };

            return $this->createVersionOne($actor, $kind, $payload, $promise, submit: true);
        }, attempts: 3);
    }

    public function edit(User $actor, string $uuid, int $expectedVersion, array $changes, bool $editorial = false): PromiseContribution
    {
        return DB::transaction(function () use ($actor, $uuid, $expectedVersion, $changes, $editorial): PromiseContribution {
            $contribution = $this->lockOwned($actor, $uuid, $editorial);
            $current = $this->requireVersion($contribution, $expectedVersion);
            $status = $contribution->getAttribute('status');
            $kind = $contribution->getAttribute('kind');
            if ($status === ContributionStatus::Rejected || $kind->isEditorialProposal()) {
                throw new PromiseContributionConflict('promise_invalid_review_transition');
            }

            $complete = in_array($status, [ContributionStatus::PendingReview, ContributionStatus::Approved], true);
            $previous = $current->getAttribute('payload');
            $payload = $this->payloads->validate($kind, array_replace($previous, $changes), $complete);
            if ($payload === $previous) {
                return $this->result($contribution, $current);
            }

            $revision = $contribution->revisions()->create([
                'version' => $expectedVersion + 1,
                'edited_by' => $actor->getKey(),
                'payload' => $payload,
            ]);
            $this->audit($actor, $revision, ContributionEvent::Edited);
            if ($complete) {
                $this->markSubmitted($actor, $contribution, $revision);
            }

            return $this->result($contribution, $revision);
        });
    }

    public function submit(User $actor, string $uuid, int $expectedVersion): PromiseContribution
    {
        return DB::transaction(function () use ($actor, $uuid, $expectedVersion): PromiseContribution {
            $contribution = $this->lockOwned($actor, $uuid);
            $revision = $this->requireVersion($contribution, $expectedVersion);
            if ($contribution->getAttribute('kind')->isEditorialProposal()
                || ! in_array($contribution->getAttribute('status'), [ContributionStatus::Draft, ContributionStatus::ChangesRequested], true)
                || $revision->getAttribute('submitted_at') !== null) {
                throw new PromiseContributionConflict('promise_invalid_review_transition');
            }

            $this->payloads->validate($contribution->getAttribute('kind'), $revision->getAttribute('payload'), complete: true);
            $this->markSubmitted($actor, $contribution, $revision);

            return $this->result($contribution, $revision);
        });
    }

    /** @param array<string, mixed> $input */
    private function createContribution(User $actor, ContributionKind $kind, array $input, ?Promise $promise = null): PromiseContribution
    {
        $timeline = $kind === ContributionKind::TimelineUpdate;
        $payload = $this->payloads->validate($kind, $input, complete: $timeline);

        return $this->createVersionOne($actor, $kind, $payload, $promise, submit: $timeline);
    }

    /** @param array<string, mixed> $payload */
    private function createVersionOne(User $actor, ContributionKind $kind, array $payload, ?Promise $promise, bool $submit): PromiseContribution
    {
        $contribution = PromiseContribution::query()->create([
            'kind' => $kind,
            'submitted_by' => $actor->getKey(),
            'promise_id' => $promise?->getKey(),
        ]);
        $revision = $contribution->revisions()->create([
            'version' => 1,
            'edited_by' => $actor->getKey(),
            'payload' => $payload,
        ]);

        $this->audit($actor, $revision, ContributionEvent::Created);
        if ($submit) {
            $this->markSubmitted($actor, $contribution, $revision);
        }

        return $this->result($contribution, $revision);
    }

    private function lockOwned(User $actor, string $uuid, bool $editorial = false): PromiseContribution
    {
        $query = PromiseContribution::query()->where('uuid', $uuid)->where('submitted_by', $actor->getKey());
        if ($editorial) {
            $query->where('kind', ContributionKind::Promise->value);
        }

        $contribution = $query->lockForUpdate()->first();
        abort_if($contribution === null, 404);

        // Existing private history stays readable, but no further timeline work
        // can be submitted after the promise is taken down.
        if ($contribution->getAttribute('kind') === ContributionKind::TimelineUpdate) {
            $this->requirePublishedTarget($contribution->promise()->lockForUpdate()->first());
        }

        return $contribution;
    }

    private function requirePublishedTarget(?Promise $promise): void
    {
        abort_unless($promise !== null
            && $promise->getAttribute('publication_status') === PublicationStatus::Published
            && $promise->latestPublicVersion()->exists(), 404);
    }

    private function requireVersion(PromiseContribution $contribution, int $expected): PromiseContributionRevision
    {
        // A locking read also observes any revision committed before the root lock
        // was acquired, even on MySQL's default REPEATABLE READ isolation.
        $current = $contribution->revisions()->latest('version')->lockForUpdate()->first();
        if ($current === null || $current->getAttribute('version') !== $expected) {
            throw new PromiseContributionConflict('promise_revision_conflict');
        }

        return $current;
    }

    private function markSubmitted(User $actor, PromiseContribution $contribution, PromiseContributionRevision $revision): void
    {
        if (! $revision->update(['submitted_at' => now()])
            || ! $contribution->update(['status' => ContributionStatus::PendingReview])) {
            throw new LogicException('The submitted contribution state was not saved.');
        }
        $this->audit($actor, $revision, ContributionEvent::Submitted);
    }

    private function audit(User $actor, PromiseContributionRevision $revision, ContributionEvent $event): void
    {
        $audit = PromiseContributionEvent::query()->create([
            'contribution_revision_id' => $revision->getKey(),
            'actor_id' => $actor->getKey(),
            'event' => $event,
            'recorded_at' => now(),
        ]);
        if (! $audit->exists) {
            throw new LogicException('The contribution audit event was not saved.');
        }
    }

    private function result(PromiseContribution $contribution, PromiseContributionRevision $revision): PromiseContribution
    {
        $contribution->setRelation('latestRevision', $revision);

        return $contribution->loadMissing(['submitter', 'promise', 'updateTarget', 'latestRevision.editor', 'latestRevision.decision']);
    }
}
