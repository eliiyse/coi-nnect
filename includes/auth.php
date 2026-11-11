<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/permissions.php';

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

define('IDLE_TIMEOUT_MINUTES', 30);

if (!empty($_SESSION['user_id'])) {
    $now = time();
    $last = (int)($_SESSION['last_activity'] ?? $now);
    if ($now - $last > IDLE_TIMEOUT_MINUTES * 60) {
        log_activity('Auto logout (idle)', 'Auth', (int)$_SESSION['user_id'], ($_SESSION['username'] ?? '') . ' was signed out after 30 minutes of inactivity.');
        $_SESSION = [];
        session_destroy();
        session_start();
        $_SESSION['_flash'][] = ['warning', 'You were signed out automatically after 30 minutes of inactivity. Please sign in again.'];
        header('Location: ' . BASE_URL . 'login.php');
        exit;
    }
    $_SESSION['last_activity'] = $now;
}

function u($path) { return BASE_URL . ltrim($path, '/'); }
function e($v)    { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function redirect($url) { header('Location: ' . $url); exit; }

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

function can(string $perm): bool {
    $role  = $_SESSION['role'] ?? '';
    $perms = $GLOBALS['ROLE_PERMISSIONS'][$role] ?? [];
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

function flash(string $type, string $msg) { $_SESSION['_flash'][] = [$type, $msg]; }
function render_flashes() {
    foreach (($_SESSION['_flash'] ?? []) as [$t, $m]) {
        echo '<div class="alert alert-' . e($t) . ' alert-dismissible fade show alert-auto" role="alert">'
           . e($m) . '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>';
    }
    unset($_SESSION['_flash']);
}

function log_activity(string $action, string $module, int $recordId = 0, string $description = '') {
    try {
        $st = db()->prepare('INSERT INTO activity_logs (user_id, role, action, module, record_id, description, ip_address, created_at)
                             VALUES (?,?,?,?,?,?,?,NOW())');
        $st->execute([
            $_SESSION['user_id'] ?? null, $_SESSION['role'] ?? null,
            $action, $module, $recordId, mb_substr($description, 0, 250),
            $_SERVER['REMOTE_ADDR'] ?? null,
        ]);
    } catch (Throwable $ex) { }
}

function scalar(string $sql, array $params = []) {
    $st = db()->prepare($sql); $st->execute($params); return $st->fetchColumn();
}
function rows(string $sql, array $params = []): array {
    $st = db()->prepare($sql); $st->execute($params); return $st->fetchAll();
}
function row(string $sql, array $params = []): ?array {
    $r = rows($sql, $params); return $r[0] ?? null;
}
function is_taken(string $table, string $column, string $value, int $excludeId = 0): bool {
    $allowed = [
        'financial_transactions' => ['reference_number'],
        'financial_receipts'     => ['receipt_number', 'receipt_reference'],
    ];
    if (!isset($allowed[$table]) || !in_array($column, $allowed[$table], true)) {
        throw new InvalidArgumentException('Column is not registered for uniqueness checks.');
    }
    if (trim($value) === '') return false;
    return (int)scalar("SELECT COUNT(*) FROM `$table` WHERE `$column` = ? AND id <> ?", [trim($value), $excludeId]) > 0;
}
function unique_code(string $table, string $column, string $prefix): string {
    $base = $prefix . date('ymd-His');
    $code = $base;
    $n = 1;
    while (is_taken($table, $column, $code)) { $n++; $code = $base . '-' . $n; }
    return $code;
}

function settings(): array {
    static $s = null;
    if ($s === null) {
        $s = [];
        foreach (rows('SELECT setting_key, setting_value FROM system_settings') as $r) $s[$r['setting_key']] = $r['setting_value'];
    }
    return $s;
}
function setting(string $key, string $default = ''): string { return settings()[$key] ?? $default; }

function badge($status): string {
    $map = [
        'Present'=>'success','Late'=>'warning','Excused'=>'secondary','Absent'=>'danger',
        'Verified'=>'success','Submitted'=>'info','Draft'=>'secondary','Rejected'=>'danger','Pending'=>'warning',
        'Approved'=>'success','Superseded'=>'secondary',
        'Upcoming'=>'info','Ongoing'=>'primary','Completed'=>'secondary','Cancelled'=>'danger',
        'Active'=>'success','Inactive'=>'secondary','Archived'=>'dark',
        'Registered'=>'success','Income'=>'success','Expense'=>'danger','Paid'=>'success',
    ];
    $cls = $map[$status] ?? 'secondary';
    return '<span class="badge badge-soft-' . $cls . ' rounded-pill">' . e($status) . '</span>';
}
function money($n): string { return '&#8369; ' . number_format((float)$n, 2); }
function rate($part, $total): string { return $total > 0 ? round($part / $total * 100, 1) . '%' : '&mdash;'; }
function d_fmt($v): string  { return $v ? date('M j, Y', strtotime($v)) : '&mdash;'; }
function t_fmt($v): string  { return $v ? date('g:i A', strtotime($v)) : '&mdash;'; }
function dt_fmt($v): string { return $v ? date('M j, Y g:i A', strtotime($v)) : '&mdash;'; }

function student_label(array $r): string { return $r['last_name'] . ', ' . $r['first_name']; }

function pagination(int $total, int $per, int $page, array $keep = []): string {
    $pages = max(1, (int)ceil($total / $per));
    if ($pages < 2) return '';
    $keep['page'] = 'PGNO';
    $qs = http_build_query($keep);
    $html = '<nav><ul class="pagination pagination-sm mb-0">';
    for ($i = 1; $i <= $pages; $i++) {
        if ($pages > 9 && $i > 2 && $i < $pages - 1 && abs($i - $page) > 1) {
            if ($i === 3 || $i === $pages - 2) $html .= '<li class="page-item disabled"><span class="page-link">&hellip;</span></li>';
            continue;
        }
        $html .= '<li class="page-item' . ($i === $page ? ' active' : '') . '">'
               . '<a class="page-link" href="?' . str_replace('PGNO', (string)$i, $qs) . '">' . $i . '</a></li>';
    }
    return $html . '</ul></nav>';
}
function page_offset(int $per): int {
    $p = max(1, (int)($_GET['page'] ?? 1));
    return ($p - 1) * $per;
}
function page_num(): int { return max(1, (int)($_GET['page'] ?? 1)); }

function export_csv(string $filename, array $headers, array $data) {
    log_activity('Exported report', 'Reports', 0, 'Exported ' . $filename);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $headers);
    foreach ($data as $r) fputcsv($out, $r);
    fclose($out);
    exit;
}

function add_chart(string $canvasId, array $config) { $GLOBALS['_charts'][] = [$canvasId, $config]; }
function month_labels(int $n = 6): array {
    $l = [];
    for ($i = $n - 1; $i >= 0; $i--) $l[] = date('Y-m', strtotime("first day of -$i months"));
    return $l;
}

function finance_totals(?string $from = null, ?string $to = null): array {
    $sql = "SELECT COALESCE(SUM(IF(transaction_type='Income', amount, 0)),0) income,
                   COALESCE(SUM(IF(transaction_type='Expense', amount, 0)),0) expense
            FROM financial_transactions WHERE status='Verified'";
    $p = [];
    if ($from) { $sql .= ' AND transaction_date >= ?'; $p[] = $from; }
    if ($to)   { $sql .= ' AND transaction_date <= ?'; $p[] = $to; }
    $t = row($sql, $p);
    $t['net'] = (float)$t['income'] - (float)$t['expense'];
    return $t;
}

function current_ay(): string {
    $s = setting('active_ay');
    if (trim((string)$s) !== '') return trim((string)$s);
    $y = (int)date('n') >= 8 ? (int)date('Y') : (int)date('Y') - 1;
    return $y . '-' . ($y + 1);
}

function current_semester(): string {
    $s = setting('active_semester');
    if (trim((string)$s) !== '') return trim((string)$s);
    return (int)date('n') >= 8 ? '1st Semester' : '2nd Semester';
}

function courses_list(): array {
    return ['BSIT', 'BSCS', 'BSCPE', 'BMMA'];
}

function notify(?string $role, ?int $userId, string $title, string $message, string $icon = 'bi-bell', ?string $link = null): void {
    try {
        db()->prepare('INSERT INTO notifications (target_role, target_user, title, message, icon, link_url) VALUES (?,?,?,?,?,?)')
           ->execute([$role, $userId, mb_substr($title, 0, 150), mb_substr($message, 0, 250), $icon, $link]);
    } catch (Throwable $ex) { }
}

function my_notifications(int $limit = 15): array {
    try {
        $uid = (int)($_SESSION['user_id'] ?? 0);
        $role = $_SESSION['role'] ?? '';
        return rows("SELECT n.*, (r.user_id IS NULL) AS unread
                     FROM notifications n
                     LEFT JOIN notification_reads r ON r.notification_id = n.id AND r.user_id = ?
                     WHERE (n.target_user = ?)
                        OR (n.target_user IS NULL AND (n.target_role IS NULL OR n.target_role = ?))
                     ORDER BY n.created_at DESC LIMIT " . max(1, $limit), [$uid, $uid, $role]);
    } catch (Throwable $ex) { return []; }
}

function my_unread_count(): int {
    try {
        $uid = (int)($_SESSION['user_id'] ?? 0);
        $role = $_SESSION['role'] ?? '';
        return (int)scalar("SELECT COUNT(*)
                            FROM notifications n
                            LEFT JOIN notification_reads r ON r.notification_id = n.id AND r.user_id = ?
                            WHERE r.user_id IS NULL
                              AND ((n.target_user = ?) OR (n.target_user IS NULL AND (n.target_role IS NULL OR n.target_role = ?)))",
                            [$uid, $uid, $role]);
    } catch (Throwable $ex) { return 0; }
}

function mark_notification_read(int $notificationId): void {
    try {
        db()->prepare('INSERT IGNORE INTO notification_reads (notification_id, user_id) VALUES (?,?)')
           ->execute([$notificationId, (int)($_SESSION['user_id'] ?? 0)]);
    } catch (Throwable $ex) { }
}

function time_ago(?string $datetime): string {
    if (!$datetime) return '';
    $diff = time() - strtotime($datetime);
    if ($diff < 60) return 'just now';
    if ($diff < 3600) return floor($diff / 60) . ' min ago';
    if ($diff < 86400) return floor($diff / 3600) . ' hr ago';
    if ($diff < 604800) return floor($diff / 86400) . ' day' . (floor($diff / 86400) > 1 ? 's' : '') . ' ago';
    return date('M j, Y', strtotime($datetime));
}

function org_letterhead(): string {
    static $cache = null;
    if ($cache !== null) return $cache;

    $s = settings();

    $found = [];
    foreach (['comsoc', 'logo', 'coi', 'org'] as $name) {
        foreach (['assets/images/', 'assets/'] as $dir) {
            foreach (['png', 'jpg', 'jpeg', 'gif', 'webp'] as $ext) {
                if (file_exists(__DIR__ . '/../' . $dir . $name . '.' . $ext)) {
                    $found[$name] = u($dir . $name . '.' . $ext);
                    break 2;
                }
            }
        }
    }

    $uni  = (trim($s['university'] ?? '') !== '') ? trim($s['university']) : 'Philippine Christian University – Dasmariñas Campus';
    $org  = (trim($s['org_name'] ?? '') !== '') ? trim($s['org_name']) : 'Computer Society (ComSoc)';
    $coll = trim($s['college'] ?? '');
    $addr = trim($s['address'] ?? '');

    $center =
        '<div style="text-align:center;line-height:1.4;font-family:Georgia,\'Times New Roman\',serif">'
      . '<div style="font-size:14pt;font-weight:bold;color:#0B1F3A;letter-spacing:.4px">' . e(mb_strtoupper($uni)) . '</div>'
      . '<div style="font-size:12.5pt;font-weight:bold;color:#0B1F3A;letter-spacing:.6px">' . e(mb_strtoupper($org)) . '</div>'
      . ($coll !== '' ? '<div style="font-size:11pt">' . e($coll) . '</div>' : '')
      . ($addr !== '' ? '<div style="font-size:9pt;color:#555">' . e($addr) . '</div>' : '')
      . '</div>';

    $img = fn($url, $h = 72) => '<img src="' . e($url) . '" alt="Organization Logo" style="height:' . $h . 'px;width:auto">';

    if (isset($found['coi'], $found['comsoc'])) {
        $head = '<table style="width:100%;border-collapse:collapse;margin-bottom:5pt"><tbody><tr>'
              . '<td style="width:96px;text-align:center;vertical-align:middle">' . $img($found['coi']) . '</td>'
              . '<td style="vertical-align:middle;padding:0 8px">' . $center . '</td>'
              . '<td style="width:96px;text-align:center;vertical-align:middle">' . $img($found['comsoc']) . '</td>'
              . '</tr></tbody></table>';
    } else {
        $single = $found['comsoc'] ?? $found['logo'] ?? $found['coi'] ?? null;
        $head = ($single ? '<div style="text-align:center;margin-bottom:5pt">' . $img($single, 80) . '</div>' : '') . $center;
    }

    $head .= '<hr style="border:none;border-top:2.5px solid #0B1F3A;margin:8pt 0 20pt">';
    $cache = $head;
    return $cache;
}

function paper_sizes(): array {
    return [
        'a4'    => ['label' => 'A4 (210 × 297 mm)',           'page' => 'A4 portrait',            'word' => '595.3pt', 'height' => '841.9pt', 'margin' => '72pt 64pt'],
        'legal' => ['label' => 'Legal / Long (8.5" × 13")',   'page' => 'legal portrait',         'word' => '612pt', 'height' => '936pt', 'margin' => '72pt 64pt'],
        'short' => ['label' => 'Short / Letter (8.5" × 11")', 'page' => 'letter portrait',        'word' => '612pt', 'height' => '792pt', 'margin' => '72pt 64pt'],
        'half'  => ['label' => 'Half Letter (5.5" × 8.5")',   'page' => '5.5in 8.5in portrait',   'word' => '396pt', 'height' => '612pt', 'margin' => '54pt 48pt'],
    ];
}

function paper_css(string $key): string {
    $sizes = paper_sizes();
    $p = $sizes[$key] ?? $sizes['a4'];
    return '@page{ size:' . $p['page'] . '; margin:' . ($key === 'half' ? '54pt 48pt' : '72pt 64pt') . '; }';
}

function paper_word_style(string $key): string {
    $sizes = paper_sizes();
    $p = $sizes[$key] ?? $sizes['a4'];
    return '@page WordSection1{ size:' . $p['word'] . ' ' . $p['height'] . '; margin:' . $p['margin'] . '; mso-page-orientation:portrait; }'
         . 'div.WordSection1{ page:WordSection1; }';
}

function doc_fonts(): array {
    return [
        'georgia'  => ['Georgia', "Georgia, 'Times New Roman', serif"],
        'times'    => ['Times New Roman', "'Times New Roman', Times, serif"],
        'arial'    => ['Arial', 'Arial, Helvetica, sans-serif'],
        'calibri'  => ['Calibri', "Calibri, Candara, 'Segoe UI', Arial, sans-serif"],
        'courier'  => ['Courier New', "'Courier New', Courier, monospace"],
        'garamond' => ['Garamond', "Garamond, 'Times New Roman', serif"],
        'verdana'  => ['Verdana', 'Verdana, Geneva, sans-serif'],
        'tahoma'   => ['Tahoma', 'Tahoma, Verdana, sans-serif'],
    ];
}

function sanitize_rich(?string $html): string {
    if ($html === null || trim($html) === '') return '';
    if (!preg_match('/<[a-z][\s\S]*>/i', $html)) return nl2br(e(trim($html)));
    $clean = strip_tags($html, '<p><br><b><strong><i><em><u><s><strike><ol><ul><li><h1><h2><h3><h4><blockquote><span><a><img>');
    $clean = preg_replace('/\son\w+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $clean);
    $clean = preg_replace('/(href|src)\s*=\s*(["\']?)\s*javascript:[^"\'>\s]*\2/i', '$1="#"', $clean);
    if (class_exists('DOMDocument')) {
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $ok = $dom->loadHTML('<?xml encoding="utf-8"?><body>' . $clean . '</body>', LIBXML_NONET);
        libxml_clear_errors();
        if ($ok) {
            $body = $dom->getElementsByTagName('body')->item(0);
            foreach (iterator_to_array($body->getElementsByTagName('ol')) as $ol) {
                $kind = strtolower(trim((string)$ol->getAttribute('data-list')));
                if ($kind === '' || $kind === 'ordered') continue;
                $ul = $dom->createElement('ul');
                while ($ol->firstChild) $ul->appendChild($ol->firstChild);
                $ol->parentNode->replaceChild($ul, $ol);
            }
            foreach (iterator_to_array($body->getElementsByTagName('*')) as $el) {
                $el->removeAttribute('data-list');
                $el->removeAttribute('contenteditable');
            }
            foreach (iterator_to_array($body->getElementsByTagName('span')) as $span) {
                if (trim((string)$span->getAttribute('class')) === 'ql-ui' && $span->parentNode) {
                    $span->parentNode->removeChild($span);
                }
            }
            $out = '';
            foreach (iterator_to_array($body->childNodes) as $child) $out .= $dom->saveHTML($child);
            $clean = $out;
        }
    }
    return trim($clean);
}

function render_document(string $body, array $f): string {
    $s = settings();
    $f += [
        'date' => date('F j, Y'),
        'recipient' => '', 'position' => '', 'department' => $s['college'] ?? 'College of Informatics',
        'organization' => $s['org_name'] ?? 'Computer Society (ComSoc)',
        'subject' => '', 'body' => '',
        'event_name' => '', 'event_date' => '', 'event_time' => '', 'venue' => '',
        'academic_year' => ($s['academic_year'] ?? '') !== '' ? $s['academic_year'] : (date('Y') . '-' . (date('Y') + 1)),
        'signatory' => $s['signatory_name'] ?? '', 'signatory_position' => $s['signatory_position'] ?? '',
        'signatory2' => '', 'signatory_position2' => '',
        'adviser' => $s['adviser_name'] ?? '',
        'adviser_position' => ($s['org_name'] ?? '') !== '' ? 'Adviser, ' . $s['org_name'] : 'Adviser',
    ];
    $bodyHtml = sanitize_rich((string)$f['body']);
    unset($f['body']);
    $map = [];
    foreach ($f as $k => $v) $map['{{' . $k . '}}'] = e($v);
    $text = strtr(nl2br(e($body)), $map);
    $text = str_replace('{{body}}', $bodyHtml, $text);
    $text = preg_replace('/\{\{[a-z0-9_]+\}\}/i', '', $text);
    return org_letterhead() . trim($text);
}
function position_titles(): array {
    return ['President', 'Vice President', 'Secretary', 'Treasurer', 'Auditor',
            'Public Information Officer', 'Business Manager', 'Representative', 'Member'];
}

function current_position(int $studentId): string {
    static $cache = [];
    $studentId = (int)$studentId;
    if (!isset($cache[$studentId])) {
        try {
            $p = row('SELECT position_title FROM org_positions WHERE student_id = ? AND is_current = 1 ORDER BY id DESC LIMIT 1', [$studentId]);
            $cache[$studentId] = $p['position_title'] ?? 'Member';
        } catch (Throwable $ex) { $cache[$studentId] = 'Member'; }
    }
    return $cache[$studentId];
}

function position_history(int $studentId): array {
    try {
        return rows('SELECT p.*, u.username apptBy FROM org_positions p
                     LEFT JOIN users u ON u.id = p.appointed_by
                     WHERE p.student_id = ? ORDER BY p.started_on DESC, p.id DESC', [$studentId]);
    } catch (Throwable $ex) { return []; }
}

function refresh_student_position(int $studentId): void {
    try {
        $title = current_position($studentId);
        db()->prepare('UPDATE students SET org_position = ? WHERE id = ?')->execute([$title, $studentId]);
    } catch (Throwable $ex) { }
}