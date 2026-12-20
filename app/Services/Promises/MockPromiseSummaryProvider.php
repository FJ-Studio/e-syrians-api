<?php

declare(strict_types=1);

namespace App\Services\Promises;

use App\Enums\Promises\SummaryLocale;

/** Local fixture output, not a translation or a provider integration. */
final class MockPromiseSummaryProvider implements PromiseSummaryProvider
{
    public const string MODEL_IDENTIFIER = 'mock:promise-summary-preview';

    public static function allowed(): bool
    {
        return app()->environment('local', 'testing');
    }

    public function generate(PromiseSummaryInput $input, SummaryLocale $locale): PromiseSummaryResult
    {
        $label = match ($locale) {
            SummaryLocale::Arabic => 'نموذج تجريبي للملخص — لم يُنشأ بالذكاء الاصطناعي.',
            SummaryLocale::English => 'Mock summary preview — not AI-generated.',
            SummaryLocale::Kurdish => 'Nimûneya kurtasiyê — ji hêla AI ve nehatiye çêkirin.',
        };

        return new PromiseSummaryResult($label."\n".$input->title, self::MODEL_IDENTIFIER);
    }
}
