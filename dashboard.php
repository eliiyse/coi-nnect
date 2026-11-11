<?php
require_once __DIR__ . '/includes/auth.php';
require_permission('dashboard.view');

$page_title = 'Dashboard';
$isStudent  = ($_SESSION['role'] === 'student');
$isOfficer  = ($_SESSION['role'] === 'attendance_officer');
$userName   = trim((string)($_SESSION['full_name'] ?? $_SESSION['name'] ?? $_SESSION['username'] ?? ''));

$dxFont = "'Inter','Segoe UI',system-ui,-apple-system,sans-serif";
$dxGrid = 'rgba(11,31,58,.06)';
$dxTick = '#6b7a90';
$dxBase = ['responsive' => true, 'maintainAspectRatio' => false, 'color' => $dxTick, 'font' => ['family' => $dxFont, 'size' => 12]];

function dx_head($icon, $title, $href = null, $linkText = 'View all', $sub = null) {
    $h  = '<div class="dx-card-head"><span class="dx-ico dx-ico-sm tone-orange"><i class="bi ' . $icon . '"></i></span>';
    $h .= '<div class="dx-card-heading"><h3 class="dx-card-title">' . e($title) . '</h3>' . ($sub ? '<div class="dx-card-sub">' . e($sub) . '</div>' : '') . '</div>';
    if ($href) $h .= '<a class="dx-card-link" href="' . u($href) . '">' . e($linkText) . ' <i class="bi bi-arrow-right"></i></a>';
    return $h . '</div>';
}

function dx_empty($icon, $text) {
    return '<div class="dx-empty"><i class="bi ' . $icon . '"></i><span>' . e($text) . '</span></div>';
}

if ($isStudent) {
    $sid = (int)$_SESSION['student_id'];
    $myStats = [
        'registered' => (int)scalar("SELECT COUNT(*) FROM event_registrations r JOIN events e ON e.id=r.event_id WHERE r.student_id=? AND r.status='Registered' AND e.event_date >= CURDATE()", [$sid]),
        'attended'   => (int)scalar("SELECT COUNT(*) FROM attendance WHERE student_id=? AND status IN ('Present','Late')", [$sid]),
        'total'      => (int)scalar('SELECT COUNT(*) FROM attendance WHERE student_id=?', [$sid]),
        'upcoming'   => (int)scalar("SELECT COUNT(*) FROM events WHERE status IN ('Upcoming','Ongoing') AND event_date >= CURDATE()"),
    ];
    $attPct = $myStats['total'] > 0 ? (int)round($myStats['attended'] / $myStats['total'] * 100) : 0;
    $feeCur = row('SELECT * FROM org_fee_payments WHERE student_id=? AND academic_year=? AND semester=?', [$sid, current_ay(), current_semester()]);
    $feeAmt = (float)setting('org_fee_amount', '200');
    $upcoming = rows("SELECT * FROM events WHERE status IN ('Upcoming','Ongoing') AND event_date >= CURDATE() ORDER BY event_date LIMIT 4");
    $recent   = rows('SELECT a.*, e.event_name FROM attendance a JOIN events e ON e.id=a.event_id WHERE a.student_id=? ORDER BY a.attendance_date DESC, a.id DESC LIMIT 6', [$sid]);
    $transparency = setting('transparency_enabled') === '1' && can('finance.transparency');
    $funds = $transparency ? finance_totals() : null;
} else {
    $stats = [];
    if (can('students.view'))   $stats['Active Students']     = [(int)scalar("SELECT COUNT(*) FROM students WHERE status='Active'"), 'students/index.php', 'bi-people', 'navy', 'Currently enrolled members'];
    if (can('attendance.view')) {
        $stats['Total Events']         = [(int)scalar('SELECT COUNT(*) FROM events'), 'attendance/events.php', 'bi-calendar-event', 'orange', 'All organized events'];
        $stats['Attendance Records']   = [(int)scalar('SELECT COUNT(*) FROM attendance'), 'attendance/history.php', 'bi-clipboard-check', 'blue', 'Across all events'];
    }
    if (can('compliance.view')) $stats['Documents Generated'] = [(int)scalar('SELECT COUNT(*) FROM generated_documents'), 'compliance/generated.php', 'bi-file-earmark-text', 'navy', 'Letters and certificates'];
    if (can('finance.view')) {
        $all = finance_totals();
        $mon = finance_totals(date('Y-m-01'), date('Y-m-d'));
        $stats['Verified Transactions'] = [(int)scalar("SELECT COUNT(*) FROM financial_transactions WHERE status='Verified'"), 'finance/reports.php?view=verified', 'bi-patch-check', 'green', 'Approved by the auditor'];
        $awaiting = (int)scalar("SELECT COUNT(*) FROM financial_transactions WHERE status='Submitted'");
        $stats['Awaiting Verification'] = [$awaiting, 'finance/verification.php', 'bi-hourglass-split', $awaiting > 0 ? 'red' : 'green', $awaiting > 0 ? 'Needs review' : 'All caught up'];
    }

    $hasEvChart = false;
    if (can('attendance.view')) {
        $ev = rows('SELECT e.event_name, COUNT(a.id) total FROM events e LEFT JOIN attendance a ON a.event_id=e.id
                    GROUP BY e.id ORDER BY e.event_date DESC LIMIT 8');
        $hasEvChart = !empty($ev);
        $evLabels = array_map(function ($r) {
            $n = $r['event_name'];
            return mb_strlen($n) > 22 ? mb_substr($n, 0, 20) . '…' : $n;
        }, $ev);
        if ($hasEvChart) add_chart('chEventAtt', ['type'=>'bar',
            'data'=>['labels'=>$evLabels,'datasets'=>[['label'=>'Attendance','data'=>array_map('intval',array_column($ev,'total')),'backgroundColor'=>'#F28C28','hoverBackgroundColor'=>'#e07b1a','borderRadius'=>6,'borderSkipped'=>false,'maxBarThickness'=>26]]],
            'options'=>$dxBase + [
                'indexAxis'=>'y',
                'plugins'=>[
                    'legend'=>['display'=>false],
                    'tooltip'=>[
                        'callbacks'=>[
                            'title'=>function() { return ''; },
                            'label'=>function($ctx) { return ' ' . $ctx['raw'] . ' attendee(s)'; },
                        ],
                    ],
                ],
                'scales'=>[
                    'x'=>['beginAtZero'=>true,'ticks'=>['precision'=>0,'color'=>$dxTick],'grid'=>['color'=>$dxGrid],'border'=>['display'=>false]],
                    'y'=>['grid'=>['display'=>false],'border'=>['display'=>false],'ticks'=>['font'=>['size'=>11],'autoSkip'=>false,'color'=>'#33415c']],
                ],
            ]]);

        $labels = month_labels(6); $vals = array_fill_keys($labels, 0);
        foreach (rows("SELECT DATE_FORMAT(attendance_date,'%Y-%m') m, COUNT(*) c FROM attendance WHERE attendance_date >= ? GROUP BY m", [date('Y-m-01', strtotime('-5 months'))]) as $r)
            $vals[$r['m']] = (int)$r['c'];
        $dispLabels = array_map(function ($m) { return date('M Y', strtotime($m . '-01')); }, $labels);
        add_chart('chMonAtt', ['type'=>'line',
            'data'=>['labels'=>$dispLabels,'datasets'=>[['label'=>'Records','data'=>array_values($vals),'borderColor'=>'#0B1F3A','borderWidth'=>2.5,'backgroundColor'=>'rgba(242,140,40,.14)','fill'=>true,'tension'=>.4,'pointRadius'=>4,'pointHoverRadius'=>6,'pointBackgroundColor'=>'#fff','pointBorderColor'=>'#F28C28','pointBorderWidth'=>2]]],
            'options'=>$dxBase + [
                'plugins'=>['legend'=>['display'=>false]],
                'scales'=>[
                    'y'=>['beginAtZero'=>true,'ticks'=>['precision'=>0,'color'=>$dxTick],'grid'=>['color'=>$dxGrid],'border'=>['display'=>false]],
                    'x'=>['grid'=>['display'=>false],'border'=>['display'=>false],'ticks'=>['color'=>$dxTick]],
                ],
            ]]);
    }
    $hasCatChart = false;
    if (can('finance.view')) {
        $labels = month_labels(6); $inc = array_fill_keys($labels,0); $exp = array_fill_keys($labels,0);
        foreach (rows("SELECT DATE_FORMAT(transaction_date,'%Y-%m') m,
                              SUM(IF(transaction_type='Income',amount,0)) i,
                              SUM(IF(transaction_type='Expense',amount,0)) x
                       FROM financial_transactions WHERE status='Verified' AND transaction_date >= ? GROUP BY m",
                       [date('Y-m-01', strtotime('-5 months'))]) as $r) {
            $inc[$r['m']] = (float)$r['i']; $exp[$r['m']] = (float)$r['x'];
        }
        $finLabels = array_map(function ($m) { return date('M Y', strtotime($m . '-01')); }, $labels);
        add_chart('chFinMon', ['type'=>'bar',
            'data'=>['labels'=>$finLabels,'datasets'=>[
                ['label'=>'Income','data'=>array_values($inc),'backgroundColor'=>'#0B1F3A','borderRadius'=>6,'borderSkipped'=>false,'maxBarThickness'=>22],
                ['label'=>'Expenses','data'=>array_values($exp),'backgroundColor'=>'#F28C28','borderRadius'=>6,'borderSkipped'=>false,'maxBarThickness'=>22]]],
            'options'=>$dxBase + [
                'plugins'=>['legend'=>['position'=>'top','align'=>'end','labels'=>['usePointStyle'=>true,'pointStyle'=>'circle','boxWidth'=>8,'padding'=>16]]],
                'scales'=>[
                    'y'=>['beginAtZero'=>true,'ticks'=>['color'=>$dxTick],'grid'=>['color'=>$dxGrid],'border'=>['display'=>false]],
                    'x'=>['grid'=>['display'=>false],'border'=>['display'=>false],'ticks'=>['color'=>$dxTick]],
                ],
            ]]);
        $cats = rows("SELECT c.name, SUM(t.amount) total FROM financial_transactions t
                      JOIN financial_categories c ON c.id=t.category_id
                      WHERE t.status='Verified' AND t.transaction_type='Expense' GROUP BY c.id ORDER BY total DESC");
        $hasCatChart = !empty($cats);
        if ($hasCatChart) add_chart('chExpCat', ['type'=>'doughnut',
            'data'=>['labels'=>array_column($cats,'name'),'datasets'=>[['data'=>array_map('floatval',array_column($cats,'total')),
                'backgroundColor'=>['#0B1F3A','#F28C28','#1d3a63','#f0a35c','#5b6b84','#8b6d4f','#33415c','#c47b22'],
                'borderColor'=>'#fff','borderWidth'=>2,'hoverOffset'=>6]]],
            'options'=>$dxBase + ['cutout'=>'66%','plugins'=>['legend'=>['position'=>'bottom','labels'=>['usePointStyle'=>true,'pointStyle'=>'circle','boxWidth'=>8,'padding'=>14]]]]]);
    }
    $recentLogs   = can('audit.view') ? rows('SELECT a.*, u.username FROM activity_logs a LEFT JOIN users u ON u.id=a.user_id ORDER BY a.created_at DESC LIMIT 8') : [];
    $upcomingEvts = (can('events.manage') || can('events.register'))
        ? rows("SELECT * FROM events WHERE status IN ('Upcoming','Ongoing') AND event_date >= CURDATE() ORDER BY event_date LIMIT 5") : [];
    $officerEvents = $isOfficer
        ? rows("SELECT * FROM events WHERE status IN ('Upcoming','Ongoing') AND event_date >= CURDATE() ORDER BY event_date LIMIT 6") : [];
    $officerGrants = $isOfficer
        ? rows("SELECT e.event_name, e.event_date, e.venue, o.reg_access, o.att_access
                FROM officer_event_access o JOIN events e ON e.id = o.event_id
                WHERE o.user_id = ? AND (o.reg_access = 1 OR o.att_access = 1) ORDER BY e.event_date", [(int)$_SESSION['user_id']]) : [];

    $pendingItems = [];
    if (can('finance.verify')) {
        $pend = (int)scalar("SELECT COUNT(*) FROM financial_transactions WHERE status='Submitted'");
        if ($pend) $pendingItems[] = ['bi-patch-check', $pend, 'Transactions awaiting verification', 'finance/verification.php'];
    }
    if (can('system.manage')) {
        $exempt = (int)scalar("SELECT COUNT(*) FROM org_fee_payments WHERE status='Exemption Pending'");
        if ($exempt) $pendingItems[] = ['bi-patch-question', $exempt, 'Exemption requests to review', 'finance/fees.php'];
        $corrections = (int)scalar("SELECT COUNT(*) FROM attendance_corrections WHERE status='Pending'");
        if ($corrections) $pendingItems[] = ['bi-pencil-square', $corrections, 'Attendance corrections to approve', 'system/corrections.php'];
        $templates = (int)scalar("SELECT COUNT(*) FROM template_versions WHERE approval_status='Pending'");
        if ($templates) $pendingItems[] = ['bi-file-earmark-text', $templates, 'Template versions pending approval', 'compliance/templates.php?tab=versions'];
    }
    if (can('events.manage')) {
        $ongoing = (int)scalar("SELECT COUNT(*) FROM events WHERE status='Ongoing'");
        if ($ongoing) $pendingItems[] = ['bi-broadcast', $ongoing, 'Event(s) currently live', 'attendance/scan.php'];
    }
}
require_once __DIR__ . '/includes/header.php';
$semBanner = trim((string)setting('semester_banner'));
?>
<style>
.dx { --dx-navy:#0B1F3A; --dx-orange:#F28C28; --dx-ink:#0e1a2e; --dx-muted:#6b7a90; --dx-line:rgba(11,31,58,.08); --dx-radius:14px; color:var(--dx-ink); }
.dx .tone-navy   { --t:#0B1F3A; --tb:rgba(11,31,58,.08); }
.dx .tone-orange { --t:#d9731a; --tb:rgba(242,140,40,.14); }
.dx .tone-green  { --t:#198754; --tb:rgba(25,135,84,.12); }
.dx .tone-red    { --t:#dc3545; --tb:rgba(220,53,69,.10); }
.dx .tone-blue   { --t:#0d6efd; --tb:rgba(13,110,253,.10); }

.dx-ico { width:42px; height:42px; min-width:42px; border-radius:12px; display:inline-flex; align-items:center; justify-content:center; background:var(--tb); color:var(--t); font-size:1.15rem; }
.dx-ico-sm { width:30px; height:30px; min-width:30px; border-radius:9px; font-size:.9rem; }

.dx-welcome { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:.75rem 1.5rem; margin-bottom:1.25rem; }
.dx-welcome h2 { font-size:1.35rem; font-weight:800; letter-spacing:-.02em; margin:0; }
.dx-welcome p { margin:.15rem 0 0; font-size:.84rem; color:var(--dx-muted); }
.dx-chips { display:flex; flex-wrap:wrap; gap:.5rem; }
.dx-chip { display:inline-flex; align-items:center; gap:.4rem; background:#fff; border:1px solid var(--dx-line); border-radius:999px; padding:.35rem .8rem; font-size:.74rem; font-weight:600; color:var(--dx-ink); }
.dx-chip i { color:var(--dx-orange); }

.dx-section { display:flex; align-items:center; gap:.55rem; margin:1.6rem 0 .8rem; font-size:.74rem; font-weight:800; letter-spacing:.1em; text-transform:uppercase; color:var(--dx-muted); }
.dx-section i { color:var(--dx-orange); font-size:.95rem; }
.dx-section::after { content:''; flex:1; height:1px; background:var(--dx-line); }
.dx-section.first { margin-top:0; }

.dx-card { background:#fff; border:1px solid var(--dx-line); border-radius:var(--dx-radius); box-shadow:0 1px 2px rgba(11,31,58,.04); overflow:hidden; height:100%; display:flex; flex-direction:column; }
.dx-card-head { display:flex; align-items:center; gap:.65rem; padding:.8rem 1.1rem; border-bottom:1px solid var(--dx-line); }
.dx-card-heading { min-width:0; }
.dx-card-title { margin:0; font-size:.9rem; font-weight:700; color:var(--dx-ink); line-height:1.25; }
.dx-card-sub { font-size:.7rem; color:var(--dx-muted); margin-top:.1rem; }
.dx-card-link { margin-left:auto; font-size:.74rem; font-weight:600; color:var(--dx-orange); text-decoration:none; white-space:nowrap; }
.dx-card-link:hover { color:#d9731a; }
.dx-card-body { padding:1rem 1.1rem; flex:1; }
.dx-chart { position:relative; height:280px; }

.dx-kpis { display:grid; grid-template-columns:repeat(auto-fit,minmax(210px,1fr)); gap:.9rem; }
.dx-kpi { display:flex; flex-direction:column; gap:.6rem; background:#fff; border:1px solid var(--dx-line); border-radius:var(--dx-radius); padding:1rem 1.1rem .9rem; text-decoration:none; color:inherit; box-shadow:0 1px 2px rgba(11,31,58,.04); transition:transform .15s ease, box-shadow .15s ease, border-color .15s ease; }
a.dx-kpi:hover { transform:translateY(-2px); box-shadow:0 8px 20px rgba(11,31,58,.09); border-color:rgba(242,140,40,.35); color:inherit; }
.dx-kpi-top { display:flex; align-items:center; justify-content:space-between; gap:.6rem; }
.dx-kpi-label { font-size:.7rem; font-weight:700; letter-spacing:.07em; text-transform:uppercase; color:var(--dx-muted); }
.dx-kpi .dx-ico { width:34px; height:34px; min-width:34px; border-radius:10px; font-size:1rem; }
.dx-kpi-value { font-size:2rem; font-weight:800; letter-spacing:-.03em; line-height:1; }
.dx-kpi-foot { display:flex; align-items:center; justify-content:space-between; gap:.5rem; padding-top:.6rem; border-top:1px solid var(--dx-line); font-size:.73rem; color:var(--dx-muted); }
.dx-kpi-foot i { color:var(--t,var(--dx-orange)); font-size:.8rem; }
.dx-bar { height:5px; border-radius:999px; background:var(--dx-line); overflow:hidden; flex:1; }
.dx-bar > span { display:block; height:100%; border-radius:inherit; background:linear-gradient(90deg,var(--dx-orange),#f5a94f); }

.dx-hero { position:relative; overflow:hidden; border-radius:18px; background:linear-gradient(135deg,#0b1f3a 0%,#16294a 60%,#1d3a63 100%); color:#fff; padding:1.5rem 1.7rem; display:grid; grid-template-columns:1.1fr 1.9fr; gap:1.5rem; align-items:center; box-shadow:0 10px 30px rgba(11,31,58,.18); }
.dx-hero::before { content:''; position:absolute; right:-70px; top:-90px; width:260px; height:260px; border-radius:50%; background:radial-gradient(circle,rgba(242,140,40,.28),transparent 70%); pointer-events:none; }
.dx-hero > * { position:relative; }
.dx-hero-label { font-size:.68rem; font-weight:700; letter-spacing:.14em; text-transform:uppercase; color:rgba(255,255,255,.55); }
.dx-hero-value { font-size:clamp(1.9rem,3.2vw,2.6rem); font-weight:800; letter-spacing:-.03em; line-height:1.1; margin:.35rem 0 .7rem; }
.dx-hero-value.neg { color:#ff9aa5; }
.dx-hero-btn { display:inline-flex; align-items:center; gap:.4rem; font-size:.76rem; font-weight:700; color:#0b1f3a; background:var(--dx-orange); border-radius:9px; padding:.45rem .9rem; text-decoration:none; transition:background .15s; }
.dx-hero-btn:hover { background:#f5a94f; color:#0b1f3a; }
.dx-hero-stats { display:grid; grid-template-columns:repeat(3,1fr); gap:.8rem; }
.dx-hero-stat { display:block; background:rgba(255,255,255,.07); border:1px solid rgba(255,255,255,.1); border-radius:13px; padding:.85rem 1rem; text-decoration:none; color:#fff; transition:background .15s; }
.dx-hero-stat:hover { background:rgba(255,255,255,.12); color:#fff; }
.dx-hero-stat small { display:flex; align-items:center; gap:.4rem; font-size:.64rem; font-weight:700; letter-spacing:.08em; text-transform:uppercase; color:rgba(255,255,255,.55); }
.dx-hero-stat strong { display:block; margin-top:.3rem; font-size:1.1rem; font-weight:800; letter-spacing:-.01em; }
.dx-hero-stat em { display:block; margin-top:.15rem; font-size:.68rem; font-style:normal; color:rgba(255,255,255,.5); }
.dx-up { color:#7ed9a0; } .dx-down { color:#f5b36e; }

.dx-attn { display:grid; grid-template-columns:repeat(auto-fill,minmax(270px,1fr)); gap:.8rem; }
.dx-attn-item { display:flex; align-items:center; gap:.85rem; background:#fff; border:1px solid var(--dx-line); border-left:3px solid var(--dx-orange); border-radius:12px; padding:.8rem 1rem; text-decoration:none; color:inherit; transition:transform .15s, box-shadow .15s; }
.dx-attn-item:hover { transform:translateY(-2px); box-shadow:0 8px 20px rgba(11,31,58,.09); color:inherit; }
.dx-attn-count { font-size:1.5rem; font-weight:800; line-height:1; letter-spacing:-.02em; }
.dx-attn-label { font-size:.76rem; color:var(--dx-muted); margin-top:.25rem; }
.dx-attn-cta { margin-left:auto; display:inline-flex; align-items:center; gap:.3rem; font-size:.72rem; font-weight:700; color:var(--dx-orange); white-space:nowrap; }

.dx-banner { display:flex; align-items:center; gap:.8rem; background:rgba(13,110,253,.06); border:1px solid rgba(13,110,253,.18); border-radius:12px; padding:.7rem 1rem; margin-bottom:1.1rem; font-size:.84rem; }
.dx-banner > i { color:#0d6efd; font-size:1.15rem; }
.dx-banner.warn { background:rgba(242,140,40,.08); border-color:rgba(242,140,40,.28); }
.dx-banner.warn > i { color:#d9731a; }
.dx-banner .dx-banner-sub { font-size:.74rem; color:var(--dx-muted); }
.dx-banner .btn-link { font-size:.74rem; color:var(--dx-muted); text-decoration:none; }

.dx-list { list-style:none; margin:0; padding:0; }
.dx-row { display:flex; align-items:center; gap:.85rem; padding:.75rem 1.1rem; border-bottom:1px solid var(--dx-line); text-decoration:none; color:inherit; transition:background .12s; }
.dx-row:last-child { border-bottom:0; }
a.dx-row:hover { background:rgba(242,140,40,.05); color:inherit; }
.dx-row-main { min-width:0; flex:1; line-height:1.3; }
.dx-row-title { font-size:.84rem; font-weight:700; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
.dx-row-sub { font-size:.72rem; color:var(--dx-muted); margin-top:.1rem; }
.dx-date { width:46px; min-width:46px; text-align:center; border-radius:11px; background:rgba(242,140,40,.12); padding:.3rem 0; line-height:1.1; }
.dx-date span { display:block; font-size:.6rem; font-weight:800; letter-spacing:.08em; text-transform:uppercase; color:#d9731a; }
.dx-date strong { display:block; font-size:1.1rem; font-weight:800; color:var(--dx-ink); }

.dx-timeline { list-style:none; margin:0; padding:.4rem 1.1rem; }
.dx-tl-item { position:relative; display:flex; gap:.85rem; padding:.7rem 0; }
.dx-tl-item::before { content:''; position:absolute; left:4px; top:1.35rem; bottom:-.7rem; width:2px; background:var(--dx-line); }
.dx-tl-item:last-child::before { display:none; }
.dx-tl-dot { width:10px; height:10px; min-width:10px; border-radius:50%; background:var(--dx-orange); box-shadow:0 0 0 3px rgba(242,140,40,.18); margin-top:.3rem; position:relative; }
.dx-tl-title { font-size:.8rem; font-weight:700; }
.dx-tl-mod { display:inline-block; margin-left:.35rem; font-size:.62rem; font-weight:700; letter-spacing:.05em; text-transform:uppercase; color:var(--dx-muted); background:rgba(11,31,58,.06); border-radius:6px; padding:.1rem .45rem; vertical-align:middle; }
.dx-tl-sub { font-size:.72rem; color:var(--dx-muted); margin-top:.1rem; }

.dx-table { width:100%; border-collapse:collapse; }
.dx-table th { font-size:.64rem; font-weight:700; letter-spacing:.07em; text-transform:uppercase; color:var(--dx-muted); padding:.65rem 1.1rem; background:rgba(11,31,58,.025); border-bottom:1px solid var(--dx-line); text-align:left; }
.dx-table td { font-size:.8rem; padding:.7rem 1.1rem; border-bottom:1px solid var(--dx-line); vertical-align:middle; }
.dx-table tr:last-child td { border-bottom:0; }
.dx-table td.fw { font-weight:600; }
.dx-table td.mut { color:var(--dx-muted); font-size:.76rem; white-space:nowrap; }

.dx-events { display:grid; grid-template-columns:repeat(auto-fill,minmax(210px,1fr)); gap:.9rem; }
.dx-event { background:#fff; border:1px solid var(--dx-line); border-radius:var(--dx-radius); overflow:hidden; display:flex; flex-direction:column; box-shadow:0 1px 2px rgba(11,31,58,.04); transition:transform .15s, box-shadow .15s; }
.dx-event:hover { transform:translateY(-2px); box-shadow:0 8px 20px rgba(11,31,58,.09); }
.dx-event-link { text-decoration:none; color:inherit; display:block; flex:1; }
.dx-event-cover { position:relative; height:104px; background:linear-gradient(135deg,#0b1f3a,#1d3a63); background-size:cover; background-position:center; display:flex; align-items:center; justify-content:center; }
.dx-event-initial { font-size:2rem; font-weight:800; color:rgba(255,255,255,.35); }
.dx-event-badge { position:absolute; top:.55rem; right:.55rem; }
.dx-event-body { padding:.8rem .95rem .6rem; }
.dx-event-date { font-size:.66rem; font-weight:800; letter-spacing:.07em; text-transform:uppercase; color:#d9731a; }
.dx-event-title { font-size:.88rem; font-weight:700; line-height:1.25; margin:.2rem 0 .3rem; display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; overflow:hidden; }
.dx-event-meta { font-size:.72rem; color:var(--dx-muted); }
.dx-event-meta i { margin-right:.25rem; }
.dx-event-foot { padding:.4rem .95rem .85rem; }

.dx-empty { display:flex; flex-direction:column; align-items:center; justify-content:center; gap:.4rem; padding:1.8rem 1rem; text-align:center; color:var(--dx-muted); font-size:.82rem; }
.dx-empty i { font-size:1.6rem; opacity:.55; }

.dx-btn { display:inline-flex; align-items:center; justify-content:center; gap:.4rem; border-radius:9px; font-size:.78rem; font-weight:700; padding:.5rem .9rem; text-decoration:none; border:1px solid transparent; transition:background .15s, color .15s, border-color .15s; }
.dx-btn-primary { background:var(--dx-orange); color:#0b1f3a; }
.dx-btn-primary:hover { background:#f5a94f; color:#0b1f3a; }
.dx-btn-outline { background:#fff; color:var(--dx-navy); border-color:rgba(11,31,58,.2); }
.dx-btn-outline:hover { background:var(--dx-navy); color:#fff; }
.dx-badge-soft { display:inline-block; font-size:.66rem; font-weight:700; border-radius:999px; padding:.2rem .6rem; }
.dx-badge-soft.green { background:rgba(25,135,84,.12); color:#198754; }
.dx-badge-soft.blue { background:rgba(13,110,253,.1); color:#0d6efd; }

@media (max-width: 991.98px) { .dx-hero { grid-template-columns:1fr; } }
@media (max-width: 575.98px) { .dx-hero-stats { grid-template-columns:1fr; } .dx-hero { padding:1.2rem; } .dx-kpis { grid-template-columns:repeat(2,1fr); } .dx-kpi-value { font-size:1.6rem; } }
</style>

<div class="dx">

<div class="dx-welcome">
  <div>
    <h2>Welcome back<?= $userName !== '' ? ', ' . e($userName) : '' ?></h2>
    <p><?= $isStudent ? 'Here is a summary of your events and attendance.' : 'Here is what is happening across the organization today.' ?></p>
  </div>
  <div class="dx-chips">
    <span class="dx-chip"><i class="bi bi-calendar3"></i><?= date('l, F j, Y') ?></span>
    <span class="dx-chip"><i class="bi bi-mortarboard"></i><?= e(current_semester()) ?> &middot; A.Y. <?= e(current_ay()) ?></span>
  </div>
</div>

<?php if ($semBanner !== ''): ?>
<div class="dx-banner">
  <i class="bi bi-megaphone"></i>
  <div class="flex-fill"><?= e($semBanner) ?></div>
  <?php if (can('system.manage')): ?>
  <form method="post" action="<?= u('system/rollover.php') ?>" class="ms-auto">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="dismiss_banner">
    <button class="btn btn-link btn-sm p-0">Dismiss</button>
  </form>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($isStudent): ?>

<?php if ($feeCur && $feeCur['status'] === 'Pending'): ?>
<div class="dx-banner warn">
  <i class="bi bi-cash-coin"></i>
  <div>
    <strong><?= money($feeAmt) ?> organization fee pending</strong>
    <div class="dx-banner-sub">For <?= e(current_semester()) ?>. Please settle it with the Treasurer or Finance Officer.</div>
  </div>
</div>
<?php endif; ?>

<div class="dx-kpis mb-4">
  <div class="dx-kpi tone-orange">
    <div class="dx-kpi-top"><span class="dx-kpi-label">My Registrations</span><span class="dx-ico"><i class="bi bi-bookmark-check"></i></span></div>
    <div class="dx-kpi-value"><?= number_format($myStats['registered']) ?></div>
    <div class="dx-kpi-foot"><span>Upcoming events you joined</span></div>
  </div>
  <div class="dx-kpi tone-green">
    <div class="dx-kpi-top"><span class="dx-kpi-label">Events Attended</span><span class="dx-ico"><i class="bi bi-clipboard-check"></i></span></div>
    <div class="dx-kpi-value"><?= number_format($myStats['attended']) ?></div>
    <div class="dx-kpi-foot"><span>Present or late, of <?= number_format($myStats['total']) ?> recorded</span></div>
  </div>
  <div class="dx-kpi tone-blue">
    <div class="dx-kpi-top"><span class="dx-kpi-label">Upcoming Events</span><span class="dx-ico"><i class="bi bi-calendar-event"></i></span></div>
    <div class="dx-kpi-value"><?= number_format($myStats['upcoming']) ?></div>
    <div class="dx-kpi-foot"><span>Open for the organization</span></div>
  </div>
  <div class="dx-kpi tone-navy">
    <div class="dx-kpi-top"><span class="dx-kpi-label">Attendance Rate</span><span class="dx-ico"><i class="bi bi-percent"></i></span></div>
    <div class="dx-kpi-value"><?= rate($myStats['attended'], $myStats['total']) ?></div>
    <div class="dx-kpi-foot"><div class="dx-bar"><span style="width:<?= $attPct ?>%"></span></div></div>
  </div>
</div>

<?php if (!empty($transparency)): ?>
<div class="dx-card mb-4" style="height:auto;">
  <div class="dx-card-body d-flex flex-wrap align-items-center gap-3">
    <span class="dx-ico tone-orange"><i class="bi bi-bank"></i></span>
    <div class="min-w-0">
      <div class="fw-bold" style="font-size:.92rem;">Organization Funds</div>
      <div style="font-size:.78rem;color:var(--dx-muted);">Income <strong><?= money($funds['income']) ?></strong> &middot; Expenses <strong><?= money($funds['expense']) ?></strong> &middot; Net <strong><?= money($funds['net']) ?></strong></div>
    </div>
    <a class="dx-btn dx-btn-primary ms-auto" href="<?= u('finance/our_finances.php') ?>">View Reports <i class="bi bi-arrow-right"></i></a>
  </div>
</div>
<?php endif; ?>

<div class="row g-3 mb-4">
  <div class="col-lg-7">
    <div class="dx-section first"><i class="bi bi-calendar-event"></i> Upcoming Events</div>
    <?php if (!$upcoming): ?>
    <div class="dx-card" style="height:auto;"><?= dx_empty('bi-calendar-x', 'No upcoming events right now.') ?></div>
    <?php else: ?>
    <div class="dx-events">
      <?php foreach ($upcoming as $ev): ?>
      <div class="dx-event">
        <a class="dx-event-link" href="<?= u('attendance/browse.php?view=' . $ev['id']) ?>">
          <div class="dx-event-cover"<?= $ev['event_image'] ? ' style="background-image:url(' . e(u('assets/uploads/events/' . $ev['event_image'])) . ')"' : '' ?>>
            <?= !$ev['event_image'] ? '<span class="dx-event-initial">' . e(mb_strtoupper(mb_substr($ev['event_name'], 0, 1))) . '</span>' : '' ?>
            <span class="dx-event-badge"><?= badge($ev['status']) ?></span>
          </div>
          <div class="dx-event-body">
            <div class="dx-event-date"><?= date('D, M j', strtotime($ev['event_date'])) ?></div>
            <div class="dx-event-title"><?= e($ev['event_name']) ?></div>
            <div class="dx-event-meta"><i class="bi bi-geo-alt"></i><?= e($ev['venue'] ?: 'TBA') ?></div>
          </div>
        </a>
        <div class="dx-event-foot">
          <a class="dx-btn dx-btn-primary w-100" href="<?= u('attendance/register.php') ?>">Register</a>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
    <div class="mt-3 d-grid">
      <a class="dx-btn dx-btn-outline" href="<?= u('attendance/browse.php') ?>"><i class="bi bi-grid"></i> Browse All Events</a>
    </div>
    <?php endif; ?>
  </div>
  <div class="col-lg-5">
    <div class="dx-section first"><i class="bi bi-clock-history"></i> My Recent Attendance</div>
    <div class="dx-card">
      <?php if (!$recent): ?>
        <?= dx_empty('bi-clipboard-x', 'No attendance records yet.') ?>
      <?php else: ?>
      <div class="table-responsive"><table class="dx-table">
        <thead><tr><th>Event</th><th>Date</th><th>Status</th></tr></thead>
        <tbody>
        <?php foreach ($recent as $a): ?>
          <tr><td class="fw"><?= e($a['event_name']) ?></td><td class="mut"><?= d_fmt($a['attendance_date']) ?></td><td><?= badge($a['status']) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php endif; ?>
    </div>
  </div>
</div>

<?php else: ?>

<?php if (!empty($pendingItems)): ?>
<div class="dx-section first"><i class="bi bi-exclamation-circle"></i> Needs Your Attention</div>
<div class="dx-attn">
  <?php foreach ($pendingItems as [$icon, $count, $label, $link]): ?>
  <a class="dx-attn-item" href="<?= u($link) ?>">
    <span class="dx-ico tone-orange"><i class="bi <?= e($icon) ?>"></i></span>
    <div>
      <div class="dx-attn-count"><?= number_format($count) ?></div>
      <div class="dx-attn-label"><?= e($label) ?></div>
    </div>
    <span class="dx-attn-cta">Review <i class="bi bi-arrow-right"></i></span>
  </a>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<?php if (can('finance.view')): ?>
<div class="dx-section<?= empty($pendingItems) ? ' first' : '' ?>"><i class="bi bi-wallet2"></i> Finances</div>
<div class="dx-hero mb-3">
  <div>
    <div class="dx-hero-label">Net Balance</div>
    <div class="dx-hero-value<?= (float)$all['net'] < 0 ? ' neg' : '' ?>"><?= money($all['net']) ?></div>
    <a class="dx-hero-btn" href="<?= u('finance/index.php') ?>">Open Finance <i class="bi bi-arrow-right"></i></a>
  </div>
  <div class="dx-hero-stats">
    <a class="dx-hero-stat" href="<?= u('finance/reports.php?view=income') ?>">
      <small><i class="bi bi-arrow-down-left-circle dx-up"></i> Total Income</small>
      <strong class="dx-up"><?= money($all['income']) ?></strong>
      <em>All verified income</em>
    </a>
    <a class="dx-hero-stat" href="<?= u('finance/reports.php?view=expense') ?>">
      <small><i class="bi bi-arrow-up-right-circle dx-down"></i> Total Expenses</small>
      <strong class="dx-down"><?= money($all['expense']) ?></strong>
      <em>All verified expenses</em>
    </a>
    <a class="dx-hero-stat" href="<?= u('finance/reports.php?view=monthly') ?>">
      <small><i class="bi bi-calendar3"></i> Net This Month</small>
      <strong><?= money($mon['net']) ?></strong>
      <em><?= date('F Y') ?></em>
    </a>
  </div>
</div>
<?php endif; ?>

<?php if (!empty($stats)): ?>
<div class="dx-section<?= (empty($pendingItems) && !can('finance.view')) ? ' first' : '' ?>"><i class="bi bi-speedometer2"></i> Overview</div>
<div class="dx-kpis mb-4">
  <?php foreach ($stats as $label => $stat): ?>
  <a class="dx-kpi tone-<?= e($stat[3]) ?>" href="<?= u($stat[1]) ?>">
    <div class="dx-kpi-top"><span class="dx-kpi-label"><?= e($label) ?></span><span class="dx-ico"><i class="bi <?= e($stat[2]) ?>"></i></span></div>
    <div class="dx-kpi-value"><?= number_format((float)$stat[0]) ?></div>
    <div class="dx-kpi-foot"><span><?= e($stat[4]) ?></span><i class="bi bi-arrow-right"></i></div>
  </a>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<?php if (!empty($GLOBALS['_charts'])): ?>
<div class="dx-section"><i class="bi bi-bar-chart"></i> Trends</div>
<div class="row g-3 mb-4">
  <?php if (can('attendance.view')): ?>
  <div class="col-lg-7">
    <div class="dx-card">
      <?= dx_head('bi-calendar-event', 'Attendance per Event', 'attendance/history.php', 'View all', 'Latest 8 events') ?>
      <div class="dx-card-body">
        <?php if ($hasEvChart): ?><div class="dx-chart"><canvas id="chEventAtt"></canvas></div>
        <?php else: ?><?= dx_empty('bi-bar-chart', 'No event attendance recorded yet.') ?><?php endif; ?>
      </div>
    </div>
  </div>
  <div class="col-lg-5">
    <div class="dx-card">
      <?= dx_head('bi-graph-up', 'Monthly Attendance', null, 'View all', 'Last 6 months') ?>
      <div class="dx-card-body"><div class="dx-chart"><canvas id="chMonAtt"></canvas></div></div>
    </div>
  </div>
  <?php endif; ?>
  <?php if (can('finance.view')): ?>
  <div class="col-lg-7">
    <div class="dx-card">
      <?= dx_head('bi-arrow-left-right', 'Income vs Expenses', 'finance/reports.php?view=monthly', 'Reports', 'Verified transactions, last 6 months') ?>
      <div class="dx-card-body"><div class="dx-chart"><canvas id="chFinMon"></canvas></div></div>
    </div>
  </div>
  <div class="col-lg-5">
    <div class="dx-card">
      <?= dx_head('bi-pie-chart', 'Expenses by Category', 'finance/reports.php?view=expense', 'Details', 'Share of verified expenses') ?>
      <div class="dx-card-body">
        <?php if ($hasCatChart): ?><div class="dx-chart"><canvas id="chExpCat"></canvas></div>
        <?php else: ?><?= dx_empty('bi-pie-chart', 'No verified expenses yet.') ?><?php endif; ?>
      </div>
    </div>
  </div>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php $showUpc = can('events.manage'); $showLogs = !empty($recentLogs); ?>
<?php if ($showUpc || $showLogs): ?>
<div class="row g-3 mb-4">
  <?php if ($showUpc): ?>
  <div class="col-lg-5">
    <div class="dx-card">
      <?= dx_head('bi-calendar-event', 'Upcoming Events', 'attendance/events.php', 'View all', 'Next scheduled activities') ?>
      <?php if (empty($upcomingEvts)): ?>
        <?= dx_empty('bi-calendar-x', 'No upcoming events scheduled.') ?>
      <?php else: ?>
      <div class="dx-list">
        <?php foreach ($upcomingEvts as $ev): ?>
        <a class="dx-row" href="<?= u('attendance/events.php') ?>">
          <div class="dx-date"><span><?= date('M', strtotime($ev['event_date'])) ?></span><strong><?= date('j', strtotime($ev['event_date'])) ?></strong></div>
          <div class="dx-row-main">
            <div class="dx-row-title"><?= e($ev['event_name']) ?></div>
            <div class="dx-row-sub"><?= e($ev['venue'] ?: 'TBA') ?> &middot; <?= t_fmt($ev['start_time']) ?></div>
          </div>
          <?= badge($ev['status']) ?>
        </a>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div>
  </div>
  <?php endif; ?>
  <?php if ($showLogs): ?>
  <div class="<?= $showUpc ? 'col-lg-7' : 'col-12' ?>">
    <div class="dx-card">
      <?= dx_head('bi-journal-text', 'Recent Activity', null, 'View all', 'Latest actions in the system') ?>
      <ul class="dx-timeline">
        <?php foreach ($recentLogs as $l): ?>
        <li class="dx-tl-item">
          <span class="dx-tl-dot"></span>
          <div class="min-w-0">
            <div class="dx-tl-title"><?= e($l['action']) ?><span class="dx-tl-mod"><?= e($l['module']) ?></span></div>
            <div class="dx-tl-sub"><?= e($l['description'] ?: $l['username']) ?> &middot; <?= dt_fmt($l['created_at']) ?></div>
          </div>
        </li>
        <?php endforeach; ?>
      </ul>
    </div>
  </div>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($isOfficer): ?>
<div class="dx-section"><i class="bi bi-shield-lock"></i> My Event Access</div>
<div class="row g-3 mb-4">
  <div class="col-lg-7">
    <div class="dx-card">
      <?= dx_head('bi-calendar-event', 'Upcoming Events') ?>
      <?php if (!$officerEvents): ?>
        <?= dx_empty('bi-calendar-x', 'No upcoming events.') ?>
      <?php else: ?>
      <div class="dx-list">
        <?php foreach ($officerEvents as $ev): ?>
        <div class="dx-row">
          <div class="dx-date"><span><?= date('M', strtotime($ev['event_date'])) ?></span><strong><?= date('j', strtotime($ev['event_date'])) ?></strong></div>
          <div class="dx-row-main">
            <div class="dx-row-title"><?= e($ev['event_name']) ?></div>
            <div class="dx-row-sub"><?= e($ev['venue'] ?: 'TBA') ?> &middot; <?= t_fmt($ev['start_time']) ?></div>
          </div>
          <?= badge($ev['status']) ?>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div>
  </div>
  <div class="col-lg-5">
    <div class="dx-card">
      <?= dx_head('bi-key', 'Assigned Access') ?>
      <?php if (!$officerGrants): ?>
        <?= dx_empty('bi-info-circle', 'No event access assigned yet.') ?>
      <?php else: ?>
      <div class="dx-list">
        <?php foreach ($officerGrants as $g): ?>
        <div class="dx-row">
          <div class="dx-row-main">
            <div class="dx-row-title"><?= e($g['event_name']) ?></div>
            <div class="dx-row-sub"><?= d_fmt($g['event_date']) ?></div>
          </div>
          <?php if ((int)$g['reg_access']): ?><span class="dx-badge-soft green">Register</span><?php endif; ?>
          <?php if ((int)$g['att_access']): ?><span class="dx-badge-soft blue">Record</span><?php endif; ?>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div>
  </div>
</div>
<?php endif; ?>
<?php endif; ?>

</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>