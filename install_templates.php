<?php
/* ============================================================
   COI-Nnect — One-time installer: official PCU-D ComSoc templates
   HOW TO USE:
     1. Log in to COI-Nnect as ADMIN (username: admin).
     2. Open:  http://localhost/coi-nnect/install_templates.php
     3. Read the summary page it shows.
     4. DELETE THIS FILE from the project. (Important!)
   ============================================================ */
require_once __DIR__ . '/includes/auth.php';
require_login();
if (($_SESSION['role'] ?? '') !== 'admin') {
    http_response_code(403);
    exit('<h3>Access denied</h3><p>Please <a href="' . u('login.php') . '">log in as the administrator</a> first, then re-open this file.</p>');
}

/* ---------- 1. Organization settings (PCU-D / ComSoc) ---------- */
 $settings = [
    'org_name'           => 'Computer Society',
    'org_abbrev'         => 'ComSoc',
    'college'            => 'College of Informatics',
    'university'         => 'Philippine Christian University – Dasmariñas',
    'address'            => "Governor's Drive, Salitran, Dasmariñas, Cavite",
    'signatory_position' => 'President, Computer Society',
    'academic_year'      => '2026-2027',
];
 $st = db()->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
foreach ($settings as $k => $v) $st->execute([$k, $v]);

/* ---------- 2. Template bodies matching the official ComSoc letters ---------- */
 $BODY_EXCUSE = <<<'TPL'
{{date}}

TO WHOM IT MAY CONCERN:

Subject: Request for Excused Absence During the {{event_name}}

Greetings!

The {{organization}} of the {{department}} would like to respectfully request the excused absence of the first-year to fourth-year {{department}} students on {{event_date}}, from {{event_time}}, for the {{event_name}} for the Academic Year {{academic_year}}, which will be held at the {{venue}}.

This activity aims to update the students on the activities of the college and to introduce the student organizations of the {{department}}.

Your kind consideration on this matter is highly appreciated. Thank you very much and God bless!

Respectfully yours,


{{signatory}}
{{signatory_position}}


{{signatory2}}
{{signatory_position2}}

Noted by:


{{adviser}}
{{adviser_position}}
TPL;

 $BODY_MEMO = <<<'TPL'
TO: {{recipient}}
DATE: {{date}}
SUBJECT: {{subject}}

{{body}}

For your guidance and compliance. Thank you very much for your cooperation and support.




{{signatory}}
{{signatory_position}}
{{organization}}
{{department}}
TPL;

 $BODY_EQUIPMENT = <<<'TPL'
{{date}}

{{recipient}}
{{position}}
{{department}}

Dear Ma'am / Sir:

Greetings!

The {{organization}} of the {{department}} would like to humbly request permission to borrow the following equipment:

{{body}}

The said equipment will be used during the {{event_name}} on {{event_date}} at the {{venue}}.

Rest assured that the equipment will be handled with utmost care and will be returned in good condition right after the said activity.

Thank you very much and God bless!

Respectfully yours,


{{signatory}}
{{signatory_position}}

Noted by:


{{adviser}}
{{adviser_position}}
TPL;

 $BODY_INVITATION = <<<'TPL'
{{date}}

{{recipient}}
{{position}}
{{department}}

Dear {{recipient}}:

Greetings!

The {{organization}} of the {{department}} is pleased to invite you to be the Guest Speaker of the {{event_name}} for the Academic Year {{academic_year}}, which will be held on {{event_date}}, {{event_time}}, at the {{venue}}.

{{body}}

We believe that your knowledge and experience will greatly inspire and encourage our students, and your presence would mean a lot to the organization and to the College.

We are looking forward to your favorable response regarding this invitation. Thank you very much and God bless!

Respectfully yours,


{{signatory}}
{{signatory_position}}

Noted by:


{{adviser}}
{{adviser_position}}
TPL;

 $BODY_CERTIFICATION = <<<'TPL'
{{date}}

TO WHOM IT MAY CONCERN:

This is to certify that {{recipient}} of the {{department}} actively participated in the {{event_name}} held on {{event_date}} at the {{venue}}, an official activity of the {{organization}} for the Academic Year {{academic_year}}.

{{body}}

Issued this {{date}} upon the request of the person concerned for whatever legitimate purpose it may serve.




{{signatory}}
{{signatory_position}}
{{organization}}
TPL;

/* ---------- 3. Installer helper ---------- */
function install_template(string $name, string $docType, string $desc, string $body, string $version = '2.0'): string {
    $tpl = row('SELECT * FROM compliance_templates WHERE template_name = ?', [$name]);
    if (!$tpl) {
        db()->prepare("INSERT INTO compliance_templates (template_name, doc_type, description, current_version, status, created_by, approved_by) VALUES (?,?,?,?,'Approved',?,?)")
           ->execute([$name, $docType, $desc, $version, $_SESSION['user_id'], $_SESSION['user_id']]);
        $tplId = (int)db()->lastInsertId();
        $result = 'created';
    } else {
        $tplId = (int)$tpl['id'];
        db()->prepare('UPDATE compliance_templates SET doc_type=?, description=?, status=? WHERE id=?')
           ->execute([$docType, $desc, 'Approved', $tplId]);
        $result = 'updated';
    }
    /* Idempotent: skip inserting if this exact body is already installed. */
    $already = scalar('SELECT COUNT(*) FROM template_versions WHERE template_id=? AND body_template=?', [$tplId, $body]);
    if (!$already) {
        db()->prepare("UPDATE template_versions SET approval_status='Superseded' WHERE template_id=? AND approval_status='Approved'")->execute([$tplId]);
        db()->prepare("INSERT INTO template_versions (template_id, version_number, body_template, change_summary, updated_by, approval_status) VALUES (?,?,?,?,?,'Approved')")
           ->execute([$tplId, $version, $body, 'Updated to the official PCU-D ComSoc letter format.', $_SESSION['user_id']]);
    }
    db()->prepare('UPDATE compliance_templates SET current_version=? WHERE id=?')->execute([$version, $tplId]);
    log_activity('Installed official template', 'Compliance', $tplId, $name);
    return $result;
}

/* ---------- 4. Run the installation ---------- */
 $results = [];
 $results['Excuse Letter'] = install_template(
    'Excuse Letter', 'Excuse Letter',
    'Official request to excuse College of Informatics students from classes during an organization activity.',
    $BODY_EXCUSE);

 $results['Memorandum'] = install_template(
    'Memorandum', 'Memorandum',
    'Internal memorandum addressed to the PCU-D College of Informatics.',
    $BODY_MEMO);

/* Archive the old generic Request Letter; install the equipment-borrowing format. */
db()->prepare("UPDATE compliance_templates SET status='Archived' WHERE template_name='Request Letter'")->execute();
 $results['Equipment Borrowing Request'] = install_template(
    'Equipment Borrowing Request', 'Request Letter',
    'Request to borrow equipment (television, projector, microphone, speakers, etc.) for an organization activity.',
    $BODY_EQUIPMENT);

/* Rename the old seed name, then update it in place. */
db()->prepare("UPDATE compliance_templates SET template_name='Invitation Letter' WHERE template_name='Event Invitation Letter'")->execute();
 $results['Invitation Letter'] = install_template(
    'Invitation Letter', 'Invitation Letter',
    'Invitation for a guest speaker or guest of honor to an organization activity.',
    $BODY_INVITATION);

 $results['Certificate of Participation'] = install_template(
    'Certificate of Participation', 'Certification',
    'Certificate of participation for official organization activities.',
    $BODY_CERTIFICATION);

log_activity('Installed official ComSoc templates', 'Compliance', 0, 'PCU-D ComSoc letter formats installed.');
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>Template Installer &middot; COI-Nnect</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
</head><body class="bg-light d-flex align-items-center justify-content-center p-4" style="min-height:100vh">
<div class="card shadow-sm" style="max-width:640px;width:100%">
  <div class="card-header bg-navy text-white fw-bold" style="background:#0B1F3A">
    <i class="bi bi-check-circle me-2"></i>Official ComSoc Templates Installed
  </div>
  <div class="card-body">
    <p class="small text-muted mb-3">Organization settings were updated to <strong>Philippine Christian University – Dasmariñas</strong> / <strong>Computer Society</strong>, and the following templates now match the official ComSoc letter formats:</p>
    <ul class="small mb-3">
      <?php foreach ($results as $name => $r): ?>
      <li><strong><?= htmlspecialchars($name) ?></strong> — <?= $r ?> (v2.0, Approved)</li>
      <?php endforeach; ?>
      <li class="text-muted">Old "Request Letter" archived (replaced by Equipment Borrowing Request). Old versions are preserved as <em>Superseded</em>.</li>
    </ul>
    <div class="alert alert-warning small py-2 mb-3"><i class="bi bi-exclamation-triangle me-1"></i>
      <strong>Now delete this file:</strong> close this tab and delete <code>install_templates.php</code> from <code>C:\xampp\htdocs\coi-nnect\</code> (right-click → Delete in VSCode Explorer).</div>
    <p class="xsmall text-muted mb-0">Next steps: (1) Place your logo at <code>assets/images/logo.png</code>. (2) Set the real President and Adviser names in <strong>System → Settings</strong> so letters pre-fill them. (3) Verify the address under System → Settings — it was set to <em>Governor's Drive, Salitran, Dasmariñas, Cavite</em>; edit if needed.</p>
    <a class="btn btn-orange btn-sm mt-3" href="<?= u('compliance/create_document.php') ?>">Open Create Document <i class="bi bi-arrow-right"></i></a>
  </div>
</div>
</body></html>