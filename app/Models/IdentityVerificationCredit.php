<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Support\Carbon;
use App\Services\IdentityVerificationMatching;
use Illuminate\Database\Eloquent\Relations\HasOne;
use App\Services\IdentityVerificationBindingLifecycle;

/** @property ?Carbon $consented_at */
class IdentityVerificationCredit extends IdentitySandboxCredit
{
    protected $table = 'identity_verification_credits';

    protected $hidden = ['attempt_uuid', 'provider_session_id', 'provider_url', 'granted_by_user_id', 'grant_reason', 'consented_at'];

    protected static function booted(): void
    {
        static::updated(function (self $credit): void {
            if (IdentityVerificationMatching::enabled() && $credit->wasChanged('status')) {
                resolve(IdentityVerificationBindingLifecycle::class)->creditChanged((int) $credit->id);
            }
        });
    }

    protected function casts(): array
    {
        return [...parent::casts(), 'consented_at' => 'datetime'];
    }

    public function isTransferableSource(): bool
    {
        return $this->source === self::SOURCE_PURCHASE;
    }

    /** @return HasOne<IdentityVerificationAttempt, $this> */
    public function attempt(): HasOne
    {
        return $this->hasOne(IdentityVerificationAttempt::class, 'credit_id');
    }
}
