<?php
// /api/church_reports_pdf.php?id=<report id>
//
// Download a church report as an A4 PDF, as it was last saved. Needs Export on
// the 'church_reports' row of the permission matrix. GET, no change made.

require_once '../includes/db.php';
require_once '../includes/church_reports/bootstrap.php';

$fail = static function (int $code, string $message): never {
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo $message;
    exit;
};
if (empty($_SESSION['user_id'])) {
    $fail(401, 'Please sign in again.');
}
if (!can('church_reports', 'export', 'church')) {
    $fail(403, 'You may not download church reports.');
}
$report = cr_ready($pdo) ? cr_get($pdo, (int) ($_GET['id'] ?? 0)) : null;
if ($report === null) {
    $fail(404, 'That report no longer exists.');
}
session_write_close();
@set_time_limit(120);
@ini_set('memory_limit', '256M');
try {
    $pdf = cr_pdf($report);
} catch (Throwable $e) {
    error_log('[church-reports] PDF failed: ' . $e->getMessage());
    $pdf = null;
}
if ($pdf === null) {
    $fail(503, 'The PDF could not be made just now. Try again later.');
}
header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . cr_pdf_name($report) . '"');
header('Content-Length: ' . strlen($pdf));
header('Cache-Control: private, no-store');
echo $pdf;
