<?php

declare(strict_types=1);

namespace Amber\Managers;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use Amber\Admin\IntergroupMeetings\IntergroupMeetingSortValues;
use Amber\Admin\Members\MemberSortValues;
use Amber\Admin\Positions\PositionSortValues;
use Amber\Core\PostTypes;
use Scribe\HasLogger;
use Unity\Core\Interfaces\Configuration;
use Unity\Core\RecordStatus;
use Unity\Members\Interfaces\Member;
use Unity\Members\Interfaces\MemberFinder;
use Unity\Members\MemberQuery;
use WP_Post;

use function add_action;
use function get_post_type;
use function maybe_unserialize;

/**
 * Keeps the values the Members, Positions and Intergroup Meetings lists sort by
 * up to date.
 *
 * WordPress announces a saved post before its ACF fields are written, whether
 * the save came from the edit screen, an import or the API. So a save is only
 * noted, and the values are stored once at the end of the request, when every
 * field has been written.
 *
 * Some values are copied from another record, so a save can also touch
 * records that were not saved: a member's position shows its holder, and
 * members show the names of their position and home group.
 *
 * An intergroup meeting's fields can also be written with no save at all, which
 * is how the API checks an attendee in. Those writes are noted as well.
 */
class SortValueRefresher
{
    use HasLogger;

    /** @var array<int, true> Members saved in this request */
    private array $members = [];

    /** @var array<int, true> Positions saved in this request */
    private array $positions = [];

    /** @var array<int, true> Positions whose holder may have changed */
    private array $heldPositions = [];

    /** @var array<int, true> Groups saved in this request */
    private array $groups = [];

    /** @var array<int, true> Intergroup meetings saved or checked in to in this request */
    private array $intergroupMeetings = [];

    /** The ACF field naming a member's position; empty when there is none. */
    private readonly string $positionField;

    public function __construct(
        Configuration $configuration,
        private readonly PostTypes $postTypes,
        private readonly MemberFinder $finder,
        private readonly MemberSortValues $memberSortValues,
        private readonly PositionSortValues $positionSortValues,
        private readonly IntergroupMeetingSortValues $intergroupMeetingSortValues
    ) {
        $field = $configuration->getConfig(Member::class)['FIELD_INTERGROUP_POSITION'] ?? '';
        $this->positionField = is_string($field) ? $field : '';

        add_action('save_post_' . $postTypes->member(), [$this, 'noteMember'], 10, 2);
        add_action('save_post_' . $postTypes->position(), [$this, 'notePosition'], 10, 2);
        add_action('save_post_' . $postTypes->group(), [$this, 'noteGroup'], 10, 2);
        add_action('save_post_' . $postTypes->intergroupMeeting(), [$this, 'noteIntergroupMeeting'], 10, 2);

        foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $written) {
            add_action($written, [$this, 'noteFieldWritten'], 10, 3);
        }

        // Before priority 1, where WordPress sends the page: the next request
        // should find the values stored.
        add_action('shutdown', [$this, 'refresh'], 0);
    }

    protected static function logChannel(): string
    {
        return 'amber';
    }

    public function noteMember(int $postId, WP_Post $post): void
    {
        if ($post->post_status === 'auto-draft') {
            return;
        }

        $this->members[$postId] = true;

        // Read now for the position they are leaving. refresh() reads it again
        // for the one they have moved to.
        $this->noteHeldPositions($postId);
    }

    public function notePosition(int $postId, WP_Post $post): void
    {
        if ($post->post_status !== 'auto-draft') {
            $this->positions[$postId] = true;
        }
    }

    public function noteGroup(int $postId, WP_Post $post): void
    {
        if ($post->post_status !== 'auto-draft') {
            $this->groups[$postId] = true;
        }
    }

    public function noteIntergroupMeeting(int $postId, WP_Post $post): void
    {
        if ($post->post_status !== 'auto-draft') {
            $this->intergroupMeetings[$postId] = true;
        }
    }

    /**
     * Runs for every post meta written on the site, so the cheap tests come
     * first. A key starting with an underscore is not a field: it is
     * WordPress's or ACF's own, or one of the values stored here.
     *
     * @param mixed $metaId One ID, or a list of them when deleted
     */
    public function noteFieldWritten(mixed $metaId, int $postId, string $key): void
    {
        if (str_starts_with($key, '_') || isset($this->intergroupMeetings[$postId])) {
            return;
        }

        if (get_post_type($postId) === $this->postTypes->intergroupMeeting()) {
            $this->intergroupMeetings[$postId] = true;
        }
    }

    /** Store the sort values of everything the request's saves touched. */
    public function refresh(): void
    {
        foreach (array_keys($this->members) as $memberId) {
            $this->noteHeldPositions($memberId);
        }

        $members = $this->members;
        $positions = $this->positions + $this->heldPositions;
        $groups = $this->groups;
        $renamed = $this->positions;
        $intergroupMeetings = $this->intergroupMeetings;

        $this->members = $this->positions = $this->heldPositions = $this->groups = [];
        $this->intergroupMeetings = [];

        $this->attempt('members naming a saved position or group', function () use (&$members, $renamed, $groups): void {
            $members += $this->membersNaming($renamed, $groups);
        });

        // Members first. Storing a value clears Unity's cache of that type, and
        // each position reads every member.
        foreach (array_keys($members) as $memberId) {
            $this->attempt("member {$memberId}", fn () => $this->memberSortValues->update($memberId));
        }

        foreach (array_keys($positions) as $positionId) {
            $this->attempt("position {$positionId}", fn () => $this->positionSortValues->update($positionId));
        }

        foreach (array_keys($intergroupMeetings) as $meetingId) {
            $this->attempt(
                "intergroup meeting {$meetingId}",
                fn () => $this->intergroupMeetingSortValues->update($meetingId)
            );
        }
    }

    /**
     * The members whose sort values copy the name of one of these records.
     *
     * @param array<int, true> $positions
     * @param array<int, true> $groups
     * @return array<int, true>
     */
    private function membersNaming(array $positions, array $groups): array
    {
        $naming = [];

        if ($positions === [] && $groups === []) {
            return $naming;
        }

        foreach ($this->finder->find(new MemberQuery(status: RecordStatus::Any)) as $member) {
            if (isset($positions[$member->getIntergroupPosition()]) || isset($groups[$member->getHomeGroup()])) {
                $naming[$member->getId()] = true;
            }
        }

        return $naming;
    }

    /**
     * Read from the field rather than the member, because a binned member has
     * given up their position too.
     */
    private function noteHeldPositions(int $memberId): void
    {
        if ($this->positionField === '') {
            return;
        }

        $value = get_field($this->positionField, $memberId);

        if (is_string($value) && str_starts_with($value, 'a:')) {
            $value = maybe_unserialize($value);
        }

        foreach (is_array($value) ? $value : [$value] as $held) {
            $positionId = $held instanceof WP_Post ? $held->ID : (is_numeric($held) ? (int) $held : 0);

            if ($positionId > 0) {
                $this->heldPositions[$positionId] = true;
            }
        }
    }

    /**
     * One record that cannot be read must not leave the rest out of date.
     *
     * @param callable(): void $store
     */
    private function attempt(string $what, callable $store): void
    {
        try {
            $store();
        } catch (\Throwable $e) {
            self::logError("Sort values not stored for {$what}", ['error' => $e->getMessage()]);
        }
    }
}
