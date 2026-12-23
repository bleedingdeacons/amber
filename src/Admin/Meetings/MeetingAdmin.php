<?php

declare(strict_types=1);

namespace Amber\Admin\Meetings;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use Amber\Core\PostTypes;
use Unity\Core\Interfaces\Configuration;
use Unity\Groups\Interfaces\Group;
use Unity\Groups\Interfaces\GroupRepository;
use Unity\Groups\Interfaces\GroupViewFactory;

use Unity\Meetings\Interfaces\Meeting;
use Unity\Members\Interfaces\MemberRepository;

use WP_Query;

use function add_action;
use function add_filter;
use function esc_attr;
use function esc_html;
use function esc_url;
use function get_current_screen;
use function get_edit_post_link;
use function get_post_meta;
use function is_admin;

/**
 * Meeting Admin Table Class
 *
 * Extends the WordPress admin table for meeting post type
 * to include the Group column
 */
class MeetingAdmin
{
    private GroupRepository $groupRepository;
    private GroupViewFactory $groupViewFactory;
    private MemberRepository $memberRepository;
    /** @var array<string, mixed> */
    private readonly array $meeting_config;

    /** @var array<int, array<int>> Per-request cache of groupId => [gsrMemberId, ...] */
    /** @var array<int, array<int>> */
    private array $groupGsrCache = [];

    /**
     * Initialize the admin table customizations
     *
     * @param GroupRepository $groupRepository
     * @param GroupViewFactory $groupViewFactory
     * @param MemberRepository $memberRepository
     */
    public function __construct(
        Configuration $configuration,
        private readonly PostTypes $postTypes,
        GroupRepository $groupRepository,
        GroupViewFactory $groupViewFactory,
        MemberRepository $memberRepository
    ) {
        $this->meeting_config = $configuration->getConfig(Meeting::class) ?? [];

        $this->groupRepository = $groupRepository;
        $this->groupViewFactory = $groupViewFactory;
        $this->memberRepository = $memberRepository;

        // Register hooks immediately - unity/loaded fires during plugins_loaded,
        // which is before admin_init when the list table columns are set up
        $this->registerHooks();
    }

    /**
     * Register the admin hooks for column customization
     */
    public function registerHooks(): void
    {
        // TSML uses manage_edit-tsml_meeting_columns filter (not manage_tsml_meeting_posts_columns)
        add_filter('manage_edit-' . $this->postTypes->meeting() . '_columns', [$this, 'addCustomColumns'], 99);
        add_action('manage_' . $this->postTypes->meeting() . '_posts_custom_column', [$this, 'populateCustomColumns'], 10, 2);
        add_filter('manage_edit-' . $this->postTypes->meeting() . '_sortable_columns', [$this, 'makeSortableColumns']);
        add_filter('posts_orderby', [$this, 'sortByGroupName'], 10, 2);

        // Ensure the group column is visible by default
        add_filter('default_hidden_columns', [$this, 'setDefaultHiddenColumns'], 10, 2);

        // Extend search to include group names
        add_filter('posts_join', [$this, 'searchJoin'], 10, 2);
        add_filter('posts_where', [$this, 'searchWhere'], 10, 2);
        add_filter('posts_distinct', [$this, 'searchDistinct'], 10, 2);
    }

    /**
     * Ensure the group column is not hidden by default
     *
     * @param array<int, string> $hidden List of hidden column names
     * @param \WP_Screen $screen Current screen object
     * @return array<int, string> Modified list of hidden columns
     */
    public function setDefaultHiddenColumns(array $hidden, \WP_Screen $screen): array
    {
        if ($screen->id === 'edit-' . $this->postTypes->meeting()) {
            // Remove 'group' from hidden columns if present
            $hidden = array_diff($hidden, ['group', 'email']);
        }

        return $hidden;
    }

    /**
     * Add custom columns to the admin table
     *
     * @param array<string, string> $columns Existing columns
     * @return array<string, string> Modified columns
     */
    public function addCustomColumns(array $columns): array
    {
        // Remove the Data Source column added by TSML
        unset($columns['data_source']);

        // Remove the Region column added by TSML
        unset($columns['region']);

        $newColumns = [];

        foreach ($columns as $key => $value) {
            $newColumns[$key] = $value;

            // Insert after 'time' column
            if ($key === 'time') {
                $newColumns['group'] = __('Group', 'amber');
                $newColumns['gsrs'] = __('GSRs', 'amber');
                $newColumns['email'] = __('Email', 'amber');
            }
        }

        return $newColumns;
    }

    /**
     * Populate content for the custom columns
     *
     * @param string $column Column name
     * @param int $postId Post ID
     */
    public function populateCustomColumns(string $column, int $postId): void
    {
        if ($column === 'group') {
            $this->displayGroupColumn($postId);
        } elseif ($column === 'email') {
            $this->displayEmailColumn($postId);
        } elseif ($column === 'gsrs') {
            $this->displayGsrsColumn($postId);
        }
    }

    /**
     * Display the group name for a meeting
     *
     * @param int $postId Post ID
     */
    private function displayGroupColumn(int $postId): void
    {
        $group = $this->getGroupForMeeting($postId);

        if ($group === null) {
            echo '<span style="color: gray;">N/A</span>';
            return;
        }

        // getTitle() is the only name accessor Unity's Group interface has, so
        // the ladder of method_exists()/property_exists() fallbacks that used
        // to stand here — getName, name, title, ->name, ->post_title — could
        // never fire. It was written while getGroupForMeeting() was annotated
        // `mixed`; now that it says ?Group, the contract answers the question.
        $name = $group->getTitle();

        if ($name) {
            echo esc_html($name);
        } else {
            echo '<span style="color: gray;">N/A</span>';
        }
    }

    /**
     * Display the group email as a mailto link
     *
     * @param int $postId Post ID
     */
    private function displayEmailColumn(int $postId): void
    {
        $group = $this->getGroupForMeeting($postId);

        if ($group === null) {
            echo '<span style="color: gray;">—</span>';
            return;
        }

        $email = $group->getEmail();

        if (empty($email)) {
            echo '<span style="color: gray;">—</span>';
            return;
        }

        echo '<a href="mailto:' . esc_attr($email) . '">' . esc_html($email) . '</a>';
    }

    /**
     * Display the GSR member(s) for the meeting's group as links
     *
     * Resolves the meeting's associated group, then lists the
     * anonymous names of any members of that group who are flagged
     * as GSR. Each GSR name links to the member's edit screen when
     * available.
     *
     * @param int $postId Meeting post ID
     */
    private function displayGsrsColumn(int $postId): void
    {
        $groupId = (int) get_post_meta($postId, $this->meeting_config['GROUP_META_KEY'], true);

        if ($groupId <= 0) {
            echo '<span style="color: gray;">—</span>';
            return;
        }

        $gsrMemberIds = $this->resolveGroupGsrs($groupId);

        if (empty($gsrMemberIds)) {
            echo '<span style="color: gray;">—</span>';
            return;
        }

        $links = [];
        foreach ($gsrMemberIds as $gsrMemberId) {
            $gsrMember = $this->memberRepository->findById($gsrMemberId);
            if (!$gsrMember) {
                continue;
            }

            $memberEditLink = get_edit_post_link($gsrMemberId);
            if ($memberEditLink) {
                $links[] = '<a href="' . esc_url($memberEditLink) . '">' . esc_html($gsrMember->getAnonymousName()) . '</a>';
            } else {
                $links[] = esc_html($gsrMember->getAnonymousName());
            }
        }

        if (empty($links)) {
            echo '<span style="color: gray;">—</span>';
            return;
        }

        echo implode(', ', $links);
    }

    /**
     * Resolve the GSR member IDs for a given group
     *
     * Uses a per-request cache so the same group is not resolved
     * repeatedly when many meetings share a group on the same
     * admin page load.
     *
     * @param int $groupId Group ID
     * @return array<int> List of GSR member IDs (may be empty)
     */
    private function resolveGroupGsrs(int $groupId): array
    {
        if (array_key_exists($groupId, $this->groupGsrCache)) {
            return $this->groupGsrCache[$groupId];
        }

        $groupView = $this->groupViewFactory->createFrom($groupId);
        if (!$groupView) {
            $this->groupGsrCache[$groupId] = [];
            return [];
        }

        $gsrIds = [];
        foreach ($groupView->getMembers() as $member) {
            if ($member->isGSR()) {
                $gsrIds[] = $member->getId();
            }
        }

        $this->groupGsrCache[$groupId] = $gsrIds;
        return $gsrIds;
    }

    /**
     * Get the group associated with a meeting
     *
     * @param int $postId Meeting post ID
     * @return Group|null The group, or null if the meeting has none
     */
    private function getGroupForMeeting(int $postId): ?Group
    {
        $groupId = get_post_meta($postId, $this->meeting_config['GROUP_META_KEY'], true);

        if (empty($groupId)) {
            return null;
        }

        return $this->groupRepository->findById((int) $groupId);
    }

    /**
     * Make columns sortable
     *
     * @param array<string, mixed> $columns Sortable columns
     * @return array<string, mixed> Modified sortable columns
     */
    public function makeSortableColumns(array $columns): array
    {
        $columns['group'] = 'group';

        return $columns;
    }

    /**
     * Sort by the name of the meeting's group, as the Group column shows it
     *
     * The name is looked up as the list is read rather than copied onto the
     * meeting, so a renamed group needs nothing refreshed. It is a subquery
     * rather than a join so that a meeting is never listed twice, and so that
     * it cannot clash with the joins a search adds.
     *
     * A meeting with no group sorts after the rest. Meetings of one group sort
     * by title, then ID, so that none is repeated or missed between pages.
     *
     * @param string $orderby The ORDER BY clause
     * @param WP_Query $query The query object
     * @return string Modified ORDER BY clause
     */
    public function sortByGroupName(string $orderby, WP_Query $query): string
    {
        if ($query->get('orderby') !== 'group' || !$this->isMeetingList($query)) {
            return $orderby;
        }

        global $wpdb;

        $order = $query->get('order');
        $direction = is_string($order) && strtoupper($order) === 'ASC' ? 'ASC' : 'DESC';

        $groupName = "SELECT sort_group.post_title FROM {$wpdb->postmeta} AS sort_meta"
            . " INNER JOIN {$wpdb->posts} AS sort_group ON sort_group.ID = CAST(sort_meta.meta_value AS UNSIGNED)"
            . " AND sort_group.post_type = '" . $this->postTypes->group() . "'"
            . " WHERE sort_meta.post_id = {$wpdb->posts}.ID"
            . " AND sort_meta.meta_key = '" . $this->meeting_config['GROUP_META_KEY'] . "'"
            . ' ORDER BY sort_meta.meta_id LIMIT 1';

        return "COALESCE(NULLIF(({$groupName}), ''), 'zzz_none') {$direction},"
            . " {$wpdb->posts}.post_title ASC, {$wpdb->posts}.ID ASC";
    }

    /** Whether this is the query behind the admin's list of meetings. */
    private function isMeetingList(WP_Query $query): bool
    {
        if (!is_admin() || !$query->is_main_query()) {
            return false;
        }

        $screen = get_current_screen();
        return $screen && $screen->post_type === $this->postTypes->meeting();
    }

    /**
     * Check if this is a search query for our post type
     *
     * @param WP_Query $query
     * @return bool
     */
    private function isSearchQuery(WP_Query $query): bool
    {
        return $query->is_search() && $this->isMeetingList($query);
    }

    /**
     * Join the posts table with postmeta and tsml_group posts for search
     *
     * @param string $join The JOIN clause
     * @param WP_Query $query The query object
     * @return string Modified JOIN clause
     */
    public function searchJoin(string $join, WP_Query $query): string
    {
        if (!$this->isSearchQuery($query)) {
            return $join;
        }

        global $wpdb;

        // Join to get the group_id from postmeta
        $join .= " LEFT JOIN {$wpdb->postmeta} AS group_meta ON ({$wpdb->posts}.ID = group_meta.post_id AND group_meta.meta_key = '" . $this->meeting_config['GROUP_META_KEY'] . "')";

        // Join to get the group post to search its title
        $join .= " LEFT JOIN {$wpdb->posts} AS group_post ON (group_meta.meta_value = group_post.ID AND group_post.post_type = '" . $this->postTypes->group() . "')";

        return $join;
    }

    /**
     * Modify the WHERE clause to include group name in search
     *
     * @param string $where The WHERE clause
     * @param WP_Query $query The query object
     * @return string Modified WHERE clause
     */
    public function searchWhere(string $where, WP_Query $query): string
    {
        if (!$this->isSearchQuery($query)) {
            return $where;
        }

        global $wpdb;

        $searchTerm = $query->get('s');
        if (empty($searchTerm)) {
            return $where;
        }

        // Escape the search term for LIKE
        $like = '%' . $wpdb->esc_like($searchTerm) . '%';

        // Add group post_title to the search
        // Find the existing search condition and extend it.
        //
        // preg_replace() returns null on a PCRE failure. Fall back to the
        // clause as it arrived rather than to '', which would drop the WHERE
        // restriction altogether and widen the query to every post.
        return preg_replace(
            "/\(\s*{$wpdb->posts}\.post_title\s+LIKE\s*('[^']+')(\s*\))/",
            "({$wpdb->posts}.post_title LIKE $1 OR group_post.post_title LIKE $1$2",
            $where
        ) ?? $where;
    }

    /**
     * Ensure distinct results when joining tables
     *
     * @param string $distinct The DISTINCT clause
     * @param WP_Query $query The query object
     * @return string Modified DISTINCT clause
     */
    public function searchDistinct(string $distinct, WP_Query $query): string
    {
        if (!$this->isSearchQuery($query)) {
            return $distinct;
        }

        return 'DISTINCT';
    }
}
