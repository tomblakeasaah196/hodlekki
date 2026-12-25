<?php
// /includes/church_attendance.php
//
// Consolidated attendance (owner, 25 Dec 2026): a service's headline number is
// main church + Junior Church, with the split beside it. Used by the home
// dashboard (includes/dashboard_metrics.php), Events -> Analytics
// (includes/event_analytics_helpers.php) and Events -> Attendance
// (api/events_api.php). Tests: tests/church_attendance_test.php.
//
//   Main church    people with a record plus walk-ins, as each screen always
//                  counted them. Teachers and helpers are clocked in there by
//                  hand (owner), so they are never added from the class.
//   Junior Church  jc_day_counts(): children clocked in, plus visiting children.
//
// Only COUNTS cross over: a child's name, photo or medical note never leaves
// the Junior Church module, whoever may open Events.
//
// A class is not tied to a service: the two meet on the DATE. When a day has
// more than one Sunday or Midweek service, one of them carries the children
// (church_junior_for_events()), so a day's children are never added twice.

require_once __DIR__ . '/junior_church.php';

/** The services Junior Church runs beside. */
const CHURCH_SERVICE_CATEGORIES = ['Sunday_Service', 'Midweek_Service'];

/**
 * Which of $dates have a Sunday or Midweek service.
 *
 * @param list<string> $dates
 * @return list<string> 'Y-m-d'
 */
function church_service_days(PDO $pdo, array $dates): array
{
    $dates = array_values(array_unique(array_map(static fn ($d): string => substr((string) $d, 0, 10), $dates)));
    if (!$dates) {
        return [];
    }
    $marks = static fn (array $list): string => implode(', ', array_fill(0, count($list), '?'));
    $stmt = $pdo->prepare("SELECT DISTINCT DATE(event_date) FROM events
                            WHERE event_category IN ({$marks(CHURCH_SERVICE_CATEGORIES)}) AND DATE(event_date) IN ({$marks($dates)})");
    $stmt->execute(array_merge(CHURCH_SERVICE_CATEGORIES, $dates));
    return array_map(static fn ($d): string => substr((string) $d, 0, 10), $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Junior Church's figures per event: [event id => jc_day_counts() row]. An
 * event of another kind, or one that is not its day's carrier, gets 'none'.
 *
 * The carrier is the day's busiest service (most clock-ins on the roster), so
 * a duplicate event nobody was marked at does not take the children; then the
 * Sunday service, then the earliest. It depends on the day alone, never on
 * which events were asked for.
 *
 * @param list<int> $eventIds
 */
function church_junior_for_events(PDO $pdo, array $eventIds): array
{
    $eventIds = array_values(array_unique(array_map('intval', $eventIds)));
    $out = array_fill_keys($eventIds, JC_DAY_NONE);
    if (!$eventIds) {
        return [];
    }
    $marks = static fn (array $list): string => implode(', ', array_fill(0, count($list), '?'));
    $kinds = $marks(CHURCH_SERVICE_CATEGORIES);

    $stmt = $pdo->prepare("SELECT DISTINCT DATE(event_date) FROM events WHERE event_category IN ($kinds) AND id IN ({$marks($eventIds)})");
    $stmt->execute(array_merge(CHURCH_SERVICE_CATEGORIES, $eventIds));
    $days = jc_day_counts($pdo, $stmt->fetchAll(PDO::FETCH_COLUMN));
    $days = array_filter($days, static fn (array $d): bool => $d['state'] !== 'none');
    if (!$days) {
        return $out;
    }

    $stmt = $pdo->prepare("SELECT id, event_category, event_date, DATE(event_date) AS service_day FROM events
                            WHERE event_category IN ($kinds) AND DATE(event_date) IN ({$marks($days)})");
    $stmt->execute(array_merge(CHURCH_SERVICE_CATEGORIES, array_keys($days)));
    $byDay = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $byDay[substr((string) $row['service_day'], 0, 10)][] = $row;
    }

    // Clock-ins only matter where a day has a choice to make.
    $rivals = [];
    foreach ($byDay as $rows) {
        if (count($rows) > 1) {
            array_push($rivals, ...array_map('intval', array_column($rows, 'id')));
        }
    }
    $present = [];
    if ($rivals) {
        $stmt = $pdo->prepare("SELECT event_id, COUNT(*) FROM attendance WHERE status = 'Present' AND event_id IN ({$marks($rivals)}) GROUP BY event_id");
        $stmt->execute($rivals);
        $present = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    foreach ($byDay as $day => $rows) {
        usort($rows, static fn (array $a, array $b): int =>
            [(int) ($present[$b['id']] ?? 0), $a['event_category'] !== 'Sunday_Service', $a['event_date'], (int) $a['id']]
            <=> [(int) ($present[$a['id']] ?? 0), $b['event_category'] !== 'Sunday_Service', $b['event_date'], (int) $b['id']]);
        $carrier = (int) $rows[0]['id'];
        if (isset($out[$carrier])) {
            $out[$carrier] = $days[$day];
        }
    }
    return $out;
}

/**
 * What to compare services on: 'total' (main church + Junior Church) when
 * Junior Church was taken at every one of them or at none, else 'church'
 * (main church alone). One forgotten class would otherwise read as fifty
 * people staying away.
 *
 * @param list<array{junior_state: string}> $services
 */
function church_compare_on(array $services): string
{
    $taken = count(array_filter($services, static fn (array $s): bool => $s['junior_state'] === 'taken'));
    return $taken === 0 || $taken === count($services) ? 'total' : 'church';
}
