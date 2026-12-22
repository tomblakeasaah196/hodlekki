<?php
// /bin/build_bible_search.php
/**
 * ============================================================================
 * KJV SEARCH TEXT BUILDER — The Bible module
 * ----------------------------------------------------------------------------
 * Writes includes/bible/kjv_search.txt.gz: every KJV verse on one line, so a
 * search reads one 1.3 MB file instead of all 66 book files (5 MB).
 *
 *     php bin/build_bible_search.php
 *
 * Why: the hosting plan reads at most 1 MB a second from disk (CloudLinux
 * lveio). Once the books had fallen out of memory, the next search waited
 * 4.06 s for them (monitor problem #126, measured on the server 22 Dec 2026:
 * 4.06 s from disk, 0.01 s from memory). The monitor's cron also keeps this
 * file in memory (includes/monitor/warm.php).
 *
 * Unpacked, line 1 names the KJV data it was made from (the SHA-256 of kjv/MANIFEST);
 * then one line per verse, in canonical order: book TAB chapter TAB verse TAB text.
 *
 * The output IS committed. Never edit it by hand: run this after
 * bin/build_bible_kjv.php. tests/bible/run.php compares it with the book files
 * verse by verse, and bible_kjv_search() ignores a stale one.
 * ============================================================================
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); }

require_once __DIR__ . '/../includes/bible/books.php';
require_once __DIR__ . '/../includes/bible/text.php';

$out = BIBLE_KJV_SEARCH_MARK . bible_kjv_manifest_hash() . "\n";
$n = 0;
for ($b = 1; $b <= 66; $b++) {
    foreach (bible_kjv_book($b) as $c => $rows) {
        foreach ($rows as $row) {
            $text = (string) $row[1];
            if (preg_match('/[\t\r\n]/', $text)) {
                fwrite(STDERR, bible_format_ref($b, (int) $c, (int) $row[0]) . " holds a tab or a line break.\n");
                exit(1);
            }
            $out .= $b . "\t" . (int) $c . "\t" . (int) $row[0] . "\t" . $text . "\n";
            $n++;
        }
    }
}
$packed = gzencode($out, 9);
if ($packed === false || file_put_contents(BIBLE_KJV_SEARCH_FILE, $packed) === false) {
    fwrite(STDERR, 'Cannot write ' . BIBLE_KJV_SEARCH_FILE . "\n");
    exit(1);
}
echo number_format($n) . ' verses, ' . number_format(strlen($packed)) . " bytes\n";
