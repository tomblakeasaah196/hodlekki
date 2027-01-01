<?php
// /tests/church_reports/run.php
//
// Church Reports (includes/church_reports/) on in-memory SQLite, with the
// module's tables from the REAL migration and a fake Gemini (no network):
// what is counted and how, periods, typed figures kept apart from the app's
// and surviving a refresh, the version lock, the words, what the AI is told
// (never a name, a phone or money) and which of its answers are refused, the
// markup under a strict CSP, and the PDF when dompdf is installed.
//
//     php tests/church_reports/run.php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}
if (!extension_loaded('pdo_sqlite')) {
    echo "SKIP: pdo_sqlite is not available in this PHP build.\n";
    exit(0);
}
date_default_timezone_set('Africa/Lagos');
$root = dirname(__DIR__, 2);
require_once $root . '/includes/church_reports/bootstrap.php';

use HOD\Mail\Ai\Gemini;

$passed = $failed = 0;
function eq(string $label, mixed $want, mixed $got): void
{
    global $passed, $failed;
    $want === $got ? $passed++ : $failed++;
    echo $want === $got ? "  ok   {$label}\n" : "  FAIL {$label}  (expected " . json_encode($want) . ', got ' . json_encode($got) . ")\n";
}
function ok(string $label, bool $is): void
{
    eq($label, true, $is);
}
function section(string $name): void
{
    echo "\n-- {$name}\n";
}

const TODAY = '2026-12-31';

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
foreach ([
    'users (id INTEGER PRIMARY KEY, first_name TEXT, last_name TEXT, phone TEXT, spiritual_status TEXT, attendance_status TEXT, created_at TEXT)',
    'user_status_history (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, from_status TEXT, to_status TEXT, source TEXT, changed_by INT, changed_at TEXT)',
    'departments (id INTEGER PRIMARY KEY, name TEXT)',
    'user_departments (id INTEGER PRIMARY KEY, user_id INT, department_id INT, role_in_dept TEXT, is_active INT, roster_status TEXT)',
    'embrace_followups (id INTEGER PRIMARY KEY, visitor_id INT, status TEXT, followup_date TEXT)',
    'events (id INTEGER PRIMARY KEY, title TEXT, event_category TEXT, event_date TEXT)',
    'attendance (id INTEGER PRIMARY KEY, event_id INT, user_id INT, status TEXT, attendance_date TEXT, check_in_time TEXT)',
    'checkins (id INTEGER PRIMARY KEY, event_id INT, user_id INT, checkin_date TEXT, phone TEXT, checked_in_at TEXT)',
    'junior_church_services (id INTEGER PRIMARY KEY, service_date TEXT, visitor_count INT)',
    'junior_church_attendance (id INTEGER PRIMARY KEY, service_id INT, child_id INT, status TEXT)',
    'testimonies (id INTEGER PRIMARY KEY, content_text TEXT, status TEXT, privacy_level TEXT, is_selected_for_service INT DEFAULT 0, created_at TEXT)',
] as $t) {
    $pdo->exec('CREATE TABLE ' . $t);
}
$sql = (string) preg_replace('/^\s*--.*$/m', '', (string) file_get_contents($root . '/db/migrations/20261231120000_church_reports.sql'));
$sql = (string) preg_replace(['/id INT NOT NULL AUTO_INCREMENT/', '/,\s*PRIMARY KEY \(id\)/', '/,\s*KEY \w+ \([^)]*\)/', '/UNIQUE KEY \w+/', '/\) ENGINE=[^;]*/'],
    ['id INTEGER PRIMARY KEY AUTOINCREMENT', '', '', 'UNIQUE', ')'], $sql);
eq('not ready before the migration', false, cr_ready($pdo));
$pdo->exec($sql);
eq('ready after it', true, cr_ready($pdo));

$user = static fn (int $id, string $status, string $first = 'Bola', string $last = 'Adeyemi') => $pdo->prepare('INSERT INTO users VALUES (?, ?, ?, ?, ?, NULL, ?)')
    ->execute([$id, $first, $last, '0803555' . $id, $status, '2025-01-01']);
$event = static function (string $day, string $kind = 'Sunday_Service', string $title = 'Service', string $time = '08:00:00') use ($pdo): int {
    $pdo->prepare('INSERT INTO events (title, event_category, event_date) VALUES (?, ?, ?)')->execute([$title, $kind, "$day $time"]);
    return (int) $pdo->lastInsertId();
};
$here = static function (int $event, string $day, array $users) use ($pdo): void {
    foreach ($users as $u) {
        $pdo->prepare("INSERT INTO attendance (event_id, user_id, status, attendance_date, check_in_time) VALUES (?, ?, 'Present', ?, ?)")->execute([$event, $u, $day, "$day 09:00:00"]);
    }
};
foreach (range(1, 10) as $i) {
    $user($i, 'Member', 'Core' . $i, 'Person' . $i);
}
$user(20, '1st_Timer', 'Tunde', 'Bakare');
$user(21, 'Member', 'Ngozi', 'Eze');      // a first timer in November, moved up since
$user(22, 'Visitor', 'Femi', 'Ojo');      // never a first timer
$pdo->exec("INSERT INTO user_status_history (user_id, from_status, to_status, source, changed_at) VALUES (21, '1st_Timer', '2nd_Timer', 'x', '2026-11-22'), (21, '2nd_Timer', 'Member', 'x', '2026-12-20')");

// November: one Sunday. December: 6th (two services, one person at both), 13th, and a Wednesday.
$n = $event('2026-11-15');
$here($n, '2026-11-15', [1, 2, 3, 4, 21]);
$a = $event('2026-12-06');
$b = $event('2026-12-06', 'Sunday_Service', 'Second', '10:30:00');
$here($a, '2026-12-06', [1, 2, 3, 4, 5, 20]);
$here($b, '2026-12-06', [5, 6, 21]);
$c = $event('2026-12-13');
$here($c, '2026-12-13', [1, 2, 3, 20, 22]);
$event('2026-12-20');                      // nobody marked: not recorded, not empty
$w = $event('2026-12-09', 'Midweek_Service');
$here($w, '2026-12-09', [1, 2, 3]);
$pdo->exec("INSERT INTO junior_church_services VALUES (1, '2026-12-06', 2)");
$pdo->exec("INSERT INTO junior_church_attendance (service_id, child_id, status) VALUES (1, 1, 'Present'), (1, 2, 'Present'), (1, 3, 'Absent')");
$e = $event('2026-12-19', 'Special_Program', 'Festival of Carols');
foreach (['0701', '0701', '0702', ''] as $phone) {
    $pdo->prepare('INSERT INTO checkins (event_id, user_id, checkin_date, phone) VALUES (?, NULL, ?, ?)')->execute([$e, '2026-12-19', $phone]);
}
$event('2026-12-12', 'Special_Program', 'Wedding of Tunde and Ada');
$event('2026-12-14', 'Special_Program', 'Send-forth for Ngozi Eze');
$pdo->exec("INSERT INTO embrace_followups VALUES (1, 20, 'Pending', '2026-12-07'), (2, 20, 'Completed', '2026-12-10')");
$pdo->exec("INSERT INTO departments VALUES (1, 'Choir'), (2, 'Media')");
$pdo->exec("INSERT INTO user_departments (user_id, department_id, is_active, roster_status) VALUES (1, 1, 1, 'Active'), (1, 2, 1, 'Active'), (2, 1, 1, 'Active'), (3, 1, 0, 'Active')");
$pdo->exec("INSERT INTO testimonies (content_text, status, privacy_level, created_at) VALUES ('<p>God did it &amp; I am glad</p>', 'Published', 'Public', '2026-12-10'),
    ('Only for the pastor', 'Published', 'Anonymous', '2026-12-10'), ('Not yet', 'Pending', 'Public', '2026-12-10')");

section('periods');
$dec = cr_period('month', '2026-12', TODAY);
$year = cr_period('year', '2026', TODAY);
eq('a month', ['kind' => 'month', 'start' => '2026-12-01', 'end' => '2026-12-31'], $dec);
eq('one that has not started is refused', null, cr_period('month', '2027-01', TODAY));
eq('nonsense is refused', null, cr_period('month', '2026-13', TODAY));
eq('January looks back to December', '2025-12-01', cr_period_before(cr_period('month', '2026-01', TODAY))['start']);
eq('a year has twelve rows', 12, count(cr_buckets($year)));
$weeks = cr_buckets($dec);
eq('December 2026 in weeks, Sunday to Saturday', ['1-5 Dec', '6-12 Dec', '13-19 Dec', '20-26 Dec', '27-31 Dec'], array_column($weeks, 'label'));

$usual = static fn (string $kind, string $day): string => cr_period_usual($kind, $day)['start'];
eq('on 1 January a new report is last year\'s and December\'s', ['2026-01-01', '2026-12-01'], [$usual('year', '2027-01-01'), $usual('month', '2027-01-01')]);
eq('late in the period it is the one we are in', ['2026-01-01', '2026-12-01'], [$usual('year', '2026-12-31'), $usual('month', '2026-12-31')]);
eq('a year with nothing in it yet is not started', 0, cr_start($pdo, cr_period('year', '2027', '2027-01-01'), 1, '2027-01-01')['id']);

section('what is counted');
$f = cr_figures($pdo, $dec, TODAY);
$rows = array_column($f['attendance'], null, 'label');
eq('someone at both services counts once', 8, $rows['6-12 Dec']['main']);
eq('Junior Church: children present and visitors', 4, $rows['6-12 Dec']['junior']);
eq('midweek sits in its own week', 3, $rows['6-12 Dec']['midweek']);
eq('a Sunday nobody was marked on is unknown, not 0', null, $rows['20-26 Dec']['main']);
eq('Junior Church not taken is unknown', null, $rows['13-19 Dec']['junior']);
eq('two services: 1st and 2nd', [6, 3], [$f['services'][1]['one'], $f['services'][1]['two']]);
eq('one service: neither', [null, null], [$f['services'][2]['one'], $f['services'][2]['two']]);
$new = array_column($f['newcomers'], null, 'label');
eq('first timers on their first Sunday; second visits on their second', [1, 1, 0], [$new['6-12 Dec']['first'], $new['6-12 Dec']['second'], $new['6-12 Dec']['third']]);
eq('a visitor who never was a first timer is not one', 0, $new['13-19 Dec']['first']);
eq('of December\'s first timers', [1, 1, 0, 0], array_column($f['journey'], 'people'));
eq('follow-up is the latest one', [1, 0, 0, 0], array_column($f['followup'], 'people'));
eq('events without the services', ['Wedding of Tunde and Ada', 'Send-forth for Ngozi Eze', 'Festival of Carols'], array_column($f['events'], 'title'));
eq('QR guests: by phone, and each one without', 3, $f['events'][2]['people']);
$tot = array_column($f['totals'], null, 'key');
eq('workers once; not the ones relieved', 2, $tot['workers']['now']);
eq('members on record', 11, $tot['members']['now']);
eq('new members in the period', 1, $tot['new_members']['now']);
eq('members at the end of November, before one was moved up', 10, $tot['members']['before']);
eq('only public testimonies are quoted, unsigned', [['text' => 'God did it & I am glad', 'by' => 'A church member']], $f['testimonies']);
eq('without Reach there is no outreach figure', null, $f['outreach'][1]['souls']);
$y = cr_figures($pdo, $year, TODAY);
eq('the year: November and December', [5, 7], [$y['attendance'][10]['main'], $y['attendance'][11]['main']]);
eq('members before the history began are unknown', null, array_column($y['totals'], null, 'key')['members']['before']);
eq('nothing recorded last year is unknown, not 0', null, array_column($y['totals'], null, 'key')['first']['before']);

eq('who is on the register', [11, 0, 1], [$f['people'][0]['people'], $f['people'][1]['people'], $f['people'][3]['people']]);
eq('no ages filled in is unknown', null, $f['ages'][0]['people']);
$user(40, 'Worker', 'Wale', 'Bello');
$user(41, 'Pastor', 'Paul', 'Ade');
$user(42, 'Non_Member', 'Nora', 'Obi');
$all = array_column(cr_figures($pdo, $dec, TODAY)['people'], 'people', 'key');
eq('every worker and pastor is first of all a member', [13, 1, 1], [$all['member'], $all['worker'], $all['pastor']]);
eq('a non-member is not called a visitor', [1, 1], [$all['visitor'], $all['other']]);
$all = cr_figures($pdo, $dec, TODAY);
eq('everybody is added up once', 16, cr_register($all['people']));
ok('…and the words say so', str_contains(cr_app_words('people', cr_effective($all, []), $dec), '16 people are on our register') && str_contains(cr_app_words('people', cr_effective($all, []), $dec), 'The members include 1 worker and 1 pastor.'));
eq('a worker with no department is found', ['more' => 1, 'unplaced' => 1], array_column($all['serving'], 'people', 'key'));

// The ministry year ends, and permissions_daily.php stands every seat down before anybody rolls it over.
$pdo->exec('CREATE TABLE ministry_years (id INTEGER PRIMARY KEY, start_date TEXT, end_date TEXT, is_active INT)');
$pdo->exec("INSERT INTO ministry_years VALUES (1, '2026-01-01', '2026-12-31', 1)");
$pdo->exec('ALTER TABLE user_departments ADD COLUMN ministry_year_id INT');
$pdo->exec('UPDATE user_departments SET ministry_year_id = 1');
$pdo->exec("INSERT INTO user_departments (user_id, department_id, is_active, roster_status, ministry_year_id) VALUES (4, 2, 0, 'Removed', 1)");
eq('while the year runs: the live roster', 2, cr_workers($pdo, '2026-12-31', '2026-12-31')['people']);
$pdo->exec('UPDATE user_departments SET is_active = 0');
$ended = cr_workers($pdo, '2026-12-31', '2027-01-01');
eq('the night after: that year\'s own roster, not nobody', [3, [['name' => 'Choir', 'people' => 3], ['name' => 'Media', 'people' => 1]], 1], [$ended['people'], $ended['departments'], $ended['more']]);
eq('no roster for the new year yet is unknown, not 0', null, cr_workers($pdo, '2027-01-31', '2027-01-31'));
$pdo->exec('UPDATE ministry_years SET is_active = 0');
eq('rolled over: the same', $ended, cr_workers($pdo, '2026-12-31', '2027-01-01'));
eq('last year\'s roster answers for the end of last year', 3, cr_workers($pdo, '2026-12-31', '2027-12-31', true)['people']);
eq('…and not for a month inside it', null, cr_workers($pdo, '2026-11-30', '2027-01-01', true));
$pdo->exec('DELETE FROM ministry_years');
$pdo->exec('DELETE FROM user_departments WHERE user_id = 4');
$pdo->exec('UPDATE user_departments SET is_active = CASE WHEN user_id = 3 THEN 0 ELSE 1 END');
$pdo->exec('DELETE FROM users WHERE id IN (40, 41, 42)');
$user(30, '1st_Timer', 'Late', 'Comer');
$pdo->exec("UPDATE users SET created_at = '2026-12-16' WHERE id = 30");
$g = cr_figures($pdo, $dec, TODAY);
eq('a first timer registered but never clocked in counts, on that day', 1, array_column($g['newcomers'], null, 'label')['13-19 Dec']['first']);
eq('…and not again before their first Sunday', 0, array_sum(array_column(cr_figures($pdo, cr_period('year', '2025', TODAY), TODAY)['newcomers'], 'first')));
eq('…and the register grew by one', 1, array_column($g['growth'], null, 'label')['13-19 Dec']['people']);
$pdo->exec('DELETE FROM users WHERE id = 30');
$pdo->exec("INSERT INTO junior_church_services VALUES (9, '2026-12-27', 6)");
eq('a Sunday only Junior Church was taken on is kept', [null, 6], array_values(array_intersect_key(array_column(cr_figures($pdo, $dec, TODAY)['attendance'], null, 'label')['27-31 Dec'], ['main' => 1, 'junior' => 1])));
$pdo->exec('DELETE FROM junior_church_services WHERE id = 9');

section('Junior Church and the Sunday average');
$sum = cr_summary(cr_effective($f, []));
eq('one class in two Sundays is not added to both', [7, 'main church'], [$sum['sunday']['now'], $sum['sunday']['of']]);
eq('…but the week it was taken has both', [12, 5], [cr_sunday_of($f['attendance'][1]), cr_sunday_of($f['attendance'][2])]);
eq('the reader is told', 'Junior Church was recorded on 1 of 2 Sundays', cr_junior_gap(cr_effective($f, [])));
$pdo->exec("INSERT INTO junior_church_services VALUES (8, '2026-12-13', 2)");
$sum = cr_summary(cr_effective(cr_figures($pdo, $dec, TODAY), []));
eq('taken on both: added', [10, null], [$sum['sunday']['now'], $sum['sunday']['of']]);
$pdo->exec('DELETE FROM junior_church_services WHERE id = 8');
$drift = [['main' => 64, 'junior' => null, 'sundays' => 4, 'exact' => ['main' => [254, 4]]], ['main' => 51, 'junior' => null, 'sundays' => 4, 'exact' => ['main' => [202, 4]]]];
eq('an average is made from the services, not from rounded averages', [57, 58], [cr_weighted($drift, 'main', 'sundays'), (int) round((64 + 51) / 2)]);

$grow = static fn (?int $jan): array => ['growth' => [['key' => '2026-01', 'label' => 'Jan', 'people' => $jan], ['key' => '2026-03', 'label' => 'Mar', 'people' => 114]]];
eq('a register started inside the year says so', ['The register was started in March, so the first names added were people already in church', ''],
    [cr_register_began($grow(null), $year), cr_register_began($grow(3), $year)]);

section('trainings');
$tr = [['title' => 'Bible course', 'kind' => 'Course', 'enrolled' => 5, 'completed' => 3], ['title' => 'Quiz', 'kind' => CR_TEST, 'enrolled' => 37, 'completed' => 16]];
eq('a test is not a course', ['Course' => [1, 5, 3], CR_TEST => [1, 37, 16]], cr_training_kinds($tr));
ok('only a course is still to be completed', str_contains(implode(' ', cr_ahead_points(['trainings' => $tr] + cr_effective($f, []))), '2 places are still to be completed'));

section('typed figures and refresh');
$made = cr_start($pdo, $dec, 1, TODAY);
eq('made once', [true, false], [$made['new'], cr_start($pdo, $dec, 1, TODAY)['new']]);
$r = cr_get($pdo, $made['id']);
eq('typing the app\'s own figure is no edit', [], cr_edits_from($r['figures'], [], ['attendance' => ['2026-12-06' => ['main' => '8']]])['edits']);
$key = $r['figures']['attendance'][1]['key'];
$post = ['attendance' => [$key => ['main' => '1,250', 'junior' => '']], 'events' => [['date' => '2026-12-31', 'title' => 'Crossover', 'type' => 'Service', 'people' => '40']]];
$ed = cr_edits_from($r['figures'], [], $post);
eq('a typed and a cleared cell, and a list of their own', ['main' => 1250, 'junior' => null], $ed['edits']['attendance']['cells'][$key]);
ok('a word in a number is refused', cr_edits_from($r['figures'], [], ['attendance' => [$key => ['main' => 'many']]])['error'] !== null);
ok('a minus is refused', cr_edits_from($r['figures'], [], ['attendance' => [$key => ['main' => '-4']]])['error'] !== null);
ok('an impossible date is refused', cr_edits_from($r['figures'], [], ['events' => [['date' => '2026-02-30', 'title' => 'x']]])['error'] !== null);
ok('saved', cr_write($pdo, $r['id'], 1, 1, ['edits' => $ed['edits']]));
eq('a save from an old version is refused', false, cr_write($pdo, $r['id'], 1, 1, ['edits' => []]));
$r = cr_get($pdo, $r['id']);
$here($c, '2026-12-13', [7, 8]);
ok('refreshed', cr_refresh($pdo, $r, 2, 1, TODAY));
$r = cr_get($pdo, $r['id']);
eq('typed stays, counted moves', [1250, 7], [$r['data']['attendance'][1]['main'], $r['data']['attendance'][2]['main']]);
eq('a list somebody edited is theirs', ['Crossover'], array_column($r['data']['events'], 'title'));
eq('the total follows the typed figure', (int) round((1250 + 7) / 2), cr_summary($r['data'])['main']['now']);

section('words');
foreach (['opening', 'summary', 'people', 'attendance', 'newcomers', 'events', 'workers', 'junior', 'ahead'] as $k) {
    $z = cr_section(['words' => [], 'data' => cr_effective($f, [])] + $r, $k);
    ok('written without anybody asking: ' . $k, $z['on'] && $z['body'] !== '');
}
ok('Looking ahead says who has not come back', str_contains(implode(' ', cr_ahead_points(['journey' => [['key' => 'one', 'people' => 9], ['key' => 'two', 'people' => 4]]] + cr_effective($f, []))), 'the 5 first timers who have not yet come'));
$oldShape = $r;
$oldShape['figures'] = array_diff_key($r['figures'], ['v' => 1, 'people' => 1, 'growth' => 1]);
$oldShape = cr_current($pdo, $oldShape, 1, TODAY);
eq('a report from before is counted again when opened, edits kept', [CR_FIGURES_V, 1250], [$oldShape['figures']['v'], $oldShape['data']['attendance'][1]['main']]);
$r = $oldShape;
$plain = cr_section($r, 'attendance');
eq('the app writes until somebody does', 'app', $plain['src']);
$w = cr_words_from($r, ['title' => 'Our Month', 'to' => 'The Church Headquarters'], ['attendance' => ['on' => '1', 'heading' => 'Attendance', 'body' => $plain['body']],
    'opening' => ['on' => '1', 'heading' => "Pastor's message", 'body' => "Dear all,\n\nThank you."], 'events' => ['on' => '0']]);
eq('only what differs is kept', ['cover' => ['title' => 'Our Month'], 'sections' => ['opening' => ['body' => "Dear all,\n\nThank you.", 'src' => 'hand'], 'events' => ['on' => false]]], $w);

section('the AI');
$_ENV['GEMINI_API_KEY'] = 'test';
$sent = '';
$answer = [];
Gemini::fake(static function (array $q) use (&$sent, &$answer): array {
    $sent = json_encode($q['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return ['status' => 200, 'body' => json_encode(['candidates' => [['content' => ['parts' => [['text' => json_encode($answer)]]]]], 'usageMetadata' => ['totalTokenCount' => 900]])];
});
$fresh = $r;
$fresh['edits'] = [];
$fresh['data'] = cr_effective($r['figures'], []);
$fresh['words'] = $w + [];
unset($fresh['words']['sections']['events']);
$answer = ['summary' => 'We welcomed 1 first timer in December 2026.', 'attendance' => 'Attendance doubled to 9,999.', 'opening' => 'Dear Pastor'];
$x = cr_ai_write($pdo, $fresh, 1);
ok('it wrote', $x['ok']);
eq('words with a figure of its own are not used', ['ai', null], [$x['words']['sections']['summary']['src'], $x['words']['sections']['attendance']['src'] ?? null]);
eq('it writes by itself once', [true, false], [cr_wants_words($pdo, $fresh), cr_wants_words($pdo, ['words' => $x['words']] + $fresh)]);
eq('a Pastor\'s message somebody typed is never touched', 'hand', $x['words']['sections']['opening']['src']);
foreach (['Tunde', 'Ngozi', 'Eze', 'Bakare', 'Core1', '0803555', 'Dear all', 'God did it', 'Choir', 'Wedding'] as $private) {
    ok('never sent: ' . $private, !str_contains($sent, $private));
}
ok('sent: a church event\'s title', str_contains($sent, 'Festival of Carols'));
ok('sent: a family day as just that', str_contains($sent, 'a family celebration'));
eq('no money words anywhere', 0, preg_match('/naira|offering|tithe|₦|NGN/iu', $sent));
eq('metered without its text', ['total_tokens' => 900, 'ok' => 1], $pdo->query('SELECT total_tokens, ok FROM church_report_ai_requests')->fetch());
$answer = ['newcomers' => 'We welcomed 77 people.'];
eq('one section, only a made-up figure: refused', false, cr_ai_write($pdo, $fresh, 1, 'newcomers')['ok']);
$yearly = ['period' => $year, 'data' => cr_effective($y, []), 'words' => []] + $fresh;
ok('in a year, only months are called by a month', in_array('On the register: Members 11, 1st Timers 1, 2nd Timers 0, 3rd Timers 0, Visitors 1, Non-members 0', cr_facts('people', $yearly['data'], $year, []), true));
$told = ['On the register: Members 114, 1st Timers 76, 2nd Timers 26, 3rd Timers 21', 'Already counted in Members: of whom workers 75', 'Added: January 3, February 5', 'Sunday average: January 64, February 51', 'Average Sunday attendance: 65'];
eq('a figure beside the wrong name is caught', ['2nd timers 21', 'workers 76'], cr_wrong_labels('We count Members 114, Workers 76, 1st Timers 76 and 2nd Timers 21.', $told));
eq('the right ones, a month with two figures and other wording pass', [], cr_wrong_labels('Members 114, workers 75, 2nd Timers 26. January 64, January 3. Of 76 1st Timers, 21 stayed; the average Sunday attendance 65.', $told));
$answer = ['people' => 'Our register has 1st Timers 11.'];
eq('…and that section is not used', false, cr_ai_write($pdo, $fresh, 1, 'people')['ok']);
$blank = ['words' => []] + $fresh;
$answer = ['opening' => 'Dear leaders, thank you.'];
eq('it drafts an opening nobody typed', 'ai', cr_ai_write($pdo, $blank, 1, 'opening')['words']['sections']['opening']['src'] ?? null);
$old = $fresh;
$old['words'] = $x['words'];
eq('its words match the figures', [], cr_stale_numbers($old, 'summary'));
$old['words']['sections']['summary']['body'] = 'We welcomed 6 first timers.';
eq('…and are flagged when they no longer do', ['6'], cr_stale_numbers($old, 'summary'));
$pdo->exec('UPDATE church_report_ai_requests SET total_tokens = 200000');
eq('the daily allowance stops it', false, cr_ai_write($pdo, $fresh, 1)['ok']);
unset($_ENV['GEMINI_API_KEY']);
eq('off without a key', false, cr_ai_on($pdo));
Gemini::fake(null);

section('the report');
$r['words'] = $w;
$r['words']['sections']['summary'] = ['body' => '<script>alert(1)</script>', 'src' => 'hand'];
$html = cr_render($r, 'web', '/logo.png');
ok('typed text is escaped', !str_contains($html, '<script') && str_contains($html, '&lt;script&gt;'));
eq('no inline style or handler on the screen (strict CSP)', 0, preg_match('/\s(?:style|on[a-z]+)=/i', $html));
ok('a section switched off is not there', !str_contains($html, 'id="cr-events"'));
libxml_use_internal_errors(true);
(new DOMDocument())->loadHTML('<?xml encoding="utf-8"?>' . $html);
eq('every tag closed', [], array_values(array_map(static fn ($e) => trim($e->message), array_filter(libxml_get_errors(), static fn ($e) => $e->code !== 801))));   // 801: libxml does not know SVG
$empty = $r;
$empty['data'] = cr_effective(cr_figures($pdo, cr_period('year', '2024', TODAY), TODAY), []);
ok('a year with nothing recorded still renders', str_contains(cr_render($empty, 'web', '/l.png'), 'cr-cover'));
if (is_file($root . '/vendor/autoload.php')) {
    $yr = cr_get($pdo, cr_start($pdo, $year, 1, TODAY)['id']);
    $pdf = (string) cr_pdf($yr);
    ok('the PDF is a PDF', str_starts_with($pdf, '%PDF-'));
    ok('the yearly report has at least 4 pages', preg_match_all('~/Type\s*/Page\b(?!s)~', $pdf) >= 4);
} else {
    echo "  --   dompdf is not installed here: the PDF is not checked\n";
}

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
