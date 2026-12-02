<?php
/**
 * Create an administrator account (CLI). Use it after importing database/coi_nnect.sql
 * on a fresh database, because the repository ships with no usable accounts.
 *
 *   php scripts/create_admin.php                      # asks for everything
 *   php scripts/create_admin.php <username> <email>   # asks only for the password
 *
 * Reads DB_* values from .env (see .env.example). The password is never passed on the
 * command line, so it does not end up in your shell history.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../src/env.php';

define('ADMIN_MIN_PASSWORD', 8);

function ask(string $label, bool $hidden = false): string {
    echo $label;
    $stty = null;
    if ($hidden && DIRECTORY_SEPARATOR === '/' && function_exists('shell_exec')) {
        $stty = trim((string)@shell_exec('stty -g 2>/dev/null'));
        if ($stty !== '') @shell_exec('stty -echo 2>/dev/null'); else $stty = null;
    }
    $line = fgets(STDIN);
    if ($stty !== null) { @shell_exec('stty ' . escapeshellarg($stty) . ' 2>/dev/null'); echo "\n"; }
    return $line === false ? '' : trim($line);
}

function admin_password_problem(string $pw): ?string {
    if (mb_strlen($pw) < ADMIN_MIN_PASSWORD) return 'The password must be at least ' . ADMIN_MIN_PASSWORD . ' characters.';
    if (!preg_match('/[A-Za-z]/', $pw) || !preg_match('/\d/', $pw)) return 'The password must contain both letters and numbers.';
    return null;
}

try {
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', env('DB_HOST', '127.0.0.1'), env('DB_PORT', '3306'), env('DB_NAME', 'coi_nnect')),
        env('DB_USER', 'root'), env('DB_PASS', ''),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
} catch (PDOException $e) {
    fwrite(STDERR, "Cannot connect to the database: " . $e->getMessage() . "\nCheck DB_* in .env and import database/coi_nnect.sql first.\n");
    exit(1);
}

$roleId = $pdo->query("SELECT id FROM roles WHERE name = 'admin'")->fetchColumn();
if (!$roleId) { fwrite(STDERR, "The 'admin' role was not found. Import database/coi_nnect.sql first.\n"); exit(1); }

$username = $argv[1] ?? ask('Username: ');
$email    = $argv[2] ?? ask('E-mail (used for password reset and Google sign-in): ');
if (!preg_match('/^[A-Za-z0-9._-]{3,60}$/', $username)) { fwrite(STDERR, "Username must be 3-60 letters, numbers, dot, dash or underscore.\n"); exit(1); }
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { fwrite(STDERR, "That e-mail address is not valid.\n"); exit(1); }

$taken = $pdo->prepare('SELECT 1 FROM users WHERE username = ?');
$taken->execute([$username]);
if ($taken->fetchColumn()) { fwrite(STDERR, "The username '$username' already exists.\n"); exit(1); }

$pw = ask('Password: ', true);
if (($problem = admin_password_problem($pw)) !== null) { fwrite(STDERR, $problem . "\n"); exit(1); }
if ($pw !== ask('Repeat password: ', true)) { fwrite(STDERR, "The passwords do not match.\n"); exit(1); }

$pdo->prepare('INSERT INTO users (username, password, email, role_id, first_name, last_name, status) VALUES (?, ?, ?, ?, ?, ?, ?)')
    ->execute([$username, password_hash($pw, PASSWORD_DEFAULT), $email, (int)$roleId, 'Administrator', '', 'Active']);

echo "Administrator '$username' created. Sign in, then set your name and security question under Profile.\n";
