<?php
// /tests/junior_church_test.php
//
// Junior Church (owner, 13 Dec 2026): includes/junior_church.php on in-memory
// SQLite, twice: on the tables as they were (before
// 20261228090000_junior_church_class_details.sql runs, as production is for a
// moment after every deploy) and with the new columns and helpers table.
//
//   - the attendance sheet holds every child, also one registered after the
//     class was logged; Clock in records the time and the teacher; Clock out
//     only undoes a clock-in; All present clocks in the rest;
//   - a class's helpers: set exactly, the lead teacher left out, the newly
//     added returned (they are told);
//   - "Send to Embrace": the required fields (first name, last name, phone,
//     where they live, gender; email optional), the duplicate phone check, and
//     the first timer it creates;
//   - a child marked as left: off new sheets and "All present", still on the
//     earlier ones, and back when brought back;
//   - the migrations' shape and the endpoint's permission levels.
//
// Run from the repo root:
//     php tests/junior_church_test.php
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

require_once __DIR__ . '/../includes/junior_church.php';

$passed = 0;
$failed = 0;

function ok(string $label, bool $condition, string $detail = ''): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "  ok   {$label}\n";
    } else {
        $failed++;
        echo "  FAIL {$label}" . ($detail !== '' ? "  ({$detail})" : '') . "\n";
    }
}

/** The tables as production had them before the migration (only what the code reads). */
function jc_test_db(bool $migrated): PDO
{
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, first_name TEXT NOT NULL, last_name TEXT NOT NULL, email TEXT UNIQUE,
        phone TEXT, gender TEXT, physical_address TEXT NOT NULL DEFAULT 'To be updated', spiritual_status TEXT,
        attendance_status TEXT, comments TEXT, qr_code_hash TEXT)");
    $pdo->exec('CREATE TABLE junior_church_roster (id INTEGER PRIMARY KEY, child_first_name TEXT, child_last_name TEXT, picture_path TEXT,
        dob TEXT, parent_id INTEGER, parent2_id INTEGER, medical_notes TEXT)');
    $pdo->exec('CREATE TABLE junior_church_services (id INTEGER PRIMARY KEY, service_date TEXT, teacher_id INTEGER, topic TEXT,
        master_pages_covered TEXT, service_file_path TEXT, media_link TEXT, notes TEXT)');
    $pdo->exec("CREATE TABLE junior_church_attendance (id INTEGER PRIMARY KEY, service_id INTEGER, child_id INTEGER, status TEXT DEFAULT 'Absent')");
    if ($migrated) {
        $pdo->exec('ALTER TABLE junior_church_services ADD COLUMN memory_verse VARCHAR(255) NULL');
        $pdo->exec('ALTER TABLE junior_church_services ADD COLUMN bible_passage VARCHAR(120) NULL');
        $pdo->exec('ALTER TABLE junior_church_services ADD COLUMN parent_note TEXT NULL');
        $pdo->exec('ALTER TABLE junior_church_attendance ADD COLUMN checked_in_at DATETIME NULL');
        $pdo->exec('ALTER TABLE junior_church_attendance ADD COLUMN checked_in_by INT NULL');
        $pdo->exec('CREATE TABLE junior_church_service_helpers (service_id INT NOT NULL, user_id INT NOT NULL, PRIMARY KEY (service_id, user_id))');
    }
    $pdo->exec("INSERT INTO users (id, first_name, last_name, phone) VALUES
        (1, 'Peace', 'Teacher', '0801 000 0001'), (2, 'Lola', 'Helper', '0801 000 0002'), (3, 'Ada', 'Parent', '+234 803 123 4567')");
    $pdo->exec("INSERT INTO junior_church_roster (id, child_first_name, child_last_name, parent_id, medical_notes) VALUES
        (10, 'Blossom', 'Odeh', 3, 'Peanut allergy'), (11, 'Champion', 'Opara', 3, NULL)");
    // The class is logged: the children registered so far go on the sheet, absent.
    $pdo->exec("INSERT INTO junior_church_services (id, service_date, teacher_id, topic) VALUES (100, '2026-12-13', 1, 'Joy To The World')");
    $pdo->exec("INSERT INTO junior_church_attendance (service_id, child_id, status) SELECT 100, id, 'Absent' FROM junior_church_roster");
    // A child registered after the class was logged: not on the sheet's rows.
    $pdo->exec("INSERT INTO junior_church_roster (id, child_first_name, child_last_name, parent_id) VALUES (12, 'Victor', 'Oyebowale', 3)");

    return $pdo;
}

function by_child(array $sheet): array
{
    $out = [];
    foreach ($sheet as $r) {
        $out[(int) $r['child_id']] = $r;
    }
    return $out;
}

// ======================================================= before the migration
echo "Before the migration\n";
$old = jc_test_db(false);
ok('the new details are not ready', !jc_details_ready($old) && !jc_clock_ready($old) && !jc_helpers_ready($old));
ok('…the class query selects NULLs in their place', str_contains(jc_details_sql($old), 'NULL AS memory_verse'));
$row = $old->query('SELECT ' . jc_details_sql($old, 's') . ' FROM junior_church_services s')->fetch();
ok('…and that query runs', $row !== false && array_key_exists('parent_note', $row) && $row['parent_note'] === null);
$sheet = by_child(jc_sheet($old, 100));
ok('the sheet holds every child, the late one too', count($sheet) === 3 && isset($sheet[12]) && $sheet[12]['status'] === 'Absent');
$r = jc_clock_in($old, 100, 12, 1, '2026-12-13 09:41:00');
ok('clocking in the late child works without the new columns', $r['ok'] && !$r['already'] && $r['at'] === null);
ok('…and gives them a row on the sheet', (int) $old->query('SELECT COUNT(*) FROM junior_church_attendance WHERE service_id = 100 AND child_id = 12 AND status = \'Present\'')->fetchColumn() === 1);
ok('clock out works too', jc_clock_out($old, 100, 12) && by_child(jc_sheet($old, 100))[12]['status'] === 'Absent');
ok('helpers are a no-op', jc_set_helpers($old, 100, [2], 1) === [] && jc_helpers_for($old, [100]) === []);

// ======================================================== after the migration
echo "\nAfter the migration\n";
$pdo = jc_test_db(true);
ok('the new details are ready', jc_details_ready($pdo) && jc_clock_ready($pdo) && jc_helpers_ready($pdo));

$r = jc_clock_in($pdo, 100, 10, 1, '2026-12-13 09:41:00');
$sheet = by_child(jc_sheet($pdo, 100));
ok('Clock in records the time and the teacher', $r['at'] === '2026-12-13 09:41:00'
    && $sheet[10]['status'] === 'Present' && $sheet[10]['checked_in_at'] === '2026-12-13 09:41:00' && $sheet[10]['checked_in_by_first'] === 'Peace');
$again = jc_clock_in($pdo, 100, 10, 2, '2026-12-13 09:50:00');
ok('clocking in twice keeps the first time and teacher', $again['already'] && by_child(jc_sheet($pdo, 100))[10]['checked_in_at'] === '2026-12-13 09:41:00'
    && by_child(jc_sheet($pdo, 100))[10]['checked_in_by_first'] === 'Peace');
ok('the medical note and guardian phone come with the row', $sheet[10]['medical_notes'] === 'Peanut allergy' && $sheet[10]['parent_phone'] === '+234 803 123 4567');

ok('Clock out undoes it: absent, time and teacher cleared', jc_clock_out($pdo, 100, 10)
    && by_child(jc_sheet($pdo, 100))[10]['status'] === 'Absent' && by_child(jc_sheet($pdo, 100))[10]['checked_in_at'] === null);
ok('…and a child not clocked in is not "clocked out"', !jc_clock_out($pdo, 100, 11));

jc_clock_in($pdo, 100, 11, 1, '2026-12-13 09:30:00');
$n = jc_clock_in_all($pdo, 100, 2, '2026-12-13 10:00:00');
$sheet = by_child(jc_sheet($pdo, 100));
ok('All present clocks in the rest, the late child included', $n === 2 && $sheet[12]['status'] === 'Present' && $sheet[10]['status'] === 'Present');
ok('…without changing who was already in', $sheet[11]['checked_in_at'] === '2026-12-13 09:30:00' && $sheet[11]['checked_in_by_first'] === 'Peace');
ok('…one row per child', (int) $pdo->query('SELECT COUNT(*) FROM junior_church_attendance WHERE service_id = 100')->fetchColumn() === 3);

// ---- a child marked as left (25 Dec 2026)
$left = jc_test_db(true);
ok('left: before its migration nothing changes and nothing breaks', !jc_left_ready($left) && !jc_set_left($left, 11, '2026-12-20')
    && jc_attending_sql($left, 'jc') === '' && !jc_had_left($left, 11, 100) && count(jc_sheet($left, 100)) === 3);
$left = jc_test_db(true);
$left->exec('ALTER TABLE junior_church_roster ADD COLUMN left_on DATE NULL');
$left->exec("INSERT INTO junior_church_services (id, service_date, teacher_id, topic) VALUES (99, '2026-12-06', 1, 'Before'), (101, '2026-12-20', 1, 'That day'), (102, '2026-12-27', 1, 'After')");
$onSheet = static fn (int $class): array => array_map('intval', array_column(jc_sheet($left, $class), 'child_id'));
jc_clock_in($left, 100, 11, 1, '2026-12-13 09:30:00');
jc_clock_in($left, 101, 11, 1, '2026-12-20 09:30:00');
$before = jc_day_counts($left, ['2026-12-13', '2026-12-20']);
ok('marking a child as left on the 20th', jc_set_left($left, 11, '2026-12-20') && jc_attending_sql($left, 'jc') === ' AND jc.left_on IS NULL');
ok('…earlier classes still list them, clocked in or not', $onSheet(100) === [10, 11, 12] && $onSheet(99) === [10, 11, 12]);
ok('…a class on or after that day does not', $onSheet(102) === [10, 12]);
ok('…unless they were clocked in there, so the list matches its count', $onSheet(101) === [10, 11, 12]);
ok('…past figures do not move', jc_day_counts($left, ['2026-12-13', '2026-12-20']) === $before && $before['2026-12-20']['children'] === 1);
ok('All present leaves them out', jc_clock_in_all($left, 102, 1, '2026-12-27 10:00:00') === 2 && jc_day_counts($left, ['2026-12-27'])['2026-12-27']['children'] === 2);
ok('a sheet opened before they were marked cannot clock them in', jc_had_left($left, 11, 102) && !jc_had_left($left, 11, 100) && !jc_had_left($left, 10, 102));
jc_start_sheet($left, 103, '2027-01-03');
jc_start_sheet($left, 98, '2026-11-29');
$rows = static fn (int $class): array => array_map('intval', $left->query("SELECT child_id FROM junior_church_attendance WHERE service_id = {$class} ORDER BY child_id")->fetchAll(PDO::FETCH_COLUMN));
ok('a new class starts without them; one logged late for an earlier day keeps them', $rows(103) === [10, 12] && $rows(98) === [10, 11, 12]);
ok('brought back: on the sheet again', jc_set_left($left, 11, null) && in_array(11, $onSheet(102), true) && !jc_had_left($left, 11, 102));

// ---- helpers
$added = jc_set_helpers($pdo, 100, [2, 1, 2, 0], 1);
ok('helpers: the lead teacher and repeats left out; the new one returned', $added === [2]);
ok('…read back with names', (jc_helpers_for($pdo, [100])[100][0]['first_name'] ?? '') === 'Lola');
ok('…saving the same set again tells nobody', jc_set_helpers($pdo, 100, [2], 1) === []);
ok('…and an empty set removes them', jc_set_helpers($pdo, 100, [], 1) === [] && jc_helpers_for($pdo, [100]) === []);

// ---- the class text fields
ok('text: trimmed, cut, empty is null', jc_text('  Psalm 23:1 ', 255) === 'Psalm 23:1' && jc_text('   ', 10) === null
    && jc_text(str_repeat('a', 300), 255) === str_repeat('a', 255) && jc_text(['x'], 5) === null);

// ======================================================= Send to Embrace
echo "\nSend to Embrace\n";
$good = ['first_name' => ' Ngozi ', 'last_name' => 'Eze', 'phone' => '0803 765 4321', 'physical_address' => 'Lekki Phase 1', 'gender' => 'Female', 'email' => ''];
$c = jc_guardian_check($good);
ok('the five required fields pass, email may be empty', $c['ok'] && $c['fields']['first_name'] === 'Ngozi' && $c['fields']['email'] === null);
foreach (['first_name', 'last_name', 'phone', 'physical_address', 'gender'] as $f) {
    $bad = jc_guardian_check([$f => ''] + $good);
    ok("{$f} is required", !$bad['ok'] && $bad['field'] === $f);
}
ok('a phone of 8 digits is refused', jc_guardian_check(['phone' => '0803 1234'] + $good)['field'] === 'phone');
ok('a phone with letters is refused', jc_guardian_check(['phone' => '0803 ABC 4321'] + $good)['field'] === 'phone');
ok('gender must be Male or Female', jc_guardian_check(['gender' => 'Other'] + $good)['field'] === 'gender');
ok('a bad email is refused', jc_guardian_check(['email' => 'not-an-email'] + $good)['field'] === 'email');
ok('a church email is refused', jc_guardian_check(['email' => 'ngozi@hodlekki.org'] + $good)['field'] === 'email');
ok('a personal email is kept, lower-case', jc_guardian_check(['email' => 'Ngozi@Example.com'] + $good)['fields']['email'] === 'ngozi@example.com');
ok('a 51-character name is refused', jc_guardian_check(['last_name' => str_repeat('e', 51)] + $good)['field'] === 'last_name');

ok('duplicate phone: the same number in another format is found', (int) (jc_member_by_phone($pdo, '08031234567')['id'] ?? 0) === 3
    && (int) (jc_member_by_phone($pdo, '2348031234567')['id'] ?? 0) === 3);
ok('…a new number is not', jc_member_by_phone($pdo, '0803 765 4321') === null);

$newId = jc_guardian_create($pdo, $c['fields']);
$u = $pdo->query("SELECT * FROM users WHERE id = {$newId}")->fetch();
ok('the guardian is created as a first timer in the Embrace queue', $u['spiritual_status'] === '1st_Timer' && $u['attendance_status'] === 'New');
ok('…with the fields given', $u['first_name'] === 'Ngozi' && $u['last_name'] === 'Eze' && $u['gender'] === 'Female'
    && $u['physical_address'] === 'Lekki Phase 1' && $u['phone'] === '0803 765 4321');
ok('…no email stored when none was given', $u['email'] === null);
ok('…a note that Junior Church added them, and a QR hash', str_contains((string) $u['comments'], 'Junior Church') && strlen((string) $u['qr_code_hash']) === 64);
ok('…and the same phone is now found', (int) (jc_member_by_phone($pdo, '+234 803 765 4321')['id'] ?? 0) === $newId);

// ======================================================= files
echo "\nFiles\n";
$root = dirname(__DIR__);
$mig = (string) @file_get_contents($root . '/db/migrations/20261228090000_junior_church_class_details.sql');
$all = array_map('basename', glob($root . '/db/migrations/*.sql') ?: []);
sort($all);
ok('the migration exists and sorts after 20261227090000', $mig !== ''
    && array_search('20261228090000_junior_church_class_details.sql', $all, true) > array_search('20261227090000_embrace_followup_status_text.sql', $all, true));
foreach (['memory_verse', 'bible_passage', 'parent_note', 'checked_in_at', 'checked_in_by'] as $col) {
    ok("…adds {$col} only when missing", substr_count($mig, "column_name = '{$col}') = 0") === 1);
}
ok('…creates the helpers table if not there', str_contains($mig, 'CREATE TABLE IF NOT EXISTS junior_church_service_helpers'));
ok('…plain ;-terminated SQL (no DELIMITER)', !preg_match('/^\s*DELIMITER\b/mi', $mig));

$leftMig = (string) @file_get_contents($root . '/db/migrations/20261230090000_junior_church_child_left.sql');
ok('left_on is added only when missing, plain SQL', substr_count($leftMig, "column_name = 'left_on') = 0") === 1 && !preg_match('/^\s*DELIMITER\b/mi', $leftMig));
ok("Charis' two birthday lists leave out the children who have left", substr_count((string) file_get_contents($root . '/api/charis_api.php'), "jc_attending_sql(\$pdo, 'jc')") === 2);

$api = (string) file_get_contents($root . '/api/junior_church_api.php');
foreach (['update_service', 'clock_in', 'clock_out', 'set_left', 'send_guardian'] as $a) {
    ok("the endpoint needs Edit for {$a}", (bool) preg_match("/'{$a}' => 'edit'/", $api));
}
$page = (string) file_get_contents($root . '/modules/junior_church/index.php');
foreach (['first_name', 'last_name', 'phone', 'gender', 'physical_address'] as $f) {
    ok("the guardian form marks {$f} required", (bool) preg_match("/'name' => '{$f}', 'id' => 'jc-g-[a-z]+',[^\\n]*'required' => true/", $page));
}
ok('…and email optional', (bool) preg_match("/'name' => 'email', 'id' => 'jc-g-email',[^\\n]*'optional' => true/", $page));

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
