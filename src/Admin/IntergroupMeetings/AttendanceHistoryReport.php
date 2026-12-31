<?php

declare(strict_types=1);

namespace Amber\Admin\IntergroupMeetings;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use DateTimeImmutable;

use function admin_url;
use function esc_attr;
use function esc_html;
use function esc_url;
use function plugin_dir_url;
use function sanitize_text_field;
use function wp_date;
use function wp_enqueue_script;
use function wp_unslash;

/**
 * The Attendance history tab of the Reports screen.
 *
 * Shows every group and service position against the intergroup meetings of a
 * period. Each grid is an ordinary table, so that it can be read out, selected
 * and printed over several pages; the script beside it copies one as a table or
 * a picture, and the browser's own print dialog saves the page as a PDF.
 *
 * It names groups and positions only, never the people who came for them, so
 * that a copy can be passed around.
 */
final readonly class AttendanceHistoryReport
{
    private const PRESETS = [
        6 => '6 months',
        12 => '1 year',
        24 => '2 years',
        60 => '5 years',
    ];

    /** The most meetings whose columns fit across a printed page at full width. */
    private const ROOMY_COLUMNS = 24;

    public function __construct(private AttendanceHistoryReader $reader)
    {
    }

    /**
     * @param array<string, string> $screen The query arguments that lead back to this tab
     */
    public function render(array $screen): void
    {
        $today = new DateTimeImmutable((string) wp_date('Y-m-d'));
        $period = ReportPeriod::between(self::requested('from'), self::requested('to'), $today);
        $history = $this->reader->read($period);

        $this->enqueueScript();

        echo '<div class="ah-report" data-file-name="' . esc_attr(
            'Intergroup attendance ' . $period->from->format('Y-m-d') . ' to ' . $period->to->format('Y-m-d')
        ) . '">';

        $this->renderPeriodForm($screen, $period, $today);

        echo '<h2 class="ah-title">Intergroup attendance, ' . esc_html($period->label()) . '</h2>';

        if ($history->meetings === []) {
            echo '<p>No attendance is recorded for this period.</p>';
        } else {
            $this->renderKey();
            $this->renderGrid('Groups', 'group', $history->groups, $history->meetings);
            $this->renderGrid('Positions', 'position', $history->positions, $history->meetings);
        }

        $this->renderLeftOut('Left out, as nobody is recorded as attending', $history->unrecorded);
        $this->renderLeftOut('Left out, as the meeting has no date', $history->undated);

        echo '</div>';
    }

    /** @param array<string, string> $screen */
    private function renderPeriodForm(array $screen, ReportPeriod $period, DateTimeImmutable $today): void
    {
        echo '<form method="get" action="' . esc_url(admin_url('admin.php')) . '" class="ah-controls">';
        foreach ($screen as $name => $value) {
            echo '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '">';
        }

        foreach (['from' => $period->from, 'to' => $period->to] as $name => $date) {
            echo '<label>' . ($name === 'from' ? 'From' : 'To')
                . ' <input type="date" lang="en-GB" name="' . esc_attr($name) . '"'
                . ' value="' . esc_attr($date->format('Y-m-d')) . '"'
                . ' max="' . esc_attr($today->format('Y-m-d')) . '"></label>';
        }
        echo '<button type="submit" class="button">Show</button>';

        echo '<span class="ah-presets">Last ';
        foreach (self::PRESETS as $months => $label) {
            $preset = ReportPeriod::lastMonths($months, $today);
            $url = admin_url('admin.php?' . http_build_query($screen + [
                'from' => $preset->from->format('Y-m-d'),
                'to' => $preset->to->format('Y-m-d'),
            ]));
            $current = $preset->label() === $period->label() ? ' aria-current="true"' : '';
            echo '<a href="' . esc_url($url) . '"' . $current . '>' . esc_html($label) . '</a> ';
        }
        echo '</span>';

        // Shown by the script, as it does nothing without it.
        echo '<button type="button" class="button button-primary ah-print" hidden>Print or save as PDF</button>';
        echo '</form>';
    }

    private function renderKey(): void
    {
        echo '<p class="ah-key">';
        foreach (Presence::cases() as $presence) {
            echo '<span><span class="ah-mark ah-' . esc_attr($presence->value) . '">'
                . esc_html($presence->mark()) . '</span> ' . esc_html($presence->label()) . '</span>';
        }
        echo '</p>';
    }

    /**
     * @param array<int, AttendanceHistoryRow> $rows
     * @param array<int, HistoryMeeting> $meetings
     */
    private function renderGrid(string $title, string $one, array $rows, array $meetings): void
    {
        echo '<section class="ah-section" data-title="' . esc_attr($title) . '">';
        echo '<div class="ah-heading"><h3>' . esc_html($title) . '</h3>';
        echo '<span class="ah-copy" hidden>'
            . '<button type="button" class="button" data-copy="table">Copy table</button> '
            . '<button type="button" class="button" data-copy="picture">Copy picture</button> '
            . '<span role="status"></span></span></div>';

        if ($rows === []) {
            echo '<p>There are none.</p></section>';
            return;
        }

        $turnout = array_map(
            static fn (HistoryMeeting $meeting): int => count(array_filter(
                $rows,
                static fn (AttendanceHistoryRow $row): bool => $row->at($meeting) !== Presence::Absent
            )),
            $meetings
        );

        echo '<p class="ah-summary">' . esc_html($this->summary($one, $rows, $turnout)) . '</p>';

        $class = count($meetings) > self::ROOMY_COLUMNS ? 'ah-grid ah-many' : 'ah-grid';
        echo '<div class="ah-scroll"><table class="' . esc_attr($class) . '"><thead>';
        $this->renderHeadings($one, $meetings, $turnout);
        echo '</thead><tbody>';
        foreach ($rows as $row) {
            $this->renderRow($row, $meetings);
        }
        echo '</tbody></table></div></section>';
    }

    /**
     * @param array<int, HistoryMeeting> $meetings
     * @param array<int, int> $turnout How many came to each
     */
    private function renderHeadings(string $one, array $meetings, array $turnout): void
    {
        $most = max(1, ...$turnout);

        echo '<tr class="ah-turnout"><th scope="row">Number attending</th>';
        foreach ($turnout as $count) {
            echo '<td><span class="ah-count">' . esc_html((string) $count) . '</span>'
                . '<span class="ah-bar" style="height:' . esc_attr((string) round($count / $most * 40)) . 'px"></span></td>';
        }
        echo '<td></td><td></td></tr>';

        echo '<tr class="ah-dates"><th scope="col">' . esc_html(ucfirst($one)) . '</th>';
        foreach ($meetings as $meeting) {
            echo '<th scope="col" title="' . esc_attr($meeting->label()) . '"><span>'
                . esc_html($meeting->date->format('j M y')) . '</span></th>';
        }
        echo '<th scope="col">Attended</th><th scope="col">Rate</th></tr>';
    }

    /** @param array<int, HistoryMeeting> $meetings */
    private function renderRow(AttendanceHistoryRow $row, array $meetings): void
    {
        echo '<tr><th scope="row"><span class="ah-name">' . esc_html($row->name) . '</span>'
            . ($row->current ? '' : ' <em>(no longer listed)</em>') . '</th>';

        foreach ($meetings as $meeting) {
            $presence = $row->at($meeting);
            echo '<td class="ah-cell" data-presence="' . esc_attr($presence->value) . '"'
                . ' title="' . esc_attr($row->name . ', ' . $meeting->date->format('j F Y') . ': ' . $presence->label()) . '">'
                . '<span class="ah-mark ah-' . esc_attr($presence->value) . '" aria-hidden="true">'
                . esc_html($presence->mark()) . '</span>'
                . '<span class="screen-reader-text">' . esc_html($presence->label()) . '</span></td>';
        }

        $rate = (string) round($row->attended() / count($meetings) * 100);
        echo '<td class="ah-total">' . esc_html((string) $row->attended()) . '</td>'
            . '<td class="ah-rate"><span class="ah-percent">' . esc_html($rate) . '%</span>'
            . '<span class="ah-track"><span style="width:' . esc_attr($rate) . '%"></span></span></td></tr>';
    }

    /**
     * @param array<int, AttendanceHistoryRow> $rows
     * @param array<int, int> $turnout
     */
    private function summary(string $one, array $rows, array $turnout): string
    {
        $held = count($turnout);
        $average = round(array_sum($turnout) / $held, 1);
        $never = count(array_filter($rows, static fn (AttendanceHistoryRow $row): bool => $row->attended() === 0));

        return sprintf(
            '%d %s. On average %s %s attended. %d of %d attended no meetings.',
            $held,
            $held === 1 ? 'meeting' : 'meetings',
            $average,
            $average === 1.0 ? $one : $one . 's',
            $never,
            count($rows)
        );
    }

    /** @param array<int, string> $meetings */
    private function renderLeftOut(string $why, array $meetings): void
    {
        if ($meetings !== []) {
            echo '<p class="ah-left-out">' . esc_html($why . ': ' . implode('; ', $meetings) . '.') . '</p>';
        }
    }

    private static function requested(string $name): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only chooses what is shown
        $value = $_GET[$name] ?? '';

        return is_string($value) ? sanitize_text_field(wp_unslash($value)) : '';
    }

    private function enqueueScript(): void
    {
        wp_enqueue_script(
            'amber-attendance-history',
            plugin_dir_url(dirname(__DIR__, 3) . '/amber.php') . 'assets/js/attendance-history.js',
            [],
            defined('AMBER_VERSION') ? AMBER_VERSION : '1.0.0',
            true
        );
    }

    /** The tab's rules, for the Reports screen to print among its own. */
    public static function styles(): string
    {
        return <<<'CSS'
            .ah-report {
                --ah-attended: #1b64be;
                --ah-proxy: #84b9f3;
                --ah-absent: #f0f0f1;
                --ah-ink: #1d2327;
                --ah-muted: #50575e;
                --ah-line: #dcdcde;
                color: var(--ah-ink);
            }
            .ah-report [hidden] { display: none; }
            .ah-controls { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; margin: 16px 0; }
            .ah-presets a { margin-left: 8px; }
            .ah-presets a[aria-current] { color: inherit; font-weight: 600; text-decoration: none; }
            .ah-print { margin-left: auto !important; }
            .ah-key { display: flex; flex-wrap: wrap; gap: 20px; }
            .ah-section {
                margin: 16px 0;
                padding: 16px;
                background: #fff;
                border: 1px solid #c3c4c7;
                border-radius: 4px;
            }
            .ah-heading { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; }
            .ah-heading h3 { margin: 0; }
            /* Positioned, or the hidden text in the cells widens the whole page. */
            .ah-scroll { position: relative; overflow-x: auto; }
            .ah-grid { border-collapse: separate; border-spacing: 0; }
            .ah-grid th, .ah-grid td { padding: 1px; font-weight: 400; }
            .ah-grid tr > :first-child {
                position: sticky;
                left: 0;
                z-index: 1;
                min-width: 180px;
                max-width: 320px;
                padding-right: 12px;
                background: #fff;
                text-align: left;
            }
            .ah-grid em, .ah-left-out { color: var(--ah-muted); }
            .ah-grid tbody tr:hover > * { background: #f6f7f7; }
            .ah-mark {
                display: inline-block;
                box-sizing: border-box;
                width: 24px;
                height: 20px;
                border-radius: 3px;
                font-size: 12px;
                font-weight: 600;
                line-height: 20px;
                text-align: center;
                vertical-align: middle;
            }
            .ah-attended { background: var(--ah-attended); color: #fff; }
            .ah-proxy { background: var(--ah-proxy); color: var(--ah-ink); }
            .ah-absent { background: var(--ah-absent); box-shadow: inset 0 0 0 1px var(--ah-line); }
            .ah-turnout > * { vertical-align: bottom; text-align: center; }
            .ah-count { display: block; font-size: 11px; line-height: 14px; }
            .ah-bar { display: block; width: 16px; margin: 0 auto; border-radius: 3px 3px 0 0; background: var(--ah-attended); }
            .ah-dates > * { vertical-align: bottom; border-top: 1px solid var(--ah-line); }
            .ah-dates > :first-child, .ah-dates > :nth-last-child(-n+2) { font-weight: 600; }
            .ah-dates span { writing-mode: vertical-rl; transform: rotate(180deg); padding: 4px 0; font-size: 11px; white-space: nowrap; }
            .ah-grid .ah-total, .ah-dates > :nth-last-child(2) { padding: 1px 12px; text-align: right; }
            .ah-dates > :last-child { padding-left: 14px; text-align: left; }
            .ah-rate { white-space: nowrap; }
            .ah-percent { display: inline-block; width: 40px; text-align: right; }
            .ah-track { display: inline-block; width: 80px; height: 8px; margin-left: 8px; border-radius: 3px; background: var(--ah-absent); }
            .ah-track span { display: block; height: 100%; border-radius: 3px; background: var(--ah-attended); }

            @media (max-width: 600px) {
                .ah-grid tr > :first-child { min-width: 0; max-width: 130px; }
            }
            @media print {
                @page { size: A4 landscape; margin: 10mm; }
                #wpadminbar, #adminmenumain, #wpfooter, #screen-meta-links, .notice, .update-nag, .nav-tab-wrapper,
                .wrap > h1, .ah-controls, .ah-copy { display: none !important; }
                html.wp-toolbar { padding: 0 !important; }
                body { background: #fff !important; }
                #wpcontent, #wpbody, #wpbody-content, .wrap {
                    float: none !important;
                    margin: 0 !important;
                    padding: 0 !important;
                }
                .ah-report { font-size: 8pt; print-color-adjust: exact; -webkit-print-color-adjust: exact; }
                .ah-title { margin: 0 0 4mm; }
                .ah-section { margin: 0 0 6mm; padding: 0; border: 0; }
                .ah-scroll { overflow: visible; }
                .ah-heading, .ah-summary { break-after: avoid; }
                .ah-grid tr { break-inside: avoid; }
                .ah-grid tr > :first-child { position: static; min-width: 0; }
                .ah-mark { height: 4mm; font-size: 7pt; line-height: 4mm; }
                .ah-many { width: 100%; table-layout: fixed; }
                .ah-many tr > :first-child { width: 48mm; }
                .ah-many tr > :nth-last-child(2) { width: 13mm; padding: 1px 2px; }
                .ah-many tr > :last-child { width: 24mm; }
                .ah-many .ah-cell .ah-mark { display: block; width: 100%; overflow: hidden; }
                .ah-many .ah-bar { width: 80%; }
                .ah-many .ah-count, .ah-many .ah-dates span, .ah-many .ah-mark { font-size: 6pt; }
                .ah-many .ah-percent { width: 8mm; }
                .ah-many .ah-track { width: 12mm; margin-left: 1mm; }
            }
            CSS;
    }
}
