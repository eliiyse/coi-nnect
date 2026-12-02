<?php
 $DEFAULT_ROLE_PERMISSIONS = [
    'admin'              => ['*'],
    'compliance_officer' => ['dashboard.view', 'compliance.view', 'compliance.manage', 'reports.compliance'],
    'attendance_officer' => ['dashboard.view', 'attendance.view', 'attendance.sheets', 'reports.attendance',
                             'officer.eventreg', 'officer.attendance', 'attendance.manage'],
    'finance_officer'    => ['dashboard.view', 'finance.view', 'finance.manage', 'finance.fees', 'finance.categories', 'reports.finance'],
    'audit_officer'      => ['dashboard.view', 'finance.view', 'finance.verify', 'finance.fees', 'audit.view',
                             'reports.finance', 'reports.audit'],
    'student'            => ['dashboard.view', 'profile.own', 'attendance.own', 'events.register', 'finance.transparency'],
];

const RBAC_LOCKED_ROLES = ['admin', 'student'];

function rbac_defaults_for(string $name): array {
    return $GLOBALS['DEFAULT_ROLE_PERMISSIONS'][$name] ?? [];
}

function rbac_install(): void {
    $pdo = db();
    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS role_permissions (
            role_id INT UNSIGNED NOT NULL,
            permission VARCHAR(60) NOT NULL,
            PRIMARY KEY (role_id, permission),
            CONSTRAINT role_permissions_ibfk_1 FOREIGN KEY (role_id) REFERENCES roles (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci');
    } catch (Throwable $ex) {
        $pdo->exec('CREATE TABLE IF NOT EXISTS role_permissions (
            role_id INT UNSIGNED NOT NULL,
            permission VARCHAR(60) NOT NULL,
            PRIMARY KEY (role_id, permission)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci');
    }
    if ((int)$pdo->query('SELECT COUNT(*) FROM role_permissions')->fetchColumn() === 0) {
        $ins = $pdo->prepare('INSERT IGNORE INTO role_permissions (role_id, permission) VALUES (?, ?)');
        foreach ($pdo->query('SELECT id, name FROM roles')->fetchAll() as $r) {
            if ($r['name'] === 'admin') {
                continue;
            }
            foreach (rbac_defaults_for($r['name']) as $perm) {
                $ins->execute([(int)$r['id'], $perm]);
            }
        }
    }
}

function rbac_load(): array {
    $sql = 'SELECT r.name, rp.permission FROM roles r LEFT JOIN role_permissions rp ON rp.role_id = r.id';
    try {
        try {
            $data = db()->query($sql)->fetchAll();
        } catch (Throwable $ex) {
            rbac_install();
            $data = db()->query($sql)->fetchAll();
        }
    } catch (Throwable $ex) {
        return $GLOBALS['DEFAULT_ROLE_PERMISSIONS'];
    }
    $map = [];
    foreach ($data as $r) {
        $map[$r['name']] ??= [];
        if ($r['permission'] !== null) {
            $map[$r['name']][] = $r['permission'];
        }
    }
    $map['admin'] = ['*'];
    return $map;
}

 $PERM_DESCRIPTIONS = [
    'dashboard.view'      => 'View the dashboard',
    'students.view'       => 'View the student directory and profiles',
    'students.manage'     => 'Add, edit, archive, import students and print ID cards',
    'compliance.view'     => 'View templates and generated documents',
    'compliance.manage'   => 'Create templates, versions and documents',
    'attendance.view'     => 'View attendance records of all students (no corrections)',
    'attendance.manage'   => 'Record and correct attendance, manage events',
    'attendance.sheets'   => 'View and print attendance sheets',
    'attendance.own'      => 'View own attendance history',
    'officer.eventreg'    => 'Register students for assigned events only',
    'officer.attendance'  => 'Record attendance at assigned events only',
    'events.manage'       => 'Create and manage events',
    'events.register'     => 'Register for events',
    'finance.view'        => 'View financial records and reports',
    'finance.manage'      => 'Create and edit financial transactions and receipts',
    'finance.fees'        => 'Accept organization fee payments from students (ID tap station)',
    'finance.categories'  => 'Manage financial categories',
    'finance.verify'      => 'Verify or reject financial transactions',
    'finance.transparency'=> 'View financial reports published by the organization for transparency',
    'audit.view'          => 'View audit dashboard and activity logs',
    'reports.attendance'  => 'View and export attendance reports',
    'reports.finance'     => 'View and export financial reports',
    'reports.compliance'  => 'View and export compliance reports',
    'reports.audit'       => 'View and export audit reports',
    'profile.own'         => 'View own student profile and ID card',
    'system.manage'       => 'Manage users, roles, settings, backups and security questions',
];

 $PERM_GROUPS = [
    'General'              => ['dashboard.view'],
    'Students'             => ['students.view', 'students.manage'],
    'Compliance'           => ['compliance.view', 'compliance.manage'],
    'Attendance & events'  => ['events.manage', 'attendance.view', 'attendance.manage', 'attendance.sheets', 'officer.eventreg', 'officer.attendance'],
    'Finance'              => ['finance.view', 'finance.manage', 'finance.fees', 'finance.categories', 'finance.verify'],
    'Audit'                => ['audit.view'],
    'Reports'              => ['reports.attendance', 'reports.finance', 'reports.compliance', 'reports.audit'],
    'Student self-service' => ['profile.own', 'attendance.own', 'events.register', 'finance.transparency'],
    'System'               => ['system.manage'],
];

 $ROLE_PERMISSIONS = rbac_load();

 $SIDEBAR = [
    ['type' => 'item',  'label' => 'Dashboard',            'icon' => 'bi-speedometer2',     'url' => 'dashboard.php',                    'perm' => 'dashboard.view'],
    ['type' => 'item',  'label' => 'Messages',             'icon' => 'bi-chat-dots',        'url' => 'messages/index.php'],
    ['type' => 'header','label' => 'Students'],
    ['type' => 'item',  'label' => 'Student Directory',    'icon' => 'bi-mortarboard',      'url' => 'students/index.php',               'perm' => 'students.view'],
    ['type' => 'item',  'label' => 'Import Masterlist',    'icon' => 'bi-upload',           'url' => 'students/index.php?import=1',      'perm' => 'students.manage'],
    ['type' => 'item',  'label' => 'ID Cards',             'icon' => 'bi-person-badge',     'url' => 'students/id_cards.php',            'perm' => 'students.manage'],
    ['type' => 'item',  'label' => 'My Profile',           'icon' => 'bi-person-circle',    'url' => 'students/view.php?id={SID}',       'perm' => 'profile.own'],
    ['type' => 'item',  'label' => 'My ID Card',           'icon' => 'bi-person-badge',     'url' => 'students/id_cards.php?id={SID}',   'perm' => 'profile.own'],
    ['type' => 'header','label' => 'Compliance'],
    ['type' => 'item',  'label' => 'Templates',            'icon' => 'bi-file-earmark-text','url' => 'compliance/templates.php',         'perm' => 'compliance.view'],
    ['type' => 'item',  'label' => 'Create Document',      'icon' => 'bi-pencil-square',    'url' => 'compliance/create_document.php',   'perm' => 'compliance.manage'],
    ['type' => 'item',  'label' => 'Generated Documents',  'icon' => 'bi-file-earmark-word','url' => 'compliance/generated.php',         'perm' => 'compliance.view'],
    ['type' => 'header','label' => 'Attendance'],
    ['type' => 'item',  'label' => 'Events',               'icon' => 'bi-calendar-event',   'url' => 'attendance/events.php',            'perm' => 'events.manage'],
    ['type' => 'item',  'label' => 'Browse Events',        'icon' => 'bi-calendar3',        'url' => 'attendance/browse.php',            'perm' => 'attendance.own'],
    ['type' => 'item',  'label' => 'Event Registration',   'icon' => 'bi-person-check',     'url' => 'attendance/register.php',          'perm' => 'events.register'],
    ['type' => 'item',  'label' => 'Record Attendance',    'icon' => 'bi-upc-scan',         'url' => 'attendance/scan.php',              'perm' => 'officer.attendance'],
    ['type' => 'item',  'label' => 'Record Attendance',    'icon' => 'bi-upc-scan',         'url' => 'attendance/scan.php',              'perm' => 'attendance.manage'],
    ['type' => 'item',  'label' => 'Attendance Sheets',    'icon' => 'bi-printer',          'url' => 'attendance/sheet.php',             'perm' => 'attendance.manage'],
    ['type' => 'item',  'label' => 'Attendance History',   'icon' => 'bi-clock-history',    'url' => 'attendance/history.php',           'perm' => 'attendance.own'],
    ['type' => 'item',  'label' => 'Attendance History',   'icon' => 'bi-clock-history',    'url' => 'attendance/history.php',           'perm' => 'attendance.view'],
    ['type' => 'header','label' => 'Finance'],
    ['type' => 'item',  'label' => 'Our Finances',         'icon' => 'bi-bank',             'url' => 'finance/our_finances.php',         'perm' => 'finance.transparency'],
    ['type' => 'item',  'label' => 'Financial Dashboard',  'icon' => 'bi-bank',             'url' => 'finance/index.php',                'perm' => 'finance.view'],
    ['type' => 'item',  'label' => 'Transactions',         'icon' => 'bi-arrow-left-right', 'url' => 'finance/transactions.php',         'perm' => 'finance.view'],
    ['type' => 'item',  'label' => 'Org Fee Payments',     'icon' => 'bi-cash-coin',        'url' => 'finance/fees.php',                 'perm' => 'finance.view'],
    ['type' => 'item',  'label' => 'Budgets',              'icon' => 'bi-piggy-bank',      'url' => 'finance/budgets.php',              'perm' => 'finance.view'],
    ['type' => 'item',  'label' => 'Categories',           'icon' => 'bi-tags',             'url' => 'finance/categories.php',           'perm' => 'finance.categories'],
    ['type' => 'item',  'label' => 'Receipts',             'icon' => 'bi-receipt',          'url' => 'finance/receipts.php',             'perm' => 'finance.view'],
    ['type' => 'item',  'label' => 'Financial Verification','icon' => 'bi-patch-check',     'url' => 'finance/verification.php',         'perm' => 'finance.verify'],
    ['type' => 'header','label' => 'Audit'],
    ['type' => 'item',  'label' => 'Audit Dashboard',      'icon' => 'bi-shield-check',     'url' => 'audit/index.php',                  'perm' => 'audit.view'],
    ['type' => 'item',  'label' => 'Activity Logs',        'icon' => 'bi-journal-text',     'url' => 'audit/logs.php',                   'perm' => 'audit.view'],
    ['type' => 'item',  'label' => 'Audit Reports',        'icon' => 'bi-clipboard2-check', 'url' => 'audit/reports.php',                'perm' => 'reports.audit'],
    ['type' => 'header','label' => 'Reports'],
    ['type' => 'item',  'label' => 'Attendance Reports',   'icon' => 'bi-clipboard-data',   'url' => 'attendance/reports.php',           'perm' => 'reports.attendance'],
    ['type' => 'item',  'label' => 'Financial Reports',    'icon' => 'bi-file-earmark-bar-graph', 'url' => 'finance/reports.php',       'perm' => 'reports.finance'],
    ['type' => 'item',  'label' => 'Compliance Reports',   'icon' => 'bi-file-earmark-check','url' => 'compliance/reports.php',           'perm' => 'reports.compliance'],
    ['type' => 'header','label' => 'System'],
    ['type' => 'item',  'label' => 'Users',                'icon' => 'bi-people',           'url' => 'users/index.php',                  'perm' => 'system.manage'],
    ['type' => 'item',  'label' => 'Security Questions',   'icon' => 'bi-patch-question',   'url' => 'users/security.php',               'perm' => 'system.manage'],
    ['type' => 'item',  'label' => 'Officer Access',       'icon' => 'bi-person-lock',      'url' => 'system/officer_access.php',        'perm' => 'system.manage'],
    ['type' => 'item',  'label' => 'Correction Approvals', 'icon' => 'bi-pencil-square',    'url' => 'system/corrections.php',           'perm' => 'system.manage'],
    ['type' => 'item',  'label' => 'Semester Rollover',    'icon' => 'bi-arrow-repeat',     'url' => 'system/rollover.php',              'perm' => 'system.manage'],
    ['type' => 'item',  'label' => 'Transparency',         'icon' => 'bi-eye',              'url' => 'system/transparency.php',          'perm' => 'system.manage'],
        ['type' => 'item',  'label' => 'Announcements',        'icon' => 'bi-megaphone',       'url' => 'compliance/announcements.php',     'perm' => 'system.manage'],
    ['type' => 'item',  'label' => 'Roles & Permissions',  'icon' => 'bi-shield-lock',      'url' => 'system/roles.php',                 'perm' => 'system.manage'],
    ['type' => 'item',  'label' => 'Backup',               'icon' => 'bi-database-down',    'url' => 'system/backup.php',                'perm' => 'system.manage'],
    ['type' => 'item',  'label' => 'Settings',             'icon' => 'bi-gear',             'url' => 'system/settings.php',              'perm' => 'system.manage'],
];