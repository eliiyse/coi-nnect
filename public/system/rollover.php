<?php
require_once __DIR__ . '/../../src/auth.php';
require_permission('system.manage');

const RO_OTP_TTL = 600;
const RO_OTP_COOLDOWN = 60;
const RO_OTP_TRIES = 5;
const RO_OTP_MAX_SENDS = 5;

function rollover_norm($v) {
    $v = mb_strtolower(trim(preg_replace('/\s+/', ' ', (string)$v)));
    return ctype_digit($v) ? (string)(int)$v : $v;
}

function rollover_attempts($key) {
    $raw = (string)scalar('SELECT setting_value FROM system_settings WHERE setting_key = ?', [$key]);
    $parts = array_pad(explode(':', $raw), 2, '0');
    return [(int)$parts[0], (int)$parts[1]];
}

function rollover_store($key, $value) {
    db()->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
       ->execute([$key, $value]);
}

function rollover_json(bool $ok, string $message, array $extra = []): void {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode(['ok' => $ok, 'message' => $message] + $extra);
    exit;
}

function rollover_mask(string $email): string {
    $parts = explode('@', $email, 2);
    $local = $parts[0];
    return substr($local, 0, 1) . str_repeat('*', max(2, strlen($local) - 1)) . '@' . ($parts[1] ?? '');
}

function rollover_mail_target(): ?string {
    if (!is_file(__DIR__ . '/../../config/mail.php')) {
        return null;
    }
    require_once __DIR__ . '/../../src/mailer.php';
    $to = defined('BACKUP_OTP_TO') ? (string)BACKUP_OTP_TO : '';
    return filter_var($to, FILTER_VALIDATE_EMAIL) ? $to : null;
}

function rollover_otp_issue(): string {
    $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $salt = bin2hex(random_bytes(16));
    $uid = (int)($_SESSION['user_id'] ?? 0);
    $_SESSION['ro_otp'] = [
        'uid' => $uid,
        'salt' => $salt,
        'hash' => hash_hmac('sha256', $code, $salt . '|rollover|' . $uid),
        'exp' => time() + RO_OTP_TTL,
        'tries' => 0,
    ];
    return $code;
}

function rollover_otp_verify(string $code): bool {
    $o = $_SESSION['ro_otp'] ?? null;
    if (!is_array($o) || !preg_match('/^\d{6}$/', $code)) {
        return false;
    }
    if (time() > $o['exp'] || $o['tries'] >= RO_OTP_TRIES) {
        unset($_SESSION['ro_otp']);
        return false;
    }
    if ($o['uid'] !== (int)($_SESSION['user_id'] ?? 0)) {
        return false;
    }
    $_SESSION['ro_otp']['tries']++;
    $calc = hash_hmac('sha256', $code, $o['salt'] . '|rollover|' . $o['uid']);
    if (hash_equals($o['hash'], $calc)) {
        unset($_SESSION['ro_otp']);
        return true;
    }
    return false;
}

function rollover_otp_mail(string $code): string {
    return '<div style="font-family:Arial,sans-serif;max-width:480px;margin:auto;padding:24px;border:1px solid #e8ebf0;border-radius:12px">'
        . '<h2 style="margin:0 0 8px;color:#14213d">COI-Nnect verification code</h2>'
        . '<p style="color:#555;font-size:14px">Use this code to close the current semester and open the next one. It expires in ' . (int)(RO_OTP_TTL / 60) . ' minutes and works only once.</p>'
        . '<div style="font-size:34px;font-weight:700;letter-spacing:8px;text-align:center;background:#f6f7f9;border-radius:10px;padding:16px;margin:16px 0;color:#f26b1d">' . e($code) . '</div>'
        . '<p style="color:#777;font-size:12px">Requested by ' . e($_SESSION['username'] ?? 'unknown') . ' from IP ' . e($_SERVER['REMOTE_ADDR'] ?? 'unknown') . ' on ' . e(date('Y-m-d H:i:s')) . '. If this was not you, change your password immediately and never share this code.</p>'
        . '</div>';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'dismiss_banner') {
    verify_csrf();
    rollover_store('semester_banner', '');
    redirect(u('dashboard.php'));
}

$fromAy  = current_ay();
$fromSem = current_semester();
if ($fromSem === '1st Semester') {
    $toSem = '2nd Semester'; $toAy = $fromAy;
} else {
    $toSem = '1st Semester'; $y = (int)substr($fromAy, 5, 4); $toAy = $y . '-' . ($y + 1);
}
$fee = (float)setting('org_fee_amount', '200');

$maxFails    = 3;
$lockSeconds = 900;
$challengeTtl = 600;
$failKey     = 'rollover_fail_' . (int)$_SESSION['user_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send_otp') {
    verify_csrf();

    [$fails, $lastFail] = rollover_attempts($failKey);
    if ($fails >= $maxFails && $lastFail > time() - $lockSeconds) {
        rollover_json(false, 'Rollover is temporarily locked after too many failed verifications. Try again in ' . (int)ceil(($lastFail + $lockSeconds - time()) / 60) . ' minute(s).');
    }
    if ($lastFail <= time() - $lockSeconds) $fails = 0;

    $storedHash = (string)scalar('SELECT password FROM users WHERE id = ?', [$_SESSION['user_id']]);
    if ($storedHash === '' || !password_verify((string)($_POST['password'] ?? ''), $storedHash)) {
        $fails++;
        rollover_store($failKey, $fails . ':' . time());
        log_activity('Semester rollover denied', 'System', 0, ($_SESSION['username'] ?? 'unknown') . ' entered a wrong password before requesting a rollover code from IP ' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown') . '. Failed attempt ' . $fails . ' of ' . $maxFails . '.');
        if ($fails >= $maxFails) {
            notify('admin', null, 'Rollover locked', 'Semester rollover was locked for ' . (int)($lockSeconds / 60) . ' minutes after ' . $maxFails . ' failed verifications by ' . ($_SESSION['username'] ?? 'unknown') . '.', 'bi-shield-exclamation', 'system/rollover.php');
            rollover_json(false, 'Your password is incorrect. Rollover is now locked for ' . (int)($lockSeconds / 60) . ' minutes.');
        }
        rollover_json(false, 'Your password is incorrect. ' . ($maxFails - $fails) . ' attempt(s) remaining before a ' . (int)($lockSeconds / 60) . '-minute lockout.');
    }

    $sent = array_values(array_filter((array)($_SESSION['ro_sends'] ?? []), fn($t) => (int)$t > time() - 3600));
    $wait = $sent ? RO_OTP_COOLDOWN - (time() - max($sent)) : 0;
    if ($wait > 0) {
        rollover_json(false, 'Please wait ' . $wait . ' seconds before requesting another code.', ['wait' => $wait]);
    }
    if (count($sent) >= RO_OTP_MAX_SENDS) {
        rollover_json(false, 'Too many codes requested. Please try again in a while.');
    }
    $to = rollover_mail_target();
    if ($to === null) {
        rollover_json(false, 'Email is not set up yet. Set the MAIL_* values in your .env file first.');
    }
    $code = rollover_otp_issue();
    if (!send_mail($to, 'COI-Nnect verification code', rollover_otp_mail($code), 'Your COI-Nnect verification code is ' . $code . '. It expires in ' . (int)(RO_OTP_TTL / 60) . ' minutes.')) {
        unset($_SESSION['ro_otp']);
        rollover_json(false, 'The email could not be sent. Please check the mail settings.');
    }
    $sent[] = time();
    $_SESSION['ro_sends'] = $sent;
    log_activity('Rollover verification code sent', 'System', 0, 'Sent to ' . rollover_mask($to));
    rollover_json(true, 'A code was sent to ' . rollover_mask($to) . '. It expires in ' . (int)(RO_OTP_TTL / 60) . ' minutes.', ['wait' => RO_OTP_COOLDOWN]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'rollover') {
    verify_csrf();

    [$fails, $lastFail] = rollover_attempts($failKey);
    if ($fails >= $maxFails && $lastFail > time() - $lockSeconds) {
        flash('danger', 'Rollover is temporarily locked after too many failed verifications. Try again in ' . (int)ceil(($lastFail + $lockSeconds - time()) / 60) . ' minute(s).');
        redirect(u('system/rollover.php'));
    }
    if ($lastFail <= time() - $lockSeconds) $fails = 0;

    $challenge = $_SESSION['rollover_challenge'] ?? null;
    unset($_SESSION['rollover_challenge']);

    $reasons = [];

    $validChallenge = is_array($challenge)
        && hash_equals((string)$challenge['token'], (string)($_POST['challenge_token'] ?? ''))
        && (time() - (int)$challenge['issued']) <= $challengeTtl;
    if (!$validChallenge) {
        $reasons[] = 'challenge expired or invalid';
    } else {
        $given = is_array($_POST['answers'] ?? null) ? $_POST['answers'] : [];
        foreach ($challenge['answers'] as $qid => $expected) {
            if (!isset($given[$qid]) || !is_string($given[$qid]) || !hash_equals(rollover_norm($expected), rollover_norm($given[$qid]))) {
                $reasons[] = 'wrong answer: ' . $qid;
            }
        }
    }

    if (empty($_POST['ack_review']) || empty($_POST['ack_irreversible'])) $reasons[] = 'acknowledgements missing';
    if (trim($_POST['confirm_text'] ?? '') !== 'CLOSE') $reasons[] = 'confirmation text mismatch';

    $storedHash = (string)scalar('SELECT password FROM users WHERE id = ?', [$_SESSION['user_id']]);
    $passOk = $storedHash !== '' && password_verify((string)($_POST['password'] ?? ''), $storedHash);
    if (!$passOk) $reasons[] = 'incorrect password';

    if (!rollover_otp_verify((string)($_POST['otp'] ?? ''))) $reasons[] = 'incorrect or expired email code';

    if ($reasons) {
        unset($_SESSION['ro_otp']);
        $fails++;
        rollover_store($failKey, $fails . ':' . time());
        log_activity('Semester rollover denied', 'System', 0, ($_SESSION['username'] ?? 'unknown') . ' failed verification while attempting to close ' . $fromSem . ' AY ' . $fromAy . ' (' . implode('; ', $reasons) . ') from IP ' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown') . '. Failed attempt ' . $fails . ' of ' . $maxFails . '.');
        if ($fails >= $maxFails) {
            notify('admin', null, 'Rollover locked', 'Semester rollover was locked for ' . (int)($lockSeconds / 60) . ' minutes after ' . $maxFails . ' failed verifications by ' . ($_SESSION['username'] ?? 'unknown') . '.', 'bi-shield-exclamation', 'system/rollover.php');
            flash('danger', 'Verification failed. Rollover is now locked for ' . (int)($lockSeconds / 60) . ' minutes.');
        } else {
            flash('danger', 'Verification failed. ' . ($maxFails - $fails) . ' attempt(s) remaining before a ' . (int)($lockSeconds / 60) . '-minute lockout.');
        }
        redirect(u('system/rollover.php'));
    }

    rollover_store($failKey, '');

    if (setting('active_ay') === $toAy && setting('active_semester') === $toSem) {
        flash('info', $toSem . ', AY ' . $toAy . ' is already the active term.');
        redirect(u('system/rollover.php'));
    }

    $pdo = db();
    $carried = 0;
    $budgetsCopied = 0;

    try {
        $pdo->beginTransaction();

        if (!empty($_POST['carry_balances'])) {
            $q = $pdo->prepare("INSERT IGNORE INTO org_fee_payments (student_id, academic_year, semester, amount, status, date_paid, recorded_by, remarks)
                           SELECT s.id, ?, ?, ?, 'Pending', CURDATE(), ?, CONCAT('Carried over — unpaid balance from ', ?, ', AY ', ?)
                           FROM students s
                           WHERE s.status = 'Active'
                             AND NOT EXISTS (SELECT 1 FROM org_fee_payments f WHERE f.student_id = s.id AND f.academic_year = ? AND f.semester = ? AND f.status IN ('Paid','Exempted'))");
            $q->execute([$toAy, $toSem, $fee, $_SESSION['user_id'], $fromSem, $fromAy, $fromAy, $fromSem]);
            $carried = (int)$q->rowCount();
        }

        if (!empty($_POST['copy_budgets'])) {
            $q = $pdo->prepare("INSERT INTO budgets (category_id, academic_year, semester, amount, created_by)
                           SELECT category_id, ?, ?, amount, ? FROM budgets WHERE academic_year = ? AND semester = ?
                           ON DUPLICATE KEY UPDATE amount = VALUES(amount)");
            $q->execute([$toAy, $toSem, $_SESSION['user_id'], $fromAy, $fromSem]);
            $budgetsCopied = (int)$q->rowCount();
        }

        rollover_store('active_ay', $toAy);
        rollover_store('active_semester', $toSem);
        rollover_store('semester_banner', 'Now in ' . $toSem . ', AY ' . $toAy . ' — ' . $fromSem . ' (AY ' . $fromAy . ') was closed on ' . date('M j, Y') . '.');

        $pdo->commit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        log_activity('Semester rollover failed', 'System', 0, $fromSem . ' AY ' . $fromAy . ' → ' . $toSem . ' AY ' . $toAy . ' rolled back: ' . $ex->getMessage());
        flash('danger', 'Rollover failed and no changes were made. Please try again or contact the system administrator.');
        redirect(u('system/rollover.php'));
    }

    session_regenerate_id(true);

    $msg = 'Semester rollover: ' . $fromSem . ', AY ' . $fromAy . ' is now closed. Active term: ' . $toSem . ', AY ' . $toAy . '.'
         . ($carried > 0 ? ' ' . $carried . ' unpaid balance(s) carried over.' : '');
    foreach (['admin', 'finance_officer', 'audit_officer', 'attendance_officer', 'compliance_officer'] as $r) {
        notify($r, null, 'New semester started', $msg, 'bi-arrow-repeat', 'dashboard.php');
    }
    log_activity('Semester rollover', 'System', 0, $fromSem . ' AY ' . $fromAy . ' → ' . $toSem . ' AY ' . $toAy . ' (carried ' . $carried . ', budgets copied ' . $budgetsCopied . ')');
    flash('success', $toSem . ', AY ' . $toAy . ' is now the active term.' . ($carried ? ' ' . $carried . ' unpaid balance(s) carried over.' : '') . ($budgetsCopied ? ' ' . $budgetsCopied . ' budget(s) copied.' : ' Tip: set the budgets for the new semester under Finance → Budgets.'));
    redirect(u('system/rollover.php'));
}

$unpaidCount = (int)scalar("SELECT COUNT(*) FROM students s
                            WHERE s.status='Active'
                              AND NOT EXISTS (SELECT 1 FROM org_fee_payments f WHERE f.student_id=s.id AND f.academic_year=? AND f.semester=? AND f.status IN ('Paid','Exempted'))",
                            [$fromAy, $fromSem]);
$pendingVer  = (int)scalar("SELECT COUNT(*) FROM financial_transactions WHERE status='Submitted'");
$pendingEx   = (int)scalar("SELECT COUNT(*) FROM org_fee_payments WHERE academic_year=? AND semester=? AND status='Exemption Pending'", [$fromAy, $fromSem]);
$openEvents  = (int)scalar("SELECT COUNT(*) FROM events WHERE status IN ('Upcoming','Ongoing')");
$budgetCount = (int)scalar('SELECT COUNT(*) FROM budgets WHERE academic_year=? AND semester=?', [$fromAy, $fromSem]);

[$fails, $lastFail] = rollover_attempts($failKey);
if ($lastFail <= time() - $lockSeconds) $fails = 0;
$locked = $fails >= $maxFails;
$lockMinutes = $locked ? (int)ceil(($lastFail + $lockSeconds - time()) / 60) : 0;

$semOptions = ['1st Semester', '2nd Semester'];
$pool = [
    'ay'      => ['label' => 'Which academic year is being closed?', 'type' => 'text', 'answer' => $fromAy, 'ph' => 'e.g., 2026-2027'],
    'sem'     => ['label' => 'Which semester is being closed?', 'type' => 'select', 'answer' => $fromSem],
    'next'    => ['label' => 'Which semester will become active after the rollover?', 'type' => 'select', 'answer' => $toSem],
    'unpaid'  => ['label' => 'How many active students have not paid the organization fee this semester?', 'type' => 'number', 'answer' => (string)$unpaidCount],
    'pending' => ['label' => 'How many transactions are awaiting verification?', 'type' => 'number', 'answer' => (string)$pendingVer],
];
$questions = [];
$challenge = null;
if (!$locked) {
    $ids = array_keys($pool);
    shuffle($ids);
    $answers = [];
    foreach (array_slice($ids, 0, 3) as $qid) {
        $questions[$qid] = $pool[$qid];
        $answers[$qid] = $pool[$qid]['answer'];
    }
    $challenge = ['token' => bin2hex(random_bytes(24)), 'issued' => time(), 'answers' => $answers];
    $_SESSION['rollover_challenge'] = $challenge;
}

$page_title = 'Semester Rollover';
require_once __DIR__ . '/../../src/header.php';
?>
<div class="row g-3">
  <div class="col-lg-7">
    <div class="card section-card">
      <div class="card-header"><i class="bi bi-arrow-repeat me-2 text-orange"></i><strong>Start New Semester</strong></div>
      <div class="card-body">
        <div class="d-flex align-items-center gap-3 mb-3">
          <div class="text-center px-3 py-2 rounded summary-box">
            <div class="xsmall text-muted text-uppercase fw-bold">Closing</div>
            <div class="fw-bold text-navy"><?= e($fromSem) ?></div>
            <div class="xsmall text-muted">AY <?= e($fromAy) ?></div>
          </div>
          <i class="bi bi-arrow-right fs-4 text-orange"></i>
          <div class="text-center px-3 py-2 rounded summary-box">
            <div class="xsmall text-muted text-uppercase fw-bold">Opening</div>
            <div class="fw-bold text-navy"><?= e($toSem) ?></div>
            <div class="xsmall text-muted">AY <?= e($toAy) ?></div>
          </div>
        </div>

        <div class="border rounded p-3 mb-3 small">
          <div class="fw-semibold text-navy mb-2"><i class="bi bi-clipboard-data me-1 text-orange"></i>Before closing <?= e($fromSem) ?>:</div>
          <ul class="mb-0 ps-3 text-muted">
            <li><?= $unpaidCount ?> student(s) have not paid the <?= money($fee) ?> organization fee</li>
            <li><?= $pendingVer ?> transaction(s) awaiting verification</li>
            <li><?= $pendingEx ?> exemption request(s) pending your approval</li>
            <li><?= $openEvents ?> event(s) still Upcoming or Ongoing (they will keep their status)</li>
            <li><?= $budgetCount ?> budget(s) recorded for this semester</li>
          </ul>
        </div>

        <?php if ($locked): ?>
        <div class="alert alert-danger small d-flex gap-2 align-items-start mb-0" role="alert">
          <i class="bi bi-lock-fill mt-1"></i>
          <div>
            <div class="fw-semibold">Rollover is temporarily locked</div>
            Too many failed verifications. Try again in about <?= $lockMinutes ?> minute(s). All administrators have been notified.
          </div>
        </div>
        <?php else: ?>
        <form method="post" autocomplete="off" id="rolloverForm">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="rollover">
          <input type="hidden" name="challenge_token" value="<?= e($challenge['token']) ?>">
          <div class="form-check mb-2">
            <input class="form-check-input" type="checkbox" name="carry_balances" id="carryBal" checked>
            <label class="form-check-label small" for="carryBal">
              <strong>Carry unpaid balances</strong> — students who did not pay this semester start the new semester marked <em>Pending</em> with their balance noted
            </label>
          </div>
          <div class="form-check mb-3">
            <input class="form-check-input" type="checkbox" name="copy_budgets" id="copyBud" checked>
            <label class="form-check-label small" for="copyBud">
              <strong>Copy budgets</strong> — reuse this semester's planned budgets in the new semester (you can adjust them later under Finance → Budgets)
            </label>
          </div>

          <button type="button" class="btn btn-orange w-100" id="rolloverStart">
            <i class="bi bi-arrow-repeat"></i> Close <?= e($fromSem) ?> &amp; Open <?= e($toSem) ?>
          </button>

          <div class="border rounded p-3 summary-box d-none" id="rolloverVerify">
            <div class="fw-semibold text-navy small mb-3"><i class="bi bi-shield-lock me-1 text-orange"></i>Security verification</div>

            <div class="xsmall text-muted text-uppercase fw-bold mb-2">1. Acknowledge</div>
            <div class="form-check mb-2">
              <input class="form-check-input" type="checkbox" name="ack_review" id="ackReview" value="1" disabled>
              <label class="form-check-label small" for="ackReview">I have reviewed the checklist above and resolved or accepted every open item.</label>
            </div>
            <div class="form-check mb-3">
              <input class="form-check-input" type="checkbox" name="ack_irreversible" id="ackIrrev" value="1" disabled>
              <label class="form-check-label small" for="ackIrrev">I understand this changes the active term for everyone, notifies all officers, and cannot be undone.</label>
            </div>

            <div class="xsmall text-muted text-uppercase fw-bold mb-2">2. Answer the challenge questions</div>
            <?php foreach ($questions as $qid => $q): ?>
            <div class="mb-2">
              <label class="form-label small mb-1" for="q_<?= e($qid) ?>"><?= e($q['label']) ?></label>
              <?php if ($q['type'] === 'select'): ?>
              <select class="form-select form-select-sm" id="q_<?= e($qid) ?>" name="answers[<?= e($qid) ?>]" required disabled>
                <option value="">Select…</option>
                <?php foreach ($semOptions as $opt): ?><option value="<?= e($opt) ?>"><?= e($opt) ?></option><?php endforeach; ?>
              </select>
              <?php elseif ($q['type'] === 'number'): ?>
              <input type="number" class="form-control form-control-sm" id="q_<?= e($qid) ?>" name="answers[<?= e($qid) ?>]" min="0" step="1" inputmode="numeric" autocomplete="off" required disabled>
              <?php else: ?>
              <input type="text" class="form-control form-control-sm" id="q_<?= e($qid) ?>" name="answers[<?= e($qid) ?>]" placeholder="<?= e($q['ph'] ?? '') ?>" autocomplete="off" required disabled>
              <?php endif; ?>
            </div>
            <?php endforeach; ?>

            <div class="xsmall text-muted text-uppercase fw-bold mt-3 mb-2">3. Authenticate</div>
            <div class="mb-2">
              <label class="form-label small mb-1" for="rolloverPass">Your password</label>
              <input type="password" class="form-control" id="rolloverPass" name="password" autocomplete="current-password" required disabled>
            </div>
            <div class="mb-2" data-otp>
              <button type="button" class="btn btn-outline-navy btn-sm mb-2" data-otp-send><i class="bi bi-envelope-check"></i> Email me a code</button>
              <div class="small mb-2 d-none" data-otp-status></div>
              <label class="form-label small mb-1" for="rolloverOtp">6-digit code</label>
              <input type="text" class="form-control" id="rolloverOtp" name="otp" inputmode="numeric" pattern="\d{6}" maxlength="6" autocomplete="one-time-code" placeholder="Enter the code from your email" required disabled>
            </div>
            <div class="mb-3">
              <label class="form-label small mb-1" for="rolloverConfirm">Type <strong>CLOSE</strong> to confirm</label>
              <input type="text" class="form-control" id="rolloverConfirm" name="confirm_text" autocomplete="off" required pattern="CLOSE" title="Type CLOSE in capital letters" disabled>
            </div>

            <div class="xsmall text-muted mb-3"><i class="bi bi-info-circle me-1"></i>Questions and the emailed code expire in 10 minutes. After <?= (int)$maxFails ?> failed attempts rollover locks for <?= (int)($lockSeconds / 60) ?> minutes<?= $fails > 0 ? ' — ' . ($maxFails - $fails) . ' attempt(s) left' : '' ?>.</div>

            <div class="d-flex gap-2">
              <button type="button" class="btn btn-outline-secondary" id="rolloverCancel">Cancel</button>
              <button type="submit" class="btn btn-orange flex-grow-1" id="rolloverSubmit" disabled data-confirm="Close <?= e($fromSem) ?>, AY <?= e($fromAy) ?> and open <?= e($toSem) ?>, AY <?= e($toAy) ?>? This will be announced to all officers and cannot be undone.">
                <i class="bi bi-shield-check"></i> Confirm &amp; Close Semester
              </button>
            </div>
          </div>
        </form>
        <?php endif; ?>
      </div>
    </div>
  </div>
  <div class="col-lg-5">
    <div class="card section-card h-100">
      <div class="card-header"><i class="bi bi-info-circle me-2 text-orange"></i><strong>What happens on rollover</strong></div>
      <div class="card-body small text-muted">
        <ul class="ps-3 mb-3">
          <li class="mb-2">The <strong>active term</strong> switches everywhere at once — org fee posting, fee reports, budgets, and dashboards all follow the new semester.</li>
          <li class="mb-2">All officers and the admin receive a <strong>notification</strong>, and a banner appears on every dashboard.</li>
          <li class="mb-2">Existing records (payments, attendance, transactions) are <strong>never deleted</strong> — they remain under the semester they belong to.</li>
          <li class="mb-2">Unpaid students can be chased using the <strong>Collections Follow-up</strong> list in Org Fee Payments.</li>
          <li>Events keep their current status — end them from the Events page when finished.</li>
        </ul>
        <div class="border-top pt-3 mb-3">
          <div class="fw-semibold text-navy mb-2"><i class="bi bi-shield-check me-1 text-orange"></i>Safeguards</div>
          <ul class="ps-3 mb-0">
            <li class="mb-1">Two acknowledgements, three randomized questions, your password, a one-time code sent to your email, and the word CLOSE are all required.</li>
            <li class="mb-1">Each set of questions and each emailed code is single-use and expires after 10 minutes.</li>
            <li class="mb-1">Failed attempts are logged with your IP and lock rollover after <?= (int)$maxFails ?> tries.</li>
            <li>The whole change runs as one transaction — if anything fails, nothing is applied.</li>
          </ul>
        </div>
        <div class="border-top pt-2">This makes the term change a single, recorded action instead of manual database edits.</div>
      </div>
    </div>
  </div>
</div>
<script>
(function () {
  var start = document.getElementById('rolloverStart');
  var box = document.getElementById('rolloverVerify');
  if (!start || !box) return;
  var cancel = document.getElementById('rolloverCancel');
  var submit = document.getElementById('rolloverSubmit');
  var confirmBox = document.getElementById('rolloverConfirm');
  var fields = Array.prototype.slice.call(box.querySelectorAll('input, select'));

  var form = document.getElementById('rolloverForm');
  var pass = document.getElementById('rolloverPass');
  var sendBtn = box.querySelector('[data-otp-send]');
  var status = box.querySelector('[data-otp-status]');
  var sendLabel = sendBtn.innerHTML;
  var timer = null;

  function ready() {
    return fields.every(function (f) {
      if (f.type === 'checkbox') return f.checked;
      if (f.name === 'otp') return /^\d{6}$/.test(f.value.trim());
      return f.value.trim() !== '';
    }) && confirmBox.value.trim() === 'CLOSE';
  }

  function say(msg, good) {
    status.textContent = msg;
    status.className = 'small mb-2 ' + (good ? 'text-success' : 'text-danger');
  }

  function resetSend() {
    if (timer) { clearInterval(timer); timer = null; }
    sendBtn.disabled = false;
    sendBtn.innerHTML = sendLabel;
    status.textContent = '';
    status.className = 'small mb-2 d-none';
  }

  function lockSend(sec) {
    var left = sec;
    if (timer) clearInterval(timer);
    sendBtn.disabled = true;
    sendBtn.textContent = 'Resend in ' + left + 's';
    timer = setInterval(function () {
      left--;
      if (left <= 0) {
        clearInterval(timer);
        timer = null;
        sendBtn.disabled = false;
        sendBtn.innerHTML = '<i class="bi bi-envelope-check"></i> Resend code';
      } else {
        sendBtn.textContent = 'Resend in ' + left + 's';
      }
    }, 1000);
  }

  function check() { submit.disabled = !ready(); }

  function setOpen(open) {
    start.classList.toggle('d-none', open);
    box.classList.toggle('d-none', !open);
    fields.forEach(function (f) {
      f.disabled = !open;
      if (!open) {
        if (f.type === 'checkbox') f.checked = false;
        else f.value = '';
      }
    });
    if (!open) resetSend();
    check();
    if (open) fields[0].focus();
  }

  start.addEventListener('click', function () { setOpen(true); });
  cancel.addEventListener('click', function () { setOpen(false); });
  box.addEventListener('input', check);
  box.addEventListener('change', check);

  sendBtn.addEventListener('click', function () {
    if (!pass.value) { say('Enter your password first.', false); pass.focus(); return; }
    var fd = new FormData();
    fd.append('_token', form.elements._token.value);
    fd.append('action', 'send_otp');
    fd.append('password', pass.value);
    sendBtn.disabled = true;
    sendBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Sending…';
    fetch(window.location.href, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        say(d.message || 'Something went wrong.', !!d.ok);
        if (d.wait) { lockSend(d.wait); } else { sendBtn.disabled = false; sendBtn.innerHTML = sendLabel; }
        if (d.ok) document.getElementById('rolloverOtp').focus();
      })
      .catch(function () {
        say('Could not send the code. Please refresh the page and try again.', false);
        sendBtn.disabled = false;
        sendBtn.innerHTML = sendLabel;
      });
  });
})();
</script>
<?php require_once __DIR__ . '/../../src/footer.php'; ?>