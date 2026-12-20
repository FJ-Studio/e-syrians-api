<?php

declare(strict_types=1);

namespace App\Models\Promises;

use LogicException;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use App\Enums\Promises\ContributionKind;
use App\Enums\Promises\ContributionStatus;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Database\Factories\Promises\PromiseContributionFactory;

class PromiseContribution extends Model
{
    /** @use HasFactory<PromiseContributionFactory> */
    use HasFactory;

    use HasUuids;

    protected $guarded = ['id'];

    protected $visible = ['uuid', 'kind', 'status'];

    protected $attributes = ['status' => ContributionStatus::Draft->value];

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    protected function casts(): array
    {
        return [
            'kind' => ContributionKind::class,
            'status' => ContributionStatus::class,
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /** @return BelongsTo<Promise, $this> */
    public function promise(): BelongsTo
    {
        return $this->belongsTo(Promise::class);
    }

    /** @return BelongsTo<PromiseUpdate, $this> */
    public function updateTarget(): BelongsTo
    {
        return $this->belongsTo(PromiseUpdate::class, 'promise_update_id');
    }

    /** @return HasMany<PromiseContributionRevision, $this> */
    public function revisions(): HasMany
    {
        return $this->hasMany(PromiseContributionRevision::class, 'contribution_id');
    }

    /** @return HasOne<PromiseContributionRevision, $this> */
    public function latestRevision(): HasOne
    {
        return $this->hasOne(PromiseContributionRevision::class, 'contribution_id')->latestOfMany('version');
    }

    protected static function booted(): void
    {
        static::saving(function (self $contribution): void {
            if ($contribution->exists && $contribution->isDirty(['kind', 'submitted_by', 'promise_id', 'promise_update_id'])) {
                throw new LogicException('A contribution cannot be reassigned to another author or target.');
            }

            $kind = $contribution->getAttribute('kind');
            if (($kind === ContributionKind::TimelineUpdate || $kind->isEditorialProposal())
                && $contribution->getAttribute('promise_id') === null) {
                throw new LogicException('A timeline update or editorial proposal must target a promise.');
            }

            if ($contribution->getAttribute('promise_update_id') !== null
                && $contribution->getAttribute('kind') !== ContributionKind::TimelineUpdate) {
                throw new LogicException('Only a timeline contribution can target a timeline update.');
            }
        });
    }
}
