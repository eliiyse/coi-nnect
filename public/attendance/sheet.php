<?php
require_once __DIR__ . '/../../src/auth.php';
require_login();
if (!can('attendance.manage') && !can('attendance.sheets')) {
    flash('warning', 'You do not have permission to access that page.');
    redirect(u('dashboard.php'));
}

 $events = rows('SELECT * FROM events ORDER BY (event_date = CURDATE()) DESC, event_date DESC');
if (!$events) { flash('warning', 'No events exist yet to print attendance sheets.'); redirect(u('dashboard.php')); }

 $eventId = (int)($_GET['event'] ?? 0) ?: (int)$events[0]['id'];
 $event = row('SELECT * FROM events WHERE id = ?', [$eventId]);
if (!$event) { flash('warning', 'Event not found.'); redirect(u('dashboard.php')); }

 $walkins = ($_GET['walkins'] ?? (!empty($event['requires_registration']) ? '0' : '1')) !== '0';
 $program = trim($_GET['program'] ?? '');
if ($program !== '' && !in_array($program, programs_list(), true)) { $program = ''; }
 $year = (int)($_GET['year'] ?? 0);
if ($year < 1 || $year > 4) { $year = 0; }
 $section = is_string($_GET['section'] ?? null) ? strtoupper(trim($_GET['section'])) : '';
if (!in_array($section, ['A', 'B', 'C', 'D', 'E'], true)) { $section = ''; }
 $filterText = implode(' ', array_filter([$program, ($year ?: '') . $section], fn($v) => $v !== ''));
 $programLabel = $filterText !== '' ? ' — ' . $filterText : '';

 $programCond = ''; $programParams = [];
if ($program !== '') { $programCond .= ' AND s.program = ?'; $programParams[] = $program; }
if ($year) { $programCond .= ' AND s.year_level = ?'; $programParams[] = $year; }
if ($section !== '') { $programCond .= ' AND s.section = ?'; $programParams[] = $section; }
 $students = rows("SELECT s.student_id, s.first_name, s.middle_name, s.last_name, s.program, s.year_level, s.section, a.time_in, a.status
                  FROM attendance a
                  JOIN students s ON s.id = a.student_id
                  WHERE a.event_id = ? $programCond
                  ORDER BY s.program, s.last_name, s.first_name", [$eventId, ...$programParams]);
 $summary = ['Present' => 0, 'Late' => 0, 'Excused' => 0, 'Absent' => 0];
foreach ($students as $r) { if (isset($summary[$r['status']])) $summary[$r['status']]++; }

if (($_GET['export'] ?? '') === 'csv') {
    $data = []; $i = 0;
    foreach ($students as $s) {
        $data[] = [++$i, $s['student_id'], $s['last_name'] . ', ' . $s['first_name'],
                   $s['program'] . ' ' . $s['year_level'] . '-' . $s['section'], $s['time_in'], $s['status'], ''];
    }
    export_csv('attendance_sheet_' . preg_replace('/[^a-z0-9]+/i', '_', strtolower($event['event_name'])) . '.csv',
               ['#','Student ID','Student Name','Program / Yr-Sec','Time In','Status','Signature'], $data);
}

 $page_title = 'Attendance Sheet';
require_once __DIR__ . '/../../src/header.php';
?>
<style>
@media print { @page { size: A4 landscape; margin: 10mm; } }
.sheet-table td { height: 32px; }
</style>

<div class="card section-card mb-3 no-print"><div class="card-body py-2">
  <form class="row g-2 align-items-end" method="get">
    <div class="col-12 col-lg">
      <label class="form-label small fw-semibold mb-1">Event</label>
      <select name="event" class="form-select form-select-sm" onchange="this.form.submit()">
        <?php foreach ($events as $ev): ?>
          <option value="<?= $ev['id'] ?>" <?= (int)$ev['id'] === $eventId ? 'selected' : '' ?>><?= e($ev['event_name']) ?> — <?= d_fmt($ev['event_date']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-12 col-sm-6 col-lg-2">
      <label class="form-label small fw-semibold mb-1">Program</label>
      <select name="program" class="form-select form-select-sm" onchange="this.form.submit()">
        <option value="">All programs</option>
        <?php foreach (programs_list() as $c): ?>
          <option value="<?= e($c) ?>" <?= $program === $c ? 'selected' : '' ?>><?= e($c) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-6 col-sm-3 col-lg-1">
      <label class="form-label small fw-semibold mb-1">Year</label>
      <select name="year" class="form-select form-select-sm" onchange="this.form.submit()">
        <option value="">All</option>
        <?php for ($y = 1; $y <= 4; $y++): ?>
          <option value="<?= $y ?>" <?= $year === $y ? 'selected' : '' ?>><?= $y ?></option>
        <?php endfor; ?>
      </select>
    </div>
    <div class="col-6 col-sm-3 col-lg-1">
      <label class="form-label small fw-semibold mb-1">Section</label>
      <select name="section" class="form-select form-select-sm" onchange="this.form.submit()">
        <option value="">All</option>
        <?php foreach (['A', 'B', 'C', 'D', 'E'] as $sc): ?>
          <option value="<?= $sc ?>" <?= $section === $sc ? 'selected' : '' ?>><?= $sc ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-6 col-lg-2">
      <label class="form-label small fw-semibold mb-1">Walk-in Rows</label>
      <select name="walkins" class="form-select form-select-sm" onchange="this.form.submit()">
        <option value="1" <?= $walkins ? 'selected' : '' ?>>Show</option>
        <option value="0" <?= !$walkins ? 'selected' : '' ?>>Hide</option>
      </select>
    </div>
    <div class="col-12 col-lg-auto tool-group justify-content-end">
      <?= tool_link('?' . http_build_query(['event' => $eventId, 'program' => $program, 'year' => $year, 'section' => $section, 'walkins' => $walkins ? '1' : '0', 'export' => 'csv'])) ?>
    </div>
  </form>
</div></div>

<div class="sheet-doc">
  <div class="sheet-head">
    <div>
      <div class="fw-bold text-navy"><?= e(setting('org_name')) ?></div>
      <div class="small text-muted"><?= e(setting('college')) ?> &middot; <?= e(setting('university')) ?></div>
      <div class="sheet-title mt-1">Attendance Sheet</div>
    </div>
    <div class="text-end small">
      <div class="fw-bold text-navy"><?= e($event['event_name']) ?><?= $programLabel ?></div>
      <div class="text-muted"><?= d_fmt($event['event_date']) ?> &middot; <?= t_fmt($event['start_time']) ?>&ndash;<?= t_fmt($event['end_time']) ?></div>
      <div class="text-muted"><?= e($event['venue'] ?: 'Venue TBA') ?></div>
      <div class="text-muted">Recorded (<?= $filterText !== '' ? e($filterText) : 'all programs' ?>): <strong><?= count($students) ?></strong>
        &middot; Present: <strong><?= $summary['Present'] ?></strong>
        &middot; Late: <strong><?= $summary['Late'] ?></strong>
        &middot; Excused: <strong><?= $summary['Excused'] ?></strong>
        &middot; Absent: <strong><?= $summary['Absent'] ?></strong></div>
    </div>
  </div>

  <div class="table-responsive">
  <table class="table table-sm table-bordered sheet-table mb-0">
    <thead><tr>
      <th style="width:36px">#</th><th style="width:110px">Student ID</th><th>Student Name</th>
      <th style="width:110px">Program / Yr&ndash;Sec</th><th style="width:80px">Time In</th>
      <th style="width:80px">Status</th><th style="width:200px">Signature</th>
    </tr></thead>
    <tbody>
    <?php $i = 0; foreach ($students as $s): ?>
      <tr>
        <td class="small"><?= ++$i ?></td>
        <td class="small fw-semibold"><?= e($s['student_id']) ?></td>
        <td class="small"><?= e($s['last_name'] . ', ' . $s['first_name'] . ($s['middle_name'] ? ' ' . mb_substr($s['middle_name'], 0, 1) . '.' : '')) ?></td>
                <td class="small"><?= e($s['program'] . ' ' . $s['year_level'] . '–' . $s['section']) ?></td>
        <td class="small"><?= $s['time_in'] ? e(date('g:i A', strtotime($s['time_in']))) : '' ?></td>
        <td class="small"><?= e($s['status'] ?? '') ?></td>
        <td></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$students): ?>
      <tr><td colspan="7" class="text-center text-muted small py-3">No attendance has been recorded for this event yet.</td></tr>
    <?php endif; ?>
    <?php if ($walkins): for ($w = 0; $w < 12; $w++): ?>
      <tr class="sheet-walkin"><td class="small text-muted"><?= ++$i ?></td><td></td><td></td><td></td><td></td><td></td><td></td></tr>
    <?php endfor; endif; ?>
    </tbody>
  </table>
  </div>

  <div class="sheet-sign">
    <div><div class="line"></div>Prepared by (Attendance Officer)</div>
    <div><div class="line"></div>Noted by (Adviser)</div>
  </div>
  <div class="text-muted xsmall mt-3">Generated by COI-Nnect on <?= date('M j, Y g:i A') ?> &middot; Statuses and times shown are those already recorded in the system; the Signature column is for the printed copy.</div>
</div>
<?php require_once __DIR__ . '/../../src/footer.php'; ?>