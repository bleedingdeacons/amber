<?php

declare(strict_types=1);

namespace Amber\Tests\Unit\Admin\IntergroupMeetings;

use Amber\Admin\IntergroupMeetings\ReportPeriod;
use DateTimeImmutable;

covers(ReportPeriod::class);

/** @return array{string, string} */
function periodBetween(string $from, string $to): array
{
    $period = ReportPeriod::between($from, $to, new DateTimeImmutable('2026-12-31 15:30'));

    return [$period->from->format('Y-m-d'), $period->to->format('Y-m-d')];
}

it('works out the period asked for', function (string $from, string $to, array $expected) {
    expect(periodBetween($from, $to))->toBe($expected);
})->with([
    'both dates' => ['2026-02-01', '2026-06-30', ['2026-02-01', '2026-06-30']],
    'neither, so the last year' => ['', '', ['2026-01-01', '2026-12-31']],
    'only the end, so the year up to it' => ['', '2025-06-30', ['2024-07-01', '2025-06-30']],
    'only the start, so up to today' => ['2026-10-01', '', ['2026-10-01', '2026-12-31']],
    'the wrong way round' => ['2026-06-30', '2026-02-01', ['2026-02-01', '2026-06-30']],
    'an end yet to come' => ['2026-10-01', '2027-06-30', ['2026-10-01', '2026-12-31']],
    'both yet to come' => ['2027-02-01', '2027-06-30', ['2026-12-31', '2026-12-31']],
    'a day that does not exist' => ['2026-02-31', '2026-06-30', ['2025-07-01', '2026-06-30']],
    'not a date' => ['<script>', "' OR 1=1", ['2026-01-01', '2026-12-31']],
]);

it('covers its first and last day', function () {
    $period = ReportPeriod::between('2026-02-01', '2026-06-30', new DateTimeImmutable('2026-12-31'));

    expect($period->covers(new DateTimeImmutable('2026-01-31')))->toBeFalse()
        ->and($period->covers(new DateTimeImmutable('2026-02-01')))->toBeTrue()
        ->and($period->covers(new DateTimeImmutable('2026-06-30')))->toBeTrue()
        ->and($period->covers(new DateTimeImmutable('2026-07-01')))->toBeFalse();
});
