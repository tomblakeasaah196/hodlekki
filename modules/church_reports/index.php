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
$editing = $report !== null && $canEdit && ($_GET['edit'] ?? '') === '1';
$name = static fn (array $p): string => ($p['kind'] === 'year' ? 'Annual report ' : 'Report, ') . cr_period_label($p);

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
        'attendance' => 'Averages for the services held. Leave a box blank when nothing was recorded: it prints as a dash, not as zero. Junior Church is counted beside main church.',
        'services' => 'Filled in only when two Sunday services were recorded on the same day.',
        'newcomers' => 'People by the Sunday they came for the 1st, 2nd and 3rd time, from clock-ins. Someone moved to Member by hand before 22 November 2026, or never clocked in, cannot be traced here.',
        'events' => 'Everything in Events except services and tribe, department and class meetings, with Special Events.',
        'departments' => 'Someone in two departments is in both rows, and once in the church total.',
        'testimonies' => 'Public testimonies, unsigned. Take out anything that names a child.',
        'totals' => 'The greyed figures are worked out from the tables below. Type what the app does not know, such as last year.',
        default => '',
    };
    $html = '<div class="cr-grid"><div class="ui-title-row"><h3 class="ui-card__title">' . ui_e($title) . '</h3>' . ($info !== '' ? ui_info($info, 'About ' . mb_strtolower($title)) : '') . '</div>'
        . '<div class="ui-table-wrap"><table class="ui-table ui-table--compact cr-sheet' . ($t['kind'] === 'list' ? ' ui-table--stack' : '') . '" data-sheet="' . ui_e($table) . '" data-kind="' . $t['kind'] . '"><thead><tr>'
        . ($t['kind'] === 'fixed' ? '<th scope="col">' . ($table === 'progress' || $year && in_array($table, ['attendance', 'services', 'newcomers', 'outreach'], true) ? 'Month'
            : (in_array($table, ['attendance', 'services', 'newcomers', 'outreach'], true) ? 'Week' : 'Figure')) . '</th>' : '');
    foreach ($t['cols'] as $col => [$label, $type]) {
        $html .= '<th scope="col"' . ($type === 'int' ? ' class="cr-num"' : '') . '>' . ui_e($table === 'totals' ? ($col === 'now' ? cr_period_label($report['period']) : $before) : $label) . '</th>';
    }
    $html .= ($t['kind'] === 'list' ? '<th scope="col"><span class="sr-only">Remove</span></th>' : '') . '</tr></thead><tbody>';
    if ($t['kind'] === 'list') {
        foreach ($rows as $i => $row) {
            $html .= $listRow($table, $i, $row);
        }
        return $html . '</tbody></table></div><template data-row-for="' . ui_e($table) . '">' . $listRow($table, 'new', []) . '</template>'
            . ui_button('Add row', ['variant' => 'ghost', 'size' => 'sm', 'icon' => 'plus', 'attrs' => ['data-action' => 'cr.addRow', 'data-table' => $table]]) . '</div>';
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
    return $html . '</tbody></table></div></div>';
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
        'description' => $name($report['period']) . '. Change any figure or paragraph.',
        'info' => 'A figure you type is marked in gold and stays when you refresh. Clear the mark by typing the app\'s figure again. You can paste a block of cells from Excel, and move with the arrow keys and Enter.',
        'back' => ['href' => $home . '?id=' . $report['id'], 'label' => 'Back to report'],
        'actions' => ui_button('Refresh figures', ['variant' => 'secondary', 'icon' => 'refresh-cw', 'attrs' => ['data-action' => 'cr.refresh']])
            . ($ai ? ui_button('Write words', ['variant' => 'secondary', 'icon' => 'sparkles', 'attrs' => ['data-action' => 'cr.write']]) : ''),
    ]) ?>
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
<?php foreach (array_keys(CR_SECTIONS) as $key):
    $s = cr_section($report, $key);
    $hand = in_array($key, CR_HAND_SECTIONS, true);
    $stale = cr_stale_numbers($report, $key);
?>
        <section class="ui-card" data-section="<?= $key ?>" aria-labelledby="crw-<?= $key ?>">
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
                        'info' => $hand ? 'Only you write this one. Leave a blank line between paragraphs.' : 'Leave a blank line between paragraphs. Clear it all and the app writes a plain line from the figures.',
                        'attrs' => ['data-body' => true, 'rows' => $hand ? 7 : 5, 'maxlength' => CR_BODY_MAX]]) ?>
                </div>
<?php if ($ai && !$hand): ?>
                <div><?= ui_button('Write with AI', ['variant' => 'ghost', 'size' => 'sm', 'icon' => 'sparkles', 'attrs' => ['data-action' => 'cr.write', 'data-only' => $key]]) ?></div>
<?php endif; ?>
<?php foreach (CR_TABLES as $table => $t): if ($t['section'] === $key): ?>
                <?= $grid($table) ?>
<?php endif; endforeach; ?>
            </div>
        </section>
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
    <article class="cr-paper"><?= cr_render($report, 'web', '/assets/images/logo_hod_certificate.png') ?></article>

<?php else:
    $reports = cr_list($pdo);
    $new = $canCreate ? ui_button('New report', ['variant' => 'primary', 'icon' => 'plus', 'attrs' => ['data-dialog-open' => 'cr-new']]) : '';
?>
    <?= ui_page_header([
        'title' => 'Church Reports',
        'description' => 'Monthly and yearly reports for the Headquarters.',
        'info' => 'The app counts the figures and draws the charts. Edit the worksheet, then download the PDF. No money and no personal details are in it.',
        'actions' => $reports !== [] ? $new : '',
    ]) ?>
    <div class="ui-card">
<?php if ($reports === []): ?>
        <?= ui_empty(['icon' => 'file-text', 'title' => 'No reports yet', 'text' => 'Start one and the app fills it in.', 'actions' => $new]) ?>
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
    $years = array_combine($y = range($thisYear, $thisYear - 5), $y);
?>
    <?= ui_dialog_start('cr-new', ['title' => 'New report', 'description' => 'Choose the period; the app counts the rest.', 'size' => 'sm']) ?>
        <form id="cr-new-form" class="ui-form" data-action="cr.create" novalidate>
            <?= ui_field('select', ['name' => 'kind', 'id' => 'cr-kind', 'label' => 'Report', 'options' => ['year' => 'Yearly', 'month' => 'Monthly'], 'attrs' => ['data-action-change' => 'cr.kind']]) ?>
            <?= ui_field('select', ['name' => 'year', 'id' => 'cr-year', 'label' => 'Year', 'options' => $years]) ?>
            <div data-month hidden>
                <?= ui_field('select', ['name' => 'month', 'id' => 'cr-month', 'label' => 'Month', 'value' => date('m'),
                    'options' => array_combine(array_map(static fn ($m) => sprintf('%02d', $m), range(1, 12)), array_map(static fn ($m) => date('F', mktime(0, 0, 0, $m, 1)), range(1, 12)))]) ?>
            </div>
        </form>
    <?= ui_dialog_end(ui_button('Create report', ['variant' => 'primary', 'type' => 'submit', 'attrs' => ['form' => 'cr-new-form']])) ?>
<?php endif; ?>
<?php endif; ?>
</div>
<?php require_once '../../includes/footer.php'; ?>
