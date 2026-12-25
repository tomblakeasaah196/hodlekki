<?php
// /tests/church_attendance_test.php
//
// Consolidated attendance (owner, 25 Dec 2026): main church + Junior Church.
// The real functions on in-memory SQLite:
//
//   - includes/junior_church.php   a day's figures, the visitor count, the
//     Sunday reminder (09:00, and 12:00 only while nothing is recorded);
//   - includes/church_attendance.php   which service carries a day's children,
//     and when a comparison must fall back to main church alone;
//   - includes/event_analytics_helpers.php and includes/dashboard_metrics.php,
//     which must show the same total for the same Sunday.
//
// Run from the repo root:
//     php tests/church_attendance_test.php
//
// Exit code 0 = all good, 1 = at least one failure. CLI only.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

if (!extension_loaded('pdo_sqlite')) {
    echo "SKIP: pdo_sqlite is not available in this PHP build.\n";
    exit(0);
}

date_default_timezone_set('Africa/Lagos');

require_once __DIR__ . '/../includes/event_analytics_helpers.php';
require_once __DIR__ . '/../includes/dashboard_metrics.php';
require_once __DIR__ . '/permissions/install.php';

$passed = 0;
$failed = 0;

function same(string $label, $expected, $actual): void
{
    global $passed, $failed;
    if ($expected === $actual) {
        $passed++;
        echo "  ok   {$label}\n";
    } else {
        $failed++;
        echo "  FAIL {$label}  (expected " . json_encode($expected) . ', got ' . json_encode($actual) . ")\n";
    }
}

/** $visitors: the 20261229090000 migration has run. */
function ca_db(bool $junior = true, bool $visitors = true): PDO
{
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, first_name TEXT, last_name TEXT, gender TEXT, spiritual_status TEXT, phone TEXT, region_id INTEGER)');
    $pdo->exec('CREATE TABLE regions (id INTEGER PRIMARY KEY, name TEXT)');
    $pdo->exec('CREATE TABLE events (id INTEGER PRIMARY KEY, title TEXT, event_category TEXT, event_date TEXT)');
    $pdo->exec('CREATE TABLE attendance (id INTEGER PRIMARY KEY, event_id INTEGER, user_id INTEGER, status TEXT, attendance_date TEXT, check_in_time TEXT)');
    $pdo->exec('CREATE TABLE checkins (id INTEGER PRIMARY KEY, event_id INTEGER, user_id INTEGER, checkin_date TEXT, phone TEXT, checked_in_at TEXT)');
    $pdo->exec('CREATE TABLE system_notifications (id INTEGER PRIMARY KEY, user_id INTEGER, title TEXT, message TEXT, link_url TEXT)');
    if ($junior) {
        $pdo->exec('CREATE TABLE junior_church_services (id INTEGER PRIMARY KEY, service_date TEXT, teacher_id INTEGER, topic TEXT'
            . ($visitors ? ', visitor_count INTEGER NULL' : '') . ')');
        $pdo->exec("CREATE TABLE junior_church_attendance (id INTEGER PRIMARY KEY, service_id INTEGER, child_id INTEGER, status TEXT DEFAULT 'Absent')");
        if ($visitors) {
            $pdo->exec('CREATE TABLE junior_church_reminders (remind_on TEXT NOT NULL, kind TEXT NOT NULL, people INTEGER, sent_at TEXT, PRIMARY KEY (remind_on, kind))');
        }
    }
    foreach (range(1, 9) as $id) {
        $pdo->exec("INSERT INTO users (id, first_name, last_name, gender, spiritual_status) VALUES ({$id}, 'User{$id}', 'Test', 'Female', 'Member')");
    }
    return $pdo;
}

function ca_event(PDO $pdo, string $at, string $category = 'Sunday_Service'): int
{
    $pdo->prepare('INSERT INTO events (title, event_category, event_date) VALUES (?, ?, ?)')->execute(['Service', $category, $at]);
    return (int) $pdo->lastInsertId();
}

/** Marks users 1..$n present in main church. */
function ca_main(PDO $pdo, int $event, string $date, int $n): void
{
    for ($u = 1; $u <= $n; $u++) {
        $pdo->prepare("INSERT INTO attendance (event_id, user_id, status, attendance_date, check_in_time) VALUES (?, ?, 'Present', ?, ?)")
            ->execute([$event, $u, $date, $date . ' 09:40:00']);
    }
}

/** A class with these children present, one absent, and a visitor count (null = not entered). */
function ca_class(PDO $pdo, string $date, array $children, ?int $visitors = null): int
{
    $pdo->prepare("INSERT INTO junior_church_services (service_date, teacher_id, topic) VALUES (?, 1, 'Lesson')")->execute([$date]);
    $id = (int) $pdo->lastInsertId();
    $ins = $pdo->prepare('INSERT INTO junior_church_attendance (service_id, child_id, status) VALUES (?, ?, ?)');
    foreach ($children as $c) {
        $ins->execute([$id, $c, 'Present']);
    }
    $ins->execute([$id, 999, 'Absent']);
    if ($visitors !== null) {
        jc_set_visitors($pdo, $id, $visitors);
    }
    return $id;
}

function lagos(string $at): DateTimeImmutable
{
    return new DateTimeImmutable($at, new DateTimeZone('Africa/Lagos'));
}

// ---------------------------------------------------------------------------
echo "A day's Junior Church figures\n";
// ---------------------------------------------------------------------------
$pdo = ca_db();
ca_class($pdo, '2026-12-06', [1, 2, 3], 2);
ca_class($pdo, '2026-12-06', [3, 4]);            // a second class: child 3 was in both
ca_class($pdo, '2026-12-13', []);                // logged, never marked
ca_class($pdo, '2026-12-20', [], 0);             // counted: nobody came
$d = jc_day_counts($pdo, ['2026-12-06', '2026-12-13', '2026-12-20', '2026-12-27', 'nonsense']);
same('two classes: each child once, visitors added', ['state' => 'taken', 'children' => 4, 'visitors' => 2, 'total' => 6], $d['2026-12-06']);
same('logged but never marked is "not taken", not zero', 'not_taken', $d['2026-12-13']['state']);
same('a visitor count of 0 is an answer: taken, zero', ['state' => 'taken', 'children' => 0, 'visitors' => 0, 'total' => 0], $d['2026-12-20']);
same('no class logged', JC_DAY_NONE, $d['2026-12-27']);
same('anything but a date is left out', 4, count($d));
same('no dates, no query', [], jc_day_counts($pdo, []));

$noTables = ca_db(false);
same('no Junior Church tables: every day is "none"', ['2026-12-06' => JC_DAY_NONE], jc_day_counts($noTables, ['2026-12-06']));
$old = ca_db(true, false);
$oldClass = ca_class($old, '2026-12-06', [1, 2]);
ca_class($old, '2026-12-13', []);
same('before the migration: children count, without visitors', [2, 'not_taken'],
    [jc_day_counts($old, ['2026-12-06'])['2026-12-06']['total'], jc_day_counts($old, ['2026-12-13'])['2026-12-13']['state']]);
same('…and a visitor count is refused, not lost silently', false, jc_set_visitors($old, $oldClass, 3));

same('visitor count typed: empty, zero, a number', [null, 0, 12, 12], [jc_visitor_count(''), jc_visitor_count('0'), jc_visitor_count(' 12 '), jc_visitor_count(12)]);
same('…refused: negative, decimal, text, too many, a list', [false, false, false, false, false],
    [jc_visitor_count('-1'), jc_visitor_count('2.5'), jc_visitor_count('four'), jc_visitor_count('501'), jc_visitor_count(['3'])]);

// ---------------------------------------------------------------------------
echo "Which service carries the children\n";
// ---------------------------------------------------------------------------
$pdo = ca_db();
$a = ca_event($pdo, '2026-12-06 09:30:00');
ca_class($pdo, '2026-12-06', [1, 2, 3]);
same('one service: it does', 3, church_junior_for_events($pdo, [$a])[$a]['total']);

$first = ca_event($pdo, '2026-12-13 07:30:00');
$second = ca_event($pdo, '2026-12-13 10:00:00');
ca_class($pdo, '2026-12-13', [1, 2]);
$both = church_junior_for_events($pdo, [$first, $second]);
same('two services, nobody marked yet: the earlier, once', [2, 0], [$both[$first]['total'], $both[$second]['total']]);
ca_main($pdo, $second, '2026-12-13', 4);
$both = church_junior_for_events($pdo, [$first, $second]);
same('…a duplicate nobody was marked at does not take them', [0, 2], [$both[$first]['total'], $both[$second]['total']]);
same('…whichever event is asked for', [0, 2],
    [church_junior_for_events($pdo, [$first])[$first]['total'], church_junior_for_events($pdo, [$second])[$second]['total']]);

$thu = ca_event($pdo, '2026-12-17 18:30:00', 'Midweek_Service');
$conf = ca_event($pdo, '2026-12-19 10:00:00', 'Conference');
ca_class($pdo, '2026-12-17', [1]);
ca_class($pdo, '2026-12-19', [1]);
$j = church_junior_for_events($pdo, [$thu, $conf]);
same('a class on a midweek service day joins it', 1, $j[$thu]['total']);
same('another kind of event never gets children', 'none', $j[$conf]['state']);
same('service days: Sunday and Midweek only', ['2026-12-06', '2026-12-17'], church_service_days($pdo, ['2026-12-06', '2026-12-17', '2026-12-19', '2026-12-18']));

// ---------------------------------------------------------------------------
echo "What a comparison is made on\n";
// ---------------------------------------------------------------------------
$row = static fn (int $church, string $state, int $junior = 0): array => ['church' => $church, 'total' => $church + $junior, 'junior_state' => $state];
same('both taken: the combined total', 'total', church_compare_on([$row(200, 'taken', 50), $row(210, 'taken', 40)]));
same('neither taken: the total is main church anyway', 'total', church_compare_on([$row(200, 'none'), $row(210, 'not_taken')]));
same('one missing: main church alone', 'church', church_compare_on([$row(200, 'taken', 50), $row(210, 'not_taken')]));
$c = ea_compare([$row(200, 'taken', 50)], [$row(210, 'not_taken')]);
same('a forgotten class is +5%, not −16%', [5.0, 200, 'church'], [$c['pct'], (int) $c['from'], $c['on']]);
$c = ea_compare([$row(200, 'taken', 50)], [$row(220, 'taken', 55)]);
same('taken on both sides: +10% on the total', [10.0, 250, 'total'], [$c['pct'], (int) $c['from'], $c['on']]);
same('nothing to compare with', null, ea_compare([], [$row(200, 'taken', 50)])['pct']);

// ---------------------------------------------------------------------------
echo "Dashboard and Analytics show the same Sunday\n";
// ---------------------------------------------------------------------------
$pdo = ca_db();
$s1 = ca_event($pdo, '2026-12-06 09:30:00');
$s2 = ca_event($pdo, '2026-12-13 09:30:00');
$s3 = ca_event($pdo, '2026-12-20 09:30:00');
ca_main($pdo, $s1, '2026-12-06', 5);
ca_main($pdo, $s2, '2026-12-13', 6);
ca_main($pdo, $s3, '2026-12-20', 7);
// (No walk-ins here: Analytics finds the checkins table through information_schema, which SQLite has not got.)
ca_class($pdo, '2026-12-06', [1, 2, 3], 1);
ca_class($pdo, '2026-12-13', [1, 2], 2);
ca_class($pdo, '2026-12-20', []);

$stats = ea_bulk_attendance_stats($pdo, [$s1, $s2, $s3])['per_event'];
$counts = dash_sunday_counts($pdo, ['2026-12-06', '2026-12-13', '2026-12-20']);
same('Analytics: total = main church + Junior Church', [[9, 5, 4], [10, 6, 4], [7, 7, 0]],
    array_map(static fn (int $e): array => [$stats[$e]['total'], $stats[$e]['church'], $stats[$e]['junior']['total']], [$s1, $s2, $s3]));
same('Dashboard: the same', [[9, 5, 4], [10, 6, 4], [7, 7, 0]],
    array_map(static fn (string $day): array => [$counts[$day]['total'], $counts[$day]['church'], $counts[$day]['junior']], array_keys($counts)));
same('"Who attended" adds up to the total', $stats[$s2]['total'], array_sum($stats[$s2]['status']));
same('gender stays main church', $stats[$s2]['church'], $stats[$s2]['male'] + $stats[$s2]['female'] + $stats[$s2]['unknown_gender']);

$dash = dash_sunday($pdo, '2026-12-15');
same('the card on Tuesday 15th: 10, +1 on the total', [10, 1, 'total'], [$dash['total'], $dash['change'], $dash['change_on']]);
same('…"6 main · 4 junior"', '6 main · 4 junior', dash_sunday_split($dash));
same('…"2 registered, 2 visiting"', '2 registered, 2 visiting', dash_junior_hint($dash));
$dash = dash_sunday($pdo, '2026-12-22');
same('attendance forgotten on the 20th: +1 on main church, not −3', [7, 1, 'church'], [$dash['total'], $dash['change'], $dash['change_on']]);
same('…and the card says so', 'Junior Church not taken', dash_sunday_split($dash));
same('during the service it is "not taken yet"', 'Junior Church not taken yet', dash_sunday_split(dash_sunday($pdo, '2026-12-20')));
same('no class that day', 'Main church only', dash_sunday_split(['junior_state' => 'none']));

// ---------------------------------------------------------------------------
echo "The Sunday reminder\n";
// ---------------------------------------------------------------------------
same('when: Sunday 09:00 to noon, then noon to 15:00, Lagos time', [null, 'morning', 'morning', 'noon', 'noon', null],
    array_map(static fn (string $t): ?string => jc_reminder_due(lagos("2026-12-27 $t")), ['08:59', '09:00', '11:55', '12:00', '14:55', '15:00']));
same('never on another day', [null, null], [jc_reminder_due(lagos('2026-12-26 09:00')), jc_reminder_due(lagos('2026-12-24 12:00'))]);

$pdo = ca_db();
$team = ['team' => [3, 4, 4, 5]];
$bells = static fn (PDO $p): int => (int) $p->query('SELECT COUNT(*) FROM system_notifications')->fetchColumn();
$dry = jc_reminders_run($pdo, $team + ['now' => lagos('2026-12-27 09:00'), 'dry_run' => true]);
same('a dry run says who and writes nothing', [3, 0], [$dry['sent'], $bells($pdo)]);
$r = jc_reminders_run($pdo, $team + ['now' => lagos('2026-12-27 09:00')]);
same('09:00: everyone on the team, once each', ['morning', 3, 3], [$r['kind'], $r['sent'], $bells($pdo)]);
$bell = $pdo->query('SELECT * FROM system_notifications ORDER BY id LIMIT 1')->fetch();
same('…it opens the classes; with none logged it says to log one', ['/modules/junior_church/#tab=services', "Log today's class, then clock the children in as they arrive."], [$bell['link_url'], $bell['message']]);
same('five minutes later: nothing more', ['already sent', 3], [jc_reminders_run($pdo, $team + ['now' => lagos('2026-12-27 09:05')])['reason'], $bells($pdo)]);

$class = ca_class($pdo, '2026-12-27', []);
$r = jc_reminders_run($pdo, $team + ['now' => lagos('2026-12-27 12:00')]);
same('noon, class logged, nobody clocked in: reminded again', ['noon', 3, 6], [$r['kind'], $r['sent'], $bells($pdo)]);
same('…"Attendance not taken yet"', ['Attendance not taken yet', 'Clock in the children who came today.'],
    array_values($pdo->query('SELECT title, message FROM system_notifications ORDER BY id DESC LIMIT 1')->fetch()));

$pdo = ca_db();
ca_class($pdo, '2026-12-27', [1]);
same('noon with a child clocked in: no reminder', ['attendance is taken', 0], [jc_reminders_run($pdo, $team + ['now' => lagos('2026-12-27 12:00')])['reason'], $bells($pdo)]);
$pdo = ca_db();
ca_class($pdo, '2026-12-27', [], 0);
same('noon with "0 visitors" entered: somebody looked, no reminder', 'attendance is taken', jc_reminders_run($pdo, $team + ['now' => lagos('2026-12-27 12:00')])['reason']);
$pdo = ca_db();
ca_class($pdo, '2026-12-27', [], 4);
same('noon with visitors counted but no child clocked in: half done, so reminded', ['noon', 3],
    array_values(array_intersect_key(jc_reminders_run($pdo, $team + ['now' => lagos('2026-12-27 12:00')]), ['kind' => 1, 'sent' => 1])));
same('a server clock in UTC still means Lagos', 'morning', jc_reminders_run(ca_db(), $team + ['now' => new DateTimeImmutable('2026-12-27 08:00', new DateTimeZone('UTC'))])['kind']);

$pdo = ca_db();

// Who hears it, on the real permission tables. IDI (department 1) owns the Junior Church module as well.
$pdo = ca_db();
$pdo->exec('CREATE TABLE roles (id INTEGER PRIMARY KEY, role_name TEXT)');
$pdo->exec('CREATE TABLE user_roles (user_id INTEGER, role_id INTEGER)');
$pdo->exec('CREATE TABLE departments (id INTEGER PRIMARY KEY, name TEXT)');
$pdo->exec('CREATE TABLE user_departments (id INTEGER PRIMARY KEY, user_id INTEGER, department_id INTEGER, is_active INTEGER, role_in_dept TEXT)');
$pdo->exec("INSERT INTO departments VALUES (1, 'IDI'), (2, 'Embrace'), (11, 'Junior Church')");
$pdo->exec("INSERT INTO user_departments (user_id, department_id, is_active, role_in_dept)
            VALUES (1, 1, 1, 'HOD'), (2, 11, 1, 'HOD'), (3, 11, 1, 'Worker'), (4, 11, 0, 'Worker'), (5, 2, 1, 'Member'), (6, 11, 1, 'Member'), (6, 1, 1, 'Member')");
perm_test_install($pdo);
same('the module team includes IDI', [1, 2, 3, 6], perm_module_team($pdo, 'junior_church'));
same('…the reminder goes to Junior Church only: every live seat, nobody who left', [2, 3, 6], jc_reminder_team($pdo));
same('…and that is who gets the bell', [2, 3, 6], jc_reminders_run($pdo, ['now' => lagos('2026-12-27 09:00')])['sent'] === 3
    ? array_map('intval', $pdo->query('SELECT user_id FROM system_notifications ORDER BY user_id')->fetchAll(PDO::FETCH_COLUMN)) : null);
perm_use_pdo(null);

$pdo = ca_db();
same('nobody on the team: not marked as sent', ['nobody on the team', 0],
    [jc_reminders_run($pdo, ['team' => [], 'now' => lagos('2026-12-27 09:00')])['reason'], (int) $pdo->query('SELECT COUNT(*) FROM junior_church_reminders')->fetchColumn()]);
same('before the migration: nothing goes, nothing breaks', ['migration pending', 0],
    [jc_reminders_run($old, $team + ['now' => lagos('2026-12-27 09:00')])['reason'], $bells($old)]);

$pdo = ca_db();
$pdo->exec('DROP TABLE system_notifications');
$threw = false;
try {
    jc_reminders_run($pdo, $team + ['now' => lagos('2026-12-27 09:00')]);
} catch (Throwable $e) {
    $threw = true;
}
same('a failure half-way leaves no claim, so the next run tries again', [true, 0, false],
    [$threw, (int) $pdo->query('SELECT COUNT(*) FROM junior_church_reminders')->fetchColumn(), $pdo->inTransaction()]);

// ---------------------------------------------------------------------------
echo "Files\n";
// ---------------------------------------------------------------------------
$root = dirname(__DIR__);
$mig = (string) @file_get_contents($root . '/db/migrations/20261229090000_junior_church_visitors_reminders.sql');
same('the migration adds visitor_count only when missing', 1, substr_count($mig, "column_name = 'visitor_count') = 0"));
same('…and has no DELIMITER block', 0, preg_match('/^\s*DELIMITER\b/mi', $mig));
$api = (string) file_get_contents($root . '/api/junior_church_api.php');
same('the visitor count needs Edit', 1, preg_match("/'set_visitors' => 'edit'/", $api));
same('the reminder runs on the 5-minute cron', 1, substr_count((string) file_get_contents($root . '/cron/automation_tick.php'), 'jc_reminders_run($pdo'));
$leaks = [];
foreach (['api/event_analytics_api.php', 'api/events_api.php', 'api/dashboard_api.php', 'includes/church_attendance.php', 'includes/event_analytics_helpers.php', 'includes/dashboard_metrics.php'] as $f) {
    if (preg_match('/junior_church_roster|child_first_name|jc_sheet\(/', (string) file_get_contents($root . '/' . $f))) {
        $leaks[] = $f;
    }
}
same("children's names never reach Events or the dashboard", [], $leaks);

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
