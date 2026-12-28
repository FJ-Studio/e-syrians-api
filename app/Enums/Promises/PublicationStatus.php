<?php

declare(strict_types=1);

namespace App\Enums\Promises;

enum PublicationStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Unpublished = 'unpublished';
}
