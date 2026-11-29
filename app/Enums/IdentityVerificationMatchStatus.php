<?php

declare(strict_types=1);

namespace App\Enums;

enum IdentityVerificationMatchStatus: string
{
    case Unchecked = 'unchecked';
    case MissingInformation = 'missing_information';
    case NeedsReview = 'needs_review';
    case Matched = 'matched';
}
