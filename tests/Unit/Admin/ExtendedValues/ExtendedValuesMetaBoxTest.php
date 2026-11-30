<?php

declare(strict_types=1);

namespace Amber\Tests\Unit\Admin\ExtendedValues;

use Amber\Admin\ExtendedValues\ExtendedValuesMetaBox;
use Amber\Admin\ExtendedValues\ExtendedValuesTable;
use BleedingDeacons\WpMocks\WpState;
use Brain\Monkey\Functions;
use Unity\Core\Interfaces\Configuration;
use Unity\Groups\Interfaces\Group;
use Unity\Locations\Interfaces\Location;
use Unity\Meetings\Interfaces\Meeting;
use Unity\Members\Interfaces\Member;
use Unity\Positions\Interfaces\Position;
use Unity\Testing\Doubles\GroupStub;
use Unity\Testing\Doubles\InMemoryGroupRepository;
use Unity\Testing\Doubles\InMemoryMeetingRepository;
use Unity\Testing\Doubles\InMemoryMemberRepository;
use Unity\Testing\Doubles\InMemoryPositionRepository;
use Unity\Testing\Doubles\MeetingStub;
use Unity\Testing\Doubles\MemberStub;
use Unity\Testing\Doubles\PositionStub;
use WP_Post;

/*
 * Tests for the "Extended values" box on every post-backed model's edit screen.
 *
 * The values it lists are written by other plugins outside ACF, so this box
 * is the only place an administrator sees them. What matters is that every
 * value is shown, escaped, that each post type reads its own model, and that
 * nothing is shown to somebody who cannot edit the post.
 */

covers(ExtendedValuesMetaBox::class, ExtendedValuesTable::class);

beforeEach(function () {
    $postTypes = [
        Member::class => 'intergroup-member',
        Meeting::class => 'tsml_meeting',
        Group::class => 'tsml_group',
        Position::class => 'intergroup-position',
    ];

    $config = $this->createMock(Configuration::class);
    $config->method('getConfig')->willReturnCallback(
        static fn (string $key): array => isset($postTypes[$key]) ? ['POST_TYPE' => $postTypes[$key]] : []
    );

    $members = new InMemoryMemberRepository([
        new MemberStub(id: 42, extendedValues: ['Zeta' => 'z', 'AppleUserId' => '001234.abcdef.5678']),
        new MemberStub(id: 43),
        new MemberStub(id: 44, extendedValues: ['Hostile' => '<script>alert(1)</script>']),
    ]);
    $meetings = new InMemoryMeetingRepository([new MeetingStub(id: 42, extendedValues: ['MeetingKey' => 'meeting-42'])]);
    $groups = new InMemoryGroupRepository([new GroupStub(id: 42, extendedValues: ['GroupKey' => 'group-42'])]);
    $positions = new InMemoryPositionRepository([new PositionStub(id: 42, extendedValues: ['PositionKey' => 'position-42'])]);

    $this->box = new ExtendedValuesMetaBox($config, [
        Member::class => static fn (int $id) => $members->findById($id),
        Meeting::class => static fn (int $id) => $meetings->findById($id),
        Group::class => static fn (int $id) => $groups->findById($id),
        Position::class => static fn (int $id) => $positions->findById($id),
        // Published by no implementation, so it must get no box.
        Location::class => static fn (int $id) => null,
    ]);

    $this->render = function (int $id, string $postType = 'intergroup-member'): string {
        ob_start();
        $this->box->render(new WP_Post(['ID' => $id, 'post_type' => $postType]));

        return (string) ob_get_clean();
    };
});

it('hooks the meta boxes once for every post type', function () {
    expect(has_action('add_meta_boxes', [$this->box, 'addMetaBox']))->not->toBeFalse();
});

it('adds a side box on each configured post type for someone who can edit it', function (string $postType) {
    Functions\expect('add_meta_box')
        ->once()
        ->with(ExtendedValuesMetaBox::BOX_ID, 'Extended values', [$this->box, 'render'], $postType, 'side', 'low');

    $this->box->addMetaBox($postType, new WP_Post(['ID' => 42, 'post_type' => $postType]));
})->with(['intergroup-member', 'tsml_meeting', 'tsml_group', 'intergroup-position']);

it('adds nothing on a post type with no model, or with no configuration', function (string $postType) {
    Functions\expect('add_meta_box')->never();

    $this->box->addMetaBox($postType, new WP_Post(['ID' => 42, 'post_type' => $postType]));
})->with(['post', 'tsml_location', '']);

it('adds nothing for someone who cannot edit the post', function () {
    WpState::$deniedCaps = ['edit_post'];
    Functions\expect('add_meta_box')->never();

    $this->box->addMetaBox('intergroup-member', new WP_Post(['ID' => 42, 'post_type' => 'intergroup-member']));
});

it('adds nothing on the comment screen, which hands it a comment', function () {
    Functions\expect('add_meta_box')->never();

    $this->box->addMetaBox('intergroup-member', new \stdClass());
});

it('lists every extended value, sorted by key', function () {
    $html = ($this->render)(42);

    expect($html)->toContain('AppleUserId')
        ->and($html)->toContain('001234.abcdef.5678')
        ->and($html)->toContain('Zeta')
        ->and(strpos($html, 'AppleUserId'))->toBeLessThan(strpos($html, 'Zeta'));
});

it('reads each post type\'s own model, not another with the same id', function (string $postType, string $key) {
    $html = ($this->render)(42, $postType);

    expect($html)->toContain($key)
        ->and($html)->not->toContain('AppleUserId');
})->with([
    ['tsml_meeting', 'MeetingKey'],
    ['tsml_group', 'GroupKey'],
    ['intergroup-position', 'PositionKey'],
]);

it('escapes what it shows', function () {
    $html = ($this->render)(44);

    expect($html)->not->toContain('<script>')
        ->and($html)->toContain('&lt;script&gt;');
});

it('says so when there are none', function () {
    expect(($this->render)(43))->toContain('No extended values.');
});

it('says so for a post that is not a known record', function () {
    expect(($this->render)(999))->toContain('No extended values.')
        ->and(($this->render)(42, 'post'))->toContain('No extended values.');
});
