<?php

declare(strict_types=1);

use App\Enums\Promises\DeadlineType;
use App\Services\Promises\PromiseDeadlinePeriod;

it('normalizes recorded deadline precision to Gregorian civil bounds', function (DeadlineType $type, mixed $value, string $start, string $end): void {
    $period = PromiseDeadlinePeriod::fromRecorded($type, $value);
    expect($period?->startOn)->toBe($start)->and($period?->endOn)->toBe($end);
})->with([
    'exact leap day' => [DeadlineType::Exact, '2028-02-29', '2028-02-29', '2028-02-29'],
    'month containing leap day' => [DeadlineType::Month, '2028-02', '2028-02-01', '2028-02-29'],
    'ordinary month' => [DeadlineType::Month, '2027-02', '2027-02-01', '2027-02-28'],
    'full year' => [DeadlineType::Year, '2028', '2028-01-01', '2028-12-31'],
    'range crossing year' => [DeadlineType::Range, ['from' => '2027-12-31', 'to' => '2028-01-02'], '2027-12-31', '2028-01-02'],
    'days after anchor' => [DeadlineType::Relative, ['amount' => 1, 'unit' => 'day', 'anchor_on' => '2028-02-28'], '2028-02-29', '2028-02-29'],
    'seven days per week' => [DeadlineType::Relative, ['amount' => 2, 'unit' => 'week', 'anchor_on' => '2027-12-26'], '2028-01-09', '2028-01-09'],
    'month no overflow' => [DeadlineType::Relative, ['amount' => 1, 'unit' => 'month', 'anchor_on' => '2028-01-31'], '2028-02-29', '2028-02-29'],
    'year no overflow' => [DeadlineType::Relative, ['amount' => 1, 'unit' => 'year', 'anchor_on' => '2028-02-29'], '2029-02-28', '2029-02-28'],
]);

it('does not invent usable dates for unsupported or ungrounded records', function (DeadlineType $type, mixed $value): void {
    expect(PromiseDeadlinePeriod::fromRecorded($type, $value))->toBeNull();
})->with([
    'vague' => [DeadlineType::None, null],
    'impossible leap day' => [DeadlineType::Exact, '2027-02-29'],
    'not canonical' => [DeadlineType::Exact, '2028-2-01'],
    'no anchor' => [DeadlineType::Relative, ['amount' => 30, 'unit' => 'day']],
    'invalid relative unit' => [DeadlineType::Relative, ['amount' => 2, 'unit' => 'quarter', 'anchor_on' => '2028-01-01']],
    'reversed range' => [DeadlineType::Range, ['from' => '2028-01-02', 'to' => '2028-01-01']],
    'too early for storage' => [DeadlineType::Exact, '0999-12-31'],
    'overflows storage' => [DeadlineType::Relative, ['amount' => 1, 'unit' => 'year', 'anchor_on' => '9999-01-01']],
]);
