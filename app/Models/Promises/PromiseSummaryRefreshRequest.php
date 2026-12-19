<?php

declare(strict_types=1);

namespace App\Models\Promises;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Durable handoff for the later summary worker. */
final class PromiseSummaryRefreshRequest extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = 'public_version_id';

    protected $fillable = ['public_version_id', 'requested_at'];

    protected function casts(): array
    {
        return ['requested_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<PromisePublicVersion, $this> */
    public function publicVersion(): BelongsTo
    {
        return $this->belongsTo(PromisePublicVersion::class, 'public_version_id');
    }
}
