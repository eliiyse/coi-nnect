<?php
require_once __DIR__ . '/../../src/auth.php';
require_permission('compliance.manage');

$templates = rows("SELECT t.id, t.template_name, t.doc_type, v.version_number, v.body_template
                   FROM compliance_templates t
                   JOIN template_versions v ON v.id = (
                       SELECT id FROM template_versions WHERE template_id = t.id AND approval_status='Approved' ORDER BY id DESC LIMIT 1)
                   WHERE t.status='Approved' ORDER BY t.template_name");

$tplId = (int)($_GET['tpl'] ?? $_POST['template_id'] ?? 0);
$tpl = $templates[0] ?? null;
foreach ($templates as $t) if ((int)$t['id'] === $tplId) $tpl = $t;
$tplId = (int)($tpl['id'] ?? 0);

$s = settings();
$pick = fn($k, $d) => trim($s[$k] ?? '') !== '' ? trim($s[$k]) : $d;
$orgName = $pick('org_name', 'Computer Society (ComSoc)');
$fonts = doc_fonts();
$papers = paper_sizes();
$fontKey = $_POST['doc_font'] ?? $_GET['font'] ?? 'georgia';
$fontKey = isset($fonts[$fontKey]) ? $fontKey : 'georgia';
$paperKey = $_POST['paper_size'] ?? $_GET['paper'] ?? 'a4';
$paperKey = isset($papers[$paperKey]) ? $paperKey : 'a4';
$adviser = $s['adviser_name'] ?? '';
$defaults = [
    'date' => date('F j, Y'), 'recipient' => '', 'position' => '',
    'department' => $pick('college', 'College of Informatics'),
    'organization' => $orgName, 'subject' => '', 'body' => '',
    'event_name' => '', 'event_date' => '', 'event_time' => '', 'venue' => '',
    'signatory' => $s['signatory_name'] ?? '',
    'signatory_position' => $pick('signatory_position', 'President, ' . $orgName),
    'signatory2' => '', 'signatory_position2' => '',
    'adviser' => $adviser,
    'adviser_position' => $adviser !== '' ? 'Adviser, ' . $orgName : '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'generate' && $tpl) {
    verify_csrf();
    $f = $defaults;
    foreach ($defaults as $k => $v) if (isset($_POST[$k])) $f[$k] = trim($_POST[$k]);
    if ($f['position'] !== '' && !preg_match('/^through\b/i', $f['position'])) $f['position'] = 'Through: ' . $f['position'];
    if ($f['recipient'] === '' && $f['event_name'] === '') {
        flash('danger', 'Please fill in at least the recipient or the event details.');
        redirect(u('compliance/create_document.php?tpl=' . $tplId . '&paper=' . $paperKey . '&font=' . $fontKey));
    }
    $version = row("SELECT id FROM template_versions WHERE template_id=? AND approval_status='Approved' ORDER BY id DESC LIMIT 1", [$tplId]);
    db()->prepare('INSERT INTO generated_documents (template_id, version_id, title, fields, student_id, generated_by) VALUES (?,?,?,?,?,?)')
       ->execute([$tplId, $version['id'],
                  $tpl['template_name'] . ' - ' . ($f['recipient'] !== '' ? $f['recipient'] : $f['event_name']),
                  json_encode($f + ['paper_size' => $paperKey, 'doc_font' => $fontKey], JSON_UNESCAPED_UNICODE),
                  (int)($_POST['student_id'] ?? 0) ?: null, $_SESSION['user_id']]);
    $gid = (int)db()->lastInsertId();
    log_activity('Generated document', 'Compliance', $gid, $tpl['template_name'] . ' (' . $papers[$paperKey]['label'] . ', ' . $fonts[$fontKey][0] . ')');
    flash('success', 'Document generated successfully.');
    redirect(u('compliance/generated.php?view=' . $gid));
}

$students = rows('SELECT id, student_id, first_name, last_name FROM students WHERE status="Active" ORDER BY last_name, first_name');
$eventNames = rows('SELECT event_name FROM events ORDER BY event_date DESC LIMIT 30');
$guides = [
    'Excuse Letter'    => 'Signed by the President; "Noted by" the organization Adviser; addressed "TO WHOM IT MAY CONCERN" for instructors of the College of Informatics.',
    'Memorandum'       => 'Issued by the President; addressed to the PCU-D College of Informatics; posted and distributed to all concerned students.',
    'Request Letter'   => 'Signed by the President and noted by the Adviser; addressed to the person or office in charge of the equipment or service being requested.',
    'Invitation Letter'=> 'Signed by the President and noted by the Adviser; addressed to the guest at least two (2) weeks before the event.',
    'Certification'    => 'Signed by the President or the Adviser; released to the participant after the activity report is submitted.',
];
$guide = $guides[$tpl['doc_type'] ?? ''] ?? '';
$shell = $tpl ? render_document($tpl['body_template'] ?? '', $defaults) : '';
$header = preg_match('/^[\s\S]*?<hr\b[^>]*>/i', $shell, $m) ? $m[0] : '';

$tabs = [
    'Basics' => ['bi-card-text', [
        'date' => ['Date', '(date here)', 6],
        'recipient' => ['Recipient / Addressee', '(recipient name here)', 6],
        'position' => ['Through (Position)', '(position here, prints as "Through: ...")', 6],
        'department' => ['Department / Office', '(department or office here)', 6],
        'organization' => ['Organization', '(organization here)', 6],
        'subject' => ['Subject (memorandums)', '(subject here)', 6],
    ]],
    'Event' => ['bi-calendar-event', [
        'event_name' => ['Event Name', '(event name here)', 12],
        'event_date' => ['Event Date', '(event date here)', 6],
        'event_time' => ['Time', '(time here)', 6],
        'venue' => ['Venue', '(venue here)', 12],
    ]],
    'Signatories' => ['bi-pen', [
        'signatory' => ['Signatory (President)', '(signatory name here)', 6],
        'signatory_position' => ['Signatory Position', '(signatory position here)', 6],
        'signatory2' => ['Second Signatory (optional)', '(second signatory name here)', 6],
        'signatory_position2' => ['Second Signatory Position', '(second signatory position here)', 6],
        'adviser' => ['Adviser (Noted by)', '(adviser name here)', 6],
        'adviser_position' => ['Adviser Position', '(adviser position here)', 6],
    ]],
    'Body' => ['bi-body-text', null],
];

$page_title = 'Create Document';
require_once __DIR__ . '/../../src/header.php';
?>
<link href="https://cdn.jsdelivr.net/npm/quill@2.0.3/dist/quill.snow.css" rel="stylesheet">
<style><?= paper_css($paperKey) ?>
.compose-card, .preview-card { height: calc(100vh - 150px); min-height: 540px; }
.compose-card .tab-content { flex: 1; min-height: 0; overflow-y: auto; padding: 1rem; }
.compose-card .tab-pane { height: 100%; }
#paneBody.active { display: flex; flex-direction: column; }
.editor-wrap { flex: 1; min-height: 0; display: flex; flex-direction: column; }
#richBody { flex: 1; min-height: 0; font-size: .95rem; }
#richBody .ql-editor { padding: 1rem 1.25rem; color: #172b4d; }
.ql-toolbar.ql-snow { border-radius: .5rem .5rem 0 0; background: #f6f8fb; }
.ql-container.ql-snow { border-radius: 0 0 .5rem .5rem; }
#richBody .ql-editor { position: relative; z-index: 0; }
#richBody img { max-width: 100%; height: auto; cursor: move; touch-action: none; }
#richBody img.img-sel { outline: 2px solid #e8892a; outline-offset: 2px; z-index: 3 !important; }
.img-float { position: fixed; z-index: 1056; display: flex; flex-wrap: wrap; align-items: center; gap: .25rem; width: max-content; max-width: calc(100vw - 1rem); padding: .25rem; background: #fff; border: 1px solid var(--border); border-radius: 1.25rem; box-shadow: 0 4px 16px rgba(11,31,58,.22); }
.img-float .btn { border-radius: 2rem; padding: .25rem .6rem; }
.img-float .vr { margin: .35rem .1rem; opacity: .15; }
.img-float .dropdown-menu { min-width: 11rem; border-radius: .6rem; padding: .3rem; box-shadow: 0 8px 24px rgba(11,31,58,.18); }
.img-float .dropdown-item { display: flex; align-items: center; gap: .55rem; font-size: .85rem; border-radius: .4rem; padding: .4rem .6rem; color: #172b4d; }
.img-float .dropdown-item.active { background: rgba(232,137,42,.14); color: #172b4d; font-weight: 600; }
.img-float .dropdown-item:not(.active) .bi-check2 { visibility: hidden; }
.stage { position: absolute; inset: .5rem; overflow: hidden; background: #edf1f6; border-radius: .5rem; }
#scaler { position: absolute; left: 0; top: 0; transform-origin: 0 0; }
.doc-preview { position: relative; box-sizing: border-box; overflow: hidden; background: #fff; box-shadow: 0 10px 28px rgba(11,31,58,.14); }
.doc-flow { height: 100%; overflow: hidden; }
.doc-cols { height: 100%; column-gap: 0; column-fill: auto; position: relative; transition: transform .25s ease; }
.doc-cols img { max-width: 100%; height: auto; break-inside: avoid; }
.body-content { display: flow-root; }
.ph-hint { color: #c4701a; background: rgba(232,137,42,.12); border-radius: 3px; padding: 0 .25rem; font-style: italic; font-size: .92em; }
.ph.ph-focus { background: rgba(232,137,42,.28); outline: 2px solid #e8892a; outline-offset: 1px; border-radius: 3px; }
.page-count { min-width: 96px; text-align: center; color: #5d6b82; font-size: .8rem; font-weight: 700; }
@supports (height: 100dvh) {
  .compose-card, .preview-card { height: calc(100dvh - 150px); }
}
@media (max-width: 991.98px) {
  .compose-card { height: auto; }
  .preview-card { height: 78vh; }
  .editor-wrap { min-height: 380px; }
  .pane-hide { display: none !important; }
}
@supports (height: 100dvh) {
  @media (max-width: 991.98px) {
    .preview-card { height: 78dvh; }
  }
}
@media (max-width: 575.98px) {
  .compose-card .tab-content { padding: .75rem; }
  .compose-card .nav-tabs { flex-wrap: nowrap; overflow-x: auto; overflow-y: hidden; }
  .compose-card .nav-link { padding-left: .5rem; padding-right: .5rem; font-size: .8rem; white-space: nowrap; }
  .compose-card .card-footer .btn { flex: 1 1 auto; }
  .preview-card .card-header .form-select { flex: 1 1 40%; min-width: 0; }
  .ql-toolbar.ql-snow { padding: .25rem; }
  #richBody .ql-editor { padding: .75rem; }
  .img-float .vr { display: none; }
  .page-count { min-width: 80px; }
}
@media (pointer: coarse) {
  .img-float .btn { min-height: 2.5rem; padding: .35rem .75rem; }
  .img-float .dropdown-item { padding: .65rem .75rem; }
}
</style>

<?php if (!$tpl): ?>
<div class="card section-card"><div class="card-body text-center text-muted py-5">
  <i class="bi bi-file-earmark-x fs-1 d-block mb-2"></i>No approved templates yet. Create and approve a template first.</div></div>
<?php else: ?>

<div class="btn-group w-100 mb-3 d-lg-none">
  <button type="button" class="btn btn-outline-secondary btn-sm active" data-pane="colEdit"><i class="bi bi-pencil-square me-1"></i>Edit</button>
  <button type="button" class="btn btn-outline-secondary btn-sm" data-pane="colPreview"><i class="bi bi-eye me-1"></i>Preview</button>
</div>

<div class="row g-3">
  <div class="col-lg-5 pane" id="colEdit">
    <form method="post" id="docForm" class="card section-card compose-card">
      <?= csrf_field() ?><input type="hidden" name="action" value="generate">
      <input type="hidden" name="body" id="bodyInput" value="">
      <div class="card-header">
        <label class="form-label xsmall fw-semibold text-uppercase text-muted mb-1">Template (approved only)</label>
        <select name="template_id" class="form-select form-select-sm"
          onchange="location='<?= u('compliance/create_document.php?tpl=') ?>'+this.value+'&paper='+document.getElementById('paperSelect').value+'&font='+document.getElementById('fontSelect').value">
          <?php foreach ($templates as $t): ?>
            <option value="<?= $t['id'] ?>" <?= (int)$t['id'] === $tplId ? 'selected' : '' ?>><?= e($t['template_name']) ?> (v<?= e($t['version_number']) ?>)</option>
          <?php endforeach; ?>
        </select>
      </div>
      <ul class="nav nav-tabs nav-fill small px-2 pt-2" role="tablist">
        <?php $i = 0; foreach ($tabs as $name => [$icon]): ?>
        <li class="nav-item"><button type="button" class="nav-link py-2 <?= $i++ === 0 ? 'active' : '' ?>" data-bs-toggle="tab" data-bs-target="#pane<?= $name ?>">
          <i class="bi <?= $icon ?> me-1"></i><?= $name ?></button></li>
        <?php endforeach; ?>
      </ul>
      <div class="tab-content">
        <?php $i = 0; foreach ($tabs as $name => [$icon, $fields]): ?>
        <div class="tab-pane <?= $i++ === 0 ? 'active' : '' ?>" id="pane<?= $name ?>">
          <?php if ($fields === null): ?>
            <div class="editor-wrap"><div id="richBody"></div></div>
          <?php else: ?>
            <?php if ($name === 'Signatories' && $guide !== ''): ?>
              <div class="alert alert-light border small py-2"><i class="bi bi-signpost-split text-orange me-1"></i><?= e($guide) ?></div>
            <?php endif; ?>
            <div class="row g-2">
              <?php foreach ($fields as $key => [$label, $ph, $w]): ?>
              <div class="col-12 col-sm-<?= $w ?>">
                <label class="form-label xsmall fw-semibold text-uppercase text-muted"><?= e($label) ?></label>
                <input type="text" class="form-control form-control-sm doc-field" name="<?= $key ?>" data-key="<?= $key ?>" data-hint="<?= e($ph) ?>"
                  placeholder="<?= e($ph) ?>" value="<?= e($defaults[$key]) ?>"<?= $key === 'event_name' ? ' list="eventNames"' : '' ?>>
                <?php if ($key === 'recipient'): ?><div class="invalid-feedback">Enter a recipient or the event details.</div><?php endif; ?>
              </div>
              <?php endforeach; ?>
              <?php if ($name === 'Basics'): ?>
              <div class="col-12">
                <label class="form-label xsmall fw-semibold text-uppercase text-muted">Link to Student (optional)</label>
                <select name="student_id" class="form-select form-select-sm"><option value="">None</option>
                  <?php foreach ($students as $st): ?><option value="<?= $st['id'] ?>"><?= e($st['student_id'] . ' - ' . student_label($st)) ?></option><?php endforeach; ?>
                </select>
              </div>
              <?php endif; ?>
            </div>
          <?php endif; ?>
        </div>
        <?php endforeach; ?>
      </div>
      <datalist id="eventNames">
        <?php foreach ($eventNames as $ev): ?><option value="<?= e($ev['event_name']) ?>"></option><?php endforeach; ?>
      </datalist>
      <div class="card-footer d-flex gap-2 justify-content-end">
        <a class="btn btn-light btn-sm" href="<?= u('compliance/generated.php') ?>">Cancel</a>
        <button class="btn btn-orange btn-sm"><i class="bi bi-file-earmark-arrow-down me-1"></i>Generate Document</button>
      </div>
    </form>
  </div>

  <div class="col-lg-7 pane pane-hide" id="colPreview">
    <div class="card section-card preview-card">
      <div class="card-header d-flex flex-wrap align-items-center gap-2">
        <i class="bi bi-eye text-orange"></i><strong class="me-auto">Live Preview</strong>
        <select name="paper_size" id="paperSelect" form="docForm" class="form-select form-select-sm w-auto" aria-label="Paper size">
          <?php foreach ($papers as $key => $p): ?>
            <option value="<?= e($key) ?>" <?= $paperKey === $key ? 'selected' : '' ?>><?= e($p['label']) ?></option>
          <?php endforeach; ?>
        </select>
        <select name="doc_font" id="fontSelect" form="docForm" class="form-select form-select-sm w-auto" aria-label="Document font">
          <?php foreach ($fonts as $key => $fnt): ?>
            <option value="<?= e($key) ?>" data-stack="<?= e($fnt[1]) ?>" <?= $fontKey === $key ? 'selected' : '' ?>><?= e($fnt[0]) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="card-body position-relative p-0">
        <div class="stage" id="stage">
          <div id="scaler"><div class="doc-preview" id="docSheet"><div class="doc-flow" id="docFlow"><div class="doc-cols" id="docCols"></div></div></div></div>
        </div>
      </div>
      <div class="card-footer d-flex align-items-center justify-content-center gap-2">
        <button type="button" class="btn btn-light btn-sm" id="prevPage" aria-label="Previous page"><i class="bi bi-chevron-left"></i></button>
        <span class="page-count" id="pageCount">Page 1 of 1</span>
        <button type="button" class="btn btn-light btn-sm" id="nextPage" aria-label="Next page"><i class="bi bi-chevron-right"></i></button>
      </div>
    </div>
  </div>
</div>

<div class="img-float d-none" id="imgBar">
  <div class="dropdown">
    <button type="button" class="btn btn-light btn-sm dropdown-toggle" id="wrapBtn" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Wrap text options" title="Wrap text options"><i class="bi bi-text-paragraph" id="wrapIcon"></i></button>
    <ul class="dropdown-menu">
      <li><button type="button" class="dropdown-item" data-wrap="inline" data-icon="bi-text-paragraph"><i class="bi bi-text-paragraph"></i>In line<i class="bi bi-check2 ms-auto"></i></button></li>
      <li><button type="button" class="dropdown-item" data-wrap="left" data-icon="bi-layout-text-sidebar"><i class="bi bi-layout-text-sidebar"></i>Wrap text<i class="bi bi-check2 ms-auto"></i></button></li>
      <li><button type="button" class="dropdown-item" data-wrap="top" data-icon="bi-distribute-vertical"><i class="bi bi-distribute-vertical"></i>Break text<i class="bi bi-check2 ms-auto"></i></button></li>
      <li><button type="button" class="dropdown-item" data-wrap="behind" data-icon="bi-back"><i class="bi bi-back"></i>Behind text<i class="bi bi-check2 ms-auto"></i></button></li>
      <li><button type="button" class="dropdown-item" data-wrap="front" data-icon="bi-front"><i class="bi bi-front"></i>In front of text<i class="bi bi-check2 ms-auto"></i></button></li>
    </ul>
  </div>
  <div class="dropdown d-none" id="marginGroup">
    <button type="button" class="btn btn-light btn-sm dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Margin" title="Margin"><span id="marginLabel">1/8&quot; margin</span></button>
    <ul class="dropdown-menu">
      <li><button type="button" class="dropdown-item" data-margin="0" data-label='0" margin'>0"<i class="bi bi-check2 ms-auto"></i></button></li>
      <li><button type="button" class="dropdown-item" data-margin="6" data-label='1/16" margin'>1/16"<i class="bi bi-check2 ms-auto"></i></button></li>
      <li><button type="button" class="dropdown-item" data-margin="12" data-label='1/8" margin'>1/8"<i class="bi bi-check2 ms-auto"></i></button></li>
      <li><button type="button" class="dropdown-item" data-margin="24" data-label='1/4" margin'>1/4"<i class="bi bi-check2 ms-auto"></i></button></li>
      <li><button type="button" class="dropdown-item" data-margin="36" data-label='3/8" margin'>3/8"<i class="bi bi-check2 ms-auto"></i></button></li>
      <li><button type="button" class="dropdown-item" data-margin="48" data-label='1/2" margin'>1/2"<i class="bi bi-check2 ms-auto"></i></button></li>
    </ul>
  </div>
  <div class="dropdown d-none" id="posGroup">
    <button type="button" class="btn btn-light btn-sm dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Position" title="Position"><span id="posLabel">Move with text</span></button>
    <ul class="dropdown-menu">
      <li><button type="button" class="dropdown-item" data-pos="text" data-label="Move with text">Move with text<i class="bi bi-check2 ms-auto"></i></button></li>
      <li><button type="button" class="dropdown-item" data-pos="page" data-label="Fix position on page">Fix position on page<i class="bi bi-check2 ms-auto"></i></button></li>
    </ul>
  </div>
  <span class="vr"></span>
  <div class="btn-group btn-group-sm">
    <button type="button" class="btn btn-light" data-w="150">S</button>
    <button type="button" class="btn btn-light" data-w="300">M</button>
    <button type="button" class="btn btn-light" data-w="450">L</button>
  </div>
  <span class="vr"></span>
  <button type="button" class="btn btn-sm btn-light text-danger" data-del="1" aria-label="Delete image" title="Delete image"><i class="bi bi-trash"></i></button>
</div>

<script src="https://cdn.jsdelivr.net/npm/quill@2.0.3/dist/quill.js"></script>
<script>
(function () {
  var TPL = <?= json_encode($tpl['body_template'] ?? '') ?>;
  var HEAD = <?= json_encode($header) ?>;
  var FONTS = <?= json_encode(array_keys($fonts)) ?>;
  var PAPER = {
    a4: ['210mm', '297mm', '46px 54px'], legal: ['216mm', '356mm', '46px 54px'],
    short: ['216mm', '279mm', '46px 54px'], half: ['140mm', '216mm', '34px 40px']
  };
  var ATTRS = ['data-wrap', 'data-x', 'data-y', 'data-margin', 'data-pos'];
  var $ = function (id) { return document.getElementById(id); };
  var isAbs = function (w) { return w === 'behind' || w === 'front'; };
  var clamp = function (v, a, b) { return Math.max(a, Math.min(v, b)); };

  function wrapCss(w, m) {
    if (w === 'left') return 'float:left;margin:' + m + 'px ' + m + 'px ' + m + 'px 0';
    if (w === 'right') return 'float:right;margin:' + m + 'px 0 ' + m + 'px ' + m + 'px';
    if (w === 'top') return 'display:block;clear:both;margin:' + m + 'px auto';
    return '';
  }

  function place(n, ed) {
    var w = n.getAttribute('data-wrap'), x = +n.getAttribute('data-x') || 0, y = +n.getAttribute('data-y') || 0;
    var m = n.hasAttribute('data-margin') ? +n.getAttribute('data-margin') || 0 : 12;
    if (!isAbs(w)) return wrapCss(w, m);
    return 'position:absolute;margin:0;z-index:' + (w === 'front' ? 2 : -1) +
      ';top:' + (ed ? 'calc(1rem + ' + y + 'px)' : y + 'px') +
      ';left:' + (ed ? 'calc(1.25rem + (100% - 2.5rem) * ' + x + ')' : x * 100 + '%');
  }
  var sheet = $('docSheet'), flow = $('docFlow'), cols = $('docCols'), stage = $('stage'), scaler = $('scaler');
  var paperSel = $('paperSelect'), fontSel = $('fontSelect'), bodyInput = $('bodyInput'), imgBar = $('imgBar');
  var page = 0, pages = 1, W = 0, focusKey = null, selImg = null, timer = null;

  function esc(v) { return String(v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;'); }
  function hint(t) { return '<span class="ph-hint">' + esc(t) + '</span>'; }
  function schedule() { clearTimeout(timer); timer = setTimeout(refresh, 80); }

  var Img = Quill.import('formats/image');
  class AlignedImage extends Img {
    static formats(node) {
      var f = super.formats(node);
      ATTRS.forEach(function (a) { if (node.hasAttribute(a)) f[a] = node.getAttribute(a); });
      return f;
    }
    format(name, value) {
      if (ATTRS.indexOf(name) < 0) return super.format(name, value);
      if (value) this.domNode.setAttribute(name, value); else this.domNode.removeAttribute(name);
      this.domNode.style.cssText = place(this.domNode, true);
    }
  }
  Quill.register(AlignedImage, true);
  var Delta = Quill.import('delta');

  var Font = Quill.import('formats/font');
  Font.whitelist = FONTS;
  var quill = new Quill('#richBody', {
    theme: 'snow',
    placeholder: '(Write the body of the letter here)',
    modules: {
      toolbar: [
        ['bold', 'italic', 'underline', 'strike'],
        [{ font: FONTS }, { size: [] }],
        [{ align: '' }, { align: 'center' }, { align: 'right' }, { align: 'justify' }],
        [{ list: 'ordered' }, { list: 'bullet' }],
        [{ indent: '-1' }, { indent: '+1' }],
        ['link', 'image'],
        ['clean']
      ]
    }
  });

  function bodyHtml() {
    var d = document.createElement('div');
    d.innerHTML = quill.root.innerHTML;
    d.querySelectorAll('span.ql-ui').forEach(function (n) { n.remove(); });
    d.querySelectorAll('ol').forEach(function (ol) {
      var first = ol.firstElementChild;
      if (first && first.getAttribute('data-list') === 'bullet') {
        var ul = document.createElement('ul');
        ul.innerHTML = ol.innerHTML;
        ol.replaceWith(ul);
      }
    });
    d.querySelectorAll('[data-list]').forEach(function (n) { n.removeAttribute('data-list'); });
    d.querySelectorAll('img').forEach(function (im) {
      im.classList.remove('img-sel');
      if (!im.className) im.removeAttribute('class');
      im.style.cssText = place(im, false);
    });
    var had = !!d.querySelector('img[data-wrap]');
    var tail = [].slice.call(d.querySelectorAll('img[data-pos="page"]')).filter(function (im) {
      return isAbs(im.getAttribute('data-wrap'));
    }).map(function (im) { var h = im.outerHTML; im.remove(); return h; }).join('');
    return had
      ? '<div style="display:flow-root;isolation:isolate"><div style="display:flow-root;position:relative">' + d.innerHTML + '</div>' + tail + '</div>'
      : d.innerHTML;
  }

  function refresh() {
    if (selImg && !quill.root.contains(selImg)) pick(null);
    var map = {}, bh = bodyHtml();
    bodyInput.value = bh;
    document.querySelectorAll('.doc-field').forEach(function (el) {
      var k = el.dataset.key, v = el.value.trim();
      if (k === 'position' && v && !/^through\b/i.test(v)) v = 'Through: ' + v;
      map[k] = '<span class="ph" data-k="' + k + '">' + (v ? esc(v) : hint(el.dataset.hint)) + '</span>';
    });
    var empty = quill.getText().trim() === '' && !quill.root.querySelector('img');
    map.body = '<div class="ph body-content" data-k="body">' + (empty ? hint('(letter body here)') : bh) + '</div>';
    cols.innerHTML = HEAD + esc(TPL).split('\n').join('<br>').replace(/\{\{([a-z0-9_]+)\}\}/gi, function (m, k) { return map[k] || ''; });
    paginate();
  }

  function pageOf(el) {
    var x = 0;
    while (el && el !== cols) { x += el.offsetLeft; el = el.offsetParent; }
    return Math.floor(x / W);
  }

  function go(n) {
    page = Math.max(0, Math.min(n, pages - 1));
    cols.style.transform = 'translateX(' + (-page * W) + 'px)';
    $('pageCount').textContent = 'Page ' + (page + 1) + ' of ' + pages;
    $('prevPage').disabled = page === 0;
    $('nextPage').disabled = page === pages - 1;
  }

  function paginate() {
    W = flow.clientWidth;
    if (!W) return;
    cols.style.columnWidth = W + 'px';
    pages = Math.max(1, Math.round(cols.scrollWidth / W));
    go(page);
    if (!focusKey) return;
    var hits = cols.querySelectorAll('.ph[data-k="' + focusKey + '"]');
    hits.forEach(function (n) { n.classList.add('ph-focus'); });
    if (hits[0] && focusKey !== 'body') go(pageOf(hits[0]));
  }

  function fit() {
    var sw = stage.clientWidth, sh = stage.clientHeight;
    if (!sw) return;
    var w = sheet.offsetWidth, h = sheet.offsetHeight;
    var s = Math.min((sw - 24) / w, (sh - 24) / h, 1);
    scaler.style.transform = 'translate(' + (sw - w * s) / 2 + 'px,' + (sh - h * s) / 2 + 'px) scale(' + s + ')';
  }

  function applyLayout() {
    var p = PAPER[paperSel.value] || PAPER.a4, o = fontSel.options[fontSel.selectedIndex];
    sheet.style.cssText = 'width:' + p[0] + ';height:' + p[1] + ';padding:' + p[2] + ';font-family:' + o.dataset.stack;
    fit();
    paginate();
  }

  function placeBar() {
    if (!selImg || !document.body.contains(selImg) || !selImg.getClientRects().length) {
      imgBar.classList.add('d-none');
      return;
    }
    var r = selImg.getBoundingClientRect(), b = quill.root.getBoundingClientRect();
    if (r.bottom < b.top || r.top > b.bottom) {
      imgBar.classList.add('d-none');
      return;
    }
    imgBar.classList.remove('d-none');
    var w = imgBar.offsetWidth, h = imgBar.offsetHeight,
        vw = document.documentElement.clientWidth, vh = window.innerHeight,
        lo = Math.max(b.left, 0) + 4, hi = Math.min(b.right, vw) - w - 4,
        tlo = Math.max(b.top, 0) + 4, thi = Math.min(b.bottom, vh) - h - 4;
    imgBar.style.left = clamp(r.left, lo, Math.max(lo, hi)) + 'px';
    imgBar.style.top = clamp(r.bottom + 8, tlo, Math.max(tlo, thi)) + 'px';
  }

  function pick(img) {
    if (selImg) selImg.classList.remove('img-sel');
    selImg = img;
    if (!img) {
      var dd = bootstrap.Dropdown.getInstance($('wrapBtn'));
      if (dd) dd.hide();
      imgBar.classList.add('d-none');
      return;
    }
    img.classList.add('img-sel');
    var raw = img.dataset.wrap || 'inline', cur = raw === 'right' ? 'left' : raw;
    imgBar.querySelectorAll('.dropdown-item[data-wrap]').forEach(function (b) {
      var on = b.dataset.wrap === cur;
      b.classList.toggle('active', on);
      if (on) $('wrapIcon').className = 'bi ' + b.dataset.icon;
    });
    var m = img.dataset.margin || '12', ps = img.dataset.pos === 'page' ? 'page' : 'text';
    $('marginGroup').classList.toggle('d-none', ['left', 'right', 'top'].indexOf(raw) < 0);
    $('posGroup').classList.toggle('d-none', !isAbs(raw));
    imgBar.querySelectorAll('.dropdown-item[data-margin]').forEach(function (b) {
      var on = b.dataset.margin === m;
      b.classList.toggle('active', on);
      if (on) $('marginLabel').textContent = b.dataset.label;
    });
    imgBar.querySelectorAll('.dropdown-item[data-pos]').forEach(function (b) {
      var on = b.dataset.pos === ps;
      b.classList.toggle('active', on);
      if (on) $('posLabel').textContent = b.dataset.label;
    });
    placeBar();
  }

  function caretAt(x, y) {
    var p = document.caretPositionFromPoint && document.caretPositionFromPoint(x, y),
        r = document.caretRangeFromPoint ? document.caretRangeFromPoint(x, y) : null;
    if (p) { r = document.createRange(); r.setStart(p.offsetNode, p.offset); r.collapse(true); }
    return r;
  }

  function behindHit(e) {
    return [].slice.call(quill.root.querySelectorAll('img[data-wrap="behind"]')).filter(function (n) {
      var r = n.getBoundingClientRect();
      return e.clientX >= r.left && e.clientX <= r.right && e.clientY >= r.top && e.clientY <= r.bottom;
    })[0] || null;
  }

  function drag(im, e) {
    var wrap = im.dataset.wrap, sx = e.clientX, sy = e.clientY, l = im.offsetLeft, t = im.offsetTop,
        cw = quill.root.clientWidth - 40, moved = false;
    function mv(ev) {
      var dx = ev.clientX - sx, dy = ev.clientY - sy;
      if (Math.abs(dx) + Math.abs(dy) > 3) moved = true;
      if (!isAbs(wrap) || !moved) return;
      im.style.left = clamp(l + dx, 20, 20 + cw - im.offsetWidth) + 'px';
      im.style.top = clamp(t + dy, 16, quill.root.scrollHeight - im.offsetHeight) + 'px';
      placeBar();
    }
    function up(ev) {
      document.removeEventListener('pointermove', mv);
      document.removeEventListener('pointerup', up);
      if (!moved) return;
      var i = quill.getIndex(Quill.find(im));
      if (isAbs(wrap)) {
        quill.formatText(i, 1, {
          'data-x': ((parseFloat(im.style.left) - 20) / cw).toFixed(4),
          'data-y': String(Math.round(parseFloat(im.style.top) - 16))
        }, 'user');
        return;
      }
      var r = caretAt(ev.clientX, ev.clientY), n = r && quill.selection.normalizeNative(r);
      if (!n) return;
      var j = quill.selection.normalizedToRange(n).index, k = j > i ? j - 1 : j,
          op = quill.getContents(i, 1).ops[0], at = Object.assign({}, op.attributes),
          box = quill.root.getBoundingClientRect();
      if (wrap === 'left' || wrap === 'right') at['data-wrap'] = ev.clientX < box.left + box.width / 2 ? 'left' : 'right';
      quill.deleteText(i, 1, 'user');
      quill.updateContents(new Delta().retain(k).insert(op.insert, at), 'user');
      pick(quill.getLeaf(k)[0].domNode);
    }
    document.addEventListener('pointermove', mv);
    document.addEventListener('pointerup', up);
  }

  quill.root.addEventListener('dragstart', function (e) { if (e.target.tagName === 'IMG') e.preventDefault(); });

  quill.root.addEventListener('pointerdown', function (e) {
    var im = e.target.tagName === 'IMG' ? e.target : behindHit(e);
    pick(im);
    if (im && e.target === im) { e.preventDefault(); drag(im, e); }
  });

  imgBar.addEventListener('click', function (e) {
    var b = e.target.closest('button'), blot = b && selImg ? Quill.find(selImg) : null;
    if (!blot || !(b.dataset.wrap || b.dataset.w || b.dataset.del || b.dataset.margin || b.dataset.pos)) return;
    var i = quill.getIndex(blot), w = b.dataset.wrap;
    if (w === 'left' && selImg.dataset.wrap === 'right') w = 'right';
    if (b.dataset.del) { quill.deleteText(i, 1, 'user'); pick(null); return; }
    if (b.dataset.w) quill.formatText(i, 1, 'width', b.dataset.w, 'user');
    else if (b.dataset.margin) quill.formatText(i, 1, 'data-margin', b.dataset.margin === '12' ? false : b.dataset.margin, 'user');
    else if (b.dataset.pos) quill.formatText(i, 1, 'data-pos', b.dataset.pos === 'page' ? 'page' : false, 'user');
    else {
      var cw = quill.root.clientWidth - 40, was = isAbs(selImg.dataset.wrap),
          f = { 'data-wrap': w === 'inline' ? false : w, 'data-x': false, 'data-y': false };
      if (isAbs(w)) {
        f['data-x'] = was ? selImg.dataset.x : clamp((selImg.offsetLeft - 20) / cw, 0, 1).toFixed(4);
        f['data-y'] = was ? selImg.dataset.y : String(Math.max(0, selImg.offsetTop - 16));
      }
      quill.formatText(i, 1, f, 'user');
    }
    pick(selImg);
  });

  quill.getModule('toolbar').addHandler('image', function () {
    var inp = document.createElement('input');
    inp.type = 'file';
    inp.accept = 'image/*';
    inp.onchange = function () {
      var file = inp.files[0];
      if (!file) return;
      var rd = new FileReader();
      rd.onload = function () {
        var im = new Image();
        im.onload = function () {
          var k = Math.min(1, 1000 / im.width), cv = document.createElement('canvas');
          cv.width = Math.round(im.width * k);
          cv.height = Math.round(im.height * k);
          cv.getContext('2d').drawImage(im, 0, 0, cv.width, cv.height);
          var i = (quill.getSelection(true) || { index: quill.getLength() }).index;
          quill.insertEmbed(i, 'image', cv.toDataURL(file.type === 'image/png' ? 'image/png' : 'image/jpeg', .85), 'user');
          quill.formatText(i, 1, 'width', String(Math.min(cv.width, 300)), 'user');
          quill.setSelection(i + 1, 0);
        };
        im.src = rd.result;
      };
      rd.readAsDataURL(file);
    };
    inp.click();
  });

  document.body.appendChild(imgBar);
  quill.root.addEventListener('scroll', placeBar);
  window.addEventListener('resize', placeBar);
  window.addEventListener('scroll', placeBar, true);
  document.querySelectorAll('[data-bs-toggle="tab"]').forEach(function (t) {
    t.addEventListener('hide.bs.tab', function () { pick(null); });
  });

  quill.on('text-change', function () { schedule(); placeBar(); });
  quill.on('selection-change', function (range) {
    var next = range ? 'body' : (focusKey === 'body' ? null : focusKey);
    if (next !== focusKey) { focusKey = next; schedule(); }
  });

  document.querySelectorAll('.doc-field').forEach(function (el) {
    el.addEventListener('input', function () { el.classList.remove('is-invalid'); schedule(); });
    el.addEventListener('focus', function () { focusKey = el.dataset.key; schedule(); });
    el.addEventListener('blur', function () { focusKey = null; schedule(); });
  });

  $('prevPage').addEventListener('click', function () { go(page - 1); });
  $('nextPage').addEventListener('click', function () { go(page + 1); });
  paperSel.addEventListener('change', function () { page = 0; applyLayout(); });
  fontSel.addEventListener('change', applyLayout);
  new ResizeObserver(fit).observe(stage);

  $('docForm').addEventListener('submit', function (e) {
    bodyInput.value = bodyHtml();
    var r = document.querySelector('[name=recipient]'), ev = document.querySelector('[name=event_name]');
    if (r.value.trim() || ev.value.trim()) return;
    e.preventDefault();
    bootstrap.Tab.getOrCreateInstance(document.querySelector('[data-bs-target="#paneBasics"]')).show();
    r.classList.add('is-invalid');
    r.focus();
  });

  document.querySelectorAll('[data-pane]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      document.querySelectorAll('.pane').forEach(function (p) { p.classList.toggle('pane-hide', p.id !== btn.dataset.pane); });
      document.querySelectorAll('[data-pane]').forEach(function (b) { b.classList.toggle('active', b === btn); });
      pick(null);
      fit();
      paginate();
    });
  });

  applyLayout();
  refresh();
})();
</script>
<?php endif; ?>
<?php require_once __DIR__ . '/../../src/footer.php'; ?>