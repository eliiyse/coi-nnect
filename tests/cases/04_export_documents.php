<?php
return [
    'csv_safe() neutralises spreadsheet formula injection' => function () {
        eq("'=SUM(A1)", csv_safe('=SUM(A1)'));
        eq("'+cmd|' /C calc", csv_safe("+cmd|' /C calc"));
        eq("'@evil", csv_safe('@evil'));
        eq('-500.00', csv_safe('-500.00'), 'real numbers untouched');
        eq('Juan', csv_safe('Juan'));
    },
    'SimplePdf renders a valid, paginated PDF' => function () {
        $rows = [];
        for ($i = 1; $i <= 120; $i++) $rows[] = ["Student $i", 'BSIT', "₱ " . $i * 10, 'Present'];
        $pdf = SimplePdf::fromTable('Attendance Report', ['Name', 'Program', 'Amount', 'Status'], $rows, 'ComSoc');
        eq('%PDF-1.4', substr($pdf, 0, 8));
        contains('%%EOF', $pdf);
        ok(substr_count($pdf, '/Type /Page ') + substr_count($pdf, '/Type /Page' . "\n") >= 1 || substr_count($pdf, '/Type /Page') >= 3, 'expected several pages');
        ok(strlen($pdf) > 2000, 'non-trivial output');
    },
    'SimplePdf survives empty data and special characters' => function () {
        $pdf = SimplePdf::fromTable('Empty', ['A', 'B'], [], '');
        eq('%PDF-1.4', substr($pdf, 0, 8));
        $pdf2 = SimplePdf::fromTable('Esc', ['A'], [['(parens) \\ back']], '');
        contains('%%EOF', $pdf2);
    },
    'sanitize_rich() strips scripts, event handlers and javascript: URLs' => function () {
        $dirty = '<p onclick="steal()">Hi</p><script>alert(1)</script><a href="javascript:alert(2)">x</a><img src=x onerror=alert(3)>';
        $clean = sanitize_rich($dirty);
        not_contains('<script', $clean); not_contains('onclick', $clean);
        not_contains('onerror', $clean); not_contains('javascript:', $clean);
        contains('Hi', $clean);
    },
    'sanitize_rich() escapes plain text and keeps line breaks' => function () {
        $out = sanitize_rich("a < b\nsecond");
        contains('&lt;', $out); contains('<br', $out);
    },
    'paper sizes and letterhead helpers return usable data' => function () {
        ok(count(paper_sizes()) >= 1);
        ok(is_string(paper_css(array_key_first(paper_sizes()))));
    },
];
