<?php

declare(strict_types=1);

namespace App\Models\Promises;

use LogicException;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Database\Factories\Promises\PromiseContributionRevisionFactory;

class PromiseContributionRevision extends Model
{
    /** @use HasFactory<PromiseContributionRevisionFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    protected $visible = ['version', 'submitted_at'];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'version' => 'integer',
            'submitted_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<PromiseContribution, $this> */
    public function contribution(): BelongsTo
    {
        return $this->belongsTo(PromiseContribution::class, 'contribution_id');
    }

    /** @return BelongsTo<User, $this> */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'edited_by');
    }

    /** @return HasOne<PromiseReviewDecision, $this> */
    public function decision(): HasOne
    {
        return $this->hasOne(PromiseReviewDecision::class, 'contribution_revision_id');
    }

    /** @return HasMany<PromiseReviewCheck, $this> */
    public function reviewChecks(): HasMany
    {
        return $this->hasMany(PromiseReviewCheck::class, 'contribution_revision_id');
    }

    protected static function booted(): void
    {
        static::updating(function (self $revision): void {
            // Submission stamps the existing payload; edits must create a new version.
            if ($revision->isDirty(['contribution_id', 'version', 'edited_by', 'payload'])
                || ($revision->isDirty('submitted_at') && $revision->getRawOriginal('submitted_at') !== null)) {
                throw new LogicException('Contribution revision content is immutable.');
            }
        });
    }
}
