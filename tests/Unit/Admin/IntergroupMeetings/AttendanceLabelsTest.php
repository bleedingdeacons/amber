<?php

declare(strict_types=1);

namespace Amber\Tests\Unit\Admin\IntergroupMeetings;

use Amber\Admin\IntergroupMeetings\AttendanceLabels;
use Unity\IntergroupMeetings\Interfaces\GroupAttendanceFinder;

/*
 * Tests for the list of past meetings the attendance and report screens offer.
 */

covers(AttendanceLabels::class);

/** @param array<int, array{string, int}> $labels */
function attendanceLabelsRegister(array $labels): GroupAttendanceFinder
{
    $register = test()->createMock(GroupAttendanceFinder::class);
    $register->method('meetingLabels')->willReturn(array_map(
        static fn (array $label): array => ['label' => $label[0], 'meetingId' => $label[1]],
        $labels
    ));

    return $register;
}

it('merges the registers, newest meeting first', function () {
    expect(AttendanceLabels::newestFirst(
        attendanceLabelsRegister([['May IG', 5], ['March IG', 3]]),
        attendanceLabelsRegister([['April IG', 4], ['March IG', 3]]),
    ))->toBe(['May IG', 'April IG', 'March IG']);
});

it('places a label by the latest meeting either register has for it', function () {
    // Two meetings shared a name, and only officers signed in to the later one.
    expect(AttendanceLabels::newestFirst(
        attendanceLabelsRegister([['April IG', 4], ['Special', 1]]),
        attendanceLabelsRegister([['Special', 9]]),
    ))->toBe(['Special', 'April IG']);
});

it('keeps a label that is only a number as text', function () {
    expect(AttendanceLabels::newestFirst(attendanceLabelsRegister([['2025', 5]])))->toBe(['2025']);
});

it('has nothing to offer when both registers are empty', function () {
    expect(AttendanceLabels::newestFirst(attendanceLabelsRegister([]), attendanceLabelsRegister([])))->toBe([]);
});
