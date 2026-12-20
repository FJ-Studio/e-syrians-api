<?php

declare(strict_types=1);

namespace App\Services\Promises;

use LogicException;
use App\Models\User;
use App\Models\Promises\Promise;
use Illuminate\Support\Facades\DB;
use App\Enums\Promises\SummaryStatus;
use App\Models\Promises\PromiseUpdate;
use App\Models\Promises\PromiseSummary;
use App\Enums\Promises\PublicationEvent;
use App\Enums\Promises\PublicationStatus;
use Illuminate\Database\Eloquent\Builder;
use App\Models\Promises\PromisePublicVersion;
use App\Exceptions\PromiseContributionConflict;
use App\Models\Promises\PromiseSummaryRefreshRequest;

final class PromiseTakedownService
{
    public function unpublishPromise(User $editor, string $uuid, int $expected, string $reason): PromisePublicVersion
    {
        $this->authorize($editor);

        return DB::transaction(function () use ($editor, $uuid, $expected, $reason): PromisePublicVersion {
            $promise = Promise::query()->where('uuid', $uuid)->lockForUpdate()->firstOrFail();
            $current = $this->requireCurrent($promise, $expected);
            $event = $this->record($current, $editor, PublicationEvent::PromiseUnpublished, $reason);

            if (! $promise->update(['publication_status' => PublicationStatus::Unpublished])) {
                throw new LogicException('The unpublished promise state was not saved.');
            }

            // Keep all editorial history and timeline rows, but nothing under this
            // parent is eligible for a public read or a summary refresh.
            $this->invalidateSummaries($current);

            return $event->setRelation('promise', $promise);
        }, attempts: 3);
    }

    public function unpublishUpdate(User $editor, string $uuid, int $expected, string $reason): PromisePublicVersion
    {
        $this->authorize($editor);

        return DB::transaction(function () use ($editor, $uuid, $expected, $reason): PromisePublicVersion {
            $promiseId = PromiseUpdate::query()->where('uuid', $uuid)->value('promise_id');
            abort_if($promiseId === null, 404);

            // Follow the same parent -> public head -> update order as approval.
            $promise = Promise::query()->lockForUpdate()->findOrFail($promiseId);
            $current = $this->requireCurrent($promise, $expected);
            $update = $promise->updates()->where('uuid', $uuid)->lockForUpdate()->firstOrFail();
            $open = $update->revisions()->whereNull('visible_until_version')->latest('version')->lockForUpdate()->first();

            if ($open === null || $open->getAttribute('visible_from_version') > $expected
                || $update->takedown()->lockForUpdate()->first() !== null) {
                throw new PromiseContributionConflict('promise_publication_conflict');
            }

            $event = $this->record($current, $editor, PublicationEvent::UpdateUnpublished, $reason, $update);
            if (! $open->update(['visible_until_version' => $event->getAttribute('version')])) {
                throw new LogicException('The taken-down timeline visibility window was not closed.');
            }

            $this->invalidateSummaries($current);
            $refresh = PromiseSummaryRefreshRequest::query()->create([
                'public_version_id' => $event->getKey(),
                'requested_at' => $event->getAttribute('published_at'),
            ]);
            if (! $refresh->exists) {
                throw new LogicException('The sanitized summary refresh request was not saved.');
            }

            return $event->setRelation('promise', $promise);
        }, attempts: 3);
    }

    private function authorize(User $editor): void
    {
        abort_unless($editor->hasRole('admin') && ! $editor->hasPendingDeletion(), 403);
    }

    private function requireCurrent(Promise $promise, int $expected): PromisePublicVersion
    {
        if ($promise->getAttribute('publication_status') !== PublicationStatus::Published) {
            throw new PromiseContributionConflict('promise_publication_conflict');
        }

        $current = $promise->publicVersions()->latest('version')->lockForUpdate()->first();
        if ($current === null || $current->getAttribute('version') !== $expected) {
            throw new PromiseContributionConflict('promise_publication_conflict');
        }

        return $current;
    }

    private function record(
        PromisePublicVersion $current,
        User $editor,
        PublicationEvent $event,
        string $reason,
        ?PromiseUpdate $update = null,
    ): PromisePublicVersion {
        $record = PromisePublicVersion::query()->create([
            'promise_id' => $current->getAttribute('promise_id'),
            'promise_revision_id' => $current->getAttribute('promise_revision_id'),
            'version' => $current->getAttribute('version') + 1,
            'event' => $event,
            'changed_by' => $editor->getKey(),
            'private_reason' => $reason,
            'takedown_update_id' => $update?->getKey(),
            'published_at' => now(),
        ]);
        if (! $record->exists) {
            throw new LogicException('The takedown audit was not saved.');
        }

        return $record;
    }

    private function invalidateSummaries(PromisePublicVersion $previousHead): void
    {
        // Reuse of an older summary isn't safe without dependency evidence.
        // Discard old generated text, not the original audited promise content.
        $previousVersions = static fn (Builder $versions) => $versions
            ->where('promise_id', $previousHead->getAttribute('promise_id'))
            ->where('version', '<=', $previousHead->getAttribute('version'));
        $now = now();

        PromiseSummary::query()->whereHas('publicVersion', $previousVersions)->update([
            'status' => SummaryStatus::Unavailable->value,
            'invalidated_at' => DB::raw('COALESCE(invalidated_at, CURRENT_TIMESTAMP)'),
            'text' => null,
        ]);
        PromiseSummaryRefreshRequest::query()->whereHas('publicVersion', $previousVersions)
            ->whereNull('cancelled_at')->update(['cancelled_at' => $now]);
    }
}
