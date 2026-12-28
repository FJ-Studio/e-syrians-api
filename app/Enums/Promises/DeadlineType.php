<?php

declare(strict_types=1);

namespace App\Enums\Promises;

enum DeadlineType: string
{
    case Exact = 'exact';
    case Month = 'month';
    case Year = 'year';
    case Range = 'range';
    case Relative = 'relative';
    case None = 'none';
}
