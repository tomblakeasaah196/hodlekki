<?php
// /modules/church_reports/index.php
// Church Reports: the monthly and yearly report for the Headquarters.
//   /modules/church_reports/             every report, and New report
//   /modules/church_reports/?id=N        one report as it prints, with Download
//   /modules/church_reports/?id=N&edit=1 its worksheet: every figure and paragraph
// Rendered on the server; actions go to /api/church_reports_api.php from
// assets/ui/js/pages/church-reports.js. Access: the 'church_reports' row of
// the permission matrix.
require_once __DIR__ . '/../../includes/church_reports/bootstrap.php';
$ui = [
    'title' => 'Church Reports',
    'mode' => 'strict',
    'offline' => false,
    'scripts' => ['/assets/ui/js/pages/church-reports.js'],
];
require_once '../../includes/header.php';
require_can('church_reports', 'view', 'church');

$ready = cr_ready($pdo);
$canCreate = can('church_reports', 'create', 'church');
$canEdit = can('church_reports', 'edit', 'church');
$canDelete = can('church_reports', 'delete', 'church');
$canExport = can('church_reports', 'export', 'church');
$home = '/modules/church_reports/';
$id = (int) ($_GET['id'] ?? 0);
$report = $ready && $id > 0 ? cr_get($pdo, $id) : null;
if ($report !== null && $canEdit) {
    $report = cr_current($pdo, $report, (int) $_SESSION['user_id'], date('Y-m-d'));
}
$editing = $report !== null && $canEdit && ($_GET['edit'] ?? '') === '1';
$name = static fn (array $p): string => ($p['kind'] === 'year' ? 'Annual report ' : 'Report, ') . cr_period_label($p);

/** The AI writes a report by itself the first time it is opened: church-reports.js starts it from this. */
$writing = static fn (): string => $canEdit && cr_wants_words($pdo, $report)
    ? '<div id="cr-auto" data-id="' . $report['id'] . '" data-version="' . $report['version'] . '" hidden>'
        . ui_banner('info', ['icon' => 'sparkles', 'title' => 'Writing your report', 'text' => 'Keep this page open for a moment.']) . '</div>' : '';

/** A period that has only just begun is empty: point to the one that ended. */
$early = $report !== null && $report['edits'] === [] && cr_too_early($report['figures'], $report['period'], date('Y-m-d'));
$begun = static function () use ($report, $canCreate): string {
    $last = cr_period_before($report['period']);
    return ui_banner('warning', ['title' => cr_period_label($report['period']) . ' has just begun', 'text' => 'Nothing is recorded yet. Open ' . cr_period_label($last) . ' instead.',
        'actions' => $canCreate ? ui_button('Open ' . cr_period_label($last), ['variant' => 'primary', 'attrs' => ['data-action' => 'cr.open', 'data-kind' => $last['kind'],
            'data-year' => substr($last['start'], 0, 4), 'data-month' => substr($last['start'], 5, 2)]]) : '']);
};

/** One worksheet cell. $app is the app's own figure, so a typed one can be marked. */
$cell = static function (string $table, string $row, string $col, string $label, string $type, mixed $value, mixed $app = null, bool $fixed = true): string {
    $attrs = ' data-t="' . ui_e($table) . '" data-r="' . ui_e($row) . '" data-c="' . ui_e($col) . '" aria-label="' . ui_e($label) . '"';
    if ($type === 'long') {
        return '<textarea class="ui-textarea cr-cell" rows="4" maxlength="' . CR_TEXT_MAX['long'] . '"' . $attrs . '>' . ui_e((string) $value) . '</textarea>';
    }
    $typed = $fixed && $value !== $app;
    return '<input class="ui-input cr-cell' . ($type === 'int' ? ' cr-cell--num' : '') . ($typed ? ' is-typed' : '') . '" type="' . ($type === 'date' ? 'date' : 'text') . '"'
        . ($type === 'int' ? ' inputmode="numeric" maxlength="9"' : ($type === 'text' ? ' maxlength="' . CR_TEXT_MAX['text'] . '"' : ''))
        . ' autocomplete="off" value="' . ui_e((string) $value) . '"' . ($fixed ? ' data-app="' . ui_e((string) $app) . '"' : '') . $attrs . '>';
};

/** A row of a table people can add to. */
$listRow = static function (string $table, int|string $i, array $row) use ($cell): string {
    $html = '<tr data-row>';
    foreach (CR_TABLES[$table]['cols'] as $col => [$label, $type]) {
        $html .= '<td data-label="' . ui_e($label) . '">' . $cell($table, (string) $i, $col, $label, $type, $row[$col] ?? null, null, false) . '</td>';
    }
    return $html . '<td class="is-actions">' . ui_button('Remove row', ['variant' => 'ghost', 'icon' => 'trash-2', 'icon_only' => true, 'attrs' => ['data-action' => 'cr.removeRow']]) . '</td></tr>';
};

/** One of CR_TABLES as a grid of inputs. */
$grid = static function (string $table) use ($report, $cell, $listRow): string {
    $t = CR_TABLES[$table];
    $rows = $report['data'][$table];
    $title = $t['title'];
    $year = $report['period']['kind'] === 'year';
    $before = cr_period_label(cr_period_before($report['period']));
    if ($table === 'progress') {
        $title = $year ? 'The year before' : 'The year so far';
    }
    if ($rows === [] && $t['kind'] === 'fixed') {
        return '';
    }
    $info = match ($table) {
        'people' => 'Everyone in Congregation at the end of the period, except those who moved away or joined another church. Workers and pastors are members first, so they are inside Members.',
        'growth' => 'Counted on the day each person was entered in the app, so a list entered in one go shows as one tall month.',
        'sources' => 'What each first timer answered on the welcome form.',
        'attendance' => 'Averages for the services held. Leave a box blank when nothing was recorded: it prints as a dash, not as zero. Junior Church is added to the Sunday average when it was taken on most of the Sundays.',
        'services' => 'Filled in only when two Sunday services were recorded on the same day.',
        'newcomers' => 'People by the Sunday they came for the 1st, 2nd and 3rd time, from clock-ins. Someone moved to Member by hand before 22 November 2026, or never clocked in, cannot be traced here.',
        'events' => 'Everything in Events except services and tribe, department and class meetings, with Special Events.',
        'departments' => 'Someone in two departments is in both rows, and once in the church total. From the Departments roster of that ministry year.',
        'serving' => 'Workers without a department are marked Worker in Congregation but are on no roster this ministry year.',
        'trainings' => 'Type Test under Kind for a test: its completed are those who passed.',
        'testimonies' => 'Public testimonies, unsigned. Take out anything that names a child.',
        'totals' => 'The greyed figures are worked out from the tables below. Type what the app does not know, such as last year.',
        default => '',
    };
    // A table with nothing in it is one line to open, not an empty form.
    $none = $table !== 'totals' && cr_filled($rows, array_keys($t['cols'])) === [];
    $close = $none ? '</div></details>' : '</div>';
    $html = ($none ? '<details class="cr-more"><summary>' . ui_e($title) . '<span class="ui-meta">Nothing recorded</span></summary>' : '') . '<div class="cr-grid"><div class="ui-title-row"><h3 class="ui-card__title">' . ui_e($title) . '</h3>' . ($info !== '' ? ui_info($info, 'About ' . mb_strtolower($title)) : '') . '</div>'
        . '<div class="ui-table-wrap"><table class="ui-table ui-table--compact cr-sheet' . ($t['kind'] === 'list' ? ' ui-table--stack' : '') . '" data-sheet="' . ui_e($table) . '" data-kind="' . $t['kind'] . '"><thead><tr>'
        . ($t['kind'] === 'fixed' ? '<th scope="col">' . ($table === 'progress' || $year && in_array($table, ['growth', 'attendance', 'services', 'newcomers', 'outreach'], true) ? 'Month'
            : (in_array($table, ['growth', 'attendance', 'services', 'newcomers', 'outreach'], true) ? 'Week' : 'Figure')) . '</th>' : '');
    foreach ($t['cols'] as $col => [$label, $type]) {
        $html .= '<th scope="col"' . ($type === 'int' ? ' class="cr-num"' : '') . '>' . ui_e($table === 'totals' ? ($col === 'now' ? cr_period_label($report['period']) : $before) : $label) . '</th>';
    }
    $html .= ($t['kind'] === 'list' ? '<th scope="col"><span class="sr-only">Remove</span></th>' : '') . '</tr></thead><tbody>';
    if ($t['kind'] === 'list') {
        foreach ($rows as $i => $row) {
            $html .= $listRow($table, $i, $row);
        }
        return $html . '</tbody></table></div><template data-row-for="' . ui_e($table) . '">' . $listRow($table, 'new', []) . '</template>'
            . ui_button('Add row', ['variant' => 'ghost', 'size' => 'sm', 'icon' => 'plus', 'attrs' => ['data-action' => 'cr.addRow', 'data-table' => $table]]) . $close;
    }
    $app = array_column($report['figures'][$table] ?? [], null, 'key');
    $summary = cr_summary($report['data']);
    foreach ($rows as $row) {
        $html .= '<tr><th scope="row">' . ui_e($row['label']) . '</th>';
        foreach ($t['cols'] as $col => [$label, $type]) {
            $worked = $table === 'totals' && $col === 'now' && CR_TOTALS[$row['key']][1];
            $html .= '<td>' . ($worked ? '<span class="cr-worked">' . cr_n($summary[$row['key']]['now']) . '</span>'
                : $cell($table, (string) $row['key'], $col, $row['label'] . ', ' . $label, $type, $row[$col], $app[$row['key']][$col] ?? null)) . '</td>';
        }
        $html .= '</tr>';
    }
    return $html . '</tbody></table></div>' . $close;
};
?>
<div class="ui-page">
<?php if (!$ready): ?>
    <?= ui_page_header(['title' => 'Church Reports']) ?>
    <?= ui_banner('info', ['title' => 'Almost ready', 'text' => 'Church Reports opens after the next update.']) ?>
<?php elseif ($id > 0 && $report === null): ?>
    <?= ui_page_header(['title' => 'Report not found', 'back' => ['href' => $home, 'label' => 'Church Reports']]) ?>
    <div class="ui-card"><?= ui_empty(['icon' => 'file-text', 'title' => 'Report not found', 'text' => 'It may have been deleted.',
        'actions' => ui_button('All reports', ['variant' => 'primary', 'href' => $home])]) ?></div>

<?php elseif ($editing):
    $ai = cr_ai_on($pdo);
    $cover = cr_cover($report);
?>
    <?= ui_page_header([
        'title' => 'Edit worksheet',
        'description' => $name($report['period']) . '. Already filled in: change what you like.',
        'info' => 'A figure you type is marked in gold and stays when you refresh. Clear the mark by typing the app\'s figure again. You can paste a block of cells from Excel, and move with the arrow keys and Enter.',
        'back' => ['href' => $home . '?id=' . $report['id'], 'label' => 'Back to report'],
        'actions' => ui_button('Refresh figures', ['variant' => 'secondary', 'icon' => 'refresh-cw', 'attrs' => ['data-action' => 'cr.refresh']])
            . ($ai ? ui_button('Write words', ['variant' => 'secondary', 'icon' => 'sparkles', 'attrs' => ['data-action' => 'cr.write']]) : ''),
    ]) ?>
    <?= $early ? $begun() : $writing() ?>
    <form id="cr-form" class="ui-stack ui-stack--md" data-action="cr.save" novalidate data-id="<?= $report['id'] ?>" data-version="<?= $report['version'] ?>">
        <section class="ui-card" aria-labelledby="crw-cover">
            <div class="ui-card__header"><h2 class="ui-card__title" id="crw-cover">Cover</h2></div>
            <div class="ui-card__body ui-form-grid">
                <?= ui_field('text', ['name' => 'title', 'id' => 'cr-title', 'label' => 'Title', 'value' => $cover['title'], 'attrs' => ['data-cover' => 'title', 'maxlength' => CR_COVER['title']]]) ?>
                <?= ui_field('text', ['name' => 'to', 'id' => 'cr-to', 'label' => 'Prepared for', 'value' => $cover['to'], 'attrs' => ['data-cover' => 'to', 'maxlength' => CR_COVER['to']]]) ?>
                <?= ui_field('text', ['name' => 'by', 'id' => 'cr-by', 'label' => 'Presented by', 'value' => $cover['by'], 'optional' => true, 'info' => 'The Pastor\'s name, on the cover and under the message.', 'attrs' => ['data-cover' => 'by', 'maxlength' => CR_COVER['by']]]) ?>
                <?= ui_field('text', ['name' => 'theme', 'id' => 'cr-theme', 'label' => 'Theme', 'value' => $cover['theme'], 'optional' => true, 'info' => 'The theme of the year or month, or a verse.', 'attrs' => ['data-cover' => 'theme', 'maxlength' => CR_COVER['theme']]]) ?>
            </div>
        </section>
<?php
    // Sections with something in them first; the rest wait in one card at the end.
    $full = array_values(array_filter(array_keys(CR_SECTIONS), static fn ($k) => ($x = cr_section($report, $k))['on'] || trim($x['body']) !== '' || cr_section_has_data($k, $report['data'])));
    $bare = array_values(array_diff(array_keys(CR_SECTIONS), $full));
    foreach (array_merge($full, $bare) as $key):
    $s = cr_section($report, $key);
    $isBare = in_array($key, $bare, true);
    if ($isBare && $key === $bare[0]): ?>
        <div class="ui-title-row"><h2 class="ui-card__title">Nothing recorded</h2><?= ui_info('The app holds nothing for these in this period, so they are left out of the report. Open one to add it by hand.', 'About these sections') ?></div>
<?php endif; ?>
<?php if ($isBare): ?>
        <details class="ui-card cr-more cr-more--card"><summary><?= ui_e(CR_SECTIONS[$key]) ?></summary>
<?php endif;
    $stale = cr_stale_numbers($report, $key);
?>
        <section class="<?= $isBare ? '' : 'ui-card' ?>" data-section="<?= $key ?>" aria-labelledby="crw-<?= $key ?>">
            <div class="ui-card__header">
                <div class="ui-title-row"><h2 class="ui-card__title" id="crw-<?= $key ?>"><?= ui_e(CR_SECTIONS[$key]) ?></h2>
                    <?= $s['src'] === 'ai' ? ui_badge('AI words', 'info') : '' ?></div>
                <label class="ui-check"><input type="checkbox" class="ui-switch" data-on<?= $s['on'] ? ' checked' : '' ?>>In report</label>
            </div>
            <div class="ui-card__body ui-stack ui-stack--md">
<?php if ($stale !== []): ?>
                <?= ui_banner('warning', ['title' => 'Check the words', 'text' => 'A figure changed since the AI wrote this.',
                    'info' => 'These numbers are no longer in the figures: ' . implode(', ', $stale) . '. Correct them, or write the words again.']) ?>
<?php endif; ?>
                <div class="ui-form-grid">
                    <?= ui_field('text', ['name' => $key . '_heading', 'id' => 'crh-' . $key, 'label' => 'Heading', 'value' => $s['heading'], 'attrs' => ['data-heading' => true, 'maxlength' => 80]]) ?>
                    <?= ui_field('textarea', ['name' => $key . '_body', 'id' => 'crb-' . $key, 'label' => 'Words', 'value' => $s['body'], 'class' => 'ui-span-full',
                        'info' => $key === 'opening' ? 'A draft in the Pastor\'s voice. Change it until it is theirs. Leave a blank line between paragraphs.'
                            : ($key === 'ahead' ? 'A draft of priorities worked out from the figures. Keep only what the church will really do.' : 'Leave a blank line between paragraphs. Clear it all and the app writes a plain line from the figures.'),
                        'attrs' => ['data-body' => true, 'rows' => mb_strlen($s['body']) > 500 ? 11 : 6, 'maxlength' => CR_BODY_MAX]]) ?>
                </div>
<?php if ($ai && !$isBare): ?>
                <div><?= ui_button('Write with AI', ['variant' => 'ghost', 'size' => 'sm', 'icon' => 'sparkles', 'attrs' => ['data-action' => 'cr.write', 'data-only' => $key]]) ?></div>
<?php endif; ?>
<?php foreach (CR_TABLES as $table => $t): if ($t['section'] === $key): ?>
                <?= $grid($table) ?>
<?php endif; endforeach; ?>
            </div>
        </section>
<?= $isBare ? '        </details>' . "\n" : '' ?>
<?php endforeach; ?>
<?php if ($canDelete): ?>
        <div><?= ui_button('Delete report', ['variant' => 'danger-ghost', 'icon' => 'trash-2', 'attrs' => ['data-action' => 'cr.delete', 'data-name' => $name($report['period'])]]) ?></div>
<?php endif; ?>
        <div class="cr-savebar">
            <span class="ui-meta" data-dirty aria-live="polite"></span>
            <?= ui_button('Cancel', ['variant' => 'ghost', 'href' => $home . '?id=' . $report['id']]) ?>
            <?= ui_button('Save report', ['variant' => 'primary', 'type' => 'submit', 'icon' => 'check']) ?>
        </div>
    </form>

<?php elseif ($report !== null): ?>
    <?= ui_page_header([
        'title' => 'Church report',
        'description' => $name($report['period']) . '. Read it, edit it, then download.',
        'info' => 'Figures were counted on ' . date('j M Y, g:i a', strtotime($report['figures_at'])) . '. Refresh them from the worksheet; anything typed by hand stays.',
        'back' => ['href' => $home, 'label' => 'Church Reports'],
        'actions' => ($canEdit ? ui_button('Edit worksheet', ['variant' => 'secondary', 'icon' => 'pencil', 'href' => $home . '?id=' . $report['id'] . '&edit=1']) : '')
            . ($canExport ? ui_button('Download PDF', ['variant' => 'primary', 'icon' => 'download', 'href' => '/api/church_reports_pdf.php?id=' . $report['id'], 'attrs' => ['download' => cr_pdf_name($report)]]) : ''),
    ]) ?>
    <?= $early ? $begun() : $writing() ?>
<?php
    $missing = array_filter(array_keys(CR_SECTIONS), static fn ($k) => !cr_section_has_data($k, $report['data']) && !cr_section($report, $k)['on']);
    if ($missing !== [] && !$early):
        $list = implode(', ', array_map(static fn ($k) => CR_SECTIONS[$k], $missing)); ?>
    <?= ui_banner('neutral', ['title' => 'Nothing recorded for ' . (count($missing) === 1 ? '1 section' : count($missing) . ' sections'), 'text' => $list . '.',
        'info' => 'The app holds nothing for these in this period, so they are left out. Once they are recorded, use Refresh figures in the worksheet, or type them in there.']) ?>
<?php endif; ?>
    <article class="cr-paper"><?= cr_render($report, 'web', '/assets/images/logo_hod_certificate.png') ?></article>

<?php else:
    $reports = cr_list($pdo);
    $new = $canCreate ? ui_button('New report', ['variant' => 'primary', 'icon' => 'plus', 'attrs' => ['data-dialog-open' => 'cr-new']]) : '';
?>
    <?= ui_page_header([
        'title' => 'Church Reports',
        'description' => 'Monthly and yearly reports for the Headquarters.',
        'info' => 'The app counts the figures, draws the charts and writes the words. Edit the worksheet, then download the PDF. No money and no personal details are in it.',
        'actions' => $reports !== [] ? $new : '',
    ]) ?>
    <div class="ui-card">
<?php if ($reports === []): ?>
        <?= ui_empty(['icon' => 'file-text', 'title' => 'No reports yet', 'text' => 'Start one. The app counts and writes it.', 'actions' => $new]) ?>
<?php else: ?>
        <ul class="ui-list">
<?php foreach ($reports as $r): ?>
            <li><a class="ui-list__item" href="<?= $home ?>?id=<?= (int) $r['id'] ?>"><span class="ui-list__icon"><?= ui_icon($r['kind'] === 'year' ? 'chart-column' : 'calendar') ?></span>
                <span class="ui-list__main"><span class="ui-list__title"><?= ui_e($name($r['period'])) ?></span>
                <span class="ui-list__meta">Last changed <?= ui_e(date('j M Y', strtotime($r['updated_at']))) ?></span></span>
                <?= ui_icon('chevron-right', 'text-ink-subtle') ?></a></li>
<?php endforeach; ?>
        </ul>
<?php endif; ?>
    </div>
<?php if ($canCreate):
    $thisYear = (int) date('Y');
    $usual = cr_period_usual('month', date('Y-m-d'));
    $years = array_combine($y = range($thisYear, $thisYear - 5), $y);
?>
    <?= ui_dialog_start('cr-new', ['title' => 'New report', 'description' => 'Choose a period; the app writes the rest.', 'size' => 'sm']) ?>
        <form id="cr-new-form" class="ui-form" data-action="cr.create" novalidate>
            <?= ui_field('select', ['name' => 'kind', 'id' => 'cr-kind', 'label' => 'Report', 'options' => ['year' => 'Yearly', 'month' => 'Monthly'], 'attrs' => ['data-action-change' => 'cr.kind']]) ?>
            <?= ui_field('select', ['name' => 'year', 'id' => 'cr-year', 'label' => 'Year', 'value' => substr(cr_period_usual('year', date('Y-m-d'))['start'], 0, 4), 'options' => $years,
                'attrs' => ['data-year' => substr(cr_period_usual('year', date('Y-m-d'))['start'], 0, 4), 'data-month-year' => substr($usual['start'], 0, 4)]]) ?>
            <div data-month hidden>
                <?= ui_field('select', ['name' => 'month', 'id' => 'cr-month', 'label' => 'Month', 'value' => substr($usual['start'], 5, 2),
                    'options' => array_combine(array_map(static fn ($m) => sprintf('%02d', $m), range(1, 12)), array_map(static fn ($m) => date('F', mktime(0, 0, 0, $m, 1)), range(1, 12)))]) ?>
            </div>
        </form>
    <?= ui_dialog_end(ui_button('Create report', ['variant' => 'primary', 'type' => 'submit', 'attrs' => ['form' => 'cr-new-form']])) ?>
<?php endif; ?>
<?php endif; ?>
</div>
<?php require_once '../../includes/footer.php'; ?>
