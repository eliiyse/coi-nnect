<?php
require_once __DIR__ . '/../../src/auth.php';
require_permission('students.manage');

 $s = row('SELECT * FROM students WHERE id=?', [(int)($_GET['id'] ?? 0)]);
if (!$s) { flash('warning', 'Student not found.'); redirect(u('students/index.php')); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $f = [];
    foreach (['student_id','first_name','middle_name','last_name','email','contact_number','program','section','org_position','status'] as $k)
        $f[$k] = trim($_POST[$k] ?? '');
    $f['year_level'] = (int)($_POST['year_level'] ?? 1);
    if ($f['student_id'] === '' || $f['first_name'] === '' || $f['last_name'] === '') {
        flash('danger', 'Student ID, First Name and Last Name are required.');
    } elseif (scalar('SELECT COUNT(*) FROM students WHERE student_id=? AND id<>?', [$f['student_id'], $s['id']])) {
        flash('danger', 'That Student ID already belongs to another student.');
    } else {
               db()->prepare('UPDATE students SET student_id=?, first_name=?, middle_name=?, last_name=?, email=?, contact_number=?, program=?, year_level=?, section=?, org_position=?, status=? WHERE id=?')
           ->execute([$f['student_id'], $f['first_name'], $f['middle_name'] ?: null, $f['last_name'], $f['email'] ?: null,
                                           $f['contact_number'] ?: null, $f['program'], $f['year_level'], $f['section'], $f['org_position'], $f['status'], $s['id']]);
        log_activity('Edited student', 'Students', (int)$s['id'], $f['student_id'] . ' ' . $f['first_name'] . ' ' . $f['last_name']);
        flash('success', 'Student successfully updated.');
        redirect(u('students/view.php?id=' . $s['id']));
    }
    $s = array_merge($s, $f);
}
 $page_title = 'Edit Student';
require_once __DIR__ . '/../../src/header.php';
?>
<div class="card section-card" style="max-width:820px">
  <div class="card-header"><i class="bi bi-pencil me-2 text-orange"></i><strong>Edit Student &mdash; <?= e($s['student_id']) ?></strong>
    <a class="btn btn-sm btn-outline-navy ms-auto" href="<?= u('students/view.php?id=' . $s['id']) ?>"><i class="bi bi-arrow-left"></i> Back</a></div>
  <div class="card-body">
    <form method="post" class="row g-3">
      <?= csrf_field() ?>
      <div class="col-md-4"><label class="form-label small fw-semibold">Student ID *</label><input type="text" name="student_id" class="form-control form-control-sm" value="<?= e($s['student_id']) ?>" required></div>
      <div class="col-md-4"><label class="form-label small fw-semibold">First Name *</label><input type="text" name="first_name" class="form-control form-control-sm" value="<?= e($s['first_name']) ?>" required></div>
      <div class="col-md-4"><label class="form-label small fw-semibold">Middle Name</label><input type="text" name="middle_name" class="form-control form-control-sm" value="<?= e($s['middle_name']) ?>"></div>
      <div class="col-md-4"><label class="form-label small fw-semibold">Last Name *</label><input type="text" name="last_name" class="form-control form-control-sm" value="<?= e($s['last_name']) ?>" required></div>
      <div class="col-md-4"><label class="form-label small fw-semibold">Email</label><input type="email" name="email" class="form-control form-control-sm" value="<?= e($s['email']) ?>"></div>
      <div class="col-md-4"><label class="form-label small fw-semibold">Contact Number</label><input type="text" name="contact_number" class="form-control form-control-sm" value="<?= e($s['contact_number']) ?>"></div>
      <div class="col-md-3"><label class="form-label small fw-semibold">Program</label>
                <select name="program" class="form-select form-select-sm"><?php foreach (programs_list() as $c): ?><option <?= $s['program'] === $c ? 'selected' : '' ?>><?= $c ?></option><?php endforeach; ?></select></div>
      <div class="col-md-2"><label class="form-label small fw-semibold">Year</label>
        <select name="year_level" class="form-select form-select-sm"><?php for ($y = 1; $y <= 5; $y++): ?><option value="<?= $y ?>" <?= (int)$s['year_level'] === $y ? 'selected' : '' ?>><?= $y ?></option><?php endfor; ?></select></div>
      <div class="col-md-2"><label class="form-label small fw-semibold">Section</label>
        <select name="section" class="form-select form-select-sm"><?php foreach (['A','B','C'] as $sec): ?><option <?= $s['section'] === $sec ? 'selected' : '' ?>><?= $sec ?></option><?php endforeach; ?></select></div>
      <div class="col-md-3"><label class="form-label small fw-semibold">Position</label><input type="text" name="org_position" class="form-control form-control-sm" value="<?= e($s['org_position']) ?>"></div>
      <div class="col-md-2"><label class="form-label small fw-semibold">Status</label>
        <select name="status" class="form-select form-select-sm"><?php foreach (['Active','Inactive','Archived'] as $st): ?><option <?= $s['status'] === $st ? 'selected' : '' ?>><?= $st ?></option><?php endforeach; ?></select></div>
      <div class="col-12 d-flex gap-2 justify-content-end">
        <a class="btn btn-light btn-sm" href="<?= u('students/view.php?id=' . $s['id']) ?>">Cancel</a>
        <button class="btn btn-orange btn-sm"><i class="bi bi-check-lg"></i> Save Changes</button>
      </div>
    </form>
  </div>
</div>
<?php require_once __DIR__ . '/../../src/footer.php'; ?>