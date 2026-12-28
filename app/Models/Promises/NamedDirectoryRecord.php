<?php

declare(strict_types=1);

namespace App\Models\Promises;

use LogicException;
use App\Enums\Promises\ReviewOutcome;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

abstract class NamedDirectoryRecord extends ApprovedPromiseRecord
{
    public const array NAME_LOCALES = ['ar', 'en', 'ku'];
    public const string PUBLIC_COLUMNS = 'id,uuid,name,language,name_translations';

    protected function casts(): array
    {
        return ['name_translations' => 'array', 'names_review_id' => 'integer'];
    }

    /** @return BelongsTo<PromiseReviewDecision, $this> */
    public function namesReview(): BelongsTo
    {
        return $this->belongsTo(PromiseReviewDecision::class, 'names_review_id');
    }

    /** @return array<string, string> */
    public function translations(): array
    {
        return $this->getAttribute('name_translations') ?? [];
    }

    /** @param Builder<static> $query */
    protected function scopeMatchingName(Builder $query, string $pattern): void
    {
        $grammar = $query->getQuery()->getGrammar();
        $query->where(static function (Builder $names) use ($grammar, $pattern): void {
            $names->whereRaw("LOWER(name) LIKE LOWER(?) ESCAPE '!'", [$pattern]);
            foreach (self::NAME_LOCALES as $locale) {
                $column = $grammar->wrap('name_translations->'.$locale);
                $names->orWhereRaw("LOWER($column) LIKE LOWER(?) ESCAPE '!'", [$pattern]);
            }
        });
    }

    protected function mutableFields(): array
    {
        return ['name_translations', 'names_review_id'];
    }

    protected static function booted(): void
    {
        parent::booted();

        static::saving(static function (self $entry): void {
            if (! $entry->isDirty(['name_translations', 'names_review_id'])) {
                return;
            }
            $review = $entry->namesReview()->with('revision.contribution')->first();
            $revision = $review?->revision;
            if (! $entry->isDirty('names_review_id') || $review?->getAttribute('outcome') !== ReviewOutcome::Approve
                || $revision?->getAttribute('submitted_at') === null || $revision->contribution === null
                || ! in_array($revision->contribution->getAttribute('kind'), $entry->reviewKinds(), true)) {
                throw new LogicException('Directory translations require a new compatible approved review.');
            }
        });
    }
}
