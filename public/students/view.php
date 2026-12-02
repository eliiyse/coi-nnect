<?php
require_once __DIR__ . '/../../src/auth.php';
require_login();

if (($_SESSION['role'] ?? '') === 'student') {
    if (empty($_SESSION['student_id'])) { flash('warning', 'No student record is linked to your account.'); redirect(u('dashboard.php')); }
    $_GET['id'] = $_SESSION['student_id'];
} else {
    require_permission('students.view');
}
 $s = row('SELECT * FROM students WHERE id=?', [(int)($_GET['id'] ?? 0)]);
if (!$s) { flash('warning', 'Student not found.'); redirect(u(($_SESSION['role'] === 'student') ? 'dashboard.php' : 'students/index.php')); }

 $attSummary = [];
foreach (rows('SELECT status, COUNT(*) c FROM attendance WHERE student_id=? GROUP BY status', [$s['id']]) as $r) $attSummary[$r['status']] = (int)$r['c'];
 $attTotal = array_sum($attSummary);
 $attendance = rows('SELECT a.*, e.event_name, u.username rec FROM attendance a JOIN events e ON e.id=a.event_id
                    LEFT JOIN users u ON u.id=a.recorded_by WHERE a.student_id=? ORDER BY a.attendance_date DESC LIMIT 15', [$s['id']]);
 $registrations = rows('SELECT r.*, e.event_name, e.event_date, e.venue FROM event_registrations r JOIN events e ON e.id=r.event_id
                      WHERE r.student_id=? ORDER BY r.registration_date DESC LIMIT 15', [$s['id']]);
 $documents = rows('SELECT g.*, t.template_name, u.username gen FROM generated_documents g
                   JOIN compliance_templates t ON t.id=g.template_id
                   LEFT JOIN users u ON u.id=g.generated_by WHERE g.student_id=? ORDER BY g.created_at DESC LIMIT 15', [$s['id']]);
 $posHist = position_history((int)$s['id']);
 $canManage = can('students.manage');
 $own = (($_SESSION['role'] ?? '') === 'student');
 $showFees = can('finance.view') || $own;

 $curAy = current_ay();
 $curSem = current_semester();
 $feeCur = $showFees ? row('SELECT * FROM org_fee_payments WHERE student_id=? AND academic_year=? AND semester=?', [$s['id'], $curAy, $curSem]) : null;
 $feeAll = $showFees ? rows('SELECT f.*, u.username recBy FROM org_fee_payments f LEFT JOIN users u ON u.id=f.recorded_by
                            WHERE f.student_id=? ORDER BY f.date_paid DESC', [$s['id']]) : [];
 $feeTotalPaid = 0;
foreach ($feeAll as $f) if ($f['status'] === 'Paid') $feeTotalPaid += (float)$f['amount'];
 $fee = (float)setting('org_fee_amount', '200');
 $page_title = $own ? 'My Profile' : 'Student Profile';
require_once __DIR__ . '/../../src/header.php';
?>

<div class="card section-card mb-3">
  <div class="card-body d-flex flex-wrap align-items-center gap-3">
    <span class="avatar-lg"><?= e(mb_strtoupper(mb_substr($s['first_name'], 0, 1) . mb_substr($s['last_name'], 0, 1))) ?></span>
    <div class="min-w-0">
      <h5 class="mb-0 fw-bold text-navy"><?= e($s['first_name'] . ' ' . ($s['middle_name'] ? mb_substr($s['middle_name'], 0, 1) . '. ' : '') . $s['last_name']) ?></h5>
      <div class="text-muted small"><?= e($s['student_id']) ?> &middot; <?= e($s['program']) ?> <?= (int)$s['year_level'] ?>&ndash;<?= e($s['section']) ?> &middot; <?= e($s['org_position']) ?></div>
    </div>
    <div class="ms-auto d-flex gap-2"><?= badge($s['status']) ?>
      <?php if ($canManage): ?>
        <a class="btn btn-sm btn-outline-navy" href="<?= u('students/edit.php?id=' . $s['id']) ?>"><i class="bi bi-pencil"></i> Edit</a>
      <?php endif; ?>
    </div>
  </div>
</div>

<ul class="nav nav-tabs mb-3" role="tablist">
  <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tInfo"><i class="bi bi-info-circle me-1"></i>Student Information</button></li>
  <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tPos"><i class="bi bi-award me-1"></i>Position History</button></li>
  <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tAtt"><i class="bi bi-clock-history me-1"></i>Attendance History</button></li>
  <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tEvt"><i class="bi bi-calendar-check me-1"></i>Event Participation</button></li>
  <?php if ($showFees): ?><li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tFee"><i class="bi bi-cash-coin me-1"></i>Organization Fee</button></li><?php endif; ?>
  <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tDoc"><i class="bi bi-file-earmark-text me-1"></i>Documents</button></li>
</ul>

<div class="tab-content">
  <div class="tab-pane fade show active" id="tInfo">
    <div class="card section-card"><div class="card-body">
      <div class="row g-3 small">
        <?php
        $info = [['Student ID',$s['student_id']],['First Name',$s['first_name']],['Middle Name',$s['middle_name'] ?: '—'],['Last Name',$s['last_name']],
                 ['Email',$s['email'] ?: '—'],['Contact Number',$s['contact_number'] ?: '—'],['Program',$s['program']],
                 ['Year Level',$s['year_level']],['Section',$s['section']],['Organization Position',$s['org_position']],
                 ['Status',$s['status']],['Date Registered',d_fmt($s['date_registered'])]];
        foreach ($info as [$l,$v]): ?>
        <div class="col-md-4 col-6"><div class="p-2 rounded bg-light h-100">
          <div class="xsmall text-uppercase text-muted fw-semibold"><?= e($l) ?></div>
          <div class="fw-semibold text-navy"><?= e($v) ?></div></div></div>
        <?php endforeach; ?>
      </div>
    </div></div>
  </div>

  <div class="tab-pane fade" id="tPos">
    <div class="row g-3 mb-3">
      <div class="col-12 col-md-6">
        <div class="card stat-card h-100"><div class="card-body d-flex align-items-center gap-3">
          <div class="stat-icon stat-icon-orange"><i class="bi bi-award"></i></div>
          <div><div class="stat-value" style="font-size:1.15rem;"><?= e(current_position((int)$s['id'])) ?></div><div class="stat-label">Current Position</div></div>
        </div></div>
      </div>
      <div class="col-12 col-md-6">
        <div class="card stat-card h-100"><div class="card-body d-flex align-items-center gap-3">
          <div class="stat-icon stat-icon-navy"><i class="bi bi-award-fill"></i></div>
          <div><div class="stat-value"><?= count(array_filter($posHist, fn($p) => $p['position_title'] !== 'Member')) ?></div><div class="stat-label">Officer Terms Served</div></div>
        </div></div>
      </div>
    </div>
    <div class="card section-card">
      <div class="card-header"><i class="bi bi-award me-2 text-orange"></i><strong>Position History</strong></div>
      <div class="table-responsive"><table class="table table-sm table-hover align-middle mb-0">
        <thead><tr><th>Position</th><th>Term</th><th>Status</th><th>Started</th><th>Ended</th><th>Appointed By</th><th>Remarks</th></tr></thead>
        <tbody>
        <?php if (!$posHist): ?><tr><td colspan="7" class="text-muted small py-3 text-center">No position records yet.</td></tr><?php endif; ?>
        <?php foreach ($posHist as $ph): ?>
          <tr>
            <td class="small fw-semibold text-navy"><?= e($ph['position_title']) ?></td>
            <td class="small"><?= e($ph['semester']) ?>, AY <?= e($ph['academic_year']) ?></td>
            <td><?= $ph['is_current'] ? '<span class="badge badge-soft-success rounded-pill">Current</span>' : '<span class="badge badge-soft-secondary rounded-pill">Ended</span>' ?></td>
            <td class="small"><?= d_fmt($ph['started_on']) ?></td>
            <td class="small"><?= $ph['ended_on'] ? d_fmt($ph['ended_on']) : '—' ?></td>
            <td class="small text-muted"><?= e($ph['apptBy'] ?? 'System') ?></td>
            <td class="small text-muted"><?= e($ph['remarks'] ?: '—') ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php if ($canManage): ?>
      <div class="card-footer bg-white">
        <a class="btn btn-sm btn-outline-navy w-100" href="<?= u('students/positions.php') ?>"><i class="bi bi-pencil-square me-1"></i>Manage Positions</a>
      </div>
      <?php endif; ?>
    </div>
  </div>

  <div class="tab-pane fade" id="tAtt">
    <div class="row g-2 mb-3">
      <?php foreach (['Present'=>'success','Late'=>'warning','Excused'=>'secondary','Absent'=>'danger'] as $st => $cls): ?>
      <div class="col-6 col-md-3"><div class="card stat-card"><div class="card-body py-2 px-3 d-flex justify-content-between align-items-center">
        <span class="small fw-semibold"><?= $st ?></span><span class="badge badge-soft-<?= $cls ?> rounded-pill"><?= $attSummary[$st] ?? 0 ?></span>
      </div></div></div>
      <?php endforeach; ?>
    </div>
    <div class="card section-card">
      <div class="card-header"><strong>Attendance Records</strong><span class="text-muted small ms-2">Attendance rate: <?= rate(($attSummary['Present'] ?? 0) + ($attSummary['Late'] ?? 0), $attTotal) ?></span></div>
      <div class="table-responsive"><table class="table table-sm table-hover align-middle mb-0">
        <thead><tr><th>Event</th><th>Date</th><th>Time</th><th>Status</th><th>Recorded By</th></tr></thead>
        <tbody>
        <?php if (!$attendance): ?><tr><td colspan="5" class="text-muted small py-3 text-center">No attendance records.</td></tr><?php endif; ?>
        <?php foreach ($attendance as $a): ?>
          <tr><td class="small fw-semibold"><?= e($a['event_name']) ?></td><td class="small"><?= d_fmt($a['attendance_date']) ?></td>
              <td class="small"><?= t_fmt($a['time_in']) ?></td><td><?= badge($a['status']) ?></td><td class="small text-muted"><?= e($a['rec'] ?: '—') ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    </div>
  </div>

  <div class="tab-pane fade" id="tEvt">
    <div class="card section-card">
      <div class="card-header"><strong>Event Registrations</strong></div>
      <div class="table-responsive"><table class="table table-sm table-hover align-middle mb-0">
        <thead><tr><th>Event</th><th>Event Date</th><th>Venue</th><th>Registered On</th><th>Status</th></tr></thead>
        <tbody>
        <?php if (!$registrations): ?><tr><td colspan="5" class="text-muted small py-3 text-center">No event registrations.</td></tr><?php endif; ?>
        <?php foreach ($registrations as $r): ?>
          <tr><td class="small fw-semibold"><?= e($r['event_name']) ?></td><td class="small"><?= d_fmt($r['event_date']) ?></td>
              <td class="small"><?= e($r['venue'] ?: '—') ?></td><td class="small"><?= dt_fmt($r['registration_date']) ?></td><td><?= badge($r['status']) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    </div>
  </div>

  <?php if ($showFees): ?>
  <div class="tab-pane fade" id="tFee">
    <div class="row g-3 mb-3">
      <div class="col-12 col-md-4">
        <div class="card fin-mid h-100"><div class="card-body">
          <div class="stat-label">Current Semester <span class="text-lowercase"><?= e($curSem) ?> &middot; AY <?= e($curAy) ?></span></div>
          <?php if ($feeCur && $feeCur['status'] === 'Paid'): ?>
            <div class="fin-mid-value text-success">Paid</div>
            <div class="fin-mid-sub"><?= money($feeCur['amount']) ?> &middot; <?= d_fmt($feeCur['date_paid']) ?></div>
          <?php elseif ($feeCur && $feeCur['status'] === 'Exempted'): ?>
            <div class="fin-mid-value text-navy">Exempted</div>
            <div class="fin-mid-sub"><?= e($feeCur['remarks'] ?: 'Exempted by the organization') ?></div>
          <?php elseif ($feeCur && $feeCur['status'] === 'Exemption Pending'): ?>
            <div class="fin-mid-value" style="color:#0a7f9e;">Exemption Pending</div>
            <div class="fin-mid-sub"><?= e($feeCur['exemption_reason'] ?: 'Awaiting administrator approval') ?></div>
          <?php else: ?>
            <div class="fin-mid-value" style="color:#b8860b;">Pending</div>
            <div class="fin-mid-sub"><?= money($fee) ?> due &middot; pay to the Treasurer / Finance Officer</div>
          <?php endif; ?>
        </div></div>
      </div>
      <div class="col-6 col-md-4">
        <div class="card stat-card h-100"><div class="card-body d-flex align-items-center gap-3">
          <div class="stat-icon stat-icon-orange"><i class="bi bi-cash-stack"></i></div>
          <div><div class="stat-value"><?= money($feeTotalPaid) ?></div><div class="stat-label">Total Paid All Time</div></div>
        </div></div>
      </div>
      <div class="col-6 col-md-4">
        <div class="card stat-card h-100"><div class="card-body d-flex align-items-center gap-3">
          <div class="stat-icon stat-icon-navy"><i class="bi bi-collection"></i></div>
          <div><div class="stat-value"><?= count(array_filter($feeAll, fn($f) => $f['status'] === 'Paid')) ?></div><div class="stat-label">Semesters Paid</div></div>
        </div></div>
      </div>
    </div>
    <div class="card section-card">
      <div class="card-header"><i class="bi bi-cash-coin me-2 text-orange"></i><strong>Organization Fee Payment History</strong></div>
      <div class="table-responsive"><table class="table table-sm table-hover align-middle mb-0">
        <thead><tr><th>Academic Year</th><th>Semester</th><th>Status</th><th class="text-end">Amount</th><th>Date Paid</th><th>Recorded By</th><th>Remarks</th></tr></thead>
        <tbody>
        <?php if (!$feeAll): ?><tr><td colspan="7" class="text-muted small py-3 text-center">No organization fee records yet.</td></tr><?php endif; ?>
        <?php foreach ($feeAll as $f): ?>
          <tr>
            <td class="small fw-semibold"><?= e($f['academic_year']) ?></td>
            <td class="small"><?= e($f['semester']) ?></td>
            <td><?= badge($f['status']) ?></td>
            <td class="small text-end fw-semibold"><?= $f['status'] === 'Exempted' || $f['status'] === 'Exemption Pending' ? '—' : money($f['amount']) ?></td>
            <td class="small"><?= d_fmt($f['date_paid']) ?></td>
            <td class="small text-muted"><?= e($f['recBy'] ?: '—') ?></td>
            <td class="small text-muted"><?= e($f['exemption_reason'] ?: ($f['remarks'] ?: '—')) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php if ($own): ?><div class="card-body py-2 small text-muted border-top"><i class="bi bi-info-circle me-1 text-orange"></i>
        The organization fee is <?= money($fee) ?> per student, per semester (2 semesters per academic year). For questions or to settle a pending payment, please contact the Treasurer or the Finance Officer.</div><?php endif; ?>
    </div>
  </div>
  <?php endif; ?>

  <div class="tab-pane fade" id="tDoc">
    <div class="card section-card">
      <div class="card-header"><strong>Generated Documents</strong></div>
      <div class="table-responsive"><table class="table table-sm table-hover align-middle mb-0">
        <thead><tr><th>Document</th><th>Template</th><th>Generated By</th><th>Date</th><th></th></tr></thead>
        <tbody>
        <?php if (!$documents): ?><tr><td colspan="5" class="text-muted small py-3 text-center">No documents for this student.</td></tr><?php endif; ?>
        <?php foreach ($documents as $d): ?>
          <tr><td class="small fw-semibold"><?= e($d['title']) ?></td><td class="small"><?= e($d['template_name']) ?></td>
              <td class="small text-muted"><?= e($d['gen'] ?: '—') ?></td><td class="small"><?= dt_fmt($d['created_at']) ?></td>
              <td class="text-end"><?php if (can('compliance.view')): ?><a class="btn btn-sm btn-light border" href="<?= u('compliance/generated.php?view=' . $d['id']) ?>"><i class="bi bi-eye"></i> Open</a><?php endif; ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    </div>
  </div>
</div>

<script>
(function () {
  var hash = (location.hash || '').replace('#', '');
  var map = { fee: 'tFee', att: 'tAtt', doc: 'tDoc', pos: 'tPos', evt: 'tEvt', info: 'tInfo' };
  if (hash && map[hash]) {
    var target = document.getElementById(map[hash]);
    if (target) {
      var trigger = document.querySelector('[data-bs-target="#' + map[hash] + '"]');
      if (trigger) {
        document.querySelectorAll('.nav-tabs .nav-link').forEach(function (t) { t.classList.remove('active'); });
        document.querySelectorAll('.tab-pane').forEach(function (p) { p.classList.remove('show', 'active'); });
        trigger.classList.add('active');
        target.classList.add('show', 'active');
      }
    }
  }
})();
</script>
<?php require_once __DIR__ . '/../../src/footer.php'; ?>