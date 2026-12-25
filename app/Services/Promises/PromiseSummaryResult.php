<?php

declare(strict_types=1);

namespace App\Services\Promises;

use InvalidArgumentException;
use App\Enums\Promises\SummaryLocale;

final readonly class PromiseSummaryResult
{
    public const string UNDETERMINED = 'und';

    private const int MAX_SUMMARY_CHARACTERS = 2000;

    /** @var array<string, string> */
    public array $texts;

    /** @param array<array-key, mixed> $summaries */
    public function __construct(
        public string $detectedLanguage,
        array $summaries,
        ?string $originalSummary,
        public string $modelIdentifier,
    ) {
        if (preg_match('/\A[a-z]{2,3}\z/', $detectedLanguage) !== 1
            || preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.:\/-]{0,119}\z/', $modelIdentifier) !== 1) {
            throw new InvalidArgumentException('Invalid summary metadata.');
        }

        $texts = [];
        foreach (SummaryLocale::cases() as $locale) {
            $texts[$locale->value] = self::validatedText($summaries[$locale->value] ?? null);
        }
        if (count($summaries) !== count($texts)) {
            throw new InvalidArgumentException('Unexpected summary locale.');
        }
        if ($detectedLanguage !== self::UNDETERMINED && ! isset($texts[$detectedLanguage])) {
            $texts[$detectedLanguage] = self::validatedText($originalSummary);
        } elseif ($originalSummary !== null) {
            throw new InvalidArgumentException('Unexpected duplicate or undetermined-language summary.');
        }
        $this->texts = $texts;
    }

    private static function validatedText(mixed $text): string
    {
        if (! is_string($text) || ! mb_check_encoding($text, 'UTF-8')) {
            throw new InvalidArgumentException('Invalid summary text.');
        }
        $text = mb_trim($text);
        if ($text === '' || mb_strlen($text) > self::MAX_SUMMARY_CHARACTERS) {
            throw new InvalidArgumentException('Invalid summary length.');
        }

        return $text;
    }
}
