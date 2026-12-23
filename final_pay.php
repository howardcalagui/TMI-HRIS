<?php
/**
 * final_pay.php — Final pay computation for a separation (table final_pay; full breakdown in final_pay.computation).
 *   (no params)          final pays in progress
 *   ?separation=ID       compute / view the statement; manual lines; submit → approve → release; print
 * Approved data it pulls:
 *   Salary      Employee_Compensation rate in force on each date (salary_rate_on: includes approved salary adjustments)
 *   Attendance  daily_time_records from the day after the last released payroll period to the last working day (regular hours,
 *               approved overtime) and approved paid leave days in that period
 *   Leave       remaining credits of convertible leave types (leave ledger)
 *   13th month  basic salary earned this year ÷ 12, less 13th month already paid this year
 *   Loans       balances of active loans · Clearance  accountabilities with an amount · manual lines (other earnings / deductions, tax)
 * Who: finalpay.manage (HR computes) · finalpay.approve (Finance / Management approve and release; never their own computation).
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/offboarding_lib.php';
require_once __DIR__ . '/includes/salary_lib.php';
require_once __DIR__ . '/includes/leave_lib.php';
require_once __DIR__ . '/includes/loans_lib.php';

$user = require_login();
ensure_permissions();
offboarding_schema();
$uid = (int) $user['id'];
$manage = user_can('finalpay.manage');
$approve = user_can('finalpay.approve');

/** Computes the final pay of a separation. Returns ['lines' => [...], 'totals' => [...], 'sources' => [...], 'error' => ?string]. */
function fp_compute(array $sep, array $manual): array
{
    $eid = (int) $sep['employee_id'];
    $lwd = $sep['last_working_day'];
    $rate = salary_rate_on($eid, $lwd);
    if (!$rate) return ['error' => 'The employee has no salary rate on the last working day. Set it on the Compensation tab first.'];
    $daily = (float) $rate['DailyRate'];
    $hourly = (float) $rate['HourlyRate'] ?: round($daily / 8, 2);
    $lines = [];
    $src = ['rate' => ['basic' => (float) $rate['BasicSalary'], 'daily' => $daily, 'hourly' => $hourly, 'effective' => $rate['EffectiveDate']]];

    // Period not yet paid
    $lastPaid = db_value("SELECT MAX(p.period_end) FROM payroll_employees pe JOIN payroll_runs r ON r.id = pe.payroll_run_id JOIN payroll_periods p ON p.id = r.payroll_period_id
                          WHERE pe.employee_id = ? AND r.status IN ('approved','finalized') AND r.run_type = 'regular'", [$eid]);
    $from = $lastPaid ? date('Y-m-d', strtotime("$lastPaid +1 day")) : (date('j', strtotime($lwd)) <= 15 ? date('Y-m-01', strtotime($lwd)) : date('Y-m-16', strtotime($lwd)));
    if ($from > $lwd) $from = $lwd;
    $dtr = db_row('SELECT COUNT(*) days, COALESCE(SUM(worked_minutes), 0) wm, COALESCE(SUM(overtime_minutes), 0) om FROM daily_time_records WHERE employee_id = ? AND work_date BETWEEN ? AND ? AND worked_minutes > 0',
                  [$eid, $from, $lwd]);
    $wHours = round((int) $dtr['wm'] / 60, 2);
    $lines[] = ['group' => 'earning', 'code' => 'unpaid_salary', 'label' => 'Unpaid salary ' . date('M j', strtotime($from)) . '–' . date('M j, Y', strtotime($lwd)) . " ($wHours h in " . (int) $dtr['days'] . ' day(s))', 'amount' => round($wHours * $hourly, 2)];
    $leaveDays = 0.0;
    try {
        $leaveDays = (float) db_value("SELECT COALESCE(SUM(d.days), COUNT(*)) FROM leave_application_days d JOIN leave_applications a ON a.id = d.leave_application_id JOIN leave_types t ON t.id = a.leave_type_id
                                       WHERE a.employee_id = ? AND a.status = 'approved' AND t.is_paid = 1 AND d.leave_date BETWEEN ? AND ?", [$eid, $from, $lwd]);
    } catch (Throwable $e) {
        $leaveDays = (float) db_value("SELECT COUNT(*) FROM leave_application_days d JOIN leave_applications a ON a.id = d.leave_application_id JOIN leave_types t ON t.id = a.leave_type_id
                                       WHERE a.employee_id = ? AND a.status = 'approved' AND t.is_paid = 1 AND d.leave_date BETWEEN ? AND ?", [$eid, $from, $lwd]);
    }
    if ($leaveDays > 0) $lines[] = ['group' => 'earning', 'code' => 'paid_leave', 'label' => 'Approved paid leave in the period (' . rtrim(rtrim(number_format($leaveDays, 2), '0'), '.') . ' day(s))', 'amount' => round($leaveDays * $daily, 2)];
    if ((int) $dtr['om'] > 0) $lines[] = ['group' => 'earning', 'code' => 'overtime', 'label' => 'Approved overtime (' . round((int) $dtr['om'] / 60, 2) . ' h × 125%)', 'amount' => round((int) $dtr['om'] / 60 * $hourly * 1.25, 2)];
    $src['period'] = ['from' => $from, 'to' => $lwd, 'last_paid_period_end' => $lastPaid, 'days' => (int) $dtr['days'], 'hours' => $wHours, 'paid_leave_days' => $leaveDays];

    // Leave conversion: convertible leave types
    $conv = 0.0;
    foreach (db_rows('SELECT * FROM leave_types WHERE company_id = ? AND is_convertible = 1', [(int) $sep['company_id']]) as $t) {
        $b = leave_balance($eid, $t, (int) date('Y', strtotime($lwd)));
        $days = max(0, (float) $b['available']);
        if ($days > 0) { $lines[] = ['group' => 'earning', 'code' => 'leave_conversion', 'label' => 'Unused ' . $t['name'] . ' (' . rtrim(rtrim(number_format($days, 2), '0'), '.') . ' day(s) × daily rate)', 'amount' => round($days * $daily, 2)]; $conv += round($days * $daily, 2); }
    }

    // Pro-rated 13th month (basic salary earned this year ÷ 12)
    $year = (int) date('Y', strtotime($lwd));
    $start = max("$year-01-01", (string) $sep['date_hired']);
    $earned = 0.0;
    for ($m = date('Y-m-01', strtotime($start)); $m <= $lwd; $m = date('Y-m-01', strtotime("$m +1 month"))) {
        $mEnd = date('Y-m-t', strtotime($m));
        $a = max($m, $start); $b = min($mEnd, $lwd);
        if ($a > $b) continue;
        $r = salary_rate_on($eid, $b) ?? $rate;
        $frac = ((strtotime($b) - strtotime($a)) / 86400 + 1) / (int) date('t', strtotime($m));
        $earned += (float) $r['BasicSalary'] * $frac;
    }
    $paid13 = (float) db_value("SELECT COALESCE(SUM(pe.gross_pay), 0) FROM payroll_employees pe JOIN payroll_runs r ON r.id = pe.payroll_run_id JOIN payroll_periods p ON p.id = r.payroll_period_id
                                WHERE pe.employee_id = ? AND r.run_type = '13th_month' AND r.status IN ('approved','finalized') AND YEAR(p.pay_date) = ?", [$eid, $year]);
    $thirteenth = max(0, round($earned / 12 - $paid13, 2));
    $lines[] = ['group' => 'earning', 'code' => '13th_month', 'label' => "Pro-rated 13th month pay (basic earned in $year " . hrx_peso(round($earned, 2)) . ' ÷ 12' . ($paid13 > 0 ? ' less ' . hrx_peso($paid13) . ' already paid' : '') . ')', 'amount' => $thirteenth];
    $src['13th'] = ['basic_earned' => round($earned, 2), 'already_paid' => $paid13, 'from' => $start];

    // Deductions: loans, clearance accountabilities
    foreach (db_rows("SELECT * FROM loans WHERE employee_id = ? AND status = 'active' AND balance > 0", [$eid]) as $l) {
        $lines[] = ['group' => 'deduction', 'code' => 'loan', 'ref' => (int) $l['id'], 'label' => (LOAN_TYPES[$l['loan_type']] ?? 'Loan') . ($l['reference_no'] ? ' ' . $l['reference_no'] : '') . ' — remaining balance', 'amount' => round((float) $l['balance'], 2)];
    }
    foreach (db_rows("SELECT * FROM clearance_items WHERE separation_id = ? AND status = 'with_accountability' AND amount_due > 0 AND (source IS NULL OR source <> 'loan')", [(int) $sep['id']]) as $c) {
        $lines[] = ['group' => 'deduction', 'code' => 'accountability', 'ref' => (int) $c['id'], 'label' => 'Accountability — ' . (CLEAR_DEPTS[$c['department']] ?? '') . ': ' . $c['item'], 'amount' => round((float) $c['amount_due'], 2)];
    }
    foreach ($manual['lines'] ?? [] as $i => $m) $lines[] = ['group' => $m['kind'] === 'deduction' ? 'deduction' : 'earning', 'code' => 'manual', 'idx' => $i, 'label' => $m['label'], 'amount' => round((float) $m['amount'], 2)];
    $tax = round((float) ($manual['tax'] ?? 0), 2);

    $earn = array_sum(array_map(fn ($l) => $l['amount'], array_filter($lines, fn ($l) => $l['group'] === 'earning')));
    $ded = array_sum(array_map(fn ($l) => $l['amount'], array_filter($lines, fn ($l) => $l['group'] === 'deduction')));
    $unpaid = array_sum(array_map(fn ($l) => $l['amount'], array_filter($lines, fn ($l) => in_array($l['code'], ['unpaid_salary', 'paid_leave', 'overtime'], true))));
    return ['lines' => $lines, 'sources' => $src, 'manual' => $manual, 'error' => null,
            'totals' => ['unpaid_salary' => round($unpaid, 2), 'leave_conversion' => round($conv, 2), 'prorated_13th' => $thirteenth, 'tax' => $tax,
                         'earnings' => round($earn, 2), 'deductions' => round($ded, 2), 'net' => round($earn - $ded + $tax, 2)]];
}

function fp_save(int $sepId, array $c, int $uid, ?int $fpId): int
{
    $t = $c['totals'];
    $json = json_encode(['lines' => $c['lines'], 'sources' => $c['sources'], 'manual' => $c['manual'], 'computed_at' => date('Y-m-d H:i:s')]);
    if ($fpId) {
        db_exec("UPDATE final_pay SET unpaid_salary = ?, leave_conversion = ?, prorated_13th = ?, tax_refund_or_due = ?, deductions = ?, net_final_pay = ?, computation = ?, prepared_by = ?, status = 'draft' WHERE id = ?",
                [$t['unpaid_salary'], $t['leave_conversion'], $t['prorated_13th'], $t['tax'], $t['deductions'], $t['net'], $json, $uid, $fpId]);
        return $fpId;
    }
    db_exec("INSERT INTO final_pay (separation_id, unpaid_salary, leave_conversion, prorated_13th, tax_refund_or_due, deductions, net_final_pay, computation, prepared_by, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'draft')",
            [$sepId, $t['unpaid_salary'], $t['leave_conversion'], $t['prorated_13th'], $t['tax'], $t['deductions'], $t['net'], $json, $uid]);
    return (int) db()->insert_id;
}

// ------------------------------------------------------------------ POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect('final_pay.php'); }
    $sid = post_id('separation') ?? 0;
    $sep = sep_find($sid);
    if (!$sep) { flash('bad', 'Separation not found.'); redirect('final_pay.php'); }
    $back = 'final_pay.php?separation=' . $sid;
    $fp = db_row('SELECT * FROM final_pay WHERE separation_id = ?', [$sid]);
    $manual = $fp ? (json_decode((string) $fp['computation'], true)['manual'] ?? []) : [];
    $op = (string) ($_POST['op'] ?? '');
    if ((int) $sep['employee_id'] === my_employee_id()) { flash('bad', 'You cannot work on your own final pay.'); redirect('ess.php'); }
    // Clearance first: the final pay is submitted and released only when every clearance item is resolved
    sep_sync_clearance($sid);
    $clrPending = (int) db_value("SELECT COUNT(*) FROM clearance_items WHERE separation_id = ? AND status = 'pending'", [$sid]);
    $clrTotal = (int) db_value('SELECT COUNT(*) FROM clearance_items WHERE separation_id = ?', [$sid]);
    if (in_array($op, ['submit', 'approve', 'release'], true) && (!$clrTotal || $clrPending)) {
        flash('bad', $clrTotal ? "Clearance is not complete: $clrPending item(s) still pending. The final pay can be computed now but submitted, approved and released only after clearance."
                               : 'Clearance has not started yet. It starts when the separation is approved.');
        redirect($back);
    }

    if (in_array($op, ['compute', 'add_line', 'remove_line', 'tax', 'submit'], true)) {
        if (!$manage) require_permission('finalpay.manage');
        if ($fp && in_array($fp['status'], ['approved', 'released'], true)) { flash('bad', 'Approved final pay can no longer change.'); redirect($back); }
        if ($op === 'add_line') {
            $label = post_str('label', 200);
            [$amt, $e] = hrx_money($_POST['amount'] ?? '', true);
            if ($label === '' || $e || $amt <= 0) { flash('bad', 'Enter a description and an amount.'); redirect($back . '#manual'); }
            $manual['lines'][] = ['label' => $label, 'amount' => $amt, 'kind' => ($_POST['kind'] ?? '') === 'deduction' ? 'deduction' : 'earning'];
        }
        if ($op === 'remove_line') { $i = (int) ($_POST['idx'] ?? -1); unset($manual['lines'][$i]); $manual['lines'] = array_values($manual['lines'] ?? []); }
        if ($op === 'tax') {
            $v = trim(str_replace(',', '', (string) ($_POST['tax'] ?? '0')));
            if (!preg_match('/^-?\d{1,8}(\.\d{1,2})?$/', $v)) { flash('bad', 'Enter the tax refund (positive) or tax due (negative).'); redirect($back . '#manual'); }
            $manual['tax'] = (float) $v;
        }
        $c = fp_compute($sep, $manual);
        if ($c['error']) { flash('bad', $c['error']); redirect($back); }
        $fid = fp_save($sid, $c, $uid, $fp ? (int) $fp['id'] : null);
        if ($op === 'submit') {
            db_exec("UPDATE final_pay SET status = 'for_approval' WHERE id = ?", [$fid]);
            foreach (users_with_permission('finalpay.approve', (int) $sep['company_id']) as $u) if ($u !== $uid) {
                notify_user($u, (int) $sep['company_id'], 'final_pay', 'Final pay for approval: ' . $sep['first_name'] . ' ' . $sep['last_name'], 'Net ' . hrx_peso($c['totals']['net']) . '.', $back, 'fp_sub:' . $fid . ':' . date('YmdHi'));
            }
        }
        if ($sep['status'] === 'clearance' || $sep['status'] === 'accepted') db_exec("UPDATE separations SET status = 'final_pay' WHERE id = ? AND status IN ('clearance','accepted')", [$sid]);
        audit((int) $sep['company_id'], $uid, 'final_pay', $fid, $op, ['net' => $c['totals']['net']]);
        flash('ok', $op === 'submit' ? 'Submitted for approval.' : 'Final pay computed.');
        redirect($back);
    }
    if ($op === 'approve' || $op === 'return') {
        if (!$approve) require_permission('finalpay.approve');
        if (!$fp || $fp['status'] !== 'for_approval') { flash('bad', 'Nothing waits for approval.'); redirect($back); }
        if ((int) $fp['prepared_by'] === $uid && !is_super_admin()) { flash('bad', 'Someone else must approve the final pay you computed.'); redirect($back); }
        if ($op === 'approve') db_exec("UPDATE final_pay SET status = 'approved', approved_by = ?, approved_at = NOW() WHERE id = ?", [$uid, (int) $fp['id']]);
        else db_exec("UPDATE final_pay SET status = 'draft', remarks = ? WHERE id = ?", [post_str('remarks', 500) ?: 'Returned for correction.', (int) $fp['id']]);
        audit((int) $sep['company_id'], $uid, 'final_pay', (int) $fp['id'], $op === 'approve' ? 'approved' : 'returned', []);
        if ($op === 'approve' && $fp['prepared_by']) notify_user((int) $fp['prepared_by'], (int) $sep['company_id'], 'final_pay', 'Final pay approved: ' . $sep['first_name'] . ' ' . $sep['last_name'], 'Ready for release.', $back, 'fp_ok:' . (int) $fp['id']);
        flash('ok', $op === 'approve' ? 'Approved. Release it when paid.' : 'Returned to HR.');
        redirect($back);
    }
    if ($op === 'release') {
        if (!$approve && !$manage) require_permission('finalpay.approve');
        $date = valid_date($_POST['release_date'] ?? '') ?? date('Y-m-d');
        if (!$fp || $fp['status'] !== 'approved') { flash('bad', 'Only approved final pay can be released.'); redirect($back); }
        db()->begin_transaction();
        try {
            $comp = json_decode((string) $fp['computation'], true) ?: [];
            foreach ($comp['lines'] ?? [] as $l) {
                if (($l['code'] ?? '') !== 'loan') continue;
                $loan = db_row('SELECT * FROM loans WHERE id = ? FOR UPDATE', [(int) $l['ref']]);
                if ($loan && $loan['status'] === 'active') loan_record_payment($loan, (float) $l['amount'], $date, 'final_pay', $uid, 'Deducted from final pay');
            }
            db_exec("UPDATE final_pay SET status = 'released', release_date = ?, released_by = ? WHERE id = ?", [$date, $uid, (int) $fp['id']]);
            db()->commit();
        } catch (Throwable $ex) {
            db()->rollback();
            flash('bad', 'Not released: ' . (DEBUG ? $ex->getMessage() : 'try again.'));
            redirect($back);
        }
        sep_check($sid, 'final_payroll', $uid, 'Final pay released ' . date('M j, Y', strtotime($date)));
        audit((int) $sep['company_id'], $uid, 'final_pay', (int) $fp['id'], 'released', ['release_date' => $date, 'net' => $fp['net_final_pay']]);
        if ($u = user_of_employee((int) $sep['employee_id'])) notify_user($u, (int) $sep['company_id'], 'final_pay', 'Your final pay was released', 'Net ' . hrx_peso($fp['net_final_pay']) . ' on ' . date('M j, Y', strtotime($date)) . '.', null, 'fp_rel:' . (int) $fp['id']);
        // Complete the separation when everything else is done
        $chk = sep_checklist($sid);
        if (!array_filter($chk, fn ($c) => !$c['done_at'])) {
            db_exec("UPDATE separations SET status = 'completed', completed_at = NOW() WHERE id = ?", [$sid]);
            db_exec("UPDATE employees SET employment_status = 'separated', separation_date = ? WHERE id = ?", [$sep['last_working_day'], (int) $sep['employee_id']]);
    require_once __DIR__ . '/includes/history_lib.php';
    if (!db_value("SELECT 1 FROM employee_movements WHERE employee_id = ? AND movement_type = 'separated'", [(int) $sep['employee_id']])) {
        job_history_record((int) $sep['company_id'], (int) $sep['employee_id'], 'separated', $sep['last_working_day'], [], ['separation_type' => $sep['separation_type']], (string) ($sep['reason'] ?? 'Separation completed'), (int) current_user()['id']);
    }
            db_exec('UPDATE users SET is_active = 0 WHERE employee_id = ?', [(int) $sep['employee_id']]);
        }
        flash('ok', 'Final pay released. Loan balances were settled.');
        redirect($back);
    }
    redirect($back);
}

// ------------------------------------------------------------------ one statement
if ($sid = get_id('separation')) {
    $sep = sep_find($sid);
    $own = $sep && (int) $sep['employee_id'] === my_employee_id();
    if (!$sep || (!$manage && !$approve && !$own)) { flash('bad', 'Not found.'); redirect(home_page()); }
    $fp = db_row('SELECT f.*, up.name AS prepared_name, ua.name AS approved_name FROM final_pay f LEFT JOIN users up ON up.id = f.prepared_by LEFT JOIN users ua ON ua.id = f.approved_by WHERE f.separation_id = ?', [$sid]);
    if ($own && (!$fp || !in_array($fp['status'], ['approved', 'released'], true))) { flash('bad', 'Your final pay statement is not ready yet.'); redirect('separations.php?id=' . $sid); }
    $comp = $fp ? (json_decode((string) $fp['computation'], true) ?: []) : null;
    $preview = !$fp && $manage ? fp_compute($sep, []) : null;
    $lines = $comp['lines'] ?? ($preview['lines'] ?? []);
    $pending = (int) db_value("SELECT COUNT(*) FROM clearance_items WHERE separation_id = ? AND status = 'pending'", [$sid]);
    $editable = $manage && !$own && (!$fp || in_array($fp['status'], ['draft', 'for_approval'], true));
    layout_start('Final pay · ' . $sep['first_name'] . ' ' . $sep['last_name'], 'final_pay');
    ?>
    <section class="page-head no-print"><div><p class="crumbs"><a href="separations.php?id=<?= $sid ?>">Separation</a> / Final pay</p>
      <h1>Final pay · <?= e($sep['first_name'] . ' ' . $sep['last_name']) ?> <?= $fp ? hrx_chip(FP_STATUS, $fp['status']) : '<span class="chip chip--muted">Not computed</span>' ?></h1>
      <p class="muted"><?= e(SEP_TYPES[$sep['separation_type']] ?? '') ?> · last working day <?= e(fmt_date($sep['last_working_day'], 'F j, Y')) ?><?= $pending ? ' · <span class="neg">' . $pending . ' clearance item(s) still pending</span>' : ' · clearance complete' ?></p></div>
      <div class="page-actions"><button type="button" class="btn btn--ghost" onclick="window.print()" data-no-icon><?= icon('printer') ?>Print statement</button></div></section>
    <?php if ($preview && $preview['error']): ?><div class="note note--warn"><?= icon('alert-triangle') ?><span><?= e($preview['error']) ?></span></div><?php endif; ?>
    <?php if ($fp && $fp['remarks'] && $fp['status'] === 'draft'): ?><div class="note note--warn"><?= icon('info') ?><span><?= e($fp['remarks']) ?></span></div><?php endif; ?>
    <div class="grid gap-5 xl:grid-cols-3">
      <article class="panel memo fp-statement xl:col-span-2">
        <header class="memo__head"><img class="memo__logo" src="<?= e(brand_logo_url((int) $sep['company_id'])) ?>" alt=""><div><strong class="memo__company"><?= e($sep['company_name']) ?></strong><span>Final pay statement</span></div></header>
        <dl class="memo__meta">
          <div><dt>Employee</dt><dd><?= e($sep['first_name'] . ' ' . $sep['last_name']) ?> (<?= e($sep['employee_no']) ?>) · <?= e($sep['position'] ?? '') ?></dd></div>
          <div><dt>Service</dt><dd><?= e(fmt_date($sep['date_hired'], 'M j, Y')) ?> – <?= e(fmt_date($sep['last_working_day'], 'M j, Y')) ?> · <?= e(SEP_TYPES[$sep['separation_type']] ?? '') ?></dd></div>
          <?php $s = $comp['sources'] ?? ($preview['sources'] ?? null); if ($s): ?><div><dt>Rate</dt><dd>Basic <?= e(hrx_peso($s['rate']['basic'])) ?> / month · daily <?= e(hrx_peso($s['rate']['daily'])) ?> · hourly <?= e(hrx_peso($s['rate']['hourly'])) ?> (effective <?= e(fmt_date($s['rate']['effective'])) ?>)</dd></div><?php endif; ?>
        </dl>
        <?php foreach (['earning' => 'Earnings', 'deduction' => 'Deductions'] as $g => $gl): $gl_lines = array_filter($lines, fn ($l) => $l['group'] === $g); ?>
          <h3 class="fp-group"><?= e($gl) ?></h3>
          <table class="memo__table"><tbody>
            <?php foreach ($gl_lines as $l): ?><tr><td><?= e($l['label']) ?><?php if (($l['code'] ?? '') === 'manual' && $editable && $fp): ?> <?= ui_post_button('final_pay.php', ['op' => 'remove_line', 'separation' => $sid, 'idx' => (int) $l['idx']], 'Remove', 'btn btn--ghost btn--sm no-print') ?><?php endif; ?></td><td class="num"><?= e(hrx_peso($l['amount'])) ?></td></tr><?php endforeach; ?>
            <?php if (!$gl_lines): ?><tr><td class="muted">None</td><td></td></tr><?php endif; ?>
          </tbody></table>
        <?php endforeach; ?>
        <?php $t = $fp ? ['tax' => (float) $fp['tax_refund_or_due'], 'net' => (float) $fp['net_final_pay'], 'ded' => (float) $fp['deductions']] : ($preview && !$preview['error'] ? ['tax' => 0, 'net' => $preview['totals']['net'], 'ded' => $preview['totals']['deductions']] : null); ?>
        <?php if ($t): ?>
          <div class="payslip__totals"><div><span>Tax refund (+) / due (−)</span><strong><?= e(hrx_peso($t['tax'])) ?></strong></div><div><span>Total deductions</span><strong><?= e(hrx_peso($t['ded'])) ?></strong></div>
            <div class="is-net"><span>Net final pay</span><strong><?= e(hrx_peso($t['net'])) ?></strong></div></div>
        <?php endif; ?>
        <?php if ($fp): ?><p class="muted small">Prepared by <?= e((string) $fp['prepared_name']) ?><?= $fp['approved_name'] ? ' · approved by ' . e($fp['approved_name']) . ' ' . e(fmt_date($fp['approved_at'], 'M j, Y')) : '' ?><?= $fp['release_date'] ? ' · released ' . e(fmt_date($fp['release_date'], 'M j, Y')) : '' ?></p><?php endif; ?>
        <footer class="memo__sign"><div><span class="memo__line"></span><span>Prepared by (HR / Payroll)</span></div><div><span class="memo__line"></span><span>Received in full and released from all claims — <?= e($sep['first_name'] . ' ' . $sep['last_name']) ?></span></div></footer>
      </article>
      <div class="grid gap-5 content-start no-print">
        <?php if ($editable): ?>
          <section class="panel"><h2>Computation</h2>
            <p class="muted small">Pulls approved attendance, leave, salary (with approved adjustments), loans and clearance accountabilities. Recompute after any change.</p>
            <?= ui_post_button('final_pay.php', ['op' => 'compute', 'separation' => $sid], $fp ? 'Recompute' : 'Compute and save', 'btn btn--primary') ?>
            <?php if ($fp && $fp['status'] === 'draft'): ?><div class="mt-3"><?= ui_post_button('final_pay.php', ['op' => 'submit', 'separation' => $sid], 'Submit for approval', 'btn btn--ghost', $pending ? 'Clearance still has pending items. Submit anyway?' : null) ?></div><?php endif; ?>
          </section>
          <?php if ($fp): ?>
          <section class="panel" id="manual"><h2>Other items</h2>
            <form method="post" action="final_pay.php" class="emp-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="add_line"><input type="hidden" name="separation" value="<?= $sid ?>">
              <label class="field"><span class="field__label">Description</span><input class="input" name="label" maxlength="200" required placeholder="e.g. Unpaid rice allowance; Uniform deposit refund"></label>
              <div class="form-grid"><label class="field"><span class="field__label">Amount (₱)</span><input class="input" name="amount" inputmode="decimal" required></label>
                <label class="field"><span class="field__label">Type</span><select class="input" name="kind"><?= ui_options(['earning' => 'Earning (+)', 'deduction' => 'Deduction (−)'], 'earning') ?></select></label></div>
              <button class="btn btn--ghost btn--sm" type="submit">Add</button></form>
            <form method="post" action="final_pay.php" class="emp-form mt-3"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="tax"><input type="hidden" name="separation" value="<?= $sid ?>">
              <label class="field"><span class="field__label">Tax refund (+) or tax due (−), from the year-end annualization (₱)</span><input class="input" name="tax" inputmode="decimal" value="<?= e((string) $fp['tax_refund_or_due']) ?>"></label>
              <button class="btn btn--ghost btn--sm" type="submit">Save tax</button></form>
          </section>
          <?php endif; ?>
        <?php endif; ?>
        <?php if ($fp && $fp['status'] === 'for_approval' && $approve && !$own): ?>
          <section class="panel"><h2>Approval</h2>
            <?php if ((int) $fp['prepared_by'] === (int) $user['id'] && !is_super_admin()): ?><p class="muted">You computed this final pay, so someone else approves it.</p>
            <?php else: ?><form method="post" action="final_pay.php"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="separation" value="<?= $sid ?>">
              <label class="field"><span class="field__label">Remarks (when returning)</span><input class="input" name="remarks" maxlength="500"></label>
              <div class="sa-decide__btns"><button class="btn btn--primary" type="submit" name="op" value="approve">Approve</button><button class="btn btn--ghost" type="submit" name="op" value="return">Return to HR</button></div></form><?php endif; ?>
          </section>
        <?php endif; ?>
        <?php if ($fp && $fp['status'] === 'approved' && ($approve || $manage) && !$own): ?>
          <section class="panel"><h2>Release</h2>
            <form method="post" action="final_pay.php" class="emp-form js-confirm" data-confirm="Release the final pay? Loan balances will be marked paid from it."><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="release"><input type="hidden" name="separation" value="<?= $sid ?>">
              <label class="field"><span class="field__label">Release date</span><input class="input" type="date" name="release_date" value="<?= date('Y-m-d') ?>"></label>
              <button class="btn btn--primary" type="submit">Mark as released</button></form></section>
        <?php endif; ?>
      </div>
    </div>
    <?php
    layout_end();
    exit;
}

// ------------------------------------------------------------------ list
if (!$manage && !$approve) require_permission('finalpay.manage');
$rows = db_rows("SELECT s.id, s.separation_type, s.last_working_day, s.status AS sep_status, e.first_name, e.last_name, e.employee_no, f.status, f.net_final_pay, f.release_date
                 FROM separations s JOIN employees e ON e.id = s.employee_id LEFT JOIN final_pay f ON f.separation_id = s.id
                 WHERE s.status IN ('clearance','final_pay','completed') AND " . company_filter('s.company_id') . ' ORDER BY FIELD(f.status, \'for_approval\', \'approved\', \'draft\', \'released\'), s.last_working_day DESC');
layout_start('Final pay', 'final_pay');
?>
<section class="page-head"><div><h1>Final pay &amp; clearance</h1><p class="muted">Final pay of separated employees: computed from approved records, approved by Finance / Management, then released.</p></div></section>
<section class="panel"><?php if (!$rows): ?><p class="empty">No separations in clearance or final pay.</p><?php else: ?>
  <div class="table-wrap"><table class="data" data-datatable data-order='[]'>
    <thead><tr><th scope="col">Employee</th><th scope="col">Type</th><th scope="col">Last working day</th><th scope="col" class="num">Net final pay</th><th scope="col">Final pay</th><th scope="col">Separation</th></tr></thead>
    <tbody><?php foreach ($rows as $r): ?>
      <tr><td><a class="emp-name" href="final_pay.php?separation=<?= (int) $r['id'] ?>"><?= e($r['last_name'] . ', ' . $r['first_name']) ?></a><span class="emp-no"><?= e($r['employee_no']) ?></span></td>
        <td><?= e(SEP_TYPES[$r['separation_type']] ?? '') ?></td><td data-order="<?= e($r['last_working_day']) ?>"><?= e(fmt_date($r['last_working_day'])) ?></td>
        <td class="num strong"><?= $r['net_final_pay'] !== null ? e(hrx_peso($r['net_final_pay'])) : '—' ?></td><td><?= $r['status'] ? hrx_chip(FP_STATUS, $r['status']) : '<span class="chip chip--muted">Not computed</span>' ?></td>
        <td><?= hrx_chip(SEP_STATUS, $r['sep_status']) ?></td></tr>
    <?php endforeach; ?></tbody></table></div><?php endif; ?>
</section>
<?php layout_end();
