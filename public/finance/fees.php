<?php
require_once __DIR__ . '/../../src/auth.php';
require_permission('finance.view');

function fee_semester($value): string
{
    return in_array($value, ['1st Semester', '2nd Semester'], true) ? $value : current_semester();
}

function fee_respond(bool $ok, string $message, array $extra = []): void
{
    header('Content-Type: application/json');
    echo json_encode(array_merge(['ok' => $ok, 'message' => $message], $extra));
    exit;
}

function fee_unpaid_students(string $ay, string $sem): array
{
    return rows("SELECT s.id, s.student_id, s.first_name, s.last_name, s.program, s.year_level, s.section, s.contact_number, s.email
                 FROM students s
                 WHERE s.status='Active'
                   AND NOT EXISTS (SELECT 1 FROM org_fee_payments f WHERE f.student_id=s.id AND f.academic_year=? AND f.semester=? AND f.status='Paid')
                 ORDER BY s.program, s.year_level, s.last_name", [$ay, $sem]);
}

function fee_create_transaction(array $stu, string $ay, string $sem, float $amount, string $date, string $note): ?array
{
    $catId = (int)scalar("SELECT id FROM financial_categories WHERE name='Organization Fee' AND type='Income'");
    if (!$catId) {
        return null;
    }
    $ref = unique_code('financial_transactions', 'reference_number', 'FEE-');
    $description = 'Organization fee — ' . $stu['student_id'] . ' ' . $stu['first_name'] . ' ' . $stu['last_name'] . ' (' . $sem . ', AY ' . $ay . ')';
    db()->prepare("INSERT INTO financial_transactions (reference_number, transaction_date, semester, transaction_type, category_id, description, amount, payment_method, payee_source, status, created_by) VALUES (?,?,?,'Income',?,?,?,'Cash',?,'Submitted',?)")
        ->execute([$ref, $date, $sem, $catId, $description, $amount, $stu['student_id'], $_SESSION['user_id']]);
    $id = (int)db()->lastInsertId();
    db()->prepare("INSERT INTO financial_verifications (transaction_id, action, user_id, remarks) VALUES (?,'Submitted',?,?)")
        ->execute([$id, $_SESSION['user_id'], $note]);
    log_activity('Added financial transaction', 'Finance', $id, $ref . ' — org fee ' . $stu['student_id']);
    return ['id' => $id, 'ref' => $ref];
}

function fee_record_payment(array $stu, string $ay, string $sem, float $amount, string $date, ?string $remarks, ?int $txnId): void
{
    $existing = row('SELECT id FROM org_fee_payments WHERE student_id=? AND academic_year=? AND semester=?', [$stu['id'], $ay, $sem]);
    if ($existing) {
        db()->prepare("UPDATE org_fee_payments SET status='Paid', amount=?, date_paid=?, remarks=?, recorded_by=?, transaction_id=COALESCE(?, transaction_id) WHERE id=?")
            ->execute([$amount, $date, $remarks, $_SESSION['user_id'], $txnId, $existing['id']]);
        return;
    }
    db()->prepare("INSERT INTO org_fee_payments (student_id, academic_year, semester, amount, status, transaction_id, date_paid, recorded_by, remarks) VALUES (?,?,?,?,'Paid',?,?,?,?)")
        ->execute([$stu['id'], $ay, $sem, $amount, $txnId, $date, $_SESSION['user_id'], $remarks]);
}

$canManage = can('finance.fees');
$fee = (float)setting('org_fee_amount', '200');

$ayList = array_column(rows('SELECT DISTINCT academic_year FROM org_fee_payments ORDER BY academic_year DESC'), 'academic_year');
$ay = trim($_GET['ay'] ?? '') ?: current_ay();
if (!in_array($ay, $ayList, true)) {
    $ayList[] = $ay;
    rsort($ayList);
}
$sem = fee_semester($_GET['sem'] ?? '');
$program = $_GET['program'] ?? '';
$q = trim($_GET['search'] ?? '');
$status = in_array($_GET['status'] ?? '', ['paid', 'pending'], true) ? $_GET['status'] : '';
$views = $canManage ? ['overview', 'collect', 'students', 'followup', 'history'] : ['overview', 'students', 'history'];
$view = in_array($_GET['view'] ?? '', $views, true) ? $_GET['view'] : ($canManage ? 'collect' : 'overview');
$back = http_build_query(array_filter(['ay' => $ay, 'sem' => $sem, 'program' => $program, 'search' => $q, 'status' => $status, 'view' => $view]));
$link = fn(array $over = []) => u('finance/fees.php?' . http_build_query(array_filter(array_merge(['ay' => $ay, 'sem' => $sem, 'program' => $program, 'search' => $q, 'status' => $status, 'view' => $view], $over), fn($v) => $v !== '' && $v !== null)));

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['ajax_lookup']) || isset($_POST['ajax_pay']))) {
    verify_csrf();
    if (!$canManage) {
        fee_respond(false, 'You do not have permission to accept payments.');
    }
    $scan = trim($_POST['scan_id'] ?? '');
    $lAy = trim($_POST['ay'] ?? '') ?: current_ay();
    $lSem = fee_semester($_POST['sem'] ?? '');
    if ($scan === '') {
        fee_respond(false, 'Scan or type a Student ID first.');
    }
    $stu = row("SELECT * FROM students WHERE student_id = ? AND status = 'Active'", [$scan]);
    if (!$stu) {
        fee_respond(false, 'No active student found for ID "' . $scan . '".');
    }
    $fullName = $stu['first_name'] . ' ' . $stu['last_name'];
    $pay = row('SELECT * FROM org_fee_payments WHERE student_id=? AND academic_year=? AND semester=?', [$stu['id'], $lAy, $lSem]);
    $isPaid = $pay && $pay['status'] === 'Paid';

    if (isset($_POST['ajax_lookup'])) {
        $paidSemesters = (int)scalar("SELECT COUNT(*) FROM org_fee_payments WHERE student_id=? AND status='Paid'", [$stu['id']]);
        $totalPaid = (float)scalar("SELECT COALESCE(SUM(amount),0) FROM org_fee_payments WHERE student_id=? AND status='Paid'", [$stu['id']]);
        $middle = $stu['middle_name'] ? ' ' . mb_substr($stu['middle_name'], 0, 1) . '.' : '';
        fee_respond(true, $fullName, [
            'sid' => $stu['student_id'],
            'name' => $stu['first_name'] . $middle . ' ' . $stu['last_name'],
            'program' => $stu['program'] . ' ' . (int)$stu['year_level'] . '-' . $stu['section'],
            'position' => $stu['org_position'],
            'status' => $isPaid ? 'Paid' : 'Pending',
            'amount' => $isPaid ? number_format((float)$pay['amount'], 2) : null,
            'date_paid' => $isPaid ? date('M j, Y', strtotime($pay['date_paid'])) : null,
            'remarks' => $isPaid ? $pay['remarks'] : null,
            'due' => $fee,
            'ay' => $lAy,
            'sem' => $lSem,
            'paid_semesters' => $paidSemesters,
            'total_paid' => number_format($totalPaid, 2),
        ]);
    }

    if ($isPaid) {
        fee_respond(false, $fullName . ' already paid this semester on ' . date('M j, Y', strtotime($pay['date_paid'])) . '.');
    }
    $amount = (float)($_POST['amount'] ?? $fee);
    if ($amount <= 0) {
        fee_respond(false, 'Enter an amount greater than zero.');
    }
    $remarks = trim($_POST['remarks'] ?? '') ?: 'Accepted at the ID tap station';
    $today = date('Y-m-d');
    $txn = !empty($_POST['create_txn'])
        ? fee_create_transaction($stu, $lAy, $lSem, $amount, $today, 'Auto-created from org fee ID tap.')
        : null;
    fee_record_payment($stu, $lAy, $lSem, $amount, $today, $remarks, $txn['id'] ?? null);
    log_activity('Recorded org fee payment', 'Finance', (int)$stu['id'], $stu['student_id'] . ' — ' . $lSem . ' AY ' . $lAy . ' (PHP ' . number_format($amount, 2) . ', ID tap)');

    $stuUser = row("SELECT id FROM users WHERE student_id = ? AND status = 'Active'", [$stu['id']]);
    if ($stuUser) {
        notify(null, (int)$stuUser['id'], 'Organization fee accepted',
            $lSem . ', AY ' . $lAy . ' — ₱' . number_format($amount, 2) . ' received. Thank you!',
            'bi-cash-coin', 'students/view.php?id=' . (int)$stu['id']);
    }
    fee_respond(true, 'Payment accepted for ' . $fullName . '.', [
        'sid' => $stu['student_id'],
        'name' => $fullName,
        'amount' => number_format($amount, 2),
        'sem' => $lSem,
        'ay' => $lAy,
        'txn' => $txn['ref'] ?? null,
        'date' => date('M j, Y'),
        'time' => date('g:i A'),
    ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'pay' && $canManage) {
        $sid = (int)($_POST['student_id'] ?? 0);
        $stu = row("SELECT * FROM students WHERE id=? AND status='Active'", [$sid]);
        $pAy = trim($_POST['academic_year'] ?? '');
        $pSem = fee_semester($_POST['semester'] ?? '');
        $amount = (float)($_POST['amount'] ?? 0);
        $date = ($_POST['date_paid'] ?? '') ?: date('Y-m-d');
        $remarks = trim($_POST['remarks'] ?? '') ?: null;

        if (!$stu || $pAy === '') {
            flash('danger', 'Please select a valid student, semester and academic year.');
        } elseif ($amount <= 0) {
            flash('danger', 'Enter an amount greater than zero.');
        } elseif (scalar("SELECT COUNT(*) FROM org_fee_payments WHERE student_id=? AND academic_year=? AND semester=? AND status='Paid'", [$sid, $pAy, $pSem])) {
            flash('warning', e($stu['first_name'] . ' ' . $stu['last_name']) . ' already paid for ' . e($pSem) . ', AY ' . e($pAy) . '.');
        } else {
            $txn = !empty($_POST['create_txn'])
                ? fee_create_transaction($stu, $pAy, $pSem, $amount, $date, 'Auto-created from org fee payment.')
                : null;
            fee_record_payment($stu, $pAy, $pSem, $amount, $date, $remarks, $txn['id'] ?? null);
            log_activity('Recorded org fee payment', 'Finance', $sid, $stu['student_id'] . ' — ' . $pSem . ' AY ' . $pAy . ' (PHP ' . number_format($amount, 2) . ')');
            flash('success', 'Organization fee payment recorded for ' . e($stu['first_name'] . ' ' . $stu['last_name']) . '.');
        }
    }

    if ($action === 'bulk_notify_fees' && $canManage) {
        $nAy = trim($_POST['ay'] ?? '') ?: current_ay();
        $nSem = fee_semester($_POST['sem'] ?? '');
        $sent = 0;
        $noAccount = [];
        $failed = [];
        foreach (fee_unpaid_students($nAy, $nSem) as $s) {
            $stuUser = row("SELECT id FROM users WHERE student_id = ? AND status = 'Active'", [$s['id']]);
            if (!$stuUser) {
                $noAccount[] = $s['student_id'] . ' (' . $s['first_name'] . ' ' . $s['last_name'] . ')';
                continue;
            }
            try {
                db()->prepare('INSERT INTO notifications (target_role, target_user, title, message, icon, link_url) VALUES (NULL,?,?,?,?,?)')
                    ->execute([
                        (int)$stuUser['id'],
                        'Organization fee reminder',
                        $nSem . ', AY ' . $nAy . ' — your organization fee of ₱' . number_format($fee, 2) . ' is still pending. Please pay the Treasurer or the Finance Officer.',
                        'bi-cash-coin',
                        'students/view.php?id=' . (int)$s['id'],
                    ]);
                $sent++;
            } catch (Throwable $ex) {
                $failed[] = $s['student_id'] . ': ' . mb_substr($ex->getMessage(), 0, 120);
            }
        }
        log_activity('Sent fee reminders', 'Finance', 0, $sent . ' created, ' . count($failed) . ' failed, ' . count($noAccount) . ' no account (' . $nSem . ', AY ' . $nAy . ')');
        if ($failed) {
            flash('danger', 'Reminders created for ' . $sent . ' student(s), but ' . count($failed) . ' failed. First error: ' . e($failed[0]));
        } else {
            $message = 'Reminders sent to ' . $sent . ' student(s)';
            if ($noAccount) {
                $message .= ' — no active account for: ' . implode(', ', array_slice($noAccount, 0, 8)) . (count($noAccount) > 8 ? '…' : '');
            } else {
                $message .= '.';
            }
            flash('success', $message);
        }
    }

    if ($action === 'undo' && $canManage) {
        $record = row('SELECT f.id, f.semester, f.academic_year, f.student_id, s.student_id sidno FROM org_fee_payments f JOIN students s ON s.id=f.student_id WHERE f.id=?', [(int)($_POST['fee_id'] ?? 0)]);
        if ($record) {
            db()->prepare('DELETE FROM org_fee_payments WHERE id=?')->execute([$record['id']]);
            log_activity('Removed org fee record', 'Finance', (int)$record['student_id'], $record['sidno'] . ' — ' . $record['semester'] . ' AY ' . $record['academic_year']);
            flash('success', 'Record removed — student is back to Pending.');
        }
    }

    redirect(u('finance/fees.php' . ($back ? '?' . $back : '')));
}

$w = ["s.status='Active'"];
$p = [];
if ($program) {
    $w[] = 's.program=?';
    $p[] = $program;
}
if ($q !== '') {
    $like = "%$q%";
    $w[] = '(s.student_id LIKE ? OR s.first_name LIKE ? OR s.last_name LIKE ?)';
    array_push($p, $like, $like, $like);
}
$where = 'WHERE ' . implode(' AND ', $w);

if (($_GET['export'] ?? '') === 'followup_csv') {
    $data = array_map(
        fn($s) => [$s['student_id'], $s['last_name'] . ', ' . $s['first_name'], $s['program'], $s['year_level'], $s['section'], $s['contact_number'] ?: '', $s['email'] ?: ''],
        fee_unpaid_students($ay, $sem)
    );
    export_csv('fee_followup_' . preg_replace('/[^A-Za-z0-9]/', '', $ay . $sem) . '.csv',
        ['Student ID', 'Student', 'Program', 'Year', 'Section', 'Contact Number', 'Email'], $data);
}

$allRows = rows("SELECT s.id, s.student_id, s.first_name, s.last_name, s.program, s.year_level, s.section,
                        f.id fee_id, f.status fee_status, f.amount fee_amount, f.date_paid, f.remarks
                 FROM students s
                 LEFT JOIN org_fee_payments f ON f.student_id=s.id AND f.academic_year=? AND f.semester=?
                 $where ORDER BY s.last_name, s.first_name", [$ay, $sem, ...$p]);

if (($_GET['export'] ?? '') === 'csv') {
    $data = array_map(function ($r) {
        $paid = $r['fee_status'] === 'Paid';
        return [$r['student_id'], $r['last_name'] . ', ' . $r['first_name'], $r['program'], $r['year_level'], $r['section'],
                $paid ? 'Paid' : 'Pending', $paid ? $r['fee_amount'] : '', $paid ? $r['date_paid'] : '', $paid ? ($r['remarks'] ?: '') : ''];
    }, $allRows);
    export_csv('org_fee_payments_' . preg_replace('/[^A-Za-z0-9]/', '', $ay . $sem) . '.csv',
        ['Student ID', 'Student', 'Program', 'Year', 'Section', 'Status', 'Amount', 'Date Paid', 'Remarks'], $data);
}

$studentCount = count($allRows);
$paidCount = 0;
$paidTotal = 0.0;
foreach ($allRows as $r) {
    if ($r['fee_status'] === 'Paid') {
        $paidCount++;
        $paidTotal += (float)$r['fee_amount'];
    }
}
$pendingCount = $studentCount - $paidCount;
$expected = $studentCount * $fee;
$collectRate = $expected > 0 ? round($paidTotal / $expected * 100, 1) : 0;

$todayCount = (int)scalar("SELECT COUNT(*) FROM org_fee_payments WHERE date_paid=CURDATE() AND status='Paid'");
$todayTotal = (float)scalar("SELECT COALESCE(SUM(amount),0) FROM org_fee_payments WHERE date_paid=CURDATE() AND status='Paid'");

$per = 20;
$shown = $status === '' ? $allRows : array_values(array_filter($allRows, fn($r) => ($r['fee_status'] === 'Paid') === ($status === 'paid')));
$total = count($shown);
$list = array_slice($shown, page_offset($per), $per);
$programs = array_column(rows("SELECT DISTINCT program FROM students WHERE program IS NOT NULL AND program <> '' ORDER BY program"), 'program');
$history = rows("SELECT f.*, s.student_id sidno, s.first_name, s.last_name, u.username recBy, t.reference_number
                 FROM org_fee_payments f
                 JOIN students s ON s.id=f.student_id
                 LEFT JOIN users u ON u.id=f.recorded_by
                 LEFT JOIN financial_transactions t ON t.id=f.transaction_id
                 WHERE f.academic_year=? AND f.status='Paid'
                 ORDER BY f.date_paid DESC, f.id DESC LIMIT 50", [$ay]);

if ($canManage) {
    $unpaidList = fee_unpaid_students($ay, $sem);
    $unpaidTotal = count($unpaidList) * $fee;
}

$page_title = 'Org Fee Payments';
require_once __DIR__ . '/../../src/header.php';
?>

<style>
.fx { --fx-navy: #0B1F3A; --fx-orange: #F5821F; --fx-line: #e4e8ee; --fx-soft: #f6f8fb; --fx-muted: #6b7686; --fx-radius: 16px; --fx-shadow: 0 1px 2px rgba(11, 31, 58, .04), 0 8px 24px rgba(11, 31, 58, .06); }
.fx-bar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .75rem; margin-bottom: 1rem; }
.fx-bar-info, .fx-bar-actions { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; }
.fx-chip { display: inline-flex; align-items: center; gap: .4rem; padding: .4rem .8rem; border-radius: 999px; background: #fff; border: 1px solid var(--fx-line); font-size: .8rem; font-weight: 600; color: var(--fx-navy); }
.fx-chip .bi { color: var(--fx-orange); }
.fx-chip-accent { background: rgba(245, 130, 31, .1); border-color: rgba(245, 130, 31, .3); }
.fx-card { background: #fff; border: 1px solid var(--fx-line); border-radius: var(--fx-radius); box-shadow: var(--fx-shadow); overflow: hidden; }
.fx-card-head { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem; padding: 1rem 1.25rem; border-bottom: 1px solid var(--fx-line); }
.fx-card-icon { display: inline-flex; align-items: center; justify-content: center; width: 40px; height: 40px; border-radius: 12px; background: rgba(245, 130, 31, .12); color: var(--fx-orange); font-size: 1.15rem; flex: none; }
.fx-card-title { margin: 0; font-size: .98rem; font-weight: 700; color: var(--fx-navy); line-height: 1.2; }
.fx-card-sub { margin: 2px 0 0; font-size: .78rem; color: var(--fx-muted); }
.fx-card-body { padding: 1.25rem; }
.fx-ready { display: inline-flex; align-items: center; gap: .4rem; margin-left: auto; font-size: .75rem; font-weight: 600; color: #1a7f4b; }
.fx-ready::before { content: ""; width: 8px; height: 8px; border-radius: 50%; background: #22b573; box-shadow: 0 0 0 4px rgba(34, 181, 115, .18); }
.fx-kpi { display: flex; align-items: flex-start; gap: .9rem; height: 100%; padding: 1.1rem 1.2rem; background: #fff; border: 1px solid var(--fx-line); border-radius: var(--fx-radius); box-shadow: var(--fx-shadow); }
.fx-kpi-icon { display: inline-flex; align-items: center; justify-content: center; width: 44px; height: 44px; border-radius: 12px; font-size: 1.2rem; flex: none; }
.fx-kpi-icon.tone-navy { background: rgba(11, 31, 58, .08); color: var(--fx-navy); }
.fx-kpi-icon.tone-orange { background: rgba(245, 130, 31, .14); color: var(--fx-orange); }
.fx-kpi-icon.tone-green { background: rgba(34, 181, 115, .14); color: #1a7f4b; }
.fx-kpi-icon.tone-amber { background: rgba(255, 193, 7, .2); color: #a37700; }
.fx-kpi-body { min-width: 0; flex: 1; }
.fx-kpi-label { font-size: .7rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--fx-muted); }
.fx-kpi-value { font-size: 1.55rem; font-weight: 800; line-height: 1.15; color: var(--fx-navy); margin: .15rem 0; font-variant-numeric: tabular-nums; }
.fx-kpi-sub { font-size: .76rem; color: var(--fx-muted); }
.fx-meter { height: 8px; border-radius: 999px; background: #e9edf3; overflow: hidden; margin: .45rem 0 .35rem; }
.fx-meter > div { height: 100%; border-radius: inherit; background: linear-gradient(90deg, var(--fx-orange), #ffa94d); transition: width .6s ease; }
.fx-label { display: block; margin-bottom: .3rem; font-size: .68rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--fx-muted); }
.fx-scan-wrap { position: relative; }
.fx-scan-wrap > .bi { position: absolute; left: 1.1rem; top: 50%; transform: translateY(-50%); font-size: 1.4rem; color: var(--fx-orange); pointer-events: none; }
.fx-scan { height: 60px; padding-left: 3.2rem; padding-right: 7.5rem; font-size: 1.15rem; font-weight: 600; letter-spacing: .02em; border: 2px solid var(--fx-line); border-radius: 14px; background: var(--fx-soft); transition: border-color .15s ease, box-shadow .15s ease, background-color .15s ease; }
.fx-scan:focus { background: #fff; border-color: var(--fx-orange); box-shadow: 0 0 0 .25rem rgba(245, 130, 31, .18); }
.fx-scan-go { position: absolute; right: 8px; top: 8px; height: 44px; padding: 0 1.1rem; border-radius: 10px; }
.fx-tools { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .5rem; margin-top: .75rem; }
.fx-hint { font-size: .76rem; color: var(--fx-muted); }
.fx-hint kbd { padding: .1rem .4rem; border-radius: 6px; background: #eef1f6; color: var(--fx-navy); font-size: .72rem; box-shadow: none; }
.fx-idle { display: flex; align-items: center; gap: .9rem; padding: 1rem 1.1rem; border: 2px dashed var(--fx-line); border-radius: 14px; color: var(--fx-muted); }
.fx-idle > .bi { font-size: 1.8rem; color: #b9c2d0; }
.fx-idle strong { display: block; font-size: .88rem; color: var(--fx-navy); }
.fx-idle span { font-size: .78rem; }
.fx-loading { display: flex; align-items: center; gap: .6rem; padding: 1rem 1.1rem; font-size: .88rem; color: var(--fx-muted); }
.fx-alert { display: flex; align-items: flex-start; gap: .6rem; padding: .85rem 1rem; border-radius: 12px; background: #fdecee; border: 1px solid #f6c7cd; color: #9b1c2c; font-size: .85rem; font-weight: 500; }
.fx-alert .bi { font-size: 1.05rem; margin-top: 1px; }
.fx-found { border: 1px solid var(--fx-line); border-radius: 14px; overflow: hidden; animation: fx-rise .25s ease; }
.fx-found-head { display: flex; flex-wrap: wrap; align-items: center; gap: .9rem; padding: 1rem 1.1rem; background: var(--fx-soft); border-bottom: 1px solid var(--fx-line); }
.fx-found-name { font-size: 1.05rem; font-weight: 700; color: var(--fx-navy); line-height: 1.2; }
.fx-found-meta { display: flex; flex-wrap: wrap; gap: .25rem .75rem; margin-top: .2rem; font-size: .78rem; color: var(--fx-muted); }
.fx-found-status { margin-left: auto; text-align: right; }
.fx-found-status small { display: block; margin-top: .3rem; font-size: .72rem; color: var(--fx-muted); }
.fx-found-body { padding: 1rem 1.1rem; }
.fx-found-foot { margin-top: .85rem; padding-top: .75rem; border-top: 1px solid var(--fx-line); font-size: .76rem; color: var(--fx-muted); display: flex; flex-wrap: wrap; gap: .25rem 1rem; }
.fx-found-foot strong { color: var(--fx-navy); }
.fx-paid-note { display: flex; align-items: center; gap: .75rem; font-size: .9rem; }
.fx-paid-note > .bi { font-size: 1.6rem; color: #22b573; }
.fx-receipt { display: flex; flex-wrap: wrap; align-items: center; gap: 1rem; padding: 1.1rem 1.2rem; border-radius: 14px; background: linear-gradient(135deg, #effbf5, #f8fffb); border: 1px solid #bfe9d3; animation: fx-rise .3s ease; }
.fx-receipt-check { display: inline-flex; align-items: center; justify-content: center; width: 48px; height: 48px; border-radius: 50%; background: #22b573; color: #fff; font-size: 1.5rem; flex: none; animation: fx-pop .35s ease; }
.fx-receipt-body { flex: 1; min-width: 180px; }
.fx-receipt-label { font-size: .7rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: #1a7f4b; }
.fx-receipt-name { font-size: 1.05rem; font-weight: 700; color: var(--fx-navy); }
.fx-receipt-meta { font-size: .78rem; color: var(--fx-muted); }
.fx-receipt-amount { font-size: 1.6rem; font-weight: 800; color: #1a7f4b; font-variant-numeric: tabular-nums; }
.fx-avatar { display: inline-flex; align-items: center; justify-content: center; width: 38px; height: 38px; border-radius: 50%; background: var(--fx-navy); color: var(--fx-orange); font-size: .85rem; font-weight: 700; flex: none; }
.fx-avatar-lg { width: 48px; height: 48px; font-size: 1.1rem; }
.fx-pill { display: inline-flex; align-items: center; gap: .35rem; padding: .25rem .7rem; border-radius: 999px; font-size: .74rem; font-weight: 700; white-space: nowrap; }
.fx-pill::before { content: ""; width: 6px; height: 6px; border-radius: 50%; background: currentColor; }
.fx-pill-paid { background: rgba(34, 181, 115, .14); color: #167a49; }
.fx-pill-pending { background: rgba(255, 193, 7, .22); color: #8a6500; }
.fx-cam { position: relative; overflow: hidden; border-radius: 14px; background: #0a1424; aspect-ratio: 16 / 9; }
.fx-cam video { width: 100%; height: 100%; object-fit: cover; display: block; }
.fx-cam-frame { position: absolute; inset: 0; margin: auto; width: 52%; aspect-ratio: 1; max-height: 80%; border-radius: 18px; border: 2px solid rgba(255, 255, 255, .85); box-shadow: 0 0 0 999px rgba(10, 20, 36, .45); pointer-events: none; }
.fx-cam-status { margin-top: .6rem; font-size: .8rem; color: var(--fx-muted); }
.fx-feed { display: flex; flex-direction: column; gap: .5rem; max-height: 430px; overflow-y: auto; }
.fx-feed-empty { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: .4rem; padding: 2.5rem 1rem; text-align: center; color: var(--fx-muted); font-size: .82rem; }
.fx-feed-empty .bi { font-size: 2rem; color: #c8d0dc; }
.fx-feed-item { display: flex; align-items: center; gap: .75rem; padding: .7rem .85rem; border-radius: 12px; background: var(--fx-soft); animation: fx-rise .25s ease; }
.fx-feed-item > .bi { font-size: 1.2rem; color: #22b573; flex: none; }
.fx-feed-main { min-width: 0; flex: 1; }
.fx-feed-name { font-size: .84rem; font-weight: 700; color: var(--fx-navy); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.fx-feed-meta { font-size: .72rem; color: var(--fx-muted); }
.fx-feed-amt { font-size: .86rem; font-weight: 700; color: #1a7f4b; font-variant-numeric: tabular-nums; }
.fx-count { display: inline-flex; align-items: center; justify-content: center; min-width: 24px; height: 24px; padding: 0 .5rem; border-radius: 999px; background: var(--fx-navy); color: #fff; font-size: .72rem; font-weight: 700; }
.fx-tab { display: inline-flex; align-items: center; gap: .5rem; padding: .7rem 1rem; border: 0; border-bottom: 3px solid transparent; background: transparent; font-size: .86rem; font-weight: 600; color: var(--fx-muted); white-space: nowrap; transition: color .15s ease, border-color .15s ease; }
.fx-tab:hover { color: var(--fx-navy); }
.fx-tab.active { color: var(--fx-navy); border-bottom-color: var(--fx-orange); }
.fx-tab .fx-count { background: #e9edf3; color: var(--fx-navy); }
.fx-tab.active .fx-count { background: var(--fx-orange); color: #fff; }
.fx-toolbar { padding: 1rem 1.25rem; border-bottom: 1px solid var(--fx-line); background: var(--fx-soft); }
.fx-search { position: relative; }
.fx-search .bi { position: absolute; left: .8rem; top: 50%; transform: translateY(-50%); color: var(--fx-muted); pointer-events: none; }
.fx-search .form-control { padding-left: 2.2rem; }
.fx-seg { display: inline-flex; padding: 3px; border-radius: 12px; background: #e9edf3; }
.fx-seg a { padding: .35rem .9rem; border-radius: 9px; font-size: .8rem; font-weight: 600; color: var(--fx-muted); text-decoration: none; transition: background-color .15s ease, color .15s ease; }
.fx-seg a:hover { color: var(--fx-navy); }
.fx-seg a.active { background: #fff; color: var(--fx-navy); box-shadow: 0 1px 3px rgba(11, 31, 58, .12); }
.fx-sub-bar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .75rem; padding: .8rem 1.25rem; border-bottom: 1px solid var(--fx-line); }
.fx-table { margin: 0; }
.fx-table thead th { padding: .75rem 1rem; background: var(--fx-soft); border-bottom: 1px solid var(--fx-line); font-size: .68rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--fx-muted); white-space: nowrap; }
.fx-table tbody td { padding: .8rem 1rem; border-color: #eef1f5; font-size: .86rem; vertical-align: middle; }
.fx-table tbody tr:hover > td { background: #fbfcfe; }
.fx-person { display: flex; align-items: center; gap: .75rem; min-width: 0; }
.fx-person-name { font-weight: 700; color: var(--fx-navy); line-height: 1.2; }
.fx-person-id { font-size: .74rem; color: var(--fx-muted); }
.fx-prog { display: inline-block; padding: .2rem .6rem; border-radius: 8px; background: #eef1f6; color: var(--fx-navy); font-size: .76rem; font-weight: 600; white-space: nowrap; }
.fx-money { font-weight: 700; color: var(--fx-navy); font-variant-numeric: tabular-nums; text-align: right; }
.fx-muted { color: var(--fx-muted); }
.fx-link { color: inherit; text-decoration: none; }
.fx-link:hover { color: var(--fx-orange); }
.fx-empty { display: flex; flex-direction: column; align-items: center; gap: .4rem; padding: 2.5rem 1rem; color: var(--fx-muted); font-size: .85rem; text-align: center; }
.fx-empty .bi { font-size: 2rem; color: #c8d0dc; }
.fx-foot { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .5rem; padding: .85rem 1.25rem; border-top: 1px solid var(--fx-line); background: #fff; }
.mx-content { border: 0; border-radius: 16px; overflow: hidden; background: #fff; box-shadow: 0 28px 70px rgba(11, 31, 58, .4); }
.mx-head { display: grid; grid-template-columns: 44px minmax(0, 1fr) 36px; align-items: center; column-gap: 14px; padding: 18px 18px 18px 22px; background: #0B1F3A; border-bottom: 3px solid #F5821F; }
.mx-head-icon { display: flex; align-items: center; justify-content: center; width: 44px; height: 44px; border-radius: 12px; background: rgba(245, 130, 31, .16); }
.mx-head-icon .bi { font-size: 1.3rem; color: #F5821F !important; }
.mx-title { margin: 0; font-size: 1.05rem; font-weight: 700; line-height: 1.2; color: #fff; }
.mx-sub { margin: 3px 0 0; font-size: .78rem; line-height: 1.3; color: #a9b6c9; }
.mx-close { appearance: none; -webkit-appearance: none; box-sizing: border-box; display: inline-flex; align-items: center; justify-content: center; width: 36px; height: 36px; margin: 0; padding: 0; border: 0; border-radius: 10px; background: rgba(255, 255, 255, .1); font: inherit; cursor: pointer; transition: background-color .15s ease; }
.mx-close .bi { font-size: .95rem; color: #fff !important; }
.mx-close:hover { background: rgba(255, 255, 255, .22); }
.mx-close:focus-visible { outline: 2px solid #F5821F; outline-offset: 2px; }
.mx-body { padding: 22px; }
.mx-student { display: flex; align-items: center; gap: .75rem; padding: .75rem .9rem; margin-bottom: 1rem; border-radius: 12px; background: #f6f8fb; border: 1px solid #e4e8ee; font-size: .88rem; font-weight: 700; color: #0B1F3A; }
.mx-student .bi { font-size: 1.2rem; color: #F5821F; }
.mx-foot { display: flex; justify-content: flex-end; gap: .5rem; padding: 14px 22px; background: #f8f9fb; border-top: 1px solid #e4e8ee; }
.fx-nav { display: flex; gap: .25rem; padding: .35rem .75rem 0; margin-bottom: 1rem; background: #fff; border: 1px solid var(--fx-line); border-radius: var(--fx-radius); box-shadow: var(--fx-shadow); overflow-x: auto; }
.fx-tab { text-decoration: none; }
.fx-ctx { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; margin: 0; }
.fx-ctx .form-select { width: auto; border-radius: 999px; font-weight: 600; color: var(--fx-navy); border-color: var(--fx-line); }
.fx-action { display: flex; align-items: center; gap: .9rem; padding: .9rem 1rem; border: 1px solid var(--fx-line); border-radius: 12px; color: var(--fx-navy); text-decoration: none; transition: border-color .15s ease, background-color .15s ease; }
.fx-action > .bi:first-child { display: inline-flex; align-items: center; justify-content: center; width: 40px; height: 40px; border-radius: 10px; background: rgba(245, 130, 31, .12); color: var(--fx-orange); font-size: 1.1rem; flex: none; }
.fx-action div { flex: 1; min-width: 0; }
.fx-action strong { display: block; font-size: .9rem; }
.fx-action span { font-size: .78rem; color: var(--fx-muted); }
.fx-action .fx-action-go { color: var(--fx-muted); font-size: .85rem; }
.fx-action:hover { border-color: var(--fx-orange); background: #fffaf5; color: var(--fx-navy); }
@keyframes fx-rise { from { opacity: 0; transform: translateY(6px); } to { opacity: 1; transform: none; } }
@keyframes fx-pop { 0% { transform: scale(.4); } 70% { transform: scale(1.12); } 100% { transform: scale(1); } }
@media (max-width: 575.98px) {
  .fx-scan { padding-right: 1rem; }
  .fx-scan-go { position: static; width: 100%; margin-top: .6rem; height: 44px; }
  .fx-kpi-value { font-size: 1.3rem; }
  .fx-found-status { margin-left: 0; text-align: left; }
}
@media (prefers-reduced-motion: reduce) {
  .fx-found, .fx-receipt, .fx-receipt-check, .fx-feed-item { animation: none; }
  .fx-meter > div, .fx-scan, .fx-tab, .fx-seg a, .mx-close, .fx-action { transition: none; }
}
</style>

<?php
$go = fn(string $v, array $extra = []) => $link(array_merge(['view' => $v, 'program' => '', 'search' => '', 'status' => ''], $extra));
$recent = array_slice($history, 0, 6);
?>

<div class="fx">

<div class="fx-bar">
  <form class="fx-ctx" method="get">
    <input type="hidden" name="view" value="<?= e($view) ?>">
    <?php if ($program): ?><input type="hidden" name="program" value="<?= e($program) ?>"><?php endif; ?>
    <?php if ($q !== ''): ?><input type="hidden" name="search" value="<?= e($q) ?>"><?php endif; ?>
    <?php if ($status): ?><input type="hidden" name="status" value="<?= e($status) ?>"><?php endif; ?>
    <select name="sem" id="feeSem" class="form-select form-select-sm" aria-label="Semester" onchange="this.form.submit()">
      <?php foreach (['1st Semester', '2nd Semester'] as $s): ?><option <?= $sem === $s ? 'selected' : '' ?>><?= $s ?></option><?php endforeach; ?>
    </select>
    <select name="ay" id="feeAy" class="form-select form-select-sm" aria-label="Academic year" onchange="this.form.submit()">
      <?php foreach ($ayList as $a): ?><option value="<?= e($a) ?>" <?= $ay === $a ? 'selected' : '' ?>>AY <?= e($a) ?></option><?php endforeach; ?>
    </select>
    <span class="fx-chip fx-chip-accent"><i class="bi bi-tag"></i><?= money($fee) ?> per student</span>
  </form>
  <?= tool_link($link(['export' => 'csv'])) ?>
</div>

<nav class="fx-nav" aria-label="Organization fee sections">
  <a class="fx-tab <?= $view === 'overview' ? 'active' : '' ?>" href="<?= e($go('overview')) ?>"><i class="bi bi-grid-1x2"></i> Overview</a>
  <?php if ($canManage): ?>
  <a class="fx-tab <?= $view === 'collect' ? 'active' : '' ?>" href="<?= e($go('collect')) ?>"><i class="bi bi-upc-scan"></i> Collect</a>
  <?php endif; ?>
  <a class="fx-tab <?= $view === 'students' ? 'active' : '' ?>" href="<?= e($go('students')) ?>"><i class="bi bi-people"></i> Students <span class="fx-count"><?= $studentCount ?></span></a>
  <?php if ($canManage): ?>
  <a class="fx-tab <?= $view === 'followup' ? 'active' : '' ?>" href="<?= e($go('followup')) ?>"><i class="bi bi-person-rolodex"></i> Follow-up <span class="fx-count"><?= count($unpaidList) ?></span></a>
  <?php endif; ?>
  <a class="fx-tab <?= $view === 'history' ? 'active' : '' ?>" href="<?= e($go('history')) ?>"><i class="bi bi-clock-history"></i> History <span class="fx-count"><?= count($history) ?></span></a>
</nav>

<?php if ($view === 'overview'): ?>

<div class="row g-3 mb-3">
  <div class="col-6 col-xl-3">
    <div class="fx-kpi">
      <span class="fx-kpi-icon tone-green"><i class="bi bi-wallet2"></i></span>
      <div class="fx-kpi-body">
        <div class="fx-kpi-label">Collected</div>
        <div class="fx-kpi-value"><?= money($paidTotal) ?></div>
        <div class="fx-kpi-sub">of <?= money($expected) ?> expected</div>
      </div>
    </div>
  </div>
  <div class="col-6 col-xl-3">
    <div class="fx-kpi">
      <span class="fx-kpi-icon tone-orange"><i class="bi bi-pie-chart"></i></span>
      <div class="fx-kpi-body">
        <div class="fx-kpi-label">Collection Rate</div>
        <div class="fx-kpi-value"><?= $collectRate ?>%</div>
        <div class="fx-meter"><div style="width:<?= min(100, $collectRate) ?>%"></div></div>
        <div class="fx-kpi-sub"><?= $paidCount ?> of <?= $studentCount ?> paid</div>
      </div>
    </div>
  </div>
  <div class="col-6 col-xl-3">
    <div class="fx-kpi">
      <span class="fx-kpi-icon tone-amber"><i class="bi bi-hourglass-split"></i></span>
      <div class="fx-kpi-body">
        <div class="fx-kpi-label">Pending</div>
        <div class="fx-kpi-value"><?= $pendingCount ?></div>
        <div class="fx-kpi-sub"><?= money($pendingCount * $fee) ?> outstanding</div>
      </div>
    </div>
  </div>
  <div class="col-6 col-xl-3">
    <div class="fx-kpi">
      <span class="fx-kpi-icon tone-navy"><i class="bi bi-lightning-charge"></i></span>
      <div class="fx-kpi-body">
        <div class="fx-kpi-label">Accepted Today</div>
        <div class="fx-kpi-value"><?= $todayCount ?></div>
        <div class="fx-kpi-sub"><?= money($todayTotal) ?> received</div>
      </div>
    </div>
  </div>
</div>

<div class="row g-3">
  <div class="col-12 col-xl-7">
    <div class="fx-card h-100">
      <div class="fx-card-head">
        <span class="fx-card-icon"><i class="bi bi-clock-history"></i></span>
        <div>
          <h2 class="fx-card-title">Recent Payments</h2>
          <p class="fx-card-sub">Latest accepted fees for AY <?= e($ay) ?></p>
        </div>
        <a class="btn btn-sm btn-outline-navy ms-auto" href="<?= e($go('history')) ?>">View all</a>
      </div>
      <div class="fx-card-body">
        <?php if (!$recent): ?>
          <div class="fx-empty"><i class="bi bi-inbox"></i><span>No payments recorded for this academic year.</span></div>
        <?php else: ?>
        <div class="fx-feed">
          <?php foreach ($recent as $h): ?>
          <div class="fx-feed-item">
            <span class="fx-avatar"><?= e(mb_strtoupper(mb_substr($h['first_name'], 0, 1))) ?></span>
            <div class="fx-feed-main">
              <div class="fx-feed-name"><?= e($h['last_name'] . ', ' . $h['first_name']) ?></div>
              <div class="fx-feed-meta"><?= e($h['sidno']) ?> &middot; <?= e($h['semester']) ?> &middot; <?= d_fmt($h['date_paid']) ?></div>
            </div>
            <div class="fx-feed-amt"><?= money($h['amount']) ?></div>
          </div>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>
      </div>
    </div>
  </div>
  <div class="col-12 col-xl-5">
    <div class="fx-card h-100">
      <div class="fx-card-head">
        <span class="fx-card-icon"><i class="bi bi-compass"></i></span>
        <div>
          <h2 class="fx-card-title">Quick Actions</h2>
          <p class="fx-card-sub">Jump straight to what you need</p>
        </div>
      </div>
      <div class="fx-card-body d-grid gap-2">
        <?php if ($canManage): ?>
        <a class="fx-action" href="<?= e($go('collect')) ?>"><i class="bi bi-upc-scan"></i><div><strong>Collect payments</strong><span>Open the ID tap station</span></div><i class="bi bi-chevron-right fx-action-go"></i></a>
        <?php endif; ?>
        <a class="fx-action" href="<?= e($go('students', ['status' => 'pending'])) ?>"><i class="bi bi-hourglass-split"></i><div><strong>Pending students</strong><span><?= $pendingCount ?> still need to pay</span></div><i class="bi bi-chevron-right fx-action-go"></i></a>
        <?php if ($canManage): ?>
        <a class="fx-action" href="<?= e($go('followup')) ?>"><i class="bi bi-megaphone"></i><div><strong>Follow-up &amp; reminders</strong><span>Contact list and bulk reminders</span></div><i class="bi bi-chevron-right fx-action-go"></i></a>
        <?php endif; ?>
        <a class="fx-action" href="<?= e($go('history')) ?>"><i class="bi bi-receipt"></i><div><strong>Payment history</strong><span>Every payment this academic year</span></div><i class="bi bi-chevron-right fx-action-go"></i></a>
      </div>
    </div>
  </div>
</div>

<?php elseif ($view === 'collect'): ?>

<div class="row g-3">
  <div class="col-12 col-xl-8">
    <div class="fx-card h-100">
      <div class="fx-card-head">
        <span class="fx-card-icon"><i class="bi bi-upc-scan"></i></span>
        <div>
          <h2 class="fx-card-title">ID Tap Station</h2>
          <p class="fx-card-sub">Posting to <?= e($sem) ?>, AY <?= e($ay) ?></p>
        </div>
        <span class="fx-ready">Ready</span>
      </div>
      <div class="fx-card-body">
        <form id="feeScanForm" autocomplete="off">
          <?= csrf_field() ?>
          <label class="fx-label" for="feeScanInput">Student ID</label>
          <div class="fx-scan-wrap">
            <i class="bi bi-upc-scan"></i>
            <input type="text" id="feeScanInput" class="form-control fx-scan" placeholder="Tap ID card here" autofocus>
            <button type="submit" class="btn btn-orange fx-scan-go"><i class="bi bi-search"></i> Look up</button>
          </div>
          <div class="fx-tools">
            <button type="button" class="btn btn-outline-navy btn-sm" id="feeCamToggle"><i class="bi bi-camera-video"></i> Start QR scanner</button>
            <span class="fx-hint">Press <kbd>/</kbd> to focus &middot; <kbd>Esc</kbd> to clear</span>
          </div>
          <div id="feeResult" class="mt-3" aria-live="polite">
            <div class="fx-idle"><i class="bi bi-person-badge"></i><div><strong>Ready for the next student</strong><span>Tap an ID card, scan a QR code or type a Student ID.</span></div></div>
          </div>
        </form>
        <div class="mt-3" id="feeCamCard" style="display:none">
          <div class="d-flex align-items-center justify-content-between mb-2">
            <strong class="small text-navy"><i class="bi bi-camera-video me-2 text-orange"></i>Camera Scanner</strong>
            <button type="button" class="btn btn-sm btn-outline-danger" id="feeCamStop"><i class="bi bi-x-lg"></i> Stop</button>
          </div>
          <div class="fx-cam">
            <video id="feeCamVideo" autoplay playsinline muted></video>
            <div class="fx-cam-frame"></div>
          </div>
          <canvas id="feeCamCanvas" class="d-none"></canvas>
          <div class="fx-cam-status" id="feeCamStatus"></div>
        </div>
      </div>
    </div>
  </div>
  <div class="col-12 col-xl-4">
    <div class="fx-card h-100">
      <div class="fx-card-head">
        <span class="fx-card-icon"><i class="bi bi-receipt"></i></span>
        <div>
          <h2 class="fx-card-title">Session Feed</h2>
          <p class="fx-card-sub">Accepted during this browser session</p>
        </div>
        <span class="fx-count ms-auto" id="feeFeedCount">0</span>
      </div>
      <div class="fx-card-body">
        <div class="fx-feed" id="feeFeed">
          <div class="fx-feed-empty" id="feeFeedEmpty"><i class="bi bi-inbox"></i><span>Accepted payments will appear here.</span></div>
        </div>
      </div>
    </div>
  </div>
</div>

<?php elseif ($view === 'students'): ?>

<div class="fx-card">
  <div class="fx-toolbar">
    <form class="row g-2 align-items-end" method="get">
      <input type="hidden" name="view" value="students">
      <input type="hidden" name="ay" value="<?= e($ay) ?>">
      <input type="hidden" name="sem" value="<?= e($sem) ?>">
      <?php if ($status): ?><input type="hidden" name="status" value="<?= e($status) ?>"><?php endif; ?>
      <div class="col-12 col-md-3">
        <label class="fx-label" for="fProg">Program</label>
        <select name="program" id="fProg" class="form-select form-select-sm"><option value="">All programs</option>
          <?php foreach ($programs as $c): ?><option value="<?= e($c) ?>" <?= $program === $c ? 'selected' : '' ?>><?= e($c) ?></option><?php endforeach; ?>
        </select>
      </div>
      <div class="col-12 col-md-5">
        <label class="fx-label" for="fSearch">Search</label>
        <div class="fx-search"><i class="bi bi-search"></i><input type="text" name="search" id="fSearch" class="form-control form-control-sm" value="<?= e($q) ?>" placeholder="Student ID or name"></div>
      </div>
      <div class="col-12 col-md-4 d-flex gap-2">
        <button class="btn btn-orange btn-sm flex-fill"><i class="bi bi-funnel"></i> Apply</button>
        <a class="btn btn-outline-navy btn-sm" href="<?= e($go('students')) ?>"><i class="bi bi-arrow-counterclockwise"></i> Reset</a>
      </div>
    </form>
  </div>

  <div class="fx-sub-bar">
    <div class="fx-seg" role="group" aria-label="Filter by status">
      <a href="<?= e($link(['status' => ''])) ?>" class="<?= $status === '' ? 'active' : '' ?>">All</a>
      <a href="<?= e($link(['status' => 'paid'])) ?>" class="<?= $status === 'paid' ? 'active' : '' ?>">Paid</a>
      <a href="<?= e($link(['status' => 'pending'])) ?>" class="<?= $status === 'pending' ? 'active' : '' ?>">Pending</a>
    </div>
    <span class="small fx-muted">Showing <strong><?= count($list) ?></strong> of <strong><?= $total ?></strong> student(s)</span>
  </div>

  <div class="table-responsive">
    <table class="table fx-table align-middle">
      <thead><tr><th>Student</th><th>Program</th><th>Status</th><th class="text-end">Amount</th><th>Date Paid</th><th class="d-none d-xl-table-cell">Remarks</th><th class="text-end">Actions</th></tr></thead>
      <tbody>
      <?php if (!$list): ?>
        <tr><td colspan="7"><div class="fx-empty"><i class="bi bi-search"></i><span>No students match the filters.</span></div></td></tr>
      <?php endif; ?>
      <?php foreach ($list as $r): $isPaid = $r['fee_status'] === 'Paid'; ?>
        <tr>
          <td>
            <div class="fx-person">
              <span class="fx-avatar"><?= e(mb_strtoupper(mb_substr($r['first_name'], 0, 1))) ?></span>
              <div class="min-w-0">
                <div class="fx-person-name"><?= e($r['last_name'] . ', ' . $r['first_name']) ?></div>
                <div class="fx-person-id"><?= e($r['student_id']) ?></div>
              </div>
            </div>
          </td>
          <td><span class="fx-prog"><?= e($r['program'] . ' ' . $r['year_level'] . '–' . $r['section']) ?></span></td>
          <td><span class="fx-pill <?= $isPaid ? 'fx-pill-paid' : 'fx-pill-pending' ?>"><?= $isPaid ? 'Paid' : 'Pending' ?></span></td>
          <td class="fx-money"><?= $isPaid ? money($r['fee_amount']) : '—' ?></td>
          <td class="small"><?= $isPaid && $r['date_paid'] ? d_fmt($r['date_paid']) : '—' ?></td>
          <td class="small fx-muted d-none d-xl-table-cell"><?= e($isPaid ? ($r['remarks'] ?: '—') : '—') ?></td>
          <td class="text-end text-nowrap">
            <?php if ($canManage && $isPaid): ?>
            <form method="post" class="d-inline" data-confirm="Remove the paid record for <?= e($r['student_id']) ?>? The student goes back to Pending.">
              <?= csrf_field() ?><input type="hidden" name="action" value="undo"><input type="hidden" name="fee_id" value="<?= (int)$r['fee_id'] ?>">
              <button class="btn btn-sm btn-outline-danger" title="Undo payment" aria-label="Undo payment"><i class="bi bi-arrow-counterclockwise"></i></button>
            </form>
            <?php elseif ($canManage): ?>
            <button class="btn btn-sm btn-orange" data-bs-toggle="modal" data-bs-target="#feeModal"
                    data-id="<?= (int)$r['id'] ?>" data-name="<?= e($r['student_id'] . ' — ' . $r['first_name'] . ' ' . $r['last_name']) ?>"><i class="bi bi-cash"></i> Record</button>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <div class="fx-foot">
    <span class="small fx-muted">Page <?= page_num() ?> of <?= max(1, (int)ceil($total / $per)) ?></span>
    <?= pagination($total, $per, page_num(), array_filter(['view' => 'students', 'ay' => $ay, 'sem' => $sem, 'program' => $program, 'search' => $q, 'status' => $status])) ?>
  </div>
</div>

<?php elseif ($view === 'followup'): ?>

<div class="fx-card">
  <div class="fx-sub-bar">
    <div>
      <div class="fw-bold text-navy"><?= count($unpaidList) ?> student(s) have not paid</div>
      <div class="small fx-muted"><?= e($sem) ?>, AY <?= e($ay) ?> &middot; <?= money($unpaidTotal) ?> outstanding</div>
    </div>
    <div class="d-flex flex-wrap gap-2">
      <?= tool_link($link(['export' => 'followup_csv']), 'Export CSV', 'bi-download', 'Export the list of unpaid students') ?>
      <?php if ($unpaidList): ?>
      <form method="post" data-confirm="Send a payment reminder to all <?= count($unpaidList) ?> unpaid student(s) for <?= e($sem) ?>, AY <?= e($ay) ?>?">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="bulk_notify_fees">
        <input type="hidden" name="ay" value="<?= e($ay) ?>">
        <input type="hidden" name="sem" value="<?= e($sem) ?>">
        <button class="btn btn-sm btn-orange"><i class="bi bi-megaphone"></i> Remind All</button>
      </form>
      <?php endif; ?>
    </div>
  </div>
  <div class="table-responsive">
    <table class="table fx-table align-middle">
      <thead><tr><th>Student</th><th>Program</th><th>Contact Number</th><th>Email</th></tr></thead>
      <tbody>
      <?php if (!$unpaidList): ?>
        <tr><td colspan="4"><div class="fx-empty"><i class="bi bi-emoji-smile"></i><span>Every active student has paid for this semester.</span></div></td></tr>
      <?php endif; ?>
      <?php foreach ($unpaidList as $s): ?>
        <tr>
          <td>
            <div class="fx-person">
              <span class="fx-avatar"><?= e(mb_strtoupper(mb_substr($s['first_name'], 0, 1))) ?></span>
              <div class="min-w-0">
                <div class="fx-person-name"><?= e($s['last_name'] . ', ' . $s['first_name']) ?></div>
                <div class="fx-person-id"><?= e($s['student_id']) ?></div>
              </div>
            </div>
          </td>
          <td><span class="fx-prog"><?= e($s['program'] . ' ' . $s['year_level'] . '–' . $s['section']) ?></span></td>
          <td class="small"><?php if ($s['contact_number']): ?><a class="fx-link" href="tel:<?= e($s['contact_number']) ?>"><i class="bi bi-telephone me-1 fx-muted"></i><?= e($s['contact_number']) ?></a><?php else: ?><span class="fx-muted">—</span><?php endif; ?></td>
          <td class="small"><?php if ($s['email']): ?><a class="fx-link" href="mailto:<?= e($s['email']) ?>"><i class="bi bi-envelope me-1 fx-muted"></i><?= e($s['email']) ?></a><?php else: ?><span class="fx-muted">—</span><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php else: ?>

<div class="fx-card">
  <div class="fx-sub-bar">
    <div>
      <div class="fw-bold text-navy">Payment History</div>
      <div class="small fx-muted">AY <?= e($ay) ?> &middot; both semesters &middot; latest 50</div>
    </div>
  </div>
  <div class="table-responsive">
    <table class="table fx-table align-middle">
      <thead><tr><th>Date Paid</th><th>Student</th><th>Semester</th><th>Status</th><th class="text-end">Amount</th><th>Transaction</th><th>Recorded By</th><th>Remarks</th></tr></thead>
      <tbody>
      <?php if (!$history): ?>
        <tr><td colspan="8"><div class="fx-empty"><i class="bi bi-clock-history"></i><span>No payments recorded for this academic year.</span></div></td></tr>
      <?php endif; ?>
      <?php foreach ($history as $h): ?>
        <tr>
          <td class="small text-nowrap"><?= d_fmt($h['date_paid']) ?></td>
          <td>
            <div class="fx-person">
              <span class="fx-avatar"><?= e(mb_strtoupper(mb_substr($h['first_name'], 0, 1))) ?></span>
              <div class="min-w-0">
                <div class="fx-person-name"><?= e($h['last_name'] . ', ' . $h['first_name']) ?></div>
                <div class="fx-person-id"><?= e($h['sidno']) ?></div>
              </div>
            </div>
          </td>
          <td class="small"><?= e($h['semester']) ?></td>
          <td><span class="fx-pill fx-pill-paid"><?= e($h['status']) ?></span></td>
          <td class="fx-money"><?= money($h['amount']) ?></td>
          <td class="small"><?= $h['reference_number'] ? '<span class="fx-prog">' . e($h['reference_number']) . '</span>' : '<span class="fx-muted">—</span>' ?></td>
          <td class="small fx-muted"><?= e($h['recBy'] ?: '—') ?></td>
          <td class="small fx-muted"><?= e($h['remarks'] ?: '—') ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php endif; ?>

</div>

<?php if ($canManage && $view === 'students'): ?>
<div class="modal fade" id="feeModal" tabindex="-1" aria-labelledby="feeModalTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content mx-content">
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="pay"><input type="hidden" name="student_id" id="feeMId">
    <div class="mx-head"><span class="mx-head-icon"><i class="bi bi-cash-coin"></i></span><div><h6 class="mx-title" id="feeModalTitle">Record Org Fee Payment</h6><p class="mx-sub">Log a payment for the selected student</p></div><button type="button" class="mx-close" data-bs-dismiss="modal" aria-label="Close"><i class="bi bi-x-lg"></i></button></div>
    <div class="mx-body">
      <div class="mx-student"><i class="bi bi-person-badge"></i><span id="feeMName"></span></div>
      <div class="row g-3">
        <div class="col-6"><label class="form-label small fw-semibold" for="mSem">Semester</label>
          <select name="semester" id="mSem" class="form-select">
            <?php foreach (['1st Semester', '2nd Semester'] as $s): ?><option <?= $sem === $s ? 'selected' : '' ?>><?= $s ?></option><?php endforeach; ?>
          </select></div>
        <div class="col-6"><label class="form-label small fw-semibold" for="mAy">Academic Year</label>
          <input type="text" name="academic_year" id="mAy" class="form-control" value="<?= e($ay) ?>" required></div>
        <div class="col-6"><label class="form-label small fw-semibold" for="mAmt">Amount</label>
          <div class="input-group"><span class="input-group-text">&#8369;</span>
            <input type="number" step="0.01" min="0.01" name="amount" id="mAmt" class="form-control" value="<?= e($fee) ?>" required></div></div>
        <div class="col-6"><label class="form-label small fw-semibold" for="mDate">Date Paid</label>
          <input type="date" name="date_paid" id="mDate" class="form-control" value="<?= date('Y-m-d') ?>"></div>
        <div class="col-12"><label class="form-label small fw-semibold" for="mRem">Remarks</label>
          <input type="text" name="remarks" id="mRem" class="form-control" placeholder="e.g., paid in cash to the Treasurer"></div>
        <div class="col-12">
          <div class="form-check form-switch">
            <input class="form-check-input" type="checkbox" role="switch" name="create_txn" value="1" id="createTxn" checked>
            <label class="form-check-label small" for="createTxn">Also create an income transaction (Organization Fee, submitted for verification)</label>
          </div>
        </div>
      </div>
    </div>
    <div class="mx-foot">
      <button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Cancel</button>
      <button class="btn btn-orange btn-sm"><i class="bi bi-cash"></i> Save Payment</button>
    </div>
  </form>
</div></div></div>

<script>
(function () {
  var feeModal = document.getElementById('feeModal');
  feeModal.addEventListener('show.bs.modal', function (e) {
    document.getElementById('feeMId').value = e.relatedTarget.dataset.id;
    document.getElementById('feeMName').textContent = e.relatedTarget.dataset.name;
  });
  feeModal.addEventListener('shown.bs.modal', function () {
    document.getElementById('mRem').focus();
  });
})();
</script>
<?php endif; ?>

<?php if ($canManage && $view === 'collect'): ?>
<script src="https://cdn.jsdelivr.net/npm/jsqr@1.4.0/dist/jsQR.js"></script>
<script>
(function () {
  var form = document.getElementById('feeScanForm'),
      input = document.getElementById('feeScanInput'),
      result = document.getElementById('feeResult'),
      feed = document.getElementById('feeFeed'),
      feedEmpty = document.getElementById('feeFeedEmpty'),
      feedCount = document.getElementById('feeFeedCount'),
      token = form.querySelector('input[name=_token]').value,
      endpoint = '<?= u('finance/fees.php') ?>',
      storeKey = 'feeSessionFeed',
      items = [],
      busy = false,
      idle = result.innerHTML;

  function esc(value) {
    var map = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };
    return String(value == null ? '' : value).replace(/[&<>"']/g, function (c) { return map[c]; });
  }

  function showError(message, icon) {
    result.innerHTML = '<div class="fx-alert" role="alert"><i class="bi ' + icon + '"></i><span>' + esc(message) + '</span></div>';
  }

  function feeAjax(fields, callback) {
    var data = new FormData();
    data.append('_token', token);
    Object.keys(fields).forEach(function (key) { data.append(key, fields[key]); });
    fetch(endpoint, { method: 'POST', body: data, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
      .then(function (response) {
        return response.text().then(function (text) {
          try {
            return JSON.parse(text);
          } catch (err) {
            var detail = text.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 180);
            throw new Error('The server replied with an error (HTTP ' + response.status + ').' + (detail ? ' Details: ' + detail : ''));
          }
        });
      })
      .then(callback)
      .catch(function (err) {
        busy = false;
        showError(err.message, 'bi-wifi-off');
        input.focus();
      });
  }

  function statusPill(status) {
    var tone = status === 'Paid' ? 'paid' : 'pending';
    return '<span class="fx-pill fx-pill-' + tone + '">' + esc(status) + '</span>';
  }

  function allTime(d) {
    return '<span>All-time: <strong>' + esc(d.paid_semesters) + '</strong> semester(s) paid</span><span>Total <strong>&#8369; ' + esc(d.total_paid) + '</strong></span>';
  }

  function paidBody(d) {
    return '<div class="fx-found-body">'
      + '<div class="fx-paid-note"><i class="bi bi-patch-check-fill"></i><div>Already paid <strong>&#8369; ' + esc(d.amount) + '</strong> on ' + esc(d.date_paid)
      + (d.remarks ? '<div class="small text-muted">' + esc(d.remarks) + '</div>' : '') + '</div></div>'
      + '<div class="fx-found-foot">' + allTime(d) + '</div></div>';
  }

  function pendingBody(d) {
    return '<div class="fx-found-body">'
      + '<div class="row g-2 align-items-end">'
      + '<div class="col-6 col-md-3"><label class="fx-label" for="feeAmt">Amount</label>'
      + '<div class="input-group"><span class="input-group-text">&#8369;</span><input type="number" step="0.01" min="0.01" class="form-control" id="feeAmt" value="' + esc(d.due) + '"></div></div>'
      + '<div class="col-6 col-md-4"><label class="fx-label" for="feeRem">Remarks</label>'
      + '<input type="text" class="form-control" id="feeRem" placeholder="Optional"></div>'
      + '<div class="col-12 col-md-5"><button type="button" class="btn btn-orange w-100" id="feeAccept"><i class="bi bi-cash"></i> Accept Payment</button></div>'
      + '</div>'
      + '<div class="form-check form-switch mt-3"><input class="form-check-input" type="checkbox" role="switch" id="feeTxn" checked>'
      + '<label class="form-check-label small" for="feeTxn">Also create an income transaction for verification</label></div>'
      + '<div class="fx-found-foot"><span>Due <strong>&#8369; ' + esc(d.due) + '</strong></span>' + allTime(d) + '</div></div>';
  }

  function renderStudent(d) {
    result.innerHTML = '<div class="fx-found">'
      + '<div class="fx-found-head"><span class="fx-avatar fx-avatar-lg">' + esc(d.name.charAt(0)) + '</span>'
      + '<div class="min-w-0"><div class="fx-found-name">' + esc(d.name) + '</div>'
      + '<div class="fx-found-meta"><span>' + esc(d.sid) + '</span><span>' + esc(d.program) + '</span>' + (d.position ? '<span>' + esc(d.position) + '</span>' : '') + '</div></div>'
      + '<div class="fx-found-status">' + statusPill(d.status) + '<small>' + esc(d.sem) + ', AY ' + esc(d.ay) + '</small></div></div>'
      + (d.status === 'Paid' ? paidBody(d) : pendingBody(d)) + '</div>';

    var accept = document.getElementById('feeAccept');
    if (!accept) return;

    function submitPayment() {
      if (busy) return;
      busy = true;
      accept.disabled = true;
      accept.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Saving...';
      feeAjax({
        ajax_pay: 1,
        scan_id: d.sid,
        ay: document.getElementById('feeAy').value,
        sem: document.getElementById('feeSem').value,
        amount: document.getElementById('feeAmt').value,
        remarks: document.getElementById('feeRem').value,
        create_txn: document.getElementById('feeTxn').checked ? 1 : ''
      }, function (res) {
        busy = false;
        if (res.ok) {
          renderReceipt(res);
          addFeed(res);
        } else {
          showError(res.message, 'bi-x-circle');
        }
        input.value = '';
        input.focus();
      });
    }

    accept.addEventListener('click', submitPayment);
    ['feeAmt', 'feeRem'].forEach(function (id) {
      document.getElementById(id).addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
          e.preventDefault();
          submitPayment();
        }
      });
    });
  }

  function renderReceipt(res) {
    result.innerHTML = '<div class="fx-receipt">'
      + '<span class="fx-receipt-check"><i class="bi bi-check-lg"></i></span>'
      + '<div class="fx-receipt-body">'
      + '<div class="fx-receipt-label">Payment accepted</div>'
      + '<div class="fx-receipt-name">' + esc(res.name) + '</div>'
      + '<div class="fx-receipt-meta">' + esc(res.sid) + ' &middot; ' + esc(res.sem) + ', AY ' + esc(res.ay) + '</div>'
      + '<div class="fx-receipt-meta">' + esc(res.date) + ' &middot; ' + esc(res.time)
      + (res.txn ? ' &middot; Transaction ' + esc(res.txn) + ' submitted for verification' : ' &middot; no transaction created') + '</div>'
      + '</div>'
      + '<div class="fx-receipt-amount">&#8369; ' + esc(res.amount) + '</div>'
      + '</div>';
  }

  function feedNode(item) {
    var node = document.createElement('div');
    node.className = 'fx-feed-item';
    node.innerHTML = '<i class="bi bi-check-circle-fill"></i>'
      + '<div class="fx-feed-main"><div class="fx-feed-name">' + esc(item.name) + '</div>'
      + '<div class="fx-feed-meta">' + esc(item.sid) + ' &middot; ' + esc(item.sem) + ' &middot; ' + esc(item.time) + '</div></div>'
      + '<div class="fx-feed-amt">&#8369; ' + esc(item.amount) + '</div>';
    return node;
  }

  function saveFeed() {
    try { sessionStorage.setItem(storeKey, JSON.stringify(items.slice(0, 50))); } catch (err) { return; }
  }

  function addFeed(res) {
    var item = { name: res.name, sid: res.sid, sem: res.sem, time: res.time, amount: res.amount };
    items.unshift(item);
    saveFeed();
    feedEmpty.style.display = 'none';
    feedCount.textContent = items.length;
    feed.prepend(feedNode(item));
  }

  try { items = JSON.parse(sessionStorage.getItem(storeKey) || '[]'); } catch (err) { items = []; }
  if (!Array.isArray(items)) items = [];
  if (items.length) {
    feedEmpty.style.display = 'none';
    feedCount.textContent = items.length;
    items.forEach(function (item) { feed.appendChild(feedNode(item)); });
  }

  function doLookup() {
    var value = input.value.trim();
    if (!value) return;
    result.innerHTML = '<div class="fx-loading"><span class="spinner-border spinner-border-sm"></span> Looking up ' + esc(value) + '...</div>';
    feeAjax({
      ajax_lookup: 1,
      scan_id: value,
      ay: document.getElementById('feeAy').value,
      sem: document.getElementById('feeSem').value
    }, function (res) {
      if (res.ok) renderStudent(res);
      else showError(res.message, 'bi-x-circle');
      input.value = '';
      input.focus();
    });
  }

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    doLookup();
  });

  document.addEventListener('keydown', function (e) {
    var tag = (e.target.tagName || '').toLowerCase();
    var typing = tag === 'input' || tag === 'textarea' || tag === 'select';
    if (e.key === '/' && !typing) {
      e.preventDefault();
      input.focus();
    } else if (e.key === 'Escape' && !busy) {
      result.innerHTML = idle;
      input.value = '';
      input.focus();
    }
  });

  var camBtn = document.getElementById('feeCamToggle'),
      camCard = document.getElementById('feeCamCard'),
      camVideo = document.getElementById('feeCamVideo'),
      camCanvas = document.getElementById('feeCamCanvas'),
      camStatus = document.getElementById('feeCamStatus'),
      camStream = null,
      camFrame = null;

  function camReset() {
    camBtn.innerHTML = '<i class="bi bi-camera-video"></i> Start QR scanner';
  }

  function camStop() {
    if (camFrame) {
      cancelAnimationFrame(camFrame);
      camFrame = null;
    }
    if (camStream) {
      camStream.getTracks().forEach(function (track) { track.stop(); });
      camStream = null;
    }
    camCard.style.display = 'none';
    camReset();
  }

  function camTick() {
    if (!camStream) return;
    if (camVideo.readyState === camVideo.HAVE_ENOUGH_DATA) {
      var w = camVideo.videoWidth, h = camVideo.videoHeight;
      if (w && h) {
        camCanvas.width = w;
        camCanvas.height = h;
        var ctx = camCanvas.getContext('2d', { willReadFrequently: true });
        ctx.drawImage(camVideo, 0, 0, w, h);
        var image = ctx.getImageData(0, 0, w, h);
        var code = jsQR(image.data, w, h, { inversionAttempts: 'dontInvert' });
        if (code && code.data) {
          camStop();
          input.value = code.data.trim();
          doLookup();
          return;
        }
      }
    }
    camFrame = requestAnimationFrame(camTick);
  }

  function camNotice(message) {
    camStatus.textContent = message;
    camCard.style.display = '';
  }

  camBtn.addEventListener('click', function () {
    if (camStream) {
      camStop();
      return;
    }
    if (typeof jsQR === 'undefined') {
      camNotice('The QR decoder failed to load. Reload the page.');
      return;
    }
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
      camNotice('Camera access is not available. Use localhost or HTTPS.');
      return;
    }
    camBtn.innerHTML = '<i class="bi bi-camera-video-off"></i> Stop camera';
    camNotice('Starting camera...');
    navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } }).then(function (stream) {
      camStream = stream;
      camVideo.srcObject = stream;
      camVideo.play();
      camStatus.textContent = 'Camera active — hold the ID card QR inside the frame.';
      camFrame = requestAnimationFrame(camTick);
    }).catch(function () {
      camStatus.textContent = 'Could not access the camera.';
      camReset();
    });
  });

  document.getElementById('feeCamStop').addEventListener('click', camStop);
})();
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/../../src/footer.php'; ?>