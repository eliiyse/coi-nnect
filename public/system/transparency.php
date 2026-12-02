<?php
require_once __DIR__ . '/../../src/auth.php';
require_permission('system.manage');

 $PUBLISHABLE = [
    'summary'      => ['Income & Expense Summary', 'Total income, total expenses, and net balance.'],
    'monthly'      => ['Monthly Financial Report', 'Month-by-month income, expenses, and net balance.'],
    'category'     => ['Category-Based Report',    'Where the funds came from and where they went.'],
    'statement'    => ['Financial Statement',      'Beginning balance, activity, and ending balance.'],
    'orgfee'       => ['Organization Fee Report',  'Org fee collection versus expected per semester.'],
    'income'       => ['Income Report',            'Detailed list of income transactions.'],
    'expense'      => ['Expense Report',           'Detailed list of expense transactions.'],
    'transactions' => ['Transaction Report',       'All transactions within the selected period.'],
    'verified'     => ['Verified Transactions',    'Audited and verified records only.'],
    'pending'      => ['Pending Verification',     'Transactions awaiting verification.'],
    'audit'        => ['Audit Report',             'The verification trail of every transaction.'],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'dismiss_banner') {
    verify_csrf();
    db()->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
       ->execute(['semester_banner', '']);
    redirect(u('dashboard.php'));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_settings') {
    verify_csrf();
    $enabled = isset($_POST['enabled']) ? '1' : '0';
    $publicEnabled = isset($_POST['public_enabled']) ? '1' : '0';
    $picked = array_values(array_intersect($_POST['reports'] ?? [], array_keys($PUBLISHABLE)));
    $st = db()->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
    $st->execute(['transparency_enabled', $enabled]);
    $st->execute(['transparency_reports', implode(',', $picked)]);
    $st->execute(['public_finance_enabled', $publicEnabled]);
    log_activity('Updated transparency settings', 'System', 0,
        'Student transparency ' . ($enabled === '1' ? 'enabled' : 'disabled') .
        ($publicEnabled === '1' ? ', public website display ON' : ', public website display OFF') .
        ' — ' . ($picked ? count($picked) . ' report(s) selected' : 'all reports'));
    flash('success', 'Transparency settings saved.');
    redirect(u('system/transparency.php'));
}

 $enabled = setting('transparency_enabled') === '1';
 $publicEnabled = setting('public_finance_enabled') === '1';
 $allowed = array_filter(array_map('trim', explode(',', (string)setting('transparency_reports', 'summary,monthly,orgfee'))));
 $page_title = 'Transparency Settings';
require_once __DIR__ . '/../../src/header.php';
?>
<style>
.tp-intro { font-size:.88rem; color:#5b6b84; max-width:720px; margin-bottom:1.5rem; line-height:1.55; }
.tp-switch { height:100%; background:#fff; border:1px solid #e3e6ea; border-radius:14px; padding:1.25rem 1.35rem; display:flex; flex-direction:column; gap:.35rem; transition:border-color .15s; }
.tp-switch.is-on { border-color:#f2c48f; }
.tp-switch-top { display:flex; align-items:center; justify-content:space-between; margin-bottom:.5rem; }
.tp-ico { width:42px; height:42px; border-radius:11px; background:#fff3e4; color:#e8892a; display:inline-flex; align-items:center; justify-content:center; font-size:1.2rem; }
.tp-toggle { padding:0; margin:0; min-height:0; }
.tp-toggle .form-check-input { margin:0; float:none; width:2.7em; height:1.45em; cursor:pointer; }
.tp-toggle .form-check-input:checked { background-color:#f28c28; border-color:#f28c28; }
.tp-toggle .form-check-input:focus { box-shadow:0 0 0 .2rem rgba(242,140,40,.2); border-color:#f28c28; }
.tp-switch-title { font-size:1rem; font-weight:700; color:#0b1f3a; cursor:pointer; margin:0; }
.tp-switch-desc { font-size:.8rem; color:#6b7a90; line-height:1.55; flex:1; }
.tp-switch-state { margin-top:.6rem; }
.tp-card .card-body { padding:1.25rem 1.35rem; }
.tp-hint { display:flex; gap:.55rem; align-items:flex-start; background:#f6f8fb; border-radius:10px; padding:.7rem .9rem; font-size:.78rem; color:#5b6b84; margin-bottom:1.1rem; line-height:1.5; }
.tp-hint i { color:#e8892a; margin-top:.1rem; }
#reportList { transition:opacity .15s; }
.tp-tile { position:relative; display:block; height:100%; margin:0; cursor:pointer; }
.tp-tile input { position:absolute; opacity:0; pointer-events:none; }
.tp-tile-body { height:100%; display:flex; gap:.75rem; align-items:flex-start; padding:.85rem .95rem; border:1.5px solid #e3e6ea; border-radius:11px; background:#fff; transition:border-color .15s, background-color .15s; }
.tp-tile-body strong { display:block; font-size:.84rem; color:#0b1f3a; line-height:1.3; }
.tp-tile-body small { display:block; font-size:.74rem; color:#7a8699; line-height:1.4; margin-top:.15rem; }
.tp-check { flex:0 0 auto; width:20px; height:20px; border-radius:6px; border:1.5px solid #cfd6e2; display:inline-flex; align-items:center; justify-content:center; color:transparent; font-size:.8rem; margin-top:.05rem; background:#fff; }
.tp-tile:hover .tp-tile-body { border-color:#cfd6e2; }
.tp-tile input:checked + .tp-tile-body { border-color:#f28c28; background:#fff8f0; }
.tp-tile input:checked + .tp-tile-body .tp-check { background:#f28c28; border-color:#f28c28; color:#fff; }
.tp-tile input:focus-visible + .tp-tile-body { box-shadow:0 0 0 .2rem rgba(242,140,40,.25); }
.tp-tile input:disabled + .tp-tile-body { cursor:not-allowed; }
.tp-rule { display:flex; gap:.75rem; padding:.7rem 0; border-bottom:1px solid #eef0f4; font-size:.8rem; color:#5b6b84; line-height:1.5; }
.tp-rule:last-child { border-bottom:0; padding-bottom:0; }
.tp-rule:first-child { padding-top:0; }
.tp-rule-tag { flex:0 0 76px; }
.tp-rule-tag .badge { width:100%; font-size:.66rem; letter-spacing:.02em; }
.tp-list { list-style:none; margin:0; padding:0; }
.tp-list li { display:flex; gap:.6rem; align-items:flex-start; font-size:.8rem; color:#5b6b84; padding:.4rem 0; line-height:1.5; }
.tp-list i { color:#198754; margin-top:.15rem; }
.tp-rec { margin-top:1rem; padding:.8rem .95rem; border-radius:10px; background:#fff8f0; border:1px solid #f6dcbc; font-size:.78rem; color:#7a5a2e; line-height:1.5; }
.tp-bar { position:sticky; bottom:0; z-index:5; display:flex; align-items:center; justify-content:flex-end; gap:.75rem; margin:1.5rem -1rem -1rem; padding:.85rem 1.25rem; background:rgba(255,255,255,.96); border-top:1px solid #e3e6ea; backdrop-filter:blur(6px); }
.tp-bar-note { margin-right:auto; font-size:.76rem; color:#7a8699; }
@media (min-width:992px) { .tp-bar { margin:1.5rem -1.5rem -1.5rem; padding:.85rem 1.5rem; } }
</style>

<form method="post" id="transForm">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="save_settings">

  <p class="tp-intro">Choose what students and the public can see about the organization's finances. Only verified records are ever displayed, and officers with full Finance access are never affected by these settings.</p>

  <div class="row g-4">
    <div class="col-xl-8">
      <div class="row g-4 mb-4">
        <div class="col-md-6">
          <div class="tp-switch<?= $enabled ? ' is-on' : '' ?>" id="masterCard">
            <div class="tp-switch-top">
              <span class="tp-ico"><i class="bi bi-mortarboard"></i></span>
              <div class="form-check form-switch tp-toggle">
                <input class="form-check-input" type="checkbox" role="switch" id="masterSwitch" name="enabled" <?= $enabled ? 'checked' : '' ?>>
              </div>
            </div>
            <label class="tp-switch-title" for="masterSwitch">Publish reports to students</label>
            <div class="tp-switch-desc">Master switch. When off, students see nothing. When on, they see the reports ticked below.</div>
            <div class="tp-switch-state"><?= $enabled
                ? '<span class="badge badge-soft-success rounded-pill">ON &middot; students see ticked reports</span>'
                : '<span class="badge badge-soft-danger rounded-pill">OFF &middot; hidden from students</span>' ?></div>
          </div>
        </div>
        <div class="col-md-6">
          <div class="tp-switch<?= $publicEnabled ? ' is-on' : '' ?>" id="pubCard">
            <div class="tp-switch-top">
              <span class="tp-ico"><i class="bi bi-globe2"></i></span>
              <div class="form-check form-switch tp-toggle">
                <input class="form-check-input" type="checkbox" role="switch" id="pubSwitch" name="public_enabled" <?= $publicEnabled ? 'checked' : '' ?>>
              </div>
            </div>
            <label class="tp-switch-title" for="pubSwitch">Show on public website</label>
            <div class="tp-switch-desc">Shows total collections, expenses, remaining balance and recent verified transactions on the public landing page. No login needed, and no individual student payments are shown.</div>
            <div class="tp-switch-state"><?= $publicEnabled
                ? '<span class="badge badge-soft-success rounded-pill">Public display ON</span>'
                : '<span class="badge badge-soft-secondary rounded-pill">Public display OFF</span>' ?></div>
          </div>
        </div>
      </div>

      <div class="card section-card tp-card">
        <div class="card-header">
          <i class="bi bi-file-earmark-bar-graph me-2 text-orange"></i><strong>Reports Students Can View</strong>
          <span class="ms-auto d-flex gap-2">
            <button type="button" class="btn btn-light border btn-sm" id="tickAll">Tick all</button>
            <button type="button" class="btn btn-light border btn-sm" id="tickNone">Clear</button>
          </span>
        </div>
        <div class="card-body">
          <div class="tp-hint"><i class="bi bi-info-circle"></i><span>Unticked reports are blocked even by direct URL. If the master switch is on and nothing is ticked, students can view all reports.</span></div>
          <div class="row g-3" id="reportList">
            <?php foreach ($PUBLISHABLE as $key => [$label, $desc]): ?>
            <div class="col-md-6">
              <label class="tp-tile" for="rep_<?= $key ?>">
                <input type="checkbox" name="reports[]" value="<?= $key ?>" id="rep_<?= $key ?>" <?= in_array($key, $allowed, true) ? 'checked' : '' ?>>
                <span class="tp-tile-body">
                  <span class="tp-check"><i class="bi bi-check-lg"></i></span>
                  <span><strong><?= e($label) ?></strong><small><?= e($desc) ?></small></span>
                </span>
              </label>
            </div>
            <?php endforeach; ?>
          </div>
        </div>
      </div>
    </div>

    <div class="col-xl-4">
      <div class="card section-card tp-card mb-4">
        <div class="card-header"><i class="bi bi-diagram-3 me-2 text-orange"></i><strong>How It Works</strong></div>
        <div class="card-body">
          <div class="tp-rule">
            <div class="tp-rule-tag"><span class="badge badge-soft-danger rounded-pill">Switch OFF</span></div>
            <div>Students and public visitors cannot view any financial report.</div>
          </div>
          <div class="tp-rule">
            <div class="tp-rule-tag"><span class="badge badge-soft-success rounded-pill">ON + ticked</span></div>
            <div>Students see exactly the ticked reports in <em>Our Finances</em>.</div>
          </div>
          <div class="tp-rule">
            <div class="tp-rule-tag"><span class="badge badge-soft-primary rounded-pill">ON + none</span></div>
            <div>Students can view <strong>all</strong> reports.</div>
          </div>
          <div class="tp-rule">
            <div class="tp-rule-tag"><span class="badge badge-soft-secondary rounded-pill">Public</span></div>
            <div>Controls the summary totals on the landing page (<code>index.php</code>). It works independently, so you can show public totals while keeping detailed reports behind login.</div>
          </div>
          <div class="tp-rec"><strong>Recommended:</strong> master switch on, public display on, and the first five aggregate reports ticked.</div>
        </div>
      </div>

      <div class="card section-card tp-card">
        <div class="card-header"><i class="bi bi-shield-lock me-2 text-orange"></i><strong>Privacy Protections</strong></div>
        <div class="card-body">
          <ul class="tp-list">
            <li><i class="bi bi-check-circle-fill"></i><span>Only <strong>verified</strong> financial data is ever displayed (admin and audit approved).</span></li>
            <li><i class="bi bi-check-circle-fill"></i><span>The public page shows only <strong>aggregate totals</strong>, never individual student payments.</span></li>
            <li><i class="bi bi-check-circle-fill"></i><span>Students cannot see other students' payment status.</span></li>
            <li><i class="bi bi-check-circle-fill"></i><span>No bank details, passwords, or personal contact information is exposed.</span></li>
            <li><i class="bi bi-check-circle-fill"></i><span>All admin actions are logged in Activity Logs.</span></li>
          </ul>
        </div>
      </div>
    </div>
  </div>

  <div class="tp-bar">
    <span class="tp-bar-note d-none d-md-inline"><i class="bi bi-info-circle me-1"></i>Changes apply as soon as you save.</span>
    <button class="btn btn-orange px-4"><i class="bi bi-check-lg"></i> Save Settings</button>
  </div>
</form>

<script>
(function () {
  var master = document.getElementById('masterSwitch');
  var pubSwitch = document.getElementById('pubSwitch');
  var list = document.getElementById('reportList');
  var masterCard = document.getElementById('masterCard');
  var pubCard = document.getElementById('pubCard');

  function sync() {
    list.classList.toggle('opacity-50', !master.checked);
    list.querySelectorAll('input[type=checkbox]').forEach(function (c) {
      c.disabled = !master.checked;
    });
    masterCard.classList.toggle('is-on', master.checked);
    pubCard.classList.toggle('is-on', pubSwitch.checked);
  }

  if (pubSwitch && !master.checked) {
    pubSwitch.checked = false;
    pubSwitch.disabled = true;
  }
  if (master.checked && pubSwitch) {
    pubSwitch.disabled = false;
  }

  master.addEventListener('change', function () {
    if (!master.checked && pubSwitch) {
      pubSwitch.checked = false;
      pubSwitch.disabled = true;
    } else if (pubSwitch) {
      pubSwitch.disabled = false;
    }
    sync();
  });

  pubSwitch.addEventListener('change', sync);

  sync();

  document.getElementById('tickAll').addEventListener('click', function () {
    if (!master.checked) return;
    list.querySelectorAll('input[type=checkbox]').forEach(function (c) { c.checked = true; });
  });

  document.getElementById('tickNone').addEventListener('click', function () {
    if (!master.checked) return;
    list.querySelectorAll('input[type=checkbox]').forEach(function (c) { c.checked = false; });
  });
})();
</script>
<?php require_once __DIR__ . '/../../src/footer.php'; ?>