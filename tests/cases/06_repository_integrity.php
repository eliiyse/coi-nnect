<?php
if (!function_exists('web_php_files')) {
    /** Page scripts only: everything under public/ (pages + module folders), not assets/uploads. */
    function web_php_files(): array {
        $pub = str_replace('\\', '/', ROOT) . '/public/';
        $out = [];
        foreach (project_php_files(ROOT) as $f) {
            $f2 = str_replace('\\', '/', $f);
            if (str_starts_with($f2, $pub) && !str_contains($f2, '/public/assets/')) $out[] = $f;
        }
        return $out;
    }
}

return [
    'all PHP files lint cleanly' => function () {
        foreach (project_php_files(ROOT) as $f) {
            exec('php -l ' . escapeshellarg($f) . ' 2>&1', $o, $rc);
            ok($rc === 0, "syntax error in $f");
        }
    },
    'every require/include path resolves' => function () { eq([], check_includes(ROOT)); },
    'no credentials are hard-coded in the repository' => function () { eq([], check_secrets(ROOT)); },
    'the database dump is consistent with the code' => function () { eq([], check_schema(ROOT)); },
    'schema declares referential integrity (foreign keys)' => function () {
        $s = parse_schema(ROOT);
        ok($s['fk_count'] >= 40, 'expected 40+ foreign keys, found ' . $s['fk_count']);
        ok(count($s['tables']) >= 25);
    },
    'the dump uses bcrypt hashes, never plain-text passwords' => function () {
        $sql = file_get_contents(ROOT . '/database/coi_nnect.sql');
        ok(!str_contains($sql, 'PLAIN:'));
        preg_match("/INSERT INTO `users`.*?VALUES\\s*(.*?);/s", $sql, $m);
        ok(substr_count($m[1], '$2y$') >= 1, 'real accounts should carry bcrypt password hashes');
    },
    'no demo accounts or demo credentials ship with the project' => function () {
        $login = file_get_contents(ROOT . '/public/login.php');
        foreach (['Demo@12345', 'ln-chip', 'SHOW_DEMO_LOGINS'] as $needle) {
            ok(!str_contains($login, $needle), "login.php still contains demo sign-in code ($needle)");
        }
        $sql = file_get_contents(ROOT . '/database/coi_nnect.sql');
        ok(!str_contains($sql, '$2y$10$OvtZHNK4e2BdaGpyM7KRMemBEMHwkOStHXny5DTTCT0M8B9Ony8q.'), 'dump still carries the demo password hash');
        preg_match("/INSERT INTO `users`.*?VALUES\\s*(.*?);/s", $sql, $m);
        foreach (['admin', 'compliance', 'attendance', 'finance', 'audit', 'student'] as $name) {
            if (preg_match("/^\\(\\d+, '$name', [^\\n]*$/m", $m[1], $row)) {
                ok(str_contains($row[0], "'!DISABLED'") && str_contains($row[0], "'Inactive'"), "former demo account '$name' must stay disabled");
            }
        }
        $files = array_merge(glob(ROOT . '/*.md') ?: [], glob(ROOT . '/docs/*.md') ?: [], glob(ROOT . '/src/*.php') ?: [],
                             glob(ROOT . '/scripts/*.php') ?: [], glob(ROOT . '/config/*.php') ?: [], [ROOT . '/.env.example']);
        foreach ($files as $f) ok(!str_contains((string)file_get_contents($f), 'Demo@12345'), basename($f) . ' still mentions the demo password');
    },
    'project has no leftover duplicate copies and keeps secrets out of the web root' => function () {
        ok(!is_dir(ROOT . '/coi-nnect'), 'nested duplicate project copy');
        ok(!is_dir(ROOT . '/includes'), 'legacy includes/ duplicate of src/ (remove with: git rm -r includes)');
        ok(!is_file(ROOT . '/install_templates.php'), 'installer must not be web-reachable (use scripts/install_templates.php; remove with: git rm install_templates.php)');
        ok(!is_file(ROOT . '/public/install_templates.php'), 'installer must not be web-reachable');
        foreach (['index.php', 'login.php', 'dashboard.php'] as $f) ok(is_file(ROOT . "/public/$f"), "public/$f");
        foreach (['index.php', 'login.php', 'dashboard.php'] as $f) ok(!is_file(ROOT . "/$f"), "$f must live in public/, not in the project root");
        ok(is_file(ROOT . '/.env.example'));
        ok(is_file(ROOT . '/README.md'));
        ok(is_file(ROOT . '/.htaccess'), 'root .htaccess (forwards to public/, blocks .env, SQL, logs) is missing');
        ok(is_file(ROOT . '/public/.htaccess'), 'public/.htaccess is missing');
        ok(is_file(ROOT . '/composer.json'), 'composer.json is missing');
    },
    'every state-changing page verifies the CSRF token' => function () {
        $missing = [];
        foreach (web_php_files() as $f) {
            $c = file_get_contents($f);
            if (preg_match('/REQUEST_METHOD\'\]\s*===\s*\'POST\'/', $c) && !str_contains($c, 'verify_csrf')) $missing[] = str_replace(ROOT . '/', '', $f);
        }
        eq([], $missing, 'pages handling POST without verify_csrf()');
    },
    'every non-public page requires login or a permission' => function () {
        $public = ['index.php', 'login.php', 'forgot_password.php', 'logout.php', 'ping.php'];
        $open = [];
        foreach (web_php_files() as $f) {
            if (in_array(basename($f), $public, true)) continue;
            $c = file_get_contents($f);
            if (!preg_match('/require_login\(|require_permission\(|src\/header\.php|empty\(\$_SESSION\[.user_id.\]\)/', $c)) $open[] = str_replace(ROOT . '/', '', $f);
        }
        eq([], $open, 'pages lacking an auth guard');
    },
];
