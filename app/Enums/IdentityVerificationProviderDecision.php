<?php

declare(strict_types=1);

namespace App\Enums;

// Provider observations only: none of these states authorizes an account/badge.
enum IdentityVerificationProviderDecision: string
{
    case Unknown = 'unknown';
    case Pending = 'pending';
    case Approved = 'approved';
    case Suspended = 'suspended';
    case Withdrawn = 'withdrawn';
    case Declined = 'declined';
    case Expired = 'expired';
    case Incomplete = 'incomplete';

    public static function fromStatus(?string $status, bool $previouslyApproved): self
    {
        return match ($status) {
            'Approved' => self::Approved,
            'Declined' => $previouslyApproved ? self::Withdrawn : self::Declined,
            'Kyc Expired' => self::Expired,
            'In Review', 'Resubmitted', 'Not Started', 'In Progress', 'Awaiting User' => $previouslyApproved ? self::Suspended : self::Pending,
            'Expired', 'Abandoned' => self::Incomplete,
            default => self::Unknown,
        };
    }
}
