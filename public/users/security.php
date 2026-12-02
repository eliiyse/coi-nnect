<?php
require_once __DIR__ . '/../../src/auth.php';
require_once __DIR__ . '/../../src/upgrade.php';
require_permission('system.manage');

if (!ensure_security_schema()) {
    flash('danger', 'The security-question feature could not be initialized (database columns missing or not writable).');
    redirect(u('users/index.php'));
}

$PRESETS = [
    'What is the name of your college?',
    "What is your mother's maiden name?",
    'What was the name of your first pet?',
    'What elementary school did you attend?',
    'What is the title of your favorite book?',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    $uid = (int)($_POST['id'] ?? 0);
    $target = row('SELECT u.*, r.label FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ?', [$uid]);

    if ($action === 'set' && $target) {
        $question = ($_POST['question'] ?? '') === '__custom' ? trim($_POST['custom_question'] ?? '') : trim($_POST['question'] ?? '');
        $answer = trim($_POST['answer'] ?? '');
        if ($question === '' || mb_strlen($question) > 160) {
            flash('danger', 'Enter a security question of up to 160 characters.');
        } elseif (mb_strlen($answer) < 2) {
            flash('danger', 'The answer must be at least 2 characters.');
        } else {
            db()->prepare('UPDATE users SET sec_question = ?, sec_answer = ? WHERE id = ?')
               ->execute([$question, password_hash(normalize_answer($answer), PASSWORD_DEFAULT), $uid]);
            log_activity('Set security question', 'System', $uid, 'Security question set for ' . $target['username'] . '.');
            flash('success', 'Security question saved for ' . e($target['username']) . '.');
        }
    }

    if ($action === 'remove' && $target) {
        db()->prepare('UPDATE users SET sec_question = NULL, sec_answer = NULL WHERE id = ?')->execute([$uid]);
        log_activity('Removed security question', 'System', $uid, 'Security question removed for ' . $target['username'] . '.');
        flash('success', 'Security question removed for ' . e($target['username']) . '. They must now contact an administrator to reset their password.');
    }

    redirect(u('users/security.php'));
}

$list = rows('SELECT u.*, r.label role_label FROM users u JOIN roles r ON r.id = u.role_id ORDER BY u.id');
$total = count($list);
$enabled = count(array_filter($list, fn($x) => !empty($x['sec_question'])));
$pct = $total ? (int)round($enabled / $total * 100) : 0;

$page_title = 'Security Questions';
require_once __DIR__ . '/../../src/header.php';
?>

<div class="row g-3 mb-3">
  <div class="col-lg-8">
    <div class="card section-card h-100"><div class="card-body d-flex gap-3">
      <i class="bi bi-patch-question fs-2 text-orange"></i>
      <div>
        <div class="fw-semibold text-navy mb-1">Self-service password recovery</div>
        <div class="small text-muted">A security question lets a user reset their own password from the <strong>Forgot Password</strong> page.
          Answers are stored hashed (bcrypt) and compared without case sensitivity. Users without one must ask an administrator to reset their password.</div>
      </div>
    </div></div>
  </div>
  <div class="col-lg-4">
    <div class="card section-card h-100"><div class="card-body">
      <div class="d-flex justify-content-between align-items-baseline mb-2">
        <span class="small fw-semibold text-navy">Coverage</span>
        <span class="small text-muted"><?= $enabled ?> of <?= $total ?> users</span>
      </div>
      <div class="progress" style="height:8px" role="progressbar" aria-valuenow="<?= $pct ?>" aria-valuemin="0" aria-valuemax="100">
        <div class="progress-bar bg-success" style="width:<?= $pct ?>%"></div>
      </div>
      <div class="fs-4 fw-bold text-navy mt-2 lh-1"><?= $pct ?>%</div>
    </div></div>
  </div>
</div>

<div class="card section-card">
  <div class="card-header d-flex flex-wrap align-items-center gap-2">
    <i class="bi bi-shield-check text-orange"></i><strong>User security questions</strong>
    <div class="ms-auto d-flex flex-wrap gap-2">
      <div class="input-group input-group-sm" style="width:220px">
        <span class="input-group-text bg-white"><i class="bi bi-search"></i></span>
        <input type="search" id="secSearch" class="form-control" placeholder="Search users" autocomplete="off">
      </div>
      <select id="secFilter" class="form-select form-select-sm" style="width:auto">
        <option value="">All users</option>
        <option value="enabled">Enabled</option>
        <option value="disabled">Not set</option>
      </select>
    </div>
  </div>
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0" id="secTable">
      <thead><tr><th>User</th><th>Role</th><th>Security question</th><th>Status</th><th class="text-end">Actions</th></tr></thead>
      <tbody>
      <?php foreach ($list as $usr):
          $set = !empty($usr['sec_question']);
          $ini = mb_strtoupper(mb_substr($usr['first_name'] ?? '', 0, 1) . mb_substr($usr['last_name'] ?? '', 0, 1)) ?: mb_strtoupper(mb_substr($usr['username'], 0, 2));
      ?>
        <tr data-search="<?= e(mb_strtolower($usr['username'] . ' ' . $usr['role_label'] . ' ' . ($usr['sec_question'] ?? ''))) ?>" data-state="<?= $set ? 'enabled' : 'disabled' ?>">
          <td>
            <div class="d-flex align-items-center gap-2">
              <span class="rounded-circle d-inline-flex align-items-center justify-content-center fw-semibold text-white flex-shrink-0"
                    style="width:34px;height:34px;background:#0B1F3A;font-size:.72rem"><?= e($ini) ?></span>
              <span class="small fw-semibold text-navy"><?= e($usr['username']) ?></span>
            </div>
          </td>
          <td><span class="role-chip role-chip-navy"><?= e($usr['role_label']) ?></span></td>
          <td class="small"><?= $set ? e($usr['sec_question']) : '<span class="text-muted">Not set</span>' ?></td>
          <td><?= $set ? '<span class="badge badge-soft-success rounded-pill"><i class="bi bi-check2-circle me-1"></i>Enabled</span>' : '<span class="badge badge-soft-secondary rounded-pill">Disabled</span>' ?></td>
          <td class="text-end text-nowrap">
            <button class="btn btn-sm btn-orange" data-bs-toggle="modal" data-bs-target="#secModal"
                    data-id="<?= (int)$usr['id'] ?>" data-uname="<?= e($usr['username']) ?>" data-q="<?= e($usr['sec_question'] ?? '') ?>">
              <i class="bi bi-pencil"></i> <?= $set ? 'Change' : 'Set' ?></button>
            <?php if ($set): ?>
            <form method="post" class="d-inline" data-confirm="Remove the security question for <?= e($usr['username']) ?>? They will no longer be able to reset their own password.">
              <?= csrf_field() ?><input type="hidden" name="action" value="remove"><input type="hidden" name="id" value="<?= (int)$usr['id'] ?>">
              <button class="btn btn-sm btn-outline-danger"><i class="bi bi-x-lg"></i> Remove</button>
            </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      <tr id="secEmpty" class="<?= $list ? 'd-none' : '' ?>">
        <td colspan="5" class="text-center text-muted py-5"><i class="bi bi-search fs-2 d-block mb-2"></i>No users match your filters.</td>
      </tr>
      </tbody>
    </table>
  </div>
  <div class="card-footer bg-white small text-muted" id="secCount"><?= $total ?> user(s)</div>
</div>

<style>
.mx-content{border:0;border-radius:16px;overflow:hidden;background:#fff;box-shadow:0 28px 70px rgba(11,31,58,.4)}
.mx-head{display:grid;grid-template-columns:44px minmax(0,1fr) 36px;align-items:center;column-gap:14px;padding:18px 18px 18px 22px;background:#0B1F3A;border-bottom:3px solid #F5821F}
.mx-head-icon{display:flex;align-items:center;justify-content:center;width:44px;height:44px;border-radius:12px;background:rgba(245,130,31,.16)}
.mx-head-icon .bi{font-size:1.3rem;color:#F5821F!important}
.mx-title{margin:0;font-size:1.05rem;font-weight:700;line-height:1.2;color:#fff}
.mx-sub{margin:3px 0 0;font-size:.78rem;line-height:1.3;color:#a9b6c9}
.mx-sub span{color:#fff;font-weight:600}
.mx-close{appearance:none;-webkit-appearance:none;box-sizing:border-box;display:inline-flex;align-items:center;justify-content:center;width:36px;height:36px;margin:0;padding:0;border:0;border-radius:10px;background:rgba(255,255,255,.1);font:inherit;cursor:pointer;transition:background-color .15s ease}
.mx-close .bi{font-size:.95rem;color:#fff!important}
.mx-close:hover{background:rgba(255,255,255,.22)}
.mx-close:focus-visible{outline:2px solid #F5821F;outline-offset:2px}
.mx-body{padding:22px}
.mx-foot{display:flex;justify-content:flex-end;gap:.5rem;padding:14px 22px;background:#f8f9fb;border-top:1px solid #e4e8ee}
#secModal .form-control:focus,#secModal .form-select:focus{border-color:#F5821F;box-shadow:0 0 0 .2rem rgba(245,130,31,.18)}
@media (prefers-reduced-motion:reduce){.mx-close{transition:none}}
</style>

<div class="modal fade" id="secModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered"><div class="modal-content mx-content">
    <form method="post">
      <?= csrf_field() ?><input type="hidden" name="action" value="set"><input type="hidden" name="id" id="secId">
      <div class="mx-head"><span class="mx-head-icon"><i class="bi bi-patch-question"></i></span><div><h6 class="mx-title">Security question</h6><p class="mx-sub">Recovery question for <span id="secUname"></span></p></div><button type="button" class="mx-close" data-bs-dismiss="modal" aria-label="Close"><i class="bi bi-x-lg"></i></button></div>
      <div class="mx-body">
        <div class="mb-3">
          <label class="form-label small fw-semibold" for="secQ">Question</label>
          <select name="question" id="secQ" class="form-select form-select-sm">
            <?php foreach ($PRESETS as $q): ?><option value="<?= e($q) ?>"><?= e($q) ?></option><?php endforeach; ?>
            <option value="__custom">Write my own question</option>
          </select>
        </div>
        <div class="mb-3 d-none" id="customWrap">
          <label class="form-label small fw-semibold" for="secCustom">Custom question</label>
          <input type="text" name="custom_question" id="secCustom" class="form-control form-control-sm" maxlength="160">
          <div class="form-text xsmall">Up to 160 characters.</div>
        </div>
        <div>
          <label class="form-label small fw-semibold" for="secAnswer">Answer <span class="text-muted fw-normal">(not case-sensitive)</span></label>
          <div class="input-group input-group-sm">
            <input type="password" name="answer" id="secAnswer" class="form-control" minlength="2" autocomplete="off" required placeholder="e.g., College of Informatics">
            <button type="button" class="btn btn-outline-secondary" id="secAnswerToggle" aria-label="Show answer"><i class="bi bi-eye"></i></button>
          </div>
          <div class="form-text xsmall">Saving replaces any existing answer.</div>
        </div>
      </div>
      <div class="mx-foot">
        <button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Cancel</button>
        <button class="btn btn-orange btn-sm"><i class="bi bi-check-lg"></i> Save question</button>
      </div>
    </form>
  </div></div>
</div>

<script>
(function () {
  var modal = document.getElementById('secModal'),
      sel = document.getElementById('secQ'),
      wrap = document.getElementById('customWrap'),
      custom = document.getElementById('secCustom'),
      answer = document.getElementById('secAnswer'),
      toggle = document.getElementById('secAnswerToggle');

  function syncCustom() {
    var isCustom = sel.value === '__custom';
    wrap.classList.toggle('d-none', !isCustom);
    custom.required = isCustom;
  }

  modal.addEventListener('show.bs.modal', function (e) {
    var b = e.relatedTarget, q = b.dataset.q || '', found = false;
    document.getElementById('secId').value = b.dataset.id;
    document.getElementById('secUname').textContent = b.dataset.uname;
    for (var i = 0; i < sel.options.length; i++) {
      if (sel.options[i].value === q) { sel.selectedIndex = i; found = true; break; }
    }
    if (!found) sel.selectedIndex = q ? sel.options.length - 1 : 0;
    custom.value = !found && q ? q : '';
    answer.value = '';
    answer.type = 'password';
    toggle.querySelector('i').className = 'bi bi-eye';
    syncCustom();
  });
  modal.addEventListener('shown.bs.modal', function () { answer.focus(); });
  sel.addEventListener('change', syncCustom);
  toggle.addEventListener('click', function () {
    var show = answer.type === 'password';
    answer.type = show ? 'text' : 'password';
    toggle.querySelector('i').className = show ? 'bi bi-eye-slash' : 'bi bi-eye';
  });

  var search = document.getElementById('secSearch'),
      filter = document.getElementById('secFilter'),
      rows = Array.prototype.slice.call(document.querySelectorAll('#secTable tbody tr[data-search]')),
      empty = document.getElementById('secEmpty'),
      count = document.getElementById('secCount');
  function apply() {
    var q = search.value.trim().toLowerCase(), shown = 0;
    rows.forEach(function (tr) {
      var ok = (!q || tr.dataset.search.indexOf(q) !== -1) && (!filter.value || tr.dataset.state === filter.value);
      tr.classList.toggle('d-none', !ok);
      if (ok) shown++;
    });
    empty.classList.toggle('d-none', shown > 0);
    count.textContent = shown + ' of ' + rows.length + ' user(s)';
  }
  search.addEventListener('input', apply);
  filter.addEventListener('change', apply);
})();
</script>
<?php require_once __DIR__ . '/../../src/footer.php'; ?>