<?php
require_once __DIR__ . '/gov_rates_lib.php';
/**
 * Salary Adjustment Log — its own module, separate from payroll.
 *
 * Tables: salary_adjustments (your schema) + Employee_Compensation (the salary rates used by the employee form and payroll).
 * Extra columns (database/09_salary_adjustments.sql, also added here): salary_adjustments.compensation_id, approved_by,
 * approved_at, applied_at, decided_remarks; Employee_Compensation.SalaryAdjustmentID.
 *
 * Request:   employee, current salary (from the active rate), proposed salary, difference, % increase, effective date,
 *            reason, remarks, supporting documents, requested by.
 * Approval:  HR → Department head → Finance → Management (approval engine, request type "salary_adjustment").
 *            When HR files the request, the HR step is recorded as approved by the requester.
 * Payroll:   on final approval a new Employee_Compensation row is added with the new basic salary; monthly, daily and
 *            hourly rates change by the same percentage. From the effective date it becomes the active rate
 *            (status "applied"); before that it waits (status "approved"). Older rows stay as history.
 *            salary_rate_on($employeeId, $date) gives payroll the rate in force on any date.
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/approvals.php';
require_once __DIR__ . '/notify.php';

const SA_REASONS = [
    'promotion' => 'Promotion', 'regularization' => 'Regularization', 'merit' => 'Merit increase', 'cola' => 'Cost-of-living adjustment',
    'position_change' => 'Position change', 'market_adjustment' => 'Market adjustment', 'management_decision' => 'Management decision',
];
const SA_STATUS = [
    'pending' => ['For approval', 'processing'], 'approved' => ['Approved · scheduled', 'ready'], 'applied' => ['Applied', 'enrolled'],
    'rejected' => ['Rejected', 'deleted'],
];
const SA_DOC_CATEGORY = 'Salary adjustment';
const SA_DOC_MAX = 5 * 1024 * 1024;

/** Extra columns (safe to call often). */
function sa_columns(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $have = array_column(db()->query('SHOW COLUMNS FROM salary_adjustments')->fetch_all(MYSQLI_ASSOC), 'Field');
        $want = ['compensation_id' => 'INT UNSIGNED NULL', 'approved_by' => 'BIGINT UNSIGNED NULL', 'approved_at' => 'DATETIME NULL',
                 'applied_at' => 'DATETIME NULL', 'decided_remarks' => 'TEXT NULL'];
        $add = [];
        foreach ($want as $c => $d) if (!in_array($c, $have, true)) $add[] = "ADD COLUMN $c $d";
        if ($add) db()->query('ALTER TABLE salary_adjustments ' . implode(', ', $add));
        $cc = array_column(db()->query('SHOW COLUMNS FROM Employee_Compensation')->fetch_all(MYSQLI_ASSOC), 'Field');
        if (!in_array('SalaryAdjustmentID', $cc, true)) db()->query('ALTER TABLE Employee_Compensation ADD COLUMN SalaryAdjustmentID BIGINT UNSIGNED NULL');
    } catch (Throwable $e) {
        error_log('sa_columns: ' . $e->getMessage());
    }
}

/** The active salary rate row of an employee (Employee_Compensation), or null. */
function sa_current_rate(int $employeeId): ?array
{
    return db_row('SELECT * FROM Employee_Compensation WHERE EmployeeID = ? AND IsActive = 1 ORDER BY EffectiveDate DESC, CompensationID DESC LIMIT 1', [$employeeId]);
}

/**
 * The salary rate in force on a date — for payroll. The latest rate whose effective date is on or before $date,
 * including approved adjustments that were scheduled for that date.
 */
function salary_rate_on(int $employeeId, string $date): ?array
{
    sa_apply_due();
    return db_row('SELECT * FROM Employee_Compensation WHERE EmployeeID = ? AND EffectiveDate <= ? ORDER BY EffectiveDate DESC, CompensationID DESC LIMIT 1',
                  [$employeeId, $date]);
}

/** One request with employee, position, department and the people involved (company scope checked), or null. */
function sa_find(int $id): ?array
{
    sa_columns();
    return db_row("SELECT s.*, e.employee_no, e.first_name, e.last_name, e.org_unit_id, e.supervisor_id, e.date_hired, e.employment_type,
                          p.title AS position, ou.name AS dept, ur.name AS requested_by_name, ua.name AS approved_by_name
                   FROM salary_adjustments s JOIN employees e ON e.id = s.employee_id
                   LEFT JOIN positions p ON p.id = e.position_id LEFT JOIN org_units ou ON ou.id = e.org_unit_id
                   LEFT JOIN users ur ON ur.id = s.requested_by LEFT JOIN users ua ON ua.id = s.approved_by
                   WHERE s.id = ? AND " . company_filter('s.company_id'), [$id]);
}

/** Supporting documents of a request (employee_documents, category "Salary adjustment"). */
function sa_docs(int $saId): array
{
    return db_rows("SELECT d.* FROM employee_documents d JOIN document_categories c ON c.id = d.category_id AND c.name = ?
                    WHERE d.deleted_at IS NULL AND JSON_UNQUOTE(JSON_EXTRACT(d.remarks, '$.salary_adjustment_id')) = ? ORDER BY d.id",
                   [SA_DOC_CATEGORY, (string) $saId]);
}

function sa_doc_category(): int
{
    $id = db_value('SELECT id FROM document_categories WHERE name = ?', [SA_DOC_CATEGORY]);
    if ($id) return (int) $id;
    db_exec("INSERT INTO document_categories (name, access_level) VALUES (?, 'restricted')", [SA_DOC_CATEGORY]);
    return (int) db()->insert_id;
}

/** Percent change, 3 decimals. */
function sa_percent(float $current, float $proposed): float
{
    return $current > 0 ? round(($proposed - $current) / $current * 100, 3) : 0.0;
}

function sa_chip(string $status): string
{
    [$l, $c] = SA_STATUS[$status] ?? [$status, 'muted'];
    return '<span class="chip chip--' . $c . '">' . e($l) . '</span>';
}

function peso_fmt($v): string
{
    return '₱' . number_format((float) $v, 2);
}

/** Request id with an open (pending) request for the employee, or null. */
function sa_open_for(int $employeeId): ?int
{
    $id = db_value("SELECT id FROM salary_adjustments WHERE employee_id = ? AND status = 'pending' LIMIT 1", [$employeeId]);
    return $id ? (int) $id : null;
}

/**
 * Called when the last approver approves: adds the new rate to Employee_Compensation and schedules or applies it.
 */
function sa_on_approved(int $id, int $approverId, ?string $remarks): void
{
    $s = db_row('SELECT * FROM salary_adjustments WHERE id = ?', [$id]);
    if (!$s || $s['status'] !== 'pending') return;
    $eid = (int) $s['employee_id'];
    $cur = sa_current_rate($eid);
    $factor = (float) $s['current_salary'] > 0 ? (float) $s['proposed_salary'] / (float) $s['current_salary'] : 1.0;
    $new = (float) $s['proposed_salary'];
    $monthly = $cur ? round((float) $cur['MonthlyRate'] * $factor, 2) : $new;
    $daily = $cur ? round((float) $cur['DailyRate'] * $factor, 2) : round($new * 12 / 261, 2);
    $hourly = $cur ? round((float) $cur['HourlyRate'] * $factor, 2) : round($daily / 8, 2);
    db()->begin_transaction();
    try {
        db_exec('INSERT INTO Employee_Compensation (EmployeeID, BasicSalary, MonthlyRate, DailyRate, HourlyRate, SalaryGrade, SalaryStep, EffectiveDate, IsActive, SalaryAdjustmentID)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?)',
                [$eid, number_format($new, 2, '.', ''), number_format($monthly, 2, '.', ''), number_format($daily, 2, '.', ''), number_format($hourly, 2, '.', ''),
                 $cur['SalaryGrade'] ?? null, $cur['SalaryStep'] ?? null, $s['effective_date'], $id]);
        $compId = (int) db()->insert_id;
        // keep the pay basis (monthly / daily) of the rate before
        gov_schema();
        db_exec("UPDATE Employee_Compensation c JOIN (SELECT PayBasis, PayFrequency FROM Employee_Compensation WHERE EmployeeID = ? AND CompensationID <> ? ORDER BY EffectiveDate DESC, CompensationID DESC LIMIT 1) prev
                 SET c.PayBasis = prev.PayBasis, c.PayFrequency = prev.PayFrequency WHERE c.CompensationID = ?", [(int) $s['employee_id'], $compId, $compId]);
        db_exec("UPDATE salary_adjustments SET status = 'approved', compensation_id = ?, approved_by = ?, approved_at = NOW(), decided_remarks = ? WHERE id = ?",
                [$compId, $approverId, $remarks, $id]);
        db()->commit();
    } catch (Throwable $ex) {
        db()->rollback();
        throw $ex;
    }
    audit((int) $s['company_id'], $approverId, 'salary_adjustments', $id, 'approved', ['effective_date' => $s['effective_date'], 'new_salary' => $s['proposed_salary']]);
    require_once __DIR__ . '/history_lib.php';
    job_history_record((int) $s['company_id'], $eid, 'salary_adjustment', $s['effective_date'], ['salary' => $s['current_salary']], ['salary' => $s['proposed_salary']],
                       (SA_REASONS[$s['reason']] ?? $s['reason']) . ($s['remarks'] ? ' — ' . limit_text((string) $s['remarks'], 200) : ''), $approverId, $s['supporting_doc_path'] ?? null);
    sa_apply_due(true);
}

/** Makes approved adjustments whose effective date has come the active salary rate (runs on every module visit). */
function sa_apply_due(bool $force = false): int
{
    static $ran = false;
    if ($ran && !$force) return 0;
    $ran = true;
    sa_columns();
    $n = 0;
    foreach (db_rows("SELECT * FROM salary_adjustments WHERE status = 'approved' AND effective_date <= CURDATE() AND compensation_id IS NOT NULL ORDER BY effective_date, id") as $s) {
        db()->begin_transaction();
        try {
            db_exec('UPDATE Employee_Compensation SET IsActive = 0 WHERE EmployeeID = ? AND IsActive = 1', [(int) $s['employee_id']]);
            db_exec('UPDATE Employee_Compensation SET IsActive = 1 WHERE CompensationID = ?', [(int) $s['compensation_id']]);
            db_exec("UPDATE salary_adjustments SET status = 'applied', applied_at = NOW() WHERE id = ? AND status = 'approved'", [(int) $s['id']]);
            db()->commit();
            $n++;
        } catch (Throwable $ex) {
            db()->rollback();
            error_log('sa_apply_due: ' . $ex->getMessage());
            continue;
        }
        audit((int) $s['company_id'], null, 'salary_adjustments', (int) $s['id'], 'applied', ['effective_date' => $s['effective_date']]);
        if ($u = user_of_employee((int) $s['employee_id'])) {
            notify_user($u, (int) $s['company_id'], 'salary_adjustment', 'Your new salary is effective',
                        'Your salary adjustment effective ' . date('F j, Y', strtotime($s['effective_date'])) . ' is now in your pay rate.', null, 'sa_applied:' . (int) $s['id']);
        }
    }
    return $n;
}

/** Salary history rows: Effective date | Previous salary | New salary | Reason | Approved by (approved and applied adjustments). */
function sa_history(array $filters = []): array
{
    sa_columns();
    $where = ["s.status IN ('approved', 'applied')", company_filter('s.company_id')];
    $p = [];
    if (!empty($filters['employee'])) { $where[] = 's.employee_id = ?'; $p[] = (int) $filters['employee']; }
    if (!empty($filters['from'])) { $where[] = 's.effective_date >= ?'; $p[] = $filters['from']; }
    if (!empty($filters['to'])) { $where[] = 's.effective_date <= ?'; $p[] = $filters['to']; }
    if (!empty($filters['reason'])) { $where[] = 's.reason = ?'; $p[] = $filters['reason']; }
    if (!empty($filters['dept'])) { $where[] = 'e.org_unit_id = ?'; $p[] = (int) $filters['dept']; }
    return db_rows('SELECT s.*, e.employee_no, e.first_name, e.last_name, ou.name AS dept, ua.name AS approved_by_name, ur.name AS requested_by_name
                    FROM salary_adjustments s JOIN employees e ON e.id = s.employee_id LEFT JOIN org_units ou ON ou.id = e.org_unit_id
                    LEFT JOIN users ua ON ua.id = s.approved_by LEFT JOIN users ur ON ur.id = s.requested_by
                    WHERE ' . implode(' AND ', $where) . ' ORDER BY s.effective_date DESC, s.id DESC', $p);
}
