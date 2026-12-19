<?php

declare(strict_types=1);

namespace App\Models\Promises;

use LogicException;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use App\Enums\Promises\PublicationEvent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PromisePublicVersion extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['id', 'promise_id', 'promise_revision_id', 'changed_by', 'actor', 'private_reason'];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'event' => PublicationEvent::class,
            'published_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Promise, $this> */
    public function promise(): BelongsTo
    {
        return $this->belongsTo(Promise::class);
    }

    /** @return BelongsTo<PromiseRevision, $this> */
    public function revision(): BelongsTo
    {
        return $this->belongsTo(PromiseRevision::class, 'promise_revision_id');
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }

    /** @return HasMany<PromiseSummary, $this> */
    public function summaries(): HasMany
    {
        return $this->hasMany(PromiseSummary::class, 'public_version_id');
    }

    /** @return Builder<PromiseUpdateRevision> */
    public function timeline(): Builder
    {
        $version = $this->getAttribute('version');

        return PromiseUpdateRevision::query()
            ->where('promise_id', $this->getAttribute('promise_id'))
            ->where('visible_from_version', '<=', $version)
            ->where(fn (Builder $query) => $query->whereNull('visible_until_version')->orWhere('visible_until_version', '>', $version))
            ->oldest('published_at')->orderBy('id');
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Public content versions are immutable.'));
    }
}
