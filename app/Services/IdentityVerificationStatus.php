<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;

/** Existing API booleans only; never expose the evaluator's private result. */
final class IdentityVerificationStatus
{
    public const ATTRIBUTE = 'identity_verification_eligibility_exists';

    public function __construct(private readonly IdentityVerificationEligibility $eligibility)
    {
    }

    public static function enabled(): bool
    {
        return config('identity-verification.enforcement.enabled', false) === true;
    }

    public function approved(User $user): bool
    {
        if (! self::enabled()) {
            return array_key_exists('approved_identity_checks_exists', $user->getAttributes())
                ? (bool) $user->getAttribute('approved_identity_checks_exists')
                : $user->approvedIdentityChecks()->exists();
        }
        if (array_key_exists(self::ATTRIBUTE, $user->getAttributes())) {
            return (bool) $user->getAttribute(self::ATTRIBUTE);
        }

        return $this->project($this->eligibility->evaluate($user));
    }

    /** @param iterable<User> $users */
    public function preload(iterable $users): void
    {
        if (! self::enabled()) {
            return;
        }
        $users = collect($users);
        $results = $this->eligibility->evaluateMany($users);
        foreach ($users as $user) {
            if (! $user->exists) {
                continue;
            }
            $result = $results[(int) $user->getKey()] ?? null;
            // Boolean only, hidden from model serialization and not dirty for save().
            $user->setAttribute(self::ATTRIBUTE, $result !== null && $this->project($result));
            $user->syncOriginalAttribute(self::ATTRIBUTE);
        }
    }

    /** @param array{eligible: bool, reason_code: string} $result */
    private function project(array $result): bool
    {
        // Compatibility display only, NOT a new observation, profile match or
        // entitlement. A known modern withdrawal never reaches this exception.
        return $result['eligible'] || $result['reason_code'] === 'legacy_approval_unresolved';
    }
}
