<?php
require_once __DIR__ . '/../includes/auth.php';
require_permission('audit.view');

 $q = trim($_GET['q'] ?? ''); $module = $_GET['module'] ?? ''; $user = trim($_GET['user'] ?? '');
 $from = $_GET['from'] ?? ''; $to = $_GET['to'] ?? '';
 $w = []; $p = [];
if ($q !== '') { $like = "%$q%"; $w[] = '(a.action LIKE ? OR a.description LIKE ?)'; array_push($p, $like, $like); }
if ($module) { $w[] = 'a.module=?'; $p[] = $module; }
if ($user !== '') { $like = "%$user%"; $w[] = 'u.username LIKE ?'; $p[] = $like; }
if ($from) { $w[] = 'a.created_at >= ?'; $p[] = $from . ' 00:00:00'; }
if ($to)   { $w[] = 'a.created_at <= ?'; $p[] = $to . ' 23:59:59'; }
 $where = $w ? 'WHERE ' . implode(' AND ', $w) : '';

if (($_GET['export'] ?? '') === 'csv') {
    $data = array_map(fn($l) => [$l['created_at'], $l['username'], $l['role'], $l['action'], $l['module'], $l['description'], $l['ip_address']],
        rows("SELECT a.*, u.username FROM activity_logs a LEFT JOIN users u ON u.id=a.user_id $where ORDER BY a.created_at DESC", $p));
    export_csv('activity_logs.csv', ['Date & Time','User','Role','Action','Module','Description','IP Address'], $data);
}

 $per = 20;
 $total = (int)scalar("SELECT COUNT(*) FROM activity_logs a LEFT JOIN users u ON u.id=a.user_id $where", $p);
 $list = rows("SELECT a.*, u.username FROM activity_logs a LEFT JOIN users u ON u.id=a.user_id
              $where ORDER BY a.created_at DESC LIMIT $per OFFSET " . page_offset($per), $p);
 $modules = rows('SELECT DISTINCT module FROM activity_logs ORDER BY module');
 $page_title = 'Activity Logs';
require_once __DIR__ . '/../includes/header.php';
?>
<div class="card section-card mb-3"><div class="card-body">
  <form class="row g-2 align-items-end" method="get">
    <div class="col-6 col-md-2"><label class="form-label small fw-semibold">Search</label>
      <input type="text" name="q" class="form-control form-control-sm" placeholder="Action / description" value="<?= e($q) ?>"></div>
    <div class="col-6 col-md-2"><label class="form-label small fw-semibold">Module</label>
      <select name="module" class="form-select form-select-sm"><option value="">All</option>
        <?php foreach ($modules as $m): ?><option value="<?= e($m['module']) ?>" <?= $module === $m['module'] ? 'selected' : '' ?>><?= e($m['module']) ?></option><?php endforeach; ?></select></div>
    <div class="col-6 col-md-2"><label class="form-label small fw-semibold">User</label>
      <input type="text" name="user" class="form-control form-control-sm" placeholder="Username" value="<?= e($user) ?>"></div>
    <div class="col-6 col-md-2"><label class="form-label small fw-semibold">From</label><input type="date" name="from" class="form-control form-control-sm" value="<?= e($from) ?>"></div>
    <div class="col-6 col-md-2"><label class="form-label small fw-semibold">To</label><input type="date" name="to" class="form-control form-control-sm" value="<?= e($to) ?>"></div>
    <div class="col-6 col-md-2 d-flex gap-1">
      <button class="btn btn-orange btn-sm flex-fill"><i class="bi bi-search"></i> Filter</button>
      <a class="btn btn-outline-navy btn-sm" href="<?= u('audit/logs.php?export=csv') ?>" title="Export CSV"><i class="bi bi-download"></i></a>
    </div>
  </form>
</div></div>

<div class="card section-card">
  <div class="card-header"><i class="bi bi-journal-text me-2 text-orange"></i><strong>Activity Logs</strong><span class="text-muted small ms-2"><?= $total ?> entry(ies)</span></div>
  <div class="table-responsive"><table class="table table-hover align-middle mb-0">
    <thead><tr><th>Date &amp; Time</th><th>User</th><th>Role</th><th>Action</th><th>Module</th><th>Description</th><th>IP</th></tr></thead>
    <tbody>
    <?php if (!$list): ?><tr><td colspan="7" class="text-center text-muted small py-4">No log entries found.</td></tr><?php endif; ?>
    <?php foreach ($list as $l): ?>
      <tr><td class="small"><?= dt_fmt($l['created_at']) ?></td><td class="small fw-semibold"><?= e($l['username'] ?: '—') ?></td>
          <td class="small text-muted"><?= e($l['role'] ?: '—') ?></td><td class="small"><?= e($l['action']) ?></td>
          <td class="small"><span class="badge badge-soft-secondary"><?= e($l['module']) ?></span></td>
          <td class="small text-muted"><?= e($l['description'] ?: '—') ?></td><td class="xsmall text-muted"><?= e($l['ip_address'] ?: '—') ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <div class="card-footer d-flex justify-content-between align-items-center bg-white">
    <span class="small text-muted">Page <?= page_num() ?> of <?= max(1, (int)ceil($total / $per)) ?></span>
    <?= pagination($total, $per, page_num(), array_filter(['q'=>$q,'module'=>$module,'user'=>$user,'from'=>$from,'to'=>$to])) ?>
  </div>
</div>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>