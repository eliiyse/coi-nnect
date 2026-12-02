<?php
require_once __DIR__ . '/../../src/auth.php';
require_permission('system.manage');

$self = (int)$_SESSION['user_id'];
$formErr = '';
$stay = false;

if (isset($_GET['check_username'])) {
    $probe = trim((string)$_GET['check_username']);
    header('Content-Type: application/json');
    echo json_encode(['taken' => $probe !== '' && (bool)scalar('SELECT COUNT(*) FROM users WHERE LOWER(username)=LOWER(?)', [$probe])]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    $id = (int)($_POST['id'] ?? 0);
    $back = u('users/index.php');

    if ($action === 'add') {
        $uname = trim($_POST['username'] ?? '');
        $pw = $_POST['password'] ?? '';
        $roleId = (int)($_POST['role_id'] ?? 0);
        $first = trim($_POST['first_name'] ?? '');
        $last = trim($_POST['last_name'] ?? '');
        if ($uname === '' || password_problem($pw) !== null) {
            $formErr = $uname === '' ? 'Enter a username and a password.' : password_problem($pw);
        } elseif (!scalar('SELECT COUNT(*) FROM roles WHERE id=?', [$roleId])) {
            $formErr = 'Choose a valid role.';
        } elseif (scalar('SELECT COUNT(*) FROM users WHERE LOWER(username)=LOWER(?)', [$uname])) {
            $formErr = 'That username is already taken. Try a different one.';
        } else {
            try {
                db()->prepare('INSERT INTO users (username, password, email, role_id, student_id, first_name, last_name) VALUES (?,?,?,?,?,?,?)')
                   ->execute([$uname, password_hash($pw, PASSWORD_DEFAULT), trim($_POST['email'] ?? '') ?: null, $roleId,
                              (int)($_POST['student_id'] ?? 0) ?: null, $first, $last]);
                log_activity('Added user', 'System', (int)db()->lastInsertId(), $uname);
                flash('success', 'User created.');
            } catch (PDOException $ex) {
                if ((int)($ex->errorInfo[1] ?? 0) !== 1062) throw $ex;
                $formErr = 'That username is already taken. Try a different one.';
            }
        }
    }

    if ($action === 'edit') {
        $target = row('SELECT * FROM users WHERE id=?', [$id]);
        $roleId = (int)($_POST['role_id'] ?? 0);
        $status = ($_POST['status'] ?? 'Active') === 'Inactive' ? 'Inactive' : 'Active';
        $first = trim($_POST['first_name'] ?? '');
        $last = trim($_POST['last_name'] ?? '');
        if (!$target) {
            flash('danger', 'User not found.');
        } elseif ($id === $self && $status === 'Inactive') {
            $formErr = 'You cannot deactivate your own account.';
        } elseif ($id === $self && $roleId !== (int)$target['role_id']) {
            $formErr = 'You cannot change your own role.';
        } elseif (!scalar('SELECT COUNT(*) FROM roles WHERE id=?', [$roleId])) {
            $formErr = 'Choose a valid role.';
        } else {
            db()->prepare('UPDATE users SET email=?, role_id=?, student_id=?, first_name=?, last_name=?, status=? WHERE id=?')
               ->execute([trim($_POST['email'] ?? '') ?: null, $roleId, (int)($_POST['student_id'] ?? 0) ?: null, $first, $last, $status, $id]);
            log_activity('Edited user', 'System', $id, trim($first . ' ' . $last) ?: $target['username']);
            flash('success', 'User updated.');
        }
    }

    if ($action === 'reset_pw') {
        $pw = $_POST['password'] ?? '';
        $target = row('SELECT username FROM users WHERE id=?', [$id]);
        if (!$target) {
            flash('danger', 'User not found.');
        } elseif (password_problem($pw) !== null) {
            flash('danger', password_problem($pw));
        } else {
            db()->prepare('UPDATE users SET password=? WHERE id=?')->execute([password_hash($pw, PASSWORD_DEFAULT), $id]);
            log_activity('Reset user password', 'System', $id, 'Password reset by administrator.');
            flash('success', 'Password reset for ' . e($target['username']) . '.');
        }
    }

    if ($action === 'unlock') {
        $target = row('SELECT username FROM users WHERE id=?', [$id]);
        if ($target) {
            db()->prepare('DELETE FROM login_attempts WHERE username = ?')->execute([$target['username']]);
            log_activity('Unlocked account', 'System', $id, $target['username'] . ' — sign-in lockout removed by administrator.');
            flash('success', 'Sign-in lockout removed for ' . e($target['username']) . '.');
        }
    }

    if ($formErr !== '') $stay = true;
    if (!$stay) redirect($back);
}

$edit = isset($_GET['edit']) ? row('SELECT * FROM users WHERE id=?', [(int)$_GET['edit']]) : null;
$showForm = $edit || isset($_GET['add']);
$roles = rows('SELECT * FROM roles ORDER BY id');
$students = rows("SELECT id, student_id, first_name, last_name, email FROM students WHERE status='Active' ORDER BY last_name");
$lockedUsers = [];
foreach (rows('SELECT username FROM login_attempts WHERE locked_until > NOW()') as $l) $lockedUsers[$l['username']] = true;

$fq = trim((string)($_GET['q'] ?? ''));
$fRole = (int)($_GET['role'] ?? 0);
$fState = in_array($_GET['state'] ?? '', ['active', 'inactive', 'locked'], true) ? $_GET['state'] : '';
$uw = []; $up = [];
if ($fq !== '') {
    $like = '%' . $fq . '%';
    $uw[] = '(u.username LIKE ? OR u.first_name LIKE ? OR u.last_name LIKE ? OR u.email LIKE ?)';
    array_push($up, $like, $like, $like, $like);
}
if ($fRole) { $uw[] = 'u.role_id = ?'; $up[] = $fRole; }
if ($fState === 'active' || $fState === 'inactive') { $uw[] = 'u.status = ?'; $up[] = ucfirst($fState); }
if ($fState === 'locked') {
    $names = array_keys($lockedUsers);
    if ($names) { $uw[] = 'u.username IN (' . implode(',', array_fill(0, count($names), '?')) . ')'; array_push($up, ...$names); }
    else $uw[] = '1 = 0';
}
$uWhere = $uw ? 'WHERE ' . implode(' AND ', $uw) : '';
$perPage = 10;
$matchCount = (int)scalar("SELECT COUNT(*) FROM users u $uWhere", $up);
$list = rows("SELECT u.*, r.label role_label, s.student_id linked_sid FROM users u
              JOIN roles r ON r.id=u.role_id LEFT JOIN students s ON s.id=u.student_id $uWhere
              ORDER BY u.id LIMIT $perPage OFFSET " . page_offset($perPage), $up);

$totalUsers = (int)scalar('SELECT COUNT(*) FROM users');
$activeUsers = (int)scalar("SELECT COUNT(*) FROM users WHERE status = 'Active'");
$inactiveUsers = $totalUsers - $activeUsers;
$lockedCount = count($lockedUsers);

$roleInfo = [
    'admin'              => ['bi-shield-lock', 'Full access to everything, including users and settings.'],
    'compliance_officer' => ['bi-file-earmark-check', 'Manages templates and compliance documents.'],
    'attendance_officer' => ['bi-upc-scan', 'Registers students and records attendance at assigned events.'],
    'finance_officer'    => ['bi-cash-coin', 'Manages transactions, fees and financial records.'],
    'audit_officer'      => ['bi-clipboard2-check', 'Verifies transactions and reviews activity logs.'],
    'student'            => ['bi-mortarboard', 'Views own profile, attendance history and registers for events.'],
];

$fv = fn($k, $d = '') => ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST[$k])) ? $_POST[$k] : ($edit[$k] ?? $d);
$isSelfEdit = $edit && (int)$edit['id'] === $self;
$selRole = (int)$fv('role_id', 0);
if (!$edit && !$selRole) {
    foreach ($roles as $r) if ($r['name'] === 'student') $selRole = (int)$r['id'];
}
$selStatus = $fv('status', 'Active') === 'Inactive' ? 'Inactive' : 'Active';
$selStudent = (int)$fv('student_id', 0);

$page_title = $showForm ? ($edit ? 'Edit User' : 'New User') : 'Users';
require_once __DIR__ . '/../../src/header.php';
?>
<?php if ($showForm): ?>
<style>
.uf-head { display:flex; align-items:flex-end; justify-content:space-between; gap:1rem; flex-wrap:wrap; margin-bottom:1.25rem; }
.uf-back { display:inline-flex; align-items:center; gap:.35rem; font-size:.8rem; font-weight:600; color:#5b6b84; text-decoration:none; margin-bottom:.35rem; }
.uf-back:hover { color:#0b1f3a; }
.uf-title { font-size:1.45rem; font-weight:800; color:#0b1f3a; margin:0; letter-spacing:-.01em; }
.uf-sub { font-size:.82rem; color:#7a8699; margin-top:.15rem; max-width:620px; }
.uf-card .card-body { padding:1.25rem 1.35rem; }
.uf-card .form-control, .uf-card .form-select { font-size:.9rem; padding:.55rem .75rem; border-color:#dfe4ec; }
.uf-card .form-control:focus, .uf-card .form-select:focus { border-color:#f28c28; box-shadow:0 0 0 .2rem rgba(242,140,40,.15); }
.uf-card .form-control:disabled { background:#f6f8fb; color:#5b6b84; }
.uf-card .input-group .btn { border-color:#dfe4ec; font-size:.82rem; }
.uf-hint { font-size:.72rem; color:#7a8699; margin-top:.3rem; }
.uf-meter { display:flex; gap:4px; margin-top:.55rem; }
.uf-meter span { flex:1; height:5px; border-radius:3px; background:#e9ecf1; transition:background-color .15s; }
.uf-meter[data-level="1"] span:nth-child(-n+1) { background:#dc3545; }
.uf-meter[data-level="2"] span:nth-child(-n+2) { background:#f28c28; }
.uf-meter[data-level="3"] span:nth-child(-n+3) { background:#e0b400; }
.uf-meter[data-level="4"] span:nth-child(-n+4) { background:#198754; }
.uf-meter-label { font-size:.72rem; color:#7a8699; margin-top:.3rem; min-height:1em; }
.uf-roles { display:grid; grid-template-columns:repeat(auto-fill, minmax(230px, 1fr)); gap:.7rem; }
.uf-role { position:relative; display:block; margin:0; cursor:pointer; }
.uf-role input { position:absolute; opacity:0; pointer-events:none; }
.uf-role-body { height:100%; display:flex; gap:.75rem; align-items:flex-start; padding:.85rem .95rem; border:1.5px solid #e3e6ea; border-radius:11px; background:#fff; transition:border-color .15s, background-color .15s; }
.uf-role-body > i { font-size:1.15rem; color:#a0aab8; margin-top:.1rem; }
.uf-role-body strong { display:block; font-size:.86rem; color:#0b1f3a; line-height:1.3; }
.uf-role-body small { display:block; font-size:.74rem; color:#7a8699; line-height:1.4; margin-top:.15rem; }
.uf-role:hover .uf-role-body { border-color:#cfd6e2; }
.uf-role input:checked + .uf-role-body { border-color:#f28c28; background:#fff8f0; }
.uf-role input:checked + .uf-role-body > i { color:#f28c28; }
.uf-role input:focus-visible + .uf-role-body { box-shadow:0 0 0 .2rem rgba(242,140,40,.25); }
.uf-role input:disabled + .uf-role-body { cursor:not-allowed; opacity:.7; }
.uf-seg { display:inline-flex; background:#eef0f4; border-radius:10px; padding:3px; gap:3px; }
.uf-seg label { margin:0; cursor:pointer; }
.uf-seg input { position:absolute; opacity:0; pointer-events:none; }
.uf-seg span { display:block; padding:.4rem 1rem; border-radius:8px; font-size:.84rem; font-weight:600; color:#5b6b84; }
.uf-seg input:checked + span { background:#fff; color:#0b1f3a; box-shadow:0 1px 3px rgba(11,31,58,.15); }
.uf-seg input:disabled + span { opacity:.6; cursor:not-allowed; }
.uf-combo { position:relative; }
.uf-combo-list { position:absolute; z-index:30; left:0; right:0; top:calc(100% + 4px); max-height:260px; overflow-y:auto; background:#fff; border:1px solid #dfe4ec; border-radius:10px; box-shadow:0 12px 28px rgba(11,31,58,.14); padding:.25rem; }
.uf-combo-item { display:flex; gap:.6rem; align-items:baseline; padding:.5rem .65rem; border-radius:7px; font-size:.86rem; color:#0b1f3a; cursor:pointer; }
.uf-combo-item.active { background:#fff3e4; }
.uf-combo-item.is-selected { font-weight:700; }
.uf-combo-id { flex:0 0 auto; font-size:.76rem; font-weight:700; color:#d97a1a; min-width:88px; }
.uf-combo-empty { padding:.8rem; text-align:center; font-size:.82rem; color:#7a8699; }
.uf-sticky { position:sticky; top:84px; }
.uf-prev { text-align:center; padding:1.5rem 1.25rem; }
.uf-prev-av { width:72px; height:72px; border-radius:50%; background:#0b1f3a; color:#fff; font-size:1.5rem; font-weight:700; display:inline-flex; align-items:center; justify-content:center; margin-bottom:.8rem; overflow:hidden; }
.uf-prev-av img { display:block; width:100%; height:100%; object-fit:cover; }
.uf-prev-name { font-size:1.05rem; font-weight:800; color:#0b1f3a; line-height:1.25; word-break:break-word; }
.uf-prev-user { font-size:.8rem; color:#7a8699; margin-top:.1rem; }
.uf-prev-chips { display:flex; gap:.4rem; justify-content:center; flex-wrap:wrap; margin-top:.8rem; }
.uf-prev-row { display:flex; align-items:center; gap:.6rem; justify-content:center; font-size:.8rem; color:#5b6b84; margin-top:.8rem; word-break:break-all; }
.uf-tips { list-style:none; margin:0; padding:0; }
.uf-tips li { display:flex; gap:.6rem; align-items:flex-start; font-size:.78rem; color:#5b6b84; padding:.45rem 0; line-height:1.5; }
.uf-tips i { color:#e8892a; margin-top:.15rem; }
.uf-bar { position:sticky; bottom:0; z-index:5; display:flex; align-items:center; justify-content:flex-end; gap:.6rem; margin:1.5rem -1rem -1rem; padding:.85rem 1.25rem; background:rgba(255,255,255,.96); border-top:1px solid #e3e6ea; backdrop-filter:blur(6px); }
.uf-bar-note { margin-right:auto; font-size:.76rem; color:#7a8699; }
@media (min-width:992px) { .uf-bar { margin:1.5rem -1.5rem -1.5rem; padding:.85rem 1.5rem; } }
@media (max-width:1199.98px) { .uf-sticky { position:static; } }
</style>

<form method="post" id="userForm" autocomplete="off">
  <?= csrf_field() ?><input type="hidden" name="action" value="<?= $edit ? 'edit' : 'add' ?>">
  <?php if ($edit): ?><input type="hidden" name="id" value="<?= (int)$edit['id'] ?>"><?php endif; ?>

  <div class="uf-head">
    <div>
      <a class="uf-back" href="<?= u('users/index.php') ?>"><i class="bi bi-arrow-left"></i> All Users</a>
      <h2 class="uf-title"><?= $edit ? 'Edit User' : 'New User' ?></h2>
      <div class="uf-sub"><?= $edit ? 'Update the account details, role and status for ' . e($edit['username']) . '.' : 'Create a sign-in account and choose what this person can access.' ?></div>
    </div>
  </div>

  <?php if ($formErr): ?>
  <div class="alert alert-danger small py-2 d-flex gap-2 align-items-start" role="alert"><i class="bi bi-exclamation-triangle mt-1"></i><span><?= e($formErr) ?></span></div>
  <?php endif; ?>

  <div class="row g-4">
    <div class="col-xl-8">
      <div class="card section-card uf-card mb-4">
        <div class="card-header"><i class="bi bi-shield-lock me-2 text-orange"></i><strong>Account</strong></div>
        <div class="card-body">
          <div class="row g-3">
            <?php if (!$edit): ?>
            <div class="col-md-6">
              <label class="form-label small fw-semibold" for="fUsername">Username <span class="text-danger">*</span></label>
              <div class="input-group">
                <input type="text" id="fUsername" name="username" class="form-control" value="<?= e($fv('username')) ?>" autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="e.g. jdelacruz" required autofocus>
                <button type="button" class="btn btn-outline-secondary" id="suggestUser" title="Suggest from name"><i class="bi bi-magic"></i></button>
              </div>
              <div class="small text-danger mt-1" id="unameFeedback" role="alert" hidden><i class="bi bi-exclamation-circle me-1"></i>That username is already taken. Try a different one.</div>
              <div class="uf-hint">Used to sign in. It can't be changed later.</div>
            </div>
            <div class="col-md-6">
              <label class="form-label small fw-semibold" for="fPassword">Password <span class="text-danger">*</span></label>
              <div class="input-group">
                <input type="password" id="fPassword" name="password" class="form-control" minlength="8" pattern="(?=.*[A-Za-z])(?=.*\d).{8,}" title="At least 8 characters with letters and numbers" autocomplete="new-password" placeholder="At least 8 characters" required>
                <button type="button" class="btn btn-outline-secondary" data-pw-toggle="fPassword" aria-label="Show password"><i class="bi bi-eye"></i></button>
                <button type="button" class="btn btn-outline-secondary" id="genPw" title="Generate a strong password"><i class="bi bi-stars"></i></button>
              </div>
              <div class="uf-meter" id="pwMeter" data-level="0"><span></span><span></span><span></span><span></span></div>
              <div class="uf-meter-label" id="pwLabel"></div>
            </div>
            <?php else: ?>
            <div class="col-md-6">
              <label class="form-label small fw-semibold">Username</label>
              <input type="text" class="form-control" value="<?= e($edit['username']) ?>" disabled>
              <div class="uf-hint">Usernames can't be changed.</div>
            </div>
            <div class="col-md-6">
              <label class="form-label small fw-semibold d-block">Status</label>
              <div class="uf-seg">
                <label><input type="radio" name="status" value="Active" <?= $selStatus === 'Active' ? 'checked' : '' ?><?= $isSelfEdit ? ' disabled' : '' ?>><span>Active</span></label>
                <label><input type="radio" name="status" value="Inactive" <?= $selStatus === 'Inactive' ? 'checked' : '' ?><?= $isSelfEdit ? ' disabled' : '' ?>><span>Inactive</span></label>
              </div>
              <?php if ($isSelfEdit): ?><input type="hidden" name="status" value="Active"><div class="uf-hint">You can't deactivate your own account.</div>
              <?php else: ?><div class="uf-hint">Inactive users can't sign in.</div><?php endif; ?>
            </div>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <div class="card section-card uf-card mb-4">
        <div class="card-header"><i class="bi bi-person-gear me-2 text-orange"></i><strong>Role &amp; Access</strong></div>
        <div class="card-body">
          <div class="uf-roles">
            <?php foreach ($roles as $r):
                $info = $roleInfo[$r['name']] ?? ['bi-person-badge', 'Custom role with its own set of permissions.'];
            ?>
            <label class="uf-role">
              <input type="radio" name="role_id" value="<?= (int)$r['id'] ?>" data-label="<?= e($r['label']) ?>" data-name="<?= e($r['name']) ?>" <?= $selRole === (int)$r['id'] ? 'checked' : '' ?><?= $isSelfEdit ? ' disabled' : '' ?> required>
              <span class="uf-role-body"><i class="bi <?= e($info[0]) ?>"></i><span><strong><?= e($r['label']) ?></strong><?php if ($info[1]): ?><small><?= e($info[1]) ?></small><?php endif; ?></span></span>
            </label>
            <?php endforeach; ?>
          </div>
          <?php if ($isSelfEdit): ?><input type="hidden" name="role_id" value="<?= (int)$edit['role_id'] ?>"><div class="uf-hint mt-2">You can't change your own role.</div><?php endif; ?>
        </div>
      </div>

      <div class="card section-card uf-card mb-4">
        <div class="card-header"><i class="bi bi-person-vcard me-2 text-orange"></i><strong>Profile</strong></div>
        <div class="card-body">
          <div class="row g-3">
            <div class="col-md-6">
              <label class="form-label small fw-semibold" for="fFirst">First name</label>
              <input type="text" id="fFirst" name="first_name" class="form-control" value="<?= e($fv('first_name')) ?>">
            </div>
            <div class="col-md-6">
              <label class="form-label small fw-semibold" for="fLast">Last name</label>
              <input type="text" id="fLast" name="last_name" class="form-control" value="<?= e($fv('last_name')) ?>">
            </div>
            <div class="col-md-6">
              <label class="form-label small fw-semibold" for="fEmail">Email</label>
              <input type="email" id="fEmail" name="email" class="form-control" value="<?= e($fv('email')) ?>" placeholder="name@pcu.edu.ph">
              <div class="uf-hint">Also used to match this account when signing in with Google.</div>
            </div>
            <div class="col-md-6">
              <label class="form-label small fw-semibold" for="fStudent">Linked student <span class="text-muted fw-normal">(optional)</span></label>
              <?php
              $selLabel = '';
              foreach ($students as $st) if ((int)$st['id'] === $selStudent) $selLabel = $st['student_id'] . ' — ' . student_label($st);
              ?>
              <div class="uf-combo" id="stuCombo">
                <input type="hidden" name="student_id" id="fStudent" value="<?= $selStudent ?>">
                <div class="input-group">
                  <span class="input-group-text bg-white"><i class="bi bi-search"></i></span>
                  <input type="text" id="stuInput" class="form-control" placeholder="Search by student ID or name" autocomplete="off" role="combobox" aria-expanded="false" aria-controls="stuList" value="<?= e($selLabel) ?>">
                  <button type="button" class="btn btn-outline-secondary" id="stuClear" title="Clear linked student" aria-label="Clear linked student"><i class="bi bi-x-lg"></i></button>
                </div>
                <div class="uf-combo-list" id="stuList" role="listbox" hidden>
                  <?php foreach ($students as $st):
                      $lbl = $st['student_id'] . ' — ' . student_label($st); ?>
                  <div class="uf-combo-item" role="option" data-id="<?= (int)$st['id'] ?>" data-label="<?= e($lbl) ?>" data-first="<?= e($st['first_name']) ?>" data-last="<?= e($st['last_name']) ?>" data-email="<?= e($st['email'] ?? '') ?>" data-text="<?= e(mb_strtolower($st['student_id'] . ' ' . $st['first_name'] . ' ' . $st['last_name'] . ' ' . $lbl)) ?>">
                    <span class="uf-combo-id"><?= e($st['student_id']) ?></span><span><?= e(student_label($st)) ?></span>
                  </div>
                  <?php endforeach; ?>
                  <div class="uf-combo-empty" hidden>No matching students</div>
                </div>
              </div>
              <div class="uf-hint">Type to search. Picking a student fills in any empty name and email fields.</div>
            </div>
          </div>
        </div>
      </div>
    </div>

    <div class="col-xl-4">
      <div class="uf-sticky">
        <div class="card section-card uf-card mb-4">
          <div class="uf-prev">
            <?php $editPhoto = $edit ? user_avatar_url($edit) : ''; ?><span class="uf-prev-av" id="pvAv"><?php if ($editPhoto): ?><img src="<?= e($editPhoto) ?>" alt=""><?php else: ?>?<?php endif; ?></span>
            <div class="uf-prev-name" id="pvName">New user</div>
            <div class="uf-prev-user" id="pvUser">@username</div>
            <div class="uf-prev-chips">
              <span class="role-chip role-chip-navy" id="pvRole">No role</span>
              <span class="badge badge-soft-success rounded-pill" id="pvStatus"><?= $selStatus ?></span>
            </div>
            <div class="uf-prev-row" id="pvEmailRow"><i class="bi bi-envelope"></i><span id="pvEmail"></span></div>
          </div>
        </div>
        <div class="card section-card uf-card">
          <div class="card-header"><i class="bi bi-lightbulb me-2 text-orange"></i><strong>Good to know</strong></div>
          <div class="card-body">
            <ul class="uf-tips">
              <li><i class="bi bi-check-circle-fill"></i><span>Passwords are stored hashed. Share the password with the user privately.</span></li>
              <li><i class="bi bi-check-circle-fill"></i><span>Link a student record for student accounts so they see their own profile and attendance.</span></li>
              <li><i class="bi bi-check-circle-fill"></i><span>Every change is recorded in Activity Logs.</span></li>
            </ul>
          </div>
        </div>
      </div>
    </div>
  </div>

  <div class="uf-bar">
    <span class="uf-bar-note d-none d-md-inline"><i class="bi bi-info-circle me-1"></i>Fields marked * are required.</span>
    <a class="btn btn-light border" href="<?= u('users/index.php') ?>">Cancel</a>
    <button class="btn btn-orange px-4"><i class="bi bi-check-lg"></i> <?= $edit ? 'Save Changes' : 'Create User' ?></button>
  </div>
</form>

<script>
(function () {
  var form = document.getElementById('userForm');
  var uname = document.getElementById('fUsername');
  var first = document.getElementById('fFirst');
  var last = document.getElementById('fLast');
  var email = document.getElementById('fEmail');
  var student = document.getElementById('fStudent');
  var pw = document.getElementById('fPassword');
  var editName = <?= json_encode($edit['username'] ?? '') ?>;

  function initials(a, b, c) {
    var t = ((a || '').charAt(0) + (b || '').charAt(0)).toUpperCase();
    return t || (c || '?').slice(0, 2).toUpperCase();
  }

  function preview() {
    var f = first.value.trim(), l = last.value.trim(), u = uname ? uname.value.trim() : editName;
    var full = (f + ' ' + l).trim();
    var pvAv = document.getElementById('pvAv');
    if (!pvAv.querySelector('img')) pvAv.textContent = initials(f, l, u);
    document.getElementById('pvName').textContent = full || u || 'New user';
    document.getElementById('pvUser').textContent = u ? '@' + u : '@username';
    var role = form.querySelector('input[name=role_id]:checked');
    document.getElementById('pvRole').textContent = role ? role.getAttribute('data-label') : 'No role';
    var st = form.querySelector('input[name=status]:checked');
    var pvSt = document.getElementById('pvStatus');
    var sv = st ? st.value : 'Active';
    pvSt.textContent = sv;
    pvSt.className = 'badge rounded-pill ' + (sv === 'Active' ? 'badge-soft-success' : 'badge-soft-secondary');
    var em = email.value.trim();
    document.getElementById('pvEmail').textContent = em;
    document.getElementById('pvEmailRow').style.display = em ? '' : 'none';
  }

  var unameTaken = false;
  var unameTimer = null;
  var unameFeedback = document.getElementById('unameFeedback');
  function setTaken(taken) {
    unameTaken = taken;
    uname.classList.toggle('is-invalid', taken);
    unameFeedback.hidden = !taken;
  }
  function checkUsername() {
    var value = uname.value.trim();
    if (!value) { setTaken(false); return; }
    fetch('<?= u('users/index.php') ?>?check_username=' + encodeURIComponent(value), { credentials: 'same-origin' })
      .then(function (response) { return response.json(); })
      .then(function (data) { if (uname.value.trim() === value) setTaken(!!data.taken); })
      .catch(function () { setTaken(false); });
  }
  if (uname) {
    uname.addEventListener('input', function () { clearTimeout(unameTimer); unameTimer = setTimeout(checkUsername, 300); });
    form.addEventListener('submit', function (event) {
      if (unameTaken) { event.preventDefault(); uname.focus(); }
    });
    if (uname.value.trim()) checkUsername();
  }

  form.addEventListener('input', preview);
  form.addEventListener('change', preview);

  var combo = document.getElementById('stuCombo');
  if (combo) {
    var input = document.getElementById('stuInput');
    var list = document.getElementById('stuList');
    var clear = document.getElementById('stuClear');
    var none = list.querySelector('.uf-combo-empty');
    var items = Array.prototype.slice.call(list.querySelectorAll('.uf-combo-item'));
    var typed = false, activeIdx = -1;

    function selectedItem() {
      return items.filter(function (i) { return i.getAttribute('data-id') === student.value; })[0] || null;
    }

    function visible() {
      return items.filter(function (i) { return !i.hidden; });
    }

    function setActive(idx) {
      var v = visible();
      items.forEach(function (i) { i.classList.remove('active'); });
      if (!v.length) { activeIdx = -1; return; }
      activeIdx = Math.max(0, Math.min(idx, v.length - 1));
      v[activeIdx].classList.add('active');
      v[activeIdx].scrollIntoView({ block: 'nearest' });
    }

    function filter() {
      var q = typed ? input.value.trim().toLowerCase() : '';
      var words = q ? q.split(/\s+/) : [];
      items.forEach(function (i) {
        var t = i.getAttribute('data-text');
        i.hidden = !words.every(function (w) { return t.indexOf(w) !== -1; });
        i.classList.toggle('is-selected', i.getAttribute('data-id') === student.value);
      });
      none.hidden = visible().length > 0;
      var sel = selectedItem();
      var v = visible();
      setActive(sel && v.indexOf(sel) !== -1 ? v.indexOf(sel) : 0);
    }

    function openList() {
      list.hidden = false;
      input.setAttribute('aria-expanded', 'true');
      filter();
    }

    function closeList() {
      list.hidden = true;
      input.setAttribute('aria-expanded', 'false');
      typed = false;
      var sel = selectedItem();
      input.value = sel ? sel.getAttribute('data-label') : '';
    }

    function choose(item) {
      student.value = item.getAttribute('data-id');
      input.value = item.getAttribute('data-label');
      if (!first.value.trim()) first.value = item.getAttribute('data-first') || '';
      if (!last.value.trim()) last.value = item.getAttribute('data-last') || '';
      if (!email.value.trim()) email.value = item.getAttribute('data-email') || '';
      list.hidden = true;
      input.setAttribute('aria-expanded', 'false');
      typed = false;
      preview();
    }

    input.addEventListener('focus', function () { input.select(); openList(); });
    input.addEventListener('input', function () { typed = true; openList(); });
    input.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowDown') { e.preventDefault(); if (list.hidden) openList(); else setActive(activeIdx + 1); }
      else if (e.key === 'ArrowUp') { e.preventDefault(); if (!list.hidden) setActive(activeIdx - 1); }
      else if (e.key === 'Enter') {
        if (!list.hidden) { e.preventDefault(); var v = visible(); if (v[activeIdx]) choose(v[activeIdx]); }
      }
      else if (e.key === 'Escape') { if (!list.hidden) { e.preventDefault(); e.stopPropagation(); closeList(); } }
      else if (e.key === 'Tab') { closeList(); }
    });
    list.addEventListener('mousedown', function (e) {
      e.preventDefault();
      var item = e.target.closest('.uf-combo-item');
      if (item) choose(item);
    });
    list.addEventListener('mousemove', function (e) {
      var item = e.target.closest('.uf-combo-item');
      if (!item) return;
      var v = visible();
      setActive(v.indexOf(item));
    });
    clear.addEventListener('click', function () {
      student.value = '0';
      typed = false;
      input.value = '';
      list.hidden = true;
      input.setAttribute('aria-expanded', 'false');
      input.focus();
    });
    document.addEventListener('mousedown', function (e) {
      if (!combo.contains(e.target) && !list.hidden) closeList();
    });
  }

  var suggest = document.getElementById('suggestUser');
  if (suggest) {
    suggest.addEventListener('click', function () {
      var f = first.value.trim().toLowerCase().replace(/[^a-z0-9]/g, '');
      var l = last.value.trim().toLowerCase().replace(/[^a-z0-9]/g, '');
      if (!f && !l) { first.focus(); return; }
      uname.value = (f.charAt(0) + l) || f;
      preview();
      checkUsername();
    });
  }

  if (pw) {
    var meter = document.getElementById('pwMeter');
    var label = document.getElementById('pwLabel');
    var names = ['', 'Weak', 'Fair', 'Good', 'Strong'];
    function strength() {
      var v = pw.value, s = 0;
      if (!v) { meter.setAttribute('data-level', '0'); label.textContent = ''; return; }
      if (v.length >= 8) s++;
      if (v.length >= 12) s++;
      if (/[a-z]/.test(v) && /[A-Z]/.test(v)) s++;
      if (/\d/.test(v) && /[^A-Za-z0-9]/.test(v)) s++;
      if (v.length < 8) s = 1;
      s = Math.max(1, Math.min(4, s));
      meter.setAttribute('data-level', String(s));
      label.textContent = v.length < 8 ? 'Too short' : names[s];
    }
    pw.addEventListener('input', strength);

    document.getElementById('genPw').addEventListener('click', function () {
      var sets = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnopqrstuvwxyz', '23456789', '!@#$%&*?'];
      var all = sets.join('');
      var buf = new Uint32Array(14);
      crypto.getRandomValues(buf);
      var out = sets.map(function (s, i) { return s.charAt(buf[i] % s.length); });
      for (var i = sets.length; i < 14; i++) out.push(all.charAt(buf[i] % all.length));
      for (var j = out.length - 1; j > 0; j--) {
        var k = buf[j] % (j + 1), t = out[j]; out[j] = out[k]; out[k] = t;
      }
      pw.value = out.join('');
      pw.type = 'text';
      var eye = document.querySelector('[data-pw-toggle="fPassword"] i');
      if (eye) eye.className = 'bi bi-eye-slash';
      strength();
    });
  }

  document.querySelectorAll('[data-pw-toggle]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var input = document.getElementById(btn.dataset.pwToggle), icon = btn.querySelector('i');
      var show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      icon.className = show ? 'bi bi-eye-slash' : 'bi bi-eye';
    });
  });

  preview();
})();
</script>

<?php else: ?>
<style>
.ul-top { display:flex; align-items:center; justify-content:space-between; gap:1rem; flex-wrap:wrap; margin-bottom:1rem; }
.ul-top-sub { font-size:.86rem; color:#5b6b84; }
.ul-tabs { display:flex; gap:.4rem; flex-wrap:wrap; margin-bottom:1rem; }
.ul-tab { text-decoration:none; display:inline-flex; align-items:center; gap:.5rem; padding:.45rem .9rem; border-radius:999px; border:1px solid #e3e6ea; background:#fff; font-size:.82rem; font-weight:600; color:#5b6b84; cursor:pointer; transition:border-color .15s, color .15s; }
.ul-tab:hover { border-color:#cfd6e2; color:#0b1f3a; }
.ul-tab.active { background:#0b1f3a; border-color:#0b1f3a; color:#fff; }
.ul-tab b { font-size:.72rem; padding:.05rem .5rem; border-radius:999px; background:#eef0f4; color:#5b6b84; }
.ul-tab.active b { background:rgba(255,255,255,.18); color:#fff; }
.ul-tab.warn b { background:#fff3cd; color:#8a6d00; }
.ul-tool { display:flex; flex-wrap:wrap; gap:.6rem; align-items:center; padding:1rem 1.25rem; border-bottom:1px solid #eef0f4; }
.ul-search { position:relative; flex:1 1 260px; max-width:380px; }
.ul-search i { position:absolute; left:.85rem; top:50%; transform:translateY(-50%); color:#a0aab8; }
.ul-search input { padding-left:2.4rem; }
.ul-table thead th { background:#f6f8fb; font-size:.72rem; text-transform:uppercase; letter-spacing:.04em; color:#5b6b84; font-weight:700; padding:.8rem 1.25rem; border-bottom:1px solid #e3e6ea; white-space:nowrap; }
.ul-table tbody td { padding:.9rem 1.25rem; border-color:#eef0f4; }
.ul-table tbody tr:hover { background:#fafbfd; }
.ul-av { width:40px; height:40px; min-width:40px; border-radius:50%; background:#0b1f3a; color:#fff; font-size:.78rem; font-weight:700; display:inline-flex; align-items:center; justify-content:center; overflow:hidden; }
.ul-av img { display:block; width:100%; height:100%; object-fit:cover; }
.ul-name { font-size:.9rem; font-weight:700; color:#0b1f3a; line-height:1.25; }
.ul-sub { font-size:.76rem; color:#7a8699; }
.ul-act { display:inline-flex; gap:.35rem; }
.ul-act .btn { width:34px; height:34px; padding:0; display:inline-flex; align-items:center; justify-content:center; border-radius:9px; }
.ul-act .btn-unlock { width:auto; padding:0 .7rem; gap:.35rem; font-size:.78rem; font-weight:600; }
.ul-foot { padding:.85rem 1.25rem; border-top:1px solid #eef0f4; font-size:.8rem; color:#7a8699; background:#fff; border-radius:0 0 14px 14px; }
.ul-empty { padding:3rem 1rem; text-align:center; color:#7a8699; }
.ul-empty i { display:block; font-size:2rem; margin-bottom:.5rem; color:#a0aab8; }
.pw-gen-row { display:flex; gap:.5rem; align-items:center; margin-top:.5rem; }
</style>

<div class="ul-top">
  <div class="ul-top-sub">Manage who can sign in and what each person can access.</div>
  <a class="btn btn-orange" href="<?= u('users/index.php?add=1') ?>"><i class="bi bi-plus-lg"></i> Add user</a>
</div>

<?php $tabHref = fn($st) => '?' . http_build_query(array_filter(['q' => $fq, 'role' => $fRole ?: '', 'state' => $st])); ?>
<nav class="ul-tabs" id="userTabs" aria-label="Filter users by state">
  <a class="ul-tab<?= $fState === '' ? ' active' : '' ?>" href="<?= e($tabHref('')) ?>">All <b><?= $totalUsers ?></b></a>
  <a class="ul-tab<?= $fState === 'active' ? ' active' : '' ?>" href="<?= e($tabHref('active')) ?>">Active <b><?= $activeUsers ?></b></a>
  <a class="ul-tab<?= $fState === 'inactive' ? ' active' : '' ?>" href="<?= e($tabHref('inactive')) ?>">Inactive <b><?= $inactiveUsers ?></b></a>
  <a class="ul-tab<?= $lockedCount ? ' warn' : '' ?><?= $fState === 'locked' ? ' active' : '' ?>" href="<?= e($tabHref('locked')) ?>"><i class="bi bi-lock"></i> Sign-in locked <b><?= $lockedCount ?></b></a>
</nav>

<div class="card section-card">
  <form class="ul-tool" method="get" role="search">
    <?php if ($fState !== ''): ?><input type="hidden" name="state" value="<?= e($fState) ?>"><?php endif; ?>
    <div class="ul-search">
      <i class="bi bi-search" aria-hidden="true"></i>
      <input type="search" id="userSearch" name="q" value="<?= e($fq) ?>" class="form-control" placeholder="Search by name, username or email" aria-label="Search users" autocomplete="off">
    </div>
    <select id="userRole" name="role" class="form-select" style="width:auto;min-width:170px" aria-label="Filter by role">
      <option value="">All roles</option>
      <?php foreach ($roles as $r): ?><option value="<?= (int)$r['id'] ?>"<?= $fRole === (int)$r['id'] ? ' selected' : '' ?>><?= e($r['label']) ?></option><?php endforeach; ?>
    </select>
    <button class="btn btn-orange"><i class="bi bi-funnel"></i> Apply</button>
    <?php if ($fq !== '' || $fRole || $fState !== ''): ?><a class="btn btn-light border" href="<?= u('users/index.php') ?>">Clear</a><?php endif; ?>
  </form>
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0 ul-table" id="userTable">
      <thead><tr><th>User</th><th>Role</th><th>Linked student</th><th>Status</th><th>Last login</th><th class="text-end">Actions</th></tr></thead>
      <tbody>
      <?php foreach ($list as $usr):
          $full = trim(($usr['first_name'] ?? '') . ' ' . ($usr['last_name'] ?? ''));
          $ini = mb_strtoupper(mb_substr($usr['first_name'] ?? '', 0, 1) . mb_substr($usr['last_name'] ?? '', 0, 1)) ?: mb_strtoupper(mb_substr($usr['username'], 0, 2));
          $isLocked = isset($lockedUsers[$usr['username']]);
      ?>
        <tr>
          <td>
            <div class="d-flex align-items-center gap-3">
              <?php $usrPhoto = user_avatar_url($usr); ?><span class="ul-av"><?php if ($usrPhoto): ?><img src="<?= e($usrPhoto) ?>" alt="" loading="lazy"><?php else: ?><?= e($ini) ?><?php endif; ?></span>
              <div class="min-w-0">
                <div class="ul-name"><?= e($full ?: $usr['username']) ?><?= (int)$usr['id'] === $self ? ' <span class="badge badge-soft-primary rounded-pill ms-1">You</span>' : '' ?></div>
                <div class="ul-sub">@<?= e($usr['username']) ?><?= $usr['email'] ? ' &middot; ' . e($usr['email']) : '' ?></div>
              </div>
            </div>
          </td>
          <td><span class="role-chip role-chip-navy"><?= e($usr['role_label']) ?></span></td>
          <td class="small"><?= $usr['linked_sid'] ? e($usr['linked_sid'] . ' — ' . current_position((int)$usr['student_id'])) : '<span class="text-muted">Not linked</span>' ?></td>
          <td class="text-nowrap">
            <?= badge($usr['status']) ?>
            <?php if ($isLocked): ?><span class="badge badge-soft-warning rounded-pill ms-1"><i class="bi bi-lock me-1"></i>Locked</span><?php endif; ?>
          </td>
          <td class="small text-muted text-nowrap"><?= $usr['last_login'] ? e(time_ago($usr['last_login'])) : 'Never' ?></td>
          <td class="text-end text-nowrap">
            <span class="ul-act">
              <a class="btn btn-light border" href="<?= u('users/index.php?edit=' . (int)$usr['id']) ?>" title="Edit user" aria-label="Edit user"><i class="bi bi-pencil"></i></a>
              <button class="btn btn-light border" data-bs-toggle="modal" data-bs-target="#pwModal"
                      data-id="<?= (int)$usr['id'] ?>" data-uname="<?= e($usr['username']) ?>" title="Reset password" aria-label="Reset password"><i class="bi bi-key"></i></button>
              <?php if ($isLocked): ?>
              <form method="post" class="d-inline" data-confirm="Remove the sign-in lockout for <strong><?= e(e($usr['username'])) ?></strong>?" data-confirm-btn="Yes, unlock">
                <?= csrf_field() ?><input type="hidden" name="action" value="unlock"><input type="hidden" name="id" value="<?= (int)$usr['id'] ?>">
                <button class="btn btn-warning btn-unlock"><i class="bi bi-unlock"></i> Unlock</button>
              </form>
              <?php endif; ?>
            </span>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php if (!$list): ?>
  <div class="ul-empty">
    <i class="bi bi-search"></i>
    <div class="fw-semibold text-navy">No users match your filters</div>
    <div class="small">Try a different search or clear the filters.</div>
  </div>
  <?php endif; ?>
  <div class="ul-foot d-flex flex-wrap justify-content-between align-items-center gap-2">
    <span><?= $matchCount ?> user(s) found</span>
    <?= pagination($matchCount, $perPage, page_num(), array_filter(['q' => $fq, 'role' => $fRole ?: '', 'state' => $fState])) ?>
  </div>
</div>


<div class="modal fade" id="pwModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-sm"><div class="modal-content">
    <form method="post" autocomplete="off">
      <?= csrf_field() ?><input type="hidden" name="action" value="reset_pw"><input type="hidden" name="id" id="pwId">
            <div class="ov-head">
        <span class="ov-head-icon"><i class="bi bi-key"></i></span>
        <div>
          <h6 class="ov-title">Reset password</h6>
          <p class="ov-sub">Set a new password for this user</p>
        </div>
        <button type="button" class="ov-close" data-bs-dismiss="modal" aria-label="Close"><i class="bi bi-x-lg"></i></button>
      </div>
      <div class="modal-body">
        <p class="small text-muted mb-3">Set a new password for <strong id="pwName" class="text-navy"></strong>.</p>
        <label class="form-label small fw-semibold" for="pwInput">New password</label>
        <div class="input-group">
          <input type="password" id="pwInput" name="password" class="form-control" minlength="8" pattern="(?=.*[A-Za-z])(?=.*\d).{8,}" title="At least 8 characters with letters and numbers" autocomplete="new-password" required>
          <button type="button" class="btn btn-outline-secondary" data-pw-toggle="pwInput" aria-label="Show password"><i class="bi bi-eye"></i></button>
          <button type="button" class="btn btn-outline-secondary" id="pwGen" title="Generate a strong password"><i class="bi bi-stars"></i></button>
        </div>
        <div class="form-text xsmall">At least 8 characters, with letters and numbers.</div>
      </div>
      <div class="modal-footer py-2">
        <button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Cancel</button>
        <button class="btn btn-orange btn-sm"><i class="bi bi-check-lg"></i> Reset password</button>
      </div>
    </form>
  </div></div>
</div>

<script>
(function () {
  var modal = document.getElementById('pwModal');
  modal.addEventListener('show.bs.modal', function (e) {
    document.getElementById('pwId').value = e.relatedTarget.dataset.id;
    document.getElementById('pwName').textContent = e.relatedTarget.dataset.uname;
    var input = document.getElementById('pwInput');
    input.value = '';
    input.type = 'password';
    var eye = document.querySelector('[data-pw-toggle="pwInput"] i');
    if (eye) eye.className = 'bi bi-eye';
  });
  modal.addEventListener('shown.bs.modal', function () { document.getElementById('pwInput').focus(); });

  document.addEventListener('click', function (e) {
    var btn = e.target.closest('[data-pw-toggle]');
    if (!btn) return;
    var input = document.getElementById(btn.dataset.pwToggle), icon = btn.querySelector('i');
    var show = input.type === 'password';
    input.type = show ? 'text' : 'password';
    icon.className = show ? 'bi bi-eye-slash' : 'bi bi-eye';
  });

  document.addEventListener('click', function (e) {
    if (!e.target.closest('#pwGen')) return;
    var sets = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnopqrstuvwxyz', '23456789', '!@#$%&*?'];
    var all = sets.join('');
    var buf = new Uint32Array(14);
    crypto.getRandomValues(buf);
    var out = sets.map(function (s, i) { return s.charAt(buf[i] % s.length); });
    for (var i = sets.length; i < 14; i++) out.push(all.charAt(buf[i] % all.length));
    for (var j = out.length - 1; j > 0; j--) {
      var k = buf[j] % (j + 1), t = out[j]; out[j] = out[k]; out[k] = t;
    }
    var input = document.getElementById('pwInput');
    input.value = out.join('');
    input.type = 'text';
    var eye = document.querySelector('[data-pw-toggle="pwInput"] i');
    if (eye) eye.className = 'bi bi-eye-slash';
  });
})();
</script>
<?php endif; ?>
<?php require_once __DIR__ . '/../../src/footer.php'; ?>