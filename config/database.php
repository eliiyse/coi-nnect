<?php
require_once __DIR__ . '/app.php';

define('DB_HOST', env('DB_HOST', 'sql302.infinityfree.com'));
define('DB_PORT', env('DB_PORT', '3306'));
define('DB_NAME', env('DB_NAME', 'if0_43425017_coi_nnect'));
define('DB_USER', env('DB_USER', 'if0_43425017'));
define('DB_PASS', env('DB_PASS', 'zcmRBSFuYA'));

function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO(
            'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4',
            DB_USER,
            DB_PASS,
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]
        );
        $pdo->exec("SET time_zone = '+08:00'");
    }
    return $pdo;
}
