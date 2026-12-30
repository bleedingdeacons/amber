<?php

declare(strict_types=1);

namespace Amber\Tests\Unit\Admin\IntergroupMeetings;

use Amber\Admin\IntergroupMeetings\IntergroupMeetingSortValues;
use BleedingDeacons\WpMocks\WpState;
use Unity\IntergroupMeetings\Interfaces\IntergroupMeeting;
use Unity\IntergroupMeetings\Interfaces\IntergroupMeetingRepository;
use Unity\Testing\Doubles\InMemoryIntergroupMeetingFinder;

/*
 * Tests for the values the Intergroup Meetings list sorts by.
 * SortValueRefresherTest covers when they are stored.
 */

covers(IntergroupMeetingSortValues::class);

beforeEach(function () {
    $this->repository = $this->createMock(IntergroupMeetingRepository::class);
    $this->values = new IntergroupMeetingSortValues($this->repository, new InMemoryIntergroupMeetingFinder());

    $this->meeting = function (int $id, string $date, array $groups = [], array $officers = []): IntergroupMeeting {
        $meeting = $this->createMock(IntergroupMeeting::class);
        $meeting->method('getId')->willReturn($id);
        $meeting->method('getDate')->willReturn($date);
        $meeting->method('getGroupAttendees')->willReturn($groups);
        $meeting->method('getOfficersAttending')->willReturn($officers);

        return $meeting;
    };
});

it('stores the date and the number attending', function () {
    $this->repository->method('findById')->willReturn(($this->meeting)(1, '2026-03-10', [2, 3], [11]));

    $this->values->update(1);

    expect(WpState::$postMeta[1])->toBe([
        '_intergroup_meeting_date_sortable'  => '2026-03-10',
        '_intergroup_meeting_attendee_count' => 3,
    ]);
});

it('stores something for a meeting with no date, so that sorting still lists it', function () {
    WpState::$postMeta[1]['_intergroup_meeting_date_sortable'] = '2020-01-01';
    $this->repository->method('findById')->willReturn(($this->meeting)(1, ''));

    $this->values->update(1);

    expect(WpState::$postMeta[1]['_intergroup_meeting_date_sortable'])->toBe('zzz_none')
        ->and('zzz_none' > '9999-12-31')->toBeTrue()
        ->and(WpState::$postMeta[1]['_intergroup_meeting_attendee_count'])->toBe(0);
});

it('stores nothing for a meeting that has been deleted', function () {
    $this->repository->method('findById')->willReturn(null);

    $this->values->update(1);

    expect(WpState::$postMeta)->toBe([]);
});

it('stores the values of every meeting, drafts included', function () {
    $meetings = [($this->meeting)(1, '2026-01-01'), ($this->meeting)(2, '2026-02-01')];
    $values = new IntergroupMeetingSortValues(
        $this->repository,
        new InMemoryIntergroupMeetingFinder($meetings, drafts: [2])
    );

    expect($values->updateAll())->toBe(2)
        ->and(WpState::$postMeta[1]['_intergroup_meeting_date_sortable'])->toBe('2026-01-01')
        ->and(WpState::$postMeta[2]['_intergroup_meeting_date_sortable'])->toBe('2026-02-01');
});
