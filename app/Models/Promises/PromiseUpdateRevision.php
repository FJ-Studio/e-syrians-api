<?php

declare(strict_types=1);

namespace App\Models\Promises;

use LogicException;
use App\Enums\Promises\ContributionKind;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PromiseUpdateRevision extends ApprovedPromiseRecord
{
    protected $hidden = ['id', 'promise_id', 'promise_update_id', 'approved_review_id', 'approvedReview'];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'source' => 'array',
            'visible_from_version' => 'integer',
            'visible_until_version' => 'integer',
            'published_at' => 'immutable_datetime',
        ];
    }

    protected function reviewKinds(): array
    {
        return [ContributionKind::TimelineUpdate];
    }

    /** @return BelongsTo<Promise, $this> */
    public function promise(): BelongsTo
    {
        return $this->belongsTo(Promise::class);
    }

    /** @return BelongsTo<PromiseUpdate, $this> */
    public function timelineUpdate(): BelongsTo
    {
        return $this->belongsTo(PromiseUpdate::class, 'promise_update_id');
    }

    /** @param Builder<self> $query */
    protected function scopePubliclyVisible(Builder $query): void
    {
        $query->whereIn('promise_update_id', PromiseUpdate::query()->publiclyVisible()->select('id'));
    }

    protected function assertReviewTarget(PromiseContribution $contribution): void
    {
        $updateTarget = $contribution->getAttribute('promise_update_id');
        if ((int) $contribution->getAttribute('promise_id') !== (int) $this->getAttribute('promise_id')
            || ($updateTarget !== null && (int) $updateTarget !== (int) $this->getAttribute('promise_update_id'))) {
            throw new LogicException('The approved contribution targets a different timeline.');
        }

        $until = $this->getAttribute('visible_until_version');
        if ($until !== null && $until <= $this->getAttribute('visible_from_version')) {
            throw new LogicException('A timeline revision must have a positive visibility window.');
        }
        if ($this->exists && $this->isDirty('visible_until_version') && $this->getRawOriginal('visible_until_version') !== null) {
            throw new LogicException('A closed visibility window cannot be changed.');
        }
    }

    protected function mutableFields(): array
    {
        return ['visible_until_version'];
    }
}
