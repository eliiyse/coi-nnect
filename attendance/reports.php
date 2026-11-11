<?php
require_once __DIR__ . '/../includes/auth.php';
require_permission('reports.attendance');

 $from = $_GET['from'] ?? ''; $to = $_GET['to'] ?? '';
 $event = (int)($_GET['event'] ?? 0); $student = trim($_GET['student'] ?? '');
 $course = $_GET['course'] ?? ''; $year = (int)($_GET['year'] ?? 0);
 $report = in_array($_GET['report'] ?? '', ['event','student','summary']) ? $_GET['report'] : 'event';

 $evW = []; $evP = [];
if ($from) { $evW[] = 'e.event_date >= ?'; $evP[] = $from; }
if ($to)   { $evW[] = 'e.event_date <= ?'; $evP[] = $to; }
if ($event) { $evW[] = 'e.id = ?'; $evP[] = $event; }
if ($course) { $evW[] = 's.course = ?'; $evP[] = $course; }
if ($year) { $evW[] = 's.year_level = ?'; $evP[] = $year; }
 $attJoin = ($course || $year) ? 'JOIN students s ON s.id = a.student_id' : 'LEFT JOIN students s ON s.id = a.student_id';
 $evWhere = $evW ? 'WHERE ' . implode(' AND ', $evW) : '';

 $stW = []; $stP = [];
if ($from) { $stW[] = 'a.attendance_date >= ?'; $stP[] = $from; }
if ($to)   { $stW[] = 'a.attendance_date <= ?'; $stP[] = $to; }
if ($event) { $stW[] = 'a.event_id = ?'; $stP[] = $event; }
if ($student !== '') { $like = "%$student%"; $stW[] = '(s.student_id LIKE ? OR s.first_name LIKE ? OR s.last_name LIKE ?)'; array_push($stP, $like, $like, $like); }
if ($course) { $stW[] = 's.course = ?'; $stP[] = $course; }
if ($year) { $stW[] = 's.year_level = ?'; $stP[] = $year; }
 $stWhere = $stW ? 'WHERE ' . implode(' AND ', $stW) : '';

if (($_GET['export'] ?? '') === 'csv') {
    if ($report === 'student') {
        $data = array_map(fn($r) => [$r['student_id'], $r['name'], $r['course'], $r['total'], $r['p'], $r['l'], $r['x'], $r['ab'], round(($r['p'] + $r['l']) / max(1, $r['total']) * 100, 1) . '%'],
            rows("SELECT s.student_id, CONCAT(s.last_name, ', ', s.first_name) name, s.course,
                         COUNT(a.id) total, SUM(a.status='Present') p, SUM(a.status='Late') l, SUM(a.status='Excused') x, SUM(a.status='Absent') ab
                  FROM students s LEFT JOIN attendance a ON a.student_id = s.id $stWhere
                  GROUP BY s.id HAVING total > 0 ORDER BY s.last_name", $stP));
        export_csv('student_attendance_report.csv', ['Student ID','Student','Course','Total Events','Present','Late','Excused','Absent','Attendance Rate'], $data);
    } elseif ($report === 'summary') {
        $data = array_map(fn($r) => [$r['course'], $r['total'], $r['p'], $r['l'], $r['x'], $r['ab'], round(($r['p'] + $r['l']) / max(1, $r['total']) * 100, 1) . '%'],
            rows("SELECT s.course, COUNT(a.id) total, SUM(a.status='Present') p, SUM(a.status='Late') l, SUM(a.status='Excused') x, SUM(a.status='Absent') ab
                  FROM attendance a JOIN students s ON s.id = a.student_id $stWhere GROUP BY s.course ORDER BY s.course", $stP));
        export_csv('attendance_summary_by_course.csv', ['Course','Records','Present','Late','Excused','Absent','Rate'], $data);
    } else {
        $data = array_map(fn($r) => [$r['event_name'], $r['event_date'], $r['registered'], $r['p'], $r['l'], $r['x'], $r['ab'], $r['total'], round(($r['p'] + $r['l']) / max(1, $r['total']) * 100, 1) . '%'],
            rows("SELECT e.event_name, e.event_date,
                         (SELECT COUNT(*) FROM event_registrations r WHERE r.event_id=e.id AND r.status='Registered') registered,
                         COUNT(a.id) total, SUM(a.status='Present') p, SUM(a.status='Late') l, SUM(a.status='Excused') x, SUM(a.status='Absent') ab
                  FROM events e LEFT JOIN attendance a ON a.event_id = e.id $attJoin $evWhere
                  GROUP BY e.id ORDER BY e.event_date DESC", $evP));
        export_csv('event_attendance_report.csv', ['Event','Date','Registered','Present','Late','Excused','Absent','Total Records','Attendance Rate'], $data);
    }
}

 $eventRows = rows("SELECT e.event_name, e.event_date,
        (SELECT COUNT(*) FROM event_registrations r WHERE r.event_id=e.id AND r.status='Registered') registered,
        COUNT(a.id) total, SUM(a.status='Present') p, SUM(a.status='Late') l, SUM(a.status='Excused') x, SUM(a.status='Absent') ab
        FROM events e LEFT JOIN attendance a ON a.event_id = e.id $attJoin $evWhere
        GROUP BY e.id ORDER BY e.event_date DESC", $evP);
 $studentRows = rows("SELECT s.student_id, CONCAT(s.last_name, ', ', s.first_name) name, s.course, s.year_level,
        COUNT(a.id) total, SUM(a.status='Present') p, SUM(a.status='Late') l, SUM(a.status='Excused') x, SUM(a.status='Absent') ab
        FROM students s LEFT JOIN attendance a ON a.student_id = s.id $stWhere
        GROUP BY s.id HAVING total > 0 ORDER BY s.last_name", $stP);
 $courseRows = rows("SELECT s.course, COUNT(a.id) total, SUM(a.status='Present') p, SUM(a.status='Late') l, SUM(a.status='Excused') x, SUM(a.status='Absent') ab
        FROM attendance a JOIN students s ON s.id = a.student_id $stWhere GROUP BY s.course ORDER BY s.course", $stP);
 $sumTotal = array_sum(array_column($eventRows, 'total'));
 $eventList = rows('SELECT id, event_name FROM events ORDER BY event_date DESC');
 $courses = rows('SELECT DISTINCT course FROM students ORDER BY course');
 $reportLabels = ['event' => 'Event Attendance Report', 'student' => 'Student Attendance Report', 'summary' => 'Attendance Summary by Course'];
 $filterBits = [];
if ($from) $filterBits[] = 'From ' . d_fmt($from);
if ($to) $filterBits[] = 'To ' . d_fmt($to);
if ($event) { foreach ($eventList as $ev) { if ((int)$ev['id'] === $event) $filterBits[] = 'Event: ' . $ev['event_name']; } }
if ($student !== '') $filterBits[] = 'Student: ' . $student;
if ($course) $filterBits[] = 'Course: ' . $course;
if ($year) $filterBits[] = 'Year: ' . $year;
 $page_title = 'Attendance Reports';
require_once __DIR__ . '/../includes/header.php';
?>

<style>
.report-table th, .report-table td { padding: .5rem .75rem; vertical-align: middle; }
.report-table thead th { white-space: nowrap; font-size: .8rem; }
@media (max-width: 575.98px) {
  .report-table th, .report-table td { padding: .4rem .5rem; }
}
@media print {
  @page { size: A4 landscape; margin: 10mm; }
  html, body { background: #fff !important; width: 100% !important; height: auto !important; overflow: visible !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
  .no-print, .sidebar, #sidebar, .topbar, .navbar, .app-header, header, footer { display: none !important; }
  .app-wrapper, .wrapper, .main, .main-content, .content, .page-content, main, .container, .container-fluid { display: block !important; margin: 0 !important; padding: 0 !important; width: 100% !important; max-width: 100% !important; min-height: 0 !important; }
  .card { border: 1px solid #dee2e6 !important; box-shadow: none !important; margin-bottom: 8mm !important; }
  .card-header { background: #fff !important; }
  .table-responsive { overflow: visible !important; width: 100% !important; }
  .report-table { width: 100% !important; font-size: 9pt; }
  .report-table th, .report-table td { padding: .3rem .4rem !important; white-space: normal !important; }
  .report-table thead { display: table-header-group; }
  .report-table tr { break-inside: avoid; page-break-inside: avoid; }
  .stat-card { break-inside: avoid; }
}
</style>

<div class="d-none d-print-block mb-3">
  <h5 class="mb-1"><?= e($reportLabels[$report]) ?></h5>
  <div class="small"><?= $filterBits ? e(implode(' · ', $filterBits)) . ' · ' : '' ?>Generated <?= e(date('F j, Y g:i A')) ?></div>
</div>

<div class="card section-card mb-3 no-print"><div class="card-body">
  <form class="row g-2 align-items-end" method="get">
    <input type="hidden" name="report" value="<?= e($report) ?>">
    <div class="col-6 col-md-2"><label class="form-label small fw-semibold">From</label><input type="date" name="from" class="form-control form-control-sm" value="<?= e($from) ?>"></div>
    <div class="col-6 col-md-2"><label class="form-label small fw-semibold">To</label><input type="date" name="to" class="form-control form-control-sm" value="<?= e($to) ?>"></div>
    <div class="col-6 col-md-3"><label class="form-label small fw-semibold">Event</label>
      <select name="event" class="form-select form-select-sm"><option value="0">All events</option>
        <?php foreach ($eventList as $ev): ?><option value="<?= $ev['id'] ?>" <?= $event === (int)$ev['id'] ? 'selected' : '' ?>><?= e($ev['event_name']) ?></option><?php endforeach; ?></select></div>
    <div class="col-6 col-md-2"><label class="form-label small fw-semibold">Student</label>
      <input type="text" name="student" class="form-control form-control-sm" placeholder="ID or name" value="<?= e($student) ?>"></div>
    <div class="col-6 col-md-1"><label class="form-label small fw-semibold">Course</label>
      <select name="course" class="form-select form-select-sm"><option value="">All</option>
        <?php foreach ($courses as $c): ?><option value="<?= e($c['course']) ?>" <?= $course === $c['course'] ? 'selected' : '' ?>><?= e($c['course']) ?></option><?php endforeach; ?></select></div>
    <div class="col-6 col-md-1"><label class="form-label small fw-semibold">Year</label>
      <select name="year" class="form-select form-select-sm"><option value="0">All</option>
        <?php for ($y = 1; $y <= 5; $y++): ?><option value="<?= $y ?>" <?= $year === $y ? 'selected' : '' ?>><?= $y ?></option><?php endfor; ?></select></div>
    <div class="col-12 col-md-1"><button class="btn btn-orange btn-sm w-100"><i class="bi bi-funnel"></i> Apply</button></div>
  </form>
</div></div>

<ul class="nav nav-tabs flex-wrap mb-3 no-print">
  <li class="nav-item"><a class="nav-link <?= $report === 'event' ? 'active' : '' ?>" href="<?= u('attendance/reports.php?report=event') ?>">Event Attendance</a></li>
  <li class="nav-item"><a class="nav-link <?= $report === 'student' ? 'active' : '' ?>" href="<?= u('attendance/reports.php?report=student') ?>">Student Attendance</a></li>
  <li class="nav-item"><a class="nav-link <?= $report === 'summary' ? 'active' : '' ?>" href="<?= u('attendance/reports.php?report=summary') ?>">Summary by Course</a></li>
  <li class="ms-lg-auto flex-grow-1 flex-lg-grow-0 d-flex flex-column flex-sm-row gap-2 align-items-stretch align-items-sm-center justify-content-sm-end pt-2 pt-lg-0 pb-1">
    <button type="button" class="btn btn-navy btn-sm text-nowrap" onclick="window.print()"><i class="bi bi-printer"></i> Print / Save as PDF</button>
    <a class="btn btn-orange btn-sm text-nowrap" href="<?= u('attendance/reports.php?report=' . $report . '&export=csv&' . http_build_query(array_filter(['from'=>$from,'to'=>$to,'event'=>$event ?: '','student'=>$student,'course'=>$course,'year'=>$year ?: '']))) ?>"><i class="bi bi-download"></i> Export CSV</a>
  </li>
</ul>

<?php if ($report === 'event'): ?>
<div class="card section-card mb-3">
  <div class="card-header"><i class="bi bi-calendar-event me-2 text-orange"></i><strong>Event Attendance Report</strong></div>
  <div class="table-responsive"><table class="table table-sm table-hover align-middle mb-0 report-table">
    <thead><tr><th>Event</th><th>Date</th><th class="text-center">Registered</th><th class="text-center">Present</th><th class="text-center">Late</th><th class="text-center">Excused</th><th class="text-center">Absent</th><th class="text-center">Records</th><th class="text-center">Attendance Rate</th></tr></thead>
    <tbody>
    <?php if (!$eventRows): ?><tr><td colspan="9" class="text-center text-muted small py-4">No data for the selected filters.</td></tr><?php endif; ?>
    <?php foreach ($eventRows as $r): ?>
      <tr><td class="small fw-semibold"><?= e($r['event_name']) ?></td><td class="small text-nowrap"><?= d_fmt($r['event_date']) ?></td>
          <td class="small text-center"><?= (int)$r['registered'] ?></td><td class="small text-center text-success fw-semibold"><?= (int)$r['p'] ?></td>
          <td class="small text-center text-warning fw-semibold"><?= (int)$r['l'] ?></td><td class="small text-center"><?= (int)$r['x'] ?></td>
          <td class="small text-center text-danger fw-semibold"><?= (int)$r['ab'] ?></td><td class="small text-center"><?= (int)$r['total'] ?></td>
          <td class="small text-center fw-bold text-navy"><?= rate((int)$r['p'] + (int)$r['l'], (int)$r['total']) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>

<?php elseif ($report === 'student'): ?>
<div class="card section-card mb-3">
  <div class="card-header"><i class="bi bi-mortarboard me-2 text-orange"></i><strong>Student Attendance Report</strong></div>
  <div class="table-responsive"><table class="table table-sm table-hover align-middle mb-0 report-table">
    <thead><tr><th>Student ID</th><th>Student</th><th>Course</th><th class="text-center">Total Events</th><th class="text-center">Present</th><th class="text-center">Late</th><th class="text-center">Excused</th><th class="text-center">Absent</th><th class="text-center">Attendance Rate</th></tr></thead>
    <tbody>
    <?php if (!$studentRows): ?><tr><td colspan="9" class="text-center text-muted small py-4">No data for the selected filters.</td></tr><?php endif; ?>
    <?php foreach ($studentRows as $r): ?>
      <tr><td class="small fw-semibold text-navy text-nowrap"><?= e($r['student_id']) ?></td><td class="small"><?= e($r['name']) ?></td>
          <td class="small text-nowrap"><?= e($r['course']) ?> <?= (int)$r['year_level'] ?></td><td class="small text-center"><?= (int)$r['total'] ?></td>
          <td class="small text-center text-success fw-semibold"><?= (int)$r['p'] ?></td><td class="small text-center text-warning fw-semibold"><?= (int)$r['l'] ?></td>
          <td class="small text-center"><?= (int)$r['x'] ?></td><td class="small text-center text-danger fw-semibold"><?= (int)$r['ab'] ?></td>
          <td class="small text-center fw-bold text-navy"><?= rate((int)$r['p'] + (int)$r['l'], (int)$r['total']) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>

<?php else: ?>
<div class="row g-3 mb-3">
  <?php $tot = ['p'=>0,'l'=>0,'x'=>0,'ab'=>0]; foreach ($courseRows as $c) { foreach (['p','l','x','ab'] as $k) $tot[$k] += (int)$c[$k]; } ?>
  <?php foreach ([['Total Records', $sumTotal],['Present', $tot['p']],['Late', $tot['l']],['Attendance Rate', rate($tot['p'] + $tot['l'], $sumTotal)]] as [$l,$v]): ?>
  <div class="col-6 col-md-3"><div class="card stat-card h-100"><div class="card-body py-2 px-3">
    <div class="stat-value"><?= $v ?></div><div class="stat-label"><?= $l ?></div></div></div></div>
  <?php endforeach; ?>
</div>
<div class="card section-card mb-3">
  <div class="card-header"><i class="bi bi-pie-chart me-2 text-orange"></i><strong>Attendance Summary by Course</strong></div>
  <div class="table-responsive"><table class="table table-sm table-hover align-middle mb-0 report-table">
    <thead><tr><th>Course</th><th class="text-center">Records</th><th class="text-center">Present</th><th class="text-center">Late</th><th class="text-center">Excused</th><th class="text-center">Absent</th><th class="text-center">Rate</th></tr></thead>
    <tbody>
    <?php if (!$courseRows): ?><tr><td colspan="7" class="text-center text-muted small py-4">No data for the selected filters.</td></tr><?php endif; ?>
    <?php foreach ($courseRows as $r): ?>
      <tr><td class="small fw-semibold"><?= e($r['course']) ?></td><td class="small text-center"><?= (int)$r['total'] ?></td>
          <td class="small text-center text-success"><?= (int)$r['p'] ?></td><td class="small text-center text-warning"><?= (int)$r['l'] ?></td>
          <td class="small text-center"><?= (int)$r['x'] ?></td><td class="small text-center text-danger"><?= (int)$r['ab'] ?></td>
          <td class="small text-center fw-bold text-navy"><?= rate((int)$r['p'] + (int)$r['l'], (int)$r['total']) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>
<?php endif; ?>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>