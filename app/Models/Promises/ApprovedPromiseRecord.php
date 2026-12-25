<?php

declare(strict_types=1);

namespace App\Models\Promises;

use LogicException;
use App\Enums\Promises\ReviewOutcome;
use Illuminate\Database\Eloquent\Model;
use App\Enums\Promises\ContributionKind;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

abstract class ApprovedPromiseRecord extends Model
{
    protected $guarded = ['id'];

    /** @return BelongsTo<PromiseReviewDecision, $this> */
    public function approvedReview(): BelongsTo
    {
        return $this->belongsTo(PromiseReviewDecision::class, 'approved_review_id');
    }

    /** @param Builder<static> $query */
    protected function scopeHumanApproved(Builder $query): void
    {
        $query->whereHas('approvedReview', static fn (Builder $review) => $review
            ->where('outcome', ReviewOutcome::Approve->value)
            ->whereHas('revision', static fn (Builder $input) => $input->whereNotNull('submitted_at')));
    }

    /** @return list<ContributionKind> */
    abstract protected function reviewKinds(): array;

    /** @return list<string>|null Null allows editing directory records under a new review. */
    protected function mutableFields(): ?array
    {
        return null;
    }

    protected function assertReviewTarget(PromiseContribution $contribution): void
    {
    }

    protected static function booted(): void
    {
        static::saving(function (self $record): void {
            if ($record->exists) {
                $changes = array_diff(array_keys($record->getDirty()), ['updated_at']);
                $mutable = $record->mutableFields();
                if ($mutable !== null && array_diff($changes, $mutable) !== []) {
                    throw new LogicException('Published content must be changed through a new revision.');
                }
                if ($mutable === null && $changes !== [] && ! $record->isDirty('approved_review_id')) {
                    throw new LogicException('A directory edit requires a new approved review.');
                }
            }

            $review = $record->approvedReview()->with('revision.contribution')->first();
            $contribution = $review?->revision?->contribution;
            if ($review?->getAttribute('outcome') !== ReviewOutcome::Approve || $contribution === null
                || ! in_array($contribution->getAttribute('kind'), $record->reviewKinds(), true)) {
                throw new LogicException('This record requires a compatible approved review.');
            }

            $record->assertReviewTarget($contribution);
        });
    }
}
