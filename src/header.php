<?php
if (empty($_SESSION['user_id'])) redirect(u('login.php'));
 require_once __DIR__ . '/messaging.php';
 $user = current_user();
 $msgUnread = chat_unread_count();
 $avatarUrl = user_avatar_url($user);
 $avatarInitials = user_initials($user);
 $logoMark = '<svg class="lp-logo" viewBox="0 0 128 128" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="COMSOC"><rect x="1.5" y="1.5" width="125" height="125" rx="30" fill="#13264a" stroke="#1d3a63" stroke-width="3"/><path d="M85.2 42.8A30 30 0 1 0 85.2 85.2" fill="none" stroke="#e8892a" stroke-width="13" stroke-linecap="round"/><path d="M85.2 42.8L62 64L85.2 85.2" fill="none" stroke="#fff" stroke-width="4.5" stroke-linecap="round" stroke-linejoin="round"/><circle cx="85.2" cy="42.8" r="8" fill="#3b6fe8" stroke="#13264a" stroke-width="3"/><circle cx="85.2" cy="85.2" r="8" fill="#3b6fe8" stroke="#13264a" stroke-width="3"/><circle cx="62" cy="64" r="6.5" fill="#fff" stroke="#13264a" stroke-width="3"/></svg>';
 $page_title   = $page_title ?? 'Dashboard';
 $current_qs   = $_SERVER['QUERY_STRING'] ?? '';
 $script_name  = $_SERVER['SCRIPT_NAME'] ?? '';
 $isAdminUser   = ($_SESSION['role'] ?? '') === 'admin';
 $current_path = ltrim(strpos($script_name, BASE_URL) === 0 ? substr($script_name, strlen(BASE_URL)) : $script_name, '/');
 if (!empty($nav_path)) { $current_path = $nav_path; }
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($page_title) ?> &middot; COI-Nnect</title>
<link rel="icon" type="image/svg+xml" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 128 128'><rect width='128' height='128' rx='30' fill='%230b1f3a'/><path d='M85.2 42.8A30 30 0 1 0 85.2 85.2' fill='none' stroke='%23e8892a' stroke-width='13' stroke-linecap='round'/><path d='M85.2 42.8L62 64L85.2 85.2' fill='none' stroke='%23fff' stroke-width='4.5' stroke-linecap='round' stroke-linejoin='round'/><circle cx='85.2' cy='42.8' r='8' fill='%233b6fe8'/><circle cx='85.2' cy='85.2' r='8' fill='%233b6fe8'/><circle cx='62' cy='64' r='6.5' fill='%23fff'/></svg>">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Bricolage+Grotesque:opsz,wght@12..96,500..800&family=Libre+Franklin:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
<link href="<?= u('assets/css/style.css') ?>?v=<?= (int)@filemtime(__DIR__ . '/../public/assets/css/style.css') ?>" rel="stylesheet">
<script>
document.addEventListener('DOMContentLoaded', function () {
  var skip = '.rt-scroll, .sheet-table, .oa-table, .report-table, .tx-table, .rc-table, .docs-table';
  document.querySelectorAll('table.table, table.rt-stack').forEach(function (t) {
    var forced = t.classList.contains('rt-stack');
    if (!forced && (t.matches(skip) || t.closest('.modal, .cov-overlay'))) { return; }
    var headRow = t.querySelector('thead tr');
    if (!headRow) { return; }
    var cells = Array.prototype.slice.call(headRow.children);
    if (!forced && cells.length < 5) { return; }
    if (cells.some(function (th) { return th.colSpan > 1; })) { return; }
    var heads = cells.map(function (th) {
      var label = th.textContent.replace(/\s+/g, ' ').trim();
      return /^actions?$/i.test(label) ? '' : label;
    });
    Array.prototype.forEach.call(t.tBodies, function (body) {
      Array.prototype.forEach.call(body.rows, function (tr) {
        if (tr.children.length !== heads.length) { return; }
        Array.prototype.forEach.call(tr.children, function (td, i) {
          if (!td.hasAttribute('data-label')) { td.setAttribute('data-label', heads[i]); }
        });
      });
    });
    t.classList.add('rt-stack');
  });
});
</script>
<style>
.profile-menu { min-width: 264px; padding: 0 !important; border-radius: 14px; overflow: hidden; border: 1px solid rgba(11,31,58,.08) !important; box-shadow: 0 12px 32px rgba(11,31,58,.16) !important; margin-top: .5rem !important; }
.pm-head { display: flex; align-items: center; gap: .75rem; padding: 1rem; background: #0b1f3a; color: #fff; }
.pm-av { width: 40px; height: 40px; min-width: 40px; border-radius: 50%; background: #f28c28; color: #0b1f3a; font-weight: 800; font-size: 1rem; display: flex; align-items: center; justify-content: center; }
.pm-name { font-size: .86rem; font-weight: 700; line-height: 1.2; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.pm-sub { font-size: .7rem; color: rgba(255,255,255,.65); margin-top: .1rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.pm-body { padding: .45rem; }
.pm-item { display: flex; align-items: center; gap: .7rem; width: 100%; padding: .5rem .6rem; border: 0; background: none; border-radius: 9px; font-size: .83rem; font-weight: 500; color: #0e1a2e; text-decoration: none; text-align: left; cursor: pointer; transition: background .12s ease; }
.pm-item:hover, .pm-item:focus-visible { background: #f3f5f9; color: #0b1f3a; outline: none; }
.pm-ic { width: 30px; height: 30px; min-width: 30px; border-radius: 9px; background: rgba(242,140,40,.13); color: #d97a1a; display: flex; align-items: center; justify-content: center; font-size: .92rem; }
.pm-sep { height: 1px; background: #eef0f4; margin: .4rem .5rem; }
.pm-danger { color: #c8372d; }
.pm-danger .pm-ic { background: rgba(200,55,45,.1); color: #c8372d; }
.pm-danger:hover, .pm-danger:focus-visible { background: #fdf0ef; color: #c8372d; }
.app-sidebar .sb-section.sb-open > .sb-section-items { display: block !important; max-height: none !important; height: auto !important; opacity: 1 !important; visibility: visible !important; overflow: visible !important; }
.app-sidebar .sb-section.sb-closed > .sb-section-items { display: none !important; }
.app-sidebar .sb-section.sb-open > .sb-section-toggle > .bi { transform: rotate(180deg) !important; }
.app-sidebar .sb-section.sb-closed > .sb-section-toggle > .bi { transform: none !important; }
.app-sidebar .sb-section.sb-static > .sb-section-toggle { cursor: default; pointer-events: none; }
.sidebar-link .sidebar-badge { flex: 0 0 auto; min-width: 20px; height: 20px; margin-left: auto; padding: 0 .4rem; border-radius: 999px; background: #f28c28; color: #0b1f3a; font-size: .68rem; font-weight: 800; line-height: 20px; text-align: center; overflow: visible; }
.sidebar-link .sidebar-badge[hidden], .bell-badge[hidden] { display: none; }
</style>
<script>
window.addEventListener('load', function () {
  document.querySelectorAll('#appSidebar .sb-section').forEach(function (sec) {
    var btn = sec.querySelector('.sb-section-toggle');
    if (!btn || sec.classList.contains('sb-static')) return;
    var fresh = btn.cloneNode(true);
    btn.parentNode.replaceChild(fresh, btn);
    fresh.addEventListener('click', function (e) {
      e.preventDefault();
      e.stopPropagation();
      var isOpen = sec.classList.contains('sb-open');
      sec.classList.toggle('sb-open', !isOpen);
      sec.classList.toggle('sb-closed', isOpen);
    });
  });
});
</script>
<script>
window.addEventListener('click', function (e) {
  var t = e.target;
  if (!t || !t.closest) return;
  var f = t.closest('.dropdown-menu form');
  if (f && f.querySelector('input[name="action"][value="read_all"]')) e.stopPropagation();
}, true);

document.addEventListener('submit', function (e) {
  var f = e.target;
  if (!f || !f.querySelector || !f.querySelector('input[name="action"][value="read_all"]')) return;
  e.preventDefault();
  if (f.getAttribute('data-busy') === '1') return;
  f.setAttribute('data-busy', '1');
  var fd = new FormData(f);
  fd.append('ajax', '1');
  fetch(f.getAttribute('action') || window.location.href, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' } })
    .then(function (r) { return r.json(); })
    .then(function (d) {
      if (!d || !d.ok) throw new Error('failed');
      document.querySelectorAll('.notif-item.notif-unread').forEach(function (el) {
        el.classList.remove('notif-unread');
        el.setAttribute('data-unread', '0');
      });
      document.querySelectorAll('.notif-item .notif-dot').forEach(function (el) { el.remove(); });
      var count = document.getElementById('notifUnreadCount');
      if (count) count.textContent = '0';
      document.querySelectorAll('.bell-btn').forEach(function (b) {
        b.classList.remove('has-unread');
        b.setAttribute('aria-label', 'Notifications');
      });
      document.querySelectorAll('.bell-badge, .js-bell-new, .js-bell-dot').forEach(function (el) { el.remove(); });
      document.querySelectorAll('.js-bell-item').forEach(function (el) {
        el.style.borderLeftColor = 'transparent';
        el.style.background = '#fafbfc';
      });
      document.querySelectorAll('.js-bell-title').forEach(function (el) {
        el.style.color = '#0e1a2e';
        el.style.fontWeight = '600';
      });
      document.querySelectorAll('form').forEach(function (x) {
        if (x.querySelector('input[name="action"][value="read_all"]')) x.remove();
      });
    })
    .catch(function () {
      f.removeAttribute('data-busy');
      f.submit();
    });
});
</script>
<?php if ($current_path !== 'messages/index.php'): ?>
<script>
(function () {
  var url = <?= json_encode(u('messages/api.php?action=unread&passive=1')) ?>;
  function setBadges(total) {
    document.querySelectorAll('.js-msg-badge').forEach(function (b) {
      b.textContent = total > 99 ? '99+' : String(total);
      b.hidden = total <= 0;
    });
  }
  function poll() {
    if (document.hidden) return;
    fetch(url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' } })
      .then(function (r) { return (r.headers.get('content-type') || '').indexOf('application/json') !== -1 ? r.json() : null; })
      .then(function (d) { if (d && d.ok) setBadges(d.unread_total); })
      .catch(function () {});
  }
  setInterval(poll, 20000);
})();
</script>
<?php endif; ?>
</head>
<body>
<a class="skip-link no-print" href="#main-content">Skip to main content</a>
<div class="sidebar-backdrop" id="sidebarBackdrop"></div>

<aside class="app-sidebar" id="appSidebar">
  <div class="sidebar-brand">
    <?= $logoMark ?>
    <div class="brand-text">
      <div class="brand-name">COI-Nnect</div>
    </div>
  </div>

  <nav class="sidebar-nav" id="sidebarNav">
    <?php
    $visible = [];
    foreach ($SIDEBAR as $item) {
        if (isset($item['perm']) && !can($item['perm'])) continue;
        if ($isAdminUser && in_array($item['perm'] ?? '', ['profile.own', 'attendance.own', 'events.register', 'finance.transparency'], true)) continue;
        if (($item['perm'] ?? '') === 'finance.transparency' && (setting('transparency_enabled') !== '1' || can('reports.finance'))) continue;
        if (($item['perm'] ?? '') === 'officer.eventreg' && can('events.manage')) continue;
        if (($item['perm'] ?? '') === 'officer.attendance' && can('attendance.manage')) continue;
        if (($item['perm'] ?? '') === 'attendance.sheets' && can('attendance.manage')) continue;
        if (($item['perm'] ?? '') === 'attendance.view' && can('attendance.own') && !$isAdminUser) continue;
        $visible[] = $item;
    }

    $sections = [];
    $currentSection = null;
    foreach ($visible as $item) {
        if ($item['type'] === 'header') {
            if ($currentSection && $currentSection['items']) $sections[] = $currentSection;
            $currentSection = ['label' => $item['label'], 'items' => []];
        } else {
            if (!$currentSection) $currentSection = ['label' => 'General', 'items' => []];
            $currentSection['items'][] = $item;
        }
    }
    if ($currentSection && $currentSection['items']) $sections[] = $currentSection;
    $sections = array_filter($sections, function ($s) { return count($s['items']) > 0; });

    foreach ($sections as $sbSection):
        $secId = 's' . md5($sbSection['label']);
        $hasActive = false;
        foreach ($sbSection['items'] as $item) {
            $parts     = parse_url($item['url']);
            $item_path = ltrim($parts['path'] ?? '', '/');
            parse_str($parts['query'] ?? '', $iq);
            parse_str($current_qs, $cq);
            $is_active = ($item_path === $current_path);
            if ($is_active && $iq) { $key = array_key_first($iq); $is_active = isset($cq[$key]); }
            elseif ($is_active && !$iq) { $is_active = !isset($cq['import']) && !isset($cq['tab']); }
            if ($is_active) { $hasActive = true; break; }
        }
    ?>
      <div class="sb-section<?= $hasActive ? ' has-active' : '' ?><?= ($isAdminUser && !$hasActive) ? ' sb-closed' : ' sb-open' ?><?= $isAdminUser ? '' : ' sb-static' ?>" data-sec="<?= e($secId) ?>">
        <button class="sb-section-toggle" type="button"<?= $isAdminUser ? '' : ' tabindex="-1" aria-disabled="true"' ?>>
          <span class="sb-section-label"><?= 	e($sbSection['label']) ?></span>
          <?php if ($isAdminUser): ?><i class="bi bi-chevron-down"></i><?php endif; ?>
        </button>
        <div class="sb-section-items">
          <?php foreach ($sbSection['items'] as $item):
              $parts     = parse_url($item['url']);
              $item_path = ltrim($parts['path'] ?? '', '/');
              parse_str($parts['query'] ?? '', $iq);
              parse_str($current_qs, $cq);
              $active = ($item_path === $current_path);
              if ($active && $iq) { $key = array_key_first($iq); $active = isset($cq[$key]); }
              elseif ($active && !$iq) { $active = !isset($cq['import']) && !isset($cq['tab']); }
              $url = str_replace('{SID}', (string)($_SESSION['student_id'] ?? ''), u($item['url']));
          ?>
            <a class="sidebar-link<?= $active ? ' active' : '' ?>" href="<?= e($url) ?>">
              <i class="bi <?= e($item['icon']) ?>"></i><span><?= e($item['label']) ?></span>
              <?php if ($item['url'] === 'messages/index.php'): ?><span class="sidebar-badge js-msg-badge"<?= $msgUnread > 0 ? '' : ' hidden' ?>><?= $msgUnread > 99 ? '99+' : (int)$msgUnread ?></span><?php endif; ?>
            </a>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endforeach; ?>
  </nav>

  <div class="sidebar-foot">
    <div class="d-flex align-items-center gap-2">
      <span class="avatar-sm<?= $avatarUrl ? ' avatar-photo' : '' ?>"><?php if ($avatarUrl): ?><img src="<?= e($avatarUrl) ?>" alt="<?= e(full_name($user)) ?>"><?php else: ?><?= e($avatarInitials) ?><?php endif; ?></span>
      <div class="small lh-sm overflow-hidden">
        <div class="text-truncate fw-semibold" style="color:#fff;font-size:.82rem;"><?= e(full_name($user)) ?></div>
        <div class="text-truncate" style="color:rgba(255,255,255,.6);font-size:.68rem;text-transform:uppercase;letter-spacing:.04em;"><?= e($user['role_label']) ?></div>
      </div>
    </div>
  </div>
</aside>

<div class="app-wrapper">
  <div class="content-topbar">
    <button class="btn btn-outline-secondary btn-sm d-lg-none" id="sidebarToggle" aria-label="Menu"><i class="bi bi-list fs-5"></i></button>
    <div class="min-w-0">
      <h1 class="page-title text-truncate"><?= e($page_title) ?></h1>
    </div>

    <div class="ms-auto d-flex align-items-center gap-2 gap-md-3">
      <?php
        $notifs = my_notifications(6);
        $unreadCount = my_unread_count();
      ?>
      <div class="dropdown">
        <a class="btn btn-light bell-btn topbar-notification<?= $msgUnread ? ' has-unread' : '' ?>" href="<?= u('messages/index.php') ?>" aria-label="Messages">
          <i class="bi bi-chat-dots fs-6"></i>
          <span class="bell-badge js-msg-badge"<?= $msgUnread > 0 ? '' : ' hidden' ?>><?= $msgUnread > 99 ? '99+' : (int)$msgUnread ?></span>
        </a>
      </div>
      <div class="dropdown">
        <button type="button" class="btn btn-light bell-btn topbar-notification<?= $unreadCount ? ' has-unread' : '' ?>" data-bs-toggle="dropdown" aria-label="Notifications<?= $unreadCount ? ' (' . (int)$unreadCount . ' unread)' : '' ?>">
          <i class="bi bi-bell fs-6"></i>
          <?php if ($unreadCount): ?><span class="bell-badge"><?= $unreadCount > 99 ? '99+' : (int)$unreadCount ?></span><?php endif; ?>
        </button>
        <div class="dropdown-menu dropdown-menu-end shadow" style="min-width:min(320px,calc(100vw - 1.5rem));padding:0;border-radius:12px;overflow:hidden;border:1px solid rgba(11,31,58,.08);">
          <div style="padding:.7rem 1rem;background:#0b1f3a;color:#fff;font-size:.82rem;font-weight:700;display:flex;align-items:center;">
            Notifications
            <?php if ($unreadCount > 0): ?>
            <span class="js-bell-new" style="background:#f28c28;color:#0b1f3a;border-radius:10px;padding:.1rem .5rem;font-size:.7rem;font-weight:800;margin-left:.4rem;"><?= $unreadCount ?> new</span>
            <?php endif; ?>
            <?php if ($unreadCount > 0): ?>
            <form method="post" action="<?= u('notifications.php') ?>" style="margin-left:auto;">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="read_all">
              <button style="background:none;border:0;color:rgba(255,255,255,.6);font-size:.68rem;cursor:pointer;text-decoration:underline;">Mark all read</button>
            </form>
            <?php endif; ?>
          </div>
          <div style="max-height:380px;overflow-y:auto;">
            <?php if (!$notifs): ?>
            <div style="padding:2rem 1rem;text-align:center;color:#7a8699;font-size:.82rem;">
              <i class="bi bi-bell-slash" style="font-size:1.6rem;display:block;margin-bottom:.3rem;opacity:.4;"></i>
              No notifications yet
            </div>
            <?php endif; ?>
            <?php foreach ($notifs as $n): $isUnread = (int)$n['unread']; ?>
            <a class="js-bell-item" href="<?= u('notifications.php?go=' . (int)$n['id']) ?>" style="display:flex;gap:.7rem;align-items:flex-start;padding:.75rem 1rem;text-decoration:none;border-bottom:1px solid #f0f2f5;border-left:3px solid <?= $isUnread ? '#f28c28' : 'transparent' ?>;background:<?= $isUnread ? '#fff' : '#fafbfc' ?>;">
              <i class="bi <?= e($n['icon'] ?: 'bi-bell') ?>" style="color:#f28c28;font-size:1rem;margin-top:.15rem;"></i>
              <span style="flex:1;min-width:0;">
                <span class="js-bell-title" style="display:block;font-size:.8rem;font-weight:<?= $isUnread ? '700' : '600' ?>;color:<?= $isUnread ? '#d97a1a' : '#0e1a2e' ?>;"><?= e($n['title']) ?></span>
                <span style="display:block;font-size:.74rem;color:#7a8699;margin-top:.1rem;line-height:1.35;"><?= e($n['message']) ?></span>
                <span style="display:block;font-size:.68rem;color:#a0aab8;margin-top:.25rem;"><?= time_ago($n['created_at']) ?></span>
              </span>
              <?php if ($isUnread): ?><span class="js-bell-dot" style="width:8px;height:8px;min-width:8px;border-radius:50%;background:#f28c28;margin-top:.4rem;"></span><?php endif; ?>
            </a>
            <?php endforeach; ?>
          </div>
          <div style="padding:.6rem;text-align:center;background:#fafbfc;border-top:1px solid #f0f2f5;">
            <a href="<?= u('notifications.php') ?>" style="font-size:.78rem;font-weight:700;color:#0b1f3a;text-decoration:none;">View All Notifications</a>
          </div>
        </div>
      </div>

      <div class="dropdown">
        <button class="btn btn-light d-flex align-items-center gap-2 topbar-profile-trigger" data-bs-toggle="dropdown" aria-label="Open profile menu for <?= e(full_name($user)) ?>">
          <span class="avatar-sm avatar-navy<?= $avatarUrl ? ' avatar-photo' : '' ?>"><?php if ($avatarUrl): ?><img src="<?= e($avatarUrl) ?>" alt="<?= e(full_name($user)) ?>"><?php else: ?><?= e($avatarInitials) ?><?php endif; ?></span>
          <span class="profile-meta d-none d-md-flex text-start">
            <span class="profile-name"><?= e(full_name($user)) ?></span>
            <span class="profile-role"><?= e($user['role_label']) ?></span>
          </span>
          <i class="bi bi-chevron-down profile-chevron" aria-hidden="true"></i>
        </button>
        <div class="dropdown-menu dropdown-menu-end profile-menu">
          <div class="pm-head">
            <span class="pm-av<?= $avatarUrl ? ' avatar-photo' : '' ?>"><?php if ($avatarUrl): ?><img src="<?= e($avatarUrl) ?>" alt="<?= e(full_name($user)) ?>"><?php else: ?><?= e($avatarInitials) ?><?php endif; ?></span>
            <div style="min-width:0;">
              <div class="pm-name"><?= e(full_name($user)) ?></div>
              <div class="pm-sub"><?= e($user['username']) ?> &middot; <?= e($user['role_label']) ?></div>
            </div>
          </div>
          <div class="pm-body">
            <a class="pm-item" href="<?= u('profile.php') ?>"><span class="pm-ic"><i class="bi bi-person-circle"></i></span>Profile Settings</a>
            <?php if (($_SESSION['role'] ?? '') === 'student' && !empty($_SESSION['student_id'])): ?>
            <a class="pm-item" href="<?= u('students/view.php?id=' . (int)$_SESSION['student_id']) ?>"><span class="pm-ic"><i class="bi bi-person"></i></span>My Profile</a>
            <?php endif; ?>
            <?php if (can('system.manage')): ?>
            <a class="pm-item" href="<?= u('system/settings.php') ?>"><span class="pm-ic"><i class="bi bi-gear"></i></span>Settings</a>
            <?php endif; ?>
            <a class="pm-item" href="<?= u('change_password.php') ?>"><span class="pm-ic"><i class="bi bi-key"></i></span>Change Password</a>
            <div class="pm-sep"></div>
            <form method="post" action="<?= u('logout.php') ?>" data-confirm="Are you sure you want to log out?" data-confirm-btn="Yes, log out">
              <?= csrf_field() ?>
              <button type="submit" class="pm-item pm-danger"><span class="pm-ic"><i class="bi bi-box-arrow-right"></i></span>Logout</button>
            </form>
          </div>
        </div>
      </div>
    </div>
  </div>

  <main id="main-content" tabindex="-1" class="container-fluid p-3 p-lg-4">
    <?php render_flashes(); ?>
