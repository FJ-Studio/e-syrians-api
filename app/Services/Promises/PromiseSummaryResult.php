<?php

declare(strict_types=1);

namespace App\Services\Promises;

final readonly class PromiseSummaryResult
{
    public function __construct(public string $text, public string $modelIdentifier)
    {
    }
}
