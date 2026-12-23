<?php

declare(strict_types=1);

namespace Amber\Tests\Unit\Admin\Positions;

use Amber\Admin\Positions\PositionSortValues;
use BleedingDeacons\WpMocks\WpState;
use DateTime;
use Unity\Members\Interfaces\Member;
use Unity\Positions\Interfaces\Position;
use Unity\Positions\Interfaces\PositionRepository;
use Unity\Positions\Interfaces\PositionView;
use Unity\Positions\Interfaces\PositionViewFactory;

/*
 * Tests for the values the Positions list sorts by, including a numeric one
 * that deliberately parks vacant positions first and tenure last.
 * SortValueRefresherTest covers when they are stored.
 */

covers(PositionSortValues::class);

const POSITION_SORT_ID = 7;

beforeEach(function () {
    $this->viewFactory = $this->createMock(PositionViewFactory::class);
    $this->repository = $this->createMock(PositionRepository::class);

    $this->values = new PositionSortValues($this->viewFactory, $this->repository);

    $this->member = function (int $id, string $name): Member {
        $member = $this->createMock(Member::class);
        $member->method('getId')->willReturn($id);
        $member->method('getAnonymousName')->willReturn($name);

        return $member;
    };

    /**
     * A position view. Defaults describe an occupied position with a
     * rotation a year out.
     */
    $this->view = function (array $overrides = []): PositionView {
        $defaults = [
            'isVacant' => false,
            'getMembers' => [($this->member)(1, 'Anonymous Alex')],
            'getPositionEmail' => 'treasurer@example.test',
            'getDescription' => 'Treasurer',
            'getRotationDate' => new DateTime('2027-03-01'),
            'getMonthsUntilRotation' => 12,
        ];

        $view = $this->createMock(PositionView::class);
        foreach (array_merge($defaults, $overrides) as $method => $value) {
            $view->method($method)->willReturn($value);
        }

        return $view;
    };

    $this->useView = function (PositionView $view): void {
        $this->viewFactory->method('createFrom')->willReturn($view);
    };
});

it('precomputes its sort keys when a position is saved', function () {
    ($this->useView)(($this->view)());

    $this->values->update(POSITION_SORT_ID);

    $meta = WpState::$postMeta[POSITION_SORT_ID];
    expect($meta['_position_member_name'])->toBe('anonymous alex')
        ->and($meta['_position_member_id'])->toBe('1')
        ->and($meta['_position_email'])->toBe('treasurer@example.test');
});

it("records every holder's id for a job share", function () {
    ($this->useView)(($this->view)([
        'getMembers' => [($this->member)(1, 'Anonymous Alex'), ($this->member)(2, 'Anonymous Sam')],
    ]));

    $this->values->update(POSITION_SORT_ID);

    expect(WpState::$postMeta[POSITION_SORT_ID]['_position_member_id'])->toBe('1,2');
});

it('sorts a vacant position after every named holder', function () {
    ($this->useView)(($this->view)(['isVacant' => true, 'getMembers' => []]));

    $this->values->update(POSITION_SORT_ID);

    $meta = WpState::$postMeta[POSITION_SORT_ID];
    expect($meta['_position_member_name'])->toBe('zzz_vacant')
        // ...but first by urgency, because a vacancy needs filling.
        ->and($meta['_rotation_sort_key'])->toBe(0)
        ->and($meta['_rotation_status'])->toBe('vacant');
});

it('sorts the archivist last by urgency', function () {
    ($this->useView)(($this->view)(['getDescription' => 'Archivist']));

    $this->values->update(POSITION_SORT_ID);

    $meta = WpState::$postMeta[POSITION_SORT_ID];
    expect($meta['_rotation_status'])->toBe('tenure')
        ->and($meta['_rotation_sort_key'])->toBe(10000);
});

it('sorts an occupied position with no date near the end', function () {
    ($this->useView)(($this->view)(['getRotationDate' => null]));

    $this->values->update(POSITION_SORT_ID);

    $meta = WpState::$postMeta[POSITION_SORT_ID];
    expect($meta['_rotation_status'])->toBe('unknown')
        ->and($meta['_rotation_sort_key'])->toBe(9999);
});

it('keeps every position in the list when a value is empty', function (array $view, string $key) {
    // A list sorted by a key a post does not have leaves that post out.
    ($this->useView)(($this->view)($view));

    $this->values->update(POSITION_SORT_ID);

    expect(WpState::$postMeta[POSITION_SORT_ID][$key])->toBe('zzz_none')
        // After any real value, whether an address or a date.
        ->toBeGreaterThan('zoe@example.test')
        ->toBeGreaterThan('2099-12-31');
})->with([
    'no email'                => [['getPositionEmail' => ''], '_position_email'],
    'no rotation date'        => [['getRotationDate' => null], '_rotation_date_sortable'],
    'vacant'                  => [['isVacant' => true, 'getMembers' => []], '_rotation_date_sortable'],
    'archivist, never rotates' => [['getDescription' => 'Archivist'], '_rotation_date_sortable'],
]);

it('stores the rotation date so that it sorts by time', function () {
    ($this->useView)(($this->view)());

    $this->values->update(POSITION_SORT_ID);

    expect(WpState::$postMeta[POSITION_SORT_ID]['_rotation_date_sortable'])->toBe('2027-03-01');
});

it('writes nothing for a position with no view', function () {
    $this->viewFactory->method('createFrom')->willReturn(null);

    $this->values->update(POSITION_SORT_ID);

    expect(WpState::$postMeta)->not->toHaveKey(POSITION_SORT_ID);
});

it('can backfill every position at once', function () {
    $position = $this->createMock(Position::class);
    $position->method('getId')->willReturn(POSITION_SORT_ID);
    $this->repository->method('findAll')->willReturn([$position, $position]);
    ($this->useView)(($this->view)());

    expect($this->values->updateAll())->toBe(2);
});
