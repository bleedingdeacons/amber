<?php

declare(strict_types=1);

namespace Amber\Admin\IntergroupMeetings;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use Unity\Core\RecordStatus;
use Unity\IntergroupMeetings\Interfaces\IntergroupMeeting;
use Unity\IntergroupMeetings\Interfaces\IntergroupMeetingFinder;
use Unity\IntergroupMeetings\Interfaces\IntergroupMeetingRepository;
use Unity\IntergroupMeetings\IntergroupMeetingQuery;

use function update_post_meta;

/**
 * The values the Intergroup Meetings list sorts by.
 *
 * As with positions, every meeting needs every value: a list sorted by a key a
 * post does not have leaves that post out.
 *
 * Storing them never touches the attendance registers. Those record who came,
 * and rebuilding the values of every past meeting must not rewrite them.
 */
class IntergroupMeetingSortValues
{
    /** Stands in for an empty value, and sorts after every real one. */
    private const NONE = 'zzz_none';

    public function __construct(
        private readonly IntergroupMeetingRepository $repository,
        private readonly IntergroupMeetingFinder $finder
    ) {
    }

    /**
     * Store the sort values of every intergroup meeting
     *
     * @return int Number of meetings updated
     */
    public function updateAll(): int
    {
        // Drafts too: the list shows them.
        $meetings = $this->finder->find(new IntergroupMeetingQuery(status: RecordStatus::Any));

        foreach ($meetings as $meeting) {
            $this->store($meeting);
        }

        return count($meetings);
    }

    /**
     * Store the sort values of one intergroup meeting, as it is now
     *
     * @param int $meetingId The intergroup meeting ID
     */
    public function update(int $meetingId): void
    {
        $meeting = $this->repository->findById($meetingId);

        // Deleting a meeting clears its fields, which counts as a change to it.
        if ($meeting !== null) {
            $this->store($meeting);
        }
    }

    private function store(IntergroupMeeting $meeting): void
    {
        $meetingId = $meeting->getId();
        $date = $meeting->getDate();
        $attendees = count($meeting->getGroupAttendees()) + count($meeting->getOfficersAttending());

        update_post_meta($meetingId, '_intergroup_meeting_date_sortable', $date !== '' ? $date : self::NONE);
        update_post_meta($meetingId, '_intergroup_meeting_attendee_count', $attendees);
    }
}
