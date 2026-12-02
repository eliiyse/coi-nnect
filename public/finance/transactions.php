<?php
require_once __DIR__ . '/../../src/auth.php';
require_permission('finance.view');
if (isset($_GET['view'])) {
    redirect(u('finance/transaction_view.php?id=' . (int)$_GET['view']));
}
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
 $tx = ['inc' => 0.0, 'exp' => 0.0, 'Draft' => 0, 'Submitted' => 0, 'Verified' => 0, 'Rejected' => 0];
foreach (rows('SELECT status, transaction_type, COUNT(*) c, COALESCE(SUM(amount),0) s FROM financial_transactions GROUP BY status, transaction_type') as $sr) {
    $tx[$sr['status']] = ($tx[$sr['status']] ?? 0) + (int)$sr['c'];
    if ($sr['status'] === 'Verified') {
        if ($sr['transaction_type'] === 'Income') $tx['inc'] += (float)$sr['s'];
        else $tx['exp'] += (float)$sr['s'];
    }
}
 $tx['net'] = $tx['inc'] - $tx['exp'];
 $tx['all'] = $tx['Draft'] + $tx['Submitted'] + $tx['Verified'] + $tx['Rejected'];
 $fq = array_filter(['q' => $q, 'type' => $type, 'cat' => $cat ?: '', 'status' => $status, 'sem' => $sem, 'proof' => $proofF, 'from' => $from, 'to' => $to]);
 $advOpen = $cat || $sem || $proofF !== '' || $from !== '' || $to !== '';
 $page_title = 'Transactions';
require_once __DIR__ . '/../../src/header.php';
?>
<style>
.tx { --tx-line: rgba(11, 31, 58, 0.09); --tx-soft: #f6f7f9; display: block; }
.tx > * + * { margin-top: 1.15rem; }
.tx-stats { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 1rem; }
.tx-stat { display: flex; align-items: center; gap: .7rem; padding: 1rem; background: #fff; border: 1px solid var(--tx-line); border-radius: 12px; box-shadow: 0 1px 2px rgba(11, 31, 58, .04); min-width: 0; }
.tx-stat-ico { width: 2.4rem; height: 2.4rem; flex: none; display: grid; place-items: center; border-radius: 10px; font-size: 1.1rem; }
.tx-ico-ok { background: rgba(25, 135, 84, .12); color: #198754; }
.tx-ico-bad { background: rgba(220, 53, 69, .12); color: #dc3545; }
.tx-ico-navy { background: rgba(11, 31, 58, .08); color: var(--navy); }
.tx-ico-warn { background: rgba(242, 140, 40, .15); color: #c4701a; }
.tx-ico-mute { background: rgba(91, 107, 132, .13); color: var(--muted); }
.tx-stat-body { min-width: 0; }
.tx-stat-label { font-size: .68rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--muted); white-space: nowrap; }
.tx-stat-value { font-size: 1.05rem; font-weight: 700; color: var(--navy); line-height: 1.2; font-variant-numeric: tabular-nums; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.tx-stat-value.neg { color: #dc3545; }
.tx-card { background: #fff; border: 1px solid var(--tx-line); border-radius: 12px; box-shadow: 0 1px 2px rgba(11, 31, 58, .04); }
.tx-head { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem 1rem; padding: .9rem 1.15rem; border-bottom: 1px solid var(--tx-line); }
.tx-title { display: flex; align-items: center; gap: .55rem; margin: 0; color: var(--navy); font-size: .98rem; font-weight: 700; }
.tx-title i { color: var(--orange); }
.tx-count { font-size: .78rem; font-weight: 600; color: var(--muted); background: var(--tx-soft); border-radius: 999px; padding: .2rem .65rem; }
.tx-head-end { margin-left: auto; display: flex; flex-wrap: wrap; gap: .5rem; }
.tx-filters { padding: .9rem 1.15rem; background: var(--tx-soft); border-bottom: 1px solid var(--tx-line); }
.tx-frow { display: flex; flex-wrap: wrap; align-items: center; gap: .65rem 1rem; }
.tx-search { flex: 1 1 240px; max-width: 360px; }
.tx-search .form-control, .tx-search .btn { min-height: 2.35rem; }
.tx-chips { display: flex; flex-wrap: wrap; gap: .4rem; }
.tx-chip { position: relative; margin: 0; }
.tx-chip input { position: absolute; opacity: 0; pointer-events: none; }
.tx-chip span { display: inline-flex; align-items: center; gap: .4rem; padding: .42rem .8rem; border: 1px solid var(--tx-line); border-radius: 999px; background: #fff; color: var(--muted); font-size: .8rem; font-weight: 600; line-height: 1; cursor: pointer; transition: border-color 150ms ease, color 150ms ease, background-color 150ms ease; }
.tx-chip span:hover { border-color: rgba(11, 31, 58, .25); color: var(--navy); }
.tx-chip input:checked + span { background: var(--navy); border-color: var(--navy); color: #fff; }
.tx-chip input:focus-visible + span { box-shadow: 0 0 0 3px rgba(242, 140, 40, .3); }
.tx-chip b { font-weight: 700; opacity: .7; }
.tx-chip input:checked + span b { opacity: 1; color: var(--orange); }
.tx-sep { width: 1px; align-self: stretch; background: var(--tx-line); }
.tx-adv-toggle { margin-left: auto; display: inline-flex; min-height: 2.1rem; align-items: center; gap: .4rem; padding: .42rem .8rem; border: 1px solid var(--tx-line); border-radius: 8px; background: #fff; color: var(--navy); font-size: .8rem; font-weight: 700; cursor: pointer; }
.tx-adv-toggle[aria-expanded="true"] { border-color: var(--orange); }
.tx-adv-dot { width: .5rem; height: .5rem; border-radius: 50%; background: var(--orange); }
.tx-adv-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: .8rem; margin-top: .9rem; padding-top: .9rem; border-top: 1px dashed var(--tx-line); }
.tx-adv-grid[hidden] { display: none; }
.tx-adv-actions { display: flex; align-items: flex-end; gap: .5rem; }
.tx label.tx-l, .tx-fields label, .tx-adv-grid label { display: block; margin-bottom: .3rem; font-size: .7rem; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: var(--muted); }
.tx .form-control, .tx .form-select { min-height: 2.4rem; border-radius: 8px; border-color: rgba(11, 31, 58, .16); font-size: .88rem; }
.tx .form-control:focus, .tx .form-select:focus { border-color: var(--orange); box-shadow: 0 0 0 3px rgba(242, 140, 40, .18); }
.tx .input-group-text { min-height: 2.4rem; background: var(--tx-soft); color: var(--muted); font-weight: 700; border-radius: 8px 0 0 8px; }
.tx .input-group > .form-control { border-radius: 0 8px 8px 0; }
.tx-form { padding: 1.15rem; }
.tx-section { display: flex; align-items: center; gap: .5rem; margin: 0 0 .9rem; font-size: .72rem; font-weight: 700; letter-spacing: .07em; text-transform: uppercase; color: var(--muted); }
.tx-section i { color: var(--orange); font-size: .95rem; }
.tx-hr { border: 0; border-top: 1px solid var(--tx-line); margin: 1.2rem 0; }
.tx-fields { display: grid; grid-template-columns: repeat(12, minmax(0, 1fr)); gap: .9rem; }
.tx-fields > div { grid-column: span 12; min-width: 0; }
.tx-actions { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: .5rem; margin-top: 1.2rem; }
.tx-table { margin: 0; font-size: .86rem; }
.tx-table thead th { padding: .7rem 1rem; background: var(--tx-soft); border-bottom: 1px solid var(--tx-line); color: var(--muted); font-size: .7rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; white-space: nowrap; }
.tx-table tbody td { padding: .8rem 1rem; border-bottom: 1px solid var(--tx-line); vertical-align: middle; }
.tx-table tbody tr:last-child td { border-bottom: 0; }
.tx-table.table-hover tbody tr:hover > * { background: rgba(242, 140, 40, .05); }
.tx-ref { display: block; font-weight: 700; color: var(--navy); }
.tx-sm { display: block; font-size: .76rem; color: var(--muted); }
.tx-table tbody td { white-space: nowrap; }
.tx-det { width: 100%; max-width: 0; }
.tx-desc { display: block; font-weight: 600; color: var(--ink); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.tx-det .tx-sm { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.tx-amt { font-weight: 700; text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
.tx-amt.in { color: #198754; }
.tx-amt.out { color: #dc3545; }
.tx-proof { display: inline-flex; align-items: center; gap: .35rem; max-width: 13ch; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.tx-none { color: var(--muted); font-size: .76rem; }
.tx-ops { display: inline-flex; gap: .35rem; justify-content: flex-end; }
.tx-ops .btn { min-height: 2.1rem; min-width: 2.1rem; display: inline-flex; align-items: center; justify-content: center; gap: .35rem; border-radius: 8px; }
.tx-wrap:has(.dropdown-menu.show) { overflow: visible; }
.tx .dropdown-menu { padding: .35rem; border: 1px solid var(--tx-line); border-radius: 10px; box-shadow: 0 12px 28px rgba(11, 31, 58, .14); font-size: .85rem; }
.tx .dropdown-item { padding: .5rem .75rem; border-radius: 6px; }
.tx-empty { padding: 3rem 1rem; text-align: center; color: var(--muted); }
.tx-empty i { display: block; margin-bottom: .6rem; font-size: 2.4rem; color: rgba(11, 31, 58, .25); }
.tx-empty strong { display: block; margin-bottom: .25rem; color: var(--navy); font-size: 1rem; }
.tx-foot { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .75rem; padding: .85rem 1.15rem; border-top: 1px solid var(--tx-line); background: #fff; border-radius: 0 0 12px 12px; }
.tx-foot .pagination { margin: 0; gap: .25rem; }
.tx-foot .page-link { min-width: 2.2rem; border-radius: 8px; text-align: center; font-size: .82rem; }
.tx .btn { display: inline-flex; align-items: center; justify-content: center; gap: .4rem; border-radius: 8px; font-weight: 600; }
@media (min-width: 768px) {
  .tx-fields .c-2, .tx-fields .c-3, .tx-fields .c-4 { grid-column: span 6; }
  .tx-fields .c-6, .tx-fields .c-9 { grid-column: span 12; }
}
@media (min-width: 1200px) {
  .tx-fields .c-2 { grid-column: span 2; }
  .tx-fields .c-3 { grid-column: span 3; }
  .tx-fields .c-4 { grid-column: span 4; }
  .tx-fields .c-6 { grid-column: span 6; }
  .tx-fields .c-9 { grid-column: span 9; }
}
@media (min-width: 1200px) and (max-width: 1599.98px) {
  .tx-table thead th, .tx-table tbody td { padding-left: .6rem; padding-right: .6rem; }
}
@media (max-width: 1399.98px) {
  .tx-stats { grid-template-columns: repeat(3, minmax(0, 1fr)); }
}
@media (max-width: 1199.98px) {
  .tx-wrap { overflow: visible; }
  .tx-table, .tx-table thead, .tx-table tbody { display: block; width: 100%; }
  .tx-table thead { display: none; }
  .tx-table tbody { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: .8rem; padding: 1rem 1.15rem; }
  .tx-table tbody tr { display: flex; flex-direction: column; min-width: 0; padding: .9rem 1rem; background: #fff; border: 1px solid var(--tx-line); border-radius: 10px; }
  .tx-table tbody td { display: flex; align-items: center; justify-content: space-between; gap: 1rem; width: 100%; max-width: none; padding: .3rem 0; border: 0; text-align: right; background: transparent; white-space: normal; }
  .tx-table tbody td::before { content: attr(data-label); flex: none; font-size: .68rem; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: var(--muted); text-align: left; }
  .tx-table tbody td.tx-main, .tx-table tbody td.tx-det { display: block; text-align: left; }
  .tx-table tbody td.tx-main::before, .tx-table tbody td.tx-det::before, .tx-table tbody td.tx-act::before { content: none; }
  .tx-table tbody td.tx-main { padding-bottom: .15rem; }
  .tx-table tbody td.tx-det { padding-top: 0; padding-bottom: .55rem; margin-bottom: .35rem; border-bottom: 1px dashed var(--tx-line); }
  .tx-desc, .tx-det .tx-sm { white-space: normal; overflow: visible; text-overflow: clip; overflow-wrap: anywhere; }
  .tx-table tbody td.tx-money { padding: .4rem 0; font-size: 1.1rem; }
  .tx-table tbody td.tx-money::before { align-self: center; }
  .tx-proof { max-width: 100%; }
  .tx-table tbody td.tx-act { display: block; margin-top: auto; padding-top: .7rem; }
  .tx-ops { display: flex; width: 100%; }
  .tx-ops .btn-view { flex: 1 1 auto; }
}
@media (max-width: 767.98px) {
  .tx > * + * { margin-top: 1rem; }
  .tx-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: .75rem; }
  .tx-stat { padding: .85rem; gap: .65rem; }
  .tx-stats > .tx-stat:last-child:nth-child(odd) { grid-column: 1 / -1; }
  .tx-stat-ico { width: 2.2rem; height: 2.2rem; font-size: 1rem; }
  .tx-stat-value { font-size: 1.02rem; }
  .tx-head, .tx-filters, .tx-form, .tx-foot { padding-left: .9rem; padding-right: .9rem; }
  .tx-table tbody { grid-template-columns: minmax(0, 1fr); padding: .75rem .9rem; }
  .tx-head-end { margin-left: 0; width: 100%; }
  .tx-head-end .btn { flex: 1 1 0; }
  .tx-search { flex-basis: 100%; max-width: none; }
  .tx-chips { flex-wrap: nowrap; overflow-x: auto; margin: 0 -.9rem; padding: 0 .9rem; width: calc(100% + 1.8rem); scrollbar-width: none; }
  .tx-chips::-webkit-scrollbar { display: none; }
  .tx-chip { flex: none; }
  .tx-sep { display: none; }
  .tx-adv-toggle { margin-left: 0; width: 100%; justify-content: center; }
  .tx-actions .btn { flex: 1 1 100%; }
  .tx-foot { justify-content: center; text-align: center; }
}
@media (max-width: 575.98px) {
  .tx-stat { flex-direction: column; align-items: flex-start; gap: .5rem; }
  .tx-stat-body { width: 100%; }
  .tx-stat-label { white-space: normal; }
  .tx-stat-value { white-space: normal; overflow: visible; overflow-wrap: anywhere; font-size: .98rem; }
}
@media (max-width: 359.98px) {
  .tx-stats { grid-template-columns: 1fr; }
  .tx-stat { flex-direction: row; align-items: center; }
}
@media print {
  .tx-filters, .tx-head-end, .tx-ops, .tx-foot .pagination { display: none !important; }
}
</style>

<div class="tx">
  <div class="tx-stats">
    <div class="tx-stat"><div class="tx-stat-ico tx-ico-ok"><i class="bi bi-arrow-down-left-circle"></i></div><div class="tx-stat-body"><div class="tx-stat-label">Verified Income</div><div class="tx-stat-value"><?= money($tx['inc']) ?></div></div></div>
    <div class="tx-stat"><div class="tx-stat-ico tx-ico-bad"><i class="bi bi-arrow-up-right-circle"></i></div><div class="tx-stat-body"><div class="tx-stat-label">Verified Expenses</div><div class="tx-stat-value"><?= money($tx['exp']) ?></div></div></div>
    <div class="tx-stat"><div class="tx-stat-ico tx-ico-navy"><i class="bi bi-wallet2"></i></div><div class="tx-stat-body"><div class="tx-stat-label">Net Balance</div><div class="tx-stat-value<?= $tx['net'] < 0 ? ' neg' : '' ?>"><?= money($tx['net']) ?></div></div></div>
    <div class="tx-stat"><div class="tx-stat-ico tx-ico-warn"><i class="bi bi-hourglass-split"></i></div><div class="tx-stat-body"><div class="tx-stat-label">Awaiting Verification</div><div class="tx-stat-value"><?= number_format($tx['Submitted']) ?></div></div></div>
    <div class="tx-stat"><div class="tx-stat-ico tx-ico-mute"><i class="bi bi-pencil-square"></i></div><div class="tx-stat-body"><div class="tx-stat-label">Drafts</div><div class="tx-stat-value"><?= number_format($tx['Draft']) ?></div></div></div>
  </div>

  <?php if ($showForm): ?>
  <div class="tx-card">
    <div class="tx-head">
      <h2 class="tx-title"><i class="bi bi-receipt-cutoff"></i><?= $edit ? 'Edit Transaction ' . e($edit['reference_number']) : 'New Financial Transaction' ?></h2>
      <div class="tx-head-end"><a class="btn btn-sm btn-outline-navy" href="<?= u('finance/transactions.php') ?>"><i class="bi bi-x-lg"></i> Close</a></div>
    </div>
    <form method="post" enctype="multipart/form-data" class="tx-form" id="txnForm">
      <?= csrf_field() ?><input type="hidden" name="action" value="save">
      <?php if ($edit): ?><input type="hidden" name="id" value="<?= $edit['id'] ?>"><?php endif; ?>

      <p class="tx-section"><i class="bi bi-card-list"></i>Transaction details</p>
      <div class="tx-fields">
        <div class="c-3"><label for="fRef">Reference Number</label>
          <input type="text" id="fRef" name="reference_number" class="form-control" value="<?= e($edit['reference_number'] ?? '') ?>" placeholder="Auto-generated if blank"></div>
        <div class="c-3"><label for="fDate">Date *</label>
          <input type="date" id="fDate" name="transaction_date" class="form-control" value="<?= e($edit['transaction_date'] ?? date('Y-m-d')) ?>" required></div>
        <div class="c-3"><label for="fSem">Semester</label>
          <select id="fSem" name="semester" class="form-select"><option value="">— None —</option>
            <?php foreach (['1st Semester', '2nd Semester'] as $smOpt): ?>
              <option <?= ($edit['semester'] ?? '') === $smOpt ? 'selected' : '' ?>><?= $smOpt ?></option>
            <?php endforeach; ?>
          </select></div>
        <div class="c-3"><label for="txnType">Type *</label>
          <select name="transaction_type" class="form-select" id="txnType">
            <option <?= ($edit['transaction_type'] ?? '') === 'Income' ? 'selected' : '' ?>>Income</option>
            <option <?= ($edit['transaction_type'] ?? '') === 'Expense' ? 'selected' : '' ?>>Expense</option>
          </select></div>
        <div class="c-4"><label for="txnCat">Category *</label>
          <select name="category_id" class="form-select" id="txnCat" required>
            <?php $curType = $edit['transaction_type'] ?? 'Income'; $curCat = (int)($edit['category_id'] ?? 0);
            foreach ($cats as $c): ?>
              <option value="<?= $c['id'] ?>" data-type="<?= e($c['type']) ?>" class="<?= $c['type'] === $curType ? '' : 'd-none' ?>" <?= $c['id'] == $curCat ? 'selected' : '' ?>><?= e($c['type'] . ' — ' . $c['name']) ?></option>
            <?php endforeach; ?>
          </select></div>
        <div class="c-4"><label for="fDesc">Description *</label>
          <input type="text" id="fDesc" name="description" class="form-control" value="<?= e($edit['description'] ?? '') ?>" required></div>
        <div class="c-4"><label for="fPayee" id="txnPayeeLbl"><?= $curType === 'Expense' ? 'Payee' : 'Source' ?></label>
          <input type="text" id="fPayee" name="payee_source" class="form-control" value="<?= e($edit['payee_source'] ?? '') ?>"></div>
      </div>

      <hr class="tx-hr">
      <p class="tx-section"><i class="bi bi-cash-stack"></i>Amount &amp; payment</p>
      <div class="tx-fields">
        <div class="c-3"><label for="fAmt">Amount *</label>
          <div class="input-group"><span class="input-group-text">&#8369;</span>
            <input type="number" id="fAmt" step="0.01" min="0.01" name="amount" class="form-control" value="<?= e($edit['amount'] ?? '') ?>" required inputmode="decimal" placeholder="0.00"></div></div>
        <div class="c-3"><label for="fPay">Payment Method</label>
          <select id="fPay" name="payment_method" class="form-select"><?php foreach (['Cash','Bank Transfer','Online Transfer','Check','Other'] as $m): ?>
            <option <?= ($edit['payment_method'] ?? 'Cash') === $m ? 'selected' : '' ?>><?= $m ?></option><?php endforeach; ?></select></div>
        <div class="c-3"><label for="fSup">Supporting Doc Reference</label>
          <input type="text" id="fSup" name="supporting_doc_ref" class="form-control" value="<?= e($edit['supporting_doc_ref'] ?? '') ?>"></div>
        <div class="c-3"><label for="fRem">Remarks</label>
          <input type="text" id="fRem" name="remarks" class="form-control" value="<?= e($edit['remarks'] ?? '') ?>"></div>
      </div>

      <hr class="tx-hr">
      <div class="tx-fields">
       <div class="c-3"><label for="fRno">Receipt No. *</label>
  <input type="text" id="fRno" name="new_receipt_number" class="form-control" value="<?= e($editReceipt['receipt_number'] ?? '') ?>" placeholder="e.g., OR-2024-001" required></div>
        <div class="c-9"><label>Attach Receipt File <span class="text-muted fw-normal text-lowercase">(photo or PDF, max 5 MB)</span></label>
          <div class="dropzone" id="txnDropzone">
            <i class="bi bi-cloud-arrow-up"></i>
            <div class="dz-text">Drag &amp; drop the receipt here, or <span class="dz-browse">browse</span></div>
            <div class="dz-file xsmall mt-1" id="txnDzFile"><?= $editReceipt && $editReceipt['receipt_file'] ? 'Current file: ' . e($editReceipt['receipt_file']) . ' — drop a new file to replace it.' : 'No file selected' ?></div>
           <input type="file" name="receipt_file" id="txnFile" class="d-none" accept=".jpg,.jpeg,.png,.webp,.pdf">
          </div></div>
      </div>

      <div class="tx-actions">
        <a class="btn btn-light btn-sm border" href="<?= u('finance/transactions.php') ?>">Cancel</a>
        <?php if (!$edit || in_array($edit['status'], ['Draft','Rejected'], true)): ?>
        <button name="save_as" value="Draft" class="btn btn-outline-navy btn-sm">Save as Draft</button>
        <button name="save_as" value="Submitted" class="btn btn-orange btn-sm"><i class="bi bi-send"></i> Save &amp; Submit</button>
        <?php else: ?>
        <button class="btn btn-orange btn-sm"><i class="bi bi-check-lg"></i> Save Changes</button>
        <?php endif; ?>
      </div>
    </form>
  </div>
  <?php endif; ?>

  <div class="tx-card">
    <div class="tx-head">
      <h2 class="tx-title"><i class="bi bi-arrow-left-right"></i>Transactions &amp; Receipts</h2>
      <span class="tx-count"><?= $total ?> record<?= $total === 1 ? '' : 's' ?></span>
      <div class="tx-head-end">
        <?= tool_link(u('finance/transactions.php') . '?' . http_build_query($fq + ['export' => 'csv']), 'Export CSV') ?>
        <?php if ($canManage && !$showForm): ?><a class="btn btn-sm btn-orange text-nowrap" href="<?= u('finance/transactions.php?add=1') ?>"><i class="bi bi-plus-lg"></i> New Transaction</a><?php endif; ?>
      </div>
    </div>

    <form class="tx-filters" method="get" role="search">
      <div class="tx-frow">
        <div class="tx-search"><div class="input-group input-group-sm">
          <input type="text" name="q" class="form-control" placeholder="Search reference, description or payee" value="<?= e($q) ?>" aria-label="Search transactions">
          <button type="submit" class="btn btn-orange" title="Search"><i class="bi bi-search"></i></button>
        </div></div>
        <div class="tx-chips" role="group" aria-label="Status">
          <label class="tx-chip"><input type="radio" name="status" value="" <?= $status === '' ? 'checked' : '' ?> onchange="this.form.submit()"><span>All <b><?= number_format($tx['all']) ?></b></span></label>
          <?php foreach (['Draft', 'Submitted', 'Verified', 'Rejected'] as $st): ?>
          <label class="tx-chip"><input type="radio" name="status" value="<?= $st ?>" <?= $status === $st ? 'checked' : '' ?> onchange="this.form.submit()"><span><?= $st ?> <b><?= number_format($tx[$st]) ?></b></span></label>
          <?php endforeach; ?>
        </div>
        <span class="tx-sep"></span>
        <div class="tx-chips" role="group" aria-label="Type">
          <?php foreach (['' => 'Any type', 'Income' => 'Income', 'Expense' => 'Expense'] as $tv => $tl): ?>
          <label class="tx-chip"><input type="radio" name="type" value="<?= $tv ?>" <?= $type === $tv ? 'checked' : '' ?> onchange="this.form.submit()"><span><?= $tl ?></span></label>
          <?php endforeach; ?>
        </div>
        <button type="button" class="tx-adv-toggle" id="txAdvBtn" aria-controls="txAdv" aria-expanded="<?= $advOpen ? 'true' : 'false' ?>"><i class="bi bi-sliders"></i> More filters<?php if ($advOpen): ?><span class="tx-adv-dot"></span><?php endif; ?></button>
      </div>
      <div class="tx-adv-grid" id="txAdv" <?= $advOpen ? '' : 'hidden' ?>>
        <div><label for="aCat">Category</label>
          <select id="aCat" name="cat" class="form-select form-select-sm"><option value="0">All categories</option>
            <?php foreach ($cats as $c): ?><option value="<?= $c['id'] ?>" <?= $cat === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?></select></div>
        <div><label for="aProof">Proof</label>
          <select id="aProof" name="proof" class="form-select form-select-sm">
            <option value="">All</option>
            <option value="with" <?= $proofF === 'with' ? 'selected' : '' ?>>With receipt</option>
            <option value="file" <?= $proofF === 'file' ? 'selected' : '' ?>>With attached file</option>
            <option value="none" <?= $proofF === 'none' ? 'selected' : '' ?>>No receipt</option>
          </select></div>
        <div><label for="aSem">Semester</label>
          <select id="aSem" name="sem" class="form-select form-select-sm"><option value="">All semesters</option>
            <?php foreach (['1st Semester', '2nd Semester'] as $smOpt): ?><option <?= $sem === $smOpt ? 'selected' : '' ?>><?= $smOpt ?></option><?php endforeach; ?></select></div>
        <div><label for="aFrom">From</label><input type="date" id="aFrom" name="from" class="form-control form-control-sm" value="<?= e($from) ?>"></div>
        <div><label for="aTo">To</label><input type="date" id="aTo" name="to" class="form-control form-control-sm" value="<?= e($to) ?>"></div>
        <div class="tx-adv-actions">
          <button class="btn btn-orange btn-sm flex-fill"><i class="bi bi-funnel"></i> Apply</button>
          <?php if ($fq): ?><a class="btn btn-light btn-sm border" href="<?= u('finance/transactions.php') ?>" title="Reset filters"><i class="bi bi-arrow-counterclockwise"></i></a><?php endif; ?>
        </div>
      </div>
    </form>

    <?php if (!$list): ?>
    <div class="tx-empty"><i class="bi bi-arrow-left-right"></i>
      <strong><?= $fq ? 'No transactions match your filters' : 'No transactions yet' ?></strong>
      <?= $fq ? 'Try different filters or reset them.' : 'Recorded income and expenses will appear here.' ?>
      <div class="mt-3 d-flex justify-content-center gap-2">
        <?php if ($fq): ?><a class="btn btn-sm btn-light border" href="<?= u('finance/transactions.php') ?>"><i class="bi bi-arrow-counterclockwise"></i> Reset filters</a><?php endif; ?>
        <?php if ($canManage && !$showForm): ?><a class="btn btn-sm btn-orange" href="<?= u('finance/transactions.php?add=1') ?>"><i class="bi bi-plus-lg"></i> New Transaction</a><?php endif; ?>
      </div>
    </div>
    <?php else: ?>
    <div class="table-responsive tx-wrap"><table class="table table-hover align-middle tx-table">
      <thead><tr><th>Transaction</th><th>Details</th><th>Type</th><th class="text-end">Amount</th><th>Proof</th><th>Status</th><th class="text-end">Actions</th></tr></thead>
      <tbody>
      <?php foreach ($list as $t): $hasReceipt = (bool)$t['receipt_id']; $proofLabel = $t['receipt_no'] ?: ($t['receipt_ref'] ?: ''); ?>
        <tr>
          <td class="tx-main"><span class="tx-ref"><?= e($t['reference_number']) ?></span>
            <span class="tx-sm"><?= d_fmt($t['transaction_date']) ?><?= $t['semester'] ? ' &middot; ' . e($t['semester']) : '' ?></span></td>
          <td class="tx-det"><span class="tx-desc" title="<?= e($t['description']) ?>"><?= e($t['description']) ?></span>
            <span class="tx-sm"><?= e($t['catName']) ?><?= !empty($t['payee_source']) ? ' &middot; ' . e($t['payee_source']) : '' ?></span></td>
          <td data-label="Type"><?= badge($t['transaction_type']) ?></td>
          <td data-label="Amount" class="tx-amt tx-money <?= $t['transaction_type'] === 'Income' ? 'in' : 'out' ?>"><?= money($t['amount']) ?></td>
          <td data-label="Proof">
            <?php if ($hasReceipt || $proofLabel !== ''): ?>
              <a class="btn btn-sm btn-light border tx-proof" href="<?= u('finance/transaction_view.php?id=' . $t['id']) ?>">
                <i class="bi <?= $t['receipt_file'] ? 'bi-file-earmark-arrow-up text-orange' : 'bi-receipt text-muted' ?>"></i><?= e($proofLabel ?: 'Details') ?></a>
            <?php else: ?>
              <span class="tx-none">No receipt</span>
            <?php endif; ?>
          </td>
          <td data-label="Status"><?= badge($t['status']) ?></td>
          <td class="text-end tx-act"><div class="tx-ops">
            <a class="btn btn-sm btn-light border btn-view" href="<?= u('finance/transaction_view.php?id=' . $t['id']) ?>" title="View details"><i class="bi bi-eye"></i><span class="d-xl-none">View</span></a>
            <div class="dropdown">
              <button type="button" class="btn btn-sm btn-light border" data-bs-toggle="dropdown" aria-expanded="false" aria-label="More actions"><i class="bi bi-three-dots-vertical"></i></button>
              <div class="dropdown-menu dropdown-menu-end">
                <a class="dropdown-item" href="<?= u('finance/transaction_view.php?id=' . $t['id']) ?>"><i class="bi bi-eye me-2"></i>View details</a>
                <a class="dropdown-item" href="<?= u('finance/transactions.php?edit=' . $t['id']) ?>"><i class="bi bi-pencil-square me-2"></i>Edit transaction &amp; receipt</a>
                <?php if ($canManage): ?>
                  <a class="dropdown-item" href="#" data-bs-toggle="modal" data-bs-target="#receiptModal"
                     data-tid="<?= $t['id'] ?>" data-tref="<?= e($t['reference_number']) ?>" data-tamount="<?= e(number_format((float)$t['amount'], 2, '.', '')) ?>"
                     <?= $hasReceipt ? 'data-rno="' . e($t['receipt_no']) . '" data-rdate="' . e($t['receipt_date']) . '" data-ramount="' . e(number_format((float)$t['receipt_amount'], 2, '.', '')) . '" data-issued="' . e($t['issued_to'] ?? '') . '" data-refdoc="' . e($t['receipt_reference'] ?? '') . '" data-rremarks="' . e($t['receipt_remarks'] ?? '') . '" data-rfile="' . e($t['receipt_file'] ?? '') . '"' : '' ?>>
                     <i class="bi <?= $hasReceipt ? 'bi-pencil' : 'bi-receipt' ?> me-2"></i><?= $hasReceipt ? 'Edit receipt &amp; file' : 'Add receipt / attach file' ?></a>
                  <?php if (in_array($t['status'], ['Draft','Rejected'], true)): ?>
                  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="submit"><input type="hidden" name="id" value="<?= $t['id'] ?>">
                    <button class="dropdown-item"><i class="bi bi-send me-2"></i>Submit for verification</button></form>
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
          </div></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
    <div class="tx-foot">
      <span class="small text-muted">Page <?= page_num() ?> of <?= max(1, (int)ceil($total / $per)) ?></span>
      <?= pagination($total, $per, page_num(), $fq) ?>
    </div>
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
        <div class="col-12 col-sm-6"><label class="form-label small fw-semibold">Receipt Number *</label>
          <input type="text" name="receipt_number" id="rmNum" class="form-control form-control-sm" required></div>
        <div class="col-12 col-sm-6"><label class="form-label small fw-semibold">Date</label>
          <input type="date" name="receipt_date" id="rmDate" class="form-control form-control-sm" value="<?= date('Y-m-d') ?>"></div>
        <div class="col-12 col-sm-6"><label class="form-label small fw-semibold">Amount</label>
          <input type="number" step="0.01" min="0" name="amount" id="rmAmount" class="form-control form-control-sm"></div>
        <div class="col-12 col-sm-6"><label class="form-label small fw-semibold">Issued To / Received From</label>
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
  var pl = document.getElementById('txnPayeeLbl');
  if (pl) pl.textContent = t === 'Expense' ? 'Payee' : 'Source';
  document.querySelectorAll('#txnCat option').forEach(function(o){ o.classList.toggle('d-none', o.dataset.type !== t); });
  var first = document.querySelector('#txnCat option[data-type="' + t + '"]');
  if (first) first.selected = true;
});

var advBtn = document.getElementById('txAdvBtn');
var advBox = document.getElementById('txAdv');
if (advBtn && advBox) advBtn.addEventListener('click', function(){
  var open = advBox.hasAttribute('hidden');
  if (open) advBox.removeAttribute('hidden'); else advBox.setAttribute('hidden', '');
  advBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
});
</script>
<?php require_once __DIR__ . '/../../src/footer.php'; ?>