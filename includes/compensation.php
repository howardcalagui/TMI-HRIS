<?php
require_once __DIR__ . '/gov_rates_lib.php';
/**
 * Compensation for one employee, using the tables in database/04_compensation_tables.sql:
 *   Employee_Compensation  salary rate, one row per version (newest IsActive = 1)
 *   Employee_Allowances    any number of allowances; removed ones get IsActive = 0
 *   Employee_Deductions    SSS, PhilHealth, Pag-IBIG, Withholding Tax + other authorized deductions
 *
 * Used by register_employee.php (Salary Rate, Allowances and Deductions tabs, and the profile).
 */

const ALLOWANCE_TYPES       = ['Transportation', 'Meal', 'Communication', 'Position', 'Other'];
const ALLOWANCE_FREQUENCIES = ['Monthly', 'Semi-Monthly', 'Daily'];
// Form key => [DeductionType stored, DeductionCategory]
const STATUTORY_DEDUCTIONS = [
    'sss'        => ['SSS', 'Statutory'],
    'philhealth' => ['PhilHealth', 'Statutory'],
    'pagibig'    => ['Pag-IBIG', 'Statutory'],
    'wtax'       => ['Withholding Tax', 'Tax'],
];
const RATE_FACTORS = [
    261 => '261 days: 5-day work week',
    313 => '313 days: 6-day work week',
    365 => '365 days: paid every day, incl. rest days',
];
const MAX_ALLOWANCE_ROWS = 30;
const MAX_OTHER_DEDUCTION_ROWS = 20;

// ---------------------------------------------------------------------
//  Parsing helpers
// ---------------------------------------------------------------------

/** "15,000.5" -> "15000.50". Returns [value|null, error|null]. Blank = [null, null]. */
function parse_money($raw): array
{
    $v = trim(str_replace([',', '₱', 'PHP', ' '], '', (string) $raw));
    if ($v === '') return [null, null];
    if (!preg_match('/^\d{1,8}(\.\d{1,2})?$/', $v)) return [null, 'Enter an amount like 15000 or 15000.50.'];
    return [number_format((float) $v, 2, '.', ''), null];
}

function parse_percent($raw): array
{
    $v = trim(str_replace(['%', ' '], '', (string) $raw));
    if ($v === '') return [null, null];
    if (!preg_match('/^\d{1,3}(\.\d{1,2})?$/', $v) || (float) $v > 100) return [null, 'Enter a percentage from 0 to 100.'];
    return [number_format((float) $v, 2, '.', ''), null];
}

function peso(?string $amount): string
{
    return $amount === null ? '—' : '₱' . number_format((float) $amount, 2);
}

// ---------------------------------------------------------------------
//  Load / defaults
// ---------------------------------------------------------------------

/** Empty compensation for a new employee: no salary yet, the four statutory deductions on. */
function comp_blank(string $dateHired = ''): array
{
    $stat = [];
    foreach (STATUTORY_DEDUCTIONS as $key => $_) {
        $stat[$key] = ['DeductionID' => null, 'FixedAmount' => null, 'PercentageRate' => null, 'IsActive' => 1];
    }
    return [
        'salary' => ['CompensationID' => null, 'BasicSalary' => '', 'MonthlyRate' => '', 'DailyRate' => '', 'HourlyRate' => '',
                     'SalaryGrade' => '', 'SalaryStep' => '', 'PayBasis' => 'monthly', 'PayFrequency' => 'semi_monthly', 'EffectiveDate' => $dateHired ?: date('Y-m-d')],
        'allowances' => [],
        'statutory'  => $stat,
        'other'      => [],
    ];
}

/** Current compensation of an employee in the same shape as the form. */
function comp_load(int $employeeId): array
{
    $db = db();
    $c = comp_blank();
    $c['salary']['EffectiveDate'] = '';

    $stmt = $db->prepare('SELECT * FROM Employee_Compensation WHERE EmployeeID = ? AND IsActive = 1
                          ORDER BY EffectiveDate DESC, CompensationID DESC LIMIT 1');
    $stmt->bind_param('i', $employeeId);
    $stmt->execute();
    if ($row = $stmt->get_result()->fetch_assoc()) {
        $c['salary'] = $row;
        $c['salary']['SalaryGrade'] = (string) $row['SalaryGrade'];
        $c['salary']['SalaryStep'] = (string) $row['SalaryStep'];
    }
    $stmt->close();

    $stmt = $db->prepare('SELECT * FROM Employee_Allowances WHERE EmployeeID = ? AND IsActive = 1 ORDER BY AllowanceID');
    $stmt->bind_param('i', $employeeId);
    $stmt->execute();
    $c['allowances'] = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    // Statutory: the latest row of each type (active or not, so "not applicable" is remembered)
    $stmt = $db->prepare('SELECT * FROM Employee_Deductions WHERE EmployeeID = ? ORDER BY DeductionID');
    $stmt->bind_param('i', $employeeId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $byType = [];
    foreach (STATUTORY_DEDUCTIONS as $key => [$type]) $byType[strtolower($type)] = $key;
    $c['other'] = [];
    $seenStat = [];
    foreach ($rows as $r) {
        $key = $byType[strtolower($r['DeductionType'])] ?? null;
        if ($key) {
            $c['statutory'][$key] = $r;
            $seenStat[$key] = true;
        } elseif ((int) $r['IsActive'] === 1) {
            $c['other'][] = $r;
        }
    }
    // Statutory types never saved for this employee are shown as "not set up" (off)
    foreach (STATUTORY_DEDUCTIONS as $key => $_) {
        if (empty($seenStat[$key])) $c['statutory'][$key]['IsActive'] = $rows ? 0 : 1;
    }
    $c['history'] = comp_history($employeeId);
    return $c;
}

function comp_history(int $employeeId): array
{
    $stmt = db()->prepare('SELECT * FROM Employee_Compensation WHERE EmployeeID = ? ORDER BY EffectiveDate DESC, CompensationID DESC');
    $stmt->bind_param('i', $employeeId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

// ---------------------------------------------------------------------
//  Read + validate the posted tabs
// ---------------------------------------------------------------------

function comp_read(): array
{
    $s = (array) ($_POST['salary'] ?? []);
    $c = [
        'salary' => [
            'BasicSalary' => (string) ($s['BasicSalary'] ?? ''), 'MonthlyRate' => (string) ($s['MonthlyRate'] ?? ''),
            'DailyRate' => (string) ($s['DailyRate'] ?? ''), 'HourlyRate' => (string) ($s['HourlyRate'] ?? ''),
            'SalaryGrade' => limit_text(trim((string) ($s['SalaryGrade'] ?? '')), 50),
            'SalaryStep' => limit_text(trim((string) ($s['SalaryStep'] ?? '')), 50),
            'EffectiveDate' => trim((string) ($s['EffectiveDate'] ?? '')),
        ],
        'allowances' => [], 'statutory' => [], 'other' => [],
    ];
    foreach (array_slice((array) ($_POST['allow'] ?? []), 0, MAX_ALLOWANCE_ROWS) as $a) {
        $a = (array) $a;
        $c['allowances'][] = [
            'AllowanceID' => (int) ($a['AllowanceID'] ?? 0) ?: null,
            'AllowanceType' => trim((string) ($a['AllowanceType'] ?? '')),
            'AllowanceName' => limit_text(trim((string) ($a['AllowanceName'] ?? '')), 100),
            'Amount' => (string) ($a['Amount'] ?? ''),
            'Frequency' => trim((string) ($a['Frequency'] ?? 'Monthly')),
            'IsTaxable' => !empty($a['IsTaxable']) ? 1 : 0,
        ];
    }
    foreach (STATUTORY_DEDUCTIONS as $key => $_) {
        $d = (array) ($_POST['stat'][$key] ?? []);
        $c['statutory'][$key] = [
            'FixedAmount' => (string) ($d['FixedAmount'] ?? ''), 'PercentageRate' => (string) ($d['PercentageRate'] ?? ''),
            'IsActive' => !empty($d['IsActive']) ? 1 : 0,
        ];
    }
    foreach (array_slice((array) ($_POST['other'] ?? []), 0, MAX_OTHER_DEDUCTION_ROWS) as $d) {
        $d = (array) $d;
        $c['other'][] = [
            'DeductionID' => (int) ($d['DeductionID'] ?? 0) ?: null,
            'DeductionType' => limit_text(trim((string) ($d['DeductionType'] ?? '')), 50),
            'FixedAmount' => (string) ($d['FixedAmount'] ?? ''), 'PercentageRate' => (string) ($d['PercentageRate'] ?? ''),
        ];
    }
    return $c;
}

/**
 * Returns [clean, errors]. Error keys: salary.Field, allow.N.Field, stat.key, other.N.Field
 * $current = comp_load() result when editing, null when registering.
 */
function comp_validate(array $c, string $dateHired, ?array $current): array
{
    $e = [];

    // ----- Salary rate -----
    $s = $c['salary'];
    $amounts = [];
    foreach (['BasicSalary', 'MonthlyRate', 'DailyRate', 'HourlyRate'] as $f) {
        [$amounts[$f], $err] = parse_money($s[$f]);
        if ($err) $e["salary.$f"] = $err;
    }
    $anySalary = array_filter($amounts, fn ($v) => $v !== null) || $s['SalaryGrade'] !== '' || $s['SalaryStep'] !== '';
    $hasCurrent = $current && !empty($current['salary']['CompensationID']);
    $c['salary_action'] = 'none';

    if (!$anySalary && !$hasCurrent && !array_filter(array_keys($e), fn ($k) => str_starts_with($k, 'salary.'))) {
        $c['salary'] = null;                                   // salary can be added later
    } else {
        foreach (['BasicSalary' => 'basic salary', 'MonthlyRate' => 'monthly rate', 'DailyRate' => 'daily rate', 'HourlyRate' => 'hourly rate'] as $f => $label) {
            if (!isset($e["salary.$f"]) && ($amounts[$f] === null || (float) $amounts[$f] <= 0)) $e["salary.$f"] = "Enter the $label.";
        }
        if (!isset($e['salary.DailyRate']) && !isset($e['salary.MonthlyRate']) && $amounts['DailyRate'] !== null && $amounts['MonthlyRate'] !== null
            && (float) $amounts['DailyRate'] > (float) $amounts['MonthlyRate']) {
            $e['salary.DailyRate'] = 'The daily rate is higher than the monthly rate. Check the amounts.';
        }
        if (!isset($e['salary.HourlyRate']) && !isset($e['salary.DailyRate']) && $amounts['HourlyRate'] !== null && $amounts['DailyRate'] !== null
            && (float) $amounts['HourlyRate'] > (float) $amounts['DailyRate']) {
            $e['salary.HourlyRate'] = 'The hourly rate is higher than the daily rate. Check the amounts.';
        }
        $date = valid_date($s['EffectiveDate']);
        if ($date === null) {
            $e['salary.EffectiveDate'] = 'Enter the date this rate takes effect.';
        } elseif ($dateHired !== '' && valid_date($dateHired) && $date < $dateHired) {
            $e['salary.EffectiveDate'] = 'The rate cannot take effect before the date hired.';
        }
        $c['salary'] = $amounts + ['SalaryGrade' => $s['SalaryGrade'] ?: null, 'SalaryStep' => $s['SalaryStep'] ?: null, 'EffectiveDate' => $date,
                                   'PayBasis' => ($s['PayBasis'] ?? '') === 'daily' ? 'daily' : 'monthly',
                                   'PayFrequency' => isset(PAY_FREQUENCIES[$s['PayFrequency'] ?? '']) ? $s['PayFrequency'] : 'semi_monthly'];

        if ($hasCurrent && !isset($e['salary.EffectiveDate'])) {
            $cur = $current['salary'];
            $same = true;
            foreach (['BasicSalary', 'MonthlyRate', 'DailyRate', 'HourlyRate'] as $f) {
                if (number_format((float) $cur[$f], 2, '.', '') !== $amounts[$f]) $same = false;
            }
            if ((string) $cur['SalaryGrade'] !== (string) $c['salary']['SalaryGrade'] || (string) $cur['SalaryStep'] !== (string) $c['salary']['SalaryStep']) $same = false;
            if (($cur['PayBasis'] ?? 'monthly') !== $c['salary']['PayBasis']) $same = false;
            if (($cur['PayFrequency'] ?? 'semi_monthly') !== $c['salary']['PayFrequency']) $same = false;
            if ($same && $date === $cur['EffectiveDate']) {
                $c['salary_action'] = 'none';
            } elseif ($date < $cur['EffectiveDate']) {
                $e['salary.EffectiveDate'] = 'A salary change must take effect on or after the current rate (' . date('M j, Y', strtotime($cur['EffectiveDate'])) . '). To correct the current rate, keep that date.';
            } else {
                $c['salary_action'] = $date === $cur['EffectiveDate'] ? 'correct' : 'new_version';
            }
        } elseif (!$hasCurrent) {
            $c['salary_action'] = 'insert';
        }
    }

    // ----- Allowances -----
    $currentAllowIds = array_map(fn ($a) => (int) $a['AllowanceID'], $current['allowances'] ?? []);
    $clean = [];
    foreach ($c['allowances'] as $i => $a) {
        if ($a['AllowanceType'] === '' && $a['AllowanceName'] === '' && trim($a['Amount']) === '' && !$a['AllowanceID']) continue;
        if (!in_array($a['AllowanceType'], ALLOWANCE_TYPES, true)) $e["allow.$i.AllowanceType"] = 'Choose the allowance type.';
        if ($a['AllowanceType'] === 'Other' && $a['AllowanceName'] === '') $e["allow.$i.AllowanceName"] = 'Name this allowance.';
        [$amt, $err] = parse_money($a['Amount']);
        if ($err) $e["allow.$i.Amount"] = $err;
        elseif ($amt === null || (float) $amt <= 0) $e["allow.$i.Amount"] = 'Enter the amount.';
        if (!in_array($a['Frequency'], ALLOWANCE_FREQUENCIES, true)) $e["allow.$i.Frequency"] = 'Choose how often it is paid.';
        if ($a['AllowanceID'] && !in_array($a['AllowanceID'], $currentAllowIds, true)) $a['AllowanceID'] = null;  // not this employee's row
        $a['Amount'] = $amt ?? $a['Amount'];
        $a['_row'] = $i;
        $clean[] = $a;
    }
    $c['allowances'] = $clean;

    // ----- Statutory and tax deductions -----
    foreach (STATUTORY_DEDUCTIONS as $key => [$type]) {
        $d = $c['statutory'][$key];
        [$fixed, $err1] = parse_money($d['FixedAmount']);
        [$pct, $err2] = parse_percent($d['PercentageRate']);
        if ($err1 || $err2) $e["stat.$key"] = $err1 ?: $err2;
        elseif ($fixed !== null && $pct !== null) $e["stat.$key"] = "Use a fixed amount or a percentage for $type, not both.";
        $c['statutory'][$key] = ['FixedAmount' => $fixed ?? ($err1 ? $d['FixedAmount'] : null), 'PercentageRate' => $pct ?? ($err2 ? $d['PercentageRate'] : null), 'IsActive' => $d['IsActive']];
    }

    // ----- Other authorized deductions -----
    $reserved = array_map(fn ($s) => strtolower($s[0]), STATUTORY_DEDUCTIONS);
    $currentOtherIds = array_map(fn ($d) => (int) $d['DeductionID'], $current['other'] ?? []);
    $names = [];
    $clean = [];
    foreach ($c['other'] as $i => $d) {
        if ($d['DeductionType'] === '' && trim($d['FixedAmount']) === '' && trim($d['PercentageRate']) === '' && !$d['DeductionID']) continue;
        if ($d['DeductionType'] === '') $e["other.$i.DeductionType"] = 'Name the deduction, e.g. Uniform or Cooperative.';
        elseif (in_array(strtolower($d['DeductionType']), $reserved, true)) $e["other.$i.DeductionType"] = 'Set this in the government contributions above.';
        elseif (isset($names[strtolower($d['DeductionType'])])) $e["other.$i.DeductionType"] = 'This deduction is listed twice.';
        $names[strtolower($d['DeductionType'])] = true;
        [$fixed, $err1] = parse_money($d['FixedAmount']);
        [$pct, $err2] = parse_percent($d['PercentageRate']);
        if ($err1 || $err2) $e["other.$i.Amount"] = $err1 ?: $err2;
        elseif ($fixed === null && $pct === null) $e["other.$i.Amount"] = 'Enter a fixed amount or a percentage.';
        elseif ($fixed !== null && $pct !== null) $e["other.$i.Amount"] = 'Use a fixed amount or a percentage, not both.';
        if ($d['DeductionID'] && !in_array($d['DeductionID'], $currentOtherIds, true)) $d['DeductionID'] = null;
        $clean[] = ['DeductionID' => $d['DeductionID'], 'DeductionType' => $d['DeductionType'],
                    'FixedAmount' => $fixed ?? ($err1 ? $d['FixedAmount'] : null), 'PercentageRate' => $pct ?? ($err2 ? $d['PercentageRate'] : null), '_row' => $i];
    }
    $c['other'] = $clean;

    return [$c, $e];
}

// ---------------------------------------------------------------------
//  Save (call inside the caller's transaction). Returns a summary for the audit log.
// ---------------------------------------------------------------------

function comp_save(int $employeeId, array $c, ?array $current): array
{
    gov_schema();                                   // Employee_Compensation.PayBasis
    $db = db();
    $log = [];

    // ----- Salary: new rows for changes, older rows kept with IsActive = 0 -----
    $s = $c['salary'];
    if ($s && in_array($c['salary_action'], ['insert', 'new_version'], true)) {
        if ($c['salary_action'] === 'new_version') {
            $stmt = $db->prepare('UPDATE Employee_Compensation SET IsActive = 0 WHERE EmployeeID = ? AND IsActive = 1');
            $stmt->bind_param('i', $employeeId); $stmt->execute(); $stmt->close();
        }
        $stmt = $db->prepare('INSERT INTO Employee_Compensation
            (EmployeeID, BasicSalary, MonthlyRate, DailyRate, HourlyRate, SalaryGrade, SalaryStep, EffectiveDate, IsActive)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)');
        $stmt->bind_param('isssssss', $employeeId, $s['BasicSalary'], $s['MonthlyRate'], $s['DailyRate'], $s['HourlyRate'],
                          $s['SalaryGrade'], $s['SalaryStep'], $s['EffectiveDate']);
        $stmt->execute(); $newCompId = (int) $db->insert_id; $stmt->close();
        db_exec('UPDATE Employee_Compensation SET PayBasis = ?, PayFrequency = ? WHERE CompensationID = ?', [$s['PayBasis'] ?? 'monthly', $s['PayFrequency'] ?? 'semi_monthly', $newCompId]);
        $log['salary'] = ['from' => $current['salary']['CompensationID'] ?? null ? array_intersect_key($current['salary'], $s) : null, 'to' => $s,
                          'change' => $c['salary_action'] === 'insert' ? 'first rate' : 'new rate from ' . $s['EffectiveDate']];
    } elseif ($s && $c['salary_action'] === 'correct') {
        $id = (int) $current['salary']['CompensationID'];
        $stmt = $db->prepare('UPDATE Employee_Compensation SET BasicSalary = ?, MonthlyRate = ?, DailyRate = ?, HourlyRate = ?,
                              SalaryGrade = ?, SalaryStep = ? WHERE CompensationID = ?');
        $stmt->bind_param('ssssssi', $s['BasicSalary'], $s['MonthlyRate'], $s['DailyRate'], $s['HourlyRate'], $s['SalaryGrade'], $s['SalaryStep'], $id);
        $stmt->execute(); $stmt->close();
        db_exec('UPDATE Employee_Compensation SET PayBasis = ?, PayFrequency = ? WHERE CompensationID = ?', [$s['PayBasis'] ?? 'monthly', $s['PayFrequency'] ?? 'semi_monthly', $id]);
        $log['salary'] = ['from' => array_intersect_key($current['salary'], $s), 'to' => $s, 'change' => 'corrected current rate'];
    }

    // ----- Allowances -----
    $kept = [];
    foreach ($c['allowances'] as $a) {
        $name = $a['AllowanceName'] !== '' ? $a['AllowanceName'] : null;
        if ($a['AllowanceID']) {
            $id = (int) $a['AllowanceID'];
            $kept[] = $id;
            $stmt = $db->prepare('UPDATE Employee_Allowances SET AllowanceType = ?, AllowanceName = ?, Amount = ?, Frequency = ?, IsTaxable = ?
                                  WHERE AllowanceID = ? AND EmployeeID = ?');
            $stmt->bind_param('ssssiii', $a['AllowanceType'], $name, $a['Amount'], $a['Frequency'], $a['IsTaxable'], $id, $employeeId);
            $stmt->execute();
            if ($stmt->affected_rows > 0) $log['allowances_changed'][] = $a['AllowanceType'] . ($name ? " ($name)" : '');
            $stmt->close();
        } else {
            $stmt = $db->prepare('INSERT INTO Employee_Allowances (EmployeeID, AllowanceType, AllowanceName, Amount, Frequency, IsTaxable, IsActive)
                                  VALUES (?, ?, ?, ?, ?, ?, 1)');
            $stmt->bind_param('issssi', $employeeId, $a['AllowanceType'], $name, $a['Amount'], $a['Frequency'], $a['IsTaxable']);
            $stmt->execute(); $stmt->close();
            $log['allowances_added'][] = $a['AllowanceType'] . ($name ? " ($name)" : '') . ' ' . $a['Amount'] . ' ' . $a['Frequency'];
        }
    }
    foreach ($current['allowances'] ?? [] as $old) {
        if (!in_array((int) $old['AllowanceID'], $kept, true)) {
            $id = (int) $old['AllowanceID'];
            $stmt = $db->prepare('UPDATE Employee_Allowances SET IsActive = 0 WHERE AllowanceID = ? AND EmployeeID = ?');
            $stmt->bind_param('ii', $id, $employeeId); $stmt->execute(); $stmt->close();
            $log['allowances_removed'][] = $old['AllowanceType'] . ($old['AllowanceName'] ? " ({$old['AllowanceName']})" : '');
        }
    }

    // ----- Statutory and tax deductions: one row per type -----
    foreach (STATUTORY_DEDUCTIONS as $key => [$type, $category]) {
        $d = $c['statutory'][$key];
        $existingId = (int) ($current['statutory'][$key]['DeductionID'] ?? 0);
        if ($existingId) {
            $stmt = $db->prepare('UPDATE Employee_Deductions SET DeductionCategory = ?, FixedAmount = ?, PercentageRate = ?, IsActive = ?
                                  WHERE DeductionID = ? AND EmployeeID = ?');
            $stmt->bind_param('sssiii', $category, $d['FixedAmount'], $d['PercentageRate'], $d['IsActive'], $existingId, $employeeId);
            $stmt->execute();
            if ($stmt->affected_rows > 0) $log['deductions_changed'][] = $type . ($d['IsActive'] ? '' : ' (off)');
            $stmt->close();
        } else {
            $stmt = $db->prepare('INSERT INTO Employee_Deductions (EmployeeID, DeductionCategory, DeductionType, FixedAmount, PercentageRate, IsActive)
                                  VALUES (?, ?, ?, ?, ?, ?)');
            $stmt->bind_param('issssi', $employeeId, $category, $type, $d['FixedAmount'], $d['PercentageRate'], $d['IsActive']);
            $stmt->execute(); $stmt->close();
        }
    }

    // ----- Other authorized deductions -----
    $kept = [];
    foreach ($c['other'] as $d) {
        if ($d['DeductionID']) {
            $id = (int) $d['DeductionID'];
            $kept[] = $id;
            $stmt = $db->prepare("UPDATE Employee_Deductions SET DeductionType = ?, FixedAmount = ?, PercentageRate = ?
                                  WHERE DeductionID = ? AND EmployeeID = ? AND DeductionCategory = 'Other'");
            $stmt->bind_param('sssii', $d['DeductionType'], $d['FixedAmount'], $d['PercentageRate'], $id, $employeeId);
            $stmt->execute();
            if ($stmt->affected_rows > 0) $log['deductions_changed'][] = $d['DeductionType'];
            $stmt->close();
        } else {
            $stmt = $db->prepare("INSERT INTO Employee_Deductions (EmployeeID, DeductionCategory, DeductionType, FixedAmount, PercentageRate, IsActive)
                                  VALUES (?, 'Other', ?, ?, ?, 1)");
            $stmt->bind_param('isss', $employeeId, $d['DeductionType'], $d['FixedAmount'], $d['PercentageRate']);
            $stmt->execute(); $stmt->close();
            $log['deductions_added'][] = $d['DeductionType'];
        }
    }
    foreach ($current['other'] ?? [] as $old) {
        if (!in_array((int) $old['DeductionID'], $kept, true)) {
            $id = (int) $old['DeductionID'];
            $stmt = $db->prepare('UPDATE Employee_Deductions SET IsActive = 0 WHERE DeductionID = ? AND EmployeeID = ?');
            $stmt->bind_param('ii', $id, $employeeId); $stmt->execute(); $stmt->close();
            $log['deductions_removed'][] = $old['DeductionType'];
        }
    }
    return $log;
}

// ---------------------------------------------------------------------
//  Tab panels (HTML)
// ---------------------------------------------------------------------

function comp_err(array $errors, string $key): string
{
    return isset($errors[$key]) ? '<span class="field__error" id="err-' . e(str_replace('.', '-', $key)) . '">' . e($errors[$key]) . '</span>' : '';
}
function comp_aria(array $errors, string $key): string
{
    return isset($errors[$key]) ? ' aria-invalid="true" aria-describedby="err-' . e(str_replace('.', '-', $key)) . '"' : '';
}
function comp_val($v): string
{
    return e($v === null ? '' : (string) $v);
}

/** Error count per tab, for the red badges. */
function comp_tab_errors(array $errors): array
{
    $n = ['employee' => 0, 'salary' => 0, 'allowances' => 0, 'deductions' => 0];
    foreach (array_keys($errors) as $k) {
        if ($k === '_') continue;
        if (str_starts_with($k, 'salary.')) $n['salary']++;
        elseif (str_starts_with($k, 'allow.')) $n['allowances']++;
        elseif (str_starts_with($k, 'stat.') || str_starts_with($k, 'other.')) $n['deductions']++;
        else $n['employee']++;
    }
    return $n;
}

function render_salary_panel(array $c, array $err, bool $isEdit): void
{
    $s = $c['salary'] ?? comp_blank()['salary'];
    $cur = $isEdit && !empty($c['current_salary']['CompensationID']) ? $c['current_salary'] : null;
    ?>
    <fieldset class="panel form-section">
      <legend>Salary rate</legend>
      <?php if ($cur): ?>
        <p class="note">Current rate since <?= e(date('F j, Y', strtotime($cur['EffectiveDate']))) ?>: <?= e(peso($cur['BasicSalary'])) ?> basic.
          Changing the amounts with a <strong>later effective date</strong> saves a new rate and keeps this one in the history.
          Keeping the same date corrects the current rate.</p>
      <?php else: ?>
        <p class="note">Optional at registration. Leave the amounts blank to add the salary later.</p>
      <?php endif; ?>

      <div class="rate-helper" data-rate-helper>
        <label class="field">
          <span class="field__label">Basic salary is a</span>
          <select class="input" id="rate_basis">
            <option value="monthly">Monthly salary (monthly-paid)</option>
            <option value="daily">Daily wage (daily-paid)</option>
          </select>
        </label>
        <label class="field">
          <span class="field__label">Working days per year</span>
          <select class="input" id="rate_factor">
            <?php foreach (RATE_FACTORS as $f => $label): ?><option value="<?= $f ?>"><?= e($label) ?></option><?php endforeach; ?>
          </select>
        </label>
        <label class="field">
          <span class="field__label">Hours per day</span>
          <input class="input" id="rate_hours" type="number" value="8" min="1" max="24" step="0.5">
        </label>
        <button type="button" class="btn btn--ghost btn--sm" id="rate_compute">Compute rates</button>
      </div>
      <p class="field__hint rate-hint">Rates fill in from the basic salary: daily = monthly × 12 ÷ working days; hourly = daily ÷ hours.
        You can still type your own figures. These helper settings are not saved.</p>

      <div class="form-grid form-grid--4">
        <?php foreach (['BasicSalary' => 'Basic salary', 'MonthlyRate' => 'Monthly rate', 'DailyRate' => 'Daily rate', 'HourlyRate' => 'Hourly rate'] as $f => $label): ?>
        <label class="field">
          <span class="field__label"><?= $label ?></span>
          <span class="money"><span aria-hidden="true">₱</span>
            <input class="input" name="salary[<?= $f ?>]" id="salary_<?= $f ?>" value="<?= comp_val($s[$f]) ?>" inputmode="decimal" autocomplete="off" placeholder="0.00"<?= comp_aria($err, "salary.$f") ?>></span>
          <?= comp_err($err, "salary.$f") ?>
        </label>
        <?php endforeach; ?>
        <label class="field">
          <span class="field__label">Pay basis</span>
          <select class="input" name="salary[PayBasis]"><?= ui_options(['monthly' => 'Monthly-paid (fixed salary)', 'daily' => 'Daily-paid (days worked × daily rate)'], (string) ($s['PayBasis'] ?? 'monthly')) ?></select>
          <span class="field__hint">Daily-paid: basic pay = days worked × daily rate; contributions use daily rate × the factor in Government contribution rates.</span>
        </label>
        <label class="field">
          <span class="field__label">Pay frequency (payroll)</span>
          <select class="input" name="salary[PayFrequency]"><?= ui_options(PAY_FREQUENCIES, (string) ($s['PayFrequency'] ?? 'semi_monthly')) ?></select>
          <span class="field__hint">Which payroll pays this person: weekly, every 15 days (1–15, 16–end of month) or monthly.</span>
        </label>
        <label class="field">
          <span class="field__label">Salary grade</span>
          <input class="input" name="salary[SalaryGrade]" value="<?= comp_val($s['SalaryGrade']) ?>" maxlength="50" placeholder="e.g. SG-11">
        </label>
        <label class="field">
          <span class="field__label">Salary step</span>
          <input class="input" name="salary[SalaryStep]" value="<?= comp_val($s['SalaryStep']) ?>" maxlength="50" placeholder="e.g. Step 2">
        </label>
        <label class="field">
          <span class="field__label">Effective date</span>
          <input class="input" type="date" name="salary[EffectiveDate]" id="salary_EffectiveDate" value="<?= comp_val($s['EffectiveDate']) ?>"<?= comp_aria($err, 'salary.EffectiveDate') ?>>
          <?= comp_err($err, 'salary.EffectiveDate') ?>
        </label>
      </div>

      <?php if (!empty($c['history']) && count($c['history']) > 1): ?>
        <h3 class="subhead">Salary history</h3>
        <?php render_salary_history($c['history']); ?>
      <?php endif; ?>
    </fieldset>
    <?php
}

function render_salary_history(array $history): void
{
    ?>
    <div class="table-wrap">
      <table class="data data--compact">
        <thead><tr><th scope="col">Effective</th><th scope="col">Basic</th><th scope="col">Monthly</th><th scope="col">Daily</th><th scope="col">Hourly</th><th scope="col">Grade / step</th><th scope="col">Status</th></tr></thead>
        <tbody>
        <?php foreach ($history as $h): ?>
          <tr>
            <td><?= e(date('M j, Y', strtotime($h['EffectiveDate']))) ?></td>
            <td><?= e(peso($h['BasicSalary'])) ?></td><td><?= e(peso($h['MonthlyRate'])) ?></td>
            <td><?= e(peso($h['DailyRate'])) ?></td><td><?= e(peso($h['HourlyRate'])) ?></td>
            <td><?= e(trim(($h['SalaryGrade'] ?? '') . ' ' . ($h['SalaryStep'] ?? '')) ?: '—') ?></td>
            <td><?php if ((int) $h['IsActive']): ?><span class="chip chip--enrolled"><?= $h['EffectiveDate'] > date('Y-m-d') ? 'Starts ' . e(date('M j', strtotime($h['EffectiveDate']))) : 'Current' ?></span><?php else: ?><span class="muted">Previous</span><?php endif; ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php
}

function allowance_row(int $i, array $a, array $err): string
{
    ob_start(); ?>
    <div class="dyn-row" data-row>
      <input type="hidden" name="allow[<?= $i ?>][AllowanceID]" value="<?= comp_val($a['AllowanceID'] ?? '') ?>">
      <label class="field">
        <span class="field__label">Type</span>
        <select class="input" name="allow[<?= $i ?>][AllowanceType]" data-allow-type<?= comp_aria($err, "allow.$i.AllowanceType") ?>>
          <option value="">Select</option>
          <?php foreach (ALLOWANCE_TYPES as $t): ?><option<?= ($a['AllowanceType'] ?? '') === $t ? ' selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?>
        </select>
        <?= comp_err($err, "allow.$i.AllowanceType") ?>
      </label>
      <label class="field">
        <span class="field__label">Name <span class="muted">(optional)</span></span>
        <input class="input" name="allow[<?= $i ?>][AllowanceName]" value="<?= comp_val($a['AllowanceName'] ?? '') ?>" maxlength="100" placeholder="e.g. Rice subsidy"<?= comp_aria($err, "allow.$i.AllowanceName") ?>>
        <?= comp_err($err, "allow.$i.AllowanceName") ?>
      </label>
      <label class="field">
        <span class="field__label">Amount</span>
        <span class="money"><span aria-hidden="true">₱</span><input class="input" name="allow[<?= $i ?>][Amount]" value="<?= comp_val($a['Amount'] ?? '') ?>" inputmode="decimal" placeholder="0.00" data-allow-amount<?= comp_aria($err, "allow.$i.Amount") ?>></span>
        <?= comp_err($err, "allow.$i.Amount") ?>
      </label>
      <label class="field">
        <span class="field__label">Frequency</span>
        <select class="input" name="allow[<?= $i ?>][Frequency]" data-allow-frequency>
          <?php foreach (ALLOWANCE_FREQUENCIES as $f): ?><option<?= ($a['Frequency'] ?? 'Monthly') === $f ? ' selected' : '' ?>><?= e($f) ?></option><?php endforeach; ?>
        </select>
      </label>
      <label class="check dyn-row__check"><input type="checkbox" name="allow[<?= $i ?>][IsTaxable]" value="1" data-allow-taxable<?= !empty($a['IsTaxable']) ? ' checked' : '' ?>> Taxable</label>
      <button type="button" class="btn btn--danger-ghost btn--sm dyn-row__remove" data-remove-row aria-label="Remove this allowance">Remove</button>
    </div>
    <?php return ob_get_clean();
}

function render_allowances_panel(array $c, array $err): void
{
    $rows = $c['allowances'];
    ?>
    <fieldset class="panel form-section">
      <legend>Allowances</legend>
      <p class="note">Add every recurring allowance. Mark it <strong>Taxable</strong> if it counts toward withholding tax
        (non-taxable de minimis benefits have limits; check with payroll).</p>
      <div class="dyn-list" id="allow_list" data-next-index="<?= count($rows) ? max(array_map(fn ($a) => (int) ($a['_row'] ?? 0), $rows)) + 1 + count($rows) : 0 ?>">
        <?php foreach ($rows as $i => $a): echo allowance_row((int) ($a['_row'] ?? $i), $a, $err); endforeach; ?>
      </div>
      <p class="empty-row" id="allow_empty"<?= $rows ? ' hidden' : '' ?>>No allowances yet.</p>
      <div class="dyn-foot">
        <button type="button" class="btn btn--ghost btn--sm" data-add-row="allow">+ Add allowance</button>
        <p class="total" id="allow_total" aria-live="polite"></p>
      </div>
      <template id="tpl_allow"><?= allowance_row(999999, [], []) ?></template>
    </fieldset>
    <?php
}

function other_deduction_row(int $i, array $d, array $err): string
{
    ob_start(); ?>
    <div class="dyn-row dyn-row--ded" data-row>
      <input type="hidden" name="other[<?= $i ?>][DeductionID]" value="<?= comp_val($d['DeductionID'] ?? '') ?>">
      <label class="field">
        <span class="field__label">Deduction</span>
        <input class="input" name="other[<?= $i ?>][DeductionType]" value="<?= comp_val($d['DeductionType'] ?? '') ?>" maxlength="50" placeholder="e.g. Uniform, Cooperative"<?= comp_aria($err, "other.$i.DeductionType") ?>>
        <?= comp_err($err, "other.$i.DeductionType") ?>
      </label>
      <label class="field">
        <span class="field__label">Fixed amount</span>
        <span class="money"><span aria-hidden="true">₱</span><input class="input" name="other[<?= $i ?>][FixedAmount]" value="<?= comp_val($d['FixedAmount'] ?? '') ?>" inputmode="decimal" placeholder="0.00"<?= comp_aria($err, "other.$i.Amount") ?>></span>
      </label>
      <label class="field">
        <span class="field__label">or Percentage</span>
        <span class="money money--pct"><input class="input" name="other[<?= $i ?>][PercentageRate]" value="<?= comp_val($d['PercentageRate'] ?? '') ?>" inputmode="decimal" placeholder="0.00"<?= comp_aria($err, "other.$i.Amount") ?>><span aria-hidden="true">%</span></span>
        <?= comp_err($err, "other.$i.Amount") ?>
      </label>
      <button type="button" class="btn btn--danger-ghost btn--sm dyn-row__remove" data-remove-row aria-label="Remove this deduction">Remove</button>
    </div>
    <?php return ob_get_clean();
}

function render_deductions_panel(array $c, array $err): void
{
    ?>
    <fieldset class="panel form-section">
      <legend>Government contributions and tax</legend>
      <p class="note">Leave the amount blank to let payroll compute it from the official SSS, PhilHealth, Pag-IBIG and BIR tables.
        Enter a fixed amount or percentage only to override it (for example a higher voluntary Pag-IBIG contribution).
        Untick a row if it does not apply to this employee.</p>
      <div class="stat-table" role="table" aria-label="Government contributions and tax">
        <div class="stat-row stat-row--head" role="row">
          <span role="columnheader">Applies</span><span role="columnheader">Deduction</span>
          <span role="columnheader">Fixed amount</span><span role="columnheader">or Percentage</span>
        </div>
        <?php foreach (STATUTORY_DEDUCTIONS as $key => [$type, $category]): $d = $c['statutory'][$key]; ?>
        <div class="stat-row<?= isset($err["stat.$key"]) ? ' has-error' : '' ?>" role="row" data-stat-row>
          <span role="cell"><input type="checkbox" name="stat[<?= $key ?>][IsActive]" value="1" id="stat_<?= $key ?>"<?= !empty($d['IsActive']) ? ' checked' : '' ?> data-stat-toggle></span>
          <label role="cell" for="stat_<?= $key ?>" class="stat-name"><?= e($type) ?> <span class="muted"><?= e($category) ?></span></label>
          <span role="cell" class="money"><span aria-hidden="true">₱</span><input class="input" name="stat[<?= $key ?>][FixedAmount]" value="<?= comp_val($d['FixedAmount']) ?>" inputmode="decimal" placeholder="Computed" aria-label="<?= e($type) ?> fixed amount"<?= comp_aria($err, "stat.$key") ?>></span>
          <span role="cell" class="money money--pct"><input class="input" name="stat[<?= $key ?>][PercentageRate]" value="<?= comp_val($d['PercentageRate']) ?>" inputmode="decimal" placeholder="Computed" aria-label="<?= e($type) ?> percentage"<?= comp_aria($err, "stat.$key") ?>><span aria-hidden="true">%</span></span>
          <?php if (isset($err["stat.$key"])): ?><span class="stat-error"><?= comp_err($err, "stat.$key") ?></span><?php endif; ?>
        </div>
        <?php endforeach; ?>
      </div>
    </fieldset>

    <fieldset class="panel form-section">
      <legend>Other authorized deductions</legend>
      <p class="note">Recurring deductions the employee has authorized in writing, such as uniform, cooperative or HMO dependents.
        Loans and cash advances belong in their own records.</p>
      <div class="dyn-list" id="other_list" data-next-index="<?= count($c['other']) ? max(array_map(fn ($d) => (int) ($d['_row'] ?? 0), $c['other'])) + 1 + count($c['other']) : 0 ?>">
        <?php foreach ($c['other'] as $i => $d): echo other_deduction_row((int) ($d['_row'] ?? $i), $d, $err); endforeach; ?>
      </div>
      <p class="empty-row" id="other_empty"<?= $c['other'] ? ' hidden' : '' ?>>No other deductions.</p>
      <div class="dyn-foot"><button type="button" class="btn btn--ghost btn--sm" data-add-row="other">+ Add deduction</button></div>
      <template id="tpl_other"><?= other_deduction_row(999999, [], []) ?></template>
    </fieldset>
    <?php
}

/** Read-only summary for the employee profile. */
function render_compensation_summary(int $employeeId, bool $canEdit): void
{
    $c = comp_load($employeeId);
    $s = $c['salary'];
    $edit = fn (string $tab) => $canEdit ? ' <a class="panel__link" href="register_employee.php?action=edit&id=' . $employeeId . '#tab-' . $tab . '">Edit</a>' : '';
    ?>
    <section class="panel comp-panel">
      <div class="panel__head"><h2>Salary rate</h2><?= $edit('salary') ?></div>
      <?php if (empty($s['CompensationID'])): ?>
        <p class="muted">No salary rate yet.</p>
      <?php else: ?>
        <dl class="rate-grid">
          <div><dt>Basic salary</dt><dd><?= e(peso($s['BasicSalary'])) ?></dd></div>
          <div><dt>Monthly rate</dt><dd><?= e(peso($s['MonthlyRate'])) ?></dd></div>
          <div><dt>Daily rate</dt><dd><?= e(peso($s['DailyRate'])) ?></dd></div>
          <div><dt>Hourly rate</dt><dd><?= e(peso($s['HourlyRate'])) ?></dd></div>
        </dl>
        <p class="muted small">Grade <?= e($s['SalaryGrade'] ?: '—') ?> · Step <?= e($s['SalaryStep'] ?: '—') ?> ·
          <?= $s['EffectiveDate'] > date('Y-m-d') ? 'Starts ' : 'Effective ' ?><?= e(date('M j, Y', strtotime($s['EffectiveDate']))) ?></p>
        <?php if (count($c['history']) > 1): ?>
          <details class="history"><summary>Salary history (<?= count($c['history']) ?>)</summary><?php render_salary_history($c['history']); ?></details>
        <?php endif; ?>
      <?php endif; ?>
    </section>

    <section class="panel">
      <div class="panel__head"><h2>Allowances</h2><?= $edit('allowances') ?></div>
      <?php if (!$c['allowances']): ?>
        <p class="muted">No allowances.</p>
      <?php else: ?>
        <ul class="line-list">
          <?php foreach ($c['allowances'] as $a): ?>
            <li><span><?= e($a['AllowanceType']) ?><?= $a['AllowanceName'] ? ' · ' . e($a['AllowanceName']) : '' ?>
              <?php if ((int) $a['IsTaxable']): ?><span class="chip chip--consent chip--xs">Taxable</span><?php endif; ?></span>
              <strong><?= e(peso($a['Amount'])) ?> <span class="muted"><?= e(strtolower($a['Frequency'])) ?></span></strong></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </section>

    <section class="panel">
      <div class="panel__head"><h2>Deductions</h2><?= $edit('deductions') ?></div>
      <ul class="line-list">
        <?php foreach (STATUTORY_DEDUCTIONS as $key => [$type]): $d = $c['statutory'][$key]; ?>
          <li><span><?= e($type) ?></span><strong><?php
            if (!(int) $d['IsActive']) echo '<span class="muted">Not applicable</span>';
            elseif ($d['FixedAmount'] !== null) echo e(peso($d['FixedAmount']));
            elseif ($d['PercentageRate'] !== null) echo e(rtrim(rtrim($d['PercentageRate'], '0'), '.')) . '%';
            else echo '<span class="muted">Computed from table</span>';
          ?></strong></li>
        <?php endforeach; ?>
        <?php foreach ($c['other'] as $d): ?>
          <li><span><?= e($d['DeductionType']) ?> <span class="muted">Other</span></span><strong><?= $d['FixedAmount'] !== null ? e(peso($d['FixedAmount'])) : e(rtrim(rtrim((string) $d['PercentageRate'], '0'), '.')) . '%' ?></strong></li>
        <?php endforeach; ?>
      </ul>
    </section>
    <?php
}
