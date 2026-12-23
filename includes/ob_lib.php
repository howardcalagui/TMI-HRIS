<?php
/**
 * Official business (OB) — Dec 22, 2026.
 *
 * An employee on official business times in (Time In – AM) and times out (Time Out – PM) but is away at lunch, so
 * Time Out – AM and Time In – PM are never punched. Without them the day is a "Half day" or "Incomplete", and payroll
 * deducts the afternoon. HR (permission attendance.ob: HR Supervisor and Finance / HR Accounting by default) fills in
 * the two missing punches with a reason and a justification, so the day has its four punches.
 *
 * Rules (data preservation first):
 *   - Only Time Out – AM (step 2) and Time In – PM (step 3) are added. Time In – AM must already be there.
 *   - Existing punches are kept unless "Replace" is ticked; a replaced punch is voided (never deleted) and can be restored.
 *   - If the employee's return punch was taken by the kiosk as "Time Out – AM" (the kiosk asks for the next step in order),
 *     and it is after the OB Time In – PM, it is counted as Time Out – PM instead (the original stays, voided).
 *   - Approved / payroll-locked days are never changed. Nobody files an OB for their own record.
 *   - Every punch change is a time_corrections row (original, revised, reason, filed by, approved by) and an audit entry;
 *     the OB itself (reason, destination, justification, reference, who authorized it) is kept in official_business.
 *   - Cancelling an OB voids its punches and restores the punches it had voided.
 */

require_once __DIR__ . '/attendance_lib.php';
require_once __DIR__ . '/exceptions_lib.php';
require_once __DIR__ . '/notify.php';

const OB_REASONS = [
    'client'   => 'Client / customer visit',
    'field'    => 'Field work / site inspection',
    'gov'      => 'Government office or bank transaction',
    'delivery' => 'Delivery / collection / purchasing',
    'meeting'  => 'Meeting, training or seminar outside',
    'branch'   => 'Assignment to another branch',
    'other'    => 'Other (explain in the justification)',
];
const OB_MAX_DAYS = 31;              // one filing covers at most this many days
const OB_MAX_ROWS = 200;             // employees × days in one filing
const OB_MIN_JUSTIFICATION = 15;     // characters

function ob_schema(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        db()->query("CREATE TABLE IF NOT EXISTS official_business (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            company_id BIGINT UNSIGNED NOT NULL,
            employee_id BIGINT UNSIGNED NOT NULL,
            work_date DATE NOT NULL,
            am_out DATETIME NULL,
            pm_in DATETIME NULL,
            pm_out_moved DATETIME NULL,
            reason VARCHAR(20) NOT NULL,
            destination VARCHAR(200) NULL,
            justification TEXT NOT NULL,
            reference_no VARCHAR(60) NULL,
            authorized_by VARCHAR(120) NULL,
            changes TEXT NULL,
            status VARCHAR(12) NOT NULL DEFAULT 'applied',
            filed_by BIGINT UNSIGNED NOT NULL,
            filed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            cancelled_by BIGINT UNSIGNED NULL,
            cancelled_at DATETIME NULL,
            cancel_reason VARCHAR(500) NULL,
            INDEX idx_ob_company_date (company_id, work_date),
            INDEX idx_ob_employee_date (employee_id, work_date),
            CONSTRAINT fk_ob_employee FOREIGN KEY (employee_id) REFERENCES employees(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        db()->query("CREATE TABLE IF NOT EXISTS official_business_punches (
            punch_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            ob_id BIGINT UNSIGNED NOT NULL,
            INDEX idx_obp_ob (ob_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('ob_schema: ' . $e->getMessage());
    }
}

/** "8:02 AM" or "—" */
function ob_t(?string $dt): string
{
    return $dt ? date('g:i A', strtotime($dt)) : '—';
}

/** Punch rows of the day (time order, valid and flagged only), from the day's record. */
function ob_day_rows(int $employeeId, ?array $rec): array
{
    if (!$rec || !$rec['actual_in']) return [];
    $p = att_day_punches($employeeId, $rec['actual_in']);
    return array_values($p);
}

/** Datetime for "HH:MM" on the work day, rolled past $after (night shifts). */
function ob_at(string $date, string $hm, ?int $after): ?int
{
    if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $hm)) return null;
    $ts = strtotime("$date $hm:00");
    while ($after !== null && $ts <= $after) $ts += 86400;
    return $ts;
}

/**
 * What an OB would do on one day, without writing anything.
 * $hm = ['am_out' => 'HH:MM', 'pm_in' => 'HH:MM']; $useSchedule: take the employee's scheduled lunch when there is one.
 * Returns ok, errors, notes, am_out / pm_in (datetime), steps [2 => add|replace|keep, 3 => …], reclass (punch row or null),
 * before / after (['punches' => step => row, 'calc', 'status']), rec, schedule.
 */
function ob_plan(array $emp, string $date, array $hm, bool $useSchedule, bool $replace, ?int $now = null): array
{
    $now ??= time();
    $eid = (int) $emp['id'];
    $out = ['ok' => false, 'errors' => [], 'notes' => [], 'am_out' => null, 'pm_in' => null, 'steps' => [], 'reclass' => null,
            'before' => null, 'after' => null, 'rec' => null, 'schedule' => null, 'date' => $date];
    $sch = att_schedule($emp, $date);
    $out['schedule'] = $sch;
    $rec = att_record($eid, $date);
    $out['rec'] = $rec;
    $rows = ob_day_rows($eid, $rec);
    $p = att_number_punches($rows);
    $final = att_is_final($date, $sch, $now);
    $out['before'] = ['punches' => $p, 'calc' => att_compute($p, $sch, $now, $final), 'final' => $final];
    $out['before']['status'] = att_status($out['before']['calc'], $sch, $p, $final, false, false);

    if ($rec && in_array($rec['status'], ['approved', 'locked'], true)) { $out['errors'][] = 'This day is already approved or locked for payroll.'; return $out; }
    if (!isset($p[1])) { $out['errors'][] = 'No Time In – AM on this day. OB fills only Time Out – AM and Time In – PM; add a missing time-in through Attendance exceptions.'; return $out; }
    if (in_array($emp['employment_status'] ?? 'active', ['separated', 'inactive'], true)) { $out['errors'][] = 'The employee is no longer active.'; return $out; }

    // Times: the scheduled lunch, or the typed times
    $in1 = strtotime($p[1]['punched_at']);
    $useSch = $useSchedule && $sch && !$sch['rest'] && $sch['am_out'] && $sch['pm_in'];
    $amOut = $useSch ? max(strtotime($sch['am_out']), $in1 + 60) : ob_at($date, $hm['am_out'] ?? '', $in1);
    $pmIn = $useSch ? strtotime($sch['pm_in']) : ($amOut ? ob_at($date, $hm['pm_in'] ?? '', $amOut) : null);
    if (!$amOut || !$pmIn) { $out['errors'][] = 'Enter the Time Out – AM and Time In – PM.'; return $out; }
    if ($pmIn <= $amOut || $pmIn - $amOut > 12 * 3600) { $out['errors'][] = 'Time In – PM must be after Time Out – AM.'; return $out; }
    if ($amOut - $in1 > 16 * 3600) { $out['errors'][] = 'Time Out – AM must be after the Time In – AM (' . ob_t($p[1]['punched_at']) . ').'; return $out; }

    // The return punch taken as "Time Out – AM": count it as Time Out – PM
    if (isset($p[2]) && !isset($p[3]) && !isset($p[4]) && strtotime($p[2]['punched_at']) > $pmIn) {
        $out['reclass'] = $p[2];
        $out['notes'][] = 'The ' . ob_t($p[2]['punched_at']) . ' punch was recorded as Time Out – AM; it will count as Time Out – PM.';
        $out['steps'][2] = 'add';
    } else {
        $out['steps'][2] = isset($p[2]) ? ($replace ? 'replace' : 'keep') : 'add';
    }
    $out['steps'][3] = isset($p[3]) ? ($replace ? 'replace' : 'keep') : 'add';
    if ($out['steps'][2] === 'keep' && $out['steps'][3] === 'keep') { $out['errors'][] = 'Time Out – AM and Time In – PM are already there. Tick "Replace existing" to change them.'; return $out; }

    // Effective times, in order
    $eff2 = $out['steps'][2] === 'keep' ? strtotime($p[2]['punched_at']) : $amOut;
    $eff3 = $out['steps'][3] === 'keep' ? strtotime($p[3]['punched_at']) : $pmIn;
    $pmOut = $out['reclass'] ? strtotime($out['reclass']['punched_at']) : (isset($p[4]) ? strtotime($p[4]['punched_at']) : null);
    if ($eff2 <= $in1) { $out['errors'][] = 'Time Out – AM must be after the Time In – AM (' . ob_t($p[1]['punched_at']) . ').'; return $out; }
    if ($eff3 <= $eff2) { $out['errors'][] = 'Time In – PM must be after Time Out – AM (' . date('g:i A', $eff2) . ').'; return $out; }
    if ($pmOut !== null && $eff3 >= $pmOut) { $out['errors'][] = 'Time In – PM must be before the Time Out – PM (' . date('g:i A', $pmOut) . ').'; return $out; }
    if ($out['steps'][2] !== 'keep') $out['am_out'] = date('Y-m-d H:i:s', $amOut);
    if ($out['steps'][3] !== 'keep') $out['pm_in'] = date('Y-m-d H:i:s', $pmIn);

    // The day afterwards
    $after = [];
    foreach ($rows as $r) {
        if ($out['reclass'] && (int) $r['id'] === (int) $out['reclass']['id']) { $after[] = ['punched_at' => $r['punched_at'], 'punch_type' => 'out', 'status' => 'valid', 'id' => 0] + $r; continue; }
        if (isset($p[2]) && (int) $r['id'] === (int) $p[2]['id'] && $out['steps'][2] === 'replace') continue;
        if (isset($p[3]) && (int) $r['id'] === (int) $p[3]['id'] && $out['steps'][3] === 'replace') continue;
        $after[] = $r;
    }
    if ($out['am_out']) $after[] = ['id' => 0, 'punched_at' => $out['am_out'], 'punch_type' => 'break_out', 'status' => 'valid', 'verification_result' => 'manual'];
    if ($out['pm_in']) $after[] = ['id' => 0, 'punched_at' => $out['pm_in'], 'punch_type' => 'break_in', 'status' => 'valid', 'verification_result' => 'manual'];
    usort($after, fn ($a, $b) => strcmp($a['punched_at'], $b['punched_at']));
    $pa = att_number_punches($after);
    if (count($pa) < count($after)) { $out['errors'][] = 'The punches of this day are not in order. Check the day in Attendance records first.'; return $out; }
    $out['after'] = ['punches' => $pa, 'calc' => att_compute($pa, $sch, $now, $final), 'final' => $final];
    $out['after']['status'] = att_status($out['after']['calc'], $sch, $pa, $final, false, false);
    if (!isset($pa[4])) $out['notes'][] = $final ? 'No Time Out – PM: the day stays incomplete until a time-out is added.' : 'The employee times out (Time Out – PM) at the kiosk as usual.';
    if (date('Y-m-d H:i:s', $now) < ($out['pm_in'] ?? '')) $out['notes'][] = 'Filed in advance: the kiosk will ask for Time Out – PM next.';
    if ($sch === null || !empty($sch['rest'])) $out['notes'][] = $sch === null ? 'No schedule on this day.' : 'This is a rest day.';
    $out['ok'] = true;
    return $out;
}

/** Inserts a manual punch and links it to the OB. */
function ob_insert_punch(array $emp, string $type, string $at): int
{
    $h = bin2hex(random_bytes(16));
    $uuid = sprintf('%s-%s-4%s-%x%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 13, 3), 8 + random_int(0, 3), substr($h, 17, 3), substr($h, 20, 12));
    db_exec("INSERT INTO attendance_punches (company_id, employee_id, client_uuid, punch_type, punched_at, verification_result, status) VALUES (?, ?, ?, ?, ?, 'manual', 'valid')",
            [(int) $emp['company_id'], (int) $emp['id'], $uuid, $type, $at]);
    return (int) db()->insert_id;
}

/**
 * Applies a plan from ob_plan (re-plan right before calling). $f: reason, destination, justification, reference_no, authorized_by.
 * One transaction; the day is recomputed afterwards. Returns the OB id.
 */
function ob_apply(array $emp, array $plan, array $f, int $userId): int
{
    if (!$plan['ok']) throw new RuntimeException($plan['errors'][0] ?? 'Not applied.');
    $eid = (int) $emp['id'];
    $cid = (int) $emp['company_id'];
    $date = $plan['date'];
    $p = $plan['before']['punches'];
    $why = 'Official business — ' . (OB_REASONS[$f['reason']] ?? $f['reason']) . ($f['destination'] ? ' (' . $f['destination'] . ')' : '') . ': ' . $f['justification'];
    $why = limit_text($why, 2000);
    $added = $voided = $corr = [];
    $db = db();
    $db->begin_transaction();
    try {
        $rec = db_row('SELECT * FROM daily_time_records WHERE employee_id = ? AND work_date = ? FOR UPDATE', [$eid, $date]);
        if (!$rec || in_array($rec['status'], ['approved', 'locked'], true)) throw new RuntimeException('This day is already approved or locked for payroll.');
        $void = function (array $row) use (&$voided) {
            $n = db_exec("UPDATE attendance_punches SET status = 'void' WHERE id = ? AND status IN ('valid','flagged')", [(int) $row['id']]);
            if (!$n) throw new RuntimeException('The punches of this day changed. Preview again.');
            $voided[] = ['id' => (int) $row['id'], 'status' => $row['status']];
        };
        $correction = function (string $type, ?string $orig, string $rev, int $step, string $reason) use ($cid, $eid, $rec, $date, $userId, &$corr) {
            db_exec("INSERT INTO time_corrections (company_id, employee_id, dtr_id, work_date, correction_type, original_time, revised_time, reason, requested_by, approved_by, approved_at, status, punch_step)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), 'approved', ?)", [$cid, $eid, (int) $rec['id'], $date, $type, $orig, $rev, $reason, $userId, $userId, $step]);
            $corr[] = (int) db()->insert_id;
        };
        if ($plan['reclass']) {
            $r = $plan['reclass'];
            $void($r);
            $added[] = ob_insert_punch($emp, 'out', $r['punched_at']);
            $correction('wrong_time', $r['punched_at'], $r['punched_at'], 4, limit_text('Recorded as Time Out – AM by the kiosk; counted as Time Out – PM. ' . $why, 2000));
        }
        foreach ([2 => ['break_out', 'am_out', 'missing_out'], 3 => ['break_in', 'pm_in', 'missing_in']] as $step => [$type, $key, $ctype]) {
            $act = $plan['steps'][$step];
            if ($act === 'keep') continue;
            $orig = null;
            if ($act === 'replace' && isset($p[$step]) && !($plan['reclass'] && $step === 2)) { $void($p[$step]); $orig = $p[$step]['punched_at']; }
            $added[] = ob_insert_punch($emp, $type, $plan[$key]);
            $correction($orig ? 'wrong_time' : $ctype, $orig, $plan[$key], $step, $why);
        }
        $first = db_value("SELECT MIN(punched_at) FROM attendance_punches WHERE employee_id = ? AND status NOT IN ('void','rejected') AND punched_at >= ? AND punched_at < ?",
                          [$eid, "$date 00:00:00", date('Y-m-d', strtotime("$date +1 day")) . ' 06:00:00']);
        if ($first) db_exec('UPDATE daily_time_records SET actual_in = ? WHERE id = ?', [$first, (int) $rec['id']]);
        db_exec('INSERT INTO official_business (company_id, employee_id, work_date, am_out, pm_in, pm_out_moved, reason, destination, justification, reference_no, authorized_by, changes, status, filed_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$cid, $eid, $date, $plan['am_out'], $plan['pm_in'], $plan['reclass']['punched_at'] ?? null, $f['reason'], $f['destination'] ?: null, $f['justification'],
                 $f['reference_no'] ?: null, $f['authorized_by'] ?: null, json_encode(['added' => $added, 'voided' => $voided, 'corrections' => $corr]), 'applied', $userId]);
        $obId = (int) db()->insert_id;
        foreach ($added as $pid) db_exec('INSERT INTO official_business_punches (punch_id, ob_id) VALUES (?, ?)', [$pid, $obId]);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
    att_recompute_day($emp, $date);
    // Exceptions of the day that the OB resolved
    $c = $plan['after']['calc'];
    $types = [];
    if (!$c['missing']) $types[] = 'missing';
    if (!in_array($plan['after']['status'], ['Absent', 'Half day'], true)) $types[] = 'absence';
    if ((int) $c['undertime'] === 0) $types[] = 'undertime';
    if ($types) {
        exc_schema();
        $excTypesSql = "'" . implode("','", $types) . "'";      // fixed codes above, never from the request
        $excOpenSql = "'" . implode("','", EXC_OPEN) . "'";     // constant
        $was = db_rows("SELECT id, status, correction_id, hr_by, hr_at, hr_decision, hr_remarks FROM attendance_exceptions
                        WHERE employee_id = ? AND work_date = ? AND exc_type IN ($excTypesSql) AND status IN ($excOpenSql)", [$eid, $date]);
        foreach ($was as $x) {
            db_exec("UPDATE attendance_exceptions SET status = 'corrected', correction_id = ?, hr_by = ?, hr_at = NOW(), hr_decision = 'corrected', hr_remarks = ? WHERE id = ?",
                    [$corr[0] ?? null, $userId, limit_text('Official business #' . $obId, 1000), (int) $x['id']]);
        }
        if ($was) {                                   // kept so that cancelling the OB reopens them as they were
            db_exec('UPDATE official_business SET changes = ? WHERE id = ?', [json_encode(['added' => $added, 'voided' => $voided, 'corrections' => $corr, 'exceptions' => $was]), $obId]);
        }
    }
    audit($cid, $userId, 'official_business', $obId, 'filed', ['employee' => $emp['employee_no'] ?? $eid, 'date' => $date, 'am_out' => $plan['am_out'], 'pm_in' => $plan['pm_in'],
          'pm_out_from_am_out' => $plan['reclass']['punched_at'] ?? null, 'reason' => $f['reason'], 'reference' => $f['reference_no'] ?: null], $f['justification']);
    if ($u = user_of_employee($eid)) {
        notify_user($u, $cid, 'attendance', 'Official business recorded: ' . date('M j', strtotime($date)),
                    'HR filled in ' . implode(' and ', array_filter([$plan['am_out'] ? 'Time Out – AM ' . ob_t($plan['am_out']) : null, $plan['pm_in'] ? 'Time In – PM ' . ob_t($plan['pm_in']) : null]))
                    . '. ' . (OB_REASONS[$f['reason']] ?? ''), 'attendance_history.php', 'ob:' . $obId);
    }
    return $obId;
}

/** One OB with names, limited to the user's companies. */
function ob_find(int $id): ?array
{
    return db_row('SELECT o.*, e.first_name, e.last_name, e.middle_name, e.employee_no, e.company_id AS emp_company, uf.name AS filed_name, uc.name AS cancelled_name
                   FROM official_business o JOIN employees e ON e.id = o.employee_id
                   LEFT JOIN users uf ON uf.id = o.filed_by LEFT JOIN users uc ON uc.id = o.cancelled_by
                   WHERE o.id = ? AND ' . company_filter('o.company_id'), [$id]);
}

/** Cancels an OB: its punches are voided and the punches it had voided come back. The day is recomputed. */
function ob_cancel(array $ob, string $reason, int $userId): void
{
    if ($ob['status'] !== 'applied') throw new RuntimeException('This OB is already cancelled.');
    $emp = att_employee((int) $ob['employee_id']);
    if (!$emp) throw new RuntimeException('Employee not found.');
    $ch = json_decode((string) $ob['changes'], true) ?: [];
    $db = db();
    $db->begin_transaction();
    try {
        $rec = db_row('SELECT * FROM daily_time_records WHERE employee_id = ? AND work_date = ? FOR UPDATE', [(int) $ob['employee_id'], $ob['work_date']]);
        if ($rec && in_array($rec['status'], ['approved', 'locked'], true)) throw new RuntimeException('This day is already approved or locked for payroll, so the OB stays.');
        foreach ($ch['added'] ?? [] as $pid) db_exec("UPDATE attendance_punches SET status = 'void' WHERE id = ? AND employee_id = ?", [(int) $pid, (int) $ob['employee_id']]);
        foreach ($ch['voided'] ?? [] as $v) {
            $st = in_array($v['status'] ?? '', ['valid', 'flagged'], true) ? $v['status'] : 'valid';
            db_exec("UPDATE attendance_punches SET status = ? WHERE id = ? AND employee_id = ? AND status = 'void'", [$st, (int) $v['id'], (int) $ob['employee_id']]);
        }
        foreach ($ch['exceptions'] ?? [] as $x) {      // exceptions the OB had closed: back to how they were
            db_exec("UPDATE attendance_exceptions SET status = ?, correction_id = ?, hr_by = ?, hr_at = ?, hr_decision = ?, hr_remarks = ? WHERE id = ? AND status = 'corrected' AND hr_remarks = ?",
                    [$x['status'], $x['correction_id'], $x['hr_by'], $x['hr_at'], $x['hr_decision'], $x['hr_remarks'], (int) $x['id'], 'Official business #' . (int) $ob['id']]);
        }
        db_exec("UPDATE official_business SET status = 'cancelled', cancelled_by = ?, cancelled_at = NOW(), cancel_reason = ? WHERE id = ? AND status = 'applied'", [$userId, $reason, (int) $ob['id']]);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
    att_recompute_day($emp, $ob['work_date']);
    audit((int) $ob['company_id'], $userId, 'official_business', (int) $ob['id'], 'cancelled', ['date' => $ob['work_date'], 'restored_punches' => array_column($ch['voided'] ?? [], 'id')], $reason);
    if ($u = user_of_employee((int) $ob['employee_id'])) {
        notify_user($u, (int) $ob['company_id'], 'attendance', 'Official business cancelled: ' . date('M j', strtotime($ob['work_date'])), $reason, 'attendance_history.php', 'ob_x:' . (int) $ob['id']);
    }
}

/** Is this punch one that an OB added? (Cached; for the time record tables.) */
function ob_punch_is(int $punchId): bool
{
    static $ok = null, $cache = [];
    if ($ok === null) {
        try { $ok = (bool) db()->query("SHOW TABLES LIKE 'official_business_punches'")->num_rows; } catch (Throwable $e) { $ok = false; }
    }
    if (!$ok || $punchId <= 0) return false;
    return $cache[$punchId] ??= (bool) db_value('SELECT 1 FROM official_business_punches b JOIN official_business o ON o.id = b.ob_id WHERE b.punch_id = ? AND o.status = ?', [$punchId, 'applied']);
}
