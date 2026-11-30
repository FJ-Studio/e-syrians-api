<?php

declare(strict_types=1);

namespace App\Models;

use LogicException;
use Illuminate\Support\Carbon;
use Illuminate\Database\Eloquent\Model;
use App\Enums\IdentityVerificationProviderDecision;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Enums\IdentityVerificationExpiryMetadataStatus;

/**
 * @property int $attempt_id
 * @property string $provider_status
 * @property string $source
 * @property ?Carbon $provider_updated_at
 * @property Carbon $observed_at
 * @property ?IdentityVerificationProviderDecision $provider_decision
 * @property ?Carbon $provider_expires_at
 * @property ?Carbon $document_expires_on
 * @property ?string $document_expiry_node_id
 * @property ?IdentityVerificationExpiryMetadataStatus $provider_expiry_metadata_status
 * @property ?IdentityVerificationExpiryMetadataStatus $document_expiry_metadata_status
 */
class IdentityVerificationStatusChange extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $visible = ['provider_status', 'source', 'provider_updated_at', 'observed_at'];

    protected function casts(): array
    {
        return [
            'provider_updated_at' => 'datetime', 'observed_at' => 'datetime',
            'provider_decision' => IdentityVerificationProviderDecision::class,
            'provider_expires_at' => 'datetime', 'document_expires_on' => 'date',
            'provider_expiry_metadata_status' => IdentityVerificationExpiryMetadataStatus::class,
            'document_expiry_metadata_status' => IdentityVerificationExpiryMetadataStatus::class,
        ];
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
