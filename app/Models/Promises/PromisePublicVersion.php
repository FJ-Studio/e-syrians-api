<?php

declare(strict_types=1);

namespace App\Models\Promises;

use LogicException;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use App\Enums\Promises\AssessmentStatus;
use App\Enums\Promises\PublicationEvent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder as QueryBuilder;

class PromisePublicVersion extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['id', 'promise_id', 'promise_revision_id', 'changed_by', 'actor', 'private_reason', 'takedown_update_id', 'takenDownUpdate'];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'event' => PublicationEvent::class,
            'published_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Promise, $this> */
    public function promise(): BelongsTo
    {
        return $this->belongsTo(Promise::class);
    }

    /** @return BelongsTo<PromiseRevision, $this> */
    public function revision(): BelongsTo
    {
        return $this->belongsTo(PromiseRevision::class, 'promise_revision_id');
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }

    /** @return HasMany<PromiseSummary, $this> */
    public function summaries(): HasMany
    {
        return $this->hasMany(PromiseSummary::class, 'public_version_id');
    }

    /** @return HasOne<PromiseSummaryRefreshRequest, $this> */
    public function summaryRefreshRequest(): HasOne
    {
        return $this->hasOne(PromiseSummaryRefreshRequest::class, 'public_version_id');
    }

    /** @return BelongsTo<PromiseUpdate, $this> */
    public function takenDownUpdate(): BelongsTo
    {
        return $this->belongsTo(PromiseUpdate::class, 'takedown_update_id');
    }

    /** @return HasOne<PromiseFormalAssessment, $this> */
    public function formalAssessment(): HasOne
    {
        return $this->hasOne(PromiseFormalAssessment::class, 'public_version_id');
    }

    /**
     * The latest verdict known at this public snapshot, only for its own
     * promise revision. Timeline-only changes can retain an assessment;
     * revising the promise or its deadline requires a new assessment.
     *
     * @return Builder<PromiseFormalAssessment>
     */
    public function assessmentAsOf(): Builder
    {
        return PromiseFormalAssessment::query()
            ->where('promise_revision_id', $this->getAttribute('promise_revision_id'))
            ->whereIn('public_version_id', self::query()->publiclyVisible()
                ->where('promise_id', $this->getAttribute('promise_id'))
                ->where('version', '<=', $this->getAttribute('version'))->select('id'))
            ->latest('public_version_id');
    }

    public function assessmentStatus(): AssessmentStatus
    {
        return $this->assessmentAsOf()->first()?->getAttribute('status') ?? AssessmentStatus::NotAssessed;
    }

    /** @param Builder<self> $query */
    protected function scopePubliclyVisible(Builder $query): void
    {
        $query->whereIn('promise_id', Promise::query()->publiclyVisible()->select('id'))
            ->where('event', '!=', PublicationEvent::PromiseUnpublished->value);
    }

    /** @param Builder<self> $query */
    protected function scopeCurrentOnPublishedPromise(Builder $query): void
    {
        $query->publiclyVisible()->whereNotExists(static fn (QueryBuilder $later) => self::laterVersions($later));
    }

    /** @param Builder<self> $query */
    protected function scopeSafeForSummary(Builder $query): void
    {
        $query->publiclyVisible()->whereNotExists(static fn (QueryBuilder $later) => self::laterVersions($later)
            ->where(static fn (QueryBuilder $changes) => $changes
                ->whereColumn('later_version.promise_revision_id', '!=', 'promise_public_versions.promise_revision_id')
                ->orWhereIn('later_version.event', [
                    PublicationEvent::PromiseUnpublished->value,
                    PublicationEvent::UpdateUnpublished->value,
                    PublicationEvent::AssessmentPublished->value,
                ])));
    }

    private static function laterVersions(QueryBuilder $query): QueryBuilder
    {
        return $query->selectRaw('1')->from('promise_public_versions as later_version')
            ->whereColumn('later_version.promise_id', 'promise_public_versions.promise_id')
            ->whereColumn('later_version.version', '>', 'promise_public_versions.version');
    }

    /** @return Builder<PromiseUpdateRevision> */
    public function timeline(): Builder
    {
        return $this->timelineForAudit()->publiclyVisible();
    }

    /**
     * Historical intervals without the current takedown filters. Never use this
     * query for a public response or summary input.
     *
     * @return Builder<PromiseUpdateRevision>
     */
    public function timelineForAudit(): Builder
    {
        $version = $this->getAttribute('version');

        return PromiseUpdateRevision::query()
            ->where('promise_id', $this->getAttribute('promise_id'))
            ->where('visible_from_version', '<=', $version)
            ->where(fn (Builder $query) => $query->whereNull('visible_until_version')->orWhere('visible_until_version', '>', $version))
            ->oldest('published_at')->orderBy('id');
    }

    protected static function booted(): void
    {
        static::creating(function (self $version): void {
            if (($version->getAttribute('event') === PublicationEvent::UpdateUnpublished)
                !== ($version->getAttribute('takedown_update_id') !== null)) {
                throw new LogicException('An update takedown must identify exactly one timeline update.');
            }
        });
        static::updating(fn () => throw new LogicException('Public content versions are immutable.'));
    }
}
