<?php
require_once __DIR__ . '/../../src/auth.php';
require_permission('dashboard.view');

 $sections = [
  ['Attendance Reports', 'bi-clipboard-data', 'reports.attendance', [
      ['Event Attendance', 'attendance/reports.php?report=event', 'Totals, rates and per-status counts per event'],
      ['Student Attendance', 'attendance/reports.php?report=student', 'Per-student attendance performance'],
      ['Attendance Summary', 'attendance/reports.php?report=summary', 'Aggregated totals by course'],
  ]],
  ['Financial Reports', 'bi-file-earmark-bar-graph', 'reports.finance', [
      ['All Financial Reports', 'finance/reports.php', 'Income, expenses, summaries, statements, org fee, audit trail'],
  ]],
  ['Compliance Reports', 'bi-file-earmark-check', 'reports.compliance', [
      ['Generated Documents', 'compliance/generated.php', 'All documents produced from templates'],
      ['Template Usage', 'compliance/reports.php', 'Usage counts per template and version history'],
  ]],
  ['Student Reports', 'bi-mortarboard', 'students.view', [
      ['Student Directory', 'students/index.php', 'Full directory with CSV export'],
  ]],
];
 $page_title = 'Report Center';
require_once __DIR__ . '/../../src/header.php';
?>
<div class="d-flex align-items-center gap-2 mb-3">
  <div class="stat-icon stat-icon-orange"><i class="bi bi-collection"></i></div>
  <div>
    <div class="fw-bold text-navy">Report Center</div>
    <div class="xsmall text-muted">Every report in one place &mdash; showing only what your role can access</div>
  </div>
</div>
<div class="row g-3">
  <?php foreach ($sections as [$title, $icon, $perm, $items]): if (!can($perm)) continue; ?>
  <div class="col-12">
    <div class="card section-card">
      <div class="card-header"><i class="bi <?= e($icon) ?> me-2 text-orange"></i><strong><?= e($title) ?></strong></div>
      <div class="card-body">
        <div class="row g-2">
          <?php foreach ($items as [$label, $url, $desc]): ?>
          <div class="col-12 col-md-6 col-xl-4">
            <a class="report-link p-3 h-100 d-block" href="<?= u($url) ?>">
              <div class="fw-semibold text-navy small"><?= e($label) ?></div>
              <div class="xsmall text-muted mt-1"><?= e($desc) ?></div>
            </a>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
  </div>
  <?php endforeach; ?>
</div>
<?php require_once __DIR__ . '/../../src/footer.php'; ?>