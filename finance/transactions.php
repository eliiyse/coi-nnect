<?php
require_once __DIR__ . '/../includes/auth.php';
require_permission('finance.view');
 $canManage = can('finance.manage');

define('UPLOAD_DIR', __DIR__ . '/../assets/uploads/receipts/');
define('UPLOAD_URL', 'assets/uploads/receipts/');
 $ALLOWED_UPLOADS = ['jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','webp'=>'image/webp','pdf'=>'application/pdf'];

function handle_receipt_upload(): ?string {
    if (empty($_FILES['receipt_file']) || $_FILES['receipt_file']['error'] === UPLOAD_ERR_NO_FILE) return null;
    global $ALLOWED_UPLOADS;
    $f = $_FILES['receipt_file'];
    if ($f['error'] !== UPLOAD_ERR_OK) { flash('danger', 'The file upload failed (error ' . $f['error'] . ').'); return ''; }
    if ($f['size'] > 5 * 1024 * 1024) { flash('danger', 'File is too large — maximum is 5 MB.'); return ''; }
    $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
    if (!isset($ALLOWED_UPLOADS[$ext])) { flash('danger', 'Only JPG, PNG, WEBP, and PDF files are allowed.'); return ''; }
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = finfo_file($finfo, $f['tmp_name']);
    finfo_close($finfo);
    if ($mime !== $ALLOWED_UPLOADS[$ext]) { flash('danger', 'The file content does not match its extension.'); return ''; }
    if (!is_dir(UPLOAD_DIR)) mkdir(UPLOAD_DIR, 0775, true);
    $newname = date('Ymd-His') . '-' . bin2hex(random_bytes(6)) . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], UPLOAD_DIR . $newname)) { flash('danger', 'Could not save the uploaded file.'); return ''; }
    return $newname;
}

function save_receipt_for_txn(int $txnId, string $ref, string $num, ?string $file, float $amount, string $date, string $status): void {
    $existing = row('SELECT * FROM financial_receipts WHERE transaction_id=?', [$txnId]);
    $rStatus = $status === 'Verified' ? 'Verified' : 'Pending';
    if ($existing) {
        $keep = $file ?? $existing['receipt_file'];
        db()->prepare('UPDATE financial_receipts SET receipt_number=?, receipt_date=?, amount=?, receipt_file=?, status=?, remarks=? WHERE id=?')
           ->execute([$num ?: $existing['receipt_number'], $date, $amount ?: (float)$existing['amount'], $keep, $rStatus,
                      $existing['remarks'], $existing['id']]);
        if ($file && $existing['receipt_file'] && $existing['receipt_file'] !== $file) @unlink(UPLOAD_DIR . $existing['receipt_file']);
    } else {
        db()->prepare('INSERT INTO financial_receipts (receipt_number, transaction_id, receipt_date, amount, receipt_file, status, remarks, created_by) VALUES (?,?,?,?,?,?,?,?)')
           ->execute([$num !== '' ? $num : unique_code('financial_receipts', 'receipt_number', 'RCPT-'), $txnId, $date, $amount, $file, $rStatus, 'Recorded with transaction', $_SESSION['user_id']]);
    }
    if ($num !== '' && trim($ref ?? '') === '') {
        db()->prepare('UPDATE financial_transactions SET receipt_ref=? WHERE id=?')->execute([$num, $txnId]);
    }
    log_activity('Recorded receipt', 'Finance', $txnId, ($num ?: '(file only)') . ' for transaction #' . $txnId);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'save' && $canManage) {
        $type = $_POST['transaction_type'] === 'Expense' ? 'Expense' : 'Income';
        $cat = (int)$_POST['category_id'];
        $date = $_POST['transaction_date'] ?: date('Y-m-d');
        $sem = in_array($_POST['semester'] ?? '', ['1st Semester', '2nd Semester'], true) ? $_POST['semester'] : null;
        $amount = (float)$_POST['amount'];
        $desc = trim($_POST['description'] ?? '');
        $ref = trim($_POST['reference_number'] ?? '') ?: unique_code('financial_transactions', 'reference_number', 'TXN-');
        $rnum = trim($_POST['new_receipt_number'] ?? '');
        $editId = (int)($_POST['id'] ?? 0);
        $ownReceipt = $editId ? row('SELECT id FROM financial_receipts WHERE transaction_id=?', [$editId]) : null;
        $ownReceiptId = $ownReceipt ? (int)$ownReceipt['id'] : 0;
        if (!$cat || $amount <= 0 || $desc === '') {
            flash('danger', 'Category, a positive amount, and a description are required.');
        } elseif (is_taken('financial_transactions', 'reference_number', $ref, $editId)) {
            flash('danger', 'Reference number "' . e($ref) . '" is already used by another transaction.');
        } elseif ($rnum !== '' && is_taken('financial_receipts', 'receipt_number', $rnum, $ownReceiptId)) {
            flash('danger', 'Receipt number "' . e($rnum) . '" is already recorded on another receipt.');
        } else {
            $upload = handle_receipt_upload();
            if ($upload === '') $upload = null;
            $status = ($_POST['save_as'] ?? 'Draft') === 'Submitted' ? 'Submitted' : 'Draft';
            $vals = [$ref, $date, $sem, $type, $cat, $desc, $amount, trim($_POST['payment_method'] ?? 'Cash'),
                     trim($_POST['payee_source'] ?? ''), trim($_POST['receipt_ref'] ?? ''), trim($_POST['supporting_doc_ref'] ?? ''),
                     trim($_POST['remarks'] ?? ''), $status];
            if (!empty($_POST['id'])) {
                $old = row('SELECT status FROM financial_transactions WHERE id=?', [(int)$_POST['id']]);
                if ($old && !in_array($old['status'], ['Draft', 'Rejected'], true)) {
                    flash('warning', 'Only Draft or Rejected transactions can be edited.');
                    redirect(u('finance/transactions.php'));
                }
                db()->prepare('UPDATE financial_transactions SET reference_number=?, transaction_date=?, semester=?, transaction_type=?, category_id=?, description=?, amount=?, payment_method=?, payee_source=?, receipt_ref=?, supporting_doc_ref=?, remarks=?, status=? WHERE id=?')
                   ->execute([...$vals, (int)$_POST['id']]);
                $id = (int)$_POST['id'];
                $msg = 'Transaction successfully updated.';
                if ($status === 'Submitted') db()->prepare("INSERT INTO financial_verifications (transaction_id, action, user_id, remarks) VALUES (?,'Submitted',?,'Submitted for verification.')")->execute([$id, $_SESSION['user_id']]);
            } else {
                db()->prepare('INSERT INTO financial_transactions (reference_number, transaction_date, semester, transaction_type, category_id, description, amount, payment_method, payee_source, receipt_ref, supporting_doc_ref, remarks, status, created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                   ->execute([...$vals, $_SESSION['user_id']]);
                $id = (int)db()->lastInsertId();
                $msg = $status === 'Submitted' ? 'Transaction submitted for verification.' : 'Financial transaction successfully saved.';
                if ($status === 'Submitted') db()->prepare("INSERT INTO financial_verifications (transaction_id, action, user_id, remarks) VALUES (?,'Submitted',?,'Submitted for verification.')")->execute([$id, $_SESSION['user_id']]);
            }
            if ($rnum !== '' || $upload !== null) {
                save_receipt_for_txn($id, trim($_POST['receipt_ref'] ?? ''), $rnum, $upload, $amount, $date, $status);
            }
            log_activity($status === 'Submitted' ? 'Submitted transaction' : 'Added financial transaction', 'Finance', $id, $ref . ' — ' . $desc);
            flash('success', $msg . ($rnum !== '' || $upload ? ' Receipt attached.' : ''));
        }
    }

    if ($action === 'submit' && $canManage) {
        $t = row("SELECT * FROM financial_transactions WHERE id=? AND status IN ('Draft','Rejected')", [(int)$_POST['id']]);
        if ($t) {
            db()->prepare("UPDATE financial_transactions SET status='Submitted' WHERE id=?")->execute([$t['id']]);
            db()->prepare("INSERT INTO financial_verifications (transaction_id, action, user_id, remarks) VALUES (?,'Submitted',?,'Submitted for verification.')")->execute([$t['id'], $_SESSION['user_id']]);
            log_activity('Submitted transaction', 'Finance', (int)$t['id'], $t['reference_number'] . ' — ' . $t['description']);
            flash('success', 'Transaction submitted for verification.');
        }
    }

    if ($action === 'delete' && $canManage) {
        $t = row("SELECT * FROM financial_transactions WHERE id=? AND status='Draft'", [(int)$_POST['id']]);
        if ($t) {
            $r = row('SELECT * FROM financial_receipts WHERE transaction_id=?', [$t['id']]);
            if ($r && $r['receipt_file']) @unlink(UPLOAD_DIR . $r['receipt_file']);
            db()->prepare('DELETE FROM financial_transactions WHERE id=?')->execute([$t['id']]);
            log_activity('Deleted draft transaction', 'Finance', (int)$t['id'], $t['reference_number']);
            flash('success', 'Draft transaction deleted.');
        }
    }

    if ($action === 'add_receipt' && $canManage) {
        $t = row('SELECT * FROM financial_transactions WHERE id=?', [(int)$_POST['transaction_id']]);
        $num = trim($_POST['receipt_number'] ?? '');
        $rRef = trim($_POST['receipt_reference'] ?? '');
        $ownR = $t ? row('SELECT id FROM financial_receipts WHERE transaction_id=?', [$t['id']]) : null;
        $ownRId = $ownR ? (int)$ownR['id'] : 0;
        if (!$t || $num === '') {
            flash('danger', 'A receipt number is required.');
        } elseif (is_taken('financial_receipts', 'receipt_number', $num, $ownRId)) {
            flash('danger', 'Receipt number "' . e($num) . '" is already recorded on another receipt.');
        } elseif ($rRef !== '' && is_taken('financial_receipts', 'receipt_reference', $rRef, $ownRId)) {
            flash('danger', 'Receipt reference "' . e($rRef) . '" is already recorded on another receipt.');
        } else {
            $upload = handle_receipt_upload();
            if ($upload === '') $upload = null;
            $existing = row('SELECT * FROM financial_receipts WHERE transaction_id=?', [$t['id']]);
            $rStatus = $t['status'] === 'Verified' ? 'Verified' : 'Pending';
            if ($existing) {
                $file = $upload ?? $existing['receipt_file'];
                db()->prepare('UPDATE financial_receipts SET receipt_number=?, receipt_date=?, amount=?, issued_to=?, receipt_reference=?, receipt_file=?, status=?, remarks=? WHERE id=?')
                   ->execute([$num, $_POST['receipt_date'] ?: date('Y-m-d'), (float)$_POST['amount'], trim($_POST['issued_to'] ?? ''),
                              trim($_POST['receipt_reference'] ?? ''), $file, $rStatus, trim($_POST['rremarks'] ?? ''), $existing['id']]);
                if ($upload && $existing['receipt_file'] && $existing['receipt_file'] !== $upload) @unlink(UPLOAD_DIR . $existing['receipt_file']);
                flash('success', 'Receipt updated for ' . e($t['reference_number']) . '.');
            } else {
                db()->prepare('INSERT INTO financial_receipts (receipt_number, transaction_id, receipt_date, amount, issued_to, receipt_reference, receipt_file, status, remarks, created_by) VALUES (?,?,?,?,?,?,?,?,?,?)')
                   ->execute([$num, $t['id'], $_POST['receipt_date'] ?: date('Y-m-d'), (float)$_POST['amount'], trim($_POST['issued_to'] ?? ''),
                              trim($_POST['receipt_reference'] ?? ''), $upload, $rStatus, trim($_POST['rremarks'] ?? ''), $_SESSION['user_id']]);
                if (trim($t['receipt_ref'] ?? '') === '') {
                    db()->prepare('UPDATE financial_transactions SET receipt_ref=? WHERE id=?')->execute([$num, $t['id']]);
                }
                flash('success', 'Receipt recorded for ' . e($t['reference_number']) . '.');
            }
            log_activity('Recorded receipt', 'Finance', (int)$t['id'], $num . ' for ' . $t['reference_number'] . ($upload ? ' (with file)' : ''));
        }
    }

    if ($action === 'remove_receipt' && $canManage) {
        $r = row('SELECT r.*, t.reference_number FROM financial_receipts r JOIN financial_transactions t ON t.id=r.transaction_id WHERE r.id=?', [(int)$_POST['receipt_id']]);
        if ($r) {
            if ($r['receipt_file']) @unlink(UPLOAD_DIR . $r['receipt_file']);
            db()->prepare('DELETE FROM financial_receipts WHERE id=?')->execute([$r['id']]);
            log_activity('Removed receipt', 'Finance', (int)$r['transaction_id'], $r['receipt_number'] . ' from ' . $r['reference_number']);
            flash('success', 'Receipt removed from ' . e($r['reference_number']) . '.');
        }
    }
    redirect(u('finance/transactions.php'));
}

 $q = trim($_GET['q'] ?? ''); $type = $_GET['type'] ?? ''; $cat = (int)($_GET['cat'] ?? 0);
 $status = $_GET['status'] ?? ''; $from = $_GET['from'] ?? ''; $to = $_GET['to'] ?? ''; $sem = $_GET['sem'] ?? '';
 $proofF = $_GET['proof'] ?? '';
 $w = []; $p = [];
if ($q !== '') { $like = "%$q%"; $w[] = '(t.reference_number LIKE ? OR t.description LIKE ? OR t.payee_source LIKE ?)'; array_push($p, $like, $like, $like); }
if ($type) { $w[] = 't.transaction_type=?'; $p[] = $type; }
if ($cat) { $w[] = 't.category_id=?'; $p[] = $cat; }
if ($status) { $w[] = 't.status=?'; $p[] = $status; }
if ($sem) { $w[] = 't.semester=?'; $p[] = $sem; }
if ($proofF === 'with') $w[] = 'r.id IS NOT NULL';
if ($proofF === 'none') $w[] = 'r.id IS NULL';
if ($proofF === 'file') $w[] = 'r.receipt_file IS NOT NULL';
if ($from) { $w[] = 't.transaction_date >= ?'; $p[] = $from; }
if ($to)   { $w[] = 't.transaction_date <= ?'; $p[] = $to; }
 $where = $w ? 'WHERE ' . implode(' AND ', $w) : '';

if (($_GET['export'] ?? '') === 'csv') {
    $data = array_map(fn($r) => [$r['reference_number'], $r['transaction_date'], $r['semester'], $r['transaction_type'], $r['catName'],
        $r['description'], $r['amount'], $r['payment_method'], $r['payee_source'],
        $r['receipt_no'] ?: ($r['receipt_ref'] ?: ''), $r['receipt_file'] ? 'Yes' : 'No', $r['receipt_status'], $r['status'], $r['username']],
        rows("SELECT t.*, c.name catName, u.username, r.receipt_number receipt_no, r.receipt_file, r.status receipt_status
              FROM financial_transactions t
              JOIN financial_categories c ON c.id=t.category_id
              LEFT JOIN users u ON u.id=t.created_by
              LEFT JOIN financial_receipts r ON r.transaction_id=t.id
              $where ORDER BY t.transaction_date DESC", $p));
    export_csv('financial_transactions.csv',
        ['Reference','Date','Semester','Type','Category','Description','Amount','Payment Method','Payee/Source','Receipt No.','File Attached','Receipt Status','Status','Created By'], $data);
}

 $edit = null;
if (isset($_GET['edit'])) $edit = row('SELECT * FROM financial_transactions WHERE id=?', [(int)$_GET['edit']]);
 $editReceipt = null;
if ($edit) $editReceipt = row('SELECT * FROM financial_receipts WHERE transaction_id=?', [$edit['id']]);
 $showForm = ($canManage && ($edit || isset($_GET['add'])));
 $view = null;
if (isset($_GET['view'])) $view = row("SELECT t.*, c.name catName, u.username creator, v.username verifier,
                     r.id receipt_id, r.receipt_number receipt_no, r.receipt_date, r.amount receipt_amount,
                     r.issued_to, r.receipt_reference, r.receipt_file, r.status receipt_status, r.remarks receipt_remarks
              FROM financial_transactions t
              JOIN financial_categories c ON c.id=t.category_id
              LEFT JOIN users u ON u.id=t.created_by LEFT JOIN users v ON v.id=t.verified_by
              LEFT JOIN financial_receipts r ON r.transaction_id=t.id
              WHERE t.id=?", [(int)$_GET['view']]);
 $cats = rows('SELECT * FROM financial_categories ORDER BY type, name');
 $per = 12;
 $total = (int)scalar("SELECT COUNT(*) FROM financial_transactions t LEFT JOIN financial_receipts r ON r.transaction_id=t.id $where", $p);
 $list = rows("SELECT t.*, c.name catName, u.username creator, v.username verifier,
                     r.id receipt_id, r.receipt_number receipt_no, r.receipt_date, r.amount receipt_amount,
                     r.issued_to, r.receipt_reference, r.receipt_file, r.status receipt_status, r.remarks receipt_remarks
              FROM financial_transactions t
              JOIN financial_categories c ON c.id=t.category_id
              LEFT JOIN users u ON u.id=t.created_by LEFT JOIN users v ON v.id=t.verified_by
              LEFT JOIN financial_receipts r ON r.transaction_id=t.id
              $where ORDER BY t.transaction_date DESC, t.id DESC LIMIT $per OFFSET " . page_offset($per), $p);
 $page_title = 'Transactions';
require_once __DIR__ . '/../includes/header.php';
?>

<?php if ($showForm): ?>
<div class="card section-card mb-3">
  <div class="card-header"><i class="bi bi-receipt-cutoff me-2 text-orange"></i><strong><?= $edit ? 'Edit Transaction ' . e($edit['reference_number']) : 'New Financial Transaction' ?></strong>
    <a class="btn btn-sm btn-outline-navy ms-auto" href="<?= u('finance/transactions.php') ?>">Close</a></div>
  <div class="card-body">
    <form method="post" enctype="multipart/form-data" class="row g-3" id="txnForm">
      <?= csrf_field() ?><input type="hidden" name="action" value="save">
      <?php if ($edit): ?><input type="hidden" name="id" value="<?= $edit['id'] ?>"><?php endif; ?>
      <div class="col-md-3"><label class="form-label small fw-semibold">Reference Number</label>
        <input type="text" name="reference_number" class="form-control form-control-sm" value="<?= e($edit['reference_number'] ?? '') ?>" placeholder="Auto-generated if blank"></div>
      <div class="col-md-2"><label class="form-label small fw-semibold">Date *</label>
        <input type="date" name="transaction_date" class="form-control form-control-sm" value="<?= e($edit['transaction_date'] ?? date('Y-m-d')) ?>" required></div>
      <div class="col-md-2"><label class="form-label small fw-semibold">Semester</label>
        <select name="semester" class="form-select form-select-sm"><option value="">— None —</option>
          <?php foreach (['1st Semester', '2nd Semester'] as $smOpt): ?>
            <option <?= ($edit['semester'] ?? '') === $smOpt ? 'selected' : '' ?>><?= $smOpt ?></option>
          <?php endforeach; ?>
        </select></div>
      <div class="col-md-2"><label class="form-label small fw-semibold">Type *</label>
        <select name="transaction_type" class="form-select form-select-sm" id="txnType">
          <option <?= ($edit['transaction_type'] ?? '') === 'Income' ? 'selected' : '' ?>>Income</option>
          <option <?= ($edit['transaction_type'] ?? '') === 'Expense' ? 'selected' : '' ?>>Expense</option>
        </select></div>
      <div class="col-md-3"><label class="form-label small fw-semibold">Category *</label>
        <select name="category_id" class="form-select form-select-sm" id="txnCat" required>
          <?php $curType = $edit['transaction_type'] ?? 'Income'; $curCat = (int)($edit['category_id'] ?? 0);
          foreach ($cats as $c): ?>
            <option value="<?= $c['id'] ?>" data-type="<?= e($c['type']) ?>" class="<?= $c['type'] === $curType ? '' : 'd-none' ?>" <?= $c['id'] == $curCat ? 'selected' : '' ?>><?= e($c['type'] . ' — ' . $c['name']) ?></option>
          <?php endforeach; ?>
        </select></div>
      <div class="col-md-6"><label class="form-label small fw-semibold">Description *</label>
        <input type="text" name="description" class="form-control form-control-sm" value="<?= e($edit['description'] ?? '') ?>" required></div>
      <div class="col-md-3"><label class="form-label small fw-semibold">Amount *</label>
        <input type="number" step="0.01" min="0.01" name="amount" class="form-control form-control-sm" value="<?= e($edit['amount'] ?? '') ?>" required></div>
      <div class="col-md-3"><label class="form-label small fw-semibold">Payment Method</label>
        <select name="payment_method" class="form-select form-select-sm"><?php foreach (['Cash','Bank Transfer','Online Transfer','Check','Other'] as $m): ?>
          <option <?= ($edit['payment_method'] ?? 'Cash') === $m ? 'selected' : '' ?>><?= $m ?></option><?php endforeach; ?></select></div>
      <div class="col-md-3"><label class="form-label small fw-semibold"><?= $curType === 'Expense' ? 'Payee' : 'Source' ?></label>
        <input type="text" name="payee_source" class="form-control form-control-sm" value="<?= e($edit['payee_source'] ?? '') ?>"></div>
      <div class="col-md-3"><label class="form-label small fw-semibold">Supporting Doc Reference</label>
        <input type="text" name="supporting_doc_ref" class="form-control form-control-sm" value="<?= e($edit['supporting_doc_ref'] ?? '') ?>"></div>
      <div class="col-md-3"><label class="form-label small fw-semibold">Remarks</label>
        <input type="text" name="remarks" class="form-control form-control-sm" value="<?= e($edit['remarks'] ?? '') ?>"></div>

      <div class="col-12"><hr class="my-1"></div>

      <div class="col-md-3"><label class="form-label small fw-semibold">Receipt No. <span class="text-muted fw-normal">(optional)</span></label>
        <input type="text" name="new_receipt_number" class="form-control form-control-sm" value="<?= e($editReceipt['receipt_number'] ?? '') ?>" placeholder="e.g., OR-2024-001"></div>
      <div class="col-md-9">
        <label class="form-label small fw-semibold">Attach Receipt File <span class="text-muted fw-normal">(photo or PDF, max 5 MB — optional)</span></label>
        <div class="dropzone" id="txnDropzone">
          <i class="bi bi-cloud-arrow-up"></i>
          <div class="dz-text">Drag &amp; drop the receipt here, or <span class="dz-browse">browse</span></div>
          <div class="dz-file xsmall mt-1" id="txnDzFile"><?= $editReceipt && $editReceipt['receipt_file'] ? 'Current file: ' . e($editReceipt['receipt_file']) . ' — drop a new file to replace it.' : 'No file selected' ?></div>
          <input type="file" name="receipt_file" id="txnFile" class="d-none" accept=".jpg,.jpeg,.png,.webp,.pdf">
        </div>
      </div>

      <div class="col-12 d-flex gap-2 justify-content-end">
        <a class="btn btn-light btn-sm" href="<?= u('finance/transactions.php') ?>">Cancel</a>
        <?php if (!$edit || in_array($edit['status'], ['Draft','Rejected'], true)): ?>
        <button name="save_as" value="Draft" class="btn btn-outline-navy btn-sm">Save as Draft</button>
        <button name="save_as" value="Submitted" class="btn btn-orange btn-sm"><i class="bi bi-send"></i> Save &amp; Submit</button>
        <?php else: ?>
        <button class="btn btn-orange btn-sm"><i class="bi bi-check-lg"></i> Save Changes</button>
        <?php endif; ?>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<?php if ($view):
    $vFile = $view['receipt_file'] ? u(UPLOAD_URL . $view['receipt_file']) : '';
    $vExt = strtolower(pathinfo((string)$view['receipt_file'], PATHINFO_EXTENSION));
    $tRows = [
        ['Date', d_fmt($view['transaction_date'])],
        ['Semester', e($view['semester'] ?: '—')],
        ['Type', e($view['transaction_type'])],
        ['Category', e($view['catName'])],
        ['Description', e($view['description'])],
        ['Amount', money($view['amount'])],
        ['Payment Method', e($view['payment_method'] ?: '—')],
        ['Payee / Source', e($view['payee_source'] ?: '—')],
        ['Receipt Ref', e($view['receipt_ref'] ?: '—')],
        ['Supporting Doc', e($view['supporting_doc_ref'] ?: '—')],
        ['Status', badge($view['status'])],
        ['Created By', e($view['creator'] ?: '—')],
        ['Verified By', $view['verifier'] ? e($view['verifier']) . ' (' . dt_fmt($view['verification_date']) . ')' : '—'],
        ['Verification Remarks', e($view['verification_remarks'] ?: '—')],
        ['Remarks', e($view['remarks'] ?: '—')],
    ];
    $rRows = [
        ['Receipt Number', e($view['receipt_no'])],
        ['Date', d_fmt($view['receipt_date'])],
        ['Amount', money($view['receipt_amount'])],
        ['Issued To / From', e($view['issued_to'] ?: '—')],
        ['Reference', e($view['receipt_reference'] ?: '—')],
        ['Status', badge($view['receipt_status'])],
        ['Remarks', e($view['receipt_remarks'] ?: '—')],
    ];
?>
<div class="card section-card mb-3">
  <div class="card-header"><i class="bi bi-eye me-2 text-orange"></i><strong>Transaction <?= e($view['reference_number']) ?></strong>
    <a class="btn btn-sm btn-outline-navy ms-auto" href="<?= u('finance/transactions.php') ?>">Close</a></div>
  <div class="card-body">
    <div class="row g-4">
      <div class="col-lg-6">
        <table class="table table-sm small mb-0">
          <?php foreach ($tRows as [$k, $val]): ?><tr><th class="text-muted" style="width:38%"><?= $k ?></th><td><?= $val ?></td></tr><?php endforeach; ?>
        </table>
      </div>
      <div class="col-lg-6">
        <?php if ($view['receipt_id']): ?>
        <table class="table table-sm small mb-3">
          <?php foreach ($rRows as [$k, $val]): ?><tr><th class="text-muted" style="width:38%"><?= $k ?></th><td><?= $val ?></td></tr><?php endforeach; ?>
        </table>
        <?php if ($vFile && $vExt === 'pdf'): ?>
          <iframe src="<?= e($vFile) ?>" class="w-100 border rounded" style="height:520px"></iframe>
          <a href="<?= e($vFile) ?>" target="_blank" class="btn btn-orange btn-sm mt-2"><i class="bi bi-box-arrow-up-right"></i> Open in new tab</a>
        <?php elseif ($vFile): ?>
          <a href="<?= e($vFile) ?>" target="_blank"><img src="<?= e($vFile) ?>" alt="Receipt" class="img-fluid border rounded"></a>
          <div><a href="<?= e($vFile) ?>" target="_blank" class="btn btn-orange btn-sm mt-2"><i class="bi bi-box-arrow-up-right"></i> Open in new tab</a></div>
        <?php else: ?>
          <div class="text-muted small">No file attached to this receipt.</div>
        <?php endif; ?>
        <?php else: ?>
          <div class="text-muted small">No receipt recorded for this transaction.</div>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>
<?php endif; ?>

<div class="card section-card mb-3"><div class="card-body">
  <form class="row g-2 align-items-end" method="get">
    <div class="col-12 col-md-3"><label class="form-label small fw-semibold">Search</label>
      <input type="text" name="q" class="form-control form-control-sm" placeholder="Reference or description" value="<?= e($q) ?>"></div>
    <div class="col-6 col-md-2"><label class="form-label small fw-semibold">Type</label>
      <select name="type" class="form-select form-select-sm"><option value="">All</option><option <?= $type === 'Income' ? 'selected' : '' ?>>Income</option><option <?= $type === 'Expense' ? 'selected' : '' ?>>Expense</option></select></div>
    <div class="col-6 col-md-2"><label class="form-label small fw-semibold">Category</label>
      <select name="cat" class="form-select form-select-sm"><option value="0">All</option>
        <?php foreach ($cats as $c): ?><option value="<?= $c['id'] ?>" <?= $cat === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?></select></div>
    <div class="col-6 col-md-2"><label class="form-label small fw-semibold">Status</label>
      <select name="status" class="form-select form-select-sm"><option value="">All</option>
        <?php foreach (['Draft','Submitted','Verified','Rejected'] as $st): ?><option <?= $status === $st ? 'selected' : '' ?>><?= $st ?></option><?php endforeach; ?></select></div>
    <div class="col-6 col-md-2"><label class="form-label small fw-semibold">Proof</label>
      <select name="proof" class="form-select form-select-sm">
        <option value="">All</option>
        <option value="with" <?= $proofF === 'with' ? 'selected' : '' ?>>With receipt</option>
        <option value="file" <?= $proofF === 'file' ? 'selected' : '' ?>>With attached file</option>
        <option value="none" <?= $proofF === 'none' ? 'selected' : '' ?>>No receipt</option>
      </select></div>
    <div class="col-6 col-md-2"><label class="form-label small fw-semibold">Semester</label>
      <select name="sem" class="form-select form-select-sm"><option value="">All semesters</option>
        <?php foreach (['1st Semester', '2nd Semester'] as $smOpt): ?><option <?= $sem === $smOpt ? 'selected' : '' ?>><?= $smOpt ?></option><?php endforeach; ?></select></div>
    <div class="col-6 col-md-2"><label class="form-label small fw-semibold">From</label><input type="date" name="from" class="form-control form-control-sm" value="<?= e($from) ?>"></div>
    <div class="col-6 col-md-2"><label class="form-label small fw-semibold">To</label><input type="date" name="to" class="form-control form-control-sm" value="<?= e($to) ?>"></div>
    <div class="col-12 col-md-3 d-flex gap-2">
      <button class="btn btn-orange btn-sm flex-fill"><i class="bi bi-search"></i> Filter</button>
      <a class="btn btn-outline-navy btn-sm" href="<?= u('finance/transactions.php?export=csv') ?>"><i class="bi bi-download"></i> CSV</a>
      <?php if ($canManage && !$showForm): ?><a class="btn btn-orange btn-sm" href="<?= u('finance/transactions.php?add=1') ?>"><i class="bi bi-plus-lg"></i> New</a><?php endif; ?>
    </div>
  </form>
</div></div>

<div class="card section-card">
  <div class="card-header"><i class="bi bi-arrow-left-right me-2 text-orange"></i><strong>Transactions &amp; Receipts</strong><span class="text-muted small ms-2"><?= $total ?> record(s)</span></div>
  <div class="table-responsive"><table class="table table-hover align-middle mb-0">
    <thead><tr><th>Reference</th><th>Date</th><th>Type</th><th>Category</th><th>Description</th><th class="text-end">Amount</th><th>Proof</th><th>Status</th><th class="text-end">Actions</th></tr></thead>
    <tbody>
    <?php if (!$list): ?><tr><td colspan="9" class="text-center text-muted small py-4">No transactions found.</td></tr><?php endif; ?>
    <?php foreach ($list as $t): $hasReceipt = (bool)$t['receipt_id']; $proofLabel = $t['receipt_no'] ?: ($t['receipt_ref'] ?: ''); ?>
      <tr>
        <td class="small fw-semibold text-navy"><?= e($t['reference_number']) ?></td>
        <td class="small"><?= d_fmt($t['transaction_date']) ?><?= $t['semester'] ? '<div class="xsmall text-muted">' . e($t['semester']) . '</div>' : '' ?></td>
        <td><?= badge($t['transaction_type']) ?></td>
        <td class="small"><?= e($t['catName']) ?></td>
        <td class="small"><?= e($t['description']) ?></td>
        <td class="small text-end fw-bold <?= $t['transaction_type'] === 'Income' ? 'text-success' : 'text-danger' ?>"><?= money($t['amount']) ?></td>
        <td>
          <?php if ($hasReceipt || $proofLabel !== ''): ?>
            <a class="btn btn-sm btn-light border" href="<?= u('finance/transactions.php?view=' . $t['id']) ?>">
              <i class="bi <?= $t['receipt_file'] ? 'bi-file-earmark-arrow-up text-orange' : 'bi-receipt text-muted' ?>"></i> <?= e($proofLabel ?: 'Details') ?></a>
          <?php else: ?>
            <span class="text-muted xsmall">— none —</span>
          <?php endif; ?>
        </td>
        <td><?= badge($t['status']) ?></td>
        <td class="text-end">
          <div class="dropdown">
            <button class="btn btn-sm btn-light border" data-bs-toggle="dropdown"><i class="bi bi-three-dots-vertical"></i></button>
            <div class="dropdown-menu dropdown-menu-end">
              <a class="dropdown-item" href="<?= u('finance/transactions.php?view=' . $t['id']) ?>"><i class="bi bi-eye me-2"></i>View details</a>
              <a class="dropdown-item" href="<?= u('finance/transactions.php?edit=' . $t['id']) ?>"><i class="bi bi-pencil-square me-2"></i>Edit transaction &amp; receipt</a>
              <?php if ($canManage): ?>
                <a class="dropdown-item" href="#" data-bs-toggle="modal" data-bs-target="#receiptModal"
                   data-tid="<?= $t['id'] ?>" data-tref="<?= e($t['reference_number']) ?>" data-tamount="<?= e(number_format((float)$t['amount'], 2, '.', '')) ?>"
                   <?= $hasReceipt ? 'data-rno="' . e($t['receipt_no']) . '" data-rdate="' . e($t['receipt_date']) . '" data-ramount="' . e(number_format((float)$t['receipt_amount'], 2, '.', '')) . '" data-issued="' . e($t['issued_to'] ?? '') . '" data-refdoc="' . e($t['receipt_reference'] ?? '') . '" data-rremarks="' . e($t['receipt_remarks'] ?? '') . '" data-rfile="' . e($t['receipt_file'] ?? '') . '"' : '' ?>>
                   <i class="bi <?= $hasReceipt ? 'bi-pencil' : 'bi-receipt' ?> me-2"></i><?= $hasReceipt ? 'Edit receipt &amp; file' : 'Add receipt / attach file' ?></a>
                <?php if (in_array($t['status'], ['Draft','Rejected'], true)): ?>
                <?php if ($t['status'] !== 'Submitted'): ?>
                <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="submit"><input type="hidden" name="id" value="<?= $t['id'] ?>">
                  <button class="dropdown-item"><i class="bi bi-send me-2"></i>Submit for verification</button></form>
                <?php endif; ?>
                <form method="post" data-confirm="Delete draft transaction <?= e($t['reference_number']) ?>?">
                  <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $t['id'] ?>">
                  <button class="dropdown-item text-danger"><i class="bi bi-trash me-2"></i>Delete</button>
                </form>
                <?php endif; ?>
                <?php if ($hasReceipt): ?>
                <form method="post" data-confirm="Remove the receipt (and its attached file) from <?= e($t['reference_number']) ?>?">
                  <?= csrf_field() ?><input type="hidden" name="action" value="remove_receipt"><input type="hidden" name="receipt_id" value="<?= $t['receipt_id'] ?>">
                  <button class="dropdown-item text-danger"><i class="bi bi-file-earmark-x me-2"></i>Remove receipt</button>
                </form>
                <?php endif; ?>
              <?php endif; ?>
            </div>
          </div>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <div class="card-footer d-flex justify-content-between align-items-center bg-white">
    <span class="small text-muted">Page <?= page_num() ?> of <?= max(1, (int)ceil($total / $per)) ?></span>
    <?= pagination($total, $per, page_num(), array_filter(['q'=>$q,'type'=>$type,'cat'=>$cat ?: '','status'=>$status,'sem'=>$sem,'proof'=>$proofF,'from'=>$from,'to'=>$to])) ?>
  </div>
</div>

<div class="modal fade" id="txnModal" tabindex="-1"><div class="modal-dialog"><div class="modal-content">
  <div class="modal-header bg-navy text-white py-2"><h6 class="modal-title" id="txnModalTitle">Transaction</h6><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button></div>
  <div class="modal-body"><table class="table table-sm small mb-0" id="txnModalBody"></table></div>
</div></div></div>

<div class="modal fade" id="receiptViewModal" tabindex="-1"><div class="modal-dialog modal-sm"><div class="modal-content">
  <div class="modal-header bg-navy text-white py-2"><h6 class="modal-title"><i class="bi bi-receipt me-1"></i>Receipt</h6><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <table class="table table-sm small mb-0" id="receiptViewBody"></table>
    <div id="receiptViewFile" class="mt-2 d-none">
      <a href="#" target="_blank" class="btn btn-orange btn-sm w-100"><i class="bi bi-file-earmark-arrow-up"></i> Open attached file</a>
    </div>
  </div>
</div></div></div>

<div class="modal fade" id="receiptModal" tabindex="-1"><div class="modal-dialog"><div class="modal-content">
  <form method="post" enctype="multipart/form-data">
    <?= csrf_field() ?><input type="hidden" name="action" value="add_receipt"><input type="hidden" name="transaction_id" id="rmTid">
    <div class="modal-header"><h6 class="modal-title" id="rmTitle">Add Receipt</h6><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
    <div class="modal-body">
      <p class="small fw-semibold text-navy mb-2" id="rmTref"></p>
      <div class="row g-2">
        <div class="col-6"><label class="form-label small fw-semibold">Receipt Number *</label>
          <input type="text" name="receipt_number" id="rmNum" class="form-control form-control-sm" required></div>
        <div class="col-6"><label class="form-label small fw-semibold">Date</label>
          <input type="date" name="receipt_date" id="rmDate" class="form-control form-control-sm" value="<?= date('Y-m-d') ?>"></div>
        <div class="col-6"><label class="form-label small fw-semibold">Amount</label>
          <input type="number" step="0.01" min="0" name="amount" id="rmAmount" class="form-control form-control-sm"></div>
        <div class="col-6"><label class="form-label small fw-semibold">Issued To / Received From</label>
          <input type="text" name="issued_to" id="rmIssued" class="form-control form-control-sm"></div>
        <div class="col-12"><label class="form-label small fw-semibold">Reference (OR no., invoice no.)</label>
          <input type="text" name="receipt_reference" id="rmRefdoc" class="form-control form-control-sm"></div>
        <div class="col-12">
          <label class="form-label small fw-semibold">Attach Receipt File <span class="text-muted fw-normal">(photo or PDF, max 5 MB — optional)</span></label>
          <div class="dropzone" id="dropzone">
            <i class="bi bi-cloud-arrow-up"></i>
            <div class="dz-text">Drag &amp; drop the receipt here, or <span class="dz-browse">browse</span></div>
            <div class="dz-file xsmall mt-1" id="dzFile">No file selected</div>
            <input type="file" name="receipt_file" id="rmFile" class="d-none" accept=".jpg,.jpeg,.png,.webp,.pdf">
          </div>
          <div id="dzExisting" class="xsmall text-muted mt-1 d-none"></div>
        </div>
        <div class="col-12"><label class="form-label small fw-semibold">Remarks</label>
          <input type="text" name="rremarks" id="rmRemarks" class="form-control form-control-sm"></div>
      </div>
    </div>
    <div class="modal-footer py-2">
      <button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Cancel</button>
      <button class="btn btn-orange btn-sm" id="rmSubmit"><i class="bi bi-check-lg"></i> Save Receipt</button>
    </div>
  </form>
</div></div></div>

<script>
document.getElementById('txnModal').addEventListener('show.bs.modal', function(e){
  var d;
  try { d = JSON.parse(e.relatedTarget.dataset.txn); }
  catch (err) { document.getElementById('txnModalBody').innerHTML = '<tr><td class="text-danger">This record could not be loaded.</td></tr>'; return; }
  document.getElementById('txnModalTitle').textContent = d.ref;
  var rows = [['Date', d.date], ['Semester', d.sem || '—'], ['Type', d.type], ['Category', d.category], ['Description', d.description],
    ['Amount', '&#8369; ' + d.amount], ['Payment Method', d.method || '—'], ['Payee / Source', d.payee || '—'],
    ['Receipt Ref', d.receipt || '—'], ['Supporting Doc', d.support || '—'], ['Status', d.status],
    ['Created By', d.creator || '—'], ['Verified By', d.verifier ? d.verifier + ' (' + d.vdate + ')' : '—'],
    ['Verification Remarks', d.vremarks || '—'], ['Remarks', d.remarks || '—']];
  document.getElementById('txnModalBody').innerHTML = rows.map(function(r){
    return '<tr><th class="text-muted" style="width:40%">' + r[0] + '</th><td>' + (r[1] || '—') + '</td></tr>';
  }).join('');
});

document.getElementById('receiptViewModal').addEventListener('show.bs.modal', function(e){
  var d;
  try { d = JSON.parse(e.relatedTarget.dataset.txn); }
  catch (err) { document.getElementById('receiptViewBody').innerHTML = '<tr><td class="text-danger">This receipt could not be loaded.</td></tr>'; return; }
  var rows = [['Transaction', d.ref], ['Receipt Number', d.rno], ['Date', d.rdate], ['Amount', '&#8369; ' + d.ramount],
    ['Issued To / From', d.issued || '—'], ['Reference', d.refdoc || '—'], ['Status', d.rstatus], ['Remarks', d.rremarks || '—']];
  document.getElementById('receiptViewBody').innerHTML = rows.map(function(r){
    return '<tr><th class="text-muted" style="width:40%">' + r[0] + '</th><td>' + (r[1] || '—') + '</td></tr>';
  }).join('');
  var fileBox = document.getElementById('receiptViewFile');
  var fileLink = fileBox.querySelector('a');
  if (d.rfile) { fileLink.href = d.rfile; fileBox.classList.remove('d-none'); }
  else fileBox.classList.add('d-none');
});

document.getElementById('receiptModal').addEventListener('show.bs.modal', function(e){
  var b = e.relatedTarget;
  document.getElementById('rmTid').value = b.dataset.tid;
  document.getElementById('rmTref').textContent = 'Transaction ' + b.dataset.tref;
  var editing = !!b.dataset.rno;
  document.getElementById('rmTitle').textContent = editing ? 'Edit Receipt & File' : 'Add Receipt / Attach File';
  document.getElementById('rmNum').value = b.dataset.rno || '';
  document.getElementById('rmDate').value = b.dataset.rdate || '<?= date('Y-m-d') ?>';
  document.getElementById('rmAmount').value = b.dataset.ramount || b.dataset.tamount || '';
  document.getElementById('rmIssued').value = b.dataset.issued || '';
  document.getElementById('rmRefdoc').value = b.dataset.refdoc || '';
  document.getElementById('rmRemarks').value = b.dataset.rremarks || '';
  document.getElementById('rmFile').value = '';
  document.getElementById('dzFile').textContent = 'No file selected';
  var ex = document.getElementById('dzExisting');
  if (b.dataset.rfile) { ex.textContent = 'Current file: ' + b.dataset.rfile + ' — drop a new file to replace it.'; ex.classList.remove('d-none'); }
  else ex.classList.add('d-none');
  document.getElementById('rmSubmit').innerHTML = editing ? '<i class="bi bi-check-lg"></i> Update Receipt' : '<i class="bi bi-check-lg"></i> Save Receipt';
});

function wireDropzone(dzId, inputId, labelId) {
  var dz = document.getElementById(dzId);
  if (!dz) return;
  var input = document.getElementById(inputId);
  var label = document.getElementById(labelId);
  function showFile(f) {
    if (!f) { label.textContent = 'No file selected'; return; }
    var ok = /\.(jpe?g|png|webp|pdf)$/i.test(f.name);
    var sizeOk = f.size <= 5 * 1024 * 1024;
    label.textContent = f.name + ' (' + (f.size / 1024).toFixed(0) + ' KB)';
    label.style.color = (ok && sizeOk) ? '#157347' : '#b02a37';
    if (!ok) label.textContent += ' — not allowed (JPG, PNG, WEBP, PDF only)';
    if (!sizeOk) label.textContent += ' — too large (max 5 MB)';
  }
  dz.addEventListener('click', function(){ input.click(); });
  input.addEventListener('change', function(){ showFile(this.files[0]); });
  ['dragenter', 'dragover'].forEach(function (ev) {
    dz.addEventListener(ev, function (e) { e.preventDefault(); e.stopPropagation(); dz.classList.add('drag'); });
  });
  ['dragleave', 'drop'].forEach(function (ev) {
    dz.addEventListener(ev, function (e) { e.preventDefault(); e.stopPropagation(); dz.classList.remove('drag'); });
  });
  dz.addEventListener('drop', function (e) {
    if (e.dataTransfer.files.length) {
      input.files = e.dataTransfer.files;
      showFile(e.dataTransfer.files[0]);
    }
  });
}
wireDropzone('dropzone', 'rmFile', 'dzFile');
wireDropzone('txnDropzone', 'txnFile', 'txnDzFile');

var txnTypeEl = document.getElementById('txnType');
if (txnTypeEl) txnTypeEl.addEventListener('change', function(){
  var t = this.value;
  document.querySelectorAll('#txnCat option').forEach(function(o){ o.classList.toggle('d-none', o.dataset.type !== t); });
  var first = document.querySelector('#txnCat option[data-type="' + t + '"]');
  if (first) first.selected = true;
});
</script>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>