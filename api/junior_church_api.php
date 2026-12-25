<?php
// /api/junior_church_api.php
//
// Junior Church (modules/junior_church/index.php, assets/ui/js/pages/junior-church.js):
// the children and their guardians, Sunday classes with attendance, and the
// curriculum vault. Shared logic: includes/junior_church.php.
// Access: the 'junior_church' row of Roles & permissions (pastors, and the
// seats of the department that owns it). View reads; Create logs a class and
// uploads curriculum; Edit registers or changes a child, edits a class, clocks
// children in and out, enters the visitor count, marks a child as left (or
// brings them back), and sends a new guardian to Embrace; Delete removes
// curriculum. Writes need the CSRF token.

require_once '../includes/db.php';
require_once '../includes/upload_guard.php';
require_once '../includes/junior_church.php';
require_once '../includes/church_attendance.php';
csrf_require();
header('Content-Type: application/json');

$action = $_POST['action'] ?? $_GET['action'] ?? '';
$user_id = (int) ($_SESSION['user_id'] ?? 0);

// Children's records: until roles & permissions PR 2 this endpoint was open
// to every signed-in member.
api_require_can('junior_church', 'view');
$jc_level = ['save_child' => 'edit', 'create_service' => 'create', 'update_service' => 'edit', 'upload_curriculum' => 'create',
    'delete_curriculum' => 'delete', 'mark_attendance' => 'edit', 'mark_all_present' => 'edit',
    'clock_in' => 'edit', 'clock_out' => 'edit', 'set_visitors' => 'edit', 'set_left' => 'edit', 'send_guardian' => 'edit'][$action] ?? null;
if ($jc_level !== null) {
    api_require_can('junior_church', $jc_level);
}

const JC_DOC_TYPES = ['pdf', 'doc', 'docx', 'ppt', 'pptx', 'jpg', 'jpeg', 'png'];
const JC_MAX_BYTES = 10000000;

/** One document into uploads/junior_church/<folder>/, allow-listed, random name, at most 10 MB. */
function jc_store_document(array $file, string $folder): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && (int) ($file['size'] ?? 0) > JC_MAX_BYTES) {
        return ['ok' => false, 'error' => 'File too large. Max 10MB.'];
    }
    $stored = hod_upload_store($file, __DIR__ . '/../uploads/junior_church/' . $folder . '/', '/uploads/junior_church/' . $folder . '/', JC_DOC_TYPES);
    if (!$stored['ok']) {
        return ['ok' => false, 'error' => $stored['error']];
    }
    return ['ok' => true, 'url' => $stored['url'], 'type' => strtolower(pathinfo($stored['url'], PATHINFO_EXTENSION))];
}

/** A YouTube link as its embed address, any other http(s) link as it is, '' when empty, null when unusable. */
function jc_media_link(string $url): ?string
{
    $url = trim($url);
    if ($url === '') {
        return '';
    }
    if (preg_match('#^(?:https?://)?(?:www\.|m\.)?(?:youtube\.com/(?:watch\?(?:.*&)?v=|embed/|shorts/|live/|v/)|youtu\.be/)([A-Za-z0-9_-]{11})(?:[?&\#/].*)?$#i', $url, $m)) {
        return 'https://www.youtube.com/embed/' . $m[1];
    }
    if (mb_strlen($url) <= 255 && preg_match('#^https?://[^\s"\'<>]+$#i', $url) && filter_var($url, FILTER_VALIDATE_URL)) {
        return $url;
    }
    return null;
}

/** A Y-m-d date, or '' when it does not parse. */
function jc_date(string $raw): string
{
    $d = DateTime::createFromFormat('!Y-m-d', $raw);
    return $d && $d->format('Y-m-d') === $raw ? $raw : '';
}

/**
 * A class as posted by the Log class / Edit class form, checked. Returns
 * ['ok' => false, 'field' => …, 'message' => …] or ['ok' => true, 'row' => [...], 'helpers' => [...]].
 */
function jc_class_from_post(PDO $pdo): array
{
    $date = jc_date((string) ($_POST['service_date'] ?? ''));
    $teacher = (int) ($_POST['teacher_id'] ?? 0);
    $topic = trim((string) ($_POST['topic'] ?? ''));
    if ($date === '' || $teacher <= 0 || $topic === '') {
        return ['ok' => false, 'field' => null, 'message' => 'Date, Teacher, and Topic are required.'];
    }
    if (mb_strlen($topic) > 255) {
        return ['ok' => false, 'field' => 'topic', 'message' => 'Keep the topic to 255 characters.'];
    }
    $team = array_map('intval', perm_module_team($pdo, 'junior_church'));
    if (!in_array($teacher, $team, true)) {
        return ['ok' => false, 'field' => 'teacher_id', 'message' => 'Choose a teacher on the Junior Church team.'];
    }
    $link = jc_media_link((string) ($_POST['media_link'] ?? ''));
    if ($link === null) {
        return ['ok' => false, 'field' => 'media_link', 'message' => 'Paste a web link (https://…), or leave it empty.'];
    }
    $helpers = array_map('intval', (array) ($_POST['helper_ids'] ?? []));
    if (array_diff(array_filter($helpers), $team)) {
        return ['ok' => false, 'field' => 'helper_ids', 'message' => 'Choose helpers on the Junior Church team.'];
    }

    return ['ok' => true, 'helpers' => $helpers, 'row' => [
        'service_date'         => $date,
        'teacher_id'           => $teacher,
        'topic'                => $topic,
        'master_pages_covered' => mb_substr(trim((string) ($_POST['master_pages_covered'] ?? '')), 0, 100),
        'media_link'           => $link,
        'notes'                => trim((string) ($_POST['notes'] ?? '')),
        'memory_verse'         => jc_text($_POST['memory_verse'] ?? '', 255),
        'bible_passage'        => jc_text($_POST['bible_passage'] ?? '', 120),
        'parent_note'          => jc_text($_POST['parent_note'] ?? '', 2000),
    ]];
}

/** The posted worksheet, stored: ['ok', 'url' (null when none), 'message']. */
function jc_class_file(): array
{
    if (!isset($_FILES['service_file']) || $_FILES['service_file']['error'] === UPLOAD_ERR_NO_FILE) {
        return ['ok' => true, 'url' => null];
    }
    $upload = jc_store_document($_FILES['service_file'], 'service_files');
    return $upload['ok'] ? ['ok' => true, 'url' => $upload['url']] : ['ok' => false, 'message' => $upload['error']];
}

/** Removes a class worksheet from disk, only when it is inside our own upload folder. */
function jc_remove_class_file(?string $path): void
{
    if (preg_match('#^/uploads/junior_church/service_files/([A-Za-z0-9._-]+)$#', (string) $path, $m) && !str_contains($m[1], '..')) {
        $disk = __DIR__ . '/../uploads/junior_church/service_files/' . $m[1];
        if (is_file($disk)) {
            @unlink($disk);
        }
    }
}

/** Tells a class's new teacher or new helpers (one bell each). */
function jc_tell_class(PDO $pdo, array $userIds, string $title, string $message): void
{
    $stmt = $pdo->prepare("INSERT INTO system_notifications (user_id, title, message, link_url) VALUES (?, ?, ?, '/modules/junior_church/')");
    foreach (array_unique(array_filter(array_map('intval', $userIds))) as $uid) {
        if ($uid !== (int) ($_SESSION['user_id'] ?? 0)) {
            $stmt->execute([$uid, $title, htmlspecialchars($message, ENT_QUOTES, 'UTF-8')]);   // the topic is typed text
        }
    }
}

try {
    switch ($action) {

        // ==========================================
        // ACTION 1: DASHBOARD
        // ==========================================
        case 'fetch_dashboard':
            // Children and both guardians
            $children = $pdo->query("
                SELECT c.*,
                       u1.first_name as parent_fname, u1.last_name as parent_lname, u1.phone as parent_phone,
                       u2.first_name as parent2_fname, u2.last_name as parent2_lname, u2.phone as parent2_phone
                FROM junior_church_roster c
                LEFT JOIN users u1 ON c.parent_id = u1.id
                LEFT JOIN users u2 ON c.parent2_id = u2.id
                ORDER BY c.child_first_name ASC
            ")->fetchAll(PDO::FETCH_ASSOC);

            // Teachers: the Junior Church team (seated in the department that owns it)
            $team = array_map('intval', perm_module_team($pdo, 'junior_church'));
            $teachers = $pdo->query("
                SELECT u.id, u.first_name, u.last_name
                FROM users u
                WHERE u.id IN (" . ($team ? implode(',', $team) : '0') . ")
                ORDER BY u.first_name ASC
            ")->fetchAll(PDO::FETCH_ASSOC);

            // Every member, for the guardian pickers
            $parents = $pdo->query("SELECT id, first_name, last_name, phone FROM users ORDER BY first_name ASC")->fetchAll(PDO::FETCH_ASSOC);

            // The latest 20 classes with their resources
            $services = $pdo->query("
                SELECT s.id, s.service_date, s.teacher_id, s.topic, s.master_pages_covered, s.service_file_path, s.media_link, s.notes,
                       " . jc_details_sql($pdo, 's') . ",
                       " . (jc_visitors_ready($pdo) ? 's.visitor_count' : 'NULL AS visitor_count') . ",
                       u.first_name as teacher_fname, u.last_name as teacher_lname,
                       (SELECT COUNT(*) FROM junior_church_attendance a WHERE a.service_id = s.id AND a.status = 'Present') as kids_present
                FROM junior_church_services s
                JOIN users u ON s.teacher_id = u.id
                ORDER BY s.service_date DESC
                LIMIT 20
            ")->fetchAll(PDO::FETCH_ASSOC);
            $helpers = jc_helpers_for($pdo, array_column($services, 'id'));
            $serviceDays = array_flip(church_service_days($pdo, array_column($services, 'service_date')));
            foreach ($services as &$sv) {
                $sv['helpers'] = $helpers[(int) $sv['id']] ?? [];
                // A class counts in the church total through its date (includes/church_attendance.php):
                // one on a day with no Sunday or Midweek service is usually a wrong date.
                $sv['on_service_day'] = isset($serviceDays[substr((string) $sv['service_date'], 0, 10)]);
            }
            unset($sv);

            $curriculums = $pdo->query("SELECT * FROM junior_church_curriculum ORDER BY uploaded_at DESC")->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode([
                'status' => 'success',
                'children' => $children,
                'teachers' => $teachers,
                'parents' => $parents,
                'services' => $services,
                'curriculums' => $curriculums,
                'details_ready' => jc_details_ready($pdo),
                'left_ready' => jc_left_ready($pdo),
                'today' => date('Y-m-d'),
            ]);
            break;

        // ==========================================
        // ACTION 2: SAVE CHILD (add or edit)
        // ==========================================
        case 'save_child':
            $child_id = (int) ($_POST['child_id'] ?? 0);
            $fname = trim($_POST['child_first_name'] ?? '');
            $lname = trim($_POST['child_last_name'] ?? '');
            $rawDob = (string) ($_POST['dob'] ?? '');
            $dob = $rawDob === '' ? null : (jc_date($rawDob) ?: false);
            $parent_id = (int) ($_POST['parent_id'] ?? 0);
            $parent2_id = (int) ($_POST['parent2_id'] ?? 0) ?: null;
            $medical = trim($_POST['medical_notes'] ?? '');
            $image_base64 = (string) ($_POST['image_base64'] ?? '');

            if ($fname === '' || $lname === '' || $parent_id <= 0) {
                echo json_encode(['status' => 'error', 'message' => 'First name, last name, and primary guardian are required.']);
                exit;
            }
            if (mb_strlen($fname) > 50 || mb_strlen($lname) > 50) {
                echo json_encode(['status' => 'error', 'message' => 'Keep each name to 50 characters.']);
                exit;
            }
            if ($dob === false) {
                echo json_encode(['status' => 'error', 'field' => 'dob', 'message' => 'That date of birth is not a date.']);
                exit;
            }
            $known = $pdo->prepare('SELECT COUNT(*) FROM users WHERE id IN (?, ?)');
            $known->execute([$parent_id, $parent2_id ?? $parent_id]);
            if ((int) $known->fetchColumn() < ($parent2_id && $parent2_id !== $parent_id ? 2 : 1)) {
                echo json_encode(['status' => 'error', 'field' => 'parent_id', 'message' => 'Choose guardians from the member list.']);
                exit;
            }

            // The stored photo stays unless a new one is sent.
            $picture_path = null;
            if ($child_id) {
                $cur = $pdo->prepare('SELECT picture_path FROM junior_church_roster WHERE id = ?');
                $cur->execute([$child_id]);
                $row = $cur->fetch(PDO::FETCH_ASSOC);
                if (!$row) {
                    echo json_encode(['status' => 'error', 'message' => 'That child record no longer exists.']);
                    exit;
                }
                $picture_path = $row['picture_path'];
            }

            // A new cropped photo: a PNG or JPEG data URL, checked to really be one, at most 5 MB.
            if ($image_base64 !== '') {
                if (!preg_match('#^data:image/(png|jpeg);base64,([A-Za-z0-9+/=\r\n]+)$#', $image_base64, $m)) {
                    echo json_encode(['status' => 'error', 'message' => 'The photo could not be read. Crop it again.']);
                    exit;
                }
                $bytes = base64_decode($m[2], true);
                $info = $bytes !== false && strlen($bytes) <= 5000000 ? @getimagesizefromstring($bytes) : false;
                if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) {
                    echo json_encode(['status' => 'error', 'message' => 'The photo could not be read. Crop it again.']);
                    exit;
                }
                $dir = __DIR__ . '/../uploads/profiles/children/';
                if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
                    echo json_encode(['status' => 'error', 'message' => 'Could not save the photo.']);
                    exit;
                }
                $name = hod_upload_name($info[2] === IMAGETYPE_PNG ? 'png' : 'jpg');
                if (file_put_contents($dir . $name, $bytes) === false) {
                    echo json_encode(['status' => 'error', 'message' => 'Could not save the photo.']);
                    exit;
                }
                $picture_path = '/uploads/profiles/children/' . $name;
            }

            if (!$child_id) {
                $stmt = $pdo->prepare("INSERT INTO junior_church_roster (child_first_name, child_last_name, picture_path, dob, parent_id, parent2_id, medical_notes) VALUES (?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([$fname, $lname, $picture_path, $dob, $parent_id, $parent2_id, $medical]);
                $msg = "Child successfully registered!";
                $notif_msg = "Your child, {$fname} {$lname}, has been successfully registered in the Junior Church system.";
            } else {
                $stmt = $pdo->prepare("UPDATE junior_church_roster SET child_first_name=?, child_last_name=?, picture_path=?, dob=?, parent_id=?, parent2_id=?, medical_notes=? WHERE id=?");
                $stmt->execute([$fname, $lname, $picture_path, $dob, $parent_id, $parent2_id, $medical, $child_id]);
                $msg = "Child details updated!";
                $notif_msg = "The Junior Church profile and medical notes for your child, {$fname} {$lname}, have been updated.";
            }

            // Tell the guardian(s)
            $notifStmt = $pdo->prepare("INSERT INTO system_notifications (user_id, title, message, link_url) VALUES (?, 'Junior Church Update', ?, '/modules/member_portal/')");
            $notifStmt->execute([$parent_id, $notif_msg]);
            if ($parent2_id && $parent2_id !== $parent_id) $notifStmt->execute([$parent2_id, $notif_msg]);

            echo json_encode(['status' => 'success', 'message' => $msg]);
            break;

        // A child who no longer comes (moved away, or in main church now), or
        // is back. Nobody is told: it only changes the desk's own lists.
        case 'set_left':
            $child_id = (int) ($_POST['child_id'] ?? 0);
            $left = (string) ($_POST['left'] ?? '');
            $known = $pdo->prepare('SELECT 1 FROM junior_church_roster WHERE id = ?');
            $known->execute([$child_id]);
            if (!in_array($left, ['0', '1'], true) || !$known->fetchColumn()) {
                echo json_encode(['status' => 'error', 'message' => 'That child record no longer exists.']);
                exit;
            }
            if (!jc_set_left($pdo, $child_id, $left === '1' ? date('Y-m-d') : null)) {
                echo json_encode(['status' => 'error', 'message' => 'Not ready yet. Try again in a few minutes.']);
                exit;
            }
            echo json_encode(['status' => 'success']);
            break;

        // ==========================================
        // ACTION 3: LOG A SUNDAY CLASS
        // ==========================================
        case 'create_service':
            $in = jc_class_from_post($pdo);
            if (!$in['ok']) {
                echo json_encode(['status' => 'error', 'field' => $in['field'], 'message' => $in['message']]);
                exit;
            }
            $file = jc_class_file();
            if (!$file['ok']) {
                echo json_encode(['status' => 'error', 'field' => 'service_file', 'message' => $file['message']]);
                exit;
            }
            $r = $in['row'];

            $pdo->beginTransaction();
            try {
                $cols = ['service_date', 'teacher_id', 'topic', 'master_pages_covered', 'service_file_path', 'media_link', 'notes'];
                $vals = [$r['service_date'], $r['teacher_id'], $r['topic'], $r['master_pages_covered'], $file['url'], $r['media_link'], $r['notes']];
                if (jc_details_ready($pdo)) {
                    array_push($cols, 'memory_verse', 'bible_passage', 'parent_note');
                    array_push($vals, $r['memory_verse'], $r['bible_passage'], $r['parent_note']);
                }
                $pdo->prepare('INSERT INTO junior_church_services (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')')
                    ->execute($vals);
                $new_service_id = (int) $pdo->lastInsertId();

                jc_start_sheet($pdo, $new_service_id, $r['service_date']);
                $added = jc_set_helpers($pdo, $new_service_id, $in['helpers'], $r['teacher_id']);

                // Tell the teacher and the helpers
                $nice_date = date('l, M jS', strtotime($r['service_date']));
                jc_tell_class($pdo, [$r['teacher_id']], 'Teaching Assignment', "You have been scheduled to teach the Junior Church class on {$nice_date}. Topic: {$r['topic']}.");
                jc_tell_class($pdo, $added, 'Helping in Junior Church', "You are helping in the Junior Church class on {$nice_date}. Topic: {$r['topic']}.");

                $pdo->commit();
                echo json_encode(['status' => 'success', 'message' => 'Sunday service & resources initialized. Ready for attendance!']);
            } catch (Exception $e) {
                $pdo->rollBack();
                if ($file['url']) {
                    jc_remove_class_file($file['url']);
                }
                throw $e;
            }
            break;

        // Edit a logged class: every field, the worksheet kept, replaced or removed.
        case 'update_service':
            $service_id = (int) ($_POST['service_id'] ?? 0);
            $cur = $pdo->prepare('SELECT id, teacher_id, service_file_path FROM junior_church_services WHERE id = ?');
            $cur->execute([$service_id]);
            $old = $cur->fetch(PDO::FETCH_ASSOC);
            if (!$old) {
                echo json_encode(['status' => 'error', 'message' => 'That class no longer exists.']);
                exit;
            }
            $in = jc_class_from_post($pdo);
            if (!$in['ok']) {
                echo json_encode(['status' => 'error', 'field' => $in['field'], 'message' => $in['message']]);
                exit;
            }
            $file = jc_class_file();
            if (!$file['ok']) {
                echo json_encode(['status' => 'error', 'field' => 'service_file', 'message' => $file['message']]);
                exit;
            }
            $r = $in['row'];
            $keepPath = $old['service_file_path'];
            if ($file['url'] !== null || !empty($_POST['remove_file'])) {
                $keepPath = $file['url'];   // replaced, or removed (null)
            }

            $pdo->beginTransaction();
            try {
                $sets = ['service_date = ?', 'teacher_id = ?', 'topic = ?', 'master_pages_covered = ?', 'service_file_path = ?', 'media_link = ?', 'notes = ?'];
                $vals = [$r['service_date'], $r['teacher_id'], $r['topic'], $r['master_pages_covered'], $keepPath, $r['media_link'], $r['notes']];
                if (jc_details_ready($pdo)) {
                    array_push($sets, 'memory_verse = ?', 'bible_passage = ?', 'parent_note = ?');
                    array_push($vals, $r['memory_verse'], $r['bible_passage'], $r['parent_note']);
                }
                $vals[] = $service_id;
                $pdo->prepare('UPDATE junior_church_services SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($vals);
                $added = jc_set_helpers($pdo, $service_id, $in['helpers'], $r['teacher_id']);

                $nice_date = date('l, M jS', strtotime($r['service_date']));
                if ((int) $old['teacher_id'] !== $r['teacher_id']) {
                    jc_tell_class($pdo, [$r['teacher_id']], 'Teaching Assignment', "You are now teaching the Junior Church class on {$nice_date}. Topic: {$r['topic']}.");
                }
                jc_tell_class($pdo, $added, 'Helping in Junior Church', "You are helping in the Junior Church class on {$nice_date}. Topic: {$r['topic']}.");
                $pdo->commit();
            } catch (Exception $e) {
                $pdo->rollBack();
                if ($file['url']) {
                    jc_remove_class_file($file['url']);
                }
                throw $e;
            }
            if ($old['service_file_path'] && $old['service_file_path'] !== $keepPath) {
                jc_remove_class_file($old['service_file_path']);   // the replaced or removed worksheet
            }
            echo json_encode(['status' => 'success', 'message' => 'Class saved.']);
            break;

        // ==========================================
        // ACTION 4: CURRICULUM VAULT
        // ==========================================
        case 'upload_curriculum':
            $title = trim($_POST['title'] ?? '');
            $description = trim($_POST['description'] ?? '');

            if ($title === '') {
                echo json_encode(['status' => 'error', 'field' => 'title', 'message' => 'Curriculum title is required.']);
                exit;
            }
            if (mb_strlen($title) > 255) {
                echo json_encode(['status' => 'error', 'field' => 'title', 'message' => 'Keep the title to 255 characters.']);
                exit;
            }
            if (!isset($_FILES['curriculum_file']) || $_FILES['curriculum_file']['error'] === UPLOAD_ERR_NO_FILE) {
                echo json_encode(['status' => 'error', 'field' => 'curriculum_file', 'message' => 'Please select a file to upload.']);
                exit;
            }

            $upload = jc_store_document($_FILES['curriculum_file'], 'master_curriculums');
            if (!$upload['ok']) {
                echo json_encode(['status' => 'error', 'field' => 'curriculum_file', 'message' => $upload['error']]);
                exit;
            }

            $stmt = $pdo->prepare("INSERT INTO junior_church_curriculum (title, description, file_path, file_type) VALUES (?, ?, ?, ?)");
            $stmt->execute([$title, $description, $upload['url'], $upload['type']]);

            // Tell the teachers
            $teachers = perm_module_team($pdo, 'junior_church');
            if (!empty($teachers)) {
                $notifStmt = $pdo->prepare("INSERT INTO system_notifications (user_id, title, message, link_url) VALUES (?, 'New Curriculum Uploaded', ?, '/modules/junior_church/')");
                $alertMsg = "A new master curriculum resource titled '{$title}' has been uploaded to the digital vault.";
                foreach ($teachers as $uid) {
                    if ((int) $uid !== $user_id) {
                        $notifStmt->execute([$uid, $alertMsg]);
                    }
                }
            }

            echo json_encode(['status' => 'success', 'message' => 'Master curriculum successfully added to the digital vault.']);
            break;

        case 'delete_curriculum':
            $cur_id = (int) ($_POST['curriculum_id'] ?? 0);
            if ($cur_id <= 0) {
                echo json_encode(['status' => 'error', 'message' => 'Unknown resource.']);
                exit;
            }
            $stmt = $pdo->prepare("SELECT file_path FROM junior_church_curriculum WHERE id = ?");
            $stmt->execute([$cur_id]);
            $file = (string) $stmt->fetchColumn();

            // Only a file inside our own upload folder is removed from disk.
            // (The old code looked two folders up from api/, outside the site.)
            if (preg_match('#^/uploads/junior_church/master_curriculums/([A-Za-z0-9._-]+)$#', $file, $m) && !str_contains($m[1], '..')) {
                $disk = __DIR__ . '/../uploads/junior_church/master_curriculums/' . $m[1];
                if (is_file($disk)) {
                    @unlink($disk);
                }
            }

            $pdo->prepare("DELETE FROM junior_church_curriculum WHERE id = ?")->execute([$cur_id]);
            echo json_encode(['status' => 'success', 'message' => 'Resource deleted.']);
            break;

        // ==========================================
        // ACTION 5: ATTENDANCE
        // ==========================================
        case 'fetch_attendance':
            $service_id = (int) ($_POST['service_id'] ?? $_GET['service_id'] ?? 0);
            $visitors = null;
            if (jc_visitors_ready($pdo)) {
                $v = $pdo->prepare('SELECT visitor_count FROM junior_church_services WHERE id = ?');
                $v->execute([$service_id]);
                $visitors = $v->fetchColumn();
                $visitors = $visitors === null || $visitors === false ? null : (int) $visitors;
            }
            echo json_encode(['status' => 'success', 'attendance' => jc_sheet($pdo, $service_id), 'clock_ready' => jc_clock_ready($pdo),
                'visitors' => $visitors, 'visitors_ready' => jc_visitors_ready($pdo)]);
            break;

        // Visiting children who are not registered: a number, no names. Empty clears it.
        case 'set_visitors':
            $service_id = (int) ($_POST['service_id'] ?? 0);
            $count = jc_visitor_count($_POST['visitor_count'] ?? '');
            if ($count === false) {
                echo json_encode(['status' => 'error', 'field' => 'visitor_count', 'message' => 'Enter a whole number, up to ' . JC_VISITORS_MAX . '.']);
                exit;
            }
            $known = $pdo->prepare('SELECT 1 FROM junior_church_services WHERE id = ?');
            $known->execute([$service_id]);
            if (!$known->fetchColumn()) {
                echo json_encode(['status' => 'error', 'message' => 'That class no longer exists.']);
                exit;
            }
            if (!jc_set_visitors($pdo, $service_id, $count)) {
                echo json_encode(['status' => 'error', 'message' => 'Not ready yet. Try again in a few minutes.']);
                exit;
            }
            echo json_encode(['status' => 'success', 'visitors' => $count]);
            break;

        // Clock in: Present, now, by this teacher. Clock out undoes a mistaken
        // clock-in (as Events -> Attendance does). mark_attendance is the old
        // Present/Absent toggle, kept for a page still open from before.
        case 'clock_in':
        case 'clock_out':
        case 'mark_attendance':
            $service_id = (int) ($_POST['service_id'] ?? 0);
            $child_id = (int) ($_POST['child_id'] ?? 0);
            $in = $action === 'clock_in' || ($action === 'mark_attendance' && ($_POST['status'] ?? '') === 'Present');
            if ($action === 'mark_attendance' && !in_array($_POST['status'] ?? '', ['Present', 'Absent'], true)) {
                echo json_encode(['status' => 'error', 'message' => 'Unknown mark.']);
                exit;
            }
            $known = $pdo->prepare('SELECT (SELECT COUNT(*) FROM junior_church_services WHERE id = ?) + (SELECT COUNT(*) FROM junior_church_roster WHERE id = ?)');
            $known->execute([$service_id, $child_id]);
            if ($service_id <= 0 || $child_id <= 0 || (int) $known->fetchColumn() !== 2) {
                echo json_encode(['status' => 'error', 'message' => 'That class or child no longer exists.']);
                exit;
            }
            if ($in && jc_had_left($pdo, $child_id, $service_id)) {
                echo json_encode(['status' => 'error', 'message' => 'This child is marked as left. Bring them back under Children first.']);
                exit;
            }
            if ($in) {
                $r = jc_clock_in($pdo, $service_id, $child_id, $user_id);
                echo json_encode(['status' => 'success', 'already' => $r['already'], 'checked_in_at' => $r['at']]);
            } else {
                jc_clock_out($pdo, $service_id, $child_id);
                echo json_encode(['status' => 'success']);
            }
            break;

        case 'mark_all_present':
            $service_id = (int) ($_POST['service_id'] ?? 0);
            if ($service_id > 0) {
                $pdo->beginTransaction();
                $n = jc_clock_in_all($pdo, $service_id, $user_id);
                $pdo->commit();
                echo json_encode(['status' => 'success', 'message' => 'All children marked present!', 'clocked_in' => $n]);
            } else {
                echo json_encode(['status' => 'error', 'message' => 'Invalid service ID.']);
            }
            break;

        // A guardian not in the member list: created as a first timer in the
        // Embrace queue with the fields the desk must fill; Embrace completes
        // the rest. Returns the new member so the form can choose them.
        case 'send_guardian':
            $chk = jc_guardian_check($_POST);
            if (!$chk['ok']) {
                echo json_encode(['status' => 'error', 'field' => $chk['field'], 'message' => $chk['message']]);
                exit;
            }
            $g = $chk['fields'];
            $existing = jc_member_by_phone($pdo, $g['phone']);
            if ($existing) {
                echo json_encode(['status' => 'error', 'field' => 'phone',
                    'message' => 'This phone is on ' . trim($existing['first_name'] . ' ' . $existing['last_name']) . '\'s profile. Choose them in the list.',
                    'existing' => ['id' => (int) $existing['id'], 'first_name' => $existing['first_name'], 'last_name' => $existing['last_name'], 'phone' => $existing['phone']]]);
                exit;
            }
            if ($g['email'] !== null) {
                $em = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
                $em->execute([$g['email']]);
                if ($em->fetch()) {
                    echo json_encode(['status' => 'error', 'field' => 'email', 'message' => 'This email is on another profile. Leave it empty.']);
                    exit;
                }
            }
            $new_id = jc_guardian_create($pdo, $g);

            // Best effort from here: the guardian exists, so a failure is logged, not reported.
            try {
                require_once __DIR__ . '/../includes/reach_helpers.php';
                reach_mark_visited_church($pdo, $g['phone'], $new_id);
                if ($g['email'] !== null) {
                    require_once __DIR__ . '/../includes/campaigns/bootstrap.php';
                    email_capture_after_save($pdo, $new_id, $g['email'], 'staff', $user_id, false);
                }
                $full = htmlspecialchars($g['first_name'] . ' ' . $g['last_name'], ENT_QUOTES, 'UTF-8');   // the bell has rendered text as HTML
                $idi = perm_module_team($pdo, 'idi');
                $notif = $pdo->prepare('INSERT INTO system_notifications (user_id, title, message, link_url) VALUES (?, ?, ?, ?)');
                foreach (array_diff(perm_module_leaders($pdo, 'embrace', 'hod'), $idi) as $uid) {
                    $notif->execute([$uid, 'New First Timer', "{$full} was added from Junior Church as a child's guardian. Please complete their details.", '/modules/embrace/']);
                }
                foreach ($idi as $uid) {
                    $notif->execute([$uid, 'New Connect Card Profile', "A profile for {$full} was created from Junior Church (a child's guardian). Please review it.", '/modules/congregation/']);
                }
            } catch (Throwable $e) {
                error_log('Junior Church guardian follow-up for user ' . $new_id . ' failed: ' . $e->getMessage());
            }

            echo json_encode(['status' => 'success', 'message' => 'Sent to Embrace.',
                'member' => ['id' => $new_id, 'first_name' => $g['first_name'], 'last_name' => $g['last_name'], 'phone' => $g['phone']]]);
            break;

        default:
            echo json_encode(['status' => 'error', 'message' => 'Invalid API action requested.']);
            break;
    }

} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("Junior Church Database Error: " . $e->getMessage());
    echo json_encode(['status' => 'error', 'message' => 'A secure database error occurred.']);
} catch (Exception $e) {
    error_log("Junior Church Server Error: " . $e->getMessage());
    echo json_encode(['status' => 'error', 'message' => 'An unexpected server error occurred.']);
}
