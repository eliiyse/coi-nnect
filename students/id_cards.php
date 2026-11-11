<?php
require_once __DIR__ . '/../includes/auth.php';
require_login();

$isStudent = ($_SESSION['role'] === 'student');
if ($isStudent) {
    if (empty($_SESSION['student_id'])) {
        flash('warning', 'No student record is linked to your account.');
        redirect(u('dashboard.php'));
    }
    $sid = (int)$_SESSION['student_id'];
    $mode = 'single';
} else {
    require_permission('students.manage');
    $sid = (int)($_GET['id'] ?? 0);
    $mode = (($_GET['all'] ?? '') === '1') ? 'all' : 'single';
}

$ay = setting('academic_year', date('Y') . '-' . (date('Y') + 1));

function id_card_html(array $s, string $ay): string {
    $initials = mb_strtoupper(mb_substr($s['first_name'], 0, 1) . mb_substr($s['last_name'], 0, 1));
    $middle   = $s['middle_name'] ? ' ' . mb_substr($s['middle_name'], 0, 1) . '.' : '';
    $name     = $s['first_name'] . $middle . ' ' . $s['last_name'];
    return '<div class="id-card">'
         . '<div class="idc-top"><span class="idc-brand"><span class="idc-mark">C</span>COI-Nnect</span><span class="idc-org">ComSoc</span></div>'
         . '<div class="idc-body"><div class="idc-info">'
         . '<div class="idc-avatar">' . e($initials) . '</div>'
         . '<div class="idc-name">' . e($name) . '</div>'
         . '<div class="idc-sid">' . e($s['student_id']) . '</div>'
         . '<div class="idc-meta">' . e($s['course'] . ' · Year ' . (int)$s['year_level'] . ' · Section ' . $s['section']) . '</div>'
         . '<div class="idc-meta">' . e($s['org_position']) . '</div>'
         . '</div><div class="idc-qr"><canvas class="qr-canvas" width="208" height="208" data-sid="' . e($s['student_id']) . '"></canvas>'
         . '<div class="idc-qr-label">Scan at events</div></div></div>'
         . '<div class="idc-foot"><span>A.Y. ' . e($ay) . '</span><span>Official Organization ID</span></div>'
         . '</div>';
}

$student = null;
$batch = [];
$courses = [];
$selectable = [];
$course = '';

if ($mode === 'single') {
    if (!$isStudent) {
        $selectable = rows("SELECT id, student_id, first_name, last_name, course FROM students WHERE status='Active' ORDER BY last_name, first_name");
        if (!$sid && $selectable) $sid = (int)$selectable[0]['id'];
    }
    if ($sid) {
        $student = row('SELECT * FROM students WHERE id = ?', [$sid]);
        if (!$student) {
            flash('warning', 'Student not found.');
            redirect($isStudent ? u('dashboard.php') : u('students/id_cards.php'));
        }
    }
} else {
    $course = $_GET['course'] ?? '';
    $w = '';
    $p = [];
    if ($course !== '') { $w = 'AND course = ?'; $p[] = $course; }
    $batch = rows("SELECT * FROM students WHERE status = 'Active' $w ORDER BY last_name, first_name", $p);
    $courses = courses_list();
}

$page_title = $isStudent ? 'My ID Card' : 'ID Cards';
require_once __DIR__ . '/../includes/header.php';
?>

<style>
#printRoot { display: none; }
.idc-list { max-height: 560px; overflow-y: auto; }
.idc-stage { background: repeating-conic-gradient(#f4f6f9 0% 25%, #ffffff 0% 50%) 0 0 / 22px 22px; border-radius: 0 0 .5rem .5rem; }
@media print {
  @page { size: A4; margin: 10mm; }
  html, body { height: auto !important; overflow: visible !important; background: #fff !important; }
  body.is-printing > *:not(#printRoot) { display: none !important; }
  body.is-printing #printRoot { display: block !important; }
  #printRoot .print-single { display: flex; justify-content: center; padding-top: 12mm; }
  #printRoot .card-grid { display: grid !important; grid-template-columns: repeat(2, max-content); gap: 8mm; justify-content: center; }
  #printRoot .id-card { break-inside: avoid; page-break-inside: avoid; box-shadow: none !important; }
  #printRoot, #printRoot * { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
}
</style>

<div class="d-flex flex-wrap align-items-center gap-2 mb-3 no-print">
<?php if (!$isStudent): ?>
  <div class="btn-group btn-group-sm" role="group" aria-label="Print mode">
    <a class="btn <?= $mode === 'single' ? 'btn-orange' : 'btn-outline-navy' ?>" href="<?= u('students/id_cards.php') ?>"><i class="bi bi-person-badge"></i> Single card</a>
    <a class="btn <?= $mode === 'all' ? 'btn-orange' : 'btn-outline-navy' ?>" href="<?= u('students/id_cards.php?all=1') ?>"><i class="bi bi-grid-3x2-gap"></i> Batch</a>
  </div>
<?php endif; ?>
<?php if ($mode === 'all'): ?>
  <form class="d-flex gap-2 align-items-center" method="get">
    <input type="hidden" name="all" value="1">
    <select name="course" class="form-select form-select-sm" onchange="this.form.submit()" aria-label="Filter by course">
      <option value="">All courses</option>
      <?php foreach ($courses as $c): ?><option value="<?= e($c) ?>" <?= $course === $c ? 'selected' : '' ?>><?= e($c) ?></option><?php endforeach; ?>
    </select>
  </form>
  <span class="text-muted small"><?= count($batch) ?> card(s) ready to print</span>
<?php endif; ?>
  <button type="button" class="btn btn-orange btn-sm ms-auto" id="printBtn" <?= ($mode === 'all' ? !$batch : !$student) ? 'disabled' : '' ?>>
    <i class="bi bi-printer"></i> <?= $mode === 'all' ? 'Print ' . count($batch) . ' card(s)' : 'Print card' ?>
  </button>
</div>

<?php if ($mode === 'single'): ?>
  <?php if ($isStudent): ?>
    <div class="card section-card mx-auto" style="max-width:640px">
      <div class="card-header"><i class="bi bi-person-badge me-2 text-orange"></i><strong>Your organization ID</strong></div>
      <div class="idc-stage p-4">
        <div id="printArea"><div class="print-single d-flex justify-content-center"><?= id_card_html($student, $ay) ?></div></div>
      </div>
      <div class="card-footer bg-white small text-muted no-print"><i class="bi bi-upc-scan me-1"></i>Show the QR code at events to record your attendance.</div>
    </div>
  <?php else: ?>
    <div class="row g-3">
      <div class="col-lg-8 order-1 order-lg-2">
        <?php if ($student): ?>
        <div class="card section-card">
          <div class="card-header d-flex align-items-center gap-2 no-print">
            <i class="bi bi-person-badge text-orange"></i>
            <strong><?= e($student['last_name'] . ', ' . $student['first_name']) ?></strong>
            <span class="text-muted small"><?= e($student['student_id']) ?></span>
            <a class="btn btn-sm btn-outline-navy ms-auto" href="<?= u('students/view.php?id=' . (int)$student['id']) ?>"><i class="bi bi-person"></i> Profile</a>
          </div>
          <div class="idc-stage p-4">
            <div id="printArea"><div class="print-single d-flex justify-content-center"><?= id_card_html($student, $ay) ?></div></div>
          </div>
          <div class="card-footer bg-white small text-muted no-print"><i class="bi bi-upc-scan me-1"></i>The QR code holds the Student ID. Scan it on Record Attendance with a camera or keyboard-mode reader.</div>
        </div>
        <?php else: ?>
        <div class="card section-card"><div class="card-body text-center text-muted py-5">
          <i class="bi bi-people fs-1 d-block mb-2"></i>
          <div class="fw-semibold text-navy">No active students yet</div>
          <div class="small mb-3">Add students to generate their ID cards.</div>
          <a class="btn btn-orange btn-sm" href="<?= u('students/add.php') ?>"><i class="bi bi-plus-lg"></i> Add student</a>
        </div></div>
        <?php endif; ?>
      </div>

      <div class="col-lg-4 order-2 order-lg-1 no-print">
        <div class="card section-card">
          <div class="card-header d-flex align-items-center">
            <i class="bi bi-people me-2 text-orange"></i><strong>Choose a student</strong>
            <span class="badge badge-soft-secondary rounded-pill ms-auto"><?= count($selectable) ?></span>
          </div>
          <div class="card-body pb-2">
            <div class="input-group input-group-sm">
              <span class="input-group-text bg-white"><i class="bi bi-search"></i></span>
              <input type="search" id="idSearch" class="form-control" placeholder="Search by ID or name" autocomplete="off">
            </div>
          </div>
          <div class="list-group list-group-flush idc-list" id="idList">
            <?php foreach ($selectable as $row): $on = $student && (int)$student['id'] === (int)$row['id'];
                $ini = mb_strtoupper(mb_substr($row['first_name'], 0, 1) . mb_substr($row['last_name'], 0, 1)); ?>
            <a class="list-group-item list-group-item-action d-flex align-items-center gap-2 py-2 <?= $on ? 'bg-light border-start border-4 border-warning' : '' ?>"
               href="<?= u('students/id_cards.php?id=' . (int)$row['id']) ?>"
               data-search="<?= e(mb_strtolower($row['student_id'] . ' ' . $row['first_name'] . ' ' . $row['last_name'] . ' ' . $row['course'])) ?>"
               <?= $on ? 'aria-current="true"' : '' ?>>
              <span class="rounded-circle d-inline-flex align-items-center justify-content-center fw-semibold text-white flex-shrink-0"
                    style="width:32px;height:32px;background:#0B1F3A;font-size:.7rem"><?= e($ini) ?></span>
              <span class="lh-sm">
                <span class="d-block small fw-semibold text-navy"><?= e($row['last_name'] . ', ' . $row['first_name']) ?></span>
                <span class="d-block xsmall text-muted"><?= e($row['student_id'] . ' · ' . $row['course']) ?></span>
              </span>
            </a>
            <?php endforeach; ?>
            <div class="list-group-item text-center text-muted small py-4 d-none" id="idEmpty">No matching student.</div>
          </div>
        </div>
      </div>
    </div>
  <?php endif; ?>
<?php else: ?>
  <?php if (!$batch): ?>
    <div class="card section-card"><div class="card-body text-center text-muted py-5">
      <i class="bi bi-person-x fs-1 d-block mb-2"></i>
      <div class="fw-semibold text-navy">No active students match this filter</div>
      <div class="small">Choose another course to see its cards.</div>
    </div></div>
  <?php else: ?>
    <div class="card section-card">
      <div class="card-header no-print d-flex align-items-center">
        <i class="bi bi-grid-3x2-gap me-2 text-orange"></i><strong>Batch preview</strong>
        <span class="text-muted small ms-2">Cards print two per row on A4.</span>
      </div>
      <div class="idc-stage p-4">
        <div id="printArea"><div class="card-grid"><?php foreach ($batch as $s) echo id_card_html($s, $ay); ?></div></div>
      </div>
    </div>
  <?php endif; ?>
<?php endif; ?>

<script src="https://cdn.jsdelivr.net/npm/qrcode@1.5.3/build/qrcode.min.js"></script>
<script>
(function () {
  var canvases = document.querySelectorAll('.qr-canvas');
  function fallback(c) { c.outerHTML = '<div class="idc-sid" style="font-size:.72rem">' + c.dataset.sid + '</div>'; }
  if (canvases.length && typeof QRCode !== 'undefined') {
    canvases.forEach(function (c) {
      QRCode.toCanvas(c, c.dataset.sid, { width: 208, margin: 2, color: { dark: '#0B1F3A', light: '#FFFFFF' } },
        function (err) { if (err) fallback(c); });
    });
  } else {
    canvases.forEach(fallback);
  }

  function buildPrintRoot() {
    var old = document.getElementById('printRoot');
    if (old) old.remove();
    var src = document.getElementById('printArea');
    if (!src) return false;
    var clone = src.cloneNode(true);
    var from = src.querySelectorAll('canvas'), to = clone.querySelectorAll('canvas');
    to.forEach(function (c, i) {
      var img = new Image();
      try { img.src = from[i].toDataURL('image/png'); } catch (e) { return; }
      img.className = c.className;
      img.style.width = from[i].getBoundingClientRect().width + 'px';
      img.style.height = from[i].getBoundingClientRect().height + 'px';
      c.parentNode.replaceChild(img, c);
    });
    var root = document.createElement('div');
    root.id = 'printRoot';
    root.appendChild(clone);
    document.body.appendChild(root);
    document.body.classList.add('is-printing');
    return true;
  }

  function cleanPrintRoot() {
    var root = document.getElementById('printRoot');
    if (root) root.remove();
    document.body.classList.remove('is-printing');
  }

  window.addEventListener('beforeprint', buildPrintRoot);
  window.addEventListener('afterprint', cleanPrintRoot);

  var btn = document.getElementById('printBtn');
  if (btn) btn.addEventListener('click', function () {
    if (buildPrintRoot()) window.print();
  });
})();

(function () {
  var box = document.getElementById('idSearch');
  if (!box) return;
  var items = Array.prototype.slice.call(document.querySelectorAll('#idList [data-search]')),
      empty = document.getElementById('idEmpty');
  box.addEventListener('input', function () {
    var q = this.value.trim().toLowerCase(), shown = 0;
    items.forEach(function (a) {
      var ok = !q || a.dataset.search.indexOf(q) !== -1;
      a.classList.toggle('d-none', !ok);
      if (ok) shown++;
    });
    empty.classList.toggle('d-none', shown > 0);
  });
  var active = document.querySelector('#idList [aria-current]');
  if (active) active.scrollIntoView({ block: 'nearest' });
})();
</script>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>