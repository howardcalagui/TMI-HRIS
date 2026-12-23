<?php
/**
 * Attendance exceptions — sections 18 (geofencing exception workflow) and 20 (attendance approval workflow).
 *
 * Detected automatically from the attendance records of finished days (exc_detect: daily tasks + when the page opens):
 *   location   punch outside the work site, no GPS (GPS disabled), poor GPS accuracy, unauthorized / mismatched location,
 *              face not matched or not detected (the punch is "flagged")
 *   missing    missing time log (no time-out)              late        late arrival (AM or PM)
 *   undertime  undertime                                    absence     absent / half day on a working day
 *   overtime   overtime rendered without approval          schedule    punches on a rest day or with no schedule
 *
 * Workflow
 *   location: the employee is asked to explain at once → employee explanation → supervisor review (endorse / reject) → HR approval.
 *             HR approves → the punch becomes valid; HR rejects → the punch is "rejected" and no longer counts.
 *   others:   the supervisor (or HR) can Approve (accept / excuse), Reject, Request explanation, Correct time / add manual log,
 *             or Escalate to HR (HR then approves or rejects).
 * Every manual adjustment is written to time_corrections (original time, revised time, reason, requested by, approved by, date/time)
 * and to the audit log; payroll-locked days cannot be corrected.
 */

require_once __DIR__ . '/attendance_lib.php';
require_once __DIR__ . '/notify.php';

const EXC_TYPES = ['location' => 'Location / verification', 'missing' => 'Missing time log', 'late' => 'Late', 'undertime' => 'Undertime',
                   'absence' => 'Absence', 'overtime' => 'Unapproved overtime', 'schedule' => 'Schedule discrepancy'];
const EXC_STATUS = ['open' => ['For supervisor action', 'consent'], 'explanation_requested' => ['Waiting for explanation', 'processing'],
                    'explained' => ['Explained · for review', 'ready'], 'escalated' => ['Escalated to HR', 'processing'],
                    'approved' => ['Approved', 'enrolled'], 'rejected' => ['Rejected', 'deleted'], 'corrected' => ['Corrected', 'enrolled']];
const EXC_OPEN = ['open', 'explanation_requested', 'explained', 'escalated'];
const EXC_DETECT_DAYS = 14;          // how far back detection looks (finished days only)

function exc_schema(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        db()->query("CREATE TABLE IF NOT EXISTS attendance_exceptions (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            company_id BIGINT UNSIGNED NOT NULL,
            employee_id BIGINT UNSIGNED NOT NULL,
            work_date DATE NOT NULL,
            exc_type VARCHAR(20) NOT NULL,
            punch_id BIGINT UNSIGNED NULL,
            details VARCHAR(500) NOT NULL,
            minutes INT NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'open',
            explanation TEXT NULL, explained_at DATETIME NULL,
            requested_by BIGINT UNSIGNED NULL, requested_at DATETIME NULL,
            supervisor_decision VARCHAR(20) NULL, supervisor_remarks VARCHAR(1000) NULL, supervisor_by BIGINT UNSIGNED NULL, supervisor_at DATETIME NULL,
            escalated_by BIGINT UNSIGNED NULL, escalated_at DATETIME NULL,
            hr_decision VARCHAR(20) NULL, hr_remarks VARCHAR(1000) NULL, hr_by BIGINT UNSIGNED NULL, hr_at DATETIME NULL,
            correction_id BIGINT UNSIGNED NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_exc (employee_id, work_date, exc_type, punch_id),
            INDEX (company_id, status),
            CONSTRAINT fk_att_exc_emp FOREIGN KEY (employee_id) REFERENCES employees(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('exc_schema: ' . $e->getMessage());
    }
}

/** Reasons a punch was flagged (readable). */
function exc_punch_reasons(array $p): array
{
    $why = [];
    if (($p['verification_result'] ?? '') === 'no_match') $why[] = 'face did not match';
    if (($p['verification_result'] ?? '') === 'no_face') $why[] = 'no face detected';
    if ($p['latitude'] === null && empty($p['device_id'])) $why[] = 'GPS disabled / no location';
    elseif ($p['gps_accuracy_m'] !== null && (float) $p['gps_accuracy_m'] > ATT_MAX_ACCURACY_M) $why[] = 'poor GPS accuracy (' . round((float) $p['gps_accuracy_m']) . ' m)';
    if ($p['within_geofence'] !== null && !(int) $p['within_geofence']) $why[] = 'outside the approved work location' . ($p['distance_from_site_m'] !== null ? ' (' . round((float) $p['distance_from_site_m']) . ' m away)' : '');
    if (in_array($p['liveness_result'] ?? null, ['failed', 'missing'], true)) $why[] = 'liveness not confirmed (possible photo or screen)';
    return $why ?: ['flagged for review'];
}

/**
 * Detects exceptions of finished days (today excluded) for active employees. Idempotent: an exception is created once per
 * employee, day, type (and punch). Location exceptions immediately ask the employee for an explanation.
 */
function exc_detect(int $days = EXC_DETECT_DAYS): int
{
    exc_schema();
    $to = date('Y-m-d', strtotime('-1 day'));
    $from = date('Y-m-d', strtotime("-$days day"));
    $n = 0;
    // Active employees: all companies when run by the daily task (no user), else the signed-in user's companies
    $scope = (PHP_SAPI === 'cli' || !current_user()) ? '1 = 1' : company_filter('company_id');
    $ids = array_map('intval', array_column(db_rows("SELECT id FROM employees WHERE deleted_at IS NULL AND employment_status IN ('active','on_leave') AND $scope"), 'id'));
    if (!$ids) return 0;
    $emps = att_employees($ids);
    if (!$emps) return 0;
    foreach (att_days($emps, $from, $to, true) as $d) {
        $eid = (int) $d['employee_id']; $cid = (int) $d['company_id']; $date = $d['work_date']; $c = $d['calc'];
        $add = function (string $type, string $details, ?int $min = null, ?int $punchId = null, string $status = 'open') use ($eid, $cid, $date, &$n) {
            $ins = db_exec('INSERT IGNORE INTO attendance_exceptions (company_id, employee_id, work_date, exc_type, punch_id, details, minutes, status, requested_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                           [$cid, $eid, $date, $type, $punchId ?? 0, limit_text($details, 500), $min, $status, $status === 'explanation_requested' ? date('Y-m-d H:i:s') : null]);
            if ($ins) {
                $n++;
                if ($status === 'explanation_requested' && ($u = user_of_employee($eid))) {
                    notify_user($u, $cid, 'attendance', 'Please explain: ' . EXC_TYPES[$type] . ' on ' . date('M j', strtotime($date)), $details, 'attendance_exceptions.php?mine=1', 'exc_ask:' . $eid . ':' . $date . ':' . $type . ':' . ($punchId ?? 0));
                }
            }
        };
        foreach ($d['punches'] as $step => $p) {
            if (($p['status'] ?? '') === 'flagged') {
                $add('location', (ATT_STEPS[$step]['label'] ?? 'Punch') . ' ' . date('g:i A', strtotime($p['punched_at'])) . ': ' . implode('; ', exc_punch_reasons($p)), null, (int) $p['id'], 'explanation_requested');
            }
        }
        if ($d['status'] === 'Incomplete') $add('missing', 'Missing time-out (incomplete time record)');
        if ($c['late'] > 0) $add('late', 'Late ' . $c['late'] . ' min' . ($c['late_am'] && $c['late_pm'] ? ' (AM ' . $c['late_am'] . ', PM ' . $c['late_pm'] . ')' : ''), (int) $c['late']);
        if ($c['undertime'] > 0 && $d['status'] !== 'Half day') $add('undertime', 'Undertime ' . $c['undertime'] . ' min', (int) $c['undertime']);
        if (in_array($d['status'], ['Absent', 'Half day'], true)) $add('absence', $d['status'] === 'Absent' ? 'Absent on a working day (no punches, no approved leave)' : 'Half day (one half without punches)');
        $unapproved = (int) $c['ot'] - (int) $d['overtime_minutes'];
        if ($unapproved > 30) $add('overtime', 'Overtime rendered without approval: ' . $unapproved . ' min', $unapproved);
        if ($d['punches'] && (!$d['schedule'] || !empty($d['schedule']['rest']))) $add('schedule', !$d['schedule'] ? 'Punches on a day with no schedule' : 'Punches on a rest day');
    }
    return $n;
}

/** One exception with employee details, limited to the user's companies. */
function exc_find(int $id): ?array
{
    exc_schema();
    return db_row('SELECT x.*, e.first_name, e.last_name, e.employee_no, e.supervisor_id, e.org_unit_id, ou.name AS dept,
                          us.name AS supervisor_name, uh.name AS hr_name, ur.name AS requested_by_name
                   FROM attendance_exceptions x JOIN employees e ON e.id = x.employee_id LEFT JOIN org_units ou ON ou.id = e.org_unit_id
                   LEFT JOIN users us ON us.id = x.supervisor_by LEFT JOIN users uh ON uh.id = x.hr_by LEFT JOIN users ur ON ur.id = x.requested_by
                   WHERE x.id = ? AND ' . company_filter('x.company_id'), [$id]);
}

/** Open exceptions per type for a set of employees (null = all in the user's companies). */
function exc_counts(?array $employeeIds): array
{
    exc_schema();
    if ($employeeIds !== null && !$employeeIds) return [];
    $w = 'x.status IN (' . db_in(count(EXC_OPEN)) . ') AND ' . company_filter('x.company_id');
    $p = EXC_OPEN;
    if ($employeeIds !== null) { $w .= ' AND x.employee_id IN (' . db_in(count($employeeIds)) . ')'; $p = array_merge($p, array_map('intval', $employeeIds)); }
    $out = [];
    foreach (db_rows("SELECT x.exc_type, COUNT(*) n FROM attendance_exceptions x WHERE $w GROUP BY x.exc_type", $p) as $r) $out[$r['exc_type']] = (int) $r['n'];
    return $out;
}

/**
 * Correct time / add manual log with a full audit trail: a time_corrections row (original, revised, reason, requested by,
 * approved by, approved at) and the punch change (att_apply_correction voids the wrong punch and adds the manual one).
 */
function exc_correct(array $emp, string $date, int $step, string $at, string $reason, int $userId): int
{
    $orig = null;
    $rec = att_record((int) $emp['id'], $date);
    if ($rec && $rec['actual_in']) { $p = att_day_punches((int) $emp['id'], $rec['actual_in']); $orig = $p[$step]['punched_at'] ?? null; }
    $pid = att_apply_correction($emp, $date, $step, $at, $userId, $reason);
    db_exec("INSERT INTO time_corrections (company_id, employee_id, dtr_id, work_date, correction_type, original_time, revised_time, reason, requested_by, approved_by, approved_at, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), 'approved')",
            [(int) $emp['company_id'], (int) $emp['id'], $rec['id'] ?? null, $date, $orig ? 'wrong_time' : 'manual_log', $orig, $at, $reason, $userId, $userId]);
    return (int) db()->insert_id;
}
