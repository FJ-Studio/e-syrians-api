<?php

declare(strict_types=1);

namespace App\Enums\Promises;

enum DeadlineState: string
{
    // "Dated" is an aggregate filter; no individual promise has this state.
    case Dated = 'dated';
    case Undated = 'undated';
    case Upcoming = 'upcoming';
    case InWindow = 'in_window';
    case Overdue = 'overdue';
    case Past = 'past';
}
