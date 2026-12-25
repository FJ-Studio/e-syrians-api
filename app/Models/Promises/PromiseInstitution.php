<?php

declare(strict_types=1);

namespace App\Models\Promises;

use App\Enums\Promises\ContributionKind;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PromiseInstitution extends NamedDirectoryRecord
{
    use HasUuids;

    protected $hidden = ['id', 'approved_review_id', 'approvedReview', 'names_review_id', 'namesReview'];

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    protected function reviewKinds(): array
    {
        return [ContributionKind::Institution, ContributionKind::Promise];
    }

    /** @return HasMany<PromiseOfficeTerm, $this> */
    public function officeTerms(): HasMany
    {
        return $this->hasMany(PromiseOfficeTerm::class, 'institution_id');
    }
}
