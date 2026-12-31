<?php

declare(strict_types=1);

namespace Amber\Admin\IntergroupMeetings;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Who was at each intergroup meeting over a period.
 */
final readonly class AttendanceHistory
{
    /**
     * @param array<int, HistoryMeeting> $meetings Those attendance was recorded at, oldest first
     * @param array<int, AttendanceHistoryRow> $groups Every group, by name
     * @param array<int, AttendanceHistoryRow> $positions Every service position, by name
     * @param array<int, string> $unrecorded Meetings in the period nobody is recorded at
     * @param array<int, string> $undated Meetings with attendance but no date to place them by
     */
    public function __construct(
        public array $meetings,
        public array $groups,
        public array $positions,
        public array $unrecorded,
        public array $undated
    ) {
    }
}
