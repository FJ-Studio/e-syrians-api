<?php

declare(strict_types=1);

namespace App\Enums\Promises;

enum AssessmentStatus: string
{
    case NotAssessed = 'not_assessed';
    case InProgress = 'in_progress';
    case PartiallyFulfilled = 'partially_fulfilled';
    case Fulfilled = 'fulfilled';
    case NotFulfilled = 'not_fulfilled';
    case Withdrawn = 'withdrawn';
}
