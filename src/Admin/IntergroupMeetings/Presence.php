<?php

declare(strict_types=1);

namespace Amber\Admin\IntergroupMeetings;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Whether a group or position was at a meeting.
 */
enum Presence: string
{
    case Attended = 'attended';
    case Proxy = 'proxy';
    case Absent = 'absent';

    public function label(): string
    {
        return match ($this) {
            self::Attended => 'Attended',
            self::Proxy => 'Attended by proxy',
            self::Absent => 'Did not attend',
        };
    }

    /** So that a printout without colour still says which is which. */
    public function mark(): string
    {
        return match ($this) {
            self::Attended => '✓',
            self::Proxy => 'P',
            self::Absent => '',
        };
    }
}
