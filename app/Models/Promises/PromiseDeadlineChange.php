<?php

declare(strict_types=1);

namespace App\Models\Promises;

use LogicException;
use Illuminate\Database\Eloquent\Model;
use App\Enums\Promises\DeadlineChangeKind;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class PromiseDeadlineChange extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = 'promise_revision_id';

    protected $guarded = [];

    protected $visible = ['kind', 'announced_on'];

    protected function casts(): array
    {
        return [
            'kind' => DeadlineChangeKind::class,
            'announced_on' => 'immutable_date',
        ];
    }

    /** @return BelongsTo<PromiseRevision, $this> */
    public function revision(): BelongsTo
    {
        return $this->belongsTo(PromiseRevision::class, 'promise_revision_id');
    }

    /** @return BelongsTo<PromisePublicVersion, $this> */
    public function basePublicVersion(): BelongsTo
    {
        return $this->belongsTo(PromisePublicVersion::class, 'base_public_version_id');
    }

    /** @return BelongsTo<PromiseSource, $this> */
    public function evidence(): BelongsTo
    {
        return $this->belongsTo(PromiseSource::class, 'evidence_source_id');
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Published deadline changes are immutable.'));
    }
}
