<?php

declare(strict_types=1);

namespace App\Models\Promises;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PromiseUpdate extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $hidden = ['id', 'promise_id', 'submitted_by', 'submitter'];

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /** @return BelongsTo<Promise, $this> */
    public function promise(): BelongsTo
    {
        return $this->belongsTo(Promise::class);
    }

    /** @return BelongsTo<User, $this> */
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /** @return HasMany<PromiseUpdateRevision, $this> */
    public function revisions(): HasMany
    {
        return $this->hasMany(PromiseUpdateRevision::class);
    }

    /** @return HasOne<PromisePublicVersion, $this> */
    public function takedown(): HasOne
    {
        return $this->hasOne(PromisePublicVersion::class, 'takedown_update_id');
    }

    /** @param Builder<self> $query */
    protected function scopePubliclyVisible(Builder $query): void
    {
        $query->whereIn('promise_id', Promise::query()->publiclyVisible()->select('id'))
            ->whereHas('revisions')->whereDoesntHave('takedown');
    }
}
