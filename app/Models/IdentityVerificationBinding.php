<?php

declare(strict_types=1);

namespace App\Models;

use LogicException;
use Illuminate\Support\Carbon;
use Illuminate\Database\Eloquent\Model;
use App\Enums\IdentityVerificationMatchStatus;
use App\Enums\IdentityVerificationBindingStatus;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $user_id
 * @property int $attempt_id
 * @property IdentityVerificationBindingStatus $status
 * @property IdentityVerificationMatchStatus $match_status
 * @property ?int $matching_policy_version
 * @property ?string $profile_fingerprint
 * @property ?string $reason_code
 * @property ?Carbon $matched_at
 * @property ?Carbon $valid_until
 * @property ?Carbon $last_evaluated_at
 */
class IdentityVerificationBinding extends Model
{
    protected $guarded = ['id'];

    protected $visible = ['status', 'match_status', 'matched_at', 'valid_until', 'last_evaluated_at'];

    protected $attributes = [
        'status' => IdentityVerificationBindingStatus::Pending->value,
        'match_status' => IdentityVerificationMatchStatus::Unchecked->value,
    ];

    protected function casts(): array
    {
        return [
            'status' => IdentityVerificationBindingStatus::class,
            'match_status' => IdentityVerificationMatchStatus::class,
            'matching_policy_version' => 'integer',
            'matched_at' => 'datetime',
            'valid_until' => 'datetime',
            'last_evaluated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $binding): void {
            if ($binding->exists && $binding->isDirty('user_id')) {
                throw new LogicException('An identity binding cannot be transferred to another account.');
            }

            $attempt = IdentityVerificationAttempt::query()->find($binding->attempt_id);
            if ($attempt === null || $attempt->user_id !== $binding->user_id) {
                throw new LogicException('The identity binding must use an attempt belonging to the same account.');
            }
            if ($binding->exists && $binding->isDirty('attempt_id') && $binding->getRawOriginal('matching_policy_version') !== null) {
                // A decision for one document cannot be carried to another.
                $binding->forceFill([
                    'match_status' => IdentityVerificationMatchStatus::Unchecked,
                    'matching_policy_version' => null, 'profile_fingerprint' => null,
                    'reason_code' => 'matching_attempt_changed', 'matched_at' => null, 'last_evaluated_at' => null,
                ]);
            }
        });
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<IdentityVerificationAttempt, $this> */
    public function attempt(): BelongsTo
    {
        return $this->belongsTo(IdentityVerificationAttempt::class);
    }
}
