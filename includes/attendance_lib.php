<?php
/**
 * Attendance: the daily time cycle with selfie, GPS and face check (tables from your schema; shifts gets break_start/break_end).
 *
 *   Step 1  Time In  – AM        attendance_punches.punch_type = 'in'
 *   Step 2  Time Out – AM        'break_out'   (lunch starts)
 *   Step 3  Time In  – PM        'break_in'    (lunch ends; also the first punch of an afternoon half day)
 *   Step 4  Time Out – PM        'out'         → regular day complete
 *   Step 5  Time In  – Overtime  'in'          (optional, after step 4)
 *   Step 6  Time Out – Overtime  'out'
 *
 * Schedule (shifts, assigned per date in employee_schedules by HR; else the company shift with code DEFAULT):
 *   AM in · AM out · PM in · PM out, grace minutes.
 * With a schedule, each half of the day is checked on its own:
 *   Late AM      = AM in  − scheduled AM in   (only when later than the grace period; then counted in full)
 *   Undertime AM = scheduled AM out − AM out
 *   Late PM      = PM in  − scheduled PM in   (a long lunch break is late in the afternoon)
 *   Undertime PM = scheduled PM out − PM out
 *   A half with no punches at all (half day) counts as undertime for that whole half once the day is over.
 * Hours: AM / PM = time worked inside the scheduled AM / PM (early arrival and staying late are not regular hours),
 *   Regular = AM + PM, Overtime = OT out − OT in, Total = Regular + Overtime. Without a schedule the raw times count.
 * daily_time_records keeps the result: worked_minutes = regular, late, undertime, overtime_minutes (up to the approved
 *   overtime request — what payroll may pay), has_missing_log. It is recomputed after every punch and corrected
 *   automatically when a page finds an outdated record.
 * Tardiness memo: when the late minutes of a month reach ATT_MEMO_LATE_MINUTES (default 100), attendance_memos gets a
 *   row and HR, the supervisor and the employee are notified.
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/ui.php';
require_once __DIR__ . '/worktime.php';
require_once __DIR__ . '/notify.php';

const ATT_MAX_ACCURACY_M = 500;      // GPS worse than this: flagged as unreliable
const ATT_SESSION_HOURS = 20;        // punches within this many hours of the first punch belong to that work day
const ATT_FINAL_AFTER_H = 4;         // a day is over this many hours after the scheduled PM out (or at midnight)
const ATT_MIN_GAP_DEFAULT = 60;      // seconds between two punches of the same person (stops double taps); config ATT_MIN_GAP_SECONDS
const ATT_STEPS = [
    1 => ['type' => 'in',        'key' => 'am_in',  'label' => 'Time In – AM',        'short' => 'AM In',  'dir' => 'in'],
    2 => ['type' => 'break_out', 'key' => 'am_out', 'label' => 'Time Out – AM',       'short' => 'AM Out', 'dir' => 'out'],
    3 => ['type' => 'break_in',  'key' => 'pm_in',  'label' => 'Time In – PM',        'short' => 'PM In',  'dir' => 'in'],
    4 => ['type' => 'out',       'key' => 'pm_out', 'label' => 'Time Out – PM',       'short' => 'PM Out', 'dir' => 'out'],
    5 => ['type' => 'in',        'key' => 'ot_in',  'label' => 'Time In – Overtime',  'short' => 'OT In',  'dir' => 'in'],
    6 => ['type' => 'out',       'key' => 'ot_out', 'label' => 'Time Out – Overtime', 'short' => 'OT Out', 'dir' => 'out'],
];
const ATT_STATES = [
    'out'          => ['Not timed in',      'muted'],
    'am'           => ['Working · AM',      'ready'],
    'lunch'        => ['On lunch break',    'processing'],
    'pm'           => ['Working · PM',      'ready'],
    'regular_done' => ['Regular day done',  'enrolled'],
    'ot'           => ['On overtime',       'consent'],
    'done'         => ['Done for today',    'enrolled'],
];
// Day status => chip colour
const ATT_DAY_CHIPS = [
    'Present' => 'enrolled', 'Complete' => 'enrolled', 'Late' => 'consent', 'Undertime' => 'consent', 'Late · Undertime' => 'consent',
    'Half day' => 'consent', 'Incomplete' => 'deleted', 'Absent' => 'deleted', 'In progress' => 'ready', 'Not yet in' => 'muted',
    'Rest day' => 'muted', 'On leave' => 'processing', 'Holiday' => 'processing', 'No schedule' => 'muted',
];

function att_memo_threshold(): int
{
    return defined('ATT_MEMO_LATE_MINUTES') ? max(1, (int) ATT_MEMO_LATE_MINUTES) : 100;
}

function att_chip(string $label): string
{
    return '<span class="chip chip--' . (ATT_DAY_CHIPS[$label] ?? 'muted') . '">' . e($label) . '</span>';
}

/** Great-circle distance in meters. */
function distance_m(float $lat1, float $lng1, float $lat2, float $lng2): float
{
    $r = 6371000.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
    return 2 * $r * asin(min(1.0, sqrt($a)));
}

function att_employee(int $employeeId): ?array
{
    $stmt = db()->prepare('SELECT e.*, CONCAT(e.first_name, " ", e.last_name) AS full_name FROM employees e WHERE e.id = ? AND e.deleted_at IS NULL');
    $stmt->bind_param('i', $employeeId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/* ---------------------------------------------------------------- schedules */

/** shifts.break_start / break_end hold the lunch break (database/06_master_file_schedules.sql). Added here too for older databases. */
function att_shift_columns(): bool
{
    static $ok = null;
    if ($ok !== null) return $ok;
    try {
        $cols = array_column(db()->query('SHOW COLUMNS FROM shifts')->fetch_all(MYSQLI_ASSOC), 'Field');
        if (!in_array('break_start', $cols, true)) {
            db()->query('ALTER TABLE shifts ADD COLUMN break_start TIME NULL AFTER end_time, ADD COLUMN break_end TIME NULL AFTER break_start');
        }
        $ok = true;
    } catch (Throwable $e) {
        $ok = false;
    }
    return $ok;
}

/** Minutes after midnight of a TIME value. */
function att_tmin(string $t): int
{
    [$h, $m] = array_map('intval', explode(':', $t) + [0, 0]);
    return $h * 60 + $m;
}

function att_tstr(int $min): string
{
    $min = (($min % 1440) + 1440) % 1440;
    return sprintf('%02d:%02d:00', intdiv($min, 60), $min % 60);
}

/**
 * The four times of a shift: [AM in, AM out, PM in, PM out] as TIME strings.
 * Shifts saved before break times existed get their lunch at 12:00 (or in the middle of the shift).
 */
function att_shift_times(array $sh): array
{
    $s = (string) $sh['start_time'];
    $e = (string) $sh['end_time'];
    if (!empty($sh['break_start']) && !empty($sh['break_end'])) return [$s, (string) $sh['break_start'], (string) $sh['break_end'], $e];
    $brk = max(0, (int) ($sh['break_minutes'] ?? 60));
    $start = att_tmin($s);
    $span = (att_tmin($e) - $start + 1440) % 1440 ?: 1440;
    $noon = (720 - $start + 1440) % 1440;
    $bs = ($noon > 0 && $noon + $brk < $span) ? $start + $noon : $start + intdiv($span - $brk, 2);
    return [$s, att_tstr($bs), att_tstr($bs + $brk), $e];
}

/** Schedule of one date from a shift row (or a rest-day row). Times become datetimes; overnight shifts roll to the next day. */
function att_build_schedule(?array $row, string $date, string $source, ?int $scheduleId = null): ?array
{
    if (!$row) return null;
    $base = ['schedule_id' => $scheduleId, 'source' => $source, 'shift_id' => null, 'code' => null, 'name' => null, 'flexible' => false,
             'rest' => true, 'am_in' => null, 'am_out' => null, 'pm_in' => null, 'pm_out' => null,
             'scheduled_in' => null, 'scheduled_out' => null, 'grace' => 0, 'break' => 0, 'ot_min' => 0];
    if (!empty($row['is_rest_day']) || empty($row['start_time'])) return $base;
    $times = att_shift_times($row);
    $out = [];
    $prev = null;
    foreach ($times as $t) {
        $ts = strtotime("$date $t");
        while ($prev !== null && $ts < $prev) $ts += 86400;
        $out[] = $ts;
        $prev = $ts;
    }
    $f = fn ($ts) => date('Y-m-d H:i:s', $ts);
    return array_merge($base, [
        'shift_id' => (int) $row['shift_id'], 'code' => $row['code'], 'name' => $row['name'], 'flexible' => (bool) $row['is_flexible'],
        'rest' => false, 'am_in' => $f($out[0]), 'am_out' => $f($out[1]), 'pm_in' => $f($out[2]), 'pm_out' => $f($out[3]),
        'scheduled_in' => $f($out[0]), 'scheduled_out' => $f($out[3]), 'grace' => (int) $row['grace_period_min'],
        'break' => (int) (($out[2] - $out[1]) / 60), 'ot_min' => (int) ($row['ot_min_minutes'] ?? 0),
    ]);
}

/**
 * Schedules of several employees for a date range: [employee_id][date] => schedule | null.
 * Assigned schedule (employee_schedules) first; else the company shift with code DEFAULT on working days
 * (company rest days from the HR policy); else null = no schedule.
 */
function att_schedule_map(array $emps, string $from, string $to): array
{
    $map = [];
    if (!$emps) return $map;
    $cols = att_shift_columns() ? 'sh.break_start, sh.break_end,' : '';
    $ids = implode(',', array_map('intval', array_keys($emps)));
    $stmt = db()->prepare("SELECT s.id AS schedule_id, s.employee_id, s.work_date, s.is_rest_day, sh.id AS shift_id, sh.code, sh.name, sh.start_time, sh.end_time,
                                  $cols sh.break_minutes, sh.grace_period_min, sh.ot_min_minutes, sh.is_flexible
                           FROM employee_schedules s LEFT JOIN shifts sh ON sh.id = s.shift_id
                           WHERE s.employee_id IN ($ids) AND s.work_date BETWEEN ? AND ?");
    $stmt->bind_param('ss', $from, $to);
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $map[(int) $r['employee_id']][$r['work_date']] = att_build_schedule($r, $r['work_date'], 'assigned', (int) $r['schedule_id']);
    }
    $stmt->close();
    static $defaults = [];
    foreach ($emps as $eid => $emp) {
        $cid = (int) $emp['company_id'];
        if (!array_key_exists($cid, $defaults)) {
            $row = db()->query("SELECT sh.id AS shift_id, sh.code, sh.name, sh.start_time, sh.end_time, $cols sh.break_minutes, sh.grace_period_min,
                                       sh.ot_min_minutes, sh.is_flexible, 0 AS is_rest_day
                                FROM shifts sh WHERE sh.company_id = $cid AND sh.code = 'DEFAULT' LIMIT 1")->fetch_assoc();
            $defaults[$cid] = ['row' => $row, 'rest' => $row ? hr_policy($cid)['rest_day_keys'] : []];
        }
        $def = $defaults[$cid];
        for ($d = $from; $d <= $to; $d = date('Y-m-d', strtotime("$d +1 day"))) {
            if (isset($map[$eid]) && array_key_exists($d, $map[$eid])) continue;
            if (!$def['row']) { $map[$eid][$d] = null; continue; }
            $rest = in_array(weekday_key($d), $def['rest'], true);
            $map[$eid][$d] = att_build_schedule($rest ? ['is_rest_day' => 1, 'start_time' => null] : $def['row'], $d, 'default');
        }
    }
    return $map;
}

/** Schedule of one employee on one date (see att_schedule_map). */
function att_schedule(array $emp, string $date): ?array
{
    return att_schedule_map([(int) $emp['id'] => $emp], $date, $date)[(int) $emp['id']][$date] ?? null;
}

/** "7:30 AM – 11:30 AM · 12:30 PM – 4:30 PM" */
function att_schedule_text(?array $s, bool $short = false): string
{
    if (!$s) return 'No schedule';
    if ($s['rest']) return 'Rest day';
    $f = fn ($t) => date($short ? 'g:i' : 'g:i A', strtotime($t));
    return $f($s['am_in']) . '–' . $f($s['am_out']) . ' · ' . $f($s['pm_in']) . '–' . $f($s['pm_out']);
}

function att_record(int $employeeId, string $date): ?array
{
    $stmt = db()->prepare('SELECT * FROM daily_time_records WHERE employee_id = ? AND work_date = ?');
    $stmt->bind_param('is', $employeeId, $date);
    $stmt->execute();
    $r = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $r ?: null;
}

/* ---------------------------------------------------------------- punches and the work day */

/**
 * Numbers punches 1..6 by their type, in time order: in → 1, break_out → 2, break_in → 3, out → 4, then in → 5, out → 6.
 * An afternoon half day starts with break_in, so its punches are steps 3 and 4.
 */
function att_number_punches(array $rows): array
{
    $out = [];
    $last = 0;
    foreach ($rows as $r) {
        for ($s = $last + 1; $s <= 6; $s++) {
            if (ATT_STEPS[$s]['type'] === $r['punch_type']) { $out[$s] = $r; $last = $s; break; }
        }
    }
    return $out;
}

function att_last_step(array $p): int
{
    return $p ? max(array_keys($p)) : 0;
}

/** Punches of the work day that started at $start (step => row). */
function att_day_punches(int $employeeId, string $start): array
{
    $end = date('Y-m-d H:i:s', strtotime($start) + ATT_SESSION_HOURS * 3600);
    $stmt = db()->prepare("SELECT * FROM attendance_punches WHERE employee_id = ? AND punched_at >= ? AND punched_at <= ? AND status NOT IN ('void','rejected') ORDER BY punched_at, id LIMIT 12");
    $stmt->bind_param('iss', $employeeId, $start, $end);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return att_number_punches($rows);
}

function att_state_key(int $last): string
{
    return ['out', 'am', 'lunch', 'pm', 'regular_done', 'ot', 'done'][$last];
}

/**
 * Steps the employee may record now. Normally only the next one; before the first punch, once the scheduled
 * AM out has passed, the day starts with Time In – PM (afternoon half day).
 */
function att_allowed_steps(int $last, ?array $sch, int $now): array
{
    if ($last >= 6) return [];
    if ($last === 0) {
        // Time In AM and Time Out AM are both empty and the morning is over: the first punch is Time In PM.
        // With a schedule: from the scheduled AM out. Without one: from 12:00 noon (ATT_NOON_CUTOFF).
        $cut = ($sch && !$sch['rest'] && $sch['am_out']) ? strtotime($sch['am_out'])
             : strtotime(date('Y-m-d', $now) . ' ' . (defined('ATT_NOON_CUTOFF') ? ATT_NOON_CUTOFF : '12:00'));
        if ($now >= $cut) return [3];
    }
    return [$last + 1];
}

/** Label of a step for this employee now ("Time In – PM (half day)" when the day starts in the afternoon). */
function att_step_label(int $step, int $last): string
{
    return ATT_STEPS[$step]['label'] . ($step === 3 && $last === 0 ? ' (half day)' : '');
}

/**
 * The employee's current work day.
 * Returns ['work_date','record','punches' (step => row),'count','last','next' (step|null),'allowed','state','schedule','calc'].
 */
function att_session(array $emp, ?int $now = null): array
{
    $now ??= time();
    $eid = (int) $emp['id'];
    $today = date('Y-m-d', $now);
    foreach ([$today, date('Y-m-d', strtotime('-1 day', $now))] as $d) {
        $r = att_record($eid, $d);
        if (!$r || !$r['actual_in']) continue;
        $p = att_day_punches($eid, $r['actual_in']);
        if (!$p) continue;
        $last = att_last_step($p);
        $open = strtotime($r['actual_in']) + ATT_SESSION_HOURS * 3600 > $now;
        // Today's day always continues. Yesterday's continues only while a segment is still open (night shift).
        if ($d === $today || ($open && in_array($last, [1, 2, 3, 5], true))) {
            $sch = att_schedule($emp, $d);
            $allowed = att_allowed_steps($last, $sch, $now);
            return ['work_date' => $d, 'record' => $r, 'punches' => $p, 'count' => count($p), 'last' => $last, 'next' => $allowed[0] ?? null,
                    'allowed' => $allowed, 'state' => att_state_key($last), 'schedule' => $sch, 'calc' => att_compute($p, $sch, $now, false)];
        }
    }
    $sch = att_schedule($emp, $today);
    $allowed = att_allowed_steps(0, $sch, $now);
    return ['work_date' => $today, 'record' => att_record($eid, $today), 'punches' => [], 'count' => 0, 'last' => 0, 'next' => $allowed[0],
            'allowed' => $allowed, 'state' => 'out', 'schedule' => $sch, 'calc' => att_compute([], $sch, $now, false)];
}

/** Kept for older callers: 'out' (can time in), 'in' (working / on break), 'done'. */
function att_state(array $emp, ?int $now = null): array
{
    $s = att_session($emp, $now);
    $map = ['out' => 'out', 'am' => 'in', 'lunch' => 'in', 'pm' => 'in', 'regular_done' => 'done', 'ot' => 'in', 'done' => 'done'];
    return ['state' => $map[$s['state']], 'record' => $s['record'], 'work_date' => $s['work_date'], 'session' => $s];
}

/**
 * Checks a new punch against the employee's day. Returns null when allowed, else the message to show.
 */
function att_check_step(array $ses, int $step, ?int $now = null): ?string
{
    $now ??= time();
    if (!$ses['allowed']) return 'Your time record for today is complete.';
    if (!in_array($step, $ses['allowed'], true)) {
        return 'The next step is "' . att_step_label($ses['allowed'][0], $ses['last']) . '". Reload the page.';
    }
    $gap = defined('ATT_MIN_GAP_SECONDS') ? (int) ATT_MIN_GAP_SECONDS : ATT_MIN_GAP_DEFAULT;
    if ($ses['punches'] && $gap > 0) {
        $prev = strtotime(end($ses['punches'])['punched_at']);
        if ($now - $prev < $gap) return 'Already recorded at ' . date('g:i A', $prev) . '. Wait a minute before the next step.';
    }
    return null;
}

/** Message after a punch: "Time In – AM recorded at 7:42 AM. Late 12m." */
function att_punch_message(int $step, int $lastBefore, string $at, array $after): string
{
    $c = $after['calc'];
    $msg = att_step_label($step, $lastBefore) . ' recorded at ' . date('g:i A', strtotime($at)) . '.';
    if ($step === 1 && $c['late_am']) $msg .= ' Late ' . fmt_minutes($c['late_am']) . '.';
    if ($step === 3 && $c['late_pm']) $msg .= ' Late ' . fmt_minutes($c['late_pm']) . ' after lunch.';
    if ($step === 2 && $c['ut_am']) $msg .= ' Undertime ' . fmt_minutes($c['ut_am']) . '.';
    if ($step === 4) $msg .= ($c['ut_pm'] && $c['half'] !== 'am' ? ' Undertime ' . fmt_minutes($c['ut_pm']) . '.' : '') . ' Regular hours today: ' . fmt_minutes($c['regular']) . '.';
    if ($step === 6) $msg .= ' Overtime: ' . fmt_minutes($c['ot']) . '. Total today: ' . fmt_minutes($c['total']) . '.';
    return $msg;
}

/** Is the work day over (no more punches expected)? */
function att_is_final(string $date, ?array $sch, int $now): bool
{
    $end = strtotime("$date 23:59:59");
    if ($sch && !$sch['rest'] && $sch['pm_out']) $end = max($end, strtotime($sch['pm_out']) + ATT_FINAL_AFTER_H * 3600);
    return $now > $end;
}

/**
 * Hours of a day from its punches (step => row or ['punched_at' => …]).
 * $now: counts an open segment up to now (live view). $final: the day is over, so a missing half is a half day
 * and a missing time-out is a missing log.
 * Minutes: am, pm, ot, regular, total, late_am, late_pm, late, ut_am, ut_pm, undertime.
 * Flags: half ('am'|'pm'|null), missing (bool), scheduled (bool). running = the open segment while working.
 */
function att_compute(array $p, ?array $sch, ?int $now = null, bool $final = true): array
{
    $t = fn (int $s) => isset($p[$s]) ? strtotime($p[$s]['punched_at']) : null;
    $mins = fn (?int $a, ?int $b) => ($a !== null && $b !== null && $b > $a) ? intdiv($b - $a, 60) : 0;
    $last = att_last_step($p);
    $scheduled = $sch && !$sch['rest'] && $sch['am_in'];
    $c = ['straight' => false, 'am' => 0, 'pm' => 0, 'ot' => 0, 'late_am' => 0, 'late_pm' => 0, 'ut_am' => 0, 'ut_pm' => 0, 'half' => null, 'missing' => false,
          'scheduled' => (bool) $scheduled, 'running' => null, 'open_since' => null];
    // Segment end: its time-out, or now while it is the open segment
    $end = function (int $in, int $out) use ($t, $now, $last, $final) {
        if ($t($out) !== null) return $t($out);
        return ($now !== null && !$final && $last === $in) ? $now : null;
    };
    $within = function (?int $a, ?int $b, int $s1, int $s2) use ($mins) {
        if ($a === null || $b === null) return 0;
        return $mins(max($a, $s1), min($b, $s2));
    };
    // Time in and time out with no lunch punches (older records, or nobody punched lunch): one continuous stretch
    $straight = $t(1) !== null && $t(4) !== null && $t(2) === null && $t(3) === null;
    $c['straight'] = $straight;
    if ($scheduled) {
        [$a1, $a2, $p1, $p2] = array_map('strtotime', [$sch['am_in'], $sch['am_out'], $sch['pm_in'], $sch['pm_out']]);
        $c['am'] = $straight ? $within($t(1), $t(4), $a1, $a2) : $within($t(1), $end(1, 2), $a1, $a2);
        $c['pm'] = $straight ? $within($t(1), $t(4), $p1, $p2) : $within($t(3), $end(3, 4), $p1, $p2);
        if ($straight && $t(4) < $a2) $c['ut_am'] = $mins($t(4), $a2);
        $grace = (int) $sch['grace'] * 60;
        if ($t(1) !== null && $t(1) > $a1 + $grace) $c['late_am'] = $mins($a1, $t(1));
        if ($t(2) !== null && $t(2) < $a2) $c['ut_am'] = $mins($t(2), $a2);
        if ($t(3) !== null && $t(3) > $p1 + $grace) $c['late_pm'] = $mins($p1, $t(3));
        if ($t(4) !== null && $t(4) < $p2) $c['ut_pm'] = $mins(max($t(4), $straight ? $p1 : $t(4)), $p2);
        // Half day: the day started in the afternoon, or ended after the morning
        if ($t(1) === null && $t(2) === null && ($t(3) !== null || $t(4) !== null)) { $c['half'] = 'am'; $c['ut_am'] = $mins($a1, $a2); }
        elseif ($final && $t(2) !== null && $t(3) === null) { $c['half'] = 'pm'; $c['ut_pm'] = $mins($p1, $p2); }
    } else {
        $c['am'] = $straight ? $mins($t(1), $t(4)) : $mins($t(1), $end(1, 2));
        $c['pm'] = $straight ? 0 : $mins($t(3), $end(3, 4));
    }
    $c['ot'] = $mins($t(5), $end(5, 6));
    if ($now !== null && !$final && in_array($last, [1, 3, 5], true) && $t($last + 1) === null) {
        $c['running'] = ['am', '', 'pm', '', 'ot'][$last - 1];
        $c['open_since'] = date('c', $t($last));
    }
    if ($final) $c['missing'] = ($t(1) !== null && $t(2) === null && !$straight) || ($t(3) !== null && $t(4) === null) || ($t(5) !== null && $t(6) === null);
    $c['regular'] = $c['am'] + $c['pm'];
    $c['total'] = $c['regular'] + $c['ot'];
    $c['late'] = $c['late_am'] + $c['late_pm'];
    $c['undertime'] = $c['ut_am'] + $c['ut_pm'];
    return $c;
}

/** Status of a day: one of the ATT_DAY_CHIPS labels. */
function att_status(array $c, ?array $sch, array $p, bool $final, bool $onLeave, bool $holiday): string
{
    if (!$p) {
        if ($onLeave) return 'On leave';
        if ($holiday) return 'Holiday';
        if ($sch && $sch['rest']) return 'Rest day';
        if (!$sch) return 'No schedule';
        return $final ? 'Absent' : 'Not yet in';
    }
    if (!$final) return 'In progress';
    if ($c['missing']) return 'Incomplete';
    if ($c['half']) return 'Half day';
    if (!$c['scheduled']) return 'Complete';
    if ($c['late'] && $c['undertime']) return 'Late · Undertime';
    if ($c['late']) return 'Late';
    if ($c['undertime']) return 'Undertime';
    return 'Present';
}

/** Map the overtime module's day type to the values daily_time_records accepts. */
function att_day_type(array $emp, string $date): string
{
    $t = day_info($emp, $date, hr_policy((int) $emp['company_id']))['type'];
    $allowed = ['regular', 'rest_day', 'regular_holiday', 'special_holiday', 'regular_holiday_rest_day', 'special_holiday_rest_day', 'double_holiday'];
    if ($t === 'double_holiday_rest_day') return 'double_holiday';
    return in_array($t, $allowed, true) ? $t : 'regular';
}

/** Approved overtime minutes filed for that work date (overtime module). */
function att_ot_approved(int $employeeId, string $date): int
{
    $stmt = db()->prepare("SELECT COALESCE(SUM(approved_minutes), 0) FROM overtime_requests WHERE employee_id = ? AND work_date = ? AND status = 'approved'");
    $stmt->bind_param('is', $employeeId, $date);
    $stmt->execute();
    $m = (int) $stmt->get_result()->fetch_row()[0];
    $stmt->close();
    return $m;
}

/** The work site to check against: the employee's assigned work location, else the nearest active site of the company. */
function att_site(array $emp, ?float $lat, ?float $lng): ?array
{
    $db = db();
    $cid = (int) $emp['company_id'];
    if (!empty($emp['work_location_id'])) {
        $s = $db->query('SELECT * FROM work_locations WHERE id = ' . (int) $emp['work_location_id'] . ' AND latitude IS NOT NULL')->fetch_assoc();
        if ($s) { $s['assigned'] = true; return $s; }
    }
    if ($lat === null) return null;
    $best = null;
    foreach ($db->query("SELECT * FROM work_locations WHERE company_id = $cid AND is_active = 1 AND latitude IS NOT NULL")->fetch_all(MYSQLI_ASSOC) as $s) {
        $s['distance'] = distance_m($lat, $lng, (float) $s['latitude'], (float) $s['longitude']);
        if (!$best || $s['distance'] < $best['distance']) $best = $s;
    }
    if ($best) $best['assigned'] = false;
    return $best;
}

/** Human label for a location, e.g. "Main Office" or "Outside Main Office (350 m away)". */
function att_location_label(?array $site, ?float $distance, ?float $lat, ?float $lng): string
{
    if ($lat === null) return 'Location not shared';
    if ($site && $distance !== null) {
        $d = $distance < 1000 ? round($distance) . ' m' : number_format($distance / 1000, 1) . ' km';
        return $distance <= (float) $site['geofence_radius_m'] ? $site['name'] : 'Outside ' . $site['name'] . " ($d away)";
    }
    return number_format($lat, 5) . ', ' . number_format($lng, 5);
}

/**
 * Saves the computed day into daily_time_records (and checks the tardiness memo).
 * $calc must come from att_compute with the day's schedule.
 */
function att_store_day(array $emp, array $rec, array $p, ?array $sch, array $c): void
{
    if (in_array($rec['status'], ['approved', 'locked'], true)) return;   // approved / payroll-locked days never change
    $eid = (int) $emp['id'];
    $date = $rec['work_date'];
    $first = $p ? reset($p)['punched_at'] : $rec['actual_in'];
    $out = $p[4]['punched_at'] ?? null;
    $ot = min($c['ot'], att_ot_approved($eid, $date));
    $missing = (int) $c['missing'];
    $review = (int) (bool) array_filter($p, fn ($x) => $x['status'] === 'flagged');
    $status = in_array($rec['status'], ['approved', 'locked'], true) ? $rec['status'] : ($review ? 'for_review' : 'open');
    $sIn = $sch['scheduled_in'] ?? null;
    $sOut = $sch['scheduled_out'] ?? null;
    $schId = $sch['schedule_id'] ?? null;
    $rid = (int) $rec['id'];
    $stmt = db()->prepare('UPDATE daily_time_records SET actual_in = ?, actual_out = ?, scheduled_in = ?, scheduled_out = ?, schedule_id = ?,
                           worked_minutes = ?, late_minutes = ?, undertime_minutes = ?, overtime_minutes = ?, has_missing_log = ?, status = ?,
                           computed_at = NOW() WHERE id = ?');
    $stmt->bind_param('ssssiiiiiisi', $first, $out, $sIn, $sOut, $schId, $c['regular'], $c['late'], $c['undertime'], $ot, $missing, $status, $rid);
    $stmt->execute();
    $stmt->close();
    att_memo_check($emp, $date);
}

/** Recomputes the day's record from its punches (after a punch, or when overtime gets approved). */
function att_recompute_day(array $emp, string $date, ?int $now = null): void
{
    $now ??= time();
    $rec = att_record((int) $emp['id'], $date);
    if (!$rec || !$rec['actual_in']) return;
    $p = att_day_punches((int) $emp['id'], $rec['actual_in']);
    $sch = att_schedule($emp, $date);
    att_store_day($emp, $rec, $p, $sch, att_compute($p, $sch, $now, att_is_final($date, $sch, $now)));
}

/* ---------------------------------------------------------------- tardiness memo */

/** Late minutes of an employee in the month of $date (from daily_time_records). */
function att_month_late(int $employeeId, string $date): int
{
    $first = date('Y-m-01', strtotime($date));
    $last = date('Y-m-t', strtotime($date));
    return (int) db_value('SELECT COALESCE(SUM(late_minutes), 0) FROM daily_time_records WHERE employee_id = ? AND work_date BETWEEN ? AND ?',
                          [$employeeId, $first, $last]);
}

/**
 * Creates the tardiness memo when the month's late minutes reach the threshold (once per employee and month),
 * keeps its total up to date afterwards, and notifies HR, the supervisor and the employee when it is created.
 */
function att_memo_check(array $emp, string $date): void
{
    $eid = (int) $emp['id'];
    $cid = (int) $emp['company_id'];
    $total = att_month_late($eid, $date);
    $limit = att_memo_threshold();
    $month = date('Y-m-01', strtotime($date));
    $existing = db_row("SELECT id, total_minutes FROM attendance_memos WHERE employee_id = ? AND memo_type = 'tardiness' AND period_month = ?", [$eid, $month]);
    if ($existing) {
        if ((int) $existing['total_minutes'] !== $total) db_exec('UPDATE attendance_memos SET total_minutes = ? WHERE id = ?', [$total, (int) $existing['id']]);
        return;
    }
    if ($total < $limit) return;
    $stmt = db()->prepare("INSERT IGNORE INTO attendance_memos (company_id, employee_id, memo_type, period_month, total_minutes, threshold_minutes) VALUES (?, ?, 'tardiness', ?, ?, ?)");
    $stmt->bind_param('iisii', $cid, $eid, $month, $total, $limit);
    $stmt->execute();
    $memoId = (int) db()->insert_id;
    $stmt->close();
    if (!$memoId) return;
    $name = trim($emp['first_name'] . ' ' . $emp['last_name']);
    $mLabel = date('F Y', strtotime($month));
    $link = 'memos.php?id=' . $memoId;
    $key = "memo_tardiness:$eid:$month";
    foreach (hr_user_ids($cid) as $uid) {
        notify_user($uid, $cid, 'attendance_memo', "Tardiness memo: $name", "$name reached " . fmt_minutes($total) . " late in $mLabel (limit " . fmt_minutes($limit) . ').', $link, $key);
    }
    if ($sup = user_of_employee($emp['supervisor_id'] ? (int) $emp['supervisor_id'] : null)) {
        notify_user($sup, $cid, 'attendance_memo', "Tardiness memo: $name", "$name reached " . fmt_minutes($total) . " late in $mLabel.", $link, $key);
    }
    if ($me = user_of_employee($eid)) {
        notify_user($me, $cid, 'attendance_memo', "Tardiness memo for $mLabel", 'Your late minutes this month reached ' . fmt_minutes($total) . '. Please read and acknowledge the memo.', $link, $key);
    }
    audit($cid, current_user()['id'] ?? null, 'attendance_memos', $memoId, 'memo_created', ['month' => $month, 'total_minutes' => $total, 'threshold' => $limit]);
}

/* ---------------------------------------------------------------- saving a punch */

/**
 * Saves one punch of the cycle and updates the day.
 * $p: step, at, lat, lng, accuracy, snapshot, client_uuid, device_time, face => ['result','score'|null,'reason'|null], session,
 *     optional device_id and kiosk_site (work_locations row of a kiosk: the punch is at that site, no GPS needed).
 * Returns ['id','status','reasons','distance','location','accuracy'].
 */
function att_save_punch(array $emp, array $p): array
{
    $db = db();
    $eid = (int) $emp['id'];
    $cid = (int) $emp['company_id'];
    $lat = $p['lat'];
    $lng = $p['lng'];
    $acc = $p['accuracy'];
    $reasons = [];
    if (!empty($p['kiosk_site'])) {
        $site = $p['kiosk_site'];
        $dist = 0.0;
        $inside = 1;
    } else {
        $site = att_site($emp, $lat, $lng);
        $dist = ($site && $lat !== null) ? distance_m($lat, $lng, (float) $site['latitude'], (float) $site['longitude']) : null;
        $inside = $dist === null ? null : (int) ($dist <= (float) $site['geofence_radius_m']);
        if ($lat === null) $reasons[] = 'no GPS';
        elseif ($acc !== null && $acc > ATT_MAX_ACCURACY_M) $reasons[] = 'GPS accuracy ' . round($acc) . ' m';
        if ($inside === 0) $reasons[] = 'outside ' . $site['name'];
    }
    if (!empty($p['face']['reason'])) $reasons[] = $p['face']['reason'];
    if (!empty($p['liveness']['reason'])) $reasons[] = $p['liveness']['reason'];      // anti-photo check not confirmed
    $status = $reasons ? 'flagged' : 'valid';
    $siteId = ($site && !empty($site['id'])) ? (int) $site['id'] : null;
    $distR = $dist !== null ? round($dist, 2) : null;
    $type = ATT_STEPS[$p['step']]['type'];
    $vr = $p['face']['result'] ?? 'manual';
    $fs = $p['face']['score'] ?? null;
    $device = $p['device_id'] ?? null;

    $stmt = $db->prepare("INSERT INTO attendance_punches (company_id, employee_id, client_uuid, punch_type, punched_at, device_time, device_id, work_location_id,
        latitude, longitude, gps_accuracy_m, distance_from_site_m, within_geofence, face_match_score, verification_result, snapshot_path, status,
        liveness_score, liveness_result, liveness_snapshot_path)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
    $ls = isset($p['liveness']['score']) ? (float) $p['liveness']['score'] : null;
    $lr = $p['liveness']['result'] ?? null;
    if ($lr === 'off') $lr = null;
    $le = $p['liveness']['evidence'] ?? null;
    $stmt->bind_param('iissssiiddddidsssdss', $cid, $eid, $p['client_uuid'], $type, $p['at'], $p['device_time'], $device, $siteId,
                      $lat, $lng, $acc, $distR, $inside, $fs, $vr, $p['snapshot'], $status, $ls, $lr, $le);
    $stmt->execute();
    $punchId = (int) $db->insert_id;
    $stmt->close();

    $date = $p['session']['work_date'];
    if ((int) $p['session']['count'] === 0) {
        // First punch of the day: open the daily time record
        $sch = att_schedule($emp, $date);
        $dayType = att_day_type($emp, $date);
        $schId = $sch['schedule_id'] ?? null;
        $sIn = $sch['scheduled_in'] ?? null;
        $sOut = $sch['scheduled_out'] ?? null;
        $leave = db_value("SELECT d.leave_application_id FROM leave_application_days d JOIN leave_applications a ON a.id = d.leave_application_id
                           WHERE d.employee_id = ? AND a.status = 'approved' AND d.leave_date = ? LIMIT 1", [$eid, $date]);
        $leaveId = $leave !== null ? (int) $leave : null;
        $stmt = $db->prepare("INSERT INTO daily_time_records (company_id, employee_id, work_date, schedule_id, scheduled_in, scheduled_out, actual_in, day_type,
                                  leave_application_id, status, computed_at)
                              VALUES (?,?,?,?,?,?,?,?,?,'open', NOW())
                              ON DUPLICATE KEY UPDATE actual_in = VALUES(actual_in), actual_out = NULL, schedule_id = VALUES(schedule_id),
                                 scheduled_in = VALUES(scheduled_in), scheduled_out = VALUES(scheduled_out), day_type = VALUES(day_type),
                                 is_absent = 0, computed_at = NOW()");
        $stmt->bind_param('iisissssi', $cid, $eid, $date, $schId, $sIn, $sOut, $p['at'], $dayType, $leaveId);
        $stmt->execute();
        $stmt->close();
    }
    att_recompute_day($emp, $date);
    audit($cid, current_user()['id'] ?? null, 'attendance_punches', $punchId, 'punch_step_' . $p['step'],
          ['step' => ATT_STEPS[$p['step']]['label'], 'status' => $status, 'reasons' => $reasons, 'face' => $vr, 'face_score' => $fs,
           'distance_m' => $distR, 'accuracy_m' => $acc, 'device_id' => $device]);
    return ['id' => $punchId, 'status' => $status, 'reasons' => $reasons, 'distance' => $dist,
            'location' => !empty($p['kiosk_site']) ? $site['name'] : att_location_label($site, $dist, $lat, $lng), 'accuracy' => $acc];
}

/** May the signed-in user see this employee's attendance (selfies included)? */
function can_view_attendance(int $employeeId): bool
{
    $u = current_user();
    if (!$u) return false;
    if ((int) ($u['employee_id'] ?? 0) === $employeeId) return true;
    $emp = att_employee($employeeId);
    if (!$emp || !in_array((int) $emp['company_id'], allowed_company_ids(), true)) return false;
    if (user_can('attendance.manage')) return true;
    return user_can('team.view') && in_array($employeeId, team_employee_ids($u), true);
}

/* ---------------------------------------------------------------- day lists (history, records, time log) */

/** Approved leave days: [employee_id][date] => leave_application_id */
function att_leave_map(array $employeeIds, string $from, string $to): array
{
    if (!$employeeIds) return [];
    $ids = implode(',', array_map('intval', $employeeIds));
    $stmt = db()->prepare("SELECT d.employee_id, d.leave_date, d.leave_application_id FROM leave_application_days d
                           JOIN leave_applications a ON a.id = d.leave_application_id
                           WHERE a.status = 'approved' AND d.employee_id IN ($ids) AND d.leave_date BETWEEN ? AND ?");
    $stmt->bind_param('ss', $from, $to);
    $stmt->execute();
    $map = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) $map[(int) $r['employee_id']][$r['leave_date']] = (int) $r['leave_application_id'];
    $stmt->close();
    return $map;
}

/** Holidays in the range that are days off (special working days excluded). */
function att_holiday_rows(string $from, string $to): array
{
    $stmt = db()->prepare("SELECT * FROM holidays WHERE holiday_date BETWEEN ? AND ? AND holiday_type <> 'special_working'");
    $stmt->bind_param('ss', $from, $to);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

function att_holiday_for(array $holidays, array $emp, string $date): ?array
{
    foreach ($holidays as $h) {
        if ($h['holiday_date'] !== $date) continue;
        if ($h['company_id'] !== null && (int) $h['company_id'] !== (int) $emp['company_id']) continue;
        if ($h['org_unit_id'] !== null && !in_array((int) $h['org_unit_id'], [(int) ($emp['org_unit_id'] ?? 0), (int) ($emp['branch_id'] ?? 0)], true)) continue;
        return $h;
    }
    return null;
}

/**
 * One row per employee and date with schedule, punches, hours and status.
 * $emps: employee rows (id, company_id, first_name, last_name, employee_no, date_hired, …).
 * $withEmpty: also list scheduled days without punches (absent, rest day, leave, holiday).
 * Stored daily_time_records that no longer match the punches and schedule are corrected on the way.
 */
function att_days(array $emps, string $from, string $to, bool $withEmpty = true, ?int $now = null): array
{
    $now ??= time();
    $byId = [];
    foreach ($emps as $e) $byId[(int) $e['id']] = $e;
    if (!$byId || $from > $to) return [];
    $ids = implode(',', array_keys($byId));
    $db = db();

    $dtr = [];
    $stmt = $db->prepare("SELECT * FROM daily_time_records WHERE employee_id IN ($ids) AND work_date BETWEEN ? AND ? ORDER BY work_date");
    $stmt->bind_param('ss', $from, $to);
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) $dtr[(int) $r['employee_id']][$r['work_date']] = $r;
    $stmt->close();

    $punches = [];
    if ($dtr) {
        $pFrom = $from . ' 00:00:00';
        $pTo = date('Y-m-d', strtotime("$to +2 day")) . ' 00:00:00';
        $stmt = $db->prepare("SELECT p.*, wl.name AS site_name FROM attendance_punches p LEFT JOIN work_locations wl ON wl.id = p.work_location_id
                               WHERE p.employee_id IN ($ids) AND p.punched_at >= ? AND p.punched_at < ? AND p.status NOT IN ('void','rejected') ORDER BY p.punched_at, p.id");
        $stmt->bind_param('ss', $pFrom, $pTo);
        $stmt->execute();
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $p) $punches[(int) $p['employee_id']][] = $p;
        $stmt->close();
    }
    $sched = att_schedule_map($byId, $from, $to);
    $leave = att_leave_map(array_keys($byId), $from, $to);
    $holidays = att_holiday_rows($from, $to);
    $today = date('Y-m-d', $now);
    $out = [];

    foreach ($byId as $eid => $e) {
        $starts = [];
        foreach ($dtr[$eid] ?? [] as $d => $r) if ($r['actual_in']) $starts[$d] = strtotime($r['actual_in']);
        $dates = array_keys($starts);
        for ($d = $from; $d <= $to; $d = date('Y-m-d', strtotime("$d +1 day"))) {
            $r = $dtr[$eid][$d] ?? null;
            $s = $sched[$eid][$d] ?? null;
            $p = [];
            if (isset($starts[$d])) {
                $start = $starts[$d];
                $stop = $start + ATT_SESSION_HOURS * 3600;
                $i = array_search($d, $dates, true);
                if (isset($dates[$i + 1])) $stop = min($stop, $starts[$dates[$i + 1]] - 1);
                $list = array_values(array_filter($punches[$eid] ?? [], fn ($x) => ($ts = strtotime($x['punched_at'])) >= $start && $ts <= $stop));
                $p = att_number_punches($list);
            }
            $onLeave = isset($leave[$eid][$d]);
            if (!$p) {
                if (!$withEmpty || $d > $today) continue;
                if (!empty($e['date_hired']) && $d < $e['date_hired']) continue;
                if (!empty($e['separation_date']) && $d > $e['separation_date']) continue;
                if (!$s && !$onLeave) continue;
            }
            $final = att_is_final($d, $s, $now);
            $calc = att_compute($p, $s, $final ? null : $now, $final);
            $holiday = att_holiday_for($holidays, $e, $d);
            $status = att_status($calc, $s, $p, $final, $onLeave, (bool) $holiday);
            if ($r && $p && !in_array($r['status'], ['approved', 'locked'], true) && ((int) $r['worked_minutes'] !== $calc['regular'] || (int) $r['late_minutes'] !== $calc['late']
                    || (int) $r['undertime_minutes'] !== $calc['undertime'] || (int) $r['has_missing_log'] !== (int) $calc['missing'])) {
                att_store_day($e, $r, $p, $s, $calc);
                $r = att_record($eid, $d);
            }
            $out[] = [
                'employee_id' => $eid, 'company_id' => (int) ($e['company_id'] ?? 0), 'work_date' => $d, 'first_name' => $e['first_name'], 'last_name' => $e['last_name'],
                'employee_no' => $e['employee_no'], 'org_unit_id' => $e['org_unit_id'] ?? null, 'record' => $r, 'schedule' => $s,
                'punches' => $p, 'calc' => $calc, 'status' => $status, 'final' => $final, 'on_leave' => $onLeave, 'holiday' => $holiday,
                'day_type' => $r['day_type'] ?? 'regular', 'overtime_minutes' => (int) ($r['overtime_minutes'] ?? 0),
                'flagged' => (bool) array_filter($p, fn ($x) => $x['status'] === 'flagged'),
                'site_name' => $p ? (reset($p)['site_name'] ?? null) : null,
            ];
        }
    }
    usort($out, fn ($a, $b) => [$b['work_date'], $a['last_name'], $a['first_name']] <=> [$a['work_date'], $b['last_name'], $b['first_name']]);
    return $out;
}

/** Employee rows for att_days. $ids = null: every active employee in the user's companies. */
function att_employees(?array $ids = null): array
{
    if ($ids !== null && !$ids) return [];
    $where = $ids === null ? company_filter('company_id') . " AND employment_status <> 'separated'" : 'id IN (' . implode(',', array_map('intval', $ids)) . ')';
    return db()->query("SELECT id, company_id, employee_no, first_name, last_name, org_unit_id, branch_id, supervisor_id, date_hired, separation_date, photo_path
                        FROM employees WHERE deleted_at IS NULL AND $where ORDER BY last_name, first_name")->fetch_all(MYSQLI_ASSOC);
}

/** Days with punches (and, with $withEmpty, absences, rest days, leave) for a list of employees; null = everyone allowed. */
function att_records(?array $employeeIds, string $from, string $to, bool $withEmpty = false): array
{
    return att_days(att_employees($employeeIds), $from, $to, $withEmpty);
}

/** Table cell for one punch: time, selfie thumbnail, face / GPS flags. */
function att_punch_cell(?array $p): string
{
    if (!$p) return '<span class="t-empty">—</span>';
    $time = e(date('g:i A', strtotime($p['punched_at'])));
    $html = '<span class="punch">';
    if ($p['snapshot_path']) $html .= '<a href="private_file.php?punch=' . (int) $p['id'] . '" target="_blank" rel="noopener" class="punch__img"><img class="selfie" loading="lazy" src="private_file.php?punch=' . (int) $p['id'] . '" alt="Selfie at ' . $time . '" onerror="this.style.visibility=\'hidden\'"></a>';
    $html .= '<span class="punch__time">' . $time;
    $flags = [];
    if ($p['verification_result'] === 'verified') $html .= ' <span class="face-ok" title="Face matched (score ' . (int) round((float) $p['face_match_score'] * 100) . ')">' . icon('check-circle') . '</span>';
    if (in_array($p['verification_result'], ['no_match', 'no_face', 'spoof_detected', 'low_quality'], true)) $flags[] = $p['verification_result'] === 'no_face' ? 'No face' : 'Face mismatch';
    $ob = ($p['verification_result'] ?? '') === 'manual' && (require_once __DIR__ . '/ob_lib.php') && ob_punch_is((int) $p['id']);
    if ($ob) $flags[] = 'Official business';                              // filled in by HR (Official business page), no GPS by design
    elseif ($p['latitude'] === null) $flags[] = 'No GPS';
    elseif ((string) $p['within_geofence'] === '0') $flags[] = 'Outside site';
    elseif ($p['gps_accuracy_m'] !== null && (float) $p['gps_accuracy_m'] > ATT_MAX_ACCURACY_M) $flags[] = 'Weak GPS';
    if ($flags) $html .= '<span class="punch__flag">' . e(implode(' · ', $flags)) . '</span>';
    return $html . '</span></span>';
}

/** "7h 45m" or "—". */
function att_hm(int $minutes): string
{
    return $minutes > 0 ? fmt_minutes($minutes) : '—';
}

/**
 * Month summary for an employee: distribution (on time, late, on leave, absent), totals, and the last 7 days (regular + overtime hours).
 */
function att_month_summary(array $emp, ?string $month = null): array
{
    $month ??= date('Y-m');
    $first = "$month-01";
    $last = min(date('Y-m-t', strtotime($first)), date('Y-m-d'));
    $weekFrom = date('Y-m-d', strtotime('-6 day'));
    $rows = att_days([$emp], min($first, $weekFrom), max($last, date('Y-m-d')), true);
    $byDate = [];
    foreach ($rows as $r) $byDate[$r['work_date']] = $r;
    $dist = ['On time' => 0, 'Late' => 0, 'On leave' => 0, 'Absent' => 0];
    $regular = 0; $ot = 0; $lateMin = 0; $utMin = 0;
    foreach ($byDate as $d => $r) {
        if ($d < $first || $d > $last) continue;
        if ($r['punches']) {
            $dist[$r['calc']['late'] > 0 ? 'Late' : 'On time']++;
            $regular += $r['calc']['regular']; $ot += $r['calc']['ot']; $lateMin += $r['calc']['late']; $utMin += $r['calc']['undertime'];
        } elseif ($r['status'] === 'On leave') {
            $dist['On leave']++;
        } elseif ($r['status'] === 'Absent') {
            $dist['Absent']++;
        }
    }
    $week = [];
    for ($i = 6; $i >= 0; $i--) {
        $d = date('Y-m-d', strtotime("-$i day"));
        $r = $byDate[$d] ?? null;
        $week[] = ['label' => date('D', strtotime($d)), 'date' => $d, 'regular' => $r ? round($r['calc']['regular'] / 60, 2) : 0, 'ot' => $r ? round($r['calc']['ot'] / 60, 2) : 0];
    }
    return ['distribution' => $dist, 'week' => $week, 'regular_minutes' => $regular, 'ot_minutes' => $ot, 'late_minutes' => $lateMin,
            'undertime_minutes' => $utMin, 'worked_minutes' => $regular + $ot, 'month' => $month, 'memo_limit' => att_memo_threshold()];
}

/**
 * The time-record table used by My History, Attendance records and Team attendance.
 * Columns: [Employee], Date, AM In, AM Out, PM In, PM Out, OT In, OT Out, Regular, Overtime, Total, Late, Undertime, Status.
 */
function render_dtr_table(array $rows, bool $withEmployee, string $empty = 'No time records for this period.'): void
{
    if (!$rows) { echo '<p class="empty">' . e($empty) . '</p>'; return; }
    echo '<div class="table-wrap"><table class="data data--dtr" data-datatable data-order=\'[[' . ($withEmployee ? 1 : 0) . ',"desc"]]\' data-page-length="25"><thead><tr>';
    if ($withEmployee) echo '<th scope="col">Employee</th>';
    echo '<th scope="col">Date</th>';
    foreach (ATT_STEPS as $s) echo '<th scope="col" class="no-sort">' . e($s['short']) . '</th>';
    echo '<th scope="col" class="num">Regular</th><th scope="col" class="num">Overtime</th><th scope="col" class="num">Total</th><th scope="col" class="num">Late</th><th scope="col" class="num">Undertime</th><th scope="col">Status</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $c = $r['calc'];
        echo '<tr>';
        if ($withEmployee) echo '<td><span class="emp-name">' . e($r['last_name'] . ', ' . $r['first_name']) . '</span><span class="emp-no">' . e($r['employee_no']) . '</span></td>';
        echo '<td data-order="' . e($r['work_date']) . '"><span class="nowrap">' . e(fmt_date($r['work_date'], 'D, M j')) . '</span>'
           . '<span class="emp-no">' . e($r['holiday']['name'] ?? ($r['day_type'] !== 'regular' ? (DAY_TYPE_LABELS[$r['day_type']] ?? $r['day_type']) : att_schedule_text($r['schedule'], true))) . '</span></td>';
        foreach (array_keys(ATT_STEPS) as $i) echo '<td>' . att_punch_cell($r['punches'][$i] ?? null) . '</td>';
        echo '<td class="num" data-order="' . $c['regular'] . '">' . e(att_hm($c['regular'])) . '</td>';
        echo '<td class="num" data-order="' . $c['ot'] . '">' . e(att_hm($c['ot'])) . ($r['overtime_minutes'] && $r['overtime_minutes'] < $c['ot'] ? '<span class="emp-no">' . e(fmt_minutes($r['overtime_minutes'])) . ' approved</span>' : '') . '</td>';
        echo '<td class="num strong" data-order="' . $c['total'] . '">' . e(att_hm($c['total'])) . '</td>';
        echo '<td class="num' . ($c['late'] ? ' neg' : '') . '" data-order="' . $c['late'] . '">' . e(att_hm($c['late'])) . '</td>';
        echo '<td class="num' . ($c['undertime'] ? ' neg' : '') . '" data-order="' . $c['undertime'] . '">' . e(att_hm($c['undertime'])) . '</td>';
        echo '<td>' . att_chip($r['status']) . ($r['flagged'] ? '<span class="emp-no neg">For review</span>' : '') . '</td>';
        echo '</tr>';
    }
    echo '</tbody></table></div>';
}

/**
 * Applies an approved time correction: the punch of $step on the work day $date becomes $at.
 * A wrong punch of that step is voided (kept for audit); the corrected punch is added as a manual log; the daily time record
 * is created when the day had no punches, its first time-in is updated, and the day is recomputed.
 * Approved / payroll-locked days are not changed. Returns the new punch id.
 */
function att_apply_correction(array $emp, string $date, int $step, string $at, int $userId, string $note): int
{
    if (!isset(ATT_STEPS[$step])) throw new InvalidArgumentException('Unknown punch.');
    $eid = (int) $emp['id'];
    $rec = att_record($eid, $date);
    if ($rec && in_array($rec['status'], ['approved', 'locked'], true)) throw new RuntimeException('That day is already approved or locked for payroll.');
    db()->begin_transaction();
    try {
        if ($rec && $rec['actual_in']) {
            $p = att_day_punches($eid, $rec['actual_in']);
            if (isset($p[$step])) db_exec("UPDATE attendance_punches SET status = 'void' WHERE id = ?", [(int) $p[$step]['id']]);
        }
        $h = bin2hex(random_bytes(16));
        $uuid = sprintf('%s-%s-4%s-%x%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 13, 3), 8 + random_int(0, 3), substr($h, 17, 3), substr($h, 20, 12));
        db_exec("INSERT INTO attendance_punches (company_id, employee_id, client_uuid, punch_type, punched_at, verification_result, status) VALUES (?, ?, ?, ?, ?, 'manual', 'valid')",
                [(int) $emp['company_id'], $eid, $uuid, ATT_STEPS[$step]['type'], $at]);
        $pid = (int) db()->insert_id;
        // First punch of the work day (window: the date until the next morning)
        $first = db_value("SELECT MIN(punched_at) FROM attendance_punches WHERE employee_id = ? AND status NOT IN ('void','rejected') AND punched_at >= ? AND punched_at < ?",
                          [$eid, "$date 00:00:00", date('Y-m-d', strtotime("$date +1 day")) . ' 06:00:00']);
        if ($rec) {
            db_exec('UPDATE daily_time_records SET actual_in = ? WHERE id = ?', [$first, (int) $rec['id']]);
        } else {
            $sch = att_schedule($emp, $date);
            db_exec("INSERT INTO daily_time_records (company_id, employee_id, work_date, schedule_id, scheduled_in, scheduled_out, actual_in, day_type, status, computed_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'open', NOW())",
                    [(int) $emp['company_id'], $eid, $date, $sch['schedule_id'] ?? null, $sch['scheduled_in'] ?? null, $sch['scheduled_out'] ?? null, $first, att_day_type($emp, $date)]);
        }
        db()->commit();
    } catch (Throwable $e) {
        db()->rollback();
        throw $e;
    }
    att_recompute_day($emp, $date);
    audit((int) $emp['company_id'], $userId, 'attendance_punches', $pid, 'time_correction', ['date' => $date, 'step' => ATT_STEPS[$step]['label'], 'time' => $at, 'note' => $note]);
    return $pid;
}

/**
 * Accumulated tardiness of one employee for a year (January 1 to today, or the whole year if it is past):
 * ['times' => late days, 'minutes' => total late minutes, 'from', 'to']. Same rules as the monthly summary; read-only.
 */
function att_tardiness_year(array $emp, ?int $year = null): array
{
    $year ??= (int) date('Y');
    $from = "$year-01-01";
    $to = min("$year-12-31", date('Y-m-d'));
    if ($to < $from) return ['times' => 0, 'minutes' => 0, 'from' => $from, 'to' => $from];
    $times = 0; $minutes = 0;
    foreach (att_days([$emp], $from, $to, false) as $r) {
        if (!empty($r['punches']) && ($r['calc']['late'] ?? 0) > 0) { $times++; $minutes += (int) $r['calc']['late']; }
    }
    return ['times' => $times, 'minutes' => $minutes, 'from' => $from, 'to' => $to];
}
