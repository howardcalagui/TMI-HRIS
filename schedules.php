<?php
/**
 * schedules.php — HR Head: work schedules.
 *   ?tab=roster   week view: who works which shift (default)
 *   ?tab=assign   give employees a shift (shifting) or their own times (flexible) for a date range
 *   ?tab=shifts   shift templates: AM in · AM out · PM in · PM out, grace period
 * The schedule decides late and undertime (includes/attendance_lib.php). Tables: shifts, employee_schedules.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/attendance_lib.php';

$user = require_login();
ensure_permissions();
require_permission('schedules.manage');
att_shift_columns();
$db = db();

$companies = [];
foreach ($db->query('SELECT id, name FROM companies WHERE ' . company_filter('id') . ' ORDER BY name')->fetch_all(MYSQLI_ASSOC) as $c) $companies[(int) $c['id']] = $c['name'];
if (!$companies) { flash('bad', 'Add a company first.'); redirect('company.php'); }
$cid = (int) ($_POST['company_id'] ?? $_GET['company'] ?? array_key_first($companies));
if (!isset($companies[$cid])) $cid = (int) array_key_first($companies);
$tab = (string) ($_GET['tab'] ?? $_POST['tab'] ?? 'roster');
if (!in_array($tab, ['roster', 'assign', 'shifts', 'templates'], true)) $tab = 'roster';
$base = 'schedules.php?company=' . $cid . '&tab=';

const SCHED_DAYS = ['mon' => 'Mon', 'tue' => 'Tue', 'wed' => 'Wed', 'thu' => 'Thu', 'fri' => 'Fri', 'sat' => 'Sat', 'sun' => 'Sun'];

/** Shifts of the company with how many future/current schedule days use them. */
function sched_shifts(int $cid): array
{
    $rows = db()->query("SELECT sh.*, (SELECT COUNT(DISTINCT s.employee_id) FROM employee_schedules s WHERE s.shift_id = sh.id AND s.work_date >= CURDATE()) AS people,
                                (SELECT COUNT(*) FROM employee_schedules s WHERE s.shift_id = sh.id) AS uses
                         FROM shifts sh WHERE sh.company_id = $cid ORDER BY sh.code = 'DEFAULT' DESC, sh.is_flexible, sh.start_time, sh.code")->fetch_all(MYSQLI_ASSOC);
    foreach ($rows as &$r) $r['times'] = att_shift_times($r);
    return $rows;
}

/** "7:30 AM" from "07:30:00" */
function sched_t(string $t): string
{
    return date('g:i A', strtotime("2000-01-01 $t"));
}

/**
 * Checks the four times. Returns [minutes from AM in: [0, amOut, pmIn, pmOut], error|null].
 * Times run forward; a time earlier than the one before it is on the next day (night shift).
 */
function sched_check_times(array $t): array
{
    foreach ($t as $k => $v) if (!valid_time($v)) return [null, 'Enter all four times.'];
    $m = [];
    $prev = null;
    foreach (array_values($t) as $v) {
        $x = att_tmin($v);
        while ($prev !== null && $x < $prev) $x += 1440;
        $m[] = $x;
        $prev = $x;
    }
    $m = array_map(fn ($x) => $x - $m[0], $m);
    if ($m[1] - $m[0] < 30) return [null, 'The morning must be at least 30 minutes.'];
    if ($m[3] - $m[2] < 30) return [null, 'The afternoon must be at least 30 minutes.'];
    if ($m[3] > 16 * 60) return [null, 'From AM in to PM out may be at most 16 hours.'];
    return [$m, null];
}

/** Saves a shift (insert or update). $v: code, name, is_flexible, am_in, am_out, pm_in, pm_out, grace, ot_min. Returns id. */
function sched_save_shift(int $cid, array $v, ?int $id): int
{
    [$m] = sched_check_times([$v['am_in'], $v['am_out'], $v['pm_in'], $v['pm_out']]);
    $break = $m[2] - $m[1];
    $req = round((($m[1] - $m[0]) + ($m[3] - $m[2])) / 60, 2);
    $flex = (int) $v['is_flexible'];
    if ($id) {
        $stmt = db()->prepare('UPDATE shifts SET code = ?, name = ?, start_time = ?, end_time = ?, break_start = ?, break_end = ?, break_minutes = ?,
                               grace_period_min = ?, required_hours = ?, ot_min_minutes = ?, is_flexible = ? WHERE id = ? AND company_id = ?');
        $stmt->bind_param('ssssssiidiiii', $v['code'], $v['name'], $v['am_in'], $v['pm_out'], $v['am_out'], $v['pm_in'], $break, $v['grace'], $req, $v['ot_min'], $flex, $id, $cid);
    } else {
        $stmt = db()->prepare('INSERT INTO shifts (company_id, code, name, start_time, end_time, break_start, break_end, break_minutes, grace_period_min,
                               required_hours, ot_min_minutes, is_flexible) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
        $stmt->bind_param('issssssiidii', $cid, $v['code'], $v['name'], $v['am_in'], $v['pm_out'], $v['am_out'], $v['pm_in'], $break, $v['grace'], $req, $v['ot_min'], $flex);
    }
    $stmt->execute();
    $newId = $id ?: (int) db()->insert_id;
    $stmt->close();
    return $newId;
}

/** Reads and validates the shift fields of the form. */
function sched_read_shift(array $errors = []): array
{
    $v = [
        'code' => strtoupper(post_str('code', 20)), 'name' => post_str('name', 100), 'is_flexible' => (int) (($_POST['is_flexible'] ?? '0') === '1'),
        'am_in' => valid_time($_POST['am_in'] ?? '') ?? '', 'am_out' => valid_time($_POST['am_out'] ?? '') ?? '',
        'pm_in' => valid_time($_POST['pm_in'] ?? '') ?? '', 'pm_out' => valid_time($_POST['pm_out'] ?? '') ?? '',
        'grace' => (int) ($_POST['grace'] ?? 0), 'ot_min' => (int) ($_POST['ot_min'] ?? 30),
    ];
    if (!preg_match('/^[A-Z0-9_-]{1,20}$/', $v['code'])) $errors['code'] = 'Use 1–20 letters, numbers, - or _.';
    if ($v['name'] === '') $errors['name'] = 'Enter a name.';
    [, $err] = sched_check_times([$v['am_in'], $v['am_out'], $v['pm_in'], $v['pm_out']]);
    if ($err) $errors['times'] = $err;
    if ($v['grace'] < 0 || $v['grace'] > 60) $errors['grace'] = 'Between 0 and 60 minutes.';
    if ($v['ot_min'] < 0 || $v['ot_min'] > 240) $errors['ot_min'] = 'Between 0 and 240 minutes.';
    return [$v, $errors];
}

/** Recomputes the saved daily records of these employees in the range (after their schedule changed). */
function sched_recompute(array $empIds, string $from, string $to): int
{
    if (!$empIds) return 0;
    $n = 0;
    $empIds = array_values(array_map('intval', $empIds));
    $rows = db_rows('SELECT employee_id, work_date FROM daily_time_records WHERE employee_id IN (' . db_in(count($empIds)) . ") AND work_date BETWEEN ? AND ?
                     AND actual_in IS NOT NULL AND status NOT IN ('approved', 'locked')", array_merge($empIds, [$from, $to]));
    foreach ($rows as $r) {
        $emp = att_employee((int) $r['employee_id']);
        if ($emp) { att_recompute_day($emp, $r['work_date']); $n++; }
    }
    return $n;
}

$employees = $db->query("SELECT e.id, e.employee_no, e.first_name, e.last_name, e.org_unit_id, e.company_id, e.date_hired, e.separation_date,
                                e.branch_id, e.supervisor_id, ou.name AS dept, p.title AS position
                         FROM employees e LEFT JOIN org_units ou ON ou.id = e.org_unit_id LEFT JOIN positions p ON p.id = e.position_id
                         WHERE e.deleted_at IS NULL AND e.company_id = $cid AND e.employment_status IN ('active', 'on_leave')
                         ORDER BY e.last_name, e.first_name")->fetch_all(MYSQLI_ASSOC);
$empById = [];
foreach ($employees as $e) $empById[(int) $e['id']] = $e;
$depts = [];
foreach ($employees as $e) if ($e['org_unit_id']) $depts[(int) $e['org_unit_id']] = $e['dept'];
asort($depts);

$err = [];
$form = null;

/** Schedule templates: a named weekly pattern (shift or rest day per weekday). */
function sched_tpl_schema(): void
{
    // schedule_templates is in the original schema (id, company_id, name, pattern JSON); the app adds created_by
    $have = array_column(db()->query('SHOW COLUMNS FROM schedule_templates')->fetch_all(MYSQLI_ASSOC), 'Field');
    if (!in_array('created_by', $have, true)) db()->query('ALTER TABLE schedule_templates ADD COLUMN created_by BIGINT UNSIGNED NULL');
}
sched_tpl_schema();

/** Days that payroll has locked cannot be rescheduled. */
function sched_locked(int $empId, string $date): bool
{
    return (bool) db_value("SELECT 1 FROM daily_time_records WHERE employee_id = ? AND work_date = ? AND status = 'locked'", [$empId, $date]);
}

/** One roster cell (also returned to the drag-and-drop script). */
function sched_cell_html(?array $s): string
{
    if (!$s) return '<span class="roster__none" title="No schedule">—</span>';
    if ($s['rest']) return '<span class="roster__rest">Rest</span>';
    return '<span class="roster__shift' . ($s['flexible'] ? ' is-flex' : '') . ($s['source'] === 'default' ? ' is-default' : '') . '" title="' . e(($s['name'] ?? '') . ' · ' . att_schedule_text($s)) . '">'
         . '<strong>' . e((string) $s['code']) . '</strong><small>' . e(date('g:i', strtotime($s['am_in']))) . '–' . e(date('g:i', strtotime($s['pm_out']))) . '</small></span>';
}

/** Upserts one schedule day: $value = shift id, 'rest' or 'clear'. Returns false when the day is payroll-locked. */
function sched_set_day(int $cid, int $empId, string $date, $value, int $userId): bool
{
    if (sched_locked($empId, $date)) return false;
    if ($value === 'clear') {
        db_exec('UPDATE daily_time_records SET schedule_id = NULL WHERE employee_id = ? AND work_date = ?', [$empId, $date]);
        db_exec('DELETE FROM employee_schedules WHERE employee_id = ? AND work_date = ?', [$empId, $date]);
        return true;
    }
    $rest = $value === 'rest' ? 1 : 0;
    db_exec('INSERT INTO employee_schedules (company_id, employee_id, work_date, shift_id, is_rest_day, created_by) VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE shift_id = VALUES(shift_id), is_rest_day = VALUES(is_rest_day), created_by = VALUES(created_by)',
            [$cid, $empId, $date, $rest ? null : (int) $value, $rest, $userId]);
    return true;
}

// ------------------------------------------------------------------ drag and drop (JSON)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['op'] ?? '') === 'cell_set') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $fail = function (string $m, int $code = 400) { http_response_code($code); echo json_encode(['ok' => false, 'error' => $m]); exit; };
    if (!csrf_valid($_POST['csrf_token'] ?? null)) $fail('The page expired. Reload it.', 403);
    if (!rate_limit('sched_dnd:' . (int) $user['id'], 240, 60)) $fail('Too many changes at once. Wait a moment.', 429);
    $eid = post_id('employee_id') ?? 0;
    $date = valid_date($_POST['date'] ?? '');
    $val = (string) ($_POST['value'] ?? '');
    if (!isset($empById[$eid]) || !$date) $fail('Unknown employee or date.');
    if (abs(strtotime($date) - time()) > 400 * 86400) $fail('The date is too far away.');
    if ($val !== 'rest' && $val !== 'clear') {
        if (!ctype_digit($val) || !db_value('SELECT 1 FROM shifts WHERE id = ? AND company_id = ?', [(int) $val, $cid])) $fail('Unknown shift.');
        $val = (int) $val;
    }
    if (!sched_set_day($cid, $eid, $date, $val, (int) $user['id'])) $fail('That day is locked by payroll.', 409);
    if ($date <= date('Y-m-d')) sched_recompute([$eid], $date, $date);
    audit($cid, (int) $user['id'], 'employee_schedules', $eid, 'drag_drop', ['date' => $date, 'value' => $val]);
    $s = att_schedule_map([$eid => $empById[$eid]], $date, $date)[$eid][$date] ?? null;
    echo json_encode(['ok' => true, 'html' => sched_cell_html($s)]);
    exit;
}

// ------------------------------------------------------------------ POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect($base . $tab); }
    $op = (string) ($_POST['op'] ?? '');

    // Copy the schedule of one week to the next weeks
    if ($op === 'copy_week') {
        $src = valid_date($_POST['week'] ?? '');
        $weeks = max(1, min(8, (int) ($_POST['weeks'] ?? 1)));
        $over = isset($_POST['overwrite']);
        $dept = post_id('dept');
        $ids = array_map(fn ($e) => (int) $e['id'], array_filter($employees, fn ($e) => !$dept || (int) $e['org_unit_id'] === $dept));
        if (!$src || !$ids) { flash('bad', 'Nothing to copy.'); redirect($base . 'roster'); }
        $mon = date('Y-m-d', strtotime('monday this week', strtotime($src)));
        $rows = db_rows('SELECT employee_id, work_date, shift_id, is_rest_day FROM employee_schedules WHERE company_id = ? AND work_date BETWEEN ? AND ? AND employee_id IN (' . db_in(count($ids)) . ')',
                        array_merge([$cid, $mon, date('Y-m-d', strtotime("$mon +6 day"))], $ids));
        if (!$rows) { flash('bad', 'The week has no assigned schedules to copy (company default days are not copied).'); redirect($base . 'roster&week=' . $mon); }
        $n = 0; $skipped = 0; $locked = 0;
        db()->begin_transaction();
        try {
            for ($k = 1; $k <= $weeks; $k++) {
                foreach ($rows as $r) {
                    $to = date('Y-m-d', strtotime($r['work_date'] . ' +' . (7 * $k) . ' day'));
                    if (!$over && db_value('SELECT 1 FROM employee_schedules WHERE employee_id = ? AND work_date = ?', [(int) $r['employee_id'], $to])) { $skipped++; continue; }
                    if (!sched_set_day($cid, (int) $r['employee_id'], $to, (int) $r['is_rest_day'] ? 'rest' : (int) $r['shift_id'], (int) $user['id'])) { $locked++; continue; }
                    $n++;
                }
            }
            db()->commit();
        } catch (Throwable $ex) { db()->rollback(); throw $ex; }
        $last = date('Y-m-d', strtotime("$mon +" . (7 * $weeks + 6) . ' day'));
        sched_recompute($ids, date('Y-m-d', strtotime("$mon +7 day")), min($last, date('Y-m-d')));
        audit($cid, (int) $user['id'], 'employee_schedules', 0, 'copied_week', ['from_week' => $mon, 'weeks' => $weeks, 'overwrite' => $over, 'days' => $n]);
        flash('ok', "Copied $n schedule day(s) to the next $weeks week(s)." . ($skipped ? " $skipped day(s) already scheduled were kept." : '') . ($locked ? " $locked payroll-locked day(s) were not changed." : ''));
        redirect($base . 'roster&week=' . date('Y-m-d', strtotime("$mon +7 day")) . ($dept ? '&dept=' . $dept : ''));
    }

    // Schedule templates
    if ($op === 'tpl_save' || $op === 'tpl_delete' || $op === 'tpl_apply') {
        $tid = post_id('template_id');
        $tpl = $tid ? db_row('SELECT * FROM schedule_templates WHERE id = ? AND company_id = ?', [$tid, $cid]) : null;
        if ($op === 'tpl_delete') {
            if ($tpl) { db_exec('DELETE FROM schedule_templates WHERE id = ?', [$tid]); audit($cid, (int) $user['id'], 'schedule_templates', $tid, 'deleted', []); flash('ok', 'Template deleted.'); }
            redirect($base . 'templates');
        }
        if ($op === 'tpl_save') {
            $name = post_str('name', 100);
            $pat = [];
            foreach (array_keys(SCHED_DAYS) as $d) {
                $v = (string) ($_POST['day'][$d] ?? '');
                if ($v === 'rest') $pat[$d] = 'rest';
                elseif (ctype_digit($v) && db_value('SELECT 1 FROM shifts WHERE id = ? AND company_id = ?', [(int) $v, $cid])) $pat[$d] = (int) $v;
                else $pat[$d] = null;
            }
            if ($name === '' || !array_filter($pat)) { flash('bad', 'Give the template a name and at least one day.'); redirect($base . 'templates'); }
            if ($tpl) db_exec('UPDATE schedule_templates SET name = ?, pattern = ? WHERE id = ?', [$name, json_encode($pat), $tid]);
            else {
                if (db_value('SELECT 1 FROM schedule_templates WHERE company_id = ? AND name = ?', [$cid, $name])) { flash('bad', 'A template with that name exists.'); redirect($base . 'templates'); }
                db_exec('INSERT INTO schedule_templates (company_id, name, pattern, created_by) VALUES (?, ?, ?, ?)', [$cid, $name, json_encode($pat), (int) $user['id']]);
                $tid = (int) db()->insert_id;
            }
            audit($cid, (int) $user['id'], 'schedule_templates', (int) $tid, 'saved', ['name' => $name]);
            flash('ok', "Template \"$name\" saved.");
            redirect($base . 'templates');
        }
        // apply
        $empSel = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['employees'] ?? [])), fn ($i) => isset($empById[$i]))));
        $from = valid_date($_POST['from'] ?? ''); $to = valid_date($_POST['to'] ?? '');
        if (!$tpl || !$empSel || !$from || !$to || $to < $from || (strtotime($to) - strtotime($from)) / 86400 > 366) { flash('bad', 'Choose the template, the employees and a date range of at most one year.'); redirect($base . 'templates'); }
        $pat = json_decode((string) $tpl['pattern'], true) ?: [];
        $n = 0; $locked = 0;
        db()->begin_transaction();
        try {
            foreach ($empSel as $eid) for ($d = $from; $d <= $to; $d = date('Y-m-d', strtotime("$d +1 day"))) {
                $v = $pat[weekday_key($d)] ?? null;
                if ($v === null) continue;
                if (!sched_set_day($cid, $eid, $d, $v === 'rest' ? 'rest' : (int) $v, (int) $user['id'])) { $locked++; continue; }
                $n++;
            }
            db()->commit();
        } catch (Throwable $ex) { db()->rollback(); throw $ex; }
        sched_recompute($empSel, $from, min($to, date('Y-m-d')));
        audit($cid, (int) $user['id'], 'employee_schedules', 0, 'template_applied', ['template' => $tpl['name'], 'employees' => $empSel, 'from' => $from, 'to' => $to, 'days' => $n]);
        flash('ok', "Template \"{$tpl['name']}\" applied: $n day(s)." . ($locked ? " $locked payroll-locked day(s) were not changed." : ''));
        redirect($base . 'roster&week=' . date('Y-m-d', strtotime('monday this week', strtotime($from))));
    }

    if ($op === 'shift_save') {
        $id = post_id('id');
        [$form, $err] = sched_read_shift();
        if (!$err) {
            $stmt = $db->prepare('SELECT id FROM shifts WHERE company_id = ? AND code = ? AND id <> ?');
            $chk = $id ?? 0;
            $stmt->bind_param('isi', $cid, $form['code'], $chk);
            $stmt->execute();
            if ($stmt->get_result()->fetch_row()) $err['code'] = 'Another shift already uses this code.';
            $stmt->close();
        }
        if ($id && !$db->query("SELECT 1 FROM shifts WHERE id = $id AND company_id = $cid")->fetch_row()) { flash('bad', 'Shift not found.'); redirect($base . 'shifts'); }
        if (!$err) {
            $sid = sched_save_shift($cid, $form, $id);
            audit($cid, (int) $user['id'], 'shifts', $sid, $id ? 'updated' : 'created', $form);
            $n = 0;
            if ($id) {
                // Days already worked on this shift are recomputed with the new times
                $rows = $db->query("SELECT DISTINCT employee_id, MIN(work_date) a, MAX(work_date) b FROM employee_schedules WHERE shift_id = $sid GROUP BY employee_id")->fetch_all(MYSQLI_ASSOC);
                foreach ($rows as $r) $n += sched_recompute([(int) $r['employee_id']], $r['a'], min($r['b'], date('Y-m-d')));
                if ($form['code'] === 'DEFAULT') $n += sched_recompute(array_keys($empById), date('Y-m-01', strtotime('-1 month')), date('Y-m-d'));
            }
            flash('ok', 'Shift ' . $form['code'] . ' saved.' . ($n ? " $n time record(s) recomputed." : ''));
            redirect($base . 'shifts');
        }
        $tab = 'shifts';
    }

    if ($op === 'shift_delete') {
        $id = post_id('id') ?? 0;
        $row = $db->query("SELECT * FROM shifts WHERE id = $id AND company_id = $cid")->fetch_assoc();
        if (!$row) { flash('bad', 'Shift not found.'); redirect($base . 'shifts'); }
        if ((int) $db->query("SELECT COUNT(*) FROM employee_schedules WHERE shift_id = $id")->fetch_row()[0] > 0) {
            flash('bad', 'Shift ' . $row['code'] . ' is used in employee schedules, so it cannot be deleted. Assign another shift for those dates first.');
            redirect($base . 'shifts');
        }
        $db->query("DELETE FROM shifts WHERE id = $id");
        audit($cid, (int) $user['id'], 'shifts', $id, 'deleted', ['code' => $row['code']]);
        flash('ok', 'Shift ' . $row['code'] . ' deleted.');
        redirect($base . 'shifts');
    }

    if ($op === 'assign' || $op === 'clear') {
        $form = [
            'employees' => array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['employees'] ?? [])), fn ($i) => isset($empById[$i])))),
            'mode' => ($_POST['mode'] ?? 'shift') === 'custom' ? 'custom' : 'shift',
            'shift_id' => post_id('shift_id'),
            'from' => valid_date($_POST['from'] ?? '') ?? '', 'to' => valid_date($_POST['to'] ?? '') ?? '',
            'days' => array_values(array_intersect(array_keys(SCHED_DAYS), (array) ($_POST['days'] ?? []))),
            'rest_others' => isset($_POST['rest_others']),
            'am_in' => valid_time($_POST['am_in'] ?? '') ?? '', 'am_out' => valid_time($_POST['am_out'] ?? '') ?? '',
            'pm_in' => valid_time($_POST['pm_in'] ?? '') ?? '', 'pm_out' => valid_time($_POST['pm_out'] ?? '') ?? '',
            'grace' => (int) ($_POST['grace'] ?? 0),
        ];
        if (!$form['employees']) $err['employees'] = 'Select at least one employee.';
        if (!$form['from']) $err['from'] = 'Enter the first date.';
        if (!$form['to']) $err['to'] = 'Enter the last date.';
        if ($form['from'] && $form['to']) {
            if ($form['to'] < $form['from']) $err['to'] = 'The last date is before the first date.';
            elseif ((strtotime($form['to']) - strtotime($form['from'])) / 86400 > 366) $err['to'] = 'At most one year at a time.';
        }
        if ($op === 'assign') {
            if (!$form['days']) $err['days'] = 'Select the working days.';
            if ($form['mode'] === 'shift') {
                if (!$form['shift_id'] || !$db->query("SELECT 1 FROM shifts WHERE id = {$form['shift_id']} AND company_id = $cid")->fetch_row()) $err['shift_id'] = 'Select a shift.';
            } else {
                [, $tErr] = sched_check_times([$form['am_in'], $form['am_out'], $form['pm_in'], $form['pm_out']]);
                if ($tErr) $err['times'] = $tErr;
                if ($form['grace'] < 0 || $form['grace'] > 60) $err['grace'] = 'Between 0 and 60 minutes.';
            }
        }
        if (!$err) {
            $db->begin_transaction();
            try {
                $shiftId = $form['shift_id'];
                if ($op === 'assign' && $form['mode'] === 'custom') {
                    // Flexible: the employee's own four times, kept as a flexible shift (reused when the same times exist)
                    $t = [$form['am_in'], $form['am_out'], $form['pm_in'], $form['pm_out']];
                    $stmt = $db->prepare('SELECT id FROM shifts WHERE company_id = ? AND is_flexible = 1 AND start_time = ? AND break_start = ? AND break_end = ? AND end_time = ? AND grace_period_min = ? LIMIT 1');
                    $stmt->bind_param('issssi', $cid, $t[0], $t[1], $t[2], $t[3], $form['grace']);
                    $stmt->execute();
                    $found = $stmt->get_result()->fetch_row();
                    $stmt->close();
                    if ($found) {
                        $shiftId = (int) $found[0];
                    } else {
                        $n = (int) $db->query("SELECT COUNT(*) FROM shifts WHERE company_id = $cid AND code LIKE 'FLX-%'")->fetch_row()[0] + 1;
                        do { $code = sprintf('FLX-%03d', $n++); } while (db_value('SELECT 1 FROM shifts WHERE company_id = ? AND code = ?', [$cid, $code]));
                        $name = 'Flexible ' . date('g:i', strtotime("2000-01-01 {$t[0]}")) . '–' . date('g:i', strtotime("2000-01-01 {$t[3]}"));
                        if (count($form['employees']) === 1) { $e1 = $empById[$form['employees'][0]]; $name .= ' (' . $e1['first_name'] . ' ' . $e1['last_name'] . ')'; }
                        $shiftId = sched_save_shift($cid, ['code' => $code, 'name' => limit_text($name, 100), 'is_flexible' => 1, 'am_in' => $t[0], 'am_out' => $t[1],
                                                           'pm_in' => $t[2], 'pm_out' => $t[3], 'grace' => $form['grace'], 'ot_min' => 30], null);
                        audit($cid, (int) $user['id'], 'shifts', $shiftId, 'created', ['code' => $code, 'flexible' => true]);
                    }
                }
                $ids = implode(',', $form['employees']);
                $uid = (int) $user['id'];
                $count = 0;
                if ($op === 'clear') {
                    $stmt = $db->prepare("UPDATE daily_time_records SET schedule_id = NULL WHERE employee_id IN ($ids) AND work_date BETWEEN ? AND ?");
                    $stmt->bind_param('ss', $form['from'], $form['to']);
                    $stmt->execute();
                    $stmt->close();
                    $stmt = $db->prepare("DELETE FROM employee_schedules WHERE employee_id IN ($ids) AND work_date BETWEEN ? AND ?");
                    $stmt->bind_param('ss', $form['from'], $form['to']);
                    $stmt->execute();
                    $count = $stmt->affected_rows;
                    $stmt->close();
                } else {
                    $stmt = $db->prepare('INSERT INTO employee_schedules (company_id, employee_id, work_date, shift_id, is_rest_day, created_by) VALUES (?, ?, ?, ?, ?, ?)
                                          ON DUPLICATE KEY UPDATE shift_id = VALUES(shift_id), is_rest_day = VALUES(is_rest_day), created_by = VALUES(created_by)');
                    foreach ($form['employees'] as $eid) {
                        for ($d = $form['from']; $d <= $form['to']; $d = date('Y-m-d', strtotime("$d +1 day"))) {
                            $work = in_array(weekday_key($d), $form['days'], true);
                            if (!$work && !$form['rest_others']) continue;
                            $sid = $work ? $shiftId : null;
                            $rest = $work ? 0 : 1;
                            $stmt->bind_param('iisiii', $cid, $eid, $d, $sid, $rest, $uid);
                            $stmt->execute();
                            $count++;
                        }
                    }
                    $stmt->close();
                }
                $db->commit();
            } catch (Throwable $ex) {
                $db->rollback();
                flash('bad', 'Not saved: ' . (DEBUG ? $ex->getMessage() : 'database error.'));
                redirect($base . 'assign');
            }
            $re = sched_recompute($form['employees'], $form['from'], min($form['to'], date('Y-m-d')));
            audit($cid, (int) $user['id'], 'employee_schedules', 0, $op === 'clear' ? 'cleared' : 'assigned',
                  ['employees' => $form['employees'], 'from' => $form['from'], 'to' => $form['to'], 'shift_id' => $shiftId ?? null, 'days' => $form['days']]);
            $who = count($form['employees']) === 1 ? $empById[$form['employees'][0]]['first_name'] . ' ' . $empById[$form['employees'][0]]['last_name'] : count($form['employees']) . ' employees';
            flash('ok', ($op === 'clear' ? "Removed $count schedule day(s) of $who." : "Schedule saved for $who: $count day(s).") . ($re ? " $re time record(s) recomputed." : ''));
            redirect('schedules.php?company=' . $cid . '&tab=roster&week=' . date('Y-m-d', strtotime('monday this week', strtotime($form['from']))));
        }
        $tab = 'assign';
    }
}

$shifts = sched_shifts($cid);
$hasDefault = (bool) array_filter($shifts, fn ($s) => $s['code'] === 'DEFAULT');
$title = 'Schedules';
layout_start($title, 'schedules');
?>
<section class="page-head"><div>
  <h1>Work schedules</h1>
  <p class="muted">The schedule decides late and undertime. Each day has four times: AM in, AM out, PM in and PM out.</p></div>
  <?php if (count($companies) > 1): ?><form method="get" action="schedules.php" class="filters"><input type="hidden" name="tab" value="<?= e($tab) ?>">
    <select class="input" name="company" aria-label="Company" onchange="this.form.submit()"><?= ui_options($companies, $cid) ?></select></form><?php endif; ?>
</section>
<?= ui_subnav(['roster' => ['Roster', $base . 'roster'], 'assign' => ['Assign schedule', $base . 'assign'], 'shifts' => ['Shifts', $base . 'shifts', count($shifts)], 'templates' => ['Schedule templates', $base . 'templates']], $tab) ?>

<?php if ($tab === 'roster'):
    $week = valid_date($_GET['week'] ?? '') ?? date('Y-m-d');
    $mon = date('Y-m-d', strtotime('monday this week', strtotime($week)));
    $sun = date('Y-m-d', strtotime("$mon +6 day"));
    $dept = get_id('dept');
    $list = array_values(array_filter($employees, fn ($e) => !$dept || (int) $e['org_unit_id'] === $dept));
    $map = att_schedule_map(array_column($list, null, 'id'), $mon, $sun);
    $none = 0;
    foreach ($list as $e) foreach ($map[(int) $e['id']] ?? [] as $s) if ($s === null) { $none++; break; }
    $wk = fn ($d) => 'schedules.php?company=' . $cid . '&tab=roster&week=' . $d . ($dept ? '&dept=' . $dept : '');
?>
<section class="panel">
  <div class="panel__head roster-head">
    <div class="roster-nav">
      <a class="btn btn--ghost btn--sm" href="<?= e($wk(date('Y-m-d', strtotime("$mon -7 day")))) ?>" aria-label="Previous week" data-no-icon><?= icon('arrow-left') ?></a>
      <h2><?= e(fmt_date($mon, 'M j')) ?> – <?= e(fmt_date($sun, 'M j, Y')) ?></h2>
      <a class="btn btn--ghost btn--sm" href="<?= e($wk(date('Y-m-d', strtotime("$mon +7 day")))) ?>" aria-label="Next week" data-no-icon><?= icon('arrow-right') ?></a>
      <a class="btn btn--ghost btn--sm" href="<?= e($wk(date('Y-m-d'))) ?>">This week</a>
    </div>
    <form method="get" action="schedules.php" class="filters"><input type="hidden" name="company" value="<?= $cid ?>"><input type="hidden" name="tab" value="roster"><input type="hidden" name="week" value="<?= e($mon) ?>">
      <select class="input" name="dept" aria-label="Department" onchange="this.form.submit()"><?= ui_options($depts, $dept ?? '', 'All departments') ?></select></form>
  </div>
  <?php if (!$hasDefault): ?><p class="note note--info"><?= icon('info') ?>Tip: a shift with code <strong>DEFAULT</strong> covers every employee without an assigned schedule. <a href="<?= e($base . 'shifts') ?>">Create it</a>.</p><?php endif; ?>
  <?php if ($none): ?><p class="note note--warn"><?= icon('alert-triangle') ?><?= $none ?> employee(s) have days without a schedule this week — late and undertime are not computed on those days. <a href="<?= e($base . 'assign') ?>">Assign a schedule</a>.</p><?php endif; ?>
  <?php if (!$list): ?><p class="empty">No active employees<?= $dept ? ' in this department' : '' ?>.</p><?php else: ?>
  <div class="roster-palette" aria-label="Drag a shift onto a day">
    <span class="muted small">Drag onto a day:</span>
    <?php foreach ($shifts as $sh): ?><span class="roster__shift roster-chip<?= (int) $sh['is_flexible'] ? ' is-flex' : '' ?>" draggable="true" data-value="<?= (int) $sh['id'] ?>" title="<?= e($sh['name']) ?>"><strong><?= e($sh['code']) ?></strong><small><?= e(date('g:i', strtotime((string) $sh['start_time']))) ?>–<?= e(date('g:i', strtotime((string) $sh['end_time']))) ?></small></span><?php endforeach; ?>
    <span class="roster__rest roster-chip" draggable="true" data-value="rest">Rest</span>
    <span class="roster__none roster-chip" draggable="true" data-value="clear" title="Remove the assigned schedule">Clear</span>
    <span class="muted small">· drag a day onto another to copy it</span>
  </div>
  <div class="table-wrap"><table class="data roster" id="roster" data-csrf="<?= e(csrf_token()) ?>" data-company="<?= $cid ?>">
    <thead><tr><th scope="col">Employee</th>
      <?php for ($d = $mon; $d <= $sun; $d = date('Y-m-d', strtotime("$d +1 day"))): ?>
        <th scope="col" class="<?= $d === date('Y-m-d') ? 'is-today' : '' ?>"><?= e(date('D', strtotime($d))) ?><span class="emp-no"><?= e(date('M j', strtotime($d))) ?></span></th>
      <?php endfor; ?></tr></thead>
    <tbody>
    <?php foreach ($list as $e): $eid = (int) $e['id']; ?>
      <tr><td><span class="emp-name"><?= e($e['last_name'] . ', ' . $e['first_name']) ?></span><span class="emp-no"><?= e($e['employee_no'] . ($e['dept'] ? ' · ' . $e['dept'] : '')) ?></span></td>
      <?php for ($d = $mon; $d <= $sun; $d = date('Y-m-d', strtotime("$d +1 day"))): $s = $map[$eid][$d] ?? null; ?>
        <td class="roster__cell<?= $d === date('Y-m-d') ? ' is-today' : '' ?>" data-emp="<?= $eid ?>" data-date="<?= e($d) ?>" data-value="<?= $s ? ($s['rest'] ? 'rest' : ($s['source'] === 'default' ? '' : (int) ($s['shift_id'] ?? 0))) : '' ?>" draggable="true">
          <?= sched_cell_html($s) ?>
        </td>
      <?php endfor; ?></tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <p class="legend"><span class="roster__shift"><strong>CODE</strong></span> assigned shift <span class="roster__shift is-flex"><strong>FLX</strong></span> flexible
    <span class="roster__shift is-default"><strong>DEFAULT</strong></span> company default <span class="roster__rest">Rest</span> rest day <span class="roster__none">—</span> no schedule</p>
  <form method="post" action="schedules.php" class="filters roster-copy js-confirm" data-confirm="Copy this week's schedules to the following weeks?">
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="copy_week"><input type="hidden" name="company_id" value="<?= $cid ?>">
    <input type="hidden" name="tab" value="roster"><input type="hidden" name="week" value="<?= e($mon) ?>"><?php if ($dept): ?><input type="hidden" name="dept" value="<?= (int) $dept ?>"><?php endif; ?>
    <span class="small">Copy this week<?= $dept ? ' (this department)' : '' ?> to the next</span>
    <select class="input input--sm" name="weeks" aria-label="Weeks"><?= ui_options([1 => '1 week', 2 => '2 weeks', 3 => '3 weeks', 4 => '4 weeks', 8 => '8 weeks'], 1) ?></select>
    <label class="check small"><input type="checkbox" name="overwrite" value="1"> overwrite days already scheduled</label>
    <button class="btn btn--ghost btn--sm" type="submit" data-no-icon><?= icon('copy') ?>Copy previous schedule forward</button></form>
  <script src="assets/schedule_dnd.js?v=<?= (int) @filemtime(__DIR__ . '/assets/schedule_dnd.js') ?>" defer></script>
  <?php endif; ?>
</section>

<?php elseif ($tab === 'assign'):
    $v = $form ?? ['employees' => [], 'mode' => 'shift', 'shift_id' => null, 'from' => date('Y-m-d', strtotime('monday this week')),
                   'to' => date('Y-m-t'), 'days' => array_values(array_diff(array_keys(SCHED_DAYS), hr_policy($cid)['rest_day_keys'])), 'rest_others' => true,
                   'am_in' => '07:30', 'am_out' => '11:30', 'pm_in' => '12:30', 'pm_out' => '16:30', 'grace' => 0];
    $shiftOpts = [];
    foreach ($shifts as $s) $shiftOpts[(int) $s['id']] = $s['code'] . ' · ' . $s['name'] . ' · ' . sched_t($s['times'][0]) . '–' . sched_t($s['times'][1]) . ', ' . sched_t($s['times'][2]) . '–' . sched_t($s['times'][3]) . ($s['is_flexible'] ? ' (flexible)' : '');
    $pre = get_id('employee');
    if ($pre && !$form) $v['employees'] = [$pre];
?>
<form method="post" action="schedules.php" class="emp-form" novalidate id="assignForm">
  <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="company_id" value="<?= $cid ?>"><input type="hidden" name="tab" value="assign">
  <div class="grid gap-5 xl:grid-cols-5">
    <fieldset class="panel form-section xl:col-span-2"><legend>1 · Employees</legend>
      <div class="pick-tools">
        <input class="input" type="search" id="pickSearch" placeholder="Search name or ID" aria-label="Search employees">
        <select class="input" id="pickDept" aria-label="Department"><?= ui_options($depts, '', 'All departments') ?></select>
      </div>
      <div class="pick-actions"><button type="button" class="btn btn--ghost btn--sm" id="pickAll" data-no-icon>Select shown</button>
        <button type="button" class="btn btn--ghost btn--sm" id="pickNone" data-no-icon>Clear</button><span class="muted small" id="pickCount" aria-live="polite"></span></div>
      <div class="pick-list<?= isset($err['employees']) ? ' has-error' : '' ?>" role="group" aria-label="Employees">
        <?php foreach ($employees as $e): ?>
          <label class="pick" data-dept="<?= (int) $e['org_unit_id'] ?>" data-text="<?= e(strtolower($e['first_name'] . ' ' . $e['last_name'] . ' ' . $e['employee_no'])) ?>">
            <input type="checkbox" name="employees[]" value="<?= (int) $e['id'] ?>"<?= in_array((int) $e['id'], $v['employees'], true) ? ' checked' : '' ?>>
            <span><strong><?= e($e['last_name'] . ', ' . $e['first_name']) ?></strong><small><?= e($e['employee_no'] . ($e['dept'] ? ' · ' . $e['dept'] : '') . ($e['position'] ? ' · ' . $e['position'] : '')) ?></small></span></label>
        <?php endforeach; ?>
        <?php if (!$employees): ?><p class="empty">No active employees.</p><?php endif; ?>
      </div><?= ui_err($err, 'employees') ?>
    </fieldset>

    <div class="grid gap-5 content-start xl:col-span-3">
      <fieldset class="panel form-section"><legend>2 · Schedule type</legend>
        <div class="seg-choice">
          <label class="choice-card"><input type="radio" name="mode" value="shift"<?= $v['mode'] === 'shift' ? ' checked' : '' ?>>
            <span><strong>Shifting schedule</strong><small>A shift from the list — the same times for everyone on it.</small></span></label>
          <label class="choice-card"><input type="radio" name="mode" value="custom"<?= $v['mode'] === 'custom' ? ' checked' : '' ?>>
            <span><strong>Flexible schedule</strong><small>The employee's own four times, e.g. 7:30–11:30 and 12:30–4:30.</small></span></label>
        </div>
        <div data-mode="shift"<?= $v['mode'] === 'shift' ? '' : ' hidden' ?>>
          <label class="field"><span class="field__label">Shift</span><select class="input" name="shift_id"<?= ui_aria($err, 'shift_id') ?>><?= ui_options($shiftOpts, $v['shift_id'] ?? '', $shifts ? 'Select a shift' : 'No shifts yet') ?></select>
            <span class="field__hint"><a href="<?= e($base . 'shifts') ?>">Create or edit shifts</a></span><?= ui_err($err, 'shift_id') ?></label>
        </div>
        <div data-mode="custom"<?= $v['mode'] === 'custom' ? '' : ' hidden' ?>>
          <div class="form-grid form-grid--4 times-grid">
            <?php foreach (['am_in' => 'AM in', 'am_out' => 'AM out', 'pm_in' => 'PM in', 'pm_out' => 'PM out'] as $k => $l): ?>
              <label class="field"><span class="field__label"><?= e($l) ?></span><input class="input" type="time" name="<?= $k ?>" value="<?= e(substr((string) $v[$k], 0, 5)) ?>"></label>
            <?php endforeach; ?>
            <label class="field"><span class="field__label">Grace (minutes)</span><input class="input" type="number" min="0" max="60" name="grace" value="<?= (int) $v['grace'] ?>"<?= ui_aria($err, 'grace') ?>><?= ui_err($err, 'grace') ?></label>
          </div>
          <?= ui_err($err, 'times') ?>
          <p class="field__hint">Arriving after AM in or PM in (plus grace) is late; leaving before AM out or PM out is undertime.</p>
        </div>
      </fieldset>

      <fieldset class="panel form-section"><legend>3 · Dates and working days</legend>
        <div class="form-grid">
          <label class="field"><span class="field__label">From</span><input class="input" type="date" name="from" value="<?= e($v['from']) ?>"<?= ui_aria($err, 'from') ?>><?= ui_err($err, 'from') ?></label>
          <label class="field"><span class="field__label">To</span><input class="input" type="date" name="to" value="<?= e($v['to']) ?>"<?= ui_aria($err, 'to') ?>><?= ui_err($err, 'to') ?></label>
        </div>
        <div class="day-pills" role="group" aria-label="Working days">
          <?php foreach (SCHED_DAYS as $k => $l): ?><label class="day-pill"><input type="checkbox" name="days[]" value="<?= $k ?>"<?= in_array($k, $v['days'], true) ? ' checked' : '' ?>><span><?= e($l) ?></span></label><?php endforeach; ?>
        </div><?= ui_err($err, 'days') ?>
        <label class="check mt-3"><input type="checkbox" name="rest_others" value="1"<?= $v['rest_others'] ? ' checked' : '' ?>> Mark the other days as rest days</label>
        <p class="field__hint">Existing schedules on these dates are replaced. Time records already saved are recomputed (approved and locked days are not changed).</p>
      </fieldset>
      <div class="form-actions">
        <button class="btn btn--ghost js-confirm" type="submit" name="op" value="clear" data-confirm="Remove the schedules of the selected employees between these dates?" data-no-icon><?= icon('trash') ?>Remove schedules in range</button>
        <button class="btn btn--primary" type="submit" name="op" value="assign" data-no-icon><?= icon('calendar-check') ?>Save schedule</button>
      </div>
    </div>
  </div>
</form>
<script>
(() => {
  const f = document.getElementById("assignForm");
  const search = document.getElementById("pickSearch"), dept = document.getElementById("pickDept"), count = document.getElementById("pickCount");
  const picks = [...f.querySelectorAll(".pick")];
  const shown = () => picks.filter((p) => !p.hidden);
  const upd = () => { count.textContent = f.querySelectorAll('.pick input:checked').length + " selected"; };
  const filter = () => {
    const q = search.value.trim().toLowerCase(), d = dept.value;
    picks.forEach((p) => { p.hidden = (q && !p.dataset.text.includes(q)) || (d && p.dataset.dept !== d); });
  };
  search.addEventListener("input", filter); dept.addEventListener("change", filter);
  document.getElementById("pickAll").addEventListener("click", () => { shown().forEach((p) => { p.querySelector("input").checked = true; }); upd(); });
  document.getElementById("pickNone").addEventListener("click", () => { picks.forEach((p) => { p.querySelector("input").checked = false; }); upd(); });
  f.addEventListener("change", upd); upd();
  const modes = f.querySelectorAll('input[name="mode"]');
  const show = () => { const m = f.querySelector('input[name="mode"]:checked').value; f.querySelectorAll("[data-mode]").forEach((el) => { el.hidden = el.dataset.mode !== m; }); };
  modes.forEach((r) => r.addEventListener("change", show));
  f.addEventListener("submit", (e) => {
    const b = e.submitter;
    if (b && b.classList.contains("js-confirm") && !confirm(b.dataset.confirm)) e.preventDefault();
  });
})();
</script>

<?php elseif ($tab === 'templates'):
    $tpls = db_rows('SELECT t.*, u.name AS by_name FROM schedule_templates t LEFT JOIN users u ON u.id = t.created_by WHERE t.company_id = ? ORDER BY t.name', [$cid]);
    $shiftOpts = []; foreach ($shifts as $sh) $shiftOpts[(int) $sh['id']] = $sh['code'] . ' · ' . date('g:i', strtotime((string) $sh['start_time'])) . '–' . date('g:i A', strtotime((string) $sh['end_time']));
    $edit = ($te = get_id('edit')) ? db_row('SELECT * FROM schedule_templates WHERE id = ? AND company_id = ?', [$te, $cid]) : null;
    $ep = $edit ? (json_decode((string) $edit['pattern'], true) ?: []) : ['mon' => '', 'tue' => '', 'wed' => '', 'thu' => '', 'fri' => '', 'sat' => '', 'sun' => 'rest'];
    $label = function ($v) use ($shiftOpts) { return $v === 'rest' ? 'Rest' : ($v ? explode(' · ', $shiftOpts[(int) $v] ?? '?')[0] : '—'); };
?>
<div class="grid gap-5 xl:grid-cols-5">
  <section class="panel xl:col-span-3"><h2>Schedule templates</h2><p class="muted small">A weekly pattern — a shift or rest day for each weekday — that you apply to many employees at once.</p>
    <?php if (!$tpls): ?><p class="empty">No templates yet.</p><?php else: ?><div class="table-wrap"><table class="data"><thead><tr><th scope="col">Template</th><?php foreach (SCHED_DAYS as $d => $l): ?><th scope="col"><?= e($l) ?></th><?php endforeach; ?><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead><tbody>
      <?php foreach ($tpls as $t): $pt = json_decode((string) $t['pattern'], true) ?: []; ?><tr><td class="emp-name"><?= e($t['name']) ?></td>
        <?php foreach (array_keys(SCHED_DAYS) as $d): ?><td class="small"><?= e($label($pt[$d] ?? null)) ?></td><?php endforeach; ?>
        <td class="actions"><a class="btn btn--ghost btn--sm" href="<?= e($base . 'templates&edit=' . (int) $t['id']) ?>">Edit</a><?= ui_post_button('schedules.php', ['op' => 'tpl_delete', 'template_id' => (int) $t['id'], 'company_id' => $cid, 'tab' => 'templates'], 'Delete', 'btn btn--ghost btn--sm', 'Delete this template?') ?></td></tr>
      <?php endforeach; ?></tbody></table></div><?php endif; ?>
    <?php if ($tpls): ?>
      <form method="post" action="schedules.php" class="emp-form mt-5"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="tpl_apply"><input type="hidden" name="company_id" value="<?= $cid ?>"><input type="hidden" name="tab" value="templates">
        <h3>Apply a template</h3>
        <div class="form-grid form-grid--3"><label class="field"><span class="field__label">Template</span><select class="input" name="template_id" required><?= ui_options(array_column($tpls, 'name', 'id'), '', 'Select') ?></select></label>
          <label class="field"><span class="field__label">From</span><input class="input" type="date" name="from" required value="<?= e(date('Y-m-d', strtotime('monday next week'))) ?>"></label>
          <label class="field"><span class="field__label">To</span><input class="input" type="date" name="to" required value="<?= e(date('Y-m-d', strtotime('monday next week +27 day'))) ?>"></label></div>
        <fieldset class="field"><legend class="field__label">Employees</legend><div class="checks-row sched-emps"><?php foreach ($employees as $e): ?><label class="check"><input type="checkbox" name="employees[]" value="<?= (int) $e['id'] ?>"> <?= e($e['last_name'] . ', ' . $e['first_name']) ?> <span class="muted small"><?= e((string) $e['dept']) ?></span></label><?php endforeach; ?></div></fieldset>
        <p class="muted small">Days the template leaves blank are not changed. Payroll-locked days are never changed.</p>
        <button class="btn btn--primary btn--sm" type="submit">Apply template</button></form>
    <?php endif; ?>
  </section>
  <form method="post" action="schedules.php" class="emp-form panel xl:col-span-2"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="tpl_save"><input type="hidden" name="company_id" value="<?= $cid ?>"><input type="hidden" name="tab" value="templates">
    <?php if ($edit): ?><input type="hidden" name="template_id" value="<?= (int) $edit['id'] ?>"><?php endif; ?>
    <h2><?= $edit ? 'Edit template' : 'New template' ?></h2>
    <label class="field"><span class="field__label">Name</span><input class="input" name="name" maxlength="100" required value="<?= e((string) ($edit['name'] ?? '')) ?>" placeholder="e.g. Kitchen A — Mon to Sat 7:30"></label>
    <?php foreach (SCHED_DAYS as $d => $l): ?><label class="field sched-tpl-day"><span class="field__label"><?= e($l) ?></span><select class="input" name="day[<?= $d ?>]"><?= ui_options(['' => '— leave unchanged', 'rest' => 'Rest day'] + $shiftOpts, (string) ($ep[$d] ?? '')) ?></select></label><?php endforeach; ?>
    <div class="form-actions"><?php if ($edit): ?><a class="btn btn--ghost" href="<?= e($base . 'templates') ?>">Cancel</a><?php endif; ?><button class="btn btn--primary" type="submit">Save template</button></div></form>
</div>


<?php else:
    $editId = get_id('edit');
    $row = null;
    if ($editId) foreach ($shifts as $s) if ((int) $s['id'] === $editId) $row = $s;
    $v = $form ?? ($row ? ['code' => $row['code'], 'name' => $row['name'], 'is_flexible' => (int) $row['is_flexible'], 'am_in' => substr($row['times'][0], 0, 5),
                           'am_out' => substr($row['times'][1], 0, 5), 'pm_in' => substr($row['times'][2], 0, 5), 'pm_out' => substr($row['times'][3], 0, 5),
                           'grace' => (int) $row['grace_period_min'], 'ot_min' => (int) $row['ot_min_minutes']]
                       : ['code' => $hasDefault ? '' : 'DEFAULT', 'name' => $hasDefault ? '' : 'Regular 8–5', 'is_flexible' => 0, 'am_in' => '08:00', 'am_out' => '12:00',
                          'pm_in' => '13:00', 'pm_out' => '17:00', 'grace' => 0, 'ot_min' => 30]);
    $editing = $row || ($form && post_id('id'));
?>
<div class="grid gap-5 xl:grid-cols-5">
  <form method="post" action="schedules.php" class="emp-form xl:col-span-2" novalidate>
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="shift_save"><input type="hidden" name="tab" value="shifts">
    <input type="hidden" name="company_id" value="<?= $cid ?>"><?php if ($editing): ?><input type="hidden" name="id" value="<?= (int) ($row['id'] ?? post_id('id')) ?>"><?php endif; ?>
    <fieldset class="panel form-section"><legend><?= $editing ? 'Edit shift' : 'New shift' ?></legend>
      <div class="form-grid">
        <label class="field"><span class="field__label">Code</span><input class="input mono" name="code" maxlength="20" value="<?= e((string) $v['code']) ?>"<?= ui_aria($err, 'code') ?>>
          <span class="field__hint">DEFAULT = everyone without an assigned schedule</span><?= ui_err($err, 'code') ?></label>
        <label class="field"><span class="field__label">Name</span><input class="input" name="name" maxlength="100" value="<?= e((string) $v['name']) ?>"<?= ui_aria($err, 'name') ?>><?= ui_err($err, 'name') ?></label>
      </div>
      <div class="form-grid form-grid--4 times-grid">
        <?php foreach (['am_in' => 'AM in', 'am_out' => 'AM out', 'pm_in' => 'PM in', 'pm_out' => 'PM out'] as $k => $l): ?>
          <label class="field"><span class="field__label"><?= e($l) ?></span><input class="input" type="time" name="<?= $k ?>" value="<?= e((string) $v[$k]) ?>"></label>
        <?php endforeach; ?>
      </div><?= ui_err($err, 'times') ?>
      <div class="form-grid">
        <label class="field"><span class="field__label">Grace period (minutes)</span><input class="input" type="number" min="0" max="60" name="grace" value="<?= (int) $v['grace'] ?>"<?= ui_aria($err, 'grace') ?>>
          <span class="field__hint">Applies to AM in and PM in. Later than this = late in full.</span><?= ui_err($err, 'grace') ?></label>
        <label class="field"><span class="field__label">Minimum overtime (minutes)</span><input class="input" type="number" min="0" max="240" name="ot_min" value="<?= (int) $v['ot_min'] ?>"<?= ui_aria($err, 'ot_min') ?>><?= ui_err($err, 'ot_min') ?></label>
      </div>
      <div class="seg-choice">
        <label class="choice-card"><input type="radio" name="is_flexible" value="0"<?= !(int) $v['is_flexible'] ? ' checked' : '' ?>><span><strong>Shifting</strong><small>Standard shift for a group</small></span></label>
        <label class="choice-card"><input type="radio" name="is_flexible" value="1"<?= (int) $v['is_flexible'] ? ' checked' : '' ?>><span><strong>Flexible</strong><small>Individual times</small></span></label>
      </div>
    </fieldset>
    <div class="form-actions"><?php if ($editing): ?><a class="btn btn--ghost" href="<?= e($base . 'shifts') ?>">Cancel</a><?php endif; ?>
      <button class="btn btn--primary" type="submit">Save shift</button></div>
  </form>

  <section class="panel xl:col-span-3"><div class="panel__head"><h2>Shifts</h2><span class="muted small"><?= count($shifts) ?> shift(s)</span></div>
    <?php if (!$shifts): ?><p class="empty">No shifts yet. Start with the <strong>DEFAULT</strong> shift on the left.</p><?php else: ?>
    <div class="table-wrap"><table class="data">
      <thead><tr><th scope="col">Shift</th><th scope="col">Morning</th><th scope="col">Afternoon</th><th scope="col" class="num">Hours</th><th scope="col" class="num">Grace</th><th scope="col" class="num">People</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead>
      <tbody>
      <?php foreach ($shifts as $s): ?>
        <tr><td><span class="emp-name"><span class="mono"><?= e($s['code']) ?></span> <?= $s['is_flexible'] ? '<span class="chip chip--ready chip--xs">Flexible</span>' : '' ?><?= $s['code'] === 'DEFAULT' ? '<span class="chip chip--processing chip--xs">Default</span>' : '' ?></span><span class="emp-no"><?= e($s['name']) ?></span></td>
          <td class="nowrap"><?= e(sched_t($s['times'][0])) ?> – <?= e(sched_t($s['times'][1])) ?></td>
          <td class="nowrap"><?= e(sched_t($s['times'][2])) ?> – <?= e(sched_t($s['times'][3])) ?></td>
          <td class="num"><?= e(rtrim(rtrim(number_format((float) $s['required_hours'], 2), '0'), '.')) ?>h</td>
          <td class="num"><?= (int) $s['grace_period_min'] ?>m</td>
          <td class="num"><?= $s['code'] === 'DEFAULT' ? '<span class="muted">all others</span>' : (int) $s['people'] ?></td>
          <td class="actions"><a class="btn btn--ghost btn--sm" href="<?= e($base . 'shifts&edit=' . (int) $s['id']) ?>">Edit</a>
            <?php if (!(int) $s['uses']): ?><?= ui_post_button('schedules.php', ['op' => 'shift_delete', 'id' => (int) $s['id'], 'company_id' => $cid, 'tab' => 'shifts'], 'Delete', 'btn btn--ghost btn--sm', 'Delete shift ' . $s['code'] . '?') ?><?php endif; ?></td></tr>
      <?php endforeach; ?>
      </tbody></table></div><?php endif; ?>
  </section>
</div>
<?php endif;
layout_end();
