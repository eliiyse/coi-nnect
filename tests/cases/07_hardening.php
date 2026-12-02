<?php
return [
    'password policy rejects short and single-class passwords' => function () {
        ok(password_problem('abc12') !== null);
        ok(password_problem('abcdefgh') !== null);
        ok(password_problem('12345678') !== null);
    },
    'password policy accepts letters and numbers of sufficient length' => function () {
        eq(null, password_problem('Demo@12345'));
        eq(null, password_problem('pcu2026ok'));
    },
    'pagination renders nothing for a single page and links for many' => function () {
        eq('', pagination(5, 10, 1));
        $html = pagination(95, 10, 3, ['q' => 'abc']);
        contains('page=10', $html);
        contains('q=abc', $html);
        contains('active', $html);
    },
    'list pages paginate on the server' => function () {
        foreach (['users/index.php', 'compliance/announcements.php', 'notifications.php', 'students/index.php',
                  'finance/transactions.php', 'finance/receipts.php', 'audit/logs.php', 'attendance/events.php'] as $page) {
            $c = file_get_contents(ROOT . '/public/' . $page);
            ok(str_contains($c, 'pagination('), "$page has no pagination");
            ok(str_contains($c, 'OFFSET') || str_contains($c, 'page_offset'), "$page has no OFFSET query");
        }
    },
    'user list filters run in SQL, not in the browser' => function () {
        $c = file_get_contents(ROOT . '/public/users/index.php');
        ok(!str_contains($c, 'data-search='));
        ok(str_contains($c, 'u.username LIKE ?'));
    },
    'migrations are ordered, non-empty and statement-terminated' => function () {
        $files = glob(ROOT . '/database/migrations/*.sql');
        ok(count($files) >= 1);
        foreach ($files as $f) {
            ok(preg_match('/^\d{3}_[a-z0-9_]+\.sql$/', basename($f)) === 1, basename($f));
            $body = trim(file_get_contents($f));
            ok($body !== '' && substr($body, -1) === ';', basename($f));
        }
        ok(is_file(ROOT . '/scripts/migrate.php'));
    },
    'repository ignores keys, backups and personal uploads' => function () {
        $g = file_get_contents(ROOT . '/.gitignore');
        ok(str_contains($g, 'storage/backups/*'));
        ok(str_contains($g, 'public/assets/uploads/profile/*'));
        ok(str_contains($g, ".env\n"));
        ok(!is_file(ROOT . '/database/coi_nnect.sql'));
    },
    'gitignore keeps secrets and runtime data out but tracks the SQL files' => function () {
        $g = file_get_contents(ROOT . '/.gitignore');
        ok(str_contains($g, ".env\n"));
        ok(str_contains($g, 'storage/backups/*'));
        ok(!preg_match('/^\*\.sql$/m', $g));
    },
    'install check page is disabled outside local or debug mode' => function () {
        $c = file_get_contents(ROOT . '/public/ping.php');
        ok(str_contains($c, 'http_response_code(404)'));
    },
    'project root holds only the expected top-level folders' => function () {
        $allowed = ['.github', 'config', 'database', 'docs', 'public', 'scripts', 'src', 'storage', 'tests'];
        foreach (glob(ROOT . '/*', GLOB_ONLYDIR) as $d) ok(in_array(basename($d), $allowed, true), 'unexpected folder ' . basename($d));
    },
    'demo login buttons carry the seeded demo password' => function () {
        $login = file_get_contents(ROOT . '/public/login.php');
        eq(6, substr_count($login, 'data-p="Demo@12345"'));
    },
    'seed creates only the six demo login accounts' => function () {
        $seed = file_get_contents(ROOT . '/database/seed.sql');
        preg_match('/INSERT INTO `users`.*?VALUES\s*(.*?);/s', $seed, $m);
        eq(6, preg_match_all('/^\(\d+, /m', $m[1]));
        ok(!str_contains($m[1], 'jnmrono') && !str_contains($m[1], 'pnbsaulog'));
    },
];
