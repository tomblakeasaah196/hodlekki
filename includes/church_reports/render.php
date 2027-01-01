<?php
// /includes/church_reports/render.php
//
// The report itself: one markup for the screen and the PDF. Classes are
// cr-*; their look on the screen is in assets/ui/src/app.css and in the PDF in
// cr_pdf_css(). No style attributes on the screen (strict CSP).

const CR_CHART_DEPARTMENTS = 15;
const CR_KEEP_CHARS = 1500;
const CR_TABLE_WHOLE = 16;   // a table up to this long is never split over two pages

function cr_e(mixed $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
}

/** Plain text as paragraphs: a blank line starts a new one. */
function cr_paras(string $text): string
{
    $out = '';
    foreach (preg_split('/\n\s*\n/', trim($text)) ?: [] as $para) {
        $out .= trim($para) !== '' ? '<p class="cr-p">' . nl2br(cr_e(trim($para)), false) . '</p>' : '';
    }
    return $out;
}

/** A table: $cols [key => [heading, is it a number?, keep on one line?]]. */
function cr_table(string $caption, array $cols, array $rows): string
{
    $html = '<div class="cr-tablewrap' . (count($rows) <= CR_TABLE_WHOLE ? ' cr-tablewrap--whole' : '') . '"><h3 class="cr-h3">' . cr_e($caption) . '</h3><table class="cr-table" aria-label="' . cr_e($caption) . '"><thead><tr>';
    foreach ($cols as [$label, $num]) {
        $html .= '<th scope="col"' . ($num ? ' class="cr-num"' : '') . '>' . cr_e($label) . '</th>';
    }
    $html .= '</tr></thead><tbody>';
    foreach ($rows as $r) {
        $html .= '<tr>';
        foreach ($cols as $k => $c) {
            $num = $c[1];
            $v = $r[$k] ?? null;
            $html .= '<td' . ($num ? ' class="cr-num"' : (!empty($c[2]) ? ' class="cr-nowrap"' : '')) . '>' . ($num ? cr_n($v === null ? null : (int) $v) : cr_e($v ?? '–')) . '</td>';
        }
        $html .= '</tr>';
    }
    return $html . '</tbody></table></div>';
}

/** The headline tiles, four across. */
function cr_tiles(array $s, array $p): string
{
    $tiles = [];
    foreach (['sunday' => 'Sunday average', 'first' => 'First timers', 'second' => 'Came a 2nd time', 'midweek' => 'Midweek average',
        'events' => 'Events held', 'souls' => 'People reached', 'workers' => 'Serving in departments', 'members' => 'Members on record'] as $k => $label) {
        $m = $s[$k];
        if ($m['now'] === null || ($m['now'] === 0 && !$m['before'])) {   // none, and none before to compare: not a headline
            continue;
        }
        $b = cr_period_before($p);
        $was = $b['kind'] === 'year' ? cr_period_label($b) : date('M Y', strtotime($b['start']));
        $delta = $m['change'] === null ? ($m['before'] === null ? ucfirst((string) ($m['of'] ?? '')) : $was . ': ' . cr_n($m['before']))
            : ($m['change'] > 0 ? 'Up ' . $m['change'] . '%' : ($m['change'] < 0 ? 'Down ' . abs($m['change']) . '%' : 'Level')) . ' on ' . $was . ($m['on'] ? ', ' . $m['on'] : '');
        $tone = $m['change'] === null || $m['change'] === 0 ? '' : ($m['change'] > 0 ? ' cr-delta--up' : ' cr-delta--down');
        $tiles[] = '<td class="cr-tile"><div class="cr-tile__label">' . cr_e($label) . '</div><div class="cr-tile__value">' . cr_n($m['now']) . '</div>'
            . '<div class="cr-tile__delta' . $tone . '">' . ($delta !== '' ? cr_e($delta) : '&#160;') . '</div></td>';
    }
    $html = '';
    foreach (array_chunk($tiles, 4) as $row) {
        $html .= '<tr>' . implode('', array_pad($row, 4, '<td class="cr-tile cr-tile--none"></td>')) . '</tr>';
    }
    return $html === '' ? '' : '<table class="cr-tiles" role="presentation">' . $html . '</table>';
}

/** What a section shows under its words. */
function cr_section_figures(string $key, array $d, array $p, string $mode): string
{
    $s = cr_summary($d);
    $year = $p['kind'] === 'year';
    $labels = array_column($d['attendance'], 'label');
    $col = static fn (string $table, string $c): array => array_column($d[$table], $c);
    $when = $year ? 'Month' : 'Week';
    $per = $year ? 'by month' : 'by week';
    switch ($key) {
        case 'summary':
            return cr_tiles($s, $p);

        case 'people':
            $bars = static fn (string $title, string $t): string => cr_sum($d[$t], 'people')
                ? cr_chart($title, cr_chart_bars(array_values(array_map(static fn ($r) => [$r['label'], $r['people']], array_filter($d[$t], static fn ($r) => (int) $r['people'] > 0)))), $mode) : '';
            return $bars('Who is on our register', 'people')
                . (cr_sum($d['growth'], 'people') ? cr_chart('People added ' . $per, cr_chart_columns(array_column($d['growth'], 'label'), [['People added', $col('growth', 'people')]], ['h' => 170]), $mode) : '')
                . (cr_well_known($d['gender']) ? $bars('Women and men', 'gender') : '') . (cr_well_known($d['ages']) ? $bars('Ages', 'ages') : '');

        case 'attendance':
            $html = '';
            if ($s['sunday']['now'] !== null) {
                $line = $year && cr_filled($d['progress'], ['sunday']) !== [] ? [cr_period_label(cr_period_before($p)), $col('progress', 'sunday')] : null;
                $series = [['Main church', $col('attendance', 'main')]];
                // Junior Church is stacked on the rows where it was there to be added; its own section shows all of it.
                $junior = array_map(static fn ($r) => cr_junior_joins([$r]) ? $r['junior'] : null, $d['attendance']);
                if (array_filter($junior, 'is_int') !== []) {
                    $series[] = ['Junior Church', $junior];
                }
                $html .= cr_chart(($year ? 'Average Sunday attendance by month' : 'Sunday attendance by week') . ($s['sunday']['of'] && count($series) === 1 ? ', ' . $s['sunday']['of'] : ''), cr_chart_columns($labels, $series, ['stack' => true, 'line' => $line]), $mode);
            }
            if ($s['midweek']['now'] !== null) {
                $html .= cr_chart('Midweek attendance ' . $per, cr_chart_columns($labels, [['Midweek', $col('attendance', 'midweek')]], ['h' => 170]), $mode);
            }
            if (!$year && count(cr_filled($d['progress'], ['sunday'])) > 1) {
                $html .= cr_chart('The year so far: average Sunday', cr_chart_columns($col('progress', 'label'), [['Sunday average', $col('progress', 'sunday')]], ['h' => 170]), $mode);
            }
            $rows = array_map(static fn ($r) => $r + ['total' => cr_sunday_of($r) ?? $r['junior']], $d['attendance']);
            return $html . cr_table('Attendance ' . $per, ['label' => [$when, false], 'sundays' => ['Sundays', true], 'main' => ['Main church', true], 'junior' => ['Junior Church', true],
                'total' => ['Sunday total', true], 'midweeks' => ['Midweeks', true], 'midweek' => ['Midweek', true]], cr_filled($rows, ['main', 'junior', 'midweek']));

        case 'services':
            $rows = cr_filled($d['services'], ['one', 'two']);
            return $rows === [] ? '' : cr_chart('Two Sunday services, average ' . $per, cr_chart_columns(array_column($rows, 'label'),
                [['1st service', array_column($rows, 'one')], ['2nd service', array_column($rows, 'two')]], ['h' => 190]), $mode)
                . cr_table('Two Sunday services', ['label' => [$when, false], 'one' => ['1st service', true], 'two' => ['2nd service', true]], $rows);

        case 'newcomers':
            $html = '';
            if ($s['first']['now'] !== null) {
                $html .= cr_chart('First, second and third visits ' . $per, cr_chart_columns($labels, [['1st Sunday', $col('newcomers', 'first')],
                    ['Came a 2nd time', $col('newcomers', 'second')], ['Came a 3rd time', $col('newcomers', 'third')]]), $mode);
            }
            foreach (['journey' => 'How many stayed', 'followup' => 'Follow-up of these first timers'] as $t => $title) {
                if (cr_sum($d[$t], 'people')) {
                    $html .= cr_chart($title, cr_chart_bars(array_map(static fn ($r) => [$r['label'], $r['people']], $d[$t])), $mode);
                }
            }
            if (count($d['sources']) > 1) {
                $html .= cr_chart('How they found us', cr_chart_bars(array_map(static fn ($r) => [$r['name'], $r['people']], $d['sources'])), $mode);
            }
            $rows = cr_filled($d['newcomers'], ['first', 'second', 'third']);
            return $html . ($rows === [] ? '' : cr_table('First timers ' . $per, ['label' => [$when, false], 'first' => ['1st Sunday', true], 'second' => ['2nd time', true], 'third' => ['3rd time', true]], $rows));

        case 'events':
            $top = array_filter($d['events'], static fn ($e) => $e['people'] !== null);
            usort($top, static fn ($a, $b) => $b['people'] <=> $a['people']);
            $html = count($top) > 1 ? cr_chart(count($top) > 8 ? 'The eight best attended' : 'Attendance at each event',
                cr_chart_bars(array_map(static fn ($e) => [$e['title'], $e['people']], array_slice($top, 0, 8)), ['left' => 250]), $mode) : '';
            $rows = array_map(static fn ($e) => ['date' => $e['date'] ? date('j M', strtotime($e['date'])) : null] + $e, $d['events']);
            return $html . ($rows === [] ? '' : cr_table('Every event', ['date' => ['Date', false, true], 'title' => ['Event', false], 'type' => ['Kind', false]]
                + (cr_filled($rows, ['registered']) !== [] ? ['registered' => ['Registered', true]] : []) + ['people' => ['Attendance', true]], $rows));

        case 'workers':
            $depts = $d['departments'];
            usort($depts, static fn ($a, $b) => (int) $b['people'] <=> (int) $a['people']);
            $html = $depts === [] ? '' : cr_chart(count($depts) > CR_CHART_DEPARTMENTS ? 'The ' . CR_CHART_DEPARTMENTS . ' largest departments' : 'Workers in each department',
                cr_chart_bars(array_map(static fn ($r) => [$r['name'], $r['people']], array_slice($depts, 0, CR_CHART_DEPARTMENTS)), ['left' => 250]), $mode);
            if (count($depts) > CR_CHART_DEPARTMENTS) {
                $html .= cr_table('Other departments', ['name' => ['Department', false], 'people' => ['Workers', true]], array_slice($depts, CR_CHART_DEPARTMENTS));
            }
            return $html . ($d['trainings'] === [] ? '' : cr_table('Trainings', ['title' => ['Training', false]] + (cr_filled($d['trainings'], ['kind']) !== [] ? ['kind' => ['Kind', false]] : [])
                + ['enrolled' => ['Joined', true], 'completed' => [count(cr_training_kinds($d['trainings'])) > 1 ? 'Completed or passed' : (isset(cr_training_kinds($d['trainings'])[CR_TEST]) ? 'Passed' : 'Completed'), true]], $d['trainings']));

        case 'outreach':
            return ((int) $s['souls']['now'] > 0 ? cr_chart('People reached ' . $per, cr_chart_columns($labels, [['People reached', $col('outreach', 'souls')]], ['h' => 180]), $mode) : '')
                . (cr_sum($d['funnel'], 'people') ? cr_chart('From first meeting to church', cr_chart_bars(array_map(static fn ($r) => [$r['label'], $r['people']], $d['funnel'])), $mode) : '');

        case 'junior':
            return $s['junior']['now'] === null ? '' : cr_chart('Average Junior Church attendance ' . $per, cr_chart_columns($labels, [['Junior Church', $col('attendance', 'junior')]], ['h' => 180]), $mode);

        case 'testimonies':
            return implode('', array_map(static fn ($t) => '<blockquote class="cr-quote"><p>' . nl2br(cr_e($t['text']), false) . '</p>'
                . ($t['by'] ? '<p class="cr-quote__by">' . cr_e($t['by']) . '</p>' : '') . '</blockquote>', $d['testimonies']));
    }
    return '';
}

/** The whole report. Sections follow on; charts and short tables are never split over two pages. */
function cr_render(array $report, string $mode, string $logo): string
{
    $p = $report['period'];
    $d = $report['data'];
    $c = cr_cover($report);
    $html = '<div class="cr-cover"><img class="cr-cover__logo" src="' . cr_e($logo) . '" alt="" width="88" height="88">'
        . '<p class="cr-cover__church">' . cr_e(CR_CHURCH) . '</p>'
        . '<h1 class="cr-cover__title">' . cr_e($c['title']) . '</h1><p class="cr-cover__period">' . cr_e(cr_period_label($p)) . '</p>'
        . ($c['theme'] !== '' ? '<p class="cr-cover__theme">' . cr_e($c['theme']) . '</p>' : '')
        . '<div class="cr-cover__foot">' . ($c['to'] !== '' ? '<p>Prepared for <strong>' . cr_e($c['to']) . '</strong></p>' : '')
        . ($c['by'] !== '' ? '<p>Presented by <strong>' . cr_e($c['by']) . '</strong></p>' : '')
        . '<p>Figures as at ' . cr_e(date('j F Y', strtotime(min(substr((string) $report['figures_at'], 0, 10), $p['end'])))) . '</p></div></div>';
    $first = true;
    foreach (array_keys(CR_SECTIONS) as $key) {
        $s = cr_section($report, $key);
        if (!$s['on']) {
            continue;
        }
        // The heading, its words and the first chart stay on one page, unless the words are long.
        $rest = preg_split('/(?=<div class="cr-(?:figure|tablewrap))/', cr_section_figures($key, $d, $p, $mode), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $lead = (string) array_shift($rest);
        $html .= '<section class="cr-section' . ($first ? ' cr-section--page' : '') . '" id="cr-' . $key . '"><div' . (mb_strlen($s['body']) <= CR_KEEP_CHARS ? ' class="cr-keep"' : '') . '>'
            . '<h2 class="cr-h2">' . cr_e($s['heading']) . '</h2>' . cr_paras($s['body']) . $lead . '</div>' . implode('', $rest)
            . ($key === 'opening' && $c['by'] !== '' && $s['body'] !== '' ? '<p class="cr-sign">' . cr_e($c['by']) . '</p>' : '') . '</section>';
        $first = false;
    }
    return $html;
}

function cr_pdf_css(string $fonts): string
{
    $face = static fn (string $family, string $weight, string $file): string => "@font-face{font-family:'$family';font-weight:$weight;font-style:normal;src:url('$fonts/$file') format('truetype')}";
    return $face('CR Inter', 'normal', 'Inter-Regular.ttf') . $face('CR Inter', 'bold', 'Inter-SemiBold.ttf') . $face('CR Montserrat', 'bold', 'Montserrat-Bold.ttf') . '
@page{margin:20mm 18mm 20mm}
@page:first{margin:0}
body{font-family:"CR Inter";font-size:10.5pt;line-height:1.3;color:#2B3345;margin:0}
p{margin:0 0 9pt}
.cr-cover{background:#0F1E40;color:#FFFFFF;height:262.9mm;padding:34mm 24mm 0}
.cr-cover__logo{background:#FFFFFF;border-radius:12pt;padding:8pt}
.cr-cover__church{margin-top:12mm;font-size:12pt;color:#C9D3EA}
.cr-cover__title{font-family:"CR Montserrat";font-size:44pt;line-height:1.05;margin:38mm 0 4mm;font-weight:bold}
.cr-cover__period{font-family:"CR Montserrat";font-weight:bold;font-size:24pt;line-height:1.2;color:#F0B35A;margin:0 0 10mm}
.cr-cover__theme{font-size:14pt;color:#C9D3EA;width:130mm}
.cr-cover__foot{margin-top:46mm;font-size:11pt;color:#C9D3EA}
.cr-cover__foot p{margin:0 0 3pt}
.cr-cover__foot strong{color:#FFFFFF}
.cr-section{margin-bottom:26pt}
.cr-keep{page-break-inside:avoid}
.cr-section--page{page-break-before:always}
.cr-h2{font-family:"CR Montserrat";font-weight:bold;font-size:20pt;line-height:1.2;color:#0F1E40;margin:0 0 9pt;page-break-after:avoid}
.cr-h3{font-weight:bold;font-size:11pt;line-height:1.3;color:#0F1E40;margin:0 0 5pt}
.cr-p{max-width:160mm}
.cr-figure{page-break-inside:avoid;margin:14pt 0 0}
.cr-plot{position:relative}
.cr-t{position:absolute;line-height:1.2;white-space:nowrap}
.cr-t--b{font-weight:bold}
.cr-keys{font-size:9pt;color:#5F687B;margin:0 0 5pt;line-height:1.2}
.cr-key{margin-right:14pt}
.cr-swatch{display:inline-block;width:8pt;height:8pt;border-radius:2pt;font-size:1pt;line-height:8pt}
.cr-swatch--1{background:#2F57A6}.cr-swatch--2{background:#E0912B}.cr-swatch--3{background:#1B9A86}.cr-swatch--line{background:#8A93A6}
.cr-tiles{width:100%;border-collapse:separate;border-spacing:0 8pt;margin:4pt 0}
.cr-tile{width:25%;padding:9pt 8pt 9pt 10pt;border-left:2pt solid #2F57A6;vertical-align:top}
.cr-tile--none{border-left:0}
.cr-tile__label{font-size:9pt;color:#5F687B}
.cr-tile__value{font-weight:bold;font-size:23pt;line-height:1.25;color:#0F1E40}
.cr-tile__delta{font-size:8pt;line-height:1.3;color:#5F687B}
.cr-delta--up{color:#157A4A}.cr-delta--down{color:#A4262C}
.cr-tablewrap{margin-top:14pt}
.cr-tablewrap--whole{page-break-inside:avoid}
.cr-table{width:100%;border-collapse:collapse;font-size:9.5pt;line-height:1.3}
.cr-table th{text-align:left;font-weight:bold;font-size:8.5pt;color:#5F687B;border-bottom:1pt solid #C3CAD6;padding:4pt 6pt 4pt 0}
.cr-table td{border-bottom:.5pt solid #E3E7EE;padding:4pt 6pt 4pt 0}
.cr-table tr{page-break-inside:avoid}
.cr-table .cr-num{text-align:right}
.cr-quote{margin:12pt 0 0;padding:0 0 0 12pt;border-left:2pt solid #E0912B;page-break-inside:avoid}
.cr-quote p{margin:0 0 4pt}
.cr-quote__by{color:#5F687B;font-size:9pt}
.cr-sign{font-weight:bold;color:#0F1E40;margin-top:14pt}';
}

/** The PDF's bytes, or null when dompdf is not installed (Composer, on the server). */
function cr_pdf(array $report): ?string
{
    $root = dirname(__DIR__, 2);
    if (!is_file($root . '/vendor/autoload.php')) {
        return null;
    }
    require_once $root . '/vendor/autoload.php';
    if (!class_exists(\Dompdf\Dompdf::class)) {
        return null;
    }
    $options = new \Dompdf\Options();
    $options->set('isRemoteEnabled', false);
    $options->set('defaultFont', 'DejaVu Sans');
    $options->set('chroot', realpath($root));
    $options->set('isFontSubsettingEnabled', true);
    // Our fonts' metrics are written once, under the temp dir: vendor/ is replaced at every deploy.
    $cache = rtrim(sys_get_temp_dir(), '/\\') . '/hod-report-fonts';
    if ((is_dir($cache) || @mkdir($cache, 0775, true)) && is_writable($cache)) {
        $options->set('fontDir', $cache);
        $options->set('fontCache', $cache);
    }
    $logo = 'data:image/png;base64,' . base64_encode((string) file_get_contents($root . '/assets/images/logo_hod_certificate.png'));
    $title = cr_cover($report)['title'] . ' ' . cr_period_label($report['period']);
    $pdf = new \Dompdf\Dompdf($options);
    $pdf->setPaper('A4', 'portrait');
    $pdf->loadHtml('<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>' . cr_e($title) . '</title><style>'
        . cr_pdf_css($root . '/assets/fonts/report') . '</style></head><body>' . cr_render($report, 'pdf', $logo) . '</body></html>', 'UTF-8');
    $pdf->render();
    $canvas = $pdf->getCanvas();
    $font = $pdf->getFontMetrics()->getFont('CR Inter', 'normal') ?? $pdf->getFontMetrics()->getFont('DejaVu Sans', 'normal');
    $canvas->page_script(static function (int $page, int $pages, $canvas) use ($font, $title): void {
        if ($page === 1) {
            return;   // the cover
        }
        $grey = [0.37, 0.41, 0.48];
        $canvas->text(51, 800, CR_CHURCH . '  ·  ' . $title, $font, 8, $grey);
        $canvas->text(533, 800, (string) $page, $font, 8, $grey);
    });
    return (string) $pdf->output();
}

function cr_pdf_name(array $report): string
{
    $name = cr_cover($report)['title'] . ' ' . cr_period_label($report['period']);
    return (trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $name), '-') ?: 'Report') . '.pdf';
}
