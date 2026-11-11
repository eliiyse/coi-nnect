<?php
require_once __DIR__ . '/../includes/auth.php';
require_permission('finance.verify');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $t = row('SELECT * FROM financial_transactions WHERE id=?', [(int)($_POST['id'] ?? 0)]);
    $decide = ($_POST['decide'] ?? '') === 'verify' ? 'Verified' : 'Rejected';
    $remarks = trim($_POST['remarks'] ?? '') ?: ($decide === 'Verified' ? 'Verified.' : 'Rejected.');

    $canDecide = true;
    $blockMsg = '';
    $creatorRole = null;

    if (!$t) {
        flash('danger', 'Transaction not found.');
        redirect(u('finance/verification.php'));
    }

    if ($t['status'] !== 'Submitted') {
        flash('warning', 'This transaction is no longer awaiting verification.');
        redirect(u('finance/verification.php'));
    }

    if ($t['created_by']) {
        $creatorRole = scalar('SELECT r.name FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ?', [$t['created_by']]);
    }

    if ($creatorRole === 'audit_officer' && ($_SESSION['role'] ?? '') === 'audit_officer' && !can('system.manage')) {
        $canDecide = false;
        $blockMsg = 'Segregation of duties: this transaction was recorded by an Audit Officer, so only the Administrator (President) can verify it.';
    }
    if ($canDecide && (int)$t['created_by'] === (int)$_SESSION['user_id'] && !can('system.manage')) {
        $canDecide = false;
        $blockMsg = 'You cannot verify or reject a transaction you created yourself.';
    }

    if (!$canDecide) {
        log_activity('Blocked verification attempt', 'Finance', (int)$t['id'], ($_SESSION['username'] ?? '') . ' tried to decide on ' . $t['reference_number'] . ' — ' . $blockMsg);
        flash('danger', $blockMsg);
        redirect(u('finance/verification.php'));
    }

    try {
        $pdo = db();
        $pdo->beginTransaction();

        $pdo->prepare('UPDATE financial_transactions SET status=?, verified_by=?, verification_date=NOW(), verification_remarks=? WHERE id=? AND status=\'Submitted\'')
            ->execute([$decide, $_SESSION['user_id'], $remarks, $t['id']]);

        $pdo->prepare('INSERT INTO financial_verifications (transaction_id, action, user_id, remarks) VALUES (?,?,?,?)')
            ->execute([$t['id'], $decide, $_SESSION['user_id'], $remarks]);

        $pdo->prepare('UPDATE financial_receipts SET status=? WHERE transaction_id=?')
            ->execute([$decide, $t['id']]);

        $pdo->commit();
    } catch (Throwable $ex) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Verification failed: ' . $ex->getMessage());
        flash('danger', 'Could not save the decision: ' . $ex->getMessage());
        redirect(u('finance/verification.php'));
    }

    try {
        log_activity($decide . ' transaction', 'Finance', (int)$t['id'], $t['reference_number'] . ' — ' . $remarks);
        if ($t['created_by']) {
            notify(null, (int)$t['created_by'], 'Transaction ' . strtolower($decide), $t['reference_number'] . ' — ' . $remarks,
                   $decide === 'Verified' ? 'bi-check-circle' : 'bi-x-circle', 'finance/transactions.php');
        }
        if ($creatorRole === 'audit_officer') {
            notify('admin', null, 'Audit-recorded transaction ' . strtolower($decide), $t['reference_number'] . ' was ' . strtolower($decide) . ' by ' . ($_SESSION['username'] ?? '') . '.', 'bi-patch-check', 'finance/transactions.php');
        }
    } catch (Throwable $ex) {
        error_log('Verification notify failed: ' . $ex->getMessage());
    }

    flash('success', 'Transaction ' . strtolower($decide) . ' successfully.');
    redirect(u('finance/verification.php'));
}

$q = trim($_GET['q'] ?? '');
$w = [];
$p = [];
if ($q !== '') {
    $like = "%$q%";
    $w[] = '(t.reference_number LIKE ? OR t.description LIKE ? OR t.payee_source LIKE ?)';
    array_push($p, $like, $like, $like);
}
$cond = $w ? ' AND ' . implode(' AND ', $w) : '';

if (($_GET['export'] ?? '') === 'csv') {
    $data = array_map(fn($r) => [$r['reference_number'], $r['transaction_date'], $r['transaction_type'], $r['catName'], $r['amount'], $r['status']],
        rows("SELECT t.*, c.name catName FROM financial_transactions t
              JOIN financial_categories c ON c.id=t.category_id
              WHERE t.status='Submitted' $cond ORDER BY t.transaction_date ASC", $p));
    export_csv('pending_verifications.csv', ['Reference','Date','Type','Category','Amount','Status'], $data);
}

$queue = rows("SELECT t.*, c.name catName, u.username creator, r.name creator_role
               FROM financial_transactions t
               JOIN financial_categories c ON c.id=t.category_id
               LEFT JOIN users u ON u.id=t.created_by
               LEFT JOIN roles r ON r.id=u.role_id
               WHERE t.status='Submitted' $cond
               ORDER BY t.transaction_date ASC", $p);

$history = rows("SELECT v.*, t.reference_number, t.description, t.amount, u.username actor
                 FROM financial_verifications v
                 JOIN financial_transactions t ON t.id=v.transaction_id
                 LEFT JOIN users u ON u.id=v.user_id" . ($q !== '' ? " WHERE t.reference_number LIKE ? OR v.remarks LIKE ?" : '') . "
                 ORDER BY v.created_at DESC LIMIT 30", $q !== '' ? ["%$q%", "%$q%"] : []);

$isAuditOnly = ($_SESSION['role'] ?? '') === 'audit_officer' && !can('system.manage');
$page_title = 'Financial Verification';
require_once __DIR__ . '/../includes/header.php';
?>

<?php if ($isAuditOnly): ?>
<div class="alert alert-info small d-flex align-items-start gap-2"><i class="bi bi-shield-lock fs-5 flex-shrink-0"></i>
  <div><strong>Segregation of duties is enforced.</strong> Transactions recorded by Audit Officers can only be verified by the Administrator (President) — you will see them below marked <em>"Admin verification required"</em>, without decision buttons. You may still verify entries recorded by Finance Officers.</div></div>
<?php endif; ?>

<div class="card section-card mb-3">
  <div class="card-header d-flex flex-column flex-md-row flex-wrap align-items-md-center gap-2">
    <div class="d-flex align-items-center gap-2">
      <i class="bi bi-hourglass-split me-1 text-orange"></i><strong>Awaiting Verification</strong>
      <span class="badge badge-soft-warning rounded-pill"><?= count($queue) ?></span>
    </div>
    <form class="d-flex flex-column flex-sm-row gap-2 ms-md-auto flex-grow-1 flex-md-grow-0" method="get">
      <input type="text" name="q" class="form-control form-control-sm flex-grow-1" placeholder="Search reference or description" value="<?= e($q) ?>">
      <button class="btn btn-orange btn-sm text-nowrap flex-shrink-0"><i class="bi bi-search"></i> Search</button>
      <?php if ($q !== ''): ?><a class="btn btn-outline-navy btn-sm flex-shrink-0" href="<?= u('finance/verification.php') ?>"><i class="bi bi-x-lg"></i></a><?php endif; ?>
    </form>
  </div>
  <div class="table-responsive"><table class="table table-hover align-middle mb-0">
    <thead><tr><th>Reference</th><th>Date</th><th class="d-none d-lg-table-cell">Type</th><th class="d-none d-lg-table-cell">Category</th><th>Description</th><th class="text-end">Amount</th><th class="d-none d-lg-table-cell">Submitted By</th><th>Status</th><th class="text-end">Actions</th></tr></thead>
    <tbody>
    <?php if (!$queue): ?>
      <tr><td colspan="9" class="text-center text-muted small py-4"><?= $q !== '' ? 'No submitted transactions match "' . e($q) . '".' : 'The verification queue is clear — nothing is awaiting review.' ?></td></tr>
    <?php endif; ?>
    <?php foreach ($queue as $t):
        $blockedForViewer = $isAuditOnly && $t['creator_role'] === 'audit_officer';
    ?>
      <tr>
        <td class="small fw-semibold text-navy"><?= e($t['reference_number']) ?></td>
        <td class="small"><?= d_fmt($t['transaction_date']) ?></td>
        <td class="d-none d-lg-table-cell"><?= badge($t['transaction_type']) ?></td>
        <td class="small d-none d-lg-table-cell"><?= e($t['catName']) ?></td>
        <td class="small"><?= e($t['description']) ?><div class="xsmall text-muted">Receipt: <?= e($t['receipt_ref'] ?: 'none attached') ?><?= $t['supporting_doc_ref'] ? ' · Doc: ' . e($t['supporting_doc_ref']) : '' ?></div><div class="xsmall text-muted d-lg-none"><?= e($t['transaction_type']) ?> · <?= e($t['catName']) ?> · <?= e($t['creator'] ?: '—') ?></div></td>
        <td class="small text-end fw-bold text-nowrap <?= $t['transaction_type'] === 'Income' ? 'text-success' : 'text-danger' ?>"><?= money($t['amount']) ?></td>
        <td class="small text-muted d-none d-lg-table-cell"><?= e($t['creator'] ?: '—') ?></td>
        <td>
          <?php if ($blockedForViewer): ?>
            <span class="badge badge-soft-secondary rounded-pill text-wrap" title="Only the Administrator can verify audit-recorded transactions"><i class="bi bi-person-lock me-1"></i>Admin verification required</span>
          <?php else: ?>
            <?= badge($t['status']) ?>
          <?php endif; ?>
        </td>
        <td class="text-end">
          <?php if ($blockedForViewer): ?>
            <span class="text-muted xsmall">Blocked for you</span>
          <?php else: ?>
            <div class="d-flex flex-column flex-sm-row gap-1 justify-content-end">
            <button type="button" class="btn btn-sm btn-success text-nowrap js-decide"
                    data-id="<?= (int)$t['id'] ?>" data-ref="<?= e($t['reference_number']) ?>" data-decide="verify"><i class="bi bi-check-lg"></i> Verify</button>
            <button type="button" class="btn btn-sm btn-outline-danger text-nowrap js-decide"
                    data-id="<?= (int)$t['id'] ?>" data-ref="<?= e($t['reference_number']) ?>" data-decide="reject"><i class="bi bi-x-lg"></i> Reject</button>
            </div>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php if ($queue): ?>
  <div class="card-footer bg-white d-grid d-sm-flex justify-content-sm-end">
    <a class="btn btn-sm btn-outline-navy" href="<?= u('finance/verification.php?export=csv' . ($q !== '' ? '&q=' . urlencode($q) : '')) ?>"><i class="bi bi-download"></i> Export Queue (CSV)</a>
  </div>
  <?php endif; ?>
</div>

<div class="card section-card">
  <div class="card-header d-flex flex-wrap align-items-center gap-1"><i class="bi bi-clock-history me-2 text-orange"></i><strong>Verification History</strong>
    <span class="text-muted small ms-auto">Latest 30 actions</span></div>
  <div class="table-responsive"><table class="table table-hover align-middle mb-0">
    <thead><tr><th>Date</th><th>Reference</th><th class="text-end">Amount</th><th>Action</th><th class="d-none d-md-table-cell">By</th><th class="d-none d-md-table-cell">Remarks</th></tr></thead>
    <tbody>
    <?php if (!$history): ?><tr><td colspan="6" class="text-center text-muted small py-4">No verification actions recorded yet.</td></tr><?php endif; ?>
    <?php foreach ($history as $h): ?>
      <tr><td class="small text-nowrap"><?= dt_fmt($h['created_at']) ?></td>
          <td class="small fw-semibold text-navy"><?= e($h['reference_number']) ?><div class="xsmall text-muted fw-normal"><?= e($h['description']) ?></div><div class="xsmall text-muted fw-normal d-md-none"><?= e($h['actor'] ?: '—') ?> · <?= e($h['remarks'] ?: '—') ?></div></td>
          <td class="small text-end text-nowrap"><?= money($h['amount']) ?></td>
          <td><?= badge($h['action']) ?></td>
          <td class="small d-none d-md-table-cell"><?= e($h['actor'] ?: '—') ?></td>
          <td class="small text-muted d-none d-md-table-cell"><?= e($h['remarks'] ?: '—') ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>

<div class="modal fade" id="decideModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable"><div class="modal-content">
  <form method="post" action="<?= u('finance/verification.php') ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="id" id="dmId"><input type="hidden" name="decide" id="dmDecide">
    <div class="modal-header"><h6 class="modal-title" id="dmTitle">Verify Transaction</h6><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
    <div class="modal-body">
      <p class="small mb-2" id="dmRef"></p>
      <label class="form-label small fw-semibold">Remarks (recorded in the audit log)</label>
      <input type="text" name="remarks" class="form-control" placeholder="e.g., verified against the official receipt">
    </div>
    <div class="modal-footer py-2 d-grid gap-2 d-sm-flex justify-content-sm-end">
      <button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Cancel</button>
      <button type="submit" class="btn btn-sm btn-success" id="dmSubmit">Verify</button>
    </div>
  </form>
</div></div></div>

<script>
(function () {
  var modalEl = document.getElementById('decideModal');
  document.body.appendChild(modalEl);

  function openFor(btn) {
    document.getElementById('dmId').value = btn.dataset.id;
    document.getElementById('dmDecide').value = btn.dataset.decide;
    var refEl = document.getElementById('dmRef');
    refEl.textContent = 'Transaction ';
    var strong = document.createElement('strong');
    strong.textContent = btn.dataset.ref;
    refEl.appendChild(strong);
    var isVerify = btn.dataset.decide === 'verify';
    document.getElementById('dmTitle').textContent = isVerify ? 'Verify Transaction' : 'Reject Transaction';
    var submit = document.getElementById('dmSubmit');
    submit.className = 'btn btn-sm ' + (isVerify ? 'btn-success' : 'btn-danger');
    submit.textContent = isVerify ? 'Verify' : 'Reject';
    bootstrap.Modal.getOrCreateInstance(modalEl).show();
  }

  document.querySelectorAll('.js-decide').forEach(function (btn) {
    btn.addEventListener('click', function () { openFor(btn); });
  });
})();
</script>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>