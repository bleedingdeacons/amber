<?php

declare(strict_types=1);

namespace Amber\Admin\IntergroupMeetings;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use Unity\IntergroupMeetings\Interfaces\GroupAttendanceFinder;
use Unity\IntergroupMeetings\Interfaces\OfficerAttendanceFinder;

/**
 * The past meetings the attendance and report screens let someone choose from.
 */
final class AttendanceLabels
{
    /**
     * The labels of every meeting the registers hold records for, newest first.
     *
     * A label in more than one register is listed once, placed by the latest
     * meeting any of them has for it.
     *
     * @return array<int, string>
     */
    public static function newestFirst(GroupAttendanceFinder|OfficerAttendanceFinder ...$registers): array
    {
        $latest = [];

        foreach ($registers as $register) {
            foreach ($register->meetingLabels() as ['label' => $label, 'meetingId' => $meetingId]) {
                $latest[$label] = max($latest[$label] ?? 0, $meetingId);
            }
        }

        arsort($latest);

        // PHP turns a key such as '2025' into an integer.
        return array_map('strval', array_keys($latest));
    }
}
