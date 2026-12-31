<?php
// /api/church_reports_api.php
//
// Church Reports (modules/church_reports/): create, save, refresh, write (AI),
// delete. POST only, CSRF token, the 'church_reports' row of the permission
// matrix. Every change to a report names the version it was made from; a
// report somebody else saved meanwhile is never overwritten.

require_once '../includes/db.php';
require_once '../includes/church_reports/bootstrap.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');

if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'code' => 'SIGNED_OUT', 'message' => 'Please sign in again.']);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Use POST.']);
    exit;
}
$action = (string) ($_POST['action'] ?? '');
$level = ['create' => 'create', 'save' => 'edit', 'refresh' => 'edit', 'write' => 'edit', 'delete' => 'delete'][$action] ?? null;
api_require_can('church_reports', $level ?? 'view', 'church');
csrf_require();

$fail = static function (string $message, int $status = 200, array $more = []): never {
    http_response_code($status);
    echo json_encode(['status' => 'error', 'message' => $message] + $more);
    exit;
};
if ($level === null) {
    $fail('Unknown action.', 400);
}
if (!cr_ready($pdo)) {
    $fail('Church Reports opens after the next update.');
}
$me = (int) $_SESSION['user_id'];
$today = date('Y-m-d');
session_write_close();   // counting a year and the AI take seconds; other pages must not wait
@set_time_limit(120);

try {
    if ($action === 'create') {
        $kind = (string) ($_POST['kind'] ?? '');
        $value = (string) ($_POST['year'] ?? '') . ($kind === 'month' ? '-' . (string) ($_POST['month'] ?? '') : '');
        $period = cr_period($kind, $value, $today);
        if ($period === null) {
            $fail('Choose a period that has started.', 200, ['field' => $kind === 'month' ? 'month' : 'year']);
        }
        $made = cr_start($pdo, $period, $me, $today);
        if ($made['id'] === 0) {
            $fail('Nothing is recorded for ' . cr_period_label($period) . ' yet. Choose ' . cr_period_label(cr_period_before($period)) . '.', 200, ['field' => $kind === 'month' ? 'month' : 'year']);
        }
        echo json_encode(['status' => 'success', 'data' => $made]);
        exit;
    }

    $report = cr_get($pdo, (int) ($_POST['id'] ?? 0));
    if ($report === null) {
        $fail('That report no longer exists.');
    }
    if ($action === 'delete') {
        $pdo->prepare('DELETE FROM church_reports WHERE id = ?')->execute([$report['id']]);
        echo json_encode(['status' => 'success', 'message' => 'Report deleted.']);
        exit;
    }

    $version = (int) ($_POST['version'] ?? 0);
    $conflict = 'Someone else changed this report. Reload to see it.';
    if ($version !== $report['version']) {
        $fail($conflict, 200, ['code' => 'CONFLICT']);
    }
    $message = 'Report saved.';
    if ($action === 'save') {
        $in = json_decode((string) ($_POST['payload'] ?? ''), true);
        if (!is_array($in)) {
            $fail('The worksheet did not arrive. Try again.');
        }
        $e = cr_edits_from($report['figures'], $report['edits'], is_array($in['figures'] ?? null) ? $in['figures'] : []);
        if ($e['error'] !== null) {
            $fail($e['error']);
        }
        // Words are compared with what the page showed, so before the new figures go in.
        $words = cr_words_from($report, is_array($in['cover'] ?? null) ? $in['cover'] : [], is_array($in['sections'] ?? null) ? $in['sections'] : []);
        $ok = cr_write($pdo, $report['id'], $version, $me, ['edits' => $e['edits'], 'words' => $words]);
    } elseif ($action === 'refresh') {
        $ok = cr_refresh($pdo, $report, $version, $me, $today);
        $message = 'Figures refreshed.';
    } else {
        $only = trim((string) ($_POST['only'] ?? ''));
        $r = cr_ai_write($pdo, $report, $me, $only !== '' ? $only : null);
        if (!$r['ok']) {
            $fail($r['error']);
        }
        $ok = cr_write($pdo, $report['id'], $version, $me, ['words' => $r['words']]);
        $message = $r['skipped'] > 0 ? 'Written, but check ' . cr_count($r['skipped'], 'section', 'sections') . ' the AI left.' : 'Written. Please read it through.';
    }
    if (!$ok) {
        $fail($conflict, 200, ['code' => 'CONFLICT']);
    }
    echo json_encode(['status' => 'success', 'message' => $message, 'data' => ['version' => $version + 1]]);
} catch (Throwable $e) {
    error_log('[church-reports] ' . $action . ' failed: ' . $e->getMessage());
    $fail('Something went wrong. Please try again.', 500);
}
