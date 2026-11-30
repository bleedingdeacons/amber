<?php

declare(strict_types=1);

namespace Amber\Admin\ExtendedValues;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use Closure;
use Unity\Core\Interfaces\Configuration;
use Unity\Core\Interfaces\KeyValueStoreInterface;
use WP_Post;

use function add_action;
use function add_meta_box;
use function current_user_can;

/**
 * "Extended values" box on the edit screen of every Unity model kept as a
 * post: members, meetings, groups, positions and intergroup meetings.
 *
 * Lists the record's Unity extended values: what other plugins keep against
 * it beyond Unity's own fields, such as Reach's `AppleUserId` on a member.
 * They are stored outside ACF, so without this box an administrator has no
 * way to see them at all.
 *
 * <p><b>Read-only.</b> Values are written by the plugin that owns them, which
 * knows what they mean; an edit box here would let somebody break a sign-in
 * link without knowing it was one.</p>
 *
 * <p>A model gets the box only when its implementation publishes a
 * `POST_TYPE` in Unity's configuration. TSML publishes none for locations,
 * which it edits inside the meeting screen, so locations have no box. A post
 * type with no edit screen of its own simply never fires the hook.</p>
 */
final class ExtendedValuesMetaBox
{
    public const BOX_ID = 'amber-extended-values';

    /** @var array<string, Closure(int): ?KeyValueStoreInterface> Post type => find the record by id. */
    private array $lookups = [];

    /**
     * @param array<class-string, Closure(int): ?KeyValueStoreInterface> $lookups
     *        Unity model interface => find that model by post id.
     */
    public function __construct(Configuration $configuration, array $lookups)
    {
        foreach ($lookups as $model => $find) {
            $config = $configuration->getConfig($model) ?? [];
            $postType = $config['POST_TYPE'] ?? null;

            if (is_string($postType) && $postType !== '') {
                $this->lookups[$postType] = $find;
            }
        }

        if ($this->lookups !== []) {
            add_action('add_meta_boxes', [$this, 'addMetaBox'], 10, 2);
        }
    }

    /**
     * @param string $postType The screen's post type.
     * @param mixed  $post     The post being edited; a comment on the comment screen.
     */
    public function addMetaBox(string $postType, mixed $post): void
    {
        if (!isset($this->lookups[$postType]) || !$post instanceof WP_Post) {
            return;
        }

        if (!current_user_can('edit_post', $post->ID)) {
            return;
        }

        add_meta_box(self::BOX_ID, 'Extended values', [$this, 'render'], $postType, 'side', 'low');
    }

    public function render(WP_Post $post): void
    {
        $find = $this->lookups[$post->post_type] ?? null;
        $values = $find !== null ? ($find($post->ID)?->allUnityExtendedValues() ?? []) : [];

        echo ExtendedValuesTable::html($values);
    }
}
