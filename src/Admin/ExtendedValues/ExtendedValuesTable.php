<?php

declare(strict_types=1);

namespace Amber\Admin\ExtendedValues;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use function esc_html;

/**
 * The read-only key/value table both extended-values screens show.
 *
 * Every key and value is escaped: values are written by other plugins, and
 * nothing guarantees what they hold.
 */
final class ExtendedValuesTable
{
    private function __construct()
    {
    }

    /** @param array<string, string> $values Already sorted by key, as the store returns them. */
    public static function html(array $values): string
    {
        if ($values === []) {
            return '<p class="description">No extended values.</p>';
        }

        $html = '<table class="widefat striped"><thead><tr><th>Key</th><th>Value</th></tr></thead><tbody>';
        foreach ($values as $key => $value) {
            $html .= '<tr><td><code>' . esc_html($key) . '</code></td>'
                . '<td style="word-break: break-all;"><code>' . esc_html($value) . '</code></td></tr>';
        }

        return $html . '</tbody></table>';
    }
}
