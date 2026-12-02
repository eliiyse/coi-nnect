<?php
require_once __DIR__ . '/../../src/auth.php';
require_permission('system.manage');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    if ($action === 'decide') {
        $c = row("SELECT c.*, a.event_id, s.student_id sidno, s.first_name, s.last_name, e.event_name
                  FROM attendance_corrections c
                  JOIN attendance a ON a.id = c.attendance_id
                  JOIN students s ON s.id = a.student_id
                  JOIN events e ON e.id = a.event_id
                  WHERE c.id = ? AND c.status = 'Pending'", [(int)$_POST['id']]);
        $decide = ($_POST['decide'] ?? '') === 'approve' ? 'Approved' : 'Rejected';
        $remarks = trim((string)($_POST['remarks'] ?? ''));
        $remarksError = remarks_problem($remarks);
        if ($remarksError) {
            flash('danger', $remarksError);
            redirect(u('system/corrections.php'));
        }
        if ($c) {
            if ($decide === 'Approved') {
                db()->prepare('UPDATE attendance SET status=?, time_in=?, corrected=1, corrected_by=?, corrected_at=NOW(), correction_reason=? WHERE id=?')
                   ->execute([$c['new_status'], $c['new_time_in'], $c['requested_by'], $c['reason'], $c['attendance_id']]);
                log_activity('Approved attendance correction', 'Attendance', (int)$c['attendance_id'],
                    $c['sidno'] . ' — ' . $c['event_name'] . ': ' . $c['old_status'] . ' → ' . $c['new_status'] . ' (' . $c['reason'] . ') — ' . $remarks);
            } else {
                log_activity('Rejected attendance correction', 'Attendance', (int)$c['attendance_id'],
                    $c['sidno'] . ' — ' . $c['event_name'] . ': kept ' . $c['old_status'] . ' (requested ' . $c['new_status'] . ') — ' . $remarks);
            }
            db()->prepare("UPDATE attendance_corrections SET status=?, decided_by=?, decided_at=NOW(), decision_remarks=? WHERE id=?")
               ->execute([$decide, $_SESSION['user_id'], $remarks, $c['id']]);
            if ($c['requested_by']) {
                notify(null, (int)$c['requested_by'], 'Correction ' . strtolower($decide),
                    $c['sidno'] . ' ' . $c['first_name'] . ' ' . $c['last_name'] . ' — ' . $c['event_name'] . ': ' .
                    ($decide === 'Approved' ? $c['old_status'] . ' → ' . $c['new_status'] . ' applied.' : 'request rejected, record kept as ' . $c['old_status'] . '.') . ' Remarks: ' . $remarks,
                    $decide === 'Approved' ? 'bi-check-circle' : 'bi-x-circle', 'attendance/history.php');
            }
            flash('success', 'Correction request ' . strtolower($decide) . '.');
        }
    }
    redirect(u('system/corrections.php'));
}

 $pending = rows("SELECT c.*, s.student_id sidno, s.first_name, s.last_name, e.event_name, e.event_date, a.attendance_date, a.time_in,
                        u.username requester, e.status evt_status
                 FROM attendance_corrections c
                 JOIN attendance a ON a.id = c.attendance_id
                 JOIN students s ON s.id = a.student_id
                 JOIN events e ON e.id = a.event_id
                 LEFT JOIN users u ON u.id = c.requested_by
                 WHERE c.status = 'Pending' ORDER BY c.created_at ASC");

 $history = rows("SELECT c.*, s.student_id sidno, s.first_name, s.last_name, e.event_name,
                       u.username requester, d.username decider
                 FROM attendance_corrections c
                 JOIN attendance a ON a.id = c.attendance_id
                 JOIN students s ON s.id = a.student_id
                 JOIN events e ON e.id = a.event_id
                 LEFT JOIN users u ON u.id = c.requested_by
                 LEFT JOIN users d ON d.id = c.decided_by
                 WHERE c.status <> 'Pending' ORDER BY c.decided_at DESC LIMIT 30");

 $liveCount = (int)scalar("SELECT COUNT(*) FROM attendance_corrections WHERE is_live = 1 AND status = 'Approved' AND decided_at IS NULL");
 $page_title = 'Correction Approvals';
require_once __DIR__ . '/../../src/header.php';
?>

<?php if ($liveCount): ?>
<div class="alert alert-info small py-2"><i class="bi bi-broadcast me-1"></i>
  <?= $liveCount ?> live correction(s) were applied during ongoing events — listed below for post-event review.</div>
<?php endif; ?>

<div class="card section-card mb-3">
  <div class="card-header"><i class="bi bi-hourglass-split me-2 text-orange"></i><strong>Awaiting Approval</strong>
    <span class="badge badge-soft-warning rounded-pill"><?= count($pending) ?></span></div>
  <div class="table-responsive"><table class="table table-hover align-middle mb-0">
    <thead><tr><th>Student</th><th>Event</th><th>Recorded</th><th>Change</th><th>Reason</th><th>Requested By</th><th class="text-end">Actions</th></tr></thead>
    <tbody>
    <?php if (!$pending): ?><tr><td colspan="7" class="text-center text-muted small py-4">No correction requests awaiting approval.</td></tr><?php endif; ?>
    <?php foreach ($pending as $c): ?>
      <tr>
        <td class="small"><span class="fw-semibold text-navy"><?= e($c['sidno']) ?></span> <?= e($c['first_name'] . ' ' . $c['last_name']) ?></td>
        <td class="small"><?= e($c['event_name']) ?><div class="xsmall text-muted"><?= d_fmt($c['attendance_date']) ?></div></td>
        <td class="small"><?= e($c['old_status']) ?><?= $c['time_in'] ? '<div class="xsmall text-muted">' . t_fmt($c['time_in']) . '</div>' : '' ?></td>
        <td class="small fw-semibold"><?= badge($c['new_status']) ?><?= $c['new_time_in'] ? '<div class="xsmall text-muted">' . t_fmt($c['new_time_in']) . '</div>' : '' ?></td>
        <td class="small text-muted" style="max-width:220px;"><?= e($c['reason']) ?></td>
        <td class="small text-muted"><?= e($c['requester'] ?: '—') ?></td>
        <td class="text-end">
          <form method="post" class="d-flex flex-column align-items-end gap-1">
            <?= csrf_field() ?><input type="hidden" name="action" value="decide">
            <input type="hidden" name="id" value="<?= $c['id'] ?>">
            <input type="text" name="remarks" class="form-control form-control-sm" style="min-width:200px;" placeholder="Remarks (required)" maxlength="255" autocomplete="off" required>
            <div>
              <button name="decide" value="approve" class="btn btn-sm btn-success me-1"><i class="bi bi-check-lg"></i> Approve</button>
              <button name="decide" value="reject" class="btn btn-sm btn-outline-danger"><i class="bi bi-x-lg"></i> Reject</button>
            </div>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>

<div class="card section-card">
  <div class="card-header"><i class="bi bi-clock-history me-2 text-orange"></i><strong>Decision History</strong></div>
  <div class="table-responsive"><table class="table table-sm table-hover align-middle mb-0">
    <thead><tr><th>Date</th><th>Student</th><th>Event</th><th>Change</th><th>Type</th><th>Decision</th><th>By</th><th>Remarks</th></tr></thead>
    <tbody>
    <?php if (!$history): ?><tr><td colspan="8" class="text-center text-muted small py-4">No correction decisions yet.</td></tr><?php endif; ?>
    <?php foreach ($history as $h): ?>
      <tr>
        <td class="small"><?= dt_fmt($h['decided_at'] ?? $h['created_at']) ?></td>
        <td class="small fw-semibold"><?= e($h['sidno'] . ' — ' . $h['last_name'] . ', ' . $h['first_name']) ?></td>
        <td class="small"><?= e($h['event_name']) ?></td>
        <td class="small"><?= e($h['old_status']) ?> → <?= e($h['new_status']) ?></td>
        <td><?= $h['is_live'] ? '<span class="badge badge-soft-primary rounded-pill">Live</span>' : '<span class="badge badge-soft-secondary rounded-pill">Request</span>' ?></td>
        <td><?= badge($h['status']) ?></td>
        <td class="small"><?= e($h['decider'] ?: ($h['requester'] ?? '—')) ?></td>
        <td class="small text-muted"><?= e($h['decision_remarks'] ?: '—') ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>
<?php require_once __DIR__ . '/../../src/footer.php'; ?>