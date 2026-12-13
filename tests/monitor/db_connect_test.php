<?php
// The database connection's retry while MariaDB restarts (includes/db_connect.php).

require_once dirname(__DIR__, 2) . '/includes/db_connect.php';

$noSocket = new PDOException('SQLSTATE[HY000] [2002] No such file or directory', 2002);
$denied = new PDOException("SQLSTATE[HY000] [1045] Access denied for user 'x'@'localhost'", 1045);

$waits = [];
$sleep = function (int $s) use (&$waits): void { $waits[] = $s; };

// The server comes back on the second try: one wait of 1 s, then the connection
$tries = 0;
$pdo = hod_db_connect(function () use (&$tries, $noSocket) {
    if (++$tries < 2) {
        throw $noSocket;
    }
    return new PDO('sqlite::memory:');
}, 3, $sleep);
eq('a restarting server is tried again and the connection comes back', [2, [1]], [$tries, $waits]);
eq('…as a working PDO', true, $pdo instanceof PDO);

// Still down after 3 tries: the error goes up as before, after 1 s and 2 s
[$tries, $waits] = [0, []];
try {
    hod_db_connect(function () use (&$tries, $noSocket) { $tries++; throw $noSocket; }, 3, $sleep);
    $thrown = null;
} catch (PDOException $e) {
    $thrown = $e->getMessage();
}
eq('down for longer: three tries, then the error', [3, [1, 2]], [$tries, $waits]);
has('…the original message', (string) $thrown, '[2002]');

// A wrong password is not a restart: no wait, no retry
[$tries, $waits] = [0, []];
try {
    hod_db_connect(function () use (&$tries, $denied) { $tries++; throw $denied; }, 3, $sleep);
} catch (PDOException $e) {
}
eq('access denied fails at once', [1, []], [$tries, $waits]);

eq('gone away and refused count as a restart, by code or message', [true, true, false],
    [hod_db_is_transient(new PDOException('SQLSTATE[HY000] [2006] MySQL server has gone away')),
     hod_db_is_transient(new PDOException('x', 2003)),
     hod_db_is_transient(new PDOException("SQLSTATE[HY000] [1049] Unknown database 'x'", 1049))]);

// ---- Problem #113: a slow page says where its startup time went
require_once dirname(__DIR__, 2) . '/includes/monitor/capture.php';
$savedMon = $GLOBALS['hod_monitor'] ?? null;
$GLOBALS['hod_monitor'] = ['started' => microtime(true), 'marks' => []];
[$tries, $waits] = [0, []];
hod_db_connect(function () use (&$tries, $noSocket) {
    if (++$tries < 3) {
        throw $noSocket;
    }
    return new PDO('sqlite::memory:');
}, 3, $sleep);
hod_monitor_mark('db');
$marks = $GLOBALS['hod_monitor']['marks'];
eq('a connection that needed three tries is marked', 3, $marks['db_tries'] ?? null);
ok('…and the step is kept in ms since the request began', is_int($marks['db'] ?? null) && $marks['db'] >= 0);
$GLOBALS['hod_monitor']['marks'] = [];
hod_db_connect(fn () => new PDO('sqlite::memory:'), 3, $sleep);
eq('a first-try connection marks no tries', [], $GLOBALS['hod_monitor']['marks']);
$GLOBALS['hod_monitor'] = $savedMon;

eq('the slow page context: steps in order, tries only when more than one',
    ['session_ms' => 4, 'db_ms' => 3021, 'signin_ms' => 3040, 'startup_ms' => 3052, 'db_tries' => 3],
    hod_monitor_startup_context(['startup' => 3052, 'db_tries' => 3, 'session' => 4, 'signin' => 3040, 'db' => 3021, 'other' => 9]));
eq('…one try and missing steps are left out', ['db_ms' => 12], hod_monitor_startup_context(['db' => 12, 'db_tries' => 1]));
eq('…no marks, no context', [], hod_monitor_startup_context([]));
