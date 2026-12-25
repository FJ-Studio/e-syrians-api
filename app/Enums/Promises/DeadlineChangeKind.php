<?php

declare(strict_types=1);

namespace App\Enums\Promises;

enum DeadlineChangeKind: string
{
    case Correction = 'correction';
    case Extension = 'extension';
}
