<?php
/**
 * Application bootstrap: every page includes this file first.
 *
 * It wires the modules together in dependency order and starts a hardened
 * session. Business helpers live in the focused modules below; this file only
 * contains session lifecycle logic (start, idle timeout).
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/error_handler.php';
bootstrap_errors();

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/export.php';
require_once __DIR__ . '/domain.php';
require_once __DIR__ . '/documents.php';
require_once __DIR__ . '/permissions.php';

if (session_status() === PHP_SESSION_NONE) {
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_set_cookie_params([
        'httponly' => true,
        'secure'   => $https,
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
    if (!defined('SESSION_PASSIVE')) {
        $_SESSION['last_activity'] = $now;
    }
}
