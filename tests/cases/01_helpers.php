<?php
return [
    'e() escapes HTML and quotes (XSS)' => function () {
        eq('&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt;', e('<script>alert("x")</script>'));
        eq('it&#039;s', e("it's"));
        eq('', e(null));
    },
    'u() builds URLs under BASE_URL' => function () {
        eq('/students/index.php', u('students/index.php'));
        eq('/login.php', u('/login.php'));
    },
    'money() formats pesos with 2 decimals' => function () { contains('1,234.50', money(1234.5)); },
    'rate() computes percentages and guards divide-by-zero' => function () {
        eq('50%', rate(1, 2));
        eq('&mdash;', rate(5, 0));
    },
    'date formatters handle empty values' => function () {
        eq('Mar 5, 2026', d_fmt('2026-03-05'));
        eq('&mdash;', d_fmt(null));
        eq('2:30 PM', t_fmt('14:30:00'));
    },
    'badge() escapes the label and maps status colours' => function () {
        contains('badge-soft-success', badge('Present'));
        contains('badge-soft-danger', badge('Absent'));
        not_contains('<b>', badge('<b>x</b>'));
    },
    'time_ago() produces friendly text' => function () {
        eq('just now', time_ago(date('Y-m-d H:i:s')));
        eq('5 min ago', time_ago(date('Y-m-d H:i:s', time() - 300)));
        eq('', time_ago(null));
    },
    'flash() queues messages and render_flashes() escapes + clears them' => function () {
        flash('danger', '<img src=x onerror=alert(1)>');
        ob_start(); render_flashes(); $html = ob_get_clean();
        contains('alert-danger', $html);
        not_contains('<img', $html);
        ok(empty($_SESSION['_flash']), 'flash queue must be cleared');
    },
    'pagination() renders nothing for one page and links for many' => function () {
        eq('', pagination(5, 10, 1));
        $html = pagination(95, 10, 3, ['q' => 'ann']);
        contains('q=ann&amp;page=3', str_replace('&page', '&amp;page', $html) ?: $html);
        contains('active', $html);
    },
    'page_offset() never goes negative' => function () {
        $_GET['page'] = '-4'; eq(0, page_offset(10));
        $_GET['page'] = '3';  eq(20, page_offset(10));
        unset($_GET['page']);
    },
];
