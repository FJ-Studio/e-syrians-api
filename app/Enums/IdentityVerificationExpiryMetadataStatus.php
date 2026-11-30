<?php

declare(strict_types=1);

namespace App\Enums;

enum IdentityVerificationExpiryMetadataStatus: string
{
    case Available = 'available';
    case Missing = 'missing';
    case Invalid = 'invalid';
    case Ambiguous = 'ambiguous';
    case NotApplicable = 'not_applicable';
}
