<?php

declare(strict_types=1);

namespace App\Models\Promises;

use App\Enums\Promises\ContributionKind;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PromiseOfficeTerm extends ApprovedPromiseRecord
{
    use HasUuids;

    protected $hidden = ['id', 'official_id', 'institution_id', 'approved_review_id', 'approvedReview'];

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    protected function casts(): array
    {
        return [
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
        ];
    }

    protected function reviewKinds(): array
    {
        return [ContributionKind::OfficeTerm, ContributionKind::Promise];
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
}
