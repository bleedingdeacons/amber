<?php

declare(strict_types=1);

namespace Amber\Admin\IntergroupMeetings;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * The meetings one group or service position was at.
 */
final readonly class AttendanceHistoryRow
{
    /**
     * @param string $name What the group or position is called
     * @param bool $current False when only the register still knows of it
     * @param array<string, Presence> $presence By the meeting's key; a meeting left out was missed
     */
    public function __construct(
        public string $name,
        public bool $current,
        private array $presence
    ) {
    }

    public function at(HistoryMeeting $meeting): Presence
    {
        return $this->presence[$meeting->key()] ?? Presence::Absent;
    }

    public function attended(): int
    {
        return count($this->presence);
    }
}
