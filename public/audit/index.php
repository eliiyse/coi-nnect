<?php
require_once __DIR__ . '/../../src/auth.php';
require_permission('audit.view');

 $cards = [
    ['Pending Verification', (int)scalar("SELECT COUNT(*) FROM financial_transactions WHERE status='Submitted'"), 'bi-hourglass-split', 'finance/verification.php'],
    ['Verified This Month', (int)scalar("SELECT COUNT(*) FROM financial_transactions WHERE status='Verified' AND verification_date >= DATE_FORMAT(NOW(),'%Y-%m-01')"), 'bi-patch-check', 'finance/reports.php?report=verified'],
    ['Rejected This Month', (int)scalar("SELECT COUNT(*) FROM financial_transactions WHERE status='Rejected' AND verification_date >= DATE_FORMAT(NOW(),'%Y-%m-01')"), 'bi-x-circle', 'finance/reports.php?report=audit'],
    ['Activity Logs This Month', (int)scalar("SELECT COUNT(*) FROM activity_logs WHERE created_at >= DATE_FORMAT(NOW(),'%Y-%m-01')"), 'bi-journal-text', 'audit/logs.php'],
];
 $statuses = rows('SELECT status, COUNT(*) c FROM financial_transactions GROUP BY status');
add_chart('chAuditStat', ['type'=>'doughnut','data'=>['labels'=>array_column($statuses,'status'),
    'datasets'=>[['data'=>array_map('intval', array_column($statuses,'c')),'backgroundColor'=>['#6c757d','#0dcaf0','#198754','#dc3545']]]],
    'options'=>['responsive'=>true,'maintainAspectRatio'=>false,'cutout'=>'62%','plugins'=>['legend'=>['position'=>'bottom']]]]);
 $recentLogs = rows('SELECT a.*, u.username FROM activity_logs a LEFT JOIN users u ON u.id=a.user_id ORDER BY a.created_at DESC LIMIT 10');
 $recentVer = rows("SELECT v.*, t.reference_number, u.username actor FROM financial_verifications v
                   JOIN financial_transactions t ON t.id=v.transaction_id LEFT JOIN users u ON u.id=v.user_id
                   ORDER BY v.created_at DESC LIMIT 10");
 $page_title = 'Audit Dashboard';
require_once __DIR__ . '/../../src/header.php';
?>
<div class="row g-3 mb-4">
  <?php foreach ($cards as [$label, $value, $icon, $href]): ?>
  <div class="col-6 col-md-3"><a class="card stat-card h-100 text-decoration-none" href="<?= u($href) ?>">
    <div class="card-body d-flex align-items-center gap-3">
      <div class="stat-icon stat-icon-navy"><i class="bi <?= $icon ?>"></i></div>
      <div><div class="stat-value"><?= number_format($value) ?></div><div class="stat-label"><?= e($label) ?></div></div>
    </div></a></div>
  <?php endforeach; ?>
</div>
<div class="row g-3 mb-4">
  <div class="col-lg-5"><div class="card section-card h-100">
    <div class="card-header"><i class="bi bi-pie-chart me-2 text-orange"></i><strong>Transaction Status Distribution</strong></div>
    <div class="card-body chart-box"><canvas id="chAuditStat"></canvas></div></div></div>
  <div class="col-lg-7"><div class="card section-card h-100">
    <div class="card-header"><i class="bi bi-patch-check me-2 text-orange"></i><strong>Recent Verification Actions</strong>
      <a class="btn btn-sm btn-outline-navy ms-auto" href="<?= u('finance/verification.php') ?>">Open queue</a></div>
    <div class="table-responsive"><table class="table table-sm align-middle mb-0">
      <thead><tr><th>Date</th><th>Transaction</th><th>Action</th><th>By</th><th>Remarks</th></tr></thead>
      <tbody><?php foreach ($recentVer as $v): ?>
        <tr><td class="small"><?= dt_fmt($v['created_at']) ?></td><td class="small fw-semibold"><?= e($v['reference_number']) ?></td>
            <td><?= badge($v['action']) ?></td><td class="small"><?= e($v['actor'] ?: '—') ?></td><td class="small text-muted"><?= e($v['remarks'] ?: '—') ?></td></tr>
      <?php endforeach; ?></tbody>
    </table></div></div></div>
</div>
<div class="card section-card">
  <div class="card-header"><i class="bi bi-journal-text me-2 text-orange"></i><strong>Recent Activity</strong>
    <a class="btn btn-sm btn-outline-navy ms-auto" href="<?= u('audit/logs.php') ?>">View all logs</a></div>
  <div class="table-responsive"><table class="table table-sm align-middle mb-0">
    <thead><tr><th>Date &amp; Time</th><th>User</th><th>Role</th><th>Action</th><th>Module</th><th>Description</th></tr></thead>
    <tbody><?php foreach ($recentLogs as $l): ?>
      <tr><td class="small"><?= dt_fmt($l['created_at']) ?></td><td class="small fw-semibold"><?= e($l['username'] ?: '—') ?></td>
          <td class="small text-muted"><?= e($l['role'] ?: '—') ?></td><td class="small"><?= e($l['action']) ?></td>
          <td class="small"><?= e($l['module']) ?></td><td class="small text-muted"><?= e($l['description'] ?: '—') ?></td></tr>
    <?php endforeach; ?></tbody>
  </table></div>
</div>
<?php require_once __DIR__ . '/../../src/footer.php'; ?>