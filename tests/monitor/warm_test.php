<?php
// /tests/monitor/warm_test.php — keeping the site awake (includes/monitor/warm.php).

$root = str_replace('\\', '/', dirname(__DIR__, 2));

// ---- Which files
$files = monitor_warm_files($root);
ok('every page\'s own files are in', count(array_intersect(['includes/db.php', 'includes/header.php', 'index.php', 'auth/login.php', 'modules/events/index.php', 'api/events_api.php'], $files)) === 6);
ok('what every page needs comes before a module\'s own', array_search('includes/db.php', $files, true) < array_search('modules/events/index.php', $files, true));
eq('the Bible\'s and the hymns\' text, tests and libraries are left out', [], array_values(preg_grep('#(^|/)(kjv|corpus|vendor|tests)/#', $files)));
eq('no file twice', count($files), count(array_unique($files)));
eq('the KJV search file is kept in memory too', true, is_file($root . '/' . MONITOR_WARM_DATA[0]));

// ---- Reading, a slice at a time
eq('all read: the next run starts at the top', 0, monitor_warm_read($root, array_slice($files, 0, 20), 0, 30.0));
eq('out of time: the next run carries on there', 7, monitor_warm_read($root, $files, 7, 0.0));
eq('a list that got shorter starts again', 0, monitor_warm_read($root, array_slice($files, 0, 3), 50, 30.0));
eq('a file that is gone is passed over', 0, monitor_warm_read($root, ['no/such/file.php'], 0, 30.0));

// ---- The signature
$token = monitor_warm_token(1800000000);
ok('our own token', monitor_warm_token_valid($token, 1800000030));
ok('…not an hour later', !monitor_warm_token_valid($token, 1800003600));
ok('…nor with another time on it', !monitor_warm_token_valid('1800000001' . substr($token, 10), 1800000030));
ok('…nor nothing', !monitor_warm_token_valid('', 1800000030));

// ---- One minute's run
$db = monitor_test_db();
$now = 1800000000;
$calls = [];
$answer = [200, '{"status":"success","cached":460,"compiled":2,"left":1}'];
$post = function (string $url, string $token) use (&$calls, &$answer): array { $calls[] = [$url, $token]; return $answer; };
eq('answered', 'ok (+2)', monitor_warm_run($db, $root, $now, 'https://example.test/api/monitor_warm.php', $post));
ok('…asked once, signed', count($calls) === 1 && $calls[0][0] === 'https://example.test/api/monitor_warm.php' && monitor_warm_token_valid($calls[0][1], $now));
$state = monitor_warm_state($db);
eq('…and kept for Health', [$now, $now, 200, 462, 1], [$state['ok_at'], $state['since'], $state['http'], $state['cached'], $state['left']]);
$answer = [403, 'Not allowed'];
eq('no answer: said quietly', 'no answer (HTTP 403)', monitor_warm_run($db, $root, $now + 60, 'https://example.test/', $post));
$state = monitor_warm_state($db);
eq('…the last good answer is remembered', [$now, 403, 462], [$state['ok_at'], $state['http'], $state['cached']]);
putenv('MONITOR_WARM=0');
$_ENV['MONITOR_WARM'] = '0';
eq('MONITOR_WARM=0 switches it off', [null, 2], [monitor_warm_run($db, $root, $now, 'https://example.test/', $post), count($calls)]);
putenv('MONITOR_WARM');
unset($_ENV['MONITOR_WARM']);

// ---- The endpoint: no session, no database; and never a 500 for a file left for later
$src = (string) file_get_contents($root . '/api/monitor_warm.php');
ok('it opens no session and no database', !str_contains($src, "/db.php'") && !str_contains($src, 'session_start'));
ok('it checks the signature before doing anything', strpos($src, 'monitor_warm_token_valid(') < strpos($src, 'monitor_warm_compile('));
ok('it answers 200 after compiling (PHP makes it a 500 when one file is refused)', strpos($src, 'monitor_warm_compile(') < strpos($src, 'http_response_code(200)'));
ok('the CSRF log leaves it alone', str_contains((string) file_get_contents($root . '/includes/csrf.php'), "'/api/monitor_warm.php'"));
