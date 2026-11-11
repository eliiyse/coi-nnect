<?php
require_once __DIR__ . '/../includes/auth.php';
require_permission('system.manage');

$groups = [
    'organization' => [
        'title'  => 'Organization',
        'icon'   => 'bi-building',
        'hint'   => 'Shown in the dashboard branding and on every document letterhead.',
        'fields' => [
            'org_name'   => ['label' => 'Organization name', 'type' => 'text', 'ph' => 'e.g., Computer Society', 'col' => 8, 'required' => true],
            'org_abbrev' => ['label' => 'Abbreviation', 'type' => 'text', 'ph' => 'e.g., ComSoc', 'col' => 4],
            'college'    => ['label' => 'College', 'type' => 'text', 'ph' => 'e.g., College of Informatics', 'col' => 6],
            'university' => ['label' => 'University', 'type' => 'text', 'ph' => 'e.g., Philippine Christian University', 'col' => 6],
            'address'    => ['label' => 'Letterhead address', 'type' => 'textarea', 'ph' => 'Street, city, province', 'col' => 12, 'help' => 'Printed under the organization name. Line breaks are kept.'],
        ],
    ],
    'signatories' => [
        'title'  => 'Signatories',
        'icon'   => 'bi-pen',
        'hint'   => 'Pre-filled on generated compliance documents. You can still change them per document.',
        'fields' => [
            'signatory_name'     => ['label' => 'Default signatory name', 'type' => 'text', 'ph' => 'Full name', 'col' => 6],
            'signatory_position' => ['label' => 'Default signatory position', 'type' => 'text', 'ph' => 'e.g., President', 'col' => 6],
            'adviser_name'       => ['label' => 'Adviser name', 'type' => 'text', 'ph' => 'Full name', 'col' => 6],
        ],
    ],
    'term' => [
        'title'  => 'Term & attendance',
        'icon'   => 'bi-calendar-check',
        'hint'   => 'Controls the current term and when a student is marked Late.',
        'fields' => [
            'academic_year' => ['label' => 'Academic year', 'type' => 'text', 'ph' => '2026-2027', 'col' => 6, 'help' => 'Format: 2026-2027'],
            'grace_minutes' => ['label' => 'Grace period', 'type' => 'number', 'ph' => '15', 'col' => 6, 'suffix' => 'minutes', 'help' => 'Students who check in after this are marked Late.'],
        ],
    ],
];

$allowed = [];
foreach ($groups as $g) foreach ($g['fields'] as $k => $f) $allowed[$k] = $f;

$logoLeft  = u('assets/img/coi.png');
$logoRight = u('assets/img/comsoc.png');

$s = settings();
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $posted = [];
    foreach ($allowed as $k => $f) {
        $v = $_POST['settings'][$k] ?? ($s[$k] ?? '');
        $posted[$k] = is_string($v) ? trim($v) : '';
    }
    if ($posted['org_name'] === '') $errors['org_name'] = 'Organization name is required.';
    if ($posted['academic_year'] !== '' && !preg_match('/^\d{4}-\d{4}$/', $posted['academic_year'])) $errors['academic_year'] = 'Academic year must look like 2026-2027.';
    if ($posted['grace_minutes'] !== '' && (!ctype_digit($posted['grace_minutes']) || (int)$posted['grace_minutes'] > 180)) $errors['grace_minutes'] = 'Use a whole number from 0 to 180.';

    if ($errors) {
        $s = array_merge($s, $posted);
    } else {
        $st = db()->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)');
        foreach ($posted as $k => $v) $st->execute([$k, $v]);
        log_activity('Updated system settings', 'System', 0, 'Organization and system settings updated.');
        flash('success', 'Settings saved.');
        redirect(u('system/settings.php'));
    }
}

$errorGroups = [];
foreach ($groups as $gk => $g) foreach ($g['fields'] as $k => $f) if (isset($errors[$k])) $errorGroups[$gk] = true;

$page_title = 'System Settings';
require_once __DIR__ . '/../includes/header.php';
?>
<style>
.st-aside { position: sticky; top: 84px; }
.st-section { scroll-margin-top: 90px; }
.st-sec-head { display: flex; align-items: center; gap: .85rem; padding: 1rem 1.25rem; border-bottom: 1px solid #eef0f4; background: #fff; border-radius: .75rem .75rem 0 0; }
.st-sec-ic { width: 36px; height: 36px; min-width: 36px; border-radius: 10px; background: rgba(242,140,40,.13); color: #d97a1a; display: flex; align-items: center; justify-content: center; font-size: 1.05rem; }
.st-sec-title { font-size: .92rem; font-weight: 700; color: #0b1f3a; line-height: 1.2; }
.st-sec-hint { font-size: .76rem; color: #7a8699; margin-top: .15rem; line-height: 1.35; }
.st-sec-body { padding: 1.25rem; }
.st-field .form-control, .st-field .input-group-text { transition: border-color .15s ease, box-shadow .15s ease, background-color .15s ease; }
.st-field.st-changed .form-control { border-color: #f28c28; background-color: #fffaf4; }
.st-field .form-control:focus { border-color: #f28c28; box-shadow: 0 0 0 .2rem rgba(242,140,40,.18); }
.st-field .input-group-text { background: #f6f8fb; color: #7a8699; font-size: .78rem; }
.st-field .form-label { color: #0e1a2e; margin-bottom: .35rem; }
.st-nav { padding: .45rem; }
.st-nav a { display: flex; align-items: center; gap: .7rem; padding: .5rem .6rem; border-radius: 9px; font-size: .83rem; font-weight: 500; color: #0e1a2e; text-decoration: none; transition: background .12s ease, color .12s ease; }
.st-nav a:hover { background: #f3f5f9; }
.st-nav a.active { background: rgba(242,140,40,.12); color: #0b1f3a; font-weight: 700; }
.st-nav a .st-nav-ic { width: 28px; height: 28px; min-width: 28px; border-radius: 8px; background: #f3f5f9; color: #34425a; display: flex; align-items: center; justify-content: center; font-size: .85rem; }
.st-nav a.active .st-nav-ic { background: #f28c28; color: #0b1f3a; }
.st-nav a .st-dot { margin-left: auto; width: 8px; height: 8px; border-radius: 50%; background: #c8372d; display: none; }
.st-nav a.has-error .st-dot { display: block; }
.st-sheet { background: #fff; border: 1px solid #e6e9ef; border-radius: 10px; padding: 1.25rem 1.1rem 1rem; box-shadow: 0 6px 18px rgba(11,31,58,.06); }
.st-sheet-head { text-align: center; }
.st-brand { display: flex; align-items: center; justify-content: space-between; gap: .6rem; }
.st-logo { width: 46px; height: 46px; min-width: 46px; object-fit: contain; }
.st-lh { flex: 1; min-width: 0; }
.st-org { font-weight: 800; color: #0b1f3a; font-size: .95rem; line-height: 1.25; word-break: break-word; }
.st-col, .st-uni { font-size: .78rem; color: #34425a; margin-top: .15rem; }
.st-addr { font-size: .7rem; color: #7a8699; margin-top: .35rem; white-space: pre-line; }
.st-rule { height: 3px; background: #f28c28; border-radius: 2px; margin: .9rem auto 1rem; width: 48px; }
.st-lines span { display: block; height: 6px; border-radius: 3px; background: #eef0f4; margin-bottom: .45rem; }
.st-lines span:nth-child(1) { width: 92%; }
.st-lines span:nth-child(2) { width: 100%; }
.st-lines span:nth-child(3) { width: 74%; }
.st-sign { margin-top: 1.25rem; width: 62%; }
.st-sign-line { border-top: 1px solid #0e1a2e; padding-top: .3rem; }
.st-sign-name { font-size: .74rem; font-weight: 700; color: #0e1a2e; min-height: 1em; }
.st-sign-pos { font-size: .68rem; color: #7a8699; min-height: 1em; }
.st-chip-row { display: flex; flex-wrap: wrap; gap: .5rem; }
.st-chip { display: inline-flex; align-items: center; gap: .4rem; padding: .35rem .65rem; border-radius: 999px; background: #f3f5f9; color: #0b1f3a; font-size: .76rem; font-weight: 600; }
.st-chip i { color: #d97a1a; }
.st-savebar { position: sticky; bottom: 1rem; z-index: 5; display: flex; align-items: center; gap: .6rem; padding: .7rem .9rem; background: rgba(255,255,255,.96); backdrop-filter: blur(6px); border: 1px solid #e6e9ef; border-radius: 12px; box-shadow: 0 10px 28px rgba(11,31,58,.14); }
.st-state { font-size: .8rem; color: #7a8699; display: flex; align-items: center; gap: .4rem; }
.st-state.dirty { color: #0e1a2e; font-weight: 600; }
@media (max-width: 991.98px) { .st-aside { position: static; } }
</style>

<?php if ($errors): ?>
<div class="alert alert-danger small py-2 d-flex gap-2 align-items-start" role="alert">
  <i class="bi bi-exclamation-triangle mt-1"></i>
  <div>
    <div class="fw-semibold">Please fix the following before saving:</div>
    <?php foreach ($errors as $er): ?><div><?= e($er) ?></div><?php endforeach; ?>
  </div>
</div>
<?php endif; ?>

<form method="post" id="settingsForm" novalidate>
  <?= csrf_field() ?>
  <div class="row g-3">
    <div class="col-lg-8">
      <?php foreach ($groups as $gk => $g): ?>
      <div class="card section-card mb-3 st-section" id="sec-<?= e($gk) ?>" data-st-section="<?= e($gk) ?>">
        <div class="st-sec-head">
          <span class="st-sec-ic"><i class="bi <?= e($g['icon']) ?>"></i></span>
          <div class="min-w-0">
            <div class="st-sec-title"><?= e($g['title']) ?></div>
            <div class="st-sec-hint"><?= e($g['hint']) ?></div>
          </div>
        </div>
        <div class="st-sec-body">
          <div class="row g-3">
            <?php foreach ($g['fields'] as $k => $f):
              $val = $s[$k] ?? '';
              $err = $errors[$k] ?? null;
              $cls = 'form-control form-control-sm' . ($err ? ' is-invalid' : '');
              $col = (int)$f['col'];
            ?>
            <div class="col-12 col-md-<?= $col ?> st-field">
              <label class="form-label small fw-semibold" for="set_<?= e($k) ?>"><?= e($f['label']) ?><?= !empty($f['required']) ? ' <span class="text-danger">*</span>' : '' ?></label>
              <?php if ($f['type'] === 'textarea'): ?>
              <textarea id="set_<?= e($k) ?>" class="<?= $cls ?>" rows="3" name="settings[<?= e($k) ?>]" placeholder="<?= e($f['ph']) ?>"><?= e($val) ?></textarea>
              <?php if ($err): ?><div class="invalid-feedback"><?= e($err) ?></div><?php endif; ?>
              <?php elseif ($f['type'] === 'number'): ?>
              <div class="input-group input-group-sm has-validation">
                <input type="number" id="set_<?= e($k) ?>" class="<?= $cls ?>" name="settings[<?= e($k) ?>]" value="<?= e($val) ?>" min="0" max="180" step="1" inputmode="numeric" placeholder="<?= e($f['ph']) ?>">
                <span class="input-group-text"><?= e($f['suffix'] ?? '') ?></span>
                <?php if ($err): ?><div class="invalid-feedback"><?= e($err) ?></div><?php endif; ?>
              </div>
              <?php else: ?>
              <input type="text" id="set_<?= e($k) ?>" class="<?= $cls ?>" name="settings[<?= e($k) ?>]" value="<?= e($val) ?>" placeholder="<?= e($f['ph']) ?>" autocomplete="off"<?= !empty($f['required']) ? ' required' : '' ?><?= $k === 'academic_year' ? ' maxlength="9" inputmode="numeric"' : '' ?>>
              <?php if ($err): ?><div class="invalid-feedback"><?= e($err) ?></div><?php endif; ?>
              <?php endif; ?>
              <?php if (!empty($f['help'])): ?><div class="form-text xsmall"><?= e($f['help']) ?></div><?php endif; ?>
            </div>
            <?php endforeach; ?>
          </div>
        </div>
      </div>
      <?php endforeach; ?>

      <div class="st-savebar">
        <span class="st-state" id="setState"><i class="bi bi-check2-circle"></i>All changes saved</span>
        <button type="reset" class="btn btn-light btn-sm ms-auto" id="setReset">Discard</button>
        <button type="submit" class="btn btn-orange btn-sm" id="setSave" disabled><i class="bi bi-check-lg me-1"></i>Save settings</button>
      </div>
    </div>

    <div class="col-lg-4">
      <div class="st-aside">
        <div class="card section-card mb-3">
          <div class="st-nav" id="stNav">
            <?php foreach ($groups as $gk => $g): ?>
            <a href="#sec-<?= e($gk) ?>" data-st-link="<?= e($gk) ?>" class="<?= isset($errorGroups[$gk]) ? 'has-error' : '' ?>">
              <span class="st-nav-ic"><i class="bi <?= e($g['icon']) ?>"></i></span><?= e($g['title']) ?><span class="st-dot"></span>
            </a>
            <?php endforeach; ?>
          </div>
        </div>

        <div class="card section-card mb-3">
          <div class="card-header d-flex align-items-center"><i class="bi bi-file-earmark-text me-2 text-orange"></i><strong>Letterhead preview</strong></div>
          <div class="card-body">
            <div class="st-sheet">
              <div class="st-sheet-head">
                <div class="st-brand">
                  <img class="st-logo" src="<?= e($logoLeft) ?>" alt="" onerror="this.style.visibility='hidden'">
                  <div class="st-lh">
                    <div class="st-org" id="pvOrg"></div>
                    <div class="st-col" id="pvCol"></div>
                    <div class="st-uni" id="pvUni"></div>
                    <div class="st-addr" id="pvAddr"></div>
                  </div>
                  <img class="st-logo" src="<?= e($logoRight) ?>" alt="" onerror="this.style.visibility='hidden'">
                </div>
                <div class="st-rule"></div>
              </div>
              <div class="st-lines"><span></span><span></span><span></span></div>
              <div class="st-sign">
                <div class="st-sign-line">
                  <div class="st-sign-name" id="pvSig"></div>
                  <div class="st-sign-pos" id="pvPos"></div>
                </div>
              </div>
            </div>
            <div class="small text-muted mt-3"><i class="bi bi-info-circle me-1"></i>Updates as you type.</div>
          </div>
        </div>

        <div class="card section-card">
          <div class="card-header d-flex align-items-center"><i class="bi bi-calendar-check me-2 text-orange"></i><strong>Current term</strong></div>
          <div class="card-body">
            <div class="st-chip-row">
              <span class="st-chip"><i class="bi bi-mortarboard"></i><span id="pvYear"></span></span>
              <span class="st-chip"><i class="bi bi-clock"></i><span id="pvGrace"></span></span>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</form>

<script>
(function () {
  var form = document.getElementById('settingsForm'),
      save = document.getElementById('setSave'),
      state = document.getElementById('setState'),
      fields = Array.prototype.slice.call(form.querySelectorAll('[name^="settings["]')),
      initial = fields.map(function (f) { return f.value; }),
      forced = <?= $errors ? 'true' : 'false' ?>;

  function val(k) {
    var el = form.querySelector('[name="settings[' + k + ']"]');
    return el ? el.value.trim() : '';
  }

  function put(id, text, fallback) {
    var el = document.getElementById(id), v = text || fallback || '';
    el.textContent = v;
    el.style.display = v ? '' : 'none';
  }

  function preview() {
    put('pvOrg', val('org_name'), 'Organization name');
    put('pvCol', val('college'));
    put('pvUni', val('university'));
    put('pvAddr', val('address'));
    put('pvSig', val('signatory_name'), 'Signatory name');
    put('pvPos', val('signatory_position'), 'Position');
    put('pvYear', val('academic_year') ? 'A.Y. ' + val('academic_year') : 'No academic year');
    var g = val('grace_minutes');
    put('pvGrace', g === '' ? 'No grace period' : 'Late after ' + g + ' min');
  }

  function changedCount() {
    return fields.filter(function (f, i) { return f.value !== initial[i]; }).length;
  }

  function refresh() {
    var n = changedCount(), d = forced || n > 0;
    fields.forEach(function (f, i) {
      f.closest('.st-field').classList.toggle('st-changed', f.value !== initial[i]);
    });
    save.disabled = !d;
    state.classList.toggle('dirty', d);
    state.innerHTML = d
      ? '<i class="bi bi-circle-fill text-warning" style="font-size:.5rem"></i>' + (n ? n + (n === 1 ? ' unsaved change' : ' unsaved changes') : 'Review and save')
      : '<i class="bi bi-check2-circle"></i>All changes saved';
    preview();
  }

  form.addEventListener('input', function (e) {
    forced = false;
    if (e.target.classList) e.target.classList.remove('is-invalid');
    refresh();
  });
  form.addEventListener('reset', function () {
    forced = false;
    setTimeout(function () {
      Array.prototype.forEach.call(form.querySelectorAll('.is-invalid'), function (el) { el.classList.remove('is-invalid'); });
      refresh();
    }, 0);
  });
  form.addEventListener('submit', function () {
    form.dataset.submitting = '1';
    save.innerHTML = '<span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>Saving';
    setTimeout(function () { save.disabled = true; }, 0);
  });
  window.addEventListener('beforeunload', function (e) {
    if ((forced || changedCount() > 0) && !form.dataset.submitting) { e.preventDefault(); e.returnValue = ''; }
  });

  var links = Array.prototype.slice.call(document.querySelectorAll('[data-st-link]')),
      sections = Array.prototype.slice.call(document.querySelectorAll('[data-st-section]'));

  function activate(key) {
    links.forEach(function (a) { a.classList.toggle('active', a.getAttribute('data-st-link') === key); });
  }

  links.forEach(function (a) {
    a.addEventListener('click', function (e) {
      e.preventDefault();
      var t = document.getElementById('sec-' + a.getAttribute('data-st-link'));
      if (t) t.scrollIntoView({ behavior: 'smooth', block: 'start' });
      activate(a.getAttribute('data-st-link'));
    });
  });

  if ('IntersectionObserver' in window) {
    var io = new IntersectionObserver(function (entries) {
      entries.forEach(function (en) { if (en.isIntersecting) activate(en.target.getAttribute('data-st-section')); });
    }, { rootMargin: '-15% 0px -70% 0px' });
    sections.forEach(function (s) { io.observe(s); });
  }

  var firstInvalid = form.querySelector('.is-invalid');
  if (firstInvalid) firstInvalid.focus();
  activate(sections.length ? sections[0].getAttribute('data-st-section') : '');
  refresh();
})();
</script>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>