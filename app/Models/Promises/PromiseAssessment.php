<?php

declare(strict_types=1);

namespace App\Models\Promises;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use App\Enums\Promises\AssessmentStatus;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class PromiseAssessment extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['id', 'promise_revision_id', 'assessed_by', 'assessor'];

    protected $attributes = ['status' => AssessmentStatus::NotAssessed->value];

    protected function casts(): array
    {
        return [
            'status' => AssessmentStatus::class,
            'assessed_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<PromiseRevision, $this> */
    public function revision(): BelongsTo
    {
        return $this->belongsTo(PromiseRevision::class, 'promise_revision_id');
    }

    /** @return BelongsTo<User, $this> */
    public function assessor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assessed_by');
    }

    /** @return BelongsToMany<PromiseSource, $this> */
    public function evidence(): BelongsToMany
    {
        return $this->belongsToMany(PromiseSource::class, 'promise_assessment_sources', 'promise_revision_id', 'promise_source_id', 'promise_revision_id');
    }
}
