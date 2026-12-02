<?php
require_once __DIR__ . '/../../src/auth.php';
require_permission('audit.view');

$q = trim((string)($_GET['q'] ?? ''));
$module = trim((string)($_GET['module'] ?? ''));
$uq = trim((string)($_GET['user'] ?? ''));
$from = (string)($_GET['from'] ?? '');
$to = (string)($_GET['to'] ?? '');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) $from = '';
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) $to = '';
if ($from !== '' && $to !== '' && $from > $to) { [$from, $to] = [$to, $from]; }

$w = []; $p = [];
if ($q !== '') { $like = "%$q%"; $w[] = '(a.action LIKE ? OR a.description LIKE ?)'; array_push($p, $like, $like); }
if ($module !== '') { $w[] = 'a.module=?'; $p[] = $module; }
if ($uq !== '') { $like = "%$uq%"; $w[] = 'u.username LIKE ?'; $p[] = $like; }
if ($from !== '') { $w[] = 'a.created_at >= ?'; $p[] = $from . ' 00:00:00'; }
if ($to !== '') { $w[] = 'a.created_at <= ?'; $p[] = $to . ' 23:59:59'; }
$where = $w ? 'WHERE ' . implode(' AND ', $w) : '';

if (($_GET['export'] ?? '') === 'csv') {
    $data = array_map(fn($l) => [$l['created_at'], $l['username'], $l['role'], $l['action'], $l['module'], $l['description'], $l['ip_address']],
        rows("SELECT a.*, u.username FROM activity_logs a LEFT JOIN users u ON u.id=a.user_id $where ORDER BY a.created_at DESC", $p));
    export_csv('activity_logs.csv', ['Date & Time','User','Role','Action','Module','Description','IP Address'], $data);
}

$per = 20;
$off = page_offset($per);
$total = (int)scalar("SELECT COUNT(*) FROM activity_logs a LEFT JOIN users u ON u.id=a.user_id $where", $p);
$list = rows("SELECT a.*, u.username FROM activity_logs a LEFT JOIN users u ON u.id=a.user_id
              $where ORDER BY a.created_at DESC LIMIT $per OFFSET " . $off, $p);
$modules = rows('SELECT DISTINCT module FROM activity_logs ORDER BY module');

$today = date('Y-m-d');
$todayCount = (int)scalar('SELECT COUNT(*) FROM activity_logs WHERE created_at >= ?', [$today . ' 00:00:00']);
$todayUsers = (int)scalar('SELECT COUNT(DISTINCT user_id) FROM activity_logs WHERE created_at >= ? AND user_id IS NOT NULL', [$today . ' 00:00:00']);

$filters = ['q' => $q, 'module' => $module, 'user' => $uq, 'from' => $from, 'to' => $to];
$self = function (array $over = []) use ($filters) {
    $f = array_filter(array_merge($filters, $over), fn($v) => $v !== '' && $v !== null);
    return u('audit/logs.php' . ($f ? '?' . http_build_query($f) : ''));
};
$advCount = count(array_filter([$module, $uq, $from, $to], fn($v) => $v !== ''));
$hasFilters = $advCount > 0 || $q !== '';
$tags = [];
if ($q !== '') $tags[] = ['Search: “' . $q . '”', $self(['q' => ''])];
if ($module !== '') $tags[] = ['Module: ' . $module, $self(['module' => ''])];
if ($uq !== '') $tags[] = ['User: ' . $uq, $self(['user' => ''])];
if ($from !== '') $tags[] = ['From ' . date('M j, Y', strtotime($from)), $self(['from' => ''])];
if ($to !== '') $tags[] = ['To ' . date('M j, Y', strtotime($to)), $self(['to' => ''])];

$d7 = date('Y-m-d', strtotime('-6 days'));
$d30 = date('Y-m-d', strtotime('-29 days'));
$ranges = [
    ['Today', $today, $today],
    ['Last 7 days', $d7, $today],
    ['Last 30 days', $d30, $today],
    ['All time', '', ''],
];

function alog_ago(string $ts): string {
    $d = time() - strtotime($ts);
    if ($d < 60) return 'Just now';
    if ($d < 3600) return (int)floor($d / 60) . ' min ago';
    if ($d < 86400) return (int)floor($d / 3600) . ' hr ago';
    if ($d < 604800) { $n = (int)floor($d / 86400); return $n . ' day' . ($n === 1 ? '' : 's') . ' ago'; }
    return '';
}
function alog_kind(string $action): array {
    $map = [
        ['/log ?out|sign(ed)? out/i', 'bi-box-arrow-right', 'mute'],
        ['/log(ged)? ?in|sign(ed)? in/i', 'bi-box-arrow-in-right', 'info'],
        ['/delet|remov|clear|purg/i', 'bi-trash3', 'bad'],
        ['/cancel|reject|fail|denied|lock/i', 'bi-x-circle', 'bad'],
        ['/creat|add|regist|import|record|scan/i', 'bi-plus-circle', 'ok'],
        ['/updat|edit|chang|modif|status|reset/i', 'bi-pencil-square', 'warn'],
        ['/export|download|print/i', 'bi-download', 'info'],
    ];
    foreach ($map as $m) { if (preg_match($m[0], $action)) return [$m[1], $m[2]]; }
    return ['bi-activity', 'mute'];
}

$showFrom = $total ? $off + 1 : 0;
$showTo = $total ? min($total, $off + count($list)) : 0;
$page_title = 'Activity Logs';
require_once __DIR__ . '/../../src/header.php';
?>
<style>
.alog { width: 100%; min-width: 0; --alog-navy: #0B1F3A; --alog-orange: #F5821F; --alog-line: #e4e8ee; --alog-soft: #f6f8fb; --alog-muted: #6b7686; --alog-radius: 16px; --alog-shadow: 0 1px 2px rgba(11, 31, 58, .04), 0 8px 24px rgba(11, 31, 58, .06); }
.alog-bar { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: .75rem; margin-bottom: 1rem; }
.alog-h { margin: 0; font-size: 1.25rem; font-weight: 800; color: var(--alog-navy); }
.alog-lead { margin: .15rem 0 0; font-size: .86rem; color: var(--alog-muted); }
.alog-card { background: #fff; border: 1px solid var(--alog-line); border-radius: var(--alog-radius); box-shadow: var(--alog-shadow); margin-bottom: 1rem; }
.alog-stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 170px), 1fr)); gap: .75rem; margin-bottom: 1rem; }
.alog-stat { display: flex; align-items: center; gap: .85rem; padding: .9rem 1.1rem; background: #fff; border: 1px solid var(--alog-line); border-radius: var(--alog-radius); box-shadow: var(--alog-shadow); }
.alog-stat > i { display: inline-flex; align-items: center; justify-content: center; width: 40px; height: 40px; border-radius: 12px; background: rgba(245, 130, 31, .12); color: var(--alog-orange); font-size: 1.1rem; flex: none; }
.alog-stat strong { display: block; font-size: 1.4rem; line-height: 1.1; color: var(--alog-navy); font-variant-numeric: tabular-nums; }
.alog-stat span { font-size: .76rem; color: var(--alog-muted); }
.alog-filter { padding: 1rem 1.25rem; }
.alog-filter-top { display: flex; align-items: center; gap: .6rem; }
.alog-search { position: relative; flex: 1; min-width: 0; }
.alog-search > .bi { position: absolute; left: 1rem; top: 50%; transform: translateY(-50%); color: var(--alog-orange); pointer-events: none; }
.alog-search .form-control { height: 46px; padding-left: 2.6rem; border: 2px solid var(--alog-line); border-radius: 12px; background: var(--alog-soft); font-size: 1rem; }
.alog-search .form-control:focus { background: #fff; border-color: var(--alog-orange); box-shadow: 0 0 0 .22rem rgba(245, 130, 31, .18); }
.alog-apply, .alog-toggle { height: 46px; border-radius: 12px; white-space: nowrap; }
.alog-toggle { position: relative; }
.alog-count { display: inline-flex; align-items: center; justify-content: center; min-width: 20px; height: 20px; margin-left: .4rem; padding: 0 .35rem; border-radius: 999px; background: var(--alog-orange); color: #fff; font-size: .7rem; font-weight: 700; }
.alog-adv { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: .75rem; padding-top: 1rem; }
.alog-label { display: block; margin-bottom: .3rem; font-size: .72rem; font-weight: 700; color: var(--alog-muted); }
.alog-adv .form-control, .alog-adv .form-select { border-color: #dfe4ec; border-radius: 10px; }
.alog-adv .form-control:focus, .alog-adv .form-select:focus { border-color: var(--alog-orange); box-shadow: 0 0 0 .2rem rgba(245, 130, 31, .15); }
.alog-quick { display: flex; flex-wrap: wrap; align-items: center; gap: .4rem; padding-top: .9rem; }
.alog-quick-label { margin-right: .25rem; font-size: .76rem; font-weight: 600; color: var(--alog-muted); }
.alog-chip { display: inline-flex; align-items: center; padding: .3rem .8rem; border: 1px solid var(--alog-line); border-radius: 999px; background: #fff; color: var(--alog-navy); font-size: .78rem; font-weight: 600; text-decoration: none; transition: border-color .15s ease, background-color .15s ease; }
.alog-chip:hover { border-color: var(--alog-orange); color: var(--alog-navy); }
.alog-chip.is-on { border-color: var(--alog-orange); background: #fff4ec; color: #b4580c; }
.alog-applied { display: flex; flex-wrap: wrap; align-items: center; gap: .4rem; margin-top: .9rem; padding-top: .9rem; border-top: 1px solid var(--alog-line); }
.alog-tag { display: inline-flex; align-items: center; gap: .35rem; max-width: 100%; padding: .25rem .35rem .25rem .7rem; border-radius: 999px; background: #eef1f6; color: var(--alog-navy); font-size: .78rem; font-weight: 600; text-decoration: none; }
.alog-tag span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.alog-tag i { display: inline-flex; align-items: center; justify-content: center; width: 20px; height: 20px; border-radius: 50%; font-size: .65rem; color: var(--alog-muted); flex: none; }
.alog-tag:hover i { background: #dde3ec; color: var(--alog-navy); }
.alog-reset { margin-left: auto; font-size: .8rem; font-weight: 600; color: var(--alog-muted); text-decoration: none; }
.alog-reset:hover { color: var(--alog-orange); }
.alog-listbar { display: flex; flex-wrap: wrap; align-items: center; gap: .6rem; padding: 1rem 1.25rem; border-bottom: 1px solid var(--alog-line); }
.alog-listbar > i { display: inline-flex; align-items: center; justify-content: center; width: 40px; height: 40px; border-radius: 12px; background: rgba(245, 130, 31, .12); color: var(--alog-orange); font-size: 1.1rem; flex: none; }
.alog-listbar strong { display: block; font-size: .98rem; line-height: 1.2; color: var(--alog-navy); }
.alog-listbar small { display: block; margin-top: 2px; font-size: .78rem; color: var(--alog-muted); }
.alog-grid { display: grid; grid-template-columns: 150px minmax(0, 1.1fr) minmax(0, 1.3fr) 120px minmax(0, 2.4fr) 120px; grid-template-areas: "time user act mod desc ip"; align-items: center; gap: 1rem; padding: .85rem 1.25rem; }
.alog-thead { background: var(--alog-soft); border-bottom: 1px solid var(--alog-line); font-size: .7rem; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: var(--alog-muted); }
.alog-row { border-bottom: 1px solid #eef1f5; transition: background-color .12s ease; }
.alog-row:last-child { border-bottom: 0; }
.alog-row:hover { background: #fbfcfe; }
.alog-c-time { grid-area: time; }
.alog-c-user { grid-area: user; }
.alog-c-act { grid-area: act; }
.alog-c-mod { grid-area: mod; }
.alog-c-desc { grid-area: desc; }
.alog-c-ip { grid-area: ip; }
.alog-time { display: block; line-height: 1.25; }
.alog-time strong { display: block; font-size: .84rem; color: var(--alog-navy); }
.alog-time span { display: block; font-size: .74rem; color: var(--alog-muted); }
.alog-user { display: flex; align-items: center; gap: .65rem; min-width: 0; }
.alog-avatar { display: inline-flex; align-items: center; justify-content: center; width: 36px; height: 36px; border-radius: 50%; background: var(--alog-navy); color: var(--alog-orange); font-size: .82rem; font-weight: 700; flex: none; }
.alog-avatar.is-sys { background: #e9edf3; color: var(--alog-muted); }
.alog-user-name { font-size: .86rem; font-weight: 700; line-height: 1.2; color: var(--alog-navy); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.alog-user-role { font-size: .73rem; color: var(--alog-muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.alog-user > div { min-width: 0; }
.alog-act { display: flex; align-items: center; gap: .6rem; min-width: 0; }
.alog-ico { display: inline-flex; align-items: center; justify-content: center; width: 32px; height: 32px; border-radius: 10px; font-size: .95rem; flex: none; }
.alog-tone-ok { background: rgba(34, 181, 115, .14); color: #167a49; }
.alog-tone-bad { background: rgba(220, 53, 69, .12); color: #c62839; }
.alog-tone-warn { background: rgba(255, 193, 7, .22); color: #8a6500; }
.alog-tone-info { background: rgba(13, 110, 253, .1); color: #1d4f91; }
.alog-tone-mute { background: #eceef3; color: #5b6b84; }
.alog-act-text { font-size: .86rem; font-weight: 700; line-height: 1.3; color: var(--alog-navy); overflow-wrap: anywhere; }
.alog-mod { display: inline-block; max-width: 100%; padding: .22rem .65rem; border-radius: 8px; font-size: .74rem; font-weight: 700; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; vertical-align: middle; }
.alog-m0 { background: #e8eef8; color: #1d4f91; }
.alog-m1 { background: #e6f6ee; color: #146c43; }
.alog-m2 { background: #f0eafb; color: #5b3aa0; }
.alog-m3 { background: #fff4e0; color: #9a5b00; }
.alog-m4 { background: #e1f5f5; color: #0f6b6b; }
.alog-m5 { background: #fdeaee; color: #a3263f; }
.alog-desc { display: -webkit-box; -webkit-box-orient: vertical; -webkit-line-clamp: 2; overflow: hidden; font-size: .84rem; line-height: 1.45; color: #4a5568; overflow-wrap: anywhere; }
.alog-desc.is-none { color: #a0aab8; }
.alog-desc.can-expand { cursor: pointer; }
.alog-desc.can-expand:hover { color: var(--alog-navy); }
.alog-desc.is-open { display: block; -webkit-line-clamp: unset; }
.alog-ip { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: .76rem; color: var(--alog-muted); overflow-wrap: anywhere; }
.alog-empty { display: flex; flex-direction: column; align-items: center; gap: .4rem; padding: 3rem 1rem; text-align: center; color: var(--alog-muted); font-size: .86rem; }
.alog-empty > .bi { font-size: 2.2rem; color: #c8d0dc; }
.alog-empty strong { color: var(--alog-navy); font-size: .95rem; }
.alog-foot { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .75rem; padding: .85rem 1.25rem; border-top: 1px solid var(--alog-line); }
.alog-foot .pagination { margin: 0; flex-wrap: wrap; }
.alog-foot-info { font-size: .8rem; color: var(--alog-muted); }
@media (max-width: 1199.98px) {
  .alog-grid { grid-template-columns: 140px minmax(0, 1fr) minmax(0, 1.2fr) 110px minmax(0, 1.8fr) 100px; gap: .75rem; }
}
@media (max-width: 991.98px) {
  .alog-thead { display: none; }
  .alog-adv { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .alog-grid { grid-template-columns: minmax(0, 1fr) auto; grid-template-areas: "act mod" "desc desc" "user time" "user ip"; gap: .5rem 1rem; padding: 1rem; }
  .alog-c-mod { justify-self: end; align-self: start; }
  .alog-c-time, .alog-c-ip { justify-self: end; text-align: right; }
  .alog-c-desc { padding-left: calc(32px + .6rem); }
  .alog-c-user { padding-top: .35rem; margin-top: .15rem; border-top: 1px dashed var(--alog-line); }
  .alog-c-time { padding-top: .35rem; margin-top: .15rem; border-top: 1px dashed var(--alog-line); }
}
@media (max-width: 575.98px) {
  .alog-h { font-size: 1.1rem; }
  .alog-filter { padding: .9rem 1rem; }
  .alog-adv .alog-wide { grid-column: 1 / -1; }
  .alog-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .alog-stats .alog-stat:first-child { grid-column: 1 / -1; }
  .alog-stat { padding: .75rem .9rem; gap: .65rem; }
  .alog-listbar { padding: .9rem 1rem; }
  .alog-foot { justify-content: center; text-align: center; }
  .alog-reset { margin-left: 0; width: 100%; }
}
@media (prefers-reduced-motion: reduce) {
  .alog-row, .alog-chip { transition: none; }
}
</style>

<div class="alog">

  <div class="alog-bar">
    <div>
      <h2 class="alog-h">Activity Logs</h2>
      <p class="alog-lead">A record of who did what, and when, across the system.</p>
    </div>
    <?= tool_link($self(['export' => 'csv']), 'Export CSV', 'bi-download', 'Downloads every entry that matches the current filters') ?>
  </div>

  <div class="alog-stats">
    <div class="alog-stat"><i class="bi bi-journal-text"></i><div><strong><?= number_format($total) ?></strong><span><?= $hasFilters ? 'Matching entries' : 'Total entries' ?></span></div></div>
    <div class="alog-stat"><i class="bi bi-lightning-charge"></i><div><strong><?= number_format($todayCount) ?></strong><span>Actions today</span></div></div>
    <div class="alog-stat"><i class="bi bi-people"></i><div><strong><?= number_format($todayUsers) ?></strong><span>Active users today</span></div></div>
  </div>

  <form id="alogForm" method="get" class="alog-card alog-filter" role="search" aria-label="Filter activity logs">
    <div class="alog-filter-top">
      <div class="alog-search">
        <i class="bi bi-search"></i>
        <input type="search" name="q" class="form-control" placeholder="Search actions or descriptions" value="<?= e($q) ?>" aria-label="Search actions or descriptions" enterkeyhint="search" autocomplete="off">
      </div>
      <button type="button" class="btn btn-light border alog-toggle d-lg-none" data-bs-toggle="collapse" data-bs-target="#alogAdv" aria-expanded="<?= $advCount ? 'true' : 'false' ?>" aria-controls="alogAdv"><i class="bi bi-sliders"></i><span class="d-none d-sm-inline"> Filters</span><?php if ($advCount): ?><span class="alog-count"><?= $advCount ?></span><?php endif; ?></button>
      <button class="btn btn-orange alog-apply" aria-label="Apply filters"><i class="bi bi-search"></i><span class="d-none d-sm-inline"> Search</span></button>
    </div>

    <div class="collapse d-lg-block<?= $advCount ? ' show' : '' ?>" id="alogAdv">
      <div class="alog-adv">
        <div class="alog-wide">
          <label class="alog-label" for="alogModule">Module</label>
          <select id="alogModule" name="module" class="form-select">
            <option value="">All modules</option>
            <?php foreach ($modules as $m): ?><option value="<?= e($m['module']) ?>" <?= $module === $m['module'] ? 'selected' : '' ?>><?= e($m['module']) ?></option><?php endforeach; ?>
          </select>
        </div>
        <div class="alog-wide">
          <label class="alog-label" for="alogUser">User</label>
          <input type="text" id="alogUser" name="user" class="form-control" placeholder="Username" value="<?= e($uq) ?>" autocomplete="off" autocapitalize="off" spellcheck="false">
        </div>
        <div>
          <label class="alog-label" for="alogFrom">From</label>
          <input type="date" id="alogFrom" name="from" class="form-control" value="<?= e($from) ?>">
        </div>
        <div>
          <label class="alog-label" for="alogTo">To</label>
          <input type="date" id="alogTo" name="to" class="form-control" value="<?= e($to) ?>">
        </div>
      </div>
      <div class="alog-quick">
        <span class="alog-quick-label">Quick range</span>
        <?php foreach ($ranges as $r): $on = $from === $r[1] && $to === $r[2]; ?>
        <a class="alog-chip<?= $on ? ' is-on' : '' ?>" href="<?= $self(['from' => $r[1], 'to' => $r[2]]) ?>"<?= $on ? ' aria-current="true"' : '' ?>><?= e($r[0]) ?></a>
        <?php endforeach; ?>
      </div>
    </div>

    <?php if ($tags): ?>
    <div class="alog-applied">
      <?php foreach ($tags as $tg): ?>
      <a class="alog-tag" href="<?= $tg[1] ?>" title="Remove this filter"><span><?= e($tg[0]) ?></span><i class="bi bi-x-lg" aria-hidden="true"></i><span class="visually-hidden">Remove filter</span></a>
      <?php endforeach; ?>
      <a class="alog-reset" href="<?= u('audit/logs.php') ?>"><i class="bi bi-arrow-counterclockwise"></i> Clear all</a>
    </div>
    <?php endif; ?>
  </form>

  <div class="alog-card">
    <div class="alog-listbar">
      <i class="bi bi-journal-text"></i>
      <div>
        <strong>Activity</strong>
        <small><?= $total ? 'Showing ' . number_format($showFrom) . '&ndash;' . number_format($showTo) . ' of ' . number_format($total) . ' newest first' : 'Nothing to show' ?></small>
      </div>
    </div>

    <?php if (!$list): ?>
    <div class="alog-empty">
      <i class="bi bi-journal-x"></i>
      <strong><?= $hasFilters ? 'No entries match your filters' : 'No activity recorded yet' ?></strong>
      <span><?= $hasFilters ? 'Try a different keyword, widen the date range, or clear the filters.' : 'Actions taken in the system will show up here.' ?></span>
      <?php if ($hasFilters): ?><a class="btn btn-sm btn-outline-navy mt-2" href="<?= u('audit/logs.php') ?>"><i class="bi bi-arrow-counterclockwise"></i> Clear filters</a><?php endif; ?>
    </div>
    <?php else: ?>
    <div class="alog-grid alog-thead" aria-hidden="true">
      <span class="alog-c-time">When</span><span class="alog-c-user">User</span><span class="alog-c-act">Action</span><span class="alog-c-mod">Module</span><span class="alog-c-desc">Details</span><span class="alog-c-ip">IP address</span>
    </div>
    <div id="alogList" role="list">
      <?php foreach ($list as $l):
        $name = (string)($l['username'] ?? '');
        [$icon, $tone] = alog_kind((string)$l['action']);
        $ts = strtotime($l['created_at']);
        $ago = alog_ago($l['created_at']);
        $mi = abs(crc32((string)$l['module'])) % 6;
        $desc = trim((string)($l['description'] ?? ''));
      ?>
      <article class="alog-grid alog-row" role="listitem">
        <time class="alog-time alog-c-time" datetime="<?= e(date('c', $ts)) ?>" title="<?= e(date('l, F j, Y g:i:s A', $ts)) ?>"><strong><?= date('M j, Y', $ts) ?></strong><span><?= date('g:i A', $ts) . ($ago !== '' ? ' &middot; ' . e($ago) : '') ?></span></time>
        <div class="alog-user alog-c-user">
          <?php if ($name !== ''): ?><span class="alog-avatar"><?= e(mb_strtoupper(mb_substr($name, 0, 1))) ?></span>
          <?php else: ?><span class="alog-avatar is-sys"><i class="bi bi-gear"></i></span><?php endif; ?>
          <div><div class="alog-user-name"><?= e($name !== '' ? $name : 'System') ?></div><div class="alog-user-role"><?= e($l['role'] ?: 'No role') ?></div></div>
        </div>
        <div class="alog-act alog-c-act"><span class="alog-ico alog-tone-<?= $tone ?>"><i class="bi <?= $icon ?>"></i></span><span class="alog-act-text"><?= e($l['action']) ?></span></div>
        <div class="alog-c-mod"><span class="alog-mod alog-m<?= $mi ?>" title="<?= e($l['module']) ?>"><?= e($l['module']) ?></span></div>
        <div class="alog-desc alog-c-desc<?= $desc === '' ? ' is-none' : '' ?>"><?= e($desc !== '' ? $desc : 'No details recorded') ?></div>
        <div class="alog-ip alog-c-ip"><?= e($l['ip_address'] ?: '—') ?></div>
      </article>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <div class="alog-foot">
      <span class="alog-foot-info">Page <?= page_num() ?> of <?= max(1, (int)ceil($total / $per)) ?></span>
      <?= pagination($total, $per, page_num(), array_filter(['q' => $q, 'module' => $module, 'user' => $uq, 'from' => $from, 'to' => $to])) ?>
    </div>
  </div>

</div>

<script>
(function () {
  var form = document.getElementById('alogForm');
  if (!form) return;
  var mod = form.querySelector('select[name=module]');

  function clean() {
    [].forEach.call(form.elements, function (el) { if (el.name && !el.value) el.disabled = true; });
  }
  form.addEventListener('submit', clean);
  if (mod) mod.addEventListener('change', function () { clean(); form.submit(); });
  window.addEventListener('pageshow', function () {
    [].forEach.call(form.elements, function (el) { el.disabled = false; });
  });

  var list = document.getElementById('alogList');
  if (!list) return;
  var descs = [].slice.call(list.querySelectorAll('.alog-desc'));

  function measure() {
    descs.forEach(function (d) {
      if (d.classList.contains('is-open')) return;
      var can = d.scrollHeight > d.clientHeight + 1;
      d.classList.toggle('can-expand', can);
      if (can) { d.setAttribute('role', 'button'); d.setAttribute('tabindex', '0'); d.setAttribute('aria-expanded', 'false'); d.title = 'Show full details'; }
      else { d.removeAttribute('role'); d.removeAttribute('tabindex'); d.removeAttribute('aria-expanded'); d.removeAttribute('title'); }
    });
  }
  function toggle(d) {
    var open = d.classList.toggle('is-open');
    d.setAttribute('aria-expanded', open ? 'true' : 'false');
    d.title = open ? 'Show less' : 'Show full details';
  }
  list.addEventListener('click', function (e) {
    var d = e.target.closest('.alog-desc.can-expand');
    if (d) toggle(d);
  });
  list.addEventListener('keydown', function (e) {
    if (e.key !== 'Enter' && e.key !== ' ') return;
    var d = e.target.closest('.alog-desc.can-expand');
    if (d) { e.preventDefault(); toggle(d); }
  });

  var t = null;
  window.addEventListener('resize', function () { clearTimeout(t); t = setTimeout(measure, 150); });
  measure();
})();
</script>
<?php require_once __DIR__ . '/../../src/footer.php'; ?>