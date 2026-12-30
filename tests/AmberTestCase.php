<?php

declare(strict_types=1);

namespace Amber\Tests;

use Amber\Core\PostTypes;
use Unity\Core\Interfaces\Configuration;
use Unity\IntergroupMeetings\Interfaces\GroupAttendanceFinder;
use Unity\IntergroupMeetings\Interfaces\IntergroupMeetingFinder;
use Unity\IntergroupMeetings\Interfaces\OfficerAttendanceFinder;
use Unity\Meetings\Interfaces\MeetingFinder;
use Unity\Members\Interfaces\MemberFinder;
use Unity\Positions\Interfaces\PositionFinder;
use Unity\Core\Interfaces\PostTypes as UnityPostTypes;
use Scrutiny\Privacy\PersonalDataPolicy;
use function Brain\Monkey\Actions\has;
use BleedingDeacons\WpMocks\Doubles\FakeWpdb;
use BleedingDeacons\WpMocks\TestCase;
use BleedingDeacons\WpMocks\WpState;
use Brain\Monkey\Filters;
use Unity\Testing\Doubles\FakeContainer;
use Unity\Testing\Doubles\InMemoryIntergroupMeetingFinder;
use Unity\Testing\Doubles\InMemoryMeetingFinder;
use Unity\Testing\Doubles\InMemoryMemberFinder;
use Unity\Testing\Doubles\InMemoryPositionFinder;
use Unity\Testing\Doubles\PostTypesStub;

/**
 * Base case for tests that touch the WordPress stubs.
 *
 * The stubs, the state store and the $wpdb double now come from
 * bleedingdeacons/wp-mocks — they were largely factored out of this plugin's
 * own copies — so the shared TestCase handles resetting them, along with the
 * Brain Monkey lifecycle and Mockery integration. What is left here is the
 * handful of helpers every admin test needs: seeding options, fields and
 * posts, and capturing what a render method echoes.
 */
abstract class AmberTestCase extends TestCase
{
    protected FakeWpdb $wpdb;

    protected function setUp(): void
    {
        parent::setUp();

        $this->wpdb = $GLOBALS['wpdb'];
        $this->wpdb->reset();

        $_GET = [];
        $_POST = [];
        $_REQUEST = [];
    }

    protected function tearDown(): void
    {
        $_GET = [];
        $_POST = [];
        $_REQUEST = [];

        parent::tearDown();
    }

    // ── seeding ──────────────────────────────────────────────────────

    protected function setOption(string $name, mixed $value): void
    {
        WpState::$options[$name] = $value;
    }

    /** Seed an ACF field value for a post. */
    protected function setField(int $postId, string $selector, mixed $value): void
    {
        WpState::$fields[$postId . '|' . $selector] = $value;
    }

    /** Seed a post, returning it. */
    protected function makePost(int $id, string $type = 'post', array $extra = []): \WP_Post
    {
        $post = new \WP_Post(array_merge([
            'ID'         => $id,
            'post_type'  => $type,
            'post_title' => 'Post ' . $id,
            'post_status' => 'publish',
        ], $extra));

        WpState::$posts[$id] = $post;
        WpState::$postTypes[$id] = $type;

        return $post;
    }

    protected function setPostMeta(int $postId, string $key, mixed $value): void
    {
        WpState::$postMeta[$postId][$key] = $value;
    }

    /** Set the screen get_current_screen() reports. */
    protected function setScreen(string $id, string $base = 'post', string $postType = ''): void
    {
        WpState::$screen = new \WP_Screen([
            'id' => $id,
            'base' => $base,
            'post_type' => $postType,
        ]);
    }

    /** Make current_user_can() answer false for everything. */
    protected function denyCapability(): void
    {
        WpState::$userCan = false;
    }

    // ── post types ───────────────────────────────────────────────────

    /** The post types as a real site names them. */
    protected function postTypes(): PostTypes
    {
        return PostTypes::from(new FakeContainer([UnityPostTypes::class => new PostTypesStub()]));
    }

    // ── container ────────────────────────────────────────────────────

    /**
     * A container that resolves any dependency to a usable double.
     *
     * Configuration yields a config array carrying every key Amber's
     * constructors read; the final, side-effect-free PersonalDataPolicy is
     * built for real; any repository's findAll() answers with an empty array
     * so migration sweeps iterate cleanly; everything else is a bare mock.
     */
    protected function mockContainer(): FakeContainer
    {
        // Presets, because Amber asks has() first and that is false for
        // anything only the resolver can answer.
        return new FakeContainer([
            UnityPostTypes::class => new PostTypesStub(),
            MemberFinder::class => new InMemoryMemberFinder(),
            PositionFinder::class => new InMemoryPositionFinder(),
            MeetingFinder::class => new InMemoryMeetingFinder(),
            IntergroupMeetingFinder::class => new InMemoryIntergroupMeetingFinder(),
            GroupAttendanceFinder::class => $this->createMock(GroupAttendanceFinder::class),
            OfficerAttendanceFinder::class => $this->createMock(OfficerAttendanceFinder::class),
        ], function (string $id) {
            if ($id === Configuration::class) {
                $config = $this->createMock(Configuration::class);
                $config->method('getConfig')->willReturn([
                    'FIELD_ANONYMOUS_NAME'      => 'anon-name',
                    'SHORT_DESCRIPTION'         => 'short-desc',
                    'FIELD_MEETING_TITLE'       => 'meeting-title',
                    'FIELD_POSITION_LONG_NAME'  => 'position-long-name',
                    'FIELD_POSITION_SHORT_NAME' => 'position-short-name',
                ]);

                return $config;
            }

            if ($id === PersonalDataPolicy::class) {
                return new PersonalDataPolicy();
            }

            $mock = $this->createMock($id);
            if (method_exists($id, 'findAll')) {
                $mock->method('findAll')->willReturn([]);
            }

            return $mock;
        });
    }

    // ── assertions helpers ───────────────────────────────────────────

    /** Capture everything a callable echoes. */
    protected function capture(callable $fn): string
    {
        ob_start();
        try {
            $fn();
        } finally {
            $output = (string) ob_get_clean();
        }

        return $output;
    }

    /**
     * Whether anything is hooked to a given name, as an action or a filter.
     *
     * Brain Monkey keeps actions and filters in separate stores, and WordPress
     * itself does not care which a caller used � several of the names these
     * tests assert on are filters (manage_*_posts_columns) sitting alongside
     * actions (save_post_*). This asks the question the old
     * WpState::$hooks[$hook] lookup asked: is *something* registered here.
     *
     * Actions\has()/Filters\has() answer with a priority � an int, possibly
     * 0 � or false, so the test is against false rather than truthiness.
     */
    protected function assertHookAdded(string $hook, string $message = ''): void
    {
        self::assertTrue(
            has($hook) !== false || Filters\has($hook) !== false,
            $message !== '' ? $message : sprintf('Failed asserting that "%s" was hooked.', $hook)
        );
    }

    /** Menu entries registered via add_menu_page()/add_submenu_page(). */
    protected function registeredMenuSlugs(): array
    {
        return array_column(WpState::$menus, 'slug');
    }
}
