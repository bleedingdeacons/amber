<?php

declare(strict_types=1);

namespace Amber\Tests\Unit\Managers;

use Amber\Admin\IntergroupMeetings\IntergroupMeetingSortValues;
use Amber\Admin\Members\MemberSortValues;
use Amber\Admin\Positions\PositionSortValues;
use Amber\Managers\SortValueRefresher;
use BleedingDeacons\WpMocks\WpState;
use Unity\Core\Interfaces\Configuration;
use Unity\Members\Interfaces\Member;
use Unity\Members\Interfaces\MemberRepository;
use WP_Post;

/*
 * Tests for when the lists' sort values are stored.
 *
 * WordPress announces a save before ACF writes the fields, so each test notes
 * the save, changes the field as ACF would, and then ends the request.
 */

covers(SortValueRefresher::class);

const HELD_POSITION = 'service-layout-group_intergroup-position';

beforeEach(function () {
    $configuration = $this->createMock(Configuration::class);
    $configuration->method('getConfig')->willReturn(['FIELD_INTERGROUP_POSITION' => HELD_POSITION]);

    /** What was stored, in order, and the position field as it was then. */
    $this->stored = [];

    $memberValues = $this->createMock(MemberSortValues::class);
    $memberValues->method('update')->willReturnCallback(function (int $id): void {
        $this->stored[] = "member {$id}";
        if ($id === 666) {
            throw new \RuntimeException('unreadable');
        }
    });
    $positionValues = $this->createMock(PositionSortValues::class);
    $positionValues->method('update')->willReturnCallback(function (int $id): void {
        $this->stored[] = "position {$id}";
    });
    $intergroupMeetingValues = $this->createMock(IntergroupMeetingSortValues::class);
    $intergroupMeetingValues->method('update')->willReturnCallback(function (int $id): void {
        $this->stored[] = "intergroup meeting {$id}";
    });

    $this->members = $this->createMock(MemberRepository::class);
    $this->refresher = new SortValueRefresher(
        $configuration,
        $this->postTypes(),
        $this->members,
        $memberValues,
        $positionValues,
        $intergroupMeetingValues
    );

    $this->post = static fn (int $id, string $status = 'publish'): WP_Post =>
        new WP_Post(['ID' => $id, 'post_status' => $status]);

    $this->member = function (int $id, int $position, int $homeGroup): Member {
        $member = $this->createMock(Member::class);
        $member->method('getId')->willReturn($id);
        $member->method('getIntergroupPosition')->willReturn($position);
        $member->method('getHomeGroup')->willReturn($homeGroup);

        return $member;
    };
});

it('listens for saves and for the end of the request', function () {
    foreach (['save_post_intergroup-member', 'save_post_intergroup-position', 'save_post_tsml_group', 'save_post_intergroup-meeting', 'shutdown'] as $hook) {
        $this->assertHookAdded($hook);
    }
    foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $hook) {
        $this->assertHookAdded($hook);
    }
});

it('stores nothing until the request ends', function () {
    $this->refresher->noteMember(50, ($this->post)(50));
    $this->refresher->notePosition(7, ($this->post)(7));

    expect($this->stored)->toBe([]);

    $this->refresher->refresh();

    expect($this->stored)->toBe(['member 50', 'position 7']);
});

it('refreshes both positions when a member moves between them', function () {
    $this->setField(50, HELD_POSITION, 7);
    $this->refresher->noteMember(50, ($this->post)(50));
    $this->setField(50, HELD_POSITION, 8);

    $this->refresher->refresh();

    expect($this->stored)->toBe(['member 50', 'position 7', 'position 8']);
});

it('reads the position however ACF returns it', function (mixed $value, array $positions) {
    // Built here, because Pest only calls a closure that is a whole dataset.
    $this->setField(50, HELD_POSITION, $value instanceof \Closure ? $value() : $value);
    $this->refresher->noteMember(50, ($this->post)(50));

    $this->refresher->refresh();

    expect($this->stored)->toBe(['member 50', ...$positions]);
})->with([
    'an ID'            => [7, ['position 7']],
    'an ID as text'    => ['7', ['position 7']],
    'several'          => [[7, '8'], ['position 7', 'position 8']],
    'serialised'       => ['a:1:{i:0;s:1:"7";}', ['position 7']],
    'a post'           => [static fn (): WP_Post => new WP_Post(['ID' => 7, 'post_author' => 3]), ['position 7']],
    'a list of posts'  => [static fn (): array => [new WP_Post(['ID' => 7])], ['position 7']],
    'none'             => [null, []],
    'an empty text'    => ['', []],
]);

it('stores each record once however often it is saved', function () {
    $this->setField(50, HELD_POSITION, 7);
    $this->refresher->noteMember(50, ($this->post)(50));
    $this->refresher->noteMember(50, ($this->post)(50));
    $this->refresher->notePosition(7, ($this->post)(7));

    $this->refresher->refresh();
    $this->refresher->refresh();

    expect($this->stored)->toBe(['member 50', 'position 7']);
});

it('stores the values of an import, which saves over ajax', function () {
    WpState::$doingAjax = true;
    $this->refresher->noteMember(50, ($this->post)(50));

    $this->refresher->refresh();

    expect($this->stored)->toBe(['member 50']);
});

it('refreshes the members who show the name of what was saved', function () {
    $this->members->method('findAll')->willReturn([
        ($this->member)(1, 7, 0),
        ($this->member)(2, 0, 30),
        ($this->member)(3, 9, 31),
    ]);
    $this->refresher->notePosition(7, ($this->post)(7));
    $this->refresher->noteGroup(30, ($this->post)(30));

    $this->refresher->refresh();

    expect($this->stored)->toBe(['member 1', 'member 2', 'position 7']);
});

it('reads no members when nothing they name was saved', function () {
    $this->members->expects($this->never())->method('findAll');

    $this->refresher->noteMember(50, ($this->post)(50));
    $this->refresher->refresh();
});

it('stores the values of a saved intergroup meeting', function () {
    $this->refresher->noteIntergroupMeeting(90, ($this->post)(90));
    expect($this->stored)->toBe([]);

    $this->refresher->refresh();
    $this->refresher->refresh();

    expect($this->stored)->toBe(['intergroup meeting 90']);
});

it('stores the values of an intergroup meeting checked in to without a save', function () {
    // The API writes the attendee fields and never saves the post.
    WpState::$postTypes[90] = 'intergroup-meeting';
    $this->refresher->noteFieldWritten(1, 90, 'attending_groups');
    $this->refresher->noteFieldWritten(2, 90, 'attending_officers');
    $this->refresher->noteFieldWritten([3, 4], 90, 'attending_officers');

    $this->refresher->refresh();

    expect($this->stored)->toBe(['intergroup meeting 90']);
});

it('ignores a write that is not an intergroup meeting field', function (string $type, string $key) {
    WpState::$postTypes[90] = $type;
    $this->refresher->noteFieldWritten(1, 90, $key);

    $this->refresher->refresh();

    expect($this->stored)->toBe([]);
})->with([
    'another kind of post'  => ['page', 'attending_groups'],
    'an edit lock'          => ['intergroup-meeting', '_edit_lock'],
    'a value stored here'   => ['intergroup-meeting', '_intergroup_meeting_attendee_count'],
]);

it('ignores the blank post behind an Add New screen', function () {
    $this->refresher->noteMember(50, ($this->post)(50, 'auto-draft'));
    $this->refresher->notePosition(7, ($this->post)(7, 'auto-draft'));
    $this->refresher->noteGroup(30, ($this->post)(30, 'auto-draft'));
    $this->refresher->noteIntergroupMeeting(90, ($this->post)(90, 'auto-draft'));

    $this->refresher->refresh();

    expect($this->stored)->toBe([]);
});

it('carries on past a record that cannot be read', function () {
    $this->members->method('findAll')->willThrowException(new \RuntimeException('no database'));
    $this->refresher->noteMember(666, ($this->post)(666));
    $this->refresher->noteMember(50, ($this->post)(50));
    $this->refresher->notePosition(7, ($this->post)(7));

    $this->refresher->refresh();

    expect($this->stored)->toBe(['member 666', 'member 50', 'position 7']);
});
