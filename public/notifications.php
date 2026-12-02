<?php
require_once __DIR__ . '/../src/auth.php';
require_login();

function notif_icon($icon): string {
    $icon = trim((string)$icon);
    if ($icon === '') return 'bi-bell';
    if (strpos($icon, 'bi-') !== 0) $icon = 'bi-' . $icon;
    return $icon;
}

function notif_target_accessible(?string $link): bool {
    if (!$link) return true;
    if (($_SESSION['role'] ?? '') !== 'student') return true;
    if (strpos(ltrim((string)parse_url($link, PHP_URL_PATH), '/'), 'messages/') === 0) return true;
    $file = basename(parse_url($link, PHP_URL_PATH) ?: '');
    if ($file === 'students/view.php') {
        parse_str(parse_url($link, PHP_URL_QUERY) ?: '', $q);
        if (empty($_SESSION['student_id'])) return false;
        return !isset($q['id']) || (int)$q['id'] === (int)$_SESSION['student_id'];
    }
    $studentAllowed = ['dashboard.php', 'attendance/history.php', 'attendance/register.php',
                       'finance/our_finances.php', 'change_password.php', 'notifications.php'];
    if (in_array($file, $studentAllowed, true)) return true;
    if ($file === 'finance/reports.php') return can('finance.transparency');
    return false;
}

function notif_fallback_link(?string $title, ?string $message): string {
    $haystack = mb_strtolower(($title ?? '') . ' ' . ($message ?? ''));
    if (mb_strpos($haystack, 'fee') !== false || mb_strpos($haystack, 'payment') !== false || mb_strpos($haystack, 'reminder') !== false) {
        if (!empty($_SESSION['student_id'])) return 'students/view.php?id=' . (int)$_SESSION['student_id'] . '#fee';
    }
    if (mb_strpos($haystack, 'attendance') !== false || mb_strpos($haystack, 'corrected') !== false) return 'attendance/history.php';
    if (mb_strpos($haystack, 'event') !== false || mb_strpos($haystack, 'registered') !== false) return 'attendance/register.php';
    return 'dashboard.php';
}

if (($_GET['go'] ?? '') !== '') {
    $nid = (int)$_GET['go'];
    $n = row('SELECT * FROM notifications WHERE id = ?', [$nid]);
    if ($n) {
        $uid = (int)$_SESSION['user_id'];
        $role = $_SESSION['role'] ?? '';
        $visible = ((int)$n['target_user'] === $uid) || ($n['target_user'] === null && ($n['target_role'] === null || $n['target_role'] === $role));
        if ($visible) {
            mark_notification_read($nid);
            log_activity('Opened notification', 'System', $nid, $n['title']);

            $target = $n['link_url'];
            if (($_SESSION['role'] ?? '') === 'student' && !$target) {
                $target = notif_fallback_link($n['title'], $n['message']);
            }
            if (($_SESSION['role'] ?? '') === 'student' && mb_stripos(($n['title'] . ' ' . $n['message']), 'fee') !== false) {
                $target = 'students/view.php?id=' . ($_SESSION['student_id'] ?? 0) . '#fee';
            }

            if ($target) {
                if (notif_target_accessible($target)) {
                    redirect(u($target));
                }
                                if (($_SESSION['role'] ?? '') === 'student') {
                    redirect(u(notif_fallback_link($n['title'], $n['message'])));
                }
                redirect(u('dashboard.php'));
            }
            redirect(u('dashboard.php'));
        }
    }
    redirect(u('notifications.php'));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'read_all') {
    verify_csrf();
    $uid = (int)$_SESSION['user_id'];
    $role = $_SESSION['role'] ?? '';
    db()->prepare("INSERT IGNORE INTO notification_reads (notification_id, user_id)
                   SELECT n.id, ? FROM notifications n
                   WHERE (n.target_user = ?) OR (n.target_user IS NULL AND (n.target_role IS NULL OR n.target_role = ?))")
       ->execute([$uid, $uid, $role]);
    if (($_POST['ajax'] ?? '') === '1' || strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest') {
        header('Content-Type: application/json');
        echo json_encode(['ok' => true]);
        exit;
    }
    flash('success', 'All notifications marked as read.');
    redirect(u('notifications.php'));
}

 $perPage = 15;
 $notifTotal = my_notification_total();
 $list = my_notifications($perPage, page_offset($perPage));
 $unreadCount = my_unread_count();
 $page_title = 'Notifications';
require_once __DIR__ . '/../src/header.php';
?>
<div class="card section-card">
  <div class="card-header d-flex align-items-center gap-2">
    <i class="bi bi-bell-fill notif-free-icon"></i>
    <div>
      <div class="fw-bold text-navy">Notifications</div>
      <div class="xsmall text-muted"><?= $notifTotal ?> item(s) &middot; <span id="notifUnreadCount"><?= $unreadCount ?></span> unread</div>
    </div>
    <?php if ($unreadCount): ?>
    <form method="post" class="ms-auto">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="read_all">
      <button class="btn btn-sm btn-outline-navy"><i class="bi bi-check2-all"></i> Mark all as read</button>
    </form>
    <?php endif; ?>
  </div>
  <div class="card-body">
    <?php if (!$list): ?>
    <div class="evt-empty">
      <i class="bi bi-bell-slash"></i>
      <div class="fw-semibold text-navy">No notifications yet</div>
      <div class="small">Event updates, fee confirmations, and officer announcements will appear here.</div>
    </div>
    <?php endif; ?>
    <?php foreach ($list as $n): $unread = (int)$n['unread']; ?>
    <a class="notif-item<?= $unread ? ' notif-unread' : '' ?> d-flex gap-3 align-items-start text-decoration-none"
       href="<?= u('notifications.php?go=' . (int)$n['id']) ?>"
       data-nid="<?= (int)$n['id'] ?>" data-unread="<?= $unread ? '1' : '0' ?>">
      <i class="bi <?= e(notif_icon($n['icon'])) ?> notif-free-icon"></i>
      <div class="min-w-0 flex-fill">
        <div class="d-flex align-items-center gap-2">
          <strong class="text-navy"><?= e($n['title']) ?></strong>
          <?php if ($unread): ?><span class="notif-dot" style="margin-top:0;"></span><?php endif; ?>
        </div>
        <div class="small text-muted"><?= e($n['message']) ?></div>
        <div class="xsmall text-muted mt-1"><i class="bi bi-clock me-1"></i><?= time_ago($n['created_at']) ?><?= $n['link_url'] || ($_SESSION['role'] ?? '') === 'student' ? ' &middot; tap to open' : '' ?></div>
      </div>
      <i class="bi bi-chevron-right text-orange mt-1"></i>
    </a>
    <?php endforeach; ?>
    <div class="mt-3"><?= pagination($notifTotal, $perPage, page_num()) ?></div>
  </div>
</div>
<script>
document.querySelectorAll('.notif-item[data-unread="1"]').forEach(function (el) {
  el.addEventListener('click', function () {
    el.classList.remove('notif-unread');
    var dot = el.querySelector('.notif-dot');
    if (dot) dot.remove();
    var count = document.getElementById('notifUnreadCount');
    if (count) {
      var v = parseInt(count.textContent, 10);
      if (!isNaN(v) && v > 0) count.textContent = v - 1;
    }
  });
});
</script>
<?php require_once __DIR__ . '/../src/footer.php'; ?>