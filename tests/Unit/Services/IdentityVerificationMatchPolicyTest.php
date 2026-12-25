<?php

declare(strict_types=1);

use App\Services\IdentityVerificationMatchPolicy;
use App\Enums\IdentityVerificationMatchStatus as MatchStatus;

function matchingProfile(array $changes = []): array
{
    return [...['name' => 'Feras', 'surname' => 'Jobeir', 'birth_date' => '1990-04-12'], ...$changes];
}

function matchingIdentity(array $changes = []): array
{
    return [...['given_names' => 'Feras', 'family_name' => 'Jobeir', 'birth_date' => '1990-04-12'], ...$changes];
}

it('matches only complete agreement after conservative normalization', function (array $profile, array $identity): void {
    $before = [$profile, $identity];
    expect(resolve(IdentityVerificationMatchPolicy::class)->compare($profile, $identity))
        ->toBe(['status' => MatchStatus::Matched, 'reason_code' => 'identity_fields_agree'])
        ->and([$profile, $identity])->toBe($before);
})->with([
    'exact Latin' => [matchingProfile(), matchingIdentity()],
    'Latin case' => [matchingProfile(['name' => 'FERAS', 'surname' => 'JOBEIR']), matchingIdentity()],
    'whitespace' => [matchingProfile(['name' => "  Jean\t Pierre\u{00A0}"]), matchingIdentity(['given_names' => 'Jean Pierre'])],
    'canonical accents' => [matchingProfile(['name' => "Jose\u{0301}"]), matchingIdentity(['given_names' => 'José'])],
    'canonical Arabic hamza' => [matchingProfile(['name' => "ا\u{0654}حمد"]), matchingIdentity(['given_names' => 'أحمد'])],
    'Arabic harakat' => [matchingProfile(['name' => 'محمد']), matchingIdentity(['given_names' => 'مُحَمَّد'])],
    'tatweel' => [matchingProfile(['name' => 'مـحـمد']), matchingIdentity(['given_names' => 'محمد'])],
    'same compound name' => [matchingProfile(['name' => 'عبد الله']), matchingIdentity(['given_names' => 'عبد الله'])],
    'same compound surname' => [matchingProfile(['surname' => 'Al Jobeir']), matchingIdentity(['family_name' => 'Al Jobeir'])],
    'same hyphen and apostrophe' => [matchingProfile(['name' => 'Jean-Pierre', 'surname' => "O'Connor"]), matchingIdentity(['given_names' => 'Jean-Pierre', 'family_name' => "O'Connor"])],
    'Arabic numerals' => [matchingProfile(['birth_date' => '١٩٩٠-٠٤-١٢']), matchingIdentity()],
    'Persian numerals' => [matchingProfile(), matchingIdentity(['birth_date' => '۱۹۹۰-۰۴-۱۲'])],
    'January first is not an assumed placeholder' => [matchingProfile(['birth_date' => '1990-01-01']), matchingIdentity(['birth_date' => '1990-01-01'])],
    'valid leap day' => [matchingProfile(['birth_date' => '1992-02-29']), matchingIdentity(['birth_date' => '1992-02-29'])],
    'optional father name absent' => [matchingProfile(['middle_name' => null]), matchingIdentity()],
    'father name not concatenated' => [matchingProfile(['middle_name' => 'Mohammad']), matchingIdentity()],
]);

it('routes distinct spellings and dates to review rather than guessing or rejecting', function (array $profile, array $identity, string $reason): void {
    expect(resolve(IdentityVerificationMatchPolicy::class)->compare($profile, $identity))
        ->toBe(['status' => MatchStatus::NeedsReview, 'reason_code' => $reason]);
})->with([
    'alif variants' => [matchingProfile(['name' => 'أحمد']), matchingIdentity(['given_names' => 'احمد']), 'given_names_mismatch'],
    'alif maddah' => [matchingProfile(['name' => 'آدم']), matchingIdentity(['given_names' => 'ادم']), 'given_names_mismatch'],
    'ta marbuta' => [matchingProfile(['name' => 'فاطمة']), matchingIdentity(['given_names' => 'فاطمه']), 'given_names_mismatch'],
    'alif maqsura' => [matchingProfile(['name' => 'علي']), matchingIdentity(['given_names' => 'على']), 'given_names_mismatch'],
    'compound boundary' => [matchingProfile(['name' => 'عبدالله']), matchingIdentity(['given_names' => 'عبد الله']), 'given_names_mismatch'],
    'different transliteration' => [matchingProfile(['name' => 'Mohammed']), matchingIdentity(['given_names' => 'Muhammad']), 'given_names_mismatch'],
    'different surname transliteration' => [matchingProfile(), matchingIdentity(['family_name' => 'Jubair']), 'family_name_mismatch'],
    'cross script without verified alias' => [matchingProfile(['name' => 'فراس']), matchingIdentity(), 'given_names_mismatch'],
    'Latin accent preserved' => [matchingProfile(['name' => 'José']), matchingIdentity(['given_names' => 'Jose']), 'given_names_mismatch'],
    'different order' => [matchingProfile(['name' => 'Feras Mohammad']), matchingIdentity(['given_names' => 'Mohammad Feras']), 'given_names_mismatch'],
    'prefix is insufficient' => [matchingProfile(), matchingIdentity(['given_names' => 'Feras Mohammad']), 'given_names_mismatch'],
    'article preserved' => [matchingProfile(['surname' => 'Al Jobeir']), matchingIdentity(), 'family_name_mismatch'],
    'patronymic preserved' => [matchingProfile(['name' => 'Feras bin Mohammad']), matchingIdentity(['given_names' => 'Feras Mohammad']), 'given_names_mismatch'],
    'birth date mismatch' => [matchingProfile(), matchingIdentity(['birth_date' => '1990-12-04']), 'birth_date_mismatch'],
    'no date fuzzy tolerance' => [matchingProfile(), matchingIdentity(['birth_date' => '1990-04-13']), 'birth_date_mismatch'],
    'visible contradiction beats missing field' => [matchingProfile(['surname' => null]), matchingIdentity(['birth_date' => '1990-04-13']), 'birth_date_mismatch'],
]);

it('requires review for invalid or ambiguous names even when the strings are identical', function (mixed $name): void {
    $result = resolve(IdentityVerificationMatchPolicy::class)->compare(matchingProfile(['name' => $name]), matchingIdentity(['given_names' => $name]));
    expect($result)->toBe(['status' => MatchStatus::NeedsReview, 'reason_code' => 'given_names_invalid_or_ambiguous']);
})->with([
    'bidi override' => "Feras\u{202E}", 'zero width joiner' => "Fe\u{200D}ras", 'zero width space' => "Fe\u{200B}ras",
    'Cyrillic confusable' => 'Fеras', 'mixed Arabic Latin' => 'Feras فراس', 'initial' => 'F', 'initial dot' => 'F.',
    'NUL' => "Fe\0ras", 'number' => 'Feras1', 'hyphen only' => '-', 'marks only' => 'ُ',
    'email display fallback' => 'someone@example.test', 'invalid UTF8' => "Fe\xFFras", 'oversized' => str_repeat('a', 1025),
    'unexpected structure' => [['first' => 'Feras']],
    'Latin name with Arabic vowel' => 'Ferasُ', 'combining grapheme joiner' => "Fe\u{034F}ras",
    'variation selector' => "Fe\u{FE0F}ras",
    'leading NUL must not be trimmed away' => "\0Feras", 'trailing NUL must not be trimmed away' => "Feras\0",
]);

it('does not interpret ambiguous invalid or non-Gregorian birth dates', function (mixed $date): void {
    expect(resolve(IdentityVerificationMatchPolicy::class)->compare(matchingProfile(['birth_date' => $date]), matchingIdentity()))
        ->toBe(['status' => MatchStatus::NeedsReview, 'reason_code' => 'birth_date_invalid_or_ambiguous']);
})->with([
    'locale date' => '12/04/1990', 'ambiguous locale date' => '03/04/1990', 'two digit year' => '90-04-12',
    'invalid leap day' => '1990-02-29', 'invalid month' => '1990-13-12', 'invalid day' => '1990-04-31',
    'timestamp does not become a shifted date' => '1990-04-12T00:00:00+03:00', 'Hijri notation' => '1410-09-16 AH',
    'future date' => '2990-04-12', 'numeric' => 19900412, 'zero components' => '1990-00-00', 'array' => [['1990-04-12']],
    'invalid partial month' => '1990-13', 'invalid partial year' => '0000', 'future partial year' => '2990',
    'trailing NUL in date' => "1990-04-12\0",
]);

it('keeps genuinely missing or partial required data separate from mismatches', function (array $profile, array $identity, string $reason): void {
    expect(resolve(IdentityVerificationMatchPolicy::class)->compare($profile, $identity))
        ->toBe(['status' => MatchStatus::MissingInformation, 'reason_code' => $reason]);
})->with([
    [matchingProfile(['name' => null]), matchingIdentity(), 'given_names_missing'],
    [matchingProfile(), matchingIdentity(['given_names' => ' ']), 'given_names_missing'],
    [matchingProfile(['surname' => '']), matchingIdentity(), 'family_name_missing'],
    [matchingProfile(), matchingIdentity(['family_name' => null]), 'family_name_missing'],
    [matchingProfile(['birth_date' => null]), matchingIdentity(), 'birth_date_missing'],
    [matchingProfile(), matchingIdentity(['birth_date' => '1990']), 'birth_date_missing'],
    [matchingProfile(), matchingIdentity(['birth_date' => '1990-04']), 'birth_date_missing'],
]);
