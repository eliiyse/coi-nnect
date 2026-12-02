<?php
require_once __DIR__ . '/../../src/auth.php';
require_permission('compliance.view');
 $canManage = can('compliance.manage');
 $tab = ($_GET['tab'] ?? '') === 'versions' ? 'versions' : 'templates';

function next_version(int $tid): string {
    $v = scalar('SELECT version_number FROM template_versions WHERE template_id=? ORDER BY id DESC LIMIT 1', [$tid]);
    return $v ? implode('.', [((int)explode('.', $v)[0]), ((int)explode('.', $v)[1] ?? 0) + 1]) : '1.0';
}

 $TOKEN_GROUPS = [
    'Letter Details' => [
        'date' => 'Date',
        'recipient' => 'Recipient',
        'position' => 'Position',
        'department' => 'Department',
        'organization' => 'Organization',
        'subject' => 'Subject',
    ],
    'Event Details' => [
        'event_name' => 'Event Name',
        'event_date' => 'Event Date',
        'event_time' => 'Time',
        'venue' => 'Venue',
        'academic_year' => 'Academic Year',
    ],
    'Content' => [
        'body' => 'Body / Content',
    ],
    'Signatures' => [
        'signatory' => 'Signatory',
        'signatory_position' => 'Signatory Position',
        'signatory2' => 'Second Signatory',
        'signatory_position2' => 'Second Signatory Position',
        'adviser' => 'Adviser',
        'adviser_position' => 'Adviser Position',
    ],
];

 $TOKEN_LABELS = [];
foreach ($TOKEN_GROUPS as $g) $TOKEN_LABELS = array_merge($TOKEN_LABELS, $g);

function render_token_buttons(array $groups, string $target): string {
    $html = '<div class="token-bar">';
    $html .= '<div class="xsmall text-muted mb-1"><i class="bi bi-cursor-text me-1"></i>Click a button to insert its placeholder at the cursor. Click a placed <span class="tok tok-demo">{{ Placeholder }}</span> to remove it.</div>';
    foreach ($groups as $groupLabel => $tokens) {
        $html .= '<div class="xsmall text-uppercase fw-bold text-muted mt-2 mb-1">' . e($groupLabel) . '</div><div class="d-flex flex-wrap gap-1">';
        foreach ($tokens as $key => $label) {
            $html .= '<button type="button" class="token-btn" data-token="' . e($key) . '" data-label="' . e($label) . '" data-target="' . e($target) . '" title="Inserts {{ ' . e($label) . ' }} at the cursor"><i class="bi bi-plus-lg"></i> ' . e($label) . '</button>';
        }
        $html .= '</div>';
    }
    $html .= '</div>';
    return $html;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'create' && $canManage) {
        $name = trim($_POST['template_name'] ?? ''); $type = trim($_POST['doc_type'] ?? 'Other');
        $body = trim($_POST['body_template'] ?? '');
        $body = preg_replace('/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/', '{{$1}}', $body);
        if ($name === '' || $body === '') { flash('danger', 'Template name and body are required.'); }
        elseif (preg_match('/\{\{[A-Za-z0-9_]+\}\}/', $body) === 0) { flash('warning', 'The template body must contain at least one placeholder — use the buttons to insert them.'); }
        else {
            db()->prepare("INSERT INTO compliance_templates (template_name, doc_type, description, current_version, status, created_by) VALUES (?,?,?,'1.0','Draft',?)")
               ->execute([$name, $type, trim($_POST['description'] ?? ''), $_SESSION['user_id']]);
            $tid = (int)db()->lastInsertId();
            db()->prepare("INSERT INTO template_versions (template_id, version_number, body_template, change_summary, updated_by, approval_status) VALUES (?,?,?,?,?,'Pending')")
               ->execute([$tid, '1.0', $body, 'Initial version.', $_SESSION['user_id']]);
            log_activity('Created template', 'Compliance', $tid, $name);
            flash('success', 'Template created. Submit it for approval to enable document generation.');
        }
    }

    if ($action === 'edit_meta' && $canManage) {
        db()->prepare('UPDATE compliance_templates SET template_name=?, doc_type=?, description=? WHERE id=?')
           ->execute([trim($_POST['template_name']), trim($_POST['doc_type']), trim($_POST['description']), (int)$_POST['id']]);
        log_activity('Edited template', 'Compliance', (int)$_POST['id'], trim($_POST['template_name']));
        flash('success', 'Template details updated.');
    }

    if ($action === 'new_version' && $canManage) {
        $tid = (int)$_POST['template_id']; $ver = trim($_POST['version_number'] ?? '');
        $body = trim($_POST['body_template'] ?? '');
        $body = preg_replace('/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/', '{{$1}}', $body);
        $tpl = row('SELECT * FROM compliance_templates WHERE id=?', [$tid]);
        if (!$tpl || $ver === '' || $body === '') { flash('danger', 'Version number and body are required.'); }
        else {
            db()->prepare("INSERT INTO template_versions (template_id, version_number, body_template, change_summary, updated_by, approval_status) VALUES (?,?,?,?,?,'Pending')")
               ->execute([$tid, $ver, $body, trim($_POST['change_summary'] ?? 'New version.'), $_SESSION['user_id']]);
            $vid = (int)db()->lastInsertId();
            log_activity('Created template version', 'Compliance', $vid, $tpl['template_name'] . ' v' . $ver);
            flash('success', 'Version ' . $ver . ' submitted for approval.');
        }
    }

    if ($action === 'decide' && $canManage) {
        $vid = (int)$_POST['version_id']; $decide = $_POST['decide'] === 'approve' ? 'Approved' : 'Rejected';
        $decisionRemarks = trim((string)($_POST['decision_remarks'] ?? ''));
        $remarksError = remarks_problem($decisionRemarks);
        if ($remarksError) {
            flash('danger', $remarksError);
            redirect(u('compliance/templates.php?tab=' . ($_POST['back_tab'] ?? $tab)));
        }
        $v = row('SELECT v.*, t.template_name FROM template_versions v JOIN compliance_templates t ON t.id=v.template_id WHERE v.id=?', [$vid]);
        if ($v && $v['approval_status'] === 'Pending') {
            db()->prepare('UPDATE template_versions SET approval_status=?, decision_remarks=? WHERE id=?')->execute([$decide, $decisionRemarks, $vid]);
            if ($decide === 'Approved') {
                db()->prepare("UPDATE template_versions SET approval_status='Superseded' WHERE template_id=? AND approval_status='Approved' AND id<>?")->execute([$v['template_id'], $vid]);
                db()->prepare("UPDATE compliance_templates SET current_version=?, status='Approved', approved_by=? WHERE id=?")
                   ->execute([$v['version_number'], $_SESSION['user_id'], $v['template_id']]);
            }
            log_activity($decide . ' template version', 'Compliance', $vid, $v['template_name'] . ' v' . $v['version_number'] . ' — ' . $decisionRemarks);
            flash('success', 'Version ' . $v['version_number'] . ' ' . strtolower($decide) . '.');
        }
    }
    redirect(u('compliance/templates.php?tab=' . ($_POST['back_tab'] ?? $tab)));
}

 $templates = rows('SELECT t.*, u.username creator, a.username approver FROM compliance_templates t
                   LEFT JOIN users u ON u.id=t.created_by LEFT JOIN users a ON a.id=t.approved_by ORDER BY t.template_name');
 $verPer = 10;
 $versions  = rows('SELECT v.*, t.template_name, u.username upd FROM template_versions v
                   JOIN compliance_templates t ON t.id=v.template_id LEFT JOIN users u ON u.id=v.updated_by ORDER BY v.id DESC LIMIT ' . $verPer . ' OFFSET ' . page_offset($verPer));
 $verTotal = (int)scalar('SELECT COUNT(*) FROM template_versions');
 $editTpl = null; $newVerFor = null;
if (isset($_GET['edit'])) $editTpl = row('SELECT * FROM compliance_templates WHERE id=?', [(int)$_GET['edit']]);
if (isset($_GET['new_version'])) $newVerFor = row('SELECT * FROM compliance_templates WHERE id=?', [(int)$_GET['new_version']]);
 $page_title = 'Compliance Templates';
require_once __DIR__ . '/../../src/header.php';
?>

<ul class="nav nav-tabs mb-3">
  <li class="nav-item"><button class="nav-link <?= $tab === 'templates' ? 'active' : '' ?>" data-bs-toggle="tab" data-bs-target="#tabTpl"><i class="bi bi-file-earmark-text me-1"></i>Templates</button></li>
  <li class="nav-item"><button class="nav-link <?= $tab === 'versions' ? 'active' : '' ?>" data-bs-toggle="tab" data-bs-target="#tabVer"><i class="bi bi-clock-history me-1"></i>Version History</button></li>
</ul>
<div class="tab-content">

<div class="tab-pane fade show <?= $tab === 'templates' ? 'active' : '' ?>" id="tabTpl">
  <?php if ($newVerFor && $canManage): ?>
  <div class="card section-card mb-3">
    <div class="card-header"><i class="bi bi-clock-history me-2 text-orange"></i><strong>New Version &mdash; <?= e($newVerFor['template_name']) ?></strong></div>
    <div class="card-body">
      <form method="post" class="row g-3">
        <?= csrf_field() ?><input type="hidden" name="action" value="new_version"><input type="hidden" name="template_id" value="<?= $newVerFor['id'] ?>">
        <div class="col-md-3"><label class="form-label small fw-semibold">Version Number</label>
          <input type="text" name="version_number" class="form-control form-control-sm" value="<?= e(next_version($newVerFor['id'])) ?>" required></div>
        <div class="col-md-9"><label class="form-label small fw-semibold">Change Summary</label>
          <input type="text" name="change_summary" class="form-control form-control-sm" placeholder="What changed in this version?"></div>
        <div class="col-12"><label class="form-label small fw-semibold">Template Body (copied from the current version &mdash; edit as needed)</label>
          <?php $cur = row("SELECT body_template FROM template_versions WHERE template_id=? ORDER BY id DESC LIMIT 1", [$newVerFor['id']]); ?>
          <div class="token-editor" id="newVerBody" contenteditable="true" data-ph="Write the letter body here…"></div>
          <textarea name="body_template" class="d-none" id="newVerBodyOut"><?= e($cur['body_template'] ?? '') ?></textarea>
          <?= render_token_buttons($TOKEN_GROUPS, '#newVerBody') ?></div>
        <div class="col-12 d-flex gap-2 justify-content-end">
          <a class="btn btn-light btn-sm" href="<?= u('compliance/templates.php') ?>">Cancel</a>
          <button class="btn btn-orange btn-sm"><i class="bi bi-plus-circle"></i> Submit Version for Approval</button>
        </div>
      </form>
    </div>
  </div>
  <?php endif; ?>

  <div class="card section-card">
    <div class="card-header"><i class="bi bi-file-earmark-text me-2 text-orange"></i><strong>Templates</strong>
      <?php if ($canManage && !$editTpl): ?><a class="btn btn-sm btn-orange ms-auto" href="#tplForm" data-bs-toggle="modal"><i class="bi bi-plus-lg"></i> New Template</a><?php endif; ?>
    </div>
    <div class="table-responsive"><table class="table table-hover align-middle mb-0 tpl-table">
      <thead><tr><th>Template</th><th>Type</th><th>Current Version</th><th>Status</th><th>Created By</th><th>Approved By</th><th>Last Updated</th><th class="text-end tpl-act tpl-sticky">Actions</th></tr></thead>
      <tbody>
      <?php foreach ($templates as $t): ?>
        <tr>
          <td class="small fw-semibold text-navy"><?= e($t['template_name']) ?><div class="xsmall text-muted fw-normal"><?= e($t['description']) ?></div></td>
          <td class="small"><?= e($t['doc_type']) ?></td>
          <td class="small">v<?= e($t['current_version']) ?></td>
          <td><?= badge($t['status']) ?></td>
          <td class="small text-muted"><?= e($t['creator'] ?: '—') ?></td>
          <td class="small text-muted"><?= e($t['approver'] ?: '—') ?></td>
          <td class="small tpl-nowrap"><?= dt_fmt($t['updated_at']) ?></td>
          <td class="text-end tpl-act tpl-sticky">
            <?php if ($canManage): ?>
            <div class="dropdown">
              <button class="btn btn-sm btn-light border" data-bs-toggle="dropdown"><i class="bi bi-three-dots-vertical"></i></button>
              <div class="dropdown-menu dropdown-menu-end">
                <a class="dropdown-item" href="<?= u('compliance/templates.php?new_version=' . $t['id']) ?>"><i class="bi bi-clock-history me-2"></i>New Version</a>
                <a class="dropdown-item" href="<?= u('compliance/templates.php?edit=' . $t['id']) ?>"><i class="bi bi-pencil me-2"></i>Edit Details</a>
                <?php if ($t['status'] === 'Approved'): ?><a class="dropdown-item" href="<?= u('compliance/create_document.php?tpl=' . $t['id']) ?>"><i class="bi bi-pencil-square me-2"></i>Create Document</a><?php endif; ?>
              </div>
            </div>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </div>
</div>

<div class="tab-pane fade show <?= $tab === 'versions' ? 'active' : '' ?>" id="tabVer">
  <div class="card section-card">
    <div class="card-header"><i class="bi bi-clock-history me-2 text-orange"></i><strong>Template Version History</strong></div>
    <div class="table-responsive"><table class="table table-hover align-middle mb-0 tpl-table">
      <thead><tr><th>Template</th><th>Version</th><th>Change Summary</th><th>Updated By</th><th>Approval Status</th><th>Date</th><th class="text-end tpl-act tpl-sticky">Actions</th></tr></thead>
      <tbody>
      <?php foreach ($versions as $v): ?>
        <tr>
          <td class="small fw-semibold"><?= e($v['template_name']) ?></td>
          <td class="small">v<?= e($v['version_number']) ?></td>
          <td class="small text-muted tpl-summary"><?= e($v['change_summary']) ?></td>
          <td class="small tpl-nowrap"><?= e($v['upd'] ?: '—') ?></td>
          <td class="tpl-nowrap"><?= badge($v['approval_status']) ?><?php if ($v['decision_remarks']): ?><div class="xsmall text-muted text-wrap" style="max-width:200px;"><?= e($v['decision_remarks']) ?></div><?php endif; ?></td>
          <td class="small tpl-nowrap"><?= dt_fmt($v['created_at']) ?></td>
          <td class="text-end tpl-act tpl-sticky">
            <?php if ($canManage && $v['approval_status'] === 'Pending'): ?>
            <form method="post" class="tpl-actions">
              <?= csrf_field() ?><input type="hidden" name="action" value="decide"><input type="hidden" name="version_id" value="<?= $v['id'] ?>">
              <input type="hidden" name="back_tab" value="versions">
              <input type="text" name="decision_remarks" class="form-control form-control-sm" style="width:170px;" placeholder="Remarks (required)" maxlength="255" autocomplete="off" required>
              <button name="decide" value="approve" class="btn btn-sm btn-outline-success" data-bs-toggle="tooltip" title="Approve this version"><i class="bi bi-check-lg"></i></button>
              <button name="decide" value="reject" class="btn btn-sm btn-outline-danger" data-bs-toggle="tooltip" title="Reject this version"><i class="bi bi-x-lg"></i></button>
            </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php if ($verTotal > $verPer): ?><div class="card-footer bg-white"><?= pagination($verTotal, $verPer, page_num(), ['tab' => 'versions']) ?></div><?php endif; ?>
  </div>
  <div class="card section-card mt-3"><div class="card-body small text-muted">
    <i class="bi bi-info-circle text-orange me-1"></i> When a version is <strong>Approved</strong>, any previously approved version is automatically marked <em>Superseded</em>, and the template becomes available in the document generator.
  </div></div>
</div>
</div>

<style>
.mx-content { border: 0; border-radius: 16px; overflow: hidden; background: #fff; box-shadow: 0 28px 70px rgba(11, 31, 58, .4); }
.mx-head { display: grid; grid-template-columns: 44px minmax(0, 1fr) 36px; align-items: center; column-gap: 14px; padding: 18px 18px 18px 22px; background: #0B1F3A; border-bottom: 3px solid #F5821F; }
.mx-head-icon { display: flex; align-items: center; justify-content: center; width: 44px; height: 44px; border-radius: 12px; background: rgba(245, 130, 31, .16); }
.mx-head-icon .bi { font-size: 1.3rem; color: #F5821F !important; }
.mx-title { margin: 0; font-size: 1.05rem; font-weight: 700; line-height: 1.2; color: #fff; }
.mx-sub { margin: 3px 0 0; font-size: .78rem; line-height: 1.3; color: #a9b6c9; }
.mx-close {
  appearance: none; -webkit-appearance: none; box-sizing: border-box; display: inline-flex; align-items: center; justify-content: center;
  width: 36px; height: 36px; margin: 0; padding: 0; border: 0; border-radius: 10px; background: rgba(255, 255, 255, .1);
  font: inherit; text-decoration: none; cursor: pointer; transition: background-color .15s ease;
}
.mx-close .bi { font-size: .95rem; color: #fff !important; }
.mx-close:hover { background: rgba(255, 255, 255, .22); }
.mx-close:focus-visible { outline: 2px solid #F5821F; outline-offset: 2px; }
.mx-body { padding: 22px; }
.mx-foot { display: flex; justify-content: flex-end; gap: .5rem; padding: 14px 22px; background: #f8f9fb; border-top: 1px solid #e4e8ee; }
.tpl-table { min-width: 820px; }
.tpl-nowrap { white-space: nowrap; }
.tpl-act { white-space: nowrap; width: 1%; }
.tpl-actions { display: inline-flex; flex-wrap: nowrap; align-items: center; justify-content: flex-end; gap: .35rem; margin: 0; }
.tpl-summary { min-width: 220px; }
@media (max-width: 991.98px) {
  .tpl-table .tpl-sticky { position: sticky; right: 0; z-index: 1; background: #fff; box-shadow: -10px 0 10px -10px rgba(11, 31, 58, .22); }
  .tpl-table thead .tpl-sticky { background: #f8f9fb; }
  .tpl-table tbody tr:hover > .tpl-sticky { background: #f8f9fb; }
}
@media (prefers-reduced-motion: reduce) { .mx-close { transition: none; } }
</style>

<div class="modal fade" id="tplForm" tabindex="-1" aria-labelledby="tplFormTitle" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-centered"><div class="modal-content mx-content">
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="create">
    <div class="mx-head"><span class="mx-head-icon"><i class="bi bi-file-earmark-plus"></i></span><div><h6 class="mx-title" id="tplFormTitle">New Compliance Template</h6><p class="mx-sub">Write the letter body and insert placeholders</p></div><button type="button" class="mx-close" data-bs-dismiss="modal" aria-label="Close"><i class="bi bi-x-lg"></i></button></div>
    <div class="mx-body">
      <div class="row g-3">
        <div class="col-md-7"><label class="form-label small fw-semibold">Template Name *</label><input type="text" name="template_name" class="form-control form-control-sm" required></div>
        <div class="col-md-5"><label class="form-label small fw-semibold">Document Type</label>
          <select name="doc_type" class="form-select form-select-sm"><?php foreach (['Excuse Letter','Memorandum','Request Letter','Invitation Letter','Event Letter','Certification','Other'] as $t): ?><option><?= $t ?></option><?php endforeach; ?></select></div>
        <div class="col-12"><label class="form-label small fw-semibold">Description</label><input type="text" name="description" class="form-control form-control-sm"></div>
        <div class="col-12"><label class="form-label small fw-semibold">Template Body *</label>
          <div class="token-editor" id="tplBody" contenteditable="true" data-ph="Write the letter body here — then use the buttons below to insert placeholders…"></div>
          <textarea name="body_template" class="d-none" id="tplBodyOut"></textarea>
          <?= render_token_buttons($TOKEN_GROUPS, '#tplBody') ?></div>
      </div>
    </div>
    <div class="mx-foot"><button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Cancel</button>
      <button class="btn btn-orange btn-sm"><i class="bi bi-check-lg"></i> Create Template</button></div>
  </form>
</div></div></div>

<?php if ($editTpl && $canManage): ?>
<div class="modal fade show" id="editTplModal" tabindex="-1" role="dialog" aria-modal="true" aria-labelledby="editTplTitle" style="display:block;background:rgba(0,0,0,.5)"><div class="modal-dialog modal-dialog-centered"><div class="modal-content mx-content">
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="edit_meta"><input type="hidden" name="id" value="<?= $editTpl['id'] ?>">
    <div class="mx-head"><span class="mx-head-icon"><i class="bi bi-pencil"></i></span><div><h6 class="mx-title" id="editTplTitle">Edit Template Details</h6><p class="mx-sub">Update the name, type and description</p></div><a class="mx-close" href="<?= u('compliance/templates.php') ?>" role="button" aria-label="Close"><i class="bi bi-x-lg"></i></a></div>
    <div class="mx-body">
      <div class="mb-3"><label class="form-label small fw-semibold">Template Name</label><input type="text" name="template_name" class="form-control form-control-sm" value="<?= e($editTpl['template_name']) ?>" required></div>
      <div class="mb-3"><label class="form-label small fw-semibold">Document Type</label>
        <select name="doc_type" class="form-select form-select-sm"><?php foreach (['Excuse Letter','Memorandum','Request Letter','Invitation Letter','Event Letter','Certification','Other'] as $t): ?><option <?= $editTpl['doc_type'] === $t ? 'selected' : '' ?>><?= $t ?></option><?php endforeach; ?></select></div>
      <div><label class="form-label small fw-semibold">Description</label><input type="text" name="description" class="form-control form-control-sm" value="<?= e($editTpl['description']) ?>"></div>
    </div>
    <div class="mx-foot"><a class="btn btn-light btn-sm" href="<?= u('compliance/templates.php') ?>">Cancel</a>
      <button class="btn btn-orange btn-sm">Save</button></div>
  </form>
</div></div></div>
<?php endif; ?>

<script>
(function () {
  var TOKEN_LABELS = <?= json_encode($TOKEN_LABELS) ?>;

  function serializeEditor(ed) {
    var out = '';
    (function walk(node) {
      node.childNodes.forEach(function (child) {
        if (child.nodeType === Node.TEXT_NODE) {
          out += child.textContent.replace(/\u00A0/g, ' ');
        } else if (child.nodeName === 'BR') {
          out += '\n';
        } else if (child.classList && child.classList.contains('tok')) {
          out += '{{' + child.dataset.tok + '}}';
        } else {
          walk(child);
          if (child.nodeName === 'DIV' || child.nodeName === 'P') out += '\n';
        }
      });
    })(ed);
    return out;
  }

  function syncEditor(ed) {
    var out = document.getElementById(ed.id + 'Out');
    if (out) out.value = serializeEditor(ed);
  }

  function escHtml(s) {
    return s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
  }

  function chipHtml(key) {
    var label = TOKEN_LABELS[key] || key;
    return '<span class="tok" contenteditable="false" data-tok="' + key + '">{{ ' + label + ' }}</span>';
  }

  document.querySelectorAll('.token-editor').forEach(function (ed) {
    var out = document.getElementById(ed.id + 'Out');
    if (out && out.value.trim() !== '') {
      ed.innerHTML = out.value.split('\n').map(function (line) {
        return escHtml(line).replace(/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/g, function (m, key) {
          return chipHtml(key.toLowerCase());
        });
      }).join('<br>');
    }
    ['input', 'keyup', 'blur'].forEach(function (evt) {
      ed.addEventListener(evt, function () { syncEditor(ed); });
    });
    ed.addEventListener('paste', function (e) {
      e.preventDefault();
      var text = (e.clipboardData || window.clipboardData).getData('text');
      document.execCommand('insertText', false, text);
      syncEditor(ed);
    });
  });

  function insertChip(ed, key) {
    ed.focus();
    var sel = window.getSelection();
    var chip = document.createElement('span');
    chip.className = 'tok';
    chip.setAttribute('contenteditable', 'false');
    chip.dataset.tok = key;
    chip.textContent = '{{ ' + (TOKEN_LABELS[key] || key) + ' }}';

    var range = (sel && sel.rangeCount && ed.contains(sel.anchorNode)) ? sel.getRangeAt(0) : null;
    if (range) {
      var frag = document.createDocumentFragment();
      var needSpace = false;
      var sc = range.startContainer;
      if (sc.nodeType === Node.TEXT_NODE && range.startOffset > 0) {
        var prev = sc.textContent.charAt(range.startOffset - 1);
        if (prev && !/\s/.test(prev)) needSpace = true;
      }
      if (needSpace) frag.appendChild(document.createTextNode(' '));
      frag.appendChild(chip);
      var trail = document.createTextNode(' ');
      frag.appendChild(trail);
      range.deleteContents();
      range.insertNode(frag);
      var nr = document.createRange();
      nr.setStart(trail, 1);
      nr.setEnd(trail, 1);
      sel.removeAllRanges();
      sel.addRange(nr);
    } else {
      var txt = serializeEditor(ed);
      if (txt && !/\s$/.test(txt)) ed.appendChild(document.createTextNode(' '));
      ed.appendChild(chip);
      var trail2 = document.createTextNode(' ');
      ed.appendChild(trail2);
      var r2 = document.createRange();
      r2.setStart(trail2, 1);
      r2.setEnd(trail2, 1);
      sel.removeAllRanges();
      sel.addRange(r2);
    }
    syncEditor(ed);
  }

  document.addEventListener('click', function (e) {
    var chip = e.target.closest('.tok');
    if (chip && !chip.classList.contains('tok-demo')) {
      var ed = chip.closest('.token-editor');
      chip.remove();
      if (ed) syncEditor(ed);
      return;
    }
    var btn = e.target.closest('.token-btn');
    if (!btn) return;
    var ed = document.querySelector(btn.dataset.target);
    if (ed) insertChip(ed, btn.dataset.token);
  });

  document.querySelectorAll('form').forEach(function (f) {
    f.addEventListener('submit', function () {
      f.querySelectorAll('.token-editor').forEach(function (ed) { syncEditor(ed); });
    });
  });
})();
</script>
<?php require_once __DIR__ . '/../../src/footer.php'; ?>