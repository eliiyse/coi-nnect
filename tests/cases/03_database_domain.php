<?php
return [
    'prepared-statement helpers: rows/row/scalar' => function () {
        db()->exec("INSERT INTO system_settings (setting_key, setting_value) VALUES ('t1','v1')");
        eq('v1', scalar('SELECT setting_value FROM system_settings WHERE setting_key = ?', ['t1']));
        eq('t1', row('SELECT * FROM system_settings WHERE setting_key = ?', ['t1'])['setting_key']);
        eq(null, row('SELECT * FROM system_settings WHERE setting_key = ?', ['nope']));
    },
    'SQL-injection payload is treated as data, not code' => function () {
        $evil = "x' OR '1'='1";
        eq(null, row('SELECT * FROM system_settings WHERE setting_key = ?', [$evil]));
        eq(1, (int)scalar('SELECT COUNT(*) FROM system_settings WHERE setting_key = ?', ['t1']));
    },
    'is_taken() only accepts whitelisted table/column pairs' => function () {
        $threw = false;
        try { is_taken('users', 'password', 'x'); } catch (InvalidArgumentException $e) { $threw = true; }
        ok($threw, 'arbitrary table must be rejected');
        db()->exec("INSERT INTO financial_transactions (reference_number, transaction_type, amount, status) VALUES ('REF-1','Income',10,'Verified')");
        ok(is_taken('financial_transactions', 'reference_number', 'REF-1'));
        ok(!is_taken('financial_transactions', 'reference_number', 'REF-2'));
        ok(!is_taken('financial_transactions', 'reference_number', '   '));
    },
    'unique_code() skips codes that already exist' => function () {
        $a = unique_code('financial_transactions', 'reference_number', 'FEE-');
        db()->prepare("INSERT INTO financial_transactions (reference_number, transaction_type, amount, status) VALUES (?,?,?,?)")->execute([$a, 'Income', 1, 'Verified']);
        $b = unique_code('financial_transactions', 'reference_number', 'FEE-');
        ok($a !== $b, 'second code must differ');
    },
    'settings(): setting() returns stored value or default' => function () {
        eq('v1', setting('t1'));
        eq('dflt', setting('missing', 'dflt'));
    },
    'current_ay()/current_semester() prefer configured values' => function () {
        ok(preg_match('/^\d{4}-\d{4}$/', current_ay()) === 1);
        ok(in_array(current_semester(), ['1st Semester', '2nd Semester'], true));
    },
    'finance_totals() counts only Verified rows and computes net' => function () {
        db()->exec("DELETE FROM financial_transactions");
        db()->exec("INSERT INTO financial_transactions (reference_number, transaction_date, transaction_type, amount, status) VALUES
            ('A','2026-09-01','Income',500,'Verified'),
            ('B','2026-09-02','Expense',120,'Verified'),
            ('C','2026-09-03','Income',999,'Pending'),
            ('D','2026-10-01','Income',100,'Verified')");
        $t = finance_totals();
        eq(600.0, (float)$t['income']); eq(120.0, (float)$t['expense']); eq(480.0, (float)$t['net']);
        $sept = finance_totals('2026-09-01', '2026-09-30');
        eq(500.0, (float)$sept['income']);
    },
    'log_activity() writes an audit row with user, role and IP' => function () {
        login_as('admin', 1); $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        log_activity('Test action', 'Tests', 7, 'hello');
        $r = row("SELECT * FROM activity_logs WHERE action = 'Test action'");
        eq('admin', $r['role']); eq('Tests', $r['module']); eq('203.0.113.9', $r['ip_address']);
    },
    'notifications are targeted by user or role and counted as unread' => function () {
        login_as('finance_officer', 4);
        notify('finance_officer', null, 'For finance', 'msg');
        notify(null, 4, 'For me', 'msg');
        notify('student', null, 'Not for me', 'msg');
        $titles = array_column(my_notifications(), 'title');
        ok(in_array('For finance', $titles, true) && in_array('For me', $titles, true));
        ok(!in_array('Not for me', $titles, true), 'role targeting leaked');
        eq(2, my_unread_count());
    },
];
