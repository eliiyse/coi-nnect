<?php
require_once __DIR__ . '/../../src/auth.php';
require_login();

if (!can('reports.finance')) {
    if (can('finance.transparency')) redirect(u('finance/our_finances.php'));
    flash('warning', 'You do not have permission to access that page.');
    redirect(u('dashboard.php'));
}

 $CATALOG = [
    'summary'      => ['bi-graph-up-arrow',   'Income & Expense Summary', 'Total income, total expenses, and net balance.'],
        'monthly'      => ['bi-bar-chart-steps',  'Monthly Financial Report', 'Month-by-month income, expenses, and net balance.'],
    'category'     => ['bi-tags',             'Category-Based Report',    'Where the funds came from and where they went.'],
    'statement'    => ['bi-journal-text',     'Financial Statement',      'Beginning balance, activity, and ending balance.'],
    'orgfee'       => ['bi-cash-coin',        'Organization Fee Report',  'Org fee collection versus expected per semester.'],
    'income'       => ['bi-graph-up',         'Income Report',            'Detailed list of income transactions.'],
    'expense'      => ['bi-graph-down',       'Expense Report',           'Detailed list of expense transactions.'],
    'transactions' => ['bi-arrow-left-right', 'Transaction Report',       'All transactions within the selected period.'],
    'verified'     => ['bi-patch-check',      'Verified Transactions',    'Audited and verified records only.'],
    'pending'      => ['bi-hourglass-split',  'Pending Verification',     'Transactions awaiting verification.'],
    'audit'        => ['bi-clipboard2-check', 'Audit Report',             'The verification trail of every transaction.'],
];

 $view = (isset($_GET['view']) && isset($CATALOG[$_GET['view']])) ? $_GET['view'] : '';
 $from = trim((string)($_GET['from'] ?? ''));
 $to = trim((string)($_GET['to'] ?? ''));
 $sem = trim((string)($_GET['sem'] ?? ''));
 $cat = (int)($_GET['cat'] ?? 0);
 $type = trim((string)($_GET['type'] ?? ''));
 $status = trim((string)($_GET['status'] ?? ''));
 $q = trim((string)($_GET['q'] ?? ''));
 $fq = http_build_query(array_filter(['from'=>$from,'to'=>$to,'sem'=>$sem,'cat'=>$cat,'type'=>$type,'status'=>$status,'q'=>$q], fn($v) => $v !== '' && $v !== 0));

function fr_where(string $from, string $to, string $sem, int $cat, string $type, string $status, string $q, ?string $forceType = null, ?string $forceStatus = null): array {
    $w = []; $p = [];
    if ($from !== '') { $w[] = 't.transaction_date >= ?'; $p[] = $from; }
    if ($to !== '')   { $w[] = 't.transaction_date <= ?'; $p[] = $to; }
    if ($sem !== '')  { $w[] = 't.semester = ?'; $p[] = $sem; }
    if ($cat > 0)     { $w[] = 't.category_id = ?'; $p[] = $cat; }
    $ty = $forceType ?? $type;     if ($ty !== '') { $w[] = 't.transaction_type = ?'; $p[] = $ty; }
    $st = $forceStatus ?? $status; if ($st !== '') { $w[] = 't.status = ?'; $p[] = $st; }
    if ($q !== '') { $like = '%'.$q.'%'; $w[] = '(t.reference_number LIKE ? OR t.description LIKE ? OR t.payee_source LIKE ?)'; array_push($p, $like, $like, $like); }
    return [$w ? 'WHERE ' . implode(' AND ', $w) : '', $p];
}

 $fee = (float)setting('org_fee_amount', '200');
 $activeStudents = (int)scalar("SELECT COUNT(*) FROM students WHERE status='Active'");
 $feeExpected = $fee * $activeStudents;
 $orgCatId = (int)scalar("SELECT id FROM financial_categories WHERE name='Organization Fee' AND type='Income'");
 $cats = rows('SELECT * FROM financial_categories ORDER BY type, name');

 $V = [];
if ($view !== '') {
    if ($view === 'income' || $view === 'expense') {
        [$w, $p] = fr_where($from, $to, $sem, $cat, $type, $status, $q, $view === 'income' ? 'Income' : 'Expense', null);
        $V['rows'] = rows("SELECT t.*, c.name catName FROM financial_transactions t
                           JOIN financial_categories c ON c.id = t.category_id
                           $w ORDER BY t.transaction_date DESC, t.id DESC", $p);
    } elseif ($view === 'transactions' || $view === 'verified' || $view === 'pending') {
        $st = $view === 'verified' ? 'Verified' : ($view === 'pending' ? 'Submitted' : null);
        [$w, $p] = fr_where($from, $to, $sem, $cat, $type, $status, $q, null, $st);
        $V['rows'] = rows("SELECT t.*, c.name catName FROM financial_transactions t
                           JOIN financial_categories c ON c.id = t.category_id
                           $w ORDER BY t.transaction_date DESC, t.id DESC", $p);
    } elseif ($view === 'summary' || $view === 'statement') {
        [$w, $p] = fr_where($from, $to, $sem, $cat, $type, $status, $q, null, 'Verified');
        $t = row("SELECT COALESCE(SUM(IF(transaction_type='Income',amount,0)),0) AS income,
                         COALESCE(SUM(IF(transaction_type='Expense',amount,0)),0) AS expense
                  FROM financial_transactions t $w", $p);
        $t = is_array($t) ? $t : ['income' => 0, 'expense' => 0];
        $V['totals'] = ['income' => (float)$t['income'], 'expense' => (float)$t['expense'], 'net' => (float)$t['income'] - (float)$t['expense']];
        $V['begin'] = 0.0;
        if ($view === 'statement' && $from !== '') {
            $bq = "SELECT COALESCE(SUM(IF(transaction_type='Income',amount,-amount)),0) FROM financial_transactions t WHERE t.status='Verified' AND t.transaction_date < ?";
            $bp = [$from];
            if ($sem !== '') { $bq .= ' AND t.semester = ?'; $bp[] = $sem; }
            $V['begin'] = (float)scalar($bq, $bp);
        }
    } elseif ($view === 'monthly') {
        [$w, $p] = fr_where($from, $to, $sem, $cat, $type, $status, $q, null, 'Verified');
        $V['monthly'] = rows("SELECT DATE_FORMAT(t.transaction_date,'%Y-%m') m,
                                     SUM(IF(t.transaction_type='Income',t.amount,0)) i,
                                     SUM(IF(t.transaction_type='Expense',t.amount,0)) x
                              FROM financial_transactions t $w GROUP BY m ORDER BY m", $p);
    } elseif ($view === 'category') {
        [$w, $p] = fr_where($from, $to, $sem, $cat, $type, $status, $q, null, 'Verified');
        $V['cats'] = rows("SELECT c.name, c.type, COUNT(*) cnt, SUM(t.amount) total FROM financial_transactions t
                           JOIN financial_categories c ON c.id = t.category_id
                           $w GROUP BY c.id ORDER BY total DESC", $p);
    } elseif ($view === 'orgfee') {
        $V['feeRows'] = [];
        foreach (['1st Semester', '2nd Semester'] as $sm) {
            $base = "SELECT COALESCE(SUM(amount),0) FROM financial_transactions WHERE category_id=? AND semester=? AND status=";
            $bp = [$orgCatId, $sm];
            $extra = '';
            if ($from !== '') { $extra .= ' AND transaction_date >= ?'; $bp[] = $from; }
            if ($to !== '')   { $extra .= ' AND transaction_date <= ?'; $bp[] = $to; }
            $col = $orgCatId > 0 ? (float)scalar($base . "'Verified'" . $extra, $bp) : 0.0;
            $pen = $orgCatId > 0 ? (float)scalar($base . "'Submitted'" . $extra, $bp) : 0.0;
            $V['feeRows'][$sm] = ['collected' => $col, 'pending' => $pen,
                'outstanding' => $feeExpected - $col,
                'rate' => $feeExpected > 0 ? round($col / $feeExpected * 100, 1) : 0];
        }
    } elseif ($view === 'audit') {
        $aw = []; $ap = [];
        if ($from !== '') { $aw[] = 'v.created_at >= ?'; $ap[] = $from . ' 00:00:00'; }
        if ($to !== '')   { $aw[] = 'v.created_at <= ?'; $ap[] = $to . ' 23:59:59'; }
        if ($sem !== '')  { $aw[] = 't.semester = ?'; $ap[] = $sem; }
        if ($q !== '') { $like = '%'.$q.'%'; $aw[] = '(t.reference_number LIKE ? OR v.remarks LIKE ? OR t.description LIKE ?)'; array_push($ap, $like, $like, $like); }
        $awhere = $aw ? 'WHERE ' . implode(' AND ', $aw) : '';
        $V['audit'] = rows("SELECT v.created_at, v.action, v.remarks, t.reference_number, t.description, t.amount, t.status, u.username actor
                            FROM financial_verifications v
                            JOIN financial_transactions t ON t.id = v.transaction_id
                            LEFT JOIN users u ON u.id = v.user_id
                            $awhere ORDER BY v.created_at DESC LIMIT 200", $ap);
    }
}

if (($_GET['export'] ?? '') === 'csv' && $view !== '') {
    $fn = 'financial_report_' . $view . '.csv';
    if (isset($V['rows'])) {
        $data = array_map(fn($r) => [$r['transaction_date'], $r['semester'], $r['reference_number'], $r['transaction_type'], $r['catName'], $r['description'], $r['amount'], $r['payee_source'], $r['status']], $V['rows']);
        export_csv($fn, ['Date','Semester','Reference','Type','Category','Description','Amount','Payee/Source','Status'], $data);
    } elseif ($view === 'summary' || $view === 'statement') {
        export_csv($fn, ['Total Income','Total Expenses','Net Balance','Beginning Balance','Ending Balance'],
            [[$V['totals']['income'], $V['totals']['expense'], $V['totals']['net'], $V['begin'], $V['begin'] + $V['totals']['income'] - $V['totals']['expense']]]);
    } elseif ($view === 'monthly') {
        $data = array_map(fn($m) => [$m['m'], $m['i'], $m['x'], $m['i'] - $m['x']], $V['monthly']);
        export_csv($fn, ['Month','Total Income','Total Expenses','Net Balance'], $data);
    } elseif ($view === 'category') {
        $data = array_map(fn($c) => [$c['name'], $c['type'], $c['cnt'], $c['total']], $V['cats']);
        export_csv($fn, ['Category','Type','Transactions','Total Amount'], $data);
    } elseif ($view === 'orgfee') {
        $data = [];
        foreach ($V['feeRows'] as $sm => $fr) $data[] = [$sm, $feeExpected, $fr['collected'], $fr['pending'], $fr['outstanding'], $fr['rate'] . '%'];
        export_csv($fn, ['Semester','Expected','Collected (Verified)','For Verification','Outstanding','Rate'], $data);
    } elseif ($view === 'audit') {
        $data = array_map(fn($h) => [$h['created_at'], $h['reference_number'], $h['action'], $h['actor'], $h['status'], $h['remarks']], $V['audit']);
        export_csv($fn, ['Date','Transaction','Action','User','Status','Remarks'], $data);
    }
}

 $page_title = $view === '' ? 'Financial Reports' : $CATALOG[$view][1];
require_once __DIR__ . '/../../src/header.php';
?>

<?php if ($view === ''): ?>
<div class="d-flex align-items-center gap-2 mb-3">
  <div class="stat-icon stat-icon-orange"><i class="bi bi-file-earmark-bar-graph"></i></div>
  <div>
    <div class="fw-bold text-navy">Financial Reports</div>
    <div class="xsmall text-muted"><?= count($CATALOG) ?> reports available &middot; click a report to view it</div>
  </div>
</div>

<div class="row g-3">
  <?php foreach ($CATALOG as $key => [$icon, $title, $desc]): ?>
  <div class="col-12 col-md-6 col-xl-4">
    <a class="report-link p-3 h-100 d-block" href="<?= u('finance/reports.php') ?>?view=<?= e($key) ?>">
      <div class="d-flex align-items-center gap-3">
        <div class="stat-icon stat-icon-orange"><i class="bi <?= e($icon) ?>"></i></div>
        <div class="min-w-0">
          <div class="fw-semibold text-navy small"><?= e($title) ?></div>
          <div class="xsmall text-muted mt-1"><?= e($desc) ?></div>
        </div>
        <i class="bi bi-chevron-right text-orange ms-auto"></i>
      </div>
    </a>
  </div>
  <?php endforeach; ?>
</div>

<?php else: ?>
<?php [$icon, $title, $desc] = $CATALOG[$view]; ?>
<div class="d-flex flex-wrap gap-2 align-items-center mb-3 no-print">
  <a class="btn btn-outline-navy btn-sm" href="<?= u('finance/reports.php') ?>"><i class="bi bi-arrow-left"></i> All Reports</a>
  <span class="badge badge-soft-primary rounded-pill"><?= e(setting('org_name')) ?></span>
  <div class="tool-group ms-auto">
    <?= tool_link(u('finance/reports.php') . '?view=' . urlencode($view) . '&export=csv' . ($fq ? '&' . $fq : '')) ?>
  </div>
</div>

<div class="card section-card mb-3 no-print"><div class="card-body py-2">
  <form class="row g-2 align-items-end" method="get" action="<?= u('finance/reports.php') ?>">
    <input type="hidden" name="view" value="<?= e($view) ?>">
    <div class="col-6 col-md-2"><label class="form-label small fw-semibold mb-1">From</label>
      <input type="date" name="from" class="form-control form-control-sm" value="<?= e($from) ?>"></div>
    <div class="col-6 col-md-2"><label class="form-label small fw-semibold mb-1">To</label>
      <input type="date" name="to" class="form-control form-control-sm" value="<?= e($to) ?>"></div>
    <div class="col-6 col-md-2"><label class="form-label small fw-semibold mb-1">Semester</label>
      <select name="sem" class="form-select form-select-sm"><option value="">All</option>
        <?php foreach (['1st Semester', '2nd Semester'] as $smOpt): ?><option <?= $sem === $smOpt ? 'selected' : '' ?>><?= e($smOpt) ?></option><?php endforeach; ?>
      </select></div>
    <div class="col-6 col-md-2"><label class="form-label small fw-semibold mb-1">Category</label>
      <select name="cat" class="form-select form-select-sm"><option value="0">All</option>
        <?php foreach ($cats as $c): ?><option value="<?= (int)$c['id'] ?>" <?= $cat === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?>
      </select></div>
    <div class="col-6 col-md-2"><label class="form-label small fw-semibold mb-1">Type</label>
      <select name="type" class="form-select form-select-sm"><option value="">All</option>
        <option <?= $type === 'Income' ? 'selected' : '' ?>>Income</option>
        <option <?= $type === 'Expense' ? 'selected' : '' ?>>Expense</option></select></div>
    <div class="col-6 col-md-2"><label class="form-label small fw-semibold mb-1">Status</label>
      <select name="status" class="form-select form-select-sm"><option value="">All</option>
        <?php foreach (['Draft','Submitted','Verified','Rejected'] as $st): ?><option <?= $status === $st ? 'selected' : '' ?>><?= e($st) ?></option><?php endforeach; ?>
      </select></div>
    <div class="col-12 col-md-8"><label class="form-label small fw-semibold mb-1">Search</label>
      <input type="text" name="q" class="form-control form-control-sm" value="<?= e($q) ?>"></div>
    <div class="col-12 col-md-4"><button class="btn btn-orange btn-sm w-100"><i class="bi bi-funnel"></i> Apply Filters</button></div>
  </form>
</div></div>

<div class="card section-card report-page">
  <div class="card-header report-title">
    <div>
      <h5 class="mb-0 fw-bold text-navy"><i class="bi <?= e($icon) ?> me-2 text-orange"></i><?= e($title) ?></h5>
      <div class="small text-muted"><?= e(setting('org_name')) ?> &middot; <?= e(setting('college')) ?>
        <?= ($from !== '' || $to !== '') ? ' · ' . e($from !== '' ? $from : 'start') . ' to ' . e($to !== '' ? $to : 'present') : ' · All dates' ?>
        <?= $sem !== '' ? ' · ' . e($sem) : '' ?></div>
    </div>
    <div class="report-brand no-print">COI-Nnect</div>
  </div>
  <div class="card-body">

  <?php if ($view === 'income' || $view === 'expense'):
      $rs = $V['rows']; $typeLabel = $view === 'income' ? 'Source' : 'Payee';
      $sumAll = 0; $sumVer = 0;
      foreach ($rs as $r) { $sumAll += (float)$r['amount']; if ($r['status'] === 'Verified') $sumVer += (float)$r['amount']; } ?>
    <div class="table-responsive"><table class="table table-sm table-hover align-middle">
      <thead><tr><th>Date</th><th>Semester</th><th>Reference</th><th><?= $typeLabel ?></th><th>Category</th><th>Description</th><th class="text-end">Amount</th><th>Status</th></tr></thead>
      <tbody>
      <?php if (!$rs): ?><tr><td colspan="8" class="text-center text-muted small py-4">No records found.</td></tr><?php endif; ?>
      <?php foreach ($rs as $r): ?>
        <tr><td class="small"><?= d_fmt($r['transaction_date']) ?></td><td class="small"><?= e($r['semester'] ?: '—') ?></td>
            <td class="small fw-semibold"><?= e($r['reference_number']) ?></td>
            <td class="small"><?= e($r['payee_source'] ?: '—') ?></td>
            <td class="small"><?= e($r['catName']) ?></td>
            <td class="small"><?= e($r['description']) ?></td>
            <td class="small text-end fw-bold"><?= money($r['amount']) ?></td>
            <td><?= badge($r['status']) ?></td></tr>
      <?php endforeach; ?>
      </tbody>
      <?php if ($rs): ?>
      <tfoot>
        <tr class="table-light fw-bold"><td colspan="6">Total (all rows shown)</td><td class="text-end"><?= money($sumAll) ?></td><td></td></tr>
        <tr class="fw-bold"><td colspan="6" class="text-success">Verified-only subtotal</td><td class="text-end text-success"><?= money($sumVer) ?></td><td></td></tr>
      </tfoot>
      <?php endif; ?>
    </table></div>
    <div class="small text-muted mt-2"><i class="bi bi-info-circle me-1"></i>Summary figures used on the dashboard count <strong>verified</strong> records only.</div>

  <?php elseif ($view === 'summary'): ?>
    <div class="row g-3 mb-1">
      <div class="col-md-4"><div class="p-3 rounded summary-box"><div class="small text-muted">Total Income</div>
        <div class="fs-4 fw-bold text-success"><?= money($V['totals']['income']) ?></div></div></div>
      <div class="col-md-4"><div class="p-3 rounded summary-box"><div class="small text-muted">Total Expenses</div>
        <div class="fs-4 fw-bold text-danger"><?= money($V['totals']['expense']) ?></div></div></div>
      <div class="col-md-4"><div class="p-3 rounded summary-box"><div class="small text-muted">Net Balance</div>
        <div class="fs-4 fw-bold text-navy"><?= money($V['totals']['net']) ?></div></div></div>
    </div>
    <div class="small text-muted mt-2"><i class="bi bi-info-circle me-1"></i>Computed from <strong>verified</strong> transactions only, within the selected filters.</div>

  <?php elseif ($view === 'monthly'): $monthly = $V['monthly']; ?>
    <div class="table-responsive"><table class="table table-sm table-hover">
      <thead><tr><th>Month</th><th class="text-end">Total Income</th><th class="text-end">Total Expenses</th><th class="text-end">Net Balance</th></tr></thead>
      <tbody>
      <?php if (!$monthly): ?><tr><td colspan="4" class="text-center text-muted small py-4">No verified transactions in range.</td></tr><?php endif; ?>
      <?php foreach ($monthly as $m): ?>
        <tr><td class="small fw-semibold"><?= e(date('F Y', strtotime($m['m'] . '-01'))) ?></td>
            <td class="small text-end text-success"><?= money($m['i']) ?></td>
            <td class="small text-end text-danger"><?= money($m['x']) ?></td>
            <td class="small text-end fw-bold text-navy"><?= money($m['i'] - $m['x']) ?></td></tr>
      <?php endforeach; ?>
      </tbody>
      <?php if ($monthly): ?><tfoot><tr class="table-light fw-bold"><td>Total</td>
        <td class="text-end"><?= money(array_sum(array_column($monthly, 'i'))) ?></td>
        <td class="text-end"><?= money(array_sum(array_column($monthly, 'x'))) ?></td>
        <td class="text-end"><?= money(array_sum(array_column($monthly, 'i')) - array_sum(array_column($monthly, 'x'))) ?></td></tr></tfoot><?php endif; ?>
    </table></div>
    <div class="small text-muted mt-2">Verified transactions only.</div>

  <?php elseif ($view === 'category'): $catsR = $V['cats']; $grand = array_sum(array_column($catsR, 'total')); ?>
    <div class="table-responsive"><table class="table table-sm table-hover">
      <thead><tr><th>Category</th><th>Type</th><th class="text-end">Transactions</th><th class="text-end">Total Amount</th><th class="text-end">% of Total</th></tr></thead>
      <tbody>
      <?php if (!$catsR): ?><tr><td colspan="5" class="text-center text-muted small py-4">No verified transactions in range.</td></tr><?php endif; ?>
      <?php foreach ($catsR as $c): ?>
        <tr><td class="small fw-semibold"><?= e($c['name']) ?></td><td><?= badge($c['type']) ?></td>
            <td class="small text-end"><?= (int)$c['cnt'] ?></td>
            <td class="small text-end fw-bold"><?= money($c['total']) ?></td>
            <td class="small text-end"><?= $grand > 0 ? round($c['total'] / $grand * 100, 1) . '%' : '—' ?></td></tr>
      <?php endforeach; ?>
      </tbody>
      <?php if ($catsR): ?><tfoot><tr class="table-light fw-bold"><td colspan="3">Grand Total</td><td class="text-end"><?= money($grand) ?></td><td></td></tr></tfoot><?php endif; ?>
    </table></div>
    <div class="small text-muted mt-2">Verified transactions only.</div>

  <?php elseif ($view === 'orgfee'):
      $totCol = $V['feeRows']['1st Semester']['collected'] + $V['feeRows']['2nd Semester']['collected'];
      $totPen = $V['feeRows']['1st Semester']['pending'] + $V['feeRows']['2nd Semester']['pending']; ?>
    <div class="row g-3 mb-3">
      <div class="col-6 col-md-3"><div class="p-3 rounded summary-box"><div class="small text-muted">Fee per Student</div><div class="fs-5 fw-bold text-navy"><?= money($fee) ?></div></div></div>
      <div class="col-6 col-md-3"><div class="p-3 rounded summary-box"><div class="small text-muted">Active Students</div><div class="fs-5 fw-bold text-navy"><?= number_format($activeStudents) ?></div></div></div>
      <div class="col-6 col-md-3"><div class="p-3 rounded summary-box"><div class="small text-muted">Expected per Semester</div><div class="fs-5 fw-bold text-navy"><?= money($feeExpected) ?></div></div></div>
      <div class="col-6 col-md-3"><div class="p-3 rounded summary-box"><div class="small text-muted">Expected per AY</div><div class="fs-5 fw-bold text-navy"><?= money($feeExpected * 2) ?></div></div></div>
    </div>
    <div class="table-responsive"><table class="table table-sm table-hover align-middle">
      <thead><tr><th>Semester</th><th class="text-end">Expected</th><th class="text-end">Collected (Verified)</th><th class="text-end">For Verification</th><th class="text-end">Outstanding</th><th style="width:220px">Collection Rate</th></tr></thead>
      <tbody>
      <?php foreach ($V['feeRows'] as $sm => $fr): ?>
        <tr>
          <td class="small fw-semibold"><?= e($sm) ?> <span class="text-muted xsmall">AY <?= e(setting('academic_year')) ?></span></td>
          <td class="small text-end"><?= money($feeExpected) ?></td>
          <td class="small text-end fw-bold text-success"><?= money($fr['collected']) ?></td>
          <td class="small text-end text-warning fw-semibold"><?= money($fr['pending']) ?></td>
          <td class="small text-end fw-bold <?= $fr['outstanding'] > 0 ? 'text-danger' : 'text-muted' ?>"><?= money($fr['outstanding']) ?></td>
          <td>
            <div class="progress" style="height:8px"><div class="progress-bar bg-orange" style="width:<?= min(100, $fr['rate']) ?>%"></div></div>
            <span class="xsmall text-muted"><?= $fr['rate'] ?>%</span>
          </td>
        </tr>
      <?php endforeach; ?>
      <tr class="table-light fw-bold">
        <td>Academic Year Total</td>
        <td class="text-end"><?= money($feeExpected * 2) ?></td>
        <td class="text-end text-success"><?= money($totCol) ?></td>
        <td class="text-end text-warning"><?= money($totPen) ?></td>
        <td class="text-end"><?= money($feeExpected * 2 - $totCol) ?></td>
        <td></td>
      </tr>
      </tbody>
    </table></div>
    <div class="small text-muted mt-2"><i class="bi bi-info-circle me-1"></i>Expected collection assumes <?= $activeStudents ?> active student(s) &times; <?= money($fee) ?> per student per semester, 2 semesters per academic year.</div>

  <?php elseif ($view === 'transactions' || $view === 'verified' || $view === 'pending'): $rs = $V['rows']; ?>
    <div class="table-responsive"><table class="table table-sm table-hover">
      <thead><tr><th>Date</th><th>Semester</th><th>Reference</th><th>Type</th><th>Category</th><th>Description</th><th>Payee / Source</th><th class="text-end">Amount</th><th>Status</th></tr></thead>
      <tbody>
      <?php if (!$rs): ?><tr><td colspan="9" class="text-center text-muted small py-4">No records found.</td></tr><?php endif; ?>
      <?php foreach ($rs as $r): ?>
        <tr><td class="small"><?= d_fmt($r['transaction_date']) ?></td><td class="small"><?= e($r['semester'] ?: '—') ?></td>
            <td class="small fw-semibold"><?= e($r['reference_number']) ?></td>
            <td><?= badge($r['transaction_type']) ?></td>
            <td class="small"><?= e($r['catName']) ?></td>
            <td class="small"><?= e($r['description']) ?></td>
            <td class="small"><?= e($r['payee_source'] ?: '—') ?></td>
            <td class="small text-end fw-bold <?= $r['transaction_type'] === 'Income' ? 'text-success' : 'text-danger' ?>"><?= money($r['amount']) ?></td>
            <td><?= badge($r['status']) ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>

  <?php elseif ($view === 'statement'):
      $ending = $V['begin'] + $V['totals']['income'] - $V['totals']['expense']; ?>
    <div class="statement mx-auto" style="max-width:520px">
      <h6 class="fw-bold text-navy mb-3">Statement of Financial Position (Activity)</h6>
      <table class="table table-sm table-borderless mb-0">
        <tr><td class="text-muted">Beginning Balance<?= $from !== '' ? ' (as of ' . d_fmt($from) . ')' : '' ?></td>
            <td class="text-end fw-semibold"><?= money($V['begin']) ?></td></tr>
        <tr><td class="text-muted ps-4">Add: Total Income</td><td class="text-end text-success"><?= money($V['totals']['income']) ?></td></tr>
        <tr><td class="text-muted ps-4">Less: Total Expenses</td><td class="text-end text-danger">(<?= money($V['totals']['expense']) ?>)</td></tr>
        <tr class="border-top border-2"><td class="fw-bold text-navy">Ending Balance</td>
            <td class="text-end fw-bold fs-5 text-navy"><?= money($ending) ?></td></tr>
      </table>
      <div class="small text-muted mt-3"><i class="bi bi-info-circle me-1"></i>Based on verified transactions only.</div>
    </div>

  <?php else: $auditRows = $V['audit']; ?>
    <div class="table-responsive"><table class="table table-sm table-hover">
      <thead><tr><th>Date</th><th>Transaction</th><th>Action</th><th>User</th><th>Status</th><th>Remarks</th></tr></thead>
      <tbody>
      <?php if (!$auditRows): ?><tr><td colspan="6" class="text-center text-muted small py-4">No verification actions found.</td></tr><?php endif; ?>
      <?php foreach ($auditRows as $h): ?>
        <tr><td class="small"><?= dt_fmt($h['created_at']) ?></td>
            <td class="small fw-semibold"><?= e($h['reference_number']) ?><div class="xsmall text-muted fw-normal"><?= e($h['description']) ?></div></td>
            <td><?= badge($h['action']) ?></td>
            <td class="small"><?= e($h['actor'] ?: '—') ?></td>
            <td><?= badge($h['status']) ?></td>
            <td class="small text-muted"><?= e($h['remarks'] ?: '—') ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <div class="small text-muted mt-2">Date filters apply to the verification action date.</div>
  <?php endif; ?>
  </div>
</div>
<?php endif; ?>
<?php require_once __DIR__ . '/../../src/footer.php'; ?>