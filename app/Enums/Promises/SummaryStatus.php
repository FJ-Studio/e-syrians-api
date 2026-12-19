<?php

declare(strict_types=1);

namespace App\Enums\Promises;

enum SummaryStatus: string
{
    case Pending = 'pending';
    case Current = 'current';
    case Stale = 'stale';
    case Failed = 'failed';
    case Unavailable = 'unavailable';
}
