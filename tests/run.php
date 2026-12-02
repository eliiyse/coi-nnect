<?php
/**
 * Zero-dependency test runner.   php tests/run.php [filter]
 * Each file in tests/cases/ returns ['test name' => callable, ...].
 * (PHPUnit is not required; the same cases are small enough to port if you add it.)
 */
require __DIR__ . '/bootstrap.php';

$filter = $argv[1] ?? '';
$pass = $fail = 0;
$failures = [];
foreach (glob(__DIR__ . '/cases/*.php') as $file) {
    $suite = basename($file, '.php');
    echo "\n$suite\n";
    foreach ((require $file) as $name => $fn) {
        if ($filter !== '' && stripos("$suite $name", $filter) === false) continue;
        $_SESSION = [];
        try { $fn(); $pass++; echo "  PASS  $name\n"; }
        catch (Throwable $e) { $fail++; $failures[] = "$suite :: $name\n        " . $e->getMessage(); echo "  FAIL  $name\n"; }
    }
}
echo "\n" . str_repeat('-', 60) . "\n";
echo "Tests: " . ($pass + $fail) . "   Passed: $pass   Failed: $fail\n";
foreach ($failures as $f) echo "\n  x $f\n";
exit($fail ? 1 : 0);
