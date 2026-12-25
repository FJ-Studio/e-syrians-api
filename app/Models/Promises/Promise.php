<?php

declare(strict_types=1);

namespace App\Models\Promises;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use App\Enums\Promises\PublicationStatus;
use Illuminate\Database\Eloquent\Builder;
use Database\Factories\Promises\PromiseFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Promise extends Model
{
    /** @use HasFactory<PromiseFactory> */
    use HasFactory;

    use HasUuids;

    protected $guarded = ['id'];

    protected $hidden = ['id', 'submitted_by', 'contributions', 'submitter'];

    protected $attributes = ['publication_status' => PublicationStatus::Draft->value];

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    protected function casts(): array
    {
        return [
            'publication_status' => PublicationStatus::class,
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /** @return HasMany<PromiseRevision, $this> */
    public function revisions(): HasMany
    {
        return $this->hasMany(PromiseRevision::class);
    }

    /** @return HasMany<PromisePublicVersion, $this> */
    public function publicVersions(): HasMany
    {
        return $this->hasMany(PromisePublicVersion::class);
    }

    /** @return HasMany<PromiseUpdate, $this> */
    public function updates(): HasMany
    {
        return $this->hasMany(PromiseUpdate::class);
    }

    /** @return HasMany<PromiseContribution, $this> */
    public function contributions(): HasMany
    {
        return $this->hasMany(PromiseContribution::class);
    }

    /** @return HasOne<PromisePublicVersion, $this> */
    public function latestPublicVersion(): HasOne
    {
        return $this->hasOne(PromisePublicVersion::class)->latestOfMany('version');
    }

    /** @param Builder<self> $query */
    protected function scopePubliclyVisible(Builder $query): void
    {
        $query->where('publication_status', PublicationStatus::Published->value);
    }
}
