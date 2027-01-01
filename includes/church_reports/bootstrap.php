<?php
// /includes/church_reports/bootstrap.php
//
// Church Reports: the monthly and yearly report for the Headquarters
// (modules/church_reports/, AGENTS.md "Church Reports").
//
//   figures.php   counts what the app holds for a period
//   document.php  hand edits over those figures, totals, words, saving
//   charts.php    the charts, once, for the screen and for the PDF
//   render.php    the report itself, on the screen and in the PDF
//   ai.php        paragraphs from Gemini, from totals only
//
// THE RULE that holds it together: what the app counted (church_reports.figures)
// and what a person typed over it (.edits) are kept apart. Refresh counts
// again and the typed figures stay; clearing one brings the app's back.
// A figure nobody recorded is null and prints as a dash, never as 0.

require_once __DIR__ . '/../dashboard_metrics.php';
require_once __DIR__ . '/figures.php';
require_once __DIR__ . '/document.php';
require_once __DIR__ . '/charts.php';
require_once __DIR__ . '/render.php';
require_once __DIR__ . '/ai.php';

const CR_CHURCH = 'Household of David, Lekki Centre';

/**
 * The worksheet's tables. 'fixed' tables have the app's own rows; a 'list'
 * can be added to and taken from. Column types: int, text, date, long.
 */
const CR_TABLES = [
    'people' => ['title' => 'Who is on our register', 'section' => 'people', 'kind' => 'fixed', 'cols' => ['people' => ['People', 'int']]],
    'gender' => ['title' => 'Women and men', 'section' => 'people', 'kind' => 'fixed', 'cols' => ['people' => ['People', 'int']]],
    'ages' => ['title' => 'Ages', 'section' => 'people', 'kind' => 'fixed', 'cols' => ['people' => ['People', 'int']]],
    'growth' => ['title' => 'Added to the register', 'section' => 'people', 'kind' => 'fixed', 'cols' => ['people' => ['People added', 'int']]],
    'attendance' => ['title' => 'Attendance', 'section' => 'attendance', 'kind' => 'fixed',
        'cols' => ['sundays' => ['Sundays held', 'int'], 'main' => ['Main church, average', 'int'], 'junior' => ['Junior Church, average', 'int'],
            'midweeks' => ['Midweeks held', 'int'], 'midweek' => ['Midweek, average', 'int']]],
    'progress' => ['title' => 'Progress', 'section' => 'attendance', 'kind' => 'fixed',
        'cols' => ['sunday' => ['Sunday average', 'int'], 'first' => ['First timers', 'int']]],
    'services' => ['title' => 'First and second service', 'section' => 'services', 'kind' => 'fixed',
        'cols' => ['one' => ['1st service, average', 'int'], 'two' => ['2nd service, average', 'int']]],
    'newcomers' => ['title' => 'First timers', 'section' => 'newcomers', 'kind' => 'fixed',
        'cols' => ['first' => ['1st Sunday', 'int'], 'second' => ['Came a 2nd time', 'int'], 'third' => ['Came a 3rd time', 'int']]],
    'journey' => ['title' => 'How many stayed', 'section' => 'newcomers', 'kind' => 'fixed', 'cols' => ['people' => ['People', 'int']]],
    'followup' => ['title' => 'Follow-up', 'section' => 'newcomers', 'kind' => 'fixed', 'cols' => ['people' => ['People', 'int']]],
    'sources' => ['title' => 'How they found us', 'section' => 'newcomers', 'kind' => 'list',
        'cols' => ['name' => ['How', 'text'], 'people' => ['First timers', 'int']]],
    'events' => ['title' => 'Events', 'section' => 'events', 'kind' => 'list',
        'cols' => ['date' => ['Date', 'date'], 'title' => ['Event', 'text'], 'type' => ['Kind', 'text'], 'registered' => ['Registered', 'int'], 'people' => ['Attendance', 'int']]],
    'departments' => ['title' => 'Departments', 'section' => 'workers', 'kind' => 'list',
        'cols' => ['name' => ['Department', 'text'], 'people' => ['Workers', 'int']]],
    'serving' => ['title' => 'Placing workers', 'section' => 'workers', 'kind' => 'fixed', 'cols' => ['people' => ['People', 'int']]],
    'trainings' => ['title' => 'Trainings', 'section' => 'workers', 'kind' => 'list',
        'cols' => ['title' => ['Training', 'text'], 'kind' => ['Kind', 'text'], 'enrolled' => ['Joined', 'int'], 'completed' => ['Completed', 'int']]],
    'outreach' => ['title' => 'People reached', 'section' => 'outreach', 'kind' => 'fixed', 'cols' => ['souls' => ['People reached', 'int']]],
    'funnel' => ['title' => 'Outreach follow-up', 'section' => 'outreach', 'kind' => 'fixed', 'cols' => ['people' => ['People', 'int']]],
    'testimonies' => ['title' => 'Testimonies', 'section' => 'testimonies', 'kind' => 'list',
        'cols' => ['text' => ['Testimony', 'long'], 'by' => ['Signed', 'text']]],
    'totals' => ['title' => 'Church totals', 'section' => 'summary', 'kind' => 'fixed',
        'cols' => ['now' => ['This period', 'int'], 'before' => ['Period before', 'int']]],
];

/** Rows of 'totals' whose "This period" is worked out from the other tables. */
const CR_TOTALS = [
    'main' => ['Main church, Sunday average', true], 'junior' => ['Junior Church, Sunday average', true],
    'midweek' => ['Midweek average', true], 'first' => ['First timers', true], 'second' => ['Came a 2nd time', true],
    'events' => ['Events held', true], 'souls' => ['People reached', true],
    'workers' => ['Serving in a department', false], 'members' => ['Members on record', false],
    'new_members' => ['New members', false], 'testimonies' => ['Testimonies shared', false],
];

/** Rows of 'people' already inside Members: every worker and pastor is first of all a member (owner, 1 Jan 2027). */
const CR_WITHIN_MEMBERS = ['worker', 'pastor'];

/** Junior Church joins the Sunday average only when it was taken on this share of the Sundays. */
const CR_JUNIOR_SHARE = 0.75;

const CR_TEST = 'Test';   // a training that is only a test: its "completed" are the people who passed

/** The report's sections, in order, with the heading each starts with. */
const CR_SECTIONS = [
    'opening' => "Pastor's message",
    'summary' => 'At a glance',
    'people' => 'Our people',
    'attendance' => 'Attendance',
    'services' => 'First and second service',
    'newcomers' => 'First timers',
    'events' => 'Events',
    'workers' => 'Workers and training',
    'outreach' => 'Outreach',
    'junior' => 'Junior Church',
    'testimonies' => 'Testimonies',
    'ahead' => 'Looking ahead',
];

/**
 * Raise this when cr_figures() learns to count something new: a report made
 * with an older number is counted again when it is next opened (cr_current()).
 */
const CR_FIGURES_V = 3;

function cr_ready(PDO $pdo): bool
{
    return ladder_probe($pdo, 'SELECT version FROM church_reports LIMIT 0');
}

function cr_now(): string
{
    return date('Y-m-d H:i:s');
}

/**
 * A period from what the form sends: 'year' + '2026', or 'month' + '2026-12'.
 * Null when it is not one, or has not started yet.
 * @return array{kind:string, start:string, end:string}|null
 */
function cr_period(string $kind, string $value, string $today): ?array
{
    if ($kind === 'year' && preg_match('/^20\d{2}$/D', $value)) {
        $p = ['kind' => 'year', 'start' => $value . '-01-01', 'end' => $value . '-12-31'];
    } elseif ($kind === 'month' && preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/D', $value)) {
        $p = ['kind' => 'month', 'start' => $value . '-01', 'end' => date('Y-m-t', strtotime($value . '-01'))];
    } else {
        return null;
    }
    return $p['start'] <= $today ? $p : null;
}

/**
 * The period somebody opening New report most likely wants: the one that has
 * just ended, until the new one is well under way. On 1 January that is last
 * year, not a year with one day in it.
 * @return array{kind:string, start:string, end:string}
 */
function cr_period_usual(string $kind, string $today): array
{
    $now = cr_period($kind, substr($today, 0, $kind === 'year' ? 4 : 7), $today);
    return ($kind === 'year' ? (int) substr($today, 5, 2) <= 6 : (int) substr($today, 8, 2) <= 20) ? cr_period_before($now) : $now;
}

/** The year, or the month, just before. */
function cr_period_before(array $p): array
{
    if ($p['kind'] === 'year') {
        $y = (int) substr($p['start'], 0, 4) - 1;
        return ['kind' => 'year', 'start' => $y . '-01-01', 'end' => $y . '-12-31'];
    }
    $start = date('Y-m-01', strtotime($p['start'] . ' -1 day'));
    return ['kind' => 'month', 'start' => $start, 'end' => date('Y-m-t', strtotime($start))];
}

/** "2026" or "December 2026". */
function cr_period_label(array $p): string
{
    return $p['kind'] === 'year' ? substr($p['start'], 0, 4) : date('F Y', strtotime($p['start']));
}

/**
 * The rows a period is cut into: the twelve months of a year, or the weeks of
 * a month (Sunday to Saturday, so a Sunday and its midweek share a row).
 * @return list<array{key:string, label:string, from:string, to:string}>
 */
function cr_buckets(array $p): array
{
    $out = [];
    if ($p['kind'] === 'year') {
        for ($m = 1; $m <= 12; $m++) {
            $from = sprintf('%s-%02d-01', substr($p['start'], 0, 4), $m);
            $out[] = ['key' => substr($from, 0, 7), 'label' => date('M', strtotime($from)), 'from' => $from, 'to' => date('Y-m-t', strtotime($from))];
        }
        return $out;
    }
    $from = $p['start'];
    while ($from <= $p['end']) {
        $to = min($p['end'], date('Y-m-d', strtotime($from . ' +' . (6 - (int) date('w', strtotime($from))) . ' days')));
        $out[] = ['key' => $from, 'label' => date('j', strtotime($from)) . ($to !== $from ? '-' . date('j', strtotime($to)) : '') . date(' M', strtotime($from)),
            'from' => $from, 'to' => $to];
        $from = date('Y-m-d', strtotime($to . ' +1 day'));
    }
    return $out;
}
