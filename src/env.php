<?php
/**
 * Minimal .env loader (no Composer dependency required).
 *
 * Values are read once from <project root>/.env, then from real environment
 * variables. Real environment variables always win, so production servers can
 * configure the app without a file.
 */

function env_load(?string $file = null): void
{
    static $loaded = false;
    if ($loaded) return;
    $loaded = true;

    $file ??= dirname(__DIR__) . '/.env';
    if (!is_file($file) || !is_readable($file)) return;

    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) continue;
        [$key, $value] = array_map('trim', explode('=', $line, 2));
        if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && substr($value, -1) === $value[0]) {
            $value = substr($value, 1, -1);
        }
        if (getenv($key) === false && !isset($_ENV[$key])) {
            $_ENV[$key] = $value;
        }
    }
}

function env(string $key, ?string $default = null): ?string
{
    env_load();
    $real = getenv($key);
    if ($real !== false) return $real;
    return $_ENV[$key] ?? $default;
}

function env_bool(string $key, bool $default = false): bool
{
    $v = env($key);
    if ($v === null) return $default;
    return in_array(strtolower($v), ['1', 'true', 'yes', 'on'], true);
}
