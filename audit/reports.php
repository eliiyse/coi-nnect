<?php
require_once __DIR__ . '/../includes/auth.php';
require_permission('reports.audit');

$isDate = function ($v) { return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) !== false; };
$from = $isDate($_GET['from'] ?? '') ? $_GET['from'] : '';
$to   = $isDate($_GET['to'] ?? '')   ? $_GET['to']   : '';
if ($from && $to && $from > $to) { [$from, $to] = [$to, $from]; }

$w = []; $p = [];
if ($from) { $w[] = 'v.created_at >= ?'; $p[] = $from . ' 00:00:00'; }
if ($to)   { $w[] = 'v.created_at <= ?'; $p[] = $to . ' 23:59:59'; }
$where = $w ? 'WHERE ' . implode(' AND ', $w) : '';

if (($_GET['export'] ?? '') === 'csv') {
    $data = array_map(fn($r) => [$r['created_at'], $r['reference_number'], $r['action'], $r['actor'], $r['status'], $r['remarks']],
        rows("SELECT v.created_at, t.reference_number, v.action, u.username actor, t.status, v.remarks
              FROM financial_verifications v JOIN financial_transactions t ON t.id=v.transaction_id
              LEFT JOIN users u ON u.id=v.user_id $where ORDER BY v.created_at DESC", $p));
    export_csv('audit_report.csv', ['Date','Transaction','Action','User','Status','Remarks'], $data);
}

$limit = 200;
$history = rows("SELECT v.created_at, v.action, v.remarks, t.reference_number, t.description, t.amount, t.status, u.username actor
                 FROM financial_verifications v JOIN financial_transactions t ON t.id=v.transaction_id
                 LEFT JOIN users u ON u.id=v.user_id $where ORDER BY v.created_at DESC LIMIT $limit", $p);

$txnAmounts = []; $actors = [];
foreach ($history as $h) {
    $txnAmounts[$h['reference_number']] = (float)$h['amount'];
    if (!empty($h['actor'])) $actors[$h['actor']] = true;
}
$txnTotal = array_sum($txnAmounts);
$txnCount = count($txnAmounts);
$summary = [
    ['Total Amount Reviewed', money($txnTotal), 'bi-cash-stack', 'primary', $txnCount ? 'Average ' . money($txnTotal / $txnCount) . ' per transaction' : 'No transactions in this range'],
    ['Transactions',          $txnCount,        'bi-receipt',    'orange',  'Unique reference numbers'],
    ['Actions Logged',        count($history),  'bi-list-check', 'navy',    'Verification steps recorded'],
    ['Users Involved',        count($actors),   'bi-people',     'blue',    'Reviewers and submitters'],
];

$range = function ($f, $t) { return u('audit/reports.php?' . http_build_query(array_filter(['from' => $f, 'to' => $t]))); };
$presets = [
    'Today'        => [date('Y-m-d'), date('Y-m-d')],
    'Last 7 days'  => [date('Y-m-d', strtotime('-6 days')), date('Y-m-d')],
    'Last 30 days' => [date('Y-m-d', strtotime('-29 days')), date('Y-m-d')],
    'This month'   => [date('Y-m-01'), date('Y-m-d')],
];
$qs = http_build_query(array_filter(['export' => 'csv', 'from' => $from, 'to' => $to]));
$rangeLabel = ($from || $to) ? (($from ? d_fmt($from) : 'Start') . ' – ' . ($to ? d_fmt($to) : 'Present')) : 'All dates';

$page_title = 'Audit Reports';
require_once __DIR__ . '/../includes/header.php';
?>
<style>
.dx { --dx-navy:#0B1F3A; --dx-orange:#F28C28; --dx-ink:#0e1a2e; --dx-muted:#6b7a90; --dx-line:rgba(11,31,58,.08); --dx-radius:14px; color:var(--dx-ink); }
.dx .tone-navy   { --t:#0B1F3A; --tb:rgba(11,31,58,.08); }
.dx .tone-orange { --t:#d9731a; --tb:rgba(242,140,40,.14); }
.dx .tone-green  { --t:#198754; --tb:rgba(25,135,84,.12); }
.dx .tone-blue   { --t:#0d6efd; --tb:rgba(13,110,253,.10); }

.dx-ico { width:34px; height:34px; min-width:34px; border-radius:10px; display:inline-flex; align-items:center; justify-content:center; background:var(--tb); color:var(--t); font-size:1rem; }
.dx-ico-sm { width:30px; height:30px; min-width:30px; border-radius:9px; font-size:.9rem; }

.dx-welcome { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:.75rem 1.5rem; margin-bottom:1.25rem; }
.dx-welcome h2 { font-size:1.35rem; font-weight:800; letter-spacing:-.02em; margin:0; }
.dx-welcome p { margin:.15rem 0 0; font-size:.84rem; color:var(--dx-muted); }
.dx-actions { display:flex; flex-wrap:wrap; gap:.5rem; }

.dx-btn { display:inline-flex; align-items:center; justify-content:center; gap:.4rem; border-radius:9px; font-size:.78rem; font-weight:700; padding:.5rem .95rem; text-decoration:none; border:1px solid transparent; cursor:pointer; transition:background .15s, color .15s, border-color .15s; }
.dx-btn-primary { background:var(--dx-orange); color:#0b1f3a; }
.dx-btn-primary:hover { background:#f5a94f; color:#0b1f3a; }
.dx-btn-navy { background:var(--dx-navy); color:#fff; }
.dx-btn-navy:hover { background:#16294a; color:#fff; }
.dx-btn-outline { background:#fff; color:var(--dx-navy); border-color:rgba(11,31,58,.2); }
.dx-btn-outline:hover { background:var(--dx-navy); color:#fff; }

.dx-card { background:#fff; border:1px solid var(--dx-line); border-radius:var(--dx-radius); box-shadow:0 1px 2px rgba(11,31,58,.04); overflow:hidden; }
.dx-card-head { display:flex; align-items:center; gap:.65rem; padding:.85rem 1.1rem; border-bottom:1px solid var(--dx-line); }
.dx-card-heading { min-width:0; }
.dx-card-title { margin:0; font-size:.92rem; font-weight:700; line-height:1.25; }
.dx-card-sub { font-size:.72rem; color:var(--dx-muted); margin-top:.1rem; }
.dx-card-meta { margin-left:auto; font-size:.74rem; color:var(--dx-muted); white-space:nowrap; }

.dx-filter { display:flex; flex-wrap:wrap; align-items:flex-end; gap:.9rem 1rem; padding:1rem 1.1rem; }
.dx-field label { display:block; font-size:.66rem; font-weight:700; letter-spacing:.07em; text-transform:uppercase; color:var(--dx-muted); margin-bottom:.3rem; }
.dx-field input { border:1px solid rgba(11,31,58,.18); border-radius:9px; padding:.45rem .7rem; font-size:.82rem; color:var(--dx-ink); background:#fff; min-width:150px; }
.dx-field input:focus { outline:none; border-color:var(--dx-orange); box-shadow:0 0 0 3px rgba(242,140,40,.18); }
.dx-presets { display:flex; flex-wrap:wrap; gap:.4rem; margin-left:auto; align-items:center; }
.dx-preset { font-size:.72rem; font-weight:600; color:var(--dx-ink); background:rgba(11,31,58,.05); border-radius:999px; padding:.35rem .8rem; text-decoration:none; transition:background .15s, color .15s; }
.dx-preset:hover { background:rgba(242,140,40,.16); color:#b85f10; }
.dx-preset.clear { background:transparent; color:var(--dx-muted); }

.dx-kpis { display:grid; grid-template-columns:1.7fr 1fr 1fr 1fr; gap:.9rem; margin:1rem 0; align-items:stretch; }
.dx-kpi { display:flex; flex-direction:column; justify-content:space-between; gap:.55rem; background:#fff; border:1px solid var(--dx-line); border-radius:var(--dx-radius); padding:.9rem 1rem .8rem; box-shadow:0 1px 2px rgba(11,31,58,.04); min-width:0; }
.dx-kpi-top { display:flex; align-items:center; justify-content:space-between; gap:.6rem; }
.dx-kpi-label { font-size:.68rem; font-weight:700; letter-spacing:.07em; text-transform:uppercase; color:var(--dx-muted); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
.dx-kpi-value { font-size:1.55rem; font-weight:800; letter-spacing:-.03em; line-height:1.05; }
.dx-kpi-foot { padding-top:.55rem; border-top:1px solid var(--dx-line); font-size:.72rem; color:var(--dx-muted); }
.dx-kpi.is-primary { position:relative; overflow:hidden; background:linear-gradient(135deg,#0b1f3a 0%,#16294a 60%,#1d3a63 100%); border-color:transparent; padding:1.15rem 1.35rem 1rem; box-shadow:0 10px 26px rgba(11,31,58,.18); }
.dx-kpi.is-primary::before { content:''; position:absolute; right:-60px; top:-80px; width:220px; height:220px; border-radius:50%; background:radial-gradient(circle,rgba(242,140,40,.3),transparent 70%); pointer-events:none; }
.dx-kpi.is-primary > * { position:relative; }
.dx-kpi.is-primary .dx-kpi-label { color:rgba(255,255,255,.6); font-size:.72rem; }
.dx-kpi.is-primary .dx-kpi-value { font-size:clamp(1.9rem,3vw,2.5rem); color:#fff; }
.dx-kpi.is-primary .dx-ico { background:rgba(242,140,40,.2); color:#f5a94f; width:38px; height:38px; min-width:38px; }
.dx-kpi.is-primary .dx-kpi-foot { border-top-color:rgba(255,255,255,.14); color:rgba(255,255,255,.65); font-size:.76rem; }

.dx-scroll { max-height:640px; overflow:auto; }
.dx-table { width:100%; border-collapse:separate; border-spacing:0; }
.dx-table th { position:sticky; top:0; z-index:2; font-size:.64rem; font-weight:700; letter-spacing:.07em; text-transform:uppercase; color:var(--dx-muted); padding:.7rem 1rem; background:#f6f8fb; border-bottom:1px solid var(--dx-line); text-align:left; white-space:nowrap; }
.dx-table td { font-size:.8rem; padding:.75rem 1rem; border-bottom:1px solid var(--dx-line); vertical-align:middle; }
.dx-table tbody tr:hover td { background:rgba(242,140,40,.04); }
.dx-table tbody tr:last-child td { border-bottom:0; }
.dx-table .num { text-align:right; font-variant-numeric:tabular-nums; font-weight:700; white-space:nowrap; }
.dx-date { white-space:nowrap; font-size:.76rem; color:var(--dx-muted); }
.dx-ref { font-weight:700; }
.dx-sub { font-size:.72rem; color:var(--dx-muted); margin-top:.1rem; max-width:300px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.dx-user { display:inline-flex; align-items:center; gap:.5rem; }
.dx-avatar { width:26px; height:26px; border-radius:50%; background:rgba(11,31,58,.08); color:var(--dx-navy); font-size:.68rem; font-weight:800; display:inline-flex; align-items:center; justify-content:center; text-transform:uppercase; }
.dx-remarks { max-width:240px; font-size:.76rem; color:var(--dx-muted); overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }

.dx-empty { display:flex; flex-direction:column; align-items:center; gap:.4rem; padding:2.6rem 1rem; text-align:center; color:var(--dx-muted); font-size:.84rem; }
.dx-empty i { font-size:1.9rem; opacity:.5; }
.dx-note { display:flex; align-items:center; gap:.5rem; padding:.65rem 1.1rem; font-size:.74rem; color:#8a5a14; background:rgba(242,140,40,.08); border-top:1px solid rgba(242,140,40,.2); }

.dx-print-head { display:none; }

@media (max-width:991.98px) { .dx-kpis { grid-template-columns:repeat(3,1fr); } .dx-kpi.is-primary { grid-column:1 / -1; } }
@media (max-width:575.98px) { .dx-field input { min-width:0; width:100%; } .dx-field { flex:1 1 140px; } .dx-presets { margin-left:0; } .dx-kpis { grid-template-columns:1fr 1fr; } .dx-kpi .dx-ico { display:none; } }
@media print {
  .no-print { display:none !important; }
  .dx-print-head { display:block; margin-bottom:.8rem; }
  .dx-card, .dx-kpi { box-shadow:none; }
  .dx-scroll { max-height:none; overflow:visible; }
  .dx-table th { position:static; background:#f1f3f6 !important; -webkit-print-color-adjust:exact; print-color-adjust:exact; }
  .dx-note { display:none; }
}
</style>

<div class="dx">

<div class="dx-welcome no-print">
  <div>
    <h2>Audit Reports</h2>
    <p>Review the financial verification trail and export it for your records.</p>
  </div>
  <div class="dx-actions">
    <a class="dx-btn dx-btn-outline" href="<?= u('audit/logs.php?export=csv') ?>"><i class="bi bi-download"></i> Activity Logs CSV</a>
    <a class="dx-btn dx-btn-outline" href="<?= u('audit/reports.php?' . $qs) ?>"><i class="bi bi-filetype-csv"></i> Audit Report CSV</a>
    <button type="button" class="dx-btn dx-btn-navy" onclick="window.print()"><i class="bi bi-printer"></i> Print</button>
  </div>
</div>

<div class="dx-print-head">
  <h2 style="font-size:1.2rem;font-weight:800;margin:0;">Audit Report &mdash; Financial Verification Trail</h2>
  <div style="font-size:.8rem;color:#6b7a90;"><?= e(setting('org_name')) ?> &middot; <?= e($rangeLabel) ?> &middot; Generated <?= date('M j, Y g:i A') ?></div>
</div>

<div class="dx-card no-print">
  <div class="dx-card-head">
    <span class="dx-ico dx-ico-sm tone-orange"><i class="bi bi-funnel"></i></span>
    <div class="dx-card-heading"><h3 class="dx-card-title">Filter by Date</h3><div class="dx-card-sub">Showing: <?= e($rangeLabel) ?></div></div>
  </div>
  <form method="get" class="dx-filter">
    <div class="dx-field"><label for="from">From</label><input type="date" id="from" name="from" value="<?= e($from) ?>" max="<?= date('Y-m-d') ?>"></div>
    <div class="dx-field"><label for="to">To</label><input type="date" id="to" name="to" value="<?= e($to) ?>" max="<?= date('Y-m-d') ?>"></div>
    <button class="dx-btn dx-btn-primary" type="submit"><i class="bi bi-funnel"></i> Apply Filter</button>
    <div class="dx-presets">
      <?php foreach ($presets as $label => [$f, $t]): ?>
        <a class="dx-preset" href="<?= $range($f, $t) ?>"><?= e($label) ?></a>
      <?php endforeach; ?>
      <?php if ($from || $to): ?><a class="dx-preset clear" href="<?= u('audit/reports.php') ?>"><i class="bi bi-x-lg"></i> Clear</a><?php endif; ?>
    </div>
  </form>
</div>

<div class="dx-kpis">
  <?php foreach ($summary as [$label, $value, $icon, $tone, $hint]): ?>
  <div class="dx-kpi <?= $tone === 'primary' ? 'is-primary tone-orange' : 'tone-' . $tone ?>">
    <div class="dx-kpi-top"><span class="dx-kpi-label"><?= e($label) ?></span><span class="dx-ico"><i class="bi <?= $icon ?>"></i></span></div>
    <div class="dx-kpi-value"><?= is_int($value) ? number_format($value) : $value ?></div>
    <div class="dx-kpi-foot"><?= e($hint) ?></div>
  </div>
  <?php endforeach; ?>
</div>

<div class="dx-card">
  <div class="dx-card-head">
    <span class="dx-ico dx-ico-sm tone-orange"><i class="bi bi-shield-check"></i></span>
    <div class="dx-card-heading">
      <h3 class="dx-card-title">Financial Verification Trail</h3>
      <div class="dx-card-sub"><?= e(setting('org_name')) ?> &middot; <?= e($rangeLabel) ?></div>
    </div>
    <span class="dx-card-meta"><?= number_format(count($history)) ?> record<?= count($history) === 1 ? '' : 's' ?></span>
  </div>
  <div class="dx-scroll">
    <table class="dx-table">
      <thead><tr><th>Date</th><th>Transaction</th><th class="num">Amount</th><th>Action</th><th>User</th><th>Status</th><th>Remarks</th></tr></thead>
      <tbody>
      <?php if (!$history): ?>
        <tr><td colspan="7"><div class="dx-empty"><i class="bi bi-clipboard-x"></i><strong>No verification actions found</strong><span><?= ($from || $to) ? 'Try a wider date range or clear the filter.' : 'Actions will appear here once transactions are verified.' ?></span></div></td></tr>
      <?php endif; ?>
      <?php foreach ($history as $h): ?>
        <tr>
          <td class="dx-date"><?= dt_fmt($h['created_at']) ?></td>
          <td><div class="dx-ref"><?= e($h['reference_number']) ?></div><div class="dx-sub" title="<?= e($h['description']) ?>"><?= e($h['description']) ?></div></td>
          <td class="num"><?= money($h['amount']) ?></td>
          <td><?= badge($h['action']) ?></td>
          <td><?php if ($h['actor']): ?><span class="dx-user"><span class="dx-avatar"><?= e(mb_substr($h['actor'], 0, 1)) ?></span><?= e($h['actor']) ?></span><?php else: ?><span class="text-muted">&mdash;</span><?php endif; ?></td>
          <td><?= badge($h['status']) ?></td>
          <td><div class="dx-remarks" title="<?= e($h['remarks']) ?>"><?= e($h['remarks'] ?: '—') ?></div></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php if (count($history) >= $limit): ?>
  <div class="dx-note"><i class="bi bi-info-circle"></i> Showing the latest <?= $limit ?> actions. Narrow the date range or download the CSV to get the full report.</div>
  <?php endif; ?>
</div>

</div>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>