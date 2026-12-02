<?php
/**
 * Central error handling, logging and HTTP hardening.
 *
 *  - Errors are never shown to visitors (unless APP_DEBUG=true); they are
 *    written to storage/logs/app.log with a short reference id.
 *  - Uncaught exceptions and fatal errors render a friendly 500 page (or a JSON
 *    body for AJAX/API requests) that quotes the reference id.
 *  - Baseline security headers are sent on every response.
 */

if (!defined('APP_LOG_FILE')) define('APP_LOG_FILE', __DIR__ . '/../storage/logs/app.log');

function app_log(string $level, string $message, array $context = []): void
{
    $dir = dirname(APP_LOG_FILE);
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $line = sprintf(
        "[%s] %s %s%s\n",
        date('Y-m-d H:i:s'),
        strtoupper($level),
        $message,
        $context ? ' ' . json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : ''
    );
    @file_put_contents(APP_LOG_FILE, $line, FILE_APPEND | LOCK_EX);
}

function wants_json(): bool
{
    return ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest'
        || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
}

function render_error_page(int $status, string $title, string $message, string $ref = ''): void
{
    if (!headers_sent()) {
        http_response_code($status);
    }
    if (wants_json()) {
        if (!headers_sent()) header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'message' => $message, 'reference' => $ref]);
        return;
    }
    while (ob_get_level()) ob_end_clean();
    $home = defined('BASE_URL') ? BASE_URL . 'dashboard.php' : '/';
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width, initial-scale=1">'
       . '<title>' . htmlspecialchars($title) . ' &middot; COI-Nnect</title>'
       . '<style>body{font-family:system-ui,sans-serif;background:#f4f6fb;color:#13264a;display:grid;place-items:center;min-height:100vh;margin:0}'
       . 'main{background:#fff;border-radius:16px;padding:40px;max-width:480px;box-shadow:0 8px 30px rgba(19,38,74,.1);text-align:center}'
       . 'h1{margin:0 0 8px;font-size:1.5rem}p{color:#4a5876}a{display:inline-block;margin-top:16px;padding:10px 20px;background:#13264a;color:#fff;border-radius:10px;text-decoration:none}'
       . 'small{display:block;margin-top:20px;color:#8792a8}</style></head><body><main>'
       . '<h1>' . htmlspecialchars($title) . '</h1><p>' . htmlspecialchars($message) . '</p>'
       . '<a href="' . htmlspecialchars($home) . '">Back to dashboard</a>'
       . ($ref !== '' ? '<small>Reference: ' . htmlspecialchars($ref) . '</small>' : '')
       . '</main></body></html>';
}

function handle_uncaught(Throwable $ex): void
{
    $ref = strtoupper(bin2hex(random_bytes(4)));
    app_log('error', get_class($ex) . ': ' . $ex->getMessage(), [
        'ref'  => $ref,
        'file' => basename($ex->getFile()) . ':' . $ex->getLine(),
        'uri'  => $_SERVER['REQUEST_URI'] ?? '',
        'user' => $_SESSION['user_id'] ?? null,
    ]);
    $detail = (defined('APP_DEBUG') && APP_DEBUG) ? ' (' . $ex->getMessage() . ')' : '';
    render_error_page(500, 'Something went wrong',
        'The request could not be completed. Please try again; if it keeps happening, give the reference below to an administrator.' . $detail, $ref);
}

function send_security_headers(): void
{
    if (headers_sent()) return;
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(self), microphone=(), geolocation=()');
    header("Content-Security-Policy: frame-ancestors 'self'; base-uri 'self'; object-src 'none'");
    if ($https) header('Strict-Transport-Security: max-age=15552000');
}

function bootstrap_errors(): void
{
    static $done = false;
    if ($done) return;
    $done = true;

    $debug = defined('APP_DEBUG') && APP_DEBUG;
    ini_set('display_errors', $debug ? '1' : '0');
    ini_set('log_errors', '1');
    ini_set('error_log', dirname(APP_LOG_FILE) . '/php-error.log');
    error_reporting(E_ALL);

    set_exception_handler('handle_uncaught');
    register_shutdown_function(function () {
        $err = error_get_last();
        if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
            $ref = strtoupper(bin2hex(random_bytes(4)));
            app_log('fatal', $err['message'], ['ref' => $ref, 'file' => basename($err['file']) . ':' . $err['line']]);
            render_error_page(500, 'Something went wrong', 'A server error occurred. Please try again.', $ref);
        }
    });
    send_security_headers();
}
