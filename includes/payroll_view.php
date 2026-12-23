<?php
/**
 * Read-only access to released payslips (payroll_employees of approved / finalized payroll runs).
 * Payroll computation itself is a separate module; whatever it writes into these tables appears here.
 */
require_once __DIR__ . '/auth.php';

const PAY_RUN_TYPES = ['regular' => 'Regular payroll', 'special' => 'Special payroll', '13th_month' => '13th month pay', 'final_pay' => 'Final pay', 'adjustment' => 'Adjustment'];
const PAY_RELEASED = "('finalized')";   // employees see payslips once HR releases the run

function att_employee_basic(int $id): ?array
{
    $stmt = db()->prepare('SELECT id, company_id, employee_no, first_name, last_name FROM employees WHERE id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $r = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $r ?: null;
}

/** Released payslips of an employee (newest first); $year filters by pay date. */
function payslips_of(int $employeeId, ?int $year = null, int $limit = 100): array
{
    $sql = 'SELECT pe.id, pe.gross_pay, pe.total_deductions, pe.net_pay, pe.acknowledged_at, r.run_type, p.period_start, p.period_end, p.pay_date
            FROM payroll_employees pe JOIN payroll_runs r ON r.id = pe.payroll_run_id JOIN payroll_periods p ON p.id = r.payroll_period_id
            WHERE pe.employee_id = ? AND r.status IN ' . PAY_RELEASED . ($year ? ' AND YEAR(p.pay_date) = ?' : '') . ' ORDER BY p.pay_date DESC, pe.id DESC LIMIT ?';
    $stmt = db()->prepare($sql);
    if ($year) $stmt->bind_param('iii', $employeeId, $year, $limit);
    else $stmt->bind_param('ii', $employeeId, $limit);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

function payslip_years(int $employeeId): array
{
    $stmt = db()->prepare('SELECT DISTINCT YEAR(p.pay_date) y FROM payroll_employees pe JOIN payroll_runs r ON r.id = pe.payroll_run_id
                           JOIN payroll_periods p ON p.id = r.payroll_period_id WHERE pe.employee_id = ? AND r.status IN ' . PAY_RELEASED . ' ORDER BY y DESC');
    $stmt->bind_param('i', $employeeId);
    $stmt->execute();
    $y = array_map(fn ($r) => (int) $r[0], $stmt->get_result()->fetch_all(MYSQLI_NUM));
    $stmt->close();
    if (!in_array((int) date('Y'), $y, true)) array_unshift($y, (int) date('Y'));
    return $y;
}

/** One released payslip with run, period and company, or null. */
function payslip_find(int $id): ?array
{
    $stmt = db()->prepare('SELECT pe.*, r.run_type, r.company_id, p.period_start, p.period_end, p.pay_date, c.name AS company_name
                           FROM payroll_employees pe JOIN payroll_runs r ON r.id = pe.payroll_run_id JOIN payroll_periods p ON p.id = r.payroll_period_id
                           JOIN companies c ON c.id = r.company_id WHERE pe.id = ? AND r.status IN ' . PAY_RELEASED);
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $r = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $r ?: null;
}

function payslip_items(int $payrollEmployeeId): array
{
    $stmt = db()->prepare("SELECT * FROM payroll_items WHERE payroll_employee_id = ? AND item_type <> 'contribution_er' ORDER BY FIELD(item_type, 'earning', 'deduction', 'contribution_ee', 'tax', 'info'), id");
    $stmt->bind_param('i', $payrollEmployeeId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}
