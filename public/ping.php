<?php
/** Install check: open /ping.php - shows PHP version, extensions and DB connection status. Delete after use. */
require_once __DIR__ . '/../config/database.php';
if (!(defined('APP_DEBUG') && APP_DEBUG) && env('APP_ENV', 'production') !== 'local') { http_response_code(404); exit; }
header('Content-Type: text/plain');
echo "PHP " . PHP_VERSION . "\nBASE_URL: " . BASE_URL . "\n";
foreach (['pdo_mysql', 'mbstring', 'fileinfo', 'gd', 'dom', 'openssl'] as $x) echo str_pad($x, 12) . (extension_loaded($x) ? 'OK' : 'MISSING') . "\n";
try { db()->query('SELECT 1'); echo "Database '" . DB_NAME . "' as '" . DB_USER . "': connected\n";
      echo 'Users in DB: ' . db()->query('SELECT COUNT(*) FROM users')->fetchColumn() . "\n"; }
catch (Throwable $e) { echo 'Database: FAILED - ' . $e->getMessage() . "\n"; }
