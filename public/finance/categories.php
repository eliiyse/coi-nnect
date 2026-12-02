<?php
require_once __DIR__ . '/../../src/auth.php';
require_permission('finance.categories');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    if ($action === 'add') {
        $name = trim($_POST['name'] ?? ''); $type = $_POST['type'] === 'Expense' ? 'Expense' : 'Income';
        if ($name === '') flash('danger', 'Category name is required.');
        elseif (scalar('SELECT COUNT(*) FROM financial_categories WHERE name=? AND type=?', [$name, $type])) flash('warning', 'That category already exists.');
        else {
            db()->prepare('INSERT INTO financial_categories (name, type) VALUES (?,?)')->execute([$name, $type]);
            log_activity('Added financial category', 'Finance', (int)db()->lastInsertId(), "$type — $name");
            flash('success', 'Category successfully added.');
        }
    }
    if ($action === 'delete') {
        $c = row('SELECT * FROM financial_categories WHERE id=?', [(int)$_POST['id']]);
        if ($c) {
            if ((int)scalar('SELECT COUNT(*) FROM financial_transactions WHERE category_id=?', [$c['id']])) {
                flash('warning', 'This category is used by existing transactions and cannot be deleted.');
            } else {
                db()->prepare('DELETE FROM financial_categories WHERE id=?')->execute([$c['id']]);
                log_activity('Deleted financial category', 'Finance', (int)$c['id'], $c['type'] . ' — ' . $c['name']);
                flash('success', 'Category deleted.');
            }
        }
    }
    redirect(u('finance/categories.php'));
}
 $cats = rows('SELECT c.*, (SELECT COUNT(*) FROM financial_transactions t WHERE t.category_id=c.id) used
              FROM financial_categories c ORDER BY c.type, c.name');
 $page_title = 'Financial Categories';
require_once __DIR__ . '/../../src/header.php';
?>
<div class="row g-3">
  <div class="col-lg-4">
    <div class="card section-card">
      <div class="card-header"><i class="bi bi-plus-circle me-2 text-orange"></i><strong>Add Category</strong></div>
      <div class="card-body">
        <form method="post">
          <?= csrf_field() ?><input type="hidden" name="action" value="add">
          <div class="mb-3"><label class="form-label small fw-semibold">Category Name</label>
            <input type="text" name="name" class="form-control form-control-sm" required placeholder="e.g., Seminars"></div>
          <div class="mb-3"><label class="form-label small fw-semibold">Type</label>
            <select name="type" class="form-select form-select-sm"><option>Income</option><option>Expense</option></select></div>
          <button class="btn btn-orange btn-sm w-100"><i class="bi bi-plus-lg"></i> Add Category</button>
        </form>
        <div class="small text-muted mt-3"><i class="bi bi-info-circle me-1"></i>Categories used by existing transactions cannot be deleted — this keeps historical reports accurate.</div>
      </div>
    </div>
  </div>
  <div class="col-lg-8">
    <div class="card section-card">
      <div class="card-header"><i class="bi bi-tags me-2 text-orange"></i><strong>Categories</strong></div>
      <div class="table-responsive"><table class="table table-hover align-middle mb-0">
        <thead><tr><th>Category</th><th>Type</th><th>Transactions</th><th class="text-end">Actions</th></tr></thead>
        <tbody>
        <?php foreach ($cats as $c): ?>
        <tr><td class="small fw-semibold"><?= e($c['name']) ?></td><td><?= badge($c['type']) ?></td><td class="small"><?= (int)$c['used'] ?></td>
          <td class="text-end">
            <?php if (!$c['used']): ?>
            <form method="post" class="d-inline" data-confirm="Delete category &quot;<?= e($c['name']) ?>&quot;?">
              <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $c['id'] ?>">
              <button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i> Delete</button>
            </form>
            <?php else: ?><span class="text-muted xsmall">In use</span><?php endif; ?>
          </td></tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    </div>
  </div>
</div>
<?php require_once __DIR__ . '/../../src/footer.php'; ?>