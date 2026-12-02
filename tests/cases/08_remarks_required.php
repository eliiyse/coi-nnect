<?php
return [
    'remarks_problem rejects empty and whitespace-only input' => function () {
        ok(remarks_problem('') !== null);
        ok(remarks_problem("   \t\n") !== null);
        ok(remarks_problem(null) !== null);
    },
    'remarks_problem accepts text and rejects overlong text' => function () {
        eq(null, remarks_problem('Verified against the official receipt.'));
        eq(null, remarks_problem(str_repeat('a', 255)));
        ok(remarks_problem(str_repeat('a', 256)) !== null);
    },
    'finance verification requires remarks on the server and in the form' => function () {
        $c = file_get_contents(ROOT . '/public/finance/verification.php');
        ok(str_contains($c, 'remarks_problem('));
        ok(!str_contains($c, "'Verified.'"));
        ok(preg_match('/id="dmRemarks"[^>]*\brequired\b/', $c) === 1);
    },
    'attendance correction decisions require remarks on the server and in the form' => function () {
        $c = file_get_contents(ROOT . '/public/system/corrections.php');
        ok(str_contains($c, 'remarks_problem('));
        ok(!str_contains($c, "\$remarks ?: null"));
        ok(preg_match('/name="remarks"[^>]*\brequired\b/', $c) === 1);
    },
    'template version decisions require remarks and store them' => function () {
        $c = file_get_contents(ROOT . '/public/compliance/templates.php');
        ok(str_contains($c, 'remarks_problem('));
        ok(str_contains($c, 'decision_remarks=?'));
        ok(preg_match('/name="decision_remarks"[^>]*\brequired\b/', $c) === 1);
        $m = file_get_contents(ROOT . '/database/migrations/002_decision_remarks.sql');
        ok(str_contains($m, 'template_versions') && str_contains($m, 'decision_remarks'));
    },
    'attendance correction requests keep requiring a reason' => function () {
        $c = file_get_contents(ROOT . '/public/attendance/history.php');
        ok(str_contains($c, "\$reason !== ''"));
        ok(str_contains($c, 'A correction reason is required.'));
    },
];
