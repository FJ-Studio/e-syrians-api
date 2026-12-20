<?php

declare(strict_types=1);

namespace App\Services\Promises;

use App\Enums\Promises\SummaryLocale;

interface PromiseSummaryProvider
{
    public function generate(PromiseSummaryInput $input, SummaryLocale $locale): PromiseSummaryResult;
}
