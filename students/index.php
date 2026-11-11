<?php
require_once __DIR__ . '/../includes/auth.php';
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
            $course = strtoupper(trim((string)($d['course'] ?? '')));
            if ($course !== '' && !in_array($course, courses_list(), true)) $entry['reason'] = 'Unrecognized course "' . $course . '"';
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
        $course = strtoupper(trim((string)($d['course'] ?? '')));
        if (!in_array($course, courses_list(), true)) $course = 'BSIT';
        $sec = strtoupper(trim((string)($d['section'] ?? '')));
        if (!in_array($sec, STUDENT_SECTIONS, true)) $sec = 'A';
        $st = db()->prepare('INSERT INTO students (student_id, first_name, middle_name, last_name, email, contact_number, course, year_level, section, org_position, status, date_registered)
                             VALUES (?,?,?,?,?,?,?,?,?,?,?,CURDATE())
                             ON DUPLICATE KEY UPDATE first_name=VALUES(first_name), middle_name=VALUES(middle_name), last_name=VALUES(last_name),
                               email=VALUES(email), contact_number=VALUES(contact_number), course=VALUES(course), year_level=VALUES(year_level),
                               section=VALUES(section), org_position=VALUES(org_position)');
        $st->execute([trim((string)$d['student_id']), $d['first_name'], $d['middle_name'] ?: null, $d['last_name'], $d['email'] ?: null,
                      $d['contact_number'] ?: null, $course, max(1, min(4, (int)($d['year_level'] ?: 1))),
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

 $q = trim($_GET['q'] ?? ''); $course = $_GET['course'] ?? ''; $year = (int)($_GET['year'] ?? 0); $status = $_GET['status'] ?? '';
 $section = is_string($_GET['section'] ?? null) ? strtoupper(trim($_GET['section'])) : '';
if (!in_array($section, STUDENT_SECTIONS, true)) $section = '';
 $w = []; $p = [];
if ($q !== '') { $like = "%$q%"; $w[] = '(s.student_id LIKE ? OR s.first_name LIKE ? OR s.last_name LIKE ? OR s.email LIKE ?)'; array_push($p, $like, $like, $like, $like); }
if ($course !== '') { $w[] = 's.course = ?'; $p[] = $course; }
if ($year) { $w[] = 's.year_level = ?'; $p[] = $year; }
if ($section !== '') { $w[] = 's.section = ?'; $p[] = $section; }
if ($status) { $w[] = 's.status = ?'; $p[] = $status; }
 $where = $w ? 'WHERE ' . implode(' AND ', $w) : '';

 $sortMap = ['id' => 's.student_id', 'name' => 's.last_name', 'course' => 's.course', 'year' => 's.year_level', 'reg' => 's.date_registered'];
 $sort = $sortMap[$_GET['sort'] ?? 'name'] ?? 's.last_name';
 $dir  = strtolower($_GET['dir'] ?? 'asc') === 'desc' ? 'DESC' : 'ASC';

 $per = 10;
 $total = (int)scalar("SELECT COUNT(*) FROM students s $where", $p);
 $list  = rows("SELECT s.* FROM students s $where ORDER BY $sort $dir LIMIT $per OFFSET " . page_offset($per), $p);
 $courses = array_map(fn($c) => ['course' => $c], courses_list());
 $qs = http_build_query(array_filter(['q'=>$q,'course'=>$course,'year'=>$year,'section'=>$section,'status'=>$status]));
 $page_title = 'Student Directory';
require_once __DIR__ . '/../includes/header.php';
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
        <thead><tr><th>Line</th><th>Student ID</th><th>Name</th><th>Course</th><th>Result</th><th>Reason</th></tr></thead>
        <tbody>
        <?php foreach ($importPreview as $r): ?>
          <tr class="<?= $r['action'] === 'skip' ? 'table-danger' : ($r['action'] === 'add' ? 'table-success' : '') ?>">
            <td class="xsmall text-muted"><?= (int)$r['line'] ?></td>
            <td class="small fw-semibold"><?= e($r['sid'] ?: '—') ?></td>
            <td class="small"><?= e(trim(($r['data']['first_name'] ?? '') . ' ' . ($r['data']['last_name'] ?? '')) ?: '—') ?></td>
            <td class="small"><?= e(strtoupper(trim((string)($r['data']['course'] ?? ''))) ?: '—') ?></td>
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

<div class="card section-card mb-3">
  <div class="card-body">
    <form class="row g-2 align-items-end" method="get">
      <div class="col-12 col-md-4 col-lg-3">
        <label class="form-label small fw-semibold">Search</label>
        <input type="text" name="q" class="form-control form-control-sm" placeholder="Student ID, name, or email" value="<?= e($q) ?>">
      </div>
      <div class="col-6 col-md-2"><label class="form-label small fw-semibold">Course</label>
        <select name="course" class="form-select form-select-sm"><option value="">All</option>
          <?php foreach ($courses as $c): ?><option value="<?= e($c['course']) ?>" <?= $course === $c['course'] ? 'selected' : '' ?>><?= e($c['course']) ?></option><?php endforeach; ?>
        </select></div>
      <div class="col-6 col-md-2 col-lg-1"><label class="form-label small fw-semibold">Year</label>
        <select name="year" class="form-select form-select-sm"><option value="">All</option>
          <?php for ($y = 1; $y <= 4; $y++): ?><option value="<?= $y ?>" <?= $year === $y ? 'selected' : '' ?>><?= $y ?></option><?php endfor; ?>
        </select></div>
      <div class="col-6 col-md-2 col-lg-1"><label class="form-label small fw-semibold">Section</label>
        <select name="section" class="form-select form-select-sm"><option value="">All</option>
          <?php foreach (STUDENT_SECTIONS as $sc): ?><option value="<?= $sc ?>" <?= $section === $sc ? 'selected' : '' ?>><?= $sc ?></option><?php endforeach; ?>
        </select></div>
      <div class="col-6 col-md-2"><label class="form-label small fw-semibold">Status</label>
        <select name="status" class="form-select form-select-sm"><option value="">All</option>
          <?php foreach (['Active','Inactive','Archived'] as $st): ?><option <?= $status === $st ? 'selected' : '' ?>><?= $st ?></option><?php endforeach; ?>
        </select></div>
      <div class="col-12 col-lg-3 d-flex gap-2">
        <button class="btn btn-orange btn-sm flex-fill"><i class="bi bi-search"></i> Filter</button>
        <a class="btn btn-outline-navy btn-sm" href="<?= u('students/index.php') ?>" title="Reset"><i class="bi bi-x-lg"></i></a>
      </div>
    </form>
  </div>
</div>

<div class="card section-card">
  <div class="card-header d-flex flex-wrap align-items-center gap-2">
    <i class="bi bi-mortarboard me-1 text-orange"></i><strong>Students</strong>
    <span class="text-muted small"><?= $total ?> record(s)</span>
    <div class="ms-auto d-flex gap-2 flex-wrap">
      <a class="btn btn-sm btn-outline-navy" href="<?= u('students/index.php?' . $qs . ($qs ? '&' : '') . 'export=csv') ?>"><i class="bi bi-download"></i> Export CSV</a>
      <?php if ($canManage): ?>
      <button class="btn btn-sm btn-outline-navy" data-bs-toggle="modal" data-bs-target="#importModal"><i class="bi bi-upload"></i> Import</button>
      <a class="btn btn-sm btn-orange" href="<?= u('students/add.php') ?>"><i class="bi bi-plus-lg"></i> Add Student</a>
      <?php endif; ?>
    </div>
  </div>
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0">
      <thead><tr>
        <th><a class="sort-link" href="?<?= e(http_build_query($keep = array_filter(['q'=>$q,'course'=>$course,'year'=>$year,'section'=>$section,'status'=>$status]) + ['sort'=>'id','dir'=>$dir==='ASC'&&($_GET['sort']??'')==='id'?'desc':'asc'])) ?>">Student ID</a></th>
        <th><a class="sort-link" href="?<?= e(http_build_query($keep + ['sort'=>'name','dir'=>$dir==='ASC'&&($_GET['sort']??'')==='name'?'desc':'asc'])) ?>">Name</a></th>
        <th><a class="sort-link" href="?<?= e(http_build_query($keep + ['sort'=>'course','dir'=>$dir==='ASC'&&($_GET['sort']??'')==='course'?'desc':'asc'])) ?>">Course</a></th>
        <th>Year &amp; Section</th><th>Position</th><th>Status</th><th class="text-end">Actions</th>
      </tr></thead>
      <tbody>
      <?php if (!$list): ?><tr><td colspan="7" class="text-center text-muted small py-4">No students found.</td></tr><?php endif; ?>
      <?php foreach ($list as $s): ?>
        <tr>
          <td class="fw-semibold text-navy small"><?= e($s['student_id']) ?></td>
          <td class="small"><?= e(student_label($s)) ?><div class="text-muted xsmall"><?= e($s['email'] ?: '') ?></div></td>
          <td class="small"><?= e($s['course']) ?></td>
          <td class="small"><?= (int)$s['year_level'] . e($s['section']) ?></td>
          <td class="small"><?= e($s['org_position']) ?></td>
          <td><?= badge($s['status']) ?></td>
          <td class="text-end">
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
    <?= pagination($total, $per, page_num(), array_filter(['q'=>$q,'course'=>$course,'year'=>$year,'section'=>$section,'status'=>$status,'sort'=>($_GET['sort']??''),'dir'=>($_GET['dir']??'')])) ?>
  </div>
</div>

<div class="modal fade" id="importModal" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <form method="post" enctype="multipart/form-data">
        <?= csrf_field() ?><input type="hidden" name="action" value="import_preview">
        <div class="modal-header"><h6 class="modal-title"><i class="bi bi-upload me-2 text-orange"></i>Import Student Masterlist</h6>
          <button class="btn-close" data-bs-dismiss="modal"></button></div>
        <div class="modal-body small">
          <p class="text-muted">Upload a CSV file — nothing is saved yet. You will see a full preview (rows to add, update, and skip) before anything is committed.</p>
          <p class="mb-2 fw-semibold">Expected columns:</p>
          <code class="d-block small p-2 bg-light rounded">Student ID, First Name, Middle Name, Last Name, Email, Contact Number, Course, Year Level, Section, Org Position</code>
          <input type="file" name="masterlist" accept=".csv,text/csv" class="form-control mt-3" required>
        </div>
        <div class="modal-footer">
          <button class="btn btn-light btn-sm" data-bs-dismiss="modal">Cancel</button>
          <button class="btn btn-orange btn-sm"><i class="bi bi-eye"></i> Preview Import</button>
        </div>
      </form>
    </div>
  </div>
</div>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>