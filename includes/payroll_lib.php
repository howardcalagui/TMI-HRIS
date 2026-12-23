<?php
/**
 * Payroll computation (tables payroll_periods, payroll_runs, payroll_employees, payroll_items, payroll_adjustments, payroll_exceptions).
 *
 * Per employee and pay period (all from approved records):
 *   BASIC       monthly basic ÷ 2 (semi-monthly) or full (monthly) — Employee_Compensation rate in force on the period end
 *               (includes approved salary adjustments)
 *   ABSENT      scheduled working days without punches or approved leave × daily rate
 *   LATE / UT   late and undertime minutes from daily_time_records × hourly rate ÷ 60
 *   LWOP        approved leave days of an unpaid leave type × daily rate
 *   OT          approved overtime requests in the cut-off (overtime_computations.estimated_amount, Philippine multipliers)
 *   ALLOWANCE   Employee_Allowances (Monthly ÷ 2 per semi-monthly run; Semi-Monthly as is; Daily × days present)
 *   ADJUSTMENT  approved payroll_adjustments for the period
 *   SSS / PHIC / HDMF  employee and employer shares (contribution_tables when loaded, else the 2025 rates built in);
 *               semi-monthly runs deduct half each cut-off
 *   WTAX        withholding tax on taxable income (tax_tables when loaded, else the TRAIN 2023+ table built in)
 *   LOAN        approved loan installments due on the pay date (includes/loans_lib.php)
 *   BENEFIT     employee share of active benefit enrollments (HMO etc., non-statutory)
 * Exceptions are written to payroll_exceptions; a negative net pay blocks approval.
 */

require_once __DIR__ . '/attendance_lib.php';
require_once __DIR__ . '/worktime.php';
require_once __DIR__ . '/leave_lib.php';
require_once __DIR__ . '/gov_rates_lib.php';
require_once __DIR__ . '/loans_lib.php';
require_once __DIR__ . '/salary_lib.php';

const PAY_RUN_STATUS = ['draft' => ['Draft', 'muted'], 'computed' => ['Computed', 'processing'], 'for_review' => ['For approval', 'consent'],
                        'approved' => ['Approved', 'ready'], 'finalized' => ['Released', 'enrolled'], 'cancelled' => ['Cancelled', 'muted']];
const PAY_EXCEPTIONS = ['missing_time_log' => 'Missing time log', 'missing_bank' => 'No payroll bank account', 'missing_gov_no' => 'Missing government number',
                        'negative_net' => 'Negative net pay', 'unapproved_ot' => 'Overtime worked without approval', 'salary_change_pending' => 'Not included',
                        'manual_adjustment' => 'Manual adjustment', 'unusual_variance' => 'Unusual change',
                        'negative_leave' => 'Negative leave balance', 'excessive_ot' => 'Excessive overtime', 'unapproved_leave' => 'Leave not yet approved',
                        'duplicate_employee' => 'Possible duplicate employee'];
const PAY_EXCESSIVE_OT_HOURS = 40;      // approved overtime hours in one cut-off above which the run is flagged
const PAY_VARIANCE_PCT = 30;            // net pay change against the employee's last released payroll that is flagged

/** Payroll attendance lock: columns on daily_time_records (safe to call often). */
function pay_lock_schema(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $have = array_column(db()->query('SHOW COLUMNS FROM daily_time_records')->fetch_all(MYSQLI_ASSOC), 'Field');
        if (!in_array('locked_run_id', $have, true)) db()->query('ALTER TABLE daily_time_records ADD COLUMN locked_run_id BIGINT UNSIGNED NULL, ADD COLUMN pre_lock_status VARCHAR(40) NULL');
    } catch (Throwable $e) { error_log('pay_lock_schema: ' . $e->getMessage()); }
}

/** Locks the time records of the run's employees for its cut-off (no corrections or manual logs while the payroll is reviewed / released). */
function pay_lock_attendance(int $runId): int
{
    pay_lock_schema();
    $run = db_row('SELECT r.id, p.cutoff_start, p.cutoff_end FROM payroll_runs r JOIN payroll_periods p ON p.id = r.payroll_period_id WHERE r.id = ?', [$runId]);
    if (!$run) return 0;
    return db_exec("UPDATE daily_time_records d JOIN payroll_employees pe ON pe.employee_id = d.employee_id AND pe.payroll_run_id = ?
                    SET d.pre_lock_status = d.status, d.status = 'locked', d.locked_run_id = ?
                    WHERE d.work_date BETWEEN ? AND ? AND d.status <> 'locked'", [$runId, $runId, $run['cutoff_start'], $run['cutoff_end']]);
}

/** Unlocks what this run locked (payroll returned for correction or cancelled). */
function pay_unlock_attendance(int $runId): int
{
    pay_lock_schema();
    return db_exec("UPDATE daily_time_records SET status = COALESCE(pre_lock_status, 'open'), pre_lock_status = NULL, locked_run_id = NULL WHERE locked_run_id = ?", [$runId]);
}

/** Minutes of [a, b) that fall in the night window (policy start–end, e.g. 22:00–06:00) — for regular hours worked. */
function pay_night_minutes(int $a, int $b, string $ndStart, string $ndEnd): int
{
    if ($b <= $a) return 0;
    $min = 0;
    for ($day = strtotime(date('Y-m-d', $a) . ' -1 day'); $day <= $b; $day += 86400) {
        $s = strtotime(date('Y-m-d', $day) . ' ' . $ndStart);
        $e = strtotime(date('Y-m-d', $day) . ' ' . $ndEnd);
        if ($e <= $s) $e += 86400;                     // window crosses midnight
        $min += max(0, min($b, $e) - max($a, $s));
    }
    return intdiv($min, 60);
}

function pay_r(float $v): float { return round($v + 0.0, 2); }

/** Row of contribution_tables for an agency and salary, or null (then the built-in rates are used). */
function pay_contrib_row(string $agency, float $salary, string $date): ?array
{
    return db_row('SELECT * FROM contribution_tables WHERE agency = ? AND effective_from <= ? AND range_from <= ? AND (range_to IS NULL OR range_to >= ?)
                   ORDER BY effective_from DESC, range_from DESC LIMIT 1', [$agency, $date, $salary, $salary]);
}

/** Monthly [employee share, employer share] of SSS, PhilHealth, Pag-IBIG. */
function pay_contributions(float $monthlyBasic, string $date): array
{
    $out = [];
    // SSS — 15% of the monthly salary credit (EE 5%, ER 10%), MSC 5,000–35,000 in steps of 500; EC 10 / 30
    if ($t = pay_contrib_row('sss', $monthlyBasic, $date)) {
        $msc = (float) ($t['msc'] ?? $monthlyBasic);
        $out['SSS'] = [pay_r($t['fixed_employee'] ?? $msc * (float) $t['rate_employee']), pay_r(($t['fixed_employer'] ?? $msc * (float) $t['rate_employer']) + (float) ($t['ec_employer'] ?? 0))];
    } else {
        $msc = max(5000, min(35000, round($monthlyBasic / 500) * 500));
        $out['SSS'] = [pay_r($msc * 0.05), pay_r($msc * 0.10 + ($msc < 15000 ? 10 : 30))];
    }
    // PhilHealth — 5% of basic (floor 10,000, ceiling 100,000), shared equally
    if ($t = pay_contrib_row('philhealth', $monthlyBasic, $date)) {
        $out['PHIC'] = [pay_r($t['fixed_employee'] ?? $monthlyBasic * (float) $t['rate_employee']), pay_r($t['fixed_employer'] ?? $monthlyBasic * (float) $t['rate_employer'])];
    } else {
        $p = max(10000, min(100000, $monthlyBasic)) * 0.05 / 2;
        $out['PHIC'] = [pay_r($p), pay_r($p)];
    }
    // Pag-IBIG — 2% each of compensation up to 10,000 (EE 1% at 1,500 and below): maximum 200 each
    if ($t = pay_contrib_row('pagibig', $monthlyBasic, $date)) {
        $base = min($monthlyBasic, 10000);
        $out['HDMF'] = [pay_r($t['fixed_employee'] ?? $base * (float) $t['rate_employee']), pay_r($t['fixed_employer'] ?? $base * (float) $t['rate_employer'])];
    } else {
        $base = min($monthlyBasic, 10000);
        $out['HDMF'] = [pay_r($base * ($monthlyBasic <= 1500 ? 0.01 : 0.02)), pay_r($base * 0.02)];
    }
    return $out;
}

/** Withholding tax of a period's taxable income (TRAIN, 2023 onwards). */
function pay_withholding(float $taxable, string $frequency, string $date): float
{
    if ($taxable <= 0) return 0.0;
    $type = $frequency === 'monthly' ? 'monthly' : ($frequency === 'weekly' ? 'weekly' : 'semi_monthly');
    $t = db_row('SELECT * FROM tax_tables WHERE period_type = ? AND effective_from <= ? AND range_from <= ? AND (range_to IS NULL OR range_to >= ?) ORDER BY effective_from DESC, range_from DESC LIMIT 1',
                [$type, $date, $taxable, $taxable]);
    if ($t) return pay_r((float) $t['base_tax'] + ($taxable - (float) $t['range_from']) * (float) $t['excess_rate']);
    // Built-in BIR withholding tables (TRAIN, from 2023), used only when Tax tables has no rows for the period type.
    // Weekly added Dec 22, 2026: before, a weekly payroll fell back to the semi-monthly table (no tax up to 10,417 a week).
    $table = match ($type) {
        'monthly' => [[20833, 0, 0], [33332, 0, .15], [66666, 1875, .20], [166666, 8541.80, .25], [666666, 33541.80, .30], [INF, 183541.80, .35]],
        'weekly'  => [[4808, 0, 0], [7691, 0, .15], [15384, 432.60, .20], [38461, 1971.20, .25], [153845, 7740.45, .30], [INF, 42355.65, .35]],
        default   => [[10417, 0, 0], [16666, 0, .15], [33332, 937.50, .20], [83332, 4270.70, .25], [333332, 16770.70, .30], [INF, 91770.70, .35]],
    };
    $from = 0;
    foreach ($table as $i => [$to, $base, $rate]) {
        // BIR: the 2nd bracket taxes the excess over the 1st bracket's limit; from the 3rd bracket on, the excess over the
        // bracket's own start (e.g. weekly "432.60 + 20% over 7,692"; monthly "1,875 + 20% over 33,333")
        $lower = $i === 0 ? 0 : ($i === 1 ? $table[0][0] : $table[$i - 1][0] + 1);
        if ($taxable <= $to) return pay_r($base + max(0, $taxable - $lower) * $rate);
    }
    return 0.0;
}

/** Employees paid in a run: active (or separated after the period start), hired by the period end, in the company. */
function pay_employees(int $companyId, string $start, string $end): array
{
    return db_rows("SELECT e.*, ou.name AS dept, p.title AS position FROM employees e LEFT JOIN org_units ou ON ou.id = e.org_unit_id LEFT JOIN positions p ON p.id = e.position_id
                    WHERE e.company_id = ? AND e.deleted_at IS NULL AND e.date_hired <= ? AND (e.employment_status IN ('active','on_leave') OR (e.separation_date IS NOT NULL AND e.separation_date >= ?))
                    ORDER BY e.last_name, e.first_name", [$companyId, $end, $start]);
}

/**
 * Id of the matching row in employee_compensations (your schema's rate history, referenced by payroll_employees.compensation_id)
 * for a rate from Employee_Compensation; created when missing.
 */
function pay_schema_comp_id(array $emp, array $rate, string $frequency): int
{
    $id = db_value('SELECT id FROM employee_compensations WHERE employee_id = ? AND effective_date = ? ORDER BY id DESC LIMIT 1', [(int) $emp['id'], $rate['EffectiveDate']]);
    if ($id) {
        db_exec('UPDATE employee_compensations SET basic_salary = ?, daily_rate = ?, hourly_rate = ? WHERE id = ?', [$rate['BasicSalary'], $rate['DailyRate'] ?: 0, $rate['HourlyRate'] ?: 0, (int) $id]);
        return (int) $id;
    }
    db_exec("INSERT INTO employee_compensations (company_id, employee_id, effective_date, pay_basis, basic_salary, daily_rate, hourly_rate, pay_frequency) VALUES (?, ?, ?, 'monthly', ?, ?, ?, ?)",
            [(int) $emp['company_id'], (int) $emp['id'], $rate['EffectiveDate'], $rate['BasicSalary'], $rate['DailyRate'] ?: 0, $rate['HourlyRate'] ?: 0, $frequency === 'monthly' ? 'monthly' : 'semi_monthly']);
    return (int) db()->insert_id;
}

/** Computes (or recomputes) a run. Returns ['employees' => n, 'skipped' => n, 'exceptions' => n]. */
function payroll_compute(int $runId, int $userId): array
{
    $run = db_row('SELECT r.*, p.frequency, p.period_start, p.period_end, p.cutoff_start, p.cutoff_end, p.pay_date FROM payroll_runs r JOIN payroll_periods p ON p.id = r.payroll_period_id WHERE r.id = ?', [$runId]);
    if (!$run || !in_array($run['status'], ['draft', 'computed', 'for_review'], true)) throw new RuntimeException('This run can no longer be computed.');
    $semi = $run['frequency'] === 'semi_monthly';
    // Share of a MONTHLY amount in this pay period (monthly-paid basic, monthly allowances)
    $share = match ($run['frequency']) { 'semi_monthly' => 0.5, 'weekly' => 12 / 52, default => 1.0 };
    gov_schema();
    $gov = gov_settings((int) $run['company_id']);
    $cid = (int) $run['company_id'];
    require_once __DIR__ . '/payslip_settings.php';
    $ps = ps_get($cid);                                   // Payroll → Settings: daily overtime in the rate, rest-day work from attendance
    $db = db();
    $db->begin_transaction();
    try {
        db_exec('DELETE pi FROM payroll_items pi JOIN payroll_employees pe ON pe.id = pi.payroll_employee_id WHERE pe.payroll_run_id = ?', [$runId]);
        db_exec('DELETE FROM payroll_employees WHERE payroll_run_id = ?', [$runId]);
        db_exec('DELETE FROM payroll_exceptions WHERE payroll_run_id = ? AND resolved_at IS NULL', [$runId]);
        $emps = pay_employees($cid, $run['period_start'], $run['period_end']);
        $days = att_days($emps, $run['cutoff_start'], min($run['cutoff_end'], date('Y-m-d')), true, strtotime($run['cutoff_end'] . ' 23:59:59') + 86400 * 2);
        $byEmp = [];
        foreach ($days as $d) $byEmp[$d['employee_id']][] = $d;
        $n = 0; $skipped = 0; $exc = 0; $tg = 0.0; $td = 0.0; $tn = 0.0;
        $addExc = function (int $eid, string $code, array $details, string $sev = 'warning') use ($runId, &$exc) {
            db_exec('INSERT INTO payroll_exceptions (payroll_run_id, employee_id, exception_code, details, severity) VALUES (?, ?, ?, ?, ?)', [$runId, $eid, $code, json_encode($details), $sev]);
            $exc++;
        };
        foreach ($emps as $e) {
            $eid = (int) $e['id'];
            $rate = salary_rate_on($eid, $run['period_end']);
            if (!$rate) {
                if ($e['employment_type'] !== 'independent_contractor') $addExc($eid, 'salary_change_pending', ['reason' => 'No salary rate on the period end — not included'], 'info');
                $skipped++; continue;
            }
            if (($rate['PayFrequency'] ?? 'semi_monthly') !== $run['frequency']) { $otherFreq = ($otherFreq ?? 0) + 1; continue; }   // paid in another payroll (weekly / 15-day / monthly)
            $payBasis = ($rate['PayBasis'] ?? 'monthly') === 'daily' ? 'daily' : 'monthly';
            $monthly = (float) $rate['BasicSalary']; $daily = (float) $rate['DailyRate'] ?: round($monthly * 12 / 261, 2); $hourly = (float) $rate['HourlyRate'] ?: round($daily / 8, 2);
            if ($payBasis === 'daily') $monthly = round($daily * $gov['daily_factor'], 2);      // monthly equivalent (contributions, tax basis)
            $lines = [];
            $line = function (string $type, string $code, string $desc, float $amount, ?float $qty = null, ?float $rt = null, bool $taxable = true, ?string $srcT = null, ?int $srcId = null) use (&$lines) {
                if (abs($amount) < 0.005) return;
                $lines[] = compact('type', 'code', 'desc', 'amount', 'qty', 'rt', 'taxable', 'srcT', 'srcId');
            };
            // Basic, prorated for hires / separations inside the period (working days)
            $basic = $monthly * $share;
            $pStart = max($run['period_start'], $e['date_hired']); $pEnd = $e['separation_date'] ? min($run['period_end'], $e['separation_date']) : $run['period_end'];
            if ($pStart > $run['period_start'] || $pEnd < $run['period_end']) {
                $wd = fn ($a, $b) => count(array_filter(range(strtotime($a), strtotime($b), 86400), fn ($t) => (int) date('N', $t) <= 6));
                $basic = $daily * $wd($pStart, $pEnd);
            }
            // Daily-paid: basic = days actually worked × daily rate (half day = 0.5); absences are simply not paid
            $worked = 0.0;
            foreach ($byEmp[$eid] ?? [] as $d) if ($d['punches'] && $d['work_date'] >= $pStart && $d['work_date'] <= $pEnd) $worked += $d['status'] === 'Half day' ? 0.5 : 1.0;
            if ($payBasis === 'daily') $basic = $daily * $worked;
            $line('earning', 'BASIC', 'Basic pay ' . date('M j', strtotime($run['period_start'])) . '–' . date('M j', strtotime($run['period_end'])) . ($payBasis === 'daily' ? ' (' . rtrim(rtrim(number_format($worked, 2), '0'), '.') . ' day(s))' : ''),
                  pay_r($basic), $payBasis === 'daily' ? $worked : null, $payBasis === 'daily' ? $daily : null, true);
            // Attendance
            $abs = 0; $late = 0; $ut = 0; $missing = 0; $present = 0; $otRendered = 0;
            foreach ($byEmp[$eid] ?? [] as $d) {
                if ($d['work_date'] < $pStart || $d['work_date'] > $pEnd) continue;
                if ($d['status'] === 'Absent') $abs++;
                if ($d['punches']) $present++;
                $late += $d['calc']['late']; $ut += $d['calc']['undertime'];
                if ($d['calc']['missing']) $missing++;
                $otRendered += $d['calc']['ot'];
            }
            if ($payBasis === 'monthly') $line('deduction', 'ABSENT', 'Absences', pay_r($abs * $daily), $abs, $daily, true, 'daily_time_records');
            $line('deduction', 'LATE', 'Late', pay_r($late * $hourly / 60), $late, $hourly, true, 'daily_time_records');
            $line('deduction', 'UNDERTIME', 'Undertime', pay_r($ut * $hourly / 60), $ut, $hourly, true, 'daily_time_records');
            if ($missing) $addExc($eid, 'missing_time_log', ['days' => $missing]);
            // Holiday / rest-day premium and night differential on REGULAR hours actually worked (overtime already carries its own
            // multipliers and night differential in its computation). Monthly-paid: unworked regular holidays are inside the basic pay.
            $policy ??= hr_policy($cid);
            $prem = 0.0; $premMin = 0; $ndAmt = 0.0; $ndMin = 0; $premDays = [];
            $premBy = ['HOLIDAY' => 0.0, 'SPHOLIDAY' => 0.0, 'RESTDAY' => 0.0, 'SPHOL_RD' => 0.0];
            $restWorkedDays = 0;
            foreach ($byEmp[$eid] ?? [] as $d) {
                if (!$d['punches'] || $d['work_date'] < $pStart || $d['work_date'] > $pEnd || !$d['schedule']) continue;
                // A rest day worked: paid from attendance only when Payroll → Settings says so (else through overtime requests)
                $restWorked = (bool) $d['schedule']['rest'];
                if ($restWorked) $restWorkedDays++;                          // shown on the payslip either way
                if ($restWorked && !$ps['restday_attendance']) continue;
                $info = day_info($e, $d['work_date'], $policy);
                $code = DAY_TYPE_RULES[$info['type']][0] ?? null;
                $mult = $code ? pay_multiplier($cid, $code, $d['work_date']) : 1.0;
                $reg = (int) $d['calc']['regular'];
                if ($restWorked) $reg = min($reg, 480);                  // the premium covers up to 8 hours; more is overtime (request)
                if ($code && $reg > 0 && $mult > 1) {
                    $prem += $reg / 60 * $hourly * ($mult - 1); $premMin += $reg;
                    $bucket = str_contains($info['type'], 'regular_holiday') || str_contains($info['type'], 'double_holiday') ? 'HOLIDAY'
                            : (str_contains($info['type'], 'special') ? ($restWorked ? 'SPHOL_RD' : 'SPHOLIDAY') : 'RESTDAY');
                    $premBy[$bucket] += $reg / 60 * $hourly * ($mult - 1);
                    $premDays[] = date('M j', strtotime($d['work_date'])) . ' ' . strtolower(DAY_TYPE_LABELS[$info['type']] ?? '');
                }
                // night minutes inside the scheduled day only (regular hours)
                $p = $d['punches']; $sch = $d['schedule'];
                $pairs = isset($p[2]) || isset($p[3]) ? [[$p[1] ?? null, $p[2] ?? null], [$p[3] ?? null, $p[4] ?? null]] : [[$p[1] ?? null, $p[4] ?? null]];
                $s0 = strtotime((string) ($sch['am_in'] ?? '')) ?: null; $s1 = strtotime((string) ($sch['pm_out'] ?? '')) ?: null;
                if ($restWorked) {                                   // no scheduled hours on a rest day: the first 8 hours from time-in
                    $first = $p[1] ?? reset($p);
                    $s0 = $first ? strtotime($first['punched_at']) : null; $s1 = $s0 ? $s0 + 8 * 3600 : null;
                }
                if (!$s0 || !$s1) continue;
                $dn = 0;
                foreach ($pairs as [$in, $out]) {
                    if (!$in || !$out) continue;
                    $dn += pay_night_minutes(max(strtotime($in['punched_at']), $s0), min(strtotime($out['punched_at']), $s1), (string) $policy['night_diff_start'], (string) $policy['night_diff_end']);
                }
                if ($dn > 0) { $ndMin += $dn; $ndAmt += $dn / 60 * $hourly * max(1.0, $mult) * pay_multiplier($cid, 'ND', $d['work_date']); }
            }
            // Daily overtime included in the rate (Payroll → Settings): each full day worked, at the regular overtime rate; on a rest day
            // or holiday the overtime rate of that day applies — the difference goes with that day's premium
            $bh = $payBasis === 'daily' ? (float) $ps['builtin_ot_hours'] : 0.0;
            $otDay = $bh > 0 ? round($hourly * pay_multiplier($cid, 'OT_REG', $run['pay_date']) * $bh, 2) : 0.0;
            if ($bh > 0) {
                $bDays = 0;
                foreach ($byEmp[$eid] ?? [] as $d) {
                    if (!$d['punches'] || $d['work_date'] < $pStart || $d['work_date'] > $pEnd || $d['status'] === 'Half day') continue;
                    $bDays++;
                    $rest = (bool) ($d['schedule']['rest'] ?? false);
                    if ($rest && !$ps['restday_attendance']) continue;
                    $info = day_info($e, $d['work_date'], $policy);
                    if ($info['type'] === 'regular') continue;
                    $diff = pay_multiplier($cid, DAY_TYPE_RULES[$info['type']][1] ?? 'OT_REG', $d['work_date']) - pay_multiplier($cid, 'OT_REG', $d['work_date']);
                    if ($diff <= 0) continue;
                    $bucket = str_contains($info['type'], 'regular_holiday') || str_contains($info['type'], 'double_holiday') ? 'HOLIDAY'
                            : (str_contains($info['type'], 'special') ? ($rest ? 'SPHOL_RD' : 'SPHOLIDAY') : 'RESTDAY');
                    $premBy[$bucket] += $bh * $hourly * $diff;
                }
                $line('earning', 'OT_DAILY', 'Daily overtime in the rate (' . rtrim(rtrim(number_format($bh, 2), '0'), '.') . ' h × ' . $bDays . ' day(s))', pay_r($bDays * $otDay), $bDays * $bh, $otDay / $bh, true, 'daily_time_records');
            }
            $line('earning', 'HOLIDAY', 'Regular holiday premium (work)', pay_r($premBy['HOLIDAY']), null, $hourly, true, 'daily_time_records');
            $line('earning', 'SPHOLIDAY', 'Special holiday premium (work)', pay_r($premBy['SPHOLIDAY']), null, $hourly, true, 'daily_time_records');
            $line('earning', 'RESTDAY', 'Rest day premium (work)', pay_r($premBy['RESTDAY']), null, $hourly, true, 'daily_time_records');
            $line('earning', 'SPHOL_RD', 'Special holiday on rest day premium (work)', pay_r($premBy['SPHOL_RD']), null, $hourly, true, 'daily_time_records');
            if ($payBasis === 'daily') {
                // Unworked regular holiday: 100% of the daily rate if present (or on paid leave) on the working day before
                $byDate = []; foreach ($byEmp[$eid] ?? [] as $d) $byDate[$d['work_date']] = $d;
                $hp = 0;
                foreach ($byEmp[$eid] ?? [] as $d) {
                    if ($d['punches'] || $d['work_date'] < $pStart || $d['work_date'] > $pEnd) continue;
                    $inf = day_info($e, $d['work_date'], $policy);
                    if (!str_contains($inf['type'], 'regular_holiday') && !str_contains($inf['type'], 'double_holiday')) continue;
                    for ($k = 1; $k <= 7; $k++) {
                        $prev = $byDate[date('Y-m-d', strtotime($d['work_date'] . " -$k day"))] ?? null;
                        if (!$prev || ($prev['schedule']['rest'] ?? false) || in_array($prev['status'], ['Rest day', 'Holiday'], true)) continue;
                        if ($prev['punches'] || $prev['status'] === 'On leave') $hp++;
                        break;
                    }
                }
                $line('earning', 'HOLIDAY_PAY', 'Regular holiday pay (not worked)', pay_r($hp * $daily), $hp, $daily, true, 'daily_time_records');
                // Paid leave (approved, paid leave types) — monthly-paid already receive it inside the basic pay
                $pl = (float) db_value("SELECT COALESCE(SUM(d.day_fraction), 0) FROM leave_application_days d JOIN leave_applications a ON a.id = d.leave_application_id JOIN leave_types t ON t.id = a.leave_type_id
                                        WHERE d.employee_id = ? AND a.status = 'approved' AND t.is_paid = 1 AND d.leave_date BETWEEN ? AND ?", [$eid, $pStart, $pEnd]);
                $line('earning', 'LEAVE_PAY', 'Paid leave', pay_r($pl * $daily), $pl, $daily, true, 'leave_applications');
            }
            $line('earning', 'NIGHT_DIFF', 'Night differential', pay_r($ndAmt), round($ndMin / 60, 2), $hourly, true, 'daily_time_records');
            // Leave not yet approved in the cut-off (not paid until approved)
            $pendLv = (float) db_value("SELECT COALESCE(SUM(days_requested), 0) FROM leave_applications WHERE employee_id = ? AND status = 'pending' AND date_from <= ? AND date_to >= ?", [$eid, $run['cutoff_end'], $run['cutoff_start']]);
            if ($pendLv > 0) $addExc($eid, 'unapproved_leave', ['days' => $pendLv], 'info');
            // Negative leave balance
            foreach (leave_types_for($cid) as $lt) {
                if (!leave_type_applies($lt, $e)) continue;
                $lb = leave_balance($eid, $lt, (int) substr($run['period_end'], 0, 4));
                if ($lb['tracked'] && $lb['ending'] < -0.001) $addExc($eid, 'negative_leave', ['leave_type' => $lt['name'], 'balance' => round($lb['ending'], 2)]);
            }
            // Approved salary change effective in the period but not yet active
            if (db_value("SELECT 1 FROM salary_adjustments WHERE employee_id = ? AND status = 'approved' AND effective_date <= ?", [$eid, $run['period_end']])) $addExc($eid, 'salary_change_pending', ['reason' => 'An approved salary adjustment is not yet applied'], 'warning');
            // Possible duplicate employee: same TIN / SSS number, or same name and birth date
            $dupNames = db_rows("SELECT employee_no FROM employees WHERE id <> ? AND company_id = ? AND deleted_at IS NULL AND employment_status IN ('active','on_leave')
                                 AND first_name = ? AND last_name = ? AND birth_date <=> ?", [$eid, $cid, $e['first_name'], $e['last_name'], $e['birth_date'] ?? null]);
            $myIds = db_rows("SELECT id_type, id_number FROM employee_government_ids WHERE employee_id = ? AND id_type IN ('tin','sss')", [$eid]);
            $dupIds = [];
            foreach ($myIds as $g) {
                $plain = preg_replace('/\D/', '', (string) dec_value($g['id_number']));
                if ($plain === '') continue;
                foreach (db_rows("SELECT g.id_number, x.employee_no FROM employee_government_ids g JOIN employees x ON x.id = g.employee_id WHERE g.id_type = ? AND g.employee_id <> ? AND x.deleted_at IS NULL", [$g['id_type'], $eid]) as $o) {
                    if (preg_replace('/\D/', '', (string) dec_value($o['id_number'])) === $plain) $dupIds[] = strtoupper($g['id_type']) . ' shared with ' . $o['employee_no'];
                }
            }
            if ($dupNames || $dupIds) $addExc($eid, 'duplicate_employee', ['same_name_birth_date' => array_column($dupNames, 'employee_no'), 'same_id' => $dupIds], 'blocking');
            // Unpaid leave
            $lwop = (float) db_value("SELECT COALESCE(SUM(d.day_fraction), 0) FROM leave_application_days d JOIN leave_applications a ON a.id = d.leave_application_id JOIN leave_types t ON t.id = a.leave_type_id
                                      WHERE d.employee_id = ? AND a.status = 'approved' AND t.is_paid = 0 AND d.leave_date BETWEEN ? AND ?", [$eid, $run['cutoff_start'], $run['cutoff_end']]);
            if ($payBasis === 'monthly') $line('deduction', 'LWOP', 'Leave without pay', pay_r($lwop * $daily), $lwop, $daily);
            // Approved overtime
            $otApproved = 0;
            foreach (db_rows("SELECT o.id, o.work_date, c.estimated_amount, c.counted_minutes, c.day_type FROM overtime_requests o JOIN overtime_computations c ON c.overtime_request_id = o.id
                              WHERE o.employee_id = ? AND o.status = 'approved' AND o.work_date BETWEEN ? AND ?", [$eid, $run['cutoff_start'], $run['cutoff_end']]) as $o) {
                $otCode = str_contains((string) $o['day_type'], 'holiday') ? 'OT_HOL' : (str_contains((string) $o['day_type'], 'rest') ? 'OT_RD' : 'OT');
                $line('earning', $otCode, ['OT' => 'Overtime', 'OT_HOL' => 'Holiday overtime', 'OT_RD' => 'Rest day overtime'][$otCode] . ' ' . date('M j', strtotime($o['work_date'])),
                      pay_r((float) $o['estimated_amount']), round((int) $o['counted_minutes'] / 60, 2), $hourly, true, 'overtime_requests', (int) $o['id']);
                $otApproved += (int) $o['counted_minutes'];
            }
            if ($otRendered - $otApproved > 30) $addExc($eid, 'unapproved_ot', ['minutes' => $otRendered - $otApproved], 'info');
            if ($otApproved > PAY_EXCESSIVE_OT_HOURS * 60) $addExc($eid, 'excessive_ot', ['hours' => round($otApproved / 60, 1), 'limit' => PAY_EXCESSIVE_OT_HOURS]);
            // Allowances
            foreach (db_rows('SELECT * FROM Employee_Allowances WHERE EmployeeID = ? AND IsActive = 1', [$eid]) as $a) {
                $amt = (float) $a['Amount'];
                $amt = match ($a['Frequency']) { 'Monthly' => $amt * $share, 'Daily' => $amt * $present, default => $amt * 2 * $share };   // Semi-Monthly: per 15-day amount (× 2 = a month)
                // (Dec 22, 2026: weekly runs paid a full month of a Semi-Monthly allowance every week; 15-day and monthly unchanged)
                $line('earning', 'ALLOW', ($a['AllowanceName'] ?? '') ?: $a['AllowanceType'], pay_r($amt), null, null, (bool) $a['IsTaxable'], 'Employee_Allowances', (int) $a['AllowanceID']);
            }
            // Approved adjustments for this period (or not yet tied to a period)
            foreach (db_rows("SELECT * FROM payroll_adjustments WHERE employee_id = ? AND status = 'approved' AND (payroll_period_id = ? OR payroll_period_id IS NULL)", [$eid, (int) $run['payroll_period_id']]) as $adj) {
                $line($adj['adjustment_type'], 'ADJ', 'Adjustment: ' . limit_text($adj['reason'], 80), pay_r((float) $adj['amount']), null, null, (bool) $adj['is_taxable'], 'payroll_adjustments', (int) $adj['id']);
            }
            // Statutory contributions — rates from Government contribution rates (gov_rates.php), monthly basis = basic salary
            // (daily-paid: daily rate × daily factor), spread over the month's pay periods with a true-up on the last one
            $eeTotal = 0;
            if (gov_applies($cid, (string) $e['employment_type'])) {
                $gm = gov_monthly($monthly, $run['pay_date']);
                foreach (['SSS' => 'SSS', 'PHIC' => 'PhilHealth', 'HDMF' => 'Pag-IBIG'] as $code => $label) {
                    if (!isset($gm[$code])) { $addExc($eid, 'missing_gov_no', ['reason' => "No $label rate in effect on " . $run['pay_date']], 'blocking'); continue; }
                    [$mEe, $mEr, $note] = $gm[$code];
                    $ee = gov_period_amount($mEe, $run['frequency'], $run['pay_date'], $gov['split_mode'], gov_already($eid, $code . '_EE', $run['pay_date'], $runId));
                    $er = gov_period_amount($mEr, $run['frequency'], $run['pay_date'], $gov['split_mode'], gov_already($eid, $code . '_ER', $run['pay_date'], $runId));
                    $line('contribution_ee', $code . '_EE', "$label ($note; month " . number_format($mEe, 2) . ')', $ee);
                    $line('contribution_er', $code . '_ER', "$label employer ($note; month " . number_format($mEr, 2) . ')', $er, null, null, false);
                    $eeTotal += $ee;
                }
            }
            // Gross and taxable
            $earn = array_sum(array_map(fn ($l) => $l['amount'], array_filter($lines, fn ($l) => $l['type'] === 'earning')));
            $attDed = array_sum(array_map(fn ($l) => $l['amount'], array_filter($lines, fn ($l) => $l['type'] === 'deduction' && in_array($l['code'], ['ABSENT', 'LATE', 'UNDERTIME', 'LWOP'], true))));
            $otherDed = array_sum(array_map(fn ($l) => $l['amount'], array_filter($lines, fn ($l) => $l['type'] === 'deduction' && $l['code'] === 'ADJ')));
            $nonTax = array_sum(array_map(fn ($l) => $l['amount'], array_filter($lines, fn ($l) => $l['type'] === 'earning' && !$l['taxable'])));
            $gross = pay_r($earn - $attDed);
            $taxable = pay_r(max(0, $gross - $nonTax - $eeTotal));
            if ($e['employment_type'] === 'independent_contractor' && $ps['ic_tax_mode'] === 'ewt') {
                $line('tax', 'WTAX', 'Expanded withholding tax (' . rtrim(rtrim(number_format($ps['ic_ewt_rate'], 2), '0'), '.') . '% of ' . number_format($gross, 2) . ')', pay_r(max(0, $gross) * $ps['ic_ewt_rate'] / 100));
            } elseif (!($e['employment_type'] === 'independent_contractor' && $ps['ic_tax_mode'] === 'none')) {
                $line('tax', 'WTAX', 'Withholding tax', pay_withholding($taxable, $run['frequency'], $run['pay_date']));
            }
            // Loans and benefit shares
            foreach (loan_deductions_for($eid, $run['pay_date']) as $ld) $line('deduction', 'LOAN', (LOAN_TYPES[$ld['loan']['loan_type']] ?? 'Loan') . ' installment', $ld['amount'], null, null, false, 'loans', (int) $ld['loan']['id']);
            foreach (db_rows("SELECT b.id, b.employee_share, p.name FROM employee_benefits b JOIN benefit_plans p ON p.id = b.benefit_plan_id WHERE b.employee_id = ? AND b.status = 'active'
                              AND p.benefit_type NOT IN ('sss','philhealth','pagibig') AND b.employee_share > 0", [$eid]) as $b) {
                $line('deduction', 'BENEFIT', $b['name'] . ' (employee share)', pay_r((float) $b['employee_share'] * $share), null, null, false, 'employee_benefits', (int) $b['id']);
            }
            $deductions = pay_r($eeTotal + array_sum(array_map(fn ($l) => $l['amount'], array_filter($lines, fn ($l) => $l['type'] === 'tax' || ($l['type'] === 'deduction' && !in_array($l['code'], ['ABSENT', 'LATE', 'UNDERTIME', 'LWOP'], true))))));
            $net = pay_r($gross - $deductions);
            // Exceptions
            if ($net < 0) $addExc($eid, 'negative_net', ['net' => $net], 'blocking');
            $adjN = count(array_filter($lines, fn ($l) => $l['code'] === 'ADJ'));
            if ($adjN) $addExc($eid, 'manual_adjustment', ['lines' => $adjN], 'info');
            $prevNet = db_value("SELECT pe.net_pay FROM payroll_employees pe JOIN payroll_runs r ON r.id = pe.payroll_run_id WHERE pe.employee_id = ? AND r.status = 'finalized' AND r.id <> ? AND r.run_type = ? ORDER BY r.finalized_at DESC LIMIT 1", [$eid, $runId, $run['run_type']]);
            if ($prevNet !== null && (float) $prevNet > 0 && abs($net - (float) $prevNet) / (float) $prevNet * 100 > PAY_VARIANCE_PCT) {
                $addExc($eid, 'unusual_variance', ['previous_net' => (float) $prevNet, 'net' => $net, 'change_pct' => round(($net - (float) $prevNet) / (float) $prevNet * 100, 1)]);
            }
            if (!db_value("SELECT 1 FROM employee_bank_accounts WHERE employee_id = ? AND is_payroll = 1 AND status = 'active'", [$eid])) $addExc($eid, 'missing_bank', []);
            $have = array_column(db_rows('SELECT id_type FROM employee_government_ids WHERE employee_id = ?', [$eid]), 'id_type');
            $miss = array_values(array_diff(['tin', 'sss', 'philhealth', 'pagibig'], $have));
            if ($miss) $addExc($eid, 'missing_gov_no', ['missing' => $miss], 'info');
            // Save
            $bank = db_row("SELECT bank_name, account_number FROM employee_bank_accounts WHERE employee_id = ? AND is_payroll = 1 AND status = 'active' LIMIT 1", [$eid]);
            $snap = ['name' => $e['first_name'] . ' ' . $e['last_name'], 'employee_no' => $e['employee_no'], 'position' => $e['position'], 'department' => $e['dept'],
                     'bank' => $bank ? $bank['bank_name'] . ' ' . mask_value(dec_value($bank['account_number'])) : null, 'rate' => ['monthly' => $monthly, 'daily' => $daily, 'hourly' => $hourly],
                     'attendance' => ['absent_days' => $abs, 'late_min' => $late, 'undertime_min' => $ut, 'days_present' => $present],
                     'pay_basis' => $payBasis, 'days_worked' => $payBasis === 'daily' ? $worked : $present, 'employment_type' => $e['employment_type'],
                     'area' => (string) (db_value('SELECT name FROM org_units WHERE id = ?', [(int) ($e['branch_id'] ?? 0)]) ?: db_value('SELECT wl.name FROM work_locations wl WHERE wl.id = ?', [(int) ($e['work_location_id'] ?? 0)]) ?: ''),
                     'ot_hour' => round($hourly * pay_multiplier($cid, 'OT_REG', $run['pay_date']), 2),
                     'builtin_ot_hours' => $bh, 'ot_day' => $otDay, 'daily_net' => round($daily + $otDay, 2),
                     'nd_hours' => round($ndMin / 60, 2), 'restdays_worked' => $restWorkedDays,
                     'ca_balance' => max(0, round((float) db_value("SELECT COALESCE(SUM(balance), 0) FROM loans WHERE employee_id = ? AND loan_type IN ('salary_advance','cash_advance') AND status = 'active'", [$eid])
                                                - array_sum(array_map(fn ($l) => $l['code'] === 'LOAN' && in_array((string) db_value('SELECT loan_type FROM loans WHERE id = ?', [(int) $l['srcId']]), ['salary_advance', 'cash_advance'], true) ? $l['amount'] : 0, $lines)), 2))];
            db_exec('INSERT INTO payroll_employees (payroll_run_id, employee_id, compensation_id, snapshot, basic_pay, gross_pay, taxable_income, total_deductions, net_pay) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [$runId, $eid, pay_schema_comp_id($e, $rate, $run['frequency']), json_encode($snap), pay_r($basic), $gross, $taxable, $deductions, $net]);
            $peId = (int) $db->insert_id;
            foreach ($lines as $l) {
                db_exec('INSERT INTO payroll_items (payroll_employee_id, item_type, code, description, quantity, rate, amount, is_taxable, source_type, source_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                        [$peId, $l['type'], $l['code'], limit_text($l['desc'], 200), $l['qty'], $l['rt'], $l['amount'], (int) $l['taxable'], $l['srcT'], $l['srcId']]);
            }
            $n++; $tg += $gross; $td += $deductions; $tn += $net;
        }
        db_exec("UPDATE payroll_runs SET status = 'computed', total_gross = ?, total_deductions = ?, total_net = ?, computed_at = NOW() WHERE id = ?", [pay_r($tg), pay_r($td), pay_r($tn), $runId]);
        $db->commit();
    } catch (Throwable $ex) {
        $db->rollback();
        throw $ex;
    }
    audit($cid, $userId, 'payroll_runs', $runId, 'computed', ['employees' => $n, 'net' => pay_r($tn)]);
    return ['employees' => $n, 'skipped' => $skipped, 'exceptions' => $exc, 'other_frequency' => $otherFreq ?? 0];
}

/** Releases a run: loan installments are posted, adjustments marked applied; payslips become visible to employees. */
function payroll_finalize(int $runId, int $userId): void
{
    $run = db_row('SELECT r.*, p.pay_date FROM payroll_runs r JOIN payroll_periods p ON p.id = r.payroll_period_id WHERE r.id = ?', [$runId]);
    if (!$run || $run['status'] !== 'approved') throw new RuntimeException('Only an approved run can be released.');
    db()->begin_transaction();
    try {
        foreach (db_rows("SELECT pi.source_id, pi.amount FROM payroll_items pi JOIN payroll_employees pe ON pe.id = pi.payroll_employee_id WHERE pe.payroll_run_id = ? AND pi.code = 'LOAN'", [$runId]) as $l) {
            $loan = db_row('SELECT * FROM loans WHERE id = ? FOR UPDATE', [(int) $l['source_id']]);
            if ($loan && $loan['status'] === 'active' && !loan_month_paid((int) $loan['id'], $run['pay_date'])) loan_record_payment($loan, (float) $l['amount'], $run['pay_date'], 'payroll', $userId, 'Payroll ' . date('M j, Y', strtotime($run['pay_date'])), $runId);
        }
        db_exec("UPDATE payroll_adjustments a JOIN payroll_items pi ON pi.source_type = 'payroll_adjustments' AND pi.source_id = a.id JOIN payroll_employees pe ON pe.id = pi.payroll_employee_id
                 SET a.status = 'applied', a.payroll_period_id = ? WHERE pe.payroll_run_id = ?", [(int) $run['payroll_period_id'], $runId]);
        db_exec("UPDATE payroll_runs SET status = 'finalized', finalized_at = NOW(), finalized_by = ? WHERE id = ?", [$userId, $runId]);
        db()->commit();
    } catch (Throwable $ex) {
        db()->rollback();
        throw $ex;
    }
    foreach (db_rows('SELECT employee_id FROM payroll_employees WHERE payroll_run_id = ?', [$runId]) as $p) {
        if ($u = user_of_employee((int) $p['employee_id'])) notify_user($u, (int) $run['company_id'], 'payslip', 'Your payslip is ready', 'Pay date ' . date('M j, Y', strtotime($run['pay_date'])) . '.', 'payroll_history.php', 'payslip:' . $runId . ':' . (int) $p['employee_id']);
    }
    audit((int) $run['company_id'], $userId, 'payroll_runs', $runId, 'finalized', []);
}
