<?php
require_once __DIR__ . '/../../src/auth.php';
require_permission('system.manage');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    if ($action === 'save') {
        $title = trim($_POST['title'] ?? '');
        $content = trim($_POST['content'] ?? '');
        $cat = in_array($_POST['category'] ?? '', ['Announcement','Event Reminder','Deadline','Update','Accomplishment'], true) ? $_POST['category'] : 'Announcement';
        $important = isset($_POST['is_important']) ? 1 : 0;
        $status = ($_POST['status'] ?? 'Draft') === 'Published' ? 'Published' : 'Draft';
        if ($title === '' || $content === '') { flash('danger', 'Title and content are required.'); }
        else {
            db()->prepare('INSERT INTO announcements (title, content, category, is_important, status, created_by) VALUES (?,?,?,?,?,?)')
               ->execute([$title, $content, $cat, $important, $status, $_SESSION['user_id']]);
            log_activity('Created announcement', 'System', (int)db()->lastInsertId(), $title);
            flash('success', 'Announcement successfully created.');
        }
    }
    if ($action === 'toggle') {
        $a = row('SELECT * FROM announcements WHERE id=?', [(int)$_POST['id']]);
        if ($a) {
            $new = $a['status'] === 'Published' ? 'Draft' : 'Published';
            db()->prepare('UPDATE announcements SET status=? WHERE id=?')->execute([$new, $a['id']]);
            log_activity('Changed announcement status', 'System', (int)$a['id'], $a['title'] . ' → ' . $new);
            flash('success', 'Announcement ' . strtolower($new) . '.');
        }
    }
    if ($action === 'delete') {
        $a = row('SELECT * FROM announcements WHERE id=?', [(int)$_POST['id']]);
        if ($a) {
            db()->prepare('DELETE FROM announcements WHERE id=?')->execute([$a['id']]);
            log_activity('Deleted announcement', 'System', (int)$a['id'], $a['title']);
            flash('success', 'Announcement deleted.');
        }
    }
    redirect(u('compliance/announcements.php'));
}

 $filter = in_array($_GET['filter'] ?? '', ['Published', 'Draft'], true) ? $_GET['filter'] : '';
 $q = trim((string)($_GET['q'] ?? ''));
 $aw = []; $ap = [];
if ($filter !== '') { $aw[] = 'a.status = ?'; $ap[] = $filter; }
if ($q !== '') { $aw[] = '(a.title LIKE ? OR a.content LIKE ?)'; array_push($ap, "%$q%", "%$q%"); }
 $aWhere = $aw ? 'WHERE ' . implode(' AND ', $aw) : '';
 $per = 8;
 $matchTotal = (int)scalar("SELECT COUNT(*) FROM announcements a $aWhere", $ap);
 $shown = rows("SELECT a.*, u.username FROM announcements a LEFT JOIN users u ON u.id=a.created_by $aWhere
                ORDER BY a.published_at DESC LIMIT $per OFFSET " . page_offset($per), $ap);
 $counts = ['all' => 0, 'Published' => 0, 'Draft' => 0];
foreach (rows('SELECT status, COUNT(*) c FROM announcements GROUP BY status') as $c) {
    $counts['all'] += (int)$c['c'];
    if (isset($counts[$c['status']])) $counts[$c['status']] = (int)$c['c'];
}
 $catClass = ['Announcement' => 'primary', 'Event Reminder' => 'info', 'Deadline' => 'danger', 'Update' => 'secondary', 'Accomplishment' => 'success'];
 $page_title = 'Announcements';
require_once __DIR__ . '/../../src/header.php';
?>
<style>
.an-card .card-body { padding:1.25rem 1.35rem; }
.an-form .form-control, .an-form .form-select { font-size:.9rem; padding:.55rem .75rem; border-color:#dfe4ec; }
.an-form .form-control:focus, .an-form .form-select:focus { border-color:#f28c28; box-shadow:0 0 0 .2rem rgba(242,140,40,.15); }
.an-sticky { position:sticky; top:1rem; }
.an-tabs { display:flex; gap:.4rem; flex-wrap:wrap; margin-bottom:1rem; }
.an-tab { display:inline-flex; align-items:center; gap:.5rem; padding:.45rem .85rem; border-radius:999px; border:1px solid #e3e6ea; background:#fff; font-size:.8rem; font-weight:600; color:#5b6b84; text-decoration:none; transition:border-color .15s, color .15s; }
.an-tab:hover { border-color:#cfd6e2; color:#0b1f3a; }
.an-tab.active { background:#0b1f3a; border-color:#0b1f3a; color:#fff; }
.an-tab span { font-size:.7rem; font-weight:700; padding:.05rem .45rem; border-radius:999px; background:#eef0f4; color:#5b6b84; }
.an-tab.active span { background:rgba(255,255,255,.18); color:#fff; }
.an-item { display:flex; gap:1rem; align-items:flex-start; background:#fff; border:1px solid #e3e6ea; border-left:4px solid #e3e6ea; border-radius:12px; padding:1rem 1.15rem; margin-bottom:.8rem; }
.an-item.is-important { border-left-color:#f28c28; }
.an-item.is-draft { background:#fbfcfd; }
.an-main { flex:1; min-width:0; }
.an-top { display:flex; flex-wrap:wrap; align-items:center; gap:.4rem; margin-bottom:.45rem; }
.an-star { display:inline-flex; align-items:center; gap:.25rem; font-size:.7rem; font-weight:700; color:#d97a1a; }
.an-title { font-size:.98rem; font-weight:700; color:#0b1f3a; line-height:1.35; }
.an-body { font-size:.83rem; color:#5b6b84; line-height:1.55; margin-top:.25rem; }
.an-meta { display:flex; flex-wrap:wrap; gap:.3rem 1rem; font-size:.74rem; color:#7a8699; margin-top:.6rem; }
.an-meta i { margin-right:.3rem; }
.an-actions { display:flex; flex-direction:column; gap:.4rem; align-items:stretch; flex:0 0 auto; }
.an-actions .btn { white-space:nowrap; }
@media (max-width:575.98px) {
  .an-item { flex-direction:column; }
  .an-actions { flex-direction:row; width:100%; }
  .an-actions form { flex:1; }
  .an-actions .btn { width:100%; }
}
</style>

<div class="row g-4">
  <div class="col-12 col-xl-4 order-1 order-xl-2">
    <div class="an-sticky">
      <div class="card section-card an-card an-form">
        <div class="card-header"><i class="bi bi-megaphone me-2 text-orange"></i><strong>New Announcement</strong></div>
        <div class="card-body">
          <form method="post" class="row g-3">
            <?= csrf_field() ?><input type="hidden" name="action" value="save">
            <div class="col-12">
              <label class="form-label small fw-semibold" for="anTitle">Title <span class="text-danger">*</span></label>
              <input type="text" id="anTitle" name="title" class="form-control" placeholder="Announcement title" required>
            </div>
            <div class="col-6">
              <label class="form-label small fw-semibold" for="anCat">Category</label>
              <select id="anCat" name="category" class="form-select">
                <option>Announcement</option><option>Event Reminder</option><option>Deadline</option><option>Update</option><option>Accomplishment</option>
              </select>
            </div>
            <div class="col-6">
              <label class="form-label small fw-semibold" for="anStatus">Status</label>
              <select id="anStatus" name="status" class="form-select"><option>Draft</option><option>Published</option></select>
            </div>
            <div class="col-12">
              <label class="form-label small fw-semibold" for="anContent">Content <span class="text-danger">*</span></label>
              <textarea id="anContent" name="content" class="form-control" rows="6" placeholder="Write the announcement here" required></textarea>
            </div>
            <div class="col-12">
              <div class="form-check form-switch mb-0">
                <input type="checkbox" class="form-check-input" role="switch" name="is_important" id="impChk" value="1">
                <label class="form-check-label small" for="impChk">Mark as important <span class="text-muted">(appears at top)</span></label>
              </div>
            </div>
            <div class="col-12">
              <button class="btn btn-orange w-100"><i class="bi bi-check-lg"></i> Save Announcement</button>
            </div>
          </form>
        </div>
      </div>
    </div>
  </div>

  <div class="col-12 col-xl-8 order-2 order-xl-1">
    <?php $anHref = fn($f) => u('compliance/announcements.php') . ($f !== '' || $q !== '' ? '?' . http_build_query(array_filter(['filter' => $f, 'q' => $q])) : ''); ?>
    <div class="an-tabs">
      <a class="an-tab<?= $filter === '' ? ' active' : '' ?>" href="<?= e($anHref('')) ?>">All <span><?= $counts['all'] ?></span></a>
      <a class="an-tab<?= $filter === 'Published' ? ' active' : '' ?>" href="<?= e($anHref('Published')) ?>">Published <span><?= $counts['Published'] ?></span></a>
      <a class="an-tab<?= $filter === 'Draft' ? ' active' : '' ?>" href="<?= e($anHref('Draft')) ?>">Drafts <span><?= $counts['Draft'] ?></span></a>
    </div>
    <form method="get" class="d-flex gap-2 mb-3" role="search">
      <?php if ($filter !== ''): ?><input type="hidden" name="filter" value="<?= e($filter) ?>"><?php endif; ?>
      <input type="search" name="q" value="<?= e($q) ?>" class="form-control" placeholder="Search title or content" aria-label="Search announcements">
      <button class="btn btn-orange"><i class="bi bi-search"></i><span class="visually-hidden">Search</span></button>
      <?php if ($q !== ''): ?><a class="btn btn-light border" href="<?= e($anHref($filter)) ?>">Clear</a><?php endif; ?>
    </form>

    <?php if (!$shown): ?>
    <div class="evt-empty">
      <i class="bi bi-megaphone"></i>
      <div class="fw-semibold text-navy">No announcements<?= $filter ? ' in this view' : '' ?></div>
      <div class="small">Use the form to write a new announcement.</div>
    </div>
    <?php endif; ?>

    <?php foreach ($shown as $a): ?>
    <div class="an-item<?= $a['is_important'] ? ' is-important' : '' ?><?= $a['status'] === 'Draft' ? ' is-draft' : '' ?>">
      <div class="an-main">
        <div class="an-top">
          <span class="badge badge-soft-<?= $catClass[$a['category']] ?? 'secondary' ?> rounded-pill"><?= e($a['category']) ?></span>
          <?= badge($a['status']) ?>
          <?php if ($a['is_important']): ?><span class="an-star"><i class="bi bi-star-fill"></i> Important</span><?php endif; ?>
        </div>
        <div class="an-title"><?= e($a['title']) ?></div>
        <div class="an-body"><?= e(mb_strimwidth((string)$a['content'], 0, 180, '…')) ?></div>
        <div class="an-meta">
          <span><i class="bi bi-calendar3"></i><?= dt_fmt($a['published_at']) ?></span>
          <span><i class="bi bi-person"></i><?= e($a['username'] ?: '—') ?></span>
        </div>
      </div>
      <div class="an-actions">
        <form method="post">
          <?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= $a['id'] ?>">
          <button class="btn btn-sm w-100 btn-<?= $a['status'] === 'Published' ? 'outline-secondary' : 'success' ?>"><i class="bi bi-<?= $a['status'] === 'Published' ? 'eye-slash' : 'send' ?> me-1"></i><?= $a['status'] === 'Published' ? 'Unpublish' : 'Publish' ?></button>
        </form>
        <form method="post" data-confirm="Delete this announcement?" data-confirm-btn="Yes, delete">
          <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $a['id'] ?>">
          <button class="btn btn-sm btn-outline-danger w-100"><i class="bi bi-trash me-1"></i>Delete</button>
        </form>
      </div>
    </div>
    <?php endforeach; ?>
    <div class="mt-3"><?= pagination($matchTotal, $per, page_num(), array_filter(['filter' => $filter, 'q' => $q])) ?></div>
  </div>
</div>
<?php require_once __DIR__ . '/../../src/footer.php'; ?>