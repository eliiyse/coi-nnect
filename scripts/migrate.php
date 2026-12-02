<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../src/env.php';

function run_migrations(PDO $pdo, string $dir): array {
    $pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
        filename VARCHAR(190) NOT NULL PRIMARY KEY,
        applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $done = $pdo->query('SELECT filename FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
    $files = glob(rtrim($dir, '/') . '/*.sql') ?: [];
    sort($files);
    $report = [];
    foreach ($files as $file) {
        $name = basename($file);
        if (in_array($name, $done, true)) { $report[$name] = 'already applied'; continue; }
        $statements = array_filter(array_map('trim', explode(";\n", (string)file_get_contents($file))));
        try {
            foreach ($statements as $sql) $pdo->exec($sql);
            $pdo->prepare('INSERT INTO schema_migrations (filename) VALUES (?)')->execute([$name]);
            $report[$name] = 'applied';
        } catch (PDOException $e) {
            $report[$name] = 'FAILED: ' . $e->getMessage();
            break;
        }
    }
    return $report;
}

if (realpath($argv[0] ?? '') === __FILE__) {
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', env('DB_HOST', '127.0.0.1'), env('DB_PORT', '3306'), env('DB_NAME', 'coi_nnect')),
        env('DB_USER', 'root'), env('DB_PASS', ''),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $failed = false;
    foreach (run_migrations($pdo, __DIR__ . '/../database/migrations') as $file => $status) {
        echo str_pad($file, 40) . $status . "\n";
        if (str_starts_with($status, 'FAILED')) $failed = true;
    }
    exit($failed ? 1 : 0);
}
