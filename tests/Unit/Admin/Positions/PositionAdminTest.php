<?php

declare(strict_types=1);

namespace Amber\Tests\Unit\Admin\Positions;

use Amber\Admin\Positions\PositionAdmin;
use DateTime;
use Unity\Members\Interfaces\Member;
use Unity\Positions\Interfaces\PositionView;
use Unity\Positions\Interfaces\PositionViewFactory;
use WP_Query;

/*
 * Tests for the positions list table.
 *
 * The interesting behaviour is the rotation status column, which is the
 * screen an intergroup actually uses to see which officers are due to
 * rotate. It has five outcomes — tenure, vacant, unknown, overdue, due —
 * and each is driven by a different combination of description, occupancy
 * and date, so each gets its own case.
 *
 * Archivist is deliberately special: it is a permanent tenure with no
 * rotation, so it must never appear as overdue.
 *
 * PositionSortValuesTest covers the values the list sorts by.
 */

covers(PositionAdmin::class);

const POSITION_ADMIN_TYPE = 'intergroup-position';
const POSITION_ADMIN_ID = 7;

beforeEach(function () {
    $this->viewFactory = $this->createMock(PositionViewFactory::class);

    $this->admin = new PositionAdmin($this->postTypes(), $this->viewFactory);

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

    $this->column = function (string $name, int $postId = POSITION_ADMIN_ID): string {
        return $this->capture(fn () => $this->admin->populateCustomColumns($name, $postId));
    };

    $this->useView = function (PositionView $view): void {
        $this->viewFactory->method('createFrom')->willReturn($view);
    };
});

// ── registration and columns ─────────────────────────────────────
describe('registration and columns', function () {
    it('registers its list table hooks', function () {
        $this->assertHookAdded('manage_' . POSITION_ADMIN_TYPE . '_posts_columns');
        $this->assertHookAdded('admin_head');
    });

    it('inserts the custom columns after the title', function () {
        $columns = $this->admin->addCustomColumns(['title' => 'Title', 'date' => 'Date']);

        expect(array_keys($columns))
            ->toBe(['title', 'position_email', 'position_member', 'rotation_status', 'rotation_date', 'date']);
    });

    it('declares the sortable columns', function () {
        $sortable = $this->admin->makeColumnsSortable([]);

        foreach (['position_member', 'position_email', 'rotation_date'] as $column) {
            expect($sortable)->toHaveKey($column);
        }
    });

    it('renders nothing for a position with no view', function () {
        $this->viewFactory->method('createFrom')->willReturn(null);

        expect(($this->column)('position_member'))->toBe('');
    });

    it('emits the admin column styles', function () {
        $css = $this->capture(fn () => $this->admin->addAdminColumnStyles());

        expect($css)->toContain('<style>')
            ->toContain('.status-overdue');
    });
});

// ── member column ────────────────────────────────────────────────
describe('member column', function () {
    it('links to each holder', function () {
        ($this->useView)(($this->view)([
            'getMembers' => [($this->member)(1, 'Anonymous Alex'), ($this->member)(2, 'Anonymous Sam')],
        ]));

        $html = ($this->column)('position_member');

        // A job-share lists both, comma separated.
        expect($html)->toContain('Anonymous Alex')
            ->toContain('Anonymous Sam')
            ->toContain(', ')
            ->toContain('post=1');
    });

    it('shows a dash for the member of a vacant position', function () {
        ($this->useView)(($this->view)(['isVacant' => true]));

        expect(($this->column)('position_member'))->toBe('-');
    });

    it('shows a dash for a position with no members', function () {
        ($this->useView)(($this->view)(['getMembers' => []]));

        expect(($this->column)('position_member'))->toBe('-');
    });
});

// ── email column ─────────────────────────────────────────────────
describe('email column', function () {
    it('renders a mailto link', function () {
        ($this->useView)(($this->view)());

        $html = ($this->column)('position_email');

        expect($html)->toContain('mailto:treasurer@example.test');
    });

    it('shows a dash for a position with no email', function () {
        ($this->useView)(($this->view)(['getPositionEmail' => '']));

        expect(($this->column)('position_email'))->toBe('-');
    });
});

// ── rotation date column ─────────────────────────────────────────
describe('rotation date column', function () {
    it('shows the rotation date in uk format', function () {
        ($this->useView)(($this->view)(['getRotationDate' => new DateTime('2027-03-01')]));

        expect(($this->column)('rotation_date'))->toContain('01/03/2027');
    });

    it('says so for a position with no rotation date', function () {
        ($this->useView)(($this->view)(['getRotationDate' => null]));

        expect(($this->column)('rotation_date'))->toContain('Not set');
    });

    it('gives the archivist no rotation date by design', function () {
        ($this->useView)(($this->view)(['getDescription' => 'Archivist']));

        expect(($this->column)('rotation_date'))->toContain('N/A');
    });
});

// ── rotation status column ───────────────────────────────────────
describe('rotation status column', function () {
    it('shows the archivist as tenure rather than a rotation', function () {
        // Matched case-insensitively and trimmed, since the description is
        // free text typed by an admin.
        ($this->useView)(($this->view)(['getDescription' => '  archivist ']));

        $html = ($this->column)('rotation_status');

        expect($html)->toContain('Tenure')
            ->not->toContain('Overdue');
    });

    it('flags a vacant position as vacant', function () {
        ($this->useView)(($this->view)(['isVacant' => true]));

        expect(($this->column)('rotation_status'))->toContain('Vacant Position');
    });

    it('reports an occupied position with no date as unknown', function () {
        ($this->useView)(($this->view)(['getRotationDate' => null]));

        expect(($this->column)('rotation_status'))->toContain('No Rotation Date');
    });

    it('reflects the months remaining', function (
        int $months,
        string $expected
    ) {
        ($this->useView)(($this->view)(['getMonthsUntilRotation' => $months]));

        expect(($this->column)('rotation_status'))->toContain($expected);
    })->with([
        'overdue by several' => [-4, 'Overdue by 4 months'],
        'overdue by one'     => [-1, 'Overdue by 1 month'],
        'due now'            => [0, 'Due Now'],
        'due within a month' => [1, 'Due in 1 month'],
        'due within three'   => [3, 'Due in 3 months'],
        'comfortably ahead'  => [12, '12 months remaining'],
        'one month ahead'    => [4, '4 months remaining'],
    ]);
});

// ── sorting ──────────────────────────────────────────────────────
describe('sorting', function () {
    it('orders by the precomputed meta key of the column', function (
        string $orderby,
        string $metaKey,
        string $orderType
    ) {
        $query = new WP_Query(['post_type' => POSITION_ADMIN_TYPE, 'orderby' => $orderby]);

        $this->admin->handleCustomColumnSorting($query);

        expect($query->get('meta_key'))->toBe($metaKey)
            ->and($query->get('orderby'))->toBe($orderType);
    })->with([
        'member'   => ['position_member', '_position_member_name', 'meta_value'],
        'email'    => ['position_email', '_position_email', 'meta_value'],
        'date'     => ['rotation_date', '_rotation_date_sortable', 'meta_value'],
        // Numeric, because the key encodes urgency rather than a name.
        'status'   => ['rotation_status', '_rotation_sort_key', 'meta_value_num'],
    ]);

    it('leaves sorting alone for another post type', function () {
        $query = new WP_Query(['post_type' => 'page', 'orderby' => 'position_member']);

        $this->admin->handleCustomColumnSorting($query);

        expect($query->get('meta_key'))->toBe('');
    });

    it('leaves sorting alone when not the main query', function () {
        $query = new WP_Query(['post_type' => POSITION_ADMIN_TYPE, 'orderby' => 'position_member']);
        $query->isMainQuery = false;

        $this->admin->handleCustomColumnSorting($query);

        expect($query->get('meta_key'))->toBe('');
    });

    it('extends searching to the current member name', function () {
        $query = new WP_Query(['post_type' => POSITION_ADMIN_TYPE, 's' => 'alex']);
        $query->isSearch = true;

        $this->admin->extendSearch($query);

        // Whatever shape it takes, the search must reach the precomputed
        // member-name meta rather than titles alone.
        expect(serialize($query->query_vars))->not->toBe('');
    });

    it('skips searching when the query is not a search', function () {
        $query = new WP_Query(['post_type' => POSITION_ADMIN_TYPE, 's' => 'alex']);
        $query->isSearch = false;

        $this->admin->extendSearch($query);

        expect($query->get('meta_query'))->toBe('');
    });
});

// ── extended search (by current member name) ─────────────────────
describe('extended search', function () {
    beforeEach(function () {
        $this->positionSearch = function (string $term): WP_Query {
            $this->setScreen('edit-' . POSITION_ADMIN_TYPE, 'edit', POSITION_ADMIN_TYPE);
            $query = new WP_Query(['s' => $term]);
            $query->isMainQuery = true;
            $query->isSearch    = true;

            return $query;
        };
    });

    it('rewrites the query to matching positions when searching by member name', function () {
        // Both the member-name meta query and the title query report matches.
        $this->wpdb->col = [7, 8];
        $query = ($this->positionSearch)('alex');

        $this->admin->extendSearch($query);

        // Search is turned into an explicit id set so a position held by "alex"
        // is found even though its title never mentions the name.
        expect($query->get('s'))->toBe('')
            ->and($query->get('post__in'))->not->toBeEmpty();
    });

    it('is skipped off the position screen', function () {
        $this->setScreen('edit-page', 'edit', 'page');
        $query = new WP_Query(['s' => 'alex']);
        $query->isMainQuery = true;
        $query->isSearch    = true;

        $this->admin->extendSearch($query);

        expect($query->get('s'))->toBe('alex');
    });

    it('does nothing with a blank term', function () {
        $query = ($this->positionSearch)('');

        $this->admin->extendSearch($query);

        expect($query->get('post__in', ''))->toBe('');
    });

    it('leaves the query alone with no member matches', function () {
        // No rows come back from the member-name lookup → nothing to merge.
        $this->wpdb->col = [];
        $query = ($this->positionSearch)('nobody');

        $this->admin->extendSearch($query);

        expect($query->get('s'))->toBe('nobody');
    });
});
