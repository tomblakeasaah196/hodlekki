<?php
// /tests/embrace_followup_outcome_test.php
//
// Embrace "Log the call" (monitor problem #136, 13 Dec 2026): the live
// embrace_followups.status refused "Unreachable" and "In_Progress" with
// "SQLSTATE[01000]: Warning: 1265 Data truncated for column 'status'".
// Checks the outcome list against the form, the API's check of the posted
// outcome, its recognition of the refusal (the minutes before the migration
// runs), and the migration's shape. On SQLite: a saved outcome reads back.
//
// The migration itself was run on MariaDB 10.11 in strict mode against an
// ENUM('Pending','Completed') column (NULL and NOT NULL, with a NULL row and
// a '' row): both outcomes then save, every value is kept, a re-run and a
// missing table are no-ops.
//
// Run from the repo root:
//     php tests/embrace_followup_outcome_test.php
//
// Exit code 0 = all good, 1 = at least one failure. CLI only.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once __DIR__ . '/../includes/embrace_helpers.php';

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

$root = dirname(__DIR__);

// ---- The form offers exactly the outcomes the API accepts
$page = (string) file_get_contents($root . '/modules/embrace/index.php');
preg_match("/'name' => 'status', 'id' => 'emb-log-status'.*?'options' => \[(.*?)\]\]/s", $page, $m);
preg_match_all("/'([A-Za-z_]+)' =>/", $m[1] ?? '', $opts);
$offered = $opts[1] ?? [];
sort($offered);
$accepted = EMBRACE_LOG_OUTCOMES;
sort($accepted);
ok('the Outcome box offers exactly EMBRACE_LOG_OUTCOMES', $offered === $accepted, implode(',', $offered));
ok('…which include both outcomes the live column refused', in_array('Unreachable', EMBRACE_LOG_OUTCOMES, true) && in_array('In_Progress', EMBRACE_LOG_OUTCOMES, true));
ok('…and every final status', array_diff(EMBRACE_FINAL_FOLLOWUP_STATUSES, EMBRACE_LOG_OUTCOMES) === []);

// ---- The posted outcome
foreach (['Completed', 'Unreachable', 'In_Progress', ' In_Progress '] as $v) {
    ok("outcome '{$v}' is accepted", embrace_log_outcome($v) === trim($v));
}
foreach (['', 'Pending', 'completed', 'In Progress', 'Bogus', null, ['Completed'], 1] as $v) {
    ok('outcome ' . json_encode($v) . ' is refused', embrace_log_outcome($v) === null);
}

// ---- The database refusing the value (before the migration has run)
$truncated = new PDOException("SQLSTATE[01000]: Warning: 1265 Data truncated for column 'status' at row 1");
$truncated->errorInfo = ['01000', 1265, "Data truncated for column 'status' at row 1"];
ok('a 1265 "Data truncated" refusal is recognised', embrace_value_refused($truncated));
ok('…from the message alone too', embrace_value_refused(new PDOException("SQLSTATE[01000]: Warning: 1265 Data truncated for column 'status' at row 1")));
$other = new PDOException("SQLSTATE[42S02]: Base table or view not found: 1146 Table 'x' doesn't exist");
$other->errorInfo = ['42S02', 1146, "Table 'x' doesn't exist"];
ok('any other database error is not (it is still logged)', !embrace_value_refused($other));
ok('…nor an error that is not a database one', !embrace_value_refused(new RuntimeException('1265 Data truncated')));

// ---- The endpoint uses both
$api = (string) file_get_contents($root . '/api/embrace_api.php');
ok('log_followup checks the posted outcome', str_contains($api, "\$status = embrace_log_outcome(\$_POST['status'] ?? 'Completed');"));
ok('…and answers a refused value without logging an error', (bool) preg_match('/if \(embrace_value_refused\(\$e\)\) \{\s*echo json_encode\(\[\'status\' => \'error\'.*?\]\);\s*break;\s*\}\s*throw \$e;/s', $api));

// ---- The migration
$file = $root . '/db/migrations/20261227090000_embrace_followup_status_text.sql';
$sql = (string) @file_get_contents($file);
$all = array_map('basename', glob($root . '/db/migrations/*.sql') ?: []);
sort($all);
ok('the migration exists and sorts after 20261226090000_users_middle_name.sql',
    $sql !== '' && array_search(basename($file), $all, true) > array_search('20261226090000_users_middle_name.sql', $all, true));
ok('…changes only an ENUM or a short text column, else DO 0', str_contains($sql, "data_type = 'enum'") && str_contains($sql, "'DO 0'"));
ok('…to VARCHAR(32), keeping NULL / NOT NULL', str_contains($sql, 'MODIFY status VARCHAR(32)') && str_contains($sql, "IF(MAX(is_nullable) = 'YES', 'NULL', 'NOT NULL')"));
ok('…in plain ;-terminated SQL (no DELIMITER)', !preg_match('/^\s*DELIMITER\b/mi', $sql));

// ---- On SQLite: each outcome saves and reads back as the API writes it
if (extension_loaded('pdo_sqlite')) {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec("CREATE TABLE embrace_followups (id INTEGER PRIMARY KEY, visitor_id INTEGER, status VARCHAR(32) DEFAULT 'Pending',
        followup_notes TEXT, completed_at TEXT, logged_by_user_id INTEGER)");
    $up = $pdo->prepare('UPDATE embrace_followups SET followup_notes = ?, status = ?, completed_at = ?, logged_by_user_id = ? WHERE id = ?');
    foreach (EMBRACE_LOG_OUTCOMES as $i => $outcome) {
        $pdo->prepare('INSERT INTO embrace_followups (id, visitor_id) VALUES (?, ?)')->execute([$i + 1, 100 + $i]);
        $up->execute(['Called.', embrace_log_outcome($outcome), '2026-12-13 09:28:00', 7, $i + 1]);
    }
    $saved = $pdo->query('SELECT status FROM embrace_followups ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    ok('each outcome is saved as given', $saved === EMBRACE_LOG_OUTCOMES, implode(',', $saved));
} else {
    echo "  skip the SQLite round trip: pdo_sqlite is not available\n";
}

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
