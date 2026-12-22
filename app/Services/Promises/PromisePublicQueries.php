<?php

declare(strict_types=1);

namespace App\Services\Promises;

use App\Models\Promises\Promise;
use App\Enums\Promises\DeadlineState;
use App\Enums\Promises\SummaryStatus;
use App\Models\Promises\PromiseSummary;
use App\Enums\Promises\AssessmentStatus;
use App\Enums\Promises\PublicationEvent;
use App\Models\Promises\PromiseOfficial;
use App\Models\Promises\PromiseRevision;
use Illuminate\Database\Eloquent\Builder;
use App\Enums\Promises\ClassificationKind;
use App\Models\Promises\PromiseInstitution;
use App\Models\Promises\PromisePublicVersion;
use App\Models\Promises\PromiseClassification;
use App\Models\Promises\PromiseUpdateRevision;
use App\Models\Promises\PromiseFormalAssessment;
use Illuminate\Database\Query\Builder as QueryBuilder;

final class PromisePublicQueries
{
    /** @return Builder<PromisePublicVersion> */
    public function heads(): Builder
    {
        return PromisePublicVersion::query()->select('promise_public_versions.*')->currentOnPublishedPromise()
            ->whereIn('promise_revision_id', PromiseRevision::query()->humanApproved()->select('id'))
            ->addSelect([
                'first_published_at' => self::firstPublication(),
                'latest_assessment_status' => self::assessment(),
                'timeline_count' => PromiseUpdateRevision::query()->publiclyVisible()->humanApproved()
                    ->whereColumn('promise_update_revisions.promise_id', 'promise_public_versions.promise_id')
                    ->whereColumn('visible_from_version', '<=', 'promise_public_versions.version')
                    ->where(static fn (Builder $q) => $q->whereNull('visible_until_version')
                        ->orWhereColumn('visible_until_version', '>', 'promise_public_versions.version'))
                    ->selectRaw('COUNT(*)'),
            ]);
    }

    /**
     * @param array<string, mixed> $filters
     * @return Builder<PromisePublicVersion>
     */
    public function listing(array $filters, string $today, bool $calendar = false): Builder
    {
        $query = $this->heads();
        if (isset($filters['q'])) {
            $pattern = self::searchPattern($filters['q']);
            $query->whereHas('revision', static fn (Builder $revision) => $revision->where(static fn (Builder $match) => $match
                ->whereRaw("LOWER(original_title) LIKE LOWER(?) ESCAPE '!'", [$pattern])
                ->orWhereRaw("LOWER(original_text) LIKE LOWER(?) ESCAPE '!'", [$pattern])));
        }
        foreach (['official_id' => PromiseOfficial::class, 'institution_id' => PromiseInstitution::class] as $field => $model) {
            if (isset($filters[$field])) {
                $ids = $model::query()->humanApproved()->where('uuid', strtolower($filters[$field]))->select('id');
                $query->whereHas('revision.responsibilities', static fn (Builder $responsibility) => $responsibility->whereIn($field, $ids));
            }
        }
        foreach (['subject_id' => ClassificationKind::Subject, 'area_id' => ClassificationKind::Area] as $field => $kind) {
            if (isset($filters[$field])) {
                $query->whereHas('revision.classifications', static fn (Builder $classification) => $classification
                    ->where('promise_classifications.uuid', strtolower($filters[$field]))->where('kind', $kind->value));
            }
        }
        if (isset($filters['assessment'])) {
            $assessment = self::assessment();
            $query->whereRaw('COALESCE(('.$assessment->toSql().'), ?) = ?', [
                ...$assessment->getBindings(), AssessmentStatus::NotAssessed->value, $filters['assessment'],
            ]);
        }
        $this->deadlineFilters($query, $filters, $today);
        $query->with(['promise:id,uuid', 'revision.responsibilities' => static fn ($parties) => $parties->withDirectoryNames()]);

        if ($calendar) {
            foreach (['deadline_start_on', 'deadline_end_on'] as $bound) {
                $query->orderBy(PromiseRevision::query()->select($bound)
                    ->whereColumn('promise_revisions.id', 'promise_public_versions.promise_revision_id'));
            }
        } else {
            $query->orderBy('first_published_at', ($filters['sort'] ?? 'newest') === 'oldest' ? 'asc' : 'desc');
        }

        return $query->orderBy(Promise::query()->select('uuid')->whereColumn('promises.id', 'promise_public_versions.promise_id'));
    }

    /**
     * @param Builder<PromisePublicVersion> $query
     * @param array<string, mixed> $filters
     */
    private function deadlineFilters(Builder $query, array $filters, string $today): void
    {
        $state = isset($filters['deadline_state']) ? DeadlineState::from($filters['deadline_state']) : null;
        $from = $filters['from'] ?? null;
        $to = $filters['to'] ?? null;
        if ($state === null && $from === null) {
            return;
        }

        $revisions = PromiseRevision::query()->select('id');
        if ($state === DeadlineState::Undated) {
            $revisions->where(static fn (Builder $revision) => $revision->whereNull('deadline_start_on')->orWhereNull('deadline_end_on'));
        } else {
            $revisions->whereNotNull('deadline_start_on')->whereNotNull('deadline_end_on');
        }
        if ($from !== null && $to !== null) {
            $revisions->where('deadline_start_on', '<=', $to)->where('deadline_end_on', '>=', $from);
        }
        match ($state) {
            DeadlineState::Upcoming => $revisions->where('deadline_start_on', '>', $today),
            DeadlineState::InWindow => $revisions->where('deadline_start_on', '<=', $today)->where('deadline_end_on', '>=', $today),
            DeadlineState::Overdue, DeadlineState::Past => $revisions->where('deadline_end_on', '<', $today),
            default => null,
        };
        $query->whereIn('promise_revision_id', $revisions);

        if ($state === DeadlineState::Overdue || $state === DeadlineState::Past) {
            $assessment = self::assessment();
            $operator = $state === DeadlineState::Past ? 'IN' : 'NOT IN';
            $query->whereRaw('COALESCE(('.$assessment->toSql().'), ?) '.$operator.' (?, ?)', [
                ...$assessment->getBindings(), AssessmentStatus::NotAssessed->value, ...PromiseDeadlinePeriod::CLOSED_ASSESSMENTS,
            ]);
        }
    }

    public function head(string $uuid): PromisePublicVersion
    {
        $head = $this->heads()->with('promise:id,uuid,submitted_by')
            ->whereHas('promise', static fn (Builder $promise) => $promise->where('uuid', strtolower($uuid)))
            ->first();
        abort_if($head === null, 404);

        return $head;
    }

    /** @return Builder<PromisePublicVersion> */
    public function history(PromisePublicVersion $head): Builder
    {
        return PromisePublicVersion::query()->publiclyVisible()
            ->where('promise_id', $head->getAttribute('promise_id'))
            ->where('version', '<=', $head->getAttribute('version'))
            ->whereIn('event', [
                PublicationEvent::PromisePublished->value,
                PublicationEvent::DeadlineCorrected->value,
                PublicationEvent::DeadlineExtended->value,
                PublicationEvent::AssessmentPublished->value,
            ])
            ->whereIn('promise_revision_id', PromiseRevision::query()->humanApproved()->select('id'))
            ->latest('version');
    }

    public function summary(PromisePublicVersion $head, string $locale): ?PromiseSummary
    {
        // An additive update can leave an older summary usable. A replacement
        // cannot if the older summary could include the superseded wording.
        return PromiseSummary::query()->publiclyDisplayable()->where('language', $locale)
            ->whereIn('public_version_id', PromisePublicVersion::query()
                ->where('promise_id', $head->getAttribute('promise_id'))
                ->where('version', '<=', $head->getAttribute('version'))
                ->whereNotExists(static fn (QueryBuilder $restated) => $restated->selectRaw('1')->from('promise_update_revisions')
                    ->whereColumn('promise_update_revisions.promise_id', 'promise_public_versions.promise_id')
                    ->whereColumn('visible_from_version', '<=', 'promise_public_versions.version')
                    ->whereColumn('visible_until_version', '>', 'promise_public_versions.version')
                    ->where('visible_until_version', '<=', $head->getAttribute('version')))
                ->select('id'))
            ->with('publicVersion:id,version')->latest('public_version_id')->first();
    }

    public function summaryState(PromisePublicVersion $head, string $locale): SummaryStatus
    {
        $status = $head->summaries()->where('language', $locale)->whereNull('invalidated_at')
            ->first(['status'])?->getAttribute('status');

        return match ($status) {
            SummaryStatus::Pending, SummaryStatus::Failed => $status,
            default => SummaryStatus::Unavailable,
        };
    }

    /** @return Builder<PromiseClassification> */
    public function classifications(ClassificationKind $kind): Builder
    {
        return PromiseClassification::query()->where('kind', $kind->value)->oldest('code')->orderBy('uuid');
    }

    public static function searchPattern(string $text): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text).'%';
    }

    /** @return Builder<PromiseFormalAssessment> */
    private static function assessment(): Builder
    {
        return PromiseFormalAssessment::query()->select('promise_formal_assessments.status')->humanApproved()
            ->join('promise_public_versions as assessed_version', 'assessed_version.id', '=', 'promise_formal_assessments.public_version_id')
            ->whereColumn('promise_formal_assessments.promise_revision_id', 'promise_public_versions.promise_revision_id')
            ->whereColumn('assessed_version.promise_id', 'promise_public_versions.promise_id')
            ->whereColumn('assessed_version.version', '<=', 'promise_public_versions.version')
            ->latest('assessed_version.version')->limit(1);
    }

    /** @return Builder<PromisePublicVersion> */
    private static function firstPublication(): Builder
    {
        return PromisePublicVersion::query()->from('promise_public_versions as first_version')
            ->select('first_version.published_at')
            ->whereColumn('first_version.promise_id', 'promise_public_versions.promise_id')
            ->where('first_version.event', PublicationEvent::PromisePublished->value)
            ->oldest('first_version.version')->limit(1);
    }
}
