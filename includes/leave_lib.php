<?php
/**
 * Leave: types (leave_types), credits (leave_ledger), applications (leave_applications + leave_application_days).
 *
 * Credits per employee, type and year come from leave_ledger:
 *   beginning, earned, adjustment (+/-), used (-, posted on approval), reversal (+, cancelled approved leave),
 *   expired, converted.  Ending balance = sum of all entries.  Pending = days in pending applications.
 *   Available = ending - pending.
 * Types with annual_credits = NULL (e.g. maternity) are granted per occurrence: no balance check,
 * only the maximum days per filing.
 */

require_once __DIR__ . '/org_lib.php';

// Philippine defaults, loaded once per company (HR can edit them in Leave setup)
const DEFAULT_LEAVE_TYPES = [
    // code, name, paid, statutory, annual credits, attachment after N days (0 = always, null = never), max per filing, min service months, convertible, gender
    ['VL',   'Vacation Leave',                        1, 0, 10,   null, null, 0,  1, null],
    ['SL',   'Sick Leave',                            1, 0, 10,   2,    null, 0,  1, null],
    ['EL',   'Emergency Leave',                       1, 0, 3,    null, 3,    0,  0, null],
    ['SIL',  'Service Incentive Leave',               1, 1, 5,    null, null, 12, 1, null],
    ['ML',   'Maternity Leave (RA 11210)',            1, 1, null, 0,    105,  0,  0, 'female'],
    ['PL',   'Paternity Leave (RA 8187)',             1, 1, null, 0,    7,    0,  0, 'male'],
    ['SPL',  'Solo Parent Leave (RA 11861)',          1, 1, 7,    0,    null, 6,  0, null],
    ['SLW',  'Special Leave for Women (RA 9710)',     1, 1, null, 0,    60,   6,  0, 'female'],
    ['VAWC', 'VAWC Leave (RA 9262)',                  1, 1, 10,   0,    null, 0,  0, 'female'],
    ['CSL',  'Company-Specific Leave (e.g. Birthday)', 1, 0, 1,   null, 1,    0,  0, null],
];

/** Codes that blackout periods never block (sickness, emergencies, statutory leave). */
const BLACKOUT_EXEMPT_CODES = ['SL', 'EL'];

function seed_leave_types(int $companyId): int
{
    $n = 0;
    foreach (DEFAULT_LEAVE_TYPES as [$code, $name, $paid, $stat, $credits, $attach, $max, $months, $conv, $gender]) {
        $stmt = db()->prepare('INSERT IGNORE INTO leave_types (company_id, code, name, is_paid, is_statutory, annual_credits,
            accrual_method, requires_attachment_after_days, max_days_per_filing, min_service_months, is_convertible, gender_restriction)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $accrual = $credits === null ? 'none' : 'annual';
        $stmt->bind_param('issiidsddiis', $companyId, $code, $name, $paid, $stat, $credits, $accrual, $attach, $max, $months, $conv, $gender);
        $stmt->execute();
        $n += $stmt->affected_rows;
        $stmt->close();
    }
    return $n;
}

function leave_types_for(int $companyId): array
{
    $stmt = db()->prepare('SELECT * FROM leave_types WHERE company_id = ? ORDER BY is_statutory, name');
    $stmt->bind_param('i', $companyId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    if (!$rows) {
        seed_leave_types($companyId);
        return leave_types_for($companyId);
    }
    return $rows;
}

function leave_type(int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM leave_types WHERE id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

function leave_type_applies(array $type, array $emp): bool
{
    return !$type['gender_restriction'] || $type['gender_restriction'] === $emp['sex'];
}

/**
 * Leave rule of the employee's employment type (Job descriptions → Employment types):
 * ['eligible' => earns credits, 'rate' => percent of the yearly credits, 'name' => type name].
 */
function leave_employment_rule(array $emp): array
{
    static $cache = [];
    $cid = (int) $emp['company_id'];
    $cache[$cid] ??= org_employment_types($cid);
    $t = $cache[$cid][$emp['employment_type']] ?? null;
    if (!$t) return ['eligible' => true, 'rate' => 100.0, 'name' => (string) $emp['employment_type']];
    return ['eligible' => (bool) (int) $t['leave_eligible'], 'rate' => (float) $t['leave_credit_rate'], 'name' => (string) $t['name']];
}

function service_months(array $emp, string $onDate): int
{
    if (!$emp['date_hired']) return 0;
    $d = (new DateTime($emp['date_hired']))->diff(new DateTime($onDate));
    return $d->invert ? 0 : $d->y * 12 + $d->m;
}

/** Balance of one type for one year. */
function leave_balance(int $employeeId, array $type, int $year): array
{
    $typeId = (int) $type['id'];
    $b = ['beginning' => 0.0, 'earned' => 0.0, 'used' => 0.0, 'adjustment' => 0.0, 'expired' => 0.0,
          'converted' => 0.0, 'reversal' => 0.0, 'pending' => 0.0, 'approved' => 0.0];
    $stmt = db()->prepare('SELECT entry_type, SUM(days) FROM leave_ledger WHERE employee_id = ? AND leave_type_id = ? AND leave_year = ? GROUP BY entry_type');
    $stmt->bind_param('iii', $employeeId, $typeId, $year);
    $stmt->execute();
    $hasLedger = false;
    foreach ($stmt->get_result()->fetch_all(MYSQLI_NUM) as [$entry, $sum]) { $b[$entry] = (float) $sum; $hasLedger = true; }
    $stmt->close();
    $stmt = db()->prepare("SELECT status, SUM(days_requested) FROM leave_applications
                           WHERE employee_id = ? AND leave_type_id = ? AND YEAR(date_from) = ? AND status IN ('pending','approved') GROUP BY status");
    $stmt->bind_param('iii', $employeeId, $typeId, $year);
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_NUM) as [$status, $sum]) $b[$status] = (float) $sum;
    $stmt->close();
    $b['ending'] = $b['beginning'] + $b['earned'] + $b['used'] + $b['adjustment'] + $b['expired'] + $b['converted'] + $b['reversal'];
    $b['used'] = -$b['used'] - $b['reversal'];                   // shown as a positive number of days taken
    $b['tracked'] = $type['annual_credits'] !== null || $hasLedger;
    $b['available'] = $b['ending'] - $b['pending'];
    return $b;
}

/** Validates an application. Returns [clean, errors, preview]. */
function validate_leave(array $emp, array $in, bool $hasAttachment, ?int $excludeId = null): array
{
    $e = [];
    $type = $in['leave_type_id'] ? leave_type((int) $in['leave_type_id']) : null;
    if (!$type || (int) $type['company_id'] !== (int) $emp['company_id']) $e['leave_type_id'] = 'Choose the leave type.';
    elseif (!leave_type_applies($type, $emp)) $e['leave_type_id'] = $type['name'] . ' is only for ' . $type['gender_restriction'] . ' employees.';

    $from = valid_date($in['date_from']);
    $to = valid_date($in['date_to'] !== '' ? $in['date_to'] : $in['date_from']);
    if (!$from) $e['date_from'] = 'Enter the first day of leave.';
    if (!$to) $e['date_to'] = 'Enter the last day of leave.';
    if ($from && $to && $to < $from) $e['date_to'] = 'The last day cannot be before the first day.';
    if ($from && $from > date('Y-m-d', strtotime('+1 year'))) $e['date_from'] = 'Leave can be filed up to one year ahead.';
    if ($from && $to && (strtotime($to) - strtotime($from)) / 86400 > 180) $e['date_to'] = 'One application can cover at most 180 calendar days.';
    if ($in['is_half_day'] && $from && $to && $from !== $to) $e['is_half_day'] = 'A half day must be a single date.';
    if (trim($in['reason']) === '') $e['reason'] = 'Enter the reason for the leave.';

    $preview = ['days' => [], 'skipped' => [], 'count' => 0.0, 'balance' => null, 'type' => $type];
    if (!$e && $type) {
        $list = leave_day_list($emp, $from, $to, (bool) $in['is_half_day']);
        $preview['days'] = $list['days'];
        $preview['skipped'] = $list['skipped'];
        $preview['count'] = array_sum(array_column($list['days'], 'fraction'));
        if ($preview['count'] <= 0) {
            $e['date_from'] = 'These dates fall only on rest days or holidays, so there is nothing to file.';
        }

        // Overlap with another pending/approved leave
        if (!$e) {
            $dates = array_column($list['days'], 'date');
            $place = implode(',', array_fill(0, count($dates), '?'));
            $sql = "SELECT d.leave_date, t.name FROM leave_application_days d
                    JOIN leave_applications a ON a.id = d.leave_application_id JOIN leave_types t ON t.id = a.leave_type_id
                    WHERE d.employee_id = ? AND a.status IN ('pending','approved') AND a.id <> ? AND d.leave_date IN ($place) LIMIT 1";
            $stmt = db()->prepare($sql);
            $ex = $excludeId ?? 0;
            $empId = (int) $emp['id'];
            $stmt->bind_param('ii' . str_repeat('s', count($dates)), $empId, $ex, ...$dates);
            $stmt->execute();
            $clash = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($clash) $e['date_from'] = 'Overlaps your ' . $clash['name'] . ' on ' . fmt_date($clash['leave_date']) . '.';
        }

        // Blackout periods (company-wide, or for the employee's department/branch)
        if (!$e && !$type['is_statutory'] && !in_array($type['code'], BLACKOUT_EXEMPT_CODES, true)) {
            $stmt = db()->prepare('SELECT * FROM leave_blackout_periods WHERE company_id = ? AND date_from <= ? AND date_to >= ?
                                   AND (org_unit_id IS NULL OR org_unit_id IN (?, ?)) LIMIT 1');
            $cid = (int) $emp['company_id'];
            $org = (int) ($emp['org_unit_id'] ?? 0);
            $br = (int) ($emp['branch_id'] ?? 0);
            $stmt->bind_param('issii', $cid, $to, $from, $org, $br);
            $stmt->execute();
            $bo = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($bo) $e['date_from'] = 'Blackout period ' . fmt_date($bo['date_from']) . ' to ' . fmt_date($bo['date_to']) . ($bo['reason'] ? ' (' . $bo['reason'] . ')' : '') . '. Only sick, emergency and statutory leave can be filed.';
        }

        if (!$e && (int) $type['min_service_months'] > 0 && service_months($emp, $from) < (int) $type['min_service_months']) {
            $e['leave_type_id'] = $type['name'] . ' needs ' . $type['min_service_months'] . ' months of service.';
        }
        if (!$e && $type['max_days_per_filing'] !== null && $preview['count'] > (float) $type['max_days_per_filing']) {
            $e['date_to'] = $type['name'] . ' allows at most ' . rtrim(rtrim($type['max_days_per_filing'], '0'), '.') . ' days per application.';
        }

        // Balance
        $bal = leave_balance((int) $emp['id'], $type, (int) substr($from, 0, 4));
        if ($excludeId) {
            $stmt = db()->prepare("SELECT days_requested FROM leave_applications WHERE id = ? AND status = 'pending'");
            $stmt->bind_param('i', $excludeId);
            $stmt->execute();
            $own = (float) ($stmt->get_result()->fetch_row()[0] ?? 0);
            $stmt->close();
            $bal['pending'] -= $own;
            $bal['available'] += $own;
        }
        $preview['balance'] = $bal;
        if (!$e && $bal['tracked'] && $preview['count'] > $bal['available'] + 0.0001) {
            $e['leave_type_id'] = 'Insufficient leave balance: ' . rtrim(rtrim(number_format($bal['available'], 2), '0'), '.') . ' day(s) available, '
                                . rtrim(rtrim(number_format($preview['count'], 2), '0'), '.') . ' requested.';
        }

        // Attachment (0 = always required, N = required when more than N days)
        $after = $type['requires_attachment_after_days'];
        if (!$e && $after !== null && $preview['count'] > (float) $after && !$hasAttachment) {
            $e['attachment'] = (float) $after == 0.0
                ? $type['name'] . ' needs a supporting document.'
                : $type['name'] . ' of more than ' . rtrim(rtrim($after, '0'), '.') . ' day(s) needs a supporting document (e.g. medical certificate).';
        }
    }
    $clean = ['leave_type_id' => $type ? (int) $type['id'] : null, 'date_from' => $from, 'date_to' => $to,
              'is_half_day' => (int) (bool) $in['is_half_day'], 'reason' => trim($in['reason'])];
    return [$clean, $e, $preview];
}

function leave_application(int $id): ?array
{
    $stmt = db()->prepare('SELECT a.*, t.name AS type_name, t.code AS type_code, t.annual_credits,
                                  e.first_name, e.last_name, e.employee_no, e.company_id AS emp_company
                           FROM leave_applications a JOIN leave_types t ON t.id = a.leave_type_id
                           JOIN employees e ON e.id = a.employee_id WHERE a.id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/** Called when the approval chain finishes. Posts "used" to the ledger for credit-tracked leave. */
function leave_finalize(int $applicationId, string $status, int $userId): void
{
    $db = db();
    $app = leave_application($applicationId);
    $stmt = $db->prepare('UPDATE leave_applications SET status = ? WHERE id = ?');
    $stmt->bind_param('si', $status, $applicationId);
    $stmt->execute();
    $stmt->close();
    if ($status === 'approved') {
        $days = -1 * (float) $app['days_requested'];
        $year = (int) substr($app['date_from'], 0, 4);
        $cid = (int) $app['company_id'];
        $eid = (int) $app['employee_id'];
        $tid = (int) $app['leave_type_id'];
        $remarks = 'Approved leave ' . $app['date_from'] . ' to ' . $app['date_to'];
        $stmt = $db->prepare("INSERT INTO leave_ledger (company_id, employee_id, leave_type_id, leave_year, entry_type, days, leave_application_id, remarks, created_by)
                              VALUES (?, ?, ?, ?, 'used', ?, ?, ?, ?)");
        $stmt->bind_param('iiiidisi', $cid, $eid, $tid, $year, $days, $applicationId, $remarks, $userId);
        $stmt->execute();
        $stmt->close();
    }
}

/** Cancelling an approved leave gives the days back (ledger "reversal"). */
function leave_reverse(int $applicationId, int $userId, string $why): void
{
    $app = leave_application($applicationId);
    $days = (float) $app['days_requested'];
    $year = (int) substr($app['date_from'], 0, 4);
    $cid = (int) $app['company_id'];
    $eid = (int) $app['employee_id'];
    $tid = (int) $app['leave_type_id'];
    $stmt = db()->prepare("INSERT INTO leave_ledger (company_id, employee_id, leave_type_id, leave_year, entry_type, days, leave_application_id, remarks, created_by)
                           VALUES (?, ?, ?, ?, 'reversal', ?, ?, ?, ?)");
    $stmt->bind_param('iiiidisi', $cid, $eid, $tid, $year, $days, $applicationId, $why, $userId);
    $stmt->execute();
    $stmt->close();
}

/**
 * Posts a year's credits to every eligible active employee.
 *   annual  — the full yearly credits once ("earned" entry), if none were posted yet for that year.
 *   monthly — yearly credits ÷ 12 for each month reached so far (whole year for past years);
 *             running it again tops up only the months added since.
 * Returns the number of ledger entries posted.
 */
function grant_annual_credits(int $companyId, int $year, int $userId, ?array $onlyEmployeeIds = null): int
{
    $types = array_filter(leave_types_for($companyId), fn ($t) => $t['annual_credits'] !== null && $t['accrual_method'] !== 'none');
    $stmt = db()->prepare("SELECT * FROM employees WHERE company_id = ? AND deleted_at IS NULL AND employment_status IN ('active','on_leave')");
    $stmt->bind_param('i', $companyId);
    $stmt->execute();
    $emps = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $thisYear = (int) date('Y');
    if ($year > $thisYear) $monthsReached = 0;
    elseif ($year < $thisYear) $monthsReached = 12;
    else $monthsReached = (int) date('n');
    $asOf = $year < $thisYear ? "$year-12-31" : date('Y-m-d');
    $n = 0;
    if ($onlyEmployeeIds !== null) {
        $keep = array_flip(array_map('intval', $onlyEmployeeIds));
        $emps = array_filter($emps, fn ($e) => isset($keep[(int) $e['id']]));
    }
    foreach ($emps as $emp) {
        // Employment type rule: some types earn no credits; part-time and similar earn a share (credit rate %)
        $rule = leave_employment_rule($emp);
        if (!$rule['eligible'] || $rule['rate'] <= 0) continue;
        $share = $rule['rate'] / 100;
        foreach ($types as $t) {
            if (!leave_type_applies($t, $emp) || service_months($emp, $asOf) < (int) $t['min_service_months']) continue;
            $eid = (int) $emp['id'];
            $tid = (int) $t['id'];
            $stmt = db()->prepare("SELECT COUNT(*), COALESCE(SUM(days), 0) FROM leave_ledger WHERE employee_id = ? AND leave_type_id = ? AND leave_year = ? AND entry_type = 'earned'");
            $stmt->bind_param('iii', $eid, $tid, $year);
            $stmt->execute();
            [$entries, $earned] = $stmt->get_result()->fetch_row();
            $stmt->close();
            if ($t['accrual_method'] === 'monthly') {
                // Months the employee was employed in that year, up to the months reached so far
                $hired = $emp['date_hired'] ?: "$year-01-01";
                $startMonth = substr($hired, 0, 4) == (string) $year ? (int) substr($hired, 5, 2) : (substr($hired, 0, 4) > (string) $year ? 13 : 1);
                $months = max(0, $monthsReached - $startMonth + 1);
                $due = round((float) $t['annual_credits'] * $share * $months / 12 * 2) / 2;      // nearest half day
                $days = round($due - (float) $earned, 2);
                if ($days <= 0) continue;
                $remarks = "Monthly credits $year ($months of 12 months)";
            } else {
                if ((int) $entries > 0) continue;
                $days = round((float) $t['annual_credits'] * $share * 2) / 2;
                if ($days <= 0) continue;
                $remarks = "Annual credits $year";
            }
            if ($rule['rate'] < 100) $remarks .= ' · ' . rtrim(rtrim(number_format($rule['rate'], 2), '0'), '.') . '% for ' . $rule['name'];
            $stmt = db()->prepare("INSERT INTO leave_ledger (company_id, employee_id, leave_type_id, leave_year, entry_type, days, remarks, created_by)
                                   VALUES (?, ?, ?, ?, 'earned', ?, ?, ?)");
            $stmt->bind_param('iiiidsi', $companyId, $eid, $tid, $year, $days, $remarks, $userId);
            $stmt->execute();
            $stmt->close();
            $n++;
        }
    }
    return $n;
}

function fmt_days(float $d): string
{
    return rtrim(rtrim(number_format($d, 2), '0'), '.');
}
