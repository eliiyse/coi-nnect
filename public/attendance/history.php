<?php
require_once __DIR__ . '/../../src/auth.php';
require_login();
 $isStudent = ($_SESSION['role'] === 'student');
if (!$isStudent) require_permission('attendance.view');
 $canCorrect = can('attendance.manage');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'correct' && $canCorrect) {
    verify_csrf();
    $a = row('SELECT a.*, s.student_id, s.first_name, s.last_name, e.event_name, e.event_date, e.status evt_status
              FROM attendance a JOIN students s ON s.id=a.student_id JOIN events e ON e.id=a.event_id WHERE a.id=?', [(int)$_POST['id']]);
    $status = in_array($_POST['status'], ['Present','Late','Excused','Absent'], true) ? $_POST['status'] : $a['status'];
    $reason = trim($_POST['reason'] ?? '');
    $newTime = $_POST['time_in'] ?: null;
    if ($a && $reason !== '') {
        if ($a['evt_status'] === 'Ongoing') {
            db()->prepare('UPDATE attendance SET status=?, time_in=?, corrected=1, corrected_by=?, corrected_at=NOW(), correction_reason=? WHERE id=?')
               ->execute([$status, $newTime, $_SESSION['user_id'], $reason, $a['id']]);
            db()->prepare("INSERT INTO attendance_corrections (attendance_id, old_status, new_status, new_time_in, reason, is_live, status, requested_by, decided_by, decided_at)
                           VALUES (?,?,?,?,?,1,'Approved',?,NULL,NOW())")
               ->execute([$a['id'], $a['status'], $status, $newTime, $reason, $_SESSION['user_id']]);
            log_activity('Live attendance correction', 'Attendance', (int)$a['id'],
                $a['student_id'] . ' — ' . $a['event_name'] . ': ' . $a['status'] . ' → ' . $status . ' (live, reason: ' . $reason . ')');
            flash('success', 'Live correction applied immediately — it is flagged for post-event review.');
        } else {
            $pending = (int)scalar("SELECT COUNT(*) FROM attendance_corrections WHERE attendance_id=? AND status='Pending'", [$a['id']]);
            if ($pending) {
                flash('warning', 'A correction request for this record is already awaiting administrator approval.');
            } else {
                db()->prepare("INSERT INTO attendance_corrections (attendance_id, old_status, new_status, new_time_in, reason, is_live, status, requested_by)
                               VALUES (?,?,?,?,?,0,'Pending',?)")
                   ->execute([$a['id'], $a['status'], $status, $newTime, $reason, $_SESSION['user_id']]);
                log_activity('Requested attendance correction', 'Attendance', (int)$a['id'],
                    $a['student_id'] . ' — ' . $a['event_name'] . ': ' . $a['status'] . ' → ' . $status . ' (' . $reason . ')');
                notify('admin', null, 'Correction approval needed',
                    $a['student_id'] . ' ' . $a['first_name'] . ' ' . $a['last_name'] . ' — ' . $a['event_name'] . ': ' . $a['status'] . ' → ' . $status,
                    'bi-pencil-square', 'system/corrections.php');
                flash('success', 'Correction request submitted — the administrator will review it.');
            }
        }
    } else {
        flash('danger', 'A correction reason is required.');
    }
    redirect(u('attendance/history.php'));
}

 $event = (int)($_GET['event'] ?? 0); $stu = trim($_GET['student'] ?? ''); $from = $_GET['from'] ?? ''; $to = $_GET['to'] ?? '';
 $program = $_GET['program'] ?? ''; $year = (int)($_GET['year'] ?? 0); $status = $_GET['status'] ?? '';

 $w = []; $p = [];
if ($isStudent) { $w[] = 'a.student_id = ?'; $p[] = (int)$_SESSION['student_id']; }
if ($event) { $w[] = 'a.event_id = ?'; $p[] = $event; }
if ($stu !== '') { $like = "%$stu%"; $w[] = '(s.student_id LIKE ? OR s.first_name LIKE ? OR s.last_name LIKE ?)'; array_push($p, $like, $like, $like); }
if ($from) { $w[] = 'a.attendance_date >= ?'; $p[] = $from; }
if ($to)   { $w[] = 'a.attendance_date <= ?'; $p[] = $to; }
if ($program) { $w[] = 's.program = ?'; $p[] = $program; }
if ($year) { $w[] = 's.year_level = ?'; $p[] = $year; }
if ($status) { $w[] = 'a.status = ?'; $p[] = $status; }
 $where = $w ? 'WHERE ' . implode(' AND ', $w) : '';

if (($_GET['export'] ?? '') === 'csv') {
    $data = array_map(fn($r) => [$r['student_id'], $r['last_name'] . ', ' . $r['first_name'], $r['event_name'],
        $r['attendance_date'], $r['time_in'], $r['status'], $r['rec'], $r['corrected'] ? 'Yes' : 'No'],
        rows("SELECT s.student_id, s.first_name, s.last_name, e.event_name, a.attendance_date, a.time_in, a.status, u.username rec, a.corrected
              FROM attendance a JOIN events e ON e.id=a.event_id JOIN students s ON s.id=a.student_id
              LEFT JOIN users u ON u.id=a.recorded_by $where ORDER BY a.attendance_date DESC", $p));
    export_csv('attendance_history.csv', ['Student ID','Student Name','Event','Date','Time','Status','Recorded By','Corrected'], $data);
}

 $per = 15;
 $total = (int)scalar("SELECT COUNT(*) FROM attendance a JOIN students s ON s.id=a.student_id $where", $p);
 $list = rows("SELECT a.*, s.student_id, s.first_name, s.last_name, s.program, s.year_level, e.event_name, e.status evt_status, u.username rec,
                     (SELECT cx.status FROM attendance_corrections cx WHERE cx.attendance_id = a.id AND cx.status='Pending' LIMIT 1) pending_correction
              FROM attendance a JOIN events e ON e.id=a.event_id JOIN students s ON s.id=a.student_id
              LEFT JOIN users u ON u.id=a.recorded_by
              $where ORDER BY a.attendance_date DESC, a.id DESC LIMIT $per OFFSET " . page_offset($per), $p);
 $eventList = rows("SELECT id, event_name FROM events ORDER BY event_date DESC");
 $programs = rows("SELECT DISTINCT program FROM students WHERE program IS NOT NULL AND program <> '' ORDER BY program");
 $page_title = $isStudent ? 'My Attendance History' : 'Attendance History';
require_once __DIR__ . '/../../src/header.php';
?>

<div class="card section-card mb-3"><div class="card-body">
  <form class="row g-2 align-items-end" method="get">
    <div class="col-6 col-md-2"><label class="form-label small fw-semibold">From</label>
      <input type="date" name="from" class="form-control form-control-sm" value="<?= e($from) ?>"></div>
    <div class="col-6 col-md-2"><label class="form-label small fw-semibold">To</label>
      <input type="date" name="to" class="form-control form-control-sm" value="<?= e($to) ?>"></div>
    <div class="col-6 col-md-3"><label class="form-label small fw-semibold">Event</label>
      <select name="event" class="form-select form-select-sm"><option value="0">All events</option>
        <?php foreach ($eventList as $ev): ?><option value="<?= $ev['id'] ?>" <?= $event === (int)$ev['id'] ? 'selected' : '' ?>><?= e($ev['event_name']) ?></option><?php endforeach; ?>
      </select></div>
    <div class="col-6 col-md-2"><label class="form-label small fw-semibold">Student</label>
      <input type="text" name="student" class="form-control form-control-sm" placeholder="ID or name" value="<?= e($stu) ?>"></div>
    <div class="col-6 col-md-1"><label class="form-label small fw-semibold">Program</label>
      <select name="program" class="form-select form-select-sm"><option value="">All</option>
        <?php foreach ($programs as $c): ?><option value="<?= e($c['program']) ?>" <?= $program === $c['program'] ? 'selected' : '' ?>><?= e($c['program']) ?></option><?php endforeach; ?>
      </select></div>
    <div class="col-6 col-md-1"><label class="form-label small fw-semibold">Year</label>
      <select name="year" class="form-select form-select-sm"><option value="0">All</option>
        <?php for ($y = 1; $y <= 5; $y++): ?><option value="<?= $y ?>" <?= $year === $y ? 'selected' : '' ?>><?= $y ?></option><?php endfor; ?>
      </select></div>
    <div class="col-6 col-md-2"><label class="form-label small fw-semibold">Status</label>
      <select name="status" class="form-select form-select-sm"><option value="">All</option>
        <?php foreach (['Present','Late','Excused','Absent'] as $st): ?><option <?= $status === $st ? 'selected' : '' ?>><?= $st ?></option><?php endforeach; ?>
      </select></div>
       <div class="col-12 col-md-1"><button class="btn btn-orange btn-sm w-100"><i class="bi bi-funnel"></i> Apply</button></div>
  </form>
</div></div>

<?php
  // Exports respect the filters currently applied
  $expQuery = http_build_query(array_filter([
      'event' => $event, 'student' => $stu, 'from' => $from, 'to' => $to,
      'program' => $program, 'year' => $year, 'status' => $status,
  ]) + ['export' => 'csv']);
?>

<div class="card section-card">
  <div class="card-header d-flex flex-wrap align-items-center gap-2"><i class="bi bi-clock-history text-orange"></i><strong>Records</strong><span class="text-muted small"><?= $total ?> found</span>
    <div class="ms-auto d-flex flex-wrap align-items-center gap-3">
      <?php if ($canCorrect && !$isStudent): ?>
      <span class="xsmall text-muted"><i class="bi bi-shield-lock me-1"></i>Corrections require a reason.</span>
      <?php endif; ?>
      <div class="tool-group">
        <?= tool_link(u('attendance/history.php?' . $expQuery), 'Export CSV') ?>
      </div>
    </div>
  </div>
  <div class="table-responsive"><table class="table table-hover align-middle mb-0">
    <thead><tr><th>Student ID</th><th>Student Name</th>
      <th>Event</th><th>Date</th><th>Time</th><th>Status</th><th>Recorded By</th><?php if ($canCorrect): ?><th class="text-end">Actions</th><?php endif; ?></tr></thead>
    <tbody>
    <?php if (!$list): ?><tr><td colspan="9" class="text-center text-muted small py-4">No attendance records found.</td></tr><?php endif; ?>
    <?php foreach ($list as $a): ?>
      <tr>
        <td class="small fw-semibold text-navy"><?= e($a['student_id']) ?></td>
        <td class="small"><?= e($a['first_name'] . ' ' . $a['last_name']) ?></td>
        <td class="small"><?= e($a['event_name']) ?></td>
        <td class="small"><?= d_fmt($a['attendance_date']) ?></td>
        <td class="small"><?= t_fmt($a['time_in']) ?></td>
        <td>
          <?= badge($a['status']) ?>
          <?php if ($a['pending_correction']): ?>
            <div class="mt-1"><span class="badge badge-soft-info rounded-pill"><i class="bi bi-hourglass-split me-1"></i>Correction pending</span></div>
          <?php elseif ($a['corrected']): ?>
            <i class="bi bi-pencil-fill text-muted xsmall ms-1" title="Corrected"></i>
          <?php endif; ?>
        </td>
        <td class="small text-muted"><?= e($a['rec'] ?: '—') ?></td>
        <?php if ($canCorrect): ?>
        <td class="text-end">
          <?php if ($a['pending_correction']): ?>
            <span class="text-muted xsmall">Awaiting admin</span>
          <?php else: ?>
          <button class="btn btn-sm btn-light border" onclick="openCorrection(<?= $a['id'] ?>, '<?= e($a['student_id']) ?>', '<?= e(addslashes($a['event_name'])) ?>', '<?= e($a['status']) ?>', '<?= e($a['time_in']) ?>', <?= $a['evt_status'] === 'Ongoing' ? 'true' : 'false' ?>)">
            <i class="bi bi-pencil"></i> Correct
          </button>
          <?php endif; ?>
        </td>
        <?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <div class="card-footer d-flex justify-content-between align-items-center bg-white">
    <span class="small text-muted">Page <?= page_num() ?> of <?= max(1, (int)ceil($total / $per)) ?></span>
    <?= pagination($total, $per, page_num(), array_filter(['event'=>$event ?: '','student'=>$stu,'from'=>$from,'to'=>$to,'program'=>$program,'year'=>$year ?: '','status'=>$status])) ?>
  </div>
</div>

<?php if ($canCorrect): ?>
<form method="post" id="corrForm" style="display:none;">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="correct">
  <input type="hidden" name="id" id="cfId">
  <input type="hidden" name="status" id="cfStatus">
  <input type="hidden" name="time_in" id="cfTime">
  <input type="hidden" name="reason" id="cfReason">
</form>

<div id="corrOverlay" style="display:none;position:fixed;inset:0;background:rgba(11,31,58,.55);z-index:99999;" onclick="if(event.target===this)closeCorrection()">
  <div style="position:absolute;top:50%;left:50%;transform:translate(-50%,-50%);background:#fff;border-radius:14px;padding:1.4rem;width:min(92vw,400px);box-shadow:0 24px 64px rgba(0,0,0,.3);font-family:'Libre Franklin',sans-serif;">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:.8rem;">
      <strong style="font-size:.95rem;color:#0e1a2e;">Correction — <span id="coStudent" style="color:#d97a1a;"></span></strong>
      <button type="button" onclick="closeCorrection()" style="background:none;border:0;font-size:1.2rem;color:#7a8699;cursor:pointer;">&times;</button>
    </div>
    <p style="font-size:.72rem;color:#7a8699;margin-bottom:1rem;">
      <span id="coEvent"></span><br>
      Current status: <strong id="coStatus" style="color:#0e1a2e;"></strong>
      <span id="coLive" style="display:block;margin-top:.3rem;"></span>
    </p>
    <div style="margin-bottom:.7rem;">
      <label style="font-size:.7rem;font-weight:700;color:#5b6b84;display:block;margin-bottom:.25rem;">NEW STATUS</label>
      <select id="coSelect" style="width:100%;padding:.45rem;border:1px solid #d5d9df;border-radius:6px;font-size:.9rem;">
        <option>Present</option><option>Late</option><option>Excused</option><option>Absent</option>
      </select>
    </div>
    <div style="margin-bottom:.7rem;">
      <label style="font-size:.7rem;font-weight:700;color:#5b6b84;display:block;margin-bottom:.25rem;">TIME IN</label>
      <input type="time" id="coTime" style="width:100%;padding:.45rem;border:1px solid #d5d9df;border-radius:6px;font-size:.9rem;">
    </div>
    <div style="margin-bottom:1rem;">
      <label style="font-size:.7rem;font-weight:700;color:#5b6b84;display:block;margin-bottom:.25rem;">REASON (REQUIRED)</label>
      <input type="text" id="coReason" style="width:100%;padding:.45rem;border:1px solid #d5d9df;border-radius:6px;font-size:.85rem;" placeholder="e.g., student arrived late due to exam">
    </div>
    <div style="display:flex;gap:.5rem;">
      <button type="button" onclick="closeCorrection()" style="flex:1;padding:.55rem;border:1px solid #e3e6ea;background:#fff;border-radius:7px;font-size:.82rem;font-weight:600;color:#5b6b84;cursor:pointer;">Cancel</button>
      <button type="button" onclick="submitCorrection()" style="flex:1;padding:.55rem;border:0;background:linear-gradient(180deg,#f5912f,#e07b12);color:#fff;border-radius:7px;font-size:.82rem;font-weight:600;cursor:pointer;">Submit Correction</button>
    </div>
  </div>
</div>

<script>
function openCorrection(id, student, event, status, time, isLive) {
  document.getElementById('cfId').value = id;
  document.getElementById('coStudent').textContent = student;
  document.getElementById('coEvent').textContent = event;
  document.getElementById('coStatus').textContent = status;
  document.getElementById('coTime').value = time || '';
  document.getElementById('coReason').value = '';
  document.getElementById('coSelect').value = status;
  document.getElementById('coLive').innerHTML = isLive
    ? '<span style="background:rgba(13,110,253,.1);color:#0d6efd;padding:.15rem .5rem;border-radius:10px;font-size:.65rem;font-weight:700;">EVENT IS LIVE — APPLIES IMMEDIATELY</span>'
    : '<span style="background:rgba(108,117,125,.1);color:#5c636a;padding:.15rem .5rem;border-radius:10px;font-size:.65rem;font-weight:700;">NEEDS ADMIN APPROVAL</span>';
  document.getElementById('corrOverlay').style.display = 'block';
  document.body.style.overflow = 'hidden';
  document.getElementById('coReason').focus();
}

function closeCorrection() {
  document.getElementById('corrOverlay').style.display = 'none';
  document.body.style.overflow = '';
}

function submitCorrection() {
  var reason = document.getElementById('coReason').value.trim();
  if (!reason) { alert('Please enter a reason for the correction.'); return; }
  document.getElementById('cfStatus').value = document.getElementById('coSelect').value;
  document.getElementById('cfTime').value = document.getElementById('coTime').value;
  document.getElementById('cfReason').value = reason;
  closeCorrection();
  document.getElementById('corrForm').submit();
}

document.addEventListener('keydown', function(e) {
  if (e.key === 'Escape') closeCorrection();
});
</script>
<?php endif; ?>
<?php require_once __DIR__ . '/../../src/footer.php'; ?>