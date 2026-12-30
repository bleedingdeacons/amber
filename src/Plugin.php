<?php

declare(strict_types=1);

namespace Amber;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use Amber\Admin\DeveloperDashboard;
use Amber\Admin\ExtendedValues\CommitteeExtendedValuesField;
use Amber\Admin\ExtendedValues\ExtendedValuesMetaBox;
use Amber\Admin\IntergroupMeetings\IntergroupAttendanceAdmin;
use Amber\Admin\IntergroupMeetings\IntergroupMeetingAdmin;
use Amber\Admin\IntergroupMeetings\IntergroupMeetingDashboard;
use Amber\Admin\IntergroupMeetings\IntergroupMeetingSortValues;
use Amber\Admin\IntergroupMeetings\ReportsAdmin;
use Amber\Admin\Meetings\MeetingAdmin;
use Amber\Admin\Meetings\MeetingDashboard;
use Amber\Admin\Members\DirectoryDashboard;
use Amber\Admin\Members\MemberPasswordAdmin;
use Amber\Admin\Members\MemberAdmin;
use Amber\Admin\Members\MemberSortValues;
use Amber\Admin\Members\AnonymousNameValidator;
use Amber\Admin\Members\PersonalEmailValidator;
use Amber\Admin\Positions\PositionAdmin;
use Amber\Admin\Committees\CommitteeAssignmentController;
use Amber\Admin\Committees\CommitteeTree;
use Amber\Admin\Positions\PositionDashboard;
use Amber\Admin\Positions\PositionNameValidator;
use Amber\Admin\Positions\PositionSortValues;
use Amber\Core\AmberServiceProvider;
use Amber\Core\MenuRegistrar;
use Amber\Core\PostTypes;
use Amber\Managers\FrontPageManager;
use Amber\Managers\IntergroupManager;
use Amber\Managers\PositionShortcodeRenderer;
use Amber\Managers\SortValueRefresher;
use Amber\Services\ShortcodeService;
use Amber\Shortcodes\TodaysMeetingsShortcode;
use Psr\Container\ContainerInterface;
use Unity\Auth\Interfaces\PasswordCredentialRepository;
use Unity\Committees\Interfaces\CommitteeRepository;
use Unity\Core\Interfaces\Container;
use Unity\IntergroupMeetings\Interfaces\GroupAttendanceFinder;
use Unity\IntergroupMeetings\Interfaces\IntergroupMeetingFinder;
use Unity\IntergroupMeetings\Interfaces\OfficerAttendanceFinder;
use Unity\Meetings\Interfaces\MeetingFinder;
use Unity\Members\Interfaces\MemberChangeTracker;
use Unity\Members\Interfaces\MemberFinder;
use Unity\Positions\Interfaces\PositionFinder;

use RuntimeException;

use function add_action;
use function is_admin;

/**
 * Main Amber Plugin Class
 *
 * Orchestrates plugin lifecycle: service registration, admin initialisation,
 * and version-gated migrations. Service registration is delegated to
 * AmberServiceProvider; menu structure to MenuRegistrar; help page rendering
 * to HelpPage.
 */
class Plugin
{
    use \Scribe\HasLogger;

    protected static function logChannel(): string
    {
        return 'amber';
    }

    private static ?ContainerInterface $container = null;
    private static bool $initialized = false;

    /**
     * Legacy constants — kept for backward compatibility with any code
     * referencing Plugin::MENU_SLUG or Plugin::MENU_CAPABILITY.
     */
    public const MENU_SLUG = MenuRegistrar::MENU_SLUG;
    public const MENU_CAPABILITY = MenuRegistrar::MENU_CAPABILITY;


    /**
     * Initialize the plugin
     *
     * @param Container $unityContainer The Unity dependency container
     */
    public static function init(Container $unityContainer): void
    {
        if (self::$initialized) {
            return;
        }

        self::requireFinders($unityContainer);

        self::$container = $unityContainer;

        (new AmberServiceProvider())->register($unityContainer);

        self::$initialized = true;

        // Initialize IntergroupManager (hooks and meta updates)
        self::$container->get(IntergroupManager::class);

        // Not only in the admin: the API, cron and WP-CLI save members and
        // positions too, and the lists have to sort by what they saved.
        self::$container->get(SortValueRefresher::class);

        // Initialize FrontPageManager (hooks and meta updates)
        self::$container->get(FrontPageManager::class);


        // Initialize shortcode renderer (always needed for front-end shortcodes)
        self::$container->get(PositionShortcodeRenderer::class);

        // Register general-purpose shortcodes on the init hook (same timing as
        // Confur). Each tag is guarded by shortcode_exists so whichever plugin
        // registers first wins and the other no-ops — both plugins ship the
        // same implementation so behaviour is identical either way.
        // The container returns mixed, so the callable array is unverifiable
        // without narrowing first — and a mis-bound service would otherwise
        // fail at hook time, not here.
        $shortcodeService = self::$container->get(ShortcodeService::class);
        if ($shortcodeService instanceof ShortcodeService) {
            add_action('init', [$shortcodeService, 'registerShortcodes']);
        }

        // Initialize admin services
        if (is_admin()) {
            /** @var PostTypes $postTypes */
            $postTypes = self::$container->get(PostTypes::class);
            add_action('admin_menu', fn () => MenuRegistrar::registerMenus($postTypes));
            add_action('admin_menu', [MenuRegistrar::class, 'registerHelpMenu'], 999);

            self::$container->get(PositionAdmin::class);
            self::$container->get(PositionNameValidator::class);
            self::$container->get(MemberAdmin::class);
            self::$container->get(ExtendedValuesMetaBox::class);
            self::$container->get(AnonymousNameValidator::class);
            self::$container->get(PersonalEmailValidator::class);
            self::$container->get(MeetingAdmin::class);
            self::$container->get(IntergroupMeetingAdmin::class);
            self::$container->get(PositionDashboard::class);
            self::$container->get(MeetingDashboard::class);
            self::$container->get(DirectoryDashboard::class);

            // Committees, feature-detected. Unity ships the contracts but binds
            // nothing, and tsml-for-unity only started binding them in v1.23.0 --
            // resolving unconditionally would fatal every site still on an older
            // one. Absent the binding the screen simply does not appear.
            // The member password screen, feature-detected on the store.
            // Unity declares the contract and tsml-for-unity supplies the
            // implementation, so a site running an older either has no
            // such binding — and resolving it unconditionally would fatal
            // the whole admin. The same reasoning as the committee
            // screens below.
            if (self::$container->has(PasswordCredentialRepository::class)) {
                self::$container->get(MemberPasswordAdmin::class);
            }

            if (self::$container->has(CommitteeRepository::class)) {
                self::$container->get(CommitteeTree::class);
                self::$container->get(CommitteeAssignmentController::class);
                self::$container->get(CommitteeExtendedValuesField::class);
            }

            // Run metadata migrations once per version upgrade (deferred to admin_init
            // so that $wp_rewrite and other globals are available)
            add_action('admin_init', [self::class, 'maybeRunMigrations']);
            self::$container->get(IntergroupMeetingDashboard::class);
            self::$container->get(IntergroupAttendanceAdmin::class);
            self::$container->get(ReportsAdmin::class);
            self::$container->get(DeveloperDashboard::class);
        }

        self::logDebug('Initialised', ['version' => defined('AMBER_VERSION') ? AMBER_VERSION : 'unknown']);
    }

    /**
     * Stop here, with a notice, on a Unity or tsml-for-unity too old to search
     * and page through its records.
     *
     * Left to run, the first screen to ask for one would take the whole admin
     * down with it.
     */
    private static function requireFinders(Container $unityContainer): void
    {
        $finders = [
            MemberFinder::class,
            PositionFinder::class,
            MeetingFinder::class,
            IntergroupMeetingFinder::class,
            GroupAttendanceFinder::class,
            OfficerAttendanceFinder::class,
        ];

        foreach ($finders as $finder) {
            if (!$unityContainer->has($finder)) {
                throw new RuntimeException(
                    "Nothing on this site provides {$finder}. Please update Unity and TSML for Unity."
                );
            }
        }
    }

    /**
     * Run one-off metadata migrations when the plugin version changes.
     *
     * Compares the stored version against AMBER_VERSION and, on mismatch,
     * regenerates all position, member and intergroup meeting sort-key metadata so that column sorting
     * works correctly without a manual WP-CLI step after deployment.
     */
    public static function maybeRunMigrations(): void
    {
        $optionKey      = 'amber_db_version';
        $currentVersion = defined('AMBER_VERSION') ? AMBER_VERSION : '0.0.0';
        $storedVersion  = get_option($optionKey, '');

        if ($storedVersion === $currentVersion) {
            return;
        }

        try {
            /** @var PositionSortValues $positions */
            $positions = self::getContainer()->get(PositionSortValues::class);
            $positionCount = $positions->updateAll();

            /** @var MemberSortValues $members */
            $members = self::getContainer()->get(MemberSortValues::class);
            $memberCount = $members->updateAll();

            /** @var IntergroupMeetingSortValues $intergroupMeetings */
            $intergroupMeetings = self::getContainer()->get(IntergroupMeetingSortValues::class);
            $intergroupMeetingCount = $intergroupMeetings->updateAll();

            self::logInfo('Amber migration complete', [
                'from'              => $storedVersion ?: '(none)',
                'to'                => $currentVersion,
                'positions_updated' => (string) $positionCount,
                'members_updated'   => (string) $memberCount,
                'intergroup_meetings_updated' => (string) $intergroupMeetingCount,
            ]);
        } catch (\Throwable $e) {
            self::logError('Amber migration failed', [
                'error' => $e->getMessage(),
            ]);
        }

        update_option($optionKey, $currentVersion);
    }

    /**
     * Get the dependency container
     *
     * @return ContainerInterface
     * @throws RuntimeException If plugin is not initialized
     */
    public static function getContainer(): ContainerInterface
    {
        if (self::$container === null) {
            throw new RuntimeException('Amber Plugin not initialized');
        }
        return self::$container;
    }
}
