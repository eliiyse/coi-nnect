<?php
require_once __DIR__ . '/../../src/auth.php';
require_permission('system.manage');

const BK_DIR = __DIR__ . '/../../storage/backups';
const BK_MAGIC = 'COIBAK2';
const BK_HEADER = '-- COI-NNECT-BACKUP v2';
const BK_MAX = 67108864;
const BK_KEEP = 10;
const BK_OTP_TTL = 600;
const BK_OTP_COOLDOWN = 60;
const BK_OTP_TRIES = 5;
const BK_OTP_MAX_SENDS = 5;

function bk_dir(): string {
    if (!is_dir(BK_DIR)) {
        @mkdir(BK_DIR, 0750, true);
    }
    if (is_dir(BK_DIR)) {
        if (!is_file(BK_DIR . '/.htaccess')) {
            @file_put_contents(BK_DIR . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
        }
        if (!is_file(BK_DIR . '/index.html')) {
            @file_put_contents(BK_DIR . '/index.html', '');
        }
    }
    return BK_DIR;
}

function bk_ready(): bool {
    $d = bk_dir();
    return is_dir($d) && is_writable($d);
}

function bk_key(): string {
    $f = bk_dir() . '/.key';
    if (!is_file($f)) {
        @file_put_contents($f, bin2hex(random_bytes(32)));
        @chmod($f, 0600);
    }
    return trim((string)@file_get_contents($f));
}

function bk_encrypt(string $plain, string $secret, bool $isPassphrase): string {
    $salt = random_bytes(16);
    $iv = random_bytes(12);
    $key = hash_pbkdf2('sha256', $secret, $salt, $isPassphrase ? 200000 : 1, 32, true);
    $tag = '';
    $ct = openssl_encrypt(gzcompress($plain, 6), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, BK_MAGIC);
    return BK_MAGIC . $salt . $iv . $tag . $ct;
}

function bk_decrypt(string $blob, string $secret, bool $isPassphrase): ?string {
    $m = strlen(BK_MAGIC);
    if (strlen($blob) < $m + 45 || strncmp($blob, BK_MAGIC, $m) !== 0 || $secret === '') {
        return null;
    }
    $salt = substr($blob, $m, 16);
    $iv = substr($blob, $m + 16, 12);
    $tag = substr($blob, $m + 28, 16);
    $ct = substr($blob, $m + 44);
    $key = hash_pbkdf2('sha256', $secret, $salt, $isPassphrase ? 200000 : 1, 32, true);
    $z = openssl_decrypt($ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, BK_MAGIC);
    if ($z === false) {
        return null;
    }
    $plain = @gzuncompress($z);
    return $plain === false ? null : $plain;
}

function bk_tables(PDO $pdo): array {
    $out = [];
    foreach ($pdo->query('SHOW FULL TABLES WHERE Table_type = "BASE TABLE"')->fetchAll(PDO::FETCH_NUM) as $r) {
        if (preg_match('/^[A-Za-z0-9_]+$/', $r[0])) {
            $out[] = $r[0];
        }
    }
    return $out;
}

function bk_fk_map(PDO $pdo): array {
    try {
        $st = $pdo->query('SELECT TABLE_NAME t, REFERENCED_TABLE_NAME r FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL');
        $map = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $map[$r['t']][$r['r']] = true;
        }
        return array_map('array_keys', $map);
    } catch (Throwable $e) {
        return [];
    }
}

function bk_with_parents(array $sel, array $map): array {
    $seen = array_fill_keys($sel, true);
    $queue = $sel;
    while ($queue) {
        $t = array_shift($queue);
        foreach ($map[$t] ?? [] as $parent) {
            if (!isset($seen[$parent])) {
                $seen[$parent] = true;
                $queue[] = $parent;
            }
        }
    }
    return array_keys($seen);
}

function bk_with_related(array $sel, array $map): array {
    $children = [];
    foreach ($map as $child => $parents) {
        foreach ($parents as $parent) {
            $children[$parent][] = $child;
        }
    }
    $seen = array_fill_keys($sel, true);
    $queue = $sel;
    while ($queue) {
        $t = array_shift($queue);
        foreach ($children[$t] ?? [] as $child) {
            if (!isset($seen[$child])) {
                $seen[$child] = true;
                $queue[] = $child;
            }
        }
    }
    return bk_with_parents(array_keys($seen), $map);
}

function bk_group(string $t): string {
    if (preg_match('/^(users|roles|permissions|role_permissions|user_roles)$/', $t)) {
        return 'Accounts & access';
    }
    if (strpos($t, 'financial_') === 0) {
        return 'Finance';
    }
    if (preg_match('/student|member|enroll/', $t)) {
        return 'Students';
    }
    if (preg_match('/attend|event/', $t)) {
        return 'Attendance & events';
    }
    if (preg_match('/log|audit|notif/', $t)) {
        return 'Logs & notifications';
    }
    return 'Other';
}

function bk_groups(array $tables): array {
    $order = ['Accounts & access', 'Students', 'Attendance & events', 'Finance', 'Logs & notifications', 'Other'];
    $g = array_fill_keys($order, []);
    foreach ($tables as $t) {
        $g[bk_group($t)][] = $t;
    }
    return array_filter($g);
}

function bk_build(PDO $pdo, array $tables): string {
    $body = "SET FOREIGN_KEY_CHECKS=0;\n";
    $counts = [];
    foreach ($tables as $table) {
        $create = $pdo->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_ASSOC);
        if (!isset($create['Create Table'])) {
            continue;
        }
        $ddl = preg_replace('/\s*\n\s*/', ' ', $create['Create Table']);
        $body .= "DROP TABLE IF EXISTS `$table`;\n" . $ddl . ";\n";
        $n = 0;
        $buf = [];
        $cols = null;
        foreach ($pdo->query("SELECT * FROM `$table`", PDO::FETCH_ASSOC) as $r) {
            if ($cols === null) {
                $cols = '`' . implode('`,`', array_keys($r)) . '`';
            }
            $v = array_map(function ($x) use ($pdo) {
                return $x === null ? 'NULL' : str_replace(["\r", "\n"], ['\\r', '\\n'], $pdo->quote((string)$x));
            }, array_values($r));
            $buf[] = '(' . implode(',', $v) . ')';
            $n++;
            if (count($buf) >= 100) {
                $body .= "INSERT INTO `$table` ($cols) VALUES " . implode(',', $buf) . ";\n";
                $buf = [];
            }
        }
        if ($buf) {
            $body .= "INSERT INTO `$table` ($cols) VALUES " . implode(',', $buf) . ";\n";
        }
        $counts[$table] = $n;
    }
    $body .= "SET FOREIGN_KEY_CHECKS=1;\n";
    $head = [BK_HEADER, '-- Generated: ' . date('Y-m-d H:i:s')];
    foreach ($counts as $t => $n) {
        $head[] = '-- Table: ' . $t . ' rows=' . $n;
    }
    $head[] = '-- Checksum: ' . hash('sha256', $body);
    return implode("\n", $head) . "\n\n" . $body;
}

function bk_single_statement(string $s): bool {
    $len = strlen($s);
    $q = null;
    $semi = 0;
    for ($i = 0; $i < $len; $i++) {
        $c = $s[$i];
        if ($q !== null) {
            if ($c === '\\' && $q !== '`') {
                $i++;
                continue;
            }
            if ($c === $q) {
                if (($s[$i + 1] ?? '') === $q) {
                    $i++;
                    continue;
                }
                $q = null;
            }
            continue;
        }
        if ($c === "'" || $c === '"' || $c === '`') {
            $q = $c;
            continue;
        }
        if ($c === ';') {
            if ($i !== $len - 1) {
                return false;
            }
            $semi++;
        }
        if ($c === '#') {
            return false;
        }
        if ($c === '-' && ($s[$i + 1] ?? '') === '-') {
            return false;
        }
        if ($c === '/' && ($s[$i + 1] ?? '') === '*') {
            return false;
        }
    }
    return $q === null && $semi === 1;
}

function bk_parse(string $plain): ?array {
    $parts = explode("\n\n", $plain, 2);
    if (count($parts) !== 2) {
        return null;
    }
    [$head, $body] = $parts;
    $hl = explode("\n", $head);
    if (($hl[0] ?? '') !== BK_HEADER) {
        return null;
    }
    $meta = ['generated' => '', 'checksum' => '', 'rows' => []];
    foreach ($hl as $l) {
        if (preg_match('/^-- Generated: (.+)$/', $l, $m)) {
            $meta['generated'] = $m[1];
        } elseif (preg_match('/^-- Checksum: ([a-f0-9]{64})$/', $l, $m)) {
            $meta['checksum'] = $m[1];
        } elseif (preg_match('/^-- Table: ([A-Za-z0-9_]+) rows=(\d+)$/', $l, $m)) {
            $meta['rows'][$m[1]] = (int)$m[2];
        }
    }
    if ($meta['checksum'] === '' || !hash_equals($meta['checksum'], hash('sha256', $body))) {
        return null;
    }
    $tables = [];
    foreach (explode("\n", $body) as $line) {
        if ($line === '' || $line === 'SET FOREIGN_KEY_CHECKS=0;' || $line === 'SET FOREIGN_KEY_CHECKS=1;') {
            continue;
        }
        if (!bk_single_statement($line)) {
            return null;
        }
        if (preg_match('/^DROP TABLE IF EXISTS `([A-Za-z0-9_]+)`;$/', $line, $m)) {
            $tables[$m[1]]['drop'] = $line;
        } elseif (preg_match('/^CREATE TABLE `([A-Za-z0-9_]+)` \(/', $line, $m)) {
            $tables[$m[1]]['create'] = $line;
        } elseif (preg_match('/^INSERT INTO `([A-Za-z0-9_]+)` \(`[^;()]+`\) VALUES \(/', $line, $m)) {
            $tables[$m[1]]['inserts'][] = $line;
        } else {
            return null;
        }
    }
    foreach ($tables as $t) {
        if (!isset($t['drop'], $t['create'])) {
            return null;
        }
    }
    return ['meta' => $meta, 'tables' => $tables];
}

function bk_password_ok(PDO $pdo, string $pw): bool {
    if ($pw === '') {
        return false;
    }
    $cols = array_column($pdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_ASSOC), 'Field');
    $col = in_array('password_hash', $cols, true) ? 'password_hash' : (in_array('password', $cols, true) ? 'password' : null);
    if ($col === null) {
        return false;
    }
    $h = scalar("SELECT `$col` FROM users WHERE id=?", [(int)($_SESSION['user_id'] ?? 0)]);
    return is_string($h) && $h !== '' && password_verify($pw, $h);
}

function bk_throttled(): bool {
    return ($_SESSION['bk_lock'] ?? 0) > time();
}

function bk_fail(): void {
    $_SESSION['bk_fail'] = ($_SESSION['bk_fail'] ?? 0) + 1;
    if ($_SESSION['bk_fail'] >= 5) {
        $_SESSION['bk_lock'] = time() + 900;
        $_SESSION['bk_fail'] = 0;
    }
}

function bk_clear_pending(): void {
    $p = $_SESSION['bk_pending'] ?? null;
    if ($p && preg_match('/^[a-f0-9]{32}$/', $p['token'])) {
        @unlink(bk_dir() . '/pending_' . $p['token'] . '.coisnap');
    }
    unset($_SESSION['bk_pending']);
}

function bk_housekeeping(): void {
    foreach (glob(bk_dir() . '/pending_*.coisnap') ?: [] as $f) {
        if (filemtime($f) < time() - 900) {
            @unlink($f);
        }
    }
    $snaps = glob(bk_dir() . '/snap_*.coisnap') ?: [];
    rsort($snaps);
    foreach (array_slice($snaps, BK_KEEP) as $f) {
        @unlink($f);
    }
}

function bk_json(bool $ok, string $message, array $extra = []): void {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode(['ok' => $ok, 'message' => $message] + $extra);
    exit;
}

function bk_mask(string $email): string {
    $parts = explode('@', $email, 2);
    $local = $parts[0];
    return substr($local, 0, 1) . str_repeat('*', max(2, strlen($local) - 1)) . '@' . ($parts[1] ?? '');
}


function bk_mail_target(): ?string {
    $mailConfig = __DIR__ . '/../../config/mail.php';

    if (!is_file($mailConfig)) {
        error_log('Backup mail configuration not found: ' . $mailConfig);
        return null;
    }

    require_once __DIR__ . '/../../src/mailer.php';

    $to = defined('BACKUP_OTP_TO') ? (string) BACKUP_OTP_TO : '';

    return filter_var($to, FILTER_VALIDATE_EMAIL) ? $to : null;
}


function bk_otp_issue(string $purpose): string {
    $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $salt = bin2hex(random_bytes(16));
    $uid = (int)($_SESSION['user_id'] ?? 0);
    $_SESSION['bk_otp'] = [
        'purpose' => $purpose,
        'uid' => $uid,
        'salt' => $salt,
        'hash' => hash_hmac('sha256', $code, $salt . '|' . $purpose . '|' . $uid),
        'exp' => time() + BK_OTP_TTL,
        'tries' => 0,
    ];
    return $code;
}

function bk_otp_verify(string $purpose, string $code): bool {
    $o = $_SESSION['bk_otp'] ?? null;
    if (!is_array($o) || !preg_match('/^\d{6}$/', $code)) {
        return false;
    }
    if (time() > $o['exp'] || $o['tries'] >= BK_OTP_TRIES) {
        unset($_SESSION['bk_otp']);
        return false;
    }
    if ($o['purpose'] !== $purpose || $o['uid'] !== (int)($_SESSION['user_id'] ?? 0)) {
        return false;
    }
    $_SESSION['bk_otp']['tries']++;
    $calc = hash_hmac('sha256', $code, $o['salt'] . '|' . $purpose . '|' . $o['uid']);
    if (hash_equals($o['hash'], $calc)) {
        unset($_SESSION['bk_otp']);
        return true;
    }
    return false;
}

function bk_otp_mail(string $code, string $purpose): string {
    $what = $purpose === 'download' ? 'create a database backup' : 'restore a database backup';
    return '<div style="font-family:Arial,sans-serif;max-width:480px;margin:auto;padding:24px;border:1px solid #e8ebf0;border-radius:12px">'
        . '<h2 style="margin:0 0 8px;color:#14213d">COI-Nnect verification code</h2>'
        . '<p style="color:#555;font-size:14px">Use this code to ' . e($what) . '. It expires in ' . (int)(BK_OTP_TTL / 60) . ' minutes and works only once.</p>'
        . '<div style="font-size:34px;font-weight:700;letter-spacing:8px;text-align:center;background:#f6f7f9;border-radius:10px;padding:16px;margin:16px 0;color:#f26b1d">' . e($code) . '</div>'
        . '<p style="color:#777;font-size:12px">Requested by ' . e($_SESSION['username'] ?? 'unknown') . ' from IP ' . e($_SERVER['REMOTE_ADDR'] ?? 'unknown') . ' on ' . e(date('Y-m-d H:i:s')) . '. If this was not you, change your password immediately and never share this code.</p>'
        . '</div>';
}

function bk_otp_box(string $purpose): string {
    return '<div class="bk-otp" data-otp data-purpose="' . e($purpose) . '">'
        . '<div class="bk-otp-step"><span class="bk-otp-n">1</span><div class="bk-otp-main">'
        . '<label class="form-label small fw-semibold mb-1">Confirm your password</label>'
        . '<div class="bk-pw">'
        . '<input type="password" name="account_password" class="form-control" autocomplete="current-password" placeholder="Your account password" required>'
        . '<button type="button" class="bk-eye" data-pw-toggle tabindex="-1" aria-label="Show or hide password"><i class="bi bi-eye"></i></button>'
        . '</div></div></div>'
        . '<div class="bk-otp-step"><span class="bk-otp-n">2</span><div class="bk-otp-main">'
        . '<label class="form-label small fw-semibold mb-1">Get your code</label>'
        . '<button type="button" class="btn btn-orange btn-sm w-100 bk-send" data-otp-send><i class="bi bi-envelope-check"></i> Email me a code</button>'
        . '<div class="bk-status d-none" data-otp-status></div>'
        . '</div></div>'
        . '<div class="bk-otp-step"><span class="bk-otp-n">3</span><div class="bk-otp-main">'
        . '<label class="form-label small fw-semibold mb-1">Enter the 6-digit code</label>'
        . '<input type="text" name="otp" class="form-control bk-otp-code" inputmode="numeric" pattern="\d{6}" maxlength="6" autocomplete="one-time-code" placeholder="000000" required>'
        . '</div></div>'
        . '</div>';
}

$self = strtok($_SERVER['REQUEST_URI'], '?');
$pdo = db();
$allTables = bk_tables($pdo);
bk_housekeeping();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if (!in_array($action, ['send_otp', 'download', 'analyze', 'restore', 'cancel'], true)) {
        redirect($self);
    }

    if ($action === 'cancel') {
        bk_clear_pending();
        flash('info', 'Restore cancelled. Nothing was changed.');
        redirect($self);
    }

    if (bk_throttled()) {
        if ($action === 'send_otp') {
            bk_json(false, 'Too many failed attempts. Backup and restore are locked for 15 minutes.');
        }
        flash('danger', 'Too many failed attempts. Backup and restore are locked for 15 minutes.');
        redirect($self);
    }

    if ($action === 'send_otp') {
        $purpose = (string)($_POST['purpose'] ?? '');
        if (!in_array($purpose, ['download', 'analyze'], true)) {
            bk_json(false, 'Invalid request.');
        }
        if (!bk_password_ok($pdo, (string)($_POST['account_password'] ?? ''))) {
            bk_fail();
            log_activity('Backup password check failed', 'System', 0, 'Failed re-authentication before sending a code for: ' . $purpose);
            bk_json(false, 'Your account password is incorrect.');
        }
        $sent = array_values(array_filter((array)($_SESSION['bk_sends'] ?? []), fn($t) => (int)$t > time() - 3600));
        $wait = $sent ? BK_OTP_COOLDOWN - (time() - max($sent)) : 0;
        if ($wait > 0) {
            bk_json(false, 'Please wait ' . $wait . ' seconds before requesting another code.', ['wait' => $wait]);
        }
        if (count($sent) >= BK_OTP_MAX_SENDS) {
            bk_json(false, 'Too many codes requested. Please try again in a while.');
        }
        $to = bk_mail_target();
        if ($to === null) {
            bk_json(false, 'Email is not set up yet. Set the MAIL_* values in your .env file first.');
        }
        $code = bk_otp_issue($purpose);
        if (!send_mail($to, 'COI-Nnect verification code', bk_otp_mail($code, $purpose), 'Your COI-Nnect verification code is ' . $code . '. It expires in ' . (int)(BK_OTP_TTL / 60) . ' minutes.')) {
            unset($_SESSION['bk_otp']);
            bk_json(false, 'The email could not be sent. Please check the mail settings.');
        }
        $sent[] = time();
        $_SESSION['bk_sends'] = $sent;
        log_activity('Backup verification code sent', 'System', 0, 'Purpose: ' . $purpose . ' | sent to ' . bk_mask($to));
        bk_json(true, 'A code was sent to ' . bk_mask($to) . '. It expires in ' . (int)(BK_OTP_TTL / 60) . ' minutes.', ['wait' => BK_OTP_COOLDOWN]);
    }

    if ($action === 'download' || $action === 'analyze') {
        if (!bk_otp_verify($action, (string)($_POST['otp'] ?? ''))) {
            bk_fail();
            log_activity('Backup verification code failed', 'System', 0, 'Wrong or expired code for action: ' . $action);
            flash('danger', 'The verification code is incorrect or has expired. Request a new code and try again.');
            redirect($self);
        }
        unset($_SESSION['bk_fail']);
    }

    if ($action === 'download') {
        $full = !empty($_POST['full']);
        if ($full) {
            $sel = $allTables;
        } else {
            $sel = array_values(array_intersect($allTables, array_map('strval', (array)($_POST['tables'] ?? []))));
            if (!empty($_POST['with_parents'])) {
                $sel = array_values(array_intersect($allTables, bk_with_related($sel, bk_fk_map($pdo))));
            }
        }
        if (!$sel) {
            flash('danger', $full ? 'There are no tables to back up.' : 'Select at least one table to back up.');
            redirect($self);
        }
        $blob = bk_encrypt(bk_build($pdo, $sel), bk_key(), false);
        log_activity($full ? 'Downloaded full encrypted database backup' : 'Downloaded encrypted database backup', 'System', 0, count($sel) . ' tables: ' . implode(', ', $sel) . ' | sha256 ' . hash('sha256', $blob));
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="coi_nnect_' . ($full ? 'full_' : '') . 'backup_' . date('Ymd_His') . '.coibak"');
        header('Content-Length: ' . strlen($blob));
        header('Cache-Control: no-store');
        echo $blob;
        exit;
    }

    if ($action === 'analyze') {
        if (!bk_ready()) {
            flash('danger', 'The storage/backups folder is not writable, so a safety snapshot cannot be created. Restore is disabled.');
            redirect($self);
        }
        $plain = null;
        $label = '';
        if (($_POST['source'] ?? '') === 'snapshot') {
            $name = basename((string)($_POST['snapshot'] ?? ''));
            $path = bk_dir() . '/' . $name;
            if (preg_match('/^snap_\d{8}_\d{6}_[a-f0-9]{8}\.coisnap$/', $name) && is_file($path)) {
                $plain = bk_decrypt((string)file_get_contents($path), bk_key(), false);
                $label = 'Safety snapshot ' . $name;
            }
        } else {
            $f = $_FILES['backup_file'] ?? null;
            if ($f && ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_uploaded_file($f['tmp_name']) && $f['size'] > 0 && $f['size'] <= BK_MAX) {
                $raw = (string)file_get_contents($f['tmp_name']);
                $plain = bk_decrypt($raw, bk_key(), false);
                $legacy = (string)($_POST['legacy_passphrase'] ?? '');
                if ($plain === null && $legacy !== '') {
                    $plain = bk_decrypt($raw, $legacy, true);
                }
                $label = 'Uploaded file ' . basename($f['name']);
            }
        }
        $parsed = $plain !== null ? bk_parse($plain) : null;
        if (!$parsed) {
            bk_fail();
            log_activity('Backup restore rejected', 'System', 0, 'File could not be opened or failed validation.');
            flash('danger', 'The backup could not be opened: damaged file, not a valid COI-Nnect backup, or it was made on a server with a different encryption key.');
            redirect($self);
        }
        bk_clear_pending();
        $token = bin2hex(random_bytes(16));
        file_put_contents(bk_dir() . '/pending_' . $token . '.coisnap', bk_encrypt($plain, bk_key(), false));
        $_SESSION['bk_pending'] = ['token' => $token, 'at' => time(), 'label' => $label];
        log_activity('Backup opened for restore', 'System', 0, $label . ' | tables in file: ' . implode(', ', array_keys($parsed['tables'])));
        redirect($self);
    }

    if ($action === 'restore') {
        $p = $_SESSION['bk_pending'] ?? null;
        $file = $p ? bk_dir() . '/pending_' . $p['token'] . '.coisnap' : '';
        if (!$p || time() - $p['at'] > 600 || !is_file($file) || !hash_equals($p['token'], (string)($_POST['token'] ?? ''))) {
            bk_clear_pending();
            flash('danger', 'The restore session expired. Please open the backup again.');
            redirect($self);
        }
        if (($_POST['confirm_text'] ?? '') !== 'RESTORE') {
            flash('danger', 'Type RESTORE exactly to confirm.');
            redirect($self);
        }
        $parsed = bk_parse((string)bk_decrypt((string)file_get_contents($file), bk_key(), false));
        if (!$parsed) {
            bk_clear_pending();
            flash('danger', 'The pending backup could not be read. Please open it again.');
            redirect($self);
        }
        $sel = array_values(array_intersect(array_keys($parsed['tables']), array_map('strval', (array)($_POST['tables'] ?? []))));
        if (!$sel) {
            flash('danger', 'Select at least one table to restore.');
            redirect($self);
        }
        $live = array_values(array_intersect($sel, $allTables));
        $snapName = '';
        if ($live) {
            $snapName = 'snap_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.coisnap';
            $written = @file_put_contents(bk_dir() . '/' . $snapName, bk_encrypt(bk_build($pdo, $live), bk_key(), false));
            if (!$written) {
                flash('danger', 'Could not create the safety snapshot, so the restore was not started.');
                redirect($self);
            }
        }
        @set_time_limit(0);
        $error = null;
        try {
            $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
            foreach ($sel as $t) {
                $pdo->exec($parsed['tables'][$t]['drop']);
                $pdo->exec($parsed['tables'][$t]['create']);
                foreach ($parsed['tables'][$t]['inserts'] ?? [] as $ins) {
                    $pdo->exec($ins);
                }
            }
        } catch (Throwable $ex) {
            $error = $ex->getMessage();
            error_log('Restore failed: ' . $error);
        }
        try {
            $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        } catch (Throwable $ex) {
        }
        bk_clear_pending();
        if ($error !== null) {
            try {
                log_activity('Database restore FAILED', 'System', 0, implode(', ', $sel) . ' | snapshot ' . $snapName . ' | ' . $error);
            } catch (Throwable $ex) {
            }
            flash('danger', 'Restore stopped with an error: ' . $error . ($snapName ? ' — your previous data was saved as snapshot ' . $snapName . ' and can be restored below.' : ''));
            redirect($self);
        }
        try {
            log_activity('Database restored', 'System', 0, count($sel) . ' tables: ' . implode(', ', $sel) . ($snapName ? ' | safety snapshot ' . $snapName : ''));
        } catch (Throwable $ex) {
        }
        flash('success', 'Restore complete. ' . count($sel) . ' table' . (count($sel) === 1 ? '' : 's') . ' restored: ' . implode(', ', $sel) . '.' . ($snapName ? ' Your previous data was saved as a safety snapshot, so you can undo this if needed.' : ''));
        redirect($self);
    }
}

$pending = null;
$pendingParsed = null;
if (!empty($_SESSION['bk_pending'])) {
    $p = $_SESSION['bk_pending'];
    $file = bk_dir() . '/pending_' . $p['token'] . '.coisnap';
    if (time() - $p['at'] <= 600 && is_file($file)) {
        $pendingParsed = bk_parse((string)bk_decrypt((string)file_get_contents($file), bk_key(), false));
    }
    if ($pendingParsed) {
        $pending = $p;
    } else {
        bk_clear_pending();
    }
}

$snapshots = [];
foreach (glob(bk_dir() . '/snap_*.coisnap') ?: [] as $f) {
    $snapshots[] = ['name' => basename($f), 'time' => filemtime($f), 'size' => filesize($f)];
}
usort($snapshots, fn($a, $b) => $b['time'] <=> $a['time']);

$rowCounts = [];
foreach ($allTables as $t) {
    $rowCounts[$t] = (int)scalar("SELECT COUNT(*) FROM `$t`");
}
$totalRows = array_sum($rowCounts);
$groupedAll = bk_groups($allTables);
$groupRows = [];
foreach ($groupedAll as $g => $tabs) {
    $groupRows[$g] = 0;
    foreach ($tabs as $t) {
        $groupRows[$g] += $rowCounts[$t];
    }
}
$fkMap = bk_fk_map($pdo);
$linkMap = [];
foreach ($allTables as $t) {
    $linkMap[$t] = array_values(array_diff(bk_with_related([$t], $fkMap), [$t]));
}

function bk_stepper(array $labels): string {
    $h = '<div class="bk-stepper">';
    foreach ($labels as $i => $l) {
        if ($i) {
            $h .= '<span class="bk-line"></span>';
        }
        $h .= '<div class="bk-dot" data-dot="' . $i . '"><span class="n">' . ($i + 1) . '</span><small>' . e($l) . '</small></div>';
    }
    return $h . '</div>';
}

$page_title = 'Backup & Restore';
require_once __DIR__ . '/../../src/header.php';
?>

<style>
.bk-tile{border:1px solid #e8ebf0;border-radius:14px;background:#fff;padding:16px 18px;display:flex;align-items:center;gap:14px;height:100%}
.bk-tile .ico{width:44px;height:44px;border-radius:12px;display:grid;place-items:center;font-size:1.25rem;background:#fff4ec;color:#f26b1d;flex:none}
.bk-tile .num{font-size:1.35rem;font-weight:700;line-height:1.1}
.bk-tile .lbl{font-size:.75rem;color:#6b7280}
.bk-action{border:1px solid #e8ebf0;border-radius:16px;background:#fff;padding:26px;height:100%;display:flex;flex-direction:column;transition:box-shadow .15s,transform .15s}
.bk-action:hover{box-shadow:0 10px 28px rgba(20,33,61,.09);transform:translateY(-2px)}
.bk-action .big{width:58px;height:58px;border-radius:16px;display:grid;place-items:center;font-size:1.6rem;margin-bottom:16px}
.bk-action h5{font-weight:700;margin-bottom:6px}
.bk-action p{font-size:.85rem;color:#6b7280;flex:1}
.bk-stepper{display:flex;align-items:center;gap:8px;padding:14px 22px;border-bottom:1px solid #e4e8ee;background:#f8f9fb;flex-shrink:0}
.bk-dot{display:flex;align-items:center;gap:8px;color:#9aa1ad}
.bk-dot .n{width:26px;height:26px;border-radius:50%;display:grid;place-items:center;font-size:.78rem;font-weight:700;background:#e8ebf0;color:#6b7280}
.bk-dot small{font-weight:600;font-size:.78rem}
.bk-dot.active{color:#14213d}
.bk-dot.active .n{background:#f26b1d;color:#fff}
.bk-dot.done .n{background:#198754;color:#fff}
.bk-dot.done{color:#198754}
.bk-line{flex:1;height:2px;background:#e8ebf0;min-width:16px}
.bk-group{border:1px solid #e8ebf0;border-radius:12px;margin-bottom:10px;overflow:hidden}
.bk-group-head{background:#f6f7f9;padding:8px 12px;display:flex;align-items:center;gap:8px;font-weight:600;font-size:.84rem}
.bk-row{display:flex;align-items:center;gap:10px;padding:7px 12px;border-top:1px solid #f0f2f5;font-size:.84rem;cursor:pointer;margin:0}
.bk-row:hover{background:#fffaf5}
.bk-row .meta{margin-left:auto;color:#6b7280;font-size:.75rem;text-align:right}
.bk-scroll{max-height:340px;overflow-y:auto;padding-right:2px}
.bk-drop{position:relative;border:2px dashed #cfd5df;border-radius:14px;padding:26px;text-align:center;background:#fafbfc;transition:.15s}
.bk-drop:hover{border-color:#f26b1d;background:#fff8f2}
.bk-drop input{position:absolute;inset:0;opacity:0;cursor:pointer;width:100%}
.bk-drop i{font-size:2rem;color:#f26b1d}
.bk-chip{border-radius:999px}
.bk-summary{background:#f8f9fb;border:1px solid #e4e8ee;border-left:3px solid #F5821F;border-radius:12px;padding:14px 16px}
.mx-content{border:0;border-radius:16px;overflow:hidden;background:#fff;box-shadow:0 28px 70px rgba(11,31,58,.4)}
.mx-head{display:grid;grid-template-columns:44px minmax(0,1fr) 36px;align-items:center;column-gap:14px;padding:18px 18px 18px 22px;background:#0B1F3A;border-bottom:3px solid #F5821F;flex-shrink:0}
.mx-head-icon{display:flex;align-items:center;justify-content:center;width:44px;height:44px;border-radius:12px;background:rgba(245,130,31,.16)}
.mx-head-icon .bi{font-size:1.3rem;color:#F5821F!important}
.mx-title{margin:0;font-size:1.05rem;font-weight:700;line-height:1.2;color:#fff}
.mx-sub{margin:3px 0 0;font-size:.78rem;line-height:1.3;color:#a9b6c9}
.mx-close{appearance:none;-webkit-appearance:none;box-sizing:border-box;display:inline-flex;align-items:center;justify-content:center;width:36px;height:36px;margin:0;padding:0;border:0;border-radius:10px;background:rgba(255,255,255,.1);font:inherit;text-decoration:none;cursor:pointer;transition:background-color .15s ease}
.mx-close .bi{font-size:.95rem;color:#fff!important}
.mx-close:hover{background:rgba(255,255,255,.22)}
.mx-close:focus-visible{outline:2px solid #F5821F;outline-offset:2px}
.mx-body{padding:22px}
.mx-foot{display:flex;justify-content:flex-end;gap:.5rem;padding:14px 22px;background:#f8f9fb;border-top:1px solid #e4e8ee;flex-shrink:0}
.bk-modal .form-check-input:checked,.bk-modal .form-check-input:indeterminate{background-color:#F5821F;border-color:#F5821F}
.bk-modal .form-control:focus,.bk-modal .form-select:focus{border-color:#F5821F;box-shadow:0 0 0 .2rem rgba(245,130,31,.18)}
.bk-modal .bk-chip{font-size:.76rem;font-weight:600;padding:.28rem .8rem;border-color:#d7dce5;color:#4a5568;background:#fff;transition:.15s}
.bk-modal .bk-chip:hover{border-color:#F5821F;background:#fff7f0;color:#c4520f}
.bk-row:has(input:checked){background:#fffaf5}
.bk-count{display:inline-block;font-size:.78rem;font-weight:700;color:#0B1F3A;background:#eef1f6;border-radius:999px;padding:.25rem .75rem}
.bk-otp{display:flex;flex-direction:column;gap:22px}
.bk-otp .form-label{margin-bottom:.45rem}
.bk-otp .form-control{height:44px;font-size:.92rem}
.bk-pw{position:relative}
.bk-pw .form-control{padding-right:50px}
.bk-pw input::-ms-reveal,.bk-pw input::-ms-clear{display:none}
.bk-eye{position:absolute;top:50%;right:6px;transform:translateY(-50%);width:34px;height:34px;display:inline-flex;align-items:center;justify-content:center;margin:0;padding:0;border:0;border-radius:8px;background:transparent;color:#6b7280;cursor:pointer;transition:background-color .15s,color .15s}
.bk-eye:hover{background:#eef1f6;color:#0B1F3A}
.bk-eye:focus-visible{outline:2px solid #F5821F;outline-offset:1px}
.bk-eye .bi{font-size:1rem;color:inherit!important}
.bk-otp-step{display:flex;gap:12px;align-items:flex-start}
.bk-otp-n{flex:none;width:26px;height:26px;border-radius:50%;background:#fff4ec;color:#f26b1d;font-size:.78rem;font-weight:700;display:grid;place-items:center;margin-top:-1px}
.bk-otp-main{flex:1;min-width:0}
.btn.bk-send{font-weight:600;height:44px;padding:0 .75rem;display:inline-flex;align-items:center;justify-content:center;gap:.4rem}
.btn.bk-send:disabled{background:#eef1f6;border-color:#e4e8ee;color:#6b7280;opacity:1}
.bk-status{display:flex;align-items:flex-start;gap:8px;font-size:.8rem;border-radius:10px;padding:8px 12px;margin-top:8px}
.bk-status.is-ok{background:#e9f7ef;color:#146c43}
.bk-status.is-bad{background:#fdeeef;color:#b02a37}
.bk-status .bi{margin-top:1px;flex:none}
.bk-otp-code{letter-spacing:.5em;text-indent:.5em;text-align:center;font-weight:700;font-size:1.4rem;height:52px;padding:0 .75rem;font-variant-numeric:tabular-nums}
.bk-otp-code::placeholder{letter-spacing:.35em;color:#c3c9d4;font-weight:400}
.bk-hint{display:flex;gap:8px;align-items:flex-start;font-size:.76rem;color:#6b7280;margin-top:16px;padding-top:12px;border-top:1px dashed #e4e8ee}
.bk-hint .bi{color:#198754;margin-top:1px}
.bk-snap{border:1px solid #e4e8ee;border-radius:12px;padding:12px 14px;margin-bottom:10px;background:#fff}
.bk-snap-ico{width:36px;height:36px;border-radius:10px;display:grid;place-items:center;background:#eaf1ff;color:#2f6fed;flex:none}
.bk-sec{display:flex;gap:10px;font-size:.84rem;margin-bottom:10px}
.bk-sec i{color:#198754;margin-top:2px}
.bk-done{display:none}
.is-done .bk-done{display:block}
.is-done .bk-stepper,.is-done .mx-foot,.is-done [data-step],.is-done .bk-err{display:none!important}
</style>

<div class="row g-3 mb-3">
  <div class="col-6 col-lg-3"><div class="bk-tile"><div class="ico"><i class="bi bi-table"></i></div><div><div class="num"><?= count($allTables) ?></div><div class="lbl">Database tables</div></div></div></div>
  <div class="col-6 col-lg-3"><div class="bk-tile"><div class="ico"><i class="bi bi-collection"></i></div><div><div class="num"><?= number_format($totalRows) ?></div><div class="lbl">Total records</div></div></div></div>
  <div class="col-6 col-lg-3"><div class="bk-tile"><div class="ico"><i class="bi bi-safe"></i></div><div><div class="num"><?= count($snapshots) ?></div><div class="lbl">Safety snapshots</div></div></div></div>
  <div class="col-6 col-lg-3"><div class="bk-tile"><div class="ico"><i class="bi bi-shield-lock"></i></div><div><div class="num">AES-256</div><div class="lbl">Backup encryption</div></div></div></div>
</div>

<div class="row g-3 mb-3">
  <div class="col-md-6 col-xl-3">
    <div class="bk-action">
      <div class="big" style="background:#eef1f6;color:#0B1F3A"><i class="bi bi-hdd-stack"></i></div>
      <h5>Full Backup</h5>
      <p>Back up the entire database in one step, every table and every record, as one encrypted file.</p>
      <button type="button" class="btn btn-navy" data-bs-toggle="modal" data-bs-target="#fullModal"><i class="bi bi-database-down"></i> Back Up Everything</button>
    </div>
  </div>
  <div class="col-md-6 col-xl-3">
    <div class="bk-action">
      <div class="big" style="background:#fff4ec;color:#f26b1d"><i class="bi bi-database-down"></i></div>
      <h5>Custom Backup</h5>
      <p>Pick only the data you need, confirm with a code sent to your email, and download an encrypted file.</p>
      <button type="button" class="btn btn-orange" data-bs-toggle="modal" data-bs-target="#createModal"><i class="bi bi-ui-checks"></i> Choose Tables</button>
    </div>
  </div>
  <div class="col-md-6 col-xl-3">
    <div class="bk-action">
      <div class="big" style="background:#e9f7ef;color:#198754"><i class="bi bi-arrow-counterclockwise"></i></div>
      <h5>Restore Data</h5>
      <p>Upload a backup file, inspect what is inside, then choose exactly which tables to bring back.</p>
      <button type="button" class="btn btn-outline-navy" data-bs-toggle="modal" data-bs-target="#restoreModal"><i class="bi bi-upload"></i> Restore From File</button>
    </div>
  </div>
  <div class="col-md-6 col-xl-3">
    <div class="bk-action">
      <div class="big" style="background:#eaf1ff;color:#2f6fed"><i class="bi bi-safe"></i></div>
      <h5>Safety Snapshots</h5>
      <p>Automatic copies taken before every restore. Use one to undo a restore (latest <?= BK_KEEP ?> are kept).</p>
      <button type="button" class="btn btn-outline-navy" data-bs-toggle="modal" data-bs-target="#snapModal"><i class="bi bi-clock-history"></i> View Snapshots <span class="badge text-bg-light ms-1"><?= count($snapshots) ?></span></button>
    </div>
  </div>
</div>

<div class="card section-card">
  <div class="card-body">
    <div class="row g-3">
      <div class="col-md-6">
        <div class="bk-sec"><i class="bi bi-check-circle-fill"></i><div><strong>Administrator only.</strong> Your account password and a one-time code sent to your email are required for every backup and restore.</div></div>
        <div class="bk-sec"><i class="bi bi-check-circle-fill"></i><div><strong>Encrypted and tamper-proof.</strong> Edited files and files from another system are rejected.</div></div>
      </div>
      <div class="col-md-6">
        <div class="bk-sec"><i class="bi bi-check-circle-fill"></i><div><strong>Brute-force lock.</strong> 5 failed attempts lock this page for 15 minutes.</div></div>
        <div class="bk-sec"><i class="bi bi-check-circle-fill"></i><div><strong>Fully logged.</strong> Every backup, restore and failed attempt is written to the activity log.</div></div>
      </div>
    </div>
    <div class="small text-muted mt-1"><i class="bi bi-exclamation-triangle text-orange me-1"></i>Backups contain student personal information and financial records. Store them securely and share them only with authorized officers.</div>
  </div>
</div>

<div class="modal fade bk-modal" id="createModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable"><div class="modal-content mx-content">
  <form method="post" data-wizard data-download data-links="<?= e(json_encode($linkMap)) ?>" autocomplete="off" class="d-flex flex-column overflow-hidden">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="download">
    <div class="mx-head"><span class="mx-head-icon"><i class="bi bi-database-down"></i></span><div><h6 class="mx-title">Custom Encrypted Backup</h6><p class="mx-sub">Choose the data to include, then verify with an emailed code</p></div><button type="button" class="mx-close" data-bs-dismiss="modal" aria-label="Close"><i class="bi bi-x-lg"></i></button></div>
    <?= bk_stepper(['Choose data', 'Verify']) ?>
    <div class="modal-body mx-body">

      <div data-step data-validate="tables">
        <p class="small text-muted mb-3">Choose the tables to include. Use the shortcuts to select a whole group at once.</p>
        <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
          <button type="button" class="btn btn-sm btn-outline-secondary bk-chip" data-select="none">None</button>
          <?php foreach ($groupedAll as $g => $tabs): ?>
            <button type="button" class="btn btn-sm btn-outline-secondary bk-chip" data-select="group:<?= e($g) ?>">Only <?= e($g) ?></button>
          <?php endforeach; ?>
        </div>
        <input type="search" class="form-control form-control-sm mb-2" placeholder="Search tables" data-filter>
        <div class="bk-scroll">
          <?php foreach ($groupedAll as $g => $tabs): ?>
            <div class="bk-group" data-group-box>
              <div class="bk-group-head"><input type="checkbox" class="form-check-input mt-0" data-group-toggle="<?= e($g) ?>"><?= e($g) ?><span class="badge text-bg-light ms-auto"><?= count($tabs) ?></span></div>
              <?php foreach ($tabs as $t): ?>
                <label class="bk-row" data-name="<?= e($t) ?>"><input type="checkbox" class="form-check-input mt-0 bk-cb" data-group="<?= e($g) ?>" data-rows="<?= (int)$rowCounts[$t] ?>" name="tables[]" value="<?= e($t) ?>"><code><?= e($t) ?></code><span class="meta"><?= number_format($rowCounts[$t]) ?> rows</span></label>
              <?php endforeach; ?>
            </div>
          <?php endforeach; ?>
        </div>
        <div class="d-flex justify-content-between align-items-center mt-3">
          <div class="form-check form-switch small mb-0">
            <input class="form-check-input" type="checkbox" role="switch" name="with_parents" value="1" id="wp" checked>
            <label class="form-check-label" for="wp">Include linked parent and child tables (keeps all related records)</label>
          </div>
          <span class="bk-count" data-counter>0 tables · 0 rows</span>
        </div>
      </div>

      <div data-step class="d-none">
        <div class="bk-summary mb-3">
          <div class="small text-muted mb-1">You are about to back up</div>
          <div class="fw-bold mb-2" data-summary></div>
          <div class="d-flex flex-wrap gap-1" data-summary-list></div>
        </div>
        <?= bk_otp_box('download') ?>
        <div class="bk-hint"><i class="bi bi-shield-lock"></i><span>The code is emailed to the backup security address. It expires in 10 minutes and works once.</span></div>
      </div>

      <div class="alert alert-danger small py-2 mt-3 mb-0 d-none bk-err"></div>

      <div class="bk-done text-center py-3">
        <div class="mx-auto mb-3 d-grid" style="width:72px;height:72px;border-radius:50%;background:#e9f7ef;color:#198754;place-items:center;font-size:2.2rem"><i class="bi bi-check-lg"></i></div>
        <h5 class="fw-bold mb-1">Backup created</h5>
        <p class="text-muted small mb-3">Your encrypted backup was downloaded to this device.</p>
        <div class="bk-summary text-start small mb-3">
          <div><strong>File:</strong> <span data-done-file></span></div>
          <div><strong>Contents:</strong> <span data-done-meta></span></div>
        </div>
        <div class="alert alert-warning small text-start">This file can only be restored on a system that has the same encryption key (storage/backups/.key). Keep a separate safe copy of that key, and store the backup file away from this server.</div>
        <button type="button" class="btn btn-orange btn-sm" data-bs-dismiss="modal">Done</button>
      </div>
    </div>
    <div class="mx-foot">
      <button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Cancel</button>
      <button type="button" class="btn btn-outline-secondary btn-sm d-none" data-prev><i class="bi bi-arrow-left"></i> Back</button>
      <button type="button" class="btn btn-orange btn-sm" data-next>Next <i class="bi bi-arrow-right"></i></button>
      <button type="submit" class="btn btn-orange btn-sm d-none" data-submit><i class="bi bi-download"></i> Create &amp; Download</button>
    </div>
  </form>
</div></div></div>

<div class="modal fade bk-modal" id="fullModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable"><div class="modal-content mx-content">
  <form method="post" data-wizard data-download data-full-tables="<?= count($allTables) ?>" data-full-rows="<?= (int)$totalRows ?>" autocomplete="off" class="d-flex flex-column overflow-hidden">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="download">
    <input type="hidden" name="full" value="1">
    <div class="mx-head"><span class="mx-head-icon"><i class="bi bi-hdd-stack"></i></span><div><h6 class="mx-title">Full Encrypted Backup</h6><p class="mx-sub">Every table and record, verified with an emailed code</p></div><button type="button" class="mx-close" data-bs-dismiss="modal" aria-label="Close"><i class="bi bi-x-lg"></i></button></div>
    <?= bk_stepper(['Review', 'Verify']) ?>
    <div class="modal-body mx-body">

      <div data-step>
        <p class="small text-muted mb-3">The whole database will be included. No table selection is needed.</p>
        <div class="bk-summary mb-3">
          <div class="small text-muted mb-1">This backup will contain</div>
          <div class="fw-bold"><?= count($allTables) ?> tables · <?= number_format($totalRows) ?> rows</div>
        </div>
        <?php foreach ($groupedAll as $g => $tabs): ?>
          <div class="d-flex align-items-center small py-2 border-top">
            <span class="fw-semibold"><?= e($g) ?></span>
            <span class="ms-auto text-muted"><?= count($tabs) ?> table<?= count($tabs) === 1 ? '' : 's' ?> · <?= number_format($groupRows[$g]) ?> rows</span>
          </div>
        <?php endforeach; ?>
      </div>

      <div data-step class="d-none">
        <div class="bk-summary mb-3">
          <div class="small text-muted mb-1">You are about to back up the entire database</div>
          <div class="fw-bold" data-summary></div>
        </div>
        <?= bk_otp_box('download') ?>
        <div class="bk-hint"><i class="bi bi-shield-lock"></i><span>The code is emailed to the backup security address. It expires in 10 minutes and works once.</span></div>
      </div>

      <div class="alert alert-danger small py-2 mt-3 mb-0 d-none bk-err"></div>

      <div class="bk-done text-center py-3">
        <div class="mx-auto mb-3 d-grid" style="width:72px;height:72px;border-radius:50%;background:#e9f7ef;color:#198754;place-items:center;font-size:2.2rem"><i class="bi bi-check-lg"></i></div>
        <h5 class="fw-bold mb-1">Full backup created</h5>
        <p class="text-muted small mb-3">Your encrypted backup was downloaded to this device.</p>
        <div class="bk-summary text-start small mb-3">
          <div><strong>File:</strong> <span data-done-file></span></div>
          <div><strong>Contents:</strong> <span data-done-meta></span></div>
        </div>
        <div class="alert alert-warning small text-start">This file can only be restored on a system that has the same encryption key (storage/backups/.key). Keep a separate safe copy of that key, and store the backup file away from this server.</div>
        <button type="button" class="btn btn-orange btn-sm" data-bs-dismiss="modal">Done</button>
      </div>
    </div>
    <div class="mx-foot">
      <button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Cancel</button>
      <button type="button" class="btn btn-outline-secondary btn-sm d-none" data-prev><i class="bi bi-arrow-left"></i> Back</button>
      <button type="button" class="btn btn-orange btn-sm" data-next>Next <i class="bi bi-arrow-right"></i></button>
      <button type="submit" class="btn btn-orange btn-sm d-none" data-submit><i class="bi bi-download"></i> Create &amp; Download</button>
    </div>
  </form>
</div></div></div>

<div class="modal fade bk-modal" id="restoreModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content mx-content">
  <form method="post" enctype="multipart/form-data" data-wizard autocomplete="off">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="analyze">
    <input type="hidden" name="source" value="upload">
    <div class="mx-head"><span class="mx-head-icon"><i class="bi bi-arrow-counterclockwise"></i></span><div><h6 class="mx-title">Restore From File</h6><p class="mx-sub">Upload a backup file and verify it is you</p></div><button type="button" class="mx-close" data-bs-dismiss="modal" aria-label="Close"><i class="bi bi-x-lg"></i></button></div>
    <?= bk_stepper(['Backup file', 'Verify']) ?>
    <div class="modal-body mx-body">
      <div data-step>
        <label class="bk-drop d-block mb-3">
          <i class="bi bi-file-earmark-lock2 d-block mb-1"></i>
          <span class="fw-semibold d-block" data-file-name>Choose your .coibak file</span>
          <span class="xsmall text-muted">Click to browse</span>
          <input type="file" name="backup_file" accept=".coibak" required>
        </label>
        <details class="small">
          <summary class="text-muted">Backup made before email codes? Enter its old passphrase</summary>
          <input type="password" name="legacy_passphrase" class="form-control form-control-sm mt-2" autocomplete="off" placeholder="Old passphrase (optional)">
        </details>
      </div>
      <div data-step class="d-none">
        <p class="small text-muted">Nothing is changed yet. The file will be opened and checked first, then you choose which tables to restore.</p>
        <?= bk_otp_box('analyze') ?>
      </div>
      <div class="alert alert-danger small py-2 mt-3 mb-0 d-none bk-err"></div>
    </div>
    <div class="mx-foot">
      <button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Cancel</button>
      <button type="button" class="btn btn-outline-secondary btn-sm d-none" data-prev><i class="bi bi-arrow-left"></i> Back</button>
      <button type="button" class="btn btn-orange btn-sm" data-next>Next <i class="bi bi-arrow-right"></i></button>
      <button type="submit" class="btn btn-orange btn-sm d-none" data-submit><i class="bi bi-search"></i> Open &amp; Inspect</button>
    </div>
  </form>
</div></div></div>

<div class="modal fade bk-modal" id="snapModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable"><div class="modal-content mx-content">
  <div class="mx-head"><span class="mx-head-icon"><i class="bi bi-safe"></i></span><div><h6 class="mx-title">Safety Snapshots</h6><p class="mx-sub">Automatic copies taken before every restore</p></div><button type="button" class="mx-close" data-bs-dismiss="modal" aria-label="Close"><i class="bi bi-x-lg"></i></button></div>
  <div class="modal-body mx-body">
    <p class="small text-muted">Taken automatically before each restore and stored encrypted on the server. Open one to undo a restore.</p>
    <?php if (!$snapshots): ?>
      <div class="text-center text-muted small py-4"><i class="bi bi-inbox fs-2 d-block mb-1"></i>No snapshots yet. One is created the first time you restore.</div>
    <?php endif; ?>
    <?php foreach ($snapshots as $s): ?>
      <form method="post" class="bk-snap" autocomplete="off">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="analyze">
        <input type="hidden" name="source" value="snapshot">
        <input type="hidden" name="snapshot" value="<?= e($s['name']) ?>">
        <div class="d-flex align-items-center gap-2">
          <span class="bk-snap-ico"><i class="bi bi-clock-history"></i></span>
          <div><div class="fw-semibold small"><?= e(date('M j, Y · g:i A', $s['time'])) ?></div><div class="xsmall text-muted"><?= e(number_format($s['size'] / 1024, 1)) ?> KB</div></div>
          <button type="button" class="btn btn-sm btn-outline-navy ms-auto" data-snap-open>Use this</button>
        </div>
        <div class="mt-3 d-none" data-snap-pw>
          <?= bk_otp_box('analyze') ?>
          <button class="btn btn-orange btn-sm mt-3">Inspect</button>
        </div>
      </form>
    <?php endforeach; ?>
  </div>
</div></div></div>

<?php if ($pending): ?>
<form method="post" id="bkCancelForm"><?= csrf_field() ?><input type="hidden" name="action" value="cancel"></form>
<div class="modal fade bk-modal" id="confirmModal" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable"><div class="modal-content mx-content">
  <form method="post" data-wizard data-static autocomplete="off" class="d-flex flex-column overflow-hidden">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="restore">
    <input type="hidden" name="token" value="<?= e($pending['token']) ?>">
    <div class="mx-head"><span class="mx-head-icon"><i class="bi bi-exclamation-triangle"></i></span><div><h6 class="mx-title">Choose What To Restore</h6><p class="mx-sub">Select the tables to replace from this backup</p></div></div>
    <?= bk_stepper(['Select tables', 'Confirm']) ?>
    <div class="modal-body mx-body">

      <div data-step data-validate="tables">
        <div class="bk-summary mb-3 small">
          <div><strong>Source:</strong> <?= e($pending['label']) ?></div>
          <div><strong>Backup created:</strong> <?= e($pendingParsed['meta']['generated']) ?></div>
        </div>
        <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
          <button type="button" class="btn btn-sm btn-outline-secondary bk-chip" data-select="all">All</button>
          <button type="button" class="btn btn-sm btn-outline-secondary bk-chip" data-select="none">None</button>
          <?php foreach (bk_groups(array_keys($pendingParsed['tables'])) as $g => $tabs): ?>
            <button type="button" class="btn btn-sm btn-outline-secondary bk-chip" data-select="group:<?= e($g) ?>">Only <?= e($g) ?></button>
          <?php endforeach; ?>
        </div>
        <div class="bk-scroll">
          <?php foreach (bk_groups(array_keys($pendingParsed['tables'])) as $g => $tabs): ?>
            <div class="bk-group">
              <div class="bk-group-head"><input type="checkbox" class="form-check-input mt-0" data-group-toggle="<?= e($g) ?>"><?= e($g) ?>
                <?php if ($g === 'Accounts & access'): ?><span class="badge text-bg-danger ms-1">Affects logins</span><?php endif; ?>
                <span class="badge text-bg-light ms-auto"><?= count($tabs) ?></span></div>
              <?php foreach ($tabs as $t):
                  $bRows = (int)($pendingParsed['meta']['rows'][$t] ?? 0);
                  $lRows = in_array($t, $allTables, true) ? $rowCounts[$t] : null;
              ?>
                <label class="bk-row"><input type="checkbox" class="form-check-input mt-0 bk-cb" data-group="<?= e($g) ?>" data-rows="<?= $bRows ?>" name="tables[]" value="<?= e($t) ?>"><code><?= e($t) ?></code>
                  <span class="meta">backup <?= number_format($bRows) ?> → now <?= $lRows === null ? 'missing' : number_format($lRows) ?>
                    <?php if ($lRows !== null && $bRows !== $lRows): ?><span class="badge <?= $bRows < $lRows ? 'text-bg-warning' : 'text-bg-info' ?> ms-1"><?= $bRows < $lRows ? '−' : '+' ?><?= number_format(abs($bRows - $lRows)) ?></span><?php endif; ?>
                  </span></label>
              <?php endforeach; ?>
            </div>
          <?php endforeach; ?>
        </div>
        <div class="text-end mt-2"><span class="bk-count" data-counter>0 tables · 0 rows</span></div>
      </div>

      <div data-step class="d-none" data-validate="restoreText">
        <div class="bk-summary mb-3">
          <div class="small text-muted mb-1">These tables will be replaced</div>
          <div class="fw-bold mb-2" data-summary></div>
          <div class="d-flex flex-wrap gap-1" data-summary-list></div>
        </div>
        <div class="alert alert-warning small">Each selected table is <strong>dropped and rebuilt</strong> from the backup. A safety snapshot of the current data is saved first, so this can be undone.</div>
        <label class="form-label small fw-semibold">Type <code>RESTORE</code> to confirm</label>
        <input type="text" name="confirm_text" class="form-control" autocomplete="off">
      </div>

      <div class="alert alert-danger small py-2 mt-3 mb-0 d-none bk-err"></div>
    </div>
    <div class="mx-foot">
      <button type="submit" form="bkCancelForm" class="btn btn-light btn-sm">Cancel restore</button>
      <button type="button" class="btn btn-outline-secondary btn-sm d-none" data-prev><i class="bi bi-arrow-left"></i> Back</button>
      <button type="button" class="btn btn-orange btn-sm" data-next>Next <i class="bi bi-arrow-right"></i></button>
      <button type="submit" class="btn btn-danger btn-sm d-none" data-submit><i class="bi bi-arrow-counterclockwise"></i> Restore Now</button>
    </div>
  </form>
</div></div></div>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', function () {
  document.querySelectorAll('.bk-modal').forEach(function (m) { document.body.appendChild(m); });

  function $(s, r) { return (r || document).querySelector(s); }
  function $$(s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); }

  var validators = {
    tables: function (form) { return $$('.bk-cb:checked', form).length ? '' : 'Select at least one table to continue.'; },
    restoreText: function (form) { return form.elements.confirm_text.value === 'RESTORE' ? '' : 'Type RESTORE exactly as shown.'; }
  };

  function initWizard(modal) {
    var form = $('form[data-wizard]', modal);
    var steps = $$('[data-step]', form);
    var dots = $$('[data-dot]', modal);
    var prev = $('[data-prev]', form), next = $('[data-next]', form), submit = $('[data-submit]', form), err = $('.bk-err', form);
    var submitHTML = submit.innerHTML;
    var i = 0;

    function counts() {
      if (form.hasAttribute('data-full-tables')) {
        return { n: parseInt(form.getAttribute('data-full-tables'), 10), rows: parseInt(form.getAttribute('data-full-rows'), 10), cbs: [] };
      }
      var rows = 0, cbs = $$('.bk-cb:checked', form);
      cbs.forEach(function (c) { rows += parseInt(c.dataset.rows || '0', 10); });
      return { n: cbs.length, rows: rows, cbs: cbs };
    }
    function label(c) { return c.n + ' table' + (c.n === 1 ? '' : 's') + ' · ' + c.rows.toLocaleString() + ' rows'; }
    function counter() { var c = counts(); $$('[data-counter]', form).forEach(function (el) { el.textContent = label(c); }); }
    function syncGroups() {
      $$('[data-group-toggle]', form).forEach(function (t) {
        var all = $$('.bk-cb[data-group="' + t.dataset.groupToggle + '"]', form);
        var on = all.filter(function (c) { return c.checked; }).length;
        t.checked = on > 0 && on === all.length;
        t.indeterminate = on > 0 && on < all.length;
      });
    }
    function summarise() {
      var c = counts();
      $$('[data-summary]', form).forEach(function (el) { el.textContent = label(c); });
      $$('[data-summary-list]', form).forEach(function (el) {
        el.innerHTML = '';
        c.cbs.forEach(function (cb) {
          var s = document.createElement('span');
          s.className = 'badge text-bg-light border fw-normal';
          s.textContent = cb.value;
          el.appendChild(s);
        });
      });
    }
    function expandLinked() {
      var raw = form.getAttribute('data-links');
      var sw = $('input[name="with_parents"]', form);
      if (!raw || !sw || !sw.checked) { return; }
      var links = JSON.parse(raw);
      $$('.bk-cb:checked', form).forEach(function (c) {
        (links[c.value] || []).forEach(function (name) {
          var t = $('.bk-cb[value="' + name + '"]', form);
          if (t) { t.checked = true; }
        });
      });
      syncGroups(); counter();
    }
    function show(n) {
      i = n;
      steps.forEach(function (s, k) { s.classList.toggle('d-none', k !== n); });
      dots.forEach(function (d, k) { d.classList.toggle('active', k === n); d.classList.toggle('done', k < n); });
      prev.classList.toggle('d-none', n === 0);
      next.classList.toggle('d-none', n === steps.length - 1);
      submit.classList.toggle('d-none', n !== steps.length - 1);
      err.classList.add('d-none');
      if (n === steps.length - 1) { summarise(); }
      var first = $('input:not([type=checkbox]):not([type=hidden])', steps[n]);
      if (first) { setTimeout(function () { first.focus(); }, 200); }
    }
    function check() {
      var s = steps[i];
      var fields = $$('input', s);
      for (var k = 0; k < fields.length; k++) {
        if (!fields[k].checkValidity()) { fields[k].reportValidity(); return false; }
      }
      var v = s.getAttribute('data-validate');
      if (v && validators[v]) {
        var m = validators[v](form);
        if (m) { err.textContent = m; err.classList.remove('d-none'); return false; }
      }
      err.classList.add('d-none');
      return true;
    }

    next.addEventListener('click', function () { expandLinked(); if (check()) { show(i + 1); } });
    prev.addEventListener('click', function () { show(i - 1); });

    form.addEventListener('keydown', function (e) {
      if (e.key === 'Enter' && e.target.tagName === 'INPUT' && e.target.type !== 'checkbox' && i < steps.length - 1) {
        e.preventDefault();
        next.click();
      }
    });

    form.addEventListener('change', function (e) {
      if (e.target.classList.contains('bk-cb') || e.target.name === 'with_parents') { expandLinked(); syncGroups(); counter(); }
      if (e.target.type === 'file') {
        var n = $('[data-file-name]', form);
        if (n) { n.textContent = e.target.files.length ? e.target.files[0].name : 'Choose your .coibak file'; }
      }
    });

    form.addEventListener('click', function (e) {
      var g = e.target.closest('[data-group-toggle]');
      if (g) {
        $$('.bk-cb[data-group="' + g.dataset.groupToggle + '"]', form).forEach(function (c) {
          if (c.closest('.bk-row').style.display !== 'none') { c.checked = g.checked; }
        });
        expandLinked(); syncGroups(); counter();
        return;
      }
      var b = e.target.closest('[data-select]');
      if (b) {
        var v = b.dataset.select;
        $$('.bk-cb', form).forEach(function (c) {
          c.checked = v === 'all' ? true : (v === 'none' ? false : c.dataset.group === v.slice(6));
        });
        expandLinked(); syncGroups(); counter();
        return;
      }
    });

    var filter = $('[data-filter]', form);
    if (filter) {
      filter.addEventListener('input', function () {
        var q = filter.value.toLowerCase().trim();
        $$('.bk-row', form).forEach(function (r) { r.style.display = r.dataset.name.indexOf(q) === -1 ? 'none' : ''; });
        $$('[data-group-box]', form).forEach(function (b) {
          var vis = $$('.bk-row', b).some(function (r) { return r.style.display !== 'none'; });
          b.style.display = vis ? '' : 'none';
        });
      });
    }

    form.addEventListener('submit', function (e) {
      if (!check()) { e.preventDefault(); return; }
      if (form.hasAttribute('data-download')) {
        e.preventDefault();
        var c = counts();
        submit.disabled = true;
        prev.disabled = true;
        submit.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Encrypting…';
        function fail(msg) {
          submit.disabled = false;
          prev.disabled = false;
          submit.innerHTML = submitHTML;
          err.textContent = msg;
          err.classList.remove('d-none');
        }
        fetch(window.location.href, { method: 'POST', body: new FormData(form), credentials: 'same-origin', redirect: 'manual' })
          .then(function (r) {
            var type = r.headers.get('Content-Type') || '';
            if (r.type === 'opaqueredirect' || r.redirected || type.indexOf('application/octet-stream') === -1) {
              window.location.reload();
              return null;
            }
            var m = /filename="?([^";]+)"?/.exec(r.headers.get('Content-Disposition') || '');
            var name = m ? m[1] : 'coi_nnect_backup.coibak';
            return r.blob().then(function (blob) {
              var url = URL.createObjectURL(blob);
              var a = document.createElement('a');
              a.href = url;
              a.download = name;
              document.body.appendChild(a);
              a.click();
              a.remove();
              setTimeout(function () { URL.revokeObjectURL(url); }, 10000);
              $$('input[type=password], input[name="otp"]', form).forEach(function (f) { f.value = ''; });
              $('[data-done-file]', form).textContent = name + ' (' + (blob.size / 1024).toFixed(1) + ' KB)';
              $('[data-done-meta]', form).textContent = label(c);
              modal.classList.add('is-done');
            });
          })
          .catch(function () { fail('Something went wrong while creating the backup. Please try again.'); });
        return;
      } else {
        submit.disabled = true;
        submit.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Working…';
      }
    });

    if (!form.hasAttribute('data-static')) {
      modal.addEventListener('hidden.bs.modal', function () {
        modal.classList.remove('is-done');
        submit.disabled = false;
        prev.disabled = false;
        submit.innerHTML = submitHTML;
        form.reset();
        $$('.bk-row, [data-group-box]', form).forEach(function (r) { r.style.display = ''; });
        var n = $('[data-file-name]', form);
        if (n) { n.textContent = 'Choose your .coibak file'; }
        $$('[data-otp-status]', form).forEach(function (s) { s.innerHTML = ''; s.className = 'bk-status d-none'; });
        $$('input[name="account_password"]', form).forEach(function (pw) { pw.type = 'password'; });
        $$('[data-pw-toggle]', form).forEach(function (t) { t.innerHTML = '<i class="bi bi-eye"></i>'; });
        syncGroups(); counter(); show(0);
      });
    }
    syncGroups(); counter(); show(0);
  }

  $$('.bk-modal').forEach(function (m) { if ($('form[data-wizard]', m)) { initWizard(m); } });

  document.addEventListener('input', function (e) {
    if (e.target.matches && e.target.matches('input[name="otp"]')) {
      e.target.value = e.target.value.replace(/\D/g, '').slice(0, 6);
    }
  });

  document.addEventListener('click', function (e) {
    var tg = e.target.closest('[data-pw-toggle]');
    if (tg) {
      var pwi = tg.parentNode.querySelector('input');
      var showing = pwi.type === 'text';
      pwi.type = showing ? 'password' : 'text';
      tg.innerHTML = showing ? '<i class="bi bi-eye"></i>' : '<i class="bi bi-eye-slash"></i>';
      return;
    }
    var btn = e.target.closest('[data-otp-send]');
    if (!btn) { return; }
    var box = btn.closest('[data-otp]');
    var form = btn.closest('form');
    var pw = $('input[name="account_password"]', box);
    var status = $('[data-otp-status]', box);
    var label = btn.innerHTML;
    function say(msg, good) {
      status.className = 'bk-status ' + (good ? 'is-ok' : 'is-bad');
      status.innerHTML = '<i class="bi ' + (good ? 'bi-check-circle-fill' : 'bi-exclamation-circle-fill') + '"></i><span></span>';
      status.querySelector('span').textContent = msg;
    }
    function restore() {
      btn.disabled = false;
      btn.innerHTML = label;
    }
    function lock(sec) {
      var left = sec;
      btn.disabled = true;
      btn.innerHTML = '<i class="bi bi-clock"></i> Resend in ' + left + 's';
      var t = setInterval(function () {
        left--;
        if (left <= 0) {
          clearInterval(t);
          btn.disabled = false;
          btn.innerHTML = '<i class="bi bi-envelope-check"></i> Resend code';
        } else {
          btn.innerHTML = '<i class="bi bi-clock"></i> Resend in ' + left + 's';
        }
      }, 1000);
    }
    if (!pw.value) { say('Enter your account password first.', false); pw.focus(); return; }
    var fd = new FormData();
    fd.append('_token', form.elements._token.value);
    fd.append('action', 'send_otp');
    fd.append('purpose', box.dataset.purpose);
    fd.append('account_password', pw.value);
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Sending…';
    fetch(window.location.href, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        say(d.message || 'Something went wrong.', !!d.ok);
        if (d.wait) { lock(d.wait); } else { restore(); }
        if (d.ok) { var c = $('input[name="otp"]', box); if (c) { c.focus(); } }
      })
      .catch(function () {
        say('Could not send the code. Please refresh the page and try again.', false);
        restore();
      });
  });

  $$('[data-snap-open]').forEach(function (b) {
    b.addEventListener('click', function () {
      var box = b.closest('form').querySelector('[data-snap-pw]');
      box.classList.toggle('d-none');
      if (!box.classList.contains('d-none')) { box.querySelector('input').focus(); }
    });
  });

  var confirmModal = document.getElementById('confirmModal');
  if (confirmModal) { bootstrap.Modal.getOrCreateInstance(confirmModal).show(); }
});
</script>
<?php require_once __DIR__ . '/../../src/footer.php'; ?>