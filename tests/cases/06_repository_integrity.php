<?php
return [
    'all PHP files lint cleanly' => function () {
        foreach (project_php_files(ROOT) as $f) {
            exec('php -l ' . escapeshellarg($f) . ' 2>&1', $o, $rc);
            ok($rc === 0, "syntax error in $f");
        }
    },
    'every require/include path resolves' => function () { eq([], check_includes(ROOT)); },
    'no credentials are hard-coded in the repository' => function () { eq([], check_secrets(ROOT)); },
    'schema.sql and seed.sql are consistent with the code' => function () { eq([], check_schema(ROOT)); },
    'schema declares referential integrity (foreign keys)' => function () {
        $s = parse_schema(ROOT);
        ok($s['fk_count'] >= 40, 'expected 40+ foreign keys, found ' . $s['fk_count']);
        ok(count($s['tables']) >= 25);
    },
    'seed uses bcrypt hashes, never plain-text passwords' => function () {
        $seed = file_get_contents(ROOT . '/database/seed.sql');
        ok(!preg_match("/PLAIN:/", $seed));
        preg_match("/INSERT INTO `users`.*?VALUES\s*(.*?);/s", $seed, $m);
        ok(substr_count($m[1], '$2y$') >= 12, 'users should carry bcrypt password + answer hashes');
    },
    'the demo seed password really verifies against the stored hash' => function () {
        $seed = file_get_contents(ROOT . '/database/seed.sql');
        preg_match('/\(1, \'admin\', \'(\$2y\$[^\']+)\'/', $seed, $m);
        ok(password_verify('Demo@12345', $m[1]));
    },
    'project has no duplicate copies and keeps secrets out of the web root' => function () {
        ok(!is_dir(ROOT . '/coi-nnect'), 'nested duplicate project copy');
        ok(!is_dir(ROOT . '/includes'), 'legacy includes/ duplicate of src/');
        foreach (['index.php', 'login.php', 'dashboard.php'] as $f) ok(is_file(ROOT . "/public/$f"), "public/$f");
        ok(!is_file(ROOT . '/public/install_templates.php'), 'installer must not be web-reachable');
        ok(is_file(ROOT . '/.env.example')); ok(is_file(ROOT . '/README.md'));
    },
    'every state-changing page verifies the CSRF token' => function () {
        $missing = [];
        foreach (project_php_files(ROOT . '/public') as $f) {
            $c = file_get_contents($f);
            if (preg_match('/REQUEST_METHOD\'\]\s*===\s*\'POST\'/', $c) && !str_contains($c, 'verify_csrf')) $missing[] = basename($f);
        }
        eq([], $missing, 'pages handling POST without verify_csrf()');
    },
    'every non-public page requires login or a permission' => function () {
        $public = ['index.php', 'login.php', 'forgot_password.php', 'logout.php', 'ping.php'];
        $open = [];
        foreach (project_php_files(ROOT . '/public') as $f) {
            if (in_array(basename($f), $public, true)) continue;
            $c = file_get_contents($f);
            if (!preg_match('/require_login\(|require_permission\(|src\/header\.php|empty\(\$_SESSION\[.user_id.\]\)/', $c)) $open[] = str_replace(ROOT . '/', '', $f);
        }
        eq([], $open, 'pages lacking an auth guard');
    },
];
