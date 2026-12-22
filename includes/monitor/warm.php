<?php
// /includes/monitor/warm.php
/**
 * Keeping the site awake (docs/monitor.md, "Keeping the site awake"; the
 * owner's yes, 22 Dec 2026).
 *
 * Two things on this host made the first visitor after a quiet spell wait:
 *   - the web PHP stops after about five idle minutes, and its compiled code
 *     (OPcache) goes with it;
 *   - the hosting plan reads at most 1 MB a second from disk (CloudLinux lveio),
 *     so code that has also left the server's memory takes a page over a second
 *     to load. Measured 22 Dec 2026: 1.4 MB of page code in 1.35 s; the 5 MB of
 *     the KJV in 4.06 s, 0.01 s once in memory.
 *
 * So cron/monitor.php, every minute, at the end of its run:
 *   1. reads the site's code and the KJV search file (monitor_warm_read): from
 *      memory that takes milliseconds; anything that has dropped out comes back
 *      a slice at a time, so visitors keep most of the disk;
 *   2. sends one signed request to /api/monitor_warm.php (monitor_warm_ping),
 *      which keeps the web PHP running and compiles what is not compiled yet
 *      (monitor_warm_compile). It opens no session and no database connection.
 *
 * The outcome is kept in monitor_state 'warm'; Health shows it under "Server
 * speed settings". MONITOR_WARM=0 in .env switches it off.
 */

require_once __DIR__ . '/keys.php';

const MONITOR_WARM_READ_SECONDS    = 2.0;    // per run, when files must come from disk
const MONITOR_WARM_COMPILE_SECONDS = 8.0;    // per request
const MONITOR_WARM_KEEP_FREE       = 25165824;   // leave 24 MB of OPcache for everything else
const MONITOR_WARM_TOKEN_SECONDS   = 600;
/** Read into memory but never compiled: data, not code. */
const MONITOR_WARM_DATA = ['includes/bible/kjv_search.txt.gz'];
/** Big generated text, loaded a book or a shard at a time: left alone. */
const MONITOR_WARM_SKIP = '#(^|/)(kjv|corpus|vendor|tests|node_modules)/#';

function monitor_warm_on(): bool
{
    return trim(hod_monitor_env('MONITOR_WARM')) !== '0';
}

/**
 * The site's PHP files, the ones every page needs first. Paths from $root.
 *
 * @return list<string>
 */
function monitor_warm_files(string $root): array
{
    $out = [];
    foreach (['includes', '', 'auth', 'modules', 'api', 'e'] as $dir) {
        $base = $root . ($dir === '' ? '' : '/' . $dir);
        if (!is_dir($base)) {
            continue;
        }
        $found = [];
        if ($dir === '') {
            $found = array_map('basename', glob($base . '/*.php') ?: []);
        } else {
            $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
            foreach ($walk as $file) {
                $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                if (str_ends_with($path, '.php') && !preg_match(MONITOR_WARM_SKIP, $path)) {
                    $found[] = $path;
                }
            }
        }
        // Shallow before deep: includes/db.php and header.php before a module's own.
        usort($found, fn ($a, $b) => [substr_count($a, '/'), $a] <=> [substr_count($b, '/'), $b]);
        array_push($out, ...$found);
    }

    return $out;
}

/**
 * Read these files so the server keeps them in memory, for at most $seconds,
 * from position $from on. Returns where the next run starts: 0 when all were read.
 */
function monitor_warm_read(string $root, array $files, int $from = 0, float $seconds = MONITOR_WARM_READ_SECONDS): int
{
    $until = microtime(true) + $seconds;
    $count = count($files);
    for ($i = $from >= $count ? 0 : max(0, $from); $i < $count; $i++) {
        if (microtime(true) >= $until) {
            return $i;
        }
        $fh = @fopen($root . '/' . $files[$i], 'rb');
        if ($fh === false) {
            continue;   // removed since the list was made
        }
        while (!feof($fh) && @fread($fh, 262144) !== false) {
            // reading is the point
        }
        fclose($fh);
    }

    return 0;
}

/**
 * Compile what OPcache does not hold yet. A web request only: the cron's PHP has
 * a cache of its own. Runs nothing it compiles.
 *
 * A file that cannot be compiled in this request is left for the next one: two
 * endpoints may each declare a helper of the same name, which is fine apart and
 * refused together. Such a refusal is no error of the site's, so error_reporting
 * is off meanwhile and the last error is cleared: it must reach neither
 * error_log nor the monitor.
 *
 * @return array{cached: int, compiled: int, left: int}
 */
function monitor_warm_compile(string $root, array $files, float $seconds = MONITOR_WARM_COMPILE_SECONDS): array
{
    $out = ['cached' => 0, 'compiled' => 0, 'left' => 0];
    if (!function_exists('opcache_compile_file') || !function_exists('opcache_is_script_cached') || !filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOL)) {
        $out['left'] = count($files);

        return $out;
    }
    $until = microtime(true) + $seconds;
    $level = error_reporting(0);
    try {
        foreach ($files as $file) {
            $path = $root . '/' . $file;
            if (@opcache_is_script_cached($path)) {
                $out['cached']++;
                continue;
            }
            $room = @opcache_get_status(false)['memory_usage']['free_memory'] ?? PHP_INT_MAX;
            if (microtime(true) >= $until || $room < MONITOR_WARM_KEEP_FREE) {
                $out['left']++;
                continue;
            }
            try {
                $done = @opcache_compile_file($path);
            } catch (Throwable) {
                $done = false;
            }
            $out[$done ? 'compiled' : 'left']++;
        }
    } finally {
        error_reporting($level);
        error_clear_last();
    }

    return $out;
}

/** The request's proof that it comes from our own cron: "<unix time>.<hmac>". */
function monitor_warm_token(int $now): string
{
    return $now . '.' . hash_hmac('sha256', 'warm|' . $now, monitor_secret());
}

function monitor_warm_token_valid(string $token, int $now): bool
{
    if (!preg_match('/^(\d{10})\.[0-9a-f]{64}$/', $token, $m) || abs($now - (int) $m[1]) > MONITOR_WARM_TOKEN_SECONDS) {
        return false;
    }

    return hash_equals(monitor_warm_token((int) $m[1]), $token);
}

/**
 * One minute's work. $post is replaced in tests. Returns a word for the cron's
 * log line, or null when it is switched off.
 */
function monitor_warm_run(PDO $db, string $root, int $now, string $url, ?callable $post = null): ?string
{
    if (!monitor_warm_on()) {
        return null;
    }
    $was = monitor_warm_state($db);
    $next = monitor_warm_read($root, array_merge(MONITOR_WARM_DATA, monitor_warm_files($root)), (int) ($was['read_from'] ?? 0));

    [$status, $body] = ($post ?? 'monitor_warm_post')($url, monitor_warm_token($now));
    $r = json_decode((string) $body, true);
    $good = $status === 200 && is_array($r) && ($r['status'] ?? '') === 'success';
    monitor_state_set($db, 'warm', (string) json_encode([
        'at'        => $now,
        'ok_at'     => $good ? $now : ($was['ok_at'] ?? null),
        'since'     => $was['since'] ?? $now,
        'http'      => $status,
        'cached'    => $good ? (int) ($r['cached'] ?? 0) + (int) ($r['compiled'] ?? 0) : ($was['cached'] ?? null),
        'left'      => $good ? (int) ($r['left'] ?? 0) : ($was['left'] ?? null),
        'read_from' => $next,
    ]));

    return $good ? 'ok' . (!empty($r['compiled']) ? ' (+' . (int) $r['compiled'] . ')' : '') : 'no answer (HTTP ' . $status . ')';
}

/** What the last run found: at, ok_at, since, http, cached, left, read_from; [] before the first. */
function monitor_warm_state(PDO $db): array
{
    $state = json_decode((string) monitor_state_get($db, 'warm'), true);

    return is_array($state) ? $state : [];
}

/** POST to our own site. @return array{0: int, 1: string} the HTTP status (0: no answer) and the body */
function monitor_warm_post(string $url, string $token): array
{
    if (!function_exists('curl_init')) {
        return [0, ''];
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => '',
        CURLOPT_HTTPHEADER     => ['X-Monitor-Warm: ' . $token, 'User-Agent: hodlekki-monitor'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,   // the token goes to this address only
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return [$status, is_string($body) ? $body : ''];
}
