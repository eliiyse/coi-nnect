<?php
require_once __DIR__ . '/../src/auth.php';

$pages = [
  'home' => ['Home', 'Home', ''],
  'about' => ['About', 'About & Contacts', 'About & Contacts'],
  'announcements' => ['Announcements', 'Announcements', 'Announcements'],
  'events' => ['Events', 'Events & Activities', 'Events & Activities'],
  'transparency' => ['Transparency', 'Financial Transparency', 'Financial Transparency'],
];
$activePage = $_GET['page'] ?? 'home';
if ($activePage === 'officers') {
  header('Location: ' . u('index.php') . '?page=about#contacts');
  exit;
}
if (!isset($pages[$activePage])) { $activePage = 'home'; }
$pageTitle = $pages[$activePage][2];
$logoMark = '<svg class="lp-logo" viewBox="0 0 128 128" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="COMSOC"><rect x="1.5" y="1.5" width="125" height="125" rx="30" fill="#13264a" stroke="#1d3a63" stroke-width="3"/><path d="M85.2 42.8A30 30 0 1 0 85.2 85.2" fill="none" stroke="#e8892a" stroke-width="13" stroke-linecap="round"/><path d="M85.2 42.8L62 64L85.2 85.2" fill="none" stroke="#fff" stroke-width="4.5" stroke-linecap="round" stroke-linejoin="round"/><circle cx="85.2" cy="42.8" r="8" fill="#3b6fe8" stroke="#13264a" stroke-width="3"/><circle cx="85.2" cy="85.2" r="8" fill="#3b6fe8" stroke="#13264a" stroke-width="3"/><circle cx="62" cy="64" r="6.5" fill="#fff" stroke="#13264a" stroke-width="3"/></svg>';
$pageLink = function ($key) use ($pages) {
  return u('index.php') . ($key === 'home' ? '' : '?page=' . $key);
};

$fbUrl = 'https://www.facebook.com/comsoc.pcud';
$igUrl = 'https://www.instagram.com/comsoc.pcud/';
$mapUrl = 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode('Philippine Christian University Dasmariñas Campus');
$org = setting('org_name');
$college = setting('college');
$pageDesc = 'Official website of ' . $org . ', ' . $college . '. Explore events, announcements, financial transparency, and more.';

if ($activePage === 'home') {
$heroFile = __DIR__ . '/assets/images/hero.jpg';
$heroUrl = file_exists($heroFile) ? u('assets/images/hero.jpg') . '?v=' . filemtime($heroFile) : '';
$bgFile = __DIR__ . '/assets/images/hero-bg.jpg';
$bgUrl = file_exists($bgFile) ? u('assets/images/hero-bg.jpg') . '?v=' . filemtime($bgFile) : '';
}
if ($activePage === 'announcements') {
$announcements = rows("SELECT a.*, u.username FROM announcements a
  LEFT JOIN users u ON u.id = a.created_by
  WHERE a.status = 'Published'
  ORDER BY a.is_important DESC, a.published_at DESC LIMIT 30");

$annNow = time();
$annIsNew = function ($d) use ($annNow) { return ($annNow - strtotime($d)) <= 7 * 86400; };
$annFeat = $announcements ? array_shift($announcements) : null;
}
if ($activePage === 'events') {
$pubEvents = rows("SELECT e.*,
  (SELECT COUNT(*) FROM attendance a WHERE a.event_id=e.id AND a.status IN ('Present','Late')) atts
  FROM events e ORDER BY
    CASE e.status WHEN 'Ongoing' THEN 0 WHEN 'Upcoming' THEN 1 WHEN 'Completed' THEN 2 ELSE 3 END,
    e.event_date DESC LIMIT 60");

$statusMeta = [
  'Ongoing' => ['evt-st-ongoing', 'bi-broadcast'],
  'Upcoming' => ['evt-st-upcoming', 'bi-calendar-event'],
  'Completed' => ['evt-st-completed', 'bi-check-circle-fill'],
  'Cancelled' => ['evt-st-cancelled', 'bi-x-circle-fill'],
];

$statusCount = [];
foreach ($pubEvents as $ev) {
  $statusCount[$ev['status']] = ($statusCount[$ev['status']] ?? 0) + 1;
}
}
if ($activePage === 'transparency') {
$finEnabled = setting('public_finance_enabled') === '1';
$finData = null;
$finShow = [];
$finTxns = [];
$finIncome = [];
$finExpense = [];
$finMonthly = [];
$finCats = [];
$finStatement = null;
$finOrgFee = null;
if ($finEnabled) {
  $publicSafe = ['summary', 'monthly', 'category', 'statement', 'orgfee', 'income', 'expense', 'transactions', 'verified'];
  $picked = array_filter(array_map('trim', explode(',', (string)setting('transparency_reports', 'summary,monthly,orgfee'))));
  $chosen = $picked ? array_intersect($publicSafe, $picked) : $publicSafe;
  $finShow = array_fill_keys($chosen, true);

  $finData = [
    'income' => (float)scalar("SELECT COALESCE(SUM(amount),0) FROM financial_transactions WHERE status='Verified' AND transaction_type='Income'"),
    'expense' => (float)scalar("SELECT COALESCE(SUM(amount),0) FROM financial_transactions WHERE status='Verified' AND transaction_type='Expense'"),
  ];
  $finData['net'] = $finData['income'] - $finData['expense'];

  $listSql = "SELECT t.transaction_date, t.description, t.amount, t.transaction_type, c.name cat
    FROM financial_transactions t
    JOIN financial_categories c ON c.id = t.category_id
    WHERE t.status = 'Verified' AND t.reference_number NOT LIKE 'FEE-%'";

  if (isset($finShow['transactions']) || isset($finShow['verified'])) {
    $finTxns = rows($listSql . " ORDER BY t.transaction_date DESC LIMIT 12");
  }
  if (isset($finShow['income'])) {
    $finIncome = rows($listSql . " AND t.transaction_type = 'Income' ORDER BY t.transaction_date DESC LIMIT 20");
  }
  if (isset($finShow['expense'])) {
    $finExpense = rows($listSql . " AND t.transaction_type = 'Expense' ORDER BY t.transaction_date DESC LIMIT 20");
  }
  if (isset($finShow['monthly'])) {
    $finMonthly = rows("SELECT DATE_FORMAT(transaction_date, '%Y-%m') ym,
        SUM(CASE WHEN transaction_type = 'Income' THEN amount ELSE 0 END) inc,
        SUM(CASE WHEN transaction_type = 'Expense' THEN amount ELSE 0 END) exp
      FROM financial_transactions WHERE status = 'Verified'
      GROUP BY ym ORDER BY ym DESC LIMIT 12");
  }
  if (isset($finShow['category'])) {
    $finCats = rows("SELECT c.name, t.transaction_type, SUM(t.amount) total
      FROM financial_transactions t JOIN financial_categories c ON c.id = t.category_id
      WHERE t.status = 'Verified'
      GROUP BY c.name, t.transaction_type ORDER BY t.transaction_type, total DESC");
  }
  if (isset($finShow['statement'])) {
    $yearStart = date('Y') . '-01-01';
    $begin = (float)scalar("SELECT COALESCE(SUM(CASE WHEN transaction_type = 'Income' THEN amount ELSE -amount END),0)
      FROM financial_transactions WHERE status = 'Verified' AND transaction_date < ?", [$yearStart]);
    $yInc = (float)scalar("SELECT COALESCE(SUM(amount),0) FROM financial_transactions WHERE status = 'Verified' AND transaction_type = 'Income' AND transaction_date >= ?", [$yearStart]);
    $yExp = (float)scalar("SELECT COALESCE(SUM(amount),0) FROM financial_transactions WHERE status = 'Verified' AND transaction_type = 'Expense' AND transaction_date >= ?", [$yearStart]);
    $finStatement = ['year' => date('Y'), 'begin' => $begin, 'income' => $yInc, 'expense' => $yExp, 'end' => $begin + $yInc - $yExp];
  }
  if (isset($finShow['orgfee'])) {
    $finOrgFee = [
      'total' => (float)scalar("SELECT COALESCE(SUM(t.amount),0) FROM financial_transactions t JOIN financial_categories c ON c.id = t.category_id WHERE t.status = 'Verified' AND t.transaction_type = 'Income' AND c.name LIKE 'Organization Fee%'"),
      'count' => (int)scalar("SELECT COUNT(*) FROM financial_transactions t JOIN financial_categories c ON c.id = t.category_id WHERE t.status = 'Verified' AND t.transaction_type = 'Income' AND c.name LIKE 'Organization Fee%'"),
    ];
  }
}
}
if ($activePage === 'about') {
$officers = rows("SELECT s.first_name, s.last_name, s.program, s.year_level, s.section, p.position_title
  FROM org_positions p
  JOIN students s ON s.id = p.student_id
  WHERE p.is_current = 1 AND p.position_title <> 'Member'
  ORDER BY FIELD(p.position_title,'President','Vice President','Secretary','Treasurer','Auditor','Public Information Officer','Business Manager','Representative') LIMIT 30");
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $pageTitle !== '' ? e($pageTitle) . ' | ' . e($org) : e($org) . ' | ' . e($college) ?></title>
<meta name="description" content="<?= e($pageDesc) ?>">
<link rel="icon" type="image/svg+xml" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 128 128'><rect width='128' height='128' rx='30' fill='%230b1f3a'/><path d='M85.2 42.8A30 30 0 1 0 85.2 85.2' fill='none' stroke='%23e8892a' stroke-width='13' stroke-linecap='round'/><path d='M85.2 42.8L62 64L85.2 85.2' fill='none' stroke='%23fff' stroke-width='4.5' stroke-linecap='round' stroke-linejoin='round'/><circle cx='85.2' cy='42.8' r='8' fill='%233b6fe8'/><circle cx='85.2' cy='85.2' r='8' fill='%233b6fe8'/><circle cx='62' cy='64' r='6.5' fill='%23fff'/></svg>">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Montserrat:ital,wght@0,800;0,900;1,800;1,900&display=swap" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Libre+Franklin:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
<link href="<?= u('assets/css/style.css') ?>?v=32" rel="stylesheet">
</head>
<body class="pub-body">
<div class="pg-veil" id="pgVeil" aria-hidden="true">
  <?= $logoMark ?>
  <div class="pg-bar"></div>
  <div class="pg-text">Loading</div>
</div>

<nav class="lp-nav" id="pubNav">
  <div class="lp-nav-inner">
    <a class="lp-brand" href="<?= $pageLink('home') ?>">
      <?= $logoMark ?>
      <div class="lp-brand-text">
        <strong>COMSOC</strong>
        <small><?= e($college) ?></small>
      </div>
    </a>
    <div class="lp-links">
      <?php foreach ($pages as $key => [$short, $long]): ?>
      <a href="<?= $pageLink($key) ?>"<?= $key === $activePage ? ' class="active" aria-current="page"' : '' ?>><?= e($short) ?></a>
      <?php endforeach; ?>
      <a href="<?= u('login.php') ?>" class="lp-login" data-pg>Login</a>
    </div>
    <button class="lp-toggler" id="pubMenuToggle" aria-label="Menu"><i class="bi bi-list"></i></button>
  </div>
</nav>
<div class="pub-mobile-menu lp-mobile" id="pubMobileMenu">
  <?php foreach ($pages as $key => [$short, $long]): ?>
  <a href="<?= $pageLink($key) ?>"<?= $key === $activePage ? ' style="color:#e8892a;font-weight:700;"' : '' ?>><?= e($long) ?></a>
  <?php endforeach; ?>
  <a href="<?= $pageLink('home') ?>#contact">Get Involved</a>
  <a href="<?= u('login.php') ?>" style="color:#e8892a;font-weight:700;" data-pg>Login</a>
</div>

<?php if ($activePage === 'home'): ?>
<section class="lp-hero" id="home"<?= $bgUrl ? ' style="--lp-bg:url(\'' . e($bgUrl) . '\')"' : '' ?>>
  <div class="lp-hero-card">
    <div class="lp-hero-copy">
      <h1>CONNECTING <span>MINDS</span> IN COMPUTER SOCIETY</h1>
      <p>The official home of <?= e($org) ?>. Explore our events, announcements, financial reports and officers, all in one organized portal for students.</p>
      <div class="lp-hero-actions">
        <a class="lp-btn-ghost" href="<?= $pageLink('about') ?>">Learn more</a>
        <a class="lp-btn-solid" href="<?= e($igUrl) ?>" target="_blank" rel="noopener"><i class="bi bi-instagram"></i> Follow @comsoc.pcud</a>
      </div>
    </div>
    <div class="lp-hero-media<?= $heroUrl ? '' : ' lp-no-img' ?>"<?= $heroUrl ? ' style="background-image:url(\'' . e($heroUrl) . '\')"' : '' ?>>
      <?php if (!$heroUrl): ?><span>Add assets/images/hero.jpg</span><?php endif; ?>
    </div>
  </div>
</section>

<section class="pub-section" id="contact">
  <div class="pub-container lp-join">
    <div class="lp-join-copy">
      <div class="pub-section-label">Get Involved</div>
      <div class="pub-section-title">Be part of the COMSOC community.</div>
      <p class="pub-section-sub">Stay updated, discover opportunities, and take part in activities that bring technology and students together. Follow us to hear about the next event first.</p>
    </div>
    <div class="lp-join-cards">
      <a class="lp-join-card" href="<?= e($igUrl) ?>" target="_blank" rel="noopener">
        <span class="lp-join-logo"><i class="bi bi-instagram"></i></span>
        <span class="lp-join-text"><strong>Instagram</strong><small>@comsoc.pcud</small></span>
        <span class="lp-join-cta">Follow</span>
      </a>
      <a class="lp-join-card" href="<?= e($fbUrl) ?>" target="_blank" rel="noopener">
        <span class="lp-join-logo"><i class="bi bi-facebook"></i></span>
        <span class="lp-join-text"><strong>Facebook</strong><small>comsoc.pcud</small></span>
        <span class="lp-join-cta">Follow</span>
      </a>
      <a class="lp-join-card" href="mailto:comsoc@pcu.edu.ph">
        <span class="lp-join-logo lp-join-logo-text">@</span>
        <span class="lp-join-text"><strong>Email</strong><small>comsoc@pcu.edu.ph</small></span>
        <span class="lp-join-cta">Write us</span>
      </a>
    </div>
  </div>
</section>
<?php elseif ($activePage === 'about'): ?>
<?php
  $roleBlurb = [
    'President' => 'Leads the organization and represents it to the college and the university.',
    'Vice President' => 'Supports the President and leads the organization in their absence.',
    'Secretary' => 'Keeps the organization records, minutes and official documents.',
    'Treasurer' => 'Manages organization funds and records fee payments.',
    'Auditor' => 'Reviews the organization finances and checks that records are accurate.',
    'Public Information Officer' => 'Handles announcements and the organization public communications.',
    'Business Manager' => 'Looks after sponsorships and fundraising activities.',
    'Representative' => 'Brings student concerns and suggestions to the officers.',
  ];
?>
<main class="pub-page" id="about">
  <header class="pub-page-head">
    <div class="pub-container">
      <div class="pub-section-label">About Us</div>
      <h1 class="pub-section-title">What is the <?= e($org) ?>?</h1>
      <p class="pub-section-sub">The <?= e($org) ?> is the official student academic organization for computer studies under the <?= e($college) ?>. We bring together students passionate about technology through workshops, competitions, seminars, and community-building activities.</p>
    </div>
  </header>

  <style>
  .ab-split { display:grid; grid-template-columns:1fr 1fr; gap:2.5rem; }
  .ab-split + .ab-split { margin-top:2.5rem; padding-top:2.5rem; border-top:1px solid #e3e8f0; }
  .ab-h { font-family:'Montserrat',sans-serif; font-weight:800; font-size:1.25rem; color:#0b1f3a; margin:0 0 .6rem; }
  .ab-split p { color:#4f5b6d; line-height:1.7; margin:0; max-width:60ch; }
  .ab-split-lead p { font-size:1.08rem; color:#0b1f3a; }
  @media (max-width: 767.98px) { .ab-split { grid-template-columns:1fr; gap:1.75rem; } }
  .ab-off { cursor:pointer; transition:box-shadow .15s ease; }
  .ab-off:hover, .ab-off:focus-visible { box-shadow:0 0 0 2px #e8892a; outline:none; }
  .ab-off-hint { margin-top:.55rem; font-size:.78rem; font-weight:600; color:#a85a08; }
  .ab-dlg { border:0; border-radius:16px; padding:0; width:min(420px,92vw); color:#0b1f3a; box-shadow:0 24px 60px rgba(11,31,58,.35); }
  .ab-dlg::backdrop { background:rgba(11,31,58,.55); }
  .ab-dlg-body { position:relative; padding:1.75rem 1.6rem 1.5rem; }
  .ab-dlg-close { position:absolute; top:.7rem; right:.7rem; width:36px; height:36px; border:0; border-radius:50%; background:#f1f4f9; color:#0b1f3a; display:grid; place-items:center; cursor:pointer; }
  .ab-dlg-close:hover, .ab-dlg-close:focus-visible { background:#e3e8f0; }
  .ab-dlg-head { display:flex; gap:1rem; align-items:center; margin-bottom:1rem; padding-right:2rem; }
  .ab-dlg-av { flex:none; width:64px; height:64px; border-radius:50%; background:#0b1f3a; color:#fff; display:grid; place-items:center; font-weight:800; font-size:1.25rem; }
  .ab-dlg-name { font-size:1.2rem; font-weight:800; margin:0; line-height:1.25; }
  .ab-dlg-role { color:#a85a08; font-weight:700; font-size:.92rem; }
  .ab-dlg-blurb { color:#4f5b6d; line-height:1.6; margin:0 0 1rem; font-size:.94rem; }
  .ab-dlg-facts { margin:0 0 1.25rem; }
  .ab-dlg-facts > div { display:flex; justify-content:space-between; gap:1rem; padding:.6rem 0; border-top:1px solid #e3e8f0; font-size:.92rem; }
  .ab-dlg-facts > div:last-child { border-bottom:1px solid #e3e8f0; }
  .ab-dlg-facts dt { color:#5b6778; font-weight:600; }
  .ab-dlg-facts dd { margin:0; font-weight:600; text-align:right; }
  .ab-dlg-actions { display:flex; flex-wrap:wrap; gap:.5rem; }
  </style>
  <section class="pub-section">
    <div class="pub-container">
      <div class="ab-split ab-split-lead">
        <div>
          <h2 class="ab-h">Our mission</h2>
          <p>To foster academic excellence, professional growth, and camaraderie among computer studies students through technology-driven initiatives and meaningful activities.</p>
        </div>
        <div>
          <h2 class="ab-h">Our vision</h2>
          <p>A connected community of future technologists empowered to innovate, lead, and serve the student body and society.</p>
        </div>
      </div>
      <div class="ab-split">
        <div>
          <h2 class="ab-h">What we do</h2>
          <p>Workshops, coding bootcamps, seminars, competitions, peer tutoring, community outreach, and organization events for all <?= e($college) ?> students.</p>
        </div>
        <div>
          <h2 class="ab-h">Core values</h2>
          <p>Integrity in our operations, transparency in our finances, excellence in our programs, and community in everything we do.</p>
        </div>
      </div>
    </div>
  </section>

  <section class="pub-section pub-section-alt" id="contacts">
    <div class="pub-container lp-join">
      <div class="lp-join-copy">
        <div class="pub-section-label">Contacts</div>
        <div class="pub-section-title">Get in touch with COMSOC.</div>
        <p class="pub-section-sub">Questions about events, membership or the organization? Reach us through any of these channels, or message the officer who handles your concern.</p>
      </div>
      <div class="lp-join-cards">
        <a class="lp-join-card" href="mailto:comsoc@pcu.edu.ph">
          <span class="lp-join-logo lp-join-logo-text">@</span>
          <span class="lp-join-text"><strong>Email</strong><small>comsoc@pcu.edu.ph</small></span>
          <span class="lp-join-cta">Write us</span>
        </a>
        <a class="lp-join-card" href="<?= e($fbUrl) ?>" target="_blank" rel="noopener">
          <span class="lp-join-logo"><i class="bi bi-facebook"></i></span>
          <span class="lp-join-text"><strong>Facebook</strong><small>comsoc.pcud</small></span>
          <span class="lp-join-cta">Message</span>
        </a>
        <a class="lp-join-card" href="<?= e($igUrl) ?>" target="_blank" rel="noopener">
          <span class="lp-join-logo"><i class="bi bi-instagram"></i></span>
          <span class="lp-join-text"><strong>Instagram</strong><small>@comsoc.pcud</small></span>
          <span class="lp-join-cta">Follow</span>
        </a>
        <a class="lp-join-card" href="<?= e($mapUrl) ?>" target="_blank" rel="noopener">
          <span class="lp-join-logo"><i class="bi bi-geo-alt-fill"></i></span>
          <span class="lp-join-text"><strong>Visit us</strong><small>PCU Dasmariñas Campus, Cavite</small></span>
          <span class="lp-join-cta">Directions</span>
        </a>
      </div>
    </div>

    <div class="pub-container ct-officers">
      <div class="pub-section-label">Our Officers</div>
      <h3 class="ct-sub">The student leaders you can reach out to.</h3>
      <div class="pub-officer-grid">
        <?php if (!$officers): ?>
        <div class="evt-empty" style="grid-column:1/-1;"><div class="fw-semibold text-navy">Officer information coming soon</div></div>
        <?php endif; ?>
        <?php foreach ($officers as $o):
            $full = $o['first_name'] . ' ' . $o['last_name'];
            $ini = mb_strtoupper(mb_substr($o['first_name'], 0, 1) . mb_substr($o['last_name'], 0, 1));
        ?>
        <div class="pub-officer-card ab-off" role="button" tabindex="0" aria-haspopup="dialog"
             aria-label="View details for <?= e($full) ?>, <?= e($o['position_title']) ?>"
             data-name="<?= e($full) ?>" data-initials="<?= e($ini) ?>" data-role="<?= e($o['position_title']) ?>"
             data-program="<?= e((string)($o['program'] ?? '')) ?>" data-year="<?= (int)$o['year_level'] ?>"
             data-section="<?= e((string)($o['section'] ?? '')) ?>" data-blurb="<?= e($roleBlurb[$o['position_title']] ?? '') ?>">
          <div class="pub-officer-avatar"><?= e($ini) ?></div>
          <div class="pub-officer-name"><?= e($full) ?></div>
          <div class="pub-officer-role"><?= e($o['position_title']) ?></div>
          <div class="pub-officer-course"><?= e($o['program']) ?> &middot; Year <?= (int)$o['year_level'] ?></div>
          <div class="ab-off-hint">View details</div>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
  </section>

  <dialog class="ab-dlg" id="officerDialog" aria-labelledby="officerDlgName">
    <div class="ab-dlg-body">
      <button type="button" class="ab-dlg-close" data-close aria-label="Close"><i class="bi bi-x-lg"></i></button>
      <div class="ab-dlg-head">
        <div class="ab-dlg-av" id="officerDlgAv"></div>
        <div>
          <h3 class="ab-dlg-name" id="officerDlgName"></h3>
          <div class="ab-dlg-role" id="officerDlgRole"></div>
        </div>
      </div>
      <p class="ab-dlg-blurb" id="officerDlgBlurb"></p>
      <dl class="ab-dlg-facts" id="officerDlgFacts"></dl>
      <div class="ab-dlg-actions">
        <a class="btn btn-orange btn-sm" href="<?= e($fbUrl) ?>" target="_blank" rel="noopener"><i class="bi bi-facebook me-1"></i>Message on Facebook</a>
        <a class="btn btn-outline-navy btn-sm" href="mailto:comsoc@pcu.edu.ph"><i class="bi bi-envelope me-1"></i>Email the organization</a>
      </div>
    </div>
  </dialog>

  <script>
  (function () {
    var dlg = document.getElementById('officerDialog');
    if (!dlg || typeof dlg.showModal !== 'function') return;
    var av = document.getElementById('officerDlgAv'),
        nm = document.getElementById('officerDlgName'),
        rl = document.getElementById('officerDlgRole'),
        bl = document.getElementById('officerDlgBlurb'),
        ft = document.getElementById('officerDlgFacts');

    function row(label, value) {
      if (!value) return;
      var wrap = document.createElement('div');
      var dt = document.createElement('dt');
      var dd = document.createElement('dd');
      dt.textContent = label;
      dd.textContent = value;
      wrap.appendChild(dt);
      wrap.appendChild(dd);
      ft.appendChild(wrap);
    }

    function open(card) {
      var d = card.dataset;
      av.textContent = d.initials;
      nm.textContent = d.name;
      rl.textContent = d.role;
      bl.textContent = d.blurb;
      bl.hidden = !d.blurb;
      ft.innerHTML = '';
      row('Program', d.program);
      row('Year level', d.year && d.year !== '0' ? 'Year ' + d.year : '');
      row('Section', d.section);
      dlg.showModal();
    }

    document.querySelectorAll('.ab-off').forEach(function (card) {
      card.addEventListener('click', function () { open(card); });
      card.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); open(card); }
      });
    });
    dlg.addEventListener('click', function (e) { if (e.target === dlg || e.target.closest('[data-close]')) dlg.close(); });
  })();
  </script>
</main>
<?php elseif ($activePage === 'announcements'): ?>
<main class="pub-page" id="announcements">
  <header class="pub-page-head">
    <div class="pub-container ann-head">
      <div>
        <div class="pub-section-label">Announcements</div>
        <h1 class="pub-section-title">Stay updated with official COMSOC information.</h1>
      </div>
      <a class="ann-follow" href="<?= e($fbUrl) ?>" target="_blank" rel="noopener"><i class="bi bi-bell-fill"></i> Get updates on Facebook</a>
    </div>
  </header>

  <section class="pub-section pub-section-alt">
    <div class="pub-container">
      <?php if (!$annFeat): ?>
      <div class="ann-empty"><i class="bi bi-megaphone"></i><div class="fw-semibold text-navy">No announcements yet</div><div class="small">Official updates will appear here.</div></div>
      <?php else: ?>
      <article class="ann-featured" data-ann>
        <div class="ann-feat-ico"><i class="bi <?= $annFeat['is_important'] ? 'bi-megaphone-fill' : 'bi-chat-square-text-fill' ?>"></i></div>
        <div class="ann-feat-body">
          <div class="ann-meta">
            <span class="ann-chip"><?= e($annFeat['category']) ?></span>
            <?php if ($annFeat['is_important']): ?><span class="ann-flag"><i class="bi bi-exclamation-circle-fill"></i> Important</span><?php endif; ?>
            <?php if ($annIsNew($annFeat['published_at'])): ?><span class="ann-new">New</span><?php endif; ?>
            <span class="ann-date"><i class="bi bi-calendar3"></i> <?= date('F j, Y', strtotime($annFeat['published_at'])) ?></span>
          </div>
          <h3 class="ann-feat-title"><?= e($annFeat['title']) ?></h3>
          <p class="ann-text ann-clamp"><?= e($annFeat['content']) ?></p>
          <?php if (mb_strlen($annFeat['content']) > 220): ?><button type="button" class="ann-more" data-ann-toggle><span>Read more</span> <i class="bi bi-chevron-down"></i></button><?php endif; ?>
        </div>
      </article>

      <?php if ($announcements): ?>
      <div class="ann-grid">
        <?php foreach ($announcements as $ann): ?>
        <article class="ann-card<?= $ann['is_important'] ? ' ann-imp' : '' ?>" data-ann>
          <div class="ann-meta">
            <span class="ann-chip"><?= e($ann['category']) ?></span>
            <?php if ($ann['is_important']): ?><span class="ann-flag"><i class="bi bi-exclamation-circle-fill"></i> Important</span><?php endif; ?>
            <?php if ($annIsNew($ann['published_at'])): ?><span class="ann-new">New</span><?php endif; ?>
          </div>
          <h3 class="ann-card-title"><?= e($ann['title']) ?></h3>
          <p class="ann-text ann-clamp"><?= e($ann['content']) ?></p>
          <?php if (mb_strlen($ann['content']) > 140): ?><button type="button" class="ann-more" data-ann-toggle><span>Read more</span> <i class="bi bi-chevron-down"></i></button><?php endif; ?>
          <div class="ann-date"><i class="bi bi-calendar3"></i> <?= date('F j, Y', strtotime($ann['published_at'])) ?></div>
        </article>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>

      <script>
      (function () {
        document.querySelectorAll('#announcements [data-ann-toggle]').forEach(function (btn) {
          btn.addEventListener('click', function () {
            var card = btn.closest('[data-ann]');
            var open = card.classList.toggle('ann-open');
            btn.querySelector('span').textContent = open ? 'Show less' : 'Read more';
          });
        });
      })();
      </script>
      <?php endif; ?>
    </div>
  </section>
</main>
<?php elseif ($activePage === 'events'): ?>
<main class="pub-page" id="events">
  <header class="pub-page-head">
    <div class="pub-container">
      <div class="pub-section-label">Events & Activities</div>
      <h1 class="pub-section-title">Discover what's happening at COMSOC.</h1>
      <p class="pub-section-sub">From coding bootcamps to general assemblies, there's always something happening. Select an event to see its full details.</p>
    </div>
  </header>

  <section class="pub-section">
    <div class="pub-container">
      <?php if (!$pubEvents): ?>
      <div class="evt-empty"><div class="fw-semibold text-navy">No events yet</div><div class="small">Check back soon for upcoming activities.</div></div>
      <?php else: ?>
      <div class="evt-filters" role="tablist" aria-label="Filter events by status">
        <button type="button" class="evt-chip active" data-evt-filter="all" role="tab" aria-selected="true">All <span><?= count($pubEvents) ?></span></button>
        <?php foreach ($statusMeta as $status => [$cls, $icon]): ?>
          <?php if (!empty($statusCount[$status])): ?>
          <button type="button" class="evt-chip" data-evt-filter="<?= e($status) ?>" role="tab" aria-selected="false"><i class="bi <?= e($icon) ?>"></i> <?= e($status) ?> <span><?= (int)$statusCount[$status] ?></span></button>
          <?php endif; ?>
        <?php endforeach; ?>
      </div>

      <div class="row g-3 mt-1" id="evtList">
        <?php foreach ($pubEvents as $ev):
          [$stCls, $stIcon] = $statusMeta[$ev['status']] ?? ['evt-st-upcoming', 'bi-calendar-event'];
          $timeLabel = t_fmt($ev['start_time']);
          if (!empty($ev['end_time'])) { $timeLabel .= ' – ' . t_fmt($ev['end_time']); }
          $imgUrl = event_image_url($ev['event_image']);
          $speaker = trim((string)($ev['speaker'] ?? ''));
          $audience = trim((string)($ev['audience'] ?? ''));
          $capacity = (int)($ev['capacity'] ?? 0);
          $calUrl = '';
          if (in_array($ev['status'], ['Upcoming', 'Ongoing'], true)) {
            $startTs = strtotime($ev['event_date'] . ' ' . ($ev['start_time'] ?: '00:00:00'));
            $endTs = !empty($ev['end_time']) ? strtotime($ev['event_date'] . ' ' . $ev['end_time']) : $startTs + 3600;
            if ($endTs <= $startTs) { $endTs = $startTs + 3600; }
            $calUrl = 'https://calendar.google.com/calendar/render?action=TEMPLATE'
              . '&text=' . rawurlencode($ev['event_name'])
              . '&dates=' . date('Ymd\THis', $startTs) . '/' . date('Ymd\THis', $endTs)
              . '&location=' . rawurlencode((string)$ev['venue'])
              . '&details=' . rawurlencode(mb_substr((string)$ev['description'], 0, 300));
          }
        ?>
        <div class="col-12 col-md-6 col-xl-4" data-evt-status="<?= e($ev['status']) ?>">
          <div class="evt-card-fb evt-clickable" role="button" tabindex="0" aria-label="View details for <?= e($ev['event_name']) ?>"
            data-evt-open
            data-name="<?= e($ev['event_name']) ?>"
            data-status="<?= e($ev['status']) ?>"
            data-status-class="<?= e($stCls) ?>"
            data-status-icon="<?= e($stIcon) ?>"
            data-date="<?= e(date('l, F j, Y', strtotime($ev['event_date']))) ?>"
            data-time="<?= e($timeLabel) ?>"
            data-venue="<?= e($ev['venue'] ?: 'To be announced') ?>"
            data-atts="<?= (int)$ev['atts'] ?>"
            data-capacity="<?= $capacity ?>"
            data-speaker="<?= e($speaker) ?>"
            data-audience="<?= e($audience) ?>"
            data-cal="<?= e($calUrl) ?>"
            data-desc="<?= e($ev['description'] ?: '') ?>"
            data-img="<?= e($imgUrl) ?>">
            <div class="evt-fb-cover" style="height:150px;<?= $imgUrl ? 'background-image:url(' . e($imgUrl) . ')' : '' ?>">
              <?= !$imgUrl ? '<div class="evt-fb-noimg">' . e(mb_strtoupper(mb_substr($ev['event_name'], 0, 1))) . '</div>' : '' ?>
              <span class="evt-status <?= e($stCls) ?>"><i class="bi <?= e($stIcon) ?>"></i> <?= e($ev['status']) ?></span>
            </div>
            <div class="evt-fb-body">
              <div class="evt-fb-date"><?= date('D, M j, Y', strtotime($ev['event_date'])) ?> &middot; <?= e(t_fmt($ev['start_time'])) ?></div>
              <div class="evt-fb-title"><?= e($ev['event_name']) ?></div>
              <div class="evt-fb-meta">
                <?= e($ev['venue'] ?: 'TBA') ?><?php if (in_array($ev['status'], ['Ongoing', 'Completed'], true)): ?><br><?= (int)$ev['atts'] ?> attended<?php endif; ?>
                <?php if ($ev['description']): ?><br><?= e(mb_substr($ev['description'], 0, 60)) ?><?= mb_strlen($ev['description']) > 60 ? '…' : '' ?><?php endif; ?>
              </div>
              <div class="evt-view">View details <i class="bi bi-arrow-right"></i></div>
            </div>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
      <div class="evt-empty evt-filter-empty" id="evtFilterEmpty" hidden><div class="fw-semibold text-navy">No events with this status</div><div class="small">Try another filter.</div></div>
      <?php endif; ?>
    </div>
  </section>
</main>
<div class="modal fade" id="evtModal" tabindex="-1" aria-labelledby="evtModalTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
    <div class="modal-content evt-modal">
      <div class="evt-modal-cover" id="evtModalCover">
        <div class="evt-fb-noimg" id="evtModalInitial"></div>
        <span class="evt-status" id="evtModalStatus"></span>
        <button type="button" class="btn-close btn-close-white evt-modal-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <h2 class="evt-modal-title" id="evtModalTitle"></h2>
        <ul class="evt-modal-facts">
          <li><i class="bi bi-calendar3"></i><span id="evtModalDate"></span></li>
          <li><i class="bi bi-clock"></i><span id="evtModalTime"></span></li>
          <li><i class="bi bi-geo-alt"></i><span id="evtModalVenue"></span></li>
          <li id="evtModalSpeakerRow" style="display:none;"><i class="bi bi-mic"></i><span id="evtModalSpeaker"></span></li>
          <li id="evtModalAudienceRow" style="display:none;"><i class="bi bi-person-check"></i><span id="evtModalAudience"></span></li>
          <li id="evtModalRegsRow"><i class="bi bi-people"></i><span id="evtModalRegs"></span></li>
        </ul>
        <div class="evt-modal-desc" id="evtModalDesc"></div>
        <a class="evt-cal" id="evtModalCal" href="#" target="_blank" rel="noopener" style="display:none;"><i class="bi bi-calendar-plus"></i> Add to Google Calendar</a>
      </div>
    </div>
  </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
  var modalEl = document.getElementById('evtModal');
  if (!modalEl) { return; }
  var modal = bootstrap.Modal.getOrCreateInstance(modalEl);
  var cover = document.getElementById('evtModalCover');
  var initial = document.getElementById('evtModalInitial');
  var statusEl = document.getElementById('evtModalStatus');
  var calEl = document.getElementById('evtModalCal');

  function setRow(rowId, textId, value) {
    var row = document.getElementById(rowId);
    document.getElementById(textId).textContent = value || '';
    row.style.display = value ? '' : 'none';
  }

  function attText(n) {
    return n + (n === 1 ? ' student attended' : ' students attended');
  }

  function openCard(card) {
    var d = card.dataset;
    var atts = parseInt(d.atts, 10) || 0;
    document.getElementById('evtModalTitle').textContent = d.name;
    document.getElementById('evtModalDate').textContent = d.date;
    document.getElementById('evtModalTime').textContent = d.time;
    document.getElementById('evtModalVenue').textContent = d.venue;
    setRow('evtModalRegsRow', 'evtModalRegs', (d.status === 'Ongoing' || d.status === 'Completed') ? attText(atts) : '');
    setRow('evtModalSpeakerRow', 'evtModalSpeaker', d.speaker ? 'Speaker: ' + d.speaker : '');
    setRow('evtModalAudienceRow', 'evtModalAudience', d.audience ? 'Open to: ' + d.audience : '');
    var desc = document.getElementById('evtModalDesc');
    desc.textContent = d.desc || 'No further details have been posted for this event yet.';
    desc.classList.toggle('is-empty', !d.desc);
    if (d.cal) {
      calEl.href = d.cal;
      calEl.style.display = '';
    } else {
      calEl.removeAttribute('href');
      calEl.style.display = 'none';
    }
    statusEl.className = 'evt-status ' + d.statusClass;
    statusEl.innerHTML = '';
    var icon = document.createElement('i');
    icon.className = 'bi ' + d.statusIcon;
    statusEl.appendChild(icon);
    statusEl.appendChild(document.createTextNode(' ' + d.status));
    if (d.img) {
      cover.style.backgroundImage = 'url("' + d.img.replace(/"/g, '%22') + '")';
      initial.style.display = 'none';
    } else {
      cover.style.backgroundImage = '';
      initial.style.display = '';
      initial.textContent = d.name.charAt(0).toUpperCase();
    }
    modal.show();
  }

  document.querySelectorAll('[data-evt-open]').forEach(function (card) {
    card.addEventListener('click', function () { openCard(card); });
    card.addEventListener('keydown', function (e) {
      if (e.key === 'Enter' || e.key === ' ') {
        e.preventDefault();
        openCard(card);
      }
    });
  });

  var chips = document.querySelectorAll('[data-evt-filter]');
  var items = document.querySelectorAll('[data-evt-status]');
  var emptyMsg = document.getElementById('evtFilterEmpty');
  chips.forEach(function (chip) {
    chip.addEventListener('click', function () {
      var f = chip.getAttribute('data-evt-filter');
      chips.forEach(function (c) {
        c.classList.toggle('active', c === chip);
        c.setAttribute('aria-selected', c === chip ? 'true' : 'false');
      });
      var shown = 0;
      items.forEach(function (it) {
        var match = f === 'all' || it.getAttribute('data-evt-status') === f;
        it.hidden = !match;
        if (match) { shown++; }
      });
      if (emptyMsg) { emptyMsg.hidden = shown !== 0; }
    });
  });
});
</script>
<?php elseif ($activePage === 'transparency'): ?>
<main class="pub-page" id="transparency">
  <header class="pub-page-head">
    <div class="pub-container">
      <div class="pub-section-label">Financial Transparency</div>
      <h1 class="pub-section-title">Where our funds come from, and where they go.</h1>
      <p class="pub-section-sub">We believe in accountability. Our verified financial records are available for public review, showing every collection and expense approved by our audit process.</p>
    </div>
  </header>

  <section class="pub-section pub-section-alt">
    <div class="pub-container">
    <?php if ($finEnabled && $finData):
      if (!function_exists('fin_txn_table')) {
        function fin_txn_table(array $rows): void {
          if (!$rows) { echo '<div class="fin-empty"><i class="bi bi-inbox"></i>No verified entries to show yet.</div>'; return; }
          echo '<div class="pub-table-wrap fin-scroll"><table><thead><tr><th>Date</th><th>Description</th><th>Category</th><th class="fin-num">Amount</th></tr></thead><tbody>';
          foreach ($rows as $t) {
            $in = $t['transaction_type'] === 'Income';
            echo '<tr><td class="fin-date">' . e(date('M j, Y', strtotime($t['transaction_date']))) . '</td>';
            echo '<td><span class="fin-desc"><span class="fin-dot ' . ($in ? 'in' : 'out') . '"><i class="bi ' . ($in ? 'bi-arrow-down-left' : 'bi-arrow-up-right') . '"></i></span>' . e($t['description']) . '</span></td>';
            echo '<td><span class="fin-chip">' . e($t['cat']) . '</span></td>';
            echo '<td class="fin-num ' . ($in ? 'pub-pos' : 'pub-neg') . '">' . ($in ? '+' : '&minus;') . ' &#8369; ' . number_format((float)$t['amount'], 2) . '</td></tr>';
          }
          echo '</tbody></table></div>';
        }
      }
      $spentPct = $finData['income'] > 0 ? (int)min(100, round($finData['expense'] / $finData['income'] * 100)) : 0;
      $tabs = [];
      if (isset($finShow['monthly']))  $tabs['monthly']   = ['Monthly', 'bi-calendar3'];
      if (isset($finShow['category'])) $tabs['category']  = ['By Category', 'bi-pie-chart'];
      if ($finStatement)               $tabs['statement'] = ['Statement', 'bi-journal-text'];
      if ($finOrgFee)                  $tabs['orgfee']    = ['Org Fees', 'bi-people'];
      if (isset($finShow['income']))   $tabs['income']    = ['Income', 'bi-arrow-down-circle'];
      if (isset($finShow['expense']))  $tabs['expense']   = ['Expenses', 'bi-arrow-up-circle'];
      if (isset($finShow['transactions']) || isset($finShow['verified'])) $tabs['txns'] = ['Transactions', 'bi-receipt'];
      $firstTab = $tabs ? array_key_first($tabs) : null;

      $catIn = []; $catOut = []; $sumIn = 0.0; $sumOut = 0.0;
      foreach ($finCats as $c) {
        if ($c['transaction_type'] === 'Income') { $catIn[] = $c; $sumIn += (float)$c['total']; }
        else { $catOut[] = $c; $sumOut += (float)$c['total']; }
      }
      $maxM = 0.0;
      foreach ($finMonthly as $m) { $maxM = max($maxM, (float)$m['inc'], (float)$m['exp']); }
    ?>

    <div class="fin-trust">
      <span><i class="bi bi-patch-check-fill"></i> Verified records only</span>
      <span><i class="bi bi-shield-check"></i> Audit-approved</span>
      <span><i class="bi bi-eye-slash"></i> No individual student payments</span>
    </div>

    <?php if (isset($finShow['summary'])): ?>
    <div class="fin-hero">
      <div class="fin-grid">
        <div class="fin-stat fin-in">
          <div class="fin-ico"><i class="bi bi-arrow-down-left"></i></div>
          <div><div class="fin-val" style="color:#8fd9a8;">&#8369; <?= number_format($finData['income'], 2) ?></div><div class="fin-lab">Total Collections</div></div>
        </div>
        <div class="fin-stat fin-out">
          <div class="fin-ico"><i class="bi bi-arrow-up-right"></i></div>
          <div><div class="fin-val" style="color:#f0a35c;">&#8369; <?= number_format($finData['expense'], 2) ?></div><div class="fin-lab">Total Expenses</div></div>
        </div>
        <div class="fin-stat fin-net">
          <div class="fin-ico"><i class="bi bi-wallet2"></i></div>
          <div><div class="fin-val">&#8369; <?= number_format($finData['net'], 2) ?></div><div class="fin-lab">Remaining Balance</div></div>
        </div>
      </div>
      <div class="fin-meter">
        <div class="fin-meter-top"><span>Share of collections spent</span><strong><?= $spentPct ?>%</strong></div>
        <div class="fin-meter-bar"><span style="width:<?= $spentPct ?>%"></span></div>
      </div>
      <div class="fin-foot">Based on verified records as of <?= date('F j, Y') ?> &middot; <a href="<?= u('login.php') ?>" data-pg>Sign in for full reports</a></div>
    </div>
    <?php else: ?>
    <div class="fin-foot" style="color:#7a8699;margin-top:1rem;text-align:left;">Based on verified records as of <?= date('F j, Y') ?> &middot; <a href="<?= u('login.php') ?>" data-pg style="color:#0b1f3a;">Sign in for full reports</a></div>
    <?php endif; ?>

    <?php if ($tabs): ?>
    <div class="fin-tabs" role="tablist">
      <?php foreach ($tabs as $key => [$label, $icon]): ?>
      <button type="button" role="tab" class="fin-tab<?= $key === $firstTab ? ' active' : '' ?>" data-fin-tab="<?= e($key) ?>" aria-selected="<?= $key === $firstTab ? 'true' : 'false' ?>"><i class="bi <?= e($icon) ?>"></i> <?= e($label) ?></button>
      <?php endforeach; ?>
    </div>

    <?php if (isset($tabs['monthly'])): ?>
    <div class="fin-panel<?= $firstTab === 'monthly' ? ' active' : '' ?>" id="fin-monthly" role="tabpanel">
      <div class="fin-panel-head"><h3>Monthly Financial Report</h3><p>Income, expenses and net balance for the last 12 months with activity.</p></div>
      <?php if ($finMonthly): ?>
      <div class="pub-table-wrap fin-scroll"><table>
        <thead><tr><th>Month</th><th class="fin-num">Income</th><th class="fin-num">Expenses</th><th class="fin-num">Net</th></tr></thead>
        <tbody>
        <?php foreach ($finMonthly as $m): $net = $m['inc'] - $m['exp']; ?>
          <tr>
            <td style="font-weight:600;"><?= e(date('F Y', strtotime($m['ym'] . '-01'))) ?></td>
            <td class="fin-num pub-pos">&#8369; <?= number_format($m['inc'], 2) ?><div class="fin-bar"><span class="g" style="width:<?= $maxM > 0 ? round($m['inc'] / $maxM * 100) : 0 ?>%"></span></div></td>
            <td class="fin-num pub-neg">&#8369; <?= number_format($m['exp'], 2) ?><div class="fin-bar"><span class="o" style="width:<?= $maxM > 0 ? round($m['exp'] / $maxM * 100) : 0 ?>%"></span></div></td>
            <td class="fin-num" style="font-weight:700;color:<?= $net >= 0 ? '#0b1f3a' : '#dc3545' ?>;"><?= $net < 0 ? '&minus; ' : '' ?>&#8369; <?= number_format(abs($net), 2) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php else: ?><div class="fin-empty"><i class="bi bi-inbox"></i>No verified monthly activity yet.</div><?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if (isset($tabs['category'])): ?>
    <div class="fin-panel<?= $firstTab === 'category' ? ' active' : '' ?>" id="fin-category" role="tabpanel">
      <div class="fin-panel-head"><h3>Category-Based Report</h3><p>Where the funds came from and where they went.</p></div>
      <?php if ($finCats): ?>
      <div class="fin-cols">
        <div class="fin-card"><h4>Sources of income</h4>
          <?php foreach ($catIn as $c): $p = $sumIn > 0 ? round($c['total'] / $sumIn * 100) : 0; ?>
          <div class="fin-row"><div class="fin-row-top"><span><?= e($c['name']) ?> <small><?= $p ?>%</small></span><strong class="pub-pos">&#8369; <?= number_format($c['total'], 2) ?></strong></div><div class="fin-bar"><span class="g" style="width:<?= $p ?>%"></span></div></div>
          <?php endforeach; ?>
          <?php if (!$catIn): ?><div class="small text-muted">No verified income yet.</div><?php endif; ?>
        </div>
        <div class="fin-card"><h4>Where it was spent</h4>
          <?php foreach ($catOut as $c): $p = $sumOut > 0 ? round($c['total'] / $sumOut * 100) : 0; ?>
          <div class="fin-row"><div class="fin-row-top"><span><?= e($c['name']) ?> <small><?= $p ?>%</small></span><strong class="pub-neg">&#8369; <?= number_format($c['total'], 2) ?></strong></div><div class="fin-bar"><span class="o" style="width:<?= $p ?>%"></span></div></div>
          <?php endforeach; ?>
          <?php if (!$catOut): ?><div class="small text-muted">No verified expenses yet.</div><?php endif; ?>
        </div>
      </div>
      <?php else: ?><div class="fin-empty"><i class="bi bi-inbox"></i>No verified category data yet.</div><?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if (isset($tabs['statement'])): ?>
    <div class="fin-panel<?= $firstTab === 'statement' ? ' active' : '' ?>" id="fin-statement" role="tabpanel">
      <div class="fin-panel-head"><h3>Financial Statement &middot; <?= e($finStatement['year']) ?></h3><p>Beginning balance, this year's activity, and the ending balance.</p></div>
      <div class="fin-tiles">
        <div class="fin-tile"><small>Beginning balance</small><strong>&#8369; <?= number_format($finStatement['begin'], 2) ?></strong></div>
        <div class="fin-tile" style="border-left-color:#2fa36b;"><small>Total income</small><strong class="pub-pos">+ &#8369; <?= number_format($finStatement['income'], 2) ?></strong></div>
        <div class="fin-tile" style="border-left-color:#dc3545;"><small>Total expenses</small><strong class="pub-neg">&minus; &#8369; <?= number_format($finStatement['expense'], 2) ?></strong></div>
        <div class="fin-tile end"><small>Ending balance</small><strong>&#8369; <?= number_format($finStatement['end'], 2) ?></strong></div>
      </div>
    </div>
    <?php endif; ?>

    <?php if (isset($tabs['orgfee'])): ?>
    <div class="fin-panel<?= $firstTab === 'orgfee' ? ' active' : '' ?>" id="fin-orgfee" role="tabpanel">
      <div class="fin-panel-head"><h3>Organization Fee Report</h3><p>Totals only. Individual student payments are never shown publicly.</p></div>
      <div class="fin-tiles">
        <div class="fin-tile"><small>Verified payments</small><strong><?= number_format($finOrgFee['count']) ?></strong></div>
        <div class="fin-tile end"><small>Total collected</small><strong>&#8369; <?= number_format($finOrgFee['total'], 2) ?></strong></div>
      </div>
    </div>
    <?php endif; ?>

    <?php if (isset($tabs['income'])): ?>
    <div class="fin-panel<?= $firstTab === 'income' ? ' active' : '' ?>" id="fin-income" role="tabpanel">
      <div class="fin-panel-head"><h3>Income Report</h3><p>Latest verified income entries.</p></div>
      <?php fin_txn_table($finIncome); ?>
    </div>
    <?php endif; ?>

    <?php if (isset($tabs['expense'])): ?>
    <div class="fin-panel<?= $firstTab === 'expense' ? ' active' : '' ?>" id="fin-expense" role="tabpanel">
      <div class="fin-panel-head"><h3>Expense Report</h3><p>Latest verified expense entries.</p></div>
      <?php fin_txn_table($finExpense); ?>
    </div>
    <?php endif; ?>

    <?php if (isset($tabs['txns'])): ?>
    <div class="fin-panel<?= $firstTab === 'txns' ? ' active' : '' ?>" id="fin-txns" role="tabpanel">
      <div class="fin-panel-head"><h3>Verified Transactions</h3><p>The most recent records approved by our audit process.</p></div>
      <?php fin_txn_table($finTxns); ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>

    <script>
    (function () {
      var root = document.getElementById('transparency');
      if (!root) { return; }
      var tabs = root.querySelectorAll('[data-fin-tab]');
      var panels = root.querySelectorAll('.fin-panel');
      tabs.forEach(function (tab) {
        tab.addEventListener('click', function () {
          tabs.forEach(function (t) { t.classList.remove('active'); t.setAttribute('aria-selected', 'false'); });
          panels.forEach(function (p) { p.classList.remove('active'); });
          tab.classList.add('active');
          tab.setAttribute('aria-selected', 'true');
          var panel = document.getElementById('fin-' + tab.getAttribute('data-fin-tab'));
          if (panel) { panel.classList.add('active'); }
        });
      });
    })();
    </script>

    <?php else: ?>
    <div class="evt-empty mt-4">
      <div class="fw-semibold text-navy">Financial reports are being prepared</div>
      <div class="small">Our latest verified financial reports will be published here once approved. Thank you for your patience.</div>
    </div>
    <?php endif; ?>
    </div>
  </section>
</main>
<?php endif; ?>

<footer class="pub-footer">
  <div class="pub-container">
    <div class="pub-footer-grid">
      <div>
        <h5><?= e($org) ?></h5>
        <p><?= e($college) ?><br>Philippine Christian University, Dasmariñas Campus<br>Emilio Aguinaldo Highway, Dasmariñas City, Cavite</p>
        <div class="pub-footer-social">
          <a href="<?= e($fbUrl) ?>" target="_blank" rel="noopener" aria-label="Facebook"><i class="bi bi-facebook"></i></a>
          <a href="<?= e($igUrl) ?>" target="_blank" rel="noopener" aria-label="Instagram"><i class="bi bi-instagram"></i></a>
        </div>
      </div>
      <div>
        <h5>Quick Links</h5>
        <ul class="pub-footer-links">
          <li><a href="<?= $pageLink('about') ?>">About Us</a></li>
          <li><a href="<?= $pageLink('about') ?>#contacts">Contacts</a></li>
          <li><a href="<?= $pageLink('announcements') ?>">Announcements</a></li>
          <li><a href="<?= $pageLink('events') ?>">Events & Activities</a></li>
          <li><a href="<?= $pageLink('transparency') ?>">Financial Transparency</a></li>
        </ul>
      </div>
      <div>
        <h5>For Officers</h5>
        <ul class="pub-footer-links">
          <li><a href="<?= u('login.php') ?>" data-pg>Login to Dashboard</a></li>
          <li><a href="<?= u('login.php') ?>" data-pg>Manage Events</a></li>
          <li><a href="<?= u('login.php') ?>" data-pg>Publish Reports</a></li>
        </ul>
      </div>
    </div>
    <div class="pub-footer-bottom">
      <span>&copy; <?= date('Y') ?> <?= e($org) ?> &middot; <?= e($college) ?></span>
      <span>Powered by COI-Nnect &middot; Transparency &middot; Accountability &middot; Community</span>
    </div>
  </div>
</footer>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
(function () {
  var veil = document.getElementById('pgVeil');
  function leave() {
    if (!veil) return;
    veil.classList.remove('arrive');
    void veil.offsetWidth;
    veil.classList.add('on');
  }
  document.querySelectorAll('a[data-pg]').forEach(function (a) {
    a.addEventListener('click', function (e) {
      if (e.metaKey || e.ctrlKey || e.shiftKey || e.button !== 0 || a.target === '_blank') return;
      e.preventDefault();
      leave();
      var href = a.href;
      setTimeout(function () { window.location.href = href; }, 320);
    });
  });
  window.addEventListener('pageshow', function (e) {
    if (e.persisted && veil) { veil.classList.remove('on', 'signing'); }
  });
  var toggle = document.getElementById('pubMenuToggle');
  var menu = document.getElementById('pubMobileMenu');
  if (toggle && menu) {
    toggle.addEventListener('click', function () {
      menu.classList.toggle('show');
      document.body.style.overflow = menu.classList.contains('show') ? 'hidden' : '';
    });
    menu.querySelectorAll('a').forEach(function (a) {
      a.addEventListener('click', function () {
        menu.classList.remove('show');
        document.body.style.overflow = '';
      });
    });
  }
  var nav = document.getElementById('pubNav');
  function onScroll() {
    if (nav) nav.classList.toggle('scrolled', window.scrollY > 10);
  }
  window.addEventListener('scroll', onScroll, { passive: true });
  onScroll();
})();
</script>
</body>
</html>