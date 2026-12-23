<?php
/**
 * loans.php — Employee loans / advances.
 *   (no params)          loan database (filter by status, type)
 *   ?action=new          file a loan / advance (loans.manage) — status "For approval"
 *   ?id=7                one loan: details, installment schedule, payments; approve (loans.approve), payment, cancel, write off
 *   ?tab=payroll         payroll integration: preview and post the installments due on a pay date
 *   ?mine=1              the signed-in employee's own loans
 * See includes/loans_lib.php for the deduction rule.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/loans_lib.php';

$user = require_login();
ensure_permissions();
hrx_schema();
$uid = (int) $user['id'];
$manage = user_can('loans.manage');
$approve = user_can('loans.approve');
if (!$manage && !$approve) require_permission('self.payslips');       // own loans: My records (access level)

function ln_find(int $id): ?array
{
    return db_row('SELECT l.*, e.first_name, e.last_name, e.employee_no, ou.name AS dept, p.title AS position, uc.name AS created_by_name, ua.name AS approved_by_name
                   FROM loans l JOIN employees e ON e.id = l.employee_id LEFT JOIN org_units ou ON ou.id = e.org_unit_id LEFT JOIN positions p ON p.id = e.position_id
                   LEFT JOIN users uc ON uc.id = l.created_by LEFT JOIN users ua ON ua.id = l.approved_by WHERE l.id = ? AND ' . company_filter('l.company_id'), [$id]);
}

// ------------------------------------------------------------------ POST
$err = [];
$form = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect('loans.php'); }
    $op = (string) ($_POST['op'] ?? '');

    if ($op === 'create') {
        if (!$manage) require_permission('loans.manage');
        $form = ['employee_id' => post_id('employee_id'), 'loan_type' => (string) ($_POST['loan_type'] ?? ''), 'reference_no' => post_str('reference_no', 50),
                 'principal' => (string) ($_POST['principal'] ?? ''), 'total_payable' => (string) ($_POST['total_payable'] ?? ''), 'date_granted' => (string) ($_POST['date_granted'] ?? ''),
                 'installments' => (string) ($_POST['installments'] ?? ''), 'amount_per_deduction' => (string) ($_POST['amount_per_deduction'] ?? ''),
                 'start_date' => (string) ($_POST['start_date'] ?? ''), 'purpose' => trim(limit_text((string) ($_POST['purpose'] ?? ''), 2000)),
                 'liquidation_due_date' => (string) ($_POST['liquidation_due_date'] ?? '')];
        $emp = $form['employee_id'] ? hrx_employee($form['employee_id']) : null;
        if (!$emp || !in_array($emp['employment_status'], ['active', 'on_leave'], true)) $err['employee_id'] = 'Select an active employee.';
        if (!isset(LOAN_TYPES[$form['loan_type']])) $err['loan_type'] = 'Select the type.';
        [$principal, $e] = hrx_money($form['principal'], true); if ($e) $err['principal'] = $e; elseif ($principal <= 0) $err['principal'] = 'Enter the amount.';
        [$total, $e] = hrx_money($form['total_payable']); if ($e) $err['total_payable'] = $e;
        $total ??= $principal;
        if ($total !== null && $principal !== null && $total < $principal) $err['total_payable'] = 'The total payable cannot be less than the principal.';
        $inst = ctype_digit($form['installments']) ? (int) $form['installments'] : 0;
        if ($inst < 1 || $inst > 120) $err['installments'] = 'Between 1 and 120 monthly installments.';
        [$monthly, $e] = hrx_money($form['amount_per_deduction']); if ($e) $err['amount_per_deduction'] = $e;
        if (!$e && $monthly === null && $total && $inst) $monthly = round($total / $inst, 2);
        if ($monthly !== null && $total && $inst && round($monthly * $inst, 2) + 0.01 * $inst < $total) $err['amount_per_deduction'] = 'Monthly deduction × installments does not cover the total payable (' . hrx_peso($total) . ').';
        $granted = valid_date($form['date_granted']); if (!$granted) $err['date_granted'] = 'Enter the date granted.';
        $start = valid_date($form['start_date']); if (!$start) $err['start_date'] = 'Enter the first deduction date.';
        elseif ($granted && $start < $granted) $err['start_date'] = 'Deductions cannot start before the date granted.';
        $liq = $form['liquidation_due_date'] !== '' ? valid_date($form['liquidation_due_date']) : null;
        if ($form['liquidation_due_date'] !== '' && !$liq) $err['liquidation_due_date'] = 'Enter a valid date.';
        if ($form['reference_no'] !== '' && db_value('SELECT 1 FROM loans WHERE reference_no = ? AND ' . company_filter('company_id'), [$form['reference_no']])) $err['reference_no'] = 'This reference number is already used.';
        if (!$err) {
            $end = date('Y-m-d', strtotime($start . ' +' . ($inst - 1) . ' month'));
            db_exec('INSERT INTO loans (company_id, employee_id, loan_type, reference_no, principal, total_payable, date_granted, installments, amount_per_deduction, start_date, end_date,
                     balance, purpose, liquidation_due_date, status, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'pending\', ?)',
                    [(int) $emp['company_id'], (int) $emp['id'], $form['loan_type'], $form['reference_no'] ?: null, $principal, $total, $granted, $inst, $monthly, $start, $end,
                     $total, $form['purpose'] ?: null, $liq, $uid]);
            $id = (int) db()->insert_id;
            audit((int) $emp['company_id'], $uid, 'loans', $id, 'filed', ['type' => $form['loan_type'], 'principal' => $principal, 'installments' => $inst, 'monthly' => $monthly]);
            // Ask the approvers
            foreach (db_rows("SELECT DISTINCT u.id FROM users u JOIN user_roles ur ON ur.user_id = u.id JOIN roles r ON r.id = ur.role_id
                              JOIN role_permissions rp ON rp.role_id = r.id JOIN permissions pm ON pm.id = rp.permission_id
                              WHERE u.is_active = 1 AND pm.name = 'loans.approve' AND u.id <> ?", [$uid]) as $a) {
                notify_user((int) $a['id'], (int) $emp['company_id'], 'loan', 'Loan for approval: ' . $emp['first_name'] . ' ' . $emp['last_name'],
                            LOAN_TYPES[$form['loan_type']] . ' · ' . hrx_peso($principal) . ' in ' . $inst . ' month(s)', 'loans.php?id=' . $id, 'loan_filed:' . $id);
            }
            flash('ok', LOAN_TYPES[$form['loan_type']] . ' filed. It waits for approval before payroll deducts it.');
            redirect('loans.php?id=' . $id);
        }
    }

    if (in_array($op, ['approve', 'cancel', 'payment', 'write_off'], true)) {
        $id = post_id('id') ?? 0;
        $l = ln_find($id);
        if (!$l) { flash('bad', 'Loan not found.'); redirect('loans.php'); }
        $remarks = trim(limit_text((string) ($_POST['remarks'] ?? ''), 300)) ?: null;
        if ($op === 'approve') {
            if (!$approve) require_permission('loans.approve');
            if ($l['status'] !== 'pending') { flash('bad', 'Only loans waiting for approval can be approved.'); redirect('loans.php?id=' . $id); }
            if ((int) $l['created_by'] === $uid && !is_super_admin()) { flash('bad', 'Someone else must approve a loan you filed.'); redirect('loans.php?id=' . $id); }
            if ((int) $l['employee_id'] === my_employee_id()) { flash('bad', 'You cannot approve your own loan.'); redirect('loans.php?id=' . $id); }
            db_exec("UPDATE loans SET status = 'active', approved_by = ?, approved_at = NOW() WHERE id = ? AND status = 'pending'", [$uid, $id]);
            audit((int) $l['company_id'], $uid, 'loans', $id, 'approved', ['remarks' => $remarks]);
            if ($u = user_of_employee((int) $l['employee_id'])) notify_user($u, (int) $l['company_id'], 'loan', 'Your ' . strtolower(LOAN_TYPES[$l['loan_type']]) . ' was approved',
                'Monthly deduction ' . hrx_peso($l['amount_per_deduction']) . ' from ' . date('M j, Y', strtotime($l['start_date'])) . '.', 'loans.php?mine=1', 'loan_ok:' . $id);
            flash('ok', 'Approved. Payroll deducts ' . hrx_peso($l['amount_per_deduction']) . ' a month from ' . fmt_date($l['start_date']) . '.');
        } elseif ($op === 'cancel') {
            if (!$manage) require_permission('loans.manage');
            if ($l['status'] !== 'pending' && !($l['status'] === 'active' && (float) $l['balance'] === (float) $l['total_payable'])) { flash('bad', 'A loan with payments cannot be cancelled; write off the balance instead.'); redirect('loans.php?id=' . $id); }
            db_exec("UPDATE loans SET status = 'cancelled', remarks = CONCAT_WS('\n', remarks, ?) WHERE id = ?", ['Cancelled' . ($remarks ? ': ' . $remarks : ''), $id]);
            audit((int) $l['company_id'], $uid, 'loans', $id, 'cancelled', ['remarks' => $remarks]);
            flash('ok', 'Loan cancelled.');
        } elseif ($op === 'payment') {
            if (!$manage) require_permission('loans.manage');
            [$amt, $e] = hrx_money($_POST['amount'] ?? '', true);
            $date = valid_date($_POST['payment_date'] ?? '');
            $src = in_array($_POST['source'] ?? '', ['cash', 'final_pay', 'adjustment', 'payroll'], true) ? $_POST['source'] : 'cash';
            if ($l['status'] !== 'active') { flash('bad', 'Payments are recorded only on active loans.'); redirect('loans.php?id=' . $id); }
            if ($e || !$date || $amt <= 0) { flash('bad', 'Enter the amount and date of the payment.'); redirect('loans.php?id=' . $id); }
            if ($amt > (float) $l['balance']) { flash('bad', 'The payment is more than the balance (' . hrx_peso($l['balance']) . ').'); redirect('loans.php?id=' . $id); }
            $bal = loan_record_payment($l, $amt, $date, $src, $uid, $remarks);
            audit((int) $l['company_id'], $uid, 'loans', $id, 'payment', ['amount' => $amt, 'source' => $src, 'balance' => $bal]);
            flash('ok', 'Payment of ' . hrx_peso($amt) . ' recorded. Balance ' . hrx_peso($bal) . '.');
        } else {
            if (!$approve || !$manage) require_permission('loans.approve');
            if ($l['status'] !== 'active' || !$remarks) { flash('bad', 'Give the reason for writing off the balance.'); redirect('loans.php?id=' . $id); }
            db_exec("UPDATE loans SET status = 'written_off', remarks = CONCAT_WS('\n', remarks, ?) WHERE id = ?", ['Written off ' . hrx_peso($l['balance']) . ': ' . $remarks, $id]);
            audit((int) $l['company_id'], $uid, 'loans', $id, 'written_off', ['balance' => $l['balance'], 'remarks' => $remarks]);
            flash('ok', 'Balance written off.');
        }
        redirect('loans.php?id=' . $id);
    }

    if ($op === 'post_payroll') {
        if (!$manage) require_permission('loans.manage');
        $pay = valid_date($_POST['pay_date'] ?? '');
        if (!$pay) { flash('bad', 'Enter the pay date.'); redirect('loans.php?tab=payroll'); }
        [$n, $total] = loan_post_deductions($pay, $uid);
        audit(null, $uid, 'loan_payments', 0, 'payroll_posted', ['pay_date' => $pay, 'count' => $n, 'total' => $total]);
        flash('ok', $n ? "Posted $n deduction(s), total " . hrx_peso($total) . ', for the pay date ' . fmt_date($pay) . '.' : 'Nothing was due for that pay date (or it was already posted this month).');
        redirect('loans.php?tab=payroll&pay_date=' . $pay);
    }
    if (!$form) redirect('loans.php');
}

// ------------------------------------------------------------------ one loan
if (($id = get_id('id')) && !$form) {
    $l = ln_find($id);
    $mineLoan = $l && (int) $l['employee_id'] === my_employee_id();
    if (!$l || (!$manage && !$approve && !$mineLoan)) { flash('bad', 'Loan not found.'); redirect($manage ? 'loans.php' : 'loans.php?mine=1'); }
    $pays = db_rows('SELECT lp.*, u.name AS by_name FROM loan_payments lp LEFT JOIN users u ON u.id = lp.created_by WHERE lp.loan_id = ? ORDER BY lp.payment_date, lp.id', [$id]);
    $paid = array_sum(array_map(fn ($p) => (float) $p['amount'], $pays));
    $pct = (float) $l['total_payable'] > 0 ? min(100, (int) round($paid / (float) $l['total_payable'] * 100)) : 0;
    layout_start('Loan · ' . $l['first_name'] . ' ' . $l['last_name'], $mineLoan && !$manage ? 'my_loans' : 'loans');
    ?>
    <section class="page-head"><div>
      <p class="crumbs"><a href="<?= $manage || $approve ? 'loans.php' : 'loans.php?mine=1' ?>"><?= $manage || $approve ? 'Loans & advances' : 'My loans' ?></a> / <?= e($l['reference_no'] ?: '#' . $l['id']) ?></p>
      <h1><?= e(LOAN_TYPES[$l['loan_type']] ?? $l['loan_type']) ?> · <?= e($l['first_name'] . ' ' . $l['last_name']) ?> <?= hrx_chip(LOAN_STATUS, $l['status']) ?></h1>
      <p class="muted"><?= e($l['employee_no']) ?><?= $l['position'] ? ' · ' . e($l['position']) : '' ?><?= $l['dept'] ? ' · ' . e($l['dept']) : '' ?></p></div>
      <div class="page-actions"><button type="button" class="btn btn--ghost" onclick="window.print()" data-no-icon><?= icon('printer') ?>Print</button></div>
    </section>
    <div class="sa-figures sa-figures--form">
      <div><span>Principal</span><strong><?= e(hrx_peso($l['principal'])) ?></strong><small>Total payable <?= e(hrx_peso($l['total_payable'])) ?></small></div>
      <div class="is-new"><span>Monthly deduction</span><strong><?= e(hrx_peso($l['amount_per_deduction'])) ?></strong><small><?= (int) $l['installments'] ?> installment(s)</small></div>
      <div><span>Paid</span><strong><?= e(hrx_peso($paid)) ?></strong><small><?= count($pays) ?> payment(s)</small></div>
      <div class="<?= (float) $l['balance'] > 0 ? 'is-down' : 'is-up' ?>"><span>Balance</span><strong><?= e(hrx_peso($l['balance'])) ?></strong></div>
    </div>
    <div class="late-meter"><div class="late-meter__head"><span>Repayment</span><strong><?= $pct ?>%</strong></div><div class="late-meter__bar"><span style="width: <?= $pct ?>%"></span></div></div>
    <div class="grid gap-5 xl:grid-cols-3 mt-5">
      <section class="panel xl:col-span-2"><h2>Loan details</h2>
        <dl class="facts">
          <div><dt>Reference no.</dt><dd><?= e($l['reference_no'] ?: '—') ?></dd></div>
          <div><dt>Date granted</dt><dd><?= e(fmt_date($l['date_granted'])) ?></dd></div>
          <div><dt>Start date (first deduction)</dt><dd><?= e(fmt_date($l['start_date'])) ?></dd></div>
          <div><dt>End date (last deduction)</dt><dd><?= $l['end_date'] ? e(fmt_date($l['end_date'])) : '—' ?></dd></div>
          <?php if ($l['liquidation_due_date']): ?><div><dt>Liquidation due</dt><dd><?= e(fmt_date($l['liquidation_due_date'])) ?></dd></div><?php endif; ?>
          <div><dt>Purpose</dt><dd class="wrap"><?= $l['purpose'] ? nl2br(e($l['purpose'])) : '—' ?></dd></div>
          <div><dt>Filed by</dt><dd><?= e((string) $l['created_by_name']) ?> · <?= e(fmt_date($l['created_at'])) ?></dd></div>
          <div><dt>Approved by</dt><dd><?= $l['approved_by_name'] ? e($l['approved_by_name']) . ' · ' . e(fmt_date($l['approved_at'])) : '—' ?></dd></div>
          <?php if ($l['remarks']): ?><div><dt>Remarks</dt><dd class="wrap"><?= nl2br(e($l['remarks'])) ?></dd></div><?php endif; ?>
        </dl>
        <h3 class="mt-5">Installment schedule</h3>
        <div class="table-wrap"><table class="data"><thead><tr><th scope="col" class="num">#</th><th scope="col">Month</th><th scope="col" class="num">Deduction</th><th scope="col" class="num">Balance after</th><th scope="col">Status</th></tr></thead><tbody>
          <?php $paidMonths = array_unique(array_map(fn ($p) => substr($p['payment_date'], 0, 7), array_filter($pays, fn ($p) => $p['source'] === 'payroll')));
          foreach (loan_schedule($l) as $s): $done = in_array(substr($s['date'], 0, 7), $paidMonths, true); ?>
            <tr><td class="num"><?= $s['no'] ?></td><td><?= e(date('F Y', strtotime($s['date']))) ?></td><td class="num"><?= e(hrx_peso($s['amount'])) ?></td><td class="num"><?= e(hrx_peso($s['balance_after'])) ?></td>
              <td><?= $done ? '<span class="chip chip--enrolled chip--xs">Deducted</span>' : ($s['date'] < date('Y-m-01') && $l['status'] === 'active' ? '<span class="chip chip--consent chip--xs">Not deducted</span>' : '') ?></td></tr>
          <?php endforeach; ?></tbody></table></div>
      </section>
      <div class="grid gap-5 content-start">
        <?php if ($l['status'] === 'pending' && $approve && (int) $l['created_by'] !== $uid || ($l['status'] === 'pending' && $approve && is_super_admin())): ?>
          <section class="panel"><h2>Approval</h2>
            <form method="post" action="loans.php"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="id" value="<?= (int) $l['id'] ?>">
              <label class="field"><span class="field__label">Remarks</span><input class="input" name="remarks" maxlength="300"></label>
              <div class="sa-decide__btns"><button class="btn btn--primary" type="submit" name="op" value="approve" data-no-icon><?= icon('check') ?>Approve</button>
                <?php if ($manage): ?><button class="btn btn--ghost" type="submit" name="op" value="cancel">Cancel loan</button><?php endif; ?></div></form></section>
        <?php elseif ($l['status'] === 'pending'): ?>
          <section class="panel"><h2>Approval</h2><p class="muted">Waiting for approval by Finance, Management or the Administrator. Nothing is deducted until it is approved.</p>
            <?php if ($manage): ?><?= ui_post_button('loans.php', ['op' => 'cancel', 'id' => (int) $l['id']], 'Cancel loan', 'btn btn--ghost btn--sm', 'Cancel this loan?') ?><?php endif; ?></section>
        <?php endif; ?>
        <?php if ($l['status'] === 'active' && $manage): ?>
          <section class="panel"><h2>Record a payment</h2>
            <form method="post" action="loans.php" class="emp-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="payment"><input type="hidden" name="id" value="<?= (int) $l['id'] ?>">
              <div class="form-grid"><label class="field"><span class="field__label">Amount (₱)</span><input class="input" name="amount" inputmode="decimal" required value="<?= e(number_format(min((float) $l['amount_per_deduction'], (float) $l['balance']), 2, '.', '')) ?>"></label>
                <label class="field"><span class="field__label">Date</span><input class="input" type="date" name="payment_date" value="<?= date('Y-m-d') ?>" required></label></div>
              <label class="field"><span class="field__label">Source</span><select class="input" name="source"><?= ui_options(['cash' => 'Cash / over the counter', 'final_pay' => 'Final pay', 'adjustment' => 'Adjustment', 'payroll' => 'Payroll (manual)'], 'cash') ?></select></label>
              <label class="field"><span class="field__label">Remarks</span><input class="input" name="remarks" maxlength="300"></label>
              <button class="btn btn--primary btn--sm" type="submit">Record payment</button></form>
            <?php if ($approve): ?><details class="jd-archive mt-3"><summary>Write off the balance</summary>
              <form method="post" action="loans.php"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="write_off"><input type="hidden" name="id" value="<?= (int) $l['id'] ?>">
                <input class="input" name="remarks" maxlength="300" required placeholder="Reason"><button class="btn btn--danger btn--sm mt-3" type="submit">Write off <?= e(hrx_peso($l['balance'])) ?></button></form></details><?php endif; ?>
          </section>
        <?php endif; ?>
        <section class="panel"><h2>Payments <span class="count"><?= count($pays) ?></span></h2>
          <?php if (!$pays): ?><p class="empty">No payments yet.</p><?php else: ?><ul class="line-list">
            <?php foreach (array_reverse($pays) as $p): ?><li><strong><?= e(hrx_peso($p['amount'])) ?></strong> <span class="muted small"><?= e(fmt_date($p['payment_date'])) ?> · <?= e(ucfirst(str_replace('_', ' ', $p['source']))) ?><?= $p['remarks'] ? ' · ' . e($p['remarks']) : '' ?></span></li><?php endforeach; ?>
          </ul><?php endif; ?></section>
      </div>
    </div>
    <?php
    layout_end();
    exit;
}

// ------------------------------------------------------------------ my loans
if (!empty($_GET['mine'])) {
    $me = my_employee_id();
    $rows = $me ? db_rows('SELECT * FROM loans WHERE employee_id = ? ORDER BY FIELD(status, \'active\', \'pending\', \'paid\', \'written_off\', \'cancelled\'), date_granted DESC', [$me]) : [];
    $bal = array_sum(array_map(fn ($r) => $r['status'] === 'active' ? (float) $r['balance'] : 0, $rows));
    $monthly = array_sum(array_map(fn ($r) => $r['status'] === 'active' ? min((float) $r['amount_per_deduction'], (float) $r['balance']) : 0, $rows));
    layout_start('My loans', 'my_loans');
    ?>
    <section class="page-head"><div><h1>My loans &amp; advances</h1><p class="muted">Approved installments are deducted from your pay every month until the balance is paid.</p></div></section>
    <div class="kpis kpis--cards"><div class="kpi kpi--warn"><span class="kpi__label">Outstanding balance</span><span class="kpi__value"><?= e(hrx_peso($bal)) ?></span></div>
      <div class="kpi kpi--info"><span class="kpi__label">Monthly deductions</span><span class="kpi__value"><?= e(hrx_peso($monthly)) ?></span></div></div>
    <section class="panel"><?php if (!$rows): ?><p class="empty">You have no loans or advances.</p><?php else: ?>
      <div class="table-wrap"><table class="data"><thead><tr><th scope="col">Type</th><th scope="col">Granted</th><th scope="col" class="num">Principal</th><th scope="col" class="num">Monthly</th><th scope="col">Period</th><th scope="col" class="num">Balance</th><th scope="col">Status</th></tr></thead><tbody>
        <?php foreach ($rows as $r): ?><tr><td><a href="loans.php?id=<?= (int) $r['id'] ?>"><?= e(LOAN_TYPES[$r['loan_type']] ?? $r['loan_type']) ?></a></td><td><?= e(fmt_date($r['date_granted'])) ?></td>
          <td class="num"><?= e(hrx_peso($r['principal'])) ?></td><td class="num"><?= e(hrx_peso($r['amount_per_deduction'])) ?></td><td class="nowrap"><?= e(date('M Y', strtotime($r['start_date']))) ?> – <?= $r['end_date'] ? e(date('M Y', strtotime($r['end_date']))) : '…' ?></td>
          <td class="num strong"><?= e(hrx_peso($r['balance'])) ?></td><td><?= hrx_chip(LOAN_STATUS, $r['status']) ?></td></tr><?php endforeach; ?>
      </tbody></table></div><?php endif; ?></section>
    <?php
    layout_end();
    exit;
}

if (!$manage && !$approve) require_permission('loans.manage');

// ------------------------------------------------------------------ new loan
if (($_GET['action'] ?? '') === 'new' || $form) {
    if (!$manage) require_permission('loans.manage');
    $emps = hrx_employees();
    $v = $form ?? ['employee_id' => get_id('employee'), 'loan_type' => 'salary_advance', 'reference_no' => '', 'principal' => '', 'total_payable' => '', 'date_granted' => date('Y-m-d'),
                   'installments' => '1', 'amount_per_deduction' => '', 'start_date' => date('Y-m-d', strtotime('first day of next month')), 'purpose' => '', 'liquidation_due_date' => ''];
    layout_start('New loan / advance', 'loans_new');
    ?>
    <section class="page-head"><div><p class="crumbs"><a href="loans.php">Loans &amp; advances</a> / New</p><h1>New loan or advance</h1>
      <p class="muted">After approval, payroll deducts the monthly installment from the start date until the balance is paid.</p></div></section>
    <form method="post" action="loans.php" class="emp-form" id="lnForm" novalidate>
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="create">
      <div class="grid gap-5 xl:grid-cols-3">
        <fieldset class="panel form-section xl:col-span-2"><legend>Loan</legend>
          <div class="form-grid">
            <label class="field"><span class="field__label">Employee</span><select class="input" name="employee_id"<?= ui_aria($err, 'employee_id') ?>><?= ui_options(hrx_emp_options($emps), $v['employee_id'] ?? '', 'Select an employee') ?></select><?= ui_err($err, 'employee_id') ?></label>
            <label class="field"><span class="field__label">Loan type</span><select class="input" name="loan_type"<?= ui_aria($err, 'loan_type') ?>><?= ui_options(LOAN_TYPES, $v['loan_type']) ?></select><?= ui_err($err, 'loan_type') ?></label>
            <label class="field"><span class="field__label">Principal (₱)</span><input class="input sa-money" id="lnPrin" name="principal" inputmode="decimal" value="<?= e((string) $v['principal']) ?>"<?= ui_aria($err, 'principal') ?>><?= ui_err($err, 'principal') ?></label>
            <label class="field"><span class="field__label">Total payable (₱)</span><input class="input" id="lnTotal" name="total_payable" inputmode="decimal" placeholder="= principal" value="<?= e((string) $v['total_payable']) ?>"<?= ui_aria($err, 'total_payable') ?>><span class="field__hint">Principal plus interest or fees, if any.</span><?= ui_err($err, 'total_payable') ?></label>
            <label class="field"><span class="field__label">Number of installments (months)</span><input class="input" id="lnInst" type="number" min="1" max="120" name="installments" value="<?= e((string) $v['installments']) ?>"<?= ui_aria($err, 'installments') ?>><?= ui_err($err, 'installments') ?></label>
            <label class="field"><span class="field__label">Monthly deduction (₱)</span><input class="input" id="lnMonthly" name="amount_per_deduction" inputmode="decimal" placeholder="computed" value="<?= e((string) $v['amount_per_deduction']) ?>"<?= ui_aria($err, 'amount_per_deduction') ?>><?= ui_err($err, 'amount_per_deduction') ?></label>
            <label class="field"><span class="field__label">Reference no.</span><input class="input" name="reference_no" maxlength="50" value="<?= e((string) $v['reference_no']) ?>" placeholder="e.g. SSS loan no."<?= ui_aria($err, 'reference_no') ?>><?= ui_err($err, 'reference_no') ?></label>
            <label class="field"><span class="field__label">Liquidation due (cash advance)</span><input class="input" type="date" name="liquidation_due_date" value="<?= e((string) $v['liquidation_due_date']) ?>"><?= ui_err($err, 'liquidation_due_date') ?></label>
          </div>
          <label class="field"><span class="field__label">Purpose</span><textarea class="input" name="purpose" rows="3" maxlength="2000"><?= e((string) $v['purpose']) ?></textarea></label>
        </fieldset>
        <div class="grid gap-5 content-start">
          <fieldset class="panel form-section"><legend>Dates</legend>
            <label class="field"><span class="field__label">Date granted</span><input class="input" type="date" name="date_granted" value="<?= e((string) $v['date_granted']) ?>"<?= ui_aria($err, 'date_granted') ?>><?= ui_err($err, 'date_granted') ?></label>
            <label class="field"><span class="field__label">Start date (first deduction)</span><input class="input" type="date" id="lnStart" name="start_date" value="<?= e((string) $v['start_date']) ?>"<?= ui_aria($err, 'start_date') ?>><?= ui_err($err, 'start_date') ?></label>
            <p class="field__hint">End date: <strong id="lnEnd">—</strong></p>
          </fieldset>
          <div class="form-actions"><a class="btn btn--ghost" href="loans.php">Cancel</a><button class="btn btn--primary" type="submit" data-no-icon><?= icon('send') ?>File for approval</button></div>
        </div>
      </div>
    </form>
    <script>
    (() => {
      const n = (id) => Number(String(document.getElementById(id).value).replace(/,/g, "")) || 0;
      const calc = () => {
        const total = n("lnTotal") || n("lnPrin"), inst = Math.max(1, Math.round(n("lnInst")));
        const m = document.getElementById("lnMonthly");
        m.placeholder = total ? (Math.ceil(total / inst * 100) / 100).toFixed(2) : "computed";
        const s = document.getElementById("lnStart").value;
        if (s) { const d = new Date(s + "T00:00"); d.setMonth(d.getMonth() + inst - 1); document.getElementById("lnEnd").textContent = d.toLocaleDateString("en-US", { month: "long", year: "numeric" }); }
      };
      document.getElementById("lnForm").addEventListener("input", calc); calc();
    })();
    </script>
    <?php
    layout_end();
    exit;
}

// ------------------------------------------------------------------ list / payroll tab
$tab = ($_GET['tab'] ?? '') === 'payroll' ? 'payroll' : 'loans';
$k = db_row("SELECT SUM(status = 'active') active, SUM(status = 'pending') pending, COALESCE(SUM(IF(status = 'active', balance, 0)), 0) bal,
                    COALESCE(SUM(IF(status = 'active', LEAST(amount_per_deduction, balance), 0)), 0) monthly FROM loans WHERE " . company_filter('company_id'));
layout_start('Loans & advances', $tab === 'payroll' ? 'loans_payroll' : 'loans');
?>
<section class="page-head"><div><h1>Loans &amp; advances</h1><p class="muted">Salary advances, company loans, SSS and Pag-IBIG loans, with automatic monthly payroll deductions.</p></div>
  <?php if ($manage): ?><div class="page-actions"><a class="btn btn--primary" href="loans.php?action=new" data-no-icon><?= icon('plus') ?>New loan / advance</a></div><?php endif; ?></section>
<div class="kpis kpis--cards dl-kpis">
  <a class="kpi kpi--warn" href="loans.php?status=pending"><span class="kpi__label">For approval</span><span class="kpi__value"><?= (int) $k['pending'] ?></span></a>
  <a class="kpi kpi--info" href="loans.php?status=active"><span class="kpi__label">Active loans</span><span class="kpi__value"><?= (int) $k['active'] ?></span></a>
  <div class="kpi kpi--bad"><span class="kpi__label">Outstanding balance</span><span class="kpi__value"><?= e(hrx_peso($k['bal'])) ?></span></div>
  <a class="kpi kpi--violet" href="loans.php?tab=payroll"><span class="kpi__label">Monthly deductions</span><span class="kpi__value"><?= e(hrx_peso($k['monthly'])) ?></span></a>
</div>
<?= ui_subnav(['loans' => ['Loan database', 'loans.php'], 'payroll' => ['Payroll deductions', 'loans.php?tab=payroll']], $tab) ?>
<?php if ($tab === 'payroll'):
    $pay = valid_date($_GET['pay_date'] ?? '') ?? date('Y-m-t');
    $due = loan_due_list($pay);
    $posted = db_rows("SELECT lp.*, l.loan_type, e.first_name, e.last_name, e.employee_no FROM loan_payments lp JOIN loans l ON l.id = lp.loan_id JOIN employees e ON e.id = l.employee_id
                       WHERE lp.source = 'payroll' AND DATE_FORMAT(lp.payment_date, '%Y-%m') = ? AND " . company_filter('l.company_id') . ' ORDER BY e.last_name', [date('Y-m', strtotime($pay))]);
?>
<section class="panel">
  <form method="get" action="loans.php" class="filters"><input type="hidden" name="tab" value="payroll">
    <label class="field"><span class="field__label">Pay date</span><input class="input" type="date" name="pay_date" value="<?= e($pay) ?>" onchange="this.form.submit()"></label></form>
  <p class="muted small">One installment per loan per month. Payroll can call <code>loan_deductions_for()</code> and <code>loan_post_deductions()</code> (includes/loans_lib.php) itself; until then post them here.</p>
  <h2 class="mt-3">Due on <?= e(fmt_date($pay)) ?> <span class="count"><?= count($due) ?></span></h2>
  <?php if (!$due): ?><p class="empty">Nothing is due, or this month was already posted.</p><?php else: ?>
  <div class="table-wrap"><table class="data"><thead><tr><th scope="col">Employee</th><th scope="col">Loan</th><th scope="col" class="num">Balance</th><th scope="col" class="num">Deduct</th><th scope="col" class="num">Balance after</th></tr></thead><tbody>
    <?php $sum = 0; $names = hrx_emp_options(hrx_employees(array_map(fn ($d) => (int) $d['loan']['employee_id'], $due)));
    foreach ($due as $d): $sum += $d['amount']; ?>
      <tr><td><?= e($names[(int) $d['loan']['employee_id']] ?? '#' . $d['loan']['employee_id']) ?></td><td><a href="loans.php?id=<?= (int) $d['loan']['id'] ?>"><?= e(LOAN_TYPES[$d['loan']['loan_type']]) ?></a></td>
        <td class="num"><?= e(hrx_peso($d['loan']['balance'])) ?></td><td class="num strong"><?= e(hrx_peso($d['amount'])) ?></td><td class="num"><?= e(hrx_peso((float) $d['loan']['balance'] - $d['amount'])) ?></td></tr>
    <?php endforeach; ?></tbody><tfoot><tr><th scope="row" colspan="3">Total</th><td class="num strong"><?= e(hrx_peso($sum)) ?></td><td></td></tr></tfoot></table></div>
  <?php if ($manage): ?><form method="post" action="loans.php" class="form-actions js-confirm" data-confirm="Post <?= count($due) ?> deduction(s) totalling <?= e(hrx_peso($sum)) ?>?">
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="post_payroll"><input type="hidden" name="pay_date" value="<?= e($pay) ?>">
    <button class="btn btn--primary" type="submit" data-no-icon><?= icon('check') ?>Post deductions</button></form><?php endif; ?>
  <?php endif; ?>
  <h2 class="mt-5">Already deducted in <?= e(date('F Y', strtotime($pay))) ?> <span class="count"><?= count($posted) ?></span></h2>
  <?php if (!$posted): ?><p class="empty">None.</p><?php else: ?><ul class="line-list"><?php foreach ($posted as $p): ?><li><strong><?= e($p['last_name'] . ', ' . $p['first_name']) ?></strong> · <?= e(LOAN_TYPES[$p['loan_type']]) ?> <span class="muted small"><?= e(hrx_peso($p['amount'])) ?> on <?= e(fmt_date($p['payment_date'])) ?></span></li><?php endforeach; ?></ul><?php endif; ?>
</section>
<?php else:
    $status = isset(LOAN_STATUS[$_GET['status'] ?? '']) ? $_GET['status'] : '';
    $type = isset(LOAN_TYPES[$_GET['type'] ?? '']) ? $_GET['type'] : '';
    $w = [company_filter('l.company_id')]; $p = [];
    if ($status) { $w[] = 'l.status = ?'; $p[] = $status; }
    if ($type) { $w[] = 'l.loan_type = ?'; $p[] = $type; }
    $rows = db_rows('SELECT l.*, e.first_name, e.last_name, e.employee_no FROM loans l JOIN employees e ON e.id = l.employee_id WHERE ' . implode(' AND ', $w) . ' ORDER BY l.created_at DESC LIMIT 2000', $p);
?>
<section class="panel">
  <div class="panel__head"><h2>Loan database</h2>
    <form method="get" action="loans.php" class="filters"><select class="input" name="status" aria-label="Status" onchange="this.form.submit()"><?= ui_options(array_map(fn ($s) => $s[0], LOAN_STATUS), $status, 'All statuses') ?></select>
      <select class="input" name="type" aria-label="Type" onchange="this.form.submit()"><?= ui_options(LOAN_TYPES, $type, 'All types') ?></select></form></div>
  <?php if (!$rows): ?><p class="empty">No loans.</p><?php else: ?>
  <div class="table-wrap"><table class="data" data-datatable data-order='[[3,"desc"]]' data-page-length="25">
    <thead><tr><th scope="col">Employee</th><th scope="col">Loan type</th><th scope="col" class="num">Principal</th><th scope="col">Date granted</th><th scope="col" class="num">Installments</th><th scope="col" class="num">Monthly deduction</th><th scope="col" class="num">Balance</th><th scope="col">Start – end</th><th scope="col">Status</th></tr></thead>
    <tbody><?php foreach ($rows as $r): ?>
      <tr><td><a class="emp-name" href="loans.php?id=<?= (int) $r['id'] ?>"><?= e($r['last_name'] . ', ' . $r['first_name']) ?></a><span class="emp-no"><?= e($r['employee_no']) ?><?= $r['reference_no'] ? ' · ' . e($r['reference_no']) : '' ?></span></td>
        <td><?= e(LOAN_TYPES[$r['loan_type']] ?? $r['loan_type']) ?></td><td class="num"><?= e(hrx_peso($r['principal'])) ?></td>
        <td data-order="<?= e($r['date_granted']) ?>"><?= e(fmt_date($r['date_granted'])) ?></td><td class="num"><?= (int) $r['installments'] ?></td>
        <td class="num"><?= e(hrx_peso($r['amount_per_deduction'])) ?></td><td class="num strong" data-order="<?= e((string) $r['balance']) ?>"><?= e(hrx_peso($r['balance'])) ?></td>
        <td class="nowrap"><?= e(date('M Y', strtotime($r['start_date']))) ?> – <?= $r['end_date'] ? e(date('M Y', strtotime($r['end_date']))) : '…' ?></td><td><?= hrx_chip(LOAN_STATUS, $r['status']) ?></td></tr>
    <?php endforeach; ?></tbody></table></div><?php endif; ?>
</section>
<?php endif;
layout_end();
