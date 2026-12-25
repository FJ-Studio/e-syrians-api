<?php

declare(strict_types=1);

namespace App\Models;

use LogicException;
use Illuminate\Support\Carbon;
use Illuminate\Database\Eloquent\Model;
use App\Enums\IdentityVerificationMatchStatus;
use App\Enums\IdentityVerificationBindingStatus;
use Illuminate\Database\Eloquent\Relations\HasMany;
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
 * @property ?int $lifecycle_policy_version
 * @property ?IdentityVerificationBindingStatus $lifecycle_status
 * @property ?string $lifecycle_reason_code
 * @property ?Carbon $lifecycle_evaluated_at
 * @property ?int $matched_decision_revision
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
            'lifecycle_policy_version' => 'integer',
            'lifecycle_status' => IdentityVerificationBindingStatus::class,
            'lifecycle_evaluated_at' => 'datetime',
            'matched_decision_revision' => 'integer',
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
            if ($binding->exists && $binding->isDirty('attempt_id') && ($binding->getRawOriginal('matching_policy_version') !== null
                || $binding->getRawOriginal('profile_fingerprint') !== null || $binding->getRawOriginal('matched_at') !== null
                || $binding->getRawOriginal('match_status') === IdentityVerificationMatchStatus::Matched->value)) {
                // A decision for one document cannot be carried to another.
                $binding->forceFill([
                    'match_status' => IdentityVerificationMatchStatus::Unchecked,
                    'matching_policy_version' => null, 'profile_fingerprint' => null, 'matched_decision_revision' => null,
                    'reason_code' => 'matching_attempt_changed', 'matched_at' => null, 'last_evaluated_at' => null,
                ]);
            }
            if ($binding->exists && $binding->isDirty('attempt_id') && ($binding->getRawOriginal('lifecycle_policy_version') !== null
                || $binding->getRawOriginal('status') === IdentityVerificationBindingStatus::Active->value)) {
                $explicitHold = $binding->isDirty('status') && in_array($binding->status, [
                    IdentityVerificationBindingStatus::Suspended, IdentityVerificationBindingStatus::Revoked, IdentityVerificationBindingStatus::Expired,
                ], true);
                $binding->forceFill([
                    'status' => $explicitHold ? $binding->status : IdentityVerificationBindingStatus::Pending, 'valid_until' => null,
                    'lifecycle_policy_version' => null, 'lifecycle_status' => null,
                    'lifecycle_reason_code' => null, 'lifecycle_evaluated_at' => null,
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

    /** @return HasMany<IdentityVerificationBindingChange, $this> */
    public function lifecycleChanges(): HasMany
    {
        return $this->hasMany(IdentityVerificationBindingChange::class, 'binding_id')->oldest('observed_at')->orderBy('id');
    }
}
