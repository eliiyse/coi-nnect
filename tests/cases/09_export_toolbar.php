<?php
return [
    'tool_link keeps the CSV and PDF buttons together in one wrapper' => function () {
        $h = tool_link('/x.php?export=csv', 'Export CSV');
        ok(str_starts_with($h, '<span class="tool-pair">'));
        ok(str_contains($h, 'export=csv') && str_contains($h, '&amp;format=pdf'));
        eq(1, substr_count($h, 'data-bs-toggle="dropdown"'));
        ok(str_contains($h, 'Export PDF / Print'));
        ok(str_contains($h, 'window.print()'));
    },
    'tool_link can omit the automatic PDF button' => function () {
        $h = tool_link('/x.php?export=csv', 'Export CSV', 'bi-download', '', false, false);
        ok(!str_contains($h, 'format=pdf'));
        ok(!str_contains($h, 'tool-pair'));
    },
    'tool_pdf_print offers PDF download and print in a single button' => function () {
        $h = tool_pdf_print('/x.php?export=csv&format=pdf');
        eq(1, substr_count($h, 'data-bs-toggle="dropdown"'));
        ok(str_contains($h, 'format=pdf'));
        ok(str_contains($h, 'window.print()'));
    },
    'pages with a CSV export no longer carry a separate Print button' => function () {
        foreach (['attendance/reports', 'attendance/sheet', 'compliance/reports', 'finance/reports', 'finance/our_finances', 'audit/reports'] as $page) {
            $c = file_get_contents(ROOT . '/public/' . $page . '.php');
            ok(!str_contains($c, 'tool_print()'), $page . ' still has a separate print button');
        }
    },
    'the skip link and the student filter card are excluded from print' => function () {
        $h = file_get_contents(ROOT . '/src/header.php');
        ok(str_contains($h, 'class="skip-link no-print"'));
        $s = file_get_contents(ROOT . '/public/students/index.php');
        ok(str_contains($s, 'card section-card mb-3 no-print'));
    },
    'print styles let table cards flow across pages' => function () {
        $css = file_get_contents(ROOT . '/public/assets/css/style.css');
        ok(str_contains($css, '.card:has(.table-responsive)'));
    },
    'print styles hide every kind of button, not only .btn' => function () {
        $css = file_get_contents(ROOT . '/public/assets/css/style.css');
        preg_match('/@media print \{\s*\.app-sidebar,(.*?)display: none !important;/s', $css, $m);
        ok(isset($m[1]));
        foreach (['.btn-group', '.tool-pair', '.tool-split', 'button,', '.vf-toolbar'] as $sel) {
            ok(str_contains($m[1], $sel), $sel . ' is not hidden in print');
        }
    },
    'the skip link is hidden until it receives keyboard focus' => function () {
        $css = file_get_contents(ROOT . '/public/assets/css/style.css');
        ok(preg_match('/\.skip-link\s*\{[^}]*left:\s*-9999px/s', $css) === 1);
        ok(str_contains($css, '.skip-link:focus'));
    },
];
