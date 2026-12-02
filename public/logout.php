<?php
require_once __DIR__ . '/../src/auth.php';
if ($_SERVER['REQUEST_METHOD'] === 'POST') verify_csrf();

if (!empty($_SESSION['user_id'])) {
    log_activity('Logout', 'Auth', (int)$_SESSION['user_id'], ($_SESSION['username'] ?? '') . ' logged out.');
}

$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $cp = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000, $cp['path'], $cp['domain'], $cp['secure'], $cp['httponly']);
}
session_destroy();

header('Location: ' . u('login.php?logged_out=1'));
exit;