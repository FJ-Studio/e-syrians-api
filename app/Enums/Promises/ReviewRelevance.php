<?php

declare(strict_types=1);

namespace App\Enums\Promises;

enum ReviewRelevance: string
{
    case Related = 'related';
    case Unrelated = 'unrelated';
    case Uncertain = 'uncertain';
}
