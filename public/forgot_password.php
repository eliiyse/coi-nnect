<?php
require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/upgrade.php';

 $page_title = 'Forgot Password';
 $schemaOk = ensure_security_schema();
if (!$schemaOk) {
    /* Degrade gracefully if the security columns are unavailable. */
    $schemaOk = (bool)db()->query("SHOW COLUMNS FROM users LIKE 'sec_question'")->fetch();
}

const PW_MAX_ATTEMPTS = 5;

function pw_attempts(int $uid): int {
    $a = $_SESSION['pw_att'] ?? null;
    return ($a && (int)$a['uid'] === $uid && (time() - (int)$a['ts']) < 1800) ? (int)$a['count'] : 0;
}
function pw_fail(int $uid): void {
    $_SESSION['pw_att'] = ['uid' => $uid, 'count' => pw_attempts($uid) + 1, 'ts' => time()];
}

 $step = 1; $user = null; $question = ''; $error = ''; $success = false;

if ($schemaOk && $_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'lookup') {
        $uname = trim($_POST['username'] ?? '');
        $user = row('SELECT * FROM users WHERE username = ? OR email = ? LIMIT 1', [$uname, $uname]);
        if (!$user || $user['status'] !== 'Active') {
            $error = 'No active account matches that username or email address.';
        } elseif (empty($user['sec_question']) || empty($user['sec_answer'])) {
            $error = 'This account has no security question set. Please contact the administrator to reset your password.';
        } else {
            $_SESSION['pw_user'] = (int)$user['id'];
            $_SESSION['pw_att'] = null;
            $step = 2;
        }
    }

    if ($action === 'answer') {
        $uid = (int)($_SESSION['pw_user'] ?? 0);
        $user = $uid ? row('SELECT * FROM users WHERE id = ?', [$uid]) : null;
        if (!$user) {
            $error = 'Your reset session expired. Please start again.';
        } elseif (pw_attempts($uid) >= PW_MAX_ATTEMPTS) {
            unset($_SESSION['pw_user']);
            $error = 'Too many incorrect answers. For your security, self-service reset is locked for 30 minutes. Please contact the administrator.';
            log_activity('Failed security answer (locked)', 'Auth', $uid, 'Reset locked: too many attempts.');
        } elseif (password_verify(normalize_answer($_POST['answer'] ?? ''), $user['sec_answer'])) {
            $_SESSION['pw_verified'] = $uid;
            $_SESSION['pw_att'] = null;
            $step = 3;
            log_activity('Passed security question', 'Auth', $uid, $user['username'] . ' verified their security answer.');
        } else {
            pw_fail($uid);
            log_activity('Failed security answer', 'Auth', $uid, 'Incorrect answer during password reset.');
            $left = PW_MAX_ATTEMPTS - pw_attempts($uid);
            $error = $left > 0
                ? 'Incorrect answer. ' . $left . ' attempt(s) remaining before this reset is locked.'
                : 'Too many incorrect answers. This reset is now locked for 30 minutes.';
            $step = 2;
        }
    }

    if ($action === 'reset') {
        $uid = (int)($_SESSION['pw_verified'] ?? 0);
        $user = $uid ? row('SELECT * FROM users WHERE id = ?', [$uid]) : null;
        $pw = $_POST['password'] ?? ''; $pw2 = $_POST['password2'] ?? '';
        if (!$user) { $error = 'Your reset session expired. Please start again.'; }
        elseif (password_problem($pw) !== null) { $error = password_problem($pw); $step = 3; }
        elseif ($pw !== $pw2) { $error = 'The passwords do not match.'; $step = 3; }
        else {
            db()->prepare('UPDATE users SET password = ? WHERE id = ?')->execute([password_hash($pw, PASSWORD_DEFAULT), $uid]);
            unset($_SESSION['pw_user'], $_SESSION['pw_verified'], $_SESSION['pw_att']);
            log_activity('Password reset via security question', 'Auth', $uid, $user['username'] . ' reset their own password.');
            $success = true; $step = 4;
        }
    }
}
if ($step === 2) $question = $question ?: ($user['sec_question'] ?? '');
?>
<!doctype html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Forgot Password &middot; COI-Nnect</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Libre+Franklin:wght@400;600;700;800&display=swap" rel="stylesheet">
<link href="<?= u('assets/css/style.css') ?>" rel="stylesheet">
</head><body class="login-page d-flex align-items-center justify-content-center p-4">
<div class="card shadow-sm" style="max-width:480px;width:100%">
  <div class="card-body p-4">
    <div class="d-flex align-items-center gap-2 mb-3">
      <div class="brand-mark">C</div>
      <div class="brand-name text-navy">COI-Nnect</div>
    </div>

    <?php if (!$schemaOk): ?>
      <h5 class="fw-bold text-navy">Forgot your password?</h5>
      <div class="alert alert-warning small py-2">Self-service password reset is currently unavailable.
        Please contact the System Administrator of <?= e(setting('org_name')) ?> to reset your password.</div>
      <a href="<?= u('login.php') ?>" class="small text-decoration-none"><i class="bi bi-arrow-left"></i> Back to sign in</a>

    <?php elseif ($success): ?>
      <div class="text-center py-2">
        <i class="bi bi-check-circle-fill text-success fs-1"></i>
        <h5 class="fw-bold text-navy mt-2">Password reset</h5>
        <p class="text-muted small mb-3">Your password has been changed successfully. You can now sign in with your new password.</p>
        <a class="btn btn-orange w-100" href="<?= u('login.php') ?>"><i class="bi bi-box-arrow-in-right"></i> Go to sign in</a>
      </div>

    <?php else: ?>
      <h5 class="fw-bold text-navy">Forgot your password?</h5>
      <p class="text-muted small">Reset it yourself by answering your security question.</p>

      <div class="d-flex gap-2 mb-3">
        <span class="step-chip <?= $step >= 1 ? 'active' : '' ?>">1 &middot; Identify</span>
        <span class="step-chip <?= $step >= 2 ? 'active' : '' ?>">2 &middot; Verify</span>
        <span class="step-chip <?= $step >= 3 ? 'active' : '' ?>">3 &middot; Reset</span>
      </div>

      <?php if ($error): ?><div class="alert alert-danger small py-2"><?= e($error) ?></div><?php endif; ?>

      <?php if ($step === 1): ?>
      <form method="post">
        <?= csrf_field() ?><input type="hidden" name="action" value="lookup">
        <div class="mb-3"><label class="form-label small fw-semibold">Username or Email</label>
          <input type="text" name="username" class="form-control form-control-sm" required autofocus value="<?= e($_POST['username'] ?? '') ?>"></div>
        <button class="btn btn-orange w-100">Continue <i class="bi bi-arrow-right"></i></button>
      </form>

      <?php elseif ($step === 2): ?>
      <form method="post">
        <?= csrf_field() ?><input type="hidden" name="action" value="answer">
        <div class="p-3 rounded mb-3" style="background:#f8fafc;border:1px solid #e6eaf0">
          <div class="xsmall text-uppercase text-muted fw-semibold">Security question</div>
          <div class="fw-semibold text-navy"><?= e($question) ?></div>
        </div>
        <div class="mb-3"><label class="form-label small fw-semibold">Your Answer <span class="text-muted fw-normal">(not case-sensitive)</span></label>
          <input type="text" name="answer" class="form-control form-control-sm" required autofocus autocomplete="off"></div>
        <button class="btn btn-orange w-100">Verify Answer</button>
      </form>

      <?php else: ?>
      <form method="post">
        <?= csrf_field() ?><input type="hidden" name="action" value="reset">
        <div class="mb-3"><label class="form-label small fw-semibold">New Password <span class="text-muted fw-normal">(min. 6 characters)</span></label>
          <input type="password" name="password" class="form-control form-control-sm" minlength="8" pattern="(?=.*[A-Za-z])(?=.*\d).{8,}" title="At least 8 characters with letters and numbers" required autofocus></div>
        <div class="mb-3"><label class="form-label small fw-semibold">Confirm New Password</label>
          <input type="password" name="password2" class="form-control form-control-sm" minlength="8" required></div>
        <button class="btn btn-orange w-100"><i class="bi bi-check-lg"></i> Reset Password</button>
      </form>
      <?php endif; ?>

      <hr>
      <a href="<?= u('login.php') ?>" class="small text-decoration-none"><i class="bi bi-arrow-left"></i> Back to sign in</a>
    <?php endif; ?>
  </div>
</div>
</body></html>