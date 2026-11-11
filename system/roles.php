<?php
require_once __DIR__ . '/../includes/auth.php';
require_permission('system.manage');
 $page_title = 'Roles & Permissions';
require_once __DIR__ . '/../includes/header.php';
?>
<div class="row g-3">
  <?php foreach ($ROLE_PERMISSIONS as $roleName => $perms):
      $role = row('SELECT label FROM roles WHERE name=?', [$roleName]); ?>
  <div class="col-12 col-lg-6 col-xl-4">
    <div class="card section-card h-100">
      <div class="card-header d-flex align-items-center">
        <i class="bi bi-shield-lock me-2 text-orange"></i><strong><?= e($role['label'] ?? $roleName) ?></strong>
        <?php if (in_array('*', $perms, true)): ?><span class="badge badge-soft-warning rounded-pill ms-auto">Full Access</span><?php endif; ?>
      </div>
      <div class="card-body">
        <ul class="list-unstyled mb-0 small">
          <?php if (in_array('*', $perms, true)): ?>
            <li class="mb-1"><i class="bi bi-check2-circle text-success me-2"></i>All modules — students, compliance, attendance, finance, audit, reports and system administration.</li>
          <?php else: foreach ($perms as $p): ?>
            <li class="mb-1"><i class="bi bi-check2 text-success me-2"></i><?= e($PERM_DESCRIPTIONS[$p] ?? $p) ?></li>
          <?php endforeach; endif; ?>
        </ul>
      </div>
    </div>
  </div>
  <?php endforeach; ?>
</div>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>