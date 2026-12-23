<?php
/**
 * payroll_history.php — an employee's own payslips (tables payroll_employees, payroll_runs, payroll_periods, payroll_items).
 *   payroll_history.php          list of pay periods (approved / finalized runs only)
 *   payroll_history.php?id=12    one payslip: earnings, deductions, contributions, tax, net pay; print; acknowledge receipt
 * HR (compensation.manage) can open any employee's payslip with &employee=ID.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/payroll_view.php';
require_once __DIR__ . '/includes/payslip_lib.php';

$user = require_login();
ensure_permissions();
$db = db();
$hr = user_can('compensation.manage');
if (!$hr && !user_can('payroll.approve') && !user_can('payroll.manage')) require_permission('self.payslips');   // own payslips: access level
$eid = (int) ($user['employee_id'] ?? 0);
if ($hr && ($req = get_id('employee'))) {
    $chk = find_employee_basic($req);
    if ($chk) $eid = $req;
}
if (!$eid) { flash('bad', 'Your account is not linked to an employee record.'); redirect(home_page()); }
$emp = att_employee_basic($eid);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect('payroll_history.php'); }
    $pid = post_id('id') ?? 0;
    $slip = payslip_find($pid);
    if ($slip && (int) $slip['employee_id'] === (int) ($user['employee_id'] ?? 0) && !$slip['acknowledged_at']) {
        $stmt = $db->prepare('UPDATE payroll_employees SET acknowledged_at = NOW() WHERE id = ? AND employee_id = ?');
        $stmt->bind_param('ii', $pid, $slip['employee_id']);
        $stmt->execute();
        $stmt->close();
        audit((int) $slip['company_id'], (int) $user['id'], 'payroll_employees', $pid, 'payslip_acknowledged', []);
        flash('ok', 'Thank you. Receipt of your payslip was recorded.');
    }
    redirect('payroll_history.php?id=' . $pid);
}

$money = fn ($v) => '₱' . number_format((float) $v, 2);

// ------------------------------------------------------------------ one payslip
if ($id = get_id('id')) {
    $slip = payslip_find($id);
    $mine = $slip && (int) $slip['employee_id'] === (int) ($user['employee_id'] ?? 0);
    if (!$slip || (!$mine && !($hr && in_array((int) $slip['company_id'], allowed_company_ids(), true)))) { flash('bad', 'Payslip not found.'); redirect('payroll_history.php'); }
    $items = payslip_items($id);
    $snap = json_decode((string) $slip['snapshot'], true) ?: [];
    $groups = ['earning' => 'Earnings', 'deduction' => 'Deductions', 'contribution_ee' => 'Government contributions (employee share)', 'tax' => 'Withholding tax'];
    layout_start('Payslip', 'my_payslips');
    ?>
    <section class="page-head no-print"><div>
      <p class="crumbs"><a href="payroll_history.php<?= $mine ? '' : '?employee=' . (int) $slip['employee_id'] ?>">Payroll history</a> / <?= e(fmt_date($slip['period_start'], 'M j')) ?> – <?= e(fmt_date($slip['period_end'], 'M j, Y')) ?></p>
      <h1>Payslip</h1></div>
      <div class="page-actions"><button type="button" class="btn btn--ghost" onclick="window.print()" data-no-icon><?= icon('printer') ?>Print</button></div>
    </section>
    <div class="pslip-wrap"><?php render_payslip($slip + ['run_status' => 'finalized'], payslip_items($id), 'Personal copy'); ?></div>
    <p class="muted small no-print"><?php if (!empty($snap['bank'])): ?>Credited to <?= e($snap['bank']) ?>. <?php endif; ?><?= $slip['acknowledged_at'] ? 'Received by the employee on ' . e(fmt_date($slip['acknowledged_at'], 'M j, Y g:i A')) . '.' : 'Not yet acknowledged by the employee.' ?></p>
    <?php if ($mine && !$slip['acknowledged_at']): ?>
      <form method="post" action="payroll_history.php" class="form-actions no-print"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="id" value="<?= (int) $slip['id'] ?>">
        <button class="btn btn--primary" type="submit" data-no-icon><?= icon('check') ?>I received this payslip</button></form>
    <?php endif;
    layout_end();
    exit;
}

// ------------------------------------------------------------------ own salary history (subject to the access policy)
require_once __DIR__ . '/includes/ess_lib.php';
if (($_GET['tab'] ?? '') === 'salary') {
    if (!ess_salary_history_allowed() && !$hr) { flash('bad', 'Salary history is not available in self-service. Ask HR.'); redirect('payroll_history.php'); }
    // Only adjustments already in effect; pending ones (deliberations) are never shown to the employee
    $hist = db_rows("SELECT effective_date, current_salary, proposed_salary, percent_increase, reason FROM salary_adjustments WHERE employee_id = ? AND status = 'applied' ORDER BY effective_date DESC", [$eid]);
    $curRate = db_row('SELECT BasicSalary, EffectiveDate FROM Employee_Compensation WHERE EmployeeID = ? AND IsActive = 1 ORDER BY EffectiveDate DESC LIMIT 1', [$eid]);
    $reasons = ['promotion' => 'Promotion', 'regularization' => 'Regularization', 'merit' => 'Merit increase', 'cola' => 'Cost-of-living adjustment', 'position_change' => 'Position change', 'market_adjustment' => 'Market adjustment', 'management_decision' => 'Management decision'];
    layout_start('My salary history', 'my_payslips');
    ?>
    <section class="page-head"><div><h1>Salary history</h1><p class="muted"><?= e($emp['first_name'] . ' ' . $emp['last_name']) ?> · adjustments already in effect</p></div></section>
    <?= ui_subnav(['slips' => ['Payslips', 'payroll_history.php'], 'salary' => ['Salary history', 'payroll_history.php?tab=salary']], 'salary') ?>
    <div class="kpis kpis--cards"><div class="kpi kpi--info"><span class="kpi__label">Current monthly basic salary</span><span class="kpi__value"><?= $curRate ? e($money($curRate['BasicSalary'])) : '—' ?></span></div>
      <div class="kpi"><span class="kpi__label">Since</span><span class="kpi__value"><?= $curRate ? e(fmt_date($curRate['EffectiveDate'])) : '—' ?></span></div></div>
    <section class="panel"><?php if (!$hist): ?><p class="empty">No salary adjustments yet.</p><?php else: ?><div class="table-wrap"><table class="data">
      <thead><tr><th scope="col">Effective date</th><th scope="col" class="num">Previous salary</th><th scope="col" class="num">New salary</th><th scope="col" class="num">Change</th><th scope="col">Reason</th></tr></thead>
      <tbody><?php foreach ($hist as $h): ?><tr><td><?= e(fmt_date($h['effective_date'])) ?></td><td class="num"><?= e($money($h['current_salary'])) ?></td><td class="num strong"><?= e($money($h['proposed_salary'])) ?></td>
        <td class="num"><?= e(rtrim(rtrim(number_format((float) $h['percent_increase'], 2), '0'), '.')) ?>%</td><td><?= e($reasons[$h['reason']] ?? $h['reason']) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
    <?php
    layout_end();
    exit;
}

// ------------------------------------------------------------------ list
$year = (int) ($_GET['year'] ?? date('Y'));
if ($year < 2000 || $year > 2100) $year = (int) date('Y');
$slips = payslips_of($eid, $year);
$years = payslip_years($eid) ?: [(int) date('Y')];
$ytd = ['gross' => 0.0, 'ded' => 0.0, 'net' => 0.0];
foreach ($slips as $s) { $ytd['gross'] += (float) $s['gross_pay']; $ytd['ded'] += (float) $s['total_deductions']; $ytd['net'] += (float) $s['net_pay']; }
layout_start('Payroll history', 'my_payslips');
?>
<section class="page-head"><div>
  <h1>Payroll history</h1>
  <p class="muted"><?= e($emp['first_name'] . ' ' . $emp['last_name']) ?> · <?= e($emp['employee_no']) ?> · approved and released payslips</p></div>
  <form method="get" action="payroll_history.php" class="filters"><?php if ($eid !== (int) ($user['employee_id'] ?? 0)): ?><input type="hidden" name="employee" value="<?= $eid ?>"><?php endif; ?>
    <select class="input" name="year" aria-label="Year" onchange="this.form.submit()"><?= ui_options(array_combine($years, $years), $year) ?></select></form>
</section>
<?= ess_salary_history_allowed() || $hr ? ui_subnav(['slips' => ['Payslips', 'payroll_history.php'], 'salary' => ['Salary history', 'payroll_history.php?tab=salary']], 'slips') : '' ?>
<div class="kpis kpis--cards">
  <div class="kpi"><span class="kpi__label">Payslips <?= $year ?></span><span class="kpi__value"><?= count($slips) ?></span></div>
  <div class="kpi kpi--info"><span class="kpi__label">Gross pay (year to date)</span><span class="kpi__value"><?= e($money($ytd['gross'])) ?></span></div>
  <div class="kpi kpi--warn"><span class="kpi__label">Deductions</span><span class="kpi__value"><?= e($money($ytd['ded'])) ?></span></div>
  <div class="kpi kpi--violet"><span class="kpi__label">Net pay</span><span class="kpi__value"><?= e($money($ytd['net'])) ?></span></div>
</div>
<section class="panel">
  <?php if (!$slips): ?><p class="empty">No released payslips for <?= $year ?> yet. Payslips appear here once HR approves the payroll for a period.</p><?php else: ?>
  <div class="table-wrap"><table class="data" data-datatable data-order='[[0,"desc"]]'>
    <thead><tr><th scope="col">Pay date</th><th scope="col">Period</th><th scope="col">Type</th><th scope="col" class="num">Gross</th><th scope="col" class="num">Deductions</th><th scope="col" class="num">Net pay</th><th scope="col">Received</th><th scope="col"><span class="visually-hidden">Open</span></th></tr></thead>
    <tbody>
    <?php foreach ($slips as $s): ?>
      <tr><td data-order="<?= e($s['pay_date']) ?>"><?= e(fmt_date($s['pay_date'])) ?></td>
        <td class="nowrap"><?= e(fmt_date($s['period_start'], 'M j')) ?> – <?= e(fmt_date($s['period_end'], 'M j')) ?></td>
        <td><?= e(PAY_RUN_TYPES[$s['run_type']] ?? $s['run_type']) ?></td>
        <td class="num"><?= e($money($s['gross_pay'])) ?></td><td class="num"><?= e($money($s['total_deductions'])) ?></td>
        <td class="num strong"><?= e($money($s['net_pay'])) ?></td>
        <td><?= $s['acknowledged_at'] ? '<span class="chip chip--enrolled">' . e(fmt_date($s['acknowledged_at'])) . '</span>' : '<span class="chip chip--consent">Not yet</span>' ?></td>
        <td class="actions"><a class="btn btn--ghost btn--sm" href="payroll_history.php?id=<?= (int) $s['id'] ?>">View payslip</a></td></tr>
    <?php endforeach; ?>
    </tbody></table></div><?php endif; ?>
</section>
<?php layout_end();
