<?php
require_once __DIR__ . '/../includes/auth.php';
require_login();
 $isStudent = ($_SESSION['role'] === 'student');
if (!$isStudent && !can('events.manage') && !can('officer.eventreg')) {
    flash('warning', 'Event registration is not available — the administrator has not assigned you to any events yet.');
    redirect(u('dashboard.php'));
}

function reg_json(callable $fn) { header('Content-Type: application/json'); $fn(); exit; }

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
        if ($ev['status'] === 'Cancelled') { $out(false, '"' . $ev['event_name'] . '" is cancelled.'); return; }
        $reg = row('SELECT status, registration_date FROM event_registrations WHERE event_id = ? AND student_id = ?', [$eventId, $stu['id']]);
        $att = row('SELECT status FROM attendance WHERE event_id = ? AND student_id = ?', [$eventId, $stu['id']]);
        $out(true, $stu['first_name'] . ' ' . $stu['last_name'], [
            'sid' => $stu['student_id'],
            'name' => $stu['first_name'] . ($stu['middle_name'] ? ' ' . mb_substr($stu['middle_name'], 0, 1) . '.' : '') . ' ' . $stu['last_name'],
            'course' => $stu['course'] . ' ' . (int)$stu['year_level'] . '-' . $stu['section'],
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
        $existing = row('SELECT status FROM event_registrations WHERE event_id = ? AND student_id = ?', [$eventId, $stu['id']]);
        if ($mode === 'register') {
            db()->prepare("INSERT INTO event_registrations (event_id, student_id, status, registration_date) VALUES (?,?,'Registered',NOW())
                           ON DUPLICATE KEY UPDATE status='Registered', registration_date=NOW()")->execute([$eventId, $stu['id']]);
            log_activity('Registered for event', 'Attendance', $eventId, $ev['event_name'] . ' — ' . $stu['student_id'] . ' (ID tap)');
            $out(true, 'Registered: ' . $stu['first_name'] . ' ' . $stu['last_name'] . ' — ' . $ev['event_name'], [
                'sid' => $stu['student_id'], 'name' => $stu['first_name'] . ' ' . $stu['last_name'],
                'event' => $ev['event_name'], 'mode' => 'register', 'time' => date('g:i A'),
            ]);
        } else {
            if (!$existing || $existing['status'] !== 'Registered') { $out(false, 'No active registration for this event.'); return; }
            db()->prepare("UPDATE event_registrations SET status='Cancelled' WHERE event_id=? AND student_id=?")->execute([$eventId, $stu['id']]);
            log_activity('Cancelled event registration', 'Attendance', $eventId, $ev['event_name'] . ' — ' . $stu['student_id']);
            $out(true, 'Registration cancelled: ' . $stu['first_name'] . ' ' . $stu['last_name'], [
                'sid' => $stu['student_id'], 'name' => $stu['first_name'] . ' ' . $stu['last_name'],
                'event' => $ev['event_name'], 'mode' => 'cancel', 'time' => date('g:i A'),
            ]);
        }
    });
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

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
    redirect(u('attendance/register.php'));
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
                        WHERE r.student_id=? AND r.status='Registered' AND e.event_date >= CURDATE() AND e.status <> 'Cancelled'
                        ORDER BY e.event_date", [$sid]);
    $myPast = rows("SELECT r.id, r.event_id, r.registration_date, r.status, e.event_name, e.event_date, e.venue, e.status evt_status,
                    (SELECT a.status FROM attendance a WHERE a.event_id=e.id AND a.student_id=r.student_id) att_status
                    FROM event_registrations r JOIN events e ON e.id=r.event_id
                    WHERE r.student_id=? AND (e.event_date < CURDATE() OR e.status IN ('Completed','Cancelled'))
                    ORDER BY e.event_date DESC LIMIT 15", [$sid]);
    $students = []; $regList = []; $stationEvents = [];
} elseif ($stationEvent) {
    $students = rows("SELECT id, student_id, first_name, last_name, course FROM students WHERE status='Active' ORDER BY last_name, first_name");
    $regList = rows("SELECT r.id, r.event_id, r.registration_date, r.status reg_status,
                     s.id student_db_id, s.student_id student_no, s.first_name, s.last_name, s.course, s.year_level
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

 $page_title = 'Event Registration';
require_once __DIR__ . '/../includes/header.php';
?>

<?php if ($isStudent): ?>
<div class="row g-3">
  <div class="col-12">
    <div class="d-flex align-items-center gap-2 mb-3">
      <div class="stat-icon stat-icon-orange"><i class="bi bi-calendar-heart"></i></div>
      <div>
        <div class="fw-bold text-navy">Available Events</div>
        <div class="xsmall text-muted"><?= count($open) ?> event(s) open for registration</div>
      </div>
    </div>

    <?php if (!$open): ?>
    <div class="evt-empty">
      <i class="bi bi-calendar-x"></i>
      <div class="fw-semibold text-navy">No open events right now</div>
      <div class="small">New events appear here once the organization opens them for registration.</div>
    </div>
    <?php endif; ?>

    <div class="row g-3">
      <?php foreach ($open as $ev): ?>
      <div class="col-12 col-md-6 col-xl-4">
        <div class="evt-card-fb">
          <div class="evt-fb-cover" style="<?= $ev['event_image'] ? 'background-image:url(' . e(u('assets/uploads/events/' . $ev['event_image'])) . ')' : '' ?>">
            <?= !$ev['event_image'] ? '<div class="evt-fb-noimg">' . e(mb_strtoupper(mb_substr($ev['event_name'], 0, 1))) . '</div>' : '' ?>
            <span class="evt-fb-badge"><?= badge($ev['status']) ?></span>
          </div>
          <div class="evt-fb-body">
            <div class="evt-fb-date"><?= date('D, M j', strtotime($ev['event_date'])) ?> &middot; <?= t_fmt($ev['start_time']) ?></div>
            <div class="evt-fb-title"><?= e($ev['event_name']) ?></div>
            <div class="evt-fb-meta">
              <i class="bi bi-geo-alt"></i> <?= e($ev['venue'] ?: 'TBA') ?><br>
              <i class="bi bi-clock"></i> <?= t_fmt($ev['start_time']) ?> &ndash; <?= t_fmt($ev['end_time']) ?>
              <?php if (!empty($ev['requires_registration'])): ?><br><i class="bi bi-person-lock"></i> Registration required to attend<?php endif; ?>
            </div>
          </div>
          <div class="evt-fb-actions">
            <?php if ($ev['myStatus'] === 'Registered'): ?>
            <span class="btn btn-success btn-sm" style="flex:1;pointer-events:none;"><i class="bi bi-check-lg"></i> Registered</span>
            <form method="post" data-confirm="Cancel your registration for this event?" style="flex:0 0 auto;">
              <?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="event_id" value="<?= $ev['id'] ?>">
              <button class="btn btn-outline-danger btn-sm">Cancel</button>
            </form>
            <?php else: ?>
            <?php $confirmMsg = ($ev['myStatus'] === 'Cancelled' ? 'Register again for ' : 'Register for ') . '<strong>' . e($ev['event_name']) . '</strong>?<br><span class="text-muted">' . date('D, M j, Y', strtotime($ev['event_date'])) . ' &middot; ' . t_fmt($ev['start_time']) . ' &middot; ' . e($ev['venue'] ?: 'TBA') . '</span>' . (!empty($ev['requires_registration']) ? '<br><br>This event requires registration before your attendance can be recorded.' : ''); ?>
            <form method="post" style="flex:1;" data-confirm="<?= e($confirmMsg) ?>" data-confirm-btn="Yes, register"><?= csrf_field() ?><input type="hidden" name="action" value="register"><input type="hidden" name="event_id" value="<?= $ev['id'] ?>">
              <button class="btn btn-orange btn-sm w-100"><?= $ev['myStatus'] === 'Cancelled' ? 'Register Again' : 'Register' ?></button></form>
            <?php endif; ?>
          </div>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
  </div>
</div>

<div class="row g-3 mt-1">
  <div class="col-lg-6">
    <div class="dash-section-title" style="margin-top:0;"><i class="bi bi-clipboard-check text-orange"></i> My Registrations — Upcoming</div>
    <div class="card section-card">
      <div class="card-body py-2">
        <?php if (!$myUpcoming): ?><div class="small text-muted py-2">No upcoming registrations.</div><?php endif; ?>
        <?php foreach ($myUpcoming as $r): ?>
        <div class="d-flex flex-wrap align-items-center gap-2 py-2 border-bottom">
          <div class="date-chip"><span><?= date('M', strtotime($r['event_date'])) ?></span><strong><?= date('j', strtotime($r['event_date'])) ?></strong></div>
          <div class="small lh-sm flex-fill min-w-0">
            <div class="fw-semibold text-navy text-truncate"><?= e($r['event_name']) ?></div>
            <span class="text-muted xsmall"><?= e($r['venue'] ?: 'TBA') ?> &middot; <?= t_fmt($r['start_time']) ?></span>
          </div>
          <?= badge($r['evt_status']) ?>
          <form method="post" data-confirm="Cancel your registration for <?= e($r['event_name']) ?>?">
            <?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="event_id" value="<?= $r['event_id'] ?>">
            <button class="btn btn-sm btn-outline-danger"><i class="bi bi-x-lg"></i></button>
          </form>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
  <div class="col-lg-6">
    <div class="dash-section-title" style="margin-top:0;"><i class="bi bi-clock-history text-orange"></i> Past Events</div>
    <div class="card section-card">
      <div class="card-body py-2">
        <?php if (!$myPast): ?><div class="small text-muted py-2">No past registrations.</div><?php endif; ?>
        <?php foreach ($myPast as $r): ?>
        <div class="d-flex flex-wrap align-items-center gap-2 py-2 border-bottom">
          <div class="date-chip"><span><?= date('M', strtotime($r['event_date'])) ?></span><strong><?= date('j', strtotime($r['event_date'])) ?></strong></div>
          <div class="small lh-sm flex-fill min-w-0">
            <div class="fw-semibold text-navy text-truncate"><?= e($r['event_name']) ?></div>
            <span class="text-muted xsmall"><?= d_fmt($r['event_date']) ?><?= $r['att_status'] ? ' &middot; Attendance: <strong>' . e($r['att_status']) . '</strong>' : '' ?></span>
          </div>
          <?= badge($r['status']) ?>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
</div>

<?php elseif ($stationEvent): ?>
<a class="btn btn-outline-navy btn-sm mb-3" href="<?= u('attendance/register.php') ?>"><i class="bi bi-arrow-left"></i> All Events</a>

<div class="card section-card mb-3">
  <div class="card-body d-flex flex-wrap align-items-center gap-3">
    <div class="date-chip"><span><?= date('M', strtotime($stationEvent['event_date'])) ?></span><strong><?= date('j', strtotime($stationEvent['event_date'])) ?></strong></div>
    <div class="min-w-0">
      <div class="fw-bold text-navy fs-5">Registration Station</div>
      <div class="fw-semibold text-navy"><?= e($stationEvent['event_name']) ?></div>
      <div class="small text-muted"><?= d_fmt($stationEvent['event_date']) ?> &middot; <?= t_fmt($stationEvent['start_time']) ?>&ndash;<?= t_fmt($stationEvent['end_time']) ?> &middot; <?= e($stationEvent['venue'] ?: 'TBA') ?></div>
    </div>
    <div class="ms-auto d-flex align-items-center gap-3">
      <div class="text-end small">
        <div><i class="bi bi-people-fill me-1 text-orange"></i><strong><?= (int)$stationEvent['regs'] ?></strong> registered</div>
      </div>
      <?= badge($stationEvent['status']) ?>
    </div>
  </div>
</div>

<?php if ($stationEvent['status'] === 'Cancelled'): ?>
<div class="card section-card"><div class="card-body text-center py-5">
  <i class="bi bi-x-circle fs-1 d-block mb-2 text-muted"></i>
  <div class="fw-bold text-navy">Event cancelled</div>
  <div class="small text-muted">This event no longer accepts registrations.</div>
</div></div>
<?php else: ?>
<div class="row g-3 mb-3">
  <div class="col-12 col-xl-7">
    <div class="card section-card h-100">
      <div class="card-header"><i class="bi bi-upc-scan me-2 text-orange"></i><strong>ID Tap Station</strong>
        <span class="xsmall text-muted ms-auto"><?= e($stationEvent['event_name']) ?></span></div>
      <div class="card-body">
        <form id="regScanForm" autocomplete="off">
          <?= csrf_field() ?>
          <input type="hidden" name="event_id" id="regEvent" value="<?= (int)$stationEvent['id'] ?>">
          <label class="form-label small fw-semibold">Student ID / QR <span class="text-muted fw-normal">(tap, scan, or type + Enter)</span></label>
          <input type="text" id="regScanInput" class="form-control scan-input" placeholder="Tap ID card here" autofocus>
          <button type="button" class="btn btn-outline-navy btn-sm mt-2" id="regCamToggle"><i class="bi bi-camera-video"></i> Scan with camera</button>
          <div id="regResult" class="mt-3"></div>
        </form>
        <div class="card section-card mt-3" id="regCamCard" style="display:none">
          <div class="card-header py-2"><i class="bi bi-camera-video me-2 text-orange"></i><strong>Camera Scanner</strong>
            <button type="button" class="btn btn-sm btn-outline-danger ms-auto" id="regCamStop"><i class="bi bi-x-lg"></i> Stop</button></div>
          <div class="card-body py-2">
            <div class="cam-box"><video id="regCamVideo" autoplay playsinline muted></video></div>
            <canvas id="regCamCanvas" class="d-none"></canvas>
            <div class="cam-status mt-2" id="regCamStatus"></div>
          </div>
        </div>
      </div>
    </div>
  </div>
  <div class="col-12 col-xl-5">
    <div class="card section-card mb-3">
      <div class="card-header"><i class="bi bi-search me-2 text-orange"></i><strong>Manual Search</strong></div>
      <div class="card-body">
        <div class="idc-search">
          <input type="text" id="regSearch" class="form-control form-control-sm" placeholder="Search student" autocomplete="off">
          <div class="idc-search-drop" id="regSearchDrop"></div>
        </div>
        <div class="small text-muted mt-2">Type a Student ID or name, then click a result.</div>
      </div>
    </div>
    <div class="card section-card">
      <div class="card-header py-2"><i class="bi bi-list-check me-2 text-orange"></i><strong>Session Feed</strong></div>
      <div class="card-body py-2">
        <div class="fee-feed" id="regFeed"><span class="text-muted small">Registrations this session will appear here.</span></div>
      </div>
    </div>
  </div>
</div>

<div class="card section-card">
  <div class="card-header d-flex flex-wrap align-items-center gap-2">
    <i class="bi bi-clipboard-check me-1 text-orange"></i><strong>Registrations &mdash; <?= e($stationEvent['event_name']) ?></strong>
    <span class="text-muted small ms-2"><?= count($regList) ?> record(s)</span>
  </div>
  <div class="table-responsive"><table class="table table-hover align-middle mb-0">
    <thead><tr><th>Student ID</th><th>Student</th><th>Course</th><th>Registration Date</th><th>Status</th><th class="text-end">Actions</th></tr></thead>
    <tbody>
    <?php if (!$regList): ?><tr><td colspan="6" class="text-center text-muted small py-4">No registrations yet.</td></tr><?php endif; ?>
    <?php foreach ($regList as $r): ?>
      <tr>
        <td class="small text-navy fw-semibold"><?= e($r['student_no']) ?></td>
        <td class="small"><?= e($r['first_name'] . ' ' . $r['last_name']) ?></td>
        <td class="small"><?= e($r['course']) ?> <?= (int)$r['year_level'] ?></td>
        <td class="small"><?= dt_fmt($r['registration_date']) ?></td>
        <td><?= badge($r['reg_status']) ?></td>
        <td class="text-end">
          <?php if ($r['reg_status'] === 'Registered'): ?>
          <form method="post" class="d-inline" data-confirm="Cancel this registration?">
            <?= csrf_field() ?><input type="hidden" name="action" value="cancel">
            <input type="hidden" name="event_id" value="<?= $r['event_id'] ?>"><input type="hidden" name="student_id" value="<?= $r['student_db_id'] ?>">
            <button class="btn btn-sm btn-outline-danger"><i class="bi bi-x-lg"></i></button>
          </form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>

<script src="https://cdn.jsdelivr.net/npm/jsqr@1.4.0/dist/jsQR.js"></script>
<script>
(function () {
  var form = document.getElementById('regScanForm');
  if (!form) return;
  var input = document.getElementById('regScanInput'),
      result = document.getElementById('regResult'),
      evId = document.getElementById('regEvent').value,
      feed = document.getElementById('regFeed'),
      token = form.querySelector('input[name=_token]').value,
      URL = '<?= u('attendance/register.php') ?>',
      busy = false;

  function regAjax(fields, cb) {
    var fd = new FormData();
    fd.append('_token', token);
    for (var k in fields) fd.append(k, fields[k]);
    fetch(URL, { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
      .then(function (r) {
        return r.text().then(function (txt) {
          var res;
          try { res = JSON.parse(txt); }
          catch (err) {
            var clean = String(txt).replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 180);
            throw new Error('The server replied with an error (HTTP ' + r.status + ').' + (clean ? ' Details: ' + clean : ''));
          }
          return res;
        });
      })
      .then(cb)
      .catch(function (err) {
        result.innerHTML = '<div class="alert alert-danger py-2 small">' + err.message + '</div>';
        input.focus();
      });
  }

  function chip(status) {
    var map = { Registered: 'success', Cancelled: 'danger' };
    if (!status) return '<span class="badge badge-soft-warning rounded-pill">Not registered</span>';
    return '<span class="badge badge-soft-' + (map[status] || 'secondary') + ' rounded-pill">' + status + '</span>';
  }

  function renderStudent(d) {
    var body = '';
    if (d.reg_status === 'Registered') {
      body = '<div class="fee-found-body">Registered on ' + (d.reg_date ? new Date(d.reg_date.replace(' ', 'T')).toLocaleString() : '—')
        + (d.att_status ? ' &middot; Attendance: <strong>' + d.att_status + '</strong>' : '')
        + '<div class="d-flex gap-2 mt-2"><button type="button" class="btn btn-sm btn-outline-danger" id="regDoCancel"><i class="bi bi-x-lg"></i> Cancel Registration</button></div></div>';
    } else {
      body = '<div class="fee-found-body">'
        + (d.reg_status === 'Cancelled' ? '<div class="small text-muted mb-2">Previously cancelled.</div>' : '')
        + '<div class="d-flex gap-2"><button type="button" class="btn btn-sm btn-orange" id="regDoRegister"><i class="bi bi-check-lg"></i> Register</button></div></div>';
    }
    result.innerHTML = '<div class="fee-found">'
      + '<div class="fee-found-head"><span class="avatar-lg" style="width:46px;height:46px;font-size:1rem;">' + d.name.charAt(0) + '</span>'
      + '<div class="min-w-0"><div class="fee-found-name">' + d.name + '</div>'
      + '<div class="xsmall text-muted">' + d.sid + ' &middot; ' + d.course + '</div></div>'
      + '<div class="ms-auto text-end">' + chip(d.reg_status) + '<div class="xsmall text-muted mt-1">' + d.event_name + '</div></div></div>'
      + body + '</div>';
  }

  function doLookup(sid) {
    result.innerHTML = '<div class="text-muted small py-2"><span class="spinner-border spinner-border-sm me-1"></span> Looking up ' + sid + '...</div>';
    regAjax({ ajax_lookup: 1, scan_id: sid, event_id: evId }, function (res) {
      if (res.ok) renderStudent(res);
      else result.innerHTML = '<div class="alert alert-danger py-2 small">' + res.message + '</div>';
      input.value = ''; input.focus();
    });
  }

  function addFeed(res) {
    if (feed.querySelector('span.text-muted')) feed.innerHTML = '';
    var div = document.createElement('div');
    div.className = 'fee-feed-item';
    var icon = res.mode === 'cancel' ? 'bi-x-circle-fill text-danger' : 'bi-check-circle-fill text-success';
    div.innerHTML = '<i class="bi ' + icon + '"></i><span class="fw-semibold text-navy">' + res.sid + '</span> ' + res.name + ' — ' + res.event + ' (' + res.time + ')';
    feed.prepend(div);
  }

  result.addEventListener('click', function (e) {
    var reg = e.target.closest('#regDoRegister'),
        can = e.target.closest('#regDoCancel');
    if (!reg && !can) return;
    var sid = result.querySelector('.xsmall.text-muted').textContent.split(' · ')[0];
    if (busy) return;
    busy = true;
    var btn = reg || can;
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>';
    regAjax({ ajax_register: 1, scan_id: sid, event_id: evId, mode: reg ? 'register' : 'cancel' }, function (res) {
      busy = false;
      if (res.ok) {
        result.innerHTML = '<div class="fee-receipt">'
          + '<div class="fee-receipt-title">' + (res.mode === 'cancel' ? 'Registration Cancelled' : 'Registered') + '</div>'
          + '<div class="fw-bold text-navy fs-5">' + res.name + '</div>'
          + '<div class="small">' + res.sid + ' &middot; ' + res.event + '</div>'
          + '<div class="xsmall text-muted mt-1">' + res.time + '</div></div>';
        addFeed(res);
        if (window.scanSoundSuccess) scanSoundSuccess();
      } else {
        result.innerHTML = '<div class="alert alert-danger py-2 small">' + res.message + '</div>';
        if (window.scanSoundError) scanSoundError();
      }
      input.value = ''; input.focus();
    });
  });

  form.addEventListener('submit', function (e) { e.preventDefault(); if (input.value.trim()) doLookup(input.value.trim()); });

  var sBox = document.getElementById('regSearch'),
      sDrop = document.getElementById('regSearchDrop'),
      data = <?= json_encode($students, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  function esc(s) { return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;'); }
  sBox.addEventListener('input', function () {
    var q = this.value.trim().toLowerCase();
    if (!q) { sDrop.classList.remove('show'); return; }
    var list = data.filter(function (s) {
      return (s.student_id + ' ' + s.first_name + ' ' + s.last_name).toLowerCase().indexOf(q) !== -1;
    }).slice(0, 10);
    sDrop.classList.add('show');
    if (!list.length) { sDrop.innerHTML = '<div class="idc-search-empty">No matching student.</div>'; return; }
    sDrop.innerHTML = list.map(function (s) {
      return '<button type="button" class="idc-search-item" data-sid="' + esc(s.student_id) + '">'
        + '<span class="fw-semibold text-navy">' + esc(s.student_id) + '</span> '
        + esc(s.last_name) + ', ' + esc(s.first_name)
        + '<span class="text-muted"> · ' + esc(s.course) + '</span></button>';
    }).join('');
  });
  sBox.addEventListener('keydown', function (e) {
    if (e.key === 'Enter') {
      e.preventDefault();
      var first = sDrop.querySelector('.idc-search-item');
      if (first) { doLookup(first.dataset.sid); sBox.value = ''; sDrop.classList.remove('show'); }
    }
  });
  sDrop.addEventListener('click', function (e) {
    var btn = e.target.closest('.idc-search-item');
    if (btn) { doLookup(btn.dataset.sid); sBox.value = ''; sDrop.classList.remove('show'); }
  });
  document.addEventListener('click', function (e) {
    if (!e.target.closest('.idc-search')) sDrop.classList.remove('show');
  });

  var camBtn = document.getElementById('regCamToggle'),
      camCard = document.getElementById('regCamCard'),
      camVideo = document.getElementById('regCamVideo'),
      camCanvas = document.getElementById('regCamCanvas'),
      camStatus = document.getElementById('regCamStatus'),
      camStream = null, camRAF = null;
  function camStop() {
    if (camRAF) { cancelAnimationFrame(camRAF); camRAF = null; }
    if (camStream) { camStream.getTracks().forEach(function (t) { t.stop(); }); camStream = null; }
    camCard.style.display = 'none';
    camBtn.innerHTML = '<i class="bi bi-camera-video"></i> Scan with camera';
  }
  function camTick() {
    if (!camStream) return;
    if (camVideo.readyState === camVideo.HAVE_ENOUGH_DATA) {
      var w = camVideo.videoWidth, h = camVideo.videoHeight;
      if (w && h) {
        camCanvas.width = w; camCanvas.height = h;
        var ctx = camCanvas.getContext('2d', { willReadFrequently: true });
        ctx.drawImage(camVideo, 0, 0, w, h);
        var img = ctx.getImageData(0, 0, w, h);
        var code = jsQR(img.data, w, h, { inversionAttempts: 'dontInvert' });
        if (code && code.data) {
          camStop();
          camStatus.textContent = 'QR detected — looking up...';
          doLookup(code.data.trim());
          return;
        }
      }
    }
    camRAF = requestAnimationFrame(camTick);
  }
  camBtn.addEventListener('click', function () {
    if (camStream) { camStop(); return; }
    if (typeof jsQR === 'undefined') { camStatus.textContent = 'QR decoder failed to load.'; camCard.style.display = ''; return; }
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) { camStatus.textContent = 'Camera not available. Use localhost or HTTPS.'; camCard.style.display = ''; return; }
    camBtn.innerHTML = '<i class="bi bi-camera-video-off"></i> Stop camera';
    camCard.style.display = '';
    camStatus.textContent = 'Starting camera...';
    navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } }).then(function (stream) {
      camStream = stream;
      camVideo.srcObject = stream;
      camVideo.play();
      camStatus.textContent = 'Camera active — hold the ID card QR in front of the camera.';
      camRAF = requestAnimationFrame(camTick);
    }).catch(function () {
      camStatus.textContent = 'Could not access the camera.';
      camBtn.innerHTML = '<i class="bi bi-camera-video"></i> Scan with camera';
    });
  });
  document.getElementById('regCamStop').addEventListener('click', camStop);
})();
</script>
<?php endif; ?>

<?php else: ?>
<div class="alert alert-info d-flex align-items-center gap-2"><i class="bi bi-info-circle-fill fs-5"></i>
  <div><strong>Select the event you are registering students for.</strong> Each event has its own registration station.</div></div>

<?php if (!$stationEvents): ?>
<div class="card section-card"><div class="card-body text-center text-muted py-5">
  <i class="bi bi-calendar-x fs-1 d-block mb-2"></i>No events are currently assigned to you for registration.
  The administrator assigns event access under System &rsaquo; Officer Access.</div></div>
<?php else: ?>

<div class="row g-3 mb-4">
  <?php foreach ($stationEvents as $ev): ?>
  <div class="col-12 col-md-6 col-xl-4">
    <div class="evt-card-fb <?= $ev['status'] === 'Ongoing' ? '' : 'opacity-75' ?>">
      <div class="evt-fb-cover" style="height:120px;<?= $ev['event_image'] ? 'background-image:url(' . e(u('assets/uploads/events/' . $ev['event_image'])) . ')' : '' ?>">
        <?= !$ev['event_image'] ? '<div class="evt-fb-noimg" style="font-size:2.2rem;">' . e(mb_strtoupper(mb_substr($ev['event_name'], 0, 1))) . '</div>' : '' ?>
        <span class="evt-fb-badge"><?= badge($ev['status']) ?></span>
      </div>
      <div class="evt-fb-body" style="padding:.7rem .9rem .3rem;">
        <div class="evt-fb-date"><?= date('D, M j', strtotime($ev['event_date'])) ?></div>
        <div class="evt-fb-title" style="font-size:.9rem;"><?= e($ev['event_name']) ?></div>
        <div class="evt-fb-meta"><i class="bi bi-people"></i> <?= (int)$ev['regs'] ?> registered</div>
      </div>
      <div class="evt-fb-actions" style="padding:.5rem .9rem .8rem;">
        <a class="btn btn-orange btn-sm w-100" href="<?= u('attendance/register.php?event=' . $ev['id']) ?>"><i class="bi bi-upc-scan me-1"></i>Open Station</a>
      </div>
    </div>
  </div>
  <?php endforeach; ?>
</div>

<div class="card section-card">
  <div class="card-header"><i class="bi bi-clipboard-check me-2 text-orange"></i><strong>All Registrations</strong>
    <a class="btn btn-sm btn-outline-navy ms-auto" href="<?= u('attendance/register.php?export=csv') ?>"><i class="bi bi-download"></i> Export CSV</a></div>
  <div class="table-responsive"><table class="table table-hover align-middle mb-0">
    <thead><tr><th>Event</th><th>Student ID</th><th>Student</th><th>Registration Date</th><th>Status</th></tr></thead>
    <tbody>
    <?php
    $allRegs = rows("SELECT r.id, r.event_id, r.registration_date, r.status reg_status, e.event_name,
                     s.student_id student_no, s.first_name, s.last_name
                     FROM event_registrations r JOIN events e ON e.id=r.event_id JOIN students s ON s.id=r.student_id
                     ORDER BY r.registration_date DESC LIMIT 100");
    ?>
    <?php if (!$allRegs): ?><tr><td colspan="5" class="text-center text-muted small py-4">No registrations found.</td></tr><?php endif; ?>
    <?php foreach ($allRegs as $r): ?>
      <tr>
        <td class="small fw-semibold"><?= e($r['event_name']) ?></td>
        <td class="small text-navy fw-semibold"><?= e($r['student_no']) ?></td>
        <td class="small"><?= e($r['first_name'] . ' ' . $r['last_name']) ?></td>
        <td class="small"><?= dt_fmt($r['registration_date']) ?></td>
        <td><?= badge($r['reg_status']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>
<?php endif; ?>
<?php endif; ?>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>