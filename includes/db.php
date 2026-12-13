<?php
// /includes/db.php

// 0. The error monitor, before anything else can go wrong (docs/monitor.md):
//    every page, API endpoint and cron job that loads this file reports its PHP
//    warnings, uncaught exceptions, fatal errors and slow requests. Installing
//    does no I/O; anything found is written after the response has been sent.
require_once __DIR__ . '/monitor/capture.php';
hod_monitor_install();

// 1. Start the session globally if it hasn't been started yet
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
hod_monitor_mark('session');   // startup marks: a slow page's record says where the time went

// 1b. Baseline security headers (nosniff, referrer, framing, permissions)
//     on every page and endpoint. The root .htaccess is cPanel-managed and
//     never deployed, so they are sent from here. The CSP is per page: the
//     shells send it (includes/security_headers.php explains).
require_once __DIR__ . '/security_headers.php';
security_send_baseline_headers();

// 2. Native .env loader function (Bypasses Composer vendor directory entirely)
if (!function_exists('loadEnv')) {
    function loadEnv($path) {
        if (!file_exists($path)) return;
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach ($lines as $line) {
            if (strpos(trim($line), '#') === 0) continue;
            list($name, $value) = explode('=', $line, 2);
            $name = trim($name);
            $value = trim($value, " \t\n\r\0\x0B\"'");
            $_ENV[$name] = $value;
        }
    }
}

// Load your variables using the absolute server root path
loadEnv($_SERVER['DOCUMENT_ROOT'] . '/.env');

// The site's own address (SITE_URL), for links that leave the browser.
require_once __DIR__ . '/site_url.php';

// 3. Set the default timezone for Household of David Lekki Centre (PHP Level)
date_default_timezone_set('Africa/Lagos');

// 4. Database Credentials (Pulled securely from .env)
$host     = $_ENV['DB_HOST'] ?? 'localhost'; 
$dbname   = $_ENV['DB_NAME'] ?? '';
$username = $_ENV['DB_USER'] ?? '';
$password = $_ENV['DB_PASS'] ?? ''; 

// 5. PDO Connection String
$dsn = "mysql:host=$host;dbname=$dbname;charset=utf8mb4";

// 6. Security & Error Handling Options
$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION, // Stop and throw error if SQL fails
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,       // Return rows as associative arrays
    PDO::ATTR_EMULATE_PREPARES   => false,                  // Native prepared statements to prevent SQL injection
];

// 7. Establish the Connection (tried again for up to 3 s while MariaDB restarts: includes/db_connect.php)
require_once __DIR__ . '/db_connect.php';
try {
    $pdo = hod_db_connect(fn () => new PDO($dsn, $username, $password, $options));
    
    // 8. Force MySQL to operate in West Africa Time (Lagos / UTC+1)
    $pdo->exec("SET time_zone = '+01:00';");
    hod_monitor_mark('db');

} catch (\PDOException $e) {
    // The monitor keeps this in its spool (the database is the problem) and
    // records it once the database answers again.
    hod_monitor_note('fatal', 'Database Connection Failed: ' . $e->getMessage());

    // A cron job (CLI) must fail loudly: the JSON below went to stdout with exit
    // code 0, so a worker whose database connection failed looked like a run
    // that did nothing, every minute, with nothing in any log.
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, 'Database Connection Failed: ' . $e->getMessage() . "\n");
        error_log('CLI: database connection failed: ' . $e->getMessage());
        exit(1);
    }
    die(json_encode([
        "status" => "error", 
        "message" => "Database Connection Failed: Check your configuration or credentials."
    ]));
}

// 9. Account security gate.
//    Hooking this in here (rather than in header.php) means a single call
//    covers every authenticated page AND every api/*.php endpoint: when an
//    admin suspends, revokes or force-signs-out an account in the Security
//    Centre, the very next request from that browser loses its session.
//    It never redirects or prints — it only tears the session down, so
//    header.php bounces the user to /auth/login.php and API endpoints fall
//    through to their own "Unauthorized" JSON. CLI (cron) is skipped.
require_once __DIR__ . '/security_helpers.php';
require_once __DIR__ . '/auth_helpers.php';

// 9a. "Stay signed in": a device with a valid 30-day token and no live
//     session gets a fresh one here, BEFORE the gate below, so the gate vets
//     a resumed session exactly as it vets any other.
auth_remember_boot($pdo);
security_enforce_session($pdo);
hod_monitor_mark('signin');

// 9a'. The access check: can($module, $level, $target), read from the roles ×
//      modules matrix (includes/permissions.php). Loading it runs no query;
//      the first can() of a request reads the person's roles and seats once.
require_once __DIR__ . '/permissions.php';

// 9a''. Names: a person's full name with their middle name (includes/person_name.php).
require_once __DIR__ . '/person_name.php';

// 9b. CSRF. One token per session (includes/csrf.php); the shells' script
//     sends it with every write. Report-only until every module sends it:
//     a signed-in write without it is logged, not refused. Endpoints of
//     rebuilt modules refuse it themselves with csrf_require().
require_once __DIR__ . '/csrf.php';
csrf_observe();

// 10. Web Push dispatcher.
//     Same reasoning as the gate above: one hook here covers every page and
//     every api/*.php endpoint, so the ~60 places that INSERT into
//     system_notifications deliver a phone notification without knowing push
//     exists. It runs NO query during the request — it only registers a
//     shutdown function, and only on the request methods that write
//     notifications at all. The actual sending happens after
//     fastcgi_finish_request(), so nothing is added to any page's load time,
//     and cron/push_worker.php picks up anything this misses.
require_once __DIR__ . '/push_helpers.php';
require_once __DIR__ . '/push_dispatch.php';
push_register_dispatcher($pdo);
hod_monitor_mark('startup');
?>
