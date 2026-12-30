<?php

declare(strict_types=1);

namespace Amber\Admin\Members;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use Unity\Core\RecordStatus;
use Unity\Groups\Interfaces\GroupFactory;
use Unity\Members\Interfaces\Member;
use Unity\Members\Interfaces\MemberFinder;
use Unity\Members\Interfaces\MemberLookup;
use Unity\Members\MemberQuery;
use Unity\Positions\Interfaces\PositionFactory;

use function delete_post_meta;
use function update_post_meta;

/**
 * The values the Members list sorts by.
 *
 * WordPress can only sort by something stored on the post, so each sortable
 * column has a copy kept in post meta. Every member needs every value: a list
 * sorted by a key a post does not have leaves that post out.
 */
class MemberSortValues
{
    public function __construct(
        private readonly PositionFactory $positionFactory,
        private readonly MemberLookup $members,
        private readonly MemberFinder $finder,
        private readonly GroupFactory $groupFactory
    ) {
    }

    /**
     * Store the sort values of every member
     *
     * @return int Number of members updated
     */
    public function updateAll(): int
    {
        $members = $this->finder->find(new MemberQuery(status: RecordStatus::Any));
        $count = 0;

        foreach ($members as $member) {
            $this->update($member->getId());
            $count++;
        }

        return $count;
    }

    /**
     * Store the sort values of one member, as the member is now
     *
     * @param int $memberId The member post ID
     */
    public function update(int $memberId): void
    {
        $member = $this->members->findById($memberId);
        if (!$member) {
            return;
        }

        // Clear them first, so that no value is stored twice.
        delete_post_meta($memberId, '_member_gsr_sort');
        delete_post_meta($memberId, '_member_position_sort_name');
        delete_post_meta($memberId, '_member_rotation_date_sort');
        delete_post_meta($memberId, '_member_homegroup_sort_name');

        $this->storeGsr($memberId, $member);
        $this->storePosition($memberId, $member);
        $this->storeRotationDate($memberId, $member);
        $this->storeHomegroup($memberId, $member);
    }

    /**
     * Whether the member is a GSR
     *
     * @param int $memberId The member post ID
     * @param Member $member The member object
     */
    private function storeGsr(int $memberId, Member $member): void
    {
        $isGsr = $member->isGsr() ? 1 : 0;
        update_post_meta($memberId, '_member_gsr_sort', $isGsr);
    }

    /**
     * The name of the position the member holds
     *
     * @param int $memberId The member post ID
     * @param Member $member The member object
     */
    private function storePosition(int $memberId, Member $member): void
    {
        $positionId = $member->getIntergroupPosition();
        $position = $this->positionFactory->createFromSource($positionId);

        if ($position) {
            update_post_meta($memberId, '_member_position_sort_name', strtolower($position->getLongName()));
        } else {
            update_post_meta($memberId, '_member_position_sort_name', 'zzz_none');
        }
    }

    /**
     * The date the member rotates out of their position
     *
     * @param int $memberId The member post ID
     * @param Member $member The member object
     */
    private function storeRotationDate(int $memberId, Member $member): void
    {
        $rotation = $member->getIntergroupPositionRotation();

        if (!empty($rotation)) {
            // Parse d/m/Y format to Y-m-d for proper sorting
            $date = \DateTime::createFromFormat('d/m/Y', $rotation);
            if ($date) {
                update_post_meta($memberId, '_member_rotation_date_sort', $date->format('Y-m-d'));
            } else {
                update_post_meta($memberId, '_member_rotation_date_sort', $rotation);
            }
        } else {
            update_post_meta($memberId, '_member_rotation_date_sort', 'zzz_none');
        }
    }

    /**
     * The name of the member's home group
     *
     * @param int $memberId The member post ID
     * @param Member $member The member object
     */
    private function storeHomegroup(int $memberId, Member $member): void
    {
        $homegroupId = $member->getHomeGroup();
        $homegroup = $this->groupFactory->createFromSource($homegroupId);

        if ($homegroup) {
            update_post_meta($memberId, '_member_homegroup_sort_name', strtolower($homegroup->getTitle()));
        } else {
            update_post_meta($memberId, '_member_homegroup_sort_name', 'zzz_none');
        }
    }
}
