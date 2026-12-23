<?php

declare(strict_types=1);

namespace Amber\Admin\Positions;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use Amber\Core\PostTypes;
use Unity\Positions\Interfaces\PositionViewFactory;
use Unity\Positions\Interfaces\PositionView;

use WP_Query;
use function add_action;
use function add_filter;
use function esc_attr;
use function esc_html;
use function esc_url;
use function get_edit_post_link;
use function is_admin;

/**
 * Position Admin
 *
 * Adds custom columns to the admin table view for positions.
 */
class PositionAdmin
{
    /**
     * @param PostTypes $postTypes The post type each model is stored as
     * @param PositionViewFactory $positionViewFactory Position view factory
     */
    public function __construct(
        private readonly PostTypes $postTypes,
        private readonly PositionViewFactory $positionViewFactory
    ) {
        add_filter('manage_' . $this->postTypes->position() . '_posts_columns', [$this, 'addCustomColumns']);
        add_action('manage_' . $this->postTypes->position() . '_posts_custom_column', [$this, 'populateCustomColumns'], 10, 2);
        add_filter('manage_edit-' . $this->postTypes->position() . '_sortable_columns', [$this, 'makeColumnsSortable']);
        add_filter('pre_get_posts', [$this, 'handleCustomColumnSorting']);
        add_action('pre_get_posts', [$this, 'extendSearch']);
        add_action('admin_head', [$this, 'addAdminColumnStyles']);
    }

    /**
     * Add custom columns to the positions admin table
     *
     * @param array<string, string> $columns Current admin columns
     * @return array<string, string> Modified admin columns
     */
    public function addCustomColumns(array $columns): array
    {
        $newColumns = [];

        foreach ($columns as $key => $value) {
            $newColumns[$key] = $value;

            if ($key === 'title') {
                $newColumns['position_email'] = 'Position Email';
                $newColumns['position_member'] = 'Current Member';
                $newColumns['rotation_status'] = 'Status';
                $newColumns['rotation_date'] = 'Rotation Date';
            }
        }

        return $newColumns;
    }

    /**
     * Populate the custom columns with data
     *
     * @param string $columnName Name of the column
     * @param int $postId Post ID
     */
    public function populateCustomColumns(string $columnName, int $postId): void
    {
        $positionView = $this->positionViewFactory->createFrom($postId);

        if (!$positionView) {
            return;
        }

        switch ($columnName) {
            case 'position_member':
                $this->displayPositionMember($positionView);
                break;

            case 'position_email':
                $this->displayPositionEmail($positionView);
                break;

            case 'rotation_date':
                $this->displayRotationDate($positionView);
                break;

            case 'rotation_status':
                $this->displayRotationStatus($positionView);
                break;
        }
    }

    /**
     * Make certain columns sortable
     *
     * @param array<string, mixed> $columns Current sortable columns
     * @return array<string, mixed> Modified sortable columns
     */
    public function makeColumnsSortable(array $columns): array
    {
        $columns['position_member'] = 'position_member';
        $columns['position_email'] = 'position_email';
        $columns['rotation_date'] = 'rotation_date';
        $columns['rotation_status'] = 'rotation_status';
        return $columns;
    }

    /**
     * Display the current member(s) assigned to the position
     *
     * @param PositionView $positionView Position view object
     */
    private function displayPositionMember(PositionView $positionView): void
    {
        $members = $positionView->getMembers();

        if ($positionView->isVacant() || empty($members)) {
            echo '-';
            return;
        }

        $links = [];
        foreach ($members as $member) {
            $memberId = $member->getId();
            $displayName = $member->getAnonymousName();
            $editLink = get_edit_post_link($memberId);

            if ($editLink) {
                $links[] = '<a href="' . esc_url($editLink) . '">' . esc_html($displayName) . '</a>';
            } else {
                $links[] = esc_html($displayName);
            }
        }

        echo implode(', ', $links);
    }

    /**
     * Display the position email address as a mailto link
     *
     * @param PositionView $positionView Position view object
     */
    private function displayPositionEmail(PositionView $positionView): void
    {
        $positionEmail = $positionView->getPositionEmail();

        if (empty($positionEmail)) {
            echo '-';
            return;
        }

        echo '<a href="mailto:' . esc_attr($positionEmail) . '">' .
             esc_html($positionEmail) . '</a>';
    }

    /**
     * Display the rotation date for the position
     *
     * @param PositionView $positionView Position view object
     */
    private function displayRotationDate(PositionView $positionView): void
    {
        if (PositionSortValues::isArchivist($positionView)) {
            echo '<em>N/A</em>';
            return;
        }

        $rotationDate = $positionView->getRotationDate();

        if (!$rotationDate) {
            echo '<em>Not set</em>';
            return;
        }

        // wp_date() is string|false. Reuse the "not set" branch above rather
        // than printing an empty cell.
        $formatted = wp_date('d/m/Y', $rotationDate->getTimestamp());

        if ($formatted === false) {
            echo '<em>Not set</em>';
            return;
        }

        echo esc_html($formatted);
    }

    /**
     * Display the rotation status with color coding and icons
     *
     * @param PositionView $positionView Position view object
     */
    private function displayRotationStatus(PositionView $positionView): void
    {
        if (PositionSortValues::isArchivist($positionView)) {
            echo '<span class="status-tenure"><span class="dashicons dashicons-awards"></span> Tenure</span>';
            return;
        }

        if ($positionView->isVacant()) {
            echo '<span class="status-vacant"><span class="dashicons dashicons-warning"></span> Vacant Position</span>';
            return;
        }

        $rotationDate = $positionView->getRotationDate();
        if (!$rotationDate) {
            echo '<span class="status-unknown"><span class="dashicons dashicons-editor-help"></span> No Rotation Date</span>';
            return;
        }

        $months = $positionView->getMonthsUntilRotation();

        if ($months < 0) {
            $absMonths = abs($months);
            $monthText = $absMonths === 1 ? 'month' : 'months';
            echo '<span class="status-overdue"><span class="dashicons dashicons-no-alt"></span> Overdue by ' .
                 esc_html($absMonths . ' ' . $monthText) . '</span>';
        } elseif ($months === 0) {
            echo '<span class="status-due"><span class="dashicons dashicons-clock"></span> Due Now</span>';
        } elseif ($months <= 3) {
            $monthText = $months === 1 ? 'month' : 'months';
            echo '<span class="status-soon"><span class="dashicons dashicons-flag"></span> Due in ' .
                 esc_html($months . ' ' . $monthText) . '</span>';
        } else {
            $monthText = $months === 1 ? 'month' : 'months';
            echo '<span class="status-normal"><span class="dashicons dashicons-yes-alt"></span> ' .
                 esc_html($months . ' ' . $monthText) . ' remaining</span>';
        }
    }

    /**
     * Add custom styles for the admin columns
     */
    public function addAdminColumnStyles(): void
    {
        echo '<style>
        .vacant-position { color: #f44336; font-weight: bold; }
        .status-normal { color: #2e7d32; display: flex; align-items: center; }
        .status-soon { color: #ff9800; font-weight: bold; display: flex; align-items: center; }
        .status-due { color: #f44336; font-weight: bold; display: flex; align-items: center; }
        .status-overdue { color: #f44336; font-weight: bold; display: flex; align-items: center; }
        .status-vacant { color: #f44336; font-weight: bold; display: flex; align-items: center; }
        .status-unknown { color: #777; font-style: italic; display: flex; align-items: center; }
        .status-tenure { color: #1565c0; font-weight: bold; display: flex; align-items: center; }
        .dashicons { margin-right: 4px; font-size: 18px; height: 18px; width: 18px; }
    </style>';
    }

    /**
     * Handle custom column sorting
     *
     * @param WP_Query $query The WordPress query object
     * @return WP_Query The modified query
     */
    public function handleCustomColumnSorting(WP_Query $query): WP_Query
    {
        if (!is_admin() || !$query->is_main_query() || $query->get('post_type') !== $this->postTypes->position()) {
            return $query;
        }

        $orderby = $query->get('orderby');

        switch ($orderby) {
            case 'position_member':
                $query->set('meta_key', '_position_member_name');
                $query->set('orderby', 'meta_value');
                break;

            case 'position_email':
                $query->set('meta_key', '_position_email');
                $query->set('orderby', 'meta_value');
                break;

            case 'rotation_date':
                $query->set('meta_key', '_rotation_date_sortable');
                $query->set('orderby', 'meta_value');
                break;

            case 'rotation_status':
                $query->set('meta_key', '_rotation_sort_key');
                $query->set('orderby', 'meta_value_num');
                $query->set('order', $query->get('order') ?: 'ASC');
                break;
        }

        return $query;
    }

    /**
     * Extend search to include current member name
     *
     * When searching in the positions admin list, this also matches
     * positions whose current member's name contains the search term
     * (stored in _position_member_name meta).
     *
     * @param WP_Query $query WordPress query object
     */
    public function extendSearch(WP_Query $query): void
    {
        if (!is_admin() || !$query->is_main_query() || !$query->is_search()) {
            return;
        }

        $screen = get_current_screen();
        if (!$screen || $screen->post_type !== $this->postTypes->position()) {
            return;
        }

        $searchTerm = $query->get('s');
        if (empty($searchTerm)) {
            return;
        }

        global $wpdb;

        $like = '%' . $wpdb->esc_like($searchTerm) . '%';

        // Find position IDs where the current member name matches
        $memberMatchIds = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT post_id FROM {$wpdb->postmeta}
             WHERE meta_key = '_position_member_name'
               AND meta_value LIKE %s
               AND meta_value != 'zzz_vacant'",
            $like
        ));

        if (empty($memberMatchIds)) {
            return;
        }

        // Also get positions matching by title (WordPress default)
        $titleMatchIds = $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts}
             WHERE post_type = %s
               AND post_status IN ('publish', 'draft', 'pending', 'private')
               AND post_title LIKE %s",
            $this->postTypes->position(),
            $like
        ));

        $allMatchIds = array_unique(array_merge(
            array_map('intval', $titleMatchIds),
            array_map('intval', $memberMatchIds)
        ));

        if (!empty($allMatchIds)) {
            $query->set('s', '');
            $query->set('post__in', $allMatchIds);
        }
    }
}
