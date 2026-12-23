<?php
/**
 * Work-time rules shared by Overtime and Leave:
 * company HR policy, rest days, holidays, day types, premium pay multipliers,
 * overtime computation (with night differential) and the list of counted leave days.
 */

const WEEKDAYS = ['mon' => 'Monday', 'tue' => 'Tuesday', 'wed' => 'Wednesday', 'thu' => 'Thursday',
                  'fri' => 'Friday', 'sat' => 'Saturday', 'sun' => 'Sunday'];

const DAY_TYPE_LABELS = [
    'regular' => 'Ordinary working day', 'rest_day' => 'Rest day',
    'special_holiday' => 'Special non-working day', 'special_holiday_rest_day' => 'Special day on a rest day',
    'regular_holiday' => 'Regular holiday', 'regular_holiday_rest_day' => 'Regular holiday on a rest day',
    'double_holiday' => 'Double holiday', 'double_holiday_rest_day' => 'Double holiday on a rest day',
];

// pay_rules codes per day type: [first 8 hours, beyond 8 hours]
const DAY_TYPE_RULES = [
    'regular' => [null, 'OT_REG'], 'rest_day' => ['RD', 'RD_OT'],
    'special_holiday' => ['SH', 'SH_OT'], 'special_holiday_rest_day' => ['SH_RD', 'SH_RD_OT'],
    'regular_holiday' => ['RH', 'RH_OT'], 'regular_holiday_rest_day' => ['RH_RD', 'RH_RD_OT'],
    'double_holiday' => ['DH', 'DH_OT'], 'double_holiday_rest_day' => ['DH_RD', 'DH_RD_OT'],
];

// Used only if a code is missing from pay_rules (same values 05_hr_modules.sql seeds)
const DEFAULT_PAY_RULES = [
    'OT_REG' => 1.25, 'RD' => 1.30, 'RD_OT' => 1.69, 'SH' => 1.30, 'SH_OT' => 1.69, 'SH_RD' => 1.50, 'SH_RD_OT' => 1.95,
    'RH' => 2.00, 'RH_OT' => 2.60, 'RH_RD' => 2.60, 'RH_RD_OT' => 3.38, 'DH' => 3.00, 'DH_OT' => 3.90,
    'DH_RD' => 3.90, 'DH_RD_OT' => 5.07, 'ND' => 0.10,
];

function hr_policy(int $companyId): array
{
    static $cache = [];
    if (isset($cache[$companyId])) return $cache[$companyId];
    $stmt = db()->prepare('SELECT * FROM hr_policies WHERE company_id = ?');
    $stmt->bind_param('i', $companyId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) {
        $stmt = db()->prepare('INSERT IGNORE INTO hr_policies (company_id) VALUES (?)');
        $stmt->bind_param('i', $companyId);
        $stmt->execute();
        $stmt->close();
        return hr_policy_reload($companyId, $cache);
    }
    $row['rest_day_keys'] = array_values(array_filter(explode(',', (string) $row['rest_days'])));
    return $cache[$companyId] = $row;
}

function hr_policy_reload(int $companyId, array &$cache): array
{
    $stmt = db()->prepare('SELECT * FROM hr_policies WHERE company_id = ?');
    $stmt->bind_param('i', $companyId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $row['rest_day_keys'] = array_values(array_filter(explode(',', (string) $row['rest_days'])));
    return $cache[$companyId] = $row;
}

function weekday_key(string $date): string
{
    return strtolower(date('D', strtotime($date)));
}

/** Rest day from the employee's schedule for that date, else the company's rest days. */
function is_rest_day(array $emp, string $date, array $policy): bool
{
    $stmt = db()->prepare('SELECT is_rest_day, shift_id FROM employee_schedules WHERE employee_id = ? AND work_date = ?');
    $empId = (int) $emp['id'];
    $stmt->bind_param('is', $empId, $date);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($row) return (bool) $row['is_rest_day'] || $row['shift_id'] === null;
    return in_array(weekday_key($date), $policy['rest_day_keys'], true);
}

/** Holidays that apply to this employee on this date (national, company, branch or department). */
function holidays_on(array $emp, string $date): array
{
    $companyId = (int) $emp['company_id'];
    $org = (int) ($emp['org_unit_id'] ?? 0);
    $branch = (int) ($emp['branch_id'] ?? 0);
    $stmt = db()->prepare("SELECT * FROM holidays WHERE holiday_date = ?
                           AND (company_id IS NULL OR company_id = ?)
                           AND (org_unit_id IS NULL OR org_unit_id IN (?, ?))
                           AND holiday_type <> 'special_working'");
    $stmt->bind_param('siii', $date, $companyId, $org, $branch);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/** ['type' => day type, 'rest' => bool, 'holiday' => first holiday row|null, 'holidays' => [...]] */
function day_info(array $emp, string $date, array $policy): array
{
    $rest = is_rest_day($emp, $date, $policy);
    $hols = holidays_on($emp, $date);
    $regular = count(array_filter($hols, fn ($h) => $h['holiday_type'] === 'regular'));
    $special = count(array_filter($hols, fn ($h) => in_array($h['holiday_type'], ['special_non_working', 'company', 'local'], true)));
    if ($regular >= 2)   $type = 'double_holiday';
    elseif ($regular)    $type = 'regular_holiday';
    elseif ($special)    $type = 'special_holiday';
    else                 $type = $rest ? 'rest_day' : 'regular';
    if ($rest && str_ends_with($type, 'holiday')) $type .= '_rest_day';
    usort($hols, fn ($a, $b) => ($a['holiday_type'] === 'regular' ? 0 : 1) <=> ($b['holiday_type'] === 'regular' ? 0 : 1));
    return ['type' => $type, 'rest' => $rest, 'holiday' => $hols[0] ?? null, 'holidays' => $hols];
}

function pay_multiplier(int $companyId, string $code, string $date): float
{
    static $cache = [];
    $key = "$companyId|$code|$date";
    if (isset($cache[$key])) return $cache[$key];
    $stmt = db()->prepare('SELECT multiplier FROM pay_rules WHERE company_id = ? AND rule_code = ? AND effective_from <= ?
                           AND (effective_to IS NULL OR effective_to >= ?) ORDER BY effective_from DESC LIMIT 1');
    $stmt->bind_param('isss', $companyId, $code, $date, $date);
    $stmt->execute();
    $v = $stmt->get_result()->fetch_row()[0] ?? null;
    $stmt->close();
    return $cache[$key] = $v !== null ? (float) $v : (float) (DEFAULT_PAY_RULES[$code] ?? 1.0);
}

/** Salary rate in force on a date (from the Salary Rate tab), using the version history. */
function compensation_on(int $employeeId, string $date): ?array
{
    $stmt = db()->prepare('SELECT * FROM Employee_Compensation WHERE EmployeeID = ? AND EffectiveDate <= ?
                           ORDER BY EffectiveDate DESC, CompensationID DESC LIMIT 1');
    $stmt->bind_param('is', $employeeId, $date);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/**
 * Splits overtime into the requested categories, minute by minute.
 * On rest days and holidays the first N hours (regular_hours_per_day) use the "first 8 hours" rate
 * and the rest the overtime rate; on ordinary days every minute is overtime.
 */
function compute_overtime(array $emp, string $workDate, string $startAt, int $countedMinutes): array
{
    $policy = hr_policy((int) $emp['company_id']);
    $day = day_info($emp, $workDate, $policy);
    [$firstCode, $excessCode] = DAY_TYPE_RULES[$day['type']];
    $companyId = (int) $emp['company_id'];
    $m1 = $firstCode ? pay_multiplier($companyId, $firstCode, $workDate) : null;
    $m2 = pay_multiplier($companyId, $excessCode, $workDate);
    $nd = pay_multiplier($companyId, 'ND', $workDate);

    $comp = compensation_on((int) $emp['id'], $workDate);
    $hourly = $comp ? (float) $comp['HourlyRate'] : null;

    $ndStart = (int) substr($policy['night_diff_start'], 0, 2) * 60 + (int) substr($policy['night_diff_start'], 3, 2);
    $ndEnd = (int) substr($policy['night_diff_end'], 0, 2) * 60 + (int) substr($policy['night_diff_end'], 3, 2);
    $firstLimit = (int) round((float) $policy['regular_hours_per_day'] * 60);

    $start = strtotime($startAt);
    $ndMinutes = 0;
    $pay = 0.0;
    for ($k = 0; $k < $countedMinutes; $k++) {
        $minuteOfDay = (int) date('G', $start + $k * 60) * 60 + (int) date('i', $start + $k * 60);
        $inNight = $ndStart > $ndEnd ? ($minuteOfDay >= $ndStart || $minuteOfDay < $ndEnd)
                                     : ($minuteOfDay >= $ndStart && $minuteOfDay < $ndEnd);
        $mult = ($m1 !== null && $k < $firstLimit) ? $m1 : $m2;
        if ($inNight) $ndMinutes++;
        if ($hourly !== null) {
            $pay += $hourly / 60 * $mult;
            if ($inNight) $pay += $hourly / 60 * $mult * $nd;
        }
    }

    $bucket = match (true) {
        $day['type'] === 'regular' => 'regular_ot_minutes',
        $day['type'] === 'rest_day' => 'rest_day_ot_minutes',
        str_starts_with($day['type'], 'special') => 'special_holiday_ot_minutes',
        default => 'holiday_ot_minutes',
    };
    $result = [
        'day_type' => $day['type'], 'holiday_id' => $day['holiday']['id'] ?? null,
        'holiday_name' => $day['holiday']['name'] ?? null,
        'compensation_id' => $comp ? (int) $comp['CompensationID'] : null, 'hourly_rate' => $hourly,
        'counted_minutes' => $countedMinutes,
        'regular_ot_minutes' => 0, 'rest_day_ot_minutes' => 0, 'holiday_ot_minutes' => 0, 'special_holiday_ot_minutes' => 0,
        'night_diff_minutes' => $ndMinutes,
        'first8_rule_code' => $firstCode, 'excess_rule_code' => $excessCode,
        'first8_multiplier' => $m1, 'excess_multiplier' => $m2, 'night_diff_rate' => $nd,
        'estimated_amount' => $hourly !== null ? round($pay, 2) : null,
    ];
    $result[$bucket] = $countedMinutes;
    return $result;
}

function save_overtime_computation(int $requestId, array $c): void
{
    $stmt = db()->prepare('INSERT INTO overtime_computations
        (overtime_request_id, day_type, holiday_id, compensation_id, hourly_rate, counted_minutes, regular_ot_minutes,
         rest_day_ot_minutes, holiday_ot_minutes, special_holiday_ot_minutes, night_diff_minutes, first8_rule_code,
         excess_rule_code, first8_multiplier, excess_multiplier, night_diff_rate, estimated_amount, computed_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE day_type = VALUES(day_type), holiday_id = VALUES(holiday_id), compensation_id = VALUES(compensation_id),
          hourly_rate = VALUES(hourly_rate), counted_minutes = VALUES(counted_minutes), regular_ot_minutes = VALUES(regular_ot_minutes),
          rest_day_ot_minutes = VALUES(rest_day_ot_minutes), holiday_ot_minutes = VALUES(holiday_ot_minutes),
          special_holiday_ot_minutes = VALUES(special_holiday_ot_minutes), night_diff_minutes = VALUES(night_diff_minutes),
          first8_rule_code = VALUES(first8_rule_code), excess_rule_code = VALUES(excess_rule_code),
          first8_multiplier = VALUES(first8_multiplier), excess_multiplier = VALUES(excess_multiplier),
          night_diff_rate = VALUES(night_diff_rate), estimated_amount = VALUES(estimated_amount), computed_at = NOW()');
    $stmt->bind_param('isiidiiiiiissdddd', $requestId, $c['day_type'], $c['holiday_id'], $c['compensation_id'], $c['hourly_rate'],
        $c['counted_minutes'], $c['regular_ot_minutes'], $c['rest_day_ot_minutes'], $c['holiday_ot_minutes'],
        $c['special_holiday_ot_minutes'], $c['night_diff_minutes'], $c['first8_rule_code'], $c['excess_rule_code'],
        $c['first8_multiplier'], $c['excess_multiplier'], $c['night_diff_rate'], $c['estimated_amount']);
    $stmt->execute();
    $stmt->close();
}

/**
 * Dates a leave counts, leaving out rest days and holidays.
 * Returns ['days' => [['date' => 'Y-m-d', 'fraction' => 1.0], ...], 'skipped' => ['Y-m-d' => 'Rest day' | holiday name]]
 */
function leave_day_list(array $emp, string $from, string $to, bool $halfDay): array
{
    $policy = hr_policy((int) $emp['company_id']);
    $days = [];
    $skipped = [];
    for ($d = $from; $d <= $to; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
        $hols = holidays_on($emp, $d);
        if ($hols) { $skipped[$d] = $hols[0]['name']; continue; }
        if (is_rest_day($emp, $d, $policy)) { $skipped[$d] = 'Rest day'; continue; }
        $days[] = ['date' => $d, 'fraction' => ($halfDay && $from === $to) ? 0.5 : 1.0];
    }
    return ['days' => $days, 'skipped' => $skipped];
}
