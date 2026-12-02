<?php
require_once __DIR__ . '/../../src/auth.php';
require_permission('students.manage');

$fields = ['student_id'=>'','first_name'=>'','middle_name'=>'','last_name'=>'','email'=>'','contact_number'=>'',
           'course'=>'BSIT','year_level'=>1,'section'=>'A','org_position'=>'Member','status'=>'Active'];
$errors = [];
$fieldErrors = [];
function stu_program_options(bool $useDbFallback): array {
    foreach (['courses_list', 'programs_list'] as $fn) {
        if (function_exists($fn)) return array_values(array_map('strval', $fn()));
    }
    if (!$useDbFallback) return [];
    $used = array_column(rows("SELECT DISTINCT `course` AS c FROM students WHERE `course` IS NOT NULL AND `course` <> '' ORDER BY c"), 'c');
    return array_values(array_unique(array_merge(['BSIT'], array_map('strval', $used))));
}

$programs = stu_program_options(false);
$statuses = ['Active', 'Inactive'];
$sectionSuggestions = array_column(rows("SELECT DISTINCT `section` AS s FROM students WHERE `section` IS NOT NULL AND `section` <> ''"), 's');
$sectionSuggestions = array_values(array_unique(array_merge(['A', 'B', 'C', 'D', 'E', 'F'], array_map('strval', $sectionSuggestions))));
sort($sectionSuggestions, SORT_NATURAL | SORT_FLAG_CASE);

function stu_input(string $name, string $label, string $type, string $col, string $icon, array $fields, array $fieldErrors, bool $required = false, string $attrs = ''): string {
    $invalid = isset($fieldErrors[$name]);
    return '<div class="' . $col . '">'
         . '<label class="form-label small fw-semibold" for="f_' . $name . '">' . e($label) . ($required ? '<span class="stu-req ms-1">*</span>' : '') . '</label>'
         . '<div class="input-group input-group-sm has-validation">'
         . '<span class="input-group-text bg-white text-muted"><i class="bi ' . $icon . '"></i></span>'
         . '<input type="' . $type . '" class="form-control' . ($invalid ? ' is-invalid' : '') . '" id="f_' . $name . '" name="' . $name . '" value="' . e((string)$fields[$name]) . '"' . ($required ? ' required' : '') . ' ' . $attrs . '>'
         . ($invalid ? '<div class="invalid-feedback">' . e($fieldErrors[$name]) . '</div>' : '')
         . '</div></div>';
}

function stu_select(string $name, string $label, string $col, string $icon, array $options, $selected, array $fieldErrors): string {
    $invalid = isset($fieldErrors[$name]);
    $html = '';
    foreach ($options as $val => $text) {
        $html .= '<option value="' . e((string)$val) . '"' . ((string)$selected === (string)$val ? ' selected' : '') . '>' . e((string)$text) . '</option>';
    }
    return '<div class="' . $col . '">'
         . '<label class="form-label small fw-semibold" for="f_' . $name . '">' . e($label) . '</label>'
         . '<div class="input-group input-group-sm has-validation">'
         . '<span class="input-group-text bg-white text-muted"><i class="bi ' . $icon . '"></i></span>'
         . '<select class="form-select' . ($invalid ? ' is-invalid' : '') . '" id="f_' . $name . '" name="' . $name . '">' . $html . '</select>'
         . ($invalid ? '<div class="invalid-feedback">' . e($fieldErrors[$name]) . '</div>' : '')
         . '</div></div>';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    foreach ($fields as $k => $v) {
        $raw = $_POST[$k] ?? '';
        $fields[$k] = is_array($raw) ? '' : trim((string)$raw);
    }
    $fields['year_level'] = (int)$fields['year_level'];
    $fields['section'] = mb_strtoupper(mb_substr($fields['section'], 0, 10));

    foreach (['student_id', 'first_name', 'last_name'] as $req) {
        if ($fields[$req] === '') $fieldErrors[$req] = 'Required.';
    }
    if ($fieldErrors) $errors[] = 'Student ID, First Name and Last Name are required.';

    if ($fields['student_id'] !== '' && scalar('SELECT COUNT(*) FROM students WHERE student_id=?', [$fields['student_id']])) {
        $fieldErrors['student_id'] = 'Already in use.';
        $errors[] = 'That Student ID already exists.';
    }
    if ($fields['email'] !== '' && !filter_var($fields['email'], FILTER_VALIDATE_EMAIL)) {
        $fieldErrors['email'] = 'Enter a valid email address.';
        $errors[] = 'Enter a valid email address.';
    }
    if ($fields['course'] === '' || ($programs && !in_array($fields['course'], $programs, true))) {
        $fieldErrors['course'] = 'Choose a program.';
        $errors[] = 'Choose a program.';
    }
    if ($fields['year_level'] < 1 || $fields['year_level'] > 5) {
        $fieldErrors['year_level'] = 'Choose a year level.';
        $errors[] = 'Choose a year level.';
    }
    if (!in_array($fields['status'], $statuses, true)) $fields['status'] = 'Active';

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
require_once __DIR__ . '/../../src/header.php';
$programs = stu_program_options(true);
?>

<style>
.stu-card { max-width: 880px; }
.stu-group + .stu-group { margin-top: 1.5rem; padding-top: 1.25rem; border-top: 1px solid #e4e8ee; }
.stu-group-title { display: flex; align-items: center; gap: .5rem; margin-bottom: .9rem; font-size: .9rem; font-weight: 600; color: #0B1F3A; }
.stu-group-title .bi { color: #F5821F; }
.stu-group-note { margin-left: auto; font-size: .75rem; font-weight: 400; color: #6b7a90; }
.stu-req { color: #F5821F; }
.stu-actions { display: flex; justify-content: flex-end; gap: .5rem; margin-top: 1.75rem; padding-top: 1.1rem; border-top: 1px solid #e4e8ee; }
#f_section { text-transform: uppercase; }
</style>

<div class="card section-card stu-card">
  <div class="card-header d-flex align-items-center">
    <i class="bi bi-person-plus me-2 text-orange"></i><strong>Add Student</strong>
    <a class="btn btn-sm btn-outline-navy ms-auto" href="<?= u('students/index.php') ?>"><i class="bi bi-arrow-left me-1"></i>Back</a>
  </div>
  <div class="card-body">
    <?php if ($errors): ?>
    <div class="alert alert-danger small py-2 d-flex gap-2" role="alert">
      <i class="bi bi-exclamation-triangle-fill mt-1"></i>
      <div>
        <div class="fw-semibold">Please fix the following:</div>
        <ul class="mb-0 ps-3"><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul>
      </div>
    </div>
    <?php endif; ?>

    <form method="post" id="addStudentForm">
      <?= csrf_field() ?>

      <div class="stu-group">
        <div class="stu-group-title"><i class="bi bi-person-vcard"></i>Student details<span class="stu-group-note">* required</span></div>
        <div class="row g-3">
          <?= stu_input('student_id', 'Student ID', 'text', 'col-md-3', 'bi-upc', $fields, $fieldErrors, true, 'maxlength="30" autocomplete="off" autofocus') ?>
          <?= stu_input('first_name', 'First Name', 'text', 'col-md-3', 'bi-person', $fields, $fieldErrors, true, 'maxlength="50" autocomplete="off"') ?>
          <?= stu_input('middle_name', 'Middle Name', 'text', 'col-md-3', 'bi-person', $fields, $fieldErrors, false, 'maxlength="50" autocomplete="off"') ?>
          <?= stu_input('last_name', 'Last Name', 'text', 'col-md-3', 'bi-person', $fields, $fieldErrors, true, 'maxlength="50" autocomplete="off"') ?>
        </div>
      </div>

      <div class="stu-group">
        <div class="stu-group-title"><i class="bi bi-chat-left-text"></i>Contact</div>
        <div class="row g-3">
          <?= stu_input('email', 'Email', 'email', 'col-md-7', 'bi-envelope', $fields, $fieldErrors, false, 'maxlength="100" placeholder="e.g., juan.delacruz@pcu.edu.ph" autocomplete="off"') ?>
          <?= stu_input('contact_number', 'Contact Number', 'tel', 'col-md-5', 'bi-telephone', $fields, $fieldErrors, false, 'maxlength="20" inputmode="tel" autocomplete="off"') ?>
        </div>
      </div>

      <div class="stu-group">
        <div class="stu-group-title"><i class="bi bi-mortarboard"></i>Academic details</div>
        <div class="row g-3">
          <?= stu_select('course', 'Program', 'col-md-5', 'bi-journal-bookmark', array_combine($programs, $programs), $fields['course'], $fieldErrors) ?>
          <?= stu_select('year_level', 'Year Level', 'col-md-3', 'bi-layers', array_combine(range(1, 5), array_map(fn($y) => 'Year ' . $y, range(1, 5))), $fields['year_level'], $fieldErrors) ?>
          <?= stu_input('section', 'Section', 'text', 'col-md-4', 'bi-collection', $fields, $fieldErrors, false, 'maxlength="10" list="sectionList" placeholder="Pick or type a section" autocomplete="off"') ?>
          <datalist id="sectionList"><?php foreach ($sectionSuggestions as $sg): ?><option value="<?= e($sg) ?>"><?php endforeach; ?></datalist>
        </div>
      </div>

      <div class="stu-group">
        <div class="stu-group-title"><i class="bi bi-people"></i>Organization</div>
        <div class="row g-3">
          <?= stu_input('org_position', 'Organization Position', 'text', 'col-md-7', 'bi-award', $fields, $fieldErrors, false, 'maxlength="60" autocomplete="off"') ?>
          <?= stu_select('status', 'Status', 'col-md-5', 'bi-toggle-on', array_combine($statuses, $statuses), $fields['status'], $fieldErrors) ?>
        </div>
      </div>

      <div class="stu-actions">
        <a class="btn btn-light btn-sm" href="<?= u('students/index.php') ?>">Cancel</a>
        <button type="submit" class="btn btn-orange btn-sm"><i class="bi bi-check-lg me-1"></i>Save Student</button>
      </div>
    </form>
  </div>
</div>

<script>
(function () {
  var form = document.getElementById('addStudentForm');
  if (!form) return;
  form.addEventListener('submit', function () {
    var btn = form.querySelector('button[type="submit"]');
    if (!btn) return;
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>Saving';
  });
})();
</script>
<?php require_once __DIR__ . '/../../src/footer.php'; ?>