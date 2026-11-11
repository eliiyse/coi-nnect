<?php
require_once __DIR__ . '/../includes/auth.php';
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
    return rows("SELECT s.id, s.student_id, s.first_name, s.last_name, s.course, s.year_level, s.section, s.contact_number, s.email
                 FROM students s
                 WHERE s.status='Active'
                   AND NOT EXISTS (SELECT 1 FROM org_fee_payments f WHERE f.student_id=s.id AND f.academic_year=? AND f.semester=? AND f.status='Paid')
                 ORDER BY s.course, s.year_level, s.last_name", [$ay, $sem]);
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
$course = $_GET['course'] ?? '';
$q = trim($_GET['search'] ?? '');
$back = http_build_query(array_filter(['ay' => $ay, 'sem' => $sem, 'course' => $course, 'search' => $q]));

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
            'course' => $stu['course'] . ' ' . (int)$stu['year_level'] . '-' . $stu['section'],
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
if ($course) {
    $w[] = 's.course=?';
    $p[] = $course;
}
if ($q !== '') {
    $like = "%$q%";
    $w[] = '(s.student_id LIKE ? OR s.first_name LIKE ? OR s.last_name LIKE ?)';
    array_push($p, $like, $like, $like);
}
$where = 'WHERE ' . implode(' AND ', $w);

if (($_GET['export'] ?? '') === 'followup_csv') {
    $data = array_map(
        fn($s) => [$s['student_id'], $s['last_name'] . ', ' . $s['first_name'], $s['course'], $s['year_level'], $s['section'], $s['contact_number'] ?: '', $s['email'] ?: ''],
        fee_unpaid_students($ay, $sem)
    );
    export_csv('fee_followup_' . preg_replace('/[^A-Za-z0-9]/', '', $ay . $sem) . '.csv',
        ['Student ID', 'Student', 'Course', 'Year', 'Section', 'Contact Number', 'Email'], $data);
}

$allRows = rows("SELECT s.id, s.student_id, s.first_name, s.last_name, s.course, s.year_level, s.section,
                        f.id fee_id, f.status fee_status, f.amount fee_amount, f.date_paid, f.remarks
                 FROM students s
                 LEFT JOIN org_fee_payments f ON f.student_id=s.id AND f.academic_year=? AND f.semester=?
                 $where ORDER BY s.last_name, s.first_name", [$ay, $sem, ...$p]);

if (($_GET['export'] ?? '') === 'csv') {
    $data = array_map(function ($r) {
        $paid = $r['fee_status'] === 'Paid';
        return [$r['student_id'], $r['last_name'] . ', ' . $r['first_name'], $r['course'], $r['year_level'], $r['section'],
                $paid ? 'Paid' : 'Pending', $paid ? $r['fee_amount'] : '', $paid ? $r['date_paid'] : '', $paid ? ($r['remarks'] ?: '') : ''];
    }, $allRows);
    export_csv('org_fee_payments_' . preg_replace('/[^A-Za-z0-9]/', '', $ay . $sem) . '.csv',
        ['Student ID', 'Student', 'Course', 'Year', 'Section', 'Status', 'Amount', 'Date Paid', 'Remarks'], $data);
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
$total = $studentCount;
$list = array_slice($allRows, page_offset($per), $per);
$courses = courses_list();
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
require_once __DIR__ . '/../includes/header.php';
?>

<div class="row g-3 mb-4">
  <div class="col-12 col-xl-8">
    <div class="card section-card h-100">
      <div class="card-header"><i class="bi bi-upc-scan me-2 text-orange"></i><strong>ID Tap Station</strong>
        <span class="text-muted xsmall ms-auto">tap / scan / type a Student ID to look up and accept payment</span></div>
      <div class="card-body">
        <form id="feeScanForm" autocomplete="off">
          <?= csrf_field() ?>
          <div class="row g-2 mb-3">
            <div class="col-6 col-md-3"><label class="form-label xsmall fw-semibold text-uppercase text-muted">Posting Semester</label>
              <select class="form-select form-select-sm" id="feeSem">
                <?php foreach (['1st Semester', '2nd Semester'] as $s): ?><option <?= $sem === $s ? 'selected' : '' ?>><?= $s ?></option><?php endforeach; ?>
              </select></div>
            <div class="col-6 col-md-3"><label class="form-label xsmall fw-semibold text-uppercase text-muted">Academic Year</label>
              <select class="form-select form-select-sm" id="feeAy">
                <?php foreach ($ayList as $a): ?><option value="<?= e($a) ?>" <?= $ay === $a ? 'selected' : '' ?>><?= e($a) ?></option><?php endforeach; ?>
              </select></div>
            <div class="col-12 col-md-6"><label class="form-label xsmall fw-semibold text-uppercase text-muted">Session Feed</label>
              <div class="fee-feed" id="feeFeed"><span class="text-muted small">Accepted payments this session will appear here.</span></div></div>
          </div>
          <input type="text" id="feeScanInput" class="form-control scan-input" placeholder="Tap ID card here" autofocus>
          <button type="button" class="btn btn-outline-navy btn-sm mt-2" id="feeCamToggle"><i class="bi bi-camera-video"></i> Scan with camera</button>
          <div id="feeResult" class="mt-3"></div>
        </form>
        <div class="card section-card mt-3" id="feeCamCard" style="display:none">
          <div class="card-header py-2"><i class="bi bi-camera-video me-2 text-orange"></i><strong>Camera Scanner</strong>
            <button type="button" class="btn btn-sm btn-outline-danger ms-auto" id="feeCamStop"><i class="bi bi-x-lg"></i> Stop</button></div>
          <div class="card-body py-2">
            <div class="cam-box"><video id="feeCamVideo" autoplay playsinline muted></video></div>
            <canvas id="feeCamCanvas" class="d-none"></canvas>
            <div class="cam-status mt-2" id="feeCamStatus"></div>
          </div>
        </div>
      </div>
    </div>
  </div>
  <div class="col-12 col-xl-4">
    <div class="row g-3 h-100">
      <div class="col-12">
        <div class="fin-hero h-100">
          <div class="fin-hero-label">Org Fee Collection<span><?= e($sem) ?> &middot; AY <?= e($ay) ?> &middot; <?= money($fee) ?> per student</span></div>
          <div class="fin-hero-value"><?= money($paidTotal) ?></div>
          <div class="fin-hero-split">
            <div><span>Expected</span><strong><?= money($expected) ?></strong></div>
            <div class="fin-hero-bar"></div>
            <div><span>Collected</span><strong><?= $collectRate ?>%</strong></div>
          </div>
        </div>
      </div>
      <div class="col-12">
        <div class="card fin-fee h-100"><div class="card-body d-flex flex-column justify-content-center">
          <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
            <span class="stat-label">Collection Progress</span>
            <span class="ms-auto small fw-semibold text-navy"><?= $paidCount ?> of <?= $studentCount ?> paid</span>
          </div>
          <div class="fin-fee-bar mb-3"><div style="width:<?= min(100, $collectRate) ?>%"></div></div>
          <div class="row g-2 mb-2">
            <div class="col-6"><div class="p-2 rounded summary-box text-center"><div class="xsmall text-muted">PAID</div><div class="fw-bold text-success"><?= $paidCount ?></div></div></div>
            <div class="col-6"><div class="p-2 rounded summary-box text-center"><div class="xsmall text-muted">PENDING</div><div class="fw-bold" style="color:#b8860b;"><?= $pendingCount ?></div></div></div>
          </div>
          <div class="xsmall text-muted border-top pt-2">Accepted today: <strong><?= $todayCount ?></strong> payment(s) &middot; <strong><?= money($todayTotal) ?></strong></div>
        </div></div>
      </div>
    </div>
  </div>
</div>

<div class="card section-card mb-3"><div class="card-body">
  <form class="row g-2 align-items-end" method="get">
    <div class="col-6 col-md-2"><label class="form-label small fw-semibold">Academic Year</label>
      <select name="ay" class="form-select form-select-sm">
        <?php foreach ($ayList as $a): ?><option value="<?= e($a) ?>" <?= $ay === $a ? 'selected' : '' ?>><?= e($a) ?></option><?php endforeach; ?>
      </select></div>
    <div class="col-6 col-md-2"><label class="form-label small fw-semibold">Semester</label>
      <select name="sem" class="form-select form-select-sm">
        <?php foreach (['1st Semester', '2nd Semester'] as $s): ?><option <?= $sem === $s ? 'selected' : '' ?>><?= $s ?></option><?php endforeach; ?>
      </select></div>
    <div class="col-6 col-md-2"><label class="form-label small fw-semibold">Course</label>
      <select name="course" class="form-select form-select-sm"><option value="">All</option>
        <?php foreach ($courses as $c): ?><option value="<?= e($c) ?>" <?= $course === $c ? 'selected' : '' ?>><?= e($c) ?></option><?php endforeach; ?>
      </select></div>
    <div class="col-6 col-md-3"><label class="form-label small fw-semibold">Search Student</label>
      <input type="text" name="search" class="form-control form-control-sm" value="<?= e($q) ?>" placeholder="ID or name"></div>
    <div class="col-12 col-md-3 d-flex gap-2">
      <button class="btn btn-orange btn-sm flex-fill"><i class="bi bi-funnel"></i> Apply</button>
      <a class="btn btn-outline-navy btn-sm" href="<?= u('finance/fees.php?' . ($back ? $back . '&' : '') . 'export=csv') ?>"><i class="bi bi-download"></i> CSV</a>
    </div>
  </form>
</div></div>

<div class="card section-card">
  <div class="card-header"><i class="bi bi-cash-coin me-2 text-orange"></i><strong>Student Fee Status &mdash; <?= e($sem) ?>, AY <?= e($ay) ?></strong>
    <span class="text-muted small ms-2"><?= $studentCount ?> active student(s)</span></div>
  <div class="table-responsive"><table class="table table-hover align-middle mb-0">
    <thead><tr><th>Student ID</th><th>Name</th><th>Course / Yr&ndash;Sec</th><th>Status</th><th class="text-end">Amount</th><th>Date</th><th>Remarks</th><th class="text-end">Actions</th></tr></thead>
    <tbody>
    <?php if (!$list): ?><tr><td colspan="8" class="text-center text-muted small py-4">No students match the filters.</td></tr><?php endif; ?>
    <?php foreach ($list as $r): $isPaid = $r['fee_status'] === 'Paid'; ?>
      <tr>
        <td class="small fw-semibold text-navy"><?= e($r['student_id']) ?></td>
        <td class="small"><?= e($r['last_name'] . ', ' . $r['first_name']) ?></td>
        <td class="small"><?= e($r['course'] . ' ' . $r['year_level'] . '–' . $r['section']) ?></td>
        <td><?= badge($isPaid ? 'Paid' : 'Pending') ?></td>
        <td class="small text-end fw-semibold"><?= $isPaid ? money($r['fee_amount']) : '—' ?></td>
        <td class="small"><?= $isPaid && $r['date_paid'] ? d_fmt($r['date_paid']) : '—' ?></td>
        <td class="small text-muted"><?= e($isPaid ? ($r['remarks'] ?: '—') : '—') ?></td>
        <td class="text-end">
          <?php if ($canManage && $isPaid): ?>
          <form method="post" class="d-inline" data-confirm="Remove the paid record for <?= e($r['student_id']) ?>? The student goes back to Pending.">
            <?= csrf_field() ?><input type="hidden" name="action" value="undo"><input type="hidden" name="fee_id" value="<?= (int)$r['fee_id'] ?>">
            <button class="btn btn-sm btn-outline-danger" title="Undo"><i class="bi bi-arrow-counterclockwise"></i></button>
          </form>
          <?php elseif ($canManage): ?>
          <button class="btn btn-sm btn-orange" data-bs-toggle="modal" data-bs-target="#feeModal"
                  data-id="<?= (int)$r['id'] ?>" data-name="<?= e($r['student_id'] . ' — ' . $r['first_name'] . ' ' . $r['last_name']) ?>"><i class="bi bi-cash"></i> Record Payment</button>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <div class="card-footer d-flex justify-content-between align-items-center bg-white">
    <span class="small text-muted">Page <?= page_num() ?> of <?= max(1, (int)ceil($total / $per)) ?></span>
    <?= pagination($total, $per, page_num(), array_filter(['ay' => $ay, 'sem' => $sem, 'course' => $course, 'search' => $q])) ?>
  </div>
</div>

<?php if ($canManage): ?>
<div class="card section-card mt-3">
  <div class="card-header d-flex flex-wrap align-items-center gap-2">
    <i class="bi bi-person-rolodex me-1 text-orange"></i><strong>Collections Follow-up</strong>
    <span class="text-muted small"><?= count($unpaidList) ?> student(s) have not paid <?= e($sem) ?>, AY <?= e($ay) ?> (<?= money($unpaidTotal) ?> outstanding)</span>
    <div class="ms-auto d-flex gap-2">
      <a class="btn btn-sm btn-outline-navy" href="<?= u('finance/fees.php?' . ($back ? $back . '&' : '') . 'export=followup_csv') ?>"><i class="bi bi-download"></i> Export List</a>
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
  <div class="table-responsive"><table class="table table-sm table-hover align-middle mb-0">
    <thead><tr><th>Student ID</th><th>Name</th><th>Course / Yr&ndash;Sec</th><th>Contact Number</th><th>Email</th></tr></thead>
    <tbody>
    <?php if (!$unpaidList): ?><tr><td colspan="5" class="text-center text-muted small py-3">Every active student has paid for this semester.</td></tr><?php endif; ?>
    <?php foreach ($unpaidList as $s): ?>
      <tr>
        <td class="small fw-semibold text-navy"><?= e($s['student_id']) ?></td>
        <td class="small"><?= e($s['last_name'] . ', ' . $s['first_name']) ?></td>
        <td class="small"><?= e($s['course'] . ' ' . $s['year_level'] . '–' . $s['section']) ?></td>
        <td class="small"><?= e($s['contact_number'] ?: '—') ?></td>
        <td class="small"><?= e($s['email'] ?: '—') ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>
<?php endif; ?>

<div class="card section-card mt-3">
  <div class="card-header"><i class="bi bi-clock-history me-2 text-orange"></i><strong>Payment History &mdash; AY <?= e($ay) ?> (both semesters)</strong></div>
  <div class="table-responsive"><table class="table table-sm table-hover align-middle mb-0">
    <thead><tr><th>Date Paid</th><th>Student</th><th>Semester</th><th>Status</th><th class="text-end">Amount</th><th>Linked Transaction</th><th>Recorded By</th><th>Remarks</th></tr></thead>
    <tbody>
    <?php if (!$history): ?><tr><td colspan="8" class="text-center text-muted small py-4">No payments recorded for this academic year.</td></tr><?php endif; ?>
    <?php foreach ($history as $h): ?>
      <tr>
        <td class="small"><?= d_fmt($h['date_paid']) ?></td>
        <td class="small fw-semibold"><?= e($h['sidno'] . ' — ' . $h['last_name'] . ', ' . $h['first_name']) ?></td>
        <td class="small"><?= e($h['semester']) ?></td>
        <td><?= badge($h['status']) ?></td>
        <td class="small text-end fw-semibold"><?= money($h['amount']) ?></td>
        <td class="small"><?= $h['reference_number'] ? e($h['reference_number']) : '<span class="text-muted">—</span>' ?></td>
        <td class="small text-muted"><?= e($h['recBy'] ?: '—') ?></td>
        <td class="small text-muted"><?= e($h['remarks'] ?: '—') ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>

<?php if ($canManage): ?>
<div class="modal fade" id="feeModal" tabindex="-1"><div class="modal-dialog"><div class="modal-content">
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="pay"><input type="hidden" name="student_id" id="feeMId">
    <div class="modal-header"><h6 class="modal-title">Record Org Fee Payment</h6><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
    <div class="modal-body">
      <p class="small fw-semibold text-navy mb-3" id="feeMName"></p>
      <div class="row g-2">
        <div class="col-6"><label class="form-label small fw-semibold">Semester</label>
          <select name="semester" class="form-select form-select-sm">
            <?php foreach (['1st Semester', '2nd Semester'] as $s): ?><option <?= $sem === $s ? 'selected' : '' ?>><?= $s ?></option><?php endforeach; ?>
          </select></div>
        <div class="col-6"><label class="form-label small fw-semibold">Academic Year</label>
          <input type="text" name="academic_year" class="form-control form-control-sm" value="<?= e($ay) ?>" required></div>
        <div class="col-6"><label class="form-label small fw-semibold">Amount</label>
          <input type="number" step="0.01" min="0.01" name="amount" class="form-control form-control-sm" value="<?= e($fee) ?>" required></div>
        <div class="col-6"><label class="form-label small fw-semibold">Date Paid</label>
          <input type="date" name="date_paid" class="form-control form-control-sm" value="<?= date('Y-m-d') ?>"></div>
        <div class="col-12"><label class="form-label small fw-semibold">Remarks</label>
          <input type="text" name="remarks" class="form-control form-control-sm" placeholder="e.g., paid in cash to the Treasurer"></div>
        <div class="col-12">
          <div class="form-check">
            <input class="form-check-input" type="checkbox" name="create_txn" value="1" id="createTxn" checked>
            <label class="form-check-label small" for="createTxn">Also create an income transaction (Organization Fee, submitted for verification)</label>
          </div>
        </div>
      </div>
    </div>
    <div class="modal-footer py-2">
      <button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Cancel</button>
      <button class="btn btn-orange btn-sm"><i class="bi bi-cash"></i> Save Payment</button>
    </div>
  </form>
</div></div></div>
<?php endif; ?>

<script src="https://cdn.jsdelivr.net/npm/jsqr@1.4.0/dist/jsQR.js"></script>
<script>
(function () {
  var form = document.getElementById('feeScanForm'),
      input = document.getElementById('feeScanInput'),
      result = document.getElementById('feeResult'),
      feed = document.getElementById('feeFeed'),
      token = form.querySelector('input[name=_token]').value,
      endpoint = '<?= u('finance/fees.php') ?>',
      busy = false;

  function esc(value) {
    var map = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };
    return String(value == null ? '' : value).replace(/[&<>"']/g, function (c) { return map[c]; });
  }

  function showError(message, icon) {
    result.innerHTML = '<div class="alert alert-danger py-2 small"><i class="bi ' + icon + ' me-1"></i>' + esc(message) + '</div>';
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

  function statusChip(status) {
    var tone = status === 'Paid' ? 'success' : 'warning';
    return '<span class="badge badge-soft-' + tone + ' rounded-pill">' + esc(status) + '</span>';
  }

  function allTime(d) {
    return 'All-time: ' + esc(d.paid_semesters) + ' semester(s) paid, &#8369; ' + esc(d.total_paid) + ' total.';
  }

  function paidBody(d) {
    return '<div class="fee-found-body">Paid <strong>&#8369; ' + esc(d.amount) + '</strong> on ' + esc(d.date_paid)
      + (d.remarks ? ' &middot; ' + esc(d.remarks) : '')
      + '<div class="xsmall text-muted mt-1">' + allTime(d) + '</div></div>';
  }

  function pendingBody(d) {
    return '<div class="fee-found-body">'
      + '<div class="row g-2 align-items-end">'
      + '<div class="col-6 col-md-3"><label class="form-label xsmall fw-semibold text-uppercase text-muted mb-1">Amount</label>'
      + '<input type="number" step="0.01" min="0.01" class="form-control form-control-sm" id="feeAmt" value="' + esc(d.due) + '"></div>'
      + '<div class="col-6 col-md-4"><label class="form-label xsmall fw-semibold text-uppercase text-muted mb-1">Remarks</label>'
      + '<input type="text" class="form-control form-control-sm" id="feeRem" placeholder="optional"></div>'
      + '<div class="col-12 col-md-5 d-flex gap-2 justify-content-md-end">'
      + '<button type="button" class="btn btn-orange btn-sm flex-fill flex-md-none" id="feeAccept"><i class="bi bi-cash"></i> Accept Payment</button>'
      + '</div></div>'
      + '<div class="form-check mt-2"><input class="form-check-input" type="checkbox" id="feeTxn" checked>'
      + '<label class="form-check-label xsmall" for="feeTxn">Also create an income transaction for verification</label></div>'
      + '<div class="xsmall text-muted mt-1">Due: &#8369; ' + esc(d.due) + ' &middot; ' + allTime(d) + '</div></div>';
  }

  function renderStudent(d) {
    result.innerHTML = '<div class="fee-found">'
      + '<div class="fee-found-head"><span class="avatar-lg" style="width:46px;height:46px;font-size:1rem;">' + esc(d.name.charAt(0)) + '</span>'
      + '<div class="min-w-0"><div class="fee-found-name">' + esc(d.name) + '</div>'
      + '<div class="xsmall text-muted">' + esc(d.sid) + ' &middot; ' + esc(d.course) + ' &middot; ' + esc(d.position) + '</div></div>'
      + '<div class="ms-auto text-end">' + statusChip(d.status) + '<div class="xsmall text-muted mt-1">' + esc(d.sem) + ', AY ' + esc(d.ay) + '</div></div></div>'
      + (d.status === 'Paid' ? paidBody(d) : pendingBody(d)) + '</div>';

    var accept = document.getElementById('feeAccept');
    if (!accept) return;
    accept.addEventListener('click', function () {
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
    });
  }

  function renderReceipt(res) {
    result.innerHTML = '<div class="fee-receipt">'
      + '<div class="fee-receipt-title">Payment Accepted</div>'
      + '<div class="fw-bold text-navy fs-5">' + esc(res.name) + '</div>'
      + '<div class="small">' + esc(res.sid) + ' &middot; ' + esc(res.sem) + ', AY ' + esc(res.ay) + '</div>'
      + '<div class="fs-4 fw-bold text-success my-1">&#8369; ' + esc(res.amount) + '</div>'
      + '<div class="xsmall text-muted">' + esc(res.date) + ' &middot; ' + esc(res.time)
      + (res.txn ? ' &middot; Transaction ' + esc(res.txn) + ' submitted for verification' : ' &middot; no transaction created') + '</div>'
      + '</div>';
  }

  function addFeed(res) {
    if (feed.querySelector('span.text-muted')) feed.innerHTML = '';
    var item = document.createElement('div');
    item.className = 'fee-feed-item';
    item.innerHTML = '<i class="bi bi-check-circle-fill text-success"></i><span class="fw-semibold text-navy">' + esc(res.sid) + '</span> '
      + esc(res.name) + ' &mdash; &#8369; ' + esc(res.amount) + ' (' + esc(res.sem) + ')';
    feed.prepend(item);
  }

  function doLookup() {
    var value = input.value.trim();
    if (!value) return;
    result.innerHTML = '<div class="text-muted small py-2"><span class="spinner-border spinner-border-sm me-1"></span> Looking up ' + esc(value) + '...</div>';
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

  var camBtn = document.getElementById('feeCamToggle'),
      camCard = document.getElementById('feeCamCard'),
      camVideo = document.getElementById('feeCamVideo'),
      camCanvas = document.getElementById('feeCamCanvas'),
      camStatus = document.getElementById('feeCamStatus'),
      camStream = null,
      camFrame = null;

  function camReset() {
    camBtn.innerHTML = '<i class="bi bi-camera-video"></i> Scan with camera';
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
      camStatus.textContent = 'Camera active — hold the ID card QR in front of the camera.';
      camFrame = requestAnimationFrame(camTick);
    }).catch(function () {
      camStatus.textContent = 'Could not access the camera.';
      camReset();
    });
  });

  document.getElementById('feeCamStop').addEventListener('click', camStop);

  var feeModal = document.getElementById('feeModal');
  if (feeModal) {
    feeModal.addEventListener('show.bs.modal', function (e) {
      document.getElementById('feeMId').value = e.relatedTarget.dataset.id;
      document.getElementById('feeMName').textContent = e.relatedTarget.dataset.name;
    });
  }
})();
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>