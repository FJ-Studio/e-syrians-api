<?php

declare(strict_types=1);

namespace App\Services\Promises;

interface PromiseSummaryProvider
{
    public function generate(PromiseSummaryInput $input): PromiseSummaryResult;
}
