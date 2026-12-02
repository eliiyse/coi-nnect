<?php
/**
 * Database setup script (CLI).
 *
 *   php scripts/setup_db.php            create the database and import database/coi_nnect.sql
 *   php scripts/setup_db.php --fresh    drop the database first, then rebuild it (deletes data!)
 *
 * Reads DB_* values from .env (see .env.example).
 *
 * The dump contains the structure and the sample organization data (students, events,
 * finance records ...). It ships with NO usable login: create your administrator afterwards
 * with   php scripts/create_admin.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../src/env.php';

$opts  = array_slice($argv, 1);
$fresh = in_array('--fresh', $opts, true);
if (in_array('--seed', $opts, true)) echo "Note: --seed is no longer needed; the dump is always imported.\n";

$host = env('DB_HOST', '127.0.0.1');
$port = env('DB_PORT', '3306');
$name = env('DB_NAME', 'coi_nnect');
$user = env('DB_USER', 'root');
$pass = env('DB_PASS', '');

if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) { fwrite(STDERR, "Invalid DB_NAME.\n"); exit(1); }

$dump = __DIR__ . '/../database/coi_nnect.sql';
if (!is_file($dump)) { fwrite(STDERR, "database/coi_nnect.sql not found.\n"); exit(1); }

try {
    $pdo = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) {
    fwrite(STDERR, "Cannot connect to MySQL at $host:$port - " . $e->getMessage() . "\nCheck DB_* values in .env and that MySQL/MariaDB is running.\n");
    exit(1);
}

if ($fresh) { $pdo->exec("DROP DATABASE IF EXISTS `$name`"); echo "Dropped database $name\n"; }

$pdo->exec("CREATE DATABASE IF NOT EXISTS `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");
$pdo->exec("USE `$name`");

$existing = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
if ($existing && !$fresh) {
    fwrite(STDERR, "Database `$name` already contains " . count($existing) . " table(s). Nothing was changed.\nUse --fresh to drop and rebuild it (this deletes its data).\n");
    exit(1);
}

$pdo->exec((string)file_get_contents($dump));
echo "Imported database/coi_nnect.sql\n";

$tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('users', $tables, true)) { fwrite(STDERR, "Import finished but the `users` table is missing - the dump did not load completely.\n"); exit(1); }

/* Incremental migrations are optional: only run them if the folder exists. */
if (is_dir(__DIR__ . '/../database/migrations')) {
    require_once __DIR__ . '/migrate.php';
    foreach (run_migrations($pdo, __DIR__ . '/../database/migrations') as $file => $status) echo "Migration $file: $status\n";
}

echo "Done. Database `$name` is ready with " . count($tables) . " tables.\n";
echo "Next: create your administrator with   php scripts/create_admin.php\n";
