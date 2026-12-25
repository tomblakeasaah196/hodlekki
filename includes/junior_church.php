<?php
// /includes/junior_church.php
//
// Junior Church helpers shared by api/junior_church_api.php,
// api/parent_portal_api.php, api/charis_api.php, includes/church_attendance.php,
// cron/automation_tick.php and tests/junior_church_test.php (SQLite).
//
//   - The class's extra details (memory verse, Bible passage, a note for
//     parents) and its helpers (assistant teachers), added 13 Dec 2026 by
//     db/migrations/20261228090000_junior_church_class_details.sql.
//   - The attendance sheet, laid out like Events -> Attendance: every child on
//     the roster (also those registered after the class was logged), "Clock
//     in" records the time and the teacher who pressed it, "Clock out" only
//     undoes a mistaken clock-in.
//   - A guardian who is not a member yet, sent to Embrace as a first timer
//     with the fields the Junior Church desk must fill.
//   - A day's figures for the consolidated attendance (jc_day_counts()), the
//     count of visiting children, and the Sunday "take attendance" reminder
//     (jc_reminders_run()), added 25 Dec 2026 by
//     db/migrations/20261229090000_junior_church_visitors_reminders.sql.
//   - A child marked as left (junior_church_roster.left_on, added by
//     db/migrations/20261230090000_junior_church_child_left.sql): off every
//     sheet from that day on, still on the earlier ones.
//
// The junior_church_* tables predate db/migrations/. Code reaches production
// before its migration runs, so every new column is read through a readiness
// check and the screens work (without the new details) until it has run.
// SQL here stays portable to SQLite: times come from PHP, no ON DUPLICATE KEY.

const JC_GUARDIAN_GENDERS = ['Male', 'Female'];

/** The most visiting children one class can enter (a typing slip, not a limit anyone meets). */
const JC_VISITORS_MAX = 500;

/** A day with no class: see jc_day_counts(). */
const JC_DAY_NONE = ['state' => 'none', 'children' => 0, 'visitors' => 0, 'total' => 0];

/** The Sunday reminders, Lagos time: [from, until). The end is only for a cron that woke up late. */
const JC_REMINDERS = ['morning' => ['09:00', '12:00'], 'noon' => ['12:00', '15:00']];

/** True once a probe query on these columns runs (memoised per connection). */
function jc_columns_ready(PDO $pdo, string $table, array $columns): bool
{
    static $memo = null;
    $memo ??= new WeakMap();   // by connection, not by object id: ids are reused
    $seen = $memo[$pdo] ?? [];
    $key = $table . '|' . implode(',', $columns);
    if (!array_key_exists($key, $seen)) {
        try {
            $pdo->query('SELECT ' . implode(', ', $columns) . ' FROM ' . $table . ' WHERE 1 = 0');
            $seen[$key] = true;
        } catch (Throwable $e) {
            $seen[$key] = false;
        }
        $memo[$pdo] = $seen;
    }
    return $seen[$key];
}

/** The class's memory verse, Bible passage and note for parents can be stored. */
function jc_details_ready(PDO $pdo): bool
{
    return jc_columns_ready($pdo, 'junior_church_services', ['memory_verse', 'bible_passage', 'parent_note']);
}

/** A clock-in's time and teacher can be stored. */
function jc_clock_ready(PDO $pdo): bool
{
    return jc_columns_ready($pdo, 'junior_church_attendance', ['checked_in_at', 'checked_in_by']);
}

/** The helpers table exists. */
function jc_helpers_ready(PDO $pdo): bool
{
    return jc_columns_ready($pdo, 'junior_church_service_helpers', ['service_id', 'user_id']);
}

/** A class's count of visiting children can be stored. */
function jc_visitors_ready(PDO $pdo): bool
{
    return jc_columns_ready($pdo, 'junior_church_services', ['visitor_count']);
}

/** A child can be marked as left. */
function jc_left_ready(PDO $pdo): bool
{
    return jc_columns_ready($pdo, 'junior_church_roster', ['left_on']);
}

/** " AND <alias>.left_on IS NULL": only the children still attending ('' before the migration). */
function jc_attending_sql(PDO $pdo, string $alias): string
{
    return jc_left_ready($pdo) ? " AND {$alias}.left_on IS NULL" : '';
}

/** Marks a child as left on $on ('Y-m-d'), or brings them back (null). False before the migration. */
function jc_set_left(PDO $pdo, int $childId, ?string $on): bool
{
    if (!jc_left_ready($pdo)) {
        return false;
    }
    $pdo->prepare('UPDATE junior_church_roster SET left_on = ? WHERE id = ?')->execute([$on, $childId]);
    return true;
}

/** Had this child left by the day of this class? (A sheet opened before they were marked still lists them.) */
function jc_had_left(PDO $pdo, int $childId, int $serviceId): bool
{
    if (!jc_left_ready($pdo)) {
        return false;
    }
    $stmt = $pdo->prepare('SELECT 1 FROM junior_church_roster c
                            WHERE c.id = ? AND c.left_on <= (SELECT DATE(s.service_date) FROM junior_church_services s WHERE s.id = ?)');
    $stmt->execute([$childId, $serviceId]);
    return (bool) $stmt->fetchColumn();
}

/** The new class columns for a SELECT over services aliased $alias (NULLs before the migration). */
function jc_details_sql(PDO $pdo, string $alias = 's'): string
{
    if (jc_details_ready($pdo)) {
        return "{$alias}.memory_verse, {$alias}.bible_passage, {$alias}.parent_note";
    }
    return 'NULL AS memory_verse, NULL AS bible_passage, NULL AS parent_note';
}

/** Trimmed text cut to $max characters; '' becomes null. */
function jc_text(mixed $value, int $max): ?string
{
    $value = is_string($value) ? trim($value) : '';
    return $value === '' ? null : mb_substr($value, 0, $max);
}

/**
 * Helpers per class: [service_id => [['id' => …, 'first_name' => …, 'last_name' => …], …]].
 *
 * @param list<int> $serviceIds
 */
function jc_helpers_for(PDO $pdo, array $serviceIds): array
{
    $serviceIds = array_values(array_unique(array_filter(array_map('intval', $serviceIds))));
    if (!$serviceIds || !jc_helpers_ready($pdo)) {
        return [];
    }
    $in = implode(',', array_fill(0, count($serviceIds), '?'));
    $stmt = $pdo->prepare("SELECT h.service_id, u.id, u.first_name, u.last_name
        FROM junior_church_service_helpers h JOIN users u ON u.id = h.user_id
        WHERE h.service_id IN ($in) ORDER BY u.first_name, u.last_name");
    $stmt->execute($serviceIds);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int) $r['service_id']][] = ['id' => (int) $r['id'], 'first_name' => $r['first_name'], 'last_name' => $r['last_name']];
    }
    return $out;
}

/**
 * Sets a class's helpers to exactly $userIds (the lead teacher left out).
 * Returns the ids newly added, to be told. A no-op before the migration.
 *
 * @param list<int> $userIds
 * @return list<int>
 */
function jc_set_helpers(PDO $pdo, int $serviceId, array $userIds, int $teacherId): array
{
    if (!jc_helpers_ready($pdo)) {
        return [];
    }
    $want = array_values(array_unique(array_filter(array_map('intval', $userIds), fn (int $id) => $id > 0 && $id !== $teacherId)));
    $cur = $pdo->prepare('SELECT user_id FROM junior_church_service_helpers WHERE service_id = ?');
    $cur->execute([$serviceId]);
    $have = array_map('intval', $cur->fetchAll(PDO::FETCH_COLUMN));

    $del = $pdo->prepare('DELETE FROM junior_church_service_helpers WHERE service_id = ? AND user_id = ?');
    foreach (array_diff($have, $want) as $id) {
        $del->execute([$serviceId, $id]);
    }
    $add = array_values(array_diff($want, $have));
    $ins = $pdo->prepare('INSERT INTO junior_church_service_helpers (service_id, user_id) VALUES (?, ?)');
    foreach ($add as $id) {
        $ins->execute([$serviceId, $id]);
    }
    return $add;
}

/** A new class's sheet: every child attending on its day, absent until clocked in. */
function jc_start_sheet(PDO $pdo, int $serviceId, string $serviceDate): void
{
    $left = jc_left_ready($pdo);
    $pdo->prepare("INSERT INTO junior_church_attendance (service_id, child_id, status) SELECT ?, id, 'Absent' FROM junior_church_roster"
        . ($left ? ' WHERE left_on IS NULL OR left_on > ?' : ''))
        ->execute($left ? [$serviceId, substr($serviceDate, 0, 10)] : [$serviceId]);
}

/**
 * The attendance sheet of one class: every child on the roster (a child
 * registered after the class was logged too), clocked in or not, with the
 * time and the teacher who clocked them in once the migration has run. A
 * child who had left by that day is not on it, unless they were clocked in:
 * the sheet always lists everyone its count includes.
 */
function jc_sheet(PDO $pdo, int $serviceId): array
{
    $clock = jc_clock_ready($pdo);
    $left = jc_left_ready($pdo);
    $stmt = $pdo->prepare('
        SELECT c.id AS child_id, c.child_first_name, c.child_last_name, c.picture_path, c.medical_notes,
               u1.first_name AS parent_fname, u1.phone AS parent_phone, u2.phone AS parent2_phone,
               COALESCE(a.status, \'Absent\') AS status'
        . ($clock ? ', a.checked_in_at, cb.first_name AS checked_in_by_first, cb.last_name AS checked_in_by_last'
                  : ', NULL AS checked_in_at, NULL AS checked_in_by_first, NULL AS checked_in_by_last') . '
        FROM junior_church_roster c
        LEFT JOIN junior_church_attendance a ON a.child_id = c.id AND a.service_id = ?
        LEFT JOIN users u1 ON c.parent_id = u1.id
        LEFT JOIN users u2 ON c.parent2_id = u2.id'
        . ($clock ? ' LEFT JOIN users cb ON cb.id = a.checked_in_by' : '')
        . ($left ? ' WHERE c.left_on IS NULL OR a.status = \'Present\'
                        OR c.left_on > (SELECT DATE(s.service_date) FROM junior_church_services s WHERE s.id = ?)' : '') . '
        ORDER BY c.child_first_name ASC, c.child_last_name ASC');
    $stmt->execute($left ? [$serviceId, $serviceId] : [$serviceId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Clocks a child in: Present, now, by $byUser. A child not on the sheet yet
 * (registered after the class was logged) gets a row. Returns
 * ['ok' => bool, 'already' => bool, 'at' => ?string].
 */
function jc_clock_in(PDO $pdo, int $serviceId, int $childId, int $byUser, ?string $now = null): array
{
    $now ??= date('Y-m-d H:i:s');
    $clock = jc_clock_ready($pdo);
    $row = $pdo->prepare('SELECT status' . ($clock ? ', checked_in_at' : '') . ' FROM junior_church_attendance WHERE service_id = ? AND child_id = ?');
    $row->execute([$serviceId, $childId]);
    $cur = $row->fetch(PDO::FETCH_ASSOC);
    if ($cur && $cur['status'] === 'Present') {
        return ['ok' => true, 'already' => true, 'at' => $cur['checked_in_at'] ?? null];
    }
    if ($cur) {
        $sql = $clock ? 'UPDATE junior_church_attendance SET status = \'Present\', checked_in_at = ?, checked_in_by = ? WHERE service_id = ? AND child_id = ?'
                      : 'UPDATE junior_church_attendance SET status = \'Present\' WHERE service_id = ? AND child_id = ?';
        $pdo->prepare($sql)->execute($clock ? [$now, $byUser, $serviceId, $childId] : [$serviceId, $childId]);
    } else {
        $sql = $clock ? 'INSERT INTO junior_church_attendance (service_id, child_id, status, checked_in_at, checked_in_by) VALUES (?, ?, \'Present\', ?, ?)'
                      : 'INSERT INTO junior_church_attendance (service_id, child_id, status) VALUES (?, ?, \'Present\')';
        $pdo->prepare($sql)->execute($clock ? [$serviceId, $childId, $now, $byUser] : [$serviceId, $childId]);
    }
    return ['ok' => true, 'already' => false, 'at' => $clock ? $now : null];
}

/** Undoes a mistaken clock-in: back to Absent, time and teacher cleared. True if they were in. */
function jc_clock_out(PDO $pdo, int $serviceId, int $childId): bool
{
    $sql = jc_clock_ready($pdo)
        ? 'UPDATE junior_church_attendance SET status = \'Absent\', checked_in_at = NULL, checked_in_by = NULL WHERE service_id = ? AND child_id = ? AND status = \'Present\''
        : 'UPDATE junior_church_attendance SET status = \'Absent\' WHERE service_id = ? AND child_id = ? AND status = \'Present\'';
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$serviceId, $childId]);
    return $stmt->rowCount() > 0;
}

/** Clocks in every child on the sheet not in yet (so never one who has left). Returns how many were clocked in. */
function jc_clock_in_all(PDO $pdo, int $serviceId, int $byUser, ?string $now = null): int
{
    $n = 0;
    foreach (jc_sheet($pdo, $serviceId) as $c) {
        if ($c['status'] !== 'Present') {
            jc_clock_in($pdo, $serviceId, (int) $c['child_id'], $byUser, $now);
            $n++;
        }
    }
    return $n;
}

/** A typed visitor count: null for empty (not entered), the number, or false when it is not one. */
function jc_visitor_count(mixed $value): int|null|false
{
    $value = is_string($value) || is_int($value) ? trim((string) $value) : 'x';
    if ($value === '') {
        return null;
    }
    return ctype_digit($value) && strlen($value) <= 4 && (int) $value <= JC_VISITORS_MAX ? (int) $value : false;
}

/** Stores a class's count of visiting children (null clears it). False before the migration. */
function jc_set_visitors(PDO $pdo, int $serviceId, ?int $count): bool
{
    if (!jc_visitors_ready($pdo)) {
        return false;
    }
    $pdo->prepare('UPDATE junior_church_services SET visitor_count = ? WHERE id = ?')->execute([$count, $serviceId]);
    return true;
}

/**
 * Junior Church's figures on each of $dates ('Y-m-d'):
 *   [date => ['state' => …, 'children' => …, 'visitors' => …, 'total' => …]]
 * children  registered children clocked in, each counted once however many
 *           classes ran that day;
 * visitors  the visiting children entered, added up over the day's classes;
 * state     'none'       no class was logged for that day;
 *           'not_taken'  a class was logged, but nobody was clocked in and no
 *                        visitor count was entered: NOT the same as zero came;
 *           'taken'      there are figures.
 * Every day is 'none' where the Junior Church tables do not exist.
 *
 * @param list<string> $dates
 */
function jc_day_counts(PDO $pdo, array $dates): array
{
    $out = [];
    foreach ($dates as $date) {
        $date = substr((string) $date, 0, 10);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) {
            $out[$date] = JC_DAY_NONE;
        }
    }
    if (!$out || !jc_columns_ready($pdo, 'junior_church_services', ['id', 'service_date'])
        || !jc_columns_ready($pdo, 'junior_church_attendance', ['service_id', 'child_id', 'status'])) {
        return $out;
    }
    $days = array_keys($out);
    $in = implode(', ', array_fill(0, count($days), '?'));

    $visitors = jc_visitors_ready($pdo) ? 'SUM(s.visitor_count)' : 'NULL';
    $stmt = $pdo->prepare("SELECT DATE(s.service_date) AS class_day, $visitors AS visitors
                             FROM junior_church_services s WHERE DATE(s.service_date) IN ($in)
                            GROUP BY DATE(s.service_date)");
    $stmt->execute($days);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $day = substr((string) $row['class_day'], 0, 10);
        $out[$day]['state'] = $row['visitors'] === null ? 'not_taken' : 'taken';   // 0 is an answer, NULL is not
        $out[$day]['visitors'] = (int) $row['visitors'];
    }

    $stmt = $pdo->prepare("SELECT DATE(s.service_date) AS class_day, COUNT(DISTINCT a.child_id) AS children
                             FROM junior_church_attendance a JOIN junior_church_services s ON s.id = a.service_id
                            WHERE a.status = 'Present' AND DATE(s.service_date) IN ($in)
                            GROUP BY DATE(s.service_date)");
    $stmt->execute($days);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $day = substr((string) $row['class_day'], 0, 10);
        $out[$day]['state'] = 'taken';
        $out[$day]['children'] = (int) $row['children'];
    }

    foreach ($out as &$d) {
        $d['total'] = $d['children'] + $d['visitors'];
    }
    unset($d);
    return $out;
}

// --------------------------------------------------------------------------
// The Sunday reminder
// --------------------------------------------------------------------------

/** Which reminder is due at $now (Lagos time): 'morning', 'noon' or null. Sundays only. */
function jc_reminder_due(DateTimeImmutable $now): ?string
{
    if ($now->format('w') !== '0') {
        return null;
    }
    $time = $now->format('H:i');
    foreach (JC_REMINDERS as $kind => [$from, $until]) {
        if ($time >= $from && $time < $until) {
            return $kind;
        }
    }
    return null;
}

/**
 * Who hears the Sunday reminder: the live seats of Junior Church's own
 * department. IDI owns this module as well, for oversight, so a department
 * that also owns the 'idi' module is left out unless it is the only owner.
 *
 * @return list<int> user ids
 */
function jc_reminder_team(PDO $pdo): array
{
    if (!perm_ready($pdo)) {
        return [];
    }
    $owners = perm_module_owners($pdo);
    $mine = array_filter($owners['junior_church'] ?? [], static fn (int $d): bool => $d > 0);
    $ids = [];
    foreach (array_diff($mine, $owners['idi'] ?? []) ?: $mine as $dept) {
        foreach (perm_live_seats($pdo, null, perm_today(), $dept) as $seat) {
            $ids[$seat['user_id']] = true;
        }
    }
    $ids = array_keys($ids);
    sort($ids);
    return $ids;
}

/**
 * Reminds the whole Junior Church team to take attendance (owner, 25 Dec 2026):
 * every Sunday at 09:00, and again at 12:00 only while nothing is recorded for
 * the day. One bell row each, which push_fanout() turns into a push; the claim
 * in junior_church_reminders and the rows commit together, so a reminder goes
 * once however often (or twice at once) this runs. Nothing before the
 * migration. Called every 5 minutes by cron/automation_tick.php.
 *
 * $opts: now (DateTimeImmutable), dry_run (bool), team (list<int>, for tests).
 * @return array{kind: ?string, sent: int, reason: string}
 */
function jc_reminders_run(PDO $pdo, array $opts = []): array
{
    $lagos = new DateTimeZone('Africa/Lagos');
    $now = ($opts['now'] ?? null) instanceof DateTimeImmutable ? $opts['now']->setTimezone($lagos) : new DateTimeImmutable('now', $lagos);
    $kind = jc_reminder_due($now);
    $done = static fn (string $reason, int $sent = 0): array => ['kind' => $kind, 'sent' => $sent, 'reason' => $reason];
    if ($kind === null) {
        return $done('not due');
    }
    if (!jc_columns_ready($pdo, 'junior_church_reminders', ['remind_on', 'kind'])) {
        return $done('migration pending');
    }
    $today = $now->format('Y-m-d');
    $sent = $pdo->prepare('SELECT 1 FROM junior_church_reminders WHERE remind_on = ? AND kind = ?');
    $sent->execute([$today, $kind]);
    if ($sent->fetchColumn()) {
        return $done('already sent');
    }
    $day = jc_day_counts($pdo, [$today])[$today];
    // Visitors counted but no registered child clocked in: the sheet was left half done.
    if ($kind === 'noon' && $day['state'] === 'taken' && ($day['children'] > 0 || $day['visitors'] === 0)) {
        return $done('attendance is taken');
    }
    $team = array_values(array_unique(array_map('intval', $opts['team'] ?? jc_reminder_team($pdo))));
    if (!$team) {
        return $done('nobody on the team');
    }
    if (!empty($opts['dry_run'])) {
        return $done('dry run', count($team));
    }

    [$title, $message] = jc_reminder_words($kind, $day['state'] !== 'none');
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO junior_church_reminders (remind_on, kind, people, sent_at) VALUES (?, ?, ?, ?)')
            ->execute([$today, $kind, count($team), $now->format('Y-m-d H:i:s')]);
    } catch (PDOException $e) {
        $pdo->rollBack();
        if ((string) $e->getCode() === '23000') {
            return $done('already sent');   // another run claimed it a moment ago
        }
        throw $e;
    }
    try {
        $bell = $pdo->prepare("INSERT INTO system_notifications (user_id, title, message, link_url) VALUES (?, ?, ?, '/modules/junior_church/#tab=services')");
        foreach ($team as $uid) {
            $bell->execute([$uid, $title, $message]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();   // the claim goes too: the next run tries again
        throw $e;
    }
    return $done('sent', count($team));
}

/** [title, one line] of a reminder; $logged: today's class is on the list already. */
function jc_reminder_words(string $kind, bool $logged): array
{
    $first = $logged ? '' : 'Log today\'s class, then ';
    if ($kind === 'noon') {
        return ['Attendance not taken yet', ucfirst($first . 'clock in the children who came today.')];
    }
    return ['Junior Church attendance', ucfirst($first . 'clock the children in as they arrive.')];
}

/** The last ten digits of a phone number: 0803…, +234 803… and 234803… match. */
function jc_phone_key(string $phone): string
{
    return substr((string) preg_replace('/\D/', '', $phone), -10);
}

/**
 * A new guardian for "Send to Embrace": first name, last name, phone, where
 * they live and gender are required (owner, 13 Dec 2026), email optional.
 * Returns ['ok' => true, 'fields' => [...]] or ['ok' => false, 'field' => …, 'message' => …].
 */
function jc_guardian_check(array $in): array
{
    $get = static fn (string $k): string => is_string($in[$k] ?? null) ? trim((string) preg_replace('/\s+/u', ' ', $in[$k])) : '';
    $first = $get('first_name');
    $last = $get('last_name');
    $phone = $get('phone');
    $address = $get('physical_address');
    $gender = $get('gender');
    $email = strtolower($get('email'));

    foreach (['first_name' => [$first, 'first name'], 'last_name' => [$last, 'last name']] as $field => [$v, $label]) {
        if ($v === '') {
            return ['ok' => false, 'field' => $field, 'message' => 'Enter the ' . $label . '.'];
        }
        if (mb_strlen($v) > 50) {
            return ['ok' => false, 'field' => $field, 'message' => 'Keep the ' . $label . ' to 50 characters.'];
        }
    }
    $digits = (string) preg_replace('/\D/', '', $phone);
    if ($phone === '' || strlen($digits) < 9 || strlen($digits) > 15 || !preg_match('/^\+?[0-9 ().\-]+$/', $phone)) {
        return ['ok' => false, 'field' => 'phone', 'message' => 'Enter a phone number of 9 to 15 digits.'];
    }
    if ($address === '') {
        return ['ok' => false, 'field' => 'physical_address', 'message' => 'Enter where they live. Area and street is enough.'];
    }
    if (mb_strlen($address) > 255) {
        return ['ok' => false, 'field' => 'physical_address', 'message' => 'Keep the address to 255 characters.'];
    }
    if (!in_array($gender, JC_GUARDIAN_GENDERS, true)) {
        return ['ok' => false, 'field' => 'gender', 'message' => 'Choose Male or Female.'];
    }
    if ($email !== '') {
        if (mb_strlen($email) > 100 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'field' => 'email', 'message' => 'Check the email, or leave it empty.'];
        }
        if (str_ends_with($email, '@hodlc.com') || preg_match('/[@.]hodlekki\.org$/', $email)) {
            return ['ok' => false, 'field' => 'email', 'message' => 'Use their personal email, not a church one.'];
        }
    }

    return ['ok' => true, 'fields' => [
        'first_name' => $first, 'last_name' => $last, 'phone' => $phone,
        'physical_address' => $address, 'gender' => $gender, 'email' => $email !== '' ? $email : null,
    ]];
}

/** The member already holding this phone number (last ten digits), or null. */
function jc_member_by_phone(PDO $pdo, string $phone): ?array
{
    $key = jc_phone_key($phone);
    if (strlen($key) < 9) {
        return null;
    }
    $clean = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '(', ''), ')', ''), '+', ''), '.', '')";
    $stmt = $pdo->prepare("SELECT id, first_name, last_name, phone FROM users WHERE {$clean} LIKE ? LIMIT 1");
    $stmt->execute(['%' . $key . '%']);   // as the Events desk matches (att_phone_matches_sql)
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Creates the guardian as a first timer in the Embrace queue. Optional columns
 * left empty keep their defaults (embrace_connect_insert()). Returns the new
 * user id. Callers check jc_guardian_check() and jc_member_by_phone() first.
 */
function jc_guardian_create(PDO $pdo, array $fields): int
{
    require_once __DIR__ . '/embrace_helpers.php';
    [$sql, $params] = embrace_connect_insert([
        'first_name'        => $fields['first_name'],
        'last_name'         => $fields['last_name'],
        'email'             => $fields['email'] ?? null,
        'phone'             => $fields['phone'],
        'gender'            => $fields['gender'],
        'physical_address'  => $fields['physical_address'],
        'spiritual_status'  => '1st_Timer',
        'attendance_status' => 'New',
        'comments'          => 'Added as a guardian from Junior Church. Embrace to complete the rest.',
        'qr_code_hash'      => hash('sha256', bin2hex(random_bytes(16)) . $fields['phone']),
    ]);
    $pdo->prepare($sql)->execute($params);
    return (int) $pdo->lastInsertId();
}
