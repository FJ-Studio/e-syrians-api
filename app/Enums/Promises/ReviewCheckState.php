<?php

declare(strict_types=1);

namespace App\Enums\Promises;

enum ReviewCheckState: string
{
    case Pending = 'pending';
    case Completed = 'completed';
    case Failed = 'failed';
}
