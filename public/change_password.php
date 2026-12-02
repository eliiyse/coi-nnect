<?php
require_once __DIR__ . '/../src/auth.php';
require_login();
$user = current_user();
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $current = $_POST['current'] ?? '';
    $new = $_POST['new'] ?? '';
    $confirm = $_POST['confirm'] ?? '';
    if (!password_verify($current, $user['password'])) $errors[] = 'Your current password is incorrect.';
    elseif (password_problem($new) !== null)              $errors[] = password_problem($new);
    elseif ($new === $current)                           $errors[] = 'The new password must be different from the current one.';
    elseif ($new !== $confirm)                           $errors[] = 'The new passwords do not match.';
    else {
        db()->prepare('UPDATE users SET password = ? WHERE id = ?')
           ->execute([password_hash($new, PASSWORD_DEFAULT), $user['id']]);
        session_regenerate_id(true);
        log_activity('Changed password', 'Auth', (int)$user['id'], $user['username'] . ' changed their own password.');
        flash('success', 'Your password was changed.');
        redirect(u('dashboard.php'));
    }
}

$page_title = 'Change Password';
require_once __DIR__ . '/../src/header.php';
?>
<style>
.pw-field { position: relative; }
.pw-field .form-control { padding-right: 2.75rem; }
.pw-field .pw-eye { position: absolute; top: 0; right: 0; height: 100%; width: 2.75rem; border: 0; background: transparent; color: #8a94a3; }
.pw-field .pw-eye:hover { color: #0B1F3A; }
.pw-rule { display: inline-flex; align-items: center; gap: .35rem; font-size: .75rem; padding: .25rem .6rem; border-radius: 999px; border: 1px solid #e3e6eb; color: #7b8594; background: #fff; transition: all .15s ease; }
.pw-rule.ok { border-color: #b7e0c4; background: #eaf7ee; color: #1e7a3d; }
.pw-bar { height: 5px; border-radius: 999px; background: #eceef2; overflow: hidden; }
.pw-bar > div { height: 100%; width: 0; transition: width .2s ease, background-color .2s ease; }
</style>

<div class="mx-auto" style="max-width:480px">
  <div class="card section-card">
    <div class="card-body p-4">
      <div class="text-center mb-4">
        <span class="d-inline-flex align-items-center justify-content-center rounded-circle bg-warning bg-opacity-10 text-orange mb-3" style="width:56px;height:56px">
          <i class="bi bi-shield-lock fs-3"></i>
        </span>
        <h5 class="fw-bold text-navy mb-1">Update your password</h5>
        <p class="text-muted small mb-0">Signed in as <strong class="text-navy"><?= e($user['username']) ?></strong>. Pick something you don't use anywhere else.</p>
      </div>

      <?php if ($errors): ?>
      <div class="alert alert-danger small py-2 d-flex gap-2 align-items-start" role="alert">
        <i class="bi bi-exclamation-triangle mt-1"></i>
        <div><?php foreach ($errors as $er): ?><div><?= e($er) ?></div><?php endforeach; ?></div>
      </div>
      <?php endif; ?>

      <form method="post" novalidate>
        <?= csrf_field() ?>

        <div class="mb-3">
          <label class="form-label small fw-semibold" for="pwCurrent">Current password</label>
          <div class="pw-field">
            <input type="password" id="pwCurrent" name="current" class="form-control" autocomplete="current-password" required autofocus>
            <button type="button" class="pw-eye" data-pw-toggle="pwCurrent" aria-label="Show password"><i class="bi bi-eye"></i></button>
          </div>
        </div>

        <hr class="my-4">

        <div class="mb-3">
          <label class="form-label small fw-semibold" for="pwNew">New password</label>
          <div class="pw-field">
            <input type="password" id="pwNew" name="new" class="form-control" minlength="8" pattern="(?=.*[A-Za-z])(?=.*\d).{8,}" title="At least 8 characters with letters and numbers" autocomplete="new-password" required>
            <button type="button" class="pw-eye" data-pw-toggle="pwNew" aria-label="Show password"><i class="bi bi-eye"></i></button>
          </div>
          <div class="d-flex align-items-center gap-2 mt-2">
            <div class="pw-bar flex-grow-1"><div id="pwBar"></div></div>
            <span class="xsmall fw-semibold text-muted" id="pwLabel" style="min-width:48px;text-align:right">&nbsp;</span>
          </div>
          <div class="d-flex flex-wrap gap-2 mt-3">
            <span class="pw-rule" data-rule="len"><i class="bi bi-check2"></i>8+ characters</span>
            <span class="pw-rule" data-rule="diff"><i class="bi bi-check2"></i>Not your current one</span>
            <span class="pw-rule" data-rule="mix"><i class="bi bi-check2"></i>Letters &amp; numbers</span>
          </div>
        </div>

        <div class="mb-4">
          <label class="form-label small fw-semibold" for="pwConfirm">Confirm new password</label>
          <div class="pw-field">
            <input type="password" id="pwConfirm" name="confirm" class="form-control" minlength="8" autocomplete="new-password" required>
            <button type="button" class="pw-eye" data-pw-toggle="pwConfirm" aria-label="Show password"><i class="bi bi-eye"></i></button>
          </div>
          <div class="xsmall mt-2" id="pwMatch" style="min-height:1rem">&nbsp;</div>
        </div>

        <button class="btn btn-orange w-100 py-2 fw-semibold"><i class="bi bi-check-lg me-1"></i> Update password</button>
        <div class="text-center mt-3"><a class="small text-muted text-decoration-none" href="<?= u('dashboard.php') ?>">Cancel</a></div>
      </form>
    </div>
  </div>
</div>

<script>
(function () {
  var cur = document.getElementById('pwCurrent'),
      nw = document.getElementById('pwNew'),
      cf = document.getElementById('pwConfirm'),
      bar = document.getElementById('pwBar'),
      label = document.getElementById('pwLabel'),
      match = document.getElementById('pwMatch');

  document.querySelectorAll('[data-pw-toggle]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var input = document.getElementById(btn.dataset.pwToggle), icon = btn.querySelector('i');
      var show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      icon.className = show ? 'bi bi-eye-slash' : 'bi bi-eye';
    });
  });

  function setRule(name, ok) {
    document.querySelector('[data-rule="' + name + '"]').classList.toggle('ok', ok);
  }

  function update() {
    var v = nw.value, score = 0;
    var len = v.length >= 8, diff = v !== '' && v !== cur.value, mix = /[A-Za-z]/.test(v) && /\d/.test(v);
    if (len) score++;
    if (v.length >= 10) score++;
    if (mix) score++;
    if (/[A-Z]/.test(v) && /[a-z]/.test(v)) score++;
    var levels = [['', 0, '#eceef2'], ['Weak', 25, '#dc3545'], ['Fair', 50, '#f0a020'], ['Good', 75, '#2f8fd8'], ['Strong', 100, '#2e9e57']];
    var lv = v ? levels[Math.max(1, score)] : levels[0];
    bar.style.width = lv[1] + '%';
    bar.style.backgroundColor = lv[2];
    label.textContent = lv[0] || '\u00a0';
    label.style.color = lv[0] ? lv[2] : '';

    setRule('len', len);
    setRule('diff', diff);
    setRule('mix', mix);

    if (!cf.value) { match.innerHTML = '&nbsp;'; match.className = 'xsmall mt-2'; }
    else if (cf.value === v) { match.innerHTML = '<i class="bi bi-check-circle-fill me-1"></i>Passwords match'; match.className = 'xsmall mt-2 text-success'; }
    else { match.innerHTML = '<i class="bi bi-x-circle-fill me-1"></i>Passwords don\u2019t match yet'; match.className = 'xsmall mt-2 text-danger'; }
  }

  [cur, nw, cf].forEach(function (el) { el.addEventListener('input', update); });
  update();
})();
</script>
<?php require_once __DIR__ . '/../src/footer.php'; ?>