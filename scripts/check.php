<?php
/**
 * Static project checks (no database needed):
 *   1. every PHP file lints cleanly
 *   2. every literal require/include path resolves to a real file
 *   3. no credentials/secrets are hardcoded in tracked sources
 *   4. schema.sql / seed.sql are internally consistent (FK targets, seed tables,
 *      and every table the code queries exists in the schema)
 *
 *   php scripts/check.php        exits non-zero on any failure
 */
$root = dirname(__DIR__);

function project_php_files(string $root): array {
    $skip = ['/lib/', '/vendor/', '/.git/', '/public/assets/uploads/'];
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $p = str_replace('\\', '/', $f->getPathname());
        if (substr($p, -4) !== '.php') continue;
        foreach ($skip as $s) if (str_contains($p, $s)) continue 2;
        $out[] = $p;
    }
    sort($out);
    return $out;
}

/** @return string[] list of problems */
function check_includes(string $root): array {
    $bad = [];
    foreach (project_php_files($root) as $file) {
        $code = file_get_contents($file);
        if (!preg_match_all('/(?:require|include)(?:_once)?\s*\(?\s*__DIR__\s*\.\s*([\'"])([^\'"]+)\1/', $code, $m, PREG_SET_ORDER)) continue;
        foreach ($m as $hit) {
            $target = dirname($file) . $hit[2];
            if (!file_exists($target)) $bad[] = str_replace($root . '/', '', $file) . ' -> missing ' . $hit[2];
        }
    }
    return $bad;
}

/** @return string[] */
function check_secrets(string $root): array {
    $patterns = [
        '/GOCSPX-[A-Za-z0-9_-]{10,}/'                       => 'Google OAuth client secret',
        '/AIza[0-9A-Za-z_-]{30,}/'                          => 'Google API key',
        '/\b[a-z]{4} [a-z]{4} [a-z]{4} [a-z]{4}\b.*(MAIL|SMTP)/i' => 'Gmail app password',
        '/(MAIL_PASSWORD|DB_PASS)\'?\s*(,|=)\s*\'[^\']+\'/' => 'hard-coded password constant',
        '/define\(\s*\'DB_PASS\'\s*,\s*\'[^\']+\'/'   => 'hard-coded database password',
        '/[A-Za-z0-9._-]+@gmail\.com/'                     => 'hard-coded e-mail address',
        '/\d{12,}-[a-z0-9]{20,}\.apps\.googleusercontent\.com/' => 'Google client id',
    ];
    $bad = [];
    $files = project_php_files($root);
    foreach (['.env.example', 'README.md'] as $extra) if (is_file("$root/$extra")) $files[] = "$root/$extra";
    foreach ($files as $file) {
        $code = file_get_contents($file);
        foreach ($patterns as $re => $label) {
            if (str_contains($file, '/tests/') && str_contains($label, 'hard-coded password')) continue; // dummy test values
            if (preg_match($re, $code)) $bad[] = str_replace($root . '/', '', $file) . ': ' . $label;
        }
    }
    if (is_file("$root/.env") && is_dir("$root/.git")) {
        $ignored = trim((string)@shell_exec('cd ' . escapeshellarg($root) . ' && git check-ignore .env 2>/dev/null'));
        if ($ignored === '') $bad[] = '.env exists but is not git-ignored';
    }
    return $bad;
}

/** @return array{tables:string[], fks:array, problems:string[]} */
function parse_schema(string $root): array {
    $sql = file_get_contents("$root/database/schema.sql");
    preg_match_all('/CREATE TABLE (?:IF NOT EXISTS )?`(\w+)`/', $sql, $t);
    $tables = array_unique($t[1]);
    preg_match_all('/FOREIGN KEY \(`\w+`\) REFERENCES `(\w+)`/', $sql, $f);
    $problems = [];
    foreach (array_unique($f[1]) as $ref) if (!in_array($ref, $tables, true)) $problems[] = "FK references unknown table $ref";
    return ['tables' => $tables, 'fk_count' => count($f[1]), 'problems' => $problems];
}

/** @return string[] */
function check_schema(string $root): array {
    $s = parse_schema($root);
    $problems = $s['problems'];
    $seed = file_get_contents("$root/database/seed.sql");
    preg_match_all('/^INSERT INTO `(\w+)`/m', $seed, $m);
    foreach (array_unique($m[1]) as $tbl) if (!in_array($tbl, $s['tables'], true)) $problems[] = "seed.sql inserts into unknown table $tbl";

    $used = [];
    foreach (project_php_files($root) as $file) {
        if (str_contains($file, '/tests/') || str_contains($file, '/scripts/')) continue;
        $code = preg_replace('/ON DUPLICATE KEY UPDATE/i', 'ON DUPLICATE', file_get_contents($file));
        if (preg_match_all('/\b(?:FROM|JOIN|INTO|UPDATE)\s+`?([a-z_]+)`?(?=[\s\(,`])/i', $code, $mm)) {
            foreach ($mm[1] as $tbl) $used[$tbl] = $file;
        }
    }
    $ignore = ['dual', 'information_schema', 'select', 'set', 'the', 'a', 'an', 'it', 'this', 'to', 'one', 'a', 'each', 'all', 'is', 'that', 'user', 'file'];
    foreach ($used as $tbl => $file) {
        $tbl = strtolower($tbl);
        if (in_array($tbl, $ignore, true)) continue;
        if (!in_array($tbl, $s['tables'], true) && preg_match('/^[a-z]+(_[a-z]+)*$/', $tbl) && str_contains($tbl, '_')) {
            $problems[] = "code queries table `$tbl` (" . basename($file) . ") that is not in schema.sql";
        }
    }
    return $problems;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $fail = 0;
    $lint = 0;
    foreach (project_php_files($root) as $file) {
        exec('php -l ' . escapeshellarg($file) . ' 2>&1', $o, $rc);
        $lint++;
        if ($rc !== 0) { $fail++; echo "LINT FAIL  $file\n" . implode("\n", $o) . "\n"; }
        $o = [];
    }
    echo "[1/4] PHP lint: $lint files, " . ($lint - $fail) . " ok\n";
    foreach (['[2/4] include paths' => check_includes($root), '[3/4] secret scan' => check_secrets($root), '[4/4] schema/seed consistency' => check_schema($root)] as $label => $probs) {
        echo "$label: " . ($probs ? count($probs) . ' problem(s)' : 'ok') . "\n";
        foreach ($probs as $p) echo "    - $p\n";
        $fail += count($probs);
    }
    echo $fail ? "\nFAILED\n" : "\nAll checks passed.\n";
    exit($fail ? 1 : 0);
}
