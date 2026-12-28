<?php

declare(strict_types=1);

namespace App\Services\Promises;

use DateTimeZone;
use DateTimeImmutable;
use App\Enums\Promises\DeadlineType;
use Illuminate\Support\Facades\Date;
use App\Enums\Promises\DeadlineState;
use App\Enums\Promises\AssessmentStatus;

/**
 * Inclusive Gregorian DATE bounds for indexing, never replacement source text.
 * Do civil arithmetic without a UTC conversion or DST adjustment.
 */
final readonly class PromiseDeadlinePeriod
{
    public const string TIMEZONE = 'Asia/Damascus';

    public const int MAX_WINDOW_DAYS = 366;

    public const array CLOSED_ASSESSMENTS = [AssessmentStatus::Fulfilled->value, AssessmentStatus::Withdrawn->value];

    public function __construct(public string $startOn, public string $endOn)
    {
    }

    public static function fromRecorded(DeadlineType $type, mixed $value): ?self
    {
        return match ($type) {
            DeadlineType::Exact => self::bounds($value, $value),
            DeadlineType::Month => self::month($value),
            DeadlineType::Year => is_string($value) && preg_match('/\A[1-9][0-9]{3}\z/', $value) === 1
                ? new self($value.'-01-01', $value.'-12-31') : null,
            DeadlineType::Range => is_array($value) ? self::bounds($value['from'] ?? null, $value['to'] ?? null) : null,
            DeadlineType::Relative => self::relative($value),
            DeadlineType::None => null,
        };
    }

    public static function today(): string
    {
        return Date::now(self::TIMEZONE)->toDateString();
    }

    public static function validWindow(mixed $from, mixed $to): bool
    {
        $start = self::civilDate($from);
        $end = self::civilDate($to);

        return $start !== null && $end !== null && $start <= $end
            && $start->diff($end)->days < self::MAX_WINDOW_DAYS;
    }

    public function stateOn(string $today, string $assessment): DeadlineState
    {
        return match (true) {
            $today < $this->startOn => DeadlineState::Upcoming,
            $today <= $this->endOn => DeadlineState::InWindow,
            in_array($assessment, self::CLOSED_ASSESSMENTS, true) => DeadlineState::Past,
            default => DeadlineState::Overdue,
        };
    }

    /** @return array{deadline_start_on: string, deadline_end_on: string} */
    public function columns(): array
    {
        return ['deadline_start_on' => $this->startOn, 'deadline_end_on' => $this->endOn];
    }

    private static function bounds(mixed $from, mixed $to): ?self
    {
        $start = self::civilDate($from);
        $end = self::civilDate($to);

        return $start !== null && $end !== null && $start <= $end
            ? new self($start->format('Y-m-d'), $end->format('Y-m-d')) : null;
    }

    private static function month(mixed $value): ?self
    {
        $first = is_string($value) ? self::civilDate($value.'-01') : null;

        return $first !== null ? new self($first->format('Y-m-d'), $first->format('Y-m-t')) : null;
    }

    private static function relative(mixed $value): ?self
    {
        if (! is_array($value)) {
            return null;
        }
        $anchor = self::civilDate($value['anchor_on'] ?? null);
        $amount = filter_var($value['amount'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000]]);
        if ($anchor === null || $amount === false) {
            return null;
        }
        $due = match ($value['unit'] ?? null) {
            'day' => $anchor->modify('+'.$amount.' days'),
            'week' => $anchor->modify('+'.($amount * 7).' days'),
            'month' => self::addMonths($anchor, $amount),
            'year' => self::addMonths($anchor, $amount * 12),
            default => null,
        };
        $date = $due?->format('Y-m-d');

        return self::bounds($date, $date);
    }

    private static function addMonths(DateTimeImmutable $anchor, int $months): DateTimeImmutable
    {
        // Clamp January 31 + one month to February's last day, never March.
        $first = $anchor->modify('first day of this month')->modify('+'.$months.' months');
        $day = min((int) $anchor->format('j'), (int) $first->format('t'));

        return $first->setDate((int) $first->format('Y'), (int) $first->format('n'), $day);
    }

    private static function civilDate(mixed $date): ?DateTimeImmutable
    {
        if (! is_string($date) || preg_match('/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}\z/', $date) !== 1) {
            return null;
        }
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));

        return $parsed !== false && $parsed->format('Y-m-d') === $date ? $parsed : null;
    }
}
