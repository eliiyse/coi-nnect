<?php
require_once __DIR__ . '/../../src/auth.php';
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

$studentCols = array_column(rows('SHOW COLUMNS FROM students'), 'Field');
$courseCol = '';
foreach (['course', 'program', 'course_code', 'program_code', 'degree_program', 'course_name'] as $cand) {
    if (in_array($cand, $studentCols, true)) { $courseCol = $cand; break; }
}
$hasSection = in_array('section', $studentCols, true);

function id_card_html(array $s, string $ay, string $courseCol): string {
    $initials = mb_strtoupper(mb_substr($s['first_name'], 0, 1) . mb_substr($s['last_name'], 0, 1));
    $middle   = !empty($s['middle_name']) ? ' ' . mb_substr($s['middle_name'], 0, 1) . '.' : '';
    $name     = $s['first_name'] . $middle . ' ' . $s['last_name'];
    $parts    = [];
    $courseVal = $courseCol !== '' ? (string)($s[$courseCol] ?? '') : '';
    if ($courseVal !== '') $parts[] = $courseVal;
    if (!empty($s['year_level'])) $parts[] = 'Year ' . (int)$s['year_level'];
    if (!empty($s['section'])) $parts[] = 'Section ' . $s['section'];
    $position = trim((string)($s['org_position'] ?? ''));
    return '<div class="id-card">'
         . '<div class="idc-top"><span class="idc-brand"><svg class="idc-mark" viewBox="0 0 128 128" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="COMSOC"><rect x="1.5" y="1.5" width="125" height="125" rx="30" fill="#13264a" stroke="#1d3a63" stroke-width="3"/><path d="M85.2 42.8A30 30 0 1 0 85.2 85.2" fill="none" stroke="#e8892a" stroke-width="13" stroke-linecap="round"/><path d="M85.2 42.8L62 64L85.2 85.2" fill="none" stroke="#fff" stroke-width="4.5" stroke-linecap="round" stroke-linejoin="round"/><circle cx="85.2" cy="42.8" r="8" fill="#3b6fe8" stroke="#13264a" stroke-width="3"/><circle cx="85.2" cy="85.2" r="8" fill="#3b6fe8" stroke="#13264a" stroke-width="3"/><circle cx="62" cy="64" r="6.5" fill="#fff" stroke="#13264a" stroke-width="3"/></svg>COI-Nnect</span><span class="idc-org">ComSoc</span></div>'
         . '<div class="idc-body">'
         . '<div class="idc-info">'
         . '<div class="idc-avatar">' . e($initials) . '</div>'
         . '<div class="idc-text">'
         . '<div class="idc-name">' . e($name) . '</div>'
         . '<div class="idc-sid">' . e($s['student_id']) . '</div>'
         . ($parts ? '<div class="idc-meta">' . e(implode(' · ', $parts)) . '</div>' : '')
         . ($position !== '' ? '<div class="idc-role">' . e($position) . '</div>' : '')
         . '</div></div>'
         . '<div class="idc-qr"><canvas class="qr-canvas" width="208" height="208" data-sid="' . e($s['student_id']) . '"></canvas>'
         . '<div class="idc-qr-label">Scan at events</div></div>'
         . '</div>'
         . '<div class="idc-foot"><span>A.Y. ' . e($ay) . '</span><span>Official Organization ID</span></div>'
         . '</div>';
}

$student = null;
$batch = [];
$courses = [];
$selectable = [];
$pickPrograms = [];
$pickSections = [];
$sectionOptions = [];
$course = '';
$sectionFilter = '';

if ($mode === 'single') {
    if (!$isStudent) {
        $selectable = rows("SELECT * FROM students WHERE status='Active' ORDER BY last_name, first_name");
        if (!$sid && $selectable) $sid = (int)$selectable[0]['id'];
        $nonEmpty = fn($v) => trim((string)$v) !== '';
        $pickPrograms = $courseCol !== '' ? array_values(array_unique(array_filter(array_column($selectable, $courseCol), $nonEmpty))) : [];
        $pickSections = $hasSection ? array_values(array_unique(array_filter(array_column($selectable, 'section'), $nonEmpty))) : [];
        sort($pickPrograms, SORT_NATURAL | SORT_FLAG_CASE);
        sort($pickSections, SORT_NATURAL | SORT_FLAG_CASE);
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
    $sectionFilter = $_GET['section'] ?? '';
    $w = '';
    $p = [];
    if ($course !== '' && $courseCol !== '') { $w = 'AND `' . $courseCol . '` = ?'; $p[] = $course; }
    $sectionOptions = $hasSection ? array_column(rows("SELECT DISTINCT `section` AS s FROM students WHERE status = 'Active' AND `section` <> '' $w ORDER BY s", $p), 's') : [];
    if ($sectionFilter !== '' && !in_array($sectionFilter, $sectionOptions, true)) $sectionFilter = '';
    if ($sectionFilter !== '' && $hasSection) { $w .= ' AND `section` = ?'; $p[] = $sectionFilter; }
    $batch = rows("SELECT * FROM students WHERE status = 'Active' $w ORDER BY last_name, first_name", $p);
    $courses = $courseCol !== '' ? array_column(rows("SELECT DISTINCT `$courseCol` AS c FROM students WHERE status = 'Active' AND `$courseCol` <> '' ORDER BY c"), 'c') : [];
}

$page_title = $isStudent ? 'My ID Card' : 'ID Cards';
require_once __DIR__ . '/../../src/header.php';
?>

<style>
:root {
  --idc-navy: #0B1F3A;
  --idc-accent: #F5821F;
  --idc-ink: #1b2a41;
  --idc-muted: #6b7a90;
  --idc-line: #e4e8ee;
}

#printRoot { display: none; }

.id-card {
  position: relative;
  display: flex;
  flex-direction: column;
  width: 3.375in;
  height: 2.125in;
  flex: 0 0 auto;
  overflow: hidden;
  background: #fff;
  color: var(--idc-ink);
  border-radius: 12px;
  border: 1px solid var(--idc-line);
  box-shadow: 0 10px 28px rgba(11, 31, 58, .14);
  font-size: 12px;
  line-height: 1.25;
}
.idc-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 7px 12px;
  background: var(--idc-navy);
  color: #fff;
}
.idc-brand { display: inline-flex; align-items: center; gap: 7px; font-weight: 700; font-size: 12.5px; letter-spacing: .2px; }
.idc-mark { display: block; flex: 0 0 auto; width: 24px; height: 24px; }
.idc-org { font-size: 10.5px; font-weight: 600; color: #cdd6e3; padding: 2px 8px; border: 1px solid rgba(255, 255, 255, .28); border-radius: 999px; }
.idc-body { flex: 1 1 auto; display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 10px 12px; min-height: 0; }
.idc-info { display: flex; align-items: center; gap: 10px; min-width: 0; flex: 1 1 auto; }
.idc-avatar {
  flex: 0 0 auto; width: 46px; height: 46px; border-radius: 50%;
  display: flex; align-items: center; justify-content: center;
  background: var(--idc-navy); color: #fff; font-weight: 700; font-size: 16px;
  box-shadow: 0 0 0 3px #fff, 0 0 0 5px var(--idc-accent);
  margin: 2px;
}
.idc-text { min-width: 0; }
.idc-name {
  font-weight: 700; font-size: 13.5px; color: var(--idc-navy);
  display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden;
}
.idc-sid { margin-top: 2px; font-weight: 700; font-size: 12px; color: var(--idc-accent); font-variant-numeric: tabular-nums; letter-spacing: .3px; }
.idc-meta { margin-top: 3px; font-size: 10.5px; color: var(--idc-muted); }
.idc-role { margin-top: 3px; font-size: 10.5px; font-weight: 600; color: var(--idc-ink); }
.idc-qr { flex: 0 0 auto; text-align: center; }
.idc-qr canvas, .idc-qr img {
  display: block; width: 76px; height: 76px; padding: 3px;
  background: #fff; border: 1px solid var(--idc-line); border-radius: 8px;
}
.idc-qr-label { margin-top: 3px; font-size: 9px; color: var(--idc-muted); }
.idc-foot {
  display: flex; justify-content: space-between; align-items: center;
  padding: 5px 12px; font-size: 9.5px; font-weight: 600; color: var(--idc-navy);
  background: #f4f6f9; border-top: 3px solid var(--idc-accent);
}

.idc-list { max-height: 560px; overflow-y: auto; }
.idc-item.active { background: #f4f6f9; box-shadow: inset 4px 0 0 var(--idc-accent); }
.idc-avatar-sm {
  width: 34px; height: 34px; flex: 0 0 auto; border-radius: 50%;
  display: inline-flex; align-items: center; justify-content: center;
  background: var(--idc-navy); color: #fff; font-weight: 600; font-size: .72rem;
}
.idc-stage {
  display: flex; justify-content: center; align-items: center;
  background: repeating-conic-gradient(#f4f6f9 0% 25%, #ffffff 0% 50%) 0 0 / 22px 22px;
  border-radius: 0 0 .5rem .5rem;
}
.idc-stage-single { padding: 2.5rem 1rem; }
.idc-stage-single .id-card { zoom: 1.35; }
.idc-stage-batch { padding: 1.5rem; align-items: flex-start; }
.idc-grid { display: flex; flex-wrap: wrap; justify-content: center; gap: 1.25rem; }
.idc-sticky { position: sticky; top: 1rem; }
.idc-toolbar { margin-bottom: 1.25rem; }
.idc-toolbar .form-select { width: auto; min-width: 180px; }
.idc-seg {
  display: inline-flex; gap: 2px; padding: 3px;
  background: #fff; border: 1px solid var(--idc-line); border-radius: 10px;
}
.idc-seg-item {
  display: inline-flex; align-items: center; gap: .45rem;
  padding: .4rem .9rem; border-radius: 8px;
  font-size: .85rem; font-weight: 600; line-height: 1.2;
  color: var(--idc-muted); text-decoration: none;
  transition: background-color .15s ease, color .15s ease;
}
.idc-seg-item .bi { font-size: .95rem; }
.idc-seg-item:hover { background: #f4f6f9; color: var(--idc-navy); }
.idc-seg-item:focus-visible { outline: 2px solid var(--idc-accent); outline-offset: 1px; }
.idc-seg-item.is-active { background: var(--idc-navy); color: #fff; }
.idc-seg-item.is-active .bi { color: var(--idc-accent); }
@media (prefers-reduced-motion: reduce) { .idc-seg-item { transition: none; } }

@media (max-width: 575.98px) {
  .idc-stage-single .id-card { zoom: 1; }
  .idc-stage-single { padding: 1.5rem .5rem; }
}

@media print {
  @page { size: A4; margin: 10mm; }
  html, body { height: auto !important; overflow: visible !important; background: #fff !important; }
  body.is-printing > *:not(#printRoot) { display: none !important; }
  body.is-printing #printRoot { display: block !important; }
  #printRoot .print-single { display: flex; justify-content: center; padding-top: 12mm; }
  #printRoot .idc-grid { display: grid !important; grid-template-columns: repeat(2, max-content); gap: 8mm; justify-content: center; }
  #printRoot .id-card { zoom: 1 !important; break-inside: avoid; page-break-inside: avoid; box-shadow: none !important; border-color: #c9d0da; }
  #printRoot, #printRoot * { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
}
</style>

<div class="idc-toolbar d-flex flex-wrap align-items-center gap-2 no-print">
<?php if (!$isStudent): ?>
  <nav class="idc-seg" aria-label="Print mode">
    <a class="idc-seg-item <?= $mode === 'single' ? 'is-active' : '' ?>" href="<?= u('students/id_cards.php') ?>"<?= $mode === 'single' ? ' aria-current="page"' : '' ?>><i class="bi bi-person-badge"></i>Single card</a>
    <a class="idc-seg-item <?= $mode === 'all' ? 'is-active' : '' ?>" href="<?= u('students/id_cards.php?all=1') ?>"<?= $mode === 'all' ? ' aria-current="page"' : '' ?>><i class="bi bi-grid-3x2-gap"></i>Batch</a>
  </nav>
<?php endif; ?>
<?php if ($mode === 'all'): ?>
  <form class="d-flex flex-wrap gap-2 align-items-center" method="get">
    <input type="hidden" name="all" value="1">
    <select name="course" class="form-select form-select-sm" onchange="if (this.form.elements['section']) this.form.elements['section'].value = ''; this.form.submit()" aria-label="Filter by program">
      <option value="">All programs</option>
      <?php foreach ($courses as $c): ?><option value="<?= e($c) ?>" <?= $course === $c ? 'selected' : '' ?>><?= e($c) ?></option><?php endforeach; ?>
    </select>
    <?php if ($hasSection): ?>
    <select name="section" class="form-select form-select-sm" onchange="this.form.submit()" aria-label="Filter by section">
      <option value="">All sections</option>
      <?php foreach ($sectionOptions as $secOpt): ?><option value="<?= e($secOpt) ?>" <?= $sectionFilter === $secOpt ? 'selected' : '' ?>>Section <?= e($secOpt) ?></option><?php endforeach; ?>
    </select>
    <?php endif; ?>
    <?php if ($course !== '' || $sectionFilter !== ''): ?>
    <a class="btn btn-sm btn-outline-navy" href="<?= u('students/id_cards.php?all=1') ?>"><i class="bi bi-x-lg me-1"></i>Clear</a>
    <?php endif; ?>
  </form>
  <span class="badge badge-soft-secondary rounded-pill"><?= count($batch) ?> card<?= count($batch) === 1 ? '' : 's' ?></span>
<?php endif; ?>
  <button type="button" class="btn btn-outline-navy btn-sm btn-tool ms-auto" id="printBtn" title="Print or save as PDF" <?= ($mode === 'all' ? !$batch : !$student) ? 'disabled' : '' ?>>
    <i class="bi bi-printer"></i><span><?= $mode === 'all' ? 'Print ' . count($batch) . ' card' . (count($batch) === 1 ? '' : 's') : 'Print card' ?></span>
  </button>
</div>

<?php if ($mode === 'single'): ?>
  <?php if ($isStudent): ?>
    <div class="card section-card mx-auto" style="max-width:640px">
      <div class="card-header d-flex align-items-center">
        <i class="bi bi-person-badge me-2 text-orange"></i><strong>Your organization ID</strong>
      </div>
      <div class="idc-stage idc-stage-single">
        <div id="printArea"><div class="print-single d-flex justify-content-center"><?= id_card_html($student, $ay, $courseCol) ?></div></div>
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
            <a class="btn btn-sm btn-outline-navy ms-auto" href="<?= u('students/view.php?id=' . (int)$student['id']) ?>"><i class="bi bi-person me-1"></i>Profile</a>
          </div>
          <div class="idc-stage idc-stage-single">
            <div id="printArea"><div class="print-single d-flex justify-content-center"><?= id_card_html($student, $ay, $courseCol) ?></div></div>
          </div>
          <div class="card-footer bg-white small text-muted no-print"><i class="bi bi-upc-scan me-1"></i>The QR code holds the Student ID. Scan it on Record Attendance with a camera or keyboard-mode reader.</div>
        </div>
        <?php else: ?>
        <div class="card section-card"><div class="card-body text-center text-muted py-5">
          <i class="bi bi-people fs-1 d-block mb-2"></i>
          <div class="fw-semibold text-navy">No active students yet</div>
          <div class="small mb-3">Add students to generate their ID cards.</div>
          <a class="btn btn-orange btn-sm" href="<?= u('students/add.php') ?>"><i class="bi bi-plus-lg me-1"></i>Add student</a>
        </div></div>
        <?php endif; ?>
      </div>

      <div class="col-lg-4 order-2 order-lg-1 no-print">
        <div class="card section-card idc-sticky">
          <div class="card-header d-flex align-items-center">
            <i class="bi bi-people me-2 text-orange"></i><strong>Choose a student</strong>
            <span class="badge badge-soft-secondary rounded-pill ms-auto" id="idCount"><?= count($selectable) ?></span>
          </div>
          <div class="card-body pb-2">
            <div class="input-group input-group-sm">
              <span class="input-group-text bg-white"><i class="bi bi-search"></i></span>
              <input type="search" id="idSearch" class="form-control" placeholder="Search by ID or name" autocomplete="off" aria-label="Search students">
            </div>
            <?php if ($pickPrograms || $pickSections): ?>
            <div class="row g-2 mt-0">
              <?php if ($pickPrograms): ?>
              <div class="<?= $pickSections ? 'col-7' : 'col-12' ?>">
                <select id="idProgram" class="form-select form-select-sm" aria-label="Filter by program">
                  <option value="">All programs</option>
                  <?php foreach ($pickPrograms as $progOpt): ?><option value="<?= e($progOpt) ?>"><?= e($progOpt) ?></option><?php endforeach; ?>
                </select>
              </div>
              <?php endif; ?>
              <?php if ($pickSections): ?>
              <div class="<?= $pickPrograms ? 'col-5' : 'col-12' ?>">
                <select id="idSection" class="form-select form-select-sm" aria-label="Filter by section">
                  <option value="">All sections</option>
                  <?php foreach ($pickSections as $secOpt): ?><option value="<?= e($secOpt) ?>">Section <?= e($secOpt) ?></option><?php endforeach; ?>
                </select>
              </div>
              <?php endif; ?>
            </div>
            <?php endif; ?>
          </div>
          <div class="list-group list-group-flush idc-list" id="idList">
            <?php foreach ($selectable as $row): $on = $student && (int)$student['id'] === (int)$row['id'];
                $ini = mb_strtoupper(mb_substr($row['first_name'], 0, 1) . mb_substr($row['last_name'], 0, 1));
                $rc = $courseCol !== '' ? (string)($row[$courseCol] ?? '') : ''; ?>
            <a class="idc-item list-group-item list-group-item-action d-flex align-items-center gap-2 py-2 <?= $on ? 'active-item active' : '' ?>"
               href="<?= u('students/id_cards.php?id=' . (int)$row['id']) ?>"
               data-search="<?= e(mb_strtolower($row['student_id'] . ' ' . $row['first_name'] . ' ' . $row['last_name'] . ' ' . $rc)) ?>"
               data-program="<?= e(mb_strtolower($rc)) ?>"
               data-section="<?= e(mb_strtolower((string)($row['section'] ?? ''))) ?>"
               <?= $on ? 'aria-current="true"' : '' ?>>
              <span class="idc-avatar-sm"><?= e($ini) ?></span>
              <span class="lh-sm min-w-0">
                <span class="d-block small fw-semibold text-navy text-truncate"><?= e($row['last_name'] . ', ' . $row['first_name']) ?></span>
                <span class="d-block xsmall text-muted text-truncate"><?= e($row['student_id'] . ($rc !== '' ? ' · ' . $rc : '')) ?></span>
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
      <div class="fw-semibold text-navy">No active students match these filters</div>
      <div class="small">Choose another program or section to see its cards.</div>
    </div></div>
  <?php else: ?>
    <div class="card section-card">
      <div class="card-header no-print d-flex align-items-center">
        <i class="bi bi-grid-3x2-gap me-2 text-orange"></i><strong>Batch preview</strong>
        <span class="text-muted small ms-2">Cards print at full size, two per row, eight per A4 page.</span>
      </div>
      <div class="idc-stage idc-stage-batch">
        <div id="printArea"><div class="idc-grid"><?php foreach ($batch as $s) echo id_card_html($s, $ay, $courseCol); ?></div></div>
      </div>
    </div>
  <?php endif; ?>
<?php endif; ?>

<script src="https://cdn.jsdelivr.net/npm/qrcode@1.5.3/build/qrcode.min.js"></script>
<script>
(function () {
  var canvases = document.querySelectorAll('.qr-canvas');
  function fallback(c) {
    var d = document.createElement('div');
    d.className = 'idc-sid';
    d.textContent = c.dataset.sid;
    c.parentNode.replaceChild(d, c);
  }
  if (canvases.length && typeof QRCode !== 'undefined') {
    canvases.forEach(function (c) {
      QRCode.toCanvas(c, c.dataset.sid, { width: 208, margin: 1, color: { dark: '#0B1F3A', light: '#FFFFFF' } },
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
    clone.removeAttribute('id');
    var from = src.querySelectorAll('canvas'), to = clone.querySelectorAll('canvas');
    to.forEach(function (c, i) {
      var img = new Image();
      try { img.src = from[i].toDataURL('image/png'); } catch (e) { return; }
      img.className = c.className;
      img.alt = 'QR code';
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
      empty = document.getElementById('idEmpty'),
      prog = document.getElementById('idProgram'),
      sec = document.getElementById('idSection'),
      count = document.getElementById('idCount');
  function apply() {
    var q = box.value.trim().toLowerCase(),
        p = prog ? prog.value.toLowerCase() : '',
        s = sec ? sec.value.toLowerCase() : '',
        shown = 0;
    items.forEach(function (a) {
      var ok = (!q || a.dataset.search.indexOf(q) !== -1)
            && (!p || a.dataset.program === p)
            && (!s || a.dataset.section === s);
      a.classList.toggle('d-none', !ok);
      if (ok) shown++;
    });
    empty.classList.toggle('d-none', shown > 0);
    if (count) count.textContent = shown;
  }
  box.addEventListener('input', apply);
  [prog, sec].forEach(function (el) { if (el) el.addEventListener('change', apply); });
  var active = document.querySelector('#idList [aria-current]');
  if (active) active.scrollIntoView({ block: 'nearest' });
})();
</script>
<?php require_once __DIR__ . '/../../src/footer.php'; ?>