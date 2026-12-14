<?php
/**
 * Application-level configuration (environment, debug flag, base URL).
 * Values come from .env / real environment variables - see .env.example.
 */
require_once __DIR__ . '/../src/env.php';

date_default_timezone_set(env('APP_TIMEZONE', 'Asia/Manila'));

define('APP_ENV', env('APP_ENV', 'production'));
define('APP_DEBUG', env_bool('APP_DEBUG', false));

/**
 * BASE_URL is the URL path that maps to the public/ folder (the web root).
 *  - php -S localhost:8000 -t public          => "/"
 *  - live host (project in htdocs, the root .htaccess forwards to public/) => "/"
 *  - XAMPP htdocs/coi-nnect (forwarded by the root .htaccess)             => "/coi-nnect/"
 *  - virtual host whose DocumentRoot is public/                           => "/"
 * Set APP_BASE_URL in .env if the path is not detected correctly.
 */
function detect_base_url(): string {
    $override = env('APP_BASE_URL');
    if ($override !== null && $override !== '') {
        return '/' . trim($override, '/') . ($override === '/' ? '' : '/');
    }
    $docRoot = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
    if (!$docRoot) return '/';
    $docRoot = rtrim(str_replace('\\', '/', $docRoot), '/');
    $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

    /* Candidates: the public/ folder itself, then the project root (host forwards to public/ via .htaccess). */
    $found = [];
    foreach ([__DIR__ . '/../public', __DIR__ . '/..'] as $dir) {
        $real = realpath($dir);
        if (!$real) continue;
        $real = str_replace('\\', '/', $real);
        if (!str_starts_with($real, $docRoot)) continue;
        $found[] = rtrim(substr($real, strlen($docRoot)), '/') . '/';
    }
    foreach ($found as $path) {
        if (str_starts_with($uri, $path) || $uri . '/' === $path) return $path;
    }
    return $found[0] ?? '/';
}

define('BASE_URL', detect_base_url());
