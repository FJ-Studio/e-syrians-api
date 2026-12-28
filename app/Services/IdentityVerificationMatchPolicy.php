<?php

declare(strict_types=1);

namespace App\Services;

use Normalizer;
use App\Enums\IdentityVerificationMatchStatus as MatchStatus;

/** Conservative comparison only: no database, provider calls or eligibility changes. */
final class IdentityVerificationMatchPolicy
{
    public const VERSION = 1;

    /**
     * @param array<string, mixed> $profile
     * @param array<string, mixed> $identity
     * @return array{status: MatchStatus, reason_code: string}
     */
    public function compare(array $profile, array $identity): array
    {
        $fields = [
            'given_names' => [$this->name($profile['name'] ?? null), $this->name($identity['given_names'] ?? null)],
            'family_name' => [$this->name($profile['surname'] ?? null), $this->name($identity['family_name'] ?? null)],
            'birth_date' => [$this->birthDate($profile['birth_date'] ?? null), $this->birthDate($identity['birth_date'] ?? null)],
        ];
        // A contradiction/invalid field must not be hidden by another field's
        // absence. Never produce matched from just a subset of the identity.
        foreach ($fields as $field => [$account, $verified]) {
            if ($account['state'] === 'invalid' || $verified['state'] === 'invalid') {
                return $this->result(MatchStatus::NeedsReview, $field.'_invalid_or_ambiguous');
            }
        }
        foreach ($fields as $field => [$account, $verified]) {
            if ($account['state'] === 'available' && $verified['state'] === 'available' && $account['value'] !== $verified['value']) {
                return $this->result(MatchStatus::NeedsReview, $field.'_mismatch');
            }
        }
        foreach ($fields as $field => [$account, $verified]) {
            if ($account['state'] === 'missing' || $verified['state'] === 'missing') {
                return $this->result(MatchStatus::MissingInformation, $field.'_missing');
            }
        }

        return $this->result(MatchStatus::Matched, 'identity_fields_agree');
    }

    /** @return array{state: string, value: ?string} */
    private function name(mixed $value): array
    {
        if ($value === null) {
            return ['state' => 'missing', 'value' => null];
        }
        if (! is_string($value) || strlen($value) > 1024 || ! mb_check_encoding($value, 'UTF-8') || ! class_exists(Normalizer::class)) {
            return ['state' => 'invalid', 'value' => null];
        }
        $value = Normalizer::normalize($value, Normalizer::FORM_C);
        if ($value === false) {
            return ['state' => 'invalid', 'value' => null];
        }
        $value = trim((string) preg_replace('/[\p{Zs}\x09-\x0D]+/u', ' ', $value), ' ');
        if ($value === '') {
            return ['state' => 'missing', 'value' => null];
        }
        // Ordinary harakat only. Do NOT remove all combining marks: Arabic
        // hamza/maddah and Latin accents can distinguish actual names.
        if (preg_match('/\p{Arabic}/u', $value) === 1 && preg_match('/\p{Latin}/u', $value) !== 1) {
            $value = (string) preg_replace('/[\x{0640}\x{064B}-\x{0652}]/u', '', $value);
        } elseif (preg_match('/[\x{0640}\x{064B}-\x{0652}]/u', $value) === 1) {
            return ['state' => 'invalid', 'value' => null];
        }
        // Reject hidden controls, unsupported/confusable scripts, initials,
        // or mixed Arabic/Latin fields instead of silently deleting characters.
        if (preg_match("/^[\p{L}][\p{L}\p{M} '\-]*$/uD", $value) !== 1
            || preg_match('/[\x{034F}\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}]/u', $value) !== 0
            || preg_match('/[^\p{Latin}\p{Arabic}\p{M} \'\-]/u', $value) !== 0
            || (preg_match('/\p{Latin}/u', $value) === 1 && preg_match('/\p{Arabic}/u', $value) === 1)
            || preg_match('/(?:^|[ \-])[\p{Latin}](?:$|[ \-])/u', $value) === 1) {
            return ['state' => 'invalid', 'value' => null];
        }
        if (preg_match('/\p{L}/u', $value) !== 1) {
            return ['state' => 'invalid', 'value' => null];
        }

        return ['state' => 'available', 'value' => mb_strtolower($value, 'UTF-8')];
    }

    /** @return array{state: string, value: ?string} */
    private function birthDate(mixed $value): array
    {
        if ($value === null) {
            return ['state' => 'missing', 'value' => null];
        }
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8') || strlen($value) > 64) {
            return ['state' => 'invalid', 'value' => null];
        }
        $value = strtr(trim($value, " \t\r\n"), array_combine(
            preg_split('//u', '٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹', -1, PREG_SPLIT_NO_EMPTY),
            str_split('01234567890123456789')
        ));
        if ($value === '') {
            return ['state' => 'missing', 'value' => null];
        }
        if (preg_match('/^([0-9]{4})(?:-([0-9]{2}))?$/D', $value, $partial) === 1) {
            $valid = (int) $partial[1] >= 1000 && $partial[1] <= now()->format('Y')
                && (! isset($partial[2]) || ((int) $partial[2] >= 1 && (int) $partial[2] <= 12 && $value <= now()->format('Y-m')));

            return ['state' => $valid ? 'missing' : 'invalid', 'value' => null];
        }
        if (preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $value, $parts) !== 1
            || (int) $parts[1] < 1000 || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            || $value > now()->toDateString()) {
            return ['state' => 'invalid', 'value' => null];
        }

        return ['state' => 'available', 'value' => $value];
    }

    /** @return array{status: MatchStatus, reason_code: string} */
    private function result(MatchStatus $status, string $reason): array
    {
        return ['status' => $status, 'reason_code' => $reason];
    }
}
