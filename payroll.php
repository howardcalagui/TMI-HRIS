<?php
/**
 * payroll.php — Payroll processing.
 *   (no params)          payroll runs · ?tab=periods pay periods · ?tab=adjustments one-time earnings / deductions
 *   ?run=ID              a run: totals, exceptions, employees; recompute → submit → approve → release (finalize)
 *   ?slip=PE_ID          one employee's computed payslip (HR, before release too)
 *   ?run=ID&export=register   payroll register (CSV) · &export=bank   bank file with account numbers (payroll.manage, audited)
 * Who: payroll.manage (HR / payroll: periods, generate, adjustments, release) · payroll.approve (Finance / Management: approve; never their own run).
 * Computation: includes/payroll_lib.php. Payslips appear to employees (My payslips) after release.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/payroll_lib.php';
require_once __DIR__ . '/includes/payslip_lib.php';
require_once __DIR__ . '/includes/approvals.php';   // company_approver(): designated payroll approver

$user = require_login();
ensure_permissions();
hrx_schema();
$uid = (int) $user['id'];
$manage = user_can('payroll.manage');
$approve = user_can('payroll.approve');
if (!$manage && !$approve) require_permission('payroll.manage');
$cid0 = (int) (allowed_company_ids()[0] ?? 0);

function pr_run(int $id): ?array
{
    return db_row('SELECT r.*, p.frequency, p.period_start, p.period_end, p.cutoff_start, p.cutoff_end, p.pay_date, uc.name AS created_by_name, uf.name AS finalized_by_name
                   FROM payroll_runs r JOIN payroll_periods p ON p.id = r.payroll_period_id LEFT JOIN users uc ON uc.id = r.created_by LEFT JOIN users uf ON uf.id = r.finalized_by
                   WHERE r.id = ? AND ' . company_filter('r.company_id'), [$id]);
}

// ------------------------------------------------------------------ exports
if (($rid = get_id('run')) && in_array($_GET['export'] ?? '', ['register', 'bank'], true)) {
    $run = pr_run($rid);
    if (!$run) { not_found('page'); }
    $bank = $_GET['export'] === 'bank';
    if ($bank && !$manage) require_permission('payroll.manage');
    $rows = db_rows('SELECT pe.*, e.employee_no, e.first_name, e.last_name FROM payroll_employees pe JOIN employees e ON e.id = pe.employee_id WHERE pe.payroll_run_id = ? ORDER BY e.last_name, e.first_name', [$rid]);
    audit((int) $run['company_id'], $uid, 'payroll_runs', $rid, $bank ? 'bank_file_export' : 'register_export', ['rows' => count($rows)]);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="payroll-' . ($bank ? 'bank' : 'register') . '-' . $run['pay_date'] . '.csv"');
    header('Cache-Control: private, no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    if ($bank) {
        fputcsv($out, ['Employee ID', 'Employee', 'Bank', 'Account name', 'Account number', 'Net pay']);
        foreach ($rows as $r) {
            $b = db_row("SELECT bank_name, account_name, account_number FROM employee_bank_accounts WHERE employee_id = ? AND is_payroll = 1 AND status = 'active' LIMIT 1", [(int) $r['employee_id']]);
            fputcsv($out, array_map('csv_safe', [$r['employee_no'], $r['last_name'] . ', ' . $r['first_name'], $b['bank_name'] ?? 'NO ACCOUNT', $b['account_name'] ?? '', $b ? dec_value($b['account_number']) : '', $r['net_pay']]));
        }
    } else {
        $codes = ['BASIC', 'OT', 'ALLOW', 'ABSENT', 'LATE', 'UNDERTIME', 'LWOP', 'SSS_EE', 'PHIC_EE', 'HDMF_EE', 'WTAX', 'LOAN', 'BENEFIT', 'ADJ'];
        fputcsv($out, array_merge(['Employee ID', 'Employee'], $codes, ['Gross', 'Taxable', 'Deductions', 'Net pay', 'SSS ER', 'PhilHealth ER', 'Pag-IBIG ER']));
        foreach ($rows as $r) {
            $sum = [];
            foreach (db_rows('SELECT code, SUM(amount) a FROM payroll_items WHERE payroll_employee_id = ? GROUP BY code', [(int) $r['id']]) as $i) $sum[$i['code']] = $i['a'];
            fputcsv($out, array_map('csv_safe', array_merge([$r['employee_no'], $r['last_name'] . ', ' . $r['first_name']], array_map(fn ($c) => $sum[$c] ?? '0.00', $codes),
                [$r['gross_pay'], $r['taxable_income'], $r['total_deductions'], $r['net_pay'], $sum['SSS_ER'] ?? 0, $sum['PHIC_ER'] ?? 0, $sum['HDMF_ER'] ?? 0])));
        }
    }
    fclose($out);
    exit;
}

// ------------------------------------------------------------------ POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect('payroll.php'); }
    $op = (string) ($_POST['op'] ?? '');

    if ($op === 'settings') {                                   // Payroll → Settings: pay rules and payslip layout
        if (!$manage) require_permission('payroll.manage');
        $scid = (int) ($_POST['company_id'] ?? 0);
        if (!in_array($scid, allowed_company_ids(), true)) { flash('bad', 'Company not found.'); redirect('payroll.php?tab=settings'); }
        [$old, $new] = ps_save($scid, $_POST, $uid);
        $chg = array_filter($new, fn ($v, $k) => ($old[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH);
        if ($chg) audit($scid, $uid, 'payroll_settings', $scid, 'updated', $chg, 'Payroll → Settings', array_intersect_key($old, $chg));
        flash('ok', $chg ? 'Payroll settings saved. They apply to payrolls computed from now on; released payrolls do not change.' : 'No changes.');
        redirect('payroll.php?tab=settings&company=' . $scid);
    }

    if ($op === 'period_save') {
        if (!$manage) require_permission('payroll.manage');
        $freq = in_array($_POST['frequency'] ?? '', ['weekly', 'semi_monthly', 'monthly'], true) ? $_POST['frequency'] : 'semi_monthly';
        $s = valid_date($_POST['period_start'] ?? ''); $e = valid_date($_POST['period_end'] ?? ''); $pay = valid_date($_POST['pay_date'] ?? '');
        if (!$s || !$e || !$pay || $e < $s || (strtotime($e) - strtotime($s)) / 86400 > 31 || $pay < $s) { flash('bad', 'Enter the period start and end (at most 31 days) and a pay date on or after the start.'); redirect('payroll.php?tab=periods'); }
        if (db_value('SELECT 1 FROM payroll_periods WHERE company_id = ? AND frequency = ? AND period_start <= ? AND period_end >= ? LIMIT 1', [$cid0, $freq, $e, $s])) { flash('bad', 'This period overlaps an existing one.'); redirect('payroll.php?tab=periods'); }
        db_exec('INSERT INTO payroll_periods (company_id, frequency, period_start, period_end, cutoff_start, cutoff_end, pay_date) VALUES (?, ?, ?, ?, ?, ?, ?)', [$cid0, $freq, $s, $e, $s, $e, $pay]);
        audit($cid0, $uid, 'payroll_periods', (int) db()->insert_id, 'created', ['start' => $s, 'end' => $e, 'pay_date' => $pay]);
        flash('ok', 'Pay period ' . fmt_date($s) . ' – ' . fmt_date($e) . ' created.');
        redirect('payroll.php?tab=periods');
    }

    // Create a month of pay periods: weekly (chosen start day, pay N days after the cut-off) or 15-day (1–15, 16–end)
    if ($op === 'periods_generate') {
        if (!$manage) require_permission('payroll.manage');
        $freq = ($_POST['frequency'] ?? '') === 'weekly' ? 'weekly' : 'semi_monthly';
        $month = preg_match('/^\d{4}-\d{2}$/', (string) ($_POST['month'] ?? '')) ? $_POST['month'] : date('Y-m');
        $m0 = $month . '-01'; $m1 = date('Y-m-t', strtotime($m0));
        $offset = max(0, min(15, (int) ($_POST['pay_offset'] ?? 0)));
        $list = [];
        if ($freq === 'semi_monthly') {
            $list[] = [$m0, $month . '-15'];
            $list[] = [$month . '-16', $m1];
        } else {
            $wd = max(0, min(6, (int) ($_POST['start_weekday'] ?? 4)));            // 0 Sunday … 6 Saturday (default Thursday)
            $last = db_value("SELECT MAX(period_end) FROM payroll_periods WHERE company_id = ? AND frequency = 'weekly'", [$cid0]);
            $start = ($last && $last >= date('Y-m-d', strtotime("$m0 -7 day")) && $last < $m1) ? date('Y-m-d', strtotime("$last +1 day")) : $m0;
            while ((int) date('w', strtotime($start)) !== $wd) $start = date('Y-m-d', strtotime("$start +1 day"));
            for ($d = $start; $d <= $m1; $d = date('Y-m-d', strtotime("$d +7 day"))) $list[] = [$d, date('Y-m-d', strtotime("$d +6 day"))];
        }
        $made = 0; $kept = 0;
        foreach ($list as [$ps, $pe]) {
            $pay = date('Y-m-d', strtotime("$pe +$offset day"));
            if (db_value('SELECT 1 FROM payroll_periods WHERE company_id = ? AND frequency = ? AND period_start <= ? AND period_end >= ? LIMIT 1', [$cid0, $freq, $pe, $ps])) { $kept++; continue; }
            db_exec('INSERT INTO payroll_periods (company_id, frequency, period_start, period_end, cutoff_start, cutoff_end, pay_date) VALUES (?, ?, ?, ?, ?, ?, ?)', [$cid0, $freq, $ps, $pe, $ps, $pe, $pay]);
            audit($cid0, $uid, 'payroll_periods', (int) db()->insert_id, 'created', ['start' => $ps, 'end' => $pe, 'pay_date' => $pay, 'frequency' => $freq]);
            $made++;
        }
        flash('ok', "$made " . ($freq === 'weekly' ? 'weekly' : '15-day') . " period(s) created for " . date('F Y', strtotime($m0)) . ($kept ? ", $kept already existed" : '') . '.');
        redirect('payroll.php?tab=periods');
    }

    if ($op === 'generate') {
        if (!$manage) require_permission('payroll.manage');
        $pid = post_id('period_id') ?? 0;
        $per = db_row('SELECT * FROM payroll_periods WHERE id = ? AND ' . company_filter('company_id'), [$pid]);
        if (!$per) { flash('bad', 'Choose a pay period.'); redirect('payroll.php'); }
        $run = db_row("SELECT * FROM payroll_runs WHERE payroll_period_id = ? AND run_type = 'regular' AND status <> 'cancelled'", [$pid]);
        if ($run && in_array($run['status'], ['approved', 'finalized'], true)) { flash('bad', 'The payroll of this period is already ' . strtolower(PAY_RUN_STATUS[$run['status']][0]) . '.'); redirect('payroll.php?run=' . (int) $run['id']); }
        if (!$run) { db_exec("INSERT INTO payroll_runs (company_id, payroll_period_id, run_type, status, created_by) VALUES (?, ?, 'regular', 'draft', ?)", [(int) $per['company_id'], $pid, $uid]); $rid = (int) db()->insert_id; }
        else $rid = (int) $run['id'];
        try { $res = payroll_compute($rid, $uid); }
        catch (Throwable $ex) { flash('bad', 'Not computed: ' . (DEBUG ? $ex->getMessage() : 'please try again.')); redirect('payroll.php?run=' . $rid); }
        flash('ok', "Payroll computed for {$res['employees']} employee(s) paid " . strtolower(PAY_FREQUENCIES[$per['frequency']] ?? $per['frequency']) . ($res['skipped'] ? ", {$res['skipped']} not included (no salary rate)" : '') . ($res['other_frequency'] ? ", {$res['other_frequency']} paid in another payroll (weekly / 15-day)" : '') . ". {$res['exceptions']} exception(s) to review.");
        redirect('payroll.php?run=' . $rid);
    }

    if (in_array($op, ['submit', 'approve', 'return', 'finalize', 'cancel', 'resolve'], true)) {
        $rid = post_id('run') ?? 0;
        $run = pr_run($rid);
        if (!$run) { flash('bad', 'Run not found.'); redirect('payroll.php'); }
        $back = 'payroll.php?run=' . $rid;
        if ($op === 'resolve') {
            if (!$manage) require_permission('payroll.manage');
            $x = post_id('exception_id') ?? 0;
            $note = post_str('note', 300);
            if (!$note) { flash('bad', 'Write how it was resolved.'); redirect($back . '#exceptions'); }
            db_exec("UPDATE payroll_exceptions SET resolved_by = ?, resolved_at = NOW(), details = JSON_SET(COALESCE(details, '{}'), '$.resolution', ?) WHERE id = ? AND payroll_run_id = ?", [$uid, $note, $x, $rid]);
            flash('ok', 'Exception resolved.');
            redirect($back . '#exceptions');
        }
        $blocking = (int) db_value("SELECT COUNT(*) FROM payroll_exceptions WHERE payroll_run_id = ? AND severity = 'blocking' AND resolved_at IS NULL", [$rid]);
        if ($op === 'submit') {
            if (!$manage) require_permission('payroll.manage');
            if ($run['status'] !== 'computed') { flash('bad', 'Compute the payroll first.'); redirect($back); }
            if ($blocking) { flash('bad', "Resolve the $blocking blocking exception(s) first (e.g. negative net pay)."); redirect($back . '#exceptions'); }
            db_exec("UPDATE payroll_runs SET status = 'for_review' WHERE id = ?", [$rid]);
            $locked = pay_lock_attendance($rid);   // attendance of the cut-off is locked while the payroll is reviewed and after release
            audit((int) $run['company_id'], $uid, 'payroll_runs', $rid, 'attendance_locked', ['days' => $locked]);
            foreach (db_rows("SELECT DISTINCT u.id FROM users u JOIN user_roles ur ON ur.user_id = u.id JOIN role_permissions rp ON rp.role_id = ur.role_id JOIN permissions p ON p.id = rp.permission_id WHERE u.is_active = 1 AND p.name = 'payroll.approve' AND u.id <> ?", [$uid]) as $a)
                notify_user((int) $a['id'], (int) $run['company_id'], 'payroll', 'Payroll for approval: pay date ' . date('M j, Y', strtotime($run['pay_date'])), 'Net ' . hrx_peso($run['total_net']) . '.', $back, 'pr_sub:' . $rid . ':' . date('YmdHi'));
            flash('ok', 'Submitted for approval.');
        } elseif ($op === 'approve' || $op === 'return') {
            if (!$approve) require_permission('payroll.approve');
            if ($run['status'] !== 'for_review') { flash('bad', 'Nothing waits for approval.'); redirect($back); }
            if ((int) $run['created_by'] === $uid && !is_super_admin()) { flash('bad', 'Someone else must approve a payroll you generated.'); redirect($back); }
            $payApprover = company_approver((int) $run['company_id'], 'payroll');   // Organization → Approvers
            if ($payApprover && $payApprover !== $uid && !is_super_admin()) {
                flash('bad', 'Only the designated payroll approver (' . db_value('SELECT name FROM users WHERE id = ?', [$payApprover]) . ') can approve or return this payroll.'); redirect($back);
            }
            if ($op === 'approve' && $blocking) { flash('bad', 'Blocking exceptions are still open.'); redirect($back); }
            db_exec('UPDATE payroll_runs SET status = ? WHERE id = ?', [$op === 'approve' ? 'approved' : 'computed', $rid]);
            if ($op === 'return') pay_unlock_attendance($rid);   // back to HR for corrections: attendance can be corrected again
            if ($run['created_by']) notify_user((int) $run['created_by'], (int) $run['company_id'], 'payroll', 'Payroll ' . ($op === 'approve' ? 'approved' : 'returned') . ': pay date ' . date('M j, Y', strtotime($run['pay_date'])), post_str('remarks', 300) ?: '', $back, 'pr_dec:' . $rid . ':' . $op);
            flash('ok', $op === 'approve' ? 'Approved. HR releases it on the pay date.' : 'Returned for correction.');
        } elseif ($op === 'finalize') {
            if (!$manage) require_permission('payroll.manage');
            try { payroll_finalize($rid, $uid); flash('ok', 'Payroll released. Employees can see their payslips; loan installments were posted.'); }
            catch (Throwable $ex) { flash('bad', $ex->getMessage()); }
        } else {
            if (!$manage) require_permission('payroll.manage');
            if (in_array($run['status'], ['approved', 'finalized'], true)) { flash('bad', 'An approved or released payroll cannot be cancelled.'); redirect($back); }
            db_exec("UPDATE payroll_runs SET status = 'cancelled' WHERE id = ?", [$rid]);
            pay_unlock_attendance($rid);
            flash('ok', 'Run cancelled.');
        }
        audit((int) $run['company_id'], $uid, 'payroll_runs', $rid, $op, []);
        redirect($back);
    }

    if ($op === 'adj_save' || $op === 'adj_decide') {
        if ($op === 'adj_save') {
            if (!$manage) require_permission('payroll.manage');
            $emp = post_id('employee_id') ? hrx_employee(post_id('employee_id')) : null;
            [$amt, $e] = hrx_money($_POST['amount'] ?? '', true);
            $type = ($_POST['adjustment_type'] ?? '') === 'deduction' ? 'deduction' : 'earning';
            $reason = trim(limit_text((string) ($_POST['reason'] ?? ''), 1000));
            $pid = post_id('period_id');
            if ($pid && !db_value('SELECT 1 FROM payroll_periods WHERE id = ? AND ' . company_filter('company_id'), [$pid])) $pid = null;
            if (!$emp || $e || !$amt || $reason === '') { flash('bad', 'Choose the employee and enter the amount and the reason.'); redirect('payroll.php?tab=adjustments'); }
            db_exec("INSERT INTO payroll_adjustments (company_id, employee_id, payroll_period_id, adjustment_type, code, amount, is_taxable, reason, status, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?)",
                    [(int) $emp['company_id'], (int) $emp['id'], $pid, $type, $type === 'earning' ? 'ADJ_EARN' : 'ADJ_DED', $amt, isset($_POST['is_taxable']) ? 1 : 0, $reason, $uid]);
            audit((int) $emp['company_id'], $uid, 'payroll_adjustments', (int) db()->insert_id, 'created', ['amount' => $amt, 'type' => $type]);
            flash('ok', 'Adjustment filed. It is included once approved.');
        } else {
            if (!$approve) require_permission('payroll.approve');
            $a = db_row('SELECT * FROM payroll_adjustments WHERE id = ? AND ' . company_filter('company_id'), [post_id('id') ?? 0]);
            if (!$a || $a['status'] !== 'pending') { flash('bad', 'Nothing to decide.'); redirect('payroll.php?tab=adjustments'); }
            if ((int) $a['created_by'] === $uid && !is_super_admin()) { flash('bad', 'Someone else must approve an adjustment you filed.'); redirect('payroll.php?tab=adjustments'); }
            $to = ($_POST['decision'] ?? '') === 'approved' ? 'approved' : 'rejected';
            db_exec('UPDATE payroll_adjustments SET status = ? WHERE id = ?', [$to, (int) $a['id']]);
            audit((int) $a['company_id'], $uid, 'payroll_adjustments', (int) $a['id'], $to, []);
            flash('ok', 'Adjustment ' . $to . '.');
        }
        redirect('payroll.php?tab=adjustments');
    }
    redirect('payroll.php');
}

// ------------------------------------------------------------------ all payslips of a run (print, 2 per row)
if ($rid = get_id('slips')) {
    $run = db_row('SELECT r.*, c.name AS company_name, p.period_start, p.period_end, p.pay_date, p.frequency FROM payroll_runs r JOIN payroll_periods p ON p.id = r.payroll_period_id
                   JOIN companies c ON c.id = r.company_id WHERE r.id = ? AND ' . company_filter('r.company_id'), [$rid]);
    if (!$run) { flash('bad', 'Payroll not found.'); redirect('payroll.php'); }
    $copy = in_array($_GET['copy'] ?? '', ['personal', 'company', 'both', 'sheets'], true) ? $_GET['copy'] : 'sheets';
    $ps = ps_get((int) $run['company_id']);
    $pes = db_rows('SELECT pe.*, e.last_name, e.first_name FROM payroll_employees pe JOIN employees e ON e.id = pe.employee_id WHERE pe.payroll_run_id = ? ORDER BY e.last_name, e.first_name', [$rid]);
    $all = [];
    foreach (db_rows('SELECT pi.* FROM payroll_items pi JOIN payroll_employees pe ON pe.id = pi.payroll_employee_id WHERE pe.payroll_run_id = ? ORDER BY pi.id', [$rid]) as $it) $all[(int) $it['payroll_employee_id']][] = $it;
    audit((int) $run['company_id'], $uid, 'payroll_runs', $rid, 'payslips_printed', ['copy' => $copy, 'count' => count($pes)]);
    layout_start('Payslips · ' . fmt_date($run['pay_date']), 'payroll', [], 'is-print');
    [$pl, $pw] = PS_PAPER_SIZE[$ps['slip_paper']];
    $pageSize = $copy !== 'sheets' ? "$pl $pw; margin: 8mm" : ($ps['slip_layout'] === '1up' ? "$pw $pl; margin: 0" : "$pl $pw; margin: 0");
    ?>
    <style>@page { size: <?= e($pageSize) ?>; }</style>
    <section class="page-head no-print"><div><p class="crumbs"><a href="payroll.php?run=<?= $rid ?>">Payroll <?= e(fmt_date($run['pay_date'])) ?></a> / Payslips</p>
      <h1>Payslips <?= hrx_chip(PAY_RUN_STATUS, $run['status']) ?></h1><p class="muted"><?= count($pes) ?> employee(s) · <?= e(fmt_date($run['period_start'], 'M j')) ?> – <?= e(fmt_date($run['period_end'], 'M j, Y')) ?><?= $run['status'] !== 'finalized' ? ' · marked DRAFT until the payroll is released' : '' ?></p></div>
      <div class="page-actions"><form method="get" action="payroll.php" class="filters"><input type="hidden" name="slips" value="<?= $rid ?>">
        <select class="input" name="copy" aria-label="Copies" onchange="this.form.submit()"><?= ui_options(['sheets' => ($ps['slip_layout'] === '1up' ? '1 employee' : '2 employees') . ' per ' . $ps['slip_paper'] . ' sheet — personal and company copy', 'personal' => 'Personal copies only', 'company' => 'Company copies only'], $copy) ?></select></form>
        <?php if ($manage): ?><a class="btn btn--ghost" href="payroll.php?tab=settings#payslip"><?= icon('settings') ?>Payslip settings</a><?php endif; ?>
        <button type="button" class="btn btn--primary" onclick="window.print()" data-no-icon><?= icon('printer') ?>Print</button></div></section>
    <p class="muted no-print pslip-hint"><?= e($ps['slip_paper']) ?> paper, landscape<?= $ps['slip_layout'] === '1up' ? ' (portrait for 1 per sheet)' : '' ?>. In the print window choose this paper size, margins "Default" or "None", scale 100%, and switch on "Background graphics". Cut along the dashed lines.</p>
    <?php $rowsOut = [];
      foreach ($pes as $pe) $rowsOut[] = [$pe + ['run_status' => $run['status'], 'company_id' => $run['company_id'], 'company_name' => $run['company_name'], 'period_start' => $run['period_start'], 'period_end' => $run['period_end'], 'pay_date' => $run['pay_date']], $all[(int) $pe['id']] ?? []];
      if ($copy === 'sheets') {
          render_payslip_sheets($rowsOut, $ps);
      } else {
          echo '<div class="pslip-grid">';
          foreach ($rowsOut as [$row, $items]) render_payslip($row, $items, $copy === 'company' ? 'Company copy' : 'Personal copy', $ps);
          echo '</div>';
      } ?>
    <?php
    layout_end();
    exit;
}

// ------------------------------------------------------------------ one payslip (HR)
if ($pe = get_id('slip')) {
    $s = db_row('SELECT pe.*, r.id AS run_id, r.status AS run_status, r.company_id, c.name AS company_name, p.period_start, p.period_end, p.pay_date, e.first_name, e.last_name, e.employee_no FROM payroll_employees pe
                 JOIN payroll_runs r ON r.id = pe.payroll_run_id JOIN payroll_periods p ON p.id = r.payroll_period_id JOIN companies c ON c.id = r.company_id JOIN employees e ON e.id = pe.employee_id WHERE pe.id = ? AND ' . company_filter('r.company_id'), [$pe]);
    if (!$s) { flash('bad', 'Payslip not found.'); redirect('payroll.php'); }
    $items = db_rows('SELECT * FROM payroll_items WHERE payroll_employee_id = ? ORDER BY FIELD(item_type, \'earning\', \'deduction\', \'contribution_ee\', \'tax\', \'contribution_er\', \'info\'), id', [$pe]);
    $snap = json_decode((string) $s['snapshot'], true) ?: [];
    layout_start('Payslip · ' . $s['first_name'] . ' ' . $s['last_name'], 'payroll');
    ?>
    <section class="page-head"><div><p class="crumbs"><a href="payroll.php?run=<?= (int) $s['run_id'] ?>">Payroll <?= e(fmt_date($s['pay_date'])) ?></a> / <?= e($s['last_name'] . ', ' . $s['first_name']) ?></p>
      <h1><?= e($s['first_name'] . ' ' . $s['last_name']) ?> <?= hrx_chip(PAY_RUN_STATUS, $s['run_status']) ?></h1>
      <p class="muted"><?= e($s['employee_no']) ?> · <?= e(fmt_date($s['period_start'], 'M j')) ?> – <?= e(fmt_date($s['period_end'], 'M j, Y')) ?> · monthly <?= e(hrx_peso($snap['rate']['monthly'] ?? 0)) ?> · daily <?= e(hrx_peso($snap['rate']['daily'] ?? 0)) ?></p></div>
      <div class="page-actions"><button type="button" class="btn btn--ghost" onclick="window.print()" data-no-icon><?= icon('printer') ?>Print</button></div></section>
    <div class="pslip-wrap"><?php render_payslip($s, $items, 'Personal copy'); ?></div>
    <details class="jd-archive no-print"><summary>Computation details (quantities, rates, employer shares)</summary>
    <article class="panel memo payslip">
      <div class="payslip__grid"><?php foreach (['earning' => 'Earnings', 'deduction' => 'Deductions', 'contribution_ee' => 'Contributions (employee)', 'tax' => 'Tax', 'contribution_er' => 'Employer share (not deducted)'] as $t => $l):
        $rows = array_filter($items, fn ($i) => $i['item_type'] === $t); if (!$rows) continue; ?>
        <section><h3><?= e($l) ?></h3><table class="memo__table"><tbody><?php foreach ($rows as $i): ?><tr><td><?= e($i['description'] ?: $i['code']) ?><?php if ($i['quantity'] !== null && (float) $i['quantity'] != 0): ?><span class="emp-no"><?= e(rtrim(rtrim(number_format((float) $i['quantity'], 2), '0'), '.')) ?><?= in_array($i['code'], ['LATE', 'UNDERTIME'], true) ? ' min' : ($i['code'] === 'OT' ? ' h' : ' day(s)') ?></span><?php endif; ?></td><td class="num"><?= e(hrx_peso($i['amount'])) ?></td></tr><?php endforeach; ?></tbody></table></section>
      <?php endforeach; ?></div>
      <div class="payslip__totals"><div><span>Gross pay</span><strong><?= e(hrx_peso($s['gross_pay'])) ?></strong></div><div><span>Total deductions</span><strong><?= e(hrx_peso($s['total_deductions'])) ?></strong></div><div class="is-net"><span>Net pay</span><strong><?= e(hrx_peso($s['net_pay'])) ?></strong></div></div>
      <p class="muted small">Taxable income <?= e(hrx_peso($s['taxable_income'])) ?> · attendance: <?= (int) ($snap['attendance']['days_present'] ?? 0) ?> day(s) present, <?= (int) ($snap['attendance']['absent_days'] ?? 0) ?> absent, <?= (int) ($snap['attendance']['late_min'] ?? 0) ?> min late, <?= (int) ($snap['attendance']['undertime_min'] ?? 0) ?> min undertime<?= !empty($snap['bank']) ? ' · credited to ' . e($snap['bank']) : '' ?></p>
    </article>
    </details>
    <?php
    layout_end();
    exit;
}

// ------------------------------------------------------------------ one run
if ($rid = get_id('run')) {
    $run = pr_run($rid);
    if (!$run) { flash('bad', 'Run not found.'); redirect('payroll.php'); }
    $rows = db_rows('SELECT pe.*, e.employee_no, e.first_name, e.last_name, (SELECT COALESCE(SUM(amount),0) FROM payroll_items i WHERE i.payroll_employee_id = pe.id AND i.code = \'OT\') AS ot,
                            (SELECT COALESCE(SUM(amount),0) FROM payroll_items i WHERE i.payroll_employee_id = pe.id AND i.item_type = \'contribution_ee\') AS contrib,
                            (SELECT COALESCE(SUM(amount),0) FROM payroll_items i WHERE i.payroll_employee_id = pe.id AND i.code = \'WTAX\') AS wtax,
                            (SELECT COALESCE(SUM(amount),0) FROM payroll_items i WHERE i.payroll_employee_id = pe.id AND i.code = \'LOAN\') AS loans
                     FROM payroll_employees pe JOIN employees e ON e.id = pe.employee_id WHERE pe.payroll_run_id = ? ORDER BY e.last_name, e.first_name', [$rid]);
    $exc = db_rows('SELECT x.*, e.first_name, e.last_name, u.name AS resolved_by_name FROM payroll_exceptions x LEFT JOIN employees e ON e.id = x.employee_id LEFT JOIN users u ON u.id = x.resolved_by WHERE x.payroll_run_id = ? ORDER BY x.resolved_at IS NULL DESC, FIELD(x.severity, \'blocking\', \'warning\', \'info\'), e.last_name', [$rid]);
    $open = array_filter($exc, fn ($x) => !$x['resolved_at']);
    $editable = in_array($run['status'], ['draft', 'computed'], true);
    layout_start('Payroll ' . fmt_date($run['pay_date']), 'payroll');
    ?>
    <section class="page-head"><div><p class="crumbs"><a href="payroll.php">Payroll</a> / Pay date <?= e(fmt_date($run['pay_date'])) ?></p>
      <h1>Payroll <?= e(fmt_date($run['period_start'], 'M j')) ?> – <?= e(fmt_date($run['period_end'], 'M j, Y')) ?> <?= hrx_chip(PAY_RUN_STATUS, $run['status']) ?></h1>
      <p class="muted"><?= e(ucwords(str_replace('_', ' ', $run['frequency']))) ?> · pay date <?= e(fmt_date($run['pay_date'], 'F j, Y')) ?> · generated by <?= e((string) $run['created_by_name']) ?><?= $run['computed_at'] ? ' · computed ' . e(fmt_date($run['computed_at'], 'M j, g:i A')) : '' ?></p></div>
      <div class="page-actions"><?php if ($rows): ?><a class="btn btn--ghost" href="payroll.php?run=<?= $rid ?>&amp;export=register" data-no-icon><?= icon('download') ?>Register (CSV)</a>
        <?php if ($manage): ?><a class="btn btn--ghost" href="payroll.php?run=<?= $rid ?>&amp;export=bank" data-no-icon><?= icon('landmark') ?>Bank file</a><?php endif; ?><?php endif; ?></div></section>
    <div class="kpis kpis--cards"><div class="kpi"><span class="kpi__label">Employees</span><span class="kpi__value"><?= count($rows) ?></span></div>
      <div class="kpi kpi--info"><span class="kpi__label">Gross</span><span class="kpi__value"><?= e(hrx_peso($run['total_gross'])) ?></span></div>
      <div class="kpi kpi--warn"><span class="kpi__label">Deductions</span><span class="kpi__value"><?= e(hrx_peso($run['total_deductions'])) ?></span></div>
      <div class="kpi kpi--violet"><span class="kpi__label">Net pay</span><span class="kpi__value"><?= e(hrx_peso($run['total_net'])) ?></span></div>
      <a class="kpi kpi--bad" href="#exceptions"><span class="kpi__label">Open exceptions</span><span class="kpi__value"><?= count($open) ?></span></a></div>
    <section class="panel pr-actions"><h2>Workflow</h2>
      <ol class="er-steps"><?php foreach (['computed' => 'Computed', 'for_review' => 'For approval', 'approved' => 'Approved', 'finalized' => 'Released'] as $k => $l): $ord = ['draft' => 0, 'computed' => 1, 'for_review' => 2, 'approved' => 3, 'finalized' => 4]; ?>
        <li class="<?= ($ord[$run['status']] ?? 0) > $ord[$k] ? 'is-done' : (($ord[$run['status']] ?? 0) === $ord[$k] ? 'is-current' : '') ?>"><?= e($l) ?></li><?php endforeach; ?></ol>
      <div class="sa-decide__btns">
        <?php if ($manage && in_array($run['status'], ['draft', 'computed', 'for_review'], true)): ?><form method="post" action="payroll.php"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="generate"><input type="hidden" name="period_id" value="<?= (int) $run['payroll_period_id'] ?>"><button class="btn btn--ghost" type="submit" data-no-icon><?= icon('refresh') ?>Recompute</button></form><?php endif; ?>
        <?php if ($manage && $run['status'] === 'computed'): ?><?= ui_post_button('payroll.php', ['op' => 'submit', 'run' => $rid], 'Submit for approval', 'btn btn--primary') ?><?php endif; ?>
        <?php if ($approve && $run['status'] === 'for_review' && ((int) $run['created_by'] !== $uid || is_super_admin())): ?>
          <?= ui_post_button('payroll.php', ['op' => 'approve', 'run' => $rid], 'Approve payroll', 'btn btn--primary', 'Approve net pay of ' . hrx_peso($run['total_net']) . '?') ?><?= ui_post_button('payroll.php', ['op' => 'return', 'run' => $rid], 'Return', 'btn btn--ghost') ?><?php endif; ?>
        <a class="btn btn--ghost" href="payroll.php?slips=<?= $rid ?>" data-no-icon><?= icon('printer') ?>Print payslips</a>
        <?php if ($manage && $run['status'] === 'approved'): ?><?= ui_post_button('payroll.php', ['op' => 'finalize', 'run' => $rid], 'Release payroll', 'btn btn--primary', 'Release the payroll? Payslips become visible and loan installments are posted.') ?><?php endif; ?>
        <?php if ($manage && in_array($run['status'], ['draft', 'computed', 'for_review'], true)): ?><?= ui_post_button('payroll.php', ['op' => 'cancel', 'run' => $rid], 'Cancel run', 'btn btn--ghost', 'Cancel this payroll run?') ?><?php endif; ?>
      </div></section>
    <section class="panel" id="exceptions"><h2>Payroll exceptions <span class="count"><?= count($open) ?></span></h2>
      <?php if (!$exc): ?><p class="empty">None.</p><?php else: ?><ul class="line-list"><?php foreach ($exc as $x): $d = json_decode((string) $x['details'], true) ?: []; ?>
        <li class="<?= $x['resolved_at'] ? 'is-muted' : '' ?>"><span class="chip chip--<?= $x['severity'] === 'blocking' ? 'deleted' : ($x['severity'] === 'warning' ? 'consent' : 'muted') ?> chip--xs"><?= e(ucfirst($x['severity'])) ?></span>
          <strong><?= e(PAY_EXCEPTIONS[$x['exception_code']] ?? $x['exception_code']) ?></strong> · <?= e(trim(($x['last_name'] ?? '') . ', ' . ($x['first_name'] ?? ''), ', ')) ?>
          <span class="muted small"><?= e(implode(' · ', array_map(fn ($k, $v) => $k === 'resolution' ? '' : (is_array($v) ? implode(', ', $v) : (string) $v), array_keys($d), $d))) ?><?= $x['resolved_at'] ? ' · resolved by ' . e((string) $x['resolved_by_name']) . ': ' . e((string) ($d['resolution'] ?? '')) : '' ?></span>
          <?php if (!$x['resolved_at'] && $manage && $editable): ?><details class="jd-archive"><summary>Resolve</summary><form method="post" action="payroll.php"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="resolve"><input type="hidden" name="run" value="<?= $rid ?>"><input type="hidden" name="exception_id" value="<?= (int) $x['id'] ?>">
            <input class="input" name="note" maxlength="300" required placeholder="How it was resolved"><button class="btn btn--ghost btn--sm mt-3" type="submit">Mark resolved</button></form></details><?php endif; ?></li>
      <?php endforeach; ?></ul><?php endif; ?></section>
    <section class="panel"><h2>Employees</h2><?php if (!$rows): ?><p class="empty">Not computed yet.</p><?php else: ?><div class="table-wrap"><table class="data data--log" data-datatable data-page-length="50">
      <thead><tr><th scope="col">Employee</th><th scope="col" class="num">Basic</th><th scope="col" class="num">Overtime</th><th scope="col" class="num">Gross</th><th scope="col" class="num">Contributions</th><th scope="col" class="num">Tax</th><th scope="col" class="num">Loans</th><th scope="col" class="num">Deductions</th><th scope="col" class="num">Net pay</th></tr></thead><tbody>
      <?php foreach ($rows as $r): ?><tr><td><a class="emp-name" href="payroll.php?slip=<?= (int) $r['id'] ?>"><?= e($r['last_name'] . ', ' . $r['first_name']) ?></a><span class="emp-no"><?= e($r['employee_no']) ?></span></td>
        <td class="num"><?= e(hrx_peso($r['basic_pay'])) ?></td><td class="num"><?= e(hrx_peso($r['ot'])) ?></td><td class="num"><?= e(hrx_peso($r['gross_pay'])) ?></td><td class="num"><?= e(hrx_peso($r['contrib'])) ?></td>
        <td class="num"><?= e(hrx_peso($r['wtax'])) ?></td><td class="num"><?= e(hrx_peso($r['loans'])) ?></td><td class="num"><?= e(hrx_peso($r['total_deductions'])) ?></td><td class="num strong <?= (float) $r['net_pay'] < 0 ? 'neg' : '' ?>"><?= e(hrx_peso($r['net_pay'])) ?></td></tr><?php endforeach; ?>
      </tbody></table></div><?php endif; ?></section>
    <?php
    layout_end();
    exit;
}

// ------------------------------------------------------------------ tabs
$tab = in_array($_GET['tab'] ?? '', ['periods', 'adjustments', 'settings'], true) ? $_GET['tab'] : 'runs';
$periods = db_rows('SELECT p.*, (SELECT r.id FROM payroll_runs r WHERE r.payroll_period_id = p.id AND r.status <> \'cancelled\' ORDER BY r.id DESC LIMIT 1) AS run_id,
                           (SELECT r.status FROM payroll_runs r WHERE r.payroll_period_id = p.id AND r.status <> \'cancelled\' ORDER BY r.id DESC LIMIT 1) AS run_status
                    FROM payroll_periods p WHERE ' . company_filter('p.company_id') . ' ORDER BY p.period_start DESC LIMIT 48');
// Suggested next semi-monthly period
$last = $periods[0]['period_end'] ?? null;
$ns = $last ? date('Y-m-d', strtotime("$last +1 day")) : (date('j') <= 15 ? date('Y-m-01') : date('Y-m-16'));
$ne = (int) date('j', strtotime($ns)) === 1 ? date('Y-m-15', strtotime($ns)) : date('Y-m-t', strtotime($ns));
layout_start('Payroll', $tab === 'adjustments' ? 'payroll_adj' : 'payroll');
?>
<section class="page-head"><div><h1>Payroll</h1><p class="muted">Generate the payroll from approved attendance, overtime, leave, salary rates, allowances, contributions, tax, loans and adjustments.</p></div></section>
<?= ui_subnav(['runs' => ['Payroll runs', 'payroll.php'], 'periods' => ['Pay periods', 'payroll.php?tab=periods'], 'adjustments' => ['Adjustments', 'payroll.php?tab=adjustments'], 'settings' => ['Settings', 'payroll.php?tab=settings']], $tab) ?>
<?php if ($tab === 'settings'): require __DIR__ . '/includes/payroll_settings_tab.php'; ?>
<?php elseif ($tab === 'periods'): ?>
<div class="grid gap-5 xl:grid-cols-3">
  <?php if ($manage): ?><form method="post" action="payroll.php" class="panel emp-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="period_save">
    <h2>New pay period</h2>
    <label class="field"><span class="field__label">Frequency</span><select class="input" name="frequency"><?= ui_options(['weekly' => 'Weekly', 'semi_monthly' => 'Semi-monthly (15-day)', 'monthly' => 'Monthly'], 'semi_monthly') ?></select></label>
    <div class="form-grid"><label class="field"><span class="field__label">Start</span><input class="input" type="date" name="period_start" value="<?= e($ns) ?>" required></label>
      <label class="field"><span class="field__label">End</span><input class="input" type="date" name="period_end" value="<?= e($ne) ?>" required></label></div>
    <label class="field"><span class="field__label">Pay date</span><input class="input" type="date" name="pay_date" value="<?= e($ne) ?>" required></label>
    <button class="btn btn--primary btn--sm" type="submit">Create period</button></form>
  <form method="post" action="payroll.php" class="panel emp-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="periods_generate">
    <h2>Create a month of periods</h2>
    <div class="form-grid"><label class="field"><span class="field__label">Month</span><input class="input" type="month" name="month" value="<?= e(date('Y-m')) ?>" required></label>
      <label class="field"><span class="field__label">Frequency</span><select class="input" name="frequency" id="genFreq"><?= ui_options(['weekly' => 'Weekly', 'semi_monthly' => 'Semi-monthly (1–15, 16–end)'], 'weekly') ?></select></label>
      <label class="field" id="genWd"><span class="field__label">Weekly period starts on</span><select class="input" name="start_weekday"><?= ui_options(['1' => 'Monday', '2' => 'Tuesday', '3' => 'Wednesday', '4' => 'Thursday', '5' => 'Friday', '6' => 'Saturday', '0' => 'Sunday'], '4') ?></select></label>
      <label class="field"><span class="field__label">Pay date: days after the cut-off</span><input class="input" type="number" name="pay_offset" min="0" max="15" value="3"></label></div>
    <p class="muted small">Weekly: 7-day periods (e.g. Thu–Wed, paid the Saturday after). Semi-monthly: 1–15 and 16–end of month. Existing periods are kept.</p>
    <button class="btn btn--primary btn--sm" type="submit">Create periods</button></form>
  <script>(() => { const f = document.getElementById("genFreq"), w = document.getElementById("genWd"); const o = f.form.elements.pay_offset; const t = () => { w.hidden = f.value !== "weekly"; }; f.addEventListener("change", () => { t(); o.value = f.value === "weekly" ? 3 : 0; }); t(); })();</script><?php endif; ?>
  <section class="panel xl:col-span-2"><h2>Pay periods</h2><?php if (!$periods): ?><p class="empty">No pay periods yet.</p><?php else: ?><ul class="line-list"><?php foreach ($periods as $p): ?>
    <li><strong><?= e(fmt_date($p['period_start'], 'M j')) ?> – <?= e(fmt_date($p['period_end'], 'M j, Y')) ?></strong> <span class="muted small">pay date <?= e(fmt_date($p['pay_date'])) ?> · <?= e(str_replace('_', '-', $p['frequency'])) ?></span>
      <?= $p['run_id'] ? '<a href="payroll.php?run=' . (int) $p['run_id'] . '">' . hrx_chip(PAY_RUN_STATUS, $p['run_status']) . '</a>' : '<span class="chip chip--muted chip--xs">No payroll yet</span>' ?></li><?php endforeach; ?></ul><?php endif; ?></section>
</div>
<?php elseif ($tab === 'adjustments'):
    $adj = db_rows('SELECT a.*, e.first_name, e.last_name, e.employee_no, u.name AS by_name, p.period_start FROM payroll_adjustments a JOIN employees e ON e.id = a.employee_id LEFT JOIN users u ON u.id = a.created_by
                    LEFT JOIN payroll_periods p ON p.id = a.payroll_period_id WHERE ' . company_filter('a.company_id') . ' ORDER BY FIELD(a.status, \'pending\', \'approved\', \'applied\', \'rejected\'), a.created_at DESC LIMIT 500');
    $popts = []; foreach ($periods as $p) if (!in_array($p['run_status'], ['approved', 'finalized'], true)) $popts[(int) $p['id']] = fmt_date($p['period_start'], 'M j') . ' – ' . fmt_date($p['period_end'], 'M j, Y'); ?>
<div class="grid gap-5 xl:grid-cols-3">
  <?php if ($manage): ?><form method="post" action="payroll.php" class="panel emp-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="adj_save">
    <h2>New adjustment</h2>
    <label class="field"><span class="field__label">Employee</span><select class="input" name="employee_id" required><?= ui_options(hrx_emp_options(hrx_employees()), '', 'Select') ?></select></label>
    <div class="form-grid"><label class="field"><span class="field__label">Type</span><select class="input" name="adjustment_type"><?= ui_options(['earning' => 'Earning (add)', 'deduction' => 'Deduction'], 'earning') ?></select></label>
      <label class="field"><span class="field__label">Amount (₱)</span><input class="input" name="amount" inputmode="decimal" required></label></div>
    <label class="field"><span class="field__label">Pay period</span><select class="input" name="period_id"><?= ui_options($popts, '', 'Next payroll') ?></select></label>
    <label class="check"><input type="checkbox" name="is_taxable" value="1" checked> Taxable</label>
    <label class="field"><span class="field__label">Reason</span><textarea class="input" name="reason" rows="2" maxlength="1000" required placeholder="e.g. Salary differential for Sept 16–30"></textarea></label>
    <button class="btn btn--primary btn--sm" type="submit">File adjustment</button></form><?php endif; ?>
  <section class="panel xl:col-span-2"><h2>Adjustments</h2><?php if (!$adj): ?><p class="empty">None.</p><?php else: ?><div class="table-wrap"><table class="data"><thead><tr><th scope="col">Employee</th><th scope="col">Type</th><th scope="col" class="num">Amount</th><th scope="col">Reason</th><th scope="col">Status</th></tr></thead><tbody>
    <?php foreach ($adj as $a): ?><tr><td><span class="emp-name"><?= e($a['last_name'] . ', ' . $a['first_name']) ?></span><span class="emp-no"><?= e($a['employee_no']) ?> · by <?= e((string) $a['by_name']) ?></span></td>
      <td><?= e(ucfirst($a['adjustment_type'])) ?><?= (int) $a['is_taxable'] ? '' : '<span class="emp-no">non-taxable</span>' ?></td><td class="num"><?= e(hrx_peso($a['amount'])) ?></td><td class="small"><?= e(limit_text($a['reason'], 120)) ?></td>
      <td><?= e(ucfirst($a['status'])) ?><?php if ($a['status'] === 'pending' && $approve && ((int) $a['created_by'] !== $uid || is_super_admin())): ?><form method="post" action="payroll.php" class="sa-decide__btns"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="adj_decide"><input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
        <button class="btn btn--primary btn--sm" name="decision" value="approved" type="submit">Approve</button><button class="btn btn--ghost btn--sm" name="decision" value="rejected" type="submit">Reject</button></form><?php endif; ?></td></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?></section>
</div>
<?php else:
    $runs = db_rows('SELECT r.*, p.period_start, p.period_end, p.pay_date, (SELECT COUNT(*) FROM payroll_employees pe WHERE pe.payroll_run_id = r.id) AS n,
                            (SELECT COUNT(*) FROM payroll_exceptions x WHERE x.payroll_run_id = r.id AND x.resolved_at IS NULL) AS exc
                     FROM payroll_runs r JOIN payroll_periods p ON p.id = r.payroll_period_id WHERE ' . company_filter('r.company_id') . ' AND r.run_type = \'regular\' ORDER BY p.period_start DESC LIMIT 48');
    $popts = []; foreach ($periods as $p) if (!in_array($p['run_status'], ['approved', 'finalized'], true)) $popts[(int) $p['id']] = fmt_date($p['period_start'], 'M j') . ' – ' . fmt_date($p['period_end'], 'M j, Y') . ' (pay ' . fmt_date($p['pay_date'], 'M j') . ')'; ?>
<?php if ($manage): ?><form method="post" action="payroll.php" class="panel emp-form pr-generate"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="generate">
  <h2>Generate payroll</h2><?php if (!$popts): ?><p class="muted">Create the pay period first in <a href="payroll.php?tab=periods">Pay periods</a>.</p><?php else: ?>
  <div class="filters"><select class="input" name="period_id" aria-label="Pay period"><?= ui_options($popts, (string) array_key_first($popts)) ?></select><button class="btn btn--primary" type="submit" data-no-icon><?= icon('calculator') ?>Generate payroll</button></div><?php endif; ?></form><?php endif; ?>
<section class="panel"><h2>Payroll runs</h2><?php if (!$runs): ?><p class="empty">No payroll yet.</p><?php else: ?><div class="table-wrap"><table class="data"><thead><tr><th scope="col">Period</th><th scope="col">Pay date</th><th scope="col" class="num">Employees</th><th scope="col" class="num">Net pay</th><th scope="col" class="num">Exceptions</th><th scope="col">Status</th></tr></thead><tbody>
  <?php foreach ($runs as $r): ?><tr><td><a href="payroll.php?run=<?= (int) $r['id'] ?>"><?= e(fmt_date($r['period_start'], 'M j')) ?> – <?= e(fmt_date($r['period_end'], 'M j, Y')) ?></a></td><td><?= e(fmt_date($r['pay_date'])) ?></td>
    <td class="num"><?= (int) $r['n'] ?></td><td class="num"><?= e(hrx_peso($r['total_net'])) ?></td><td class="num <?= (int) $r['exc'] ? 'neg' : '' ?>"><?= (int) $r['exc'] ?></td><td><?= hrx_chip(PAY_RUN_STATUS, $r['status']) ?></td></tr><?php endforeach; ?>
  </tbody></table></div><?php endif; ?></section>
<?php endif;
layout_end();
