<?php
require_once __DIR__ . '/includes/auth.php';

foreach (rows("SELECT id, password FROM users WHERE password LIKE 'PLAIN:%'") as $r) {
    $st = db()->prepare('UPDATE users SET password = ? WHERE id = ?');
    $st->execute([password_hash(substr($r['password'], 6), PASSWORD_DEFAULT), $r['id']]);
}

if (!empty($_SESSION['user_id'])) redirect(u('dashboard.php'));

$fbUrl    = 'https://www.facebook.com/comsoc.pcud';
$igUrl    = 'https://www.instagram.com/comsoc.pcud/';
$showDemo = true;   // set to false before going live to hide the demo account buttons
$logoMark = '<svg class="lp-logo" viewBox="0 0 128 128" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="COMSOC"><rect x="1.5" y="1.5" width="125" height="125" rx="30" fill="#13264a" stroke="#1d3a63" stroke-width="3"/><path d="M85.2 42.8A30 30 0 1 0 85.2 85.2" fill="none" stroke="#e8892a" stroke-width="13" stroke-linecap="round"/><path d="M85.2 42.8L62 64L85.2 85.2" fill="none" stroke="#fff" stroke-width="4.5" stroke-linecap="round" stroke-linejoin="round"/><circle cx="85.2" cy="42.8" r="8" fill="#3b6fe8" stroke="#13264a" stroke-width="3"/><circle cx="85.2" cy="85.2" r="8" fill="#3b6fe8" stroke="#13264a" stroke-width="3"/><circle cx="62" cy="64" r="6.5" fill="#fff" stroke="#13264a" stroke-width="3"/></svg>';

$bgFile = __DIR__ . '/assets/images/hero.jpg';
$bgUrl  = file_exists($bgFile) ? u('assets/images/hero.jpg') . '?v=' . filemtime($bgFile) : '';

$google = is_file(__DIR__ . '/includes/google_config.php') ? (require __DIR__ . '/includes/google_config.php') : [];
$googleOn = !empty($google['client_id']) && !empty($google['client_secret']);
$googleRedirect = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'] . $_SERVER['SCRIPT_NAME'];

const MAX_ATTEMPTS = 3;
const LOCK_STEPS = [2, 5, 10, 15, 30, 60];
const RESET_HOURS = 24;

function client_ip(): string {
    return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
}

function lock_minutes(int $attempts): int {
    $tier = max(1, $attempts - MAX_ATTEMPTS + 1);
    return LOCK_STEPS[min($tier, count(LOCK_STEPS)) - 1];
}

function lock_state(string $username): array {
    $row = row('SELECT attempts, locked_until, last_attempt FROM login_attempts WHERE username = ? AND ip_address = ?', [$username, client_ip()]);
    if (!$row) return ['attempts' => 0, 'locked' => false, 'until' => null];
    $locked = $row['locked_until'] !== null && strtotime($row['locked_until']) > time();
    if (!$locked && $row['last_attempt'] !== null && strtotime($row['last_attempt']) < time() - RESET_HOURS * 3600) {
        return ['attempts' => 0, 'locked' => false, 'until' => null];
    }
    return ['attempts' => (int)$row['attempts'], 'locked' => $locked, 'until' => $row['locked_until']];
}

function record_failure(string $username): int {
    $ip = client_ip();
    $state = lock_state($username);
    $attempts = $state['attempts'] + 1;
    $minutes = $attempts >= MAX_ATTEMPTS ? lock_minutes($attempts) : 0;
    $now = date('Y-m-d H:i:s');
    $lockedUntil = $minutes > 0 ? date('Y-m-d H:i:s', time() + $minutes * 60) : null;
    $st = db()->prepare('INSERT INTO login_attempts (username, ip_address, attempts, locked_until, last_attempt) VALUES (?,?,?,?,?)
                         ON DUPLICATE KEY UPDATE attempts=VALUES(attempts), locked_until=VALUES(locked_until), last_attempt=VALUES(last_attempt)');
    $st->execute([$username, $ip, $attempts, $lockedUntil, $now]);
    $totalFailures = (int)scalar('SELECT COUNT(*) FROM login_attempts WHERE username = ?', [$username]);
    if ($minutes > 0) {
        log_activity('Login lockout triggered', 'Auth', 0, $username . ' locked for ' . $minutes . ' minutes from IP ' . $ip . ' after ' . $attempts . ' failed attempts (' . $totalFailures . ' total across all IPs)');
        notify('admin', null, 'Sign-in lockout triggered',
            $username . ' was locked for ' . $minutes . ' minutes after ' . $attempts . ' failed sign-ins from IP ' . $ip . '. If this was not the account owner, you can unlock it under System → Users.',
            'bi-lock', 'users/index.php');
    } elseif ($totalFailures === 3) {
        notify('admin', null, 'Repeated failed sign-ins',
            $username . ' has had ' . $totalFailures . ' failed sign-in attempts from different IPs. No lockout yet. Monitoring.',
            'bi-exclamation-triangle', 'users/index.php');
    }
    return $minutes;
}

function clear_failures(string $username): void {
    db()->prepare('DELETE FROM login_attempts WHERE username = ?')->execute([$username]);
}

function complete_login(array $user, string $how = 'signed in.'): void {
    session_regenerate_id(true);
    $_SESSION['user_id']    = (int)$user['id'];
    $_SESSION['username']   = $user['username'];
    $_SESSION['role']       = $user['role_name'];
    $_SESSION['role_label'] = $user['role_label'];
    $_SESSION['student_id'] = $user['linked_student_id'] ? (int)$user['linked_student_id'] : null;
    $_SESSION['last_activity'] = time();
    db()->prepare('UPDATE users SET last_login = NOW() WHERE id = ?')->execute([$user['id']]);
    log_activity('Login', 'Auth', (int)$user['id'], $user['username'] . ' ' . $how);
    redirect(u('dashboard.php'));
}

function google_request(string $url, ?array $post = null, ?string $bearer = null): ?array {
    if (!function_exists('curl_init')) return null;
    $ch = curl_init($url);
    $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15];
    if ($post !== null) { $opts[CURLOPT_POST] = true; $opts[CURLOPT_POSTFIELDS] = http_build_query($post); }
    if ($bearer !== null) { $opts[CURLOPT_HTTPHEADER] = ['Authorization: Bearer ' . $bearer]; }
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    if ($body === false) { error_log('Google OAuth request failed: ' . curl_error($ch)); return null; }
    $data = json_decode($body, true);
    return is_array($data) ? $data : null;
}

 $error = '';
$gState = $_GET['state'] ?? null;
if (isset($_GET['google'])) {
    if (!$googleOn) {
        $error = 'Google sign-in is not set up yet. Add your Google client ID and secret in includes/google_config.php.';
    } else {
        $_SESSION['google_state'] = bin2hex(random_bytes(16));
        header('Location: https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
            'client_id' => $google['client_id'],
            'redirect_uri' => $googleRedirect,
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'state' => $_SESSION['google_state'],
            'prompt' => 'select_account',
        ]));
        exit;
    }
} elseif (is_string($gState) && (isset($_GET['code']) || isset($_GET['error']))) {
    $expected = (string)($_SESSION['google_state'] ?? '');
    unset($_SESSION['google_state']);
    if ($expected === '' || !hash_equals($expected, $gState)) {
        $error = 'Google sign-in expired. Please try again.';
    } elseif (!$googleOn || isset($_GET['error']) || !is_string($_GET['code'] ?? null)) {
        $error = 'Google sign-in was cancelled.';
    } else {
        $token = google_request('https://oauth2.googleapis.com/token', [
            'code' => $_GET['code'],
            'client_id' => $google['client_id'],
            'client_secret' => $google['client_secret'],
            'redirect_uri' => $googleRedirect,
            'grant_type' => 'authorization_code',
        ]);
        $info = !empty($token['access_token']) ? google_request('https://openidconnect.googleapis.com/v1/userinfo', null, $token['access_token']) : null;
        $mail = strtolower(trim((string)($info['email'] ?? '')));
        if ($mail === '' || empty($info['email_verified'])) {
            $error = 'We could not verify your Google account. Please try again or sign in with your password.';
        } else {
            $user = row('SELECT u.*, r.name role_name, r.label role_label, s.id linked_student_id
                         FROM users u
                         JOIN roles r ON r.id = u.role_id
                         LEFT JOIN students s ON s.id = u.student_id
                         WHERE LOWER(u.email) = ? OR LOWER(s.email) = ?
                         ORDER BY (LOWER(u.email) = ?) DESC LIMIT 1', [$mail, $mail, $mail]);
            if (!$user) {
                $error = 'No COMSOC account is linked to ' . $mail . '. Ask the administrator to add your PCU email to your account.';
            } elseif ($user['status'] !== 'Active') {
                $error = 'This account is inactive. Please contact the administrator.';
            } else {
                complete_login($user, 'signed in with Google.');
            }
        }
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    if ($username === '' || $password === '') {
        $error = 'Please enter both your username and password.';
    } else {
        $state = lock_state($username);
        if ($state['locked']) {
            $mins = max(1, (int)ceil((strtotime($state['until']) - time()) / 60));
            $error = 'Too many failed sign-in attempts from this device. Try again in ' . $mins . ' minute(s).';
        } else {
            $user = row('SELECT u.*, r.name role_name, r.label role_label, s.id linked_student_id
                         FROM users u
                         JOIN roles r ON r.id = u.role_id
                         LEFT JOIN students s ON s.id = u.student_id
                         WHERE u.username = ? LIMIT 1', [$username]);
            if (!$user || !password_verify($password, $user['password'])) {
                $lockMinutes = record_failure($username);
                $left = MAX_ATTEMPTS - lock_state($username)['attempts'];
                $error = $lockMinutes === 0
                    ? 'Invalid username or password. ' . $left . ' attempt(s) remaining before this device is temporarily blocked.'
                    : 'Too many failed attempts. Sign-ins from this device are blocked for ' . $lockMinutes . ' minute(s).';
            } elseif ($user['status'] !== 'Active') {
                $error = 'This account is inactive. Please contact the administrator.';
            } else {
                clear_failures($username);
                complete_login($user);
            }
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Sign in | COMSOC</title>
<link rel="icon" type="image/svg+xml" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 128 128'><rect width='128' height='128' rx='30' fill='%230b1f3a'/><path d='M85.2 42.8A30 30 0 1 0 85.2 85.2' fill='none' stroke='%23e8892a' stroke-width='13' stroke-linecap='round'/><path d='M85.2 42.8L62 64L85.2 85.2' fill='none' stroke='%23fff' stroke-width='4.5' stroke-linecap='round' stroke-linejoin='round'/><circle cx='85.2' cy='42.8' r='8' fill='%233b6fe8'/><circle cx='85.2' cy='85.2' r='8' fill='%233b6fe8'/><circle cx='62' cy='64' r='6.5' fill='%23fff'/></svg>">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Montserrat:ital,wght@0,800;0,900;1,800;1,900&display=swap" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Libre+Franklin:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Roboto:wght@500&display=swap" rel="stylesheet">
<link href="<?= u('assets/css/style.css') ?>?v=30" rel="stylesheet">
<style>
.lg-rule.lg-rule-tight { margin: 1.1rem 0 .8rem; }
.lg-google { display: flex; align-items: center; justify-content: center; gap: .75rem; width: 100%; height: 46px; background: #fff; border: 1px solid #dadce0; border-radius: 8px; color: #3c4043; font: 500 14px/1 Roboto, Arial, sans-serif; text-decoration: none; transition: background .15s, box-shadow .15s, border-color .15s; }
.lg-google:hover { background: #f8f9fa; border-color: #d2e3fc; color: #3c4043; box-shadow: 0 1px 2px rgba(60,64,67,.3), 0 1px 3px 1px rgba(60,64,67,.15); }
.lg-google:focus-visible { outline: 3px solid rgba(66,133,244,.4); outline-offset: 2px; }
.lg-google svg { flex: none; }
</style>
</head>
<body class="lg-body">
<div class="pg-veil arrive" id="pgVeil" aria-hidden="true">
  <?= $logoMark ?>
  <div class="pg-bar"></div>
  <div class="pg-text">Signing in</div>
</div>

<div class="lg-wrap">

  <aside class="lg-info"<?= $bgUrl ? ' style="--lg-bg:url(\'' . e($bgUrl) . '\')"' : '' ?>>
    <a class="lg-brand" data-pg href="<?= u('index.php') ?>">
      <?= $logoMark ?>
      <div class="lg-brand-text"><strong>COMSOC</strong><small>Computer Society</small></div>
    </a>

    <div class="lg-mid">
      <h1>Connecting <span>minds</span> in Computer Society</h1>
      <p class="lg-disc">Computer Engineering &middot; Computer Science &middot; Information Technology &middot; Multimedia Arts</p>
      <a class="lg-join" data-pg href="<?= u('index.php') . '#contact' ?>">Join us today</a>
    </div>

    <div class="lg-social">
      <a class="lg-tile" href="<?= e($igUrl) ?>" target="_blank" rel="noopener"><i class="bi bi-instagram"></i> Instagram <small>@comsoc.pcud</small></a>
      <a class="lg-tile" href="<?= e($fbUrl) ?>" target="_blank" rel="noopener"><i class="bi bi-facebook"></i> Facebook <small>comsoc.pcud</small></a>
      <a class="lg-tile" href="mailto:comsoc@pcu.edu.ph">Email <small>comsoc@pcu.edu.ph</small></a>
    </div>
  </aside>

  <main class="lg-form">
    <div class="lg-card">
      <div class="lg-label">Welcome back</div>
      <h2>Sign in</h2>
      <p class="lg-sub">For officers and student accounts</p>

      <?php if ($error): ?>
      <div class="lg-alert" role="alert"><?= e($error) ?></div>
      <?php endif; ?>

      <form method="post" id="loginForm">
        <?= csrf_field() ?>
        <div class="lg-field">
          <label for="loginUser">Username / Student ID</label>
          <input type="text" id="loginUser" name="username" autocomplete="username" required autofocus value="<?= e($_POST['username'] ?? '') ?>">
        </div>
        <div class="lg-field">
          <label for="loginPass">Password</label>
          <div class="lg-pw">
            <input type="password" id="loginPass" name="password" autocomplete="current-password" required>
            <button type="button" class="lg-pw-toggle" id="pwToggle" tabindex="-1" aria-label="Show password">Show</button>
          </div>
        </div>
        <button class="lg-submit" type="submit">Sign in</button>
      </form>

      <div class="lg-rule lg-rule-tight"><span>or</span></div>
      <a class="lg-google" href="<?= e($_SERVER['SCRIPT_NAME']) ?>?google=1">
        <svg width="18" height="18" viewBox="0 0 48 48" aria-hidden="true"><path fill="#EA4335" d="M24 9.5c3.54 0 6.71 1.22 9.21 3.6l6.85-6.85C35.9 2.38 30.47 0 24 0 14.62 0 6.51 5.38 2.56 13.22l7.98 6.19C12.43 13.72 17.74 9.5 24 9.5z"/><path fill="#4285F4" d="M46.98 24.55c0-1.57-.15-3.09-.38-4.55H24v9.02h12.94c-.58 2.96-2.26 5.48-4.78 7.18l7.73 6c4.51-4.18 7.09-10.36 7.09-17.65z"/><path fill="#FBBC05" d="M10.53 28.59c-.48-1.45-.76-2.99-.76-4.59s.27-3.14.76-4.59l-7.98-6.19C.92 16.46 0 20.12 0 24c0 3.88.92 7.54 2.56 10.78l7.97-6.19z"/><path fill="#34A853" d="M24 48c6.48 0 11.93-2.13 15.89-5.81l-7.73-6c-2.15 1.45-4.92 2.3-8.16 2.3-6.26 0-11.57-4.22-13.47-9.91l-7.98 6.19C6.51 42.62 14.62 48 24 48z"/></svg>
        <span>Sign in with Google</span>
      </a>

      <div class="lg-links">
        <a href="<?= u('forgot_password.php') ?>">Forgot your password?</a>
        <a href="<?= u('index.php') ?>" data-pg>Back to COMSOC home</a>
      </div>

      <?php if ($showDemo): ?>
      <div class="lg-rule"><span>Demo accounts</span></div>
      <div class="lg-chips">
        <button type="button" class="lg-chip" data-u="admin" data-p="admin123">Admin</button>
        <button type="button" class="lg-chip" data-u="compliance" data-p="compliance123">Compliance</button>
        <button type="button" class="lg-chip" data-u="attendance" data-p="attendance123">Attendance</button>
        <button type="button" class="lg-chip" data-u="finance" data-p="finance123">Finance</button>
        <button type="button" class="lg-chip" data-u="audit" data-p="audit123">Audit</button>
        <button type="button" class="lg-chip" data-u="student" data-p="student123">Student</button>
      </div>
      <?php endif; ?>
    </div>

    <div class="lg-social-m">
      <a href="<?= e($igUrl) ?>" target="_blank" rel="noopener">Instagram</a>
      <a href="<?= e($fbUrl) ?>" target="_blank" rel="noopener">Facebook</a>
      <a href="mailto:comsoc@pcu.edu.ph">Email</a>
    </div>
  </main>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
(function () {
  var veil = document.getElementById('pgVeil');
  function leave(signing) {
    if (!veil) return;
    veil.classList.remove('arrive');
    if (signing) veil.classList.add('signing');
    void veil.offsetWidth;
    veil.classList.add('on');
  }
  document.querySelectorAll('a[data-pg]').forEach(function (a) {
    a.addEventListener('click', function (e) {
      if (e.metaKey || e.ctrlKey || e.shiftKey || e.button !== 0 || a.target === '_blank') return;
      e.preventDefault();
      leave(false);
      var href = a.href;
      setTimeout(function () { window.location.href = href; }, 320);
    });
  });
  window.addEventListener('pageshow', function (e) {
    if (e.persisted && veil) { veil.classList.remove('on', 'signing'); veil.classList.add('arrive'); }
  });
  var pass = document.getElementById('loginPass');
  var toggle = document.getElementById('pwToggle');
  toggle.addEventListener('click', function () {
    var show = pass.type === 'password';
    pass.type = show ? 'text' : 'password';
    toggle.textContent = show ? 'Hide' : 'Show';
    toggle.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
  });
  document.getElementById('loginForm').addEventListener('submit', function () { leave(true); });
  document.querySelectorAll('.lg-chip').forEach(function (ch) {
    ch.addEventListener('click', function () {
      document.getElementById('loginUser').value = ch.dataset.u;
      pass.value = ch.dataset.p;
      ch.classList.add('active');
      setTimeout(function () { leave(true); document.getElementById('loginForm').submit(); }, 250);
    });
  });
})();
</script>
</body>
</html>