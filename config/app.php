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
 * BASE_URL is the URL path that maps to /public.
 *  - php -S localhost:8000 -t public          => "/"
 *  - XAMPP htdocs/coi-nnect                   => "/coi-nnect/public/"
 * It is detected automatically; set APP_BASE_URL in .env to override.
 */
function detect_base_url(): string {
    $override = env('APP_BASE_URL');
    if ($override !== null && $override !== '') {
        return '/' . trim($override, '/') . ($override === '/' ? '' : '/');
    }
    $public = realpath(__DIR__ . '/../public');
    $docRoot = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
    if ($public && $docRoot) {
        $public = str_replace('\\', '/', $public);
        $docRoot = rtrim(str_replace('\\', '/', $docRoot), '/');
        if ($docRoot !== '' && str_starts_with($public, $docRoot)) {
            return rtrim(substr($public, strlen($docRoot)), '/') . '/';
        }
    }
    return '/';
}

define('BASE_URL', detect_base_url());
