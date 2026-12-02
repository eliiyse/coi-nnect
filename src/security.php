<?php
/** Authentication guards, RBAC checks (can/require_permission) and CSRF protection. */

function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}

function csrf_field(): string {
    return '<input type="hidden" name="_token" value="' . e(csrf_token()) . '">';
}

function verify_csrf() {
    if (!hash_equals(csrf_token(), $_POST['_token'] ?? '')) {
        if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest') {
            header('Content-Type: application/json');
            http_response_code(419);
            echo json_encode(['ok' => false, 'message' => 'Your session expired. Please refresh the page (F5) and try again.']);
            exit;
        }
        http_response_code(419);
        exit('Your session expired or the form token was invalid. Please go back and try again.');
    }
}

function officer_event_ids(string $type): array {
    static $cache = [];
    $uid = (int)($_SESSION['user_id'] ?? 0);
    if ($uid === 0) return [];
    $key = $type . ':' . $uid;
    if (!isset($cache[$key])) {
        $col = $type === 'reg' ? 'reg_access' : 'att_access';
        try {
            $cache[$key] = array_map('intval', array_column(
                rows("SELECT event_id FROM officer_event_access WHERE user_id = ? AND {$col} = 1", [$uid]),
                'event_id'
            ));
        } catch (Throwable $ex) { $cache[$key] = []; }
    }
    return $cache[$key];
}

function can_access_event(int $eventId, string $type): bool {
    if (can('attendance.manage') || can('events.manage')) return true;
    return in_array($eventId, officer_event_ids($type), true);
}

function role_perms(): array {
    return $GLOBALS['ROLE_PERMISSIONS'][$_SESSION['role'] ?? ''] ?? [];
}

function can(string $perm): bool {
    $perms = role_perms();
    $granted = false;
    $wildcard = false;
    foreach ($perms as $p) {
        if ($p === '*') { $granted = true; $wildcard = true; break; }
        if ($p === $perm) { $granted = true; break; }
        if (str_ends_with($p, '.*') && str_starts_with($perm, rtrim($p, '.') . '.')) { $granted = true; break; }
    }
    if (!$granted) return false;
    if (!$wildcard) {
        if ($perm === 'officer.eventreg' && !officer_event_ids('reg')) return false;
        if ($perm === 'officer.attendance' && !officer_event_ids('att')) return false;
    }
    return true;
}

function current_user(): ?array {
    static $user = false;
    if ($user === false) {
        $st = db()->prepare('SELECT u.*, r.name role_name, r.label role_label
                             FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ?');
        $st->execute([$_SESSION['user_id'] ?? 0]);
        $user = $st->fetch() ?: null;
    }
    return $user;
}

function full_name(?array $u): string {
    if (!$u) return 'Unknown';
    $n = trim(($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? ''));
    return $n !== '' ? $n : $u['username'];
}

function user_initials(?array $u): string {
    if (!$u) return '?';
    $first = trim((string)($u['first_name'] ?? ''));
    $last = trim((string)($u['last_name'] ?? ''));
    $initials = mb_strtoupper(mb_substr($first, 0, 1) . mb_substr($last, 0, 1));
    return $initials !== '' ? $initials : mb_strtoupper(mb_substr((string)($u['username'] ?? '?'), 0, 2));
}


function user_avatar_url(?array $u): string {
    $file = basename((string)($u['profile_photo'] ?? ''));

    if ($file === '') {
        return '';
    }

    $imagePath = __DIR__ . '/../public/assets/uploads/profile/' . $file;

    if (!is_file($imagePath)) {
        return '';
    }

    return u('assets/uploads/profile/' . rawurlencode($file));
}


function require_login() {
    if (empty($_SESSION['user_id'])) redirect(u('login.php'));
}

function require_permission(string $perm) {
    require_login();
    if (!can($perm)) {
        flash('warning', 'You do not have permission to access that page.');
        redirect(u('dashboard.php'));
    }
}

const PASSWORD_MIN_LENGTH = 8;

function password_problem(string $pw): ?string {
    if (mb_strlen($pw) < PASSWORD_MIN_LENGTH) return 'The password must be at least ' . PASSWORD_MIN_LENGTH . ' characters.';
    if (!preg_match('/[A-Za-z]/', $pw) || !preg_match('/\d/', $pw)) return 'The password must contain both letters and numbers.';
    return null;
}
