<?php

declare(strict_types=1);

namespace Amber\Admin\IntergroupMeetings;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use DateTimeImmutable;
use Unity\Groups\Interfaces\GroupRepository;
use Unity\IntergroupMeetings\Interfaces\IntergroupMeetingFinder;
use Unity\IntergroupMeetings\Interfaces\IntergroupMeetingGroupAttendanceRepository;
use Unity\IntergroupMeetings\Interfaces\IntergroupMeetingOfficerAttendanceRepository;
use Unity\IntergroupMeetings\IntergroupMeetingQuery;
use Unity\Positions\Interfaces\PositionRepository;

/**
 * Puts together who was at the intergroup meetings of a period.
 *
 * Works from the attendance registers rather than the meetings, because a
 * register still has the attendance of a meeting that was since deleted. Such a
 * meeting's date comes from the label copied into its records.
 */
final readonly class AttendanceHistoryReader
{
    /** Between a meeting's title and its date in a register's label. */
    private const LABEL_SEPARATOR = ' — ';

    public function __construct(
        private IntergroupMeetingFinder $meetings,
        private IntergroupMeetingGroupAttendanceRepository $groupRegister,
        private IntergroupMeetingOfficerAttendanceRepository $officerRegister,
        private GroupRepository $groups,
        private PositionRepository $positions
    ) {
    }

    public function read(ReportPeriod $period): AttendanceHistory
    {
        $groupRecords = $this->groupRegister->findAll();
        $officerRecords = $this->officerRegister->findAll();

        // A renamed meeting has records under both names; the last wins.
        $labels = [];
        foreach ([...$groupRecords, ...$officerRecords] as $record) {
            $labels[$record->getIntergroupMeetingId()] = $record->getMeetingLabel();
        }

        $published = $this->publishedMeetings();

        $held = [];
        $undated = [];
        foreach ($labels as $id => $label) {
            $meeting = $published[$id] ?? self::meetingFromLabel($label);

            if ($meeting === null) {
                $undated[] = $label !== '' ? $label : "Unnamed ({$id})";
            } elseif ($period->covers($meeting->date)) {
                $held[$id] = $meeting;
            }
        }

        $columns = self::inOrder($held);
        $unrecorded = self::inOrder(array_filter(
            array_diff_key($published, $labels),
            static fn (HistoryMeeting $meeting): bool => $period->covers($meeting->date)
        ));

        $groupNames = [];
        foreach ($this->groups->findAll() as $group) {
            $groupNames[$group->getId()] = $group->getTitle();
        }

        $positionNames = [];
        foreach ($this->positions->findAll() as $position) {
            $positionNames[$position->getId()] = $position->getLongName();
        }

        $groupPresence = [];
        $formerGroups = [];
        foreach ($groupRecords as $record) {
            $meeting = $held[$record->getIntergroupMeetingId()] ?? null;
            if ($meeting !== null) {
                $groupPresence[$record->getGroupId()][$meeting->key()]
                    = $record->isGsrProxy() ? Presence::Proxy : Presence::Attended;
                $formerGroups[$record->getGroupId()] = $record->getMeetingGroup();
            }
        }

        $positionPresence = [];
        $formerPositions = [];
        foreach ($officerRecords as $record) {
            $meeting = $held[$record->getIntergroupMeetingId()] ?? null;
            if ($meeting !== null) {
                // The register calls the position the officer.
                $positionPresence[$record->getOfficerId()][$meeting->key()] = Presence::Attended;
                $formerPositions[$record->getOfficerId()] = $record->getPositionName();
            }
        }

        return new AttendanceHistory(
            array_values($columns),
            self::rows($groupNames, $formerGroups, $groupPresence),
            self::rows($positionNames, $formerPositions, $positionPresence),
            // One entered twice has its attendance on the other.
            array_values(array_map(
                static fn (HistoryMeeting $meeting): string => $meeting->label(),
                array_diff_key($unrecorded, $columns)
            )),
            array_values(array_unique($undated))
        );
    }

    /**
     * Every published meeting with a date, by its ID.
     *
     * @return array<int, HistoryMeeting>
     */
    private function publishedMeetings(): array
    {
        $published = [];

        foreach ($this->meetings->find(new IntergroupMeetingQuery()) as $meeting) {
            $date = self::date('Y-m-d', $meeting->getDate());

            if ($date !== null) {
                $published[$meeting->getId()] = new HistoryMeeting($meeting->getTitle(), $date);
            }
        }

        return $published;
    }

    /**
     * Each meeting once, by its key, oldest first.
     *
     * @param array<int, HistoryMeeting> $meetings
     * @return array<string, HistoryMeeting>
     */
    private static function inOrder(array $meetings): array
    {
        $byKey = [];

        foreach ($meetings as $meeting) {
            $byKey[$meeting->key()] = $meeting;
        }

        ksort($byKey);

        return $byKey;
    }

    /**
     * A row for everyone there is, and everyone who attended but is gone.
     *
     * @param array<int, string> $current Names by ID
     * @param array<int, string> $recorded Names by ID, as the register has them
     * @param array<int, array<string, Presence>> $presence By ID, then the meeting's key
     * @return array<int, AttendanceHistoryRow>
     */
    private static function rows(array $current, array $recorded, array $presence): array
    {
        $rows = [];

        foreach ($current + $recorded as $id => $name) {
            $rows[] = new AttendanceHistoryRow(
                $name !== '' ? $name : "Unnamed ({$id})",
                isset($current[$id]),
                $presence[$id] ?? []
            );
        }

        usort(
            $rows,
            static fn (AttendanceHistoryRow $a, AttendanceHistoryRow $b): int => strnatcasecmp($a->name, $b->name)
        );

        return $rows;
    }

    /**
     * The meeting a label was made from: "Title — January 5, 2026", or the
     * date alone.
     */
    private static function meetingFromLabel(string $label): ?HistoryMeeting
    {
        $parts = explode(self::LABEL_SEPARATOR, $label);
        $date = self::date('F j, Y', (string) array_pop($parts));

        return $date === null ? null : new HistoryMeeting(implode(self::LABEL_SEPARATOR, $parts), $date);
    }

    private static function date(string $format, string $text): ?DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!' . $format, $text);

        return $date !== false && $date->format($format) === $text ? $date : null;
    }
}
