<?php
require_once __DIR__ . '/../../src/auth.php';
require_permission('system.manage');

$self = strtok($_SERVER['REQUEST_URI'], '?');
$validPerms = array_keys($PERM_DESCRIPTIONS);
$lockedRoles = RBAC_LOCKED_ROLES;
$warnPerms = ['system.manage' => 'Administrator-level: manages users, roles, backups and settings'];
$scopedPerms = ['officer.eventreg' => 'Assigned events only', 'officer.attendance' => 'Assigned events only'];

function role_slug(string $label): string {
    $s = strtolower(trim((string)preg_replace('/[^A-Za-z0-9]+/', '_', $label), '_'));
    return substr($s !== '' ? $s : 'role', 0, 36);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'save_role') {
            $id = (int)($_POST['id'] ?? 0);
            $label = trim((string)($_POST['label'] ?? ''));
            $perms = array_values(array_intersect($validPerms, array_map('strval', (array)($_POST['perms'] ?? []))));
            $role = $id ? row('SELECT * FROM roles WHERE id=?', [$id]) : null;

            if ($id && (!$role || $role['name'] === 'admin')) {
                flash('danger', 'That role cannot be edited.');
            } elseif (mb_strlen($label) < 2 || mb_strlen($label) > 80) {
                flash('danger', 'Role name must be 2 to 80 characters.');
            } elseif (scalar('SELECT COUNT(*) FROM roles WHERE LOWER(label)=LOWER(?) AND id<>?', [$label, $id])) {
                flash('danger', 'A role with that name already exists.');
            } elseif ($role && $role['name'] === ($_SESSION['role'] ?? '') && !in_array('system.manage', $perms, true) && in_array('system.manage', $ROLE_PERMISSIONS[$role['name']] ?? [], true)) {
                flash('danger', 'You cannot remove System management from your own role.');
            } else {
                $pdo = db();
                $pdo->beginTransaction();
                if ($role) {
                    $pdo->prepare('UPDATE roles SET label=? WHERE id=?')->execute([$label, $id]);
                } else {
                    $base = role_slug($label);
                    $slug = $base;
                    $n = 1;
                    while (scalar('SELECT COUNT(*) FROM roles WHERE name=?', [$slug])) {
                        $n++;
                        $slug = $base . '_' . $n;
                    }
                    $pdo->prepare('INSERT INTO roles (name, label) VALUES (?, ?)')->execute([$slug, $label]);
                    $id = (int)$pdo->lastInsertId();
                }
                $pdo->prepare('DELETE FROM role_permissions WHERE role_id=?')->execute([$id]);
                $ins = $pdo->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)');
                foreach ($perms as $p) {
                    $ins->execute([$id, $p]);
                }
                $pdo->commit();
                log_activity($role ? 'Updated role' : 'Created role', 'System', $id, $label . ' | ' . count($perms) . ' permissions: ' . implode(', ', $perms));
                flash('success', 'Role "' . $label . '" ' . ($role ? 'updated.' : 'created.'));
            }
        } elseif ($action === 'delete_role') {
            $id = (int)($_POST['id'] ?? 0);
            $role = row('SELECT * FROM roles WHERE id=?', [$id]);
            if (!$role || in_array($role['name'], $lockedRoles, true)) {
                flash('danger', 'That role cannot be deleted.');
            } elseif (scalar('SELECT COUNT(*) FROM users WHERE role_id=?', [$id])) {
                flash('danger', 'Reassign the users in this role before deleting it.');
            } else {
                $pdo = db();
                $pdo->beginTransaction();
                $pdo->prepare('DELETE FROM role_permissions WHERE role_id=?')->execute([$id]);
                $pdo->prepare('DELETE FROM roles WHERE id=?')->execute([$id]);
                $pdo->commit();
                log_activity('Deleted role', 'System', $id, $role['label']);
                flash('success', 'Role "' . $role['label'] . '" deleted.');
            }
        }
    } catch (Throwable $ex) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        error_log('Role save failed: ' . $ex->getMessage());
        flash('danger', 'The role could not be saved. Please try again.');
    }
    redirect($self);
}

$roles = rows('SELECT r.*, (SELECT COUNT(*) FROM users u WHERE u.role_id = r.id) AS user_count FROM roles r ORDER BY r.id');
$page_title = 'Roles & Permissions';
require_once __DIR__ . '/../../src/header.php';
?>
<style>
.rl-group{border:1px solid #e8ebf0;border-radius:12px;margin-bottom:10px;overflow:hidden}
.rl-group-head{background:#f6f7f9;padding:8px 12px;display:flex;align-items:center;gap:8px;font-weight:600;font-size:.84rem}
.rl-perm{display:flex;align-items:flex-start;gap:10px;padding:8px 12px;border-top:1px solid #f0f2f5;font-size:.84rem;cursor:pointer;margin:0}
.rl-perm:hover{background:#fffaf5}
.rl-perm code{font-size:.76rem}
.rl-perm small{display:block;color:#6b7280}
.rl-group-title{font-size:.7rem;font-weight:700;letter-spacing:.04em;text-transform:uppercase;color:#6b7280;margin:10px 0 4px}
.rl-modal .form-check-input:checked,.rl-modal .form-check-input:indeterminate{background-color:#F5821F;border-color:#F5821F}
.rl-modal .form-control:focus{border-color:#F5821F;box-shadow:0 0 0 .2rem rgba(245,130,31,.18)}
.rl-count{display:inline-block;font-size:.78rem;font-weight:700;color:#0B1F3A;background:#eef1f6;border-radius:999px;padding:.25rem .75rem}
</style>

<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
  <div class="small text-muted">Create roles and choose the duties each one can perform. Changes apply to every user in the role on their next page load.</div>
  <button type="button" class="btn btn-orange btn-sm ms-auto" data-role-open data-id="0" data-label="" data-name="" data-users="0" data-perms="[]"><i class="bi bi-plus-lg"></i> Add Role</button>
</div>

<div class="row g-3">
  <?php foreach ($roles as $r):
      $perms = $ROLE_PERMISSIONS[$r['name']] ?? [];
      $full = in_array('*', $perms, true);
      $isLocked = in_array($r['name'], $lockedRoles, true);
  ?>
  <div class="col-12 col-lg-6 col-xl-4">
    <div class="card section-card h-100">
      <div class="card-header d-flex align-items-center gap-2">
        <i class="bi bi-shield-lock text-orange"></i>
        <div class="lh-sm"><strong><?= e($r['label']) ?></strong><div class="xsmall text-muted"><code><?= e($r['name']) ?></code></div></div>
        <?php if ($full): ?><span class="badge badge-soft-warning rounded-pill ms-auto">Full Access</span>
        <?php else: ?><span class="badge text-bg-light border ms-auto"><?= count($perms) ?> duties</span><?php endif; ?>
      </div>
      <div class="card-body">
        <?php if ($full): ?>
          <ul class="list-unstyled mb-0 small"><li><i class="bi bi-check2-circle text-success me-2"></i>All modules — students, compliance, attendance, finance, audit, reports and system administration.</li></ul>
        <?php elseif (!$perms): ?>
          <div class="small text-muted">No duties assigned yet.</div>
        <?php else: foreach ($PERM_GROUPS as $g => $gp):
            $have = array_values(array_intersect($gp, $perms));
            if (!$have) { continue; } ?>
          <div class="rl-group-title"><?= e($g) ?></div>
          <ul class="list-unstyled mb-0 small">
            <?php foreach ($have as $p): ?>
              <li class="mb-1"><i class="bi bi-check2 text-success me-2"></i><?= e($PERM_DESCRIPTIONS[$p] ?? $p) ?></li>
            <?php endforeach; ?>
          </ul>
        <?php endforeach; endif; ?>
      </div>
      <div class="card-footer bg-transparent d-flex align-items-center gap-2">
        <span class="small text-muted"><i class="bi bi-people me-1"></i><?= (int)$r['user_count'] ?> user<?= (int)$r['user_count'] === 1 ? '' : 's' ?></span>
        <?php if ($r['name'] === 'admin'): ?>
          <span class="ms-auto small text-muted"><i class="bi bi-lock me-1"></i>Locked</span>
        <?php else: ?>
          <button type="button" class="btn btn-sm btn-outline-navy ms-auto" data-role-open data-id="<?= (int)$r['id'] ?>" data-label="<?= e($r['label']) ?>" data-name="<?= e($r['name']) ?>" data-users="<?= (int)$r['user_count'] ?>" data-perms="<?= e(json_encode(array_values($perms))) ?>"><i class="bi bi-pencil"></i> Edit</button>
          <?php if (!$isLocked): ?>
            <form method="post" class="m-0" onsubmit="return <?= (int)$r['user_count'] > 0 ? 'false' : "confirm('Delete this role?')" ?>">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="delete_role">
              <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
              <button class="btn btn-sm btn-outline-danger" <?= (int)$r['user_count'] > 0 ? 'disabled title="Reassign its users first"' : '' ?>><i class="bi bi-trash"></i></button>
            </form>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    </div>
  </div>
  <?php endforeach; ?>
</div>

<div class="modal fade rl-modal" id="roleModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable"><div class="modal-content">
  <form method="post" autocomplete="off" id="roleForm" class="d-flex flex-column overflow-hidden">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save_role">
    <input type="hidden" name="id" value="0">
    <div class="modal-header">
      <h6 class="modal-title" id="roleModalTitle">Add Role</h6>
      <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
    </div>
    <div class="modal-body">
      <div class="row g-3 mb-3">
        <div class="col-md-7">
          <label class="form-label small fw-semibold">Role / position name</label>
          <input type="text" name="label" class="form-control" maxlength="80" placeholder="e.g. Public Relations Officer" required>
        </div>
        <div class="col-md-5">
          <label class="form-label small fw-semibold">System key</label>
          <input type="text" class="form-control" id="roleSlug" readonly placeholder="Generated when saved">
        </div>
      </div>
      <div class="alert alert-warning small py-2 d-none" id="roleUsersNote"></div>
      <div class="d-flex align-items-center mb-2">
        <div class="fw-semibold small">Duties under this role</div>
        <span class="rl-count ms-auto" id="roleCount">0 selected</span>
      </div>
      <div class="d-flex flex-wrap gap-2 mb-2">
        <button type="button" class="btn btn-sm btn-outline-secondary" data-perm-all>Select all</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-perm-none>Clear</button>
      </div>
      <?php foreach ($PERM_GROUPS as $g => $gp): ?>
        <div class="rl-group">
          <div class="rl-group-head"><input type="checkbox" class="form-check-input mt-0" data-perm-group="<?= e($g) ?>"><?= e($g) ?><span class="badge text-bg-light ms-auto"><?= count($gp) ?></span></div>
          <?php foreach ($gp as $p): ?>
            <label class="rl-perm"><input type="checkbox" class="form-check-input mt-1 rl-cb" data-group="<?= e($g) ?>" name="perms[]" value="<?= e($p) ?>">
              <span><?= e($PERM_DESCRIPTIONS[$p] ?? $p) ?>
                <?php if (isset($warnPerms[$p])): ?><span class="badge text-bg-danger ms-1">Admin-level</span><small><?= e($warnPerms[$p]) ?></small><?php endif; ?>
                <?php if (isset($scopedPerms[$p])): ?><span class="badge text-bg-info ms-1"><?= e($scopedPerms[$p]) ?></span><small>Events are assigned per user under Officer Access.</small><?php endif; ?>
                <small><code><?= e($p) ?></code></small>
              </span>
            </label>
          <?php endforeach; ?>
        </div>
      <?php endforeach; ?>
      <div class="alert alert-danger small py-2 mt-2 mb-0 d-none" id="roleErr"></div>
    </div>
    <div class="modal-footer">
      <button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Cancel</button>
      <button type="submit" class="btn btn-orange btn-sm"><i class="bi bi-check2"></i> Save Role</button>
    </div>
  </form>
</div></div></div>

<script>
document.addEventListener('DOMContentLoaded', function () {
  var modalEl = document.getElementById('roleModal');
  document.body.appendChild(modalEl);
  var form = document.getElementById('roleForm');
  var cbs = Array.prototype.slice.call(form.querySelectorAll('.rl-cb'));
  var toggles = Array.prototype.slice.call(form.querySelectorAll('[data-perm-group]'));
  var err = document.getElementById('roleErr');

  function sync() {
    toggles.forEach(function (t) {
      var all = cbs.filter(function (c) { return c.dataset.group === t.dataset.permGroup; });
      var on = all.filter(function (c) { return c.checked; }).length;
      t.checked = on > 0 && on === all.length;
      t.indeterminate = on > 0 && on < all.length;
    });
    var n = cbs.filter(function (c) { return c.checked; }).length;
    document.getElementById('roleCount').textContent = n + ' selected';
  }

  document.addEventListener('click', function (e) {
    var open = e.target.closest('[data-role-open]');
    if (!open) { return; }
    var perms = [];
    try { perms = JSON.parse(open.dataset.perms || '[]'); } catch (x) { perms = []; }
    var isNew = open.dataset.id === '0';
    form.elements.id.value = open.dataset.id;
    form.elements.label.value = open.dataset.label;
    document.getElementById('roleSlug').value = open.dataset.name;
    document.getElementById('roleModalTitle').textContent = isNew ? 'Add Role' : 'Edit Role: ' + open.dataset.label;
    cbs.forEach(function (c) { c.checked = perms.indexOf(c.value) !== -1; });
    var note = document.getElementById('roleUsersNote');
    var users = parseInt(open.dataset.users || '0', 10);
    if (users > 0) {
      note.textContent = users + ' user' + (users === 1 ? ' is' : 's are') + ' in this role. Changes apply to them immediately.';
      note.classList.remove('d-none');
    } else {
      note.classList.add('d-none');
    }
    err.classList.add('d-none');
    sync();
    bootstrap.Modal.getOrCreateInstance(modalEl).show();
  });

  form.addEventListener('change', function (e) {
    if (e.target.classList.contains('rl-cb')) { sync(); }
    if (e.target.hasAttribute('data-perm-group')) {
      cbs.forEach(function (c) { if (c.dataset.group === e.target.dataset.permGroup) { c.checked = e.target.checked; } });
      sync();
    }
  });

  form.querySelector('[data-perm-all]').addEventListener('click', function () { cbs.forEach(function (c) { c.checked = true; }); sync(); });
  form.querySelector('[data-perm-none]').addEventListener('click', function () { cbs.forEach(function (c) { c.checked = false; }); sync(); });

  form.addEventListener('submit', function (e) {
    if (form.elements.label.value.trim().length < 2) {
      e.preventDefault();
      err.textContent = 'Enter a role name.';
      err.classList.remove('d-none');
    }
  });
});
</script>
<?php require_once __DIR__ . '/../../src/footer.php'; ?>
