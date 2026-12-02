<?php
require_once __DIR__ . '/../../src/auth.php';
require_once __DIR__ . '/../../src/upgrade.php';
require_permission('system.manage');

const ST_UNLOCK_SECONDS = 600;
const ST_MAX_SIGNATORIES = 12;
const ST_MAX_ATTEMPTS = 5;
const ST_LOCKOUT_SECONDS = 300;
const ST_CHALLENGE_TTL = 600;
const ST_CHALLENGE_COUNT = 2;
const ST_OTP_TTL = 600;
const ST_OTP_COOLDOWN = 60;
const ST_OTP_TRIES = 5;
const ST_OTP_MAX_SENDS = 5;

function st_lockout_left(): int {
    return max(0, (int)($_SESSION['st_lock_until'] ?? 0) - time());
}

function st_lockout_text(): string {
    $m = (int)ceil(st_lockout_left() / 60);
    return 'Too many failed attempts. Try again in ' . $m . ' minute' . ($m === 1 ? '' : 's') . '.';
}

function st_challenge_state(): string {
    if (empty($_SESSION['st_ch'])) return 'none';
    return (int)($_SESSION['st_ch_exp'] ?? 0) > time() ? 'active' : 'expired';
}

function st_clear_challenge(): void {
    unset($_SESSION['st_ch'], $_SESSION['st_ch_exp']);
}

function st_challenge_pool(): array {
    return [
        'fin_pending'   => ['q' => 'How many finance records are still pending?', 'sql' => "SELECT COUNT(*) FROM payments WHERE status = 'pending'"],
        'fin_paid'      => ['q' => 'How many finance records are already marked as paid?', 'sql' => "SELECT COUNT(*) FROM payments WHERE status = 'paid'"],
        'members_total' => ['q' => 'How many members are registered in the system?', 'sql' => 'SELECT COUNT(*) FROM members'],
        'events_total'  => ['q' => 'How many events are recorded in the system?', 'sql' => 'SELECT COUNT(*) FROM events'],
        'users_total'   => ['q' => 'How many user accounts exist in the system?', 'sql' => 'SELECT COUNT(*) FROM users'],
        'logs_today'    => ['q' => 'How many activity log entries were recorded today?', 'sql' => 'SELECT COUNT(*) FROM activity_logs WHERE DATE(created_at) = CURDATE()'],
    ];
}

function st_build_challenges(): array {
    $filled = [];
    $empty = [];
    foreach (st_challenge_pool() as $key => $c) {
        try {
            $n = (int)db()->query($c['sql'])->fetchColumn();
        } catch (Throwable $ex) {
            continue;
        }
        $item = ['key' => $key, 'q' => $c['q'], 'a' => $n];
        if ($n > 0) $filled[] = $item; else $empty[] = $item;
    }
    shuffle($filled);
    shuffle($empty);
    return array_slice(array_merge($filled, $empty), 0, ST_CHALLENGE_COUNT);
}

function st_new_challenge(): bool {
    $ch = st_build_challenges();
    if (count($ch) < ST_CHALLENGE_COUNT) return false;
    $_SESSION['st_ch'] = $ch;
    $_SESSION['st_ch_exp'] = time() + ST_CHALLENGE_TTL;
    return true;
}

function st_register_fail(): void {
    $_SESSION['st_fail'] = (int)($_SESSION['st_fail'] ?? 0) + 1;
    if ($_SESSION['st_fail'] >= ST_MAX_ATTEMPTS) {
        $_SESSION['st_lock_until'] = time() + ST_LOCKOUT_SECONDS;
        $_SESSION['st_fail'] = 0;
        unset($_SESSION['st_otp']);
        st_clear_challenge();
        log_activity('Settings verification locked', 'System', (int)$_SESSION['user_id'], 'Too many failed verification attempts.');
    }
}

function st_json(bool $ok, string $message, array $extra = []): void {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode(['ok' => $ok, 'message' => $message] + $extra);
    exit;
}

function st_mask(string $email): string {
    $parts = explode('@', $email, 2);
    $local = $parts[0];
    return substr($local, 0, 1) . str_repeat('*', max(2, strlen($local) - 1)) . '@' . ($parts[1] ?? '');
}

function st_password_ok(string $pw): bool {
    if ($pw === '') return false;
    $cols = array_column(db()->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_ASSOC), 'Field');
    $col = in_array('password_hash', $cols, true) ? 'password_hash' : (in_array('password', $cols, true) ? 'password' : null);
    if ($col === null) return false;
    $h = scalar("SELECT `$col` FROM users WHERE id = ?", [(int)($_SESSION['user_id'] ?? 0)]);
    return is_string($h) && $h !== '' && password_verify($pw, $h);
}

function st_mail_target(): ?string {
    if (!is_file(__DIR__ . '/../../config/mail.php')) {
        return null;
    }
    require_once __DIR__ . '/../../src/mailer.php';
    $to = defined('BACKUP_OTP_TO') ? (string)BACKUP_OTP_TO : '';
    return filter_var($to, FILTER_VALIDATE_EMAIL) ? $to : null;
}

function st_otp_issue(): string {
    $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $salt = bin2hex(random_bytes(16));
    $uid = (int)($_SESSION['user_id'] ?? 0);
    $_SESSION['st_otp'] = [
        'uid' => $uid,
        'salt' => $salt,
        'hash' => hash_hmac('sha256', $code, $salt . '|settings|' . $uid),
        'exp' => time() + ST_OTP_TTL,
        'tries' => 0,
    ];
    return $code;
}

function st_otp_active(): bool {
    $o = $_SESSION['st_otp'] ?? null;
    return is_array($o) && time() <= $o['exp'] && $o['tries'] < ST_OTP_TRIES;
}

function st_otp_verify(string $code): bool {
    $o = $_SESSION['st_otp'] ?? null;
    if (!is_array($o) || !preg_match('/^\d{6}$/', $code)) {
        return false;
    }
    if (time() > $o['exp'] || $o['tries'] >= ST_OTP_TRIES) {
        unset($_SESSION['st_otp']);
        return false;
    }
    if ($o['uid'] !== (int)($_SESSION['user_id'] ?? 0)) {
        return false;
    }
    $_SESSION['st_otp']['tries']++;
    $calc = hash_hmac('sha256', $code, $o['salt'] . '|settings|' . $o['uid']);
    if (hash_equals($o['hash'], $calc)) {
        unset($_SESSION['st_otp']);
        return true;
    }
    return false;
}

function st_otp_mail(string $code): string {
    return '<div style="font-family:Arial,sans-serif;max-width:480px;margin:auto;padding:24px;border:1px solid #e8ebf0;border-radius:12px">'
        . '<h2 style="margin:0 0 8px;color:#14213d">COI-Nnect verification code</h2>'
        . '<p style="color:#555;font-size:14px">Use this code to unlock the system settings. It expires in ' . (int)(ST_OTP_TTL / 60) . ' minutes and works only once.</p>'
        . '<div style="font-size:34px;font-weight:700;letter-spacing:8px;text-align:center;background:#f6f7f9;border-radius:10px;padding:16px;margin:16px 0;color:#f26b1d">' . e($code) . '</div>'
        . '<p style="color:#777;font-size:12px">Requested by ' . e($_SESSION['username'] ?? 'unknown') . ' from IP ' . e($_SERVER['REMOTE_ADDR'] ?? 'unknown') . ' on ' . e(date('Y-m-d H:i:s')) . '. If this was not you, change your password immediately and never share this code.</p>'
        . '</div>';
}

function st_verify(array $answers, string $otp): bool {
    $ch = $_SESSION['st_ch'] ?? [];
    $ok = (bool)$ch;
    foreach ($ch as $c) {
        $given = preg_replace('/\D/', '', (string)($answers[$c['key']] ?? ''));
        $given = $given === '' ? '' : (ltrim($given, '0') === '' ? '0' : ltrim($given, '0'));
        if ($given === '' || !hash_equals((string)(int)$c['a'], $given)) $ok = false;
    }
    $otpOk = st_otp_verify($otp);
    st_clear_challenge();
    if ($ok && $otpOk) {
        $_SESSION['st_fail'] = 0;
        return true;
    }
    st_register_fail();
    return false;
}

function st_signatories(array $s): array {
    $raw = json_decode((string)($s['signatories_list'] ?? '[]'), true);
    $out = [];
    if (is_array($raw)) {
        foreach ($raw as $r) {
            if (is_array($r) && !empty($r['id']) && !empty($r['name'])) {
                $out[] = ['id' => (string)$r['id'], 'name' => (string)$r['name'], 'position' => (string)($r['position'] ?? '')];
            }
        }
    }
    return $out;
}

function st_save_setting(string $key, string $value): void {
    db()->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)')
       ->execute([$key, $value]);
}

$groups = [
    'organization' => [
        'title'  => 'Organization',
        'icon'   => 'bi-building',
        'hint'   => 'Shown in the dashboard branding and on every document letterhead.',
        'fields' => [
            'org_name'   => ['label' => 'Organization name', 'type' => 'text', 'ph' => 'e.g., Computer Society', 'col' => 8, 'required' => true],
            'org_abbrev' => ['label' => 'Abbreviation', 'type' => 'text', 'ph' => 'e.g., ComSoc', 'col' => 4],
            'college'    => ['label' => 'College', 'type' => 'text', 'ph' => 'e.g., College of Informatics', 'col' => 6],
            'university' => ['label' => 'University', 'type' => 'text', 'ph' => 'e.g., Philippine Christian University', 'col' => 6],
            'address'    => ['label' => 'Letterhead address', 'type' => 'textarea', 'ph' => 'Street, city, province', 'col' => 12, 'help' => 'Printed under the organization name. Line breaks are kept.'],
        ],
    ],
    'signatories' => [
        'title'  => 'Signatories',
        'icon'   => 'bi-pen',
        'hint'   => 'Pre-filled on generated compliance documents. You can still change them per document.',
        'fields' => [
            'signatory_name'     => ['label' => 'Default signatory name', 'type' => 'text', 'ph' => 'Full name', 'col' => 6],
            'signatory_position' => ['label' => 'Default signatory position', 'type' => 'text', 'ph' => 'e.g., President', 'col' => 6],
            'adviser_name'       => ['label' => 'Adviser name', 'type' => 'text', 'ph' => 'Full name', 'col' => 6],
        ],
    ],
    'term' => [
        'title'  => 'Term',
        'icon'   => 'bi-calendar3',
        'hint'   => 'The current academic year used across the system.',
        'fields' => [
            'academic_year' => ['label' => 'Academic year', 'type' => 'text', 'ph' => '2026-2027', 'col' => 6, 'help' => 'Format: 2026-2027'],
        ],
    ],
];

$allowed = [];
foreach ($groups as $g) foreach ($g['fields'] as $k => $f) $allowed[$k] = $f;

$logoLeft  = u('assets/images/coi.png');
$logoRight = u('assets/images/comsoc.png');

$s = settings();
$errors = [];
$challengeError = '';
$sigError = '';
$sigForm = ['name' => '', 'position' => ''];
$unlocked = (int)($_SESSION['st_unlock_until'] ?? 0) > time();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? 'save';

    if ($action === 'send_otp') {
        if (st_lockout_left() > 0) {
            st_json(false, st_lockout_text());
        }
        if (!st_password_ok((string)($_POST['account_password'] ?? ''))) {
            st_register_fail();
            log_activity('Settings code request denied', 'System', 0, 'Wrong password before requesting a settings unlock code.');
            st_json(false, st_lockout_left() > 0 ? st_lockout_text() : 'Your account password is incorrect.');
        }
        $sent = array_values(array_filter((array)($_SESSION['st_sends'] ?? []), fn($x) => (int)$x > time() - 3600));
        $wait = $sent ? ST_OTP_COOLDOWN - (time() - max($sent)) : 0;
        if ($wait > 0) {
            st_json(false, 'Please wait ' . $wait . ' seconds before requesting another code.', ['wait' => $wait]);
        }
        if (count($sent) >= ST_OTP_MAX_SENDS) {
            st_json(false, 'Too many codes requested. Please try again in a while.');
        }
        $to = st_mail_target();
        if ($to === null) {
            st_json(false, 'Email is not set up yet. Set the MAIL_* values in your .env file first.');
        }
        $code = st_otp_issue();
        if (!send_mail($to, 'COI-Nnect verification code', st_otp_mail($code), 'Your COI-Nnect verification code is ' . $code . '. It expires in ' . (int)(ST_OTP_TTL / 60) . ' minutes.')) {
            unset($_SESSION['st_otp']);
            st_json(false, 'The email could not be sent. Please check the mail settings.');
        }
        $sent[] = time();
        $_SESSION['st_sends'] = $sent;
        log_activity('Settings verification code sent', 'System', 0, 'Sent to ' . st_mask($to));
        st_json(true, 'A code was sent to ' . st_mask($to) . '. It expires in ' . (int)(ST_OTP_TTL / 60) . ' minutes.', ['wait' => ST_OTP_COOLDOWN]);
    }

    if ($action === 'unlock') {
        if (st_lockout_left() > 0) {
            $challengeError = st_lockout_text();
        } elseif (st_challenge_state() !== 'active') {
            st_clear_challenge();
            $challengeError = 'The questions expired. Please answer the new ones.';
        } elseif (!st_otp_active()) {
            $challengeError = 'Request a code by email first, then enter it below.';
        } elseif (st_verify(is_array($_POST['answers'] ?? null) ? $_POST['answers'] : [], (string)($_POST['otp'] ?? ''))) {
            $_SESSION['st_unlock_until'] = time() + ST_UNLOCK_SECONDS;
            log_activity('Unlocked system settings', 'System', 0, 'Email code and challenge questions verified.');
            flash('success', 'Settings unlocked for ' . (ST_UNLOCK_SECONDS / 60) . ' minutes.');
            redirect(u('system/settings.php'));
        } else {
            log_activity('Failed settings verification', 'System', 0, 'Incorrect code or challenge answers while unlocking settings.');
            $challengeError = st_lockout_left() > 0 ? st_lockout_text() : 'Verification failed. Check the code and your answers. Here are new questions.';
        }
    } elseif ($action === 'lock') {
        unset($_SESSION['st_unlock_until']);
        flash('info', 'Settings locked.');
        redirect(u('system/settings.php'));
    } elseif ($action === 'add_signatory') {
        if (!$unlocked) {
            flash('danger', 'Unlock settings first before adding a signatory.');
            redirect(u('system/settings.php#sec-signatories'));
        }
        $sigForm = ['name' => trim((string)($_POST['sig_name'] ?? '')), 'position' => trim((string)($_POST['sig_position'] ?? ''))];
        $list = st_signatories($s);
        if ($sigForm['name'] === '' || $sigForm['position'] === '') {
            $sigError = 'Name and position are both required.';
        } elseif (mb_strlen($sigForm['name']) > 120 || mb_strlen($sigForm['position']) > 120) {
            $sigError = 'Name and position must be 120 characters or fewer.';
        } elseif (count($list) >= ST_MAX_SIGNATORIES) {
            $sigError = 'You can keep up to ' . ST_MAX_SIGNATORIES . ' additional signatories.';
        } else {
            $list[] = ['id' => bin2hex(random_bytes(6)), 'name' => $sigForm['name'], 'position' => $sigForm['position']];
            st_save_setting('signatories_list', json_encode($list, JSON_UNESCAPED_UNICODE));
            log_activity('Added signatory', 'System', 0, $sigForm['name'] . ' — ' . $sigForm['position']);
            flash('success', 'Signatory added.');
            redirect(u('system/settings.php#sec-signatories'));
        }
    } elseif ($action === 'remove_signatory') {
        if (!$unlocked) {
            flash('danger', 'Unlock settings first before removing a signatory.');
            redirect(u('system/settings.php#sec-signatories'));
        }
        $rid = (string)($_POST['sig_id'] ?? '');
        $list = st_signatories($s);
        $kept = array_values(array_filter($list, fn($x) => $x['id'] !== $rid));
        if (count($kept) !== count($list)) {
            $gone = array_values(array_filter($list, fn($x) => $x['id'] === $rid))[0];
            st_save_setting('signatories_list', json_encode($kept, JSON_UNESCAPED_UNICODE));
            log_activity('Removed signatory', 'System', 0, $gone['name'] . ' — ' . $gone['position']);
            flash('success', 'Signatory removed.');
        }
        redirect(u('system/settings.php#sec-signatories'));
    } else {
        if (!$unlocked) {
            flash('danger', 'Settings are locked. Verify your identity to make changes.');
            redirect(u('system/settings.php'));
        }
        $posted = [];
        foreach ($allowed as $k => $f) {
            $v = $_POST['settings'][$k] ?? ($s[$k] ?? '');
            $posted[$k] = is_string($v) ? trim($v) : '';
        }
        if ($posted['org_name'] === '') $errors['org_name'] = 'Organization name is required.';
        if ($posted['academic_year'] !== '' && !preg_match('/^\d{4}-\d{4}$/', $posted['academic_year'])) $errors['academic_year'] = 'Academic year must look like 2026-2027.';

        if ($errors) {
            $s = array_merge($s, $posted);
        } else {
            foreach ($posted as $k => $v) st_save_setting($k, $v);
            unset($_SESSION['st_unlock_until']);
            log_activity('Updated system settings', 'System', 0, 'Organization and system settings updated.');
            flash('success', 'Settings saved and locked again.');
            redirect(u('system/settings.php'));
        }
    }
}

if (!$unlocked && st_lockout_left() === 0 && st_challenge_state() !== 'active') st_new_challenge();
$challenges = !$unlocked && st_challenge_state() === 'active' ? $_SESSION['st_ch'] : [];
$sigs = st_signatories($s);
$remaining = $unlocked ? max(0, (int)$_SESSION['st_unlock_until'] - time()) : 0;
$lockLeft = st_lockout_left();
$errorGroups = [];
foreach ($groups as $gk => $g) foreach ($g['fields'] as $k => $f) if (isset($errors[$k])) $errorGroups[$gk] = true;

$page_title = 'System Settings';
require_once __DIR__ . '/../../src/header.php';
?>
<style>
.st-aside { position: sticky; top: 84px; }
.st-section { scroll-margin-top: 90px; }
.st-sec-head { display: flex; align-items: center; gap: .85rem; padding: 1rem 1.25rem; border-bottom: 1px solid #eef0f4; background: #fff; border-radius: .75rem .75rem 0 0; }
.st-sec-ic { width: 36px; height: 36px; min-width: 36px; border-radius: 10px; background: rgba(242,140,40,.13); color: #d97a1a; display: flex; align-items: center; justify-content: center; font-size: 1.05rem; }
.st-sec-title { font-size: .92rem; font-weight: 700; color: #0b1f3a; line-height: 1.2; }
.st-sec-hint { font-size: .76rem; color: #7a8699; margin-top: .15rem; line-height: 1.35; }
.st-sec-body { padding: 1.25rem; }
.st-field .form-control, .st-field .input-group-text { transition: border-color .15s ease, box-shadow .15s ease, background-color .15s ease; }
.st-field.st-changed .form-control { border-color: #f28c28; background-color: #fffaf4; }
.st-field .form-control:focus { border-color: #f28c28; box-shadow: 0 0 0 .2rem rgba(242,140,40,.18); }
.st-field .form-control[readonly] { background: #f6f8fb; color: #34425a; cursor: not-allowed; border-color: #e6e9ef; }
.st-field .form-label { color: #0e1a2e; margin-bottom: .35rem; }
.st-nav { padding: .45rem; }
.st-nav a { display: flex; align-items: center; gap: .7rem; padding: .5rem .6rem; border-radius: 9px; font-size: .83rem; font-weight: 500; color: #0e1a2e; text-decoration: none; transition: background .12s ease, color .12s ease; }
.st-nav a:hover { background: #f3f5f9; }
.st-nav a.active { background: rgba(242,140,40,.12); color: #0b1f3a; font-weight: 700; }
.st-nav a .st-nav-ic { width: 28px; height: 28px; min-width: 28px; border-radius: 8px; background: #f3f5f9; color: #34425a; display: flex; align-items: center; justify-content: center; font-size: .85rem; }
.st-nav a.active .st-nav-ic { background: #f28c28; color: #0b1f3a; }
.st-nav a .st-dot { margin-left: auto; width: 8px; height: 8px; border-radius: 50%; background: #c8372d; display: none; }
.st-nav a.has-error .st-dot { display: block; }
.st-sheet { background: #fff; border: 1px solid #e6e9ef; border-radius: 10px; padding: 1.25rem 1.1rem 1rem; box-shadow: 0 6px 18px rgba(11,31,58,.06); }
.st-sheet-head { text-align: center; }
.st-brand { display: flex; align-items: center; justify-content: space-between; gap: .6rem; }
.st-logo { width: 46px; height: 46px; min-width: 46px; object-fit: contain; }
.st-lh { flex: 1; min-width: 0; }
.st-org { font-weight: 800; color: #0b1f3a; font-size: .95rem; line-height: 1.25; word-break: break-word; }
.st-col, .st-uni { font-size: .78rem; color: #34425a; margin-top: .15rem; }
.st-addr { font-size: .7rem; color: #7a8699; margin-top: .35rem; white-space: pre-line; }
.st-rule { height: 3px; background: #f28c28; border-radius: 2px; margin: .9rem auto 1rem; width: 48px; }
.st-lines span { display: block; height: 6px; border-radius: 3px; background: #eef0f4; margin-bottom: .45rem; }
.st-lines span:nth-child(1) { width: 92%; }
.st-lines span:nth-child(2) { width: 100%; }
.st-lines span:nth-child(3) { width: 74%; }
.st-sign { margin-top: 1.25rem; width: 62%; }
.st-sign-line { border-top: 1px solid #0e1a2e; padding-top: .3rem; }
.st-sign-name { font-size: .74rem; font-weight: 700; color: #0e1a2e; min-height: 1em; }
.st-sign-pos { font-size: .68rem; color: #7a8699; min-height: 1em; }
.st-chip-row { display: flex; flex-wrap: wrap; gap: .5rem; }
.st-chip { display: inline-flex; align-items: center; gap: .4rem; padding: .35rem .65rem; border-radius: 999px; background: #f3f5f9; color: #0b1f3a; font-size: .76rem; font-weight: 600; }
.st-chip i { color: #d97a1a; }
.st-savebar { position: sticky; bottom: 1rem; z-index: 5; display: flex; align-items: center; gap: .6rem; padding: .7rem .9rem; background: rgba(255,255,255,.96); backdrop-filter: blur(6px); border: 1px solid #e6e9ef; border-radius: 12px; box-shadow: 0 10px 28px rgba(11,31,58,.14); }
.st-state { font-size: .8rem; color: #7a8699; display: flex; align-items: center; gap: .4rem; }
.st-state.dirty { color: #0e1a2e; font-weight: 600; }
.st-lockbar { display: flex; align-items: center; gap: .9rem; flex-wrap: wrap; padding: 1rem 1.25rem; border-radius: 14px; border: 1px solid #e6e9ef; background: #fff; margin-bottom: 1rem; }
.st-lockbar.is-locked { border-left: 4px solid #c8372d; }
.st-lockbar.is-open { border-left: 4px solid #198754; background: #f4fbf7; }
.st-lock-ic { width: 40px; height: 40px; min-width: 40px; border-radius: 11px; display: flex; align-items: center; justify-content: center; font-size: 1.15rem; }
.is-locked .st-lock-ic { background: #fdecea; color: #c8372d; }
.is-open .st-lock-ic { background: #e3f4ea; color: #198754; }
.st-lock-title { font-size: .95rem; font-weight: 700; color: #0b1f3a; line-height: 1.25; }
.st-lock-sub { font-size: .78rem; color: #6b7a90; margin-top: .1rem; line-height: 1.45; }
.st-unlock-box { margin-bottom: 1rem; }
.st-unlock-box .st-unlock-inner { background: #fff; border: 1px solid #e6e9ef; border-radius: 14px; padding: 1.1rem 1.25rem; }
.st-q { display: flex; gap: .6rem; align-items: flex-start; background: #fff8f0; border: 1px solid #f6dcbc; border-radius: 10px; padding: .7rem .9rem; font-size: .86rem; font-weight: 600; color: #0b1f3a; margin-bottom: .8rem; }
.st-q i { color: #e8892a; margin-top: .1rem; }
.st-sig-list { margin-bottom: 1rem; }
.st-sig { display: flex; align-items: center; gap: .75rem; padding: .7rem .85rem; border: 1px solid #e6e9ef; border-radius: 11px; margin-bottom: .5rem; background: #fff; }
.st-sig-av { width: 34px; height: 34px; min-width: 34px; border-radius: 50%; background: #0b1f3a; color: #fff; font-size: .8rem; font-weight: 700; display: flex; align-items: center; justify-content: center; }
.st-sig-name { font-size: .86rem; font-weight: 700; color: #0b1f3a; line-height: 1.25; }
.st-sig-pos { font-size: .75rem; color: #7a8699; }
.st-sig-empty { font-size: .8rem; color: #7a8699; padding: .85rem; text-align: center; border: 1px dashed #d3d9e3; border-radius: 11px; }
.st-add { border-top: 1px solid #eef0f4; margin-top: 1.1rem; padding-top: 1.1rem; }
.st-add-title { font-size: .86rem; font-weight: 700; color: #0b1f3a; margin-bottom: .75rem; display: flex; align-items: center; gap: .5rem; }
.st-add-title i { color: #d97a1a; }
@media (max-width: 991.98px) { .st-aside { position: static; } }
</style>

<?php if ($errors): ?>
<div class="alert alert-danger small py-2 d-flex gap-2 align-items-start" role="alert">
  <i class="bi bi-exclamation-triangle mt-1"></i>
  <div>
    <div class="fw-semibold">Please fix the following before saving:</div>
    <?php foreach ($errors as $er): ?><div><?= e($er) ?></div><?php endforeach; ?>
  </div>
</div>
<?php endif; ?>

<form method="post" id="settingsForm" novalidate>
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="save">
</form>

<?php if ($unlocked): ?>
<div class="st-lockbar is-open">
  <span class="st-lock-ic"><i class="bi bi-unlock-fill"></i></span>
  <div>
    <div class="st-lock-title">Settings unlocked</div>
    <div class="st-lock-sub">Locks again in <strong id="unlockTimer">--:--</strong>, or right after you save.</div>
  </div>
  <form method="post" class="ms-auto">
    <?= csrf_field() ?><input type="hidden" name="action" value="lock">
    <button class="btn btn-light border btn-sm"><i class="bi bi-lock me-1"></i>Lock now</button>
  </form>
</div>
<?php else: ?>
<div class="st-lockbar is-locked" id="lockBar">
  <span class="st-lock-ic"><i class="bi bi-lock-fill"></i></span>
  <div>
    <div class="st-lock-title">Settings are locked</div>
    <div class="st-lock-sub">Organization details, signatories and term can only be changed after you answer a few questions about the system and enter a code sent to your email.</div>
  </div>
  <button type="button" class="btn btn-orange btn-sm ms-auto" data-bs-toggle="collapse" data-bs-target="#unlockBox" aria-expanded="<?= $challengeError ? 'true' : 'false' ?>"><i class="bi bi-unlock me-1"></i>Unlock to edit</button>
</div>
<div class="collapse st-unlock-box<?= $challengeError ? ' show' : '' ?>" id="unlockBox">
  <div class="st-unlock-inner">
    <?php if (!$challenges): ?>
    <div class="alert alert-warning small mb-0"><?= e($lockLeft > 0 ? st_lockout_text() : 'Verification questions are unavailable right now.') ?></div>
    <?php else: ?>
    <?php if ($challengeError): ?><div class="alert alert-danger small py-2 mb-3"><?= e($challengeError) ?></div><?php endif; ?>
    <form method="post" autocomplete="off" class="row g-3" id="unlockForm">
      <?= csrf_field() ?><input type="hidden" name="action" value="unlock">
      <?php foreach ($challenges as $c): ?>
      <div class="col-md-6">
        <div class="st-q"><i class="bi bi-patch-question"></i><span><?= e($c['q']) ?></span></div>
        <input type="text" name="answers[<?= e($c['key']) ?>]" class="form-control" inputmode="numeric" pattern="[0-9]*" maxlength="9" autocomplete="off" placeholder="Your answer" aria-label="<?= e($c['q']) ?>" required>
      </div>
      <?php endforeach; ?>
      <div class="col-12" data-otp>
        <label class="form-label small fw-semibold" for="unlockPass">Your account password</label>
        <input type="password" id="unlockPass" class="form-control mb-2" autocomplete="current-password" required>
        <button type="button" class="btn btn-outline-navy btn-sm mb-2" data-otp-send><i class="bi bi-envelope-check"></i> Email me a code</button>
        <div class="small mb-2 d-none" data-otp-status></div>
        <label class="form-label small fw-semibold" for="unlockOtp">6-digit code</label>
        <input type="text" id="unlockOtp" name="otp" class="form-control" inputmode="numeric" pattern="\d{6}" maxlength="6" autocomplete="one-time-code" placeholder="Enter the code from your email" required>
      </div>
      <div class="col-12 d-flex justify-content-end">
        <button class="btn btn-orange"><i class="bi bi-shield-check me-1"></i>Verify &amp; unlock</button>
      </div>
    </form>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

<div class="row g-3">
  <div class="col-lg-8">
    <?php foreach ($groups as $gk => $g): ?>
    <div class="card section-card mb-3 st-section" id="sec-<?= e($gk) ?>" data-st-section="<?= e($gk) ?>">
      <div class="st-sec-head">
        <span class="st-sec-ic"><i class="bi <?= e($g['icon']) ?>"></i></span>
        <div class="min-w-0">
          <div class="st-sec-title"><?= e($g['title']) ?></div>
          <div class="st-sec-hint"><?= e($g['hint']) ?></div>
        </div>
        <?php if (!$unlocked): ?><span class="ms-auto text-muted" title="Locked"><i class="bi bi-lock-fill"></i></span><?php endif; ?>
      </div>
      <div class="st-sec-body">
        <div class="row g-3">
          <?php foreach ($g['fields'] as $k => $f):
            $val = $s[$k] ?? '';
            $err = $errors[$k] ?? null;
            $cls = 'form-control form-control-sm' . ($err ? ' is-invalid' : '');
            $col = (int)$f['col'];
            $ro = $unlocked ? '' : ' readonly';
          ?>
          <div class="col-12 col-md-<?= $col ?> st-field">
            <label class="form-label small fw-semibold" for="set_<?= e($k) ?>"><?= e($f['label']) ?><?= !empty($f['required']) ? ' <span class="text-danger">*</span>' : '' ?></label>
            <?php if ($f['type'] === 'textarea'): ?>
            <textarea form="settingsForm" id="set_<?= e($k) ?>" class="<?= $cls ?>" rows="3" name="settings[<?= e($k) ?>]" placeholder="<?= e($f['ph']) ?>"<?= $ro ?>><?= e($val) ?></textarea>
            <?php else: ?>
            <input form="settingsForm" type="text" id="set_<?= e($k) ?>" class="<?= $cls ?>" name="settings[<?= e($k) ?>]" value="<?= e($val) ?>" placeholder="<?= e($f['ph']) ?>" autocomplete="off"<?= !empty($f['required']) ? ' required' : '' ?><?= $k === 'academic_year' ? ' maxlength="9" inputmode="numeric"' : '' ?><?= $ro ?>>
            <?php endif; ?>
            <?php if ($err): ?><div class="invalid-feedback d-block"><?= e($err) ?></div><?php endif; ?>
            <?php if (!empty($f['help'])): ?><div class="form-text xsmall"><?= e($f['help']) ?></div><?php endif; ?>
          </div>
          <?php endforeach; ?>
        </div>

        <?php if ($gk === 'signatories'): ?>
        <div class="st-add">
          <div class="st-add-title"><i class="bi bi-people"></i>Additional signatories</div>
          <div class="st-sig-list">
            <?php if (!$sigs): ?><div class="st-sig-empty">No additional signatories yet.</div><?php endif; ?>
            <?php foreach ($sigs as $sg): ?>
            <div class="st-sig">
              <span class="st-sig-av"><?= e(mb_strtoupper(mb_substr($sg['name'], 0, 1))) ?></span>
              <div class="min-w-0">
                <div class="st-sig-name text-truncate"><?= e($sg['name']) ?></div>
                <div class="st-sig-pos text-truncate"><?= e($sg['position']) ?></div>
              </div>
              <form method="post" class="ms-auto" data-confirm="Remove <strong><?= e(e($sg['name'])) ?></strong> from the signatories?" data-confirm-btn="Yes, remove">
                <?= csrf_field() ?><input type="hidden" name="action" value="remove_signatory"><input type="hidden" name="sig_id" value="<?= e($sg['id']) ?>">
                <button class="btn btn-outline-danger btn-sm"<?= $unlocked ? '' : ' disabled title="Unlock settings to remove"' ?> aria-label="Remove signatory"><i class="bi bi-trash"></i></button>
              </form>
            </div>
            <?php endforeach; ?>
          </div>

          <div class="st-add-title mt-3"><i class="bi bi-person-plus"></i>Add a signatory</div>
          <?php if (count($sigs) >= ST_MAX_SIGNATORIES): ?>
          <div class="alert alert-info small mb-0">You have reached the limit of <?= ST_MAX_SIGNATORIES ?> additional signatories. Remove one to add another.</div>
          <?php elseif (!$unlocked): ?>
          <div class="alert alert-info small mb-0">Unlock settings to add a signatory.</div>
          <?php else: ?>
          <form method="post" autocomplete="off" class="row g-3" id="addSigForm">
            <?= csrf_field() ?><input type="hidden" name="action" value="add_signatory">
            <?php if ($sigError): ?><div class="col-12"><div class="alert alert-danger small py-2 mb-0"><?= e($sigError) ?></div></div><?php endif; ?>
            <div class="col-md-6">
              <label class="form-label small fw-semibold" for="sigName">Name <span class="text-danger">*</span></label>
              <input type="text" id="sigName" name="sig_name" class="form-control form-control-sm" maxlength="120" placeholder="Full name" value="<?= e($sigForm['name']) ?>" required>
            </div>
            <div class="col-md-6">
              <label class="form-label small fw-semibold" for="sigPos">Position <span class="text-danger">*</span></label>
              <input type="text" id="sigPos" name="sig_position" class="form-control form-control-sm" maxlength="120" placeholder="e.g., Vice President" value="<?= e($sigForm['position']) ?>" required>
            </div>
            <div class="col-12 d-flex justify-content-end">
              <button class="btn btn-orange btn-sm"><i class="bi bi-plus-lg me-1"></i>Add signatory</button>
            </div>
          </form>
          <?php endif; ?>
        </div>
        <?php endif; ?>
      </div>
    </div>
    <?php endforeach; ?>

    <div class="st-savebar">
      <?php if ($unlocked): ?>
      <span class="st-state" id="setState"><i class="bi bi-check2-circle"></i>No changes yet</span>
      <button type="reset" form="settingsForm" class="btn btn-light btn-sm ms-auto" id="setReset">Discard</button>
      <button type="submit" form="settingsForm" class="btn btn-orange btn-sm" id="setSave" disabled><i class="bi bi-check-lg me-1"></i>Save settings</button>
      <?php else: ?>
      <span class="st-state" id="setState"><i class="bi bi-lock-fill"></i>Locked &middot; verify to make changes</span>
      <a href="#lockBar" class="btn btn-orange btn-sm ms-auto" id="goUnlock"><i class="bi bi-unlock me-1"></i>Unlock to edit</a>
      <?php endif; ?>
    </div>
  </div>

  <div class="col-lg-4">
    <div class="st-aside">
      <div class="card section-card mb-3">
        <div class="st-nav" id="stNav">
          <?php foreach ($groups as $gk => $g): ?>
          <a href="#sec-<?= e($gk) ?>" data-st-link="<?= e($gk) ?>" class="<?= isset($errorGroups[$gk]) ? 'has-error' : '' ?>">
            <span class="st-nav-ic"><i class="bi <?= e($g['icon']) ?>"></i></span><?= e($g['title']) ?><span class="st-dot"></span>
          </a>
          <?php endforeach; ?>
        </div>
      </div>

      <div class="card section-card mb-3">
        <div class="card-header d-flex align-items-center"><i class="bi bi-file-earmark-text me-2 text-orange"></i><strong>Letterhead preview</strong></div>
        <div class="card-body">
          <div class="st-sheet">
            <div class="st-sheet-head">
              <div class="st-brand">
                <img class="st-logo" src="<?= e($logoLeft) ?>" alt="" onerror="this.style.visibility='hidden'">
                <div class="st-lh">
                  <div class="st-org" id="pvOrg"></div>
                  <div class="st-col" id="pvCol"></div>
                  <div class="st-uni" id="pvUni"></div>
                  <div class="st-addr" id="pvAddr"></div>
                </div>
                <img class="st-logo" src="<?= e($logoRight) ?>" alt="" onerror="this.style.visibility='hidden'">
              </div>
              <div class="st-rule"></div>
            </div>
            <div class="st-lines"><span></span><span></span><span></span></div>
            <div class="st-sign">
              <div class="st-sign-line">
                <div class="st-sign-name" id="pvSig"></div>
                <div class="st-sign-pos" id="pvPos"></div>
              </div>
            </div>
          </div>
          <div class="small text-muted mt-3"><i class="bi bi-info-circle me-1"></i>Updates as you type.</div>
        </div>
      </div>

      <div class="card section-card">
        <div class="card-header d-flex align-items-center"><i class="bi bi-calendar3 me-2 text-orange"></i><strong>Current term</strong></div>
        <div class="card-body">
          <div class="st-chip-row">
            <span class="st-chip"><i class="bi bi-mortarboard"></i><span id="pvYear"></span></span>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>

<script>
(function () {
  var form = document.getElementById('settingsForm'),
      save = document.getElementById('setSave'),
      state = document.getElementById('setState'),
      unlocked = <?= $unlocked ? 'true' : 'false' ?>,
      fields = Array.prototype.slice.call(document.querySelectorAll('[name^="settings["]')),
      initial = fields.map(function (f) { return f.value; }),
      forced = <?= $errors ? 'true' : 'false' ?>;

  function val(k) {
    var el = document.querySelector('[name="settings[' + k + ']"]');
    return el ? el.value.trim() : '';
  }

  function put(id, text, fallback) {
    var el = document.getElementById(id), v = text || fallback || '';
    el.textContent = v;
    el.style.display = v ? '' : 'none';
  }

  function preview() {
    put('pvOrg', val('org_name'), 'Organization name');
    put('pvCol', val('college'));
    put('pvUni', val('university'));
    put('pvAddr', val('address'));
    put('pvSig', val('signatory_name'), 'Signatory name');
    put('pvPos', val('signatory_position'), 'Position');
    put('pvYear', val('academic_year') ? 'A.Y. ' + val('academic_year') : 'No academic year');
  }

  function changedCount() {
    return fields.filter(function (f, i) { return f.value !== initial[i]; }).length;
  }

  function refresh() {
    if (unlocked) {
      var n = changedCount(), d = forced || n > 0;
      fields.forEach(function (f, i) {
        f.closest('.st-field').classList.toggle('st-changed', f.value !== initial[i]);
      });
      save.disabled = !d;
      state.classList.toggle('dirty', d);
      state.innerHTML = d
        ? '<i class="bi bi-circle-fill text-warning" style="font-size:.5rem"></i>' + (n ? n + (n === 1 ? ' unsaved change' : ' unsaved changes') : 'Review and save')
        : '<i class="bi bi-check2-circle"></i>No changes yet';
    }
    preview();
  }

  document.addEventListener('input', function (e) {
    if (!e.target.form || e.target.form !== form) return;
    forced = false;
    if (e.target.classList) e.target.classList.remove('is-invalid');
    refresh();
  });
  form.addEventListener('reset', function () {
    forced = false;
    setTimeout(function () {
      Array.prototype.forEach.call(document.querySelectorAll('.is-invalid'), function (el) { el.classList.remove('is-invalid'); });
      refresh();
    }, 0);
  });
  form.addEventListener('submit', function () {
    form.dataset.submitting = '1';
    save.innerHTML = '<span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>Saving';
    setTimeout(function () { save.disabled = true; }, 0);
  });
  window.addEventListener('beforeunload', function (e) {
    if (unlocked && (forced || changedCount() > 0) && !form.dataset.submitting) { e.preventDefault(); e.returnValue = ''; }
  });

  var goUnlock = document.getElementById('goUnlock');
  if (goUnlock) {
    goUnlock.addEventListener('click', function (e) {
      e.preventDefault();
      var box = document.getElementById('unlockBox');
      if (box && window.bootstrap) { bootstrap.Collapse.getOrCreateInstance(box, { toggle: false }).show(); }
      document.getElementById('lockBar').scrollIntoView({ behavior: 'smooth', block: 'start' });
      setTimeout(function () { var a = document.querySelector('#unlockBox input'); if (a) a.focus(); }, 350);
    });
  }

  var unlockForm = document.getElementById('unlockForm');
  if (unlockForm) {
    var otpBox = unlockForm.querySelector('[data-otp]'),
        sendBtn = otpBox.querySelector('[data-otp-send]'),
        otpStatus = otpBox.querySelector('[data-otp-status]'),
        sendLabel = sendBtn.innerHTML,
        sendTimer = null;
    var say = function (msg, good) {
      otpStatus.textContent = msg;
      otpStatus.className = 'small mb-2 ' + (good ? 'text-success' : 'text-danger');
    };
    var lockSend = function (sec) {
      var wait = sec;
      sendBtn.disabled = true;
      sendBtn.textContent = 'Resend in ' + wait + 's';
      if (sendTimer) clearInterval(sendTimer);
      sendTimer = setInterval(function () {
        wait--;
        if (wait <= 0) {
          clearInterval(sendTimer);
          sendBtn.disabled = false;
          sendBtn.innerHTML = '<i class="bi bi-envelope-check"></i> Resend code';
        } else {
          sendBtn.textContent = 'Resend in ' + wait + 's';
        }
      }, 1000);
    };
    sendBtn.addEventListener('click', function () {
      var pass = document.getElementById('unlockPass');
      if (!pass.value) { say('Enter your account password first.', false); pass.focus(); return; }
      var fd = new FormData();
      fd.append('_token', unlockForm.elements._token.value);
      fd.append('action', 'send_otp');
      fd.append('account_password', pass.value);
      sendBtn.disabled = true;
      sendBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Sending…';
      fetch(window.location.href, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
        .then(function (r) { return r.json(); })
        .then(function (d) {
          say(d.message || 'Something went wrong.', !!d.ok);
          if (d.wait) { lockSend(d.wait); } else { sendBtn.disabled = false; sendBtn.innerHTML = sendLabel; }
          if (d.ok) document.getElementById('unlockOtp').focus();
        })
        .catch(function () {
          say('Could not send the code. Please refresh the page and try again.', false);
          sendBtn.disabled = false;
          sendBtn.innerHTML = sendLabel;
        });
    });
  }

  var timer = document.getElementById('unlockTimer');
  if (timer) {
    var left = <?= (int)$remaining ?>;
    var tick = function () {
      if (left <= 0) { window.location.reload(); return; }
      var m = Math.floor(left / 60), s = left % 60;
      timer.textContent = (m < 10 ? '0' : '') + m + ':' + (s < 10 ? '0' : '') + s;
      left -= 1;
    };
    tick();
    setInterval(tick, 1000);
  }

  var links = Array.prototype.slice.call(document.querySelectorAll('[data-st-link]')),
      sections = Array.prototype.slice.call(document.querySelectorAll('[data-st-section]'));

  function activate(key) {
    links.forEach(function (a) { a.classList.toggle('active', a.getAttribute('data-st-link') === key); });
  }

  var lockUntil = 0, queued = false, pinned = '', pinPos = null;

  function scrollParent(el) {
    var n = el ? el.parentElement : null;
    while (n && n !== document.body && n !== document.documentElement) {
      var oy = window.getComputedStyle(n).overflowY;
      if ((oy === 'auto' || oy === 'scroll') && n.scrollHeight > n.clientHeight) return n;
      n = n.parentElement;
    }
    return document.scrollingElement || document.documentElement;
  }

  function measure() {
    var sc = scrollParent(sections[0]);
    var isDoc = sc === document.scrollingElement || sc === document.documentElement || sc === document.body;
    var view = isDoc ? window.innerHeight : sc.clientHeight;
    var base = isDoc ? 0 : sc.getBoundingClientRect().top;
    var pos = sc.scrollTop;
    var max = Math.max(0, sc.scrollHeight - view);
    var line = view * 0.3;
    var marks = sections.map(function (s, i) {
      return i === 0 ? -Infinity : s.getBoundingClientRect().top - base + pos - line;
    });
    var r = -1;
    for (var i = 1; i < marks.length; i++) { if (marks[i] > max) { r = i; break; } }
    if (r > 0) {
      var prev = marks[r - 1] === -Infinity ? 0 : marks[r - 1];
      var m = marks.length - r;
      for (var j = 0; j < m - 1; j++) marks[r + j] = prev + (max - prev) * (j + 1) / m;
      marks[marks.length - 1] = Math.max(max - 16, prev + 1);
    }
    return { pos: pos, max: max, marks: marks };
  }

  function currentKey(info) {
    var key = sections[0].getAttribute('data-st-section');
    if (info.max <= 16) return key;
    if (info.pos >= info.max - 4) return sections[sections.length - 1].getAttribute('data-st-section');
    info.marks.forEach(function (mk, i) {
      if (info.pos >= mk) key = sections[i].getAttribute('data-st-section');
    });
    return key;
  }

  function sync() {
    queued = false;
    if (!sections.length || Date.now() < lockUntil) return;
    var info = measure();
    if (pinned) {
      if (pinPos === null) pinPos = info.pos;
      if (Math.abs(info.pos - pinPos) <= 6) { activate(pinned); return; }
      pinned = '';
      pinPos = null;
    }
    activate(currentKey(info));
  }

  function queueSync() {
    if (queued) return;
    queued = true;
    window.requestAnimationFrame(sync);
  }

  links.forEach(function (a) {
    a.addEventListener('click', function (e) {
      e.preventDefault();
      var key = a.getAttribute('data-st-link');
      var t = document.getElementById('sec-' + key);
      lockUntil = Date.now() + 900;
      pinned = key;
      pinPos = null;
      if (t) t.scrollIntoView({ behavior: 'smooth', block: 'start' });
      activate(key);
      window.setTimeout(queueSync, 950);
    });
  });

  document.addEventListener('scroll', queueSync, true);
  window.addEventListener('resize', queueSync);

  var firstInvalid = document.querySelector('.is-invalid');
  if (firstInvalid) firstInvalid.focus();
  if (sections.length) activate(currentKey(measure()));
  refresh();
})();
</script>
<?php require_once __DIR__ . '/../../src/footer.php'; ?>