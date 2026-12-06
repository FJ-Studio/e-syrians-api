<?php

declare(strict_types=1);

namespace App\Models;

use LogicException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Private, minimal transition audit; account/binding deletion erases it by cascade. */
class IdentityVerificationBindingChange extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $visible = ['observed_at'];

    protected function casts(): array
    {
        return ['observed_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(function (self $change): void {
            if (! in_array($change->source, ['manual_refresh', 'webhook', 'reconciliation', 'profile_change', 'credit_change', 'account_change'], true)) {
                throw new LogicException('Unknown verification binding change source.');
            }
        });
        static::updating(function (): never {
            throw new LogicException('Verification binding changes are append-only.');
        });
        static::deleting(function (): never {
            throw new LogicException('Verification binding changes are erased only with their account or binding.');
        });
    }

    /** @return BelongsTo<IdentityVerificationBinding, $this> */
    public function binding(): BelongsTo
    {
        return $this->belongsTo(IdentityVerificationBinding::class, 'binding_id');
    }
}
