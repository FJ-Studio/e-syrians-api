<?php

declare(strict_types=1);

namespace App\Services\Promises;

use LogicException;
use App\Models\Promises\Promise;
use App\Models\Promises\PromiseSource;
use Illuminate\Database\Eloquent\Model;
use App\Enums\Promises\AssessmentStatus;
use App\Enums\Promises\ContributionKind;
use App\Enums\Promises\PublicationEvent;
use App\Models\Promises\PromiseRevision;
use App\Enums\Promises\PublicationStatus;
use App\Enums\Promises\ClassificationKind;
use App\Enums\Promises\DeadlineChangeKind;
use App\Models\Promises\PromiseContribution;
use App\Models\Promises\PromisePublicVersion;
use App\Models\Promises\PromiseClassification;
use App\Models\Promises\PromiseReviewDecision;
use Illuminate\Validation\ValidationException;
use App\Exceptions\PromiseContributionConflict;
use App\Models\Promises\PromiseSummaryRefreshRequest;

final readonly class PromisePublisher
{
    public function __construct(
        private PromiseDirectoryPublisher $directory,
        private PromiseDeadlinePolicy $deadlines,
        private PromiseSummaryInvalidation $summaryInvalidation,
        private PromiseAssessmentEvidence $assessmentEvidence,
    ) {
    }

    /**
     * Publish only inside the review transaction, after the exact version is locked.
     *
     * @param array<string, mixed> $payload
     * @param array<string, string|null> $resolutions
     * @param array<string, array<string, string>> $names
     */
    public function publish(
        PromiseContribution $contribution,
        PromiseReviewDecision $review,
        array $payload,
        array $resolutions,
        ?PromiseReviewDecision $previous,
        array $names = [],
    ): void {
        $kind = $contribution->getAttribute('kind');
        if ($names !== [] && ! in_array($kind, [ContributionKind::Promise, ContributionKind::Official, ContributionKind::Institution], true)) {
            throw ValidationException::withMessages(['directory_names' => 'This contribution does not propose official or institution names.']);
        }

        match ($kind) {
            ContributionKind::Promise => $this->publishPromise($contribution, $review, $payload, $resolutions, $previous, $names),
            ContributionKind::TimelineUpdate => $this->publishUpdate($contribution, $review, $payload, $resolutions, $previous),
            ContributionKind::DeadlineRevision => $this->publishDeadlineRevision($contribution, $review, $payload, $resolutions),
            ContributionKind::Assessment => $this->publishAssessment($contribution, $review, $payload, $resolutions),
            default => $this->directory->publishStandalone($review, $payload, $resolutions, $previous, $names),
        };
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string|null> $resolutions
     * @param array<string, array<string, string>> $names
     */
    private function publishPromise(
        PromiseContribution $contribution,
        PromiseReviewDecision $review,
        array $payload,
        array $resolutions,
        ?PromiseReviewDecision $previous,
        array $names,
    ): void {
        $published = $previous?->publishedPromiseRevision;
        $target = $contribution->getAttribute('promise_id') ?? $published?->getAttribute('promise_id');
        $current = null;
        $currentRevision = null;

        if ($target === null) {
            $promise = Promise::query()->create(['submitted_by' => $contribution->getAttribute('submitted_by')]);
            $this->requireSaved($promise);
        } else {
            $promise = $this->lockPublishedPromise((int) $target);
            $current = $this->currentPublicVersion($promise);
            $currentRevision = $current->revision()->sharedLock()->firstOrFail();
            $bodyBase = $currentRevision->deadlineChange?->getAttribute('content_base_revision_id') ?? $currentRevision->getKey();
            if ($published === null || $published->getKey() !== $bodyBase) {
                throw new PromiseContributionConflict('promise_publication_conflict');
            }
            if (! $this->deadlines->matches($currentRevision, $payload['deadline'])) {
                throw new PromiseContributionConflict('promise_deadline_review_required');
            }
        }

        $responsibilities = $this->directory->publishBundle($review, $payload, $resolutions, $previous, $names);
        $revision = $promise->revisions()->create([
            'approved_review_id' => $review->getKey(),
            'version' => ($currentRevision?->getAttribute('version') ?? 0) + 1,
            'original_title' => $payload['original_title'],
            'original_text' => $payload['original_text'],
            'original_language' => $payload['original_language'],
            'statement_on' => $payload['statement_on'] ?? null,
            'deadline_type' => $payload['deadline']['type'],
            'deadline_details' => $payload['deadline'],
            'published_at' => $review->getAttribute('decided_at'),
        ]);
        $this->requireSaved($revision);

        foreach ($payload['sources'] as $source) {
            $this->requireSaved($revision->sources()->create($this->source($source, $review, 'language')));
        }
        // A body edit cannot discard the separately approved deadline evidence.
        $deadlineEvidence = $currentRevision?->sources()->where('is_deadline_evidence', true)->first();
        if ($deadlineEvidence !== null) {
            $this->copySource($deadlineEvidence, $revision);
        }
        foreach ($responsibilities as $responsibility) {
            $this->requireSaved($revision->responsibilities()->create($responsibility));
        }
        $this->applyClassifications($revision, $payload);

        $this->advance($promise, $revision, $current, $review, PublicationEvent::PromisePublished);
        if ($current !== null) {
            // A new body revision can invalidate a previous formal assessment
            // and any summary based on it.
            $this->summaryInvalidation->through($current);
        }
        if (! $promise->update(['publication_status' => PublicationStatus::Published])) {
            throw new LogicException('The promise publication state was not saved.');
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string|null> $resolutions
     */
    private function publishDeadlineRevision(
        PromiseContribution $contribution,
        PromiseReviewDecision $review,
        array $payload,
        array $resolutions,
    ): void {
        if ($resolutions !== []) {
            throw ValidationException::withMessages(['directory_resolutions' => 'A deadline revision does not change the directory.']);
        }
        $promise = $this->lockPublishedPromise((int) $contribution->getAttribute('promise_id'));
        $current = $this->currentPublicVersion($promise);
        if ($current->getAttribute('version') !== (int) $payload['base_public_version']) {
            throw new PromiseContributionConflict('promise_publication_conflict');
        }

        $base = $current->revision()->sharedLock()->firstOrFail();
        $this->deadlines->validateChange($base, $payload);
        $kind = DeadlineChangeKind::from($payload['kind']);
        $revision = $promise->revisions()->create([
            'approved_review_id' => $review->getKey(),
            'version' => $base->getAttribute('version') + 1,
            'original_title' => $base->getAttribute('original_title'),
            'original_text' => $base->getAttribute('original_text'),
            'original_language' => $base->getAttribute('original_language'),
            'statement_on' => $base->getAttribute('statement_on'),
            'deadline_type' => $payload['deadline']['type'],
            'deadline_details' => $payload['deadline'],
            'published_at' => $review->getAttribute('decided_at'),
        ]);
        $this->requireSaved($revision);
        foreach ($base->sources()->where('is_deadline_evidence', false)->get() as $source) {
            $this->copySource($source, $revision);
        }
        foreach ($base->responsibilities()->get() as $responsibility) {
            $copy = $responsibility->replicate(['promise_revision_id']);
            $revision->responsibilities()->save($copy);
            $this->requireSaved($copy);
        }
        $revision->classifications()->attach($base->classifications()->pluck('promise_classifications.id')->all());

        $evidence = $revision->sources()->create([
            ...$this->source($payload['source'], $review, 'language'),
            'is_deadline_evidence' => true,
        ]);
        $this->requireSaved($evidence);
        $change = $revision->deadlineChange()->create([
            'base_public_version_id' => $current->getKey(),
            'content_base_revision_id' => $base->deadlineChange?->getAttribute('content_base_revision_id') ?? $base->getKey(),
            'kind' => $kind,
            'announced_on' => $payload['announced_on'] ?? null,
            'evidence_source_id' => $evidence->getKey(),
        ]);
        $this->requireSaved($change);

        $this->advance(
            $promise,
            $revision,
            $current,
            $review,
            $kind === DeadlineChangeKind::Correction ? PublicationEvent::DeadlineCorrected : PublicationEvent::DeadlineExtended,
            $payload['reason'],
        );
        $this->summaryInvalidation->through($current);
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string|null> $resolutions
     */
    private function publishAssessment(
        PromiseContribution $contribution,
        PromiseReviewDecision $review,
        array $payload,
        array $resolutions,
    ): void {
        if ($resolutions !== []) {
            throw ValidationException::withMessages(['directory_resolutions' => 'An assessment does not change the directory.']);
        }
        $promise = $this->lockPublishedPromise((int) $contribution->getAttribute('promise_id'));
        $current = $this->currentPublicVersion($promise);
        if ($current->getAttribute('version') !== (int) $payload['base_public_version']) {
            throw new PromiseContributionConflict('promise_publication_conflict');
        }
        $revision = $current->revision()->sharedLock()->firstOrFail();
        $existing = $this->assessmentEvidence->existing($revision, $payload['evidence_source_ids'] ?? []);
        $version = $this->advance($promise, $revision, $current, $review, PublicationEvent::AssessmentPublished);
        $assessment = $version->formalAssessment()->create([
            'promise_revision_id' => $revision->getKey(),
            'base_public_version_id' => $current->getKey(),
            'approved_review_id' => $review->getKey(),
            'assessed_by' => $review->getAttribute('reviewed_by'),
            'status' => AssessmentStatus::from($payload['status']),
            'rationale' => $payload['rationale'],
            'assessed_at' => $review->getAttribute('decided_at'),
        ]);
        $this->requireSaved($assessment);

        $position = 0;
        foreach ($existing as $source) {
            $this->requireSaved($assessment->evidence()->create([
                ...$source->only(['url', 'publisher', 'language', 'excerpt', 'video_offset_seconds', 'published_on', 'captured_at']),
                'promise_revision_id' => $revision->getKey(),
                'promise_source_id' => $source->getKey(),
                'position' => ++$position,
            ]));
        }
        foreach ($payload['new_sources'] ?? [] as $source) {
            $this->requireSaved($assessment->evidence()->create([
                ...$this->source($source, $review, 'language'),
                'promise_revision_id' => $revision->getKey(),
                'position' => ++$position,
            ]));
        }

        $this->summaryInvalidation->through($current);
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string|null> $resolutions
     */
    private function publishUpdate(
        PromiseContribution $contribution,
        PromiseReviewDecision $review,
        array $payload,
        array $resolutions,
        ?PromiseReviewDecision $previous,
    ): void {
        if ($resolutions !== []) {
            throw ValidationException::withMessages(['directory_resolutions' => 'A text update does not contain directory proposals.']);
        }

        $promise = $this->lockPublishedPromise((int) $contribution->getAttribute('promise_id'));
        $current = $this->currentPublicVersion($promise);
        $published = $previous?->publishedUpdateRevision;
        $target = $contribution->getAttribute('promise_update_id') ?? $published?->getAttribute('promise_update_id');
        $openRevision = null;

        if ($target === null) {
            $update = $promise->updates()->create(['submitted_by' => $contribution->getAttribute('submitted_by')]);
            $this->requireSaved($update);
        } else {
            $update = $promise->updates()->whereKey($target)->lockForUpdate()->first();
            $openRevision = $update?->revisions()->whereNull('visible_until_version')->latest('version')->lockForUpdate()->first();
            if ($update === null || $published === null || $openRevision === null || $published->getKey() !== $openRevision->getKey()
                || $update->takedown()->lockForUpdate()->first() !== null) {
                throw new PromiseContributionConflict('promise_publication_conflict');
            }
        }

        $version = $this->advance($promise, $current->revision()->sharedLock()->firstOrFail(), $current, $review, PublicationEvent::UpdatePublished);
        if ($openRevision !== null && ! $openRevision->update(['visible_until_version' => $version->getAttribute('version')])) {
            throw new LogicException('The previous timeline visibility window was not closed.');
        }

        $revision = $update->revisions()->create([
            'promise_id' => $promise->getKey(),
            'approved_review_id' => $review->getKey(),
            'version' => ($published?->getAttribute('version') ?? 0) + 1,
            'body' => $payload['body'],
            'original_language' => $payload['original_language'],
            'source' => isset($payload['source']) ? $this->source($payload['source'], $review, 'source_language') : null,
            'visible_from_version' => $version->getAttribute('version'),
            'published_at' => $review->getAttribute('decided_at'),
        ]);
        $this->requireSaved($revision);
    }

    private function lockPublishedPromise(int $id): Promise
    {
        $promise = Promise::query()->lockForUpdate()->find($id);
        if ($promise === null || $promise->getAttribute('publication_status') !== PublicationStatus::Published) {
            throw new PromiseContributionConflict('promise_publication_conflict');
        }

        return $promise;
    }

    private function copySource(PromiseSource $source, PromiseRevision $revision): void
    {
        $copy = $source->replicate(['uuid', 'promise_revision_id']);
        $revision->sources()->save($copy);
        $this->requireSaved($copy);
    }

    private function currentPublicVersion(Promise $promise): PromisePublicVersion
    {
        // A locking read sees the version committed by the previous publisher even
        // if an earlier read established a snapshot in MySQL.
        $version = $promise->publicVersions()->latest('version')->lockForUpdate()->first();
        if ($version === null) {
            throw new PromiseContributionConflict('promise_publication_conflict');
        }

        return $version;
    }

    private function advance(
        Promise $promise,
        PromiseRevision $revision,
        ?PromisePublicVersion $current,
        PromiseReviewDecision $review,
        PublicationEvent $event,
        ?string $privateReason = null,
    ): PromisePublicVersion {
        $version = $promise->publicVersions()->create([
            'promise_revision_id' => $revision->getKey(),
            'version' => ($current?->getAttribute('version') ?? 0) + 1,
            'event' => $event,
            'changed_by' => $review->getAttribute('reviewed_by'),
            'private_reason' => $privateReason ?? $review->getAttribute('private_reason'),
            'published_at' => $review->getAttribute('decided_at'),
        ]);
        $this->requireSaved($version);

        $request = PromiseSummaryRefreshRequest::query()->create([
            'public_version_id' => $version->getKey(),
            'requested_at' => $review->getAttribute('decided_at'),
        ]);
        $this->requireSaved($request);

        return $version;
    }

    /**
     * @param array<string, mixed> $source
     * @return array<string, mixed>
     */
    private function source(array $source, PromiseReviewDecision $review, string $languageField): array
    {
        return [
            'url' => $source['url'],
            'publisher' => $source['publisher'],
            $languageField => $source['source_language'],
            'excerpt' => $source['excerpt'] ?? null,
            'video_offset_seconds' => $source['video_offset_seconds'] ?? null,
            'published_on' => $source['published_on'] ?? null,
            'captured_at' => $review->getAttribute('decided_at')->toISOString(),
        ];
    }

    /** @param array<string, mixed> $payload */
    private function applyClassifications(PromiseRevision $revision, array $payload): void
    {
        foreach (['subject_ids' => ClassificationKind::Subject, 'area_ids' => ClassificationKind::Area] as $field => $kind) {
            $uuids = $payload[$field] ?? [];
            if ($uuids === []) {
                continue;
            }

            $ids = PromiseClassification::query()->where('kind', $kind->value)->whereIn('uuid', $uuids)->sharedLock()->pluck('id');
            if ($ids->count() !== count($uuids)) {
                throw ValidationException::withMessages([$field => 'A classification is no longer available.']);
            }
            $revision->classifications()->attach($ids->all());
        }
    }

    private function requireSaved(Model $model): void
    {
        if (! $model->exists) {
            throw new LogicException('An approved publication record was not saved.');
        }
    }
}
