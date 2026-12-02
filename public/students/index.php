<?php
require_once __DIR__ . '/../../src/auth.php';
require_permission('students.view');
const STUDENT_SECTIONS = ['A', 'B', 'C', 'D', 'E'];
 $canManage = can('students.manage');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'archive') {
    verify_csrf();
    $s = row('SELECT * FROM students WHERE id=?', [(int)$_POST['id']]);
    if ($s) {
        db()->prepare("UPDATE students SET status=? WHERE id=?")->execute([$_POST['to'] ?? 'Archived', $s['id']]);
        log_activity(($s['status'] === 'Archived' ? 'Restored' : 'Archived') . ' student', 'Students', (int)$s['id'], $s['student_id'] . ' ' . student_label($s));
        flash('success', 'Student successfully ' . strtolower($_POST['to'] ?? 'archived') . '.');
    }
    redirect(u('students/index.php'));
}

function parse_masterlist(string $tmpPath): array {
    $fh = fopen($tmpPath, 'r');
    $header = fgetcsv($fh);
    if (!$header) { fclose($fh); return []; }
    $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$header[0]);
    $keys = array_map(fn($h) => strtolower(trim(str_replace(' ', '_', $h))), $header);
    $rows = []; $line = 1;
    while (($r = fgetcsv($fh)) !== false) {
        $line++;
        if (count(array_filter($r, fn($v) => trim((string)$v) !== '')) === 0) continue;
        $d = array_combine($keys, array_pad($r, count($keys), null));
        $sid = trim((string)($d['student_id'] ?? ''));
        $entry = ['line' => $line, 'sid' => $sid, 'data' => $d, 'action' => 'skip', 'reason' => ''];
        if ($sid === '' || empty($d['first_name']) || empty($d['last_name'])) {
            $entry['reason'] = 'Missing Student ID or name';
        } else {
            $program = strtoupper(trim((string)($d['program'] ?? $d['course'] ?? '')));
            if ($program !== '' && !in_array($program, programs_list(), true)) $entry['reason'] = 'Unrecognized program "' . $program . '"';
            $year = (int)($d['year_level'] ?? 1);
            if ($year < 1 || $year > 4) $entry['reason'] = 'Invalid year level';
            $sec = strtoupper(trim((string)($d['section'] ?? '')));
            if ($sec !== '' && !in_array($sec, STUDENT_SECTIONS, true)) $entry['reason'] = 'Invalid section "' . $sec . '" (use A to E)';
            if ($entry['reason'] === '') {
                $exists = row('SELECT id FROM students WHERE student_id=?', [$sid]);
                $entry['action'] = $exists ? 'update' : 'add';
            }
        }
        $rows[] = $entry;
    }
    fclose($fh);
    return $rows;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'import_commit' && $canManage) {
    verify_csrf();
    $payload = json_decode((string)($_POST['payload'] ?? ''), true);
    if (!is_array($payload)) {
        flash('danger', 'The import preview expired — please upload the file again.');
        redirect(u('students/index.php?import=1'));
    }
    $added = $updated = 0;
    foreach ($payload as $d) {
        $program = strtoupper(trim((string)($d['program'] ?? $d['course'] ?? '')));
        if (!in_array($program, programs_list(), true)) $program = 'BSIT';
        $sec = strtoupper(trim((string)($d['section'] ?? '')));
        if (!in_array($sec, STUDENT_SECTIONS, true)) $sec = 'A';
        $st = db()->prepare('INSERT INTO students (student_id, first_name, middle_name, last_name, email, contact_number, program, year_level, section, org_position, status, date_registered)
                             VALUES (?,?,?,?,?,?,?,?,?,?,?,CURDATE())
                             ON DUPLICATE KEY UPDATE first_name=VALUES(first_name), middle_name=VALUES(middle_name), last_name=VALUES(last_name),
                               email=VALUES(email), contact_number=VALUES(contact_number), program=VALUES(program), year_level=VALUES(year_level),
                               section=VALUES(section), org_position=VALUES(org_position)');
        $st->execute([trim((string)$d['student_id']), $d['first_name'], $d['middle_name'] ?: null, $d['last_name'], $d['email'] ?: null,
                      $d['contact_number'] ?: null, $program, max(1, min(4, (int)($d['year_level'] ?: 1))),
                      $sec, $d['org_position'] ?: 'Member', 'Active']);
        $st->rowCount() === 1 ? $added++ : $updated++;
    }
    log_activity('Imported student masterlist', 'Students', 0, "$added added, $updated updated");
    flash('success', "Import complete: $added student(s) added, $updated updated.");
    redirect(u('students/index.php'));
}

 $importPreview = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'import_preview' && $canManage) {
    verify_csrf();
    $f = $_FILES['masterlist'] ?? null;
    if (!$f || $f['error'] !== UPLOAD_ERR_OK) {
        flash('danger', 'Please choose a CSV file to upload.');
    } elseif (strtolower(pathinfo($f['name'], PATHINFO_EXTENSION)) !== 'csv') {
        flash('danger', 'Only .csv files are accepted.');
    } else {
        $parsed = parse_masterlist($f['tmp_name']);
        if (!$parsed) {
            flash('danger', 'The file appears to be empty or has no data rows.');
        } else {
            $_SESSION['import_rows'] = $parsed;
            $importPreview = $parsed;
        }
    }
    if ($importPreview === null) redirect(u('students/index.php?import=1'));
}

 $q = trim($_GET['q'] ?? ''); $program = $_GET['program'] ?? ''; $year = (int)($_GET['year'] ?? 0); $status = $_GET['status'] ?? '';
 $section = is_string($_GET['section'] ?? null) ? strtoupper(trim($_GET['section'])) : '';
if (strlen($section) > 10) $section = '';
 $sectionChoices = array_values(array_unique(array_merge(STUDENT_SECTIONS, array_map('strtoupper', array_column(rows("SELECT DISTINCT section AS s FROM students WHERE section IS NOT NULL AND section <> ''"), 's')))));
sort($sectionChoices, SORT_NATURAL);
 $w = []; $p = [];
if ($q !== '') { $like = "%$q%"; $w[] = '(s.student_id LIKE ? OR s.first_name LIKE ? OR s.last_name LIKE ? OR s.email LIKE ?)'; array_push($p, $like, $like, $like, $like); }
if ($program !== '') { $w[] = 's.program = ?'; $p[] = $program; }
if ($year) { $w[] = 's.year_level = ?'; $p[] = $year; }
if ($section !== '') { $w[] = 's.section = ?'; $p[] = $section; }
if ($status) { $w[] = 's.status = ?'; $p[] = $status; }
 $where = $w ? 'WHERE ' . implode(' AND ', $w) : '';

 $sortMap = ['id' => 's.student_id', 'name' => 's.last_name', 'program' => 's.program', 'year' => 's.year_level', 'reg' => 's.date_registered'];
 $sort = $sortMap[$_GET['sort'] ?? 'name'] ?? 's.last_name';
 $dir  = strtolower($_GET['dir'] ?? 'asc') === 'desc' ? 'DESC' : 'ASC';

if (($_GET['export'] ?? '') === 'csv') {
       $all = rows("SELECT s.* FROM students s $where ORDER BY $sort $dir", $p);
    if (($_GET['format'] ?? '') === 'pdf') {
        export_csv('students_' . date('Ymd_His') . '.csv',
            ['Student ID', 'Name', 'Email', 'Program', 'Year', 'Section', 'Position', 'Status'],
            array_map(fn($r) => [$r['student_id'], trim($r['last_name'] . ', ' . $r['first_name'] . ' ' . ($r['middle_name'] ?? '')),
                $r['email'] ?? '', $r['program'], $r['year_level'], $r['section'], $r['org_position'], $r['status']], $all));
    }
    log_activity('Exported students', 'Students', 0, count($all) . ' record(s)');
    $safe = fn($v) => preg_match('/^[=@\t\r]|^[+\-][^0-9\s.]/', (string)$v) ? "'" . $v : (string)$v;
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="students_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Student ID', 'First Name', 'Middle Name', 'Last Name', 'Email', 'Contact Number', 'Program', 'Year Level', 'Section', 'Org Position', 'Status']);
    foreach ($all as $r) {
        fputcsv($out, array_map($safe, [$r['student_id'], $r['first_name'], $r['middle_name'] ?? '', $r['last_name'], $r['email'] ?? '', $r['contact_number'] ?? '', $r['program'], $r['year_level'], $r['section'], $r['org_position'], $r['status']]));
    }
    fclose($out);
    exit;
}

 $per = 10;
 $total = (int)scalar("SELECT COUNT(*) FROM students s $where", $p);
 $list  = rows("SELECT s.* FROM students s $where ORDER BY $sort $dir LIMIT $per OFFSET " . page_offset($per), $p);
 $programs = array_map(fn($c) => ['program' => $c], programs_list());
 $qs = http_build_query(array_filter(['q'=>$q,'program'=>$program,'year'=>$year,'section'=>$section,'status'=>$status]));
 $page_title = 'Student Directory';
require_once __DIR__ . '/../../src/header.php';
?>

<?php if ($importPreview !== null): ?>
<?php
 $adds = array_filter($importPreview, fn($r) => $r['action'] === 'add');
 $updates = array_filter($importPreview, fn($r) => $r['action'] === 'update');
 $skips = array_filter($importPreview, fn($r) => $r['action'] === 'skip');
 $commitRows = array_merge($adds, $updates);
?>
<div class="card section-card mb-3">
  <div class="card-header"><i class="bi bi-eye me-2 text-orange"></i><strong>Import Preview — review before committing</strong></div>
  <div class="card-body">
    <div class="row g-2 mb-3">
      <div class="col-4"><div class="p-2 rounded summary-box text-center"><div class="xsmall text-muted">TO ADD</div><div class="fw-bold text-success"><?= count($adds) ?></div></div></div>
      <div class="col-4"><div class="p-2 rounded summary-box text-center"><div class="xsmall text-muted">TO UPDATE</div><div class="fw-bold text-navy"><?= count($updates) ?></div></div></div>
      <div class="col-4"><div class="p-2 rounded summary-box text-center"><div class="xsmall text-muted">SKIPPED</div><div class="fw-bold text-danger"><?= count($skips) ?></div></div></div>
    </div>
    <div class="table-responsive" style="max-height:340px;overflow-y:auto;">
      <table class="table table-sm table-hover align-middle mb-0">
        <thead><tr><th>Line</th><th>Student ID</th><th>Name</th><th>Program</th><th>Result</th><th>Reason</th></tr></thead>
        <tbody>
        <?php foreach ($importPreview as $r): ?>
          <tr class="<?= $r['action'] === 'skip' ? 'table-danger' : ($r['action'] === 'add' ? 'table-success' : '') ?>">
            <td class="xsmall text-muted"><?= (int)$r['line'] ?></td>
            <td class="small fw-semibold"><?= e($r['sid'] ?: '—') ?></td>
            <td class="small"><?= e(trim(($r['data']['first_name'] ?? '') . ' ' . ($r['data']['last_name'] ?? '')) ?: '—') ?></td>
            <td class="small"><?= e(strtoupper(trim((string)($r['data']['program'] ?? $r['data']['course'] ?? ''))) ?: '—') ?></td>
            <td class="small fw-semibold"><?= strtoupper($r['action']) ?></td>
            <td class="small text-muted"><?= e($r['reason'] ?: ($r['action'] === 'add' ? 'New student' : ($r['action'] === 'update' ? 'Existing ID — fields updated' : ''))) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <form method="post" class="d-flex gap-2 justify-content-end mt-3">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="import_commit">
      <input type="hidden" name="payload" value="<?= e(json_encode(array_map(fn($r) => $r['data'], $commitRows))) ?>">
      <a class="btn btn-light btn-sm" href="<?= u('students/index.php?import=1') ?>">Cancel</a>
      <button class="btn btn-orange btn-sm" <?= $commitRows ? '' : 'disabled' ?>>
        <i class="bi bi-check-lg"></i> Import <?= count($commitRows) ?> row(s)
      </button>
    </form>
  </div>
</div>
<?php endif; ?>

<div class="card section-card mb-3 no-print">
  <div class="card-body">
    <form class="row g-2 align-items-end" method="get">
      <div class="col-12 col-md-4 col-lg-3">
        <label class="form-label small fw-semibold">Search</label>
        <input type="text" name="q" class="form-control form-control-sm" placeholder="Student ID, name, or email" value="<?= e($q) ?>">
      </div>
      <div class="col-6 col-md-2"><label class="form-label small fw-semibold">Program</label>
        <select name="program" class="form-select form-select-sm"><option value="">All</option>
          <?php foreach ($programs as $c): ?><option value="<?= e($c['program']) ?>" <?= $program === $c['program'] ? 'selected' : '' ?>><?= e($c['program']) ?></option><?php endforeach; ?>
        </select></div>
      <div class="col-6 col-md-2 col-lg-1"><label class="form-label small fw-semibold">Year</label>
        <select name="year" class="form-select form-select-sm"><option value="">All</option>
          <?php for ($y = 1; $y <= 4; $y++): ?><option value="<?= $y ?>" <?= $year === $y ? 'selected' : '' ?>><?= $y ?></option><?php endfor; ?>
        </select></div>
      <div class="col-6 col-md-2 col-lg-1"><label class="form-label small fw-semibold">Section</label>
        <select name="section" class="form-select form-select-sm"><option value="">All</option>
         <?php foreach ($sectionChoices as $sc): ?><option value="<?= e($sc) ?>" <?= $section === $sc ? 'selected' : '' ?>><?= e($sc) ?></option><?php endforeach; ?>
        </select></div>
      <div class="col-6 col-md-2"><label class="form-label small fw-semibold">Status</label>
        <select name="status" class="form-select form-select-sm"><option value="">All</option>
          <?php foreach (['Active','Inactive','Archived'] as $st): ?><option <?= $status === $st ? 'selected' : '' ?>><?= $st ?></option><?php endforeach; ?>
        </select></div>
      <div class="col-12 col-lg-3 d-flex gap-2">
        <button class="btn btn-orange btn-sm flex-fill"><i class="bi bi-search"></i> Filter</button>
        <a class="btn btn-outline-navy btn-sm" href="<?= u('students/index.php') ?>" title="Reset filters" aria-label="Reset filters"><i class="bi bi-x-lg"></i></a>
      </div>
    </form>
  </div>
</div>

<div class="card section-card">
  <div class="card-header d-flex flex-wrap align-items-center gap-2">
    <i class="bi bi-mortarboard me-1 text-orange"></i><strong>Students</strong>
    <span class="text-muted small"><?= $total ?> record(s)</span>
    <div class="ms-auto tool-group">
      <?= tool_link(u('students/index.php?' . $qs . ($qs ? '&' : '') . 'export=csv')) ?>
      <?php if ($canManage): ?>
      <button class="btn btn-sm btn-outline-navy btn-tool" data-bs-toggle="modal" data-bs-target="#importModal"><i class="bi bi-upload"></i><span>Import</span></button>
      <a class="btn btn-sm btn-orange" href="<?= u('students/add.php') ?>"><i class="bi bi-plus-lg"></i> Add Student</a>
      <?php endif; ?>
    </div>
  </div>
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0 rt-scroll">
      <thead><tr>
        <th><a class="sort-link" href="?<?= e(http_build_query($keep = array_filter(['q'=>$q,'program'=>$program,'year'=>$year,'section'=>$section,'status'=>$status]) + ['sort'=>'id','dir'=>$dir==='ASC'&&($_GET['sort']??'')==='id'?'desc':'asc'])) ?>">Student ID</a></th>
        <th><a class="sort-link" href="?<?= e(http_build_query($keep + ['sort'=>'name','dir'=>$dir==='ASC'&&($_GET['sort']??'')==='name'?'desc':'asc'])) ?>">Name</a></th>
        <th><a class="sort-link" href="?<?= e(http_build_query($keep + ['sort'=>'program','dir'=>$dir==='ASC'&&($_GET['sort']??'')==='program'?'desc':'asc'])) ?>">Program</a></th>
        <th>Year &amp; Section</th><th>Position</th><th>Status</th><th class="text-end no-print">Actions</th>
      </tr></thead>
      <tbody>
      <?php if (!$list): ?><tr><td colspan="7" class="text-center text-muted small py-4">No students found.</td></tr><?php endif; ?>
      <?php foreach ($list as $s): ?>
        <tr>
          <td class="fw-semibold text-navy small"><?= e($s['student_id']) ?></td>
          <td class="small"><?= e(student_label($s)) ?><div class="text-muted xsmall"><?= e($s['email'] ?: '') ?></div></td>
          <td class="small"><?= e($s['program']) ?></td>
          <td class="small"><?= (int)$s['year_level'] . e($s['section']) ?></td>
          <td class="small"><?= e($s['org_position']) ?></td>
          <td><?= badge($s['status']) ?></td>
          <td class="text-end no-print">
            <div class="dropdown">
              <button class="btn btn-sm btn-light border" data-bs-toggle="dropdown"><i class="bi bi-three-dots-vertical"></i></button>
              <div class="dropdown-menu dropdown-menu-end">
                <a class="dropdown-item" href="<?= u('students/view.php?id=' . $s['id']) ?>"><i class="bi bi-eye me-2"></i>View</a>
                <?php if ($canManage): ?>
                <a class="dropdown-item" href="<?= u('students/edit.php?id=' . $s['id']) ?>"><i class="bi bi-pencil me-2"></i>Edit</a>
                <form method="post" data-confirm="Change the status of <?= e($s['student_id']) ?>?">
                  <?= csrf_field() ?><input type="hidden" name="id" value="<?= $s['id'] ?>">
                  <input type="hidden" name="to" value="<?= $s['status'] === 'Archived' ? 'Active' : 'Archived' ?>">
                  <input type="hidden" name="action" value="archive">
                  <button class="dropdown-item"><i class="bi bi-archive me-2"></i><?= $s['status'] === 'Archived' ? 'Restore' : 'Archive' ?></button>
                </form>
                <?php endif; ?>
              </div>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <div class="card-footer d-flex justify-content-between align-items-center bg-white">
    <span class="small text-muted">Page <?= page_num() ?> of <?= max(1, (int)ceil($total / $per)) ?></span>
    <?= pagination($total, $per, page_num(), array_filter(['q'=>$q,'program'=>$program,'year'=>$year,'section'=>$section,'status'=>$status,'sort'=>($_GET['sort']??''),'dir'=>($_GET['dir']??'')])) ?>
  </div>
</div>

<style>
.imp-content { border: 0; border-radius: 16px; overflow: hidden; background: #fff; box-shadow: 0 28px 70px rgba(11, 31, 58, .4); }
.imp-head { display: grid; grid-template-columns: 44px minmax(0, 1fr) 36px; align-items: center; column-gap: 14px; padding: 18px 18px 18px 22px; background: #0B1F3A; border-bottom: 3px solid #F5821F; }
.imp-head-icon { display: flex; align-items: center; justify-content: center; width: 44px; height: 44px; border-radius: 12px; background: rgba(245, 130, 31, .16); }
.imp-head-icon .bi { font-size: 1.3rem; color: #F5821F !important; }
.imp-title { margin: 0; font-size: 1.05rem; font-weight: 700; line-height: 1.2; color: #fff; }
.imp-sub { margin: 3px 0 0; font-size: .78rem; line-height: 1.3; color: #a9b6c9; }
.imp-close {
  appearance: none; -webkit-appearance: none; box-sizing: border-box; margin: 0; padding: 0; border: 0; font: inherit; display: inline-flex; align-items: center; justify-content: center;
  width: 36px; height: 36px; border-radius: 10px; background: rgba(255, 255, 255, .1);
  cursor: pointer; transition: background-color .15s ease;
}
.imp-close .bi { font-size: .95rem; color: #fff !important; }
.imp-close:hover { background: rgba(255, 255, 255, .22); }
.imp-close:focus-visible { outline: 2px solid #F5821F; outline-offset: 2px; }
.imp-body { padding: 22px; }
.imp-foot { display: flex; justify-content: flex-end; gap: .5rem; padding: 14px 22px; background: #f8f9fb; border-top: 1px solid #e4e8ee; }
.imp-note { display: flex; align-items: flex-start; gap: .65rem; margin-bottom: 1.25rem; padding: .75rem .9rem; border-radius: 10px; background: #f1f5fb; font-size: .82rem; line-height: 1.4; color: #3a4a63; }
.imp-note .bi { margin-top: 1px; color: #0B1F3A; }
.imp-row { display: flex; align-items: center; gap: .5rem; margin-bottom: .6rem; }
.imp-label { font-size: .85rem; font-weight: 600; color: #0B1F3A; }
.imp-link { display: inline-flex; align-items: center; gap: .35rem; margin-left: auto; padding: .25rem .65rem; border: 1px solid #cfd6e0; border-radius: 8px; background: #fff; font-size: .78rem; font-weight: 600; color: #0B1F3A; text-decoration: none; transition: border-color .15s ease; }
.imp-link:hover { border-color: #F5821F; color: #0B1F3A; }
.imp-link .bi { color: #F5821F; }
.imp-cols { display: flex; flex-wrap: wrap; gap: .4rem; margin: 0 0 .5rem; padding: 0; list-style: none; }
.imp-col { display: inline-flex; align-items: center; gap: .35rem; padding: .2rem .6rem; border: 1px solid #e4e8ee; border-radius: 999px; background: #f4f6f9; font-size: .75rem; color: #1b2a41; }
.imp-col.req { border-color: #f7d3ad; background: #fff4e9; color: #8a4a0b; }
.imp-col.req::before { content: ""; width: 6px; height: 6px; border-radius: 50%; background: #F5821F; }
.imp-drop {
  position: relative; display: flex; flex-direction: column; align-items: center; gap: .2rem;
  margin: 0; padding: 1.5rem 1rem; text-align: center; cursor: pointer;
  border: 2px dashed #cfd6e0; border-radius: 12px; background: #fafbfd;
  transition: border-color .15s ease, background-color .15s ease;
}
.imp-drop .bi { font-size: 1.8rem; color: #F5821F; }
.imp-drop:hover, .imp-drop.is-over { border-color: #F5821F; background: #fff8f1; }
.imp-drop.has-file { border-style: solid; border-color: #F5821F; background: #fff8f1; }
.imp-drop:focus-within { outline: 2px solid #F5821F; outline-offset: 2px; }
.imp-input { position: absolute; width: 1px; height: 1px; opacity: 0; overflow: hidden; }
@media (prefers-reduced-motion: reduce) { .imp-close, .imp-link, .imp-drop { transition: none; } }
</style>

<div class="modal fade" id="importModal" tabindex="-1" aria-labelledby="importModalTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content imp-content">
      <form method="post" enctype="multipart/form-data" id="importForm">
        <?= csrf_field() ?><input type="hidden" name="action" value="import_preview">
        <div class="imp-head">
          <span class="imp-head-icon"><i class="bi bi-file-earmark-spreadsheet"></i></span>
          <div>
            <h6 class="imp-title" id="importModalTitle">Import Student Masterlist</h6>
            <p class="imp-sub">Upload a CSV file and review it before saving</p>
          </div>
          <button type="button" class="imp-close" data-bs-dismiss="modal" aria-label="Close"><i class="bi bi-x-lg"></i></button>
        </div>
        <div class="imp-body">
          <div class="imp-note"><i class="bi bi-shield-check"></i><span>Nothing is saved yet. You will see a full preview of the rows to add, update and skip before anything is committed.</span></div>
          <div class="imp-row">
            <span class="imp-label">Expected columns</span>
            <a class="imp-link" download="students_template.csv" href="data:text/csv;charset=utf-8,<?= rawurlencode("Student ID,First Name,Middle Name,Last Name,Email,Contact Number,Program,Year Level,Section,Org Position\r\n") ?>"><i class="bi bi-download"></i>Download template</a>
          </div>
          <ul class="imp-cols">
            <?php foreach ([['Student ID', 1], ['First Name', 1], ['Middle Name', 0], ['Last Name', 1], ['Email', 0], ['Contact Number', 0], ['Program', 0], ['Year Level', 0], ['Section', 0], ['Org Position', 0]] as [$col, $req]): ?>
            <li class="imp-col<?= $req ? ' req' : '' ?>"><?= e($col) ?></li>
            <?php endforeach; ?>
          </ul>
          <p class="small text-muted mb-3">Columns with an orange dot are required.</p>
          <label class="imp-drop" id="impDrop" for="masterlistFile">
            <i class="bi bi-cloud-arrow-up"></i>
            <span class="fw-semibold small text-navy" id="impName">Choose a CSV file or drop it here</span>
            <span class="small text-muted" id="impHint">Only .csv files are accepted</span>
            <input type="file" name="masterlist" id="masterlistFile" class="imp-input" accept=".csv,text/csv" required>
          </label>
          <div class="small text-danger mt-2 d-none" id="impError" role="alert"></div>
        </div>
        <div class="imp-foot">
          <button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="btn btn-orange btn-sm" id="impSubmit" disabled><i class="bi bi-eye me-1"></i>Preview Import</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
(function () {
  var modal = document.getElementById('importModal');
  if (!modal) return;
  var form = document.getElementById('importForm'),
      input = document.getElementById('masterlistFile'),
      drop = document.getElementById('impDrop'),
      nameEl = document.getElementById('impName'),
      hintEl = document.getElementById('impHint'),
      errEl = document.getElementById('impError'),
      submit = document.getElementById('impSubmit'),
      defName = nameEl.textContent,
      defHint = hintEl.textContent;

  function size(b) {
    if (b < 1024) return b + ' B';
    if (b < 1048576) return (b / 1024).toFixed(1) + ' KB';
    return (b / 1048576).toFixed(1) + ' MB';
  }
  function reset() {
    input.value = '';
    drop.classList.remove('has-file', 'is-over');
    nameEl.textContent = defName;
    hintEl.textContent = defHint;
    errEl.classList.add('d-none');
    submit.disabled = true;
  }
  function pick(file) {
    if (!file) { reset(); return; }
    if (!/\.csv$/i.test(file.name)) {
      reset();
      errEl.textContent = 'Only .csv files are accepted.';
      errEl.classList.remove('d-none');
      return;
    }
    errEl.classList.add('d-none');
    nameEl.textContent = file.name;
    hintEl.textContent = size(file.size) + ' · click to change';
    drop.classList.add('has-file');
    submit.disabled = false;
  }

  input.addEventListener('change', function () { pick(input.files[0]); });
  ['dragenter', 'dragover'].forEach(function (ev) {
    drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.add('is-over'); });
  });
  drop.addEventListener('dragleave', function () { drop.classList.remove('is-over'); });
  drop.addEventListener('drop', function (e) {
    e.preventDefault();
    drop.classList.remove('is-over');
    var f = e.dataTransfer && e.dataTransfer.files[0];
    if (f && /\.csv$/i.test(f.name)) input.files = e.dataTransfer.files;
    pick(f);
  });
  form.addEventListener('submit', function () {
    submit.disabled = true;
    submit.innerHTML = '<span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>Reading file';
  });
  modal.addEventListener('hidden.bs.modal', reset);
  reset();
})();
</script>
<?php require_once __DIR__ . '/../../src/footer.php'; ?>