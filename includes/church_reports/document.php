<?php
// /includes/church_reports/document.php
//
// A report as people see it: the app's figures with the hand edits laid over
// them, the totals worked out from those, the words, and saving. Everything
// here is pure except the functions that take $pdo.

const CR_TEXT_MAX = ['text' => 160, 'long' => 1200];
const CR_BODY_MAX = 6000;
const CR_LIST_MAX = 80;
const CR_COVER = ['title' => 80, 'to' => 120, 'by' => 120, 'theme' => 160];

// ---------------------------------------------------------------------------
// Reading and starting
// ---------------------------------------------------------------------------

function cr_get(PDO $pdo, int $id): ?array
{
    $st = $pdo->prepare('SELECT * FROM church_reports WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ? cr_hydrate($r) : null;
}

function cr_hydrate(array $r): array
{
    $json = static fn ($s): array => is_array($d = json_decode((string) $s, true)) ? $d : [];
    $r['id'] = (int) $r['id'];
    $r['version'] = (int) $r['version'];
    $r['period'] = ['kind' => (string) $r['kind'], 'start' => substr((string) $r['starts_on'], 0, 10), 'end' => substr((string) $r['ends_on'], 0, 10)];
    $r['figures'] = $json($r['figures']);
    $r['edits'] = $json($r['edits']);
    $r['words'] = $json($r['words']);
    $r['data'] = cr_effective($r['figures'], $r['edits']);
    return $r;
}

/** Has the period only just begun, with nothing that happened in it recorded yet? */
function cr_too_early(array $figures, array $p, string $today): bool
{
    if ($p['end'] < $today) {
        return false;
    }
    $d = cr_effective($figures, []);
    foreach (['attendance', 'services', 'newcomers', 'events', 'outreach', 'junior', 'testimonies'] as $k) {
        if (cr_section_has_data($k, $d)) {
            return false;
        }
    }
    return true;
}

/** Newest period first. @return list<array> without their figures */
function cr_list(PDO $pdo): array
{
    return array_map(static function (array $r): array {
        $r['period'] = ['kind' => (string) $r['kind'], 'start' => substr((string) $r['starts_on'], 0, 10), 'end' => substr((string) $r['ends_on'], 0, 10)];
        return $r;
    }, $pdo->query('SELECT id, kind, starts_on, ends_on, figures_at, updated_at FROM church_reports ORDER BY starts_on DESC, kind DESC')->fetchAll(PDO::FETCH_ASSOC));
}

/** The period's report, counted now if there is none yet; id 0 when it is too early for one. @return array{id:int, new:bool} */
function cr_start(PDO $pdo, array $p, int $userId, string $today): array
{
    $find = $pdo->prepare('SELECT id FROM church_reports WHERE kind = ? AND starts_on = ?');
    $find->execute([$p['kind'], $p['start']]);
    if ($id = (int) $find->fetchColumn()) {
        return ['id' => $id, 'new' => false];
    }
    $figures = cr_figures($pdo, $p, $today);
    if (cr_too_early($figures, $p, $today)) {
        return ['id' => 0, 'new' => false];
    }
    $now = cr_now();
    try {
        $pdo->prepare('INSERT INTO church_reports (kind, starts_on, ends_on, figures, edits, words, figures_at, version, created_by, updated_by, created_at, updated_at)
                       VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?)')
            ->execute([$p['kind'], $p['start'], $p['end'], cr_json($figures), '{}', '{}', $now, $userId, $userId, $now, $now]);
        return ['id' => (int) $pdo->lastInsertId(), 'new' => true];
    } catch (PDOException $e) {
        $find->execute([$p['kind'], $p['start']]);   // someone else started it a moment ago
        if ($id = (int) $find->fetchColumn()) {
            return ['id' => $id, 'new' => false];
        }
        throw $e;
    }
}

function cr_json(array $data): string
{
    return json_encode($data ?: new stdClass(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
}

/** Write only if nobody saved since $version. False when somebody did. */
function cr_write(PDO $pdo, int $id, int $version, int $userId, array $set): bool
{
    $cols = $vals = [];
    foreach ($set as $col => $v) {
        if (!in_array($col, ['figures', 'edits', 'words', 'figures_at'], true)) {
            throw new InvalidArgumentException('cr_write: ' . $col);
        }
        $cols[] = $col . ' = ?';
        $vals[] = is_array($v) ? cr_json($v) : $v;
    }
    $st = $pdo->prepare('UPDATE church_reports SET ' . implode(', ', $cols) . ', version = version + 1, updated_by = ?, updated_at = ? WHERE id = ? AND version = ?');
    $st->execute(array_merge($vals, [$userId, cr_now(), $id, $version]));
    return $st->rowCount() === 1;
}

/** Count again; what people typed stays. The AI's words go: they were about the old figures, and it writes again. */
function cr_refresh(PDO $pdo, array $report, int $version, int $userId, string $today): bool
{
    $words = $report['words'];
    unset($words['auto']);
    foreach ($words['sections'] ?? [] as $key => $w) {
        if (($w['src'] ?? '') === 'ai') {
            unset($words['sections'][$key]['body'], $words['sections'][$key]['src']);
        }
    }
    return cr_write($pdo, $report['id'], $version, $userId, ['figures' => cr_figures($pdo, $report['period'], $today), 'figures_at' => cr_now(), 'words' => $words]);
}

/** The report, counted again first when it was made before the app learned to count more. */
function cr_current(PDO $pdo, array $report, int $userId, string $today): array
{
    if (($report['figures']['v'] ?? 1) >= CR_FIGURES_V) {
        return $report;
    }
    cr_refresh($pdo, $report, $report['version'], $userId, $today);   // false: someone else just did it
    return cr_get($pdo, $report['id']) ?? $report;
}

// ---------------------------------------------------------------------------
// Figures: the app's, and what was typed over them
// ---------------------------------------------------------------------------

/** One typed value as its column's type; null for blank, false when it is not one. */
function cr_value(string $type, mixed $v): int|string|null|false
{
    $v = is_scalar($v) ? trim((string) $v) : '';
    if ($v === '') {
        return null;
    }
    if ($type === 'int') {
        $v = str_replace([',', ' '], '', $v);
        return preg_match('/^\d{1,7}$/D', $v) ? (int) $v : false;
    }
    if ($type === 'date') {
        return preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D', $v, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $v : false;
    }
    return mb_substr((string) preg_replace($type === 'long' ? '/[^\S\n]+/u' : '/\s+/u', ' ', $v), 0, CR_TEXT_MAX[$type]);
}

/** The app's figures with the edits laid over. A list somebody edited is theirs whole. */
function cr_effective(array $figures, array $edits): array
{
    $out = [];
    foreach (CR_TABLES as $name => $t) {
        $rows = $figures[$name] ?? [];
        if ($t['kind'] === 'list') {
            // A row kept from before a column was added has none of it.
            $out[$name] = array_map(static fn (array $r): array => $r + array_fill_keys(array_keys($t['cols']), null), $edits[$name]['rows'] ?? $rows);
            continue;
        }
        foreach ($rows as &$row) {
            foreach ($edits[$name]['cells'][$row['key']] ?? [] as $col => $v) {
                if (array_key_exists($col, $row) && isset($t['cols'][$col])) {
                    $row[$col] = $v;
                    // A typed average, or number of services, replaces what the app worked it out from.
                    foreach (['sundays' => ['main', 'junior'], 'midweeks' => ['midweek']][$col] ?? [$col] as $c) {
                        unset($row['exact'][$c]);
                    }
                }
            }
        }
        unset($row);
        $out[$name] = $rows;
    }
    return $out;
}

/**
 * What the worksheet sent, reduced to the edits: a cell equal to the app's
 * figure is not an edit. $posted: [table => [row key => [col => text]]] for
 * fixed tables, [table => [[col => text], …]] for lists; a table that was
 * not sent keeps the edits it had.
 * @return array{edits:array, error:?string}
 */
function cr_edits_from(array $figures, array $had, array $posted): array
{
    $edits = $had;
    foreach (CR_TABLES as $name => $t) {
        if (!isset($posted[$name]) || !is_array($posted[$name])) {
            continue;
        }
        $rows = $figures[$name] ?? [];
        if ($t['kind'] === 'list') {
            $list = [];
            foreach (array_slice(array_values($posted[$name]), 0, CR_LIST_MAX) as $in) {
                $row = [];
                foreach ($t['cols'] as $col => [$label, $type]) {
                    $row[$col] = cr_value($type, is_array($in) ? ($in[$col] ?? '') : '');
                    if ($row[$col] === false) {
                        return ['edits' => $had, 'error' => $t['title'] . ': check "' . $label . '".'];
                    }
                }
                if (array_filter($row, static fn ($v) => $v !== null) !== []) {
                    $list[] = $row;
                }
            }
            unset($edits[$name]);
            if ($list != $rows) {
                $edits[$name] = ['rows' => $list];
            }
            continue;
        }
        unset($edits[$name]);
        foreach ($rows as $row) {
            foreach ($t['cols'] as $col => [$label, $type]) {
                $in = $posted[$name][$row['key']] ?? null;
                if (!is_array($in) || !array_key_exists($col, $in)) {
                    if (array_key_exists($col, $had[$name]['cells'][$row['key']] ?? [])) {
                        $edits[$name]['cells'][$row['key']][$col] = $had[$name]['cells'][$row['key']][$col];
                    }
                    continue;
                }
                $v = cr_value($type, $in[$col]);
                if ($v === false) {
                    return ['edits' => $had, 'error' => $t['title'] . ', ' . $row['label'] . ': type a whole number.'];
                }
                if ($v !== $row[$col]) {
                    $edits[$name]['cells'][$row['key']][$col] = $v;
                }
            }
        }
    }
    return ['edits' => $edits, 'error' => null];
}

/**
 * The headline numbers: [key => [label, now, before, change %, on]]. The worked
 * out ones follow the tables, so a typed month moves the total with it.
 * 'sunday' joins main church and Junior Church when Junior Church was taken on
 * most of the Sundays (cr_junior_joins()); when it was not, the figure is main
 * church alone and 'of' says so. When only one of the periods has Junior
 * Church the change is on main church alone (church_compare_on()'s rule) and
 * 'on' says so.
 */
function cr_summary(array $d): array
{
    $typed = array_column($d['totals'] ?? [], null, 'key');
    $before = static fn (string $k): ?int => $typed[$k]['before'] ?? null;
    $now = [
        'main' => cr_weighted($d['attendance'], 'main', 'sundays'), 'junior' => cr_weighted($d['attendance'], 'junior', 'sundays'),
        'midweek' => cr_weighted($d['attendance'], 'midweek', 'midweeks'), 'first' => cr_sum($d['newcomers'], 'first'),
        'second' => cr_sum($d['newcomers'], 'second'), 'events' => count($d['events']), 'souls' => cr_sum($d['outreach'], 'souls'),
    ];
    $change = static fn (?int $a, ?int $b): ?int => $a === null || $b === null || $a < 10 ? null : (int) round(($b - $a) * 100 / $a);
    $out = [];
    foreach (CR_TOTALS as $k => [$label, $worked]) {
        $n = $worked ? $now[$k] : ($typed[$k]['now'] ?? null);
        $out[$k] = ['label' => $label, 'now' => $n, 'before' => $before($k), 'change' => $change($before($k), $n), 'on' => null];
    }
    $main = $now['main'];
    $wasMain = $before('main');
    $joins = cr_junior_joins($d['attendance']);
    $both = $joins && $before('junior') !== null;
    $like = $both || ($now['junior'] === null && $before('junior') === null);
    $out['sunday'] = ['label' => 'Sunday average', 'now' => $main === null ? $now['junior'] : $main + ($joins ? (int) $now['junior'] : 0),
        'before' => $wasMain === null ? null : $wasMain + ($both ? (int) $before('junior') : 0),
        'change' => $both && $main !== null && $wasMain !== null ? $change($wasMain + (int) $before('junior'), $main + (int) $now['junior']) : $change($wasMain, $main),
        'on' => $like ? null : 'main church',
        'of' => $main === null || $joins || $now['junior'] === null ? null : 'main church'];
    return $out;
}

/** Everybody on the register: workers and pastors are inside Members, so they are not added again. */
function cr_register(array $people): int
{
    return (int) cr_sum(array_filter($people, static fn (array $r): bool => !in_array($r['key'], CR_WITHIN_MEMBERS, true)), 'people');
}

/** "The register was started in March…" when it began inside the period: its first names are the church as it was, not growth. */
function cr_register_began(array $d, array $p): string
{
    $rows = cr_filled($d['growth'], ['people']);
    return $rows === [] || $rows[0]['key'] === $d['growth'][0]['key'] ? ''
        : 'The register was started in ' . cr_row_name($rows[0], $p) . ', so the first names added were people already in church';
}

/** "main church alone: Junior Church was taken on 1 of 50 Sundays", or '' when it was taken on most of them. */
function cr_junior_gap(array $d): string
{
    [$taken, $held] = cr_junior_taken($d['attendance']);
    return $taken === 0 || cr_junior_joins($d['attendance']) ? '' : 'Junior Church was recorded on ' . cr_n($taken) . ' of ' . cr_count($held, 'Sunday', 'Sundays');
}

/** The rows of a table that have at least one figure. */
function cr_filled(array $rows, array $cols): array
{
    return array_values(array_filter($rows, static function (array $r) use ($cols): bool {
        foreach ($cols as $c) {
            if (($r[$c] ?? null) !== null) {
                return true;
            }
        }
        return false;
    }));
}

// ---------------------------------------------------------------------------
// Words
// ---------------------------------------------------------------------------

/** The cover's lines, with what they say until somebody changes them. */
function cr_cover(array $report): array
{
    $w = $report['words']['cover'] ?? [];
    return [
        'title' => $w['title'] ?? ($report['period']['kind'] === 'year' ? 'Annual Report' : 'Monthly Report'),
        'to' => $w['to'] ?? 'The Church Headquarters',
        'by' => $w['by'] ?? '',
        'theme' => $w['theme'] ?? '',
    ];
}

/** Does the app hold anything for this section? */
function cr_section_has_data(string $section, array $d): bool
{
    $s = cr_summary($d);
    $any = static function (array $sections) use ($d): bool {
        foreach ($sections as $k) {
            if (cr_section_has_data($k, $d)) {
                return true;
            }
        }
        return false;
    };
    return match ($section) {
        'opening', 'summary' => $any(['people', 'attendance', 'newcomers', 'events', 'workers', 'outreach', 'junior', 'testimonies']),
        'ahead' => cr_ahead_points($d) !== [],
        'people' => cr_sum($d['people'], 'people') > 0 || cr_sum($d['growth'], 'people') > 0,
        'attendance' => $s['sunday']['now'] !== null || $s['midweek']['now'] !== null,
        'services' => cr_filled($d['services'], ['two']) !== [],
        'newcomers' => (int) $s['first']['now'] > 0 || $s['second']['now'] > 0,
        'events' => $d['events'] !== [],
        'workers' => (int) $s['workers']['now'] > 0 || $d['departments'] !== [] || $d['trainings'] !== [] || cr_sum($d['serving'], 'people') > 0,
        'outreach' => (int) $s['souls']['now'] > 0,
        'junior' => $s['junior']['now'] !== null,
        'testimonies' => $d['testimonies'] !== [],
    };
}

/**
 * One section as it prints: on, heading, body, where the words came from
 * ('app' until a person or the AI writes them). Left alone, a section shows
 * itself when it has something to show.
 */
function cr_section(array $report, string $key): array
{
    $w = $report['words']['sections'][$key] ?? [];
    $body = $w['body'] ?? null;
    return [
        'on' => $w['on'] ?? (cr_section_has_data($key, $report['data']) || trim((string) $body) !== ''),
        'heading' => $w['heading'] ?? CR_SECTIONS[$key],
        'body' => $body ?? cr_app_words($key, $report['data'], $report['period']),
        'src' => $body === null ? 'app' : ($w['src'] ?? 'hand'),
    ];
}

/** The worksheet's words, keeping only what differs from the defaults. */
function cr_words_from(array $report, array $cover, array $sections): array
{
    $words = $report['words'];
    $plain = ['words' => []] + $report;
    foreach (cr_cover($plain) as $k => $default) {
        if (array_key_exists($k, $cover) && is_scalar($cover[$k])) {
            $v = mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) $cover[$k])), 0, CR_COVER[$k]);
            unset($words['cover'][$k]);
            if ($v !== $default && !($k === 'title' && $v === '')) {
                $words['cover'][$k] = $v;
            }
        }
    }
    foreach (CR_SECTIONS as $key => $_) {
        $in = $sections[$key] ?? null;
        if (!is_array($in)) {
            continue;
        }
        $default = cr_section($plain, $key);
        $was = cr_section($report, $key);
        $heading = mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) ($in['heading'] ?? $was['heading']))), 0, 80);
        $body = mb_substr(trim(str_replace(["\r\n", "\r"], "\n", (string) ($in['body'] ?? $was['body']))), 0, CR_BODY_MAX);
        $on = isset($in['on']) ? (string) $in['on'] === '1' : $was['on'];
        $w = [];
        if ($heading !== '' && $heading !== $default['heading']) {
            $w['heading'] = $heading;
        }
        if ($body !== $was['body'] || $was['src'] !== 'app') {
            // Emptied: the app writes it again (a hand section just goes blank).
            if ($body !== '' && $body !== $default['body']) {
                $w['body'] = $body;
                $w['src'] = $body === $was['body'] ? $was['src'] : 'hand';
            }
        }
        if ($on !== ($default['on'] || isset($w['body']))) {
            $w['on'] = $on;
        }
        unset($words['sections'][$key]);
        if ($w !== []) {
            $words['sections'][$key] = $w;
        }
    }
    return $words;
}

function cr_n(?int $n): string
{
    return $n === null ? '–' : number_format($n);
}

/** "3 people", "1 person" */
function cr_count(int $n, string $one, string $many): string
{
    return number_format($n) . ' ' . ($n === 1 ? $one : $many);
}

/** ", up 12% on 2025" / ", down 4% on November 2026 (main church)" / "" */
function cr_change_words(array $m, array $p): string
{
    if ($m['change'] === null) {
        return '';
    }
    $on = ' ' . cr_period_label(cr_period_before($p)) . ($m['on'] ? ' (' . $m['on'] . ')' : '');
    return match (true) {
        $m['change'] === 0 => ', level with' . $on,
        $m['change'] > 0 => ', up ' . $m['change'] . '% on' . $on,
        default => ', down ' . abs($m['change']) . '% on' . $on,
    };
}

/** A row's name in a sentence: "March", or "the week of 6-12 Dec". */
function cr_row_name(array $row, array $p): string
{
    return $p['kind'] === 'year' ? date('F', strtotime($row['key'] . '-01')) : 'the week of ' . $row['label'];
}

/** The row with the highest $col, or null when there are fewer than two to compare. */
function cr_peak(array $rows, callable $value): ?array
{
    $rows = array_filter($rows, static fn ($r) => $value($r) !== null);
    if (count($rows) < 2) {
        return null;
    }
    usort($rows, static fn ($a, $b) => $value($b) <=> $value($a));
    return $value($rows[0]) > $value($rows[1]) ? $rows[0] : null;
}

/**
 * What the figures say to do next: whole sentences, the most pressing first.
 * The rules behind Looking ahead; the AI only puts them into paragraphs.
 */
function cr_ahead_points(array $d): array
{
    $s = cr_summary($d);
    $of = static fn (string $t, string $k): int => (int) (array_column($d[$t], 'people', 'key')[$k] ?? 0);
    $t = [];
    if (($n = $of('journey', 'one') - $of('journey', 'two')) > 0) {
        $t[] = 'Reach out to the ' . cr_count($n, 'first timer', 'first timers') . ' who ' . ($n === 1 ? 'has' : 'have') . ' not yet come a second Sunday.';
    }
    if (($n = $of('followup', 'none')) > 0) {
        $t[] = 'Give every first timer someone to follow them up; ' . cr_n($n) . ($n === 1 ? ' is' : ' are') . ' still waiting for one.';
    }
    if ((int) $s['sunday']['change'] < 0) {
        $t[] = 'Win back Sunday attendance, which fell by ' . abs($s['sunday']['change']) . '%, by calling and visiting those we have missed.';
    }
    if ($s['midweek']['now'] !== null && $s['main']['now'] !== null && $s['midweek']['now'] * 2 < $s['main']['now']) {
        $t[] = 'Invite more of our Sunday family to midweek, where the average is ' . cr_n($s['midweek']['now']) . ' against ' . cr_n($s['main']['now']) . ' in main church on Sundays.';
    }
    if (($n = $of('funnel', 'met') - $of('funnel', 'came')) > 0) {
        $t[] = 'Keep in touch with the ' . cr_count($n, 'person', 'people') . ' met in outreach who ' . ($n === 1 ? 'has' : 'have') . ' not visited church yet.';
    }
    if (($n = (int) $s['members']['now'] - (int) $s['workers']['now']) > 0 && (int) $s['workers']['now'] > 0) {
        $t[] = 'Help more members find a place to serve; ' . cr_count($s['workers']['now'], 'person serves', 'people serve') . ' in a department today.';
    }
    if (($n = $of('serving', 'unplaced')) > 0) {
        $t[] = 'Place the ' . cr_count($n, 'worker', 'workers') . ' who ' . ($n === 1 ? 'is' : 'are') . ' not in a department yet.';
    }
    $courses = array_filter($d['trainings'], static fn ($r) => $r['kind'] !== CR_TEST);   // a test that is over cannot be completed
    if (($n = (int) cr_sum($courses, 'enrolled') - (int) cr_sum($courses, 'completed')) > 0) {
        $t[] = 'See our trainings through to completion; ' . cr_count($n, 'place is', 'places are') . ' still to be completed.';
    }
    if ($t === [] && (int) $s['members']['now'] > 0) {
        $t[] = 'Keep caring for the ' . cr_count($s['members']['now'], 'member', 'members') . ' on our register.';
    }
    return array_slice($t, 0, 6);
}

/** Trainings by kind: [kind => [how many, places taken, completed]]; courses first. */
function cr_training_kinds(array $rows): array
{
    $out = [];
    foreach (['Course', CR_TEST] as $kind) {
        $of = array_filter($rows, static fn ($r) => ($r['kind'] === CR_TEST) === ($kind === CR_TEST));   // a kind nobody typed is a course
        if ($of !== []) {
            $out[$kind] = [count($of), (int) cr_sum($of, 'enrolled'), (int) cr_sum($of, 'completed')];
        }
    }
    return $out;
}

/** Is it recorded for at least half the people? With less, a breakdown would mislead. */
function cr_well_known(array $rows): bool
{
    $v = array_column($rows, 'people', 'key');
    return (int) array_sum($v) > 0 && (int) ($v['none'] ?? 0) * 2 <= array_sum($v);
}

/** The biggest row that is not "Not recorded", or null. */
function cr_biggest(array $rows): ?array
{
    return cr_peak(array_filter($rows, static fn ($r) => ($r['key'] ?? $r['name']) !== 'none' && ($r['name'] ?? '') !== 'Not recorded'), static fn ($r) => $r['people']);
}

/** Plain paragraphs straight from the figures: the report is whole without the AI. */
function cr_app_words(string $section, array $d, array $p): string
{
    $s = cr_summary($d);
    $when = 'In ' . cr_period_label($p);
    $sun = 'cr_sunday_of';
    $where = $s['sunday']['of'] ? ' in ' . $s['sunday']['of'] : '';
    $year = $p['kind'] === 'year';
    $t = [];
    switch ($section) {
        case 'opening':
            if (!cr_section_has_data('opening', $d)) {
                break;
            }
            // The message names the two figures that matter most; At a glance has the rest.
            $about = $s['sunday']['now'] !== null ? 'An average of ' . cr_count($s['sunday']['now'], 'person', 'people') . ' worshipped with us' . $where . ' each Sunday' . cr_change_words($s['sunday'], $p)
                . ((int) $s['first']['now'] > 0 ? ', and God gave us ' . cr_count($s['first']['now'], 'first timer', 'first timers') . ' to welcome' : '') . '.'
                : ((int) $s['first']['now'] > 0 ? 'God gave us ' . cr_count($s['first']['now'], 'first timer', 'first timers') . ' to welcome.' : '');
            return "Dear leaders,\n\nGrace and peace to you. It is my joy to present the " . ($year ? 'annual' : 'monthly') . ' report of ' . CR_CHURCH . ' for ' . cr_period_label($p) . '.'
                . ($about !== '' ? "\n\n" . $about : '')
                . "\n\nWe thank God for every person He brought to us, and for the workers who served faithfully. We commit the " . ($year ? 'year' : 'month') . ' ahead to Him, and we ask for your prayers and counsel.';
        case 'ahead':
            $points = cr_ahead_points($d);
            return $points === [] ? '' : 'From the figures in this report, these are our priorities for the ' . ($year ? 'year' : 'month') . " ahead.\n\n" . implode("\n\n", $points);
        case 'people':
            $who = array_filter($d['people'], static fn ($r) => (int) $r['people'] > 0 && !in_array($r['key'], CR_WITHIN_MEMBERS, true));
            if ($n = cr_register($d['people'])) {
                $parts = array_map(static fn ($r) => cr_n($r['people']) . ' ' . ((int) $r['people'] === 1 ? rtrim(lcfirst($r['label']), 's') : lcfirst($r['label'])), array_values($who));
                $last = array_pop($parts);
                $t[] = cr_count($n, 'person is', 'people are') . ' on our register: ' . ($parts === [] ? '' : implode(', ', $parts) . ' and ') . $last . '.';
                $in = array_column($d['people'], 'people', 'key');
                $serve = array_filter([(int) ($in['worker'] ?? 0) > 0 ? cr_count($in['worker'], 'worker', 'workers') : '', (int) ($in['pastor'] ?? 0) > 0 ? cr_count($in['pastor'], 'pastor', 'pastors') : '']);
                if ($serve !== [] && (int) ($in['member'] ?? 0) > 0) {
                    $t[] = 'The members include ' . implode(' and ', $serve) . '.';
                }
            }
            if ($g = (int) cr_sum($d['growth'], 'people')) {
                $t[] = cr_count($g, 'person was', 'people were') . ' added to ' . ($t === [] ? 'our register ' : 'it ') . lcfirst($when) . '.';
                if (($began = cr_register_began($d, $p)) !== '') {
                    $t[] = $began . '.';
                }
            }
            $g = array_column($d['gender'], 'people', 'key');
            if (cr_well_known($d['gender'])) {
                $t[] = cr_n((int) $g['female']) . ' are women and ' . cr_n((int) $g['male']) . ' are men' . ((int) $g['none'] > 0 ? ', where it is recorded' : '') . '.';
            }
            if (cr_well_known($d['ages']) && $top = cr_biggest($d['ages'])) {
                $t[] = 'The largest age group is ' . lcfirst($top['label']) . ', with ' . cr_count($top['people'], 'person', 'people') . '.';
            }
            break;
        case 'summary':
            if ($s['sunday']['now'] !== null) {
                $t[] = $when . ', an average of ' . cr_n($s['sunday']['now']) . ' people worshipped with us' . $where . ' each Sunday' . cr_change_words($s['sunday'], $p) . '.';
            }
            if ((int) $s['first']['now'] > 0) {
                $t[] = 'We welcomed ' . cr_count($s['first']['now'], 'first timer', 'first timers') . cr_change_words($s['first'], $p)
                    . ((int) $s['second']['now'] > 0 ? ', and ' . cr_count($s['second']['now'], 'person', 'people') . ' came back for a second Sunday' : '') . '.';
            }
            if ($s['events']['now'] > 0) {
                $t[] = cr_count($s['events']['now'], 'event was held', 'events were held') . ' beside our regular services.';
            }
            if ((int) $s['souls']['now'] > 0) {
                $t[] = 'Our outreach teams met ' . cr_count($s['souls']['now'], 'person', 'people') . '.';
            }
            if ((int) $s['workers']['now'] > 0) {
                $t[] = cr_count($s['workers']['now'], 'person serves', 'people serve') . ' in our departments' . ((int) $s['members']['now'] > 0 ? ', and ' . cr_count($s['members']['now'], 'member is', 'members are') . ' on our register' : '') . '.';
            } elseif ((int) $s['members']['now'] > 0) {
                $t[] = cr_count($s['members']['now'], 'member is', 'members are') . ' on our register.';
            }
            break;
        case 'attendance':
            $held = cr_sum($d['attendance'], 'sundays');
            if ($s['sunday']['now'] !== null) {
                $t[] = 'Attendance averaged ' . cr_n($s['sunday']['now']) . $where . ($held ? ' over ' . cr_count($held, 'Sunday', 'Sundays') : ' on Sundays') . cr_change_words($s['sunday'], $p) . '.';
                if (($gap = cr_junior_gap($d)) !== '') {
                    $t[] = $gap . ', so it is not added here.';
                } elseif ($s['junior']['now'] !== null && $s['main']['now'] !== null) {
                    $t[] = 'That is ' . cr_n($s['main']['now']) . ' in main church and ' . cr_n($s['junior']['now']) . ' in Junior Church.';
                }
            }
            if ($top = cr_peak($d['attendance'], $sun)) {
                $t[] = 'The highest was ' . cr_row_name($top, $p) . ', with ' . ($p['kind'] === 'year' ? 'an average of ' : '') . cr_n($sun($top)) . '.';
            }
            if ($s['midweek']['now'] !== null) {
                $t[] = 'Midweek services averaged ' . cr_n($s['midweek']['now']) . cr_change_words($s['midweek'], $p) . '.';
                $mid = cr_filled($d['attendance'], ['midweek']);
                if ($year && $mid[0]['key'] !== (cr_filled($d['attendance'], ['main'])[0]['key'] ?? null)) {
                    $t[] = 'Midweek attendance was first recorded in ' . cr_row_name($mid[0], $p) . '.';
                }
            }
            // A year that starts part way says so, before anyone reads the gap as nobody coming.
            $kept = cr_filled($d['attendance'], ['main', 'junior', 'midweek']);
            if ($year && $kept !== [] && $kept[0]['key'] !== $d['attendance'][0]['key']) {
                $t[] = 'These figures begin in ' . cr_row_name($kept[0], $p) . ', the first month attendance was recorded in the app.';
            }
            break;
        case 'services':
            $rows = cr_filled($d['services'], ['two']);
            $one = cr_avg(array_filter(array_column($rows, 'one'), 'is_int'));
            $two = cr_avg(array_filter(array_column($rows, 'two'), 'is_int'));
            if ($one !== null && $two !== null) {
                $t[] = 'On Sundays with two services, the first averaged ' . cr_n($one) . ' and the second ' . cr_n($two) . '.';
            }
            break;
        case 'newcomers':
            $j = array_column($d['journey'], 'people', 'key');
            if ($s['first']['now'] !== null) {
                $t[] = 'We welcomed ' . cr_count($s['first']['now'], 'first timer', 'first timers') . cr_change_words($s['first'], $p) . '.';
            }
            if ((int) ($j['one'] ?? 0) > 0 && (int) ($j['two'] ?? 0) > 0) {
                $t[] = 'Of those, ' . cr_n($j['two']) . ' (' . round($j['two'] * 100 / $j['one']) . '%) came a second Sunday'
                    . ((int) ($j['four'] ?? 0) > 0 ? ' and ' . cr_n($j['four']) . ' have come four times or more' : '') . '.';
            }
            if ($top = cr_peak($d['newcomers'], static fn ($r) => $r['first'])) {
                $t[] = 'Most first timers came in ' . cr_row_name($top, $p) . ' (' . cr_n($top['first']) . ').';
            }
            if ($top = cr_biggest($d['sources'])) {
                $t[] = 'How most of them reached us: ' . lcfirst($top['name']) . ' (' . cr_n($top['people']) . ').';
            }
            $f = array_column($d['followup'], 'people', 'key');
            if ((int) ($f['spoken'] ?? 0) > 0) {
                $t[] = 'Follow-up is completed for ' . cr_n($f['spoken']) . ((int) ($f['open'] ?? 0) > 0 ? ' and in progress for ' . cr_n($f['open']) : '') . '.';
            }
            break;
        case 'events':
            if ($s['events']['now'] > 0) {
                $t[] = $when . ' the church held ' . cr_count($s['events']['now'], 'event', 'events') . ' beside its regular services.';
                if ($top = cr_peak($d['events'], static fn ($r) => $r['people'])) {
                    $t[] = 'The best attended was ' . $top['title'] . ', with ' . cr_n($top['people']) . ' people.';
                }
                if ($n = (int) cr_sum($d['events'], 'registered')) {
                    $t[] = cr_count($n, 'person', 'people') . ' registered ahead.';
                }
                $counted = count(cr_filled($d['events'], ['people']));
                if ($counted > 0 && $counted < count($d['events'])) {
                    $t[] = 'Attendance was recorded at ' . cr_n($counted) . ' of them.';
                }
            }
            break;
        case 'workers':
            if ((int) $s['workers']['now'] > 0) {
                $t[] = cr_count($s['workers']['now'], 'person serves', 'people serve') . ' in ' . cr_count(count($d['departments']), 'department', 'departments') . '. Someone in two departments is counted once.';
                if ($top = cr_biggest($d['departments'])) {
                    $t[] = 'The largest is ' . $top['name'] . ', with ' . cr_n($top['people']) . '.';
                }
            }
            $w = array_column($d['serving'], 'people', 'key');
            if ((int) ($w['more'] ?? 0) > 0) {
                $t[] = cr_count($w['more'], 'person serves', 'people serve') . ' in more than one.';
            }
            if ((int) ($w['unplaced'] ?? 0) > 0) {
                $t[] = cr_count($w['unplaced'], 'worker is', 'workers are') . ' not in a department yet.';
            }
            foreach (cr_training_kinds($d['trainings']) as $kind => [$n, $in, $done]) {
                $t[] = $kind === CR_TEST
                    ? cr_count($n, 'test was', 'tests were') . ' set: ' . cr_count($in, 'place was', 'places were') . ' taken and ' . cr_n($done) . ' passed.'
                    : cr_count($n, 'training course', 'training courses') . ' ran: ' . cr_count($in, 'place was', 'places were') . ' taken and ' . cr_n($done) . ' completed.';
            }
            break;
        case 'outreach':
            if ((int) $s['souls']['now'] > 0) {
                $f = array_column($d['funnel'], 'people', 'key');
                $t[] = 'Our outreach teams met ' . cr_count($s['souls']['now'], 'person', 'people') . cr_change_words($s['souls'], $p) . '.';
                if (($f['came'] ?? null) !== null) {
                    $t[] = cr_n($f['spoken'] ?? 0) . ' were spoken to again and ' . cr_n($f['came']) . ' visited church.';
                }
            }
            break;
        case 'junior':
            if ($s['junior']['now'] !== null && ($gap = cr_junior_gap($d)) !== '') {
                $t[] = $gap . ', with an average of ' . cr_count($s['junior']['now'], 'child', 'children') . '.';
            } elseif ($s['junior']['now'] !== null) {
                $t[] = 'An average of ' . cr_count($s['junior']['now'], 'child', 'children') . ' came to Junior Church each Sunday' . cr_change_words($s['junior'], $p) . '.';
            }
            break;
        case 'testimonies':
            if ($s['testimonies']['now']) {
                $t[] = cr_count($s['testimonies']['now'], 'testimony was', 'testimonies were') . ' shared ' . lcfirst($when) . '.';
            }
            break;
    }
    return implode(' ', $t);
}
