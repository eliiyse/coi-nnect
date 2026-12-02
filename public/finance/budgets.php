<?php
require_once __DIR__ . '/../../src/auth.php';
require_permission('finance.view');
 $canManage = can('finance.manage');

 $ayList = array_column(rows('SELECT DISTINCT academic_year FROM budgets ORDER BY academic_year DESC'), 'academic_year');
 $ay = trim($_GET['ay'] ?? '');
if (!preg_match('/^(\d{4})-(\d{4})$/', $ay, $aym) || (int)$aym[2] !== (int)$aym[1] + 1) $ay = current_ay();
 $curAyParts = explode('-', current_ay());
 $nextAy = ((int)$curAyParts[0] + 1) . '-' . ((int)$curAyParts[1] + 1);
foreach ([current_ay(), $nextAy, $ay] as $candAy) if (!in_array($candAy, $ayList, true)) $ayList[] = $candAy;
rsort($ayList);
 $sem = in_array($_GET['sem'] ?? '', ['1st Semester', '2nd Semester'], true) ? $_GET['sem'] : current_semester();

$planErrors = []; $planPosted = null; $planFailed = false;
 $showPlan = $canManage && isset($_GET['plan']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'save_plan' && $canManage) {
        $amounts = is_array($_POST['amount'] ?? null) ? $_POST['amount'] : [];
        $planParts = explode('-', $ay);
        $planStart = $planParts[0] . '-08-01';
        $planEnd = $planParts[1] . '-07-31';
        $planCats = rows("SELECT id, name FROM financial_categories WHERE type='Expense' ORDER BY name");
        $planSpent = [];
        foreach (rows("SELECT category_id, COALESCE(SUM(amount),0) total FROM financial_transactions
                       WHERE status='Verified' AND transaction_type='Expense' AND semester=? AND transaction_date BETWEEN ? AND ?
                       GROUP BY category_id", [$sem, $planStart, $planEnd]) as $r) $planSpent[(int)$r['category_id']] = (float)$r['total'];
        $planExisting = [];
        foreach (rows('SELECT id, category_id, amount FROM budgets WHERE academic_year=? AND semester=?', [$ay, $sem]) as $r) $planExisting[(int)$r['category_id']] = $r;
        $planPosted = [];
        $changes = [];
        foreach ($planCats as $c) {
            $cid = (int)$c['id'];
            $raw = trim((string)($amounts[$cid] ?? ''));
            $planPosted[$cid] = $raw;
            if ($raw === '') { $val = 0.0; }
            elseif (!is_numeric($raw) || (float)$raw < 0) { $planErrors[$cid] = 'Enter a valid amount.'; continue; }
            else { $val = round((float)$raw, 2); }
            $spent = $planSpent[$cid] ?? 0.0;
            if ($val > 9999999.99) { $planErrors[$cid] = 'Amount is too large.'; continue; }
            if ($val > 0 && $val < $spent) { $planErrors[$cid] = 'Cannot be lower than ' . number_format($spent, 2) . ' already spent.'; continue; }
            if ($val == 0.0 && isset($planExisting[$cid]) && $spent > 0) { $planErrors[$cid] = 'Has ' . number_format($spent, 2) . ' in spending, so the budget cannot be removed.'; continue; }
            $changes[$cid] = $val;
        }
        if ($planErrors) {
            flash('danger', 'Nothing was saved. Please fix the ' . count($planErrors) . ' highlighted line(s).');
        } else {
            $setCount = 0; $removeCount = 0;
            $pdo = db();
            try {
                $pdo->beginTransaction();
                foreach ($changes as $cid => $val) {
                    $ex = $planExisting[$cid] ?? null;
                    if ($val > 0 && $ex) {
                        if (abs((float)$ex['amount'] - $val) > 0.001) {
                            $pdo->prepare('UPDATE budgets SET amount=?, created_by=? WHERE id=?')->execute([$val, $_SESSION['user_id'], $ex['id']]);
                            $setCount++;
                        }
                    } elseif ($val > 0) {
                        $pdo->prepare('INSERT INTO budgets (category_id, academic_year, semester, amount, created_by) VALUES (?,?,?,?,?)')
                            ->execute([$cid, $ay, $sem, $val, $_SESSION['user_id']]);
                        $setCount++;
                    } elseif ($ex) {
                        $pdo->prepare('DELETE FROM budgets WHERE id=?')->execute([$ex['id']]);
                        $removeCount++;
                    }
                }
                $pdo->commit();
            } catch (Throwable $ex2) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                error_log('Budget plan failed: ' . $ex2->getMessage());
                flash('danger', 'The budget plan could not be saved. Nothing was changed.');
                $planFailed = true;
            }
            if (!$planFailed) {
                if ($setCount + $removeCount === 0) {
                    flash('warning', 'No changes to save.');
                } else {
                    log_activity('Updated budget plan', 'Finance', 0, $setCount . ' set/updated, ' . $removeCount . ' removed (' . $sem . ', AY ' . $ay . ')');
                    flash('success', 'Budget plan saved: ' . $setCount . ' set or updated, ' . $removeCount . ' removed.');
                    $plannedTotal = (float)scalar('SELECT COALESCE(SUM(amount),0) FROM budgets WHERE academic_year=? AND semester=?', [$ay, $sem]);
                    $incomeNow = (float)scalar("SELECT COALESCE(SUM(amount),0) FROM financial_transactions
                                                WHERE status='Verified' AND transaction_type='Income' AND semester=? AND transaction_date BETWEEN ? AND ?", [$sem, $planStart, $planEnd]);
                    $feesNow = (float)setting('org_fee_amount', '200') * (int)scalar("SELECT COUNT(*) FROM students WHERE status='Active'");
                    $fundsNow = max($incomeNow, $feesNow);
                    if ($plannedTotal > $fundsNow) {
                        flash('warning', 'You planned ₱' . number_format($plannedTotal, 2) . ' for ' . e($sem) . ', which is ₱' . number_format($plannedTotal - $fundsNow, 2) . ' more than the money expected (₱' . number_format($fundsNow, 2) . '). The plan was saved, but consider lowering some budgets.');
                    }
                }
            }
        }
    }

    if ($action === 'save' && $canManage) {
        $catId = (int)$_POST['category_id'];
        $pAy = trim($_POST['academic_year'] ?? '') ?: $ay;
        $pSem = in_array($_POST['semester'] ?? '', ['1st Semester', '2nd Semester'], true) ? $_POST['semester'] : $sem;
        $amount = round((float)($_POST['amount'] ?? 0), 2);
        $ayParts = explode('-', $pAy);
        $ayValid = preg_match('/^\d{4}-\d{4}$/', $pAy) === 1 && (int)$ayParts[1] === (int)$ayParts[0] + 1;
        $expCat = row("SELECT id, name FROM financial_categories WHERE id=? AND type='Expense'", [$catId]);
        $pStart = $ayValid ? $ayParts[0] . '-08-01' : null;
        $pEnd = $ayValid ? $ayParts[1] . '-07-31' : null;
        $spentNow = $ayValid && $expCat ? (float)scalar("SELECT COALESCE(SUM(amount),0) FROM financial_transactions
                                                          WHERE status='Verified' AND transaction_type='Expense' AND category_id=? AND semester=? AND transaction_date BETWEEN ? AND ?",
                                                          [$catId, $pSem, $pStart, $pEnd]) : 0.0;
        if (!$ayValid) {
            flash('danger', 'Academic year must be two consecutive years, like 2026-2027.');
        } elseif (!$expCat) {
            flash('danger', 'Please choose a valid expense category.');
        } elseif ($amount <= 0) {
            flash('danger', 'The planned budget must be greater than zero.');
        } elseif ($amount > 9999999.99) {
            flash('danger', 'The planned budget is too large. The maximum is ₱9,999,999.99.');
        } elseif ($amount < $spentNow) {
            flash('danger', 'The budget for ' . e($expCat['name']) . ' cannot be lower than the ₱' . number_format($spentNow, 2) . ' already spent in verified expenses.');
        } else {
            $exists = row('SELECT id FROM budgets WHERE category_id=? AND academic_year=? AND semester=?', [$catId, $pAy, $pSem]);
            if ($exists) {
                db()->prepare('UPDATE budgets SET amount=?, created_by=? WHERE id=?')->execute([$amount, $_SESSION['user_id'], $exists['id']]);
            } else {
                db()->prepare('INSERT INTO budgets (category_id, academic_year, semester, amount, created_by) VALUES (?,?,?,?,?)')
                   ->execute([$catId, $pAy, $pSem, $amount, $_SESSION['user_id']]);
            }
            log_activity('Set budget', 'Finance', $catId, '₱' . number_format($amount, 2) . ' for category #' . $catId . ' (' . $pSem . ', AY ' . $pAy . ')');
            flash('success', 'Budget saved.');
            $planned = (float)scalar('SELECT COALESCE(SUM(amount),0) FROM budgets WHERE academic_year=? AND semester=?', [$pAy, $pSem]);
            $verifiedIncome = (float)scalar("SELECT COALESCE(SUM(amount),0) FROM financial_transactions
                                             WHERE status='Verified' AND transaction_type='Income' AND semester=? AND transaction_date BETWEEN ? AND ?", [$pSem, $pStart, $pEnd]);
            $expectedFees = (float)setting('org_fee_amount', '200') * (int)scalar("SELECT COUNT(*) FROM students WHERE status='Active'");
            $available = max($verifiedIncome, $expectedFees);
            if ($planned > $available) {
                flash('warning', 'You planned ₱' . number_format($planned, 2) . ' for ' . e($pSem) . ', which is ₱' . number_format($planned - $available, 2) . ' more than the money expected (₱' . number_format($available, 2) . '). The budget was saved, but consider lowering some budgets.');
            }
        }
    }

    if ($action === 'delete' && $canManage) {
        $b = row('SELECT b.*, c.name FROM budgets b JOIN financial_categories c ON c.id=b.category_id WHERE b.id=?', [(int)$_POST['id']]);
        if ($b) {
            db()->prepare('DELETE FROM budgets WHERE id=?')->execute([$b['id']]);
            log_activity('Deleted budget', 'Finance', (int)$b['id'], $b['name'] . ' (' . $b['semester'] . ', AY ' . $b['academic_year'] . ')');
            flash('success', 'Budget removed.');
        }
    }
    if (!$planErrors && !$planFailed) redirect(u('finance/budgets.php?ay=' . urlencode($ay) . '&sem=' . urlencode($sem)));
    $showPlan = true;
}

 $ayStart = date('Y-m-d', strtotime(explode('-', $ay)[0] . '-08-01'));
 $ayEnd = date('Y-m-d', strtotime(explode('-', $ay)[1] . '-07-31'));

 $budgetRows = rows("SELECT b.*, c.name catName FROM budgets b
                    JOIN financial_categories c ON c.id=b.category_id
                    WHERE b.academic_year = ? AND b.semester = ?
                    ORDER BY c.name", [$ay, $sem]);
 $budgetMap = [];
foreach ($budgetRows as $b) $budgetMap[(int)$b['category_id']] = $b;

 $spentRows = rows("SELECT category_id, COALESCE(SUM(amount),0) total FROM financial_transactions
                   WHERE status='Verified' AND transaction_type='Expense' AND semester=? AND transaction_date BETWEEN ? AND ?
                   GROUP BY category_id", [$sem, $ayStart, $ayEnd]);
 $spentMap = [];
foreach ($spentRows as $s) $spentMap[(int)$s['category_id']] = (float)$s['total'];

 $expenseCats = rows("SELECT * FROM financial_categories WHERE type='Expense' ORDER BY name");

 $totBudget = 0; $totSpent = 0;
foreach ($budgetMap as $cid => $b) { $totBudget += (float)$b['amount']; $totSpent += $spentMap[$cid] ?? 0; }
 $totRemaining = $totBudget - $totSpent;

 $unbudgeted = 0.0;
foreach ($spentMap as $cid => $amt) if (!isset($budgetMap[$cid])) $unbudgeted += $amt;

 $prevSem = $sem === '2nd Semester' ? '1st Semester' : '2nd Semester';
 $ayP = explode('-', $ay);
 $prevAy = $sem === '1st Semester' ? ((int)$ayP[0] - 1) . '-' . ((int)$ayP[1] - 1) : $ay;
 $prevBudget = []; $prevSpent = [];
 $planIncome = 0.0; $planFees = 0.0; $planFunds = 0.0;
if ($showPlan) {
    foreach (rows('SELECT category_id, amount FROM budgets WHERE academic_year=? AND semester=?', [$prevAy, $prevSem]) as $r) $prevBudget[(int)$r['category_id']] = (float)$r['amount'];
    $prevParts = explode('-', $prevAy);
    foreach (rows("SELECT category_id, COALESCE(SUM(amount),0) total FROM financial_transactions
                   WHERE status='Verified' AND transaction_type='Expense' AND semester=? AND transaction_date BETWEEN ? AND ?
                   GROUP BY category_id", [$prevSem, $prevParts[0] . '-08-01', $prevParts[1] . '-07-31']) as $r) $prevSpent[(int)$r['category_id']] = (float)$r['total'];
    $planIncome = (float)scalar("SELECT COALESCE(SUM(amount),0) FROM financial_transactions
                                 WHERE status='Verified' AND transaction_type='Income' AND semester=? AND transaction_date BETWEEN ? AND ?", [$sem, $ayStart, $ayEnd]);
    $planActive = (int)scalar("SELECT COUNT(*) FROM students WHERE status='Active'");
    $planFees = (float)setting('org_fee_amount', '200') * $planActive;
    $planFunds = max($planIncome, $planFees);
}
 $page_title = 'Budgets';
require_once __DIR__ . '/../../src/header.php';
?>

<div class="card section-card mb-3"><div class="card-body py-2">
  <form class="row g-2 align-items-end" method="get">
    <?php if ($showPlan): ?><input type="hidden" name="plan" value="1"><?php endif; ?>
    <div class="col-6 col-md-3"><label class="form-label small fw-semibold mb-1">Academic Year</label>
      <select name="ay" class="form-select form-select-sm" onchange="this.form.submit()">
        <?php foreach ($ayList as $a): ?><option value="<?= e($a) ?>" <?= $ay === $a ? 'selected' : '' ?>><?= e($a) ?></option><?php endforeach; ?>
      </select></div>
    <div class="col-6 col-md-3"><label class="form-label small fw-semibold mb-1">Semester</label>
      <select name="sem" class="form-select form-select-sm" onchange="this.form.submit()">
        <option <?= $sem === '1st Semester' ? 'selected' : '' ?>>1st Semester</option>
        <option <?= $sem === '2nd Semester' ? 'selected' : '' ?>>2nd Semester</option>
      </select></div>
    <div class="col-12 col-md-6 xsmall text-muted align-self-center">
      Monitoring <strong>verified expenses</strong> from <?= d_fmt($ayStart) ?> to <?= d_fmt($ayEnd) ?> against the planned budgets below.
    </div>
  </form>
</div></div>

<?php if ($showPlan): ?>
<form method="post" id="planForm">
  <?= csrf_field() ?><input type="hidden" name="action" value="save_plan">
  <div class="row g-3 mb-3">
    <div class="col-md-4"><div class="card fin-mid h-100"><div class="card-body">
      <div class="stat-label">Money Expected</div>
      <div class="fin-mid-value" id="planFunds" data-value="<?= e(number_format($planFunds, 2, '.', '')) ?>"><?= money($planFunds) ?></div>
      <div class="fin-mid-sub"><i class="bi bi-wallet2 text-orange"></i> The higher of money already received (<?= money($planIncome) ?>) or the org fee from all active students (<?= money($planFees) ?>)</div>
    </div></div></div>
    <div class="col-md-4"><div class="card fin-mid h-100"><div class="card-body">
      <div class="stat-label">Total You Planned</div>
      <div class="fin-mid-value" id="planTotal">&#8369; 0.00</div>
      <div class="fin-mid-sub"><i class="bi bi-pie-chart text-orange"></i> <span id="planStatus">Nothing planned yet</span></div>
    </div></div></div>
    <div class="col-md-4"><div class="card fin-mid fin-mid-expense h-100"><div class="card-body">
      <div class="stat-label" id="planLeftLabel">Still Available</div>
      <div class="fin-mid-value" id="planLeft">&#8369; 0.00</div>
      <div class="fin-mid-sub"><i class="bi bi-info-circle text-orange"></i> <span id="planHint">Type an amount for each category below</span></div>
    </div></div></div>
  </div>
  <div class="progress mb-3" style="height:10px"><div class="progress-bar bg-success" id="planBar" style="width:0"></div></div>

  <div class="card section-card">
    <div class="card-header d-flex flex-wrap align-items-center gap-2">
      <i class="bi bi-sliders me-1 text-orange"></i><strong>Plan Budget &mdash; <?= e($sem) ?>, AY <?= e($ay) ?></strong>
      <div class="ms-auto d-flex flex-wrap gap-2">
        <button type="button" class="btn btn-sm btn-outline-navy text-nowrap" id="planCopy" <?= $prevBudget ? '' : 'disabled' ?>><i class="bi bi-files me-1"></i>Copy <?= e($prevSem) ?> (AY <?= e($prevAy) ?>)</button>
        <button type="button" class="btn btn-sm btn-light border text-nowrap" id="planClear"><i class="bi bi-eraser me-1"></i>Clear all</button>
        <a class="btn btn-sm btn-outline-navy text-nowrap" href="<?= u('finance/budgets.php?ay=' . urlencode($ay) . '&sem=' . urlencode($sem)) ?>">Close</a>
      </div>
    </div>
    <div class="table-responsive"><table class="table table-hover align-middle mb-0">
      <thead><tr><th>Category</th><th class="text-end"><?= e($prevSem) ?><div class="xsmall text-muted fw-normal">budget &middot; actual</div></th><th class="text-end">Spent so far<div class="xsmall text-muted fw-normal">verified, this semester</div></th><th style="width:240px">Planned Budget</th></tr></thead>
      <tbody>
      <?php if (!$expenseCats): ?><tr><td colspan="4" class="text-center text-muted small py-4">No expense categories yet. Add some under Categories first.</td></tr><?php endif; ?>
      <?php foreach ($expenseCats as $c):
          $cid = (int)$c['id'];
          $cur = $planPosted !== null ? ($planPosted[$cid] ?? '') : (isset($budgetMap[$cid]) ? number_format((float)$budgetMap[$cid]['amount'], 2, '.', '') : '');
          $sp = $spentMap[$cid] ?? 0.0;
          $pb = $prevBudget[$cid] ?? null;
          $ps = $prevSpent[$cid] ?? 0.0;
          $err = $planErrors[$cid] ?? '';
      ?>
        <tr>
          <td class="small fw-semibold text-navy"><?= e($c['name']) ?></td>
          <td class="small text-end"><?= $pb !== null ? money($pb) : '<span class="text-muted">&mdash;</span>' ?><div class="xsmall text-muted">actual <?= money($ps) ?></div></td>
          <td class="small text-end <?= $sp > 0 ? 'text-danger fw-semibold' : 'text-muted' ?>"><?= money($sp) ?></td>
          <td>
            <div class="input-group input-group-sm"><span class="input-group-text">&#8369;</span>
              <input type="number" step="0.01" min="0" max="9999999.99" inputmode="decimal" name="amount[<?= $cid ?>]" value="<?= e($cur) ?>" placeholder="0.00"
                     class="form-control text-end plan-input<?= $err ? ' is-invalid' : '' ?>"
                     data-spent="<?= e(number_format($sp, 2, '.', '')) ?>" data-prev="<?= $pb !== null ? e(number_format($pb, 2, '.', '')) : '' ?>" data-err="<?= e($err) ?>"></div>
            <div class="xsmall text-danger plan-msg"><?= e($err) ?></div>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <div class="card-footer bg-white d-flex flex-wrap align-items-center gap-2">
      <span class="xsmall text-muted">Leave a line empty for no budget. A budget cannot be lower than what is already spent.</span>
      <div class="ms-auto d-flex gap-2">
        <a class="btn btn-light btn-sm" href="<?= u('finance/budgets.php?ay=' . urlencode($ay) . '&sem=' . urlencode($sem)) ?>">Cancel</a>
        <button class="btn btn-orange btn-sm" id="planSave"><i class="bi bi-check-lg"></i> Save Budget Plan</button>
      </div>
    </div>
  </div>
</form>

<script>
(function () {
  var inputs = document.querySelectorAll('.plan-input');
  var funds = parseFloat(document.getElementById('planFunds').dataset.value) || 0;
  var saveBtn = document.getElementById('planSave');
  function fmt(n) { return '\u20B1 ' + n.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function refresh() {
    var total = 0, bad = false;
    inputs.forEach(function (inp) {
      var v = parseFloat(inp.value) || 0, spent = parseFloat(inp.dataset.spent) || 0;
      var msg = inp.closest('td').querySelector('.plan-msg');
      var low = v > 0 && v < spent;
      var serverErr = !inp.dataset.touched && inp.dataset.err;
      total += v;
      if (low) { msg.textContent = 'Cannot be lower than ' + fmt(spent) + ' already spent.'; bad = true; }
      else msg.textContent = serverErr ? inp.dataset.err : '';
      inp.classList.toggle('is-invalid', low || !!serverErr);
    });
    var left = funds - total, over = left < 0;
    var pct = funds > 0 ? total / funds * 100 : 0;
    document.getElementById('planTotal').textContent = fmt(total);
    var statusEl = document.getElementById('planStatus');
    if (total === 0) statusEl.textContent = 'Nothing planned yet';
    else if (funds <= 0) statusEl.textContent = 'No money is expected yet';
    else if (over) statusEl.textContent = 'More than the money expected';
    else if (pct >= 90) statusEl.textContent = 'Almost all of the money expected is planned';
    else statusEl.textContent = 'Within the money expected';
    statusEl.classList.toggle('text-danger', over && total > 0);
    document.getElementById('planLeftLabel').textContent = over ? 'Over By' : 'Still Available';
    var leftEl = document.getElementById('planLeft');
    leftEl.textContent = fmt(Math.abs(left));
    leftEl.classList.toggle('text-danger', over);
    document.getElementById('planHint').textContent = total === 0 ? 'Type an amount for each category below' : (over ? 'You plan to spend more than you expect to have. Lower some amounts.' : 'You can still plan this much more');
    var bar = document.getElementById('planBar');
    bar.style.width = Math.min(100, pct) + '%';
    bar.className = 'progress-bar ' + (over ? 'bg-danger' : (pct >= 90 ? 'bg-warning' : 'bg-success'));
    saveBtn.disabled = bad;
  }
  inputs.forEach(function (inp) {
    inp.addEventListener('input', function () { inp.dataset.touched = '1'; refresh(); });
  });
  var copyBtn = document.getElementById('planCopy');
  if (copyBtn) copyBtn.addEventListener('click', function () {
    inputs.forEach(function (inp) {
      if (inp.dataset.prev !== '') { inp.value = inp.dataset.prev; inp.dataset.touched = '1'; }
    });
    refresh();
  });
  document.getElementById('planClear').addEventListener('click', function () {
    inputs.forEach(function (inp) { inp.value = ''; inp.dataset.touched = '1'; });
    refresh();
  });
  refresh();
})();
</script>
<?php else: ?>

<div class="row g-3 mb-4">
  <div class="col-12 col-xl-5">
    <div class="fin-hero h-100">
      <div class="fin-hero-label">Budget Status<span><?= e($sem) ?> &middot; AY <?= e($ay) ?></span></div>
      <div class="fin-hero-value"><?= money($totRemaining) ?></div>
      <div class="fin-hero-split">
        <div><span>Total Budget</span><strong><?= money($totBudget) ?></strong></div>
        <div class="fin-hero-bar"></div>
        <div><span>Total Spent</span><strong><?= money($totSpent) ?></strong></div>
      </div>
    </div>
  </div>
  <div class="col-12 col-xl-7">
    <div class="row g-3 h-100">
      <div class="col-6">
        <div class="card fin-mid h-100"><div class="card-body">
          <div class="stat-label">Budget Used</div>
          <div class="fin-mid-value"><?= $totBudget > 0 ? round($totSpent / $totBudget * 100, 1) . '%' : '—' ?></div>
          <div class="fin-mid-sub"><i class="bi bi-pie-chart text-orange"></i> of the planned budget</div>
        </div></div>
      </div>
      <div class="col-6">
        <div class="card fin-mid fin-mid-expense h-100"><div class="card-body">
          <div class="stat-label">Unbudgeted Spending</div>
          <div class="fin-mid-value"><?= money($unbudgeted) ?></div>
          <div class="fin-mid-sub"><i class="bi bi-exclamation-triangle text-danger"></i> verified expenses with no budget set</div>
        </div></div>
      </div>
      <?php if ($canManage): ?>
      <div class="col-12">
        <div class="card section-card h-100"><div class="card-body py-2 d-flex flex-wrap align-items-center gap-2">
          <i class="bi bi-piggy-bank text-orange fs-5 flex-shrink-0"></i>
          <div class="small text-muted flex-fill" style="min-width:200px">Plan every category for this semester in one screen, with last semester for reference.</div>
          <a class="btn btn-orange btn-sm text-nowrap col-12 col-sm-auto flex-shrink-0" href="<?= u('finance/budgets.php?ay=' . urlencode($ay) . '&sem=' . urlencode($sem) . '&plan=1') ?>"><i class="bi bi-sliders"></i> Plan Budget</a>
        </div></div>
      </div>
      <?php endif; ?>
    </div>
  </div>
</div>

<div class="card section-card">
  <div class="card-header"><i class="bi bi-piggy-bank me-2 text-orange"></i><strong>Budget vs Actual &mdash; <?= e($sem) ?>, AY <?= e($ay) ?></strong>
    <span class="text-muted small ms-2"><?= count($budgetRows) ?> budget(s)</span></div>
  <div class="table-responsive"><table class="table table-hover align-middle mb-0">
    <thead><tr><th>Category</th><th class="text-end">Budget</th><th class="text-end">Spent</th><th class="text-end">Remaining</th><th style="width:230px">Progress</th><th>Status</th><th class="text-end">Actions</th></tr></thead>
    <tbody>
    <?php if (!$budgetRows): ?>
      <tr><td colspan="7" class="text-center text-muted small py-4">No budgets set for this semester yet. <?= $canManage ? 'Click "Plan Budget" to plan your expenses.' : '' ?></td></tr>
    <?php endif; ?>
    <?php foreach ($budgetRows as $b):
        $spent = $spentMap[(int)$b['category_id']] ?? 0.0;
        $remaining = (float)$b['amount'] - $spent;
        $pct = (float)$b['amount'] > 0 ? $spent / (float)$b['amount'] * 100 : 0;
        $barCls = $pct > 100 ? 'bg-danger' : ($pct >= 75 ? 'bg-warning' : 'bg-success');
        $stBadge = $pct > 100 ? '<span class="badge badge-soft-danger rounded-pill">Over budget</span>'
                  : ($pct >= 75 ? '<span class="badge badge-soft-warning rounded-pill">Watch</span>'
                  : '<span class="badge badge-soft-success rounded-pill">On track</span>');
    ?>
      <tr>
        <td class="small fw-semibold text-navy"><?= e($b['catName']) ?></td>
        <td class="small text-end"><?= money($b['amount']) ?></td>
        <td class="small text-end text-danger fw-semibold"><?= money($spent) ?></td>
        <td class="small text-end fw-bold <?= $remaining < 0 ? 'text-danger' : 'text-success' ?>"><?= money($remaining) ?></td>
        <td>
          <div class="progress" style="height:8px"><div class="progress-bar <?= $barCls ?>" style="width:<?= min(100, $pct) ?>%"></div></div>
          <span class="xsmall text-muted"><?= round($pct, 1) ?>% used</span>
        </td>
        <td><?= $stBadge ?></td>
        <td class="text-end">
          <?php if ($canManage): ?>
          <button class="btn btn-sm btn-light border me-1" data-bs-toggle="modal" data-bs-target="#budgetModal"
                  data-cat="<?= (int)$b['category_id'] ?>" data-amount="<?= e(number_format((float)$b['amount'], 2, '.', '')) ?>"
                  data-ay="<?= e($ay) ?>" data-sem="<?= e($sem) ?>"><i class="bi bi-pencil"></i></button>
          <form method="post" class="d-inline" data-confirm="Remove the budget for <?= e($b['catName']) ?>?">
            <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $b['id'] ?>">
            <button class="btn btn-sm btn-outline-danger"><i class="bi bi-x-lg"></i></button>
          </form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
    <?php if ($budgetRows): ?>
    <tfoot><tr class="table-light fw-bold">
      <td>Total</td>
      <td class="text-end"><?= money($totBudget) ?></td>
      <td class="text-end text-danger"><?= money($totSpent) ?></td>
      <td class="text-end <?= $totRemaining < 0 ? 'text-danger' : 'text-success' ?>"><?= money($totRemaining) ?></td>
      <td colspan="3"></td>
    </tr></tfoot>
    <?php endif; ?>
  </table></div>
</div>

<?php if ($unbudgeted > 0): ?>
<div class="alert alert-warning small mt-3"><i class="bi bi-exclamation-triangle me-1"></i>
  <strong><?= money($unbudgeted) ?></strong> in verified expenses falls under categories with <strong>no budget set</strong> for <?= e($sem) ?>, AY <?= e($ay) ?> — these are not monitored above.</div>
<?php endif; ?>
<?php endif; ?>

<style>
.mdl-content { border: 0; border-radius: 16px; overflow: hidden; background: #fff; box-shadow: 0 28px 70px rgba(11, 31, 58, .4); }
.mdl-head { display: grid; grid-template-columns: 44px minmax(0, 1fr) 36px; align-items: center; column-gap: 14px; padding: 18px 18px 18px 22px; background: #0B1F3A; border-bottom: 3px solid #F5821F; }
.mdl-head-icon { display: flex; align-items: center; justify-content: center; width: 44px; height: 44px; border-radius: 12px; background: rgba(245, 130, 31, .16); transition: background-color .15s ease; }
.mdl-head-icon .bi { font-size: 1.3rem; color: #F5821F !important; }
.mdl-head-icon.is-danger { background: rgba(220, 53, 69, .2); }
.mdl-head-icon.is-danger .bi { color: #ff6b7a !important; }
.mdl-title { margin: 0; font-size: 1.05rem; font-weight: 700; line-height: 1.2; color: #fff; }
.mdl-sub { margin: 3px 0 0; font-size: .78rem; line-height: 1.3; color: #a9b6c9; }
.mdl-close { appearance: none; -webkit-appearance: none; box-sizing: border-box; margin: 0; padding: 0; border: 0; font: inherit; display: inline-flex; align-items: center; justify-content: center; width: 36px; height: 36px; border-radius: 10px; background: rgba(255, 255, 255, .1); cursor: pointer; transition: background-color .15s ease; }
.mdl-close .bi { font-size: .95rem; color: #fff !important; }
.mdl-close:hover { background: rgba(255, 255, 255, .22); }
.mdl-close:focus-visible { outline: 2px solid #F5821F; outline-offset: 2px; }
.mdl-body { padding: 22px; }
.mdl-foot { display: flex; justify-content: flex-end; gap: .5rem; padding: 14px 22px; background: #f8f9fb; border-top: 1px solid #e4e8ee; }
.mdl-note { display: flex; align-items: flex-start; gap: .65rem; padding: .75rem .9rem; border-radius: 10px; background: #f1f5fb; font-size: .82rem; line-height: 1.4; color: #3a4a63; }
.mdl-note .bi { margin-top: 1px; color: #0B1F3A; }
.mdl-rules { margin: 0; padding-left: 1.1rem; }
.mdl-rules li + li { margin-top: .15rem; }
.mdl-label { margin-bottom: .4rem; font-size: .85rem; font-weight: 600; color: #0B1F3A; }
.mdl-body .form-control, .mdl-body .form-select, .mdl-body .input-group-text { padding: .55rem .75rem; border-color: #cfd6e0; border-radius: 10px; font-size: .9rem; }
.mdl-body .input-group > .form-control { border-top-left-radius: 0; border-bottom-left-radius: 0; }
.mdl-body .input-group > .input-group-text { border-top-right-radius: 0; border-bottom-right-radius: 0; background: #f4f6f9; font-weight: 600; color: #0B1F3A; }
.mdl-body .form-control:focus, .mdl-body .form-select:focus { border-color: #F5821F; box-shadow: 0 0 0 .2rem rgba(245, 130, 31, .15); }
.mdl-ref { display: flex; align-items: center; gap: .6rem; margin-bottom: 1.1rem; padding: .7rem .9rem; border: 1px solid #e4e8ee; border-radius: 10px; background: #fafbfd; font-size: .85rem; color: #3a4a63; }
.mdl-ref .bi { font-size: 1.05rem; color: #F5821F; }
.mdl-ref strong { color: #0B1F3A; }
@media (prefers-reduced-motion: reduce) { .mdl-close, .mdl-head-icon { transition: none; } }
</style>

<div class="modal fade" id="budgetModal" tabindex="-1" aria-labelledby="bmTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content mdl-content">
      <form method="post">
        <?= csrf_field() ?><input type="hidden" name="action" value="save">
        <div class="mdl-head">
          <span class="mdl-head-icon"><i class="bi bi-wallet2"></i></span>
          <div>
            <h6 class="mdl-title" id="bmTitle">Set Budget</h6>
            <p class="mdl-sub">Plan the spending limit for an expense category</p>
          </div>
          <button type="button" class="mdl-close" data-bs-dismiss="modal" aria-label="Close"><i class="bi bi-x-lg"></i></button>
        </div>
        <div class="mdl-body">
          <div class="mb-3">
            <label class="mdl-label" for="bmCat">Category</label>
            <select name="category_id" id="bmCat" class="form-select">
              <?php foreach ($expenseCats as $c): ?><option value="<?= $c['id'] ?>"><?= e($c['name']) ?></option><?php endforeach; ?>
            </select>
          </div>
          <div class="row g-3 mb-3">
            <div class="col-6">
              <label class="mdl-label" for="bmSem">Semester</label>
              <select name="semester" id="bmSem" class="form-select">
                <option>1st Semester</option><option>2nd Semester</option>
              </select>
            </div>
            <div class="col-6">
              <label class="mdl-label" for="bmAy">Academic Year</label>
              <input type="text" name="academic_year" id="bmAy" class="form-control" placeholder="2026-2027" pattern="\d{4}-\d{4}" required>
            </div>
          </div>
          <div class="mb-3">
            <label class="mdl-label" for="bmAmount">Planned Budget</label>
            <div class="input-group">
              <span class="input-group-text">&#8369;</span>
              <input type="number" step="0.01" min="0.01" max="9999999.99" name="amount" id="bmAmount" class="form-control" placeholder="0.00" required>
            </div>
          </div>
          <div class="mdl-note">
            <i class="bi bi-info-circle"></i>
            <div>
              <div class="fw-semibold mb-1">Budget rules</div>
              <ul class="mdl-rules">
                <li>One budget per category, semester and academic year.</li>
                <li>Expense categories only; the amount must be more than zero.</li>
                <li>Cannot be lower than the verified spending already recorded.</li>
                <li>You get a warning if all budgets together are more than the money expected.</li>
              </ul>
            </div>
          </div>
        </div>
        <div class="mdl-foot">
          <button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Cancel</button>
          <button class="btn btn-orange btn-sm"><i class="bi bi-check-lg me-1"></i>Save Budget</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
document.getElementById('budgetModal').addEventListener('show.bs.modal', function (e) {
  var b = e.relatedTarget;
  document.getElementById('bmAy').value = b.dataset.ay || '';
  document.getElementById('bmSem').value = b.dataset.sem || '1st Semester';
  document.getElementById('bmAmount').value = b.dataset.amount || '';
  var sel = document.getElementById('bmCat');
  if (b.dataset.cat) sel.value = b.dataset.cat;
  document.getElementById('bmTitle').textContent = b.dataset.cat ? 'Edit Budget' : 'Set Budget';
});
</script>
<?php require_once __DIR__ . '/../../src/footer.php'; ?>