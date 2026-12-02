<?php
require_once __DIR__ . '/../../src/auth.php';
require_permission('finance.view');

 $all = finance_totals();
 $mon = finance_totals(date('Y-m-01'), date('Y-m-d'));
 $verifiedCount = (int)scalar("SELECT COUNT(*) FROM financial_transactions WHERE status='Verified'");
 $pendingCount  = (int)scalar("SELECT COUNT(*) FROM financial_transactions WHERE status='Submitted'");
 $rejectedCount = (int)scalar("SELECT COUNT(*) FROM financial_transactions WHERE status='Rejected'");
 $monthCount    = (int)scalar('SELECT COUNT(*) FROM financial_transactions WHERE transaction_date >= ?', [date('Y-m-01')]);

 $fee = (float)setting('org_fee_amount', '200');
 $activeStudents = (int)scalar("SELECT COUNT(*) FROM students WHERE status='Active'");
 $feeExpected = $fee * $activeStudents;
 $currentSem = (int)date('n') >= 8 ? '1st Semester' : '2nd Semester';
 $orgCatId = (int)scalar("SELECT id FROM financial_categories WHERE name='Organization Fee' AND type='Income'");
 $feeCollected = $orgCatId ? (float)scalar("SELECT COALESCE(SUM(amount),0) FROM financial_transactions WHERE category_id=? AND semester=? AND status='Verified'", [$orgCatId, $currentSem]) : 0.0;
 $feePending   = $orgCatId ? (float)scalar("SELECT COALESCE(SUM(amount),0) FROM financial_transactions WHERE category_id=? AND semester=? AND status='Submitted'", [$orgCatId, $currentSem]) : 0.0;
 $feeRate = $feeExpected > 0 ? round($feeCollected / $feeExpected * 100, 1) : 0;

 $labels = month_labels(6); $inc = array_fill_keys($labels, 0); $exp = array_fill_keys($labels, 0);
foreach (rows("SELECT DATE_FORMAT(transaction_date,'%Y-%m') m, SUM(IF(transaction_type='Income',amount,0)) i, SUM(IF(transaction_type='Expense',amount,0)) x
               FROM financial_transactions WHERE status='Verified' AND transaction_date >= ? GROUP BY m",
               [date('Y-m-01', strtotime('-5 months'))]) as $r) { $inc[$r['m']] = (float)$r['i']; $exp[$r['m']] = (float)$r['x']; }
add_chart('chIE', ['type'=>'bar','data'=>['labels'=>$labels,'datasets'=>[
    ['label'=>'Income','data'=>array_values($inc),'backgroundColor'=>'#0B1F3A','borderRadius'=>4],
    ['label'=>'Expenses','data'=>array_values($exp),'backgroundColor'=>'#F28C28','borderRadius'=>4]]],
    'options'=>['responsive'=>true,'maintainAspectRatio'=>false]]);
add_chart('chNet', ['type'=>'line','data'=>['labels'=>$labels,'datasets'=>[['label'=>'Net Balance',
    'data'=>array_map(fn($m) => $inc[$m] - $exp[$m], $labels),'borderColor'=>'#F28C28','backgroundColor'=>'rgba(242,140,40,.1)','fill'=>true,'tension'=>.35,'pointBackgroundColor'=>'#0B1F3A']]],
    'options'=>['responsive'=>true,'maintainAspectRatio'=>false,'plugins'=>['legend'=>['display'=>false]]]]);
 $expCats = rows("SELECT c.name, SUM(t.amount) total FROM financial_transactions t JOIN financial_categories c ON c.id=t.category_id
                 WHERE t.status='Verified' AND t.transaction_type='Expense' GROUP BY c.id ORDER BY total DESC");
add_chart('chExpC', ['type'=>'doughnut','data'=>['labels'=>array_column($expCats,'name'),
    'datasets'=>[['data'=>array_map('floatval', array_column($expCats,'total')),
    'backgroundColor'=>['#0B1F3A','#F28C28','#1d3a63','#f0a35c','#5b6b84','#8b6d4f','#33415c','#c47b22','#9aa7bd']]]],
    'options'=>['responsive'=>true,'maintainAspectRatio'=>false,'cutout'=>'62%','plugins'=>['legend'=>['position'=>'right']]]]);
 $incCats = rows("SELECT c.name, SUM(t.amount) total FROM financial_transactions t JOIN financial_categories c ON c.id=t.category_id
                 WHERE t.status='Verified' AND t.transaction_type='Income' GROUP BY c.id ORDER BY total DESC");
add_chart('chIncC', ['type'=>'doughnut','data'=>['labels'=>array_column($incCats,'name'),
    'datasets'=>[['data'=>array_map('floatval', array_column($incCats,'total')),
    'backgroundColor'=>['#F28C28','#0B1F3A','#f0a35c','#1d3a63','#c47b22']]]],
    'options'=>['responsive'=>true,'maintainAspectRatio'=>false,'cutout'=>'62%','plugins'=>['legend'=>['position'=>'right']]]]);
 $statuses = rows('SELECT status, COUNT(*) c FROM financial_transactions GROUP BY status');
add_chart('chStat', ['type'=>'pie','data'=>['labels'=>array_column($statuses,'status'),
    'datasets'=>[['data'=>array_map('intval', array_column($statuses,'c')),'backgroundColor'=>['#6c757d','#0dcaf0','#198754','#dc3545']]]],
    'options'=>['responsive'=>true,'maintainAspectRatio'=>false,'plugins'=>['legend'=>['position'=>'right']]]]);

 $page_title = 'Financial Dashboard';
require_once __DIR__ . '/../../src/header.php';
?>
<div class="row g-3 mb-4">
  <div class="col-12 col-xl-5">
    <div class="fin-hero h-100">
      <div class="fin-hero-label">Net Balance<span>all-time &middot; verified records</span></div>
      <div class="fin-hero-value"><?= money($all['net']) ?></div>
      <div class="fin-hero-split">
        <div><span>Total Income</span><strong><?= money($all['income']) ?></strong></div>
        <div class="fin-hero-bar"></div>
        <div><span>Total Expenses</span><strong><?= money($all['expense']) ?></strong></div>
      </div>
    </div>
  </div>
  <div class="col-12 col-xl-7">
    <div class="row g-3 h-100">
      <div class="col-12 col-md-6">
        <div class="card fin-mid h-100"><div class="card-body d-flex flex-column justify-content-center">
          <div class="d-flex align-items-center gap-2 mb-1">
            <span class="fin-month-chip"><i class="bi bi-arrow-up-circle-fill"></i> <?= date('F Y') ?></span>
          </div>
          <div class="stat-label">Income This Month</div>
          <div class="fin-mid-value"><?= money($mon['income']) ?></div>
          <div class="fin-mid-sub"><i class="bi bi-arrow-up-right text-success"></i> from verified records</div>
        </div></div>
      </div>
      <div class="col-12 col-md-6">
        <div class="card fin-mid fin-mid-expense h-100"><div class="card-body d-flex flex-column justify-content-center">
          <div class="d-flex align-items-center gap-2 mb-1">
            <span class="fin-month-chip fin-month-chip-exp"><i class="bi bi-arrow-down-circle-fill"></i> <?= date('F Y') ?></span>
          </div>
          <div class="stat-label">Expenses This Month</div>
          <div class="fin-mid-value"><?= money($mon['expense']) ?></div>
          <div class="fin-mid-sub"><i class="bi bi-arrow-down-right text-danger"></i> from verified records</div>
        </div></div>
      </div>
      <div class="col-12">
        <div class="card fin-fee h-100"><div class="card-body py-3">
          <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
            <span class="stat-label">Organization Fee &middot; <?= e($currentSem) ?>, AY <?= e(setting('academic_year')) ?></span>
            <span class="ms-auto small fw-semibold text-navy"><?= money($feeCollected) ?> of <?= money($feeExpected) ?> &middot; <?= $feeRate ?>%</span>
          </div>
          <div class="fin-fee-bar"><div style="width:<?= min(100, $feeRate) ?>%"></div></div>
          <div class="xsmall text-muted mt-2"><?= $activeStudents ?> active student(s) &times; <?= money($fee) ?> per student, per semester &middot; <?= money($feePending) ?> awaiting verification</div>
        </div></div>
      </div>
    </div>
  </div>
</div>

<div class="row g-3 mb-4">
  <?php
  $small = [
    ['Net This Month', money($mon['net']), 'bi-calendar-week', 'fin-icon-navy'],
    ['Verified Transactions', number_format($verifiedCount), 'bi-patch-check', 'fin-icon-ok'],
    ['Awaiting Verification', number_format($pendingCount), 'bi-hourglass-split', 'fin-icon-warn'],
    ['Rejected', number_format($rejectedCount), 'bi-x-circle', 'fin-icon-bad'],
    ['Transactions This Month', number_format($monthCount), 'bi-arrow-left-right', 'fin-icon-navy'],
    ['Org Fee Awaiting Verification', money($feePending), 'bi-cash-coin', 'fin-icon-warn'],
  ];
  foreach ($small as [$l, $v, $ic, $cls]): ?>
  <div class="col-6 col-md-4 col-xl-2">
    <div class="card h-100 fin-small"><div class="card-body d-flex align-items-center gap-2 py-2 px-3">
      <div class="stat-icon <?= $cls ?>" style="width:36px;height:36px;min-width:36px;font-size:1rem;"><i class="bi <?= $ic ?>"></i></div>
      <div class="min-w-0"><div class="stat-value text-truncate" style="font-size:1.05rem;"><?= $v ?></div>
      <div class="stat-label"><?= e($l) ?></div></div>
    </div></div>
  </div>
  <?php endforeach; ?>
</div>

<div class="row g-3">
  <div class="col-lg-6"><div class="card section-card h-100">
    <div class="card-header"><i class="bi bi-bar-chart me-2 text-orange"></i><strong>Income vs Expenses by Month</strong><span class="text-muted xsmall ms-auto">verified records</span></div>
    <div class="card-body chart-box"><canvas id="chIE"></canvas></div></div></div>
  <div class="col-lg-6"><div class="card section-card h-100">
    <div class="card-header"><i class="bi bi-graph-up me-2 text-orange"></i><strong>Monthly Net Balance</strong></div>
    <div class="card-body chart-box"><canvas id="chNet"></canvas></div></div></div>
  <div class="col-lg-4"><div class="card section-card h-100">
    <div class="card-header"><i class="bi bi-tags me-2 text-orange"></i><strong>Expenses by Category</strong></div>
    <div class="card-body chart-box"><canvas id="chExpC"></canvas></div></div></div>
  <div class="col-lg-4"><div class="card section-card h-100">
    <div class="card-header"><i class="bi bi-tags me-2 text-orange"></i><strong>Income by Category</strong></div>
    <div class="card-body chart-box"><canvas id="chIncC"></canvas></div></div></div>
  <div class="col-lg-4"><div class="card section-card h-100">
    <div class="card-header"><i class="bi bi-pie-chart me-2 text-orange"></i><strong>Transaction Status</strong></div>
    <div class="card-body chart-box"><canvas id="chStat"></canvas></div></div></div>
</div>
<?php require_once __DIR__ . '/../../src/footer.php'; ?>