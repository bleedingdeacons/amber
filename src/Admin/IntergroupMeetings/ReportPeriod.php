<?php

declare(strict_types=1);

namespace Amber\Admin\IntergroupMeetings;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use DateTimeImmutable;

/**
 * The days an attendance report covers, first and last included.
 */
final readonly class ReportPeriod
{
    /** How far back a report goes when nobody has said. */
    private const DEFAULT_MONTHS = 12;

    private function __construct(
        public DateTimeImmutable $from,
        public DateTimeImmutable $to
    ) {
    }

    /**
     * The period between two dates typed as Y-m-d.
     *
     * A missing or impossible date falls back to the last twelve months, and
     * dates the wrong way round are swapped. It never runs past today: nobody
     * has missed a meeting that is yet to happen.
     */
    public static function between(string $from, string $to, DateTimeImmutable $today): self
    {
        $today = $today->setTime(0, 0);
        $first = self::parse($from);
        $last = self::parse($to) ?? $today;

        if ($first !== null && $first > $last) {
            [$first, $last] = [$last, $first];
        }

        $last = min($last, $today);
        $first = min($first ?? self::monthsBefore($last, self::DEFAULT_MONTHS), $last);

        return new self($first, $last);
    }

    /** The given number of months up to today. */
    public static function lastMonths(int $months, DateTimeImmutable $today): self
    {
        $today = $today->setTime(0, 0);

        return new self(self::monthsBefore($today, $months), $today);
    }

    public function covers(DateTimeImmutable $date): bool
    {
        return $date >= $this->from && $date <= $this->to;
    }

    public function label(): string
    {
        return $this->from->format('j F Y') . ' to ' . $this->to->format('j F Y');
    }

    /** The day after the same date that many months earlier, so that a year is not a year and a day. */
    private static function monthsBefore(DateTimeImmutable $date, int $months): DateTimeImmutable
    {
        return $date->modify("-{$months} months")->modify('+1 day');
    }

    private static function parse(string $date): ?DateTimeImmutable
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        // PHP rolls 31 February over into March rather than refusing it.
        return $parsed !== false && $parsed->format('Y-m-d') === $date ? $parsed : null;
    }
}
