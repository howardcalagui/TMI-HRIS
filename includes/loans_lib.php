<?php
/**
 * Employee loans / advances — payroll integration (tables loans, loan_payments from your schema).
 *
 * Rule: an ACTIVE (approved) loan deducts one installment (loans.amount_per_deduction = monthly deduction) per calendar month,
 * from its start date, never more than the balance. A month is deducted only once (loan_payments, source 'payroll').
 *   loan_deductions_for($employeeId, $payDate)  → what payroll must deduct on that pay date (read only)
 *   loan_post_deductions($payDate, $userId, $runId = null) → records the payments, lowers balances, marks paid loans
 * The Loans page offers the same posting for a pay date until a payroll module calls these functions itself.
 */

require_once __DIR__ . '/hrx_lib.php';

/** Installment schedule: [['no', 'date', 'amount', 'balance_after'], …] from the start date, one per month. */
function loan_schedule(array $loan): array
{
    $out = [];
    $bal = (float) $loan['total_payable'];
    $amt = (float) $loan['amount_per_deduction'];
    for ($i = 0; $i < (int) $loan['installments'] && $bal > 0.004; $i++) {
        $pay = min($amt, $bal);
        if ($i === (int) $loan['installments'] - 1) $pay = $bal;           // last installment settles rounding
        $bal = round($bal - $pay, 2);
        $out[] = ['no' => $i + 1, 'date' => date('Y-m-d', strtotime($loan['start_date'] . " +$i month")), 'amount' => round($pay, 2), 'balance_after' => $bal];
    }
    return $out;
}

/** Already deducted by payroll in the month of $date? */
function loan_month_paid(int $loanId, string $date): bool
{
    return (bool) db_value("SELECT 1 FROM loan_payments WHERE loan_id = ? AND source = 'payroll' AND DATE_FORMAT(payment_date, '%Y-%m') = ? LIMIT 1",
                           [$loanId, date('Y-m', strtotime($date))]);
}

/** Deductions payroll must make for an employee on a pay date: [['loan' => row, 'amount' => float], …]. */
function loan_deductions_for(int $employeeId, string $payDate): array
{
    $out = [];
    foreach (db_rows("SELECT * FROM loans WHERE employee_id = ? AND status = 'active' AND balance > 0 AND start_date <= ? ORDER BY start_date, id", [$employeeId, $payDate]) as $l) {
        if (loan_month_paid((int) $l['id'], $payDate)) continue;
        $out[] = ['loan' => $l, 'amount' => round(min((float) $l['amount_per_deduction'], (float) $l['balance']), 2)];
    }
    return $out;
}

/** All deductions due on a pay date in the user's companies (preview for the Loans page). */
function loan_due_list(string $payDate): array
{
    $rows = [];
    foreach (db_rows("SELECT DISTINCT l.employee_id FROM loans l WHERE l.status = 'active' AND l.balance > 0 AND l.start_date <= ? AND " . company_filter('l.company_id'), [$payDate]) as $r) {
        foreach (loan_deductions_for((int) $r['employee_id'], $payDate) as $d) $rows[] = $d;
    }
    return $rows;
}

/** Records one payment and updates the balance / status. Returns the new balance. */
function loan_record_payment(array $loan, float $amount, string $date, string $source, ?int $userId, ?string $remarks = null, ?int $runId = null): float
{
    $amount = round(min($amount, (float) $loan['balance']), 2);
    if ($amount <= 0) return (float) $loan['balance'];
    db_exec('INSERT INTO loan_payments (loan_id, payroll_run_id, amount, payment_date, source, remarks, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [(int) $loan['id'], $runId, $amount, $date, $source, $remarks, $userId]);
    $bal = round((float) $loan['balance'] - $amount, 2);
    db_exec("UPDATE loans SET balance = ?, status = IF(? <= 0, 'paid', status) WHERE id = ?", [$bal, $bal, (int) $loan['id']]);
    return $bal;
}

/** Posts every deduction due on a pay date. Returns [count, total]. */
function loan_post_deductions(string $payDate, ?int $userId, ?int $runId = null): array
{
    $n = 0;
    $total = 0.0;
    db()->begin_transaction();
    try {
        foreach (loan_due_list($payDate) as $d) {
            $fresh = db_row('SELECT * FROM loans WHERE id = ? FOR UPDATE', [(int) $d['loan']['id']]);
            if (!$fresh || $fresh['status'] !== 'active' || loan_month_paid((int) $fresh['id'], $payDate)) continue;
            loan_record_payment($fresh, $d['amount'], $payDate, 'payroll', $userId, 'Payroll deduction ' . date('M Y', strtotime($payDate)), $runId);
            $n++;
            $total += $d['amount'];
        }
        db()->commit();
    } catch (Throwable $e) {
        db()->rollback();
        throw $e;
    }
    return [$n, round($total, 2)];
}
