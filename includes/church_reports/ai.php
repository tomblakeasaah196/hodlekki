<?php
// /includes/church_reports/ai.php
//
// The AI writes a report's paragraphs (owner, 31 Dec 2026: "Option A.
// Anonymized where possible"). Gemini, through the shared client.
//
// What is sent: totals, percentages and church event titles. NEVER a person's
// name, phone or email, a testimony, anything a person typed into the words, a department's name, or money. cr_facts() is the whole
// of what leaves, and cr_safe_title() cleans the event titles: a family
// occasion goes as "a family celebration", and a title naming someone on our
// records goes as its kind. A written exception to the house rule that church
// data never goes to Google (AGENTS.md); do not widen it without the owner.
//
// It drafts every section, the Pastor's message and Looking ahead too (owner,
// 31 Dec 2026: "I thought you built everything and I was just editing"), and it
// runs by itself when a report is first opened (cr_wants_words()).
// Looking ahead may only put cr_ahead_points()'s priorities into words.
//
// What comes back: text only, into the sections nobody has written by hand
// unless that one section was asked for. Every number in it is checked against
// the figures (cr_strange_numbers()); a paragraph with a number of its own is
// not used, nor one that puts a figure beside the wrong name (cr_wrong_labels()). The person edits before downloading. One meter row per call,
// without any text.

if (!class_exists('HOD\\Mail\\Ai\\Gemini')) {
    require_once dirname(__DIR__) . '/mail/Ai/Ai.php';
    require_once dirname(__DIR__) . '/mail/Ai/Gemini.php';
}

use HOD\Mail\Ai\Ai;
use HOD\Mail\Ai\Gemini;

const CR_AI_DAILY_TOKENS = 200000;   // the whole church, per Lagos day; REPORTS_AI_DAILY_TOKENS in .env overrides it
const CR_AI_HOURLY = 20;             // calls per person per hour
const CR_AI_TIMEOUT = 60;
const CR_AI_PRIVATE_OCCASION = '/\b(wedding|marriage|engagement|introduction|birthday|naming|christening|dedication|funeral|burial|wake|memorial|remembrance|obituary|celebration of life|anniversary)\b/i';

const CR_AI_FAILURES = [
    'off' => 'AI is not set up on this site.', 'busy' => 'The AI is busy. Try again in a minute.',
    'unreachable' => 'The AI did not answer. Try again.', 'refused' => 'The AI refused the request.',
    'blocked' => 'The AI would not write this.', 'empty' => 'The AI gave nothing back. Try again.',
    'shape' => 'The AI\'s answer could not be used. Try again.', 'numbers' => 'The AI used figures of its own, so its words were not kept. Try again.',
];

function cr_ai_on(PDO $pdo): bool
{
    return Ai::key() !== '' && ladder_probe($pdo, 'SELECT total_tokens FROM church_report_ai_requests LIMIT 0');
}

/** Why this person may not call the AI now, or null. */
function cr_ai_blocked(PDO $pdo, int $userId): ?string
{
    if (!cr_ai_on($pdo)) {
        return CR_AI_FAILURES['off'];
    }
    $env = function_exists('site_env') ? (string) site_env('REPORTS_AI_DAILY_TOKENS') : '';
    $st = $pdo->prepare('SELECT COALESCE(SUM(total_tokens), 0) FROM church_report_ai_requests WHERE created_at >= ?');
    $st->execute([date('Y-m-d') . ' 00:00:00']);
    if ((int) $st->fetchColumn() >= (ctype_digit($env) && (int) $env > 0 ? (int) $env : CR_AI_DAILY_TOKENS)) {
        return 'Today\'s AI allowance is used up. Try again tomorrow.';
    }
    $st = $pdo->prepare('SELECT COUNT(*) FROM church_report_ai_requests WHERE user_id = ? AND created_at >= ?');
    $st->execute([$userId, date('Y-m-d H:i:s', time() - 3600)]);
    return (int) $st->fetchColumn() >= CR_AI_HOURLY ? 'You have used the AI a lot this hour. Try again later.' : null;
}

/** "first last" of everyone on record, lower case, to spot a person named in an event title. */
function cr_full_names(PDO $pdo): array
{
    $out = [];
    foreach ($pdo->query('SELECT first_name, last_name FROM users')->fetchAll(PDO::FETCH_ASSOC) as $u) {
        [$a, $b] = [mb_strtolower(trim((string) $u['first_name'])), mb_strtolower(trim((string) $u['last_name']))];
        if (mb_strlen($a) > 1 && mb_strlen($b) > 1) {
            $out[$a . ' ' . $b] = $out[$b . ' ' . $a] = true;
        }
    }
    return $out;
}

/** An event title fit to leave the church, or a plain word for it. */
function cr_safe_title(string $title, string $kind, array $names): string
{
    $kind = trim($kind) !== '' ? 'a ' . mb_strtolower(trim($kind)) : 'an event';
    if (preg_match(CR_AI_PRIVATE_OCCASION, $title) || preg_match(CR_AI_PRIVATE_OCCASION, $kind)) {
        return 'a family celebration';
    }
    if (preg_match('/@|\d[\d\s().-]{5,}\d/', $title) || preg_match('/\b(mr|mrs|miss|ms|dr|pastor|pst|rev|bro|sis|deacon|deaconess|elder|apostle|bishop|evang|min|minister)\b\.?/i', $title)) {
        return $kind;
    }
    $words = preg_split('/[^\p{L}\p{M}\'’-]+/u', mb_strtolower($title), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    for ($i = 1; $i < count($words); $i++) {
        if (isset($names[$words[$i - 1] . ' ' . $words[$i]]) || isset($names[$words[$i - 1] . ' ' . ($words[$i + 1] ?? '')])) {
            return $kind;
        }
    }
    return mb_substr(trim($title), 0, 80);
}

/** Everything about one section that the AI is told: lines of plain facts. */
function cr_facts(string $section, array $d, array $p, array $names): array
{
    $s = cr_summary($d);
    $was = cr_period_label(cr_period_before($p));
    $m = static function (string $k, string $label) use ($s, $was): array {
        $x = $s[$k];
        if ($x['now'] === null || ($x['now'] === 0 && !$x['before'])) {   // none now and none known before: nothing to say
            return [];
        }
        return [$label . ': ' . $x['now'] . ($x['change'] !== null ? '; ' . ($x['change'] === 0 ? 'level with' : ($x['change'] > 0 ? 'up ' : 'down ') . abs($x['change']) . '% on') . ' ' . $was
            . ($x['on'] ? ' (comparing main church only)' : ($x['before'] !== null ? ' (' . $x['before'] . ')' : '')) : '')];
    };
    $rows = static function (string $label, array $rows, callable $v) use ($p): array {
        $parts = [];
        foreach ($rows as $r) {
            if ($v($r) !== null) {
                $parts[] = ($p['kind'] === 'year' && preg_match('/^\d{4}-\d\d$/D', (string) ($r['key'] ?? '')) ? cr_row_name($r, $p) : $r['label']) . ' ' . $v($r);
            }
        }
        return $parts === [] ? [] : [$label . ': ' . implode(', ', $parts)];
    };
    $people = static fn ($r) => $r['people'];
    $share = static function (array $rows, string $of): array {
        $v = array_column($rows, 'people', 'key');
        $out = [];
        foreach ($rows as $r) {
            if ($r['key'] !== $of && (int) ($v[$of] ?? 0) > 0 && $r['people'] !== null) {
                $out[] = $r['label'] . ' ' . round($r['people'] * 100 / $v[$of]) . '%';
            }
        }
        return $out === [] ? [] : ['As a share: ' . implode(', ', $out)];
    };
    switch ($section) {
        case 'opening':
            // Not the register too: the letter names what matters most, and a list of seven statuses is where the AI slipped.
            return cr_facts('summary', $d, $p, $names);
        case 'ahead':
            return array_map(static fn ($t) => 'Priority: ' . $t, cr_ahead_points($d));
        case 'people':
            $within = static fn (bool $in): array => array_filter($d['people'], static fn ($r) => in_array($r['key'], CR_WITHIN_MEMBERS, true) === $in);
            return array_merge(($n = cr_register($d['people'])) > 0 ? ['Everybody on the register: ' . $n] : [], $rows('On the register', $within(false), $people),
                array_sum(array_column($within(true), 'people')) > 0 ? $rows('Already counted in Members', $within(true), $people) : [], cr_well_known($d['gender']) ? $rows('Women and men', $d['gender'], $people) : [],
                cr_well_known($d['ages']) ? $rows('Ages', $d['ages'], $people) : [],
                $rows('Added to the register', $d['growth'], $people), ($n = cr_sum($d['growth'], 'people')) !== null ? ['Added in the period: ' . $n] : [],
                ($began = cr_register_began($d, $p)) !== '' ? [$began . ', not growth'] : []);
        case 'summary':
            return array_merge($m('sunday', 'Average Sunday attendance' . ($s['sunday']['of'] ? ' in ' . $s['sunday']['of'] : '')), $m('midweek', 'Average midweek attendance'), $m('first', 'First timers'),
                $m('second', 'People who came a second Sunday'), $m('events', 'Events held'), $m('souls', 'People met in outreach'), $m('workers', 'People serving in departments'),
                $m('members', 'Members on record, workers and pastors included'), $m('new_members', 'New members'));
        case 'attendance':
            $held = cr_sum($d['attendance'], 'sundays');
            $gap = cr_junior_gap($d);
            $mid = cr_filled($d['attendance'], ['midweek']);
            return array_merge($gap !== '' ? array_merge($m('main', 'Average Sunday attendance in main church'), [$gap . ', so it is not in these averages'])
                    : array_merge($m('sunday', 'Average Sunday attendance'), $m('main', 'Main church average'), $m('junior', 'Junior Church average')), $m('midweek', 'Midweek average'),
                $p['kind'] === 'year' && $mid !== [] ? ['Midweek attendance was first recorded in ' . cr_row_name($mid[0], $p)] : [],
                $held ? ['Sundays counted: ' . $held] : [], $rows('Sunday average', $d['attendance'], 'cr_sunday_of'),
                $rows('Midweek', $d['attendance'], static fn ($r) => $r['midweek']));
        case 'services':
            return array_merge($rows('First Sunday service', $d['services'], static fn ($r) => $r['one']), $rows('Second Sunday service', $d['services'], static fn ($r) => $r['two']));
        case 'newcomers':
            return array_merge($m('first', 'First timers'), $rows('First timers', $d['newcomers'], static fn ($r) => $r['first']),
                $rows('Of the first timers', $d['journey'], $people), $share($d['journey'], 'one'), $rows('Follow-up', $d['followup'], $people),
                $d['sources'] !== [] ? ['How they found us: ' . implode(', ', array_map(static fn ($r) => $r['name'] . ' ' . (int) $r['people'], $d['sources']))] : []);
        case 'events':
            $list = [];
            foreach (array_slice($d['events'], 0, 25) as $e) {
                $list[] = cr_safe_title((string) $e['title'], (string) $e['type'], $names) . ($e['date'] ? ' in ' . date('F', strtotime($e['date'])) : '') . ($e['people'] !== null ? ', ' . $e['people'] . ' people' : '');
            }
            $counted = count(cr_filled($d['events'], ['people']));
            return array_merge($m('events', 'Events held'), $counted < count($d['events']) ? ['Events whose attendance was recorded: ' . $counted] : [], $list === [] ? [] : ['Events: ' . implode('; ', $list)]);
        case 'workers':
            $kinds = cr_training_kinds($d['trainings']);
            return array_merge($m('workers', 'People serving in departments'), $d['departments'] !== [] ? ['Departments: ' . count($d['departments'])] : [],
                $rows('Placing workers', array_filter($d['serving'], static fn ($r) => (int) $r['people'] > 0), $people),
                isset($kinds['Course']) ? [vsprintf('Training courses: %d, places taken %d, completed %d', $kinds['Course'])] : [],
                isset($kinds[CR_TEST]) ? [vsprintf('Tests, which are not courses: %d, places taken %d, passed %d', $kinds[CR_TEST])] : []);
        case 'outreach':
            return array_merge($m('souls', 'People met in outreach'), $rows('People met', $d['outreach'], static fn ($r) => $r['souls']), $rows('Of the people met', $d['funnel'], $people), $share($d['funnel'], 'met'));
        case 'junior':
            $gap = cr_junior_gap($d);
            return array_merge($gap !== '' ? [$gap . ' only'] : [], $m('junior', 'Average children in Junior Church'), $rows('Children', $d['attendance'], static fn ($r) => $r['junior']));
        case 'testimonies':
            return $m('testimonies', 'Testimonies shared');
    }
    return [];
}

/** Numbers in $text that are in none of the facts (nor the period's own dates). */
function cr_strange_numbers(string $text, array $facts, array $p): array
{
    $find = static function (string $s): array {
        preg_match_all('/\d[\d,]*(?:\.\d+)?/', $s, $m);
        return array_map(static fn ($n) => rtrim(str_replace(',', '', $n), '.'), $m[0]);
    };
    $known = array_flip(array_merge($find(implode("\n", $facts)), $find(cr_period_label($p) . ' ' . cr_period_label(cr_period_before($p)))));
    $text = (string) preg_replace('/\b\d+(?:st|nd|rd|th)\b/i', '', $text);
    return array_values(array_unique(array_filter($find($text), static fn ($n) => !isset($known[$n]))));
}

/**
 * Figures put beside the wrong name: "2nd Timers 21" when the facts say 26 and
 * 21 is the 3rd Timers'. cr_strange_numbers() cannot see it, both being facts.
 * Only a name straight before a number is judged; a name with several figures
 * (a month) may have any of them.
 */
function cr_wrong_labels(string $text, array $facts): array
{
    $is = [];
    foreach ($facts as $line) {
        preg_match_all('/(?:^|[:,;]\s*)(\d?[\p{L}][\p{L}\p{M}\d \'’-]*?):?\s+(\d[\d,]*)(?=\s*(?:[,;]\s|$))/u', $line, $m, PREG_SET_ORDER);
        foreach ($m as [, $name, $n]) {
            $is[mb_strtolower((string) preg_replace('/^of whom /', '', $name))][str_replace(',', '', $n)] = true;
        }
    }
    $wrong = [];
    foreach ($is as $name => $values) {
        preg_match_all('/(?<![\p{L}\d])' . preg_quote((string) $name, '/') . ':?\s+(\d[\d,]*)(?![\d%]|st\b|nd\b|rd\b|th\b)/iu', $text, $m);
        foreach ($m[1] as $n) {
            $n = rtrim(str_replace(',', '', $n), '.');
            if (!isset($values[$n])) {
                $wrong[] = $name . ' ' . $n;
            }
        }
    }
    return array_values(array_unique($wrong));
}

/** The sections "Write words" fills: shown, with facts, and not written by a person. */
function cr_ai_sections(array $report, array $names = []): array
{
    $out = [];
    foreach (array_keys(CR_SECTIONS) as $key) {
        $s = cr_section($report, $key);
        if ($s['on'] && $s['src'] !== 'hand' && cr_facts($key, $report['data'], $report['period'], $names) !== []) {
            $out[] = $key;
        }
    }
    return $out;
}

/** Should the AI write this report by itself now? Once per count, and never over a person. */
function cr_wants_words(PDO $pdo, array $report): bool
{
    return empty($report['words']['auto']) && cr_ai_on($pdo) && cr_ai_sections($report) !== [];
}

/**
 * Write one section ($only), or every section nobody wrote by hand. Returns
 * the report's new words; the caller saves them.
 * @return array{ok:bool, words?:array, written?:int, skipped?:int, error?:string}
 */
function cr_ai_write(PDO $pdo, array $report, int $userId, ?string $only = null): array
{
    if ($why = cr_ai_blocked($pdo, $userId)) {
        return ['ok' => false, 'error' => $why];
    }
    $names = cr_full_names($pdo);
    $p = $report['period'];
    if ($only !== null && !isset(CR_SECTIONS[$only])) {
        return ['ok' => false, 'error' => 'There is no such section.'];
    }
    $facts = [];
    foreach ($only !== null ? [$only] : cr_ai_sections($report, $names) as $key) {
        if ($f = cr_facts($key, $report['data'], $p, $names)) {
            $facts[$key] = $f;
        }
    }
    if ($facts === []) {
        return ['ok' => false, 'error' => 'There are no figures to write about yet.'];
    }
    $system = 'You write the ' . ($p['kind'] === 'year' ? 'annual' : 'monthly') . ' report of a local church to its headquarters. '
        . 'Plain, warm, dignified British English; first person plural. For each section write one or two short paragraphs, 60 to 120 words in all (30 to 60 when there are few facts), separated by a blank line. '
        . 'Lead with what matters, then what changed over the period. Use ONLY the facts given. Write every figure in digits exactly as given; never add, subtract, round or work out a new one. '
        . 'Never invent a cause, a name, a plan, a quotation or a Bible verse. State falls honestly, without excuses. '
        . 'The section "opening" is the Pastor\'s own letter to the leaders at headquarters: first person singular, start with "Dear leaders,", give thanks to God, name only the most important figures, ask for their prayers, and do not sign it. '
        . 'The section "ahead" turns the priorities given, all of them and no others, into paragraphs of what the church will do next. No headings, lists, markdown or exclamation marks. '
        . 'Answer with one JSON object whose keys are the section keys and whose values are the text.';
    $prompt = 'Period: ' . cr_period_label($p) . "\n";
    foreach ($facts as $key => $lines) {
        $prompt .= "\nSection key: " . $key . ' (' . CR_SECTIONS[$key] . ")\n- " . implode("\n- ", $lines) . "\n";
    }
    $data = Gemini::json(Gemini::generate($system, $prompt, 8192, true, 0.4, CR_AI_TIMEOUT));
    $failure = $data === null ? (Gemini::$lastFailure ?? 'shape') : null;
    $words = $report['words'];
    if ($only === null) {
        $words['auto'] = 1;
    }
    $written = 0;
    $strange = 0;
    foreach ($data === null ? [] : $facts as $key => $lines) {
        $text = is_string($data[$key] ?? null) ? mb_substr(trim(strip_tags(str_replace(["\r\n", "\r", '**'], ["\n", "\n", ''], $data[$key]))), 0, CR_BODY_MAX) : '';
        if ($text === '') {
            continue;
        }
        if (cr_strange_numbers($text, $lines, $p) !== [] || cr_wrong_labels($text, $lines) !== []) {
            $strange++;
            continue;
        }
        $words['sections'][$key]['body'] = $text;
        $words['sections'][$key]['src'] = 'ai';
        $written++;
    }
    if ($failure === null && $written === 0) {
        $failure = $strange > 0 ? 'numbers' : 'shape';
    }
    $u = Gemini::$lastUsage ?? ['total' => 0];
    $pdo->prepare('INSERT INTO church_report_ai_requests (user_id, report_id, total_tokens, ok, failure, created_at) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$userId, $report['id'], (int) $u['total'], $failure === null ? 1 : 0, $failure, cr_now()]);
    return $failure !== null ? ['ok' => false, 'error' => CR_AI_FAILURES[$failure] ?? CR_AI_FAILURES['empty']]
        : ['ok' => true, 'words' => $words, 'written' => $written, 'skipped' => count($facts) - $written];
}

/** AI words left behind by a later change to the figures: the numbers in them that no longer match. */
function cr_stale_numbers(array $report, string $key): array
{
    $s = cr_section($report, $key);
    if ($s['src'] !== 'ai') {
        return [];
    }
    $facts = cr_facts($key, $report['data'], $report['period'], []);
    return array_values(array_unique(array_merge(cr_strange_numbers($s['body'], $facts, $report['period']), cr_wrong_labels($s['body'], $facts))));
}
