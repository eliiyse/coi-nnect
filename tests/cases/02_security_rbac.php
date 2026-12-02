<?php
return [
    'csrf token is stable per session and 32 hex chars' => function () {
        $t = csrf_token();
        eq($t, csrf_token());
        ok(preg_match('/^[a-f0-9]{32}$/', $t) === 1, 'token format');
        contains($t, csrf_field());
    },
    'verify_csrf() accepts the valid token' => function () {
        $_POST['_token'] = csrf_token();
        verify_csrf();           // would exit() on failure
        ok(true);
        $_POST = [];
    },
    'admin wildcard grants every permission' => function () {
        login_as('admin');
        ok(can('finance.manage') && can('system.manage') && can('anything.at.all'));
    },
    'student role is limited to self-service permissions' => function () {
        login_as('student', 6);
        ok(can('dashboard.view') && can('attendance.own') && can('events.register'));
        ok(!can('finance.manage') && !can('system.manage') && !can('students.manage'));
    },
    'finance officer cannot verify own transactions (separation of duties)' => function () {
        login_as('finance_officer', 4);
        ok(can('finance.manage'));
        ok(!can('finance.verify'));
    },
    'audit officer can verify but not manage finances' => function () {
        login_as('audit_officer', 5);
        ok(can('finance.verify') && can('audit.view'));
        ok(!can('finance.manage'));
    },
    'compliance officer is blocked from finance and attendance' => function () {
        login_as('compliance_officer', 2);
        ok(can('compliance.manage'));
        ok(!can('finance.view') && !can('attendance.manage'));
    },
    'unknown / logged-out role has no permissions' => function () {
        login_as('nobody');
        ok(!can('dashboard.view'));
        $_SESSION = [];
        ok(!can('dashboard.view'));
    },
    'officer.* permissions require per-event grants' => function () {
        login_as('attendance_officer', 30);            // no grant row for user 30
        ok(!can('officer.attendance'), 'no grant yet');
        login_as('attendance_officer', 31);            // grant row for event 9 only
        db()->exec("INSERT INTO officer_event_access (user_id, event_id, reg_access, att_access) VALUES (31, 9, 0, 1)");
        ok(can('officer.attendance'), 'granted');
        // A limited role (no attendance.manage): access is decided purely by the per-event grant.
        $GLOBALS['ROLE_PERMISSIONS']['limited_officer'] = ['officer.attendance'];
        $_SESSION['role'] = 'limited_officer';
        ok(can_access_event(9, 'att'), 'granted event');
        ok(!can_access_event(10, 'att'), 'ungranted event must be denied');
    },
    'every default permission referenced by a role is documented' => function () {
        foreach ($GLOBALS['DEFAULT_ROLE_PERMISSIONS'] as $role => $perms) {
            foreach ($perms as $p) {
                if ($p === '*') continue;
                ok(isset($GLOBALS['PERM_DESCRIPTIONS'][$p]), "permission '$p' of $role has no description");
            }
        }
    },
    'user helpers build safe display values' => function () {
        eq('Ana Cruz', full_name(['first_name' => 'Ana', 'last_name' => 'Cruz', 'username' => 'a']));
        eq('AC', user_initials(['first_name' => 'Ana', 'last_name' => 'Cruz']));
        eq('Unknown', full_name(null));
        eq('', user_avatar_url(['profile_photo' => '../../etc/passwd']), 'path traversal in avatar name');
    },
];
