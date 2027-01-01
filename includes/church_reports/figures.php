<?php
// /includes/church_reports/figures.php
//
// What the app counted in a period, asked the way the module that owns each
// number asks it:
//   Sunday, midweek   dash_sunday_counts(): one per person per day, QR guests,
//                     and Junior Church beside main church
//   first timers      people's Sundays, assim_attendance_union_sql()
//   workers           the Departments roster, not the 'Worker' label
//   outreach          reach_leads, with Reach's own funnel stages
// Only totals leave here: no name of a person is ever read into a report.
// Portable SQL (tests/church_reports/run.php runs it on SQLite); dates come in
// from PHP. A module whose tables are missing gives nulls or no rows.

/** Event kinds the Events section leaves out: the services, and small regular meetings. */
const CR_NOT_EVENTS = ['Sunday_Service', 'Midweek_Service', 'Tribe_Meeting', 'Department_Meeting', 'Academy_Class'];
const CR_EVENTS_MAX = 60;
const CR_TESTIMONIES_MAX = 3;
const CR_TESTIMONY_CHARS = 420;

function cr_avg(array $values): ?int
{
    return $values === [] ? null : (int) round(array_sum($values) / count($values));
}

function cr_marks(array $list): string
{
    return implode(',', array_fill(0, count($list), '?'));
}

/**
 * All rows of a query, or [] where MySQL says a table or column it needs is
 * not there yet. Any other failure is thrown: a report must never be made
 * with figures quietly missing.
 */
function cr_rows(PDO $pdo, string $sql, array $params = []): array
{
    try {
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        if (!in_array((string) $e->getCode(), ['42S02', '42S22'], true)) {
            throw $e;
        }
        error_log('[church-reports] ' . $e->getMessage());
        return [];
    }
}

/**
 * Each day in [from, to] a service of $category was recorded:
 * ['2026-12-06' => ['church' => 254, 'junior' => 51]], either one null when
 * it was not taken. A day with nobody marked is left out: it was not
 * recorded, not empty. A Sunday only Junior Church was taken on is kept.
 */
function cr_service_days(PDO $pdo, string $category, string $from, string $to): array
{
    $dates = array_map(static fn ($r) => substr((string) $r['d'], 0, 10), cr_rows($pdo,
        "SELECT DISTINCT DATE(event_date) AS d FROM events
          WHERE REPLACE(event_category, ' ', '_') = ? AND DATE(event_date) BETWEEN ? AND ? ORDER BY d", [$category, $from, $to]));
    $sunday = $category === DASH_SUNDAY_CATEGORY;
    if ($sunday && ladder_probe($pdo, 'SELECT service_date FROM junior_church_services LIMIT 0')) {
        foreach (cr_rows($pdo, 'SELECT DISTINCT service_date AS d FROM junior_church_services WHERE service_date BETWEEN ? AND ?', [$from, $to]) as $r) {
            if (date('w', strtotime((string) $r['d'])) === '0') {
                $dates[] = substr((string) $r['d'], 0, 10);
            }
        }
        $dates = array_values(array_unique($dates));
        sort($dates);
    }
    $out = [];
    foreach (dash_sunday_counts($pdo, $dates, $category) as $day => $c) {
        $junior = $c['junior_state'] === 'taken' ? $c['junior'] : null;
        if ($c['church'] > 0 || ($sunday && (int) $junior > 0)) {
            $out[$day] = ['church' => $c['church'] ?: null, 'junior' => $junior];
        }
    }
    return $out;
}

/** People at each event, main church: [event id => people]. */
function cr_event_people(PDO $pdo, array $ids): array
{
    $ids = array_values(array_unique(array_map('intval', $ids)));
    if ($ids === []) {
        return [];
    }
    $in = cr_marks($ids);
    $out = array_fill_keys($ids, 0);
    foreach (cr_rows($pdo, "SELECT t.event_id, COUNT(*) AS n FROM (
            SELECT event_id, user_id FROM attendance WHERE status = 'Present' AND user_id IS NOT NULL AND event_id IN ($in)
            UNION SELECT event_id, user_id FROM checkins WHERE user_id IS NOT NULL AND event_id IN ($in)) t GROUP BY t.event_id",
        array_merge($ids, $ids)) as $r) {
        $out[(int) $r['event_id']] += (int) $r['n'];
    }
    foreach (cr_rows($pdo, "SELECT event_id, COUNT(DISTINCT NULLIF(TRIM(phone), '')) AS phones,
                   SUM(CASE WHEN phone IS NULL OR TRIM(phone) = '' THEN 1 ELSE 0 END) AS no_phone
              FROM checkins WHERE user_id IS NULL AND event_id IN ($in) GROUP BY event_id", $ids) as $r) {
        $out[(int) $r['event_id']] += (int) $r['phones'] + (int) $r['no_phone'];
    }
    return $out;
}

/** Days with two Sunday services: [day => [people at the 1st, people at the 2nd]]. */
function cr_double_sundays(PDO $pdo, string $from, string $to): array
{
    $byDay = [];
    foreach (cr_rows($pdo, "SELECT id, DATE(event_date) AS d FROM events WHERE REPLACE(event_category, ' ', '_') = 'Sunday_Service'
                             AND DATE(event_date) BETWEEN ? AND ? ORDER BY event_date, id", [$from, $to]) as $r) {
        $byDay[substr((string) $r['d'], 0, 10)][] = (int) $r['id'];
    }
    $byDay = array_filter($byDay, static fn (array $ids): bool => count($ids) > 1);
    $people = cr_event_people($pdo, array_merge(...array_values($byDay)));
    $out = [];
    foreach ($byDay as $day => $ids) {
        // An event nobody was marked at is a duplicate, not a second service.
        $held = array_values(array_filter(array_map(static fn (int $id): int => $people[$id] ?? 0, $ids)));
        if (count($held) >= 2) {
            $out[$day] = [$held[0], $held[1]];
        }
    }
    return $out;
}

/**
 * "Their status was one of $in" before the first change in their history that
 * $after picks (ladder_status_at_sql()'s rule), or is now when there is none.
 * Two conditions, not one COALESCE: the two columns' collations differ, and
 * MariaDB refuses to compare the mix. $after is used twice, so are its values.
 */
function cr_status_sql(PDO $pdo, string $in, string $after = ''): string
{
    return ladder_ready($pdo)
        ? "((SELECT h.from_status FROM user_status_history h WHERE h.user_id = u.id $after ORDER BY h.changed_at, h.id LIMIT 1) IN ($in)
            OR (u.spiritual_status IN ($in) AND NOT EXISTS (SELECT 1 FROM user_status_history h WHERE h.user_id = u.id $after)))"
        : "u.spiritual_status IN ($in)";
}

/**
 * Every newcomer's Sundays up to $to, oldest first: [user id => [day, …]].
 * A newcomer is someone who started as a timer (before the Sunday ladder or a
 * screen moved them on) or whom Embrace followed up (not a member it was asked
 * to check on); their first recorded Sunday is the day they were a first
 * timer. A first timer who was registered and never clocked in on a Sunday
 * counts once, on the day they were registered.
 */
function cr_newcomer_sundays(PDO $pdo, string $to): array
{
    $started = cr_status_sql($pdo, "'1st_Timer', '2nd_Timer', '3rd_Timer'");
    $embrace = ladder_probe($pdo, 'SELECT visitor_id FROM embrace_followups LIMIT 0')
        ? 'OR EXISTS (SELECT 1 FROM embrace_followups f WHERE f.visitor_id = u.id'
            . (ladder_probe($pdo, 'SELECT followup_notes FROM embrace_followups LIMIT 0') ? " AND COALESCE(f.followup_notes, '') NOT LIKE 'SYSTEM FLAG%'" : '') . ')' : '';
    $out = [];
    foreach (cr_rows($pdo, 'SELECT x.user_id, x.attended_on FROM ' . assim_attendance_union_sql([DASH_SUNDAY_CATEGORY]) . " x
                             JOIN users u ON u.id = x.user_id
                            WHERE ($started $embrace)
                            ORDER BY x.user_id, x.attended_on") as $r) {
        $out[(int) $r['user_id']][substr((string) $r['attended_on'], 0, 10)] = true;
    }
    foreach (cr_rows($pdo, 'SELECT u.id, u.created_at FROM users u WHERE DATE(u.created_at) <= ? AND ' . cr_status_sql($pdo, "'1st_Timer'"), [$to]) as $r) {
        $out[(int) $r['id']] ??= [substr((string) $r['created_at'], 0, 10) => true];
    }
    // Only now drop what came later: someone whose first Sunday is still ahead is that period's first timer, not this one's.
    $out = array_filter(array_map(static fn (array $days): array => array_filter($days, static fn (string $d): bool => $d <= $to, ARRAY_FILTER_USE_KEY), $out));
    return array_map('array_keys', $out);
}

/** Where follow-up stands for these people, from each one's latest follow-up. */
function cr_followup_states(PDO $pdo, array $ids): ?array
{
    if (!ladder_probe($pdo, 'SELECT visitor_id FROM embrace_followups LIMIT 0')) {
        return null;
    }
    $out = ['spoken' => 0, 'open' => 0, 'unreachable' => 0, 'none' => count($ids)];
    foreach (array_chunk($ids, 500) as $chunk) {
        foreach (cr_rows($pdo, 'SELECT f.status FROM embrace_followups f JOIN (SELECT MAX(id) AS id FROM embrace_followups
                                 WHERE visitor_id IN (' . cr_marks($chunk) . ') GROUP BY visitor_id) l ON l.id = f.id', $chunk) as $r) {
            $out['none']--;
            $out[['Completed' => 'spoken', 'Unreachable' => 'unreachable'][$r['status']] ?? 'open']++;
        }
    }
    return $out;
}

/**
 * Everybody on the register at the end of the period who is still with us, by
 * status, gender and age, and how many were added in each of $buckets. Statuses
 * are null when the status history does not reach back that far.
 * @return array{status:?array, gender:array, ages:array, added:array}
 */
function cr_people(PDO $pdo, string $to, array $buckets, string $today): array
{
    $cols = 'id, spiritual_status, created_at';
    foreach (['gender', 'dob', 'attendance_status'] as $c) {
        $cols .= ', ' . (ladder_probe($pdo, "SELECT $c FROM users LIMIT 0") ? $c : "NULL AS $c");
    }
    $later = [];
    $known = true;
    if ($to < $today) {
        $first = ladder_ready($pdo) ? cr_rows($pdo, 'SELECT MIN(changed_at) AS d FROM user_status_history') : [];
        $known = $first !== [] && $first[0]['d'] !== null && substr((string) $first[0]['d'], 0, 10) <= $to;
        foreach ($known ? cr_rows($pdo, 'SELECT user_id, from_status FROM user_status_history WHERE DATE(changed_at) > ? ORDER BY changed_at, id', [$to]) : [] as $r) {
            $later[(int) $r['user_id']] ??= (string) $r['from_status'];
        }
    }
    $status = ['member' => 0, 'worker' => 0, 'pastor' => 0, 'first' => 0, 'second' => 0, 'third' => 0, 'visitor' => 0, 'other' => 0];
    $names = ['Member' => 'member', 'Worker' => 'worker', 'Pastor' => 'pastor', '1st_Timer' => 'first', '2nd_Timer' => 'second', '3rd_Timer' => 'third', 'Visitor' => 'visitor'];
    $gender = ['female' => 0, 'male' => 0, 'none' => 0];
    $ages = ['u18' => 0, 'u31' => 0, 'u46' => 0, 'u61' => 0, 'over' => 0, 'none' => 0];
    $added = array_fill_keys(array_column($buckets, 'key'), 0);
    $opened = $to;
    foreach (cr_rows($pdo, "SELECT $cols FROM users WHERE DATE(created_at) <= ?", [$to]) as $u) {
        $day = substr((string) $u['created_at'], 0, 10);
        $opened = min($opened, $day);
        foreach ($buckets as $b) {
            if ($day >= $b['from'] && $day <= $b['to']) {
                $added[$b['key']]++;
            }
        }
        if (in_array($u['attendance_status'], ['Relocated', 'Attends_Another_Church'], true)) {
            continue;
        }
        $status[$names[$later[(int) $u['id']] ?? (string) $u['spiritual_status']] ?? 'other']++;
        $gender[['Female' => 'female', 'Male' => 'male'][(string) $u['gender']] ?? 'none']++;
        $born = substr((string) $u['dob'], 0, 10);
        $age = preg_match('/^(19|20)\d\d-\d\d-\d\d$/D', $born) && $born <= $to ? (int) floor(((int) str_replace('-', '', $to) - (int) str_replace('-', '', $born)) / 10000) : -1;
        $ages[$age < 0 || $age > 105 ? 'none' : ($age < 18 ? 'u18' : ($age < 31 ? 'u31' : ($age < 46 ? 'u46' : ($age < 61 ? 'u61' : 'over'))))]++;
    }
    foreach (CR_WITHIN_MEMBERS as $k) {
        $status['member'] += $status[$k];
    }
    foreach ($buckets as $b) {
        if ($b['to'] < $opened) {
            $added[$b['key']] = null;   // before the register was started
        }
    }
    return ['status' => $known ? $status : null, 'gender' => $gender, 'ages' => $ages, 'added' => $added];
}

/** How these first timers found us: [[name, people], ...], the most first. */
function cr_sources(PDO $pdo, array $ids): array
{
    if ($ids === [] || !ladder_probe($pdo, 'SELECT invitation_source FROM users LIMIT 0')) {
        return [];
    }
    $names = ['Self_Discovery' => 'Found us themselves', 'Church_Member' => 'Invited by a member', 'Social_Media' => 'Social media', 'Flyer_Billboard' => 'Flyer or billboard'];
    $out = [];
    foreach (array_chunk($ids, 500) as $chunk) {
        foreach (cr_rows($pdo, 'SELECT invitation_source AS s, COUNT(*) AS n FROM users WHERE id IN (' . cr_marks($chunk) . ') GROUP BY invitation_source', $chunk) as $r) {
            $name = trim((string) $r['s']) === '' ? 'Not recorded' : ($names[$r['s']] ?? 'Another way');
            $out[$name] = ($out[$name] ?? 0) + (int) $r['n'];
        }
    }
    arsort($out);
    return array_keys($out) === ['Not recorded'] ? [] : array_map(static fn ($name, $n) => ['name' => $name, 'people' => $n], array_keys($out), $out);
}

/** Church events and Special Events in the period, oldest first. */
function cr_events(PDO $pdo, string $from, string $to): array
{
    $rows = cr_rows($pdo, "SELECT id, title, event_category, DATE(event_date) AS d FROM events
                            WHERE REPLACE(event_category, ' ', '_') NOT IN (" . cr_marks(CR_NOT_EVENTS) . ')
                              AND DATE(event_date) BETWEEN ? AND ? ORDER BY event_date, id', array_merge(CR_NOT_EVENTS, [$from, $to]));
    $people = cr_event_people($pdo, array_column($rows, 'id'));
    $signed = [];
    if ($rows !== [] && ladder_probe($pdo, 'SELECT event_id FROM event_registrations LIMIT 0')) {
        $ids = array_map('intval', array_column($rows, 'id'));
        foreach (cr_rows($pdo, 'SELECT event_id, COUNT(*) AS n FROM event_registrations WHERE event_id IN (' . cr_marks($ids) . ') GROUP BY event_id', $ids) as $r) {
            $signed[(int) $r['event_id']] = (int) $r['n'];
        }
    }
    $out = [];
    foreach ($rows as $r) {
        $out[] = ['date' => substr((string) $r['d'], 0, 10), 'title' => trim((string) $r['title']),
            'type' => $r['event_category'] === 'Workers_Meeting' ? "Workers' Meeting" : trim(str_replace('_', ' ', (string) $r['event_category'])),
            'registered' => $signed[(int) $r['id']] ?? null, 'people' => ($people[(int) $r['id']] ?? 0) ?: null];
    }
    if (ladder_probe($pdo, 'SELECT starts_at FROM se_events LIMIT 0')) {
        foreach (cr_rows($pdo, "SELECT e.title, DATE(e.starts_at) AS d,
                    (SELECT COUNT(DISTINCT c.registration_id) FROM se_checkins c WHERE c.event_id = e.id AND c.is_test = 0) AS n,
                    (SELECT COUNT(*) FROM se_registrations g WHERE g.event_id = e.id AND g.is_test = 0 AND g.status IN ('confirmed', 'waitlisted')) AS signed
                   FROM se_events e WHERE e.status IN ('published', 'archived') AND DATE(e.starts_at) BETWEEN ? AND ?", [$from, $to]) as $r) {
            $day = substr((string) $r['d'], 0, 10);
            $twin = null;   // the same night is often in Events too: keep one, with the fuller count
            foreach ($out as $i => $o) {
                if ($o['date'] === $day && mb_strtolower($o['title']) === mb_strtolower(trim((string) $r['title']))) {
                    $twin = $i;
                }
            }
            if ($twin !== null) {
                $out[$twin]['people'] = max((int) $out[$twin]['people'], (int) $r['n']) ?: null;
                $out[$twin]['registered'] = max((int) $out[$twin]['registered'], (int) $r['signed']) ?: null;
                continue;
            }
            $out[] = ['date' => $day, 'title' => trim((string) $r['title']), 'type' => 'Special Event', 'registered' => (int) $r['signed'] ?: null, 'people' => (int) $r['n'] ?: null];
        }
        usort($out, static fn ($a, $b) => $a['date'] <=> $b['date']);
    }
    return $out;
}

/**
 * Workers at the end of the period: people, each department's, how many serve
 * in more than one, and how many are called Worker with no department. The
 * live roster while its ministry year runs (or when no year covers that day),
 * else the roster kept for the year that did.
 *
 * A year that has ended is read from its own rows even before anybody rolls it
 * over: the night it ends, permissions_daily.php stands every seat down
 * (is_active = 0), and the live roster then says nobody serves anywhere.
 * That emptied this section of the first annual report (1 Jan 2027, 00:10).
 * $past: for the period before, which a year's roster can only answer for on
 * the day that year ended.
 * @return array{people:int, departments:list<array>, more:int, unplaced:int}|null
 */
function cr_workers(PDO $pdo, string $end, string $today, bool $past = false): ?array
{
    $years = ladder_probe($pdo, 'SELECT ministry_year_id FROM user_departments LIMIT 0')
        ? cr_rows($pdo, 'SELECT id, end_date, is_active FROM ministry_years WHERE start_date <= ? AND end_date >= ? ORDER BY is_active DESC, id DESC LIMIT 1', [$end, $end]) : [];
    $ends = substr((string) ($years[0]['end_date'] ?? ''), 0, 10);
    $live = $years === [] || ((int) $years[0]['is_active'] === 1 && $ends >= $today);
    if ($past && ($live || $ends > $end)) {
        return null;
    }
    if ($live) {
        $on = dash_roster_live_sql($pdo, 'ud');
        $people = dash_workforce($pdo);
        $rows = dash_workforce_by_department($pdo);
    } else {
        $on = "(ud.ministry_year_id = " . (int) $years[0]['id'] . " AND ud.roster_status = 'Active')";
        $people = (int) (cr_rows($pdo, "SELECT COUNT(DISTINCT ud.user_id) AS n FROM user_departments ud WHERE $on")[0]['n'] ?? 0);
        $rows = cr_rows($pdo, "SELECT d.name, COUNT(DISTINCT ud.user_id) AS people FROM user_departments ud JOIN departments d ON d.id = ud.department_id
                                WHERE $on GROUP BY d.id, d.name ORDER BY people DESC, d.name");
    }
    if ($people === 0) {
        return null;   // no roster was kept: unknown, not a church where nobody serves
    }
    $more = cr_rows($pdo, "SELECT COUNT(*) AS n FROM (SELECT ud.user_id FROM user_departments ud WHERE $on GROUP BY ud.user_id HAVING COUNT(DISTINCT ud.department_id) > 1) t");
    [$status, $params] = cr_status_on($pdo, "'Worker'", $end);
    $unplaced = cr_rows($pdo, "SELECT COUNT(*) AS n FROM users u WHERE DATE(u.created_at) <= ? AND $status " . cr_still_here_sql($pdo)
        . " AND NOT EXISTS (SELECT 1 FROM user_departments ud WHERE ud.user_id = u.id AND $on)", array_merge([$end], $params));
    return ['people' => $people, 'departments' => array_map(static fn ($r) => ['name' => (string) $r['name'], 'people' => (int) $r['people']], $rows),
        'more' => (int) ($more[0]['n'] ?? 0), 'unplaced' => (int) ($unplaced[0]['n'] ?? 0)];
}

/** "Their status at the end of $day was one of $in", with its values. */
function cr_status_on(PDO $pdo, string $in, string $day): array
{
    return [cr_status_sql($pdo, $in, 'AND DATE(h.changed_at) > ?'), ladder_ready($pdo) ? [$day, $day] : []];
}

/** "AND they have not moved away or joined another church", for users aliased u. */
function cr_still_here_sql(PDO $pdo): string
{
    return ladder_probe($pdo, 'SELECT attendance_status FROM users LIMIT 0')
        ? "AND COALESCE(u.attendance_status, '') NOT IN ('Relocated', 'Attends_Another_Church')" : '';
}

/** People who are Member, Worker or Pastor at the end of $day, and still with us. Null when their history does not reach back. */
function cr_members(PDO $pdo, string $day, string $today): ?int
{
    if ($day < $today) {
        $first = ladder_ready($pdo) ? cr_rows($pdo, 'SELECT MIN(changed_at) AS d FROM user_status_history') : [];
        if ($first === [] || $first[0]['d'] === null || substr((string) $first[0]['d'], 0, 10) > $day) {
            return null;
        }
    }
    [$status, $params] = cr_status_on($pdo, "'Member', 'Worker', 'Pastor'", $day);
    $r = cr_rows($pdo, "SELECT COUNT(*) AS n FROM users u WHERE DATE(u.created_at) <= ? AND $status " . cr_still_here_sql($pdo), array_merge([$day], $params));
    return $r === [] ? null : (int) $r[0]['n'];
}

/** People who became a Member in the period; null when the status history starts after it did. */
function cr_new_members(PDO $pdo, string $from, string $to): ?int
{
    if (!ladder_ready($pdo)) {
        return null;
    }
    $first = cr_rows($pdo, 'SELECT MIN(changed_at) AS d FROM user_status_history');
    if ($first === [] || $first[0]['d'] === null || substr((string) $first[0]['d'], 0, 10) > $from) {
        return null;
    }
    $r = cr_rows($pdo, "SELECT COUNT(DISTINCT user_id) AS n FROM user_status_history WHERE to_status = 'Member'
                         AND from_status NOT IN ('Worker', 'Pastor') AND DATE(changed_at) BETWEEN ? AND ?", [$from, $to]);
    return (int) ($r[0]['n'] ?? 0);
}

/** Courses, and tests that stand alone (the test's "completed" passed it). @return list<array{title:string, kind:string, enrolled:int, completed:int}> */
function cr_trainings(PDO $pdo, string $from, string $to): array
{
    if (!ladder_probe($pdo, 'SELECT completed_at FROM training_enrolments LIMIT 0')) {
        return [];
    }
    return array_map(static fn ($r) => ['title' => (string) $r['title'], 'kind' => $r['kind'] === 'test' ? CR_TEST : 'Course', 'enrolled' => (int) $r['enrolled'], 'completed' => (int) $r['completed']],
        cr_rows($pdo, "SELECT s.* FROM (SELECT t.id, t.title, t.kind,
                    SUM(CASE WHEN DATE(e.created_at) BETWEEN ? AND ? THEN 1 ELSE 0 END) AS enrolled,
                    SUM(CASE WHEN e.completed_at IS NOT NULL AND DATE(e.completed_at) BETWEEN ? AND ? THEN 1 ELSE 0 END) AS completed
                  FROM trainings t JOIN training_enrolments e ON e.training_id = t.id
                 WHERE e.status <> 'withdrawn' GROUP BY t.id, t.title, t.kind) s
                WHERE s.enrolled > 0 OR s.completed > 0 ORDER BY s.enrolled DESC, s.title", [$from, $to, $from, $to]));
}

/** Reach's funnel for people met in the period, and each day's count; null without Reach. */
function cr_outreach(PDO $pdo, string $from, string $to): ?array
{
    if (!ladder_probe($pdo, 'SELECT pushed_to_embrace_at FROM reach_leads LIMIT 0')) {
        return null;
    }
    $days = [];
    foreach (cr_rows($pdo, 'SELECT DATE(created_at) AS d, COUNT(*) AS n FROM reach_leads WHERE DATE(created_at) BETWEEN ? AND ? GROUP BY DATE(created_at)', [$from, $to]) as $r) {
        $days[substr((string) $r['d'], 0, 10)] = (int) $r['n'];
    }
    $f = cr_rows($pdo, "SELECT COUNT(*) AS met,
               SUM(CASE WHEN EXISTS (SELECT 1 FROM reach_follow_ups f WHERE f.lead_id = l.id AND f.outcome = 'Reached') THEN 1 ELSE 0 END) AS spoken,
               SUM(CASE WHEN l.will_attend_church = 1 OR EXISTS (SELECT 1 FROM reach_follow_ups f WHERE f.lead_id = l.id AND f.outcome = 'Promised_Church') THEN 1 ELSE 0 END) AS promised,
               SUM(CASE WHEN l.pushed_to_embrace_at IS NOT NULL THEN 1 ELSE 0 END) AS came
          FROM reach_leads l WHERE DATE(l.created_at) BETWEEN ? AND ?", [$from, $to]);
    return ['days' => $days, 'funnel' => array_map('intval', $f[0] ?? ['met' => 0, 'spoken' => 0, 'promised' => 0, 'came' => 0])];
}

/** Published testimonies: how many, and up to three public ones to quote, unsigned. */
function cr_testimonies(PDO $pdo, string $from, string $to): array
{
    if (!ladder_probe($pdo, 'SELECT privacy_level FROM testimonies LIMIT 0')) {
        return [null, []];
    }
    $n = cr_rows($pdo, "SELECT COUNT(*) AS n FROM testimonies WHERE status = 'Published' AND DATE(created_at) BETWEEN ? AND ?", [$from, $to]);
    $quotes = [];
    foreach (cr_rows($pdo, "SELECT content_text FROM testimonies WHERE status = 'Published' AND privacy_level = 'Public'
                             AND content_text IS NOT NULL AND DATE(created_at) BETWEEN ? AND ?
                             ORDER BY is_selected_for_service DESC, created_at DESC LIMIT 20", [$from, $to]) as $r) {
        $text = html_entity_decode(strip_tags((string) preg_replace('~<(br|/p|/li)\b[^>]*>~i', ' ', (string) $r['content_text'])), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if (mb_strlen($text) > CR_TESTIMONY_CHARS) {
            $text = rtrim((string) preg_replace('/\s+\S*$/u', '', mb_substr($text, 0, CR_TESTIMONY_CHARS)), ' ,;:') . '…';
        }
        if ($text !== '') {
            $quotes[] = ['text' => $text, 'by' => 'A church member'];
        }
        if (count($quotes) === CR_TESTIMONIES_MAX) {
            break;
        }
    }
    return [(int) ($n[0]['n'] ?? 0), $quotes];
}

/** The attendance, first-timer and outreach figures of a period, per bucket and overall. */
function cr_core(PDO $pdo, array $p, string $today): array
{
    $to = min($p['end'], $today);
    $sundays = cr_service_days($pdo, DASH_SUNDAY_CATEGORY, $p['start'], $to);
    $midweeks = cr_service_days($pdo, 'Midweek_Service', $p['start'], $to);
    $doubles = cr_double_sundays($pdo, $p['start'], $to);
    $people = cr_newcomer_sundays($pdo, $to);
    $reach = cr_outreach($pdo, $p['start'], $to);

    $attendance = $services = $newcomers = $outreach = [];
    foreach (cr_buckets($p) as $b) {
        $in = static fn (string $day): bool => $day >= $b['from'] && $day <= $b['to'];
        $s = array_filter($sundays, $in, ARRAY_FILTER_USE_KEY);
        $m = array_filter($midweeks, $in, ARRAY_FILTER_USE_KEY);
        $d = array_filter($doubles, $in, ARRAY_FILTER_USE_KEY);
        $row = ['key' => $b['key'], 'label' => $b['label']];
        $day = ['main' => array_filter(array_column($s, 'church'), static fn ($v) => $v !== null),
            'junior' => array_filter(array_column($s, 'junior'), static fn ($v) => $v !== null),
            'midweek' => array_map(static fn ($x) => $x['church'] + (int) $x['junior'], $m)];
        // 'exact' is what each average was made from: [people, services]. An average of rounded averages drifts.
        $attendance[] = $row + [
            'sundays' => $s ? count($s) : null, 'main' => cr_avg($day['main']), 'junior' => cr_avg($day['junior']),
            'midweeks' => $m ? count($m) : null, 'midweek' => cr_avg($day['midweek']),
            'exact' => array_map(static fn (array $v): array => [array_sum($v), count($v)], $day)];
        $services[] = $row + ['one' => cr_avg(array_column($d, 0)), 'two' => cr_avg(array_column($d, 1))];
        $nth = [0, 0, 0];
        foreach ($people as $days) {
            foreach ([0, 1, 2] as $i) {
                $nth[$i] += isset($days[$i]) && $in($days[$i]) ? 1 : 0;
            }
        }
        $newcomers[] = $row + ($s || array_sum($nth) ? ['first' => $nth[0], 'second' => $nth[1], 'third' => $nth[2]] : ['first' => null, 'second' => null, 'third' => null]);
        $outreach[] = $row + ['souls' => $reach !== null && $b['from'] <= $today
            ? array_sum(array_filter($reach['days'], $in, ARRAY_FILTER_USE_KEY)) : null];
    }
    $cohort = array_filter($people, static fn (array $days): bool => $days[0] >= $p['start'] && $days[0] <= $to);
    return compact('attendance', 'services', 'newcomers', 'outreach', 'cohort', 'reach');
}

/** An average over buckets: from the services themselves, or for a typed average as many of them as it had. */
function cr_weighted(array $rows, string $value, string $weight): ?int
{
    $sum = $n = 0;
    foreach ($rows as $r) {
        if (isset($r['exact'][$value])) {
            $sum += $r['exact'][$value][0];
            $n += $r['exact'][$value][1];
        } elseif ($r[$value] !== null) {
            $w = max(1, (int) ($r[$weight] ?? 1));
            $sum += $r[$value] * $w;
            $n += $w;
        }
    }
    return $n === 0 ? null : (int) round($sum / $n);
}

/** On how many of the Sundays main church met was Junior Church taken too: [taken, held]. */
function cr_junior_taken(array $rows): array
{
    $taken = $held = 0;
    foreach ($rows as $r) {
        if ($r['main'] === null) {
            continue;
        }
        $n = $r['exact']['main'][1] ?? max(1, (int) $r['sundays']);
        $held += $n;
        $taken += $r['junior'] === null ? 0 : min($n, $r['exact']['junior'][1] ?? $n);
    }
    return [$taken, $held];
}

/**
 * May Junior Church be added to main church over these rows? One class of 4
 * children in a year of 50 Sundays is not 4 more people every Sunday
 * (church_compare_on()'s rule, for an average).
 */
function cr_junior_joins(array $rows): bool
{
    [$taken, $held] = cr_junior_taken($rows);
    return $taken > 0 && $taken >= $held * CR_JUNIOR_SHARE;
}

/** One row's Sunday: main church, with Junior Church when it was there to be added. Null without main church. */
function cr_sunday_of(array $r): ?int
{
    return $r['main'] === null ? null : $r['main'] + (cr_junior_joins([$r]) ? (int) $r['junior'] : 0);
}

/** A column added up; null when no row has a figure. */
function cr_sum(array $rows, string $col): ?int
{
    $v = array_filter(array_column($rows, $col), static fn ($x) => $x !== null);
    return $v === [] ? null : (int) array_sum($v);
}

/**
 * Everything the app can count for a period: [table => rows], in the shape of
 * CR_TABLES. Fixed rows carry 'key' and 'label'.
 */
function cr_figures(PDO $pdo, array $p, string $today): array
{
    $to = min($p['end'], $today);
    $now = cr_core($pdo, $p, $today);
    $pb = cr_period_before($p);
    $was = cr_core($pdo, $pb, $today);
    // Nothing recorded in the period before means unknown, not zero.
    $known = cr_sum($was['attendance'], 'sundays') !== null || $was['cohort'] !== [];

    $row = static fn (string $key, string $label, array $v): array => ['key' => $key, 'label' => $label] + $v;

    // A year is laid over the year before; a month is placed in its year so far.
    $progress = [];
    if ($p['kind'] === 'year') {
        foreach ($was['attendance'] as $i => $a) {
            $progress[] = $row(substr($a['key'], 5), $a['label'], ['sunday' => cr_sunday_of($a), 'first' => $was['newcomers'][$i]['first']]);
        }
    } else {
        $year = cr_core($pdo, ['kind' => 'year', 'start' => substr($p['start'], 0, 4) . '-01-01', 'end' => $p['end']], $to);
        foreach ($year['attendance'] as $i => $a) {
            if ($a['key'] <= substr($p['start'], 0, 7)) {
                $progress[] = $row(substr($a['key'], 5), $a['label'], ['sunday' => cr_sunday_of($a), 'first' => $year['newcomers'][$i]['first']]);
            }
        }
    }

    $held = cr_sum($now['attendance'], 'sundays') !== null || $now['cohort'] !== [];
    $times = array_map('count', $now['cohort']);
    $atLeast = static fn (int $n): ?int => $held ? count(array_filter($times, static fn (int $t): bool => $t >= $n)) : null;
    $f = $held ? cr_followup_states($pdo, array_keys($now['cohort'])) : null;
    $events = cr_events($pdo, $p['start'], $to);
    $eventsBefore = count(cr_events($pdo, $pb['start'], $pb['end']));
    $workers = cr_workers($pdo, $to, $today);
    $workersBefore = cr_workers($pdo, $pb['end'], $today, true);
    [$told, $quotes] = cr_testimonies($pdo, $p['start'], $to);
    [$toldBefore] = cr_testimonies($pdo, $pb['start'], $pb['end']);
    $funnel = $now['reach']['funnel'] ?? null;
    $buckets = cr_buckets($p);
    $all = cr_people($pdo, $to, $buckets, $today);
    $rows = static function (array $names, ?array $v) use ($row): array {
        $any = $v !== null && array_sum(array_diff_key($v, ['none' => 0])) > 0;   // nothing filled in is unknown
        return array_map(static fn ($k) => $row($k, $names[$k], ['people' => $any ? $v[$k] : null]), array_keys($names));
    };

    $before = [
        'main' => cr_weighted($was['attendance'], 'main', 'sundays'), 'junior' => cr_junior_joins($was['attendance']) ? cr_weighted($was['attendance'], 'junior', 'sundays') : null,
        'midweek' => cr_weighted($was['attendance'], 'midweek', 'midweeks'),
        'first' => $known ? cr_sum($was['newcomers'], 'first') : null, 'second' => $known ? cr_sum($was['newcomers'], 'second') : null,
        'events' => $eventsBefore ?: null, 'souls' => cr_sum($was['outreach'], 'souls') ?: null,
        'workers' => $workersBefore['people'] ?? null, 'members' => cr_members($pdo, $pb['end'], $today),
        'new_members' => cr_new_members($pdo, $pb['start'], $pb['end']), 'testimonies' => $toldBefore ?: null,
    ];
    $own = ['workers' => $workers['people'] ?? null, 'members' => cr_members($pdo, $to, $today),
        'new_members' => cr_new_members($pdo, $p['start'], $to), 'testimonies' => $told];
    $totals = [];
    foreach (CR_TOTALS as $key => [$label]) {
        $totals[] = $row($key, $label, ['now' => $own[$key] ?? null, 'before' => $before[$key]]);
    }

    return [
        'v' => CR_FIGURES_V,
        'people' => $rows(['member' => 'Members', 'worker' => 'of whom workers', 'pastor' => 'of whom pastors', 'first' => '1st Timers', 'second' => '2nd Timers', 'third' => '3rd Timers',
            'visitor' => 'Visitors', 'other' => 'Non-members'], $all['status']),
        'gender' => $rows(['female' => 'Women', 'male' => 'Men', 'none' => 'Not recorded'], $all['gender']),
        'ages' => $rows(['u18' => 'Under 18', 'u31' => '18 to 30', 'u46' => '31 to 45', 'u61' => '46 to 60', 'over' => 'Over 60', 'none' => 'Not recorded'], $all['ages']),
        'growth' => array_map(static fn ($b) => $row($b['key'], $b['label'], ['people' => $b['from'] > $to ? null : $all['added'][$b['key']]]), $buckets),
        'sources' => cr_sources($pdo, array_keys($now['cohort'])),
        'attendance' => $now['attendance'], 'progress' => $progress, 'services' => $now['services'], 'newcomers' => $now['newcomers'],
        'journey' => [$row('one', 'First timers', ['people' => $atLeast(1)]), $row('two', 'Came a 2nd Sunday', ['people' => $atLeast(2)]),
            $row('three', 'Came a 3rd Sunday', ['people' => $atLeast(3)]), $row('four', 'Came 4 or more', ['people' => $atLeast(4)])],
        'followup' => [$row('spoken', 'Follow-up completed', ['people' => $f['spoken'] ?? null]), $row('open', 'In progress', ['people' => $f['open'] ?? null]),
            $row('unreachable', 'Could not be reached', ['people' => $f['unreachable'] ?? null]), $row('none', 'Not yet assigned', ['people' => $f['none'] ?? null])],
        'events' => array_slice($events, 0, CR_EVENTS_MAX), 'departments' => $workers['departments'] ?? [],
        'serving' => [$row('more', 'In more than one department', ['people' => $workers['more'] ?? null]), $row('unplaced', 'Workers without a department', ['people' => $workers['unplaced'] ?? null])],
        'trainings' => cr_trainings($pdo, $p['start'], $to),
        'outreach' => $now['outreach'],
        'funnel' => [$row('met', 'People reached', ['people' => $funnel['met'] ?? null]), $row('spoken', 'Spoken to again', ['people' => $funnel['spoken'] ?? null]),
            $row('promised', 'Promised to come', ['people' => $funnel['promised'] ?? null]), $row('came', 'Visited church', ['people' => $funnel['came'] ?? null])],
        'testimonies' => $quotes, 'totals' => $totals,
    ];
}
