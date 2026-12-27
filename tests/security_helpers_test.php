<?php
// /tests/security_helpers_test.php
//
// Pure-logic tests for includes/security_helpers.php — the parts that do not
// need a database: the password policy, the generated-password suggester, the
// device describer and the client-IP resolver.
//
// There is no PHPUnit in this project (and no dev dependencies on the cPanel
// host), so this is a plain assertion script.
//
// Run it with any PHP 8.x CLI from the repo root:
//     php tests/security_helpers_test.php
//
// Exit code 0 = all good, 1 = at least one failure.
//
// CLI only — `tests/` is excluded by .deployignore, but this guard means the
// script is inert even if a copy ever lands in the docroot (same convention
// as everything in cron/).

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once __DIR__ . '/../includes/security_helpers.php';

$passed = 0;
$failed = 0;

function ok(string $label, bool $condition): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "  ok   {$label}\n";
    } else {
        $failed++;
        echo "  FAIL {$label}\n";
    }
}

/** Assert the password is REJECTED, and that the reason mentions $needle. */
function rejects(string $password, string $needle, array $user = []): void
{
    $problems = security_password_problems($password, $user);
    $joined   = strtolower(implode(' ', $problems));
    ok(
        "rejects " . var_export($password, true) . " ({$needle})",
        !empty($problems) && str_contains($joined, strtolower($needle))
    );
}

/** Assert the password is ACCEPTED. */
function accepts(string $password, array $user = []): void
{
    $problems = security_password_problems($password, $user);
    ok(
        "accepts " . var_export($password, true),
        empty($problems)
    );
    if (!empty($problems)) {
        echo "       -> " . implode(' | ', $problems) . "\n";
    }
}

echo "\n--- password policy ---\n";

// Owner, 22 Nov 2026: 8 characters, letters and a number; capitals and symbols welcome, never required; a run of
// numbers is fine when blended with letters ("let us relax a little").
rejects('Ab3',              'at least');
rejects('Ab3xyzp',          'at least');                 // 7 chars: below the 8 minimum
rejects('NoDigitsInHere',   'number');
rejects('12345678',         'letters');                  // numbers alone
rejects('MyPassword1234',   "leave out the word 'password'");
rejects('Qwerty123456',     "leave out the word 'qwerty'");
rejects('Hodlekki12345',    "leave out the word 'hodlekki'");
rejects('aaaaaaaaaaaa',     'same character');           // also no number
rejects(' LeadingSpace1',   'space');
rejects('TrailingSpace1 ',  'space');
rejects(str_repeat('Aa1', 80), 'shorter than 200');

// Identity-derived passwords
$member = ['first_name' => 'Tomiwa', 'last_name' => 'Adeleke', 'email' => 'tomiwa.a@hodlc.org'];
rejects('Tomiwa123456',  "leave out the name 'Tomiwa'", $member);
rejects('xxAdeleke99Zz', "leave out the name 'Adeleke'", $member);
rejects('Ztomiwa.a55Qb', "leave out the name 'Tomiwa'", $member);   // the email's first part holds the name too
rejects('Zqt.ade2055Qb', "leave out the email name 'qt.ade20'", ['first_name' => 'Tomiwa', 'email' => 'qt.ade20@hodlc.org']);

// Short identity fragments must NOT trigger the rule (< 4 chars)
$shortName = ['first_name' => 'Ayo', 'last_name' => 'Eze', 'email' => 'ay@hodlc.org'];
accepts('AyoKrRtVm42', $shortName);

accepts('Kx7mQp2wLzR4');
accepts('Blue-Harbour-71');
accepts('Correct9Horse');
accepts('Zion2026Lekki');
accepts('grace123');                                     // exactly 8, lowercase and a number: enough now
accepts('LOWERCASE1234');                                // capitals only is fine
accepts('mercy12345678');                                // a run of numbers, blended with letters
accepts('abc12345');

echo "\n--- a refusal names what to leave out ---\n";

/** Assert the exact list of messages, in order (the test sign-in shows only the first). */
function says(string $password, array $expected, array $user = []): void
{
    $problems = security_password_problems($password, $user);
    ok('says ' . var_export($password, true) . ' -> ' . implode(' | ', $expected), $problems === $expected);
    if ($problems !== $expected) {
        echo '       -> ' . implode(' | ', $problems) . "\n";
    }
}

// A long, strong password with one common word in it: only that word is wrong.
says('Welcome-Blue#Harbour71', ["Please leave out the word 'welcome'. The rest is fine."]);
says('BlueHarbour71Adeleke',   ["Please leave out the name 'Adeleke'. The rest is fine."], $member);
// Every common word is named at once.
says('Welcome-Qwerty-Harbour71', ["Please leave out the words 'qwerty' and 'welcome'. The rest is fine."]);
// "The rest is fine" is never said when what is left would be refused too.
says('Welcome123',             ["Please leave out the word 'welcome' and use something else there."]);
says('Tomiwa123456',           ["Please leave out the name 'Tomiwa' and use something else there."], $member);
says('WelcomeHarbour',         ['It must contain at least one number.', "Please leave out the word 'welcome'."]);
says('Welcome-Adeleke-Blue71', ["Please leave out the word 'welcome'.", "Please leave out the name 'Adeleke'."], $member);

echo "\n--- generated passwords always satisfy the policy ---\n";

$allGood = true;
$seen = [];
for ($i = 0; $i < 200; $i++) {
    $candidate = security_suggest_password();
    $seen[$candidate] = true;
    if (!empty(security_password_problems($candidate))) {
        $allGood = false;
        echo "       -> rejected its own suggestion: {$candidate}\n";
        break;
    }
    if (strlen($candidate) !== 14) {
        $allGood = false;
        echo "       -> unexpected length: {$candidate}\n";
        break;
    }
}
ok('200 suggested passwords all pass policy and are 14 chars', $allGood);
ok('suggested passwords are not repeating', count($seen) > 190);

echo "\n--- password rules text ---\n";
$rules = security_password_rules();
ok('policy advertises 4 rules (8 characters, letters and a number, an optional symbol, no obvious words)', count($rules) === 4);
ok('policy gives examples of refused words', str_contains($rules[3], 'welcome') && str_contains($rules[3], 'password'));
ok('policy advertises the real minimum length', str_contains($rules[0], (string) SECURITY_MIN_PASSWORD_LENGTH));

echo "\n--- sign-in email policy (admin Change sign-in email) ---\n";

ok('bare prefix is expanded onto the system domain',
    security_normalize_login_email('Grace ') === 'grace@' . SECURITY_LOGIN_EMAIL_DOMAIN);
ok('full address is lowercased and kept',
    security_normalize_login_email('Grace@HODLC.com') === 'grace@' . SECURITY_LOGIN_EMAIL_DOMAIN);
ok('dots and digits survive normalisation',
    security_normalize_login_email('j.okafor2') === 'j.okafor2@' . SECURITY_LOGIN_EMAIL_DOMAIN);
ok('junk is rejected', security_normalize_login_email('not an email') === null);
ok('empty input is rejected', security_normalize_login_email('   ') === null);
ok('empty string is rejected', security_normalize_login_email('') === null);
ok('a bare @ goes nowhere', security_normalize_login_email('@') === null);
ok('two @s are invalid', security_normalize_login_email('a@b@c.com') === null);
ok('oversized input is rejected',
    security_normalize_login_email(str_repeat('a', 200)) === null);
ok('oversized-but-valid input is still rejected',
    security_normalize_login_email(str_repeat('a', 185) . '@x.com') === null);

ok('policy accepts a bare prefix', security_login_email_problems('grace') === []);
ok('policy accepts a full system address',
    security_login_email_problems('GRACE@hodlc.com') === []);
ok('policy rejects a foreign domain', security_login_email_problems('grace@gmail.com') !== []);
ok('policy rejects garbage', security_login_email_problems('not an email') !== []);
ok('policy explains an empty field', security_login_email_problems('   ') !== []);
ok('policy explains an oversized field',
    security_login_email_problems(str_repeat('a', 200)) !== []);

echo "\n--- sign-in email prefix builder (bulk generator) ---\n";

ok('first.last from two names',
    security_login_email_prefix('Oluchi', 'Chiamaka') === 'oluchi.chiamaka');
ok('shortest part of each name wins',
    security_login_email_prefix('Alexander', 'Jo') === 'alexander.jo');
ok('hyphenated names split into parts',
    security_login_email_prefix('Mary-Jane', 'Okafor-Obi') === 'mary.obi');
ok('punctuation is stripped',
    security_login_email_prefix("O'Brien!", 'Ng.') === 'obrien.ng');
ok('case is lowered',
    security_login_email_prefix('GRACE', 'OKAFOR') === 'grace.okafor');
ok('last name alone when first is empty',
    security_login_email_prefix('', 'Okafor') === 'okafor');
ok('first name alone when last is empty',
    security_login_email_prefix('Grace', '') === 'grace');
ok('very long combos fall back to the first name',
    security_login_email_prefix('Benedicta', 'Oluwadamilola') === 'benedicta');
ok('both empty yields nothing',
    security_login_email_prefix('', '') === '');
ok('punctuation-only names yield nothing',
    security_login_email_prefix('***', '---') === '');
ok('single letters still combine',
    security_login_email_prefix('J', 'O') === 'j.o');


echo "\n--- device description ---\n";

ok(
    'Chrome on Windows',
    security_describe_device('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36')
        === 'Chrome on Windows'
);
ok(
    'Safari on iPhone',
    security_describe_device('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Version/17.0 Mobile/15E148 Safari/604.1')
        === 'Safari on iPhone'
);
ok(
    'Chrome on Android',
    security_describe_device('Mozilla/5.0 (Linux; Android 13; SM-A536E) AppleWebKit/537.36 Chrome/119.0 Mobile Safari/537.36')
        === 'Chrome on Android'
);
ok('empty agent is handled', security_describe_device('') === 'Unknown device');
ok('null agent is handled', security_describe_device(null) === 'Unknown device');

echo "\n--- client IP resolution ---\n";

$_SERVER['REMOTE_ADDR'] = '10.0.0.5';
unset($_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_CF_CONNECTING_IP']);
ok('falls back to REMOTE_ADDR', security_client_ip() === '10.0.0.5');

$_SERVER['HTTP_X_FORWARDED_FOR'] = '102.89.33.10, 10.0.0.5';
ok('prefers the left-most forwarded address', security_client_ip() === '102.89.33.10');

$_SERVER['HTTP_X_FORWARDED_FOR'] = 'not-an-ip, 102.89.33.11';
ok('skips junk in X-Forwarded-For', security_client_ip() === '102.89.33.11');

$_SERVER['HTTP_X_FORWARDED_FOR'] = '<script>alert(1)</script>';
unset($_SERVER['REMOTE_ADDR']);
ok('never returns an unvalidated string', security_client_ip() === 'unknown');

echo "\n--- user agent capture ---\n";
$_SERVER['HTTP_USER_AGENT'] = str_repeat('A', 400);
ok('user agent is truncated to the column width', strlen(security_user_agent()) === 255);

echo "\n--- session hash ---\n";
ok('hash is sha256 hex or empty when no session', in_array(strlen(security_current_session_hash()), [0, 64], true));

// Who has Security Centre clearance is no longer a list of role names here:
// it is the 'security' row of the permission matrix (tests/permissions/run.php
// checks the Resident Pastor holds it and others do not).

echo "\n========================================\n";
echo "  passed: {$passed}   failed: {$failed}\n";
echo "========================================\n";

exit($failed > 0 ? 1 : 0);
