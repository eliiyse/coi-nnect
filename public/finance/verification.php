<?php
require_once __DIR__ . '/../../src/auth.php';
require_permission('finance.verify');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $t = row('SELECT * FROM financial_transactions WHERE id=?', [(int)($_POST['id'] ?? 0)]);
    $decide = ($_POST['decide'] ?? '') === 'verify' ? 'Verified' : 'Rejected';
    $remarks = trim((string)($_POST['remarks'] ?? ''));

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

    $remarksError = remarks_problem($remarks);
    if ($remarksError) {
        flash('danger', $remarksError);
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
                 ORDER BY v.created_at DESC LIMIT 100", $q !== '' ? ["%$q%", "%$q%"] : []);

$pendingIncome = 0.0;
$pendingExpense = 0.0;
$incomeCount = 0;
$expenseCount = 0;
foreach ($queue as $qt) {
    if ($qt['transaction_type'] === 'Income') { $pendingIncome += (float)$qt['amount']; $incomeCount++; }
    else { $pendingExpense += (float)$qt['amount']; $expenseCount++; }
}

$isAuditOnly = ($_SESSION['role'] ?? '') === 'audit_officer' && !can('system.manage');
$exportHref = u('finance/verification.php?export=csv' . ($q !== '' ? '&q=' . urlencode($q) : ''));
$page_title = 'Financial Verification';
require_once __DIR__ . '/../../src/header.php';
?>

<?php if ($isAuditOnly): ?>
<div class="alert alert-info small d-flex align-items-start gap-2"><i class="bi bi-shield-lock fs-5 flex-shrink-0"></i>
  <div><strong>Segregation of duties is enforced.</strong> Transactions recorded by Audit Officers can only be verified by the Administrator (President) — you will see them below marked <em>"Admin verification required"</em>, without decision buttons. You may still verify entries recorded by Finance Officers.</div></div>
<?php endif; ?>

<div class="vf-stats">
  <div class="vf-stat">
    <span class="vf-stat-icon vf-warn"><i class="bi bi-hourglass-split"></i></span>
    <div><strong><?= count($queue) ?></strong><span>Awaiting review</span></div>
  </div>
  <div class="vf-stat">
    <span class="vf-stat-icon vf-in"><i class="bi bi-arrow-down-left"></i></span>
    <div><strong><?= money($pendingIncome) ?></strong><span>Pending income (<?= $incomeCount ?>)</span></div>
  </div>
  <div class="vf-stat">
    <span class="vf-stat-icon vf-out"><i class="bi bi-arrow-up-right"></i></span>
    <div><strong><?= money($pendingExpense) ?></strong><span>Pending expenses (<?= $expenseCount ?>)</span></div>
  </div>
</div>

<div class="card section-card vf-card">
  <div class="vf-head">
    <div class="vf-tabs" role="tablist">
      <button type="button" class="vf-tab is-active" role="tab" data-vf-tab="queue"><i class="bi bi-hourglass-split"></i>Awaiting verification <span class="vf-count"><?= count($queue) ?></span></button>
      <button type="button" class="vf-tab" role="tab" data-vf-tab="history"><i class="bi bi-clock-history"></i>History <span class="vf-count"><?= count($history) ?></span></button>
    </div>
    <form class="vf-search" method="get">
      <input type="text" name="q" class="form-control form-control-sm" placeholder="Search reference or description" value="<?= e($q) ?>">
      <button class="btn btn-orange btn-sm text-nowrap"><i class="bi bi-search"></i> Search</button>
      <?php if ($q !== ''): ?><a class="btn btn-outline-navy btn-sm" href="<?= u('finance/verification.php') ?>" aria-label="Clear search"><i class="bi bi-x-lg"></i></a><?php endif; ?>
    </form>
  </div>

  <div class="vf-panel" data-vf-panel="queue">
    <?php if ($queue): ?>
    <div class="vf-toolbar">
      <div class="vf-pills" role="group" aria-label="Filter by type">
        <button type="button" class="is-active" data-vf-filter="all">All <span><?= count($queue) ?></span></button>
        <button type="button" data-vf-filter="Income">Income <span><?= $incomeCount ?></span></button>
        <button type="button" data-vf-filter="Expense">Expense <span><?= $expenseCount ?></span></button>
      </div>
      <?= tool_link($exportHref, 'Export CSV', 'bi-download', 'Export the verification queue as CSV') ?>
    </div>
    <?php endif; ?>
    <div class="table-responsive"><table class="table table-hover align-middle mb-0 vf-table">
      <thead><tr><th>Reference</th><th>Description</th><th class="d-none d-xl-table-cell">Submitted by</th><th class="text-end">Amount</th><th class="text-end">Actions</th></tr></thead>
      <tbody data-vf-list data-vf-size="8">
      <?php if (!$queue): ?>
        <tr class="vf-empty"><td colspan="5" class="text-center text-muted small py-5"><i class="bi bi-check2-circle d-block fs-3 mb-1"></i><?= $q !== '' ? 'No submitted transactions match "' . e($q) . '".' : 'The verification queue is clear. Nothing is awaiting review.' ?></td></tr>
      <?php endif; ?>
      <?php foreach ($queue as $t):
          $blockedForViewer = $isAuditOnly && $t['creator_role'] === 'audit_officer';
          $isIncome = $t['transaction_type'] === 'Income';
      ?>
        <tr class="vf-row" data-type="<?= e($t['transaction_type']) ?>">
          <td class="vf-ref"><span class="fw-semibold text-navy"><?= e($t['reference_number']) ?></span><div class="xsmall text-muted"><?= d_fmt($t['transaction_date']) ?></div></td>
          <td class="vf-desc">
            <div class="vf-desc-main" title="<?= e($t['description']) ?>"><?= e($t['description']) ?></div>
            <div class="vf-desc-sub xsmall text-muted">
              <span class="vf-type <?= $isIncome ? 'vf-type-in' : 'vf-type-out' ?>"><?= e($t['transaction_type']) ?></span>
              <?= e($t['catName']) ?>
              <span class="vf-sep">Receipt: <?= e($t['receipt_ref'] ?: 'none attached') ?><?= $t['supporting_doc_ref'] ? ', Doc: ' . e($t['supporting_doc_ref']) : '' ?></span>
              <span class="vf-sep vf-by-inline">By<?= e($t['creator'] ?: '—') ?></span>
            </div>
          </td>
          <td class="small text-muted d-none d-xl-table-cell"><?= e($t['creator'] ?: '—') ?></td>
          <td class="small text-end fw-bold text-nowrap <?= $isIncome ? 'text-success' : 'text-danger' ?>"><?= money($t['amount']) ?></td>
          <td class="text-end">
            <?php if ($blockedForViewer): ?>
              <span class="badge badge-soft-secondary rounded-pill text-wrap" title="Only the Administrator can verify audit-recorded transactions"><i class="bi bi-person-lock me-1"></i>Admin verification required</span>
            <?php else: ?>
              <div class="vf-actions">
                <button type="button" class="btn btn-sm btn-success text-nowrap js-decide" data-id="<?= (int)$t['id'] ?>" data-ref="<?= e($t['reference_number']) ?>" data-decide="verify"><i class="bi bi-check-lg"></i> Verify</button>
                <button type="button" class="btn btn-sm btn-outline-danger text-nowrap js-decide" data-id="<?= (int)$t['id'] ?>" data-ref="<?= e($t['reference_number']) ?>" data-decide="reject"><i class="bi bi-x-lg"></i> Reject</button>
              </div>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if ($queue): ?>
        <tr class="vf-none" hidden><td colspan="5" class="text-center text-muted small py-4">No transactions of this type are awaiting review.</td></tr>
      <?php endif; ?>
      </tbody>
    </table></div>
    <div class="vf-pager" data-vf-pager></div>
  </div>

  <div class="vf-panel" data-vf-panel="history" hidden>
    <div class="table-responsive"><table class="table table-hover align-middle mb-0 vf-table">
      <thead><tr><th>Date</th><th>Reference</th><th class="text-end">Amount</th><th>Action</th><th class="d-none d-md-table-cell">By</th><th class="d-none d-lg-table-cell">Remarks</th></tr></thead>
      <tbody data-vf-list data-vf-size="10">
      <?php if (!$history): ?><tr class="vf-empty"><td colspan="6" class="text-center text-muted small py-5">No verification actions recorded yet.</td></tr><?php endif; ?>
      <?php foreach ($history as $h): ?>
        <tr class="vf-row" data-type="all">
          <td class="small text-nowrap"><?= dt_fmt($h['created_at']) ?></td>
          <td class="vf-desc"><span class="fw-semibold text-navy small"><?= e($h['reference_number']) ?></span><div class="vf-desc-main xsmall text-muted" title="<?= e($h['description']) ?>"><?= e($h['description']) ?></div></td>
          <td class="small text-end text-nowrap"><?= money($h['amount']) ?></td>
          <td data-label="Action"><?= badge($h['action']) ?></td>
          <td class="small d-none d-md-table-cell"><?= e($h['actor'] ?: '—') ?></td>
          <td class="small text-muted d-none d-lg-table-cell vf-remarks" title="<?= e($h['remarks'] ?: '') ?>"><?= e($h['remarks'] ?: '—') ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <div class="vf-pager" data-vf-pager></div>
  </div>
</div>

<style>
.vf-stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: .85rem; margin-bottom: 1rem; }
.vf-stat { display: flex; align-items: center; gap: .85rem; padding: .85rem 1.1rem; border: 1px solid #e1e7ef; border-radius: 14px; background: #fff; }
.vf-stat-icon { display: grid; place-items: center; flex: 0 0 auto; width: 40px; height: 40px; border-radius: 12px; font-size: 1.1rem; }
.vf-stat-icon.vf-warn { background: #fff3e3; color: #d97a1a; }
.vf-stat-icon.vf-in { background: #e3f4ea; color: #2c8a56; }
.vf-stat-icon.vf-out { background: #fdeaea; color: #c43d36; }
.vf-stat strong { display: block; font-family: 'Bricolage Grotesque', sans-serif; font-size: 1.25rem; line-height: 1.15; color: #14243d; }
.vf-stat span { color: #7b8798; font-size: .78rem; }
.vf-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .75rem 1rem; padding: .75rem 1rem; border-bottom: 1px solid #e8edf3; }
.vf-tabs { display: flex; flex-wrap: wrap; gap: .35rem; }
.vf-tab { display: inline-flex; align-items: center; gap: .45rem; padding: .5rem .9rem; border: 0; border-radius: 10px; background: transparent; color: #5b6b84; font-size: .85rem; font-weight: 600; cursor: pointer; transition: background-color .15s ease, color .15s ease; }
.vf-tab:hover { background: #f1f4f8; color: #0b1f3a; }
.vf-tab.is-active { background: #0b1f3a; color: #fff; }
.vf-count { padding: .05rem .5rem; border-radius: 999px; background: rgba(11, 31, 58, .08); font-size: .72rem; }
.vf-tab.is-active .vf-count { background: rgba(255, 255, 255, .2); }
.vf-search { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; }
.vf-search .form-control { width: 260px; max-width: 100%; }
.vf-toolbar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .75rem; padding: .75rem 1rem; border-bottom: 1px solid #eef1f5; background: #fbfcfe; }
.vf-pills { display: flex; flex-wrap: wrap; gap: .4rem; }
.vf-pills button { display: inline-flex; align-items: center; gap: .4rem; padding: .3rem .8rem; border: 1px solid #dfe5ed; border-radius: 999px; background: #fff; color: #4a5a72; font-size: .8rem; font-weight: 600; cursor: pointer; }
.vf-pills button span { color: #8b97a8; font-weight: 700; }
.vf-pills button:hover { border-color: #c4ceda; }
.vf-pills button.is-active { border-color: #0b1f3a; background: #0b1f3a; color: #fff; }
.vf-pills button.is-active span { color: rgba(255, 255, 255, .7); }
.vf-table th { padding-top: .65rem; padding-bottom: .65rem; font-size: .74rem; white-space: nowrap; }
.vf-table td { padding-top: .6rem; padding-bottom: .6rem; }
.vf-ref { white-space: nowrap; font-size: .85rem; }
.vf-desc { max-width: 420px; }
.vf-desc-main { font-size: .85rem; overflow-wrap: anywhere; }
.vf-desc-sub { display: flex; flex-wrap: wrap; align-items: center; gap: .2rem .5rem; }
.vf-sep::before { content: ""; display: inline-block; width: 3px; height: 3px; margin-right: .5rem; border-radius: 50%; background: #b5bfcc; vertical-align: middle; }
.vf-type { padding: .05rem .5rem; border-radius: 999px; font-size: .68rem; font-weight: 700; }
.vf-type-in { background: #e3f4ea; color: #25804b; }
.vf-type-out { background: #fdeaea; color: #b53a34; }
.vf-actions { display: inline-flex; gap: .35rem; }
.vf-remarks { max-width: 260px; overflow-wrap: anywhere; }
.vf-by-inline { display: none; }
.vf-stat > div { min-width: 0; }
.vf-stat strong { overflow-wrap: anywhere; }
.vf-pager { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .6rem 1rem; padding: .7rem 1rem; border-top: 1px solid #eef1f5; background: #fbfcfe; border-radius: 0 0 14px 14px; }
.vf-pager[hidden] { display: none; }
.vf-pager-info { color: #7b8798; font-size: .8rem; }
.vf-pager-nav { display: flex; flex-wrap: wrap; gap: .3rem; }
.vf-pager-nav button { min-width: 34px; height: 34px; padding: 0 .55rem; border: 1px solid #dfe5ed; border-radius: 9px; background: #fff; color: #4a5a72; font-size: .8rem; font-weight: 600; cursor: pointer; }
.vf-pager-nav button:hover:not(:disabled) { border-color: #c4ceda; background: #f7f9fc; }
.vf-pager-nav button.is-active { border-color: #0b1f3a; background: #0b1f3a; color: #fff; }
.vf-pager-nav button:disabled { opacity: .45; cursor: default; }
@media (min-width: 992px) and (max-width: 1199.98px) { .vf-by-inline { display: inline; } }
@media (max-width: 991.98px) {
  .vf-desc { max-width: none; }
  .vf-remarks { max-width: none; }
  table.rt-stack.vf-table tbody > tr > td { display: block !important; padding: .6rem 0 !important; }
  table.rt-stack.vf-table tbody > tr > td::before { position: static; display: block; width: auto; margin-bottom: .2rem; }
  table.rt-stack.vf-table tbody > tr > td[data-label=""] { padding-bottom: .4rem !important; }
  .vf-actions { display: flex; width: 100%; gap: .5rem; }
  .vf-actions .btn { flex: 1 1 0; }
  .vf-table .badge { white-space: normal; text-align: left; }
}
@media (max-width: 575.98px) {
  .vf-head { padding: .75rem; }
  .vf-tabs { width: 100%; }
  .vf-tab { flex: 1 1 0; justify-content: center; padding: .5rem .6rem; }
  .vf-search { width: 100%; flex-wrap: nowrap; }
  .vf-search .form-control { flex: 1 1 0; min-width: 0; width: auto; }
  .vf-toolbar { padding: .75rem; }
  .vf-pager { flex-direction: column; justify-content: center; text-align: center; }
  .vf-pager-nav { justify-content: center; }
  .mdl-head { padding: 14px; column-gap: 10px; }
  .mdl-body { padding: 16px; }
  .mdl-foot { padding: 12px 16px; }
  .mdl-foot .btn { flex: 1 1 0; }
}
.mdl-content { border: 0; border-radius: 16px; overflow: hidden; background: #fff; box-shadow: 0 28px 70px rgba(11, 31, 58, .4); }
.mdl-head { display: grid; grid-template-columns: 44px minmax(0, 1fr) 36px; align-items: center; column-gap: 14px; padding: 18px 18px 18px 22px; background: #0B1F3A; border-bottom: 3px solid #F5821F; }
.mdl-head-icon { display: flex; align-items: center; justify-content: center; width: 44px; height: 44px; border-radius: 12px; background: rgba(245, 130, 31, .16); transition: background-color .15s ease; }
.mdl-head-icon .bi { font-size: 1.3rem; color: #F5821F !important; }
.mdl-head-icon.is-danger { background: rgba(220, 53, 69, .2); }
.mdl-head-icon.is-danger .bi { color: #ff6b7a !important; }
.mdl-title { margin: 0; font-size: 1.05rem; font-weight: 700; line-height: 1.2; color: #fff; }
.mdl-sub { margin: 3px 0 0; font-size: .78rem; line-height: 1.3; color: #a9b6c9; }
.mdl-close { appearance: none; -webkit-appearance: none; box-sizing: border-box; margin: 0; padding: 0; border: 0; font: inherit; display: inline-flex; align-items: center; justify-content: center; width: 36px; height: 36px; border-radius: 10px; background: rgba(255, 255, 255, .1); cursor: pointer; transition: background-color .15s ease; }
.mdl-close .bi { font-size: .95rem; color: #fff !important; }
.mdl-close:hover { background: rgba(255, 255, 255, .22); }
.mdl-close:focus-visible { outline: 2px solid #F5821F; outline-offset: 2px; }
.mdl-body { padding: 22px; }
.mdl-foot { display: flex; justify-content: flex-end; gap: .5rem; padding: 14px 22px; background: #f8f9fb; border-top: 1px solid #e4e8ee; }
.mdl-note { display: flex; align-items: flex-start; gap: .65rem; padding: .75rem .9rem; border-radius: 10px; background: #f1f5fb; font-size: .82rem; line-height: 1.4; color: #3a4a63; }
.mdl-note .bi { margin-top: 1px; color: #0B1F3A; }
.mdl-rules { margin: 0; padding-left: 1.1rem; }
.mdl-rules li + li { margin-top: .15rem; }
.mdl-label { margin-bottom: .4rem; font-size: .85rem; font-weight: 600; color: #0B1F3A; }
.mdl-body .form-control, .mdl-body .form-select, .mdl-body .input-group-text { padding: .55rem .75rem; border-color: #cfd6e0; border-radius: 10px; font-size: .9rem; }
.mdl-body .input-group > .form-control { border-top-left-radius: 0; border-bottom-left-radius: 0; }
.mdl-body .input-group > .input-group-text { border-top-right-radius: 0; border-bottom-right-radius: 0; background: #f4f6f9; font-weight: 600; color: #0B1F3A; }
.mdl-body .form-control:focus, .mdl-body .form-select:focus { border-color: #F5821F; box-shadow: 0 0 0 .2rem rgba(245, 130, 31, .15); }
.mdl-ref { display: flex; align-items: center; gap: .6rem; margin-bottom: 1.1rem; padding: .7rem .9rem; border: 1px solid #e4e8ee; border-radius: 10px; background: #fafbfd; font-size: .85rem; color: #3a4a63; }
.mdl-ref .bi { font-size: 1.05rem; color: #F5821F; }
.mdl-ref strong { color: #0B1F3A; }
@media (prefers-reduced-motion: reduce) { .mdl-close, .mdl-head-icon { transition: none; } }
</style>

<div class="modal fade" id="decideModal" tabindex="-1" aria-labelledby="dmTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content mdl-content">
      <form method="post" action="<?= u('finance/verification.php') ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="id" id="dmId"><input type="hidden" name="decide" id="dmDecide">
        <div class="mdl-head">
          <span class="mdl-head-icon" id="dmIconWrap"><i class="bi bi-patch-check" id="dmIcon"></i></span>
          <div>
            <h6 class="mdl-title" id="dmTitle">Verify Transaction</h6>
            <p class="mdl-sub">Record your decision in the audit log</p>
          </div>
          <button type="button" class="mdl-close" data-bs-dismiss="modal" aria-label="Close"><i class="bi bi-x-lg"></i></button>
        </div>
        <div class="mdl-body">
          <div class="mdl-ref"><i class="bi bi-receipt"></i><span id="dmRef"></span></div>
          <label class="mdl-label" for="dmRemarks">Remarks <span class="text-danger">*</span> <span class="fw-normal text-muted">(recorded in the audit log)</span></label>
          <input type="text" name="remarks" id="dmRemarks" class="form-control" placeholder="e.g., verified against the official receipt" autocomplete="off" maxlength="255" required>
        </div>
        <div class="mdl-foot">
          <button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="btn btn-sm btn-success" id="dmSubmit"><i class="bi bi-check-lg me-1" id="dmSubmitIcon"></i><span id="dmSubmitText">Verify</span></button>
        </div>
      </form>
    </div>
  </div>
</div>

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
    document.getElementById('dmIcon').className = 'bi ' + (isVerify ? 'bi-patch-check' : 'bi-x-octagon');
    document.getElementById('dmIconWrap').classList.toggle('is-danger', !isVerify);
    document.getElementById('dmRemarks').value = '';
    var submit = document.getElementById('dmSubmit');
    submit.className = 'btn btn-sm ' + (isVerify ? 'btn-success' : 'btn-danger');
    document.getElementById('dmSubmitIcon').className = 'bi me-1 ' + (isVerify ? 'bi-check-lg' : 'bi-x-lg');
    document.getElementById('dmSubmitText').textContent = isVerify ? 'Verify' : 'Reject';
    bootstrap.Modal.getOrCreateInstance(modalEl).show();
  }

  document.querySelectorAll('.js-decide').forEach(function (btn) {
    btn.addEventListener('click', function () { openFor(btn); });
  });

  var tabs = document.querySelectorAll('[data-vf-tab]');
  var panels = document.querySelectorAll('[data-vf-panel]');
  function showTab(name) {
    tabs.forEach(function (t) { t.classList.toggle('is-active', t.dataset.vfTab === name); t.setAttribute('aria-selected', t.dataset.vfTab === name ? 'true' : 'false'); });
    panels.forEach(function (p) { p.hidden = p.dataset.vfPanel !== name; });
  }
  tabs.forEach(function (t) {
    t.addEventListener('click', function () {
      showTab(t.dataset.vfTab);
      if (window.history && history.replaceState) history.replaceState(null, '', t.dataset.vfTab === 'history' ? '#history' : location.pathname + location.search);
    });
  });
  showTab(location.hash === '#history' ? 'history' : 'queue');

  panels.forEach(function (panel) {
    var list = panel.querySelector('[data-vf-list]');
    var pager = panel.querySelector('[data-vf-pager]');
    if (!list || !pager) return;
    var size = parseInt(list.dataset.vfSize, 10) || 10;
    var rows = Array.prototype.slice.call(list.querySelectorAll('.vf-row'));
    var none = list.querySelector('.vf-none');
    var filter = 'all';
    var page = 1;

    function button(label, target, opts) {
      var b = document.createElement('button');
      b.type = 'button';
      b.textContent = label;
      if (opts && opts.active) b.className = 'is-active';
      if (opts && opts.disabled) b.disabled = true;
      if (opts && opts.aria) b.setAttribute('aria-label', opts.aria);
      b.addEventListener('click', function () { page = target; render(); });
      return b;
    }

    function render() {
      var visible = rows.filter(function (r) { return filter === 'all' || r.dataset.type === filter; });
      var pages = Math.max(1, Math.ceil(visible.length / size));
      if (page > pages) page = pages;
      rows.forEach(function (r) { r.hidden = true; });
      visible.slice((page - 1) * size, page * size).forEach(function (r) { r.hidden = false; });
      if (none) none.hidden = visible.length !== 0;
      pager.hidden = visible.length <= size;
      pager.textContent = '';
      if (visible.length <= size) return;
      var from = (page - 1) * size + 1;
      var to = Math.min(page * size, visible.length);
      var info = document.createElement('div');
      info.className = 'vf-pager-info';
      info.textContent = 'Showing ' + from + ' to ' + to + ' of ' + visible.length;
      var nav = document.createElement('div');
      nav.className = 'vf-pager-nav';
      nav.appendChild(button('Prev', page - 1, { disabled: page === 1, aria: 'Previous page' }));
      var start = Math.max(1, Math.min(page - 2, pages - 4));
      var end = Math.min(pages, start + 4);
      for (var i = start; i <= end; i++) nav.appendChild(button(String(i), i, { active: i === page, aria: 'Page ' + i }));
      nav.appendChild(button('Next', page + 1, { disabled: page === pages, aria: 'Next page' }));
      pager.appendChild(info);
      pager.appendChild(nav);
    }

    panel.querySelectorAll('[data-vf-filter]').forEach(function (pill) {
      pill.addEventListener('click', function () {
        filter = pill.dataset.vfFilter;
        page = 1;
        panel.querySelectorAll('[data-vf-filter]').forEach(function (x) { x.classList.toggle('is-active', x === pill); });
        render();
      });
    });
    render();
  });
})();
</script>
<?php require_once __DIR__ . '/../../src/footer.php'; ?>