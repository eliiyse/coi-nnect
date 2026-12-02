<?php
require_once __DIR__ . '/src/auth.php';

foreach (rows("SELECT id, password FROM users WHERE password LIKE 'PLAIN:%'") as $r) {
    $st = db()->prepare('UPDATE users SET password = ? WHERE id = ?');
    $st->execute([password_hash(substr($r['password'], 6), PASSWORD_DEFAULT), $r['id']]);
}

if (!empty($_SESSION['user_id'])) redirect(u('dashboard.php'));

$fbUrl    = 'https://www.facebook.com/comsoc.pcud';
$igUrl    = 'https://www.instagram.com/comsoc.pcud/';
$showDemo = env_bool('SHOW_DEMO_LOGINS', true);
$logoMark = '<svg class="lp-logo" viewBox="0 0 128 128" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="COMSOC"><rect x="1.5" y="1.5" width="125" height="125" rx="30" fill="#13264a" stroke="#1d3a63" stroke-width="3"/><path d="M85.2 42.8A30 30 0 1 0 85.2 85.2" fill="none" stroke="#e8892a" stroke-width="13" stroke-linecap="round"/><path d="M85.2 42.8L62 64L85.2 85.2" fill="none" stroke="#fff" stroke-width="4.5" stroke-linecap="round" stroke-linejoin="round"/><circle cx="85.2" cy="42.8" r="8" fill="#3b6fe8" stroke="#13264a" stroke-width="3"/><circle cx="85.2" cy="85.2" r="8" fill="#3b6fe8" stroke="#13264a" stroke-width="3"/><circle cx="62" cy="64" r="6.5" fill="#fff" stroke="#13264a" stroke-width="3"/></svg>';

$bgFile = __DIR__ . '/assets/images/hero.jpg';
$bgUrl  = file_exists($bgFile) ? u('assets/images/hero.jpg') . '?v=' . filemtime($bgFile) : '';

$google = require __DIR__ . '/config/google.php';
$googleOn = !empty($google['client_id']) && !empty($google['client_secret']);
$googleRedirect = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'] . $_SERVER['SCRIPT_NAME'];
$isLocalHost = in_array(strtolower(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? '')), ['localhost', '127.0.0.1', '[::1]'], true);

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

function google_ca_bundle(): ?string {
    $candidates = [
        ini_get('curl.cainfo'),
        ini_get('openssl.cafile'),
        __DIR__ . '/../config/cacert.pem',
        'C:/xampp/php/extras/ssl/cacert.pem',
        'C:/xampp/apache/bin/curl-ca-bundle.crt',
        'C:/laragon/etc/ssl/cacert.pem',
        '/etc/ssl/certs/ca-certificates.crt',
        '/etc/pki/tls/certs/ca-bundle.crt',
    ];
    foreach ($candidates as $c) {
        if (is_string($c) && $c !== '' && is_file($c)) return $c;
    }
    return null;
}

function google_request(string $url, ?array $post = null, ?string $bearer = null): array {
    if (!function_exists('curl_init')) {
        return ['_local_error' => 'The PHP cURL extension is not enabled. Enable extension=curl in php.ini and restart Apache.'];
    }
    $ch = curl_init($url);
    $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 10];
    $ca = google_ca_bundle();
    if ($ca !== null) { $opts[CURLOPT_CAINFO] = $ca; }
    if ($post !== null) { $opts[CURLOPT_POST] = true; $opts[CURLOPT_POSTFIELDS] = http_build_query($post); }
    if ($bearer !== null) { $opts[CURLOPT_HTTPHEADER] = ['Authorization: Bearer ' . $bearer]; }
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    if ($body === false) {
        $err = curl_error($ch);
        curl_close($ch);
        error_log('Google OAuth request failed: ' . $err);
        return ['_local_error' => $err];
    }
    curl_close($ch);
    $data = json_decode($body, true);
    return is_array($data) ? $data : ['_local_error' => 'Unexpected response from Google.'];
}

 $error = '';
$gState = $_GET['state'] ?? null;
if (isset($_GET['google'])) {
    if (!$googleOn) {
        $error = 'Google sign-in is not set up yet. Set GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET in your .env file.';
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
        $info = !empty($token['access_token']) ? google_request('https://openidconnect.googleapis.com/v1/userinfo', null, $token['access_token']) : [];
        $mail = strtolower(trim((string)($info['email'] ?? '')));
        $verified = filter_var($info['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($mail === '' || !$verified) {
            $error = 'We could not verify your Google account. Please try again or sign in with your password.';
            $why = (string)($token['_local_error'] ?? $token['error_description'] ?? $token['error'] ?? $info['_local_error'] ?? $info['error_description'] ?? $info['error'] ?? ($mail !== '' ? 'Google reports this email address as unverified.' : ''));
            if ($why !== '') error_log('Google sign-in failed: ' . $why);
            if ($isLocalHost && $why !== '') $error .= ' Details: ' . $why . ' (redirect URI sent: ' . $googleRedirect . ')';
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
<meta name="theme-color" content="#0b1f3a">
<title>Sign in | COMSOC</title>
<link rel="icon" type="image/svg+xml" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 128 128'><rect width='128' height='128' rx='30' fill='%230b1f3a'/><path d='M85.2 42.8A30 30 0 1 0 85.2 85.2' fill='none' stroke='%23e8892a' stroke-width='13' stroke-linecap='round'/><path d='M85.2 42.8L62 64L85.2 85.2' fill='none' stroke='%23fff' stroke-width='4.5' stroke-linecap='round' stroke-linejoin='round'/><circle cx='85.2' cy='42.8' r='8' fill='%233b6fe8'/><circle cx='85.2' cy='85.2' r='8' fill='%233b6fe8'/><circle cx='62' cy='64' r='6.5' fill='%23fff'/></svg>">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Libre+Franklin:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Roboto:wght@500&display=swap" rel="stylesheet">
<link href="<?= u('assets/css/style.css') ?>?v=30" rel="stylesheet">
<style>
:root { --ln-navy: #0b1f3a; --ln-navy-2: #13264a; --ln-orange: #f28c28; --ln-orange-d: #d97a1a; --ln-ink: #0e1a2e; --ln-muted: #5b6b82; --ln-line: #d6dde8; --ln-soft: #f4f6fa; --ln-danger: #b42318; }
body.ln-body { margin: 0; min-height: 100vh; background: #fff; color: var(--ln-ink); font-family: 'Libre Franklin', system-ui, -apple-system, 'Segoe UI', sans-serif; -webkit-font-smoothing: antialiased; }
.ln-wrap { display: grid; grid-template-columns: minmax(0, 1.2fr) minmax(0, 1fr); min-height: 100vh; width: 100%; }

.ln-side { position: relative; isolation: isolate; display: flex; flex-direction: column; justify-content: space-between; gap: 2.5rem; padding: 2.5rem clamp(2rem, 5vw, 5rem); background: var(--ln-navy) var(--lg-bg, none) center / cover no-repeat; color: #fff; }
.ln-side::before { content: ""; position: absolute; inset: 0; z-index: -1; background: rgba(11, 31, 58, .88); }
.ln-brand { display: inline-flex; align-items: center; gap: .85rem; color: #fff; text-decoration: none; align-self: flex-start; }
.ln-brand:hover { color: #fff; }
.ln-brand svg.lp-logo { width: 44px; height: 44px; flex: none; }
.ln-brand-text { display: flex; flex-direction: column; line-height: 1.15; }
.ln-brand-text strong { font-size: 1.05rem; font-weight: 700; letter-spacing: .04em; }
.ln-brand-text small { font-size: .74rem; color: #a9b6c9; letter-spacing: .02em; }

.ln-mid { max-width: 38rem; }
.ln-kicker { display: inline-flex; align-items: center; gap: .6rem; margin-bottom: 1.25rem; font-size: .76rem; font-weight: 600; letter-spacing: .14em; text-transform: uppercase; color: var(--ln-orange); }
.ln-kicker::before { content: ""; width: 28px; height: 2px; background: var(--ln-orange); }
.ln-headline { margin: 0 0 1.1rem; font-size: clamp(2.1rem, 3.6vw, 3.4rem); font-weight: 700; line-height: 1.08; letter-spacing: -.02em; color: #fff; }
.ln-headline span { color: var(--ln-orange); }
.ln-lead { margin: 0 0 2rem; max-width: 32rem; font-size: 1.02rem; line-height: 1.6; color: #c3cedd; }
.ln-list { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: .6rem 1.75rem; margin: 0 0 2rem; padding: 0; list-style: none; max-width: 30rem; }
.ln-list li { display: flex; align-items: center; gap: .65rem; font-size: .9rem; color: #e3e9f2; }
.ln-list li::before { content: ""; flex: none; width: 6px; height: 6px; border-radius: 50%; background: var(--ln-orange); }
.ln-join { display: inline-flex; align-items: center; gap: .5rem; font-size: .92rem; font-weight: 600; color: #fff; text-decoration: none; padding-bottom: 3px; border-bottom: 2px solid var(--ln-orange); transition: gap .15s ease; }
.ln-join:hover { color: #fff; gap: .8rem; }

.ln-social { display: flex; flex-wrap: wrap; gap: .6rem 1.75rem; padding-top: 1.5rem; border-top: 1px solid rgba(255, 255, 255, .14); }
.ln-social a { display: inline-flex; align-items: center; gap: .5rem; font-size: .84rem; color: #b9c5d6; text-decoration: none; transition: color .15s ease; }
.ln-social a:hover { color: #fff; }
.ln-social .bi { font-size: 1rem; color: var(--ln-orange); }

.ln-main { display: flex; flex-direction: column; min-height: 100vh; padding: 1.75rem clamp(1.5rem, 5vw, 5rem) 1.5rem; background: #fff; }
.ln-top { display: flex; justify-content: flex-end; }
.ln-back { display: inline-flex; align-items: center; gap: .4rem; font-size: .85rem; font-weight: 500; color: var(--ln-muted); text-decoration: none; transition: color .15s ease; }
.ln-back:hover { color: var(--ln-navy); }
.ln-panel { flex: 1; display: flex; align-items: center; justify-content: center; padding: 2rem 0; }
.ln-box { width: 100%; max-width: 26rem; }
.ln-eyebrow { margin-bottom: .5rem; font-size: .76rem; font-weight: 600; letter-spacing: .14em; text-transform: uppercase; color: var(--ln-orange-d); }
.ln-title { margin: 0 0 .4rem; font-size: 2rem; font-weight: 700; letter-spacing: -.02em; color: var(--ln-navy); }
.ln-sub { margin: 0 0 1.75rem; font-size: .95rem; color: var(--ln-muted); }

.ln-alert { display: flex; align-items: flex-start; gap: .65rem; margin-bottom: 1.25rem; padding: .8rem .95rem; border: 1px solid #fecdca; border-left: 4px solid var(--ln-danger); border-radius: 10px; background: #fef3f2; font-size: .86rem; line-height: 1.45; color: #912018; }
.ln-alert .bi { flex: none; margin-top: 1px; font-size: 1rem; }

.ln-field { margin-bottom: 1.1rem; }
.ln-label-row { display: flex; align-items: baseline; justify-content: space-between; gap: 1rem; margin-bottom: .4rem; }
.ln-label { font-size: .84rem; font-weight: 600; color: var(--ln-navy); }
.ln-forgot { font-size: .8rem; font-weight: 500; color: var(--ln-orange-d); text-decoration: none; }
.ln-forgot:hover { color: var(--ln-navy); text-decoration: underline; }
.ln-input { position: relative; }
.ln-input > .ln-ic { position: absolute; left: 14px; top: 50%; transform: translateY(-50%); font-size: 1.05rem; color: #8895aa; pointer-events: none; transition: color .15s ease; }
.ln-input input { display: block; width: 100%; height: 50px; padding: 0 46px 0 42px; border: 1px solid var(--ln-line); border-radius: 10px; background: #fff; font: inherit; font-size: .95rem; color: var(--ln-ink); transition: border-color .15s ease, box-shadow .15s ease; }
.ln-input input::placeholder { color: #9aa6b8; }
.ln-input input:hover { border-color: #b9c4d4; }
.ln-input input:focus { outline: none; border-color: var(--ln-orange); box-shadow: 0 0 0 4px rgba(242, 140, 40, .16); }
.ln-input:focus-within > .ln-ic { color: var(--ln-orange-d); }
.ln-eye { position: absolute; right: 6px; top: 50%; transform: translateY(-50%); display: inline-flex; align-items: center; justify-content: center; width: 38px; height: 38px; padding: 0; border: 0; border-radius: 8px; background: transparent; color: #7a8699; cursor: pointer; transition: background-color .15s ease, color .15s ease; }
.ln-eye:hover { background: var(--ln-soft); color: var(--ln-navy); }
.ln-eye:focus-visible { outline: 2px solid var(--ln-orange); outline-offset: 1px; }
.ln-caps { display: flex; align-items: center; gap: .4rem; margin-top: .45rem; font-size: .78rem; color: #8a4a0b; }
.ln-caps[hidden] { display: none; }

.ln-submit { display: flex; align-items: center; justify-content: center; gap: .6rem; width: 100%; height: 50px; margin-top: 1.4rem; border: 0; border-radius: 10px; background: var(--ln-orange); font: inherit; font-size: .96rem; font-weight: 700; color: var(--ln-navy); cursor: pointer; transition: background-color .15s ease, box-shadow .15s ease, gap .15s ease; }
.ln-submit:hover { background: #f59a42; gap: .9rem; }
.ln-submit:focus-visible { outline: 3px solid rgba(11, 31, 58, .35); outline-offset: 2px; }
.ln-submit:active { background: var(--ln-orange-d); }

.ln-or { display: flex; align-items: center; gap: 1rem; margin: 1.4rem 0; font-size: .78rem; color: #8895aa; text-transform: uppercase; letter-spacing: .1em; }
.ln-or::before, .ln-or::after { content: ""; flex: 1; height: 1px; background: #e4e9f0; }
.ln-google { display: flex; align-items: center; justify-content: center; gap: .75rem; width: 100%; height: 50px; background: #fff; border: 1px solid #dadce0; border-radius: 10px; color: #3c4043; font: 500 14px/1 Roboto, Arial, sans-serif; text-decoration: none; transition: background-color .15s ease, box-shadow .15s ease, border-color .15s ease; }
.ln-google:hover { background: #f8f9fa; border-color: #d2e3fc; color: #3c4043; box-shadow: 0 1px 2px rgba(60, 64, 67, .3), 0 1px 3px 1px rgba(60, 64, 67, .15); }
.ln-google:focus-visible { outline: 3px solid rgba(66, 133, 244, .4); outline-offset: 2px; }
.ln-google svg { flex: none; }

.ln-terms { display: flex; align-items: flex-start; gap: .6rem; margin: 1.25rem 0 0; font-size: .78rem; line-height: 1.5; color: var(--ln-muted); }
.ln-terms .bi { flex: none; margin-top: 2px; font-size: .95rem; color: var(--ln-orange-d); }
.ln-demo { margin-top: 1.75rem; padding-top: 1.25rem; border-top: 1px dashed #d6dde8; }
.ln-demo-title { margin-bottom: .7rem; font-size: .74rem; font-weight: 600; letter-spacing: .1em; text-transform: uppercase; color: #8895aa; }
.ln-chips { display: flex; flex-wrap: wrap; gap: .5rem; }
.ln-chip { display: inline-flex; align-items: center; gap: .4rem; padding: .38rem .8rem; border: 1px solid var(--ln-line); border-radius: 999px; background: #fff; font: inherit; font-size: .8rem; font-weight: 500; color: var(--ln-navy); cursor: pointer; transition: border-color .15s ease, background-color .15s ease; }
.ln-chip:hover { border-color: var(--ln-orange); background: #fff8f1; }
.ln-chip:focus-visible { outline: 2px solid var(--ln-orange); outline-offset: 2px; }
.ln-chip.active { border-color: var(--ln-orange); background: #fff1e2; }

.ln-foot { display: flex; flex-wrap: wrap; justify-content: space-between; gap: .4rem 1.5rem; padding-top: 1rem; border-top: 1px solid #eef1f6; font-size: .78rem; color: #8895aa; }
.ln-foot a { color: var(--ln-muted); text-decoration: none; }
.ln-foot a:hover { color: var(--ln-navy); text-decoration: underline; }

@media (max-width: 991.98px) {
  .ln-wrap { grid-template-columns: 1fr; }
  .ln-side { gap: 1.25rem; padding: 1.5rem 1.5rem 1.75rem; }
  .ln-list, .ln-social, .ln-lead { display: none; }
  .ln-kicker { margin-bottom: .75rem; }
  .ln-headline { margin: 0 0 1rem; font-size: 1.75rem; }
  .ln-main { min-height: 0; padding: 1.25rem 1.5rem 1.25rem; }
  .ln-top { display: none; }
  .ln-panel { padding: 1rem 0 1.5rem; }
  .ln-title { font-size: 1.7rem; }
}
@media (prefers-reduced-motion: reduce) {
  .ln-join, .ln-submit, .ln-input input, .ln-eye, .ln-chip, .ln-google, .ln-back, .ln-social a { transition: none; }
}
</style>
</head>
<body class="ln-body">
<div class="pg-veil arrive" id="pgVeil" aria-hidden="true">
  <?= $logoMark ?>
  <div class="pg-bar"></div>
  <div class="pg-text">Signing in</div>
</div>

<div class="ln-wrap">

  <aside class="ln-side"<?= $bgUrl ? ' style="--lg-bg:url(\'' . e($bgUrl) . '\')"' : '' ?>>
    <a class="ln-brand" data-pg href="<?= u('index.php') ?>">
      <?= $logoMark ?>
      <div class="ln-brand-text"><strong>COMSOC</strong><small>Computer Society</small></div>
    </a>

    <div class="ln-mid">
      <div class="ln-kicker">COI-Nnect portal</div>
      <h1 class="ln-headline">Connecting <span>minds</span> in Computer Society</h1>
      <p class="ln-lead">Compliance documents, attendance and organization finances, handled in one place for officers and members.</p>
      <ul class="ln-list">
        <li>Computer Engineering</li>
        <li>Computer Science</li>
        <li>Information Technology</li>
        <li>Multimedia Arts</li>
      </ul>
      <a class="ln-join" data-pg href="<?= u('index.php') . '#contact' ?>">Join us today <i class="bi bi-arrow-right"></i></a>
    </div>

    <div class="ln-social">
      <a href="<?= e($igUrl) ?>" target="_blank" rel="noopener"><i class="bi bi-instagram"></i>@comsoc.pcud</a>
      <a href="<?= e($fbUrl) ?>" target="_blank" rel="noopener"><i class="bi bi-facebook"></i>comsoc.pcud</a>
      <a href="mailto:comsoc@pcu.edu.ph"><i class="bi bi-envelope"></i>comsoc@pcu.edu.ph</a>
    </div>
  </aside>

  <main class="ln-main">
    <div class="ln-top">
      <a class="ln-back" href="<?= u('index.php') ?>" data-pg><i class="bi bi-arrow-left"></i>Back to COMSOC home</a>
    </div>

    <div class="ln-panel">
      <div class="ln-box">
        <div class="ln-eyebrow">Welcome back</div>
        <h2 class="ln-title">Sign in</h2>
        <p class="ln-sub">For officers and student accounts</p>

        <?php if ($error): ?>
        <div class="ln-alert" role="alert"><i class="bi bi-exclamation-circle-fill"></i><span><?= e($error) ?></span></div>
        <?php endif; ?>

        <form method="post" id="loginForm">
          <?= csrf_field() ?>
          <div class="ln-field">
            <div class="ln-label-row"><label class="ln-label" for="loginUser">Username / Student ID</label></div>
            <div class="ln-input">
              <i class="bi bi-person ln-ic"></i>
              <input type="text" id="loginUser" name="username" autocomplete="username" required autofocus placeholder="Enter your username or student ID" value="<?= e($_POST['username'] ?? '') ?>">
            </div>
          </div>
          <div class="ln-field">
            <div class="ln-label-row">
              <label class="ln-label" for="loginPass">Password</label>
              <a class="ln-forgot" href="<?= u('forgot_password.php') ?>">Forgot password?</a>
            </div>
            <div class="ln-input">
              <i class="bi bi-lock ln-ic"></i>
              <input type="password" id="loginPass" name="password" autocomplete="current-password" required placeholder="Enter your password">
              <button type="button" class="ln-eye" id="pwToggle" tabindex="-1" aria-label="Show password"><i class="bi bi-eye" id="pwIcon"></i></button>
            </div>
            <div class="ln-caps" id="capsHint" hidden><i class="bi bi-exclamation-triangle"></i>Caps Lock is on</div>
          </div>
          <button class="ln-submit" type="submit">Sign in <i class="bi bi-arrow-right"></i></button>
        </form>

        <div class="ln-or"><span>or</span></div>
        <a class="ln-google" href="<?= e($_SERVER['SCRIPT_NAME']) ?>?google=1">
          <svg width="18" height="18" viewBox="0 0 48 48" aria-hidden="true"><path fill="#EA4335" d="M24 9.5c3.54 0 6.71 1.22 9.21 3.6l6.85-6.85C35.9 2.38 30.47 0 24 0 14.62 0 6.51 5.38 2.56 13.22l7.98 6.19C12.43 13.72 17.74 9.5 24 9.5z"/><path fill="#4285F4" d="M46.98 24.55c0-1.57-.15-3.09-.38-4.55H24v9.02h12.94c-.58 2.96-2.26 5.48-4.78 7.18l7.73 6c4.51-4.18 7.09-10.36 7.09-17.65z"/><path fill="#FBBC05" d="M10.53 28.59c-.48-1.45-.76-2.99-.76-4.59s.27-3.14.76-4.59l-7.98-6.19C.92 16.46 0 20.12 0 24c0 3.88.92 7.54 2.56 10.78l7.97-6.19z"/><path fill="#34A853" d="M24 48c6.48 0 11.93-2.13 15.89-5.81l-7.73-6c-2.15 1.45-4.92 2.3-8.16 2.3-6.26 0-11.57-4.22-13.47-9.91l-7.98 6.19C6.51 42.62 14.62 48 24 48z"/></svg>
          <span>Sign in with Google</span>
        </a>

        <p class="ln-terms"><i class="bi bi-shield-check"></i><span>By signing in, you agree to use COI-Nnect only for COMSOC activities and to keep your login details private. Account activity is recorded for security and audit purposes.</span></p>

        <?php if ($showDemo): ?>
        <div class="ln-demo">
          <div class="ln-demo-title">Demo accounts</div>
          <div class="ln-chips">
            <button type="button" class="ln-chip" data-u="admin" data-p="Demo@12345"><i class="bi bi-person-gear"></i>Admin</button>
            <button type="button" class="ln-chip" data-u="compliance" data-p="Demo@12345"><i class="bi bi-file-earmark-check"></i>Compliance</button>
            <button type="button" class="ln-chip" data-u="attendance" data-p="Demo@12345"><i class="bi bi-calendar-check"></i>Attendance</button>
            <button type="button" class="ln-chip" data-u="finance" data-p="Demo@12345"><i class="bi bi-cash-coin"></i>Finance</button>
            <button type="button" class="ln-chip" data-u="audit" data-p="Demo@12345"><i class="bi bi-clipboard-data"></i>Audit</button>
            <button type="button" class="ln-chip" data-u="student" data-p="Demo@12345"><i class="bi bi-mortarboard"></i>Student</button>
          </div>
        </div>
        <?php endif; ?>
      </div>
    </div>

    <div class="ln-foot">
      <span>&copy; <?= date('Y') ?> COMSOC &middot; Computer Society</span>
      <a href="mailto:comsoc@pcu.edu.ph">Need help? comsoc@pcu.edu.ph</a>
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
  var icon = document.getElementById('pwIcon');
  var caps = document.getElementById('capsHint');
  toggle.addEventListener('click', function () {
    var show = pass.type === 'password';
    pass.type = show ? 'text' : 'password';
    icon.className = show ? 'bi bi-eye-slash' : 'bi bi-eye';
    toggle.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
    pass.focus();
  });
  function checkCaps(e) {
    if (!e.getModifierState) return;
    caps.hidden = !e.getModifierState('CapsLock');
  }
  pass.addEventListener('keydown', checkCaps);
  pass.addEventListener('keyup', checkCaps);
  pass.addEventListener('blur', function () { caps.hidden = true; });
  document.getElementById('loginForm').addEventListener('submit', function () { leave(true); });
  document.querySelectorAll('.ln-chip').forEach(function (ch) {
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