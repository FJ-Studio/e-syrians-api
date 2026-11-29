<?php

declare(strict_types=1);

namespace App\Models;

use LogicException;
use Illuminate\Support\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $attempt_id
 * @property string $provider_status
 * @property string $source
 * @property ?Carbon $provider_updated_at
 * @property Carbon $observed_at
 */
class IdentityVerificationStatusChange extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $visible = ['provider_status', 'source', 'provider_updated_at', 'observed_at'];

    protected function casts(): array
    {
        return ['provider_updated_at' => 'datetime', 'observed_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(function (self $change): void {
            if (! in_array($change->source, ['manual_refresh', 'webhook', 'reconciliation', 'legacy_import'], true)) {
                throw new LogicException('Unknown verification status observation source.');
            }
        });
        static::updating(function (): never {
            throw new LogicException('Verification status observations are append-only.');
        });
        static::deleting(function (): never {
            throw new LogicException('Verification status observations are removed only with their attempt or account.');
        });
    }

    /** @return BelongsTo<IdentityVerificationAttempt, $this> */
    public function attempt(): BelongsTo
    {
        return $this->belongsTo(IdentityVerificationAttempt::class);
    }
}
