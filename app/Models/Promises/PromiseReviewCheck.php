<?php

declare(strict_types=1);

namespace App\Models\Promises;

use App\Enums\Promises\ReviewRelevance;
use Illuminate\Database\Eloquent\Model;
use App\Enums\Promises\ReviewCheckState;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PromiseReviewCheck extends Model
{
    protected $guarded = ['id'];

    protected $visible = ['state', 'checked_at'];

    protected function casts(): array
    {
        return [
            'state' => ReviewCheckState::class,
            'context_version' => 'integer',
            'relevance' => ReviewRelevance::class,
            'language_flags' => 'array',
            'checked_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<PromiseContributionRevision, $this> */
    public function revision(): BelongsTo
    {
        return $this->belongsTo(PromiseContributionRevision::class, 'contribution_revision_id');
    }
}
