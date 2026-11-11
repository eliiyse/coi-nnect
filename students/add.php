<?php
require_once __DIR__ . '/../includes/auth.php';
require_permission('students.manage');

 $fields = ['student_id'=>'','first_name'=>'','middle_name'=>'','last_name'=>'','email'=>'','contact_number'=>'',
           'course'=>'BSIT','year_level'=>1,'section'=>'A','org_position'=>'Member','status'=>'Active'];
 $errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    foreach ($fields as $k => $v) $fields[$k] = trim($_POST[$k] ?? '');
    $fields['year_level'] = (int)$fields['year_level'];
    if ($fields['student_id'] === '' || $fields['first_name'] === '' || $fields['last_name'] === '') $errors[] = 'Student ID, First Name and Last Name are required.';
    if ($fields['student_id'] !== '' && scalar('SELECT COUNT(*) FROM students WHERE student_id=?', [$fields['student_id']])) $errors[] = 'That Student ID already exists.';

    if (!$errors) {
        db()->prepare('INSERT INTO students (student_id, first_name, middle_name, last_name, email, contact_number, course, year_level, section, org_position, status, date_registered)
                       VALUES (?,?,?,?,?,?,?,?,?,?,?,CURDATE())')
           ->execute([$fields['student_id'], $fields['first_name'], $fields['middle_name'] ?: null, $fields['last_name'],
                      $fields['email'] ?: null, $fields['contact_number'] ?: null, $fields['course'], $fields['year_level'],
                      $fields['section'], $fields['org_position'], $fields['status']]);
        $id = (int)db()->lastInsertId();
        log_activity('Added student', 'Students', $id, $fields['student_id'] . ' ' . $fields['first_name'] . ' ' . $fields['last_name']);
        flash('success', 'Student successfully added.');
        redirect(u('students/view.php?id=' . $id));
    }
}
 $page_title = 'Add Student';
require_once __DIR__ . '/../includes/header.php';
?>
<div class="card section-card" style="max-width:820px">
  <div class="card-header"><i class="bi bi-person-plus me-2 text-orange"></i><strong>Add Student</strong>
    <a class="btn btn-sm btn-outline-navy ms-auto" href="<?= u('students/index.php') ?>"><i class="bi bi-arrow-left"></i> Back</a></div>
  <div class="card-body">
    <?php if ($errors): ?><div class="alert alert-danger small py-2"><ul class="mb-0"><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
    <form method="post" class="row g-3">
      <?= csrf_field() ?>
      <?php
      $inputs = [
        ['student_id','Student ID *','text','col-md-4'],['first_name','First Name *','text','col-md-4'],['middle_name','Middle Name','text','col-md-4'],
        ['last_name','Last Name *','text','col-md-4'],['email','Email','email','col-md-4'],['contact_number','Contact Number','text','col-md-4'],
      ];
      foreach ($inputs as [$name,$label,$type,$col]): ?>
      <div class="<?= $col ?>"><label class="form-label small fw-semibold"><?= e($label) ?></label>
               <input type="<?= $type ?>" class="form-control form-control-sm" name="<?= $name ?>" value="<?= e($fields[$name]) ?>"<?= $name === 'email' ? ' placeholder="e.g., juan.delacruz@pcu.edu.ph"' : '' ?>></div>
      <?php endforeach; ?>
      <div class="col-md-3"><label class="form-label small fw-semibold">Course</label>
               <select name="course" class="form-select form-select-sm"><?php foreach (courses_list() as $c): ?><option <?= $fields['course'] === $c ? 'selected' : '' ?>><?= $c ?></option><?php endforeach; ?></select></div>
      <div class="col-md-2"><label class="form-label small fw-semibold">Year Level</label>
        <select name="year_level" class="form-select form-select-sm"><?php for ($y = 1; $y <= 5; $y++): ?><option value="<?= $y ?>" <?= $fields['year_level'] === $y ? 'selected' : '' ?>><?= $y ?></option><?php endfor; ?></select></div>
      <div class="col-md-2"><label class="form-label small fw-semibold">Section</label>
        <select name="section" class="form-select form-select-sm"><?php foreach (['A','B','C'] as $sec): ?><option <?= $fields['section'] === $sec ? 'selected' : '' ?>><?= $sec ?></option><?php endforeach; ?></select></div>
      <div class="col-md-3"><label class="form-label small fw-semibold">Organization Position</label>
        <input type="text" name="org_position" class="form-control form-control-sm" value="<?= e($fields['org_position']) ?>"></div>
      <div class="col-md-2"><label class="form-label small fw-semibold">Status</label>
        <select name="status" class="form-select form-select-sm"><?php foreach (['Active','Inactive'] as $st): ?><option <?= $fields['status'] === $st ? 'selected' : '' ?>><?= $st ?></option><?php endforeach; ?></select></div>
      <div class="col-12 d-flex gap-2 justify-content-end">
        <a class="btn btn-light btn-sm" href="<?= u('students/index.php') ?>">Cancel</a>
        <button class="btn btn-orange btn-sm"><i class="bi bi-check-lg"></i> Save Student</button>
      </div>
    </form>
  </div>
</div>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>