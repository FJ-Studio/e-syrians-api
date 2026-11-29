<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Support\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $event_id
 * @property int $attempt_id
 * @property string $session_id
 * @property string $application_id
 * @property string $event_type
 * @property string $announced_status
 * @property Carbon $provider_updated_at
 * @property Carbon $received_at
 * @property string $status
 * @property ?Carbon $processed_at
 * @property ?string $last_error_code
 */
class DiditWebhookEvent extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $visible = ['event_type', 'status', 'received_at', 'processed_at', 'last_error_code'];

    protected function casts(): array
    {
        return ['provider_updated_at' => 'datetime', 'received_at' => 'datetime', 'processed_at' => 'datetime'];
    }

    /** @return BelongsTo<IdentityVerificationAttempt, $this> */
    public function attempt(): BelongsTo
    {
        return $this->belongsTo(IdentityVerificationAttempt::class);
    }
}
