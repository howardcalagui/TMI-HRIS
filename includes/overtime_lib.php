<?php
/**
 * Overtime: requests (overtime_requests), computation (overtime_computations), alerts.
 * Approval: Supervisor -> Department head -> HR/Payroll (includes/approvals.php).
 */

const OT_MAX_MINUTES = 16 * 60;

/** Validates a request. Returns [clean, errors, preview computation|null]. */
function validate_overtime(array $emp, array $in, bool $canFileLate, ?int $excludeId = null): array
{
    $e = [];
    $policy = hr_policy((int) $emp['company_id']);
    $date = valid_date($in['work_date']);
    $start = valid_time($in['start_time']);
    $end = valid_time($in['end_time']);
    if (!$date) $e['work_date'] = 'Enter the date of the overtime.';
    if (!$start) $e['start_time'] = 'Enter the start time.';
    if (!$end) $e['end_time'] = 'Enter the end time.';
    if (trim($in['reason']) === '') $e['reason'] = 'Enter the reason for the overtime.';
    if (trim($in['work_performed']) === '') $e['work_performed'] = 'Describe the work done (or to be done).';

    $clean = null;
    $preview = null;
    if ($date && $start && $end) {
        $startAt = "$date $start:00";
        $endAt = "$date $end:00";
        if ($end <= $start) $endAt = date('Y-m-d H:i:s', strtotime($endAt . ' +1 day'));   // past midnight
        $minutes = (int) ((strtotime($endAt) - strtotime($startAt)) / 60);

        if ($minutes < (int) $policy['ot_min_minutes']) $e['end_time'] = 'Overtime must be at least ' . fmt_minutes((int) $policy['ot_min_minutes']) . '.';
        if ($minutes > OT_MAX_MINUTES) $e['end_time'] = 'One request can cover at most 16 hours.';
        if ($date > date('Y-m-d', strtotime('+31 days'))) $e['work_date'] = 'Overtime can be filed up to 31 days ahead.';
        $lateLimit = date('Y-m-d', strtotime('-' . (int) $policy['ot_late_filing_days'] . ' days'));
        if ($date < $lateLimit && !$canFileLate) {
            $e['work_date'] = 'Overtime must be filed within ' . (int) $policy['ot_late_filing_days'] . ' days. Ask HR to file it for you.';
        }
        if ($date < (string) $emp['date_hired']) $e['work_date'] = 'The date is before the employee was hired.';

        if (!$e) {
            $stmt = db()->prepare("SELECT work_date, start_at, end_at FROM overtime_requests
                                   WHERE employee_id = ? AND status IN ('pending','approved') AND id <> ? AND start_at < ? AND end_at > ? LIMIT 1");
            $empId = (int) $emp['id'];
            $ex = $excludeId ?? 0;
            $stmt->bind_param('iiss', $empId, $ex, $endAt, $startAt);
            $stmt->execute();
            $clash = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($clash) $e['start_time'] = 'Overlaps another overtime request (' . date('M j, g:i A', strtotime($clash['start_at'])) . ' to ' . date('g:i A', strtotime($clash['end_at'])) . ').';
        }
        if (!$e) {
            $stmt = db()->prepare("SELECT t.name FROM leave_application_days d JOIN leave_applications a ON a.id = d.leave_application_id
                                   JOIN leave_types t ON t.id = a.leave_type_id
                                   WHERE d.employee_id = ? AND d.leave_date = ? AND a.status = 'approved' AND d.day_fraction = 1.0 LIMIT 1");
            $empId = (int) $emp['id'];
            $stmt->bind_param('is', $empId, $date);
            $stmt->execute();
            $leave = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($leave) $e['work_date'] = 'The employee is on approved ' . $leave['name'] . ' that day.';
        }
        $clean = ['work_date' => $date, 'start_at' => $startAt, 'end_at' => $endAt, 'minutes' => $minutes,
                  'reason' => trim($in['reason']), 'work_performed' => trim($in['work_performed']),
                  'is_pre_approved' => (int) (time() < strtotime($startAt))];
        if (!$e) $preview = compute_overtime($emp, $date, $startAt, $minutes);
    }
    return [$clean, $e, $preview];
}

function overtime_request(int $id): ?array
{
    $stmt = db()->prepare('SELECT o.*, e.first_name, e.last_name, e.employee_no FROM overtime_requests o
                           JOIN employees e ON e.id = o.employee_id WHERE o.id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

function overtime_computation(int $id): ?array
{
    $stmt = db()->prepare('SELECT c.*, h.name AS holiday_name FROM overtime_computations c LEFT JOIN holidays h ON h.id = c.holiday_id
                           WHERE c.overtime_request_id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/** End of the approval chain: set status; when approved, recompute with the approved minutes. */
function overtime_finalize(int $id, string $status): void
{
    $ot = overtime_request($id);
    $approved = $status === 'approved' ? (int) ($ot['approved_minutes'] ?? $ot['requested_minutes']) : null;
    $stmt = db()->prepare('UPDATE overtime_requests SET status = ?, approved_minutes = ? WHERE id = ?');
    $stmt->bind_param('sii', $status, $approved, $id);
    $stmt->execute();
    $stmt->close();
    if ($status === 'approved') {
        $emp = db()->query('SELECT * FROM employees WHERE id = ' . (int) $ot['employee_id'])->fetch_assoc();
        save_overtime_computation($id, compute_overtime($emp, $ot['work_date'], $ot['start_at'], $approved));
    }
    // The day's time record pays overtime worked only up to what is approved: refresh it
    require_once __DIR__ . '/attendance_lib.php';
    $emp ??= db()->query('SELECT * FROM employees WHERE id = ' . (int) $ot['employee_id'])->fetch_assoc();
    if ($emp) att_recompute_day($emp, $ot['work_date']);
}

/**
 * Alerts for the companies the user manages, around a date range.
 *  excessive   - over the daily, weekly (Mon-Sun) or monthly limits (pending + approved)
 *  unapproved  - attendance shows work past the schedule but no approved overtime (daily_time_records)
 *  no_prior    - filed after the overtime started
 *  missing     - still waiting for approval after the overdue hours, or the date has passed
 */
function overtime_alerts(string $from, string $to): array
{
    $db = db();
    $cf = company_filter('o.company_id');
    $alerts = ['excessive' => [], 'unapproved' => [], 'no_prior' => [], 'missing' => []];

    $rows = db_rows("SELECT o.*, e.first_name, e.last_name, e.employee_no, p.ot_max_daily_minutes, p.ot_max_weekly_minutes,
                            p.ot_max_monthly_minutes, p.approval_overdue_hours
                     FROM overtime_requests o JOIN employees e ON e.id = o.employee_id
                     LEFT JOIN hr_policies p ON p.company_id = o.company_id
                     WHERE o.status IN ('pending','approved') AND $cf
                       AND o.work_date BETWEEN ? - INTERVAL 31 DAY AND ?
                     ORDER BY o.work_date", [$from, $to]);

    $week = [];
    $month = [];
    foreach ($rows as $r) {
        $m = (int) ($r['approved_minutes'] ?? $r['requested_minutes']);
        $name = $r['last_name'] . ', ' . $r['first_name'];
        $wk = date('o-W', strtotime($r['work_date']));
        $mo = substr($r['work_date'], 0, 7);
        $week[$r['employee_id']][$wk]['minutes'] = ($week[$r['employee_id']][$wk]['minutes'] ?? 0) + $m;
        $week[$r['employee_id']][$wk]['row'] = $r;
        $month[$r['employee_id']][$mo]['minutes'] = ($month[$r['employee_id']][$mo]['minutes'] ?? 0) + $m;
        $month[$r['employee_id']][$mo]['row'] = $r;
        if ($r['work_date'] < $from || $r['work_date'] > $to) continue;

        if ($m > (int) ($r['ot_max_daily_minutes'] ?? 240)) {
            $alerts['excessive'][] = ['id' => $r['id'], 'name' => $name, 'detail' => fmt_minutes($m) . ' on ' . fmt_date($r['work_date']) . ' (daily limit ' . fmt_minutes((int) $r['ot_max_daily_minutes']) . ')'];
        }
        if (!(int) $r['is_pre_approved']) {
            $alerts['no_prior'][] = ['id' => $r['id'], 'name' => $name, 'detail' => 'Filed ' . date('M j, g:i A', strtotime($r['created_at'])) . ' for overtime that started ' . date('M j, g:i A', strtotime($r['start_at']))];
        }
        if ($r['status'] === 'pending') {
            $hours = (time() - strtotime($r['created_at'])) / 3600;
            $overdue = (int) ($r['approval_overdue_hours'] ?? 48);
            if ($hours > $overdue || $r['work_date'] < date('Y-m-d')) {
                $alerts['missing'][] = ['id' => $r['id'], 'name' => $name, 'detail' => 'Waiting ' . (int) floor($hours) . 'h for approval' . ($r['work_date'] < date('Y-m-d') ? '; the date has passed' : '')];
            }
        }
    }
    foreach ($week as $byWeek) foreach ($byWeek as $wk => $w) {
        $r = $w['row'];
        if ($r['work_date'] >= $from && $r['work_date'] <= $to && $w['minutes'] > (int) ($r['ot_max_weekly_minutes'] ?? 720)) {
            $alerts['excessive'][] = ['id' => $r['id'], 'name' => $r['last_name'] . ', ' . $r['first_name'], 'detail' => fmt_minutes($w['minutes']) . ' in week ' . $wk . ' (weekly limit ' . fmt_minutes((int) $r['ot_max_weekly_minutes']) . ')'];
        }
    }
    foreach ($month as $byMonth) foreach ($byMonth as $mo => $w) {
        $r = $w['row'];
        if ($r['work_date'] >= $from && $r['work_date'] <= $to && $w['minutes'] > (int) ($r['ot_max_monthly_minutes'] ?? 2400)) {
            $alerts['excessive'][] = ['id' => $r['id'], 'name' => $r['last_name'] . ', ' . $r['first_name'], 'detail' => fmt_minutes($w['minutes']) . ' in ' . date('F Y', strtotime($mo . '-01')) . ' (monthly limit ' . fmt_minutes((int) $r['ot_max_monthly_minutes']) . ')'];
        }
    }

    // Worked past the schedule with no approved overtime (needs attendance records)
    $cfd = company_filter('d.company_id');
    $stmt = $db->prepare("SELECT d.*, e.first_name, e.last_name, TIMESTAMPDIFF(MINUTE, d.scheduled_out, d.actual_out) AS extra
                          FROM daily_time_records d JOIN employees e ON e.id = d.employee_id
                          LEFT JOIN hr_policies p ON p.company_id = d.company_id
                          WHERE $cfd AND d.work_date BETWEEN ? AND ? AND d.actual_out IS NOT NULL AND d.scheduled_out IS NOT NULL
                            AND TIMESTAMPDIFF(MINUTE, d.scheduled_out, d.actual_out) >= COALESCE(p.ot_min_minutes, 30)
                            AND NOT EXISTS (SELECT 1 FROM overtime_requests o WHERE o.employee_id = d.employee_id
                                            AND o.work_date = d.work_date AND o.status = 'approved')");
    $stmt->bind_param('ss', $from, $to);
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $d) {
        $alerts['unapproved'][] = ['id' => null, 'name' => $d['last_name'] . ', ' . $d['first_name'],
            'detail' => 'Clocked out ' . fmt_minutes((int) $d['extra']) . ' after schedule on ' . fmt_date($d['work_date']) . ' with no approved overtime'];
    }
    $stmt->close();
    return $alerts;
}
