<?php
require_once __DIR__ . '/../src/auth.php';
require_permission('dashboard.view');

$page_title = 'Dashboard';
$isStudent  = ($_SESSION['role'] === 'student');
$isOfficer  = !in_array('*', role_perms(), true) && (in_array('officer.attendance', role_perms(), true) || in_array('officer.eventreg', role_perms(), true));
$userName   = trim((string)($_SESSION['full_name'] ?? $_SESSION['name'] ?? $_SESSION['username'] ?? ''));

$dxFont = "'Inter','Segoe UI',system-ui,-apple-system,sans-serif";
$dxGrid = 'rgba(11,31,58,.06)';
$dxTick = '#6b7a90';
$dxTip = ['backgroundColor' => '#0B1F3A', 'titleColor' => '#ffffff', 'bodyColor' => '#ffffff', 'cornerRadius' => 3, 'padding' => 10, 'displayColors' => false];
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
       $upcoming = rows("SELECT e.*, (SELECT r.status FROM event_registrations r WHERE r.event_id = e.id AND r.student_id = ?) AS myReg
                      FROM events e WHERE e.status IN ('Upcoming','Ongoing') AND e.event_date >= CURDATE()
                      ORDER BY e.event_date LIMIT 4", [$sid]);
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
            'data'=>['labels'=>$evLabels,'datasets'=>[['label'=>'Attendance','data'=>array_map('intval',array_column($ev,'total')),'backgroundColor'=>array_map(fn($i) => $i === 0 ? '#F28C28' : '#0B1F3A', array_keys($ev)),'borderRadius'=>0,'maxBarThickness'=>12]]],
            'options'=>$dxBase + [
                'indexAxis'=>'y',
                'plugins'=>['legend'=>['display'=>false],'tooltip'=>$dxTip],
                'scales'=>[
                    'x'=>['beginAtZero'=>true,'ticks'=>['precision'=>0,'color'=>$dxTick],'grid'=>['color'=>$dxGrid,'borderDash'=>[3,4]],'border'=>['display'=>false]],
                    'y'=>['grid'=>['display'=>false],'border'=>['color'=>'#0B1F3A'],'ticks'=>['font'=>['size'=>11],'autoSkip'=>false,'color'=>'#33415c']],
                ],
            ]]);

        $labels = month_labels(6); $vals = array_fill_keys($labels, 0);
        foreach (rows("SELECT DATE_FORMAT(attendance_date,'%Y-%m') m, COUNT(*) c FROM attendance WHERE attendance_date >= ? GROUP BY m", [date('Y-m-01', strtotime('-5 months'))]) as $r)
            $vals[$r['m']] = (int)$r['c'];
        $dispLabels = array_map(function ($m) { return date('M Y', strtotime($m . '-01')); }, $labels);
        add_chart('chMonAtt', ['type'=>'line',
            'data'=>['labels'=>$dispLabels,'datasets'=>[['label'=>'Records','data'=>array_values($vals),'borderColor'=>'#0B1F3A','borderWidth'=>2,'fill'=>false,'stepped'=>true,'pointStyle'=>'rect','pointRadius'=>5,'pointHoverRadius'=>7,'pointBackgroundColor'=>'#F28C28','pointBorderColor'=>'#0B1F3A','pointBorderWidth'=>1.5]]],
            'options'=>$dxBase + [
                'plugins'=>['legend'=>['display'=>false],'tooltip'=>$dxTip],
                'scales'=>[
                    'y'=>['beginAtZero'=>true,'ticks'=>['precision'=>0,'color'=>$dxTick],'grid'=>['color'=>$dxGrid,'borderDash'=>[3,4]],'border'=>['display'=>false]],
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
                ['label'=>'Income','data'=>array_values($inc),'backgroundColor'=>'#0B1F3A','borderRadius'=>0,'maxBarThickness'=>14],
                ['label'=>'Expenses','data'=>array_values($exp),'backgroundColor'=>'#F28C28','borderRadius'=>0,'maxBarThickness'=>14]]],
            'options'=>$dxBase + [
                'plugins'=>['legend'=>['position'=>'top','align'=>'start','labels'=>['usePointStyle'=>true,'pointStyle'=>'rect','boxWidth'=>9,'boxHeight'=>9,'padding'=>16]],'tooltip'=>$dxTip],
                'scales'=>[
                    'y'=>['beginAtZero'=>true,'ticks'=>['color'=>$dxTick],'grid'=>['color'=>$dxGrid,'borderDash'=>[3,4]],'border'=>['display'=>false]],
                    'x'=>['grid'=>['display'=>false],'border'=>['display'=>false],'ticks'=>['color'=>$dxTick]],
                ],
            ]]);
        $cats = rows("SELECT c.name, SUM(t.amount) total FROM financial_transactions t
                      JOIN financial_categories c ON c.id=t.category_id
                      WHERE t.status='Verified' AND t.transaction_type='Expense' GROUP BY c.id ORDER BY total DESC");
        $hasCatChart = !empty($cats);
        $catRows = [];
        $catTotal = array_sum(array_map('floatval', array_column($cats, 'total')));
        foreach (array_slice($cats, 0, 6) as $c) {
            $catRows[] = [$c['name'], (float)$c['total']];
        }
        if (count($cats) > 6) {
            $catRows[] = ['Other categories', array_sum(array_map('floatval', array_column(array_slice($cats, 6), 'total')))];
        }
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
require_once __DIR__ . '/../src/header.php';
$semBanner = trim((string)setting('semester_banner'));
?>
<style>
.dx { --dx-navy:#0B1F3A; --dx-orange:#F28C28; --dx-ink:#0e1a2e; --dx-muted:#66758b; --dx-line:rgba(11,31,58,.1); --dx-dash:rgba(11,31,58,.26); --dx-display:"Bricolage Grotesque","Libre Franklin",system-ui,sans-serif; color:var(--dx-ink); font-variant-numeric:tabular-nums; }
.dx .tone-navy   { --t:#0B1F3A; }
.dx .tone-orange { --t:#c9650f; }
.dx .tone-green  { --t:#1f7a5a; }
.dx .tone-red    { --t:#c2412d; }
.dx .tone-blue   { --t:#2c5fa8; }

.dx-ico { display:inline-flex; align-items:center; justify-content:center; color:var(--t,var(--dx-orange)); font-size:1rem; line-height:1; }
.dx-ico-sm { font-size:.95rem; }

.dx-welcome { display:flex; flex-wrap:wrap; align-items:flex-end; justify-content:space-between; gap:.6rem 2rem; margin-bottom:1.8rem; padding-bottom:1rem; border-bottom:2px solid var(--dx-navy); }
.dx-welcome h2 { font-family:var(--dx-display); font-size:clamp(1.5rem,2.6vw,2rem); font-weight:700; letter-spacing:-.025em; line-height:1.1; margin:0; }
.dx-welcome p { margin:.3rem 0 0; font-size:.86rem; color:var(--dx-muted); }
.dx-chips { display:flex; flex-wrap:wrap; gap:.3rem 1.4rem; }
.dx-chip { display:inline-flex; align-items:center; gap:.45rem; font-size:.78rem; font-weight:500; color:var(--dx-ink); }
.dx-chip i { color:var(--dx-orange); }

.dx-section { display:flex; align-items:baseline; gap:.8rem; margin:2.1rem 0 .9rem; font-family:var(--dx-display); font-size:1.12rem; font-weight:700; letter-spacing:-.01em; color:var(--dx-navy); }
.dx-section i { display:none; }
.dx-section::after { content:''; flex:1; border-bottom:1px dashed var(--dx-dash); transform:translateY(-.25rem); }
.dx-section.first { margin-top:0; }

.dx-card { background:transparent; border:0; border-radius:0; box-shadow:none; overflow:visible; height:100%; display:flex; flex-direction:column; }
.dx-card-ruled { border-top:2px solid var(--dx-navy); border-bottom:1px dashed var(--dx-dash); }
.dx-card-head { display:flex; align-items:center; gap:.6rem; padding:0 0 .65rem; border-bottom:2px solid var(--dx-navy); }
.dx-card-heading { min-width:0; display:flex; align-items:baseline; flex-wrap:wrap; gap:.1rem .7rem; }
.dx-card-title { margin:0; font-family:var(--dx-display); font-size:1rem; font-weight:700; letter-spacing:-.01em; color:var(--dx-navy); line-height:1.25; }
.dx-card-sub { font-size:.74rem; color:var(--dx-muted); }
.dx-card-link { margin-left:auto; font-size:.76rem; font-weight:600; color:var(--dx-navy); text-decoration:underline; text-decoration-color:var(--dx-orange); text-decoration-thickness:2px; text-underline-offset:4px; white-space:nowrap; }
.dx-card-link i { display:none; }
.dx-card-link:hover { color:#b8570b; }
.dx-card-body { padding:1.1rem 0 .4rem; flex:1; }
.dx-chart { position:relative; height:280px; }

.dx-kpis { display:grid; grid-template-columns:repeat(auto-fit,minmax(200px,1fr)); background:#fff; border-top:2px solid var(--dx-navy); border-left:1px dashed var(--dx-dash); }
.dx-kpi { display:flex; flex-direction:column; gap:.3rem; padding:1.05rem 1.25rem 1rem; border-right:1px dashed var(--dx-dash); border-bottom:1px dashed var(--dx-dash); text-decoration:none; color:inherit; }
a.dx-kpi:hover { background:#fffaf2; color:inherit; }
a.dx-kpi:hover .dx-kpi-label { text-decoration:underline; text-decoration-color:var(--dx-orange); text-decoration-thickness:2px; text-underline-offset:4px; }
.dx-kpi-top { display:flex; flex-direction:row-reverse; justify-content:flex-end; align-items:center; gap:.5rem; }
.dx-kpi-label { font-size:.8rem; font-weight:600; color:var(--dx-ink); }
.dx-kpi .dx-ico { font-size:.95rem; }
.dx-kpi-value { font-family:var(--dx-display); font-size:2.5rem; font-weight:700; letter-spacing:-.035em; line-height:1.05; color:var(--dx-navy); }
.dx-kpi-foot { display:flex; align-items:center; gap:.5rem; font-size:.74rem; color:var(--dx-muted); }
.dx-kpi-foot > i { display:none; }
.dx-bar { height:6px; background:rgba(11,31,58,.09); overflow:hidden; flex:1; }
.dx-bar > span { display:block; height:100%; background:var(--dx-orange); }

.dx-hero { position:relative; border-radius:0; background:var(--dx-navy); color:#fff; padding:1.6rem 1.8rem; display:grid; grid-template-columns:1.1fr 1.9fr; gap:1.5rem; align-items:center; border-bottom:4px solid var(--dx-orange); }
.dx-hero-label { font-size:.8rem; font-weight:500; color:rgba(255,255,255,.62); }
.dx-hero-value { font-family:var(--dx-display); font-size:clamp(2.1rem,3.6vw,3rem); font-weight:700; letter-spacing:-.035em; line-height:1.05; margin:.3rem 0 .9rem; }
.dx-hero-value.neg { color:#ffa59a; }
.dx-hero-btn { display:inline-flex; align-items:center; gap:.4rem; font-size:.78rem; font-weight:700; color:var(--dx-navy); background:var(--dx-orange); border-radius:3px; padding:.5rem .95rem; text-decoration:none; }
.dx-hero-btn:hover { background:#f5a94f; color:var(--dx-navy); }
.dx-hero-btn i { display:none; }
.dx-hero-stats { display:grid; grid-template-columns:repeat(3,1fr); }
.dx-hero-stat { display:block; padding:.2rem 1.1rem; border-left:1px dashed rgba(255,255,255,.3); text-decoration:none; color:#fff; }
.dx-hero-stat:hover { background:rgba(255,255,255,.06); color:#fff; }
.dx-hero-stat small { display:flex; align-items:center; gap:.4rem; font-size:.76rem; font-weight:500; color:rgba(255,255,255,.62); }
.dx-hero-stat strong { display:block; margin-top:.35rem; font-family:var(--dx-display); font-size:1.35rem; font-weight:700; letter-spacing:-.02em; }
.dx-hero-stat em { display:block; margin-top:.15rem; font-size:.72rem; font-style:normal; color:rgba(255,255,255,.5); }
.dx-up { color:#8fe0b0; } .dx-down { color:#f7b878; }

.dx-attn { display:grid; grid-template-columns:repeat(auto-fill,minmax(310px,1fr)); gap:.9rem; }
.dx-attn-item { --stub:88px; display:flex; min-height:88px; background:#fff; color:inherit; text-decoration:none; border-radius:6px;
  -webkit-mask:radial-gradient(circle 9px at var(--stub) 0,#0000 97%,#000) top/100% 51% no-repeat, radial-gradient(circle 9px at var(--stub) 100%,#0000 97%,#000) bottom/100% 51% no-repeat;
  mask:radial-gradient(circle 9px at var(--stub) 0,#0000 97%,#000) top/100% 51% no-repeat, radial-gradient(circle 9px at var(--stub) 100%,#0000 97%,#000) bottom/100% 51% no-repeat; }
.dx-attn-item:hover { color:inherit; }
.dx-attn-stub { width:var(--stub); flex:none; display:flex; flex-direction:column; align-items:center; justify-content:center; gap:.2rem; background:var(--dx-navy); color:#fff; border-right:2px dashed rgba(255,255,255,.32); }
.dx-attn-stub i { color:var(--dx-orange); font-size:.9rem; }
.dx-attn-count { font-family:var(--dx-display); font-size:1.9rem; font-weight:700; line-height:1; letter-spacing:-.03em; }
.dx-attn-item:hover .dx-attn-stub { background:var(--dx-orange); color:var(--dx-navy); }
.dx-attn-item:hover .dx-attn-stub i { color:var(--dx-navy); }
.dx-attn-body { flex:1; min-width:0; display:flex; flex-direction:column; justify-content:center; gap:.35rem; padding:.8rem 1.1rem; }
.dx-attn-label { font-size:.88rem; font-weight:600; line-height:1.3; color:var(--dx-navy); }
.dx-attn-cta { font-size:.76rem; font-weight:600; color:var(--dx-navy); text-decoration:underline; text-decoration-color:var(--dx-orange); text-decoration-thickness:2px; text-underline-offset:4px; align-self:flex-start; }

.dx-banner { display:flex; align-items:center; gap:.8rem; background:#fff; border:1px dashed var(--dx-dash); border-radius:0; padding:.75rem 1rem; margin-bottom:1.3rem; font-size:.84rem; }
.dx-banner > i { color:var(--dx-navy); font-size:1.1rem; }
.dx-banner.warn { border-color:var(--dx-orange); }
.dx-banner.warn > i { color:#c9650f; }
.dx-banner .dx-banner-sub { font-size:.76rem; color:var(--dx-muted); }
.dx-banner .btn-link { font-size:.76rem; color:var(--dx-muted); }

.dx-list { list-style:none; margin:0; padding:0; }
.dx-row { display:flex; align-items:center; gap:.9rem; padding:.8rem 0; border-bottom:1px dashed var(--dx-dash); text-decoration:none; color:inherit; }
.dx-row:last-child { border-bottom:0; }
a.dx-row:hover { color:inherit; }
a.dx-row:hover .dx-row-title { text-decoration:underline; text-decoration-color:var(--dx-orange); text-decoration-thickness:2px; text-underline-offset:4px; }
.dx-row-main { min-width:0; flex:1; line-height:1.3; }
.dx-row-title { font-size:.86rem; font-weight:700; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
.dx-row-sub { font-size:.74rem; color:var(--dx-muted); margin-top:.1rem; }
.dx-date { width:46px; min-width:46px; text-align:center; border-radius:4px; background:#fff; border:1px solid rgba(11,31,58,.2); overflow:hidden; line-height:1.1; }
.dx-date span { display:block; font-size:.66rem; font-weight:700; background:var(--dx-navy); color:#fff; padding:.14rem 0; }
.dx-date strong { display:block; font-family:var(--dx-display); font-size:1.15rem; font-weight:700; color:var(--dx-navy); padding:.18rem 0 .22rem; }

.dx-timeline { list-style:none; margin:0; padding:.3rem 0 0; }
.dx-tl-item { position:relative; display:flex; gap:1rem; padding:.7rem 0 .7rem .2rem; }
.dx-tl-item::before { content:''; position:absolute; left:5px; top:1.45rem; bottom:-.7rem; border-left:1px dashed var(--dx-dash); }
.dx-tl-item:last-child::before { display:none; }
.dx-tl-dot { width:9px; height:9px; min-width:9px; background:var(--dx-navy); transform:rotate(45deg); margin-top:.38rem; position:relative; }
.dx-tl-item:first-child .dx-tl-dot { background:var(--dx-orange); }
.dx-tl-title { font-size:.82rem; font-weight:700; }
.dx-tl-mod { display:inline-block; margin-left:.45rem; font-size:.68rem; font-weight:600; color:var(--dx-navy); border:1px solid var(--dx-dash); border-radius:3px; padding:0 .4rem; vertical-align:middle; }
.dx-tl-sub { font-size:.74rem; color:var(--dx-muted); margin-top:.1rem; }

.dx-table { width:100%; border-collapse:collapse; }
.dx-table th { font-size:.74rem; font-weight:600; color:var(--dx-muted); padding:.2rem .5rem .6rem 0; border-bottom:1px solid var(--dx-navy); text-align:left; }
.dx-table td { font-size:.82rem; padding:.7rem .5rem .7rem 0; border-bottom:1px dashed var(--dx-dash); vertical-align:middle; }
.dx-table tr:last-child td { border-bottom:0; }
.dx-table td.fw { font-weight:600; }
.dx-table td.mut { color:var(--dx-muted); font-size:.78rem; white-space:nowrap; }

.dx-events { display:grid; grid-template-columns:repeat(auto-fill,minmax(220px,1fr)); gap:1rem; }
.dx-event { --cover:108px; background:#fff; border-radius:6px; display:flex; flex-direction:column;
  -webkit-mask:radial-gradient(circle 9px at 0 var(--cover),#0000 97%,#000) left/51% 100% no-repeat, radial-gradient(circle 9px at 100% var(--cover),#0000 97%,#000) right/51% 100% no-repeat;
  mask:radial-gradient(circle 9px at 0 var(--cover),#0000 97%,#000) left/51% 100% no-repeat, radial-gradient(circle 9px at 100% var(--cover),#0000 97%,#000) right/51% 100% no-repeat; }
.dx-event-link { text-decoration:none; color:inherit; display:block; flex:1; }
.dx-event-cover { position:relative; height:var(--cover); background:var(--dx-navy); background-size:cover; background-position:center; display:flex; align-items:center; justify-content:center; border-bottom:2px dashed rgba(11,31,58,.3); }
.dx-event-initial { font-family:var(--dx-display); font-size:2.6rem; font-weight:700; color:rgba(255,255,255,.3); }
.dx-event-badge { position:absolute; top:.55rem; right:.9rem; }
.dx-event-body { padding:.85rem 1.1rem .5rem; }
.dx-event-date { font-size:.76rem; font-weight:700; color:#b8570b; }
.dx-event-title { font-family:var(--dx-display); font-size:1rem; font-weight:700; line-height:1.2; letter-spacing:-.01em; margin:.25rem 0 .35rem; display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; overflow:hidden; }
.dx-event-meta { font-size:.74rem; color:var(--dx-muted); }
.dx-event-meta i { margin-right:.25rem; }
.dx-event-foot { padding:.4rem 1.1rem 1rem; }

.dx-cats { margin:0; padding:0; list-style:none; }
.dx-cat { padding:.65rem 0; border-bottom:1px dashed var(--dx-dash); }
.dx-cat:last-child { border-bottom:0; }
.dx-cat-top { display:flex; justify-content:space-between; gap:.8rem; font-size:.82rem; }
.dx-cat-top b { font-weight:600; min-width:0; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.dx-cat-top span { color:var(--dx-muted); white-space:nowrap; }
.dx-cat-bar { height:6px; margin-top:.45rem; background:rgba(11,31,58,.08); }
.dx-cat-bar > span { display:block; height:100%; background:var(--dx-navy); }
.dx-cat:first-child .dx-cat-bar > span { background:var(--dx-orange); }

.dx-empty { display:flex; flex-direction:column; align-items:center; justify-content:center; gap:.4rem; padding:1.8rem 1rem; text-align:center; color:var(--dx-muted); font-size:.84rem; border:1px dashed var(--dx-dash); }
.dx-empty i { font-size:1.5rem; opacity:.5; }

.dx-btn { display:inline-flex; align-items:center; justify-content:center; gap:.4rem; border-radius:3px; font-size:.8rem; font-weight:700; padding:.55rem .95rem; text-decoration:none; border:1px solid transparent; transition:background .15s, color .15s, border-color .15s; }
.dx-btn-primary { background:var(--dx-navy); color:#fff; }
.dx-btn-primary:hover { background:var(--dx-orange); color:var(--dx-navy); }
.dx-btn-outline { background:transparent; color:var(--dx-navy); border-color:var(--dx-navy); }
.dx-btn-outline:hover { background:var(--dx-navy); color:#fff; }
.dx-badge-soft { display:inline-block; font-size:.7rem; font-weight:600; border-radius:3px; padding:.15rem .55rem; border:1px solid currentColor; }
.dx-badge-soft.green { color:#1f7a5a; }
.dx-badge-soft.blue { color:#2c5fa8; }

@media (max-width: 991.98px) { .dx-hero { grid-template-columns:1fr; } }
@media (max-width: 575.98px) { .dx-hero-stats { grid-template-columns:1fr; } .dx-hero-stat { border-left:0; border-top:1px dashed rgba(255,255,255,.3); padding:.8rem 0; } .dx-hero { padding:1.2rem; } .dx-kpis { grid-template-columns:repeat(2,1fr); } .dx-kpi-value { font-size:2rem; } .dx-attn { grid-template-columns:1fr; } }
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
<div class="dx-card dx-card-ruled mb-4" style="height:auto;">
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
          <div class="dx-event-cover"<?= event_image_url($ev['event_image']) ? ' style="background-image:url(' . e(event_image_url($ev['event_image'])) . ')"' : '' ?>>
            <?= !event_image_url($ev['event_image']) ? '<span class="dx-event-initial">' . e(mb_strtoupper(mb_substr($ev['event_name'], 0, 1))) . '</span>' : '' ?>
            <span class="dx-event-badge"><?= badge($ev['status']) ?></span>
          </div>
          <div class="dx-event-body">
            <div class="dx-event-date"><?= date('D, M j', strtotime($ev['event_date'])) ?></div>
            <div class="dx-event-title"><?= e($ev['event_name']) ?></div>
            <div class="dx-event-meta"><i class="bi bi-geo-alt"></i><?= e($ev['venue'] ?: 'TBA') ?></div>
          </div>
        </a>
               <div class="dx-event-foot">
          <?php if (($ev['myReg'] ?? '') === 'Registered'): ?>
          <span class="dx-btn dx-btn-outline w-100" style="pointer-events:none;"><i class="bi bi-person-check"></i> Registered</span>
          <?php else: ?>
          <a class="dx-btn dx-btn-primary w-100" href="<?= u('attendance/register.php') ?>">Register</a>
          <?php endif; ?>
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
    <span class="dx-attn-stub"><i class="bi <?= e($icon) ?>"></i><span class="dx-attn-count"><?= number_format($count) ?></span></span>
    <span class="dx-attn-body">
      <span class="dx-attn-label"><?= e($label) ?></span>
      <span class="dx-attn-cta">Review</span>
    </span>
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
        <?php if ($hasCatChart): ?>
        <ul class="dx-cats">
          <?php foreach ($catRows as [$cName, $cAmt]): $cPct = $catTotal > 0 ? $cAmt / $catTotal * 100 : 0; ?>
          <li class="dx-cat">
            <div class="dx-cat-top"><b><?= e($cName) ?></b><span><?= money($cAmt) ?> &middot; <?= number_format($cPct, 0) ?>%</span></div>
            <div class="dx-cat-bar"><span style="width:<?= number_format($cPct, 1, '.', '') ?>%"></span></div>
          </li>
          <?php endforeach; ?>
        </ul>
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

<?php require_once __DIR__ . '/../src/footer.php'; ?>