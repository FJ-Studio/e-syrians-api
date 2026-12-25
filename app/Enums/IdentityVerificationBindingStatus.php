<?php

declare(strict_types=1);

namespace App\Enums;

enum IdentityVerificationBindingStatus: string
{
    case Pending = 'pending';
    case Active = 'active';
    case Suspended = 'suspended';
    case Revoked = 'revoked';
    case Expired = 'expired';
}
