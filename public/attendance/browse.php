<?php
require_once __DIR__ . '/../../src/auth.php';
require_login();

if (($_SESSION['role'] ?? '') !== 'student') {
    redirect(u('attendance/events.php'));
}

 $sid = (int)$_SESSION['student_id'];

 $view = (int)($_GET['view'] ?? 0);
if ($view) {
    $ev = row('SELECT * FROM events WHERE id = ?', [$view]);
    if (!$ev) { flash('warning', 'Event not found.'); redirect(u('attendance/browse.php')); }
    $myReg = row('SELECT status, registration_date FROM event_registrations WHERE event_id = ? AND student_id = ?', [$view, $sid]);
    $myAtt = row('SELECT status, time_in FROM attendance WHERE event_id = ? AND student_id = ?', [$view, $sid]);
    $totalReg = (int)scalar("SELECT COUNT(*) FROM event_registrations WHERE event_id=? AND status='Registered'", [$view]);
    $totalAtt = (int)scalar("SELECT COUNT(*) FROM attendance WHERE event_id=? AND status IN ('Present','Late')", [$view]);
    $page_title = $ev['event_name'];
    require_once __DIR__ . '/../../src/header.php';
?>
<a class="btn btn-outline-navy btn-sm mb-3" href="<?= u('attendance/browse.php') ?>"><i class="bi bi-arrow-left"></i> All Events</a>

<div class="evt-card-fb" style="max-width:800px;margin:0 auto;">
  <div class="evt-fb-cover" style="height:220px;<?= event_image_url($ev['event_image']) ? 'background-image:url(' . e(event_image_url($ev['event_image'])) . ')' : '' ?>">
    <?= !event_image_url($ev['event_image']) ? '<div class="evt-fb-noimg" style="font-size:4rem;">' . e(mb_strtoupper(mb_substr($ev['event_name'], 0, 1))) . '</div>' : '' ?>
    <span class="evt-fb-badge"><?= badge($ev['status']) ?></span>
  </div>
  <div class="evt-fb-body" style="padding:1.2rem 1.4rem .6rem;">
    <div class="evt-fb-date"><?= date('l, F j, Y', strtotime($ev['event_date'])) ?></div>
    <div class="evt-fb-title" style="font-size:1.3rem;"><?= e($ev['event_name']) ?></div>
    <div class="evt-fb-meta" style="font-size:.8rem;line-height:1.8;">
      <i class="bi bi-clock"></i> <?= t_fmt($ev['start_time']) ?> &ndash; <?= t_fmt($ev['end_time']) ?><br>
      <i class="bi bi-geo-alt"></i> <?= e($ev['venue'] ?: 'TBA') ?><br>
      <i class="bi bi-people"></i> <?= $totalReg ?> registered &middot; <?= $totalAtt ?> attended<br>
      <i class="bi bi-person-workspace"></i> <?= e($ev['organizer'] ?: setting('org_name')) ?>
      <?php if (!empty($ev['requires_registration'])): ?><br><i class="bi bi-person-lock"></i> Registration required to attend<?php endif; ?>
    </div>
    <?php if ($ev['description']): ?>
    <div class="mt-2 p-2 rounded" style="background:#f8f9fb;font-size:.82rem;color:#5b6b84;"><?= e($ev['description']) ?></div>
    <?php endif; ?>
  </div>
  <div class="evt-fb-actions" style="padding:.8rem 1.4rem 1.2rem;flex-wrap:wrap;">
    <?php if ($myAtt): ?>
    <span class="btn btn-success btn-sm" style="flex:1;pointer-events:none;"><i class="bi bi-check-lg"></i> You were <?= e($myAtt['status']) ?><?= $myAtt['time_in'] ? ' at ' . t_fmt($myAtt['time_in']) : '' ?></span>
    <?php elseif ($myReg && $myReg['status'] === 'Registered'): ?>
    <span class="btn btn-info btn-sm" style="flex:1;pointer-events:none;"><i class="bi bi-person-check"></i> You were registered</span>
    <?php elseif ($ev['status'] === 'Upcoming' || $ev['status'] === 'Ongoing'): ?>
    <a class="btn btn-orange btn-sm" style="flex:1;" href="<?= u('attendance/register.php') ?>"><i class="bi bi-check-lg"></i> Register for this Event</a>
    <?php else: ?>
    <span class="btn btn-light btn-sm" style="flex:1;pointer-events:none;color:#7a8699;">Event has ended</span>
    <?php endif; ?>
  </div>
</div>
<?php
    require_once __DIR__ . '/../../src/footer.php';
    exit;
}

 $filter = $_GET['filter'] ?? 'upcoming';
 $valid = ['upcoming', 'all', 'past'];
if (!in_array($filter, $valid, true)) $filter = 'upcoming';

 $w = "e.status <> 'Cancelled'";
if ($filter === 'upcoming') { $w .= " AND e.event_date >= CURDATE() AND e.status IN ('Upcoming','Ongoing')"; }
if ($filter === 'past') { $w .= " AND (e.event_date < CURDATE() OR e.status = 'Completed')"; }

 $events = rows("SELECT e.*,
                (SELECT status FROM event_registrations r WHERE r.event_id=e.id AND r.student_id=?) myReg,
                (SELECT status FROM attendance a WHERE a.event_id=e.id AND a.student_id=?) myAtt,
                (SELECT COUNT(*) FROM event_registrations x WHERE x.event_id=e.id AND x.status='Registered') regs,
                (SELECT COUNT(*) FROM attendance y WHERE y.event_id=e.id AND y.status IN ('Present','Late')) atts
                FROM events e WHERE $w ORDER BY e.event_date DESC LIMIT 50", [$sid, $sid]);

 $page_title = 'Browse Events';
require_once __DIR__ . '/../../src/header.php';
?>

<div class="d-flex align-items-center gap-2 mb-3">
  <div class="stat-icon stat-icon-orange"><i class="bi bi-calendar3"></i></div>
  <div>
    <div class="fw-bold text-navy">Browse Events</div>
    <div class="xsmall text-muted">All organization events — past and upcoming</div>
  </div>
</div>

<ul class="nav nav-tabs mb-3">
  <li class="nav-item"><a class="nav-link <?= $filter === 'upcoming' ? 'active' : '' ?>" href="?filter=upcoming">Upcoming</a></li>
  <li class="nav-item"><a class="nav-link <?= $filter === 'all' ? 'active' : '' ?>" href="?filter=all">All Events</a></li>
  <li class="nav-item"><a class="nav-link <?= $filter === 'past' ? 'active' : '' ?>" href="?filter=past">Past Events</a></li>
</ul>

<?php if (!$events): ?>
<div class="evt-empty">
  <i class="bi bi-calendar-x"></i>
  <div class="fw-semibold text-navy">No events found</div>
  <div class="small">Check back later for new events.</div>
</div>
<?php endif; ?>

<div class="row g-3">
  <?php foreach ($events as $ev): ?>
  <div class="col-12 col-md-6 col-xl-4">
    <div class="evt-card-fb">
      <a href="<?= u('attendance/browse.php?view=' . $ev['id']) ?>" style="text-decoration:none;">
        <div class="evt-fb-cover" style="<?= event_image_url($ev['event_image']) ? 'background-image:url(' . e(event_image_url($ev['event_image'])) . ')' : '' ?>">
          <?= !event_image_url($ev['event_image']) ? '<div class="evt-fb-noimg">' . e(mb_strtoupper(mb_substr($ev['event_name'], 0, 1))) . '</div>' : '' ?>
          <span class="evt-fb-badge"><?= badge($ev['status']) ?></span>
        </div>
        <div class="evt-fb-body">
          <div class="evt-fb-date"><?= date('D, M j', strtotime($ev['event_date'])) ?> &middot; <?= t_fmt($ev['start_time']) ?></div>
          <div class="evt-fb-title"><?= e($ev['event_name']) ?></div>
          <div class="evt-fb-meta">
            <i class="bi bi-geo-alt"></i> <?= e($ev['venue'] ?: 'TBA') ?><br>
            <i class="bi bi-people"></i> <?= (int)$ev['regs'] ?> registered &middot; <?= (int)$ev['atts'] ?> attended<br>
            <?php if (!empty($ev['requires_registration'])): ?><i class="bi bi-person-lock"></i> Registration required<br><?php endif; ?>
            <?php if ($ev['myAtt']): ?>
            <i class="bi bi-check-circle" style="color:#198754;"></i> You attended (<?= e($ev['myAtt']) ?>)
            <?php elseif ($ev['myReg'] === 'Registered'): ?>
            <i class="bi bi-person-check" style="color:#0dcaf0;"></i> Registered
            <?php endif; ?>
          </div>
        </div>
      </a>
      <div class="evt-fb-actions">
        <?php if (($ev['status'] === 'Upcoming' || $ev['status'] === 'Ongoing') && $ev['myReg'] !== 'Registered'): ?>
        <?php $confirmMsg = 'Register for <strong>' . e($ev['event_name']) . '</strong>?<br><span class="text-muted">' . date('D, M j, Y', strtotime($ev['event_date'])) . ' &middot; ' . t_fmt($ev['start_time']) . ' &middot; ' . e($ev['venue'] ?: 'TBA') . '</span>' . (!empty($ev['requires_registration']) ? '<br><br>This event requires registration before your attendance can be recorded.' : ''); ?>
        <form method="post" style="flex:1;" action="<?= u('attendance/register.php') ?>" data-confirm="<?= e($confirmMsg) ?>" data-confirm-btn="Yes, register">
          <?= csrf_field() ?><input type="hidden" name="action" value="register"><input type="hidden" name="event_id" value="<?= $ev['id'] ?>">
          <button class="btn btn-orange btn-sm w-100">Register</button>
        </form>
        <?php elseif ($ev['myAtt']): ?>
        <span class="btn btn-success btn-sm" style="flex:1;pointer-events:none;"><i class="bi bi-check-lg"></i> Attended</span>
        <?php elseif ($ev['myReg'] === 'Registered'): ?>
        <span class="btn btn-info btn-sm" style="flex:1;pointer-events:none;"><i class="bi bi-person-check"></i> Registered</span>
        <?php else: ?>
        <a class="btn btn-outline-navy btn-sm" style="flex:1;" href="<?= u('attendance/browse.php?view=' . $ev['id']) ?>">View Details</a>
        <?php endif; ?>
      </div>
    </div>
  </div>
  <?php endforeach; ?>
</div>
<?php require_once __DIR__ . '/../../src/footer.php'; ?>