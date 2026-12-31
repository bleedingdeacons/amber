<?php

declare(strict_types=1);

namespace Amber\Admin\IntergroupMeetings;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use DateTimeImmutable;

/**
 * An intergroup meeting as a column of the attendance history.
 */
final readonly class HistoryMeeting
{
    public function __construct(
        public string $title,
        public DateTimeImmutable $date
    ) {
    }

    /**
     * What makes two records belong to the same meeting.
     *
     * Not the ID: a meeting deleted and entered again gets a new one.
     */
    public function key(): string
    {
        return $this->date->format('Y-m-d') . ' ' . $this->title;
    }

    public function label(): string
    {
        return trim($this->title . ', ' . $this->date->format('j F Y'), ', ');
    }
}
