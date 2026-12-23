<?php

declare(strict_types=1);

namespace Amber\Tests\Unit\Admin\Members;

use Amber\Admin\Members\MemberSortValues;
use BleedingDeacons\WpMocks\WpState;
use Unity\Groups\Interfaces\Group;
use Unity\Groups\Interfaces\GroupFactory;
use Unity\Meetings\Interfaces\Meeting;
use Unity\Members\Interfaces\Member;
use Unity\Members\Interfaces\MemberLookup;
use Unity\Positions\Interfaces\Position;
use Unity\Positions\Interfaces\PositionFactory;
use Unity\Testing\Doubles\InMemoryMemberFinder;

/*
 * Tests for the values the Members list sorts by. SortValueRefresherTest
 * covers when they are stored.
 */

covers(MemberSortValues::class);

beforeEach(function () {
    $this->members = $this->createMock(MemberLookup::class);
    $this->positions = $this->createMock(PositionFactory::class);
    $this->groups = $this->createMock(GroupFactory::class);

    $this->values = new MemberSortValues($this->positions, $this->members, new InMemoryMemberFinder(), $this->groups);

    /** A member with the getters the sort values read. */
    $this->member = function (array $overrides = []): Member {
        $defaults = [
            'getId' => 42,
            'isGsr' => false,
            'getIntergroupPosition' => 0,
            'getIntergroupPositionRotation' => '',
            'getHomeGroup' => 0,
        ];

        $member = $this->createMock(Member::class);
        foreach (array_merge($defaults, $overrides) as $method => $value) {
            $member->method($method)->willReturn($value);
        }

        return $member;
    };

    $this->position = function (string $longName = 'Treasurer'): Position {
        $position = $this->createMock(Position::class);
        $position->method('getLongName')->willReturn($longName);

        return $position;
    };

    $this->group = function (string $title = 'Tuesday Group', array $meetings = []): Group {
        $group = $this->createMock(Group::class);
        $group->method('getTitle')->willReturn($title);
        $group->method('getMeetings')->willReturn($meetings);

        return $group;
    };
});

it('precomputes every sort key when saving a member', function () {
    $meeting = $this->createMock(Meeting::class);
    $meeting->method('getId')->willReturn(99);

    $this->members->method('findById')->willReturn(($this->member)([
        'isGsr' => true,
        'getIntergroupPosition' => 7,
        'getIntergroupPositionRotation' => '01/03/2027',
        'getHomeGroup' => 3,
    ]));
    $this->positions->method('createFromSource')->willReturn(($this->position)('Treasurer'));
    $this->groups->method('createFromSource')->willReturn(($this->group)('Tuesday Group', [$meeting]));

    $this->values->update(42);

    $meta = WpState::$postMeta[42];
    expect($meta['_member_gsr_sort'])->toBe(1)
        ->and($meta['_member_position_sort_name'])->toBe('treasurer', 'lower-cased for a stable sort')
        // d/m/Y is reordered so a string sort is a chronological sort.
        ->and($meta['_member_rotation_date_sort'])->toBe('2027-03-01')
        ->and($meta['_member_homegroup_sort_name'])->toBe('tuesday group');
});

it('sorts a member with nothing set last', function () {
    $this->members->method('findById')->willReturn(($this->member)());
    $this->positions->method('createFromSource')->willReturn(null);
    $this->groups->method('createFromSource')->willReturn(null);

    $this->values->update(42);

    $meta = WpState::$postMeta[42];
    expect($meta['_member_gsr_sort'])->toBe(0)
        // A sentinel that sorts after every real name.
        ->and($meta['_member_position_sort_name'])->toBe('zzz_none')
        ->and($meta['_member_rotation_date_sort'])->toBe('zzz_none')
        ->and($meta['_member_homegroup_sort_name'])->toBe('zzz_none');
});

it('stores an unparseable rotation date as given', function () {
    $this->members->method('findById')->willReturn(
        ($this->member)(['getIntergroupPositionRotation' => 'sometime soon'])
    );
    $this->positions->method('createFromSource')->willReturn(null);
    $this->groups->method('createFromSource')->willReturn(null);

    $this->values->update(42);

    expect(WpState::$postMeta[42]['_member_rotation_date_sort'])->toBe('sometime soon');
});

it('writes no metadata for a member that cannot be loaded', function () {
    $this->members->method('findById')->willReturn(null);

    $this->values->update(42);

    expect(WpState::$postMeta)->not->toHaveKey(42);
});

it('can backfill every member at once, drafts included', function () {
    $members = [($this->member)(['getId' => 1]), ($this->member)(['getId' => 2])];
    $finder = new InMemoryMemberFinder($members, drafts: [2]);
    $this->members->method('findById')->willReturnCallback(static fn (int $id): Member => $members[$id - 1]);
    $this->positions->method('createFromSource')->willReturn(null);
    $this->groups->method('createFromSource')->willReturn(null);

    expect((new MemberSortValues($this->positions, $this->members, $finder, $this->groups))->updateAll())->toBe(2)
        ->and(WpState::$postMeta)->toHaveKeys([1, 2]);
});
