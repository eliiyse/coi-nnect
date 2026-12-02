<?php
/** Query helpers (prepared statements), settings, audit logging and pagination helpers. */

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

