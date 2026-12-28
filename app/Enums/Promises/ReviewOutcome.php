<?php

declare(strict_types=1);

namespace App\Enums\Promises;

enum ReviewOutcome: string
{
    case Approve = 'approve';
    case Reject = 'reject';
    case RequestChanges = 'request_changes';
}
