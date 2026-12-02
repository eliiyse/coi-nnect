<?php
/**
 * Database setup script (CLI).
 *
 *   php scripts/setup_db.php            create schema only
 *   php scripts/setup_db.php --seed     create schema + load demo data
 *   php scripts/setup_db.php --fresh --seed   drop the database first
 *
 * Reads DB_* values from .env (see .env.example).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../src/env.php';

$opts  = array_slice($argv, 1);
$seed  = in_array('--seed', $opts, true);
$fresh = in_array('--fresh', $opts, true);

$host = env('DB_HOST', '127.0.0.1');
$port = env('DB_PORT', '3306');
$name = env('DB_NAME', 'coi_nnect');
$user = env('DB_USER', 'root');
$pass = env('DB_PASS', '');

if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) { fwrite(STDERR, "Invalid DB_NAME.\n"); exit(1); }

try {
    $pdo = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) {
    fwrite(STDERR, "Cannot connect to MySQL at $host:$port - " . $e->getMessage() . "\nCheck DB_* values in .env and that MySQL/MariaDB is running.\n");
    exit(1);
}

if ($fresh) { $pdo->exec("DROP DATABASE IF EXISTS `$name`"); echo "Dropped database $name\n"; }

$files = ['schema.sql' => 'schema'];
if ($seed) $files['seed.sql'] = 'demo data';

foreach ($files as $file => $label) {
    $sql = file_get_contents(__DIR__ . '/../database/' . $file);
    // The SQL files target `coi_nnect`; honour a custom DB_NAME.
    if ($name !== 'coi_nnect') $sql = str_replace('`coi_nnect`', "`$name`", $sql);
    $pdo->exec($sql);
    echo "Loaded $label ($file)\n";
}
require_once __DIR__ . '/migrate.php';
$pdo->exec("USE `$name`");
foreach (run_migrations($pdo, __DIR__ . '/../database/migrations') as $file => $status) echo "Migration $file: $status\n";
echo "Done. Database `$name` is ready.\n";
if ($seed) echo "Demo logins: admin / compliance / attendance / finance / audit / student  -  password: Demo@12345\n";
