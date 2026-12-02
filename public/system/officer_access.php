<?php
require_once __DIR__ . '/../../src/auth.php';
require_permission('system.manage');

 $officerRoles = array_keys(array_filter($ROLE_PERMISSIONS, fn($p) => array_intersect($p, ['officer.eventreg', 'officer.attendance'])));
 $officers = $officerRoles ? rows("SELECT u.id, u.username, u.first_name, u.last_name
                  FROM users u JOIN roles r ON r.id = u.role_id
                  WHERE r.name IN (" . implode(',', array_fill(0, count($officerRoles), '?')) . ") AND u.status = 'Active' ORDER BY u.username", $officerRoles) : [];
if (!$officers) { flash('warning', 'No active officer accounts with event-level access exist. Create one under System > Users first.'); redirect(u('users/index.php')); }

 $validIds = array_map(fn($o) => (int)$o['id'], $officers);
 $selOfficer = (int)($_GET['officer'] ?? 0);
if (!in_array($selOfficer, $validIds, true)) $selOfficer = $validIds[0];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $officerId = (int)($_POST['officer_id'] ?? 0);
    if (!in_array($officerId, $validIds, true)) {
        flash('danger', 'Invalid officer selected.');
        redirect(u('system/officer_access.php'));
    }
    $regList = array_map('intval', $_POST['reg'] ?? []);
    $attList = array_map('intval', $_POST['att'] ?? []);
    $allEvents = array_map('intval', array_column(rows('SELECT id FROM events'), 'id'));
    $regList = array_values(array_intersect($regList, $allEvents));
    $attList = array_values(array_intersect($attList, $allEvents));
    $all = array_values(array_unique(array_merge($regList, $attList)));

    db()->prepare('DELETE FROM officer_event_access WHERE user_id = ?')->execute([$officerId]);
    $st = db()->prepare('INSERT INTO officer_event_access (user_id, event_id, reg_access, att_access, granted_by) VALUES (?,?,?,?,?)');
    foreach ($all as $eid) {
        $st->execute([$officerId, $eid, in_array($eid, $regList, true) ? 1 : 0, in_array($eid, $attList, true) ? 1 : 0, $_SESSION['user_id']]);
    }

    $regNames = $regList ? array_column(rows('SELECT event_name FROM events WHERE id IN (' . implode(',', $regList) . ')'), 'event_name') : [];
    $attNames = $attList ? array_column(rows('SELECT event_name FROM events WHERE id IN (' . implode(',', $attList) . ')'), 'event_name') : [];
    $summary = [];
    if ($regNames) $summary[] = 'Register: ' . implode(', ', $regNames);
    if ($attNames) $summary[] = 'Record: ' . implode(', ', $attNames);
    $msg = $summary ? ('Your event access was updated — ' . implode(' · ', $summary)) : 'Your event access was cleared — no events are currently assigned to you.';

    log_activity('Updated officer event access', 'System', $officerId, 'Officer #' . $officerId . ' — ' . count($regList) . ' register, ' . count($attList) . ' record');
    notify(null, $officerId, 'Event access updated', $msg, $regNames || $attNames ? 'bi-person-check' : 'bi-lock', 'dashboard.php');
    flash('success', 'Event access saved for the selected officer.');
    redirect(u('system/officer_access.php?officer=' . $officerId));
}

 $events = rows('SELECT * FROM events ORDER BY event_date DESC, id DESC');
 $grants = [];
foreach (rows('SELECT * FROM officer_event_access WHERE user_id = ?', [$selOfficer]) as $g) $grants[(int)$g['event_id']] = $g;
 $officerName = '';
foreach ($officers as $o) if ((int)$o['id'] === $selOfficer) $officerName = trim(($o['first_name'] ?? '') . ' ' . ($o['last_name'] ?? '')) ?: $o['username'];
 $tally = [];
foreach (rows('SELECT user_id, SUM(reg_access) r, SUM(att_access) a FROM officer_event_access GROUP BY user_id') as $t) $tally[(int)$t['user_id']] = [(int)$t['r'], (int)$t['a']];
 $page_title = 'Officer Access';
require_once __DIR__ . '/../../src/header.php';
?>
<style>
.oa-intro { font-size:.88rem; color:#5b6b84; max-width:760px; margin-bottom:1.5rem; line-height:1.55; }
.oa-card .card-body { padding:1.25rem 1.35rem; }
.oa-who { display:flex; align-items:center; gap:.75rem; min-width:0; }
.oa-avatar { flex:0 0 auto; width:38px; height:38px; border-radius:50%; background:#0b1f3a; color:#fff; font-size:.9rem; font-weight:700; display:inline-flex; align-items:center; justify-content:center; }
.oa-who-name { font-size:.95rem; font-weight:700; color:#0b1f3a; line-height:1.2; }
.oa-who-sub { font-size:.74rem; color:#7a8699; }
.oa-picker { min-width:240px; max-width:100%; }
.oa-legend { display:flex; flex-wrap:wrap; gap:.6rem 1.25rem; font-size:.78rem; color:#5b6b84; margin-bottom:1rem; }
.oa-legend span { display:inline-flex; align-items:center; gap:.4rem; }
.oa-legend i { color:#e8892a; }
.oa-scroll { max-height:62vh; overflow:auto; border:1px solid #e3e6ea; border-radius:12px; }
.oa-table { margin:0; }
.oa-table thead th { position:sticky; top:0; z-index:2; background:#f6f8fb; font-size:.72rem; text-transform:uppercase; letter-spacing:.04em; color:#5b6b84; font-weight:700; padding:.75rem 1rem; border-bottom:1px solid #e3e6ea; white-space:nowrap; }
.oa-table tbody td { padding:.8rem 1rem; border-color:#eef0f4; }
.oa-table tbody tr:last-child td { border-bottom:0; }
.oa-table tbody tr:hover { background:#fafbfd; }
.oa-col-head { display:flex; flex-direction:column; align-items:center; gap:.2rem; }
.oa-col-tools { display:flex; gap:.5rem; font-size:.68rem; text-transform:none; letter-spacing:0; font-weight:600; }
.oa-col-tools button { background:none; border:0; padding:0; color:#d97a1a; cursor:pointer; }
.oa-col-tools button:hover { text-decoration:underline; }
.oa-evt-name { font-size:.88rem; font-weight:700; color:#0b1f3a; line-height:1.3; }
.oa-evt-meta { font-size:.74rem; color:#7a8699; margin-top:.1rem; }
.oa-check { width:1.25rem; height:1.25rem; cursor:pointer; margin:0; }
.oa-check:checked { background-color:#f28c28; border-color:#f28c28; }
.oa-check:focus { box-shadow:0 0 0 .2rem rgba(242,140,40,.2); border-color:#f28c28; }
.oa-foot { display:flex; align-items:center; gap:1rem; flex-wrap:wrap; padding:1rem 1.35rem; border-top:1px solid #e3e6ea; background:#fff; border-radius:0 0 14px 14px; }
.oa-count { font-size:.8rem; color:#5b6b84; margin-right:auto; }
.oa-count strong { color:#0b1f3a; }
.oa-list { list-style:none; margin:0; padding:0; }
.oa-list li { display:flex; gap:.6rem; align-items:flex-start; font-size:.8rem; color:#5b6b84; padding:.45rem 0; line-height:1.5; }
.oa-list i { color:#198754; margin-top:.15rem; }
.oa-person { display:flex; align-items:center; gap:.75rem; padding:.8rem 1.1rem; text-decoration:none; border-bottom:1px solid #eef0f4; border-left:3px solid transparent; transition:background-color .15s; }
.oa-person:last-child { border-bottom:0; }
.oa-person:hover { background:#fafbfd; }
.oa-person.is-selected { background:#fff8f0; border-left-color:#f28c28; }
.oa-person .oa-avatar { width:34px; height:34px; font-size:.82rem; }
.oa-person-name { font-size:.84rem; font-weight:700; color:#0b1f3a; line-height:1.25; }
.oa-person-user { font-size:.72rem; color:#7a8699; }
.oa-chips { margin-left:auto; display:flex; gap:.4rem; }
</style>

<p class="oa-intro">Choose an attendance officer, then tick which events they may work on. <strong>Register</strong> lets them register students for an event, and <strong>Record</strong> lets them record attendance at it. Untick everything to remove all access.</p>

<div class="row g-4">
  <div class="col-12 col-xl-8">
    <div class="card section-card oa-card">
      <div class="card-header d-flex flex-wrap align-items-center gap-3">
        <span class="oa-who">
          <span class="oa-avatar"><?= e(mb_strtoupper(mb_substr($officerName, 0, 1))) ?></span>
          <span>
            <span class="d-block oa-who-name"><?= e($officerName) ?></span>
            <span class="d-block oa-who-sub">Event access</span>
          </span>
        </span>
        <form class="ms-auto oa-picker" method="get">
          <select name="officer" class="form-select" onchange="this.form.submit()" aria-label="Select officer">
            <?php foreach ($officers as $o): ?>
              <option value="<?= $o['id'] ?>" <?= (int)$o['id'] === $selOfficer ? 'selected' : '' ?>><?= e(($o['first_name'] ?? '') . ' ' . ($o['last_name'] ?? '') . ' (' . $o['username'] . ')') ?></option>
            <?php endforeach; ?>
          </select>
        </form>
      </div>
      <form method="post" id="accessForm">
        <div class="card-body">
          <?= csrf_field() ?>
          <input type="hidden" name="officer_id" value="<?= $selOfficer ?>">
          <div class="oa-scroll">
            <table class="table align-middle oa-table">
              <thead>
                <tr>
                  <th>Event</th>
                  <th>Status</th>
                  <th class="text-center" style="width:130px">
                    <div class="oa-col-head">
                      <span>Register</span>
                      <span class="oa-col-tools"><button type="button" data-col="reg" data-set="1">All</button><button type="button" data-col="reg" data-set="0">None</button></span>
                    </div>
                  </th>
                  <th class="text-center" style="width:130px">
                    <div class="oa-col-head">
                      <span>Record</span>
                      <span class="oa-col-tools"><button type="button" data-col="att" data-set="1">All</button><button type="button" data-col="att" data-set="0">None</button></span>
                    </div>
                  </th>
                </tr>
              </thead>
              <tbody>
              <?php if (!$events): ?><tr><td colspan="4" class="text-center text-muted small py-4">No events exist yet.</td></tr><?php endif; ?>
              <?php foreach ($events as $ev): $g = $grants[(int)$ev['id']] ?? null; ?>
                <tr>
                  <td>
                    <div class="oa-evt-name"><?= e($ev['event_name']) ?></div>
                    <div class="oa-evt-meta"><i class="bi bi-calendar3 me-1"></i><?= d_fmt($ev['event_date']) ?> &middot; <?= t_fmt($ev['start_time']) ?></div>
                  </td>
                  <td><?= badge($ev['status']) ?></td>
                  <td class="text-center"><input class="form-check-input oa-check" data-kind="reg" type="checkbox" name="reg[]" value="<?= $ev['id'] ?>" <?= $g && (int)$g['reg_access'] === 1 ? 'checked' : '' ?> aria-label="Allow registering for <?= e($ev['event_name']) ?>"></td>
                  <td class="text-center"><input class="form-check-input oa-check" data-kind="att" type="checkbox" name="att[]" value="<?= $ev['id'] ?>" <?= $g && (int)$g['att_access'] === 1 ? 'checked' : '' ?> aria-label="Allow recording attendance for <?= e($ev['event_name']) ?>"></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
        <div class="oa-foot">
          <span class="oa-count"><strong id="cntReg">0</strong> to register &middot; <strong id="cntAtt">0</strong> to record</span>
          <button class="btn btn-orange px-4"><i class="bi bi-check-lg"></i> Save Event Access</button>
        </div>
      </form>
    </div>
  </div>

  <div class="col-12 col-xl-4">
    <div class="card section-card oa-card mb-4">
      <div class="card-header"><i class="bi bi-people me-2 text-orange"></i><strong>All Officers</strong></div>
      <div>
        <?php foreach ($officers as $o):
            $nm = trim(($o['first_name'] ?? '') . ' ' . ($o['last_name'] ?? '')) ?: $o['username'];
            $tc = $tally[(int)$o['id']] ?? [0, 0]; ?>
        <a class="oa-person<?= (int)$o['id'] === $selOfficer ? ' is-selected' : '' ?>" href="<?= u('system/officer_access.php?officer=' . (int)$o['id']) ?>">
          <span class="oa-avatar"><?= e(mb_strtoupper(mb_substr($nm, 0, 1))) ?></span>
          <span class="min-w-0">
            <span class="d-block oa-person-name text-truncate"><?= e($nm) ?></span>
            <span class="d-block oa-person-user"><?= e($o['username']) ?></span>
          </span>
          <span class="oa-chips">
            <span class="badge badge-soft-primary rounded-pill" title="Events they can register students for"><i class="bi bi-person-check me-1"></i><?= $tc[0] ?></span>
            <span class="badge badge-soft-success rounded-pill" title="Events they can record attendance for"><i class="bi bi-upc-scan me-1"></i><?= $tc[1] ?></span>
          </span>
        </a>
        <?php endforeach; ?>
      </div>
    </div>

    <div class="card section-card oa-card">
      <div class="card-header"><i class="bi bi-shield-check me-2 text-orange"></i><strong>Always Available</strong></div>
      <div class="card-body">
        <ul class="oa-list">
          <li><i class="bi bi-check-circle-fill"></i><span><strong>Attendance History</strong> &mdash; view only, no corrections</span></li>
          <li><i class="bi bi-check-circle-fill"></i><span><strong>Attendance Reports</strong> &mdash; view and export</span></li>
          <li><i class="bi bi-check-circle-fill"></i><span><strong>Attendance Sheets</strong> &mdash; view and print</span></li>
        </ul>
      </div>
    </div>
  </div>
</div>

<script>
(function () {
  var form = document.getElementById('accessForm');
  var cntReg = document.getElementById('cntReg');
  var cntAtt = document.getElementById('cntAtt');

  function count() {
    cntReg.textContent = form.querySelectorAll('input[data-kind=reg]:checked').length;
    cntAtt.textContent = form.querySelectorAll('input[data-kind=att]:checked').length;
  }

  form.addEventListener('change', count);

  form.querySelectorAll('.oa-col-tools button').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var on = btn.getAttribute('data-set') === '1';
      form.querySelectorAll('input[data-kind=' + btn.getAttribute('data-col') + ']').forEach(function (c) { c.checked = on; });
      count();
    });
  });

  count();
})();
</script>
<?php require_once __DIR__ . '/../../src/footer.php'; ?>