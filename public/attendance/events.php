<?php
require_once __DIR__ . '/../../src/auth.php';
require_once __DIR__ . '/../../src/event_rules.php';
require_permission('events.manage');
ensure_event_schema();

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
        elseif ($guard = event_status_block(['id' => (int)($_POST['id'] ?? 0), 'event_name' => $name, 'event_date' => $date, 'status' => (string)scalar('SELECT status FROM events WHERE id=?', [(int)($_POST['id'] ?? 0)])], (string)($_POST['status'] ?? 'Upcoming'), $date)) { flash('warning', $guard); }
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
                     in_array($_POST['status'] ?? '', ['Upcoming','Ongoing','Completed','Cancelled'], true) ? $_POST['status'] : 'Upcoming', $image,
                     !empty($_POST['requires_registration']) ? 1 : 0];
            if (!empty($_POST['id'])) {
                db()->prepare('UPDATE events SET event_name=?, description=?, event_date=?, start_time=?, end_time=?, venue=?, organizer=?, status=?, event_image=?, requires_registration=? WHERE id=?')
                   ->execute([...$vals, (int)$_POST['id']]);
                log_activity('Updated event', 'Attendance', (int)$_POST['id'], $name);
                flash('success', 'Event successfully updated.');
                redirect(u('attendance/events.php'));
            } else {
                db()->prepare('INSERT INTO events (event_name, description, event_date, start_time, end_time, venue, organizer, status, event_image, requires_registration, created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                   ->execute([...$vals, $_SESSION['user_id']]);
                $newId = (int)db()->lastInsertId();
                log_activity('Created event', 'Attendance', $newId, $name);
                notify('student', null, 'New event: ' . $name,
                       date('M j, Y', strtotime($date)) . ' at ' . ($vals[5] ?: 'TBA') . (!empty($_POST['requires_registration']) ? ' — registration is required to attend.' : ' — registration is open.'),
                       'bi-calendar-event', 'attendance/register.php');
                flash('success', 'Event successfully created. Students have been notified.');
                redirect(u('attendance/events.php'));
            }
        }
    }

    if ($action === 'set_status') {
        $ev = row('SELECT * FROM events WHERE id=?', [(int)$_POST['id']]);
        $newStatus = in_array($_POST['status'] ?? '', ['Upcoming','Ongoing','Completed','Cancelled'], true) ? $_POST['status'] : null;
        $block = ($ev && $newStatus) ? event_status_block($ev, $newStatus) : null;
        if ($block) {
            flash('warning', $block);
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
                ? $ev['event_name'] . ' has started — online registration is now closed.'
                : ($newStatus === 'Completed'
                    ? $ev['event_name'] . ' is completed — attendance recording has ended.'
                    : 'Event is now ' . $newStatus . '.'));
        }
        redirect(u('attendance/events.php'));
    }
}

if (($_GET['export'] ?? '') === 'csv') {
    $data = array_map(fn($e) => [$e['event_name'], $e['event_date'], $e['start_time'], $e['end_time'], $e['venue'], $e['organizer'], $e['status'], $e['requires_registration'] ? 'Yes' : 'No'],
        rows('SELECT * FROM events ORDER BY event_date DESC'));
    export_csv('events.csv', ['Event Name','Date','Start','End','Venue','Organizer','Status','Registration Required'], $data);
}

 $edit = null;
if (isset($_GET['edit'])) $edit = row('SELECT * FROM events WHERE id=?', [(int)$_GET['edit']]);
 $showForm = $edit || isset($_GET['add']);
 $fv = fn($k, $d = '') => ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST[$k])) ? $_POST[$k] : ($edit[$k] ?? $d);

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
 $page_title = $showForm ? ($edit ? 'Edit Event' : 'New Event') : 'Events';
require_once __DIR__ . '/../../src/header.php';
?>
<?php if ($showForm): ?>
<?php
$imgUrl = $edit ? event_image_url($edit['event_image']) : '';
$reqVal = !empty($fv('requires_registration', 0)) ? 1 : 0;
$curStatus = $fv('status', 'Upcoming');
?>
<style>
.ef-head { display:flex; align-items:flex-end; justify-content:space-between; gap:1rem; flex-wrap:wrap; margin-bottom:1.25rem; }
.ef-back { display:inline-flex; align-items:center; gap:.35rem; font-size:.8rem; font-weight:600; color:#5b6b84; text-decoration:none; margin-bottom:.35rem; }
.ef-back:hover { color:#0b1f3a; }
.ef-title { font-size:1.45rem; font-weight:800; color:#0b1f3a; margin:0; letter-spacing:-.01em; }
.ef-sub { font-size:.82rem; color:#7a8699; margin-top:.15rem; max-width:620px; }
.ef-card .card-body { padding:1.25rem 1.35rem; }
.ef-card .form-control, .ef-card .form-select { font-size:.9rem; padding:.55rem .75rem; border-color:#dfe4ec; }
.ef-card .form-control:focus, .ef-card .form-select:focus { border-color:#f28c28; box-shadow:0 0 0 .2rem rgba(242,140,40,.15); }
.ef-hint { font-size:.72rem; color:#7a8699; margin-top:.3rem; }
.ef-cover { position:relative; aspect-ratio:16/9; border:2px dashed #d3d9e3; border-radius:12px; background:#f6f8fb center/cover no-repeat; cursor:pointer; display:flex; align-items:center; justify-content:center; overflow:hidden; transition:border-color .15s, background-color .15s; }
.ef-cover:hover, .ef-cover.drag { border-color:#f28c28; background-color:#fff7ee; }
.ef-cover.has-img { border-style:solid; border-color:#e3e6ea; }
.ef-cover-empty { text-align:center; color:#7a8699; font-size:.82rem; padding:1rem; }
.ef-cover-empty i { display:block; font-size:2rem; color:#a0aab8; margin-bottom:.25rem; }
.ef-cover-empty b { color:#d97a1a; }
.ef-cover-empty small { display:block; font-size:.7rem; margin-top:.2rem; }
.ef-cover.has-img .ef-cover-empty { display:none; }
.ef-cover-change { position:absolute; right:.6rem; bottom:.6rem; display:none; background:rgba(11,31,58,.85); color:#fff; border:0; border-radius:8px; font-size:.74rem; font-weight:600; padding:.35rem .65rem; }
.ef-cover.has-img .ef-cover-change { display:inline-flex; align-items:center; gap:.35rem; }
.ef-file { font-size:.74rem; color:#7a8699; margin-top:.5rem; word-break:break-all; }
.ef-file.ok { color:#157347; }
.ef-file.bad { color:#b02a37; }
.ef-opts { display:grid; gap:.6rem; }
.ef-opt { position:relative; display:block; margin:0; cursor:pointer; }
.ef-opt input { position:absolute; opacity:0; pointer-events:none; }
.ef-opt-body { display:flex; gap:.75rem; align-items:flex-start; padding:.8rem .9rem; border:1.5px solid #e3e6ea; border-radius:10px; background:#fff; transition:border-color .15s, background-color .15s; }
.ef-opt-body > i { font-size:1.15rem; color:#a0aab8; margin-top:.1rem; }
.ef-opt-body strong { display:block; font-size:.86rem; color:#0b1f3a; }
.ef-opt-body small { display:block; font-size:.74rem; color:#7a8699; line-height:1.4; margin-top:.1rem; }
.ef-opt:hover .ef-opt-body { border-color:#cfd6e2; }
.ef-opt input:checked + .ef-opt-body { border-color:#f28c28; background:#fff7ee; }
.ef-opt input:checked + .ef-opt-body > i { color:#f28c28; }
.ef-opt input:focus-visible + .ef-opt-body { box-shadow:0 0 0 .2rem rgba(242,140,40,.25); }
.ef-bar { position:sticky; bottom:0; z-index:5; display:flex; align-items:center; justify-content:flex-end; gap:.6rem; margin:1.5rem -1rem -1rem; padding:.85rem 1.25rem; background:rgba(255,255,255,.96); border-top:1px solid #e3e6ea; backdrop-filter:blur(6px); }
.ef-bar .ef-bar-note { margin-right:auto; font-size:.76rem; color:#7a8699; }
@media (min-width:992px) { .ef-bar { margin:1.5rem -1.5rem -1.5rem; padding:.85rem 1.5rem; } }
@media (max-width:575.98px) {
  .ef-title { font-size:1.25rem; }
  .ef-card .card-body { padding:1rem; }
  .ef-card .form-control, .ef-card .form-select { font-size:1rem; }
  .ef-bar { padding-bottom:calc(.85rem + env(safe-area-inset-bottom, 0px)); }
  .ef-bar .btn { flex:1; }
}
</style>

<form method="post" enctype="multipart/form-data" id="evtForm" novalidate>
  <?= csrf_field() ?><input type="hidden" name="action" value="save">
  <?php if ($edit): ?><input type="hidden" name="id" value="<?= (int)$edit['id'] ?>"><?php endif; ?>

  <div class="ef-head">
    <div>
      <a class="ef-back" href="<?= u('attendance/events.php') ?>"><i class="bi bi-arrow-left"></i> All Events</a>
      <h2 class="ef-title"><?= $edit ? 'Edit Event' : 'New Event' ?></h2>
      <div class="ef-sub"><?= $edit ? e($edit['event_name']) : 'Fill in the details below. Students are notified as soon as the event is created.' ?></div>
    </div>
    <?php if ($edit): ?><div><?= badge($edit['status']) ?></div><?php endif; ?>
  </div>

  <div class="row g-4">
    <div class="col-xl-8">
      <div class="card section-card ef-card mb-4">
        <div class="card-header"><i class="bi bi-card-heading me-2 text-orange"></i><strong>Event Details</strong></div>
        <div class="card-body">
          <div class="row g-3">
            <div class="col-12">
              <label class="form-label small fw-semibold" for="evName">Event Name <span class="text-danger">*</span></label>
              <input type="text" id="evName" name="event_name" class="form-control" value="<?= e($fv('event_name')) ?>" placeholder="e.g. ComSoc General Assembly" required>
            </div>
            <div class="col-12">
              <label class="form-label small fw-semibold" for="evDesc">Description</label>
              <textarea id="evDesc" name="description" rows="4" class="form-control" placeholder="What is this event about?"><?= e($fv('description')) ?></textarea>
            </div>
          </div>
        </div>
      </div>

      <div class="card section-card ef-card mb-4">
        <div class="card-header"><i class="bi bi-calendar-event me-2 text-orange"></i><strong>Schedule &amp; Venue</strong></div>
        <div class="card-body">
          <div class="row g-3">
            <div class="col-md-4">
              <label class="form-label small fw-semibold" for="evDate">Date <span class="text-danger">*</span></label>
              <input type="date" id="evDate" name="event_date" class="form-control" value="<?= e($fv('event_date', date('Y-m-d'))) ?>" required>
            </div>
            <div class="col-6 col-md-4">
              <label class="form-label small fw-semibold" for="evStart">Start Time</label>
              <input type="time" id="evStart" name="start_time" class="form-control" value="<?= e($fv('start_time', '09:00')) ?>">
            </div>
            <div class="col-6 col-md-4">
              <label class="form-label small fw-semibold" for="evEnd">End Time</label>
              <input type="time" id="evEnd" name="end_time" class="form-control" value="<?= e($fv('end_time')) ?>">
            </div>
            <div class="col-md-6">
              <label class="form-label small fw-semibold" for="evVenue">Venue</label>
              <input type="text" id="evVenue" name="venue" class="form-control" value="<?= e($fv('venue')) ?>" placeholder="e.g. PCU-D Gymnasium">
            </div>
            <div class="col-md-6">
              <label class="form-label small fw-semibold" for="evOrg">Organizer</label>
              <input type="text" id="evOrg" name="organizer" class="form-control" value="<?= e($fv('organizer', setting('org_name'))) ?>">
            </div>
          </div>
        </div>
      </div>
    </div>

    <div class="col-xl-4">
      <div class="card section-card ef-card mb-4">
        <div class="card-header"><i class="bi bi-image me-2 text-orange"></i><strong>Cover Photo</strong></div>
        <div class="card-body">
          <div class="ef-cover<?= $imgUrl ? ' has-img' : '' ?>" id="efCover" data-original="<?= e($imgUrl) ?>"<?= $imgUrl ? ' style="background-image:url(&quot;' . e($imgUrl) . '&quot;)"' : '' ?>>
            <div class="ef-cover-empty"><i class="bi bi-cloud-arrow-up"></i>Drop a photo here or <b>browse</b><small>JPG, PNG or WEBP &middot; max 5 MB</small></div>
            <span class="ef-cover-change"><i class="bi bi-camera"></i> Change photo</span>
          </div>
          <input type="file" name="event_image" id="evtFile" class="d-none" accept=".jpg,.jpeg,.png,.webp">
          <div class="ef-file" id="evtDzFile">No new file selected</div>
          <?php if ($imgUrl): ?>
          <div class="form-check mt-2">
            <input class="form-check-input" type="checkbox" name="remove_image" id="rmImg" value="1">
            <label class="form-check-label small" for="rmImg">Remove current image</label>
          </div>
          <?php endif; ?>
        </div>
      </div>

      <div class="card section-card ef-card mb-4">
        <div class="card-header"><i class="bi bi-sliders me-2 text-orange"></i><strong>Status &amp; Registration</strong></div>
        <div class="card-body">
          <label class="form-label small fw-semibold" for="evStatus">Status</label>
          <select id="evStatus" name="status" class="form-select mb-3">
            <?php foreach (['Upcoming','Ongoing','Completed','Cancelled'] as $st): ?>
            <option <?= $curStatus === $st ? 'selected' : '' ?>><?= $st ?></option>
            <?php endforeach; ?>
          </select>

          <label class="form-label small fw-semibold">Attendance Rule</label>
          <div class="ef-opts">
            <label class="ef-opt">
              <input type="radio" name="requires_registration" value="0" <?= $reqVal === 0 ? 'checked' : '' ?>>
              <span class="ef-opt-body"><i class="bi bi-door-open"></i><span><strong>Registration not required</strong><small>Walk-ins can be recorded without registering first.</small></span></span>
            </label>
            <label class="ef-opt">
              <input type="radio" name="requires_registration" value="1" <?= $reqVal === 1 ? 'checked' : '' ?>>
              <span class="ef-opt-body"><i class="bi bi-person-lock"></i><span><strong>Registration required</strong><small>Only students who registered beforehand can have their attendance recorded.</small></span></span>
            </label>
          </div>
        </div>
      </div>
    </div>
  </div>

  <div class="ef-bar">
    <span class="ef-bar-note d-none d-md-inline"><i class="bi bi-info-circle me-1"></i>Fields marked * are required.</span>
    <a class="btn btn-light border" href="<?= u('attendance/events.php') ?>">Cancel</a>
    <button class="btn btn-orange px-4"><i class="bi bi-check-lg"></i> <?= $edit ? 'Save Changes' : 'Create Event' ?></button>
  </div>
</form>

<script>
(function () {
  var cover = document.getElementById('efCover');
  if (!cover) return;
  var input = document.getElementById('evtFile');
  var label = document.getElementById('evtDzFile');
  var rm = document.getElementById('rmImg');
  var original = cover.getAttribute('data-original') || '';
  function setImage(url) {
    if (url) { cover.style.backgroundImage = 'url("' + url + '")'; cover.classList.add('has-img'); }
    else { cover.style.backgroundImage = ''; cover.classList.remove('has-img'); }
  }
  function show(f) {
    if (!f) { label.textContent = 'No new file selected'; label.className = 'ef-file'; return; }
    var ok = /\.(jpe?g|png|webp)$/i.test(f.name);
    var sizeOk = f.size <= 5 * 1024 * 1024;
    label.textContent = f.name + ' (' + (f.size / 1024).toFixed(0) + ' KB)';
    if (!ok) label.textContent += ' — images only (JPG, PNG, WEBP)';
    if (!sizeOk) label.textContent += ' — too large (max 5MB)';
    label.className = 'ef-file ' + ((ok && sizeOk) ? 'ok' : 'bad');
    if (ok && sizeOk) {
      var r = new FileReader();
      r.onload = function (e) { setImage(e.target.result); if (rm) rm.checked = false; };
      r.readAsDataURL(f);
    }
  }
  cover.addEventListener('click', function () { input.click(); });
  input.addEventListener('change', function () { show(this.files[0]); });
  ['dragenter', 'dragover'].forEach(function (ev) { cover.addEventListener(ev, function (e) { e.preventDefault(); cover.classList.add('drag'); }); });
  ['dragleave', 'drop'].forEach(function (ev) { cover.addEventListener(ev, function (e) { e.preventDefault(); cover.classList.remove('drag'); }); });
  cover.addEventListener('drop', function (e) {
    if (e.dataTransfer.files.length) { input.files = e.dataTransfer.files; show(e.dataTransfer.files[0]); }
  });
  if (rm) rm.addEventListener('change', function () {
    if (this.checked) { setImage(''); }
    else if (input.files.length) { show(input.files[0]); }
    else { setImage(original); }
  });
  document.getElementById('evtForm').addEventListener('submit', function (e) {
    var n = document.getElementById('evName'), d = document.getElementById('evDate');
    if (!n.value.trim() || !d.value) {
      e.preventDefault();
      (n.value.trim() ? d : n).focus();
      (n.value.trim() ? d : n).classList.add('is-invalid');
    }
  });
})();
</script>

<?php else: ?>

<style>
.evt-card-fb { container-type: inline-size; }
.evt-card-fb .evt-fb-title { overflow-wrap: anywhere; }
.evt-card-fb .evt-fb-meta { overflow-wrap: anywhere; }
.evt-card-fb .evt-fb-actions { display: flex; flex-wrap: nowrap; align-items: stretch; gap: .5rem; }
.evt-card-fb .evt-fb-actions > form, .evt-card-fb .evt-fb-actions > .flex-fill { flex: 1 1 0; min-width: 0; }
.evt-card-fb .evt-fb-actions .btn { display: inline-flex; align-items: center; justify-content: center; gap: .35rem; white-space: nowrap; }
.evt-card-fb .evt-fb-actions > form .btn { width: 100%; height: 100%; }
.evt-card-fb .evt-fb-actions > .btn:not(.flex-fill), .evt-card-fb .evt-fb-actions > .dropdown { flex: 0 0 auto; }
.evt-card-fb .evt-fb-actions > .dropdown > .btn { height: 100%; min-width: 38px; }
.evt-card-fb .evt-fb-actions > .btn:not(.flex-fill) { min-width: 38px; }
.evt-short { display: none; }
@container (max-width: 359px) {
  .evt-long { display: none; }
  .evt-short { display: inline; }
}
@media (max-width: 575.98px) {
  .evt-card-fb .evt-fb-actions .btn { padding-top: .45rem; padding-bottom: .45rem; }
}
</style>

<div class="row g-3 mb-3">
  <?php foreach (['Upcoming'=>'info','Ongoing'=>'primary','Completed'=>'secondary','Cancelled'=>'danger'] as $st => $cls): ?>
  <div class="col-6 col-md-3"><div class="card stat-card"><div class="card-body py-2 px-3 d-flex align-items-center justify-content-between">
    <span class="small fw-semibold"><?= $st ?></span><span class="badge badge-soft-<?= $cls ?> rounded-pill fs-6"><?= $counts[$st] ?? 0 ?></span>
  </div></div></div>
  <?php endforeach; ?>
</div>

<div class="card section-card mb-3"><div class="card-body py-2">
  <form class="row g-2 align-items-end" method="get">
    <div class="col-12 col-sm-6 col-lg-4"><label class="form-label small fw-semibold mb-1" for="evQ">Search</label>
      <input type="search" id="evQ" name="q" class="form-control form-control-sm" placeholder="Search events" value="<?= e($q) ?>"></div>
    <div class="col-12 col-sm-6 col-lg-3"><label class="form-label small fw-semibold mb-1" for="evStatusF">Status</label>
      <select id="evStatusF" name="status" class="form-select form-select-sm">
        <option value="">All statuses</option>
        <?php foreach (['Upcoming','Ongoing','Completed','Cancelled'] as $st): ?><option <?= $status === $st ? 'selected' : '' ?>><?= $st ?></option><?php endforeach; ?>
      </select></div>
    <div class="col-12 col-lg-5 d-flex flex-wrap gap-2">
      <button class="btn btn-orange btn-sm flex-fill"><i class="bi bi-search"></i> Search</button>
      <?= tool_link(u('attendance/events.php?export=csv')) ?>
      <a class="btn btn-orange btn-sm" href="<?= u('attendance/events.php?add=1') ?>"><i class="bi bi-plus-lg"></i> Add Event</a>
    </div>
  </form>
</div></div>

<?php
$today = date('Y-m-d');
$flow = [
    'Upcoming'  => ['Back to Upcoming', 'bi-arrow-counterclockwise', 'Move "%s" back to Upcoming?'],
    'Ongoing'   => ['Start Event', 'bi-play-fill', 'Start "%s"? Online registration will close.'],
    'Completed' => ['Mark as Completed', 'bi-check2-circle', 'Mark "%s" as completed? Attendance recording closes permanently.'],
    'Cancelled' => ['Cancel Event', 'bi-x-circle', 'Cancel "%s"? Students will be notified.'],
];
?>
<div class="row g-3">
  <?php if (!$events): ?><div class="col-12"><div class="evt-empty"><i class="bi bi-calendar-x"></i><div class="fw-semibold text-navy">No events found</div></div></div><?php endif; ?>
  <?php foreach ($events as $ev): ?>
  <div class="col-12 col-md-6 col-xl-4">
    <div class="evt-card-fb">
      <div class="evt-fb-cover" style="<?= event_image_url($ev['event_image']) ? 'background-image:url(' . e(event_image_url($ev['event_image'])) . ')' : '' ?>">
        <?= !event_image_url($ev['event_image']) ? '<div class="evt-fb-noimg">' . e(mb_strtoupper(mb_substr($ev['event_name'], 0, 1))) . '</div>' : '' ?>
        <span class="evt-fb-badge"><?= badge($ev['status']) ?></span>
      </div>
      <div class="evt-fb-body">
        <div class="evt-fb-date"><?= date('D, M j', strtotime($ev['event_date'])) ?> · <?= t_fmt($ev['start_time']) ?></div>
        <div class="evt-fb-title"><?= e($ev['event_name']) ?></div>
        <div class="evt-fb-meta">
          <i class="bi bi-geo-alt"></i> <?= e($ev['venue'] ?: 'TBA') ?><br>
          <i class="bi bi-people"></i> <?= (int)$ev['regs'] ?> registered · <?= (int)$ev['atts'] ?> attended
          <?php if (!empty($ev['requires_registration'])): ?><br><i class="bi bi-person-lock"></i> Registration required<?php endif; ?>
          <?php if ($ev['description']): ?><br><i class="bi bi-card-text"></i> <?= e(mb_substr($ev['description'], 0, 60)) ?><?= mb_strlen($ev['description']) > 60 ? '…' : '' ?><?php endif; ?>
        </div>
      </div>
      <div class="evt-fb-actions">
        <?php $live = in_array($ev['status'], ['Upcoming', 'Ongoing'], true); ?>
        <?php if ($ev['status'] === 'Upcoming'):
          $evDay = date('Y-m-d', strtotime($ev['event_date']));
          $isToday = $evDay === $today;
          $notice = 'This event was scheduled for ' . date('M j, Y', strtotime($ev['event_date'])) . '. Start the event now? Online registration will close.'; ?>
        <?php if ($evDay > $today): ?>
        <button type="button" class="btn btn-outline-secondary btn-sm flex-fill" disabled title="The event can be started on its scheduled day"><i class="bi bi-clock"></i> Opens <?= date('M j', strtotime($ev['event_date'])) ?></button>
        <?php else: ?>
        <form method="post" class="flex-fill"<?= $isToday ? '' : ' data-confirm="' . e($notice) . '"' ?>>
          <?= csrf_field() ?><input type="hidden" name="action" value="set_status">
          <input type="hidden" name="id" value="<?= $ev['id'] ?>"><input type="hidden" name="status" value="Ongoing">
          <button class="btn <?= $isToday ? 'btn-success' : 'btn-outline-success' ?> btn-sm w-100"><i class="bi bi-play-fill"></i> <span class="evt-long">Start Event</span><span class="evt-short">Start</span></button>
        </form>
        <?php endif; ?>
        <?php elseif ($ev['status'] === 'Ongoing'): ?>
        <a class="btn btn-success btn-sm flex-fill" href="<?= u('attendance/scan.php?event=' . $ev['id']) ?>"><i class="bi bi-upc-scan"></i> Record</a>
        <form method="post" class="flex-fill" data-confirm="End <?= e($ev['event_name']) ?>? Attendance recording will close permanently.">
          <?= csrf_field() ?><input type="hidden" name="action" value="set_status">
          <input type="hidden" name="id" value="<?= $ev['id'] ?>"><input type="hidden" name="status" value="Completed">
          <button class="btn btn-outline-danger btn-sm w-100"><i class="bi bi-stop-fill"></i> <span class="evt-long">End Event</span><span class="evt-short">End</span></button>
        </form>
        <?php endif; ?>
        <a class="btn btn-outline-navy btn-sm<?= $live ? '' : ' flex-fill' ?>" title="Edit event" aria-label="Edit event" href="<?= u('attendance/events.php?edit=' . $ev['id']) ?>"><i class="bi bi-pencil"></i><?= $live ? '' : ' Edit' ?></a>
        <div class="dropdown">
          <button type="button" class="btn btn-light border btn-sm" data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' aria-expanded="false" aria-label="More actions"><i class="bi bi-three-dots"></i></button>
          <div class="dropdown-menu dropdown-menu-end">
            <a class="dropdown-item" href="<?= u('attendance/scan.php?event=' . $ev['id']) ?>"><i class="bi bi-upc-scan me-2"></i>Recording Station</a>
            <a class="dropdown-item" href="<?= u('attendance/sheet.php?event=' . $ev['id']) ?>"><i class="bi bi-printer me-2"></i>Attendance Sheet</a>
            <a class="dropdown-item" href="<?= u('attendance/history.php?event=' . $ev['id']) ?>"><i class="bi bi-clock-history me-2"></i>History</a>
            <div class="dropdown-divider"></div>
            <?php foreach (['Upcoming','Ongoing','Completed','Cancelled'] as $st): if ($st === $ev['status'] || (in_array($st, ['Ongoing', 'Completed'], true) && date('Y-m-d', strtotime($ev['event_date'])) > $today) || ($st === 'Upcoming' && (int)$ev['atts'] > 0)) continue; ?>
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
  <?php endforeach; ?>
</div>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3">
  <span class="small text-muted">Page <?= page_num() ?> of <?= max(1, (int)ceil($total / $per)) ?></span>
  <?= pagination($total, $per, page_num(), array_filter(['q'=>$q,'status'=>$status])) ?>
</div>
<?php endif; ?>
<?php require_once __DIR__ . '/../../src/footer.php'; ?>