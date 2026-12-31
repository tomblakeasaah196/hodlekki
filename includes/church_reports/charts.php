<?php
// /includes/church_reports/charts.php
//
// The report's charts, drawn once and used twice: as inline SVG on the screen
// (our own fonts, a tip on each column) and as an SVG picture in the PDF with
// the labels laid over it as text, because dompdf cannot use our fonts inside
// an SVG. A chart is ['w', 'h', 'shapes' => svg, 'texts' => [...], 'tips' =>
// [...], 'label' => what it says in words]. Every chart has its table beside it.
//
// The three series colours pass the colour-blind check against white; gold is
// light, so its values are always in the table or a label too.

const CR_COLOURS = ['#2F57A6', '#E0912B', '#1B9A86'];
const CR_CONTEXT = '#8A93A6';   // the year before: context, not a series
const CR_INK = '#2B3345';
const CR_INK_SOFT = '#5F687B';
const CR_GRID = '#E3E7EE';
const CR_CHART_W = 656;

/** Round tick steps for an axis up to $max: [step, top]. */
function cr_scale(int $max): array
{
    $max = max(1, $max);
    $raw = $max / 4;
    $pow = 10 ** floor(log10(max(1, $raw)));
    foreach ([1, 2, 2.5, 5, 10] as $m) {
        $step = $m * $pow;
        if ($step >= $raw && $step == floor($step)) {
            break;
        }
    }
    return [(int) $step, (int) (ceil($max / $step) * $step)];
}

function cr_bar_up(float $x, float $y, float $w, float $h, string $fill, bool $round = true): string
{
    if ($h <= 0) {
        return '';
    }
    $r = $round ? min(4, $w / 2, $h) : 0;
    return sprintf('<path d="M%.1f %.1f V%.1f Q%.1f %.1f %.1f %.1f H%.1f Q%.1f %.1f %.1f %.1f V%.1f Z" fill="%s"/>',
        $x, $y + $h, $y + $r, $x, $y, $x + $r, $y, $x + $w - $r, $x + $w, $y, $x + $w, $y + $r, $y + $h, $fill);
}

/**
 * Columns over the period's rows. $series: [[name, [values]], …], values null
 * where nothing was recorded. $o: stack (bool), line ([name, [values]], drawn
 * in grey over the columns), h.
 */
function cr_chart_columns(array $labels, array $series, array $o = []): array
{
    $w = CR_CHART_W;
    $h = $o['h'] ?? 220;
    [$left, $top, $bottom] = [40, 18, 24];
    $n = max(1, count($labels));
    $stack = !empty($o['stack']);
    $line = $o['line'] ?? null;
    $max = 0;
    foreach ($labels as $i => $_) {
        $v = array_map(static fn ($s) => (int) ($s[1][$i] ?? 0), $series);
        $max = max($max, $stack ? array_sum($v) : max($v), (int) ($line[1][$i] ?? 0));
    }
    [$step, $full] = cr_scale($max);
    $plot = $h - $top - $bottom;
    $y = static fn (float $v): float => $top + $plot - $v * $plot / $full;
    $shapes = '';
    $texts = $tips = $says = [];
    for ($t = 0; $t <= $full; $t += $step) {
        $shapes .= sprintf('<line x1="%d" y1="%.1f" x2="%d" y2="%.1f" stroke="%s" stroke-width="1"/>', $left, $y($t), $w, $y($t), $t === 0 ? '#C3CAD6' : CR_GRID);
        $texts[] = ['x' => $left - 8, 'y' => $y($t) + 4, 't' => number_format($t), 'a' => 'end', 's' => 11, 'c' => CR_INK_SOFT];
    }
    $band = ($w - $left) / $n;
    $bars = $stack ? 1 : count($series);
    $bar = min($stack || $bars === 1 ? 24 : 18, ($band - 8 - 2 * ($bars - 1)) / $bars);
    // A number on every column only where they fit; else on the highest alone.
    $totals = [];
    foreach ($labels as $i => $label) {
        $x = $left + $i * $band + ($band - $bars * $bar - 2 * ($bars - 1)) / 2;
        $base = 0;
        $parts = [];
        $last = null;
        foreach ($series as $k => $s) {
            if ((int) ($s[1][$i] ?? 0) > 0) {
                $last = $k;
            }
        }
        foreach ($series as $k => [$name, $values]) {
            $v = $values[$i] ?? null;
            $parts[] = $name . ' ' . cr_n($v);
            if ($v === null) {
                continue;
            }
            if ($stack) {
                $gap = $base > 0 ? 2 : 0;
                $shapes .= cr_bar_up($x, $y($base + $v), $bar, $v * $plot / $full - $gap, CR_COLOURS[$k], $k === $last);
                $base += $v;
            } else {
                $shapes .= cr_bar_up($x + $k * ($bar + 2), $y($v), $bar, $v * $plot / $full, CR_COLOURS[$k]);
                $base = max($base, $v);
            }
        }
        $any = array_filter($series, static fn ($s) => ($s[1][$i] ?? null) !== null) !== [];
        if ($any) {
            $totals[$i] = $base;
        }
        $texts[] = ['x' => $left + ($i + .5) * $band, 'y' => $h - 6, 't' => $label, 'a' => 'middle', 's' => 11, 'c' => CR_INK_SOFT];
        if ($line !== null) {
            $parts[] = $line[0] . ' ' . cr_n($line[1][$i] ?? null);
        }
        $tips[] = ['x' => $left + $i * $band, 'w' => $band, 't' => $label . ': ' . implode(', ', $parts)];
        $says[] = $label . ' ' . implode(', ', $parts);
    }
    if ($line !== null) {
        $path = '';
        $dots = '';
        $pen = false;
        foreach ($labels as $i => $_) {
            $v = $line[1][$i] ?? null;
            if ($v === null) {
                $pen = false;
                continue;
            }
            $cx = $left + ($i + .5) * $band;
            $path .= sprintf('%s%.1f %.1f ', $pen ? 'L' : 'M', $cx, $y($v));
            $dots .= sprintf('<circle cx="%.1f" cy="%.1f" r="4" fill="%s" stroke="#FFFFFF" stroke-width="2"/>', $cx, $y($v), CR_CONTEXT);
            $pen = true;
        }
        $shapes .= $path !== '' ? '<path d="' . trim($path) . '" fill="none" stroke="' . CR_CONTEXT . '" stroke-width="2" stroke-linejoin="round" stroke-linecap="round"/>' . $dots : '';
    } elseif ($totals !== [] && ($stack || $bars === 1)) {
        foreach ($totals as $i => $v) {
            $texts[] = ['x' => $left + ($i + .5) * $band, 'y' => $y($v) - 6, 't' => cr_n($v), 'a' => 'middle', 's' => 11, 'c' => CR_INK, 'b' => true];
        }
    }
    return ['w' => $w, 'h' => $h, 'shapes' => $shapes, 'texts' => $texts, 'tips' => $tips, 'label' => implode('; ', $says),
        'keys' => array_merge(array_map(static fn ($k, $s) => [(string) ($k + 1), $s[0]], array_keys($series), $series), $line !== null ? [['line', $line[0]]] : [])];
}

/** Bars from the left, one a row: $rows [[label, value|null], …]. 'narrow' is the same chart for a phone. */
function cr_chart_bars(array $rows, array $o = []): array
{
    $w = $o['w'] ?? CR_CHART_W;
    [$left, $row, $bar] = [$o['left'] ?? 190, 27, 15];
    $h = count($rows) * $row + 4;
    $max = max(1, ...array_map(static fn ($r) => (int) $r[1], $rows ?: [[null, 1]]));
    $chars = (int) floor(($left - 12) / 7);
    $shapes = '';
    $texts = $says = $tips = [];
    foreach (array_values($rows) as $i => [$label, $v]) {
        $y = $i * $row + 6;
        $len = (int) $v * ($w - $left - 56) / $max;
        if ($len > 0) {
            $r = min(4, $len);
            $shapes .= sprintf('<path d="M%d %.1f H%.1f Q%.1f %.1f %.1f %.1f V%.1f Q%.1f %.1f %.1f %.1f H%d Z" fill="%s"/>', $left, $y, $left + $len - $r,
                $left + $len, $y, $left + $len, $y + $r, $y + $bar - $r, $left + $len, $y + $bar, $left + $len - $r, $y + $bar, $left, CR_COLOURS[0]);
        }
        $short = mb_strlen((string) $label) > $chars ? rtrim(mb_substr((string) $label, 0, $chars - 1)) . '…' : (string) $label;
        $texts[] = ['x' => $left - 12, 'y' => $y + 12, 't' => $short, 'a' => 'end', 's' => 12, 'c' => CR_INK];
        $texts[] = ['x' => $left + $len + 8, 'y' => $y + 12, 't' => cr_n($v), 'a' => 'start', 's' => 12, 'c' => CR_INK, 'b' => true];
        $says[] = $label . ' ' . cr_n($v);
        $tips[] = ['y' => $i * $row, 'h' => $row, 't' => $label . ': ' . cr_n($v)];
    }
    $shapes .= sprintf('<line x1="%d" y1="0" x2="%d" y2="%d" stroke="#C3CAD6" stroke-width="1"/>', $left, $left, $h);
    return ['w' => $w, 'h' => $h, 'shapes' => $shapes, 'texts' => $texts, 'tips' => $tips, 'label' => implode('; ', $says), 'keys' => [],
        'narrow' => isset($o['w']) ? null : cr_chart_bars($rows, ['w' => 320, 'left' => 138])];
}

/** The key above a chart; none for a single series. */
function cr_chart_keys(array $c): string
{
    if (count($c['keys']) < 2) {
        return '';
    }
    return '<p class="cr-keys">' . implode('', array_map(static fn ($k) => '<span class="cr-key"><span class="cr-swatch cr-swatch--' . $k[0] . '">&#160;</span> '
        . cr_e($k[1]) . '</span> ', $c['keys'])) . '</p>';
}

/** A chart with its heading and key. $mode 'web' or 'pdf'. */
function cr_chart(string $title, array $c, string $mode): string
{
    $head = '<div class="cr-figure"><h3 class="cr-h3">' . cr_e($title) . '</h3>' . cr_chart_keys($c);
    if ($mode === 'pdf') {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $c['w'] . ' ' . $c['h'] . '" width="' . $c['w'] . '" height="' . $c['h'] . '">' . $c['shapes'] . '</svg>';
        $html = '<img src="data:image/svg+xml;base64,' . base64_encode($svg) . '" width="' . $c['w'] . '" height="' . $c['h'] . '" alt="">';
        foreach ($c['texts'] as $t) {
            $box = 300;
            $x = ['start' => $t['x'], 'middle' => $t['x'] - $box / 2, 'end' => $t['x'] - $box][$t['a']];
            $html .= sprintf('<div class="cr-t%s" style="left:%.1fpx;top:%.1fpx;width:%dpx;text-align:%s;font-size:%dpx;color:%s">%s</div>', empty($t['b']) ? '' : ' cr-t--b',
                $x, $t['y'] - $t['s'] * 1.02, $box, ['start' => 'left', 'middle' => 'center', 'end' => 'right'][$t['a']], $t['s'], $t['c'], cr_e($t['t']));
        }
        return $head . '<div class="cr-plot" style="width:' . $c['w'] . 'px;height:' . $c['h'] . 'px">' . $html . '</div></div>';
    }
    return $head . (empty($c['narrow']) ? cr_chart_svg($title, $c, 'cr-svg')
        : cr_chart_svg($title, $c, 'cr-svg cr-svg--wide') . cr_chart_svg($title, $c['narrow'], 'cr-svg cr-svg--narrow')) . '</div>';
}

/** One chart as inline SVG, with a tip on each column or bar. */
function cr_chart_svg(string $title, array $c, string $class): string
{
    $inner = $c['shapes'];
    foreach ($c['texts'] as $t) {
        $inner .= sprintf('<text x="%.1f" y="%.1f" text-anchor="%s" font-size="%d"%s fill="%s">%s</text>', $t['x'], $t['y'], $t['a'], $t['s'],
            empty($t['b']) ? '' : ' font-weight="600"', $t['c'], cr_e($t['t']));
    }
    foreach ($c['tips'] as $t) {
        $inner .= sprintf('<rect class="cr-hit" x="%.1f" y="%.1f" width="%.1f" height="%.1f"><title>%s</title></rect>', $t['x'] ?? 0, $t['y'] ?? 0, $t['w'] ?? $c['w'], $t['h'] ?? $c['h'], cr_e($t['t']));
    }
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $c['w'] . ' ' . $c['h'] . '" class="' . $class . '" role="img" aria-label="' . cr_e($title . '. ' . $c['label']) . '">' . $inner . '</svg>';
    // Columns keep their width on a phone and scroll sideways in their own box.
    return str_contains($class, '--') ? $svg : '<div class="cr-scroll" tabindex="0" role="group" aria-label="' . cr_e($title) . '">' . $svg . '</div>';
}
