<?php
// /api/monitor_warm.php
/**
 * The monitor's own cron keeps the web PHP awake through here, once a minute
 * (includes/monitor/warm.php). POST only, with X-Monitor-Warm: a token signed
 * with the monitor's key and good for ten minutes. It compiles the site's code
 * into OPcache and says how much is there.
 *
 * No session, no includes/db.php, no database. Nothing about the server is told
 * to a caller without the token.
 */

require_once __DIR__ . '/../includes/monitor/capture.php';
hod_monitor_install();
hod_monitor_context(['not_slow' => true]);   // the first run after a deploy loads everything from disk
require_once __DIR__ . '/../includes/monitor/warm.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['status' => 'error', 'message' => 'POST only']);
    exit;
}
if (!monitor_warm_token_valid((string) ($_SERVER['HTTP_X_MONITOR_WARM'] ?? ''), time())) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Not allowed']);
    exit;
}

$root = str_replace('\\', '/', dirname(__DIR__));
$found = monitor_warm_compile($root, monitor_warm_files($root));
http_response_code(200);   // PHP turns it into a 500 when one file could not be compiled beside another
echo json_encode(['status' => 'success'] + $found);
