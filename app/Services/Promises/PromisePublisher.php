<?php

declare(strict_types=1);

namespace App\Services\Promises;

use LogicException;
use App\Models\Promises\Promise;
use Illuminate\Database\Eloquent\Model;
use App\Enums\Promises\ContributionKind;
use App\Enums\Promises\PublicationEvent;
use App\Models\Promises\PromiseRevision;
use App\Enums\Promises\PublicationStatus;
use App\Enums\Promises\ClassificationKind;
use App\Models\Promises\PromiseContribution;
use App\Models\Promises\PromisePublicVersion;
use App\Models\Promises\PromiseClassification;
use App\Models\Promises\PromiseReviewDecision;
use Illuminate\Validation\ValidationException;
use App\Exceptions\PromiseContributionConflict;
use App\Models\Promises\PromiseSummaryRefreshRequest;

final readonly class PromisePublisher
{
    public function __construct(private PromiseDirectoryPublisher $directory)
    {
    }

    /**
     * Publish only inside the review transaction, after the exact version is locked.
     *
     * @param array<string, mixed> $payload
     * @param array<string, string|null> $resolutions
     */
    public function publish(
        PromiseContribution $contribution,
        PromiseReviewDecision $review,
        array $payload,
        array $resolutions,
        ?PromiseReviewDecision $previous,
    ): void {
        match ($contribution->getAttribute('kind')) {
            ContributionKind::Promise => $this->publishPromise($contribution, $review, $payload, $resolutions, $previous),
            ContributionKind::TimelineUpdate => $this->publishUpdate($contribution, $review, $payload, $resolutions, $previous),
            default => $this->directory->publishStandalone($review, $payload, $resolutions, $previous),
        };
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string|null> $resolutions
     */
    private function publishPromise(
        PromiseContribution $contribution,
        PromiseReviewDecision $review,
        array $payload,
        array $resolutions,
        ?PromiseReviewDecision $previous,
    ): void {
        $published = $previous?->publishedPromiseRevision;
        $target = $contribution->getAttribute('promise_id') ?? $published?->getAttribute('promise_id');
        $current = null;

        if ($target === null) {
            $promise = Promise::query()->create(['submitted_by' => $contribution->getAttribute('submitted_by')]);
            $this->requireSaved($promise);
        } else {
            $promise = $this->lockPublishedPromise((int) $target);
            $current = $this->currentPublicVersion($promise);
            if ($published === null || $published->getKey() !== $current->getAttribute('promise_revision_id')) {
                throw new PromiseContributionConflict('promise_publication_conflict');
            }
        }

        $responsibilities = $this->directory->publishBundle($review, $payload, $resolutions, $previous);
        $revision = $promise->revisions()->create([
            'approved_review_id' => $review->getKey(),
            'version' => ($published?->getAttribute('version') ?? 0) + 1,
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
        foreach ($responsibilities as $responsibility) {
            $this->requireSaved($revision->responsibilities()->create($responsibility));
        }
        $this->applyClassifications($revision, $payload);

        $this->advance($promise, $revision, $current, $review, PublicationEvent::PromisePublished);
        if (! $promise->update(['publication_status' => PublicationStatus::Published])) {
            throw new LogicException('The promise publication state was not saved.');
        }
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
    ): PromisePublicVersion {
        $version = $promise->publicVersions()->create([
            'promise_revision_id' => $revision->getKey(),
            'version' => ($current?->getAttribute('version') ?? 0) + 1,
            'event' => $event,
            'changed_by' => $review->getAttribute('reviewed_by'),
            'private_reason' => $review->getAttribute('private_reason'),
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
