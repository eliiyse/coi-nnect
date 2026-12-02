<?php
require_once __DIR__ . '/../../src/auth.php';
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
 $stat = ['Pending' => [0, 0.0], 'Verified' => [0, 0.0], 'Rejected' => [0, 0.0]];
foreach (rows('SELECT status, COUNT(*) c, COALESCE(SUM(amount),0) s FROM financial_receipts GROUP BY status') as $sr) {
    $stat[$sr['status']] = [(int)$sr['c'], (float)$sr['s']];
}
 $statAll = [array_sum(array_column($stat, 0)), array_sum(array_column($stat, 1))];
 $chipUrl = fn($s) => u('finance/receipts.php') . '?' . http_build_query(array_filter(['q' => $q, 'status' => $s]));
 $showForm = $canManage && isset($_GET['add']);
 $page_title = 'Receipts';
require_once __DIR__ . '/../../src/header.php';
?>
<style>
.rc { --rc-line: rgba(11, 31, 58, 0.09); --rc-soft: #f6f7f9; display: block; }
.rc > * + * { margin-top: 1.15rem; }
.rc-stats { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 1rem; }
.rc-stat { display: flex; align-items: center; gap: .9rem; padding: 1rem 1.1rem; background: #fff; border: 1px solid var(--rc-line); border-radius: 12px; box-shadow: 0 1px 2px rgba(11, 31, 58, .04); min-width: 0; }
.rc-stat-ico { width: 2.7rem; height: 2.7rem; flex: none; display: grid; place-items: center; border-radius: 11px; font-size: 1.2rem; }
.rc-ico-navy { background: rgba(11, 31, 58, .08); color: var(--navy); }
.rc-ico-ok { background: rgba(25, 135, 84, .12); color: #198754; }
.rc-ico-warn { background: rgba(242, 140, 40, .15); color: #c4701a; }
.rc-ico-bad { background: rgba(220, 53, 69, .12); color: #dc3545; }
.rc-stat-body { min-width: 0; }
.rc-stat-label { font-size: .7rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--muted); }
.rc-stat-value { font-size: 1.3rem; font-weight: 700; color: var(--navy); line-height: 1.15; font-variant-numeric: tabular-nums; }
.rc-stat-sub { font-size: .76rem; color: var(--muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.rc-card { background: #fff; border: 1px solid var(--rc-line); border-radius: 12px; box-shadow: 0 1px 2px rgba(11, 31, 58, .04); }
.rc-head { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem 1rem; padding: .9rem 1.15rem; border-bottom: 1px solid var(--rc-line); }
.rc-title { display: flex; align-items: center; gap: .55rem; margin: 0; color: var(--navy); font-size: .98rem; font-weight: 700; }
.rc-title i { color: var(--orange); }
.rc-count { font-size: .78rem; font-weight: 600; color: var(--muted); background: var(--rc-soft); border-radius: 999px; padding: .2rem .65rem; }
.rc-head-end { margin-left: auto; display: flex; flex-wrap: wrap; gap: .5rem; }
.rc-toolbar { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem 1rem; padding: .9rem 1.15rem; border-bottom: 1px solid var(--rc-line); background: var(--rc-soft); border-radius: 0; }
.rc-search { flex: 1 1 240px; max-width: 360px; }
.rc-search .form-control, .rc-search .btn { min-height: 2.35rem; }
.rc-chips { display: flex; flex-wrap: wrap; gap: .4rem; }
.rc-chip { display: inline-flex; align-items: center; gap: .4rem; padding: .4rem .8rem; border: 1px solid var(--rc-line); border-radius: 999px; background: #fff; color: var(--muted); font-size: .8rem; font-weight: 600; line-height: 1; text-decoration: none; transition: border-color 150ms ease, color 150ms ease, background-color 150ms ease; }
.rc-chip:hover { border-color: rgba(11, 31, 58, .25); color: var(--navy); }
.rc-chip.on { background: var(--navy); border-color: var(--navy); color: #fff; }
.rc-chip b { font-weight: 700; opacity: .75; }
.rc-chip.on b { opacity: 1; color: var(--orange); }
.rc-toolbar-end { margin-left: auto; }
.rc-form { padding: 1.15rem; }
.rc-section { margin: 0 0 .9rem; font-size: .72rem; font-weight: 700; letter-spacing: .07em; text-transform: uppercase; color: var(--muted); }
.rc-fields { display: grid; grid-template-columns: repeat(12, minmax(0, 1fr)); gap: .9rem; }
.rc-fields > div { grid-column: span 12; min-width: 0; }
.rc-fields label { display: block; margin-bottom: .3rem; font-size: .72rem; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: var(--muted); }
.rc-fields .form-control, .rc-fields .form-select, .rc-fields .input-group-text { min-height: 2.5rem; font-size: .9rem; }
.rc-fields .form-control, .rc-fields .form-select { border-radius: 8px; border-color: rgba(11, 31, 58, .16); }
.rc-fields .input-group > .form-control { border-radius: 0 8px 8px 0; }
.rc-fields .input-group-text { border-radius: 8px 0 0 8px; background: var(--rc-soft); color: var(--muted); font-weight: 700; }
.rc-fields .form-control:focus, .rc-fields .form-select:focus { border-color: var(--orange); box-shadow: 0 0 0 3px rgba(242, 140, 40, .18); }
.rc-hr { border: 0; border-top: 1px solid var(--rc-line); margin: 1.1rem 0; }
.rc-actions { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: .5rem; margin-top: 1.1rem; }
.rc-table { margin: 0; font-size: .86rem; }
.rc-table thead th { padding: .7rem 1rem; background: var(--rc-soft); border-bottom: 1px solid var(--rc-line); color: var(--muted); font-size: .7rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; white-space: nowrap; }
.rc-table tbody td { padding: .8rem 1rem; border-bottom: 1px solid var(--rc-line); vertical-align: middle; }
.rc-table tbody tr:last-child td { border-bottom: 0; }
.rc-table.table-hover tbody tr:hover > * { background: rgba(242, 140, 40, .05); }
.rc-no { font-weight: 700; color: var(--navy); }
.rc-txn { display: block; max-width: 26ch; font-size: .76rem; color: var(--muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.rc-amt { font-weight: 700; color: var(--navy); font-variant-numeric: tabular-nums; text-align: right; white-space: nowrap; }
.rc-remarks { width: 24%; max-width: 0; color: var(--muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.rc-empty { padding: 3rem 1rem; text-align: center; color: var(--muted); }
.rc-empty i { display: block; margin-bottom: .6rem; font-size: 2.4rem; color: rgba(11, 31, 58, .25); }
.rc-empty strong { display: block; margin-bottom: .25rem; color: var(--navy); font-size: 1rem; }
.rc-foot { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .75rem; padding: .85rem 1.15rem; border-top: 1px solid var(--rc-line); background: #fff; border-radius: 0 0 12px 12px; }
.rc-foot .pagination { margin: 0; gap: .25rem; }
.rc-foot .page-link { min-width: 2.2rem; border-radius: 8px; text-align: center; font-size: .82rem; }
@media (min-width: 768px) {
  .rc-fields .c-3 { grid-column: span 6; }
  .rc-fields .c-4 { grid-column: span 6; }
  .rc-fields .c-8 { grid-column: span 12; }
}
@media (min-width: 992px) {
  .rc-fields .c-3 { grid-column: span 3; }
  .rc-fields .c-4 { grid-column: span 4; }
  .rc-fields .c-8 { grid-column: span 8; }
}
@media (min-width: 1200px) and (max-width: 1599.98px) {
  .rc-table thead th, .rc-table tbody td { padding-left: .6rem; padding-right: .6rem; }
}
@media (max-width: 1199.98px) {
  .rc-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .rc-table, .rc-table thead, .rc-table tbody { display: block; width: 100%; }
  .rc-table thead { display: none; }
  .rc-table tbody { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: .8rem; padding: 1rem 1.15rem; }
  .rc-table tbody tr { display: block; min-width: 0; padding: .9rem 1rem; background: #fff; border: 1px solid var(--rc-line); border-radius: 10px; }
  .rc-table tbody td { display: flex; align-items: baseline; justify-content: space-between; gap: 1rem; width: 100%; max-width: none; padding: .25rem 0; border: 0; text-align: right; background: transparent; white-space: normal; }
  .rc-table tbody td::before { content: attr(data-label); flex: none; font-size: .68rem; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: var(--muted); text-align: left; }
  .rc-table tbody td.rc-main { display: block; padding-bottom: .5rem; margin-bottom: .35rem; border-bottom: 1px dashed var(--rc-line); text-align: left; }
  .rc-table tbody td.rc-main::before, .rc-table tbody td[colspan]::before { content: none; }
  .rc-txn { max-width: none; white-space: normal; overflow: visible; text-overflow: clip; overflow-wrap: anywhere; }
  .rc-remarks { overflow: visible; text-overflow: clip; overflow-wrap: anywhere; }
  .rc-table tbody td.rc-money { padding: .4rem 0; font-size: 1.05rem; }
  .rc-table tbody td.rc-money::before { align-self: center; }
}
@media (max-width: 767.98px) {
  .rc > * + * { margin-top: 1rem; }
  .rc-stats { gap: .75rem; }
  .rc-stat { padding: .85rem; gap: .65rem; }
  .rc-stat-ico { width: 2.3rem; height: 2.3rem; font-size: 1rem; }
  .rc-stat-value { font-size: 1.1rem; }
  .rc-head, .rc-toolbar, .rc-form, .rc-foot { padding-left: .9rem; padding-right: .9rem; }
  .rc-head-end { margin-left: 0; width: 100%; }
  .rc-head-end .btn { flex: 1 1 0; }
  .rc-search { flex-basis: 100%; max-width: none; }
  .rc-chips { flex-wrap: nowrap; overflow-x: auto; margin: 0 -.9rem; padding: 0 .9rem; scrollbar-width: none; width: calc(100% + 1.8rem); }
  .rc-chips::-webkit-scrollbar { display: none; }
  .rc-chip { flex: none; }
  .rc-toolbar-end { margin-left: 0; width: 100%; }
  .rc-toolbar-end .btn { width: 100%; }
  .rc-actions .btn { flex: 1 1 0; }
  .rc-table tbody { grid-template-columns: minmax(0, 1fr); padding: .75rem .9rem; }
}
@media (max-width: 420px) {
  .rc-stats { grid-template-columns: 1fr; }
}
@media print {
  .rc-toolbar, .rc-head-end, .rc-form, .rc-foot .pagination { display: none !important; }
}
</style>

<div class="rc">
  <div class="rc-stats">
    <div class="rc-stat"><div class="rc-stat-ico rc-ico-navy"><i class="bi bi-receipt"></i></div><div class="rc-stat-body">
      <div class="rc-stat-label">All Receipts</div><div class="rc-stat-value"><?= number_format($statAll[0]) ?></div><div class="rc-stat-sub"><?= money($statAll[1]) ?> total</div></div></div>
    <div class="rc-stat"><div class="rc-stat-ico rc-ico-ok"><i class="bi bi-patch-check"></i></div><div class="rc-stat-body">
      <div class="rc-stat-label">Verified</div><div class="rc-stat-value"><?= number_format($stat['Verified'][0]) ?></div><div class="rc-stat-sub"><?= money($stat['Verified'][1]) ?></div></div></div>
    <div class="rc-stat"><div class="rc-stat-ico rc-ico-warn"><i class="bi bi-hourglass-split"></i></div><div class="rc-stat-body">
      <div class="rc-stat-label">Pending</div><div class="rc-stat-value"><?= number_format($stat['Pending'][0]) ?></div><div class="rc-stat-sub"><?= money($stat['Pending'][1]) ?></div></div></div>
    <div class="rc-stat"><div class="rc-stat-ico rc-ico-bad"><i class="bi bi-x-circle"></i></div><div class="rc-stat-body">
      <div class="rc-stat-label">Rejected</div><div class="rc-stat-value"><?= number_format($stat['Rejected'][0]) ?></div><div class="rc-stat-sub"><?= money($stat['Rejected'][1]) ?></div></div></div>
  </div>

  <?php if ($showForm): ?>
  <div class="rc-card">
    <div class="rc-head">
      <h2 class="rc-title"><i class="bi bi-receipt-cutoff"></i>Record Receipt / Supporting Document</h2>
      <div class="rc-head-end"><a class="btn btn-sm btn-outline-navy" href="<?= u('finance/receipts.php') ?>"><i class="bi bi-x-lg"></i> Close</a></div>
    </div>
    <form method="post" class="rc-form">
      <?= csrf_field() ?>
      <p class="rc-section">Receipt details</p>
      <div class="rc-fields">
        <div class="c-3"><label for="rcNum">Receipt Number *</label>
          <input type="text" id="rcNum" name="receipt_number" class="form-control" required placeholder="e.g., RCPT-0007"></div>
        <div class="c-4"><label for="rcTxn">Transaction *</label>
          <select id="rcTxn" name="transaction_id" class="form-select" required>
            <?php foreach ($txnOptions as $t): ?><option value="<?= $t['id'] ?>"><?= e($t['reference_number'] . ' — ' . mb_substr($t['description'], 0, 40)) ?></option><?php endforeach; ?>
          </select></div>
        <div class="c-3"><label for="rcDate">Date</label>
          <input type="date" id="rcDate" name="receipt_date" class="form-control" value="<?= date('Y-m-d') ?>"></div>
        <div class="c-3"><label for="rcAmt">Amount *</label>
          <div class="input-group"><span class="input-group-text">&#8369;</span>
            <input type="number" id="rcAmt" step="0.01" min="0.01" name="amount" class="form-control" required inputmode="decimal" placeholder="0.00"></div></div>
      </div>
      <hr class="rc-hr">
      <p class="rc-section">Parties &amp; references</p>
      <div class="rc-fields">
        <div class="c-4"><label for="rcTo">Issued To / Received From</label>
          <input type="text" id="rcTo" name="issued_to" class="form-control"></div>
        <div class="c-4"><label for="rcRef">Receipt Reference</label>
          <input type="text" id="rcRef" name="receipt_reference" class="form-control" placeholder="OR no., invoice no., etc."></div>
        <div class="c-4"><label for="rcRem">Remarks</label>
          <input type="text" id="rcRem" name="remarks" class="form-control"></div>
      </div>
      <div class="rc-actions">
        <a class="btn btn-light btn-sm border" href="<?= u('finance/receipts.php') ?>">Cancel</a>
        <button class="btn btn-orange btn-sm"><i class="bi bi-check-lg"></i> Save Receipt</button>
      </div>
    </form>
  </div>
  <?php endif; ?>

  <div class="rc-card">
    <div class="rc-head">
      <h2 class="rc-title"><i class="bi bi-receipt"></i>Receipts &amp; Supporting Documents</h2>
      <span class="rc-count"><?= $total ?> record<?= $total === 1 ? '' : 's' ?></span>
      <div class="rc-head-end">
        <?= tool_link(u('finance/receipts.php') . '?' . http_build_query(array_filter(['q' => $q, 'status' => $status, 'export' => 'csv'])), 'Export CSV') ?>
        <?php if ($canManage && !$showForm): ?><a class="btn btn-sm btn-orange text-nowrap" href="<?= u('finance/receipts.php?add=1') ?>"><i class="bi bi-plus-lg"></i> Record Receipt</a><?php endif; ?>
      </div>
    </div>
    <div class="rc-toolbar">
      <form class="rc-search" method="get" role="search">
        <?php if ($status): ?><input type="hidden" name="status" value="<?= e($status) ?>"><?php endif; ?>
        <div class="input-group input-group-sm">
          <input type="text" name="q" class="form-control" placeholder="Search receipt no., name or transaction" value="<?= e($q) ?>" aria-label="Search receipts">
          <button type="submit" class="btn btn-orange" title="Search"><i class="bi bi-search"></i></button>
        </div>
      </form>
      <nav class="rc-chips" aria-label="Filter by status">
        <a class="rc-chip<?= $status === '' ? ' on' : '' ?>" href="<?= e($chipUrl('')) ?>">All</a>
        <?php foreach (['Pending', 'Verified', 'Rejected'] as $st): ?>
          <a class="rc-chip<?= $status === $st ? ' on' : '' ?>" href="<?= e($chipUrl($st)) ?>"><?= $st ?> <b><?= number_format($stat[$st][0]) ?></b></a>
        <?php endforeach; ?>
      </nav>
      <?php if ($q !== '' || $status !== ''): ?><div class="rc-toolbar-end"><a class="btn btn-sm btn-light border" href="<?= u('finance/receipts.php') ?>"><i class="bi bi-arrow-counterclockwise"></i> Reset</a></div><?php endif; ?>
    </div>

    <?php if (!$list): ?>
    <div class="rc-empty"><i class="bi bi-receipt"></i>
      <strong><?= ($q !== '' || $status !== '') ? 'No receipts match your filters' : 'No receipts recorded yet' ?></strong>
      <?= ($q !== '' || $status !== '') ? 'Try a different search or clear the filters.' : 'Recorded receipts and supporting documents will appear here.' ?>
      <?php if ($canManage && !$showForm && $q === '' && $status === ''): ?><div class="mt-3"><a class="btn btn-sm btn-orange" href="<?= u('finance/receipts.php?add=1') ?>"><i class="bi bi-plus-lg"></i> Record Receipt</a></div><?php endif; ?>
    </div>
    <?php else: ?>
    <div class="table-responsive"><table class="table table-hover align-middle rc-table">
      <thead><tr><th>Receipt</th><th>Date</th><th>Issued To / From</th><th>Reference</th><th class="text-end">Amount</th><th>Status</th><th>Remarks</th></tr></thead>
      <tbody>
      <?php foreach ($list as $r): ?>
        <tr>
          <td class="rc-main"><span class="rc-no"><?= e($r['receipt_number']) ?></span>
            <span class="rc-txn" title="<?= e($r['description']) ?>"><?= e($r['reference_number']) ?><?= !empty($r['description']) ? ' &middot; ' . e($r['description']) : '' ?></span></td>
          <td data-label="Date" class="text-nowrap"><?= d_fmt($r['receipt_date']) ?></td>
          <td data-label="Issued To / From"><?= e($r['issued_to'] ?: '—') ?></td>
          <td data-label="Reference"><?= e($r['receipt_reference'] ?: '—') ?></td>
          <td data-label="Amount" class="rc-amt rc-money"><?= money($r['amount']) ?></td>
          <td data-label="Status"><?= badge($r['status']) ?></td>
          <td data-label="Remarks" class="rc-remarks"><?= e($r['remarks'] ?: '—') ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
    <div class="rc-foot">
      <span class="small text-muted">Page <?= page_num() ?> of <?= max(1, (int)ceil($total / $per)) ?></span>
      <?= pagination($total, $per, page_num(), array_filter(['q' => $q, 'status' => $status])) ?>
    </div>
  </div>
</div>
<?php require_once __DIR__ . '/../../src/footer.php'; ?>