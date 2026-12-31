<?php

declare(strict_types=1);

namespace Amber\Tests\Unit\Admin\IntergroupMeetings;

use Amber\Admin\IntergroupMeetings\AttendanceHistory;
use Amber\Admin\IntergroupMeetings\AttendanceHistoryReader;
use Amber\Admin\IntergroupMeetings\AttendanceHistoryReport;
use Amber\Admin\IntergroupMeetings\AttendanceHistoryRow;
use Amber\Admin\IntergroupMeetings\HistoryMeeting;
use Amber\Admin\IntergroupMeetings\Presence;
use Amber\Admin\IntergroupMeetings\ReportPeriod;
use BleedingDeacons\WpMocks\WpState;
use DateTimeImmutable;
use Unity\IntergroupMeetings\Interfaces\IntergroupMeeting;
use Unity\IntergroupMeetings\Interfaces\IntergroupMeetingGroupAttendance;
use Unity\IntergroupMeetings\Interfaces\IntergroupMeetingGroupAttendanceRepository;
use Unity\IntergroupMeetings\Interfaces\IntergroupMeetingOfficerAttendance;
use Unity\IntergroupMeetings\Interfaces\IntergroupMeetingOfficerAttendanceRepository;
use Unity\Testing\Doubles\GroupStub;
use Unity\Testing\Doubles\InMemoryGroupRepository;
use Unity\Testing\Doubles\InMemoryIntergroupMeetingFinder;
use Unity\Testing\Doubles\InMemoryPositionRepository;
use Unity\Testing\Doubles\PositionStub;

covers(
    AttendanceHistory::class,
    AttendanceHistoryReader::class,
    AttendanceHistoryReport::class,
    AttendanceHistoryRow::class,
    HistoryMeeting::class,
    Presence::class,
    ReportPeriod::class
);

beforeEach(function () {
    WpState::$now = '2026-12-31 15:30:00';

    $this->meetings = [];
    $this->groups = [new GroupStub(1, 'Tuesday Group'), new GroupStub(2, 'Early Risers')];
    $this->positions = [new PositionStub(11, 'Treasurer'), new PositionStub(12, 'Chair')];
    $this->groupRecords = [];
    $this->officerRecords = [];

    $this->hold = function (int $id, string $date, string $title = 'Intergroup'): void {
        $meeting = $this->createStub(IntergroupMeeting::class);
        $meeting->method('getId')->willReturn($id);
        $meeting->method('getTitle')->willReturn($title);
        $meeting->method('getDate')->willReturn($date);
        $this->meetings[] = $meeting;
    };

    $this->groupCame = function (int $meetingId, string $label, int $groupId, string $name = '', bool $proxy = false): void {
        $record = $this->createStub(IntergroupMeetingGroupAttendance::class);
        $record->method('getIntergroupMeetingId')->willReturn($meetingId);
        $record->method('getMeetingLabel')->willReturn($label);
        $record->method('getGroupId')->willReturn($groupId);
        $record->method('getMeetingGroup')->willReturn($name);
        $record->method('isGsrProxy')->willReturn($proxy);
        $record->method('getGsrName')->willReturn('Gill G');
        $record->method('getGsrProxyName')->willReturn('Percy P');
        $this->groupRecords[] = $record;
    };

    $this->positionCame = function (int $meetingId, string $label, int $positionId, string $name = ''): void {
        $record = $this->createStub(IntergroupMeetingOfficerAttendance::class);
        $record->method('getIntergroupMeetingId')->willReturn($meetingId);
        $record->method('getMeetingLabel')->willReturn($label);
        $record->method('getOfficerId')->willReturn($positionId);
        $record->method('getPositionName')->willReturn($name);
        $record->method('getOfficerName')->willReturn('Olive O');
        $this->officerRecords[] = $record;
    };

    $this->reader = function (): AttendanceHistoryReader {
        $groupRegister = $this->createStub(IntergroupMeetingGroupAttendanceRepository::class);
        $groupRegister->method('findAll')->willReturn($this->groupRecords);
        $officerRegister = $this->createStub(IntergroupMeetingOfficerAttendanceRepository::class);
        $officerRegister->method('findAll')->willReturn($this->officerRecords);

        return new AttendanceHistoryReader(
            new InMemoryIntergroupMeetingFinder($this->meetings),
            $groupRegister,
            $officerRegister,
            new InMemoryGroupRepository($this->groups),
            new InMemoryPositionRepository($this->positions)
        );
    };

    $this->read = fn (string $from = '2026-01-01', string $to = '2026-12-31'): AttendanceHistory => ($this->reader)()
        ->read(ReportPeriod::between($from, $to, new DateTimeImmutable('2026-12-31')));

    $this->render = function (string $from = '2026-01-01', string $to = '2026-12-31'): string {
        $_GET = ['from' => $from, 'to' => $to];

        return $this->capture(
            fn () => (new AttendanceHistoryReport(($this->reader)()))->render(['page' => 'intergroup-reports'])
        );
    };

    /** Each row as "name: marks", a dot for a meeting missed. */
    $this->grid = static fn (AttendanceHistory $history, array $rows): array => array_map(
        static fn (AttendanceHistoryRow $row): string => $row->name . ': ' . implode('', array_map(
            static fn (HistoryMeeting $meeting): string => $row->at($meeting)->mark() ?: '.',
            $history->meetings
        )),
        $rows
    );
});

// ── What it reads ────────────────────────────────────────────────

it('lists every group and position by name against the meetings in order', function () {
    ($this->hold)(6, '2026-03-02');
    ($this->hold)(5, '2026-01-05');
    ($this->groupCame)(6, 'Intergroup — March 2, 2026', 1);
    ($this->groupCame)(5, 'Intergroup — January 5, 2026', 1, proxy: true);
    ($this->positionCame)(5, 'Intergroup — January 5, 2026', 11);

    $history = ($this->read)();

    expect(($this->grid)($history, $history->groups))->toBe(['Early Risers: ..', 'Tuesday Group: P✓'])
        ->and(($this->grid)($history, $history->positions))->toBe(['Chair: ..', 'Treasurer: ✓.'])
        ->and($history->groups[1]->attended())->toBe(2);
});

it('leaves out meetings outside the period', function () {
    ($this->hold)(5, '2025-12-31');
    ($this->hold)(6, '2026-01-01');
    ($this->groupCame)(5, 'Intergroup — December 31, 2025', 1);
    ($this->groupCame)(6, 'Intergroup — January 1, 2026', 2);

    $history = ($this->read)();

    expect(($this->grid)($history, $history->groups))->toBe(['Early Risers: ✓', 'Tuesday Group: .']);
});

it('keeps the attendance of a meeting since deleted', function () {
    ($this->groupCame)(5, 'Intergroup — Special — January 5, 2026', 1);
    ($this->positionCame)(6, 'March 2, 2026', 11);

    $history = ($this->read)();

    expect(array_map(fn (HistoryMeeting $meeting) => $meeting->label(), $history->meetings))
        ->toBe(['Intergroup — Special, 5 January 2026', '2 March 2026'])
        ->and(($this->grid)($history, $history->groups))->toContain('Tuesday Group: ✓.');
});

it('goes by what a meeting is called now, whatever its records say', function () {
    ($this->hold)(5, '2026-02-02', 'February Intergroup');
    ($this->groupCame)(5, 'Intergroup — January 5, 2025', 1);
    ($this->groupCame)(5, 'February Intergroup — February 2, 2026', 2);

    $history = ($this->read)();

    expect($history->meetings)->toHaveCount(1)
        ->and($history->meetings[0]->label())->toBe('February Intergroup, 2 February 2026')
        ->and(($this->grid)($history, $history->groups))->toBe(['Early Risers: ✓', 'Tuesday Group: ✓']);
});

it('counts a meeting that was deleted and entered again once', function () {
    ($this->hold)(9, '2026-01-05');
    ($this->groupCame)(5, 'Intergroup — January 5, 2026', 1);
    ($this->groupCame)(9, 'Intergroup — January 5, 2026', 1);
    ($this->groupCame)(9, 'Intergroup — January 5, 2026', 2);

    $history = ($this->read)();

    expect($history->meetings)->toHaveCount(1)
        ->and($history->groups[1]->attended())->toBe(1);
});

it('keeps two meetings on the same day apart', function () {
    ($this->hold)(5, '2026-01-05', 'Intergroup');
    ($this->hold)(6, '2026-01-05', 'Extraordinary');
    ($this->groupCame)(5, 'Intergroup — January 5, 2026', 1);
    ($this->groupCame)(6, 'Extraordinary — January 5, 2026', 2);

    expect(($this->read)()->meetings)->toHaveCount(2);
});

it('lists a group and a position that are gone if they attended in the period', function () {
    ($this->hold)(5, '2026-01-05');
    ($this->groupCame)(5, 'Intergroup — January 5, 2026', 99, 'Closed Group');
    ($this->positionCame)(5, 'Intergroup — January 5, 2026', 98, 'Archivist');
    ($this->groupCame)(4, 'Intergroup — January 5, 2020', 97, 'Long Gone');

    $history = ($this->read)();

    expect(($this->grid)($history, $history->groups))->toBe(['Closed Group: ✓', 'Early Risers: .', 'Tuesday Group: .'])
        ->and($history->groups[0]->current)->toBeFalse()
        ->and($history->groups[1]->current)->toBeTrue()
        ->and(($this->grid)($history, $history->positions))->toContain('Archivist: ✓');
});

it('names the meetings it left out rather than counting them against anyone', function () {
    ($this->hold)(5, '2026-01-05');
    ($this->hold)(6, '2026-02-02');
    ($this->hold)(7, '2025-02-02');
    ($this->hold)(8, '', 'No date yet');
    ($this->groupCame)(5, 'Intergroup — January 5, 2026', 1);
    ($this->groupCame)(8, 'No date yet', 1);

    $history = ($this->read)();

    expect($history->meetings)->toHaveCount(1)
        ->and($history->unrecorded)->toBe(['Intergroup, 2 February 2026'])
        ->and($history->undated)->toBe(['No date yet']);
});

// ── What it shows ────────────────────────────────────────────────

it('shows the grid with totals', function () {
    ($this->hold)(5, '2026-01-05');
    ($this->hold)(6, '2026-03-02');
    ($this->groupCame)(5, 'Intergroup — January 5, 2026', 1);
    ($this->groupCame)(6, 'Intergroup — March 2, 2026', 1, proxy: true);
    ($this->groupCame)(6, 'Intergroup — March 2, 2026', 2);

    $html = ($this->render)();

    expect($html)->toContain('Intergroup attendance, 1 January 2026 to 31 December 2026')
        ->toContain('title="Tuesday Group, 2 March 2026: Attended by proxy"')
        ->toContain('title="Early Risers, 5 January 2026: Did not attend"')
        ->toContain('<span class="ah-count">1</span><span class="ah-bar" style="height:20px">')
        ->toContain('<span class="ah-count">2</span><span class="ah-bar" style="height:40px">')
        ->toContain('<td class="ah-total">1</td><td class="ah-rate"><span class="ah-percent">50%</span>')
        ->toContain('2 meetings. On average 1.5 groups attended. 0 of 2 attended no meetings.')
        ->toContain('2 meetings. On average 0 positions attended. 2 of 2 attended no meetings.');
});

it('never names the people who attended', function () {
    ($this->hold)(5, '2026-01-05');
    ($this->groupCame)(5, 'Intergroup — January 5, 2026', 1, proxy: true);
    ($this->positionCame)(5, 'Intergroup — January 5, 2026', 11);

    expect(($this->render)())->toContain('Tuesday Group')
        ->not->toContain('Gill G')
        ->not->toContain('Percy P')
        ->not->toContain('Olive O');
});

it('says so when nothing is recorded', function () {
    ($this->hold)(5, '2026-01-05');

    expect(($this->render)())->toContain('No attendance is recorded for this period.')
        ->toContain('Left out, as nobody is recorded as attending: Intergroup, 5 January 2026.')
        ->not->toContain('<table');
});

it('copes with there being no positions', function () {
    $this->positions = [];
    ($this->hold)(5, '2026-01-05');
    ($this->groupCame)(5, 'Intergroup — January 5, 2026', 1);

    expect(($this->render)())->toContain('There are none.');
});

it('fits many meetings on a printed page', function (int $count, bool $squeezed) {
    foreach (range(1, $count) as $id) {
        $date = (new DateTimeImmutable('2020-01-01'))->modify("+{$id} months");
        ($this->hold)($id, $date->format('Y-m-d'));
        ($this->groupCame)($id, 'Intergroup — ' . $date->format('F j, Y'), 1);
    }

    expect(str_contains(($this->render)('2020-01-01'), 'ah-many'))->toBe($squeezed);
})->with([[24, false], [25, true]]);

it('offers the dates it is showing', function () {
    $html = ($this->render)('2026-02-01', '2026-06-30');

    expect($html)->toContain('lang="en-GB" name="from" value="2026-02-01"')
        ->toContain('lang="en-GB" name="to" value="2026-06-30"')
        ->toContain('data-file-name="Intergroup attendance 2026-02-01 to 2026-06-30"')
        ->toContain('name="page" value="intergroup-reports"');
});

it('falls back to the last year when the dates are not text', function () {
    $_GET = ['from' => ['2026-02-01'], 'to' => ['x']];
    $html = $this->capture(fn () => (new AttendanceHistoryReport(($this->reader)()))->render([]));

    expect($html)->toContain('aria-current="true">1 year</a>');
});
