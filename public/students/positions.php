<?php
require_once __DIR__ . '/../../src/auth.php';
require_permission('students.manage');

 $OFFICER_TITLES = ['President', 'Vice President', 'Secretary', 'Treasurer', 'Auditor',
                   'Public Information Officer', 'Business Manager', 'Representative'];

 $ayList = array_column(rows('SELECT DISTINCT academic_year FROM org_positions ORDER BY academic_year DESC'), 'academic_year');
 $ay = trim($_GET['ay'] ?? '') ?: current_ay();
if (!in_array($ay, $ayList, true)) { $ayList[] = $ay; rsort($ayList); }
 $sem = in_array($_GET['sem'] ?? '', ['1st Semester', '2nd Semester'], true) ? $_GET['sem'] : current_semester();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'appoint') {
        $sid = (int)$_POST['student_id'];
        $title = in_array($_POST['position_title'] ?? '', array_merge($OFFICER_TITLES, ['Member']), true) ? $_POST['position_title'] : 'Member';
        $pAy = trim($_POST['academic_year'] ?? '') ?: current_ay();
        $pSem = in_array($_POST['semester'] ?? '', ['1st Semester', '2nd Semester'], true) ? $_POST['semester'] : current_semester();
        $stu = row("SELECT * FROM students WHERE id = ? AND status = 'Active'", [$sid]);
        if (!$stu) {
            flash('danger', 'Please select an active student.');
        } else {
            db()->prepare("UPDATE org_positions SET is_current = 0, ended_on = CURDATE() WHERE student_id = ? AND is_current = 1")->execute([$sid]);
            db()->prepare("INSERT INTO org_positions (student_id, position_title, academic_year, semester, is_current, appointed_by, started_on, remarks)
                           VALUES (?,?,?,?,1,?,CURDATE(),?)")
               ->execute([$sid, $title, $pAy, $pSem, $_SESSION['user_id'], trim($_POST['remarks'] ?? '') ?: null]);

            if ($title === 'President') {
                db()->prepare('UPDATE users SET student_id = ? WHERE username = ?', [$sid, 'admin'])->execute([$sid]);
            } elseif ($title === 'Treasurer') {
                db()->prepare('UPDATE users SET student_id = ? WHERE username = ?', [$sid, 'finance'])->execute([$sid]);
            } elseif ($title === 'Secretary') {
                db()->prepare('UPDATE users SET student_id = ? WHERE username = ?', [$sid, 'compliance'])->execute([$sid]);
            } elseif ($title === 'Auditor') {
                db()->prepare('UPDATE users SET student_id = ? WHERE username = ?', [$sid, 'audit'])->execute([$sid]);
            }

            refresh_student_position($sid);
            log_activity('Appointed position', 'Students', $sid, $stu['student_id'] . ' — ' . $title . ' (' . $pSem . ', AY ' . $pAy . ')');
            notify(null, $sid, 'Position updated', 'You are now ' . $title . ' of ' . setting('org_name') . ' for ' . $pSem . ', AY ' . $pAy . '.', 'bi-award', 'students/view.php?id=' . $sid);
            flash('success', e($stu['first_name'] . ' ' . $stu['last_name']) . ' appointed as ' . e($title) . '.');
        }
    }

    if ($action === 'end_term') {
        $pos = row('SELECT p.*, s.student_id sidno, s.first_name, s.last_name FROM org_positions p JOIN students s ON s.id = p.student_id WHERE p.id = ? AND p.is_current = 1', [(int)$_POST['position_id']]);
        if ($pos) {
            db()->prepare('UPDATE org_positions SET is_current = 0, ended_on = CURDATE() WHERE id = ?')->execute([$pos['id']]);
            db()->prepare("INSERT INTO org_positions (student_id, position_title, academic_year, semester, is_current, appointed_by, started_on, remarks)
                           VALUES (?,?,?,? ,1,?,CURDATE(),'Term ended — reverted to Member')")
               ->execute([$pos['student_id'], 'Member', $pos['academic_year'], $pos['semester'], $_SESSION['user_id']]);
            refresh_student_position((int)$pos['student_id']);
            log_activity('Ended officer term', 'Students', (int)$pos['student_id'], $pos['sidno'] . ' — ' . $pos['position_title'] . ' term ended');
            flash('success', 'Term ended — ' . e($pos['first_name'] . ' ' . $pos['last_name']) . ' reverted to Member.');
        }
    }
    redirect(u('students/positions.php?ay=' . urlencode($ay) . '&sem=' . urlencode($sem)));
}

 $currentRoster = rows("SELECT s.id, s.student_id, s.first_name, s.last_name, s.course, s.year_level, s.section,
                              p.position_title, p.started_on, p.id pos_id, u.username apptBy
                       FROM students s
                       JOIN org_positions p ON p.student_id = s.id AND p.is_current = 1
                       LEFT JOIN users u ON u.id = p.appointed_by
                       WHERE s.status = 'Active' AND p.position_title <> 'Member'
                       ORDER BY FIELD(p.position_title, 'President','Vice President','Secretary','Treasurer','Auditor','Public Information Officer','Business Manager','Representative','Member'), s.last_name");

 $history = rows("SELECT p.*, s.student_id sidno, s.first_name, s.last_name, u.username apptBy
                 FROM org_positions p JOIN students s ON s.id = p.student_id
                 LEFT JOIN users u ON u.id = p.appointed_by
                 WHERE p.academic_year = ?
                 ORDER BY p.started_on DESC, p.id DESC LIMIT 100", [$ay]);

 $students = rows("SELECT id, student_id, first_name, last_name FROM students WHERE status = 'Active' ORDER BY last_name, first_name");
 $page_title = 'Organization Positions';
require_once __DIR__ . '/../../src/header.php';
?>

<div class="card section-card mb-3"><div class="card-body py-2">
  <form class="row g-2 align-items-end" method="get">
    <div class="col-6 col-md-3"><label class="form-label small fw-semibold mb-1">Academic Year</label>
      <select name="ay" class="form-select form-select-sm" onchange="this.form.submit()">
        <?php foreach ($ayList as $a): ?><option value="<?= e($a) ?>" <?= $ay === $a ? 'selected' : '' ?>><?= e($a) ?></option><?php endforeach; ?>
      </select></div>
    <div class="col-6 col-md-3"><label class="form-label small fw-semibold mb-1">Semester</label>
      <select name="sem" class="form-select form-select-sm" onchange="this.form.submit()">
        <option <?= $sem === '1st Semester' ? 'selected' : '' ?>>1st Semester</option>
        <option <?= $sem === '2nd Semester' ? 'selected' : '' ?>>2nd Semester</option>
      </select></div>
  </form>
</div></div>

<div class="row g-3 mb-4">
  <div class="col-12 col-xl-7">
    <div class="card section-card h-100">
      <div class="card-header"><i class="bi bi-award me-2 text-orange"></i><strong>Current Officers &mdash; <?= e($sem) ?>, AY <?= e($ay) ?></strong></div>
      <div class="table-responsive"><table class="table table-sm table-hover align-middle mb-0">
        <thead><tr><th>Position</th><th>Officer</th><th>Course</th><th>Since</th><th class="text-end">Actions</th></tr></thead>
        <tbody>
        <?php if (!$currentRoster): ?><tr><td colspan="5" class="text-center text-muted small py-3">No officers appointed for this term. Appoint below.</td></tr><?php endif; ?>
        <?php foreach ($currentRoster as $r): ?>
          <tr>
            <td class="small fw-bold text-navy"><?= e($r['position_title']) ?></td>
            <td class="small"><span class="fw-semibold"><?= e($r['student_id']) ?></span> <?= e($r['first_name'] . ' ' . $r['last_name']) ?></td>
            <td class="small"><?= e($r['course']) ?> <?= (int)$r['year_level'] ?></td>
            <td class="small"><?= d_fmt($r['started_on']) ?></td>
            <td class="text-end">
              <form method="post" class="d-inline" data-confirm="End the <?= e($r['position_title']) ?> term of <?= e($r['first_name'] . ' ' . $r['last_name']) ?>? They revert to Member.">
                <?= csrf_field() ?><input type="hidden" name="action" value="end_term"><input type="hidden" name="position_id" value="<?= $r['pos_id'] ?>">
                <input type="hidden" name="ay" value="<?= e($ay) ?>"><input type="hidden" name="sem" value="<?= e($sem) ?>">
                <button class="btn btn-sm btn-outline-danger">End Term</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    </div>
  </div>
  <div class="col-12 col-xl-5">
    <div class="card section-card h-100">
      <div class="card-header"><i class="bi bi-person-plus me-2 text-orange"></i><strong>Appoint / Change Position</strong></div>
      <div class="card-body">
        <form method="post">
          <?= csrf_field() ?><input type="hidden" name="action" value="appoint">
          <div class="mb-3"><label class="form-label small fw-semibold">Student</label>
            <select name="student_id" class="form-select form-select-sm" required>
              <option value="">— Select student —</option>
              <?php foreach ($students as $st): ?><option value="<?= $st['id'] ?>"><?= e($st['student_id'] . ' — ' . $st['last_name'] . ', ' . $st['first_name']) ?></option><?php endforeach; ?>
            </select></div>
          <div class="row g-2 mb-3">
            <div class="col-6"><label class="form-label small fw-semibold">Position</label>
              <select name="position_title" class="form-select form-select-sm">
                <?php foreach (array_merge($OFFICER_TITLES, ['Member']) as $t): ?><option><?= $t ?></option><?php endforeach; ?>
              </select></div>
            <div class="col-6"><label class="form-label small fw-semibold">Semester</label>
              <select name="semester" class="form-select form-select-sm">
                <option <?= $sem === '1st Semester' ? 'selected' : '' ?>>1st Semester</option>
                <option <?= $sem === '2nd Semester' ? 'selected' : '' ?>>2nd Semester</option>
              </select></div>
            <div class="col-12"><label class="form-label small fw-semibold">Academic Year</label>
              <input type="text" name="academic_year" class="form-control form-control-sm" value="<?= e($ay) ?>"></div>
          </div>
          <div class="mb-3"><label class="form-label small fw-semibold">Remarks</label>
            <input type="text" name="remarks" class="form-control form-control-sm" placeholder="e.g., elected during the Year-End Assembly"></div>
          <button class="btn btn-orange btn-sm w-100"><i class="bi bi-check-lg"></i> Appoint</button>
        </form>
        <hr>
        <div class="small text-muted"><i class="bi bi-info-circle me-1"></i>Appointing <strong>President, Treasurer, Secretary,</strong> or <strong>Auditor</strong> automatically links that student to the matching system account (admin / finance / compliance / audit). Ending a term reverts the student to Member.</div>
      </div>
    </div>
  </div>
</div>

<div class="card section-card">
  <div class="card-header"><i class="bi bi-clock-history me-2 text-orange"></i><strong>Position History &mdash; AY <?= e($ay) ?></strong></div>
  <div class="table-responsive"><table class="table table-sm table-hover align-middle mb-0">
    <thead><tr><th>Student</th><th>Position</th><th>Semester</th><th>Status</th><th>Started</th><th>Ended</th><th>Appointed By</th><th>Remarks</th></tr></thead>
    <tbody>
    <?php if (!$history): ?><tr><td colspan="8" class="text-center text-muted small py-3">No records for this academic year.</td></tr><?php endif; ?>
    <?php foreach ($history as $h): ?>
      <tr>
        <td class="small fw-semibold"><?= e($h['sidno'] . ' — ' . $h['last_name'] . ', ' . $h['first_name']) ?></td>
        <td class="small"><?= e($h['position_title']) ?></td>
        <td class="small"><?= e($h['semester']) ?></td>
        <td><?= $h['is_current'] ? '<span class="badge badge-soft-success rounded-pill">Current</span>' : '<span class="badge badge-soft-secondary rounded-pill">Ended</span>' ?></td>
        <td class="small"><?= d_fmt($h['started_on']) ?></td>
        <td class="small"><?= $h['ended_on'] ? d_fmt($h['ended_on']) : '—' ?></td>
        <td class="small text-muted"><?= e($h['apptBy'] ?? 'System') ?></td>
        <td class="small text-muted"><?= e($h['remarks'] ?: '—') ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>
<?php require_once __DIR__ . '/../../src/footer.php'; ?>