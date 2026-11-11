<?php
require_once __DIR__ . '/../includes/auth.php';
require_permission('finance.view');
 $canManage = can('finance.manage');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $canManage) {
    verify_csrf();
    $txn = row('SELECT * FROM financial_transactions WHERE id=?', [(int)$_POST['transaction_id']]);
    $num = trim($_POST['receipt_number'] ?? '');
    $rRef = trim($_POST['receipt_reference'] ?? '');
    if (!$txn || $num === '') { flash('danger', 'A transaction and receipt number are required.'); }
    elseif (is_taken('financial_receipts', 'receipt_number', $num)) { flash('danger', 'Receipt number "' . e($num) . '" is already recorded on another receipt.'); }
    elseif ($rRef !== '' && is_taken('financial_receipts', 'receipt_reference', $rRef)) { flash('danger', 'Receipt reference "' . e($rRef) . '" is already recorded on another receipt.'); }
    else {
        db()->prepare('INSERT INTO financial_receipts (receipt_number, transaction_id, receipt_date, amount, issued_to, receipt_reference, status, remarks, created_by) VALUES (?,?,?,?,?,?,?,?,?)')
           ->execute([$num, $txn['id'], $_POST['receipt_date'] ?: date('Y-m-d'), (float)$_POST['amount'],
                      trim($_POST['issued_to'] ?? ''), trim($_POST['receipt_reference'] ?? ''),
                      $txn['status'] === 'Verified' ? 'Verified' : 'Pending', trim($_POST['remarks'] ?? ''), $_SESSION['user_id']]);
        log_activity('Recorded receipt', 'Finance', (int)db()->lastInsertId(), $num . ' for ' . $txn['reference_number']);
        flash('success', 'Receipt successfully recorded.');
    }
    redirect(u('finance/receipts.php'));
}

 $q = trim($_GET['q'] ?? ''); $status = $_GET['status'] ?? '';
 $w = []; $p = [];
if ($q !== '') { $like = "%$q%"; $w[] = '(r.receipt_number LIKE ? OR r.issued_to LIKE ? OR t.reference_number LIKE ?)'; array_push($p, $like, $like, $like); }
if ($status) { $w[] = 'r.status=?'; $p[] = $status; }
 $where = $w ? 'WHERE ' . implode(' AND ', $w) : '';

if (($_GET['export'] ?? '') === 'csv') {
    $data = array_map(fn($r) => [$r['receipt_number'], $r['reference_number'], $r['receipt_date'], $r['amount'], $r['issued_to'], $r['receipt_reference'], $r['status'], $r['remarks']],
        rows("SELECT r.*, t.reference_number FROM financial_receipts r JOIN financial_transactions t ON t.id=r.transaction_id $where ORDER BY r.receipt_date DESC", $p));
    export_csv('receipts.csv', ['Receipt Number','Transaction','Date','Amount','Issued To / Received From','Reference','Status','Remarks'], $data);
}

 $per = 12;
 $total = (int)scalar("SELECT COUNT(*) FROM financial_receipts r JOIN financial_transactions t ON t.id=r.transaction_id $where", $p);
 $list = rows("SELECT r.*, t.reference_number, t.description, t.transaction_type FROM financial_receipts r
              JOIN financial_transactions t ON t.id=r.transaction_id $where ORDER BY r.receipt_date DESC, r.id DESC LIMIT $per OFFSET " . page_offset($per), $p);
 $txnOptions = rows("SELECT t.id, t.reference_number, t.description, t.transaction_type FROM financial_transactions t
                    WHERE t.status IN ('Submitted','Verified','Rejected') ORDER BY t.transaction_date DESC LIMIT 100");
 $showForm = $canManage && isset($_GET['add']);
 $page_title = 'Receipts';
require_once __DIR__ . '/../includes/header.php';
?>

<?php if ($showForm): ?>
<div class="card section-card mb-3">
  <div class="card-header"><i class="bi bi-receipt me-2 text-orange"></i><strong>Record Receipt / Supporting Document</strong>
    <a class="btn btn-sm btn-outline-navy ms-auto" href="<?= u('finance/receipts.php') ?>">Close</a></div>
  <div class="card-body">
    <form method="post" class="row g-3">
      <?= csrf_field() ?>
      <div class="col-md-3"><label class="form-label small fw-semibold">Receipt Number *</label>
        <input type="text" name="receipt_number" class="form-control form-control-sm" required placeholder="e.g., RCPT-0007"></div>
      <div class="col-md-3"><label class="form-label small fw-semibold">Transaction *</label>
        <select name="transaction_id" class="form-select form-select-sm" required>
          <?php foreach ($txnOptions as $t): ?><option value="<?= $t['id'] ?>"><?= e($t['reference_number'] . ' — ' . mb_substr($t['description'], 0, 40)) ?></option><?php endforeach; ?>
        </select></div>
      <div class="col-md-2"><label class="form-label small fw-semibold">Date</label>
        <input type="date" name="receipt_date" class="form-control form-control-sm" value="<?= date('Y-m-d') ?>"></div>
      <div class="col-md-2"><label class="form-label small fw-semibold">Amount *</label>
        <input type="number" step="0.01" min="0.01" name="amount" class="form-control form-control-sm" required></div>
      <div class="col-md-2"><label class="form-label small fw-semibold">Issued To / Received From</label>
        <input type="text" name="issued_to" class="form-control form-control-sm"></div>
      <div class="col-md-4"><label class="form-label small fw-semibold">Receipt Reference (OR no., invoice no., etc.)</label>
        <input type="text" name="receipt_reference" class="form-control form-control-sm"></div>
      <div class="col-md-8"><label class="form-label small fw-semibold">Remarks</label>
        <input type="text" name="remarks" class="form-control form-control-sm"></div>
      <div class="col-12 d-flex justify-content-end"><button class="btn btn-orange btn-sm"><i class="bi bi-check-lg"></i> Save Receipt</button></div>
    </form>
  </div>
</div>
<?php endif; ?>

<div class="card section-card">
  <div class="card-header d-flex flex-wrap align-items-center gap-2">
    <i class="bi bi-receipt me-1 text-orange"></i><strong>Receipts &amp; Supporting Documents</strong><span class="text-muted small"><?= $total ?> record(s)</span>
    <form class="d-flex flex-wrap align-items-center gap-2 ms-auto" method="get">
      <div class="input-group input-group-sm" style="width:230px">
        <input type="text" name="q" class="form-control" placeholder="Search receipts" value="<?= e($q) ?>">
        <button type="submit" class="btn btn-orange" title="Search"><i class="bi bi-search"></i></button>
      </div>
      <select name="status" class="form-select form-select-sm w-auto" onchange="this.form.submit()"><option value="">All statuses</option>
        <?php foreach (['Pending','Verified','Rejected'] as $st): ?><option <?= $status === $st ? 'selected' : '' ?>><?= $st ?></option><?php endforeach; ?>
      </select>
      <button type="submit" name="export" value="csv" class="btn btn-sm btn-outline-navy text-nowrap" title="Export CSV"><i class="bi bi-download me-1"></i>CSV</button>
    </form>
    <?php if ($canManage && !$showForm): ?><a class="btn btn-sm btn-orange text-nowrap" href="<?= u('finance/receipts.php?add=1') ?>"><i class="bi bi-plus-lg"></i> Record Receipt</a><?php endif; ?>
  </div>
  <div class="table-responsive"><table class="table table-hover align-middle mb-0">
    <thead><tr><th>Receipt No.</th><th>Transaction</th><th>Date</th><th class="text-end">Amount</th><th>Issued To / From</th><th>Reference</th><th>Status</th><th>Remarks</th></tr></thead>
    <tbody>
    <?php if (!$list): ?><tr><td colspan="8" class="text-center text-muted small py-4">No receipts recorded.</td></tr><?php endif; ?>
    <?php foreach ($list as $r): ?>
      <tr><td class="small fw-semibold text-navy"><?= e($r['receipt_number']) ?></td>
          <td class="small"><?= e($r['reference_number']) ?></td>
          <td class="small"><?= d_fmt($r['receipt_date']) ?></td>
          <td class="small text-end fw-bold"><?= money($r['amount']) ?></td>
          <td class="small"><?= e($r['issued_to'] ?: '—') ?></td>
          <td class="small"><?= e($r['receipt_reference'] ?: '—') ?></td>
          <td><?= badge($r['status']) ?></td>
          <td class="small text-muted"><?= e($r['remarks'] ?: '—') ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <div class="card-footer d-flex justify-content-between align-items-center bg-white">
    <span class="small text-muted">Page <?= page_num() ?> of <?= max(1, (int)ceil($total / $per)) ?></span>
    <?= pagination($total, $per, page_num(), array_filter(['q'=>$q,'status'=>$status])) ?>
  </div>
</div>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>