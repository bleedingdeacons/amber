<?php

declare(strict_types=1);

namespace Amber\Admin\ExtendedValues;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use Unity\Committees\Interfaces\Committee;
use Unity\Committees\Interfaces\CommitteeRepository;
use Unity\Core\Interfaces\Configuration;
use WP_Term;

use function add_action;
use function current_user_can;

/**
 * "Extended values" row on the committee edit screen.
 *
 * Committees are taxonomy terms, and a term edit screen has no meta boxes,
 * so the same read-only table as {@see ExtendedValuesMetaBox} goes in as a
 * row at the foot of the form instead.
 */
final class CommitteeExtendedValuesField
{
    public function __construct(
        Configuration $configuration,
        private readonly CommitteeRepository $committees,
    ) {
        $config = $configuration->getConfig(Committee::class) ?? [];
        $taxonomy = $config['TAXONOMY'] ?? null;

        if (is_string($taxonomy) && $taxonomy !== '') {
            add_action($taxonomy . '_edit_form_fields', [$this, 'render'], 99);
        }
    }

    public function render(WP_Term $term): void
    {
        if (!current_user_can('edit_term', $term->term_id)) {
            return;
        }

        $values = $this->committees->findById($term->term_id)?->allUnityExtendedValues() ?? [];

        echo '<tr class="form-field"><th scope="row">Extended values</th><td>'
            . ExtendedValuesTable::html($values)
            . '<p class="description">Kept by other plugins; read-only.</p></td></tr>';
    }
}
