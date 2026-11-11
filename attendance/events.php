<?php
require_once __DIR__ . '/../includes/auth.php';
require_permission('events.manage');

define('EVT_UPLOAD_DIR', __DIR__ . '/../assets/uploads/events/');
define('EVT_UPLOAD_URL', 'assets/uploads/events/');
 $EVT_ALLOWED = ['jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','webp'=>'image/webp'];

function handle_event_upload(): ?string {
    global $EVT_ALLOWED;
    if (empty($_FILES['event_image']) || $_FILES['event_image']['error'] === UPLOAD_ERR_NO_FILE) return null;
    $f = $_FILES['event_image'];
    if ($f['error'] !== UPLOAD_ERR_OK) { flash('danger', 'Image upload failed.'); return ''; }
    if ($f['size'] > 5 * 1024 * 1024) { flash('danger', 'Image too large — max 5 MB.'); return ''; }
    $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
    if (!isset($EVT_ALLOWED[$ext])) { flash('danger', 'Only JPG, PNG, WEBP images allowed.'); return ''; }
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = finfo_file($finfo, $f['tmp_name']);
    finfo_close($finfo);
    if ($mime !== $EVT_ALLOWED[$ext]) { flash('danger', 'File content does not match its extension.'); return ''; }
    if (!is_dir(EVT_UPLOAD_DIR)) mkdir(EVT_UPLOAD_DIR, 0775, true);
    $name = date('Ymd-His') . '-' . bin2hex(random_bytes(6)) . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], EVT_UPLOAD_DIR . $name)) { flash('danger', 'Could not save image.'); return ''; }
    return $name;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'save') {
        $name = trim($_POST['event_name'] ?? ''); $date = $_POST['event_date'] ?? '';
        if ($name === '' || $date === '') { flash('danger', 'Event name and date are required.'); }
        else {
            $upload = handle_event_upload();
            if ($upload === '') $upload = null;
            $image = $upload;
            if ($upload === null && !empty($_POST['id'])) {
                $old = row('SELECT event_image FROM events WHERE id=?', [(int)$_POST['id']]);
                if ($old && $old['event_image']) $image = $old['event_image'];
            }
            if (!empty($_POST['remove_image'])) { $image = null; }

            $vals = [$name, trim($_POST['description'] ?? ''), $date, $_POST['start_time'] ?? '09:00',
                     $_POST['end_time'] ?: null, trim($_POST['venue'] ?? ''), trim($_POST['organizer'] ?? ''),
                     $_POST['status'] ?? 'Upcoming', $image];
            if (!empty($_POST['id'])) {
                db()->prepare('UPDATE events SET event_name=?, description=?, event_date=?, start_time=?, end_time=?, venue=?, organizer=?, status=?, event_image=? WHERE id=?')
                   ->execute([...$vals, (int)$_POST['id']]);
                log_activity('Updated event', 'Attendance', (int)$_POST['id'], $name);
                flash('success', 'Event successfully updated.');
            } else {
                db()->prepare('INSERT INTO events (event_name, description, event_date, start_time, end_time, venue, organizer, status, event_image, created_by) VALUES (?,?,?,?,?,?,?,?,?,?)')
                   ->execute([...$vals, $_SESSION['user_id']]);
                $newId = (int)db()->lastInsertId();
                log_activity('Created event', 'Attendance', $newId, $name);
                notify('student', null, 'New event: ' . $name,
                       date('M j, Y', strtotime($date)) . ' at ' . ($vals[5] ?: 'TBA') . ' — registration is open.',
                       'bi-calendar-event', 'attendance/register.php');
                flash('success', 'Event successfully created. Students have been notified.');
            }
        }
    }

    if ($action === 'set_status') {
        $ev = row('SELECT * FROM events WHERE id=?', [(int)$_POST['id']]);
        $newStatus = in_array($_POST['status'] ?? '', ['Upcoming','Ongoing','Completed','Cancelled'], true) ? $_POST['status'] : null;
        if ($ev && $newStatus === 'Ongoing' && date('Y-m-d', strtotime($ev['event_date'])) > date('Y-m-d')) {
            flash('warning', 'Registration can only be opened on the day of the event (' . date('M j, Y', strtotime($ev['event_date'])) . ').');
            redirect(u('attendance/events.php'));
        }
        if ($ev && $newStatus && $newStatus !== $ev['status']) {
            db()->prepare('UPDATE events SET status=? WHERE id=?')->execute([$newStatus, $ev['id']]);
            log_activity('Changed event status', 'Attendance', (int)$ev['id'], $ev['event_name'] . ' → ' . $newStatus);
            if ($newStatus === 'Cancelled') {
                notify('student', null, 'Event cancelled', $ev['event_name'] . ' has been cancelled.', 'bi-x-circle', 'attendance/register.php');
            }
            if ($newStatus === 'Completed') {
                $regs = (int)scalar("SELECT COUNT(*) FROM event_registrations WHERE event_id=? AND status='Registered'", [$ev['id']]);
                $present = (int)scalar("SELECT COUNT(*) FROM attendance WHERE event_id=? AND status IN ('Present','Late')", [$ev['id']]);
                $ratePct = $regs > 0 ? round($present / $regs * 100, 1) : 0;
                notify('admin', null, 'Event completed', $ev['event_name'] . ': ' . $regs . ' registered, ' . $present . ' attended (' . $ratePct . '%).', 'bi-calendar-check', 'attendance/history.php?event=' . (int)$ev['id']);
            }
            flash('success', $newStatus === 'Ongoing'
                ? 'Registration is now open for ' . $ev['event_name'] . '.'
                : ($newStatus === 'Completed'
                    ? $ev['event_name'] . ' is closed — registration has ended.'
                    : 'Event is now ' . $newStatus . '.'));
        }
        redirect(u('attendance/events.php'));
    }
}

if (($_GET['export'] ?? '') === 'csv') {
    $data = array_map(fn($e) => [$e['event_name'], $e['event_date'], $e['start_time'], $e['end_time'], $e['venue'], $e['organizer'], $e['status']],
        rows('SELECT * FROM events ORDER BY event_date DESC'));
    export_csv('events.csv', ['Event Name','Date','Start','End','Venue','Organizer','Status'], $data);
}

 $edit = null;
if (isset($_GET['edit'])) $edit = row('SELECT * FROM events WHERE id=?', [(int)$_GET['edit']]);
 $showForm = $edit || isset($_GET['add']);

 $q = trim($_GET['q'] ?? ''); $status = $_GET['status'] ?? '';
 $w = []; $p = [];
if ($q !== '') { $like = "%$q%"; $w[] = '(event_name LIKE ? OR venue LIKE ?)'; array_push($p, $like, $like); }
if ($status) { $w[] = 'status=?'; $p[] = $status; }
 $where = $w ? 'WHERE ' . implode(' AND ', $w) : '';

 $per = 12;
 $total = (int)scalar("SELECT COUNT(*) FROM events $where", $p);
 $events = rows("SELECT e.*, (SELECT COUNT(*) FROM event_registrations r WHERE r.event_id=e.id AND r.status='Registered') regs,
                       (SELECT COUNT(*) FROM attendance a WHERE a.event_id=e.id AND a.status IN ('Present','Late')) atts
                FROM events e $where ORDER BY (e.status='Ongoing') DESC, e.event_date DESC LIMIT $per OFFSET " . page_offset($per), $p);
 $counts = [];
foreach (rows('SELECT status, COUNT(*) c FROM events GROUP BY status') as $c) $counts[$c['status']] = (int)$c['c'];
 $page_title = 'Events';
require_once __DIR__ . '/../includes/header.php';
?>
<style>
.evt-card-fb { overflow: visible; }
.evt-card-fb:has(.dropdown-menu.show) { position: relative; z-index: 5; }
.evt-card-fb .evt-fb-cover { height: auto; aspect-ratio: 16 / 9; min-height: 130px; max-height: 230px; overflow: hidden; border-radius: 14px 14px 0 0; }
.evt-card-fb .evt-fb-noimg { position: absolute; inset: 0; height: auto; }
.evt-card-fb .evt-fb-badge .badge { background: rgba(255, 255, 255, .94) !important; box-shadow: 0 1px 4px rgba(11, 31, 58, .3); }
.evt-card-fb .evt-fb-title { display: -webkit-box; -webkit-line-clamp: 3; -webkit-box-orient: vertical; overflow: hidden; }
.evt-card-fb .evt-fb-actions { flex-direction: column; gap: .45rem; margin-top: auto; }
.evt-act-main, .evt-act-sub { display: flex; flex-wrap: wrap; gap: .4rem; width: 100%; }
.evt-card-fb .evt-fb-actions .btn { display: inline-flex; align-items: center; justify-content: center; gap: .35rem; min-height: 2.25rem; white-space: nowrap; }
.evt-card-fb .evt-fb-actions .evt-act-main > .btn,
.evt-card-fb .evt-fb-actions .evt-act-sub > .btn { flex: 1 1 auto; }
.evt-card-fb .evt-fb-actions .evt-act-main > form { flex: 1 1 auto; display: flex; }
.evt-card-fb .evt-fb-actions form .btn { flex: 1 1 auto; width: 100%; }
.evt-card-fb .evt-fb-actions .dropdown { flex: none; }
.evt-card-fb .evt-fb-actions .dropdown .btn { min-width: 2.5rem; padding-inline: .6rem; }
@media (pointer: coarse) {
  .evt-card-fb .evt-fb-actions .btn { min-height: 2.6rem; }
}
@media (max-width: 575.98px) {
  .evt-card-fb .evt-fb-cover { min-height: 120px; }
}
</style>

<div class="row g-3 mb-3">
  <?php foreach (['Upcoming'=>'info','Ongoing'=>'primary','Completed'=>'secondary','Cancelled'=>'danger'] as $st => $cls): ?>
  <div class="col-6 col-md-3"><div class="card stat-card"><div class="card-body py-2 px-3 d-flex align-items-center justify-content-between">
    <span class="small fw-semibold"><?= $st ?></span><span class="badge badge-soft-<?= $cls ?> rounded-pill fs-6"><?= $counts[$st] ?? 0 ?></span>
  </div></div></div>
  <?php endforeach; ?>
</div>

<?php if ($showForm): ?>
<div class="card section-card mb-3">
  <div class="card-header"><i class="bi bi-calendar-plus me-2 text-orange"></i><strong><?= $edit ? 'Edit Event' : 'New Event' ?></strong>
    <a class="btn btn-sm btn-outline-navy ms-auto" href="<?= u('attendance/events.php') ?>">Close</a></div>
  <div class="card-body">
    <form method="post" enctype="multipart/form-data" class="row g-3">
      <?= csrf_field() ?><input type="hidden" name="action" value="save">
      <?php if ($edit): ?><input type="hidden" name="id" value="<?= $edit['id'] ?>"><?php endif; ?>
      <div class="col-md-6"><label class="form-label small fw-semibold">Event Name *</label>
        <input type="text" name="event_name" class="form-control form-control-sm" value="<?= e($edit['event_name'] ?? '') ?>" required></div>
      <div class="col-md-2"><label class="form-label small fw-semibold">Date *</label>
        <input type="date" name="event_date" class="form-control form-control-sm" value="<?= e($edit['event_date'] ?? date('Y-m-d')) ?>" required></div>
      <div class="col-md-2"><label class="form-label small fw-semibold">Start Time</label>
        <input type="time" name="start_time" class="form-control form-control-sm" value="<?= e($edit['start_time'] ?? '09:00') ?>"></div>
      <div class="col-md-2"><label class="form-label small fw-semibold">End Time</label>
        <input type="time" name="end_time" class="form-control form-control-sm" value="<?= e($edit['end_time'] ?? '') ?>"></div>
      <div class="col-md-4"><label class="form-label small fw-semibold">Venue</label>
        <input type="text" name="venue" class="form-control form-control-sm" value="<?= e($edit['venue'] ?? '') ?>"></div>
      <div class="col-md-4"><label class="form-label small fw-semibold">Organizer</label>
        <input type="text" name="organizer" class="form-control form-control-sm" value="<?= e($edit['organizer'] ?? setting('org_name')) ?>"></div>
      <div class="col-md-2"><label class="form-label small fw-semibold">Status</label>
        <select name="status" class="form-select form-select-sm"><?php foreach (['Upcoming','Ongoing','Completed','Cancelled'] as $st): ?>
          <option <?= ($edit['status'] ?? 'Upcoming') === $st ? 'selected' : '' ?>><?= $st ?></option><?php endforeach; ?></select></div>
      <div class="col-md-2"><label class="form-label small fw-semibold">Description</label>
        <input type="text" name="description" class="form-control form-control-sm" value="<?= e($edit['description'] ?? '') ?>"></div>
      <div class="col-md-8">
        <label class="form-label small fw-semibold">Event Cover Photo <span class="text-muted fw-normal">(JPG/PNG/WEBP, max 5MB — optional)</span></label>
        <?php if ($edit && $edit['event_image']): ?>
        <div class="d-flex align-items-center gap-3 mb-2">
          <img src="<?= e(u(EVT_UPLOAD_URL . $edit['event_image'])) ?>" alt="Current cover" style="width:80px;height:50px;object-fit:cover;border-radius:6px;border:1px solid #e3e6ea;">
          <div class="form-check"><input class="form-check-input" type="checkbox" name="remove_image" id="rmImg" value="1">
            <label class="form-check-label small" for="rmImg">Remove current image</label></div>
        </div>
        <?php endif; ?>
        <div class="dropzone" id="evtDropzone" style="padding:.7rem .5rem;">
          <i class="bi bi-image"></i>
          <div class="dz-text">Drag &amp; drop event photo, or <span class="dz-browse">browse</span></div>
          <div class="dz-file xsmall mt-1" id="evtDzFile">No file selected</div>
          <input type="file" name="event_image" id="evtFile" class="d-none" accept=".jpg,.jpeg,.png,.webp">
        </div>
      </div>
      <div class="col-12 d-flex gap-2 justify-content-end">
        <a class="btn btn-light btn-sm" href="<?= u('attendance/events.php') ?>">Cancel</a>
        <button class="btn btn-orange btn-sm"><i class="bi bi-check-lg"></i> Save Event</button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<div class="card section-card mb-3"><div class="card-body py-2">
  <form class="row g-2 align-items-end" method="get">
    <div class="col-12 col-lg-5"><label class="form-label small fw-semibold mb-1">Search</label>
      <input type="text" name="q" class="form-control form-control-sm" placeholder="Search events" value="<?= e($q) ?>"></div>
    <div class="col-12 col-sm-6 col-lg-3"><label class="form-label small fw-semibold mb-1">Status</label>
      <select name="status" class="form-select form-select-sm">
        <option value="">All statuses</option>
        <?php foreach (['Upcoming','Ongoing','Completed','Cancelled'] as $st): ?><option <?= $status === $st ? 'selected' : '' ?>><?= $st ?></option><?php endforeach; ?>
      </select></div>
    <div class="col-12 col-sm-6 col-lg-4 d-flex flex-wrap gap-2">
      <button class="btn btn-orange btn-sm flex-fill"><i class="bi bi-search"></i> Search</button>
      <a class="btn btn-outline-navy btn-sm" href="<?= u('attendance/events.php?export=csv') ?>"><i class="bi bi-download"></i> CSV</a>
      <?php if (!$showForm): ?><a class="btn btn-orange btn-sm" href="<?= u('attendance/events.php?add=1') ?>"><i class="bi bi-plus-lg"></i> Add Event</a><?php endif; ?>
    </div>
  </form>
</div></div>

<?php
$today = date('Y-m-d');
$flow = [
    'Upcoming'  => ['Back to Upcoming', 'bi-arrow-counterclockwise', 'Move "%s" back to Upcoming?'],
    'Ongoing'   => ['Open Registration', 'bi-door-open', 'Open registration for "%s"?'],
    'Completed' => ['Mark as Completed', 'bi-check2-circle', 'Mark "%s" as completed? Registration closes permanently.'],
    'Cancelled' => ['Cancel Event', 'bi-x-circle', 'Cancel "%s"? Students will be notified.'],
];
?>
<div class="row g-3">
  <?php if (!$events): ?><div class="col-12"><div class="evt-empty"><i class="bi bi-calendar-x"></i><div class="fw-semibold text-navy">No events found</div></div></div><?php endif; ?>
  <?php foreach ($events as $ev): ?>
  <div class="col-12 col-sm-6 col-xl-4">
    <div class="evt-card-fb">
      <div class="evt-fb-cover" style="<?= $ev['event_image'] ? 'background-image:url(' . e(u(EVT_UPLOAD_URL . $ev['event_image'])) . ')' : '' ?>">
        <?= !$ev['event_image'] ? '<div class="evt-fb-noimg">' . e(mb_strtoupper(mb_substr($ev['event_name'], 0, 1))) . '</div>' : '' ?>
        <span class="evt-fb-badge"><?= badge($ev['status']) ?></span>
      </div>
      <div class="evt-fb-body">
        <div class="evt-fb-date"><?= date('D, M j', strtotime($ev['event_date'])) ?> · <?= t_fmt($ev['start_time']) ?></div>
        <div class="evt-fb-title"><?= e($ev['event_name']) ?></div>
        <div class="evt-fb-meta">
          <i class="bi bi-geo-alt"></i> <?= e($ev['venue'] ?: 'TBA') ?><br>
          <i class="bi bi-people"></i> <?= (int)$ev['atts'] ?> attended
          <?php if ($ev['description']): ?><br><i class="bi bi-card-text"></i> <?= e(mb_substr($ev['description'], 0, 60)) ?><?= mb_strlen($ev['description']) > 60 ? '…' : '' ?><?php endif; ?>
        </div>
      </div>
      <div class="evt-fb-actions">
        <?php if (in_array($ev['status'], ['Upcoming', 'Ongoing'], true)): ?>
        <div class="evt-act-main">
        <?php if ($ev['status'] === 'Upcoming'):
          $evDay = date('Y-m-d', strtotime($ev['event_date']));
          $isToday = $evDay === $today;
          $notice = 'This event was scheduled for ' . date('M j, Y', strtotime($ev['event_date'])) . '. Open registration now?'; ?>
        <?php if ($evDay > $today): ?>
        <button type="button" class="btn btn-outline-secondary btn-sm flex-fill" disabled title="Registration opens on the day of the event"><i class="bi bi-clock"></i> Opens <?= date('M j', strtotime($ev['event_date'])) ?></button>
        <?php else: ?>
        <form method="post" class="flex-fill"<?= $isToday ? '' : ' data-confirm="' . e($notice) . '"' ?>>
          <?= csrf_field() ?><input type="hidden" name="action" value="set_status">
          <input type="hidden" name="id" value="<?= $ev['id'] ?>"><input type="hidden" name="status" value="Ongoing">
          <button class="btn <?= $isToday ? 'btn-success' : 'btn-outline-success' ?> btn-sm w-100"><i class="bi bi-door-open"></i> Open Registration</button>
        </form>
        <?php endif; ?>
        <?php elseif ($ev['status'] === 'Ongoing'): ?>
        <a class="btn btn-success btn-sm flex-fill" href="<?= u('attendance/scan.php?event=' . $ev['id']) ?>"><i class="bi bi-upc-scan"></i> Record</a>
        <form method="post" class="flex-fill" data-confirm="Close registration for <?= e($ev['event_name']) ?>? Recording stops permanently.">
          <?= csrf_field() ?><input type="hidden" name="action" value="set_status">
          <input type="hidden" name="id" value="<?= $ev['id'] ?>"><input type="hidden" name="status" value="Completed">
          <button class="btn btn-outline-danger btn-sm w-100"><i class="bi bi-check2-circle"></i> Close Registration</button>
        </form>
        <?php endif; ?>
        </div>
        <?php endif; ?>
        <div class="evt-act-sub">
        <a class="btn btn-outline-navy btn-sm" href="<?= u('attendance/events.php?edit=' . $ev['id']) ?>"><i class="bi bi-pencil"></i> Edit</a>
        <div class="dropdown">
          <button class="btn btn-light border btn-sm" data-bs-toggle="dropdown" aria-label="More actions"><i class="bi bi-three-dots"></i></button>
          <div class="dropdown-menu dropdown-menu-end">
            <a class="dropdown-item" href="<?= u('attendance/scan.php?event=' . $ev['id']) ?>"><i class="bi bi-upc-scan me-2"></i>Recording Station</a>
            <a class="dropdown-item" href="<?= u('attendance/sheet.php?event=' . $ev['id']) ?>"><i class="bi bi-printer me-2"></i>Attendance Sheet</a>
            <a class="dropdown-item" href="<?= u('attendance/history.php?event=' . $ev['id']) ?>"><i class="bi bi-clock-history me-2"></i>History</a>
            <div class="dropdown-divider"></div>
            <?php foreach (['Upcoming','Ongoing','Completed','Cancelled'] as $st): if ($st === $ev['status'] || ($st === 'Ongoing' && date('Y-m-d', strtotime($ev['event_date'])) > $today)) continue; ?>
            <form method="post" data-confirm="<?= e(sprintf($flow[$st][2], $ev['event_name'])) ?>">
              <?= csrf_field() ?><input type="hidden" name="action" value="set_status">
              <input type="hidden" name="id" value="<?= $ev['id'] ?>"><input type="hidden" name="status" value="<?= $st ?>">
              <button class="dropdown-item small<?= $st === 'Cancelled' ? ' text-danger' : '' ?>"><i class="bi <?= $flow[$st][1] ?> me-2"></i><?= $flow[$st][0] ?></button>
            </form>
            <?php endforeach; ?>
          </div>
        </div>
        </div>
      </div>
    </div>
  </div>
  <?php endforeach; ?>
</div>

<div class="d-flex justify-content-between align-items-center mt-3">
  <span class="small text-muted">Page <?= page_num() ?> of <?= max(1, (int)ceil($total / $per)) ?></span>
  <?= pagination($total, $per, page_num(), array_filter(['q'=>$q,'status'=>$status])) ?>
</div>

<script>
(function () {
  var dz = document.getElementById('evtDropzone');
  if (!dz) return;
  var input = document.getElementById('evtFile');
  var label = document.getElementById('evtDzFile');
  function show(f) {
    if (!f) { label.textContent = 'No file selected'; return; }
    var ok = /\.(jpe?g|png|webp)$/i.test(f.name);
    var sizeOk = f.size <= 5 * 1024 * 1024;
    label.textContent = f.name + ' (' + (f.size / 1024).toFixed(0) + ' KB)';
    label.style.color = (ok && sizeOk) ? '#157347' : '#b02a37';
    if (!ok) label.textContent += ' — images only (JPG, PNG, WEBP)';
    if (!sizeOk) label.textContent += ' — too large (max 5MB)';
  }
  dz.addEventListener('click', function () { input.click(); });
  input.addEventListener('change', function () { show(this.files[0]); });
  ['dragenter','dragover'].forEach(function (ev) { dz.addEventListener(ev, function (e) { e.preventDefault(); dz.classList.add('drag'); }); });
  ['dragleave','drop'].forEach(function (ev) { dz.addEventListener(ev, function (e) { e.preventDefault(); dz.classList.remove('drag'); }); });
  dz.addEventListener('drop', function (e) {
    if (e.dataTransfer.files.length) { input.files = e.dataTransfer.files; show(e.dataTransfer.files[0]); }
  });
})();
</script>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>