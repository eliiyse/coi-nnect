<?php
require_once __DIR__ . '/../../src/auth.php';
require_login();
 $isStudent = ($_SESSION['role'] === 'student');
if (!$isStudent && !can('events.manage') && !can('officer.eventreg')) {
    flash('warning', 'Event registration is not available — the administrator has not assigned you to any events yet.');
    redirect(u('dashboard.php'));
}

function reg_json(callable $fn) { header('Content-Type: application/json'); $fn(); exit; }

$rgView = preg_match('/^[a-z]+$/', (string)($_GET['view'] ?? '')) ? $_GET['view'] : '';
$rgBack = u('attendance/register.php' . ($rgView !== '' ? '?view=' . $rgView : ''));

function rg_closed(array $ev): ?string {
    $name = $ev['event_name'] ?? 'This event';
    $status = $ev['status'] ?? '';
    if ($status === 'Cancelled') return '"' . $name . '" was cancelled, so registration is closed.';
    if ($status === 'Completed') return '"' . $name . '" is already completed, so registration is closed.';
    if (!empty($ev['event_date']) && date('Y-m-d', strtotime($ev['event_date'])) < date('Y-m-d')) {
        return '"' . $name . '" already took place on ' . date('M j, Y', strtotime($ev['event_date'])) . ', so registration is closed.';
    }
    return null;
}

if (!$isStudent && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_lookup'])) {
    verify_csrf();
    reg_json(function () {
        $out = function ($ok, $msg, $extra = []) { echo json_encode(array_merge(['ok' => $ok, 'message' => $msg], $extra)); };
        $scan = trim($_POST['scan_id'] ?? '');
        $eventId = (int)($_POST['event_id'] ?? 0);
        if ($scan === '' || !$eventId) { $out(false, 'Invalid request — no event selected.'); return; }
        if (!can_access_event($eventId, 'reg')) { $out(false, 'You do not have registration access for this event.'); return; }
        $stu = row("SELECT * FROM students WHERE student_id = ? AND status = 'Active'", [$scan]);
        if (!$stu) { $out(false, 'No active student found for ID "' . $scan . '".'); return; }
        $ev = row('SELECT * FROM events WHERE id = ?', [$eventId]);
        if (!$ev) { $out(false, 'This event no longer exists.'); return; }
        if ($closedMsg = rg_closed($ev)) { $out(false, $closedMsg, ['closed' => true]); return; }
        $reg = row('SELECT status, registration_date FROM event_registrations WHERE event_id = ? AND student_id = ?', [$eventId, $stu['id']]);
        $att = row('SELECT status FROM attendance WHERE event_id = ? AND student_id = ?', [$eventId, $stu['id']]);
        $out(true, $stu['first_name'] . ' ' . $stu['last_name'], [
            'sid' => $stu['student_id'],
            'name' => $stu['first_name'] . ($stu['middle_name'] ? ' ' . mb_substr($stu['middle_name'], 0, 1) . '.' : '') . ' ' . $stu['last_name'],
            'program' => $stu['program'] . ' ' . (int)$stu['year_level'] . '-' . $stu['section'],
            'position' => $stu['org_position'],
            'reg_status' => $reg['status'] ?? null,
            'reg_date' => $reg['registration_date'] ?? null,
            'att_status' => $att['status'] ?? null,
            'event_name' => $ev['event_name'],
        ]);
    });
}

if (!$isStudent && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_register'])) {
    verify_csrf();
    reg_json(function () {
        $out = function ($ok, $msg, $extra = []) { echo json_encode(array_merge(['ok' => $ok, 'message' => $msg], $extra)); };
        $scan = trim($_POST['scan_id'] ?? '');
        $eventId = (int)($_POST['event_id'] ?? 0);
        $mode = ($_POST['mode'] ?? 'register') === 'cancel' ? 'cancel' : 'register';
        if ($scan === '' || !$eventId) { $out(false, 'Invalid request.'); return; }
        if (!can_access_event($eventId, 'reg')) { $out(false, 'You do not have registration access for this event.'); return; }
        $stu = row("SELECT * FROM students WHERE student_id = ? AND status = 'Active'", [$scan]);
        if (!$stu) { $out(false, 'No active student found for ID "' . $scan . '".'); return; }
        $ev = row('SELECT * FROM events WHERE id = ?', [$eventId]);
        if (!$ev) { $out(false, 'This event no longer exists.'); return; }
        if ($closedMsg = rg_closed($ev)) { $out(false, $closedMsg, ['closed' => true]); return; }
        $existing = row('SELECT status FROM event_registrations WHERE event_id = ? AND student_id = ?', [$eventId, $stu['id']]);
        if ($mode === 'register') {
            db()->prepare("INSERT INTO event_registrations (event_id, student_id, status, registration_date) VALUES (?,?,'Registered',NOW())
                           ON DUPLICATE KEY UPDATE status='Registered', registration_date=NOW()")->execute([$eventId, $stu['id']]);
            log_activity('Registered for event', 'Attendance', $eventId, $ev['event_name'] . ' — ' . $stu['student_id'] . ' (ID tap)');
            $out(true, 'Registered: ' . $stu['first_name'] . ' ' . $stu['last_name'] . ' — ' . $ev['event_name'], [
                'sid' => $stu['student_id'], 'name' => $stu['first_name'] . ' ' . $stu['last_name'],
                'event' => $ev['event_name'], 'mode' => 'register', 'time' => date('g:i A'),
                'program' => $stu['program'] . ' ' . (int)$stu['year_level'] . '-' . $stu['section'],
                'when' => dt_fmt(date('Y-m-d H:i:s')), 'was' => $existing['status'] ?? null,
            ]);
        } else {
            if (!$existing || $existing['status'] !== 'Registered') { $out(false, 'No active registration for this event.'); return; }
            db()->prepare("UPDATE event_registrations SET status='Cancelled' WHERE event_id=? AND student_id=?")->execute([$eventId, $stu['id']]);
            log_activity('Cancelled event registration', 'Attendance', $eventId, $ev['event_name'] . ' — ' . $stu['student_id']);
            $out(true, 'Registration cancelled: ' . $stu['first_name'] . ' ' . $stu['last_name'], [
                'sid' => $stu['student_id'], 'name' => $stu['first_name'] . ' ' . $stu['last_name'],
                'event' => $ev['event_name'], 'mode' => 'cancel', 'time' => date('g:i A'),
                'program' => $stu['program'] . ' ' . (int)$stu['year_level'] . '-' . $stu['section'],
                'when' => dt_fmt(date('Y-m-d H:i:s')), 'was' => $existing['status'] ?? null,
            ]);
        }
    });
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'register' || $action === 'cancel') {
        $guardEv = row('SELECT * FROM events WHERE id = ?', [(int)($_POST['event_id'] ?? 0)]);
        $guardMsg = $guardEv ? rg_closed($guardEv) : 'This event no longer exists.';
        if (!$guardMsg && $guardEv && $isStudent && $action === 'register') {
            $guardMsg = student_registration_block($guardEv);
        }
        if ($guardMsg) { flash('warning', $guardMsg); redirect($rgBack); }
    }

    if ($action === 'register') {
        $eventId = (int)$_POST['event_id'];
        $sid = $isStudent ? (int)$_SESSION['student_id'] : (int)$_POST['student_id'];
        if ($sid && ($isStudent || can('events.manage') || can_access_event($eventId, 'reg'))) {
            $existing = row('SELECT status FROM event_registrations WHERE event_id=? AND student_id=?', [$eventId, $sid]);
            db()->prepare("INSERT INTO event_registrations (event_id, student_id, status, registration_date) VALUES (?,?,'Registered',NOW())
                           ON DUPLICATE KEY UPDATE status='Registered', registration_date=NOW()")->execute([$eventId, $sid]);
            $ev = row('SELECT event_name FROM events WHERE id=?', [$eventId]);
            log_activity('Registered for event', 'Attendance', $eventId, ($ev['event_name'] ?? '') . ' — student #' . $sid);
            flash('success', ($existing && $existing['status'] === 'Registered')
                ? 'You were already registered — date refreshed.'
                : 'Successfully registered for the event.');
        }
    }

    if ($action === 'cancel') {
        $eventId = (int)$_POST['event_id'];
        $sid = $isStudent ? (int)$_SESSION['student_id'] : (int)$_POST['student_id'];
        if ($isStudent || can('events.manage') || can_access_event($eventId, 'reg')) {
            db()->prepare("UPDATE event_registrations SET status='Cancelled' WHERE event_id=? AND student_id=?")->execute([$eventId, $sid]);
            log_activity('Cancelled event registration', 'Attendance', $eventId, 'Event #' . $eventId . ' — student #' . $sid);
            flash('success', 'Registration cancelled.');
        }
    }
    redirect($rgBack);
}

 $stationEvent = null;
if (!$isStudent) {
    $eventId = (int)($_GET['event'] ?? 0);
    if ($eventId) {
        $ev = row("SELECT e.*, (SELECT COUNT(*) FROM event_registrations r WHERE r.event_id=e.id AND r.status='Registered') regs FROM events e WHERE e.id = ?", [$eventId]);
        if (!$ev) { flash('warning', 'Event not found.'); redirect(u('attendance/register.php')); }
        if (!can('events.manage') && !can_access_event($eventId, 'reg')) {
            flash('warning', 'You do not have registration access for this event.');
            redirect(u('attendance/register.php'));
        }
        $stationEvent = $ev;
    }
}

if ($isStudent) {
    $sid = (int)$_SESSION['student_id'];
    $open = rows("SELECT e.*, (SELECT status FROM event_registrations r WHERE r.event_id=e.id AND r.student_id=?) myStatus
                  FROM events e WHERE e.status IN ('Upcoming','Ongoing') AND e.event_date >= CURDATE() ORDER BY e.event_date", [$sid]);
    $myUpcoming = rows("SELECT r.id, r.event_id, r.registration_date, r.status, e.event_name, e.event_date, e.start_time, e.venue, e.status evt_status, e.event_image,
                        (SELECT a.status FROM attendance a WHERE a.event_id=e.id AND a.student_id=r.student_id) att_status
                        FROM event_registrations r JOIN events e ON e.id=r.event_id
                        WHERE r.student_id=? AND r.status='Registered' AND e.event_date >= CURDATE() AND e.status NOT IN ('Cancelled','Completed')
                        ORDER BY e.event_date", [$sid]);
    $myPast = rows("SELECT r.id, r.event_id, r.registration_date, r.status, e.event_name, e.event_date, e.venue, e.status evt_status,
                    (SELECT a.status FROM attendance a WHERE a.event_id=e.id AND a.student_id=r.student_id) att_status
                    FROM event_registrations r JOIN events e ON e.id=r.event_id
                    WHERE r.student_id=? AND (e.event_date < CURDATE() OR e.status IN ('Completed','Cancelled'))
                    ORDER BY e.event_date DESC LIMIT 15", [$sid]);
    $closedRecent = rows("SELECT e.*, (SELECT status FROM event_registrations r WHERE r.event_id=e.id AND r.student_id=?) myStatus
                          FROM events e WHERE e.status <> 'Cancelled' AND e.event_date >= DATE_SUB(CURDATE(), INTERVAL 14 DAY)
                          AND (e.status = 'Completed' OR e.event_date < CURDATE()) ORDER BY e.event_date DESC LIMIT 6", [$sid]);
    $students = []; $regList = []; $stationEvents = [];
} elseif ($stationEvent) {
    $students = rows("SELECT id, student_id, first_name, last_name, program, year_level, section FROM students WHERE status='Active' ORDER BY last_name, first_name");
    $regList = rows("SELECT r.id, r.event_id, r.registration_date, r.status reg_status,
                     s.id student_db_id, s.student_id student_no, s.first_name, s.last_name, s.program, s.year_level, s.section
                     FROM event_registrations r JOIN students s ON s.id=r.student_id
                     WHERE r.event_id = ? ORDER BY r.registration_date DESC LIMIT 100", [$stationEvent['id']]);
    $open = []; $myUpcoming = []; $myPast = []; $stationEvents = [];
} else {
    if (can('events.manage')) {
        $stationEvents = rows("SELECT e.*, (SELECT COUNT(*) FROM event_registrations r WHERE r.event_id=e.id AND r.status='Registered') regs
                               FROM events e WHERE e.status <> 'Cancelled' ORDER BY (e.status='Ongoing') DESC, e.event_date DESC LIMIT 60");
    } else {
        $ids = officer_event_ids('reg');
        $stationEvents = $ids
            ? rows("SELECT e.*, (SELECT COUNT(*) FROM event_registrations r WHERE r.event_id=e.id AND r.status='Registered') regs
                    FROM events e WHERE e.status <> 'Cancelled' AND e.id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")
                    ORDER BY (e.status='Ongoing') DESC, e.event_date DESC LIMIT 60", $ids)
            : [];
    }
    $students = []; $regList = []; $open = []; $myUpcoming = []; $myPast = [];
}

if (!$isStudent && !$stationEvent && ($_GET['export'] ?? '') === 'csv') {
    $data = array_map(fn($r) => [$r['event_name'], $r['student_no'], $r['first_name'] . ' ' . $r['last_name'], $r['registration_date'], $r['reg_status']],
        rows("SELECT e.event_name, s.student_id student_no, s.first_name, s.last_name, r.registration_date, r.status reg_status
              FROM event_registrations r JOIN events e ON e.id=r.event_id JOIN students s ON s.id=r.student_id
              ORDER BY r.registration_date DESC LIMIT 1000"));
    export_csv('event_registrations.csv', ['Event','Student ID','Student Name','Registration Date','Status'], $data);
}


function rg_when(array $ev): array {
    $d = (int)round((strtotime($ev['event_date']) - strtotime(date('Y-m-d'))) / 86400);
    if (($ev['status'] ?? '') === 'Ongoing' && $d <= 0) return ['Happening now', 'is-now'];
    if ($d === 0) return ['Today', 'is-now'];
    if ($d === 1) return ['Tomorrow', 'is-soon'];
    if ($d > 1 && $d <= 14) return ['In ' . $d . ' days', ''];
    if ($d > 14) return ['In ' . (int)ceil($d / 7) . ' weeks', ''];
    return [$d === -1 ? 'Yesterday' : abs($d) . ' days ago', ''];
}
function rg_cover(array $ev, int $h = 132): string {
    $style = 'height:' . $h . 'px;';
    if (event_image_url($ev['event_image'] ?? '')) {
        return '<div class="fx-cover" style="' . $style . 'background-image:url(' . e(event_image_url($ev['event_image'])) . ')">';
    }
    return '<div class="fx-cover fx-cover-none" style="' . $style . '"><span>' . e(mb_strtoupper(mb_substr($ev['event_name'], 0, 1))) . '</span>';
}
function rg_pill(string $status): string
{
    $map = ['Registered' => 'ok', 'Cancelled' => 'bad'];
    return '<span class="fx-pill fx-pill-' . ($map[$status] ?? 'mute') . '">' . e($status) . '</span>';
}

$self = fn(array $q = []) => u('attendance/register.php' . ($q ? '?' . http_build_query($q) : ''));
$closedMsg = null;
$allRegs = [];
if ($isStudent) {
    $view = in_array($_GET['view'] ?? '', ['events', 'mine'], true) ? $_GET['view'] : 'events';
} elseif ($stationEvent) {
    $closedMsg = rg_closed($stationEvent);
    $view = !$closedMsg && ($_GET['view'] ?? '') !== 'list' ? 'scan' : 'list';
    $sv = fn(string $v) => $self(['event' => $stationEvent['id'], 'view' => $v]);
} else {
    $view = ($_GET['view'] ?? '') === 'recent' ? 'recent' : 'events';
    if ($view === 'recent') {
        $allRegs = rows("SELECT r.id, r.event_id, r.registration_date, r.status reg_status, e.event_name,
                         s.student_id student_no, s.first_name, s.last_name, s.program, s.year_level, s.section
                         FROM event_registrations r JOIN events e ON e.id=r.event_id JOIN students s ON s.id=r.student_id
                         ORDER BY r.registration_date DESC LIMIT 100");
    }
}

$page_title = 'Event Registration';
require_once __DIR__ . '/../../src/header.php';
?>
<style>
.fx { --fx-navy: #0B1F3A; --fx-orange: #F5821F; --fx-line: #e4e8ee; --fx-soft: #f6f8fb; --fx-muted: #6b7686; --fx-green: #167a49; --fx-red: #c62839; --fx-radius: 16px; --fx-shadow: 0 1px 2px rgba(11, 31, 58, .04), 0 8px 24px rgba(11, 31, 58, .06); }
.fx-bar { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: .75rem; margin-bottom: 1rem; }
.fx-h { margin: 0; font-size: 1.25rem; font-weight: 800; color: var(--fx-navy); }
.fx-lead { margin: .15rem 0 0; font-size: .86rem; color: var(--fx-muted); }
.fx-back { display: inline-flex; align-items: center; gap: .4rem; margin-bottom: .85rem; font-size: .84rem; font-weight: 600; color: var(--fx-muted); text-decoration: none; }
.fx-back:hover { color: var(--fx-orange); }
.fx-card { background: #fff; border: 1px solid var(--fx-line); border-radius: var(--fx-radius); box-shadow: var(--fx-shadow); overflow: hidden; }
.fx-card-head { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem; padding: 1rem 1.25rem; border-bottom: 1px solid var(--fx-line); }
.fx-card-icon { display: inline-flex; align-items: center; justify-content: center; width: 40px; height: 40px; border-radius: 12px; background: rgba(245, 130, 31, .12); color: var(--fx-orange); font-size: 1.15rem; flex: none; }
.fx-card-title { margin: 0; font-size: .98rem; font-weight: 700; color: var(--fx-navy); line-height: 1.2; }
.fx-card-sub { margin: 2px 0 0; font-size: .78rem; color: var(--fx-muted); }
.fx-card-body { padding: 1.25rem; }
.fx-nav { display: flex; gap: .25rem; padding: .35rem .75rem 0; margin-bottom: 1rem; background: #fff; border: 1px solid var(--fx-line); border-radius: var(--fx-radius); box-shadow: var(--fx-shadow); overflow-x: auto; }
.fx-tab { display: inline-flex; align-items: center; gap: .5rem; padding: .7rem 1rem; border: 0; border-bottom: 3px solid transparent; background: transparent; font-size: .86rem; font-weight: 600; color: var(--fx-muted); white-space: nowrap; text-decoration: none; transition: color .15s ease, border-color .15s ease; }
.fx-tab:hover { color: var(--fx-navy); }
.fx-tab.active { color: var(--fx-navy); border-bottom-color: var(--fx-orange); }
.fx-count { display: inline-flex; align-items: center; justify-content: center; min-width: 24px; height: 24px; padding: 0 .5rem; border-radius: 999px; background: #e9edf3; color: var(--fx-navy); font-size: .72rem; font-weight: 700; }
.fx-tab.active .fx-count { background: var(--fx-orange); color: #fff; }
.fx-stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 150px), 1fr)); gap: .75rem; margin-bottom: 1rem; }
.fx-stat { display: flex; align-items: center; gap: .85rem; padding: .9rem 1.1rem; background: #fff; border: 1px solid var(--fx-line); border-radius: var(--fx-radius); box-shadow: var(--fx-shadow); }
.fx-stat > i { display: inline-flex; align-items: center; justify-content: center; width: 40px; height: 40px; border-radius: 12px; background: rgba(245, 130, 31, .12); color: var(--fx-orange); font-size: 1.1rem; flex: none; }
.fx-stat strong { display: block; font-size: 1.4rem; line-height: 1.1; color: var(--fx-navy); font-variant-numeric: tabular-nums; }
.fx-stat span { font-size: .76rem; color: var(--fx-muted); }
.fx-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 290px), 1fr)); gap: 1rem; }
.fx-ev { display: flex; flex-direction: column; position: relative; background: #fff; border: 1px solid var(--fx-line); border-radius: var(--fx-radius); box-shadow: var(--fx-shadow); overflow: hidden; transition: transform .15s ease, box-shadow .15s ease; }
.fx-ev:hover { transform: translateY(-2px); box-shadow: 0 2px 4px rgba(11, 31, 58, .06), 0 14px 32px rgba(11, 31, 58, .1); }
.fx-ev.is-registered { border-color: #a9dcc2; }
.fx-ev.is-locked { background: #fafbfc; }
.fx-ev.is-locked:hover { transform: none; box-shadow: var(--fx-shadow); }
.fx-ev.is-locked .fx-cover { filter: grayscale(1); opacity: .7; }
.fx-ev.is-locked .fx-ev-body { opacity: .8; }
.fx-cover { position: relative; background-size: cover; background-position: center; }
.fx-cover-none { display: grid; place-items: center; background: linear-gradient(135deg, #0B1F3A 0%, #1d3a66 100%); }
.fx-cover-none span { font-size: 2.6rem; font-weight: 800; color: rgba(255, 255, 255, .9); }
.fx-badge { position: absolute; top: 10px; right: 10px; }
.fx-lockchip { position: absolute; top: 10px; left: 10px; z-index: 1; display: inline-flex; align-items: center; gap: .35rem; padding: .25rem .7rem; border-radius: 999px; background: rgba(11, 31, 58, .88); color: #fff; font-size: .72rem; font-weight: 600; }
.fx-datebox { position: absolute; left: 16px; bottom: -24px; width: 52px; padding: 5px 0 6px; border: 1px solid var(--fx-line); border-radius: 12px; background: #fff; text-align: center; line-height: 1.1; box-shadow: 0 2px 8px rgba(11, 31, 58, .1); }
.fx-datebox span { display: block; font-size: .66rem; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: var(--fx-orange); }
.fx-datebox strong { font-size: 1.2rem; color: var(--fx-navy); }
.fx-ev-body { flex: 1; padding: 2rem 1.1rem .5rem; }
.fx-when { display: inline-block; padding: .2rem .65rem; border-radius: 999px; background: var(--fx-soft); color: var(--fx-muted); font-size: .72rem; font-weight: 700; }
.fx-when.is-soon { background: #fff4ec; color: #c4520f; }
.fx-when.is-now { background: #e9f7ef; color: #146c43; }
.fx-ev-name { margin: .45rem 0; font-size: 1.04rem; font-weight: 700; line-height: 1.25; color: var(--fx-navy); }
.fx-meta { display: flex; flex-direction: column; gap: .2rem; font-size: .82rem; color: var(--fx-muted); }
.fx-meta i { width: 18px; color: #9aa4b3; }
.fx-note { margin-top: .7rem; padding: .5rem .7rem; border-radius: 10px; background: #fff7f0; color: #9a4a12; font-size: .78rem; }
.fx-ev-foot { display: flex; align-items: center; gap: .5rem; padding: .8rem 1.1rem 1.1rem; margin-top: auto; }
.fx-regstate { flex: 1; display: flex; align-items: center; gap: .5rem; padding: .5rem .75rem; border-radius: 10px; background: #e9f7ef; color: #146c43; font-size: .86rem; font-weight: 600; }
.fx-regstate.is-muted { background: #eef0f4; color: #5b6b84; }
.fx-ghost-danger { padding: .4rem .6rem; border: 0; border-radius: 8px; background: none; color: var(--fx-red); font-size: .82rem; font-weight: 600; }
.fx-ghost-danger:hover { background: #fdecee; }
.fx-fold { margin-top: 1.5rem; }
.fx-fold > summary { display: flex; align-items: center; gap: .5rem; padding: .85rem 1.1rem; background: #fff; border: 1px solid var(--fx-line); border-radius: var(--fx-radius); box-shadow: var(--fx-shadow); font-size: .9rem; font-weight: 700; color: var(--fx-navy); cursor: pointer; list-style: none; }
.fx-fold > summary::-webkit-details-marker { display: none; }
.fx-fold > summary .chev { margin-left: auto; color: var(--fx-muted); font-size: .8rem; transition: transform .15s ease; }
.fx-fold[open] > summary .chev { transform: rotate(180deg); }
.fx-fold .fx-grid { margin-top: 1rem; }
.fx-seg { display: inline-flex; padding: 3px; border-radius: 12px; background: #e9edf3; }
.fx-seg button { display: inline-flex; align-items: center; gap: .45rem; padding: .35rem .9rem; border: 0; border-radius: 9px; background: transparent; font-size: .8rem; font-weight: 600; color: var(--fx-muted); }
.fx-seg button.active { background: #fff; color: var(--fx-navy); box-shadow: 0 1px 3px rgba(11, 31, 58, .12); }
.fx-row { display: flex; align-items: center; gap: .9rem; padding: .85rem 1.25rem; border-bottom: 1px solid #eef1f5; }
.fx-row:last-child { border-bottom: 0; }
.fx-row-main { flex: 1; min-width: 0; }
.fx-row-title { font-size: .9rem; font-weight: 700; color: var(--fx-navy); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.fx-row-meta { font-size: .76rem; color: var(--fx-muted); }
.fx-date { display: flex; flex-direction: column; align-items: center; justify-content: center; width: 48px; height: 52px; border-radius: 12px; background: var(--fx-soft); border: 1px solid var(--fx-line); line-height: 1.1; flex: none; }
.fx-date span { font-size: .64rem; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: var(--fx-orange); }
.fx-date strong { font-size: 1.15rem; color: var(--fx-navy); }
.fx-hero { display: flex; flex-wrap: wrap; align-items: center; gap: 1rem; padding: 1.1rem 1.25rem; margin-bottom: 1rem; background: #fff; border: 1px solid var(--fx-line); border-radius: var(--fx-radius); box-shadow: var(--fx-shadow); }
.fx-hero-name { font-size: 1.15rem; font-weight: 800; line-height: 1.2; color: var(--fx-navy); }
.fx-hero-meta { margin-top: .2rem; font-size: .8rem; color: var(--fx-muted); }
.fx-hero-side { display: flex; align-items: center; gap: 1rem; margin-left: auto; }
.fx-bignum { text-align: right; line-height: 1.1; }
.fx-bignum strong { display: block; font-size: 2rem; font-weight: 800; color: var(--fx-navy); font-variant-numeric: tabular-nums; }
.fx-bignum span { font-size: .76rem; color: var(--fx-muted); }
.fx-banner { display: flex; gap: .9rem; align-items: flex-start; padding: 1rem 1.2rem; margin-bottom: 1rem; border-radius: var(--fx-radius); background: #f3f4f7; border: 1px solid #d9dde5; }
.fx-banner > i { font-size: 1.5rem; line-height: 1; color: #5b6b84; }
.fx-banner strong { display: block; color: var(--fx-navy); }
.fx-banner span { font-size: .86rem; color: var(--fx-muted); }
.fx-label { display: block; margin-bottom: .3rem; font-size: .68rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--fx-muted); }
.fx-scan-wrap { position: relative; }
.fx-scan-wrap > .bi { position: absolute; left: 1.1rem; top: 50%; transform: translateY(-50%); font-size: 1.4rem; color: var(--fx-orange); pointer-events: none; }
.fx-scan { height: 60px; padding-left: 3.2rem; padding-right: 7.5rem; font-size: 1.1rem; font-weight: 600; border: 2px solid var(--fx-line); border-radius: 14px; background: var(--fx-soft); transition: border-color .15s ease, box-shadow .15s ease, background-color .15s ease; }
.fx-scan:focus { background: #fff; border-color: var(--fx-orange); box-shadow: 0 0 0 .25rem rgba(245, 130, 31, .18); }
.fx-scan-go { position: absolute; right: 8px; top: 8px; height: 44px; padding: 0 1.1rem; border-radius: 10px; }
.fx-tools { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .6rem; margin-top: .85rem; }
.fx-help { margin-top: .5rem; font-size: .76rem; color: var(--fx-muted); }
.fx-hint { font-size: .76rem; color: var(--fx-muted); }
.fx-hint kbd { padding: .1rem .4rem; border-radius: 6px; background: #eef1f6; color: var(--fx-navy); font-size: .72rem; box-shadow: none; }
.fx-result { margin-top: 1rem; min-height: 150px; }
.fx-idle { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: .4rem; min-height: 150px; padding: 1rem; border: 2px dashed var(--fx-line); border-radius: 14px; text-align: center; color: var(--fx-muted); font-size: .82rem; }
.fx-idle strong { font-size: .92rem; color: var(--fx-navy); }
.fx-dot { width: 10px; height: 10px; border-radius: 50%; background: #22b573; animation: fx-pulse 1.8s ease-out infinite; }
.fx-panel { display: flex; gap: .85rem; align-items: flex-start; padding: 1rem 1.1rem; border: 1px solid var(--fx-line); border-radius: 14px; background: #fff; animation: fx-rise .25s ease; }
.fx-panel.found { display: block; padding: 0; overflow: hidden; }
.fx-panel.ok { background: #effbf5; border-color: #bfe9d3; }
.fx-panel.warn { background: #fff8e8; border-color: #f0d9a3; }
.fx-panel.bad { background: #fdeeef; border-color: #f3c2c7; }
.fx-panel-ico { font-size: 1.5rem; line-height: 1; }
.fx-panel.ok .fx-panel-ico { color: #22b573; }
.fx-panel.warn .fx-panel-ico { color: #b7791f; }
.fx-panel.bad .fx-panel-ico { color: var(--fx-red); }
.fx-panel-title { font-weight: 700; color: var(--fx-navy); }
.fx-panel-text { margin-top: .15rem; font-size: .86rem; }
.fx-who { display: flex; align-items: center; gap: .85rem; padding: 1rem 1.1rem; background: var(--fx-soft); border-bottom: 1px solid var(--fx-line); }
.fx-name { font-size: 1.05rem; font-weight: 700; line-height: 1.2; color: var(--fx-navy); }
.fx-sub { font-size: .78rem; color: var(--fx-muted); }
.fx-state { padding: .9rem 1.1rem 0; font-size: .86rem; }
.fx-actions { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; padding: .9rem 1.1rem 1.1rem; }
.fx-avatar { display: inline-flex; align-items: center; justify-content: center; width: 38px; height: 38px; border-radius: 50%; background: var(--fx-navy); color: var(--fx-orange); font-size: .85rem; font-weight: 700; flex: none; }
.fx-avatar-lg { width: 48px; height: 48px; font-size: 1.1rem; }
.fx-pill { display: inline-flex; align-items: center; gap: .35rem; padding: .25rem .7rem; border-radius: 999px; font-size: .74rem; font-weight: 700; white-space: nowrap; }
.fx-pill::before { content: ""; width: 6px; height: 6px; border-radius: 50%; background: currentColor; }
.fx-pill-ok { background: rgba(34, 181, 115, .14); color: var(--fx-green); }
.fx-pill-bad { background: rgba(220, 53, 69, .12); color: var(--fx-red); }
.fx-pill-warn { background: rgba(255, 193, 7, .22); color: #8a6500; }
.fx-pill-mute { background: #eceef3; color: #5b6b84; }
.fx-search { position: relative; }
.fx-search > .bi { position: absolute; left: .85rem; top: 50%; transform: translateY(-50%); color: var(--fx-muted); pointer-events: none; }
.fx-search .form-control { padding-left: 2.3rem; }
.fx-card-pop { overflow: visible; position: relative; z-index: 5; }
.fx-bar-search { min-width: 240px; }
.fx-select-sm { max-width: 170px; }
.fx-search-lg .form-control { height: 48px; padding-right: 2.6rem; border-radius: 12px; font-size: 1rem; scroll-margin-top: 90px; }
.fx-search-clear { position: absolute; right: .4rem; top: 50%; transform: translateY(-50%); display: none; align-items: center; justify-content: center; width: 32px; height: 32px; border: 0; border-radius: 50%; background: none; color: var(--fx-muted); }
.fx-search-clear.show { display: inline-flex; }
.fx-search-clear:hover { background: #eef1f5; color: var(--fx-navy); }
.fx-drop { display: none; position: absolute; left: 0; right: 0; top: 100%; z-index: 30; margin-top: 6px; max-height: min(360px, 55vh); overflow-y: auto; overscroll-behavior: contain; background: #fff; border: 1px solid var(--fx-line); border-radius: 12px; box-shadow: 0 14px 32px rgba(11, 31, 58, .14); }
.fx-drop.show { display: block; }
.fx-drop-head { position: sticky; top: 0; z-index: 1; padding: .45rem .85rem; background: var(--fx-soft); border-bottom: 1px solid var(--fx-line); font-size: .74rem; font-weight: 600; color: var(--fx-muted); }
.fx-opt { display: flex; align-items: center; gap: .75rem; width: 100%; padding: .6rem .85rem; border: 0; border-bottom: 1px solid #eef1f5; background: none; text-align: left; scroll-margin-top: 34px; }
.fx-opt:last-child { border-bottom: 0; }
.fx-opt:hover, .fx-opt.active { background: #fff4ec; }
.fx-opt-main { flex: 1; min-width: 0; }
.fx-opt-name, .fx-opt-meta { display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.fx-opt-name { font-size: .9rem; font-weight: 700; line-height: 1.25; color: var(--fx-navy); }
.fx-opt-meta { margin-top: 1px; font-size: .76rem; color: var(--fx-muted); }
.fx-opt mark { padding: 0; border-radius: 3px; background: rgba(245, 130, 31, .24); color: inherit; }
.fx-drop .none { padding: .9rem 1rem; font-size: .82rem; color: var(--fx-muted); }
.fx-drop .none strong { display: block; margin-bottom: .1rem; font-size: .88rem; color: var(--fx-navy); }
.fx-feed { display: flex; flex-direction: column; gap: .5rem; max-height: 300px; overflow-y: auto; }
.fx-feed-empty { padding: 1.5rem .5rem; text-align: center; font-size: .82rem; color: var(--fx-muted); }
.fx-feed-item { display: flex; align-items: center; gap: .7rem; padding: .65rem .8rem; border-radius: 12px; background: var(--fx-soft); font-size: .82rem; animation: fx-rise .25s ease; }
.fx-feed-item > .bi { font-size: 1.15rem; flex: none; }
.fx-feed-name { font-weight: 700; color: var(--fx-navy); }
.fx-feed-meta { font-size: .72rem; color: var(--fx-muted); }
.fx-toolbar { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem; padding: 1rem 1.25rem; border-bottom: 1px solid var(--fx-line); background: var(--fx-soft); }
.fx-toolbar .fx-search { flex: 1; min-width: 200px; max-width: 320px; }
.fx-chips { display: inline-flex; padding: 3px; border-radius: 12px; background: #e9edf3; }
.fx-chip { display: inline-flex; align-items: center; gap: .4rem; padding: .35rem .85rem; border: 0; border-radius: 9px; background: transparent; font-size: .8rem; font-weight: 600; color: var(--fx-muted); }
.fx-chip b { font-weight: 700; }
.fx-chip.is-active { background: #fff; color: var(--fx-navy); box-shadow: 0 1px 3px rgba(11, 31, 58, .12); }
.fx-tablewrap { max-height: 560px; overflow: auto; }
.fx-table { margin: 0; }
.fx-table thead th { position: sticky; top: 0; z-index: 1; padding: .75rem 1rem; background: var(--fx-soft); border-bottom: 1px solid var(--fx-line); font-size: .68rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--fx-muted); white-space: nowrap; }
.fx-table tbody td { padding: .8rem 1rem; border-color: #eef1f5; font-size: .86rem; vertical-align: middle; }
.fx-table tbody tr:hover > td { background: #fbfcfe; }
.fx-person { display: flex; align-items: center; gap: .75rem; min-width: 0; }
.fx-person-name { font-weight: 700; line-height: 1.2; color: var(--fx-navy); }
.fx-person-id { font-size: .74rem; color: var(--fx-muted); }
.fx-prog { display: inline-block; padding: .2rem .6rem; border-radius: 8px; background: #eef1f6; color: var(--fx-navy); font-size: .76rem; font-weight: 600; white-space: nowrap; }
.fx-muted { color: var(--fx-muted); }
.fx-empty { display: flex; flex-direction: column; align-items: center; gap: .4rem; padding: 2.5rem 1rem; text-align: center; color: var(--fx-muted); font-size: .85rem; }
.fx-empty > .bi { font-size: 2rem; color: #c8d0dc; }
.fx-empty strong { color: var(--fx-navy); }
.fx-cam { position: relative; overflow: hidden; border-radius: 14px; background: #0a1424; aspect-ratio: 16 / 9; }
.fx-cam video { width: 100%; height: 100%; object-fit: cover; display: block; }
.fx-cam-frame { position: absolute; inset: 0; margin: auto; width: 52%; aspect-ratio: 1; max-height: 80%; border-radius: 18px; border: 2px solid rgba(255, 255, 255, .85); box-shadow: 0 0 0 999px rgba(10, 20, 36, .45); pointer-events: none; }
.fx-cam-status { margin-top: .6rem; font-size: .8rem; color: var(--fx-muted); }
.fx-toast { position: fixed; right: 20px; bottom: 20px; z-index: 3000; padding: .7rem 1.1rem; border-radius: 12px; background: var(--fx-navy); color: #fff; font-size: .86rem; box-shadow: 0 10px 28px rgba(0, 0, 0, .25); animation: fx-rise .25s ease; }
@keyframes fx-rise { from { opacity: 0; transform: translateY(6px); } to { opacity: 1; transform: none; } }
@keyframes fx-pulse { 0% { box-shadow: 0 0 0 0 rgba(34, 181, 115, .45); } 70% { box-shadow: 0 0 0 10px rgba(34, 181, 115, 0); } 100% { box-shadow: 0 0 0 0 rgba(34, 181, 115, 0); } }
@media (max-width: 767.98px) {
  .fx-h { font-size: 1.1rem; }
  .fx-bar-search { width: 100%; min-width: 0; }
  .fx-card-head { padding: .9rem 1rem; }
  .fx-card-body { padding: 1rem; }
  .fx-toolbar { padding: .85rem 1rem; }
  .fx-toolbar .fx-search { flex: 1 1 100%; max-width: none; }
  .fx-select-sm { max-width: none; flex: 1 1 140px; }
  .fx-chips { max-width: 100%; overflow-x: auto; }
  .fx-chip { white-space: nowrap; }
  .fx-hero { padding: 1rem; }
  .fx-row { flex-wrap: wrap; padding: .75rem 1rem; }
  .fx-row-main { flex: 1 1 140px; }
  .fx-tab { padding: .65rem .85rem; }
  .fx-table thead th { padding: .65rem .75rem; }
  .fx-table tbody td { padding: .65rem .75rem; }
  .fx-seg { width: 100%; }
  .fx-seg button { flex: 1; justify-content: center; }
  .fx-cam { aspect-ratio: 4 / 3; }
}
@media (max-width: 575.98px) {
  .fx-hero-side { margin-left: 0; width: 100%; justify-content: space-between; }
  .fx-bignum { text-align: left; }
  .fx-stats { grid-template-columns: repeat(2, 1fr); }
  .fx-stat { padding: .75rem; gap: .65rem; }
  .fx-scan { height: 56px; padding-right: 1rem; font-size: 1rem; }
  .fx-scan-go { position: static; width: 100%; margin-top: .6rem; height: 44px; }
  .fx-who { flex-wrap: wrap; }
  .fx-who-chip { width: 100%; }
  .fx-actions .btn { flex: 1 1 auto; }
  .fx-toast { left: 12px; right: 12px; bottom: 12px; text-align: center; }
  .fx-drop { max-height: min(320px, 45vh); }
}
@media (prefers-reduced-motion: reduce) {
  .fx-dot, .fx-panel, .fx-feed-item, .fx-toast { animation: none; }
  .fx-ev, .fx-tab, .fx-scan, .fx-fold > summary .chev { transition: none; }
}
</style>

<div class="fx">

<?php if ($isStudent):
    $openRegistered = count(array_filter($open, fn($e) => $e['myStatus'] === 'Registered'));
?>

  <div class="fx-bar">
    <div>
      <h2 class="fx-h">Event Registration</h2>
      <p class="fx-lead"><?php
        if (!$open) echo 'Nothing is open for registration right now.';
        else echo count($open) . ' ' . (count($open) === 1 ? 'event is' : 'events are') . ' open for registration.' . ($openRegistered ? ' You are registered for ' . $openRegistered . '.' : '');
      ?></p>
    </div>
  </div>

  <nav class="fx-nav" aria-label="Event registration sections">
    <a class="fx-tab <?= $view === 'events' ? 'active' : '' ?>" href="<?= $self(['view' => 'events']) ?>"><i class="bi bi-calendar-event"></i> Open events <span class="fx-count"><?= count($open) ?></span></a>
    <a class="fx-tab <?= $view === 'mine' ? 'active' : '' ?>" href="<?= $self(['view' => 'mine']) ?>"><i class="bi bi-bookmark-check"></i> My registrations <span class="fx-count"><?= count($myUpcoming) ?></span></a>
  </nav>

  <?php if ($view === 'events'): ?>

    <?php if (!$open): ?>
    <div class="fx-card"><div class="fx-empty"><i class="bi bi-calendar-x"></i><strong>No open events</strong><span>New events show up here as soon as the organization opens them. Check back later.</span></div></div>
    <?php else: ?>
    <div class="fx-grid">
      <?php foreach ($open as $ev): [$whenLabel, $whenCls] = rg_when($ev); $isReg = $ev['myStatus'] === 'Registered'; ?>
      <article class="fx-ev <?= $isReg ? 'is-registered' : '' ?>">
        <?= rg_cover($ev) ?>
          <span class="fx-badge"><?= badge($ev['status']) ?></span>
          <div class="fx-datebox"><span><?= date('M', strtotime($ev['event_date'])) ?></span><strong><?= date('j', strtotime($ev['event_date'])) ?></strong></div>
        </div>
        <div class="fx-ev-body">
          <span class="fx-when <?= $whenCls ?>"><?= e($whenLabel) ?></span>
          <div class="fx-ev-name"><?= e($ev['event_name']) ?></div>
          <div class="fx-meta">
            <div><i class="bi bi-calendar3"></i> <?= date('l, M j, Y', strtotime($ev['event_date'])) ?></div>
            <div><i class="bi bi-clock"></i> <?= t_fmt($ev['start_time']) ?> &ndash; <?= t_fmt($ev['end_time']) ?></div>
            <div><i class="bi bi-geo-alt"></i> <?= e($ev['venue'] ?: 'Venue to be announced') ?></div>
          </div>
          <?php if (!empty($ev['requires_registration'])): ?>
          <div class="fx-note"><i class="bi bi-person-lock me-1"></i>You must register to have your attendance recorded.</div>
          <?php endif; ?>
        </div>
        <div class="fx-ev-foot">
          <?php if ($isReg): ?>
          <div class="fx-regstate"><i class="bi bi-check-circle-fill"></i> You're registered</div>
          <form method="post" data-confirm="Cancel your registration for <?= e($ev['event_name']) ?>?" data-confirm-btn="Yes, cancel">
            <?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="event_id" value="<?= $ev['id'] ?>">
            <button class="fx-ghost-danger">Cancel</button>
          </form>
          <?php elseif (student_registration_block($ev)): ?>
          <button type="button" class="btn btn-light w-100" disabled><i class="bi bi-lock-fill me-1"></i>Happening now &ndash; registration closed</button>
          <?php else:
            $confirmMsg = ($ev['myStatus'] === 'Cancelled' ? 'Register again for ' : 'Register for ') . '<strong>' . e($ev['event_name']) . '</strong>?<br><span class="text-muted">' . date('D, M j, Y', strtotime($ev['event_date'])) . ' &middot; ' . t_fmt($ev['start_time']) . ' &middot; ' . e($ev['venue'] ?: 'TBA') . '</span>' . (!empty($ev['requires_registration']) ? '<br><br>This event requires registration before your attendance can be recorded.' : ''); ?>
          <form method="post" class="w-100" data-confirm="<?= e($confirmMsg) ?>" data-confirm-btn="Yes, register">
            <?= csrf_field() ?><input type="hidden" name="action" value="register"><input type="hidden" name="event_id" value="<?= $ev['id'] ?>">
            <button class="btn btn-orange w-100"><?= $ev['myStatus'] === 'Cancelled' ? 'Register again' : 'Register' ?></button>
          </form>
          <?php endif; ?>
        </div>
      </article>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if ($closedRecent): ?>
    <details class="fx-fold">
      <summary><i class="bi bi-lock-fill text-muted"></i> Recently closed <span class="fx-count"><?= count($closedRecent) ?></span><i class="bi bi-chevron-down chev"></i></summary>
      <div class="fx-grid">
        <?php foreach ($closedRecent as $ev): $wasReg = ($ev['myStatus'] ?? '') === 'Registered'; ?>
        <article class="fx-ev is-locked">
          <?= rg_cover($ev) ?>
            <span class="fx-lockchip"><i class="bi bi-lock-fill"></i> Registration closed</span>
            <span class="fx-badge"><?= badge($ev['status']) ?></span>
            <div class="fx-datebox"><span><?= date('M', strtotime($ev['event_date'])) ?></span><strong><?= date('j', strtotime($ev['event_date'])) ?></strong></div>
          </div>
          <div class="fx-ev-body">
            <span class="fx-when">Closed</span>
            <div class="fx-ev-name"><?= e($ev['event_name']) ?></div>
            <div class="fx-meta">
              <div><i class="bi bi-calendar3"></i> <?= date('l, M j, Y', strtotime($ev['event_date'])) ?></div>
              <div><i class="bi bi-clock"></i> <?= t_fmt($ev['start_time']) ?> &ndash; <?= t_fmt($ev['end_time']) ?></div>
              <div><i class="bi bi-geo-alt"></i> <?= e($ev['venue'] ?: 'Venue to be announced') ?></div>
            </div>
          </div>
          <div class="fx-ev-foot">
            <?php if ($wasReg): ?>
            <div class="fx-regstate is-muted"><i class="bi bi-check-circle-fill"></i> You were registered</div>
            <?php else: ?>
            <button type="button" class="btn btn-light w-100" disabled><i class="bi bi-lock-fill me-1"></i>Registration closed</button>
            <?php endif; ?>
          </div>
        </article>
        <?php endforeach; ?>
      </div>
    </details>
    <?php endif; ?>

  <?php else: ?>

    <div class="fx-card">
      <div class="fx-card-head">
        <span class="fx-card-icon"><i class="bi bi-bookmark-check"></i></span>
        <div>
          <h3 class="fx-card-title">Your registrations</h3>
          <p class="fx-card-sub">Events you signed up for and how they went</p>
        </div>
        <div class="fx-seg ms-auto" role="tablist">
          <button type="button" class="active" data-bs-toggle="pill" data-bs-target="#rgUpcoming" role="tab">Upcoming <span class="fx-count"><?= count($myUpcoming) ?></span></button>
          <button type="button" data-bs-toggle="pill" data-bs-target="#rgPast" role="tab">Past <span class="fx-count"><?= count($myPast) ?></span></button>
        </div>
      </div>
      <div class="tab-content">
        <div class="tab-pane fade show active" id="rgUpcoming" role="tabpanel">
          <?php if (!$myUpcoming): ?>
          <div class="fx-empty"><i class="bi bi-calendar-plus"></i><strong>Nothing coming up</strong><span>You haven't registered for any upcoming events. <a href="<?= $self(['view' => 'events']) ?>">Browse open events</a> to get started.</span></div>
          <?php endif; ?>
          <?php foreach ($myUpcoming as $r): ?>
          <div class="fx-row">
            <div class="fx-date"><span><?= date('M', strtotime($r['event_date'])) ?></span><strong><?= date('j', strtotime($r['event_date'])) ?></strong></div>
            <div class="fx-row-main">
              <div class="fx-row-title"><?= e($r['event_name']) ?></div>
              <div class="fx-row-meta"><?= e($r['venue'] ?: 'TBA') ?> &middot; <?= t_fmt($r['start_time']) ?></div>
            </div>
            <?= badge($r['evt_status']) ?>
            <form method="post" data-confirm="Cancel your registration for <?= e($r['event_name']) ?>?" data-confirm-btn="Yes, cancel">
              <?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="event_id" value="<?= $r['event_id'] ?>">
              <button class="btn btn-sm btn-outline-danger" title="Cancel registration" aria-label="Cancel registration for <?= e($r['event_name']) ?>"><i class="bi bi-x-lg"></i></button>
            </form>
          </div>
          <?php endforeach; ?>
        </div>
        <div class="tab-pane fade" id="rgPast" role="tabpanel">
          <?php if (!$myPast): ?>
          <div class="fx-empty"><i class="bi bi-clock-history"></i><strong>No past events yet</strong><span>Events you attend will be listed here with your attendance result.</span></div>
          <?php endif; ?>
          <?php foreach ($myPast as $r): ?>
          <div class="fx-row">
            <div class="fx-date"><span><?= date('M', strtotime($r['event_date'])) ?></span><strong><?= date('j', strtotime($r['event_date'])) ?></strong></div>
            <div class="fx-row-main">
              <div class="fx-row-title"><?= e($r['event_name']) ?></div>
              <div class="fx-row-meta"><?= d_fmt($r['event_date']) ?> &middot; <?= e($r['venue'] ?: 'TBA') ?></div>
            </div>
            <?php if ($r['att_status']): ?><?= badge($r['att_status']) ?>
            <?php elseif ($r['status'] === 'Cancelled'): ?><?= badge('Cancelled') ?>
            <?php else: ?><span class="fx-row-meta">No attendance recorded</span><?php endif; ?>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>

  <?php endif; ?>

<?php elseif ($stationEvent):
    $nReg = 0; $nCan = 0;
    foreach ($regList as $r) { if ($r['reg_status'] === 'Registered') $nReg++; else $nCan++; }
?>

  <a class="fx-back" href="<?= $self() ?>"><i class="bi bi-arrow-left"></i> All events</a>

  <div class="fx-hero">
    <div class="fx-date"><span><?= date('M', strtotime($stationEvent['event_date'])) ?></span><strong><?= date('j', strtotime($stationEvent['event_date'])) ?></strong></div>
    <div style="min-width:0">
      <div class="fx-hero-name"><?= e($stationEvent['event_name']) ?></div>
      <div class="fx-hero-meta"><?= d_fmt($stationEvent['event_date']) ?> &middot; <?= t_fmt($stationEvent['start_time']) ?>&ndash;<?= t_fmt($stationEvent['end_time']) ?> &middot; <?= e($stationEvent['venue'] ?: 'TBA') ?></div>
    </div>
    <div class="fx-hero-side">
      <div class="fx-bignum"><strong id="rgCount"><?= (int)$stationEvent['regs'] ?></strong><span>registered</span></div>
      <?= badge($stationEvent['status']) ?>
    </div>
  </div>

  <?php if ($closedMsg): ?>
  <div class="fx-banner" role="alert"><i class="bi bi-lock-fill"></i><div>
    <strong>Registration is closed</strong>
    <span><?= e($closedMsg) ?> This station is locked. You can still review who registered, but nothing can be added or changed.</span>
  </div></div>
  <?php endif; ?>

  <nav class="fx-nav" aria-label="Station sections">
    <?php if (!$closedMsg): ?>
    <a class="fx-tab <?= $view === 'scan' ? 'active' : '' ?>" href="<?= $sv('scan') ?>"><i class="bi bi-upc-scan"></i> Register</a>
    <?php endif; ?>
    <a class="fx-tab <?= $view === 'list' ? 'active' : '' ?>" href="<?= $sv('list') ?>"><i class="bi bi-list-ul"></i> Registrations <span class="fx-count" id="rgNavCount"><?= $nReg ?></span></a>
  </nav>

  <?php if ($view === 'scan'): ?>

  <div class="row g-3">
    <div class="col-12 col-xl-7">
      <div class="fx-card h-100">
        <div class="fx-card-head">
          <span class="fx-card-icon"><i class="bi bi-upc-scan"></i></span>
          <div>
            <h3 class="fx-card-title">Registration Station</h3>
            <p class="fx-card-sub">Tap an ID, scan a QR code or type a Student ID</p>
          </div>
        </div>
        <div class="fx-card-body">
          <form id="regScanForm" autocomplete="off">
            <?= csrf_field() ?>
            <input type="hidden" name="event_id" id="regEvent" value="<?= (int)$stationEvent['id'] ?>">
            <label class="fx-label" for="regScanInput">Student ID</label>
            <div class="fx-scan-wrap">
              <i class="bi bi-upc-scan"></i>
              <input type="text" id="regScanInput" class="form-control fx-scan" placeholder="Tap ID here" autofocus aria-describedby="regScanHelp">
              <button type="submit" class="btn btn-orange fx-scan-go"><i class="bi bi-search"></i> Look up</button>
            </div>
            <div class="fx-tools">
              <div class="form-check form-switch mb-0">
                <input class="form-check-input" type="checkbox" role="switch" id="rgInstant">
                <label class="form-check-label small" for="rgInstant">Register right away when an ID is scanned</label>
              </div>
              <button type="button" class="btn btn-outline-navy btn-sm" id="regCamToggle"><i class="bi bi-camera-video"></i> Start QR scanner</button>
            </div>
            <div id="regScanHelp" class="fx-help">With the switch off, check the student's details first, then press Enter to register. <span class="fx-hint d-none d-lg-inline">Press <kbd>/</kbd> to focus &middot; <kbd>Esc</kbd> to clear</span></div>
            <div id="regResult" class="fx-result" role="status" aria-live="polite">
              <div class="fx-idle"><span class="fx-dot"></span><strong>Ready for the next student</strong><span>Their details appear here after a scan.</span></div>
            </div>
          </form>
          <div class="mt-3" id="regCamCard" style="display:none">
            <div class="d-flex align-items-center justify-content-between mb-2">
              <strong class="small text-navy"><i class="bi bi-camera-video me-2 text-orange"></i>Camera scanner</strong>
              <button type="button" class="btn btn-sm btn-outline-danger" id="regCamStop"><i class="bi bi-x-lg"></i> Stop</button>
            </div>
            <div class="fx-cam">
              <video id="regCamVideo" autoplay playsinline muted></video>
              <div class="fx-cam-frame"></div>
            </div>
            <canvas id="regCamCanvas" class="d-none"></canvas>
            <div class="fx-cam-status" id="regCamStatus"></div>
          </div>
        </div>
      </div>
    </div>
    <div class="col-12 col-xl-5">
      <div class="fx-card fx-card-pop mb-3">
        <div class="fx-card-head">
          <span class="fx-card-icon"><i class="bi bi-people"></i></span>
          <div>
            <h3 class="fx-card-title">Find a student</h3>
            <p class="fx-card-sub">For students without their ID</p>
          </div>
        </div>
        <div class="fx-card-body">
          <div class="fx-search fx-search-lg" id="regSearchWrap">
            <i class="bi bi-search"></i>
            <input type="text" id="regSearch" class="form-control" placeholder="Search by name or student ID" autocomplete="off" autocapitalize="off" spellcheck="false" inputmode="search" enterkeyhint="search" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="regSearchDrop" aria-label="Find a student">
            <button type="button" class="fx-search-clear" id="regSearchClear" aria-label="Clear search"><i class="bi bi-x-lg"></i></button>
            <div class="fx-drop" id="regSearchDrop" role="listbox" aria-label="Matching students"></div>
          </div>
          <div class="fx-help">Type part of a first name, last name or ID number, then pick the student from the list.</div>
          <div class="visually-hidden" id="regSearchStatus" role="status" aria-live="polite"></div>
        </div>
      </div>
      <div class="fx-card">
        <div class="fx-card-head">
          <span class="fx-card-icon"><i class="bi bi-receipt"></i></span>
          <div>
            <h3 class="fx-card-title">This session</h3>
            <p class="fx-card-sub">Changes you made at this station</p>
          </div>
          <span class="fx-count ms-auto" id="regFeedCount">0</span>
        </div>
        <div class="fx-card-body">
          <div class="fx-feed" id="regFeed"><div class="fx-feed-empty" id="regFeedEmpty">Registrations you make will be listed here.</div></div>
        </div>
      </div>
    </div>
  </div>

  <?php else: ?>

  <div class="fx-card">
    <form id="rgListForm" onsubmit="return false"><?= csrf_field() ?></form>
    <div class="fx-toolbar">
      <div class="fx-search"><i class="bi bi-search"></i><input type="search" id="rgFilter" class="form-control form-control-sm" placeholder="Search this list" aria-label="Search registrations"></div>
      <div class="fx-chips" id="rgChips">
        <button type="button" class="fx-chip is-active" data-rg-status="" aria-pressed="true">All <b data-count="all"><?= count($regList) ?></b></button>
        <button type="button" class="fx-chip" data-rg-status="Registered" aria-pressed="false">Registered <b data-count="Registered"><?= $nReg ?></b></button>
        <button type="button" class="fx-chip" data-rg-status="Cancelled" aria-pressed="false">Cancelled <b data-count="Cancelled"><?= $nCan ?></b></button>
      </div>
      <span class="small fx-muted ms-auto">Latest 100</span>
    </div>
    <div class="fx-tablewrap">
      <table class="table fx-table align-middle">
        <thead><tr><th>Student</th><th class="d-none d-md-table-cell">Program</th><th class="d-none d-sm-table-cell">Registered on</th><th>Status</th><?php if (!$closedMsg): ?><th class="text-end">Action</th><?php endif; ?></tr></thead>
        <tbody id="rgRegBody">
        <?php if (!$regList): ?>
          <tr id="rgEmptyRow"><td colspan="<?= $closedMsg ? 4 : 5 ?>"><div class="fx-empty"><i class="bi bi-people"></i><span><?= $closedMsg ? 'No one registered for this event.' : 'No registrations yet. Open the Register tab and scan the first ID to begin.' ?></span></div></td></tr>
        <?php endif; ?>
        <?php foreach ($regList as $r): ?>
          <tr data-sid="<?= e($r['student_no']) ?>" data-status="<?= e($r['reg_status']) ?>">
            <td>
              <div class="fx-person">
                <span class="fx-avatar"><?= e(mb_strtoupper(mb_substr($r['first_name'], 0, 1))) ?></span>
                <div class="min-w-0">
                  <div class="fx-person-name"><?= e($r['first_name'] . ' ' . $r['last_name']) ?></div>
                  <div class="fx-person-id"><?= e($r['student_no']) ?><span class="d-md-none"> &middot; <?= e($r['program']) ?> <?= (int)$r['year_level'] ?>-<?= e($r['section']) ?></span></div>
                  <div class="fx-person-id d-sm-none fx-when-m"><?= dt_fmt($r['registration_date']) ?></div>
                </div>
              </div>
            </td>
            <td class="d-none d-md-table-cell"><span class="fx-prog"><?= e($r['program']) ?> <?= (int)$r['year_level'] ?>-<?= e($r['section']) ?></span></td>
            <td class="small d-none d-sm-table-cell"><?= dt_fmt($r['registration_date']) ?></td>
            <td><?= rg_pill($r['reg_status']) ?></td>
            <?php if (!$closedMsg): ?><td class="text-end">
              <?php if ($r['reg_status'] === 'Registered'): ?>
              <button type="button" class="btn btn-sm btn-outline-danger fx-row-act" data-act="cancel" data-sid="<?= e($r['student_no']) ?>"><i class="bi bi-x-lg"></i> <span class="d-none d-md-inline">Cancel</span></button>
              <?php else: ?>
              <button type="button" class="btn btn-sm btn-outline-navy fx-row-act" data-act="register" data-sid="<?= e($r['student_no']) ?>"><i class="bi bi-arrow-counterclockwise"></i> <span class="d-none d-md-inline">Register again</span></button>
              <?php endif; ?>
            </td><?php endif; ?>
          </tr>
        <?php endforeach; ?>
          <tr id="rgNoMatch" class="d-none"><td colspan="<?= $closedMsg ? 4 : 5 ?>"><div class="fx-empty"><i class="bi bi-search"></i><span>No one in the list matches that search.</span></div></td></tr>
        </tbody>
      </table>
    </div>
  </div>

  <?php endif; ?>

<?php else:
    $evTotal = count($stationEvents);
    $evLive = count(array_filter($stationEvents, fn($e) => ($e['status'] ?? '') === 'Ongoing'));
    $evOpen = count(array_filter($stationEvents, fn($e) => !rg_closed($e)));
    $regTotal = array_sum(array_column($stationEvents, 'regs'));
?>

  <div class="fx-bar">
    <div>
      <h2 class="fx-h">Event Registration</h2>
      <p class="fx-lead">Pick an event to open its registration station.</p>
    </div>
    <?php if ($view === 'events' && $evTotal > 6): ?>
    <div class="fx-search fx-bar-search"><i class="bi bi-search"></i><input type="search" id="rgEvSearch" class="form-control form-control-sm" placeholder="Search events" aria-label="Search events"></div>
    <?php endif; ?>
  </div>

  <nav class="fx-nav" aria-label="Event registration sections">
    <a class="fx-tab <?= $view === 'events' ? 'active' : '' ?>" href="<?= $self(['view' => 'events']) ?>"><i class="bi bi-calendar-event"></i> Events <span class="fx-count"><?= $evTotal ?></span></a>
    <a class="fx-tab <?= $view === 'recent' ? 'active' : '' ?>" href="<?= $self(['view' => 'recent']) ?>"><i class="bi bi-clock-history"></i> Recent registrations</a>
  </nav>

  <?php if ($view === 'events'): ?>

    <?php if (!$stationEvents): ?>
    <div class="fx-card"><div class="fx-empty"><i class="bi bi-calendar-x"></i><strong>No events assigned to you</strong><span>The administrator assigns event access under System &rsaquo; Officer Access. Ask them to add you to an event.</span></div></div>
    <?php else: ?>
    <div class="fx-stats">
      <div class="fx-stat"><i class="bi bi-calendar-event"></i><div><strong><?= $evTotal ?></strong><span>Events</span></div></div>
      <div class="fx-stat"><i class="bi bi-broadcast"></i><div><strong><?= $evLive ?></strong><span>Happening now</span></div></div>
      <div class="fx-stat"><i class="bi bi-unlock"></i><div><strong><?= $evOpen ?></strong><span>Open for registration</span></div></div>
      <div class="fx-stat"><i class="bi bi-people"></i><div><strong><?= (int)$regTotal ?></strong><span>Total registered</span></div></div>
    </div>
    <div class="fx-grid" id="rgEvList">
      <?php foreach ($stationEvents as $ev): $locked = (bool)rg_closed($ev); $stUrl = $self(['event' => $ev['id']]); ?>
      <article class="fx-ev<?= $locked ? ' is-locked' : '' ?>" data-evcard>
        <?= rg_cover($ev, 120) ?>
          <?php if ($locked): ?><span class="fx-lockchip"><i class="bi bi-lock-fill"></i> Locked</span><?php endif; ?>
          <span class="fx-badge"><?= badge($ev['status']) ?></span>
          <div class="fx-datebox"><span><?= date('M', strtotime($ev['event_date'])) ?></span><strong><?= date('j', strtotime($ev['event_date'])) ?></strong></div>
        </div>
        <div class="fx-ev-body">
          <div class="fx-ev-name"><?= e($ev['event_name']) ?></div>
          <div class="fx-meta">
            <div><i class="bi bi-calendar3"></i> <?= date('D, M j, Y', strtotime($ev['event_date'])) ?></div>
            <div><i class="bi bi-people"></i> <?= (int)$ev['regs'] ?> registered</div>
          </div>
        </div>
        <div class="fx-ev-foot">
          <?php if ($locked): ?>
          <button type="button" class="btn btn-light w-100" disabled title="<?= e(rg_closed($ev)) ?>"><i class="bi bi-lock-fill me-1"></i>Registration closed</button>
          <a class="btn btn-outline-navy" href="<?= $self(['event' => $ev['id'], 'view' => 'list']) ?>" title="View registrations (read-only)" aria-label="View registrations for <?= e($ev['event_name']) ?>"><i class="bi bi-list-ul"></i></a>
          <?php else: ?>
          <a class="btn btn-orange w-100" href="<?= $stUrl ?>"><i class="bi bi-upc-scan me-1"></i>Open Station</a>
          <?php endif; ?>
        </div>
      </article>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <script>
    (function () {
      var ev = document.getElementById('rgEvSearch');
      if (!ev) return;
      ev.addEventListener('input', function () {
        var q = ev.value.trim().toLowerCase();
        [].forEach.call(document.querySelectorAll('#rgEvList [data-evcard]'), function (c) {
          c.style.display = (!q || c.textContent.toLowerCase().indexOf(q) !== -1) ? '' : 'none';
        });
      });
    })();
    </script>

  <?php else: ?>

  <div class="fx-card">
    <div class="fx-toolbar">
      <div class="fx-search"><i class="bi bi-search"></i><input type="search" id="rgAllFilter" class="form-control form-control-sm" placeholder="Search event or student" aria-label="Search registrations"></div>
      <select id="rgAllStatus" class="form-select form-select-sm fx-select-sm" aria-label="Filter by status">
        <option value="">All statuses</option><option value="Registered">Registered</option><option value="Cancelled">Cancelled</option>
      </select>
      <span class="small fx-muted ms-auto">Latest 100</span>
      <?= tool_link($self(['export' => 'csv'])) ?>
    </div>
    <div class="fx-tablewrap">
      <table class="table fx-table align-middle">
        <thead><tr><th>Event</th><th>Student</th><th class="d-none d-md-table-cell">Program</th><th class="d-none d-sm-table-cell">Registered on</th><th>Status</th></tr></thead>
        <tbody id="rgAllBody">
        <?php if (!$allRegs): ?>
          <tr><td colspan="5"><div class="fx-empty"><i class="bi bi-inbox"></i><span>No registrations yet. They appear here once students sign up or officers register them.</span></div></td></tr>
        <?php endif; ?>
        <?php foreach ($allRegs as $r): ?>
          <tr data-status="<?= e($r['reg_status']) ?>">
            <td class="small fw-semibold"><?= e($r['event_name']) ?></td>
            <td>
              <div class="fx-person">
                <span class="fx-avatar"><?= e(mb_strtoupper(mb_substr($r['first_name'], 0, 1))) ?></span>
                <div class="min-w-0">
                  <div class="fx-person-name"><?= e($r['first_name'] . ' ' . $r['last_name']) ?></div>
                  <div class="fx-person-id"><?= e($r['student_no']) ?><span class="d-md-none"> &middot; <?= e($r['program']) ?> <?= (int)$r['year_level'] ?>-<?= e($r['section']) ?></span></div>
                  <div class="fx-person-id d-sm-none fx-when-m"><?= dt_fmt($r['registration_date']) ?></div>
                </div>
              </div>
            </td>
            <td class="d-none d-md-table-cell"><span class="fx-prog"><?= e($r['program']) ?> <?= (int)$r['year_level'] ?>-<?= e($r['section']) ?></span></td>
            <td class="small d-none d-sm-table-cell"><?= dt_fmt($r['registration_date']) ?></td>
            <td><?= rg_pill($r['reg_status']) ?></td>
          </tr>
        <?php endforeach; ?>
          <tr id="rgAllNone" class="d-none"><td colspan="5"><div class="fx-empty"><i class="bi bi-search"></i><span>Nothing matches your filters.</span></div></td></tr>
        </tbody>
      </table>
    </div>
  </div>

  <script>
  (function () {
    var f = document.getElementById('rgAllFilter'), s = document.getElementById('rgAllStatus'), none = document.getElementById('rgAllNone');
    function run() {
      var q = f.value.trim().toLowerCase(), st = s.value, rows = document.querySelectorAll('#rgAllBody tr[data-status]'), shown = 0;
      [].forEach.call(rows, function (r) {
        var ok = (!st || r.getAttribute('data-status') === st) && (!q || r.textContent.toLowerCase().indexOf(q) !== -1);
        r.style.display = ok ? '' : 'none';
        if (ok) shown++;
      });
      none.classList.toggle('d-none', !(rows.length && !shown));
    }
    f.addEventListener('input', run);
    s.addEventListener('change', run);
  })();
  </script>

  <?php endif; ?>

<?php endif; ?>

</div>

<?php if (!$isStudent && $stationEvent && $view === 'scan'):
    $regStatus = [];
    foreach (rows('SELECT s.student_id student_no, r.status FROM event_registrations r JOIN students s ON s.id = r.student_id WHERE r.event_id = ?', [$stationEvent['id']]) as $rs) {
        $regStatus[$rs['student_no']] = $rs['status'];
    }
?>
<script src="https://cdn.jsdelivr.net/npm/jsqr@1.4.0/dist/jsQR.js"></script>
<script>
(function () {
  var form = document.getElementById('regScanForm');
  if (!form) return;
  var $ = function (id) { return document.getElementById(id); };
  var input = $('regScanInput'), result = $('regResult'), evId = $('regEvent').value,
      feed = $('regFeed'), feedEmpty = $('regFeedEmpty'), feedCount = $('regFeedCount'),
      countEl = $('rgCount'), navCount = $('rgNavCount'), instant = $('rgInstant'),
      token = form.querySelector('input[name=_token]').value,
      ENDPOINT = '<?= u('attendance/register.php') ?>',
      storeKey = 'rgFeed' + evId,
      idleHTML = result.innerHTML, count = parseInt(countEl.textContent, 10) || 0,
      items = [], busy = false, resetTimer = null, fromSearch = false,
      coarse = !!(window.matchMedia && window.matchMedia('(pointer: coarse)').matches);

  try { instant.checked = localStorage.getItem('rgInstant') === '1'; } catch (e) {}
  instant.addEventListener('change', function () {
    try { localStorage.setItem('rgInstant', instant.checked ? '1' : '0'); } catch (e) {}
    input.focus();
  });

  function esc(s) { return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;'); }
  function sound(ok) { var f = ok ? window.scanSoundSuccess : window.scanSoundError; if (typeof f === 'function') f(); }

  function toast(msg) {
    var t = document.createElement('div');
    t.className = 'fx-toast';
    t.setAttribute('role', 'status');
    t.textContent = msg;
    document.body.appendChild(t);
    setTimeout(function () { t.remove(); }, 3200);
  }

  function notice(kind, icon, title, html) {
    return '<div class="fx-panel ' + kind + '"><i class="bi ' + icon + ' fx-panel-ico"></i><div><div class="fx-panel-title">' + esc(title) + '</div>'
      + (html ? '<div class="fx-panel-text">' + html + '</div>' : '') + '</div></div>';
  }
  function idle() { result.removeAttribute('data-sid'); result.innerHTML = idleHTML; }
  function autoIdle(ms) { clearTimeout(resetTimer); resetTimer = setTimeout(idle, ms || 6000); }
  function reveal() {
    var r = result.getBoundingClientRect();
    if (r.top < 0 || r.bottom > window.innerHeight) result.scrollIntoView({ behavior: 'smooth', block: 'center' });
  }
  function show(html, idleAfter) { clearTimeout(resetTimer); result.innerHTML = html; reveal(); if (idleAfter) autoIdle(idleAfter); }
  function refocus() {
    input.value = '';
    if (fromSearch && coarse) { fromSearch = false; return; }
    fromSearch = false;
    input.focus();
  }

  function regAjax(fields, cb) {
    var fd = new FormData();
    fd.append('_token', token);
    for (var k in fields) fd.append(k, fields[k]);
    fetch(ENDPOINT, { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
      .then(function (r) {
        return r.text().then(function (txt) {
          var res;
          try { res = JSON.parse(txt); }
          catch (err) {
            var clean = String(txt).replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 180);
            throw new Error('The server sent an unexpected reply (HTTP ' + r.status + ').' + (clean ? ' ' + clean : ''));
          }
          return res;
        });
      })
      .then(cb)
      .catch(function (err) {
        busy = false;
        show(notice('bad', 'bi-wifi-off', 'Could not reach the server', esc(err.message)), 0);
        sound(false);
        refocus();
      });
  }

  function statusChip(status) {
    var map = { Registered: 'ok', Cancelled: 'bad' };
    if (!status) return '<span class="fx-pill fx-pill-warn">Not registered</span>';
    return '<span class="fx-pill fx-pill-' + (map[status] || 'mute') + '">' + esc(status) + '</span>';
  }

  function renderStudent(d) {
    var reg = d.reg_status === 'Registered', when = '';
    if (reg && d.reg_date) { var dt = new Date(d.reg_date.replace(' ', 'T')); when = isNaN(dt) ? '' : dt.toLocaleString(); }
    var state, actions;
    if (reg) {
      state = 'Already registered' + (when ? ' on ' + esc(when) : '') + '.' + (d.att_status ? ' Attendance: <strong>' + esc(d.att_status) + '</strong>.' : '');
      actions = '<button type="button" class="btn btn-sm btn-outline-danger" id="regDoCancel"><i class="bi bi-x-lg"></i> Cancel registration</button>'
        + '<button type="button" class="btn btn-sm btn-light" id="regDismiss">Done</button>';
    } else {
      state = d.reg_status === 'Cancelled' ? 'Registration was cancelled earlier. Register again to restore it.' : 'Not registered for this event yet.';
      actions = '<button type="button" class="btn btn-orange" id="regDoRegister"><i class="bi bi-check-lg"></i> Register</button>'
        + '<button type="button" class="btn btn-sm btn-light" id="regDismiss">Skip</button>'
        + '<span class="fx-hint ms-auto">Press Enter to register</span>';
    }
    result.setAttribute('data-sid', d.sid);
    show('<div class="fx-panel found"><div class="fx-who"><span class="fx-avatar fx-avatar-lg">' + esc(d.name.charAt(0)) + '</span>'
      + '<div style="min-width:0"><div class="fx-name">' + esc(d.name) + '</div>'
      + '<div class="fx-sub">' + esc(d.sid) + ' &middot; ' + esc(d.program) + (d.position ? ' &middot; ' + esc(d.position) : '') + '</div></div>'
      + '<div class="ms-auto fx-who-chip">' + statusChip(d.reg_status) + '</div></div>'
      + '<div class="fx-state">' + state + '</div><div class="fx-actions">' + actions + '</div></div>', 0);
  }

  function doLookup(sid) {
    show(notice('', 'bi-hourglass-split', 'Looking up ' + sid + '…', ''), 0);
    regAjax({ ajax_lookup: 1, scan_id: sid, event_id: evId }, function (res) {
      if (!res.ok) {
        if (res.closed) {
          show(notice('warn', 'bi-lock-fill', 'Registration is closed', esc(res.message) + '<br>Reload the page to see the latest status.'), 0);
          sound(false);
          refocus();
          return;
        }
        var nf = /^No active student/.test(res.message);
        show(notice('bad', 'bi-person-x', nf ? 'No active student with that ID' : 'Could not check that ID', nf ? 'Check the ID and scan again, or search by name.' : esc(res.message)), 7000);
        sound(false);
        refocus();
        return;
      }
      if (res.reg_status) registered[res.sid] = res.reg_status;
      if (instant.checked && res.reg_status !== 'Registered') { act('register', res.sid); return; }
      if (instant.checked && res.reg_status === 'Registered') sound(false);
      renderStudent(res);
      refocus();
    });
  }

  function feedNode(item) {
    var cancel = item.mode === 'cancel';
    var div = document.createElement('div');
    div.className = 'fx-feed-item';
    div.innerHTML = '<i class="bi ' + (cancel ? 'bi-x-circle-fill text-danger' : 'bi-check-circle-fill text-success') + '"></i>'
      + '<div><div class="fx-feed-name">' + esc(item.name) + ' <span class="fw-normal fx-muted">' + esc(item.sid) + '</span></div>'
      + '<div class="fx-feed-meta">' + (cancel ? 'Cancelled' : 'Registered') + ' at ' + esc(item.time) + '</div></div>';
    return div;
  }
  function saveFeed() { try { sessionStorage.setItem(storeKey, JSON.stringify(items.slice(0, 30))); } catch (e) {} }
  function addFeed(res) {
    var item = { name: res.name, sid: res.sid, mode: res.mode, time: res.time };
    items.unshift(item);
    saveFeed();
    feedEmpty.style.display = 'none';
    feedCount.textContent = items.length;
    feed.prepend(feedNode(item));
    while (feed.querySelectorAll('.fx-feed-item').length > 30) feed.lastChild.remove();
  }
  try { items = JSON.parse(sessionStorage.getItem(storeKey) || '[]'); } catch (e) { items = []; }
  if (!Array.isArray(items)) items = [];
  if (items.length) {
    feedEmpty.style.display = 'none';
    feedCount.textContent = items.length;
    items.forEach(function (item) { feed.appendChild(feedNode(item)); });
  }

  function act(mode, sid) {
    if (busy) return;
    busy = true;
    var btn = $(mode === 'register' ? 'regDoRegister' : 'regDoCancel');
    if (btn) { btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving…'; }
    regAjax({ ajax_register: 1, scan_id: sid, event_id: evId, mode: mode }, function (res) {
      busy = false;
      if (res.ok) {
        var cancel = res.mode === 'cancel';
        show(notice(cancel ? 'warn' : 'ok', cancel ? 'bi-x-circle-fill' : 'bi-check-circle-fill', cancel ? 'Registration cancelled' : 'Registered',
          '<strong>' + esc(res.name) + '</strong><br>' + esc(res.sid) + ' &middot; ' + esc(res.program) + ' &middot; ' + esc(res.time)), 5000);
        if (cancel) count = Math.max(0, count - 1); else if (res.was !== 'Registered') count += 1;
        registered[res.sid] = cancel ? 'Cancelled' : 'Registered';
        countEl.textContent = count;
        navCount.textContent = count;
        addFeed(res);
        sound(true);
        toast((cancel ? 'Cancelled: ' : 'Registered: ') + res.name);
      } else {
        show(notice('bad', 'bi-exclamation-octagon', 'Not saved', esc(res.message)), 7000);
        sound(false);
      }
      refocus();
    });
  }

  form.addEventListener('submit', function (e) { e.preventDefault(); if (input.value.trim()) doLookup(input.value.trim()); });
  input.addEventListener('keydown', function (e) {
    if (e.key === 'Enter' && !input.value.trim()) {
      var go = $('regDoRegister');
      if (go && !go.disabled) { e.preventDefault(); act('register', result.getAttribute('data-sid')); }
    }
    if (e.key === 'Escape') { input.value = ''; idle(); }
  });
  document.addEventListener('keydown', function (e) {
    var tag = (e.target.tagName || '').toLowerCase();
    if (e.key === '/' && tag !== 'input' && tag !== 'textarea' && tag !== 'select') {
      e.preventDefault();
      input.focus();
    }
  });
  result.addEventListener('click', function (e) {
    var sid = result.getAttribute('data-sid');
    if (e.target.closest('#regDoRegister')) act('register', sid);
    else if (e.target.closest('#regDoCancel')) act('cancel', sid);
    else if (e.target.closest('#regDismiss')) { idle(); input.focus(); }
  });

  var sBox = $('regSearch'), sDrop = $('regSearchDrop'), sClear = $('regSearchClear'), sLive = $('regSearchStatus'),
      activeIdx = -1, shown = [], MAX_HITS = 8,
      registered = <?= json_encode((object)$regStatus, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
      data = <?= json_encode($students, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

  function norm(s) {
    s = String(s == null ? '' : s).toLowerCase();
    return s.normalize ? s.normalize('NFD').replace(/[\u0300-\u036f]/g, '') : s;
  }
  function escRe(s) { return s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); }
  data.forEach(function (s, i) { s._i = i; s._w = norm(s.first_name + ' ' + s.last_name + ' ' + s.student_id).split(/[\s,]+/); });

  function mark(text, re) {
    text = String(text == null ? '' : text);
    var out = '', last = 0, m;
    re.lastIndex = 0;
    while ((m = re.exec(text)) !== null) {
      if (!m[0]) { re.lastIndex++; continue; }
      out += esc(text.slice(last, m.index)) + '<mark>' + esc(m[0]) + '</mark>';
      last = m.index + m[0].length;
    }
    return out + esc(text.slice(last));
  }
  function scoreOf(s, tokens) {
    var total = 0;
    for (var i = 0; i < tokens.length; i++) {
      var best = 0;
      for (var j = 0; j < s._w.length; j++) {
        var pos = s._w[j].indexOf(tokens[i]);
        if (pos === -1) continue;
        var pts = s._w[j] === tokens[i] ? 3 : (pos === 0 ? 2 : 1);
        if (pts > best) best = pts;
      }
      if (!best) return 0;
      total += best;
    }
    return total;
  }
  function optHTML(s, i, re) {
    var st = registered[s.student_id];
    return '<button type="button" id="regOpt' + i + '" role="option" aria-selected="false" class="fx-opt" data-sid="' + esc(s.student_id) + '">'
      + '<span class="fx-avatar">' + esc(String(s.first_name).charAt(0).toUpperCase()) + '</span>'
      + '<span class="fx-opt-main"><span class="fx-opt-name">' + mark(s.last_name + ', ' + s.first_name, re) + '</span>'
      + '<span class="fx-opt-meta">' + mark(s.student_id, re) + ' &middot; ' + esc(s.program) + ' ' + esc(s.year_level) + '-' + esc(s.section) + '</span></span>'
      + (st ? statusChip(st) : '') + '</button>';
  }
  function openDrop() { sDrop.classList.add('show'); sBox.setAttribute('aria-expanded', 'true'); }
  function closeDrop() {
    sDrop.classList.remove('show');
    sBox.setAttribute('aria-expanded', 'false');
    sBox.removeAttribute('aria-activedescendant');
    activeIdx = -1;
  }
  function setActive(i, scroll) {
    var opts = sDrop.querySelectorAll('.fx-opt');
    if (!opts[i]) return;
    activeIdx = i;
    [].forEach.call(opts, function (b, n) {
      b.classList.toggle('active', n === i);
      b.setAttribute('aria-selected', n === i ? 'true' : 'false');
    });
    sBox.setAttribute('aria-activedescendant', opts[i].id);
    if (scroll) opts[i].scrollIntoView({ block: 'nearest' });
  }
  function render() {
    var raw = sBox.value.trim();
    sClear.classList.toggle('show', sBox.value.length > 0);
    if (!raw) { shown = []; sLive.textContent = ''; closeDrop(); return; }
    var tokens = norm(raw).split(/[\s,]+/).filter(Boolean), hits = [];
    data.forEach(function (s) { var sc = scoreOf(s, tokens); if (sc) hits.push({ s: s, sc: sc }); });
    hits.sort(function (a, b) { return b.sc - a.sc || a.s._i - b.s._i; });
    shown = hits.slice(0, MAX_HITS).map(function (h) { return h.s; });
    openDrop();
    if (!hits.length) {
      activeIdx = -1;
      sBox.removeAttribute('aria-activedescendant');
      sDrop.innerHTML = '<div class="none"><strong>No student found</strong>Check the spelling, or try only the last name or the ID number.</div>';
      sLive.textContent = 'No student found.';
      return;
    }
    var re = new RegExp(tokens.map(escRe).join('|'), 'gi'),
        head = hits.length > shown.length ? 'Showing ' + shown.length + ' of ' + hits.length + ' matches &middot; keep typing to narrow' : (hits.length === 1 ? '1 match' : hits.length + ' matches');
    sDrop.innerHTML = '<div class="fx-drop-head" role="presentation" aria-hidden="true">' + head + '</div>'
      + shown.map(function (s, i) { return optHTML(s, i, re); }).join('');
    sLive.textContent = hits.length + (hits.length === 1 ? ' student found.' : ' students found.');
    setActive(0, false);
  }
  function pick(sid) {
    closeDrop();
    sBox.value = '';
    sClear.classList.remove('show');
    sLive.textContent = '';
    fromSearch = true;
    if (coarse) sBox.blur();
    doLookup(sid);
  }

  sBox.addEventListener('input', render);
  sBox.addEventListener('focus', function () {
    if (sBox.value.trim()) render();
    if (coarse) setTimeout(function () { sBox.scrollIntoView({ block: 'start', behavior: 'smooth' }); }, 300);
  });
  sBox.addEventListener('keydown', function (e) {
    var open = sDrop.classList.contains('show'), n = shown.length;
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      if (!sBox.value.trim()) return;
      e.preventDefault();
      if (!open) { render(); return; }
      if (n) setActive((activeIdx + (e.key === 'ArrowDown' ? 1 : -1) + n) % n, true);
    } else if (e.key === 'Enter') {
      e.preventDefault();
      if (open && shown[activeIdx]) pick(shown[activeIdx].student_id);
    } else if (e.key === 'Escape') {
      e.preventDefault();
      if (open) closeDrop(); else { sBox.value = ''; sClear.classList.remove('show'); }
    } else if (e.key === 'Tab') {
      closeDrop();
    }
  });
  sDrop.addEventListener('mousedown', function (e) { e.preventDefault(); });
  sDrop.addEventListener('mousemove', function (e) {
    var b = e.target.closest('.fx-opt');
    if (!b) return;
    var i = [].indexOf.call(sDrop.querySelectorAll('.fx-opt'), b);
    if (i !== activeIdx) setActive(i, false);
  });
  sDrop.addEventListener('click', function (e) { var b = e.target.closest('.fx-opt'); if (b) pick(b.getAttribute('data-sid')); });
  sClear.addEventListener('click', function () { sBox.value = ''; render(); sBox.focus(); });
  document.addEventListener('click', function (e) { if (!e.target.closest('.fx-search')) closeDrop(); });

  var camBtn = $('regCamToggle'), camCard = $('regCamCard'), camVideo = $('regCamVideo'),
      camCanvas = $('regCamCanvas'), camStatus = $('regCamStatus'), camStream = null, camRAF = null;
  function camStop() {
    if (camRAF) { cancelAnimationFrame(camRAF); camRAF = null; }
    if (camStream) { camStream.getTracks().forEach(function (t) { t.stop(); }); camStream = null; }
    camCard.style.display = 'none';
    camBtn.innerHTML = '<i class="bi bi-camera-video"></i> Start QR scanner';
  }
  function camTick() {
    if (!camStream) return;
    if (camVideo.readyState === camVideo.HAVE_ENOUGH_DATA) {
      var w = camVideo.videoWidth, h = camVideo.videoHeight;
      if (w && h) {
        camCanvas.width = w;
        camCanvas.height = h;
        var ctx = camCanvas.getContext('2d', { willReadFrequently: true });
        ctx.drawImage(camVideo, 0, 0, w, h);
        var img = ctx.getImageData(0, 0, w, h);
        var code = jsQR(img.data, w, h, { inversionAttempts: 'dontInvert' });
        if (code && code.data) { camStop(); doLookup(code.data.trim()); return; }
      }
    }
    camRAF = requestAnimationFrame(camTick);
  }
  camBtn.addEventListener('click', function () {
    if (camStream) { camStop(); return; }
    camCard.style.display = '';
    if (typeof jsQR === 'undefined') { camStatus.textContent = 'The QR reader could not load. Check your internet connection.'; return; }
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) { camStatus.textContent = 'Camera is not available here. Open this page on localhost or HTTPS.'; return; }
    camBtn.innerHTML = '<i class="bi bi-camera-video-off"></i> Stop camera';
    camStatus.textContent = 'Starting camera…';
    navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } }).then(function (stream) {
      camStream = stream;
      camVideo.srcObject = stream;
      camVideo.play();
      camStatus.textContent = 'Hold the QR code on the ID card inside the frame.';
      camRAF = requestAnimationFrame(camTick);
    }).catch(function () {
      camStatus.textContent = 'The camera could not be opened. Allow camera access in your browser and try again.';
      camBtn.innerHTML = '<i class="bi bi-camera-video"></i> Start QR scanner';
    });
  });
  $('regCamStop').addEventListener('click', camStop);
})();
</script>
<?php endif; ?>

<?php if (!$isStudent && $stationEvent && $view === 'list'): ?>
<script>
(function () {
  var tbody = document.getElementById('rgRegBody'), filterEl = document.getElementById('rgFilter'), noMatch = document.getElementById('rgNoMatch'),
      countEl = document.getElementById('rgCount'), navCount = document.getElementById('rgNavCount'),
      tokenEl = document.querySelector('#rgListForm input[name=_token]'),
      evId = '<?= (int)$stationEvent['id'] ?>', ENDPOINT = '<?= u('attendance/register.php') ?>',
      count = parseInt(countEl.textContent, 10) || 0, statusFilter = '', busy = false;

  function esc(s) { return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;'); }
  function sound(ok) { var f = ok ? window.scanSoundSuccess : window.scanSoundError; if (typeof f === 'function') f(); }
  function toast(msg) {
    var t = document.createElement('div');
    t.className = 'fx-toast';
    t.setAttribute('role', 'status');
    t.textContent = msg;
    document.body.appendChild(t);
    setTimeout(function () { t.remove(); }, 3200);
  }

  function applyFilter() {
    var q = (filterEl.value || '').trim().toLowerCase(), rows = [].slice.call(tbody.querySelectorAll('tr[data-sid]')), shown = 0, n = { all: rows.length, Registered: 0, Cancelled: 0 };
    rows.forEach(function (r) {
      var st = r.getAttribute('data-status');
      n[st] = (n[st] || 0) + 1;
      var ok = (!statusFilter || st === statusFilter) && (!q || r.textContent.toLowerCase().indexOf(q) !== -1);
      r.style.display = ok ? '' : 'none';
      if (ok) shown++;
    });
    noMatch.classList.toggle('d-none', !(rows.length && !shown));
    [].forEach.call(document.querySelectorAll('#rgChips [data-count]'), function (el) { el.textContent = n[el.getAttribute('data-count')] || 0; });
  }
  filterEl.addEventListener('input', applyFilter);
  document.getElementById('rgChips').addEventListener('click', function (e) {
    var c = e.target.closest('.fx-chip');
    if (!c) return;
    statusFilter = c.getAttribute('data-rg-status');
    [].forEach.call(this.querySelectorAll('.fx-chip'), function (x) {
      var on = x === c;
      x.classList.toggle('is-active', on);
      x.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
    applyFilter();
  });

  if (!tokenEl) return;

  function actionBtn(sid, status) {
    return status === 'Registered'
      ? '<button type="button" class="btn btn-sm btn-outline-danger fx-row-act" data-act="cancel" data-sid="' + esc(sid) + '"><i class="bi bi-x-lg"></i> <span class="d-none d-md-inline">Cancel</span></button>'
      : '<button type="button" class="btn btn-sm btn-outline-navy fx-row-act" data-act="register" data-sid="' + esc(sid) + '"><i class="bi bi-arrow-counterclockwise"></i> <span class="d-none d-md-inline">Register again</span></button>';
  }
  function pill(status) {
    return '<span class="fx-pill fx-pill-' + (status === 'Registered' ? 'ok' : 'bad') + '">' + esc(status) + '</span>';
  }

  function run(row, mode, sid) {
    if (busy) return;
    busy = true;
    var fd = new FormData();
    fd.append('_token', tokenEl.value);
    fd.append('ajax_register', 1);
    fd.append('scan_id', sid);
    fd.append('event_id', evId);
    fd.append('mode', mode);
    fetch(ENDPOINT, { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
      .then(function (r) { return r.json(); })
      .then(function (res) {
        busy = false;
        if (!res.ok) {
          toast(res.message);
          sound(false);
          row.querySelector('.fx-row-act').disabled = false;
          return;
        }
        var cancel = res.mode === 'cancel', status = cancel ? 'Cancelled' : 'Registered', cells = row.children;
        row.setAttribute('data-status', status);
        cells[2].textContent = res.when;
        var wm = row.querySelector('.fx-when-m');
        if (wm) wm.textContent = res.when;
        cells[3].innerHTML = pill(status);
        cells[4].innerHTML = actionBtn(res.sid, status);
        if (cancel) count = Math.max(0, count - 1); else if (res.was !== 'Registered') count += 1;
        countEl.textContent = count;
        navCount.textContent = count;
        applyFilter();
        sound(true);
        toast((cancel ? 'Cancelled: ' : 'Registered: ') + res.name);
      })
      .catch(function () {
        busy = false;
        toast('Could not reach the server.');
        sound(false);
        var b = row.querySelector('.fx-row-act');
        if (b) b.disabled = false;
      });
  }

  tbody.addEventListener('click', function (e) {
    var b = e.target.closest('.fx-row-act');
    if (!b) return;
    var sid = b.getAttribute('data-sid'), mode = b.getAttribute('data-act');
    if (mode === 'cancel' && !b.classList.contains('is-confirm')) {
      b.classList.add('is-confirm', 'btn-danger');
      b.classList.remove('btn-outline-danger');
      b.innerHTML = '<i class="bi bi-exclamation-triangle"></i> Confirm cancel';
      setTimeout(function () {
        if (!b.isConnected || !b.classList.contains('is-confirm')) return;
        b.classList.remove('is-confirm', 'btn-danger');
        b.classList.add('btn-outline-danger');
        b.innerHTML = '<i class="bi bi-x-lg"></i> <span class="d-none d-md-inline">Cancel</span>';
      }, 3000);
      return;
    }
    b.disabled = true;
    run(b.closest('tr'), mode, sid);
  });
})();
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/../../src/footer.php'; ?>