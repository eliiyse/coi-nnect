<?php
require_once __DIR__ . '/../includes/auth.php';
require_permission('system.manage');

$self = (int)$_SESSION['user_id'];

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
        if ($uname === '' || strlen($pw) < 6) {
            flash('danger', 'Enter a username and a password of at least 6 characters.');
            $back = u('users/index.php?add=1');
        } elseif (!scalar('SELECT COUNT(*) FROM roles WHERE id=?', [$roleId])) {
            flash('danger', 'Choose a valid role.');
            $back = u('users/index.php?add=1');
        } elseif (scalar('SELECT COUNT(*) FROM users WHERE username=?', [$uname])) {
            flash('warning', 'That username is already taken.');
            $back = u('users/index.php?add=1');
        } else {
            db()->prepare('INSERT INTO users (username, password, email, role_id, student_id, first_name, last_name) VALUES (?,?,?,?,?,?,?)')
               ->execute([$uname, password_hash($pw, PASSWORD_DEFAULT), trim($_POST['email'] ?? '') ?: null, $roleId,
                          (int)($_POST['student_id'] ?? 0) ?: null, $first, $last]);
            log_activity('Added user', 'System', (int)db()->lastInsertId(), $uname);
            flash('success', 'User created.');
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
            flash('warning', 'You cannot deactivate your own account.');
        } elseif ($id === $self && $roleId !== (int)$target['role_id']) {
            flash('warning', 'You cannot change your own role.');
        } elseif (!scalar('SELECT COUNT(*) FROM roles WHERE id=?', [$roleId])) {
            flash('danger', 'Choose a valid role.');
            $back = u('users/index.php?edit=' . $id);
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
        } elseif (strlen($pw) < 6) {
            flash('danger', 'The new password must be at least 6 characters.');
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

    redirect($back);
}

$edit = isset($_GET['edit']) ? row('SELECT * FROM users WHERE id=?', [(int)$_GET['edit']]) : null;
$showForm = $edit || isset($_GET['add']);
$roles = rows('SELECT * FROM roles ORDER BY id');
$students = rows("SELECT id, student_id, first_name, last_name FROM students WHERE status='Active' ORDER BY last_name");
$list = rows('SELECT u.*, r.label role_label, s.student_id linked_sid FROM users u
              JOIN roles r ON r.id=u.role_id LEFT JOIN students s ON s.id=u.student_id ORDER BY u.id');
$lockedUsers = [];
foreach (rows('SELECT username FROM login_attempts WHERE locked_until > NOW()') as $l) $lockedUsers[$l['username']] = true;

$totalUsers = count($list);
$activeUsers = count(array_filter($list, fn($x) => $x['status'] === 'Active'));
$inactiveUsers = $totalUsers - $activeUsers;
$lockedCount = count(array_filter($list, fn($x) => isset($lockedUsers[$x['username']])));

$page_title = 'Users';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="row g-3 mb-3">
  <div class="col-6 col-lg-3">
    <div class="card section-card h-100"><div class="card-body d-flex align-items-center gap-3 py-3">
      <i class="bi bi-people fs-3 text-orange"></i>
      <div><div class="fs-4 fw-bold text-navy lh-1"><?= $totalUsers ?></div><div class="text-muted small">Total users</div></div>
    </div></div>
  </div>
  <div class="col-6 col-lg-3">
    <div class="card section-card h-100"><div class="card-body d-flex align-items-center gap-3 py-3">
      <i class="bi bi-person-check fs-3 text-success"></i>
      <div><div class="fs-4 fw-bold text-navy lh-1"><?= $activeUsers ?></div><div class="text-muted small">Active</div></div>
    </div></div>
  </div>
  <div class="col-6 col-lg-3">
    <div class="card section-card h-100"><div class="card-body d-flex align-items-center gap-3 py-3">
      <i class="bi bi-person-dash fs-3 text-secondary"></i>
      <div><div class="fs-4 fw-bold text-navy lh-1"><?= $inactiveUsers ?></div><div class="text-muted small">Inactive</div></div>
    </div></div>
  </div>
  <div class="col-6 col-lg-3">
    <div class="card section-card h-100"><div class="card-body d-flex align-items-center gap-3 py-3">
      <i class="bi bi-lock fs-3 <?= $lockedCount ? 'text-warning' : 'text-muted' ?>"></i>
      <div><div class="fs-4 fw-bold text-navy lh-1"><?= $lockedCount ?></div><div class="text-muted small">Sign-in locked</div></div>
    </div></div>
  </div>
</div>

<?php if ($showForm): ?>
<div class="card section-card mb-3">
  <div class="card-header d-flex align-items-center">
    <i class="bi bi-person-plus me-2 text-orange"></i>
    <strong><?= $edit ? 'Edit user · ' . e($edit['username']) : 'Add user' ?></strong>
    <a class="btn btn-sm btn-outline-navy ms-auto" href="<?= u('users/index.php') ?>"><i class="bi bi-x-lg"></i> Close</a>
  </div>
  <div class="card-body">
    <form method="post" class="row g-4">
      <?= csrf_field() ?><input type="hidden" name="action" value="<?= $edit ? 'edit' : 'add' ?>">
      <?php if ($edit): ?><input type="hidden" name="id" value="<?= (int)$edit['id'] ?>"><?php endif; ?>

      <div class="col-lg-6">
        <div class="fw-semibold text-navy mb-2"><i class="bi bi-shield-lock me-2 text-orange"></i>Account</div>
        <div class="row g-3">
          <?php if (!$edit): ?>
          <div class="col-md-6">
            <label class="form-label small fw-semibold" for="fUsername">Username <span class="text-danger">*</span></label>
            <input type="text" id="fUsername" name="username" class="form-control form-control-sm" autocomplete="off" required autofocus>
          </div>
          <div class="col-md-6">
            <label class="form-label small fw-semibold" for="fPassword">Password <span class="text-danger">*</span></label>
            <div class="input-group input-group-sm">
              <input type="password" id="fPassword" name="password" class="form-control" minlength="6" autocomplete="new-password" required>
              <button type="button" class="btn btn-outline-secondary" data-pw-toggle="fPassword" aria-label="Show password"><i class="bi bi-eye"></i></button>
            </div>
            <div class="form-text xsmall">At least 6 characters.</div>
          </div>
          <?php else: ?>
          <div class="col-md-6">
            <label class="form-label small fw-semibold">Username</label>
            <input type="text" class="form-control form-control-sm" value="<?= e($edit['username']) ?>" disabled>
          </div>
          <div class="col-md-6">
            <label class="form-label small fw-semibold" for="fStatus">Status</label>
            <select id="fStatus" name="status" class="form-select form-select-sm">
              <option <?= $edit['status'] === 'Active' ? 'selected' : '' ?>>Active</option>
              <option <?= $edit['status'] === 'Inactive' ? 'selected' : '' ?>>Inactive</option>
            </select>
          </div>
          <?php endif; ?>
          <div class="col-12">
            <label class="form-label small fw-semibold" for="fRole">Role <span class="text-danger">*</span></label>
            <select id="fRole" name="role_id" class="form-select form-select-sm" required>
              <?php foreach ($roles as $r): ?>
              <option value="<?= (int)$r['id'] ?>" <?= (int)($edit['role_id'] ?? 0) === (int)$r['id'] ? 'selected' : '' ?>><?= e($r['label']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
      </div>

      <div class="col-lg-6">
        <div class="fw-semibold text-navy mb-2"><i class="bi bi-person-vcard me-2 text-orange"></i>Profile</div>
        <div class="row g-3">
          <div class="col-md-6">
            <label class="form-label small fw-semibold" for="fFirst">First name</label>
            <input type="text" id="fFirst" name="first_name" class="form-control form-control-sm" value="<?= e($edit['first_name'] ?? '') ?>">
          </div>
          <div class="col-md-6">
            <label class="form-label small fw-semibold" for="fLast">Last name</label>
            <input type="text" id="fLast" name="last_name" class="form-control form-control-sm" value="<?= e($edit['last_name'] ?? '') ?>">
          </div>
          <div class="col-md-6">
            <label class="form-label small fw-semibold" for="fEmail">Email</label>
            <input type="email" id="fEmail" name="email" class="form-control form-control-sm" value="<?= e($edit['email'] ?? '') ?>">
          </div>
          <div class="col-md-6">
            <label class="form-label small fw-semibold" for="fStudent">Linked student</label>
            <select id="fStudent" name="student_id" class="form-select form-select-sm">
              <option value="0">None</option>
              <?php $curSid = (int)($edit['student_id'] ?? 0);
              foreach ($students as $st): ?>
              <option value="<?= (int)$st['id'] ?>" <?= $curSid === (int)$st['id'] ? 'selected' : '' ?>><?= e($st['student_id'] . ' — ' . student_label($st)) ?></option>
              <?php endforeach; ?>
            </select>
            <div class="form-text xsmall">Used for student accounts.</div>
          </div>
        </div>
      </div>

      <div class="col-12 d-flex gap-2 justify-content-end border-top pt-3">
        <a class="btn btn-light btn-sm" href="<?= u('users/index.php') ?>">Cancel</a>
        <button class="btn btn-orange btn-sm"><i class="bi bi-check-lg"></i> <?= $edit ? 'Save changes' : 'Create user' ?></button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<div class="card section-card">
  <div class="card-header d-flex flex-wrap align-items-center gap-2">
    <i class="bi bi-people text-orange"></i><strong>System users</strong>
    <div class="ms-auto d-flex flex-wrap gap-2 align-items-center">
      <div class="input-group input-group-sm" style="width:220px">
        <span class="input-group-text bg-white"><i class="bi bi-search"></i></span>
        <input type="search" id="userSearch" class="form-control" placeholder="Search users" autocomplete="off">
      </div>
      <select id="userRole" class="form-select form-select-sm" style="width:auto">
        <option value="">All roles</option>
        <?php foreach ($roles as $r): ?><option value="<?= e(mb_strtolower($r['label'])) ?>"><?= e($r['label']) ?></option><?php endforeach; ?>
      </select>
      <select id="userStatus" class="form-select form-select-sm" style="width:auto">
        <option value="">Any status</option>
        <option value="active">Active</option>
        <option value="inactive">Inactive</option>
        <option value="locked">Locked</option>
      </select>
      <?php if (!$showForm): ?>
      <a class="btn btn-sm btn-orange" href="<?= u('users/index.php?add=1') ?>"><i class="bi bi-plus-lg"></i> Add user</a>
      <?php endif; ?>
    </div>
  </div>
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0" id="userTable">
      <thead><tr><th>User</th><th>Role</th><th>Linked student</th><th>Status</th><th>Last login</th><th class="text-end">Actions</th></tr></thead>
      <tbody>
      <?php foreach ($list as $usr):
          $full = trim(($usr['first_name'] ?? '') . ' ' . ($usr['last_name'] ?? ''));
          $ini = mb_strtoupper(mb_substr($usr['first_name'] ?? '', 0, 1) . mb_substr($usr['last_name'] ?? '', 0, 1)) ?: mb_strtoupper(mb_substr($usr['username'], 0, 2));
          $isLocked = isset($lockedUsers[$usr['username']]);
          $stateKey = $isLocked ? 'locked' : mb_strtolower($usr['status']);
      ?>
        <tr data-search="<?= e(mb_strtolower($usr['username'] . ' ' . $full . ' ' . ($usr['email'] ?? ''))) ?>"
            data-role="<?= e(mb_strtolower($usr['role_label'])) ?>" data-state="<?= e($stateKey) ?>" data-status="<?= e(mb_strtolower($usr['status'])) ?>">
          <td>
            <div class="d-flex align-items-center gap-2">
              <span class="rounded-circle d-inline-flex align-items-center justify-content-center fw-semibold text-white flex-shrink-0"
                    style="width:36px;height:36px;background:#0B1F3A;font-size:.74rem"><?= e($ini) ?></span>
              <div class="lh-sm">
                <div class="small fw-semibold text-navy"><?= e($usr['username']) ?><?= (int)$usr['id'] === $self ? ' <span class="badge badge-soft-primary rounded-pill ms-1">You</span>' : '' ?></div>
                <div class="xsmall text-muted"><?= e($full ?: ($usr['email'] ?: 'No name set')) ?></div>
              </div>
            </div>
          </td>
          <td><span class="role-chip role-chip-navy"><?= e($usr['role_label']) ?></span></td>
          <td class="small"><?= $usr['linked_sid'] ? e($usr['linked_sid'] . ' — ' . current_position((int)$usr['student_id'])) : '<span class="text-muted">Not linked</span>' ?></td>
          <td>
            <?= badge($usr['status']) ?>
            <?php if ($isLocked): ?><span class="badge badge-soft-warning rounded-pill ms-1"><i class="bi bi-lock me-1"></i>Locked</span><?php endif; ?>
          </td>
          <td class="small text-muted"><?= $usr['last_login'] ? dt_fmt($usr['last_login']) : 'Never' ?></td>
          <td class="text-end text-nowrap">
            <a class="btn btn-sm btn-light border" href="<?= u('users/index.php?edit=' . (int)$usr['id']) ?>" title="Edit user"><i class="bi bi-pencil"></i></a>
            <button class="btn btn-sm btn-light border" data-bs-toggle="modal" data-bs-target="#pwModal"
                    data-id="<?= (int)$usr['id'] ?>" data-uname="<?= e($usr['username']) ?>" title="Reset password"><i class="bi bi-key"></i></button>
            <?php if ($isLocked): ?>
            <form method="post" class="d-inline" data-confirm="Remove the sign-in lockout for <?= e($usr['username']) ?>?">
              <?= csrf_field() ?><input type="hidden" name="action" value="unlock"><input type="hidden" name="id" value="<?= (int)$usr['id'] ?>">
              <button class="btn btn-sm btn-warning"><i class="bi bi-unlock"></i> Unlock</button>
            </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      <tr id="userEmpty" class="<?= $list ? 'd-none' : '' ?>">
        <td colspan="6" class="text-center text-muted py-5">
          <i class="bi bi-search fs-2 d-block mb-2"></i>No users match your filters.
        </td>
      </tr>
      </tbody>
    </table>
  </div>
  <div class="card-footer bg-white small text-muted" id="userCount"><?= $totalUsers ?> user(s)</div>
</div>

<div class="modal fade" id="pwModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-sm"><div class="modal-content">
    <form method="post">
      <?= csrf_field() ?><input type="hidden" name="action" value="reset_pw"><input type="hidden" name="id" id="pwId">
      <div class="modal-header">
        <h6 class="modal-title"><i class="bi bi-key me-2 text-orange"></i>Reset password</h6>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <p class="small text-muted mb-3">Set a new password for <strong id="pwName" class="text-navy"></strong>.</p>
        <label class="form-label small fw-semibold" for="pwInput">New password</label>
        <div class="input-group input-group-sm">
          <input type="password" id="pwInput" name="password" class="form-control" minlength="6" autocomplete="new-password" required>
          <button type="button" class="btn btn-outline-secondary" data-pw-toggle="pwInput" aria-label="Show password"><i class="bi bi-eye"></i></button>
        </div>
        <div class="form-text xsmall">At least 6 characters.</div>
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
  });
  modal.addEventListener('shown.bs.modal', function () { document.getElementById('pwInput').focus(); });

  document.querySelectorAll('[data-pw-toggle]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var input = document.getElementById(btn.dataset.pwToggle), icon = btn.querySelector('i');
      var show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      icon.className = show ? 'bi bi-eye-slash' : 'bi bi-eye';
    });
  });

  var search = document.getElementById('userSearch'),
      role = document.getElementById('userRole'),
      state = document.getElementById('userStatus'),
      rows = Array.prototype.slice.call(document.querySelectorAll('#userTable tbody tr[data-search]')),
      empty = document.getElementById('userEmpty'),
      count = document.getElementById('userCount');
  function apply() {
    var q = search.value.trim().toLowerCase(), shown = 0;
    rows.forEach(function (tr) {
      var okState = !state.value || (state.value === 'locked' ? tr.dataset.state === 'locked' : tr.dataset.status === state.value);
      var ok = (!q || tr.dataset.search.indexOf(q) !== -1) && (!role.value || tr.dataset.role === role.value) && okState;
      tr.classList.toggle('d-none', !ok);
      if (ok) shown++;
    });
    empty.classList.toggle('d-none', shown > 0);
    count.textContent = shown + ' of ' + rows.length + ' user(s)';
  }
  search.addEventListener('input', apply);
  role.addEventListener('change', apply);
  state.addEventListener('change', apply);
})();
</script>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>