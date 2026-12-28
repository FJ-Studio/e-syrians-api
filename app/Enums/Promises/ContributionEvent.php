<?php

declare(strict_types=1);

namespace App\Enums\Promises;

enum ContributionEvent: string
{
    case Created = 'created';
    case Edited = 'edited';
    case Submitted = 'submitted';
}
