<?php

declare(strict_types=1);

namespace App\Services\Promises;

/** Local fixture output, not a translation or a provider integration. */
final class MockPromiseSummaryProvider implements PromiseSummaryProvider
{
    public const string MODEL_IDENTIFIER = 'mock:promise-summary-preview';

    public static function allowed(): bool
    {
        return app()->environment('local', 'testing');
    }

    public function generate(PromiseSummaryInput $input): PromiseSummaryResult
    {
        return new PromiseSummaryResult(PromiseSummaryResult::UNDETERMINED, [
            'ar' => "نموذج تجريبي للملخص — لم يُنشأ بالذكاء الاصطناعي.\n".$input->title,
            'en' => "Mock summary preview — not AI-generated.\n".$input->title,
            'ku' => "Nimûneya kurtasiyê — ji hêla AI ve nehatiye çêkirin.\n".$input->title,
        ], null, self::MODEL_IDENTIFIER);
    }
}
