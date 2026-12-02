<?php
/** Organization domain helpers: finance totals, academic year, notifications, officer positions. */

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

function programs_list(): array {
    return ['BSIT', 'BSCS', 'BSCPE', 'BMMA'];
}

function notify(?string $role, ?int $userId, string $title, string $message, string $icon = 'bi-bell', ?string $link = null): void {
    try {
        db()->prepare('INSERT INTO notifications (target_role, target_user, title, message, icon, link_url) VALUES (?,?,?,?,?,?)')
           ->execute([$role, $userId, mb_substr($title, 0, 150), mb_substr($message, 0, 250), $icon, $link]);
    } catch (Throwable $ex) { }
}

function my_notifications(int $limit = 15, int $offset = 0): array {
    try {
        $uid = (int)($_SESSION['user_id'] ?? 0);
        $role = $_SESSION['role'] ?? '';
        return rows("SELECT n.*, (r.user_id IS NULL) AS unread
                     FROM notifications n
                     LEFT JOIN notification_reads r ON r.notification_id = n.id AND r.user_id = ?
                     WHERE (n.target_user = ?)
                        OR (n.target_user IS NULL AND (n.target_role IS NULL OR n.target_role = ?))
                     ORDER BY n.created_at DESC LIMIT " . max(1, $limit) . " OFFSET " . max(0, $offset), [$uid, $uid, $role]);
    } catch (Throwable $ex) { return []; }
}

function my_notification_total(): int {
    try {
        $uid = (int)($_SESSION['user_id'] ?? 0);
        $role = $_SESSION['role'] ?? '';
        return (int)scalar("SELECT COUNT(*) FROM notifications n
                            WHERE (n.target_user = ?) OR (n.target_user IS NULL AND (n.target_role IS NULL OR n.target_role = ?))",
                            [$uid, $role]);
    } catch (Throwable $ex) { return 0; }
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

