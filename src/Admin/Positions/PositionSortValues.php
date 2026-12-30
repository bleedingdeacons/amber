<?php

declare(strict_types=1);

namespace Amber\Admin\Positions;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use Unity\Core\RecordStatus;
use Unity\Positions\Interfaces\PositionFinder;
use Unity\Positions\Interfaces\PositionView;
use Unity\Positions\Interfaces\PositionViewFactory;
use Unity\Positions\PositionQuery;

use function delete_post_meta;
use function update_post_meta;

/**
 * The values the Positions list sorts by.
 *
 * WordPress can only sort by something stored on the post, so each sortable
 * column has a copy kept in post meta. Every position needs every value: a
 * list sorted by a key a post does not have leaves that post out.
 */
class PositionSortValues
{
    /** Stands in for an empty value, and sorts after every real one. */
    private const NONE = 'zzz_none';

    public function __construct(
        private readonly PositionViewFactory $positionViewFactory,
        private readonly PositionFinder $positions
    ) {
    }

    /** Whether this is the Archivist, whose tenure is permanent. */
    public static function isArchivist(PositionView $positionView): bool
    {
        return strcasecmp(trim($positionView->getDescription() ?? ''), 'Archivist') === 0;
    }

    /**
     * Store the sort values of every position
     *
     * @return int Number of positions updated
     */
    public function updateAll(): int
    {
        $positions = $this->positions->find(new PositionQuery(status: RecordStatus::Any));
        $count = 0;

        foreach ($positions as $position) {
            $positionId = $position->getId();
            $this->update($positionId);
            $count++;
        }

        return $count;
    }

    /**
     * Store the sort values of one position, as the position is now
     *
     * @param int $positionId The position ID
     */
    public function update(int $positionId): void
    {
        $positionView = $this->positionViewFactory->createFrom($positionId);
        if (!$positionView) {
            return;
        }

        // Clear them first, so that no value is stored twice.
        delete_post_meta($positionId, '_position_member_name');
        delete_post_meta($positionId, '_position_member_id');
        delete_post_meta($positionId, '_position_email');
        delete_post_meta($positionId, '_rotation_status');
        delete_post_meta($positionId, '_rotation_sort_key');
        delete_post_meta($positionId, '_has_rotation_date');
        delete_post_meta($positionId, '_rotation_date_sortable');
        delete_post_meta($positionId, '_months_until_rotation');

        $this->storeHolder($positionId, $positionView);
        $this->storeEmail($positionId, $positionView);
        $this->storeRotation($positionId, $positionView);
    }

    /**
     * Who holds the position
     *
     * @param int $positionId The position ID
     * @param PositionView $positionView The position view object
     */
    private function storeHolder(int $positionId, PositionView $positionView): void
    {
        $members = $positionView->getMembers();

        if ($positionView->isVacant() || empty($members)) {
            update_post_meta($positionId, '_position_member_name', 'zzz_vacant');
            delete_post_meta($positionId, '_position_member_id');
            return;
        }

        $names = [];
        $ids = [];
        foreach ($members as $member) {
            $names[] = $member->getAnonymousName();
            $ids[] = $member->getId();
        }

        // Sort key uses first member name for consistent ordering
        update_post_meta($positionId, '_position_member_name', strtolower($names[0]));
        update_post_meta($positionId, '_position_member_id', implode(',', $ids));
    }

    /**
     * The position's email address
     *
     * @param int $positionId The position ID
     * @param PositionView $positionView The position view object
     */
    private function storeEmail(int $positionId, PositionView $positionView): void
    {
        $positionEmail = $positionView->getPositionEmail();

        if ($positionEmail) {
            update_post_meta($positionId, '_position_email', strtolower($positionEmail));
        } else {
            update_post_meta($positionId, '_position_email', self::NONE);
        }
    }

    /**
     * When the position rotates, and how urgent that is
     *
     * @param int $positionId The position ID
     * @param PositionView $positionView The position view object
     */
    private function storeRotation(int $positionId, PositionView $positionView): void
    {
        if (self::isArchivist($positionView)) {
            update_post_meta($positionId, '_rotation_status', 'tenure');
            update_post_meta($positionId, '_rotation_sort_key', 10000);
            update_post_meta($positionId, '_rotation_date_sortable', self::NONE);
            return;
        }

        if ($positionView->isVacant()) {
            update_post_meta($positionId, '_rotation_status', 'vacant');
            update_post_meta($positionId, '_rotation_sort_key', 0);
            update_post_meta($positionId, '_rotation_date_sortable', self::NONE);
            return;
        }

        $rotationDate = $positionView->getRotationDate();
        if (!$rotationDate) {
            update_post_meta($positionId, '_rotation_status', 'unknown');
            update_post_meta($positionId, '_rotation_sort_key', 9999);
            update_post_meta($positionId, '_rotation_date_sortable', self::NONE);
            return;
        }

        update_post_meta($positionId, '_has_rotation_date', '1');
        update_post_meta($positionId, '_rotation_date_sortable', $rotationDate->format('Y-m-d'));

        $months = $positionView->getMonthsUntilRotation();

        if ($months < 0) {
            update_post_meta($positionId, '_rotation_status', 'overdue');
            // Overdue: sort by how overdue (more overdue = lower number = higher in list)
            update_post_meta($positionId, '_rotation_sort_key', 1);
        } elseif ($months === 0) {
            update_post_meta($positionId, '_rotation_status', 'due');
            update_post_meta($positionId, '_rotation_sort_key', 2);
        } elseif ($months <= 3) {
            update_post_meta($positionId, '_rotation_status', 'soon');
            // Soon: 100 + months so 1 month = 101, 3 months = 103
            update_post_meta($positionId, '_rotation_sort_key', 100 + $months);
        } else {
            update_post_meta($positionId, '_rotation_status', 'normal');
            // Normal: 100 + months so 12 months = 112, 24 months = 124
            update_post_meta($positionId, '_rotation_sort_key', 100 + $months);
        }

        update_post_meta($positionId, '_months_until_rotation', $months);
    }
}
