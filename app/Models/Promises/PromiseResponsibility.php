<?php

declare(strict_types=1);

namespace App\Models\Promises;

use LogicException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PromiseResponsibility extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['id', 'promise_revision_id', 'official_id', 'institution_id', 'office_term_id'];

    protected function casts(): array
    {
        return [
            'attribution_snapshot' => 'array',
        ];
    }

    /** @return BelongsTo<PromiseRevision, $this> */
    public function revision(): BelongsTo
    {
        return $this->belongsTo(PromiseRevision::class, 'promise_revision_id');
    }

    /** @return BelongsTo<PromiseOfficial, $this> */
    public function official(): BelongsTo
    {
        return $this->belongsTo(PromiseOfficial::class, 'official_id');
    }

    /** @return BelongsTo<PromiseInstitution, $this> */
    public function institution(): BelongsTo
    {
        return $this->belongsTo(PromiseInstitution::class, 'institution_id');
    }

    /** @return BelongsTo<PromiseOfficeTerm, $this> */
    public function officeTerm(): BelongsTo
    {
        return $this->belongsTo(PromiseOfficeTerm::class, 'office_term_id');
    }

    /** @param Builder<self> $query */
    protected function scopeWithDirectoryNames(Builder $query): void
    {
        $read = static fn ($entry) => $entry->humanApproved()->select(explode(',', NamedDirectoryRecord::PUBLIC_COLUMNS));
        $query->with(['official' => $read, 'institution' => $read]);
    }

    protected static function booted(): void
    {
        static::saving(function (self $responsibility): void {
            $officialId = $responsibility->getAttribute('official_id');
            $institutionId = $responsibility->getAttribute('institution_id');
            $termId = $responsibility->getAttribute('office_term_id');

            if ($officialId === null && $institutionId === null) {
                throw new LogicException('At least one official or institution is required.');
            }

            if ($termId !== null) {
                $term = $responsibility->officeTerm()->first();
                if ($term === null || (int) $officialId !== (int) $term->getAttribute('official_id')
                    || ($institutionId !== null && (int) $institutionId !== (int) $term->getAttribute('institution_id'))) {
                    throw new LogicException('The office term does not match the responsible parties.');
                }
            }
        });
    }
}
