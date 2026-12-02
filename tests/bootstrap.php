<?php
/**
 * Test bootstrap: loads the application modules against an in-memory SQLite
 * database (so no MySQL server is needed) and provides a tiny assertion kit.
 */
error_reporting(E_ALL);
define('ROOT', dirname(__DIR__));
define('APP_LOG_FILE', sys_get_temp_dir() . '/coi-nnect-test.log');
foreach ([
    'APP_BASE_URL' => '/', 'APP_DEBUG' => 'false',
    'MAIL_USERNAME' => 'sender@example.com', 'MAIL_PASSWORD' => 'secret pass', 'MAIL_FROM_NAME' => 'COI-Nnect Test',
    'MAIL_HOST' => '127.0.0.1', 'MAIL_PORT' => '2525', 'MAIL_SECURE' => 'none', 'BACKUP_OTP_TO' => 'owner@example.com',
] as $k => $v) putenv("$k=$v");

/** SQLite stand-in for the MySQL connection used by src/database.php. */
function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        // MySQL functions the application SQL relies on.
        $pdo->sqliteCreateFunction('NOW', fn() => date('Y-m-d H:i:s'), 0);
        $pdo->sqliteCreateFunction('IF', fn($c, $a, $b) => $c ? $a : $b, 3);
        $pdo->exec("
            CREATE TABLE system_settings (id INTEGER PRIMARY KEY, setting_key TEXT UNIQUE, setting_value TEXT);
            CREATE TABLE activity_logs (id INTEGER PRIMARY KEY, user_id INT, role TEXT, action TEXT, module TEXT,
                record_id INT, description TEXT, ip_address TEXT, created_at TEXT);
            CREATE TABLE financial_transactions (id INTEGER PRIMARY KEY, reference_number TEXT, transaction_date TEXT,
                transaction_type TEXT, amount REAL, status TEXT);
            CREATE TABLE financial_receipts (id INTEGER PRIMARY KEY, receipt_number TEXT, receipt_reference TEXT);
            CREATE TABLE attendance (id INTEGER PRIMARY KEY, event_id INT, student_id INT);
            CREATE TABLE notifications (id INTEGER PRIMARY KEY, target_role TEXT, target_user INT, title TEXT,
                message TEXT, icon TEXT, link_url TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP);
            CREATE TABLE notification_reads (notification_id INT, user_id INT, read_at TEXT);
            CREATE TABLE officer_event_access (id INTEGER PRIMARY KEY, user_id INT, event_id INT, reg_access INT, att_access INT);
        ");
    }
    return $pdo;
}

$_SESSION = [];
require_once ROOT . '/src/env.php';
require_once ROOT . '/config/app.php';
require_once ROOT . '/src/error_handler.php';
require_once ROOT . '/src/helpers.php';
require_once ROOT . '/src/database.php';
require_once ROOT . '/src/security.php';
require_once ROOT . '/src/export.php';
require_once ROOT . '/src/domain.php';
require_once ROOT . '/src/documents.php';
require_once ROOT . '/src/permissions.php';
require_once ROOT . '/src/event_rules.php';
require_once ROOT . '/src/mailer.php';
require_once ROOT . '/scripts/check.php';

/* ---------- assertion kit ---------- */
final class AssertionFailed extends Exception {}

function ok($cond, string $msg = 'expected true'): void { if (!$cond) throw new AssertionFailed($msg); }
function eq($expected, $actual, string $msg = ''): void {
    if ($expected !== $actual) {
        throw new AssertionFailed(($msg ? "$msg: " : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}
function contains(string $needle, string $haystack, string $msg = ''): void {
    if (!str_contains($haystack, $needle)) throw new AssertionFailed(($msg ? "$msg: " : '') . "'$needle' not found in output");
}
function not_contains(string $needle, string $haystack, string $msg = ''): void {
    if (str_contains($haystack, $needle)) throw new AssertionFailed(($msg ? "$msg: " : '') . "'$needle' must not appear");
}
function login_as(string $role, int $uid = 1): void {
    $_SESSION = ['user_id' => $uid, 'role' => $role];
    $GLOBALS['ROLE_PERMISSIONS'] = $GLOBALS['DEFAULT_ROLE_PERMISSIONS'];
    $GLOBALS['ROLE_PERMISSIONS']['admin'] = ['*'];
}
