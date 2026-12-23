<?php
/**
 * Demo data for testing Payroll + FaceBio — weekly and 15-day (semi-monthly) payslips, ready to open.
 *
 *   C:\xampp\php\php.exe C:\xampp\htdocs\hris-php\tools\seed_payroll_demo.php --confirm
 *   C:\xampp\php\php.exe C:\xampp\htdocs\hris-php\tools\seed_payroll_demo.php --confirm --month=2026-09
 *
 * Creates (for the month, default: last month), all with employee numbers DEMO-…:
 *   weekly, daily-paid      DEMO-W01 Albert Cuntapay ₱580 · DEMO-W02 Amado Balisi ₱700 · DEMO-W03 Rosa Pagulayan ₱620 (late / undertime)
 *                           DEMO-W04 Noel Bangayan ₱650 (independent contractor: no government contributions)
 *   15-day, monthly-paid    DEMO-S01 Carmela Ramos ₱18,000 · DEMO-S02 Dennis Uy ₱25,000 (₱3,000 cash advance, ₱1,500 per payroll)
 *                           DEMO-S03 Grace Tamayo ₱40,000 (above the SSS ceiling)
 *   a staff login for each (password printed below; no forced change), attendance Monday–Saturday on the default shift,
 *   weekly periods (Thursday–Wednesday, paid the Saturday after) and 15-day periods (1–15, 16–end, paid on the last day),
 *   and their payroll runs, COMPUTED and ready to review / print (Payroll → run → Print payslips).
 * Run it again to replace the demo data. Remove it with:  tools\reset_employees.php --execute  (or keep real employees with --keep).
 * Command line only. For testing on a test copy or before go-live — not with real payroll data.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
require_once __DIR__ . '/../includes/payroll_lib.php';
require_once __DIR__ . '/../includes/approvals.php';
require_once __DIR__ . '/../includes/accounts.php';
require_once __DIR__ . '/../includes/password_policy.php';
require_once __DIR__ . '/../includes/purge_lib.php';

@start_session();                                    // some attendance helpers expect a session; start it before any output
$o = getopt('', ['confirm', 'month::', 'company::']);
if (!isset($o['confirm'])) { echo "Creates DEMO employees, attendance and payrolls for testing. Add --confirm to run.\n"; exit(2); }
$month = preg_match('/^\d{4}-\d{2}$/', (string) ($o['month'] ?? '')) ? $o['month'] : date('Y-m', strtotime('first day of last month'));
$cid = (int) ($o['company'] ?? 0) ?: (int) db_value('SELECT MIN(id) FROM companies WHERE is_active = 1');
if (!$cid) { echo "No company found — run setup first.\n"; exit(1); }
gov_schema();
$m0 = "$month-01"; $m1 = date('Y-m-t', strtotime($m0));
echo "Payroll + FaceBio demo data for " . date('F Y', strtotime($m0)) . " (company $cid)\n";

// ---- remove an earlier demo
$old = array_map('intval', array_column(db_rows("SELECT id FROM employees WHERE employee_no LIKE 'DEMO-%'"), 'id'));
$oldPeriods = array_map('intval', array_column(db_rows("SELECT id FROM payroll_periods WHERE company_id = ? AND period_start BETWEEN ? AND ? AND frequency IN ('weekly','semi_monthly')", [$cid, date('Y-m-d', strtotime("$m0 -6 day")), $m1]), 'id'));
if ($old || $oldPeriods) {
    $p = new Purge(); db()->begin_transaction();
    try {
        foreach ($oldPeriods as $pid) $p->ids('payroll_runs', array_column(db_rows('SELECT id FROM payroll_runs WHERE payroll_period_id = ?', [$pid]), 'id'));
        $p->ids('payroll_periods', $oldPeriods);
        $p->ids('employees', $old);
        db()->commit();
    } catch (Throwable $e) { db()->rollback(); fwrite(STDERR, 'Could not remove the earlier demo: ' . $e->getMessage() . "\n"); exit(1); }
    echo '  removed the earlier demo (' . count($old) . " employees, " . count($oldPeriods) . " periods)\n";
}

// ---- department, positions
$dept = (int) db_value("SELECT id FROM org_units WHERE company_id = ? AND unit_type = 'department' AND name = 'Field Operations'", [$cid]);
if (!$dept) { db_exec("INSERT INTO org_units (company_id, code, name, unit_type, is_active) VALUES (?, 'FIELD-OPS', 'Field Operations', 'department', 1)", [$cid]); $dept = (int) db()->insert_id; }
$office = (int) (db_value("SELECT id FROM org_units WHERE company_id = ? AND unit_type = 'department' AND name = 'Administration'", [$cid]) ?: 0);
if (!$office) { db_exec("INSERT INTO org_units (company_id, code, name, unit_type, is_active) VALUES (?, 'ADMIN', 'Administration', 'department', 1)", [$cid]); $office = (int) db()->insert_id; }
$pos = function (string $title) use ($cid): int {
    $id = (int) db_value('SELECT id FROM positions WHERE company_id = ? AND title = ?', [$cid, $title]);
    if (!$id) { db_exec('INSERT INTO positions (company_id, code, title, is_active) VALUES (?, ?, ?, 1)', [$cid, strtoupper(preg_replace('/[^A-Za-z0-9]+/', '-', $title)), $title]); $id = (int) db()->insert_id; }
    return $id;
};
$area = (int) (db_value("SELECT id FROM org_units WHERE company_id = ? AND unit_type = 'branch' ORDER BY id LIMIT 1", [$cid]) ?: 0) ?: null;

// ---- employees, rates, logins
$people = [
    ['DEMO-W01', 'Albert', 'Cuntapay', 'project_based', 'Laborer', $dept, 'daily', 'weekly', 580, 'normal'],
    ['DEMO-W02', 'Amado', 'Balisi', 'project_based', 'Laborer', $dept, 'daily', 'weekly', 700, 'normal'],
    ['DEMO-W03', 'Rosa', 'Pagulayan', 'project_based', 'Laborer', $dept, 'daily', 'weekly', 620, 'late'],
    ['DEMO-W04', 'Noel', 'Bangayan', 'independent_contractor', 'Driver', $dept, 'daily', 'weekly', 650, 'normal'],
    ['DEMO-S01', 'Carmela', 'Ramos', 'regular', 'Office Staff', $office, 'monthly', 'semi_monthly', 18000, 'normal'],
    ['DEMO-S02', 'Dennis', 'Uy', 'regular', 'Accounting Staff', $office, 'monthly', 'semi_monthly', 25000, 'absent'],
    ['DEMO-S03', 'Grace', 'Tamayo', 'regular', 'Office Manager', $office, 'monthly', 'semi_monthly', 40000, 'normal'],
];
$pw = 'Demo-' . substr(bin2hex(random_bytes(4)), 0, 6) . '-2026';
$staffRole = (bool) db_value("SELECT 1 FROM roles WHERE name = 'staff'");
$ids = [];
foreach ($people as [$no, $fn, $ln, $type, $title, $unit, $basis, $freq, $rate, $pattern]) {
    db_exec('INSERT INTO employees (company_id, employee_no, first_name, last_name, employment_type, date_hired, employment_status, position_id, org_unit_id, branch_id)
             VALUES (?, ?, ?, ?, ?, ?, \'active\', ?, ?, ?)', [$cid, $no, $fn, $ln, $type, date('Y-m-d', strtotime("$m0 -90 day")), $pos($title), $unit, $area]);
    $eid = (int) db()->insert_id;
    $daily = $basis === 'daily' ? $rate : round($rate * 12 / 261, 2);
    $monthly = $basis === 'daily' ? $rate * 26 : $rate;
    db_exec('INSERT INTO Employee_Compensation (EmployeeID, BasicSalary, MonthlyRate, DailyRate, HourlyRate, EffectiveDate, IsActive, PayBasis, PayFrequency) VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?)',
            [$eid, $monthly, $monthly, $daily, round($daily / 8, 2), date('Y-m-d', strtotime("$m0 -90 day")), $basis, $freq]);
    if ($staffRole) {
        db_exec('INSERT INTO users (employee_id, name, email, password, is_active) VALUES (?, ?, ?, ?, 1)', [$eid, "$fn $ln", strtolower($no) . '@demo.invalid', password_hash($pw, PASSWORD_DEFAULT)]);
        $uid = (int) db()->insert_id;
        set_account_role($uid, $cid, 'staff');
        pp_password_set($uid, false);
    }
    $ids[$no] = ['id' => $eid, 'pattern' => $pattern];
}
echo '  ' . count($ids) . " demo employees" . ($staffRole ? " with logins (password: $pw)" : ' (no staff role yet — run setup.php first for logins)') . "\n";

// cash advance for DEMO-S02: P3,000, P1,500 per payroll
db_exec("INSERT INTO loans (company_id, employee_id, loan_type, reference_no, principal, total_payable, date_granted, installments, amount_per_deduction, start_date, balance, purpose, status, created_by)
         VALUES (?, ?, 'cash_advance', 'DEMO-CA-1', 3000, 3000, ?, 2, 1500, ?, 3000, 'Demo cash advance', 'active', NULL)", [$cid, $ids['DEMO-S02']['id'], $m0, $m0]);

// ---- attendance: Monday–Saturday on the default shift (8:00–12:00, 13:00–17:00)
$sh = db_row("SELECT start_time, end_time FROM shifts WHERE company_id = ? AND code = 'DEFAULT'", [$cid]) ?: ['start_time' => '08:00:00', 'end_time' => '17:00:00'];
$in0 = substr($sh['start_time'], 0, 5); $out0 = substr($sh['end_time'], 0, 5);
$days = 0;
for ($d = $m0; $d <= $m1; $d = date('Y-m-d', strtotime("$d +1 day"))) {
    if (date('w', strtotime($d)) === '0' || $d >= date('Y-m-d')) continue;           // Sundays off; no future days
    foreach ($ids as $no => $x) {
        $dom = (int) date('j', strtotime($d));
        if ($x['pattern'] === 'absent' && in_array($dom, [9, 23], true)) continue;    // two absences
        $in = $in0; $out = $out0;
        if ($x['pattern'] === 'late' && $dom % 4 === 0) $in = date('H:i', strtotime("$d $in0 +17 minutes"));
        if ($x['pattern'] === 'late' && $dom % 6 === 0) $out = date('H:i', strtotime("$d $out0 -45 minutes"));
        foreach ([['in', $in], ['break_out', '12:00'], ['break_in', '13:00'], ['out', $out]] as [$t, $h]) {
            db_exec("INSERT INTO attendance_punches (company_id, employee_id, client_uuid, punch_type, punched_at, verification_result, status) VALUES (?, ?, UUID(), ?, ?, 'manual', 'valid')",
                    [$cid, $x['id'], $t, "$d $h:00"]);
        }
        db_exec("INSERT INTO daily_time_records (company_id, employee_id, work_date, actual_in, status) VALUES (?, ?, ?, ?, 'open')", [$cid, $x['id'], $d, "$d $in:00"]);
        att_recompute_day(att_employee($x['id']), $d);
    }
    $days++;
}
echo "  attendance: $days working day(s)\n";

// ---- pay periods and payrolls
$periods = [[$m0, "$month-15", "$month-15", 'semi_monthly'], ["$month-16", $m1, $m1, 'semi_monthly']];
for ($s = $m0; date('w', strtotime($s)) !== '4'; $s = date('Y-m-d', strtotime("$s +1 day")));     // first Thursday
for (; $s <= $m1; $s = date('Y-m-d', strtotime("$s +7 day"))) {
    $e = date('Y-m-d', strtotime("$s +6 day"));
    if ($e >= date('Y-m-d')) break;                                                            // only finished weeks
    $periods[] = [$s, $e, date('Y-m-d', strtotime("$e +3 day")), 'weekly'];
}
$admin = (int) (db_value("SELECT ur.user_id FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE r.name = 'super_admin' ORDER BY ur.user_id LIMIT 1") ?: 0) ?: null;
echo "\nPayrolls (computed, ready to review):\n";
foreach ($periods as [$ps, $pe, $pay, $freq]) {
    if ($pe >= date('Y-m-d') && $freq === 'semi_monthly' && $ps > date('Y-m-d')) continue;
    if (db_value('SELECT 1 FROM payroll_periods WHERE company_id = ? AND frequency = ? AND period_start <= ? AND period_end >= ?', [$cid, $freq, $pe, $ps])) { echo "  $freq $ps – $pe: a period already exists, skipped\n"; continue; }
    db_exec('INSERT INTO payroll_periods (company_id, frequency, period_start, period_end, cutoff_start, cutoff_end, pay_date) VALUES (?, ?, ?, ?, ?, ?, ?)', [$cid, $freq, $ps, $pe, $ps, $pe, $pay]);
    $pid = (int) db()->insert_id;
    db_exec("INSERT INTO payroll_runs (company_id, payroll_period_id, run_type, status, created_by) VALUES (?, ?, 'regular', 'draft', ?)", [$cid, $pid, $admin]);
    $rid = (int) db()->insert_id;
    $r = payroll_compute($rid, $admin ?? 0);
    $net = (float) db_value('SELECT COALESCE(SUM(net_pay), 0) FROM payroll_employees WHERE payroll_run_id = ?', [$rid]);
    printf("  %-13s %s – %s  pay %s  run #%d: %d employee(s), net ₱%s, %d exception(s)\n", $freq === 'weekly' ? 'weekly' : '15-day', $ps, $pe, $pay, $rid, $r['employees'], number_format($net, 2), $r['exceptions']);
}
echo "\nOpen Payroll → a run → Print payslips. Sign in as a demo employee (e.g. DEMO-W01) to see My payslips after release.\n";
