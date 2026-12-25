<?php

declare(strict_types=1);

namespace App\Models\Promises;

use LogicException;
use App\Enums\Promises\DeadlineType;
use App\Enums\Promises\ContributionKind;
use App\Services\Promises\PromiseDeadlinePeriod;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class PromiseRevision extends ApprovedPromiseRecord
{
    protected $hidden = ['id', 'promise_id', 'approved_review_id', 'approvedReview'];

    protected $attributes = ['deadline_type' => DeadlineType::None->value];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'statement_on' => 'immutable_date',
            'deadline_type' => DeadlineType::class,
            'deadline_start_on' => 'immutable_date',
            'deadline_end_on' => 'immutable_date',
            'deadline_details' => 'array',
            'published_at' => 'immutable_datetime',
        ];
    }

    protected function reviewKinds(): array
    {
        return [ContributionKind::Promise, ContributionKind::DeadlineRevision];
    }

    /** @return BelongsTo<Promise, $this> */
    public function promise(): BelongsTo
    {
        return $this->belongsTo(Promise::class);
    }

    /** @return HasMany<PromiseSource, $this> */
    public function sources(): HasMany
    {
        return $this->hasMany(PromiseSource::class);
    }

    /** @return HasMany<PromiseResponsibility, $this> */
    public function responsibilities(): HasMany
    {
        return $this->hasMany(PromiseResponsibility::class);
    }

    /** @return HasOne<PromiseAssessment, $this> */
    public function assessment(): HasOne
    {
        return $this->hasOne(PromiseAssessment::class);
    }

    /** @return HasOne<PromiseDeadlineChange, $this> */
    public function deadlineChange(): HasOne
    {
        return $this->hasOne(PromiseDeadlineChange::class, 'promise_revision_id');
    }

    /** @return BelongsToMany<PromiseClassification, $this> */
    public function classifications(): BelongsToMany
    {
        return $this->belongsToMany(PromiseClassification::class, 'promise_revision_classification');
    }

    /** @return HasMany<PromisePublicVersion, $this> */
    public function publicVersions(): HasMany
    {
        return $this->hasMany(PromisePublicVersion::class);
    }

    protected function assertReviewTarget(PromiseContribution $contribution): void
    {
        $target = $contribution->getAttribute('promise_id');
        if ($target !== null && (int) $target !== (int) $this->getAttribute('promise_id')) {
            throw new LogicException('The approved contribution targets a different promise.');
        }
    }

    protected function mutableFields(): array
    {
        return [];
    }

    public function deadlinePeriod(): ?PromiseDeadlinePeriod
    {
        $start = $this->getAttribute('deadline_start_on');
        $end = $this->getAttribute('deadline_end_on');

        return $start === null || $end === null ? null : new PromiseDeadlinePeriod($start->toDateString(), $end->toDateString());
    }

    protected static function booted(): void
    {
        parent::booted();

        static::creating(function (self $revision): void {
            $period = PromiseDeadlinePeriod::fromRecorded(
                $revision->getAttribute('deadline_type'),
                $revision->getAttribute('deadline_details')['value'] ?? null,
            );
            // These are civil DATE columns. Avoid the datetime cast adding a time
            // suffix on insert, so inclusive bounds work on SQLite and MySQL.
            $revision->setRawAttributes([
                ...$revision->getAttributes(),
                ...($period?->columns() ?? ['deadline_start_on' => null, 'deadline_end_on' => null]),
            ]);
        });
    }
}
