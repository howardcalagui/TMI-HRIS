<?php
/**
 * Government contribution rates (SSS, PhilHealth, Pag-IBIG) — maintained by Finance / HR in
 * Compensation & Benefits → Government contribution rates (gov_rates.php). Payroll uses the rule in effect on the pay date;
 * a new schedule is a new row with its effective date, so past payrolls keep their rates.
 *
 *   SSS        MSC = compensation rounded to the bracket (₱500), between floor and ceiling; EE % and ER % of the MSC;
 *              EC (employer) = ec_low below ec_threshold, ec_high at / above
 *   PhilHealth premium base = monthly basic between floor and ceiling; EE % and ER % of the base
 *   Pag-IBIG   base = compensation up to the cap (Maximum Fund Salary); EE % (low_ee_rate at / below low_threshold); ER %
 *
 * Monthly basis per employee: monthly-paid → basic salary; daily-paid → daily rate × daily_factor (payroll settings, default 26).
 * Employment types with gov_contributions = 0 (default: Independent contractor) have no contributions.
 * Per pay period (payroll settings, split_mode): 'spread' — the month's amount ÷ the month's pay periods (the last one takes the
 * rounding remainder, so the month totals exactly; 4 or 5 paydays alike); 'last' — all on the last pay period.
 * The amount already deducted in other payrolls of the month is a ceiling: a month is never over-deducted.
 */

require_once __DIR__ . '/db.php';

const GOV_AGENCIES = ['sss' => 'SSS', 'philhealth' => 'PhilHealth', 'pagibig' => 'Pag-IBIG (HDMF)'];
const GOV_CODES = ['sss' => 'SSS', 'philhealth' => 'PHIC', 'pagibig' => 'HDMF'];
const PAY_FREQUENCIES = ['weekly' => 'Weekly', 'semi_monthly' => 'Semi-monthly (15-day cut-off)', 'monthly' => 'Monthly'];

function gov_schema(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    $db = db();
    try {
        $has = fn (string $t, string $c) => (bool) db_value('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$t, $c]);
        if (!$has('Employee_Compensation', 'PayBasis')) $db->query("ALTER TABLE Employee_Compensation ADD COLUMN PayBasis VARCHAR(10) NOT NULL DEFAULT 'monthly'");
        // Pay frequency: which payroll the person belongs to (weekly / semi-monthly 15-day cut-off / monthly)
        if (!$has('Employee_Compensation', 'PayFrequency')) $db->query("ALTER TABLE Employee_Compensation ADD COLUMN PayFrequency VARCHAR(15) NOT NULL DEFAULT 'semi_monthly'");
        if (!$has('employment_types', 'gov_contributions')) {
            $db->query('ALTER TABLE employment_types ADD COLUMN gov_contributions BOOLEAN NOT NULL DEFAULT TRUE');
            $db->query("UPDATE employment_types SET gov_contributions = 0 WHERE code = 'independent_contractor'");
        }
        $db->query("CREATE TABLE IF NOT EXISTS gov_contribution_rates (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, agency VARCHAR(20) NOT NULL, effective_from DATE NOT NULL,
            ee_rate DECIMAL(7,5) NOT NULL, er_rate DECIMAL(7,5) NOT NULL,
            floor_amount DECIMAL(12,2) NULL, ceiling_amount DECIMAL(12,2) NULL, bracket_step DECIMAL(10,2) NULL,
            ec_low DECIMAL(10,2) NULL, ec_high DECIMAL(10,2) NULL, ec_threshold DECIMAL(12,2) NULL,
            low_threshold DECIMAL(12,2) NULL, low_ee_rate DECIMAL(7,5) NULL,
            source VARCHAR(300) NULL, notes VARCHAR(1000) NULL, created_by BIGINT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_gov_rate (agency, effective_from)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $db->query("CREATE TABLE IF NOT EXISTS payroll_settings (
            company_id BIGINT UNSIGNED NOT NULL PRIMARY KEY, daily_factor DECIMAL(6,2) NOT NULL DEFAULT 26.00,
            split_mode VARCHAR(10) NOT NULL DEFAULT 'spread', updated_by BIGINT UNSIGNED NULL, updated_at DATETIME NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        if (!(int) db_value('SELECT COUNT(*) FROM gov_contribution_rates')) {
            // 2026 schedule from the Finance / HR review sheet (verify against the agencies' current circulars)
            db_exec("INSERT INTO gov_contribution_rates (agency, effective_from, ee_rate, er_rate, floor_amount, ceiling_amount, bracket_step, ec_low, ec_high, ec_threshold, source, notes) VALUES
                ('sss', '2025-01-01', 0.05, 0.10, 5000, 35000, 500, 10, 30, 15000, 'RA 11199 (Social Security Act of 2018); SSS 2026 contribution schedule',
                 '15% of the Monthly Salary Credit: employee 5%, employer 10% plus EC (P10 below P15,000 MSC, P30 at/above). MSC P5,000–P35,000 in P500 brackets; maximum employee share P1,750/month.'),
                ('philhealth', '2024-01-01', 0.025, 0.025, 10000, 100000, NULL, NULL, NULL, NULL, 'RA 11223 (Universal Health Care Act); PhilHealth premium rate 2026 per approved schedule',
                 '5% of the monthly basic salary, shared equally (employee 2.5%). Salary floor P10,000, ceiling P100,000.')");
            db_exec("INSERT INTO gov_contribution_rates (agency, effective_from, ee_rate, er_rate, ceiling_amount, low_threshold, low_ee_rate, source, notes) VALUES
                ('pagibig', '2024-02-01', 0.02, 0.02, 10000, 1500, 0.01, 'RA 9679 (HDMF Law of 2009); HDMF Circular No. 460 (effective Feb 2024)',
                 'Employee 2% of monthly compensation (1% if P1,500 or less), employer 2%. Maximum Fund Salary P10,000: maximum employee share P200/month.')");
        }
    } catch (Throwable $e) {
        error_log('gov_schema: ' . $e->getMessage());
    }
}

/** The rule in effect on a date. */
function gov_rule(string $agency, string $date): ?array
{
    gov_schema();
    return db_row('SELECT * FROM gov_contribution_rates WHERE agency = ? AND effective_from <= ? ORDER BY effective_from DESC LIMIT 1', [$agency, $date]);
}

function gov_settings(int $companyId): array
{
    gov_schema();
    $s = db_row('SELECT * FROM payroll_settings WHERE company_id = ?', [$companyId]);
    return ['daily_factor' => $s ? (float) $s['daily_factor'] : 26.0, 'split_mode' => $s['split_mode'] ?? 'spread'];
}

/**
 * Monthly [employee share, employer share, basis note] per agency code (SSS, PHIC, HDMF) for a monthly compensation basis.
 * Missing rule → that agency is skipped (and the caller raises a payroll exception).
 */
function gov_monthly(float $basis, string $date): array
{
    $out = [];
    $r2 = fn ($v) => round($v + 0.0000001, 2);
    if ($t = gov_rule('sss', $date)) {
        $step = (float) ($t['bracket_step'] ?: 500);
        $msc = round($basis / $step) * $step;
        $msc = max((float) $t['floor_amount'], min((float) $t['ceiling_amount'], $msc));
        $ec = $t['ec_threshold'] !== null ? ($msc < (float) $t['ec_threshold'] ? (float) $t['ec_low'] : (float) $t['ec_high']) : 0;
        $out['SSS'] = [$r2($msc * (float) $t['ee_rate']), $r2($msc * (float) $t['er_rate'] + $ec), 'MSC ' . number_format($msc, 2)];
    }
    if ($t = gov_rule('philhealth', $date)) {
        $base = max((float) $t['floor_amount'], min((float) ($t['ceiling_amount'] ?: INF), $basis));
        $out['PHIC'] = [$r2($base * (float) $t['ee_rate']), $r2($base * (float) $t['er_rate']), 'base ' . number_format($base, 2)];
    }
    if ($t = gov_rule('pagibig', $date)) {
        $base = min($basis, (float) ($t['ceiling_amount'] ?: INF));
        $rate = ($t['low_threshold'] !== null && $basis <= (float) $t['low_threshold']) ? (float) $t['low_ee_rate'] : (float) $t['ee_rate'];
        $out['HDMF'] = [$r2($base * $rate), $r2($base * (float) $t['er_rate']), 'base ' . number_format($base, 2)];
    }
    return $out;
}

/** Pay periods of the month of $payDate for a frequency, and which one this is: [count, index]. */
function gov_period_position(string $frequency, string $payDate): array
{
    $day = (int) date('j', strtotime($payDate));
    if ($frequency === 'monthly') return [1, 1];
    if ($frequency === 'semi_monthly') return [2, $day <= 15 ? 1 : 2];
    // weekly: every date of the month on the same weekday as the pay date
    $count = 0; $dim = (int) date('t', strtotime($payDate));
    for ($d = (($day - 1) % 7) + 1; $d <= $dim; $d += 7) $count++;
    return [$count, intdiv($day - 1, 7) + 1];
}

/**
 * This pay period's share of a monthly amount: 'spread' = month ÷ periods (last period takes what is left);
 * 'last' = everything on the last period. $already = amount of the same item already in other payrolls of the month.
 */
function gov_period_amount(float $monthly, string $frequency, string $payDate, string $mode, float $already): float
{
    [$n, $i] = gov_period_position($frequency, $payDate);
    $per = round($monthly / $n, 2);
    if ($mode === 'last') $amt = $i >= $n ? $monthly : 0.0;
    else $amt = $i >= $n ? round($monthly - $per * ($n - 1), 2) : $per;     // the last period takes exactly the rounding remainder
    return max(0.0, min($amt, round($monthly - $already, 2)));            // never more than the month still open
}

/** Amount of an item code already in OTHER released / approved payrolls of this employee in the pay date's month. */
function gov_already(int $employeeId, string $code, string $payDate, int $exceptRunId): float
{
    return (float) db_value("SELECT COALESCE(SUM(pi.amount), 0) FROM payroll_items pi JOIN payroll_employees pe ON pe.id = pi.payroll_employee_id
                             JOIN payroll_runs r ON r.id = pe.payroll_run_id JOIN payroll_periods p ON p.id = r.payroll_period_id
                             WHERE pe.employee_id = ? AND pi.code = ? AND r.id <> ? AND r.status IN ('approved','finalized')
                               AND YEAR(p.pay_date) = YEAR(?) AND MONTH(p.pay_date) = MONTH(?)", [$employeeId, $code, $exceptRunId, $payDate, $payDate]);
}

/** Does this employment type carry government contributions? */
function gov_applies(int $companyId, string $employmentType): bool
{
    gov_schema();
    $v = db_value('SELECT gov_contributions FROM employment_types WHERE company_id = ? AND code = ?', [$companyId, $employmentType]);
    if ($v === null) return $employmentType !== 'independent_contractor';
    return (bool) (int) $v;
}
