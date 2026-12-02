<?php
require_once __DIR__ . '/../../src/auth.php';
require_permission('finance.view');
$canManage = can('finance.manage');

define('UPLOAD_URL', 'assets/uploads/receipts/');

$view = row("SELECT t.*, c.name catName, u.username creator, v.username verifier,
                     r.id receipt_id, r.receipt_number receipt_no, r.receipt_date, r.amount receipt_amount,
                     r.issued_to, r.receipt_reference, r.receipt_file, r.status receipt_status, r.remarks receipt_remarks
              FROM financial_transactions t
              JOIN financial_categories c ON c.id=t.category_id
              LEFT JOIN users u ON u.id=t.created_by LEFT JOIN users v ON v.id=t.verified_by
              LEFT JOIN financial_receipts r ON r.transaction_id=t.id
              WHERE t.id=?", [(int)($_GET['id'] ?? 0)]);
if (!$view) {
    flash('danger', 'Transaction not found.');
    redirect(u('finance/transactions.php'));
}

$vFile = $view['receipt_file'] ? u(UPLOAD_URL . $view['receipt_file']) : '';
$vExt = strtolower(pathinfo((string)$view['receipt_file'], PATHINFO_EXTENSION));
$vFee = row("SELECT f.academic_year, f.semester, f.date_paid, f.remarks, s.student_id student_no, s.first_name, s.last_name, s.program, s.year_level, s.section, u.username recorder
             FROM org_fee_payments f
             JOIN students s ON s.id=f.student_id
             LEFT JOIN users u ON u.id=f.recorded_by
             WHERE f.transaction_id=?", [$view['id']]);
$fRows = $vFee ? [
    ['Student', e(trim($vFee['first_name'] . ' ' . $vFee['last_name']))],
    ['Student No.', e($vFee['student_no'])],
    ['Program', e($vFee['program'] ?: '—')],
    ['Year & Section', e(trim($vFee['year_level'] . ($vFee['section'] ? ' · ' . $vFee['section'] : '')) ?: '—')],
    ['Academic Year', e($vFee['academic_year'])],
    ['Date Paid', d_fmt($vFee['date_paid'])],
    ['Recorded By', e($vFee['recorder'] ?: '—')],
    ['Fee Remarks', e($vFee['remarks'] ?: '—')],
] : [];
$tRows = [
    ['Date', d_fmt($view['transaction_date'])],
    ['Semester', e($view['semester'] ?: '—')],
    ['Category', e($view['catName'])],
    ['Description', e($view['description'])],
    ['Payment Method', e($view['payment_method'] ?: '—')],
    ['Payee / Source', e($view['payee_source'] ?: '—')],
    ['Receipt Ref', e($view['receipt_ref'] ?: '—')],
    ['Supporting Doc', e($view['supporting_doc_ref'] ?: '—')],
    ['Created By', e($view['creator'] ?: '—')],
    ['Verified By', $view['verifier'] ? e($view['verifier']) . ' (' . dt_fmt($view['verification_date']) . ')' : '—'],
    ['Verification Remarks', e($view['verification_remarks'] ?: '—')],
    ['Remarks', e($view['remarks'] ?: '—')],
];
$rRows = [
    ['Receipt Number', e($view['receipt_no'])],
    ['Date', d_fmt($view['receipt_date'])],
    ['Amount', money($view['receipt_amount'])],
    ['Issued To / From', e($view['issued_to'] ?: '—')],
    ['Reference', e($view['receipt_reference'] ?: '—')],
    ['Status', badge($view['receipt_status'])],
    ['Remarks', e($view['receipt_remarks'] ?: '—')],
];

$page_title = 'Transaction ' . $view['reference_number'];
$nav_path = 'finance/transactions.php';
require_once __DIR__ . '/../../src/header.php';
?>
<style>
.tx { --tx-line: rgba(11, 31, 58, 0.09); --tx-soft: #f6f7f9; display: block; }
.tx-card { background: #fff; border: 1px solid var(--tx-line); border-radius: 12px; box-shadow: 0 1px 2px rgba(11, 31, 58, .04); }
.tx-head { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem 1rem; padding: .9rem 1.15rem; border-bottom: 1px solid var(--tx-line); }
.tx-title { display: flex; align-items: center; gap: .55rem; margin: 0; color: var(--navy); font-size: .98rem; font-weight: 700; }
.tx-title i { color: var(--orange); }
.tx-head-end { margin-left: auto; display: flex; flex-wrap: wrap; gap: .5rem; }
.tx .btn { display: inline-flex; align-items: center; justify-content: center; gap: .4rem; border-radius: 8px; font-weight: 600; }
.tx-view { padding: 1.15rem; display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 1.5rem; }
.tx-hero { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem 1rem; margin-bottom: 1rem; padding: 1rem 1.1rem; border-radius: 10px; background: var(--tx-soft); }
.tx-hero-amt { font-size: 1.55rem; font-weight: 700; line-height: 1.1; font-variant-numeric: tabular-nums; }
.tx-hero-meta { margin-left: auto; display: flex; flex-wrap: wrap; gap: .4rem; }
.tx-dl { margin: 0; display: grid; grid-template-columns: minmax(7rem, 34%) minmax(0, 1fr); font-size: .86rem; }
.tx-dl dt, .tx-dl dd { margin: 0; padding: .55rem 0; border-bottom: 1px solid var(--tx-line); }
.tx-dl dt { color: var(--muted); font-weight: 600; padding-right: .75rem; }
.tx-dl dd { overflow-wrap: anywhere; }
.tx-fee { margin-bottom: 1.25rem; padding: .9rem 1.1rem .15rem; border: 1px solid var(--tx-line); border-radius: 10px; }
.tx-fee .tx-dl > :nth-last-child(-n+2) { border-bottom: 0; }
.tx-sub { margin: 0 0 .6rem; font-size: .72rem; font-weight: 700; letter-spacing: .07em; text-transform: uppercase; color: var(--muted); }
.tx-noreceipt { padding: 1.5rem 1rem; border: 1px dashed var(--tx-line); border-radius: 10px; text-align: center; color: var(--muted); font-size: .86rem; }
.tx-noreceipt i { display: block; font-size: 1.7rem; margin-bottom: .35rem; color: rgba(11, 31, 58, .25); }
.tx-preview { margin-top: 1rem; }
.tx-preview img { max-height: 420px; object-fit: contain; background: var(--tx-soft); }
@media (max-width: 1199.98px) {
  .tx-view { grid-template-columns: minmax(0, 1fr); }
}
@media (max-width: 767.98px) {
  .tx-head, .tx-view { padding-left: .9rem; padding-right: .9rem; }
  .tx-head-end { margin-left: 0; width: 100%; }
  .tx-head-end .btn { flex: 1 1 auto; }
  .tx-dl { grid-template-columns: minmax(6rem, 40%) minmax(0, 1fr); }
  .tx-hero-meta { margin-left: 0; }
  .tx-view iframe { height: 380px !important; }
}
@media print {
  .tx-head-end { display: none !important; }
  .tx-card { border: 0; box-shadow: none; }
}
</style>
<div class="tx">
  <div class="tx-card">
    <div class="tx-head">
      <h2 class="tx-title"><i class="bi bi-receipt-cutoff"></i>Transaction <?= e($view['reference_number']) ?></h2>
      <div class="tx-head-end no-print">
        <a class="btn btn-sm btn-outline-navy btn-tool" href="<?= u('finance/transactions.php') ?>"><i class="bi bi-arrow-left"></i><span>Back to list</span></a>
        <?= tool_print() ?>
        <?php if ($canManage): ?><a class="btn btn-sm btn-orange text-nowrap" href="<?= u('finance/transactions.php?edit=' . $view['id']) ?>"><i class="bi bi-pencil-square"></i> Edit</a><?php endif; ?>
      </div>
    </div>
    <div class="tx-view">
      <div>
        <div class="tx-hero">
          <div class="tx-hero-amt <?= $view['transaction_type'] === 'Income' ? 'text-success' : 'text-danger' ?>"><?= money($view['amount']) ?></div>
          <div class="tx-hero-meta"><?= badge($view['transaction_type']) ?><?= badge($view['status']) ?></div>
        </div>
        <?php if ($fRows): ?>
        <div class="tx-fee">
          <p class="tx-sub"><i class="bi bi-mortarboard me-1"></i>Organization Fee</p>
          <dl class="tx-dl"><?php foreach ($fRows as [$k, $val]): ?><dt><?= $k ?></dt><dd><?= $val ?></dd><?php endforeach; ?></dl>
        </div>
        <?php endif; ?>
        <p class="tx-sub">Transaction</p>
        <dl class="tx-dl"><?php foreach ($tRows as [$k, $val]): ?><dt><?= $k ?></dt><dd><?= $val ?></dd><?php endforeach; ?></dl>
      </div>
      <div>
        <p class="tx-sub">Receipt</p>
        <?php if ($view['receipt_id']): ?>
          <dl class="tx-dl"><?php foreach ($rRows as [$k, $val]): ?><dt><?= $k ?></dt><dd><?= $val ?></dd><?php endforeach; ?></dl>
          <div class="tx-preview">
          <?php if ($vFile && $vExt === 'pdf'): ?>
            <iframe src="<?= e($vFile) ?>" class="w-100 border rounded" style="height:520px"></iframe>
            <div class="tool-group mt-2"><?= tool_link($vFile, 'Open in new tab', 'bi-box-arrow-up-right', '', true) ?></div>
          <?php elseif ($vFile): ?>
            <a href="<?= e($vFile) ?>" target="_blank"><img src="<?= e($vFile) ?>" alt="Receipt" class="img-fluid border rounded w-100"></a>
            <div class="tool-group mt-2"><?= tool_link($vFile, 'Open in new tab', 'bi-box-arrow-up-right', '', true) ?></div>
          <?php else: ?>
            <div class="tx-noreceipt"><i class="bi bi-file-earmark-x"></i>No file attached to this receipt.</div>
          <?php endif; ?>
          </div>
        <?php else: ?>
          <div class="tx-noreceipt"><i class="bi bi-receipt"></i>No receipt recorded for this transaction.</div>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>
<?php require_once __DIR__ . '/../../src/footer.php'; ?>
