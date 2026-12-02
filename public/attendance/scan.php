<?php
require_once __DIR__ . '/../../src/auth.php';
require_once __DIR__ . '/../../src/event_rules.php';
require_login();
if (!can('attendance.manage') && !can('officer.attendance')) {
    flash('warning', 'Attendance recording is not available — the administrator has not assigned you to any events yet.');
    redirect(u('dashboard.php'));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['ajax_scan']) || (isset($_POST['scan_id']) && ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest'))) {
    verify_csrf();
    header('Content-Type: application/json');
    $reply = fn($ok, $msg, $extra = []) => print(json_encode(array_merge(['ok' => $ok, 'message' => $msg], $extra))) and exit;

    $scan = trim($_POST['scan_id'] ?? '');
    $eventId = (int)($_POST['event_id'] ?? 0);
    if ($scan === '' || !$eventId) $reply(false, 'Invalid request — no event selected.');
    if (!can_access_event($eventId, 'att')) $reply(false, 'You do not have recording access for this event.');

    $ev = row('SELECT * FROM events WHERE id = ?', [$eventId]);
    if (!$ev) $reply(false, 'This event no longer exists.');
    if ($block = event_recording_block($ev)) $reply(false, $block);

    $stu = row("SELECT * FROM students WHERE student_id = ? AND status = 'Active'", [$scan]);
    if (!$stu) $reply(false, 'No active student found for ID "' . $scan . '".');
    if ($regBlock = event_registration_block($ev, $stu)) $reply(false, $regBlock, ['not_registered' => true]);

    $existing = row('SELECT * FROM attendance WHERE event_id=? AND student_id=?', [$eventId, $stu['id']]);
    if ($existing) $reply(false, $stu['first_name'] . ' ' . $stu['last_name'] . ' was already recorded at ' . date('g:i A', strtotime($existing['time_in'] ?? 'now')) . ' (' . $existing['status'] . ').', ['duplicate' => true]);

    $grace = (int)setting('grace_minutes', '15');
    $limit = strtotime($ev['event_date'] . ' ' . $ev['start_time']) + $grace * 60;
    $status = (time() > $limit) ? 'Late' : 'Present';
    $nowTime = date('H:i:s'); $nowDate = date('Y-m-d');

    db()->prepare('INSERT INTO attendance (event_id, student_id, attendance_date, time_in, status, recorded_by) VALUES (?,?,?,?,?,?)')
       ->execute([$eventId, $stu['id'], $nowDate, $nowTime, $status, $_SESSION['user_id']]);
    log_activity('Recorded attendance', 'Attendance', (int)$stu['id'], $stu['student_id'] . ' — ' . $ev['event_name'] . ' (' . $status . ')');
    $reply(true, $stu['first_name'] . ' ' . $stu['last_name'] . ' — ' . $status, [
        'name' => $stu['first_name'] . ' ' . $stu['last_name'], 'sid' => $stu['student_id'],
        'status' => $status, 'time' => date('g:i A', strtotime($nowTime)), 'program' => $stu['program'],
    ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'manual') {
    verify_csrf();
    $stu = row("SELECT * FROM students WHERE id=?", [(int)$_POST['student_id']]);
    $ev  = row('SELECT * FROM events WHERE id=?', [(int)$_POST['event_id']]);
    $status = in_array($_POST['status'], ['Present','Late','Excused','Absent'], true) ? $_POST['status'] : 'Present';
    if ($stu && $ev && can_access_event((int)$ev['id'], 'att')) {
        if ($block = event_recording_block($ev)) {
            flash('warning', $block);
        } elseif (in_array($status, ['Present', 'Late'], true) && ($regBlock = event_registration_block($ev, $stu))) {
            flash('warning', $regBlock);
        } else {
            try {
                db()->prepare('INSERT INTO attendance (event_id, student_id, attendance_date, time_in, status, recorded_by, remarks) VALUES (?,?,?,?,?,?,?)')
                   ->execute([$ev['id'], $stu['id'], date('Y-m-d'), $status === 'Absent' || $status === 'Excused' ? null : date('H:i:s'), $status, $_SESSION['user_id'], 'Manual entry']);
                log_activity('Recorded attendance', 'Attendance', (int)$stu['id'], $stu['student_id'] . ' — ' . $ev['event_name'] . ' (' . $status . ', manual)');
                flash('success', 'Attendance successfully recorded for ' . e($stu['first_name'] . ' ' . $stu['last_name']) . ' (' . $status . ').');
            } catch (PDOException $ex) { flash('warning', 'An attendance record already exists for that student and event.'); }
        }
    }
    redirect(u('attendance/scan.php?event=' . (int)$_POST['event_id']));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'set_status') {
    verify_csrf();
    if (can('attendance.manage')) {
        $ev = row('SELECT * FROM events WHERE id=?', [(int)$_POST['event_id']]);
        $newStatus = in_array($_POST['status'] ?? '', ['Ongoing','Completed','Upcoming','Cancelled'], true) ? $_POST['status'] : null;
        $block = ($ev && $newStatus) ? event_status_block($ev, $newStatus) : null;
        if ($block) { flash('warning', $block); }
        elseif ($ev && $newStatus && $newStatus !== $ev['status']) {
            db()->prepare('UPDATE events SET status=? WHERE id=?')->execute([$newStatus, $ev['id']]);
            log_activity('Changed event status', 'Attendance', (int)$ev['id'], $ev['event_name'] . ' → ' . $newStatus . ' (from station)');
            if ($newStatus === 'Completed') {
                $regs = (int)scalar("SELECT COUNT(*) FROM event_registrations WHERE event_id=? AND status='Registered'", [$ev['id']]);
                $present = (int)scalar("SELECT COUNT(*) FROM attendance WHERE event_id=? AND status IN ('Present','Late')", [$ev['id']]);
                $ratePct = $regs > 0 ? round($present / $regs * 100, 1) : 0;
                notify('admin', null, 'Event completed',
                       $ev['event_name'] . ': ' . $regs . ' registered, ' . $present . ' attended (' . $ratePct . '%).',
                       'bi-calendar-check', 'attendance/history.php?event=' . (int)$ev['id']);
            }
            flash('success', 'Event is now ' . $newStatus . ($newStatus === 'Completed' ? ' — attendance recording is closed.' : '.'));
        }
    }
    redirect(u('attendance/scan.php?event=' . (int)$_POST['event_id']));
}

 $eventId = (int)($_GET['event'] ?? 0);
 $event = null;
if ($eventId) {
    $event = row('SELECT * FROM events WHERE id = ?', [$eventId]);
    if (!$event) { flash('warning', 'Event not found.'); redirect(u('attendance/scan.php')); }
    if (!can('attendance.manage') && !can_access_event($eventId, 'att')) {
        flash('warning', 'You do not have recording access for this event.');
        redirect(u('attendance/scan.php'));
    }
}

if (!$event) {
    if (can('attendance.manage')) {
        $events = rows("SELECT e.*,
                        (SELECT COUNT(*) FROM event_registrations r WHERE r.event_id=e.id AND r.status='Registered') regs,
                        (SELECT COUNT(*) FROM attendance a WHERE a.event_id=e.id) atts
                        FROM events e WHERE e.status <> 'Cancelled'
                        ORDER BY (e.status='Ongoing') DESC, e.event_date DESC LIMIT 60");
    } else {
        $ids = officer_event_ids('att');
        $events = $ids
            ? rows("SELECT e.*,
                    (SELECT COUNT(*) FROM event_registrations r WHERE r.event_id=e.id AND r.status='Registered') regs,
                    (SELECT COUNT(*) FROM attendance a WHERE a.event_id=e.id) atts
                    FROM events e WHERE e.status <> 'Cancelled' AND e.id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")
                    ORDER BY (e.status='Ongoing') DESC, e.event_date DESC LIMIT 60", $ids)
            : [];
    }
    $ongoingCount = 0;
    foreach ($events as $evv) if ($evv['status'] === 'Ongoing') $ongoingCount++;
}

 $recBlock = $event ? event_recording_block($event) : null;
 $recent = []; $search = ''; $results = [];
if ($event && $event['status'] === 'Ongoing') {
    $recent = rows('SELECT a.*, s.student_id, s.first_name, s.last_name, s.program FROM attendance a
                    JOIN students s ON s.id = a.student_id WHERE a.event_id=? ORDER BY a.id DESC LIMIT 12', [$event['id']]);
    $search = trim($_GET['search'] ?? '');
    $results = $search !== ''
        ? rows("SELECT * FROM students WHERE (student_id LIKE ? OR first_name LIKE ? OR last_name LIKE ?) AND status='Active' LIMIT 8", ["%$search%","%$search%","%$search%"])
        : [];
    $regCount = (int)scalar("SELECT COUNT(*) FROM event_registrations WHERE event_id=? AND status='Registered'", [$event['id']]);
    $attCount = (int)scalar('SELECT COUNT(*) FROM attendance WHERE event_id=?', [$event['id']]);
}
 $page_title = 'Record Attendance';
require_once __DIR__ . '/../../src/header.php';
?>

<?php if (!$event): ?>
<div class="alert alert-info d-flex align-items-center gap-2"><i class="bi bi-info-circle-fill fs-5"></i>
  <div><strong>Select the event you are recording for.</strong> For integrity, each event has its own recording station, and attendance can only be recorded while the event is <em>Ongoing</em>.</div></div>

<?php if (empty($events)): ?>
<div class="card section-card"><div class="card-body text-center text-muted py-5">
  <i class="bi bi-calendar-x fs-1 d-block mb-2"></i>No events are currently assigned to you for attendance recording.
  The administrator assigns event access under System &rsaquo; Officer Access.</div></div>
<?php else: ?>
<?php if (!$ongoingCount): ?>
<div class="alert alert-warning d-flex align-items-center gap-2"><i class="bi bi-hourglass-split fs-5"></i>
  <div>No event is currently <strong>Ongoing</strong>. Stations open as soon as an event is started<?php if (can('attendance.manage')): ?> — use the <strong>Start</strong> button on an Upcoming event<?php else: ?> by the administrator<?php endif; ?>.</div></div>
<?php endif; ?>

<div class="row g-3">
  <?php foreach ($events as $ev): $on = $ev['status'] === 'Ongoing' && !event_recording_block($ev); ?>
  <div class="col-12 col-md-6 col-xl-4">
    <div class="card section-card h-100<?= $on ? '' : ' opacity-75' ?>">
      <div class="card-body">
        <div class="d-flex align-items-start gap-3">
          <div class="date-chip"><span><?= date('M', strtotime($ev['event_date'])) ?></span><strong><?= date('j', strtotime($ev['event_date'])) ?></strong></div>
          <div class="min-w-0">
            <div class="fw-bold text-navy text-truncate"><?= e($ev['event_name']) ?></div>
            <div class="xsmall text-muted"><?= d_fmt($ev['event_date']) ?> &middot; <?= t_fmt($ev['start_time']) ?>&ndash;<?= t_fmt($ev['end_time']) ?></div>
            <div class="xsmall text-muted text-truncate"><i class="bi bi-geo-alt"></i> <?= e($ev['venue'] ?: 'TBA') ?></div>
          </div>
          <div class="ms-auto"><?= badge($ev['status']) ?></div>
        </div>
        <div class="d-flex gap-3 small text-muted mt-2">
          <span><i class="bi bi-people-fill me-1"></i><?= (int)$ev['regs'] ?> registered</span>
          <span><i class="bi bi-check2-circle me-1"></i><?= (int)$ev['atts'] ?> recorded</span>
          <?php if (event_requires_registration($ev)): ?><span><i class="bi bi-person-lock me-1"></i>Registration required</span><?php endif; ?>
        </div>
      </div>
      <div class="card-footer bg-white d-flex gap-2">
        <?php if ($on): ?>
        <a class="btn btn-orange btn-sm flex-fill" href="<?= u('attendance/scan.php?event=' . $ev['id']) ?>"><i class="bi bi-upc-scan me-1"></i>Open Station</a>
        <?php elseif ($ev['status'] === 'Ongoing'): ?>
        <a class="btn btn-light btn-sm flex-fill" href="<?= u('attendance/scan.php?event=' . $ev['id']) ?>"><i class="bi bi-lock me-1"></i>Not open yet</a>
        <?php elseif ($ev['status'] === 'Upcoming'): ?>
        <?php if (can('attendance.manage') && event_day($ev) <= date('Y-m-d')): ?>
        <form method="post" class="flex-fill">
          <?= csrf_field() ?><input type="hidden" name="action" value="set_status">
          <input type="hidden" name="event_id" value="<?= $ev['id'] ?>"><input type="hidden" name="status" value="Ongoing">
          <button class="btn btn-success btn-sm w-100"><i class="bi bi-play-fill me-1"></i>Start Event Now</button>
        </form>
        <?php else: ?>
        <button class="btn btn-light btn-sm w-100" disabled><i class="bi bi-lock me-1"></i><?= event_day($ev) > date('Y-m-d') ? 'Opens ' . date('M j', strtotime($ev['event_date'])) : 'Opens when Ongoing' ?></button>
        <?php endif; ?>
        <?php else: ?>
        <button class="btn btn-light btn-sm w-100" disabled><i class="bi bi-lock-fill me-1"></i>Recording closed</button>
        <?php endif; ?>
      </div>
    </div>
  </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<?php else: ?>
<a class="btn btn-outline-navy btn-sm mb-3" href="<?= u('attendance/scan.php') ?>"><i class="bi bi-arrow-left"></i> All Events</a>

<div class="card section-card mb-3">
  <div class="card-body d-flex flex-wrap align-items-center gap-3">
    <div class="date-chip"><span><?= date('M', strtotime($event['event_date'])) ?></span><strong><?= date('j', strtotime($event['event_date'])) ?></strong></div>
    <div class="min-w-0">
      <div class="fw-bold text-navy fs-5"><?= e($event['event_name']) ?></div>
      <div class="small text-muted"><?= d_fmt($event['event_date']) ?> &middot; <?= t_fmt($event['start_time']) ?>&ndash;<?= t_fmt($event['end_time']) ?> &middot; <?= e($event['venue'] ?: 'TBA') ?></div>
    </div>
    <div class="ms-auto d-flex align-items-center gap-3 flex-wrap">
      <?php if (!empty($regCount) || !empty($attCount)): ?>
      <div class="text-end small">
        <div><i class="bi bi-people-fill me-1 text-orange"></i><strong><?= (int)($regCount ?? 0) ?></strong> registered</div>
        <div><i class="bi bi-check2-circle me-1 text-orange"></i><strong><?= (int)($attCount ?? 0) ?></strong> recorded</div>
      </div>
      <?php endif; ?>
      <?= badge($event['status']) ?>
      <?php if (event_requires_registration($event)): ?><span class="badge badge-soft-warning rounded-pill"><i class="bi bi-person-lock me-1"></i>Registration required</span><?php endif; ?>
      <?php if (can('attendance.manage') && $event['status'] === 'Ongoing'): ?>
      <form method="post" data-confirm="End <?= e($event['event_name']) ?>? Attendance recording will close permanently.">
        <?= csrf_field() ?><input type="hidden" name="action" value="set_status">
        <input type="hidden" name="event_id" value="<?= (int)$event['id'] ?>"><input type="hidden" name="status" value="Completed">
        <button class="btn btn-sm btn-danger"><i class="bi bi-stop-fill"></i> End Event</button>
      </form>
      <?php endif; ?>
    </div>
  </div>
</div>

<?php if ($recBlock): ?>
<div class="card section-card"><div class="card-body text-center py-5">
  <i class="bi bi-lock fs-1 d-block mb-2 text-muted"></i>
  <?php if ($event['status'] === 'Upcoming'): ?>
    <div class="fw-bold text-navy">Recording hasn't started yet</div>
    <div class="small text-muted mb-3"><?= e($recBlock) ?></div>
    <?php if (can('attendance.manage') && event_day($event) <= date('Y-m-d')): ?>
    <form method="post" class="d-inline-block">
      <?= csrf_field() ?><input type="hidden" name="action" value="set_status">
      <input type="hidden" name="event_id" value="<?= (int)$event['id'] ?>"><input type="hidden" name="status" value="Ongoing">
      <button class="btn btn-success"><i class="bi bi-play-fill"></i> Start Event Now</button>
    </form>
    <?php endif; ?>
  <?php elseif ($event['status'] === 'Ongoing'): ?>
    <div class="fw-bold text-navy">Recording is not open</div>
    <div class="small text-muted"><?= e($recBlock) ?></div>
  <?php elseif ($event['status'] === 'Completed'): ?>
    <div class="fw-bold text-navy">Recording is closed</div>
    <div class="small text-muted">This event is already <strong>Completed</strong> and no longer accepts attendance.</div>
  <?php else: ?>
    <div class="fw-bold text-navy">Station unavailable</div>
    <div class="small text-muted">This event is <?= e($event['status']) ?>.</div>
  <?php endif; ?>
</div></div>

<?php else: ?>
<div class="row g-3">
  <div class="col-lg-7">
    <div class="card section-card mb-3">
      <div class="card-header"><i class="bi bi-upc-scan me-2 text-orange"></i><strong>Scan / Encode Attendance</strong>
        <span class="xsmall text-muted ms-auto"><?= e($event['event_name']) ?></span></div>
      <div class="card-body">
        <form id="scanForm" autocomplete="off">
          <?= csrf_field() ?>
          <input type="hidden" name="ajax_scan" value="1">
          <input type="hidden" name="event_id" value="<?= (int)$event['id'] ?>">
          <label class="form-label small fw-semibold">Student ID / QR <span class="text-muted fw-normal">(scan, type + Enter, or use the camera below)</span></label>
          <input type="text" name="scan_id" id="scanInput" class="form-control scan-input" placeholder="Tap ID card here" autofocus>
          <button type="button" class="btn btn-outline-navy btn-sm mt-2" id="camToggle"><i class="bi bi-camera-video"></i> Start QR scanner</button>
          <div id="scanResult" class="mt-3"></div>
        </form>
        <div class="small text-muted mt-3"><i class="bi bi-keyboard me-1"></i>
          Works with any ID/RFID/QR reader that behaves like a keyboard (USB HID). Status is auto-set to <strong>Present</strong> within <?= e(setting('grace_minutes', '15')) ?> minutes of the start time, otherwise <strong>Late</strong>.
          <?php if (event_requires_registration($event)): ?><br><i class="bi bi-person-lock me-1"></i>Only students who registered beforehand can be recorded for this event.<?php endif; ?>
        </div>
      </div>
    </div>

    <div class="card section-card mb-3" id="cameraCard" style="display:none">
      <div class="card-header d-flex align-items-center"><i class="bi bi-camera-video me-2 text-orange"></i><strong>Camera Scanner</strong>
        <button type="button" class="btn btn-sm btn-outline-danger ms-auto" id="camStopBtn"><i class="bi bi-x-lg"></i> Stop</button></div>
      <div class="card-body">
        <div class="cam-box"><video id="camVideo" autoplay playsinline muted></video></div>
        <canvas id="camCanvas" class="d-none"></canvas>
        <div class="cam-status mt-2" id="camStatus"></div>
      </div>
    </div>

    <div class="card section-card">
      <div class="card-header"><i class="bi bi-search me-2 text-orange"></i><strong>Manual Recording</strong></div>
      <div class="card-body">
        <form class="row g-2" method="get">
          <input type="hidden" name="event" value="<?= (int)$event['id'] ?>">
          <div class="col-8 col-md-9"><input type="text" name="search" class="form-control form-control-sm" placeholder="Search student by ID or name" value="<?= e($search) ?>"></div>
          <div class="col-4 col-md-3"><button class="btn btn-navy btn-sm w-100"><i class="bi bi-search"></i> Search</button></div>
        </form>
        <?php if ($results): ?>
        <div class="table-responsive mt-3"><table class="table table-sm align-middle mb-0">
          <thead><tr><th>Student</th><th>Course</th><th class="text-end">Record as</th></tr></thead>
          <tbody>
          <?php foreach ($results as $st): ?>
          <tr>
            <td class="small"><span class="fw-semibold text-navy"><?= e($st['student_id']) ?></span><br><?= e($st['first_name'] . ' ' . $st['last_name']) ?></td>
            <td class="small"><?= e($st['program']) ?> <?= (int)$st['year_level'] ?>&ndash;<?= e($st['section']) ?></td>
            <td class="text-end">
              <?php foreach (['Present' => 'success', 'Late' => 'warning', 'Excused' => 'secondary', 'Absent' => 'danger'] as $stt => $cls): ?>
              <form method="post" class="d-inline">
                <?= csrf_field() ?><input type="hidden" name="action" value="manual">
                <input type="hidden" name="event_id" value="<?= (int)$event['id'] ?>"><input type="hidden" name="student_id" value="<?= $st['id'] ?>">
                <input type="hidden" name="status" value="<?= $stt ?>">
                <button class="btn btn-sm btn-outline-<?= $cls ?> py-0 px-2 xsmall"><?= $stt ?></button>
              </form>
              <?php endforeach; ?>
            </td>
          </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
        <?php elseif ($search !== ''): ?><div class="small text-muted mt-3">No students matched "<?= e($search) ?>".</div><?php endif; ?>
      </div>
    </div>
  </div>

  <div class="col-lg-5">
    <div class="card section-card">
      <div class="card-header"><i class="bi bi-list-check me-2 text-orange"></i><strong>Recent Records</strong></div>
      <div class="table-responsive"><table class="table table-sm align-middle mb-0">
        <thead><tr><th>Student</th><th>Time</th><th>Status</th></tr></thead>
        <tbody id="recentBody">
        <?php if (!$recent): ?><tr><td colspan="3" class="text-muted small py-3 text-center">No records yet for this event.</td></tr><?php endif; ?>
        <?php foreach ($recent as $r): ?>
          <tr><td class="small"><span class="fw-semibold"><?= e($r['student_id']) ?></span> <?= e($r['first_name'] . ' ' . $r['last_name']) ?></td>
              <td class="small"><?= t_fmt($r['time_in']) ?></td><td><?= badge($r['status']) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/jsqr@1.4.0/dist/jsQR.js"></script>
<script>
(function(){
  var form = document.getElementById('scanForm'),
      input = document.getElementById('scanInput'),
      result = document.getElementById('scanResult'),
      recent = document.getElementById('recentBody');

  form.addEventListener('submit', function(e){
    e.preventDefault();
    if (!input.value.trim()) return;
    fetch('<?= u('attendance/scan.php') ?>', { method:'POST', body:new FormData(form), headers:{'X-Requested-With':'XMLHttpRequest'} })
      .then(function(r){
        return r.text().then(function(txt){
          var res;
          try { res = JSON.parse(txt); }
          catch (err) {
            var clean = String(txt).replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 180);
            throw new Error('The server replied with an error (HTTP ' + r.status + ').' + (clean ? ' Details: ' + clean : ''));
          }
          return res;
        });
      })
      .then(function(res){
        var cls = res.ok ? 'success' : (res.duplicate ? 'warning' : 'danger');
        var icon = res.ok ? 'bi-check-circle-fill' : (res.duplicate ? 'bi-exclamation-triangle-fill' : 'bi-x-circle-fill');
        result.innerHTML = '<div class="alert alert-' + cls + ' py-2 small d-flex align-items-center gap-2"><i class="bi ' + icon + ' fs-5"></i><div>' + res.message + '</div></div>';
        if (res.ok) {
          var tr = document.createElement('tr');
          tr.innerHTML = '<td class="small"><span class="fw-semibold">' + res.sid + '</span> ' + res.name + '</td>'
                       + '<td class="small">' + res.time + '</td><td><span class="badge badge-soft-' + (res.status === 'Present' ? 'success' : 'warning') + ' rounded-pill">' + res.status + '</span></td>';
          recent.prepend(tr);
        }
        input.value = ''; input.focus();
      })
      .catch(function(err){
        result.innerHTML = '<div class="alert alert-danger py-2 small"><i class="bi bi-wifi-off me-1"></i>' + err.message + '</div>';
        input.focus();
      });
  });
  input.addEventListener('input', function(){ this.value = this.value.trim(); });

  var camBtn   = document.getElementById('camToggle'),
      camCard  = document.getElementById('cameraCard'),
      camVideo = document.getElementById('camVideo'),
      camCanvas= document.getElementById('camCanvas'),
      camStatus= document.getElementById('camStatus'),
      camStream = null, camRAF = null;

  function camStop(){
    if (camRAF) { cancelAnimationFrame(camRAF); camRAF = null; }
    if (camStream) { camStream.getTracks().forEach(function(t){ t.stop(); }); camStream = null; }
    camCard.style.display = 'none';
    camBtn.innerHTML = '<i class="bi bi-camera-video"></i> Start QR scanner';
  }
  function camStartFail(msg){
    camCard.style.display = '';
    camStatus.textContent = msg;
    camBtn.innerHTML = '<i class="bi bi-camera-video"></i> Start QR scanner';
  }
  function camTick(){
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
          input.value = code.data.trim();
          camStop();
          camStatus.textContent = 'QR detected — recording…';
          if (form.requestSubmit) form.requestSubmit();
          else form.dispatchEvent(new Event('submit', { cancelable: true }));
          return;
        }
      }
    }
    camRAF = requestAnimationFrame(camTick);
  }
  camBtn.addEventListener('click', function(){
    if (camStream) { camStop(); return; }
    if (typeof jsQR === 'undefined') { camStartFail('The QR decoder failed to load. Reload the page.'); return; }
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) { camStartFail('Camera access is not available. Use localhost or HTTPS.'); return; }
    camBtn.innerHTML = '<i class="bi bi-camera-video-off"></i> Stop camera';
    camCard.style.display = '';
    camStatus.textContent = 'Starting camera…';
    navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } }).then(function(stream){
      camStream = stream;
      camVideo.srcObject = stream;
      camVideo.play();
      camStatus.textContent = 'Camera active — hold a ComSoc ID QR code in front of the camera.';
      camRAF = requestAnimationFrame(camTick);
    }).catch(function(){
      camStartFail('Could not access the camera. Permission may have been denied, or the page needs HTTPS (localhost works without it).');
    });
  });
  document.getElementById('camStopBtn').addEventListener('click', camStop);
})();
</script>
<?php endif; ?>
<?php endif; ?>
<?php require_once __DIR__ . '/../../src/footer.php'; ?>