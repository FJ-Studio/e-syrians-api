<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;

/** Isolated StoreKit wallet; a verified Apple receipt, not an account allowlist, funds it. */
class AppStoreSandboxService extends IdentitySandboxService
{
    public function allowed(User $user): bool
    {
        return config('identity-verification.store.ios.sandbox_enabled') === true
            && config('identity-verification.enabled') === true
            && ! $user->trashed() && ! $user->hasPendingDeletion();
    }

    protected function canClaim(User $user): bool
    {
        return false;
    }
}
