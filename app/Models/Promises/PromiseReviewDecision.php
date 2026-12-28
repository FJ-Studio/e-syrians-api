<?php

declare(strict_types=1);

namespace App\Models\Promises;

use LogicException;
use App\Models\User;
use App\Enums\Promises\ReviewOutcome;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Database\Factories\Promises\PromiseReviewDecisionFactory;

class PromiseReviewDecision extends Model
{
    /** @use HasFactory<PromiseReviewDecisionFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    protected $visible = ['outcome', 'decided_at'];

    protected function casts(): array
    {
        return [
            'outcome' => ReviewOutcome::class,
            'decided_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<PromiseContributionRevision, $this> */
    public function revision(): BelongsTo
    {
        return $this->belongsTo(PromiseContributionRevision::class, 'contribution_revision_id');
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /** @return HasOne<PromiseRevision, $this> */
    public function publishedPromiseRevision(): HasOne
    {
        return $this->hasOne(PromiseRevision::class, 'approved_review_id');
    }

    /** @return HasOne<PromiseUpdateRevision, $this> */
    public function publishedUpdateRevision(): HasOne
    {
        return $this->hasOne(PromiseUpdateRevision::class, 'approved_review_id');
    }

    /** @return HasOne<PromiseReviewDirectoryMap, $this> */
    public function directoryMap(): HasOne
    {
        return $this->hasOne(PromiseReviewDirectoryMap::class, 'review_id');
    }

    protected static function booted(): void
    {
        static::creating(function (self $decision): void {
            if (! $decision->reviewer()->exists()) {
                throw new LogicException('A new review decision requires a reviewer account.');
            }

            $submitted = $decision->revision()->first()?->getAttribute('submitted_at');
            if ($submitted === null) {
                throw new LogicException('A review must refer to a submitted revision.');
            }

            if ($decision->getAttribute('outcome') !== ReviewOutcome::Approve
                && trim((string) $decision->getAttribute('private_reason')) === '') {
                throw new LogicException('A rejection or changes request needs a private reason.');
            }
        });
        static::updating(fn () => throw new LogicException('Review decisions are immutable.'));
    }
}
