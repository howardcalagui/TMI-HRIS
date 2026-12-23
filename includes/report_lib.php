<?php
/**
 * HR Reports — one engine for every report (hr_reports.php).
 *
 * Each report in hr_report_registry() declares: category, title, description, the permissions that may run it (any of),
 * the filters it uses, and a builder. A builder receives the cleaned filters and returns
 *   ['cols' => [key => [label, type]], 'rows' => [[key => value]], 'totals' => [key => value] | null, 'note' => ?string]
 * Types: text, date, datetime, num, dec, money, pct, chip (value ['text', 'tone']), link (value ['text', 'href']).
 *
 * Security: every query is parameterized (db_rows); every query is limited to the user's companies (company_filter);
 * each report checks its own permission; sensitive data stays masked (government numbers, medical findings never shown);
 * every view and export is written to audit_logs; CSV cells cannot start a spreadsheet formula (csv_safe).
 */

require_once __DIR__ . '/hrx_lib.php';
require_once __DIR__ . '/attendance_lib.php';
require_once __DIR__ . '/leave_lib.php';
require_once __DIR__ . '/org_lib.php';

require_once __DIR__ . '/report_registry.php';

// ------------------------------------------------------------------ shared helpers

function rp_name(array $r): string { return $r['last_name'] . ', ' . $r['first_name']; }
function rp_emp_link(array $r): array { return ['text' => rp_name($r), 'href' => 'register_employee.php?action=view&id=' . (int) ($r['employee_id'] ?? $r['id'])]; }
function rp_chip(string $text, string $tone): array { return ['text' => $text, 'tone' => $tone]; }
function rp_hours(int $min): float { return round($min / 60, 2); }

/** WHERE fragment + params for the department / employment type filters on an employees alias. */
function rp_emp_where(array $f, string $a = 'e'): array
{
    $w = ["$a.deleted_at IS NULL", company_filter("$a.company_id")];
    $p = [];
    if (!empty($f['dept'])) { $w[] = "$a.org_unit_id = ?"; $p[] = (int) $f['dept']; }
    if (!empty($f['etype'])) { $w[] = "$a.employment_type = ?"; $p[] = $f['etype']; }
    return [implode(' AND ', $w), $p];
}

function rp_type_names(): array
{
    $n = [];
    foreach (allowed_company_ids() as $cid) $n += employment_type_names($cid);
    return $n;
}

/** Employees for att_days, filtered by department. */
function rp_att_employees(array $f): array
{
    $emps = att_employees(null);
    if (!empty($f['dept'])) $emps = array_values(array_filter($emps, fn ($e) => (int) $e['org_unit_id'] === (int) $f['dept']));
    return $emps;
}

function rp_dept_names(): array
{
    $n = [];
    foreach (db_rows('SELECT id, name FROM org_units WHERE ' . company_filter('company_id')) as $r) $n[(int) $r['id']] = $r['name'];
    return $n;
}

const RP_EMP_COLS = ['no' => ['Employee ID', 'text'], 'name' => ['Employee', 'link'], 'dept' => ['Department', 'text']];

function rp_emp_cells(array $r, array $depts = []): array
{
    return ['no' => $r['employee_no'], 'name' => rp_emp_link($r), 'dept' => $r['dept'] ?? ($depts[(int) ($r['org_unit_id'] ?? 0)] ?? '')];
}

// ------------------------------------------------------------------ employee reports

function rpt_master(array $f, bool $activeOnly = false): array
{
    [$w, $p] = rp_emp_where($f);
    if ($activeOnly) $w .= " AND e.employment_status IN ('active','on_leave')";
    elseif (!empty($f['status'])) { $w .= ' AND e.employment_status = ?'; $p[] = $f['status']; }
    $types = rp_type_names();
    $rows = [];
    foreach (db_rows("SELECT e.*, p.title AS position, ou.name AS dept, br.name AS branch, CONCAT(s.first_name, ' ', s.last_name) AS supervisor
                      FROM employees e LEFT JOIN positions p ON p.id = e.position_id LEFT JOIN org_units ou ON ou.id = e.org_unit_id
                      LEFT JOIN org_units br ON br.id = e.branch_id LEFT JOIN employees s ON s.id = e.supervisor_id
                      WHERE $w ORDER BY e.last_name, e.first_name", $p) as $r) {
        $rows[] = rp_emp_cells($r) + ['position' => $r['position'] ?? '', 'branch' => $r['branch'] ?? '', 'type' => $types[$r['employment_type']] ?? $r['employment_type'],
                  'status' => rp_chip(ucwords(str_replace('_', ' ', $r['employment_status'])), in_array($r['employment_status'], ['active', 'on_leave'], true) ? 'enrolled' : 'muted'),
                  'hired' => $r['date_hired'], 'supervisor' => $r['supervisor'] ?? '', 'mobile' => $r['mobile_no'] ?? '', 'email' => $r['email'] ?? ''];
    }
    return ['cols' => RP_EMP_COLS + ['position' => ['Position', 'text'], 'branch' => ['Branch', 'text'], 'type' => ['Employment type', 'text'], 'status' => ['Status', 'chip'],
                                     'hired' => ['Date hired', 'date'], 'supervisor' => ['Supervisor', 'text'], 'mobile' => ['Mobile', 'text'], 'email' => ['E-mail', 'text']],
            'rows' => $rows, 'totals' => ['no' => count($rows) . ' employee(s)']];
}

function rpt_active(array $f): array { return rpt_master($f, true); }

function rpt_separated(array $f): array
{
    [$w, $p] = rp_emp_where($f);
    $p = array_merge($p, [$f['from'], $f['to']]);
    $rows = [];
    foreach (db_rows("SELECT e.*, ou.name AS dept, p.title AS position, s.separation_type, s.reason
                      FROM employees e LEFT JOIN org_units ou ON ou.id = e.org_unit_id LEFT JOIN positions p ON p.id = e.position_id
                      LEFT JOIN separations s ON s.id = (SELECT MAX(x.id) FROM separations x WHERE x.employee_id = e.id)
                      WHERE $w AND e.employment_status = 'separated' AND e.separation_date BETWEEN ? AND ? ORDER BY e.separation_date DESC", $p) as $r) {
        $years = $r['date_hired'] ? round((strtotime($r['separation_date']) - strtotime($r['date_hired'])) / 31557600, 1) : null;
        $rows[] = rp_emp_cells($r) + ['position' => $r['position'] ?? '', 'hired' => $r['date_hired'], 'separated' => $r['separation_date'],
                  'service' => $years, 'type' => ucwords(str_replace('_', ' ', (string) ($r['separation_type'] ?? ''))), 'reason' => (string) ($r['reason'] ?? '')];
    }
    return ['cols' => RP_EMP_COLS + ['position' => ['Position', 'text'], 'hired' => ['Date hired', 'date'], 'separated' => ['Separation date', 'date'],
                                     'service' => ['Years of service', 'dec'], 'type' => ['Separation type', 'text'], 'reason' => ['Reason', 'text']],
            'rows' => $rows, 'totals' => ['no' => count($rows) . ' separation(s)']];
}

function rpt_new_hires(array $f): array
{
    [$w, $p] = rp_emp_where($f);
    $p = array_merge($p, [$f['from'], $f['to']]);
    $types = rp_type_names();
    $rows = [];
    foreach (db_rows("SELECT e.*, ou.name AS dept, p.title AS position FROM employees e LEFT JOIN org_units ou ON ou.id = e.org_unit_id LEFT JOIN positions p ON p.id = e.position_id
                      WHERE $w AND e.date_hired BETWEEN ? AND ? ORDER BY e.date_hired DESC", $p) as $r) {
        $rows[] = rp_emp_cells($r) + ['position' => $r['position'] ?? '', 'type' => $types[$r['employment_type']] ?? $r['employment_type'], 'hired' => $r['date_hired'],
                  'status' => ucwords(str_replace('_', ' ', $r['employment_status']))];
    }
    return ['cols' => RP_EMP_COLS + ['position' => ['Position', 'text'], 'type' => ['Employment type', 'text'], 'hired' => ['Date hired', 'date'], 'status' => ['Status', 'text']],
            'rows' => $rows, 'totals' => ['no' => count($rows) . ' new hire(s)']];
}

function rpt_movement(array $f): array
{
    [$w, $p] = rp_emp_where($f);
    $p = array_merge($p, [$f['from'], $f['to']]);
    $rows = [];
    $desc = function (?string $json): string {
        $a = json_decode((string) $json, true);
        if (!is_array($a)) return '';
        $out = [];
        foreach ($a as $k => $v) if (!is_array($v) && $v !== null && $v !== '') $out[] = ucwords(str_replace('_', ' ', (string) $k)) . ': ' . $v;
        return implode('; ', $out);
    };
    foreach (db_rows("SELECT m.*, e.employee_no, e.first_name, e.last_name, e.id AS employee_id, ou.name AS dept, u.name AS approved_by_name
                      FROM employee_movements m JOIN employees e ON e.id = m.employee_id LEFT JOIN org_units ou ON ou.id = e.org_unit_id LEFT JOIN users u ON u.id = m.approved_by
                      WHERE $w AND m.effective_date BETWEEN ? AND ? ORDER BY m.effective_date DESC, m.id DESC", $p) as $r) {
        $rows[] = ['date' => $r['effective_date']] + rp_emp_cells($r) + ['type' => ucwords(str_replace('_', ' ', $r['movement_type'])),
                  'from' => $desc($r['from_values']), 'to' => $desc($r['to_values']), 'reason' => (string) $r['reason'], 'by' => (string) $r['approved_by_name']];
    }
    return ['cols' => ['date' => ['Effective date', 'date']] + RP_EMP_COLS + ['type' => ['Movement', 'text'], 'from' => ['From', 'text'], 'to' => ['To', 'text'], 'reason' => ['Reason', 'text'], 'by' => ['Approved by', 'text']],
            'rows' => $rows, 'totals' => ['date' => count($rows) . ' movement(s)']];
}

function rpt_headcount(array $f): array
{
    [$w, $p] = rp_emp_where($f);
    $types = rp_type_names();
    $data = db_rows("SELECT COALESCE(ou.name, '(No department)') AS dept, e.employment_type, e.sex, COUNT(*) n FROM employees e LEFT JOIN org_units ou ON ou.id = e.org_unit_id
                     WHERE $w AND e.employment_status IN ('active','on_leave') GROUP BY dept, e.employment_type, e.sex ORDER BY dept", $p);
    $usedTypes = array_values(array_unique(array_column($data, 'employment_type')));
    $cols = ['dept' => ['Department', 'text']];
    foreach ($usedTypes as $t) $cols['t_' . $t] = [$types[$t] ?? ucwords(str_replace('_', ' ', $t)), 'num'];
    $cols += ['male' => ['Male', 'num'], 'female' => ['Female', 'num'], 'total' => ['Total', 'num']];
    $rows = [];
    $tot = array_fill_keys(array_keys($cols), 0);
    foreach ($data as $d) {
        $k = $d['dept'];
        $rows[$k] ??= array_fill_keys(array_keys($cols), 0);
        $rows[$k]['dept'] = $k;
        $rows[$k]['t_' . $d['employment_type']] += (int) $d['n'];
        if ($d['sex'] === 'male') $rows[$k]['male'] += (int) $d['n'];
        if ($d['sex'] === 'female') $rows[$k]['female'] += (int) $d['n'];
        $rows[$k]['total'] += (int) $d['n'];
    }
    foreach ($rows as $r) foreach ($r as $c => $v) if ($c !== 'dept') $tot[$c] += $v;
    $tot['dept'] = 'Total';
    return ['cols' => $cols, 'rows' => array_values($rows), 'totals' => $tot];
}

function rpt_etype(array $f): array
{
    [$w, $p] = rp_emp_where($f);
    $types = rp_type_names();
    $data = db_rows("SELECT e.employment_type, COUNT(*) n, SUM(e.sex = 'male') m, SUM(e.sex = 'female') fe FROM employees e WHERE $w AND e.employment_status IN ('active','on_leave') GROUP BY e.employment_type ORDER BY n DESC", $p);
    $all = array_sum(array_map(fn ($d) => (int) $d['n'], $data)) ?: 1;
    $rows = [];
    foreach ($data as $d) $rows[] = ['type' => $types[$d['employment_type']] ?? ucwords(str_replace('_', ' ', $d['employment_type'])), 'n' => (int) $d['n'],
                                     'pct' => round((int) $d['n'] / $all * 100, 1), 'male' => (int) $d['m'], 'female' => (int) $d['fe']];
    return ['cols' => ['type' => ['Employment type', 'text'], 'n' => ['Employees', 'num'], 'pct' => ['Share', 'pct'], 'male' => ['Male', 'num'], 'female' => ['Female', 'num']],
            'rows' => $rows, 'totals' => ['type' => 'Total', 'n' => array_sum(array_column($rows, 'n')), 'pct' => 100, 'male' => array_sum(array_column($rows, 'male')), 'female' => array_sum(array_column($rows, 'female'))]];
}

// ------------------------------------------------------------------ attendance reports (computed exactly like the Time log)

function rp_t(?array $p): string { return $p ? date('g:i A', strtotime($p['punched_at'])) : ''; }

function rp_days(array $f, bool $withEmpty = true): array
{
    $depts = rp_dept_names();
    $rows = att_days(rp_att_employees($f), $f['from'], $f['to'], $withEmpty);
    usort($rows, fn ($a, $b) => [$a['work_date'], $a['last_name'], $a['first_name']] <=> [$b['work_date'], $b['last_name'], $b['first_name']]);
    foreach ($rows as &$r) $r['dept'] = $depts[(int) ($r['org_unit_id'] ?? 0)] ?? '';
    return $rows;
}

function rp_status_chip(string $s): array { return rp_chip($s, ATT_DAY_CHIPS[$s] ?? 'muted'); }

function rpt_att_daily(array $f): array
{
    $f['from'] = $f['to'] = $f['date'];
    $rows = [];
    foreach (rp_days($f) as $r) {
        $p = $r['punches']; $c = $r['calc'];
        $rows[] = rp_emp_cells($r) + ['sched' => att_schedule_text($r['schedule'], true), 'am_in' => rp_t($p[1] ?? null), 'am_out' => rp_t($p[2] ?? null), 'pm_in' => rp_t($p[3] ?? null),
                  'pm_out' => rp_t($p[4] ?? null), 'ot' => isset($p[5]) ? rp_t($p[5]) . '–' . rp_t($p[6] ?? null) : '', 'late' => $c['late'], 'ut' => $c['undertime'], 'hours' => rp_hours($c['total']), 'status' => rp_status_chip($r['status'])];
    }
    return ['cols' => RP_EMP_COLS + ['sched' => ['Schedule', 'text'], 'am_in' => ['AM In', 'text'], 'am_out' => ['AM Out', 'text'], 'pm_in' => ['PM In', 'text'], 'pm_out' => ['PM Out', 'text'],
                                     'ot' => ['Overtime', 'text'], 'late' => ['Late (min)', 'num'], 'ut' => ['Undertime (min)', 'num'], 'hours' => ['Hours', 'dec'], 'status' => ['Status', 'chip']],
            'rows' => $rows, 'totals' => ['no' => count($rows) . ' employee(s)', 'late' => array_sum(array_column($rows, 'late')), 'ut' => array_sum(array_column($rows, 'ut')), 'hours' => round(array_sum(array_column($rows, 'hours')), 2)]];
}

function rpt_att_monthly(array $f): array
{
    $f['from'] = $f['month'] . '-01';
    $f['to'] = min(date('Y-m-t', strtotime($f['from'])), date('Y-m-d'));
    $by = [];
    foreach (rp_days($f) as $r) {
        $k = $r['employee_id'];
        $by[$k] ??= rp_emp_cells($r) + ['sched' => 0, 'present' => 0, 'absent' => 0, 'half' => 0, 'leave' => 0, 'late_days' => 0, 'late' => 0, 'ut' => 0, 'missing' => 0, 'reg' => 0.0, 'ot' => 0.0];
        $x = &$by[$k];
        if ($r['schedule'] && !$r['schedule']['rest']) $x['sched']++;
        if ($r['punches']) $x['present']++;
        $x['absent'] += (int) ($r['status'] === 'Absent');
        $x['half'] += (int) ($r['status'] === 'Half day');
        $x['leave'] += (int) ($r['status'] === 'On leave');
        $x['missing'] += (int) ($r['status'] === 'Incomplete');
        $x['late_days'] += (int) ($r['calc']['late'] > 0);
        $x['late'] += $r['calc']['late']; $x['ut'] += $r['calc']['undertime'];
        $x['reg'] = round($x['reg'] + rp_hours($r['calc']['regular']), 2); $x['ot'] = round($x['ot'] + rp_hours($r['calc']['ot']), 2);
        unset($x);
    }
    $rows = array_values($by);
    $tot = ['no' => count($rows) . ' employee(s)'];
    foreach (['present', 'absent', 'half', 'leave', 'late_days', 'late', 'ut', 'missing', 'reg', 'ot'] as $c) $tot[$c] = round(array_sum(array_column($rows, $c)), 2);
    return ['cols' => RP_EMP_COLS + ['sched' => ['Scheduled days', 'num'], 'present' => ['Present', 'num'], 'absent' => ['Absent', 'num'], 'half' => ['Half days', 'num'], 'leave' => ['On leave', 'num'],
                                     'late_days' => ['Late days', 'num'], 'late' => ['Late (min)', 'num'], 'ut' => ['Undertime (min)', 'num'], 'missing' => ['Missing logs', 'num'],
                                     'reg' => ['Regular hours', 'dec'], 'ot' => ['Overtime hours', 'dec']], 'rows' => $rows, 'totals' => $tot,
            'note' => 'Month of ' . date('F Y', strtotime($f['from'])) . ($f['to'] < date('Y-m-t', strtotime($f['from'])) ? ', up to ' . fmt_date($f['to']) : '') . '.'];
}

function rp_day_lines(array $f, callable $keep, callable $cells, array $cols, array $sumCols): array
{
    $rows = [];
    foreach (rp_days($f) as $r) if ($keep($r)) $rows[] = ['date' => $r['work_date']] + rp_emp_cells($r) + $cells($r);
    $tot = ['date' => count($rows) . ' line(s)'];
    foreach ($sumCols as $c) $tot[$c] = round(array_sum(array_map(fn ($x) => is_numeric($x[$c] ?? null) ? $x[$c] : 0, $rows)), 2);
    return ['cols' => ['date' => ['Date', 'date']] + RP_EMP_COLS + $cols, 'rows' => $rows, 'totals' => $tot];
}

function rpt_att_late(array $f): array
{
    return rp_day_lines($f, fn ($r) => $r['calc']['late'] > 0,
        fn ($r) => ['sched' => att_schedule_text($r['schedule'], true), 'am_in' => rp_t($r['punches'][1] ?? null), 'pm_in' => rp_t($r['punches'][3] ?? null),
                    'late_am' => $r['calc']['late_am'], 'late_pm' => $r['calc']['late_pm'], 'late' => $r['calc']['late']],
        ['sched' => ['Schedule', 'text'], 'am_in' => ['AM In', 'text'], 'pm_in' => ['PM In', 'text'], 'late_am' => ['Late AM (min)', 'num'], 'late_pm' => ['Late PM (min)', 'num'], 'late' => ['Total late (min)', 'num']],
        ['late_am', 'late_pm', 'late']);
}

function rpt_att_absence(array $f): array
{
    return rp_day_lines($f, fn ($r) => in_array($r['status'], ['Absent', 'Half day'], true),
        fn ($r) => ['sched' => att_schedule_text($r['schedule'], true), 'status' => rp_status_chip($r['status']),
                    'detail' => $r['status'] === 'Half day' ? 'No ' . strtoupper((string) $r['calc']['half']) . ' punches' : 'No punches on a working day',
                    'days' => $r['status'] === 'Half day' ? 0.5 : 1],
        ['sched' => ['Schedule', 'text'], 'status' => ['Status', 'chip'], 'detail' => ['Details', 'text'], 'days' => ['Days', 'dec']], ['days']);
}

function rpt_att_undertime(array $f): array
{
    return rp_day_lines($f, fn ($r) => $r['calc']['undertime'] > 0,
        fn ($r) => ['sched' => att_schedule_text($r['schedule'], true), 'am_out' => rp_t($r['punches'][2] ?? null), 'pm_out' => rp_t($r['punches'][4] ?? null),
                    'ut_am' => $r['calc']['ut_am'], 'ut_pm' => $r['calc']['ut_pm'], 'ut' => $r['calc']['undertime']],
        ['sched' => ['Schedule', 'text'], 'am_out' => ['AM Out', 'text'], 'pm_out' => ['PM Out', 'text'], 'ut_am' => ['Undertime AM (min)', 'num'], 'ut_pm' => ['Undertime PM (min)', 'num'], 'ut' => ['Total (min)', 'num']],
        ['ut_am', 'ut_pm', 'ut']);
}

function rpt_att_overtime(array $f): array
{
    return rp_day_lines($f, fn ($r) => $r['calc']['ot'] > 0,
        fn ($r) => ['in' => rp_t($r['punches'][5] ?? null), 'out' => rp_t($r['punches'][6] ?? null), 'rendered' => rp_hours($r['calc']['ot']),
                    'approved' => rp_hours($r['overtime_minutes']), 'unapproved' => rp_hours(max(0, $r['calc']['ot'] - $r['overtime_minutes']))],
        ['in' => ['OT In', 'text'], 'out' => ['OT Out', 'text'], 'rendered' => ['Rendered (h)', 'dec'], 'approved' => ['Approved (h)', 'dec'], 'unapproved' => ['Not approved (h)', 'dec']],
        ['rendered', 'approved', 'unapproved']);
}

function rpt_att_missing(array $f): array
{
    return rp_day_lines($f, fn ($r) => $r['status'] === 'Incomplete',
        fn ($r) => ['am_in' => rp_t($r['punches'][1] ?? null), 'am_out' => rp_t($r['punches'][2] ?? null), 'pm_in' => rp_t($r['punches'][3] ?? null), 'pm_out' => rp_t($r['punches'][4] ?? null),
                    'missing' => implode(', ', array_filter([isset($r['punches'][1]) && !isset($r['punches'][2]) && !isset($r['punches'][4]) ? 'AM Out' : null,
                                                             isset($r['punches'][3]) && !isset($r['punches'][4]) ? 'PM Out' : null, isset($r['punches'][5]) && !isset($r['punches'][6]) ? 'OT Out' : null]))],
        ['am_in' => ['AM In', 'text'], 'am_out' => ['AM Out', 'text'], 'pm_in' => ['PM In', 'text'], 'pm_out' => ['PM Out', 'text'], 'missing' => ['Missing', 'text']], []);
}

function rpt_att_except(array $f): array
{
    [$w, $p] = rp_emp_where($f);
    $p = array_merge($p, [$f['from'] . ' 00:00:00', $f['to'] . ' 23:59:59']);
    $rows = [];
    foreach (db_rows("SELECT ap.*, e.employee_no, e.first_name, e.last_name, e.id AS employee_id, ou.name AS dept, wl.name AS site, d.name AS device
                      FROM attendance_punches ap JOIN employees e ON e.id = ap.employee_id LEFT JOIN org_units ou ON ou.id = e.org_unit_id
                      LEFT JOIN work_locations wl ON wl.id = ap.work_location_id LEFT JOIN devices d ON d.id = ap.device_id
                      WHERE $w AND ap.status = 'flagged' AND ap.punched_at BETWEEN ? AND ? ORDER BY ap.punched_at DESC", $p) as $r) {
        $why = [];
        if ($r['verification_result'] === 'no_match') $why[] = 'Face did not match';
        if ($r['verification_result'] === 'no_face') $why[] = 'No face detected';
        if ($r['latitude'] === null && !$r['device_id']) $why[] = 'No GPS';
        elseif ($r['gps_accuracy_m'] !== null && (float) $r['gps_accuracy_m'] > ATT_MAX_ACCURACY_M) $why[] = 'Poor GPS (' . round((float) $r['gps_accuracy_m']) . ' m)';
        if ($r['within_geofence'] !== null && !(int) $r['within_geofence']) $why[] = 'Outside the work site' . ($r['distance_from_site_m'] !== null ? ' (' . round((float) $r['distance_from_site_m']) . ' m)' : '');
        $rows[] = ['when' => $r['punched_at']] + rp_emp_cells($r) + ['type' => ucwords(str_replace('_', ' ', $r['punch_type'])), 'reason' => implode('; ', $why) ?: 'For review',
                  'source' => $r['device'] ? 'Kiosk · ' . $r['device'] : 'Own device', 'face' => $r['face_match_score'] !== null ? round((float) $r['face_match_score'] * 100) : null];
    }
    return ['cols' => ['when' => ['Date / time', 'datetime']] + RP_EMP_COLS + ['type' => ['Punch', 'text'], 'reason' => ['Reason', 'text'], 'source' => ['Source', 'text'], 'face' => ['Face score', 'num']],
            'rows' => $rows, 'totals' => ['when' => count($rows) . ' exception(s)']];
}

// ------------------------------------------------------------------ leave reports

function rp_leave_scope(array $f): array
{
    [$w, $p] = rp_emp_where($f);
    return db_rows("SELECT e.*, ou.name AS dept FROM employees e LEFT JOIN org_units ou ON ou.id = e.org_unit_id WHERE $w AND e.employment_status IN ('active','on_leave') ORDER BY e.last_name, e.first_name", $p);
}

function rpt_lv_balance(array $f): array
{
    $rows = [];
    $types = [];
    foreach (rp_leave_scope($f) as $e) {
        $types[(int) $e['company_id']] ??= leave_types_for((int) $e['company_id']);
        foreach ($types[(int) $e['company_id']] as $t) {
            if (!leave_type_applies($t, $e)) continue;
            $b = leave_balance((int) $e['id'], $t, (int) $f['year']);
            if (!$b['tracked']) continue;
            $rows[] = rp_emp_cells($e + ['employee_id' => $e['id']]) + ['type' => $t['name'], 'credits' => round($b['beginning'] + $b['earned'] + $b['adjustment'], 2),
                      'used' => round($b['used'], 2), 'pending' => round($b['pending'], 2), 'available' => round($b['available'], 2)];
        }
    }
    return ['cols' => RP_EMP_COLS + ['type' => ['Leave type', 'text'], 'credits' => ['Credits', 'dec'], 'used' => ['Used', 'dec'], 'pending' => ['Pending', 'dec'], 'available' => ['Available', 'dec']],
            'rows' => $rows, 'totals' => ['no' => 'Total', 'credits' => round(array_sum(array_column($rows, 'credits')), 2), 'used' => round(array_sum(array_column($rows, 'used')), 2),
                                          'pending' => round(array_sum(array_column($rows, 'pending')), 2), 'available' => round(array_sum(array_column($rows, 'available')), 2)],
            'note' => 'Leave year ' . (int) $f['year'] . '. Days in leave days.'];
}

function rpt_lv_util(array $f): array
{
    [$w, $p] = rp_emp_where($f);
    $p[] = (int) $f['year'];
    [$aw, $ap] = rp_emp_where($f);
    $active = (int) db_value("SELECT COUNT(*) FROM employees e WHERE $aw AND e.employment_status IN ('active','on_leave')", $ap) ?: 1;
    $rows = [];
    foreach (db_rows("SELECT t.name, COUNT(*) apps, COUNT(DISTINCT a.employee_id) emps, SUM(a.days_requested) days
                      FROM leave_applications a JOIN leave_types t ON t.id = a.leave_type_id JOIN employees e ON e.id = a.employee_id
                      WHERE $w AND a.status = 'approved' AND YEAR(a.date_from) = ? GROUP BY t.id, t.name ORDER BY days DESC", $p) as $r) {
        $rows[] = ['type' => $r['name'], 'apps' => (int) $r['apps'], 'emps' => (int) $r['emps'], 'days' => round((float) $r['days'], 1),
                   'avg' => round((float) $r['days'] / max(1, (int) $r['emps']), 2), 'rate' => round((int) $r['emps'] / $active * 100, 1)];
    }
    return ['cols' => ['type' => ['Leave type', 'text'], 'apps' => ['Approved applications', 'num'], 'emps' => ['Employees who used it', 'num'], 'days' => ['Days used', 'dec'],
                       'avg' => ['Average days per user', 'dec'], 'rate' => ['Share of active employees', 'pct']],
            'rows' => $rows, 'totals' => ['type' => 'Total', 'apps' => array_sum(array_column($rows, 'apps')), 'days' => round(array_sum(array_column($rows, 'days')), 1)],
            'note' => 'Approved leave starting in ' . (int) $f['year'] . '; ' . $active . ' active employee(s) in scope.'];
}

const RP_LEAVE_STATUS = ['pending' => ['Pending', 'processing'], 'approved' => ['Approved', 'enrolled'], 'rejected' => ['Rejected', 'deleted'], 'cancelled' => ['Cancelled', 'muted']];

function rpt_lv_history(array $f): array
{
    [$w, $p] = rp_emp_where($f);
    $p = array_merge($p, [$f['to'], $f['from']]);
    if (!empty($f['status'])) { $w .= ' AND a.status = ?'; $p[] = $f['status']; }
    $rows = [];
    foreach (db_rows("SELECT a.*, t.name AS type_name, e.employee_no, e.first_name, e.last_name, e.id AS employee_id, ou.name AS dept
                      FROM leave_applications a JOIN leave_types t ON t.id = a.leave_type_id JOIN employees e ON e.id = a.employee_id LEFT JOIN org_units ou ON ou.id = e.org_unit_id
                      WHERE $w AND a.date_from <= ? AND a.date_to >= ? ORDER BY a.date_from DESC", $p) as $r) {
        [$l, $t] = RP_LEAVE_STATUS[$r['status']] ?? [$r['status'], 'muted'];
        $rows[] = rp_emp_cells($r) + ['type' => $r['type_name'], 'from' => $r['date_from'], 'to' => $r['date_to'], 'days' => (float) $r['days_requested'], 'filed' => $r['created_at'], 'status' => rp_chip($l, $t)];
    }
    return ['cols' => RP_EMP_COLS + ['type' => ['Leave type', 'text'], 'from' => ['From', 'date'], 'to' => ['To', 'date'], 'days' => ['Days', 'dec'], 'filed' => ['Filed', 'datetime'], 'status' => ['Status', 'chip']],
            'rows' => $rows, 'totals' => ['no' => count($rows) . ' application(s)', 'days' => round(array_sum(array_column($rows, 'days')), 1)]];
}

function rpt_lv_pending(array $f): array
{
    [$w, $p] = rp_emp_where($f);
    $rows = [];
    foreach (db_rows("SELECT a.*, t.name AS type_name, e.employee_no, e.first_name, e.last_name, e.id AS employee_id, ou.name AS dept
                      FROM leave_applications a JOIN leave_types t ON t.id = a.leave_type_id JOIN employees e ON e.id = a.employee_id LEFT JOIN org_units ou ON ou.id = e.org_unit_id
                      WHERE $w AND a.status = 'pending' ORDER BY a.created_at", $p) as $r) {
        $wait = (int) floor((time() - strtotime($r['created_at'])) / 86400);
        $rows[] = rp_emp_cells($r) + ['type' => $r['type_name'], 'from' => $r['date_from'], 'to' => $r['date_to'], 'days' => (float) $r['days_requested'], 'filed' => $r['created_at'],
                  'wait' => $wait, 'link' => ['text' => 'Open', 'href' => 'leave.php?action=view&id=' . (int) $r['id']]];
    }
    return ['cols' => RP_EMP_COLS + ['type' => ['Leave type', 'text'], 'from' => ['From', 'date'], 'to' => ['To', 'date'], 'days' => ['Days', 'dec'], 'filed' => ['Filed', 'datetime'], 'wait' => ['Waiting (days)', 'num'], 'link' => ['', 'link']],
            'rows' => $rows, 'totals' => ['no' => count($rows) . ' pending', 'days' => round(array_sum(array_column($rows, 'days')), 1)]];
}

// ------------------------------------------------------------------ payroll reports (released runs only for summaries)

/** Payroll runs the user can report on, newest first: [id => label]. */
function rp_runs(): array
{
    $o = [];
    foreach (db_rows("SELECT r.id, r.run_type, r.status, p.period_start, p.period_end, p.pay_date FROM payroll_runs r JOIN payroll_periods p ON p.id = r.payroll_period_id
                      WHERE r.status <> 'cancelled' AND " . company_filter('r.company_id') . ' ORDER BY p.pay_date DESC, r.id DESC LIMIT 60') as $r) {
        $o[(int) $r['id']] = date('M j', strtotime($r['period_start'])) . ' – ' . date('M j, Y', strtotime($r['period_end'])) . ' · ' . str_replace('_', ' ', $r['run_type']) . ' · ' . $r['status'];
    }
    return $o;
}

/** Items of payroll employees: [payroll_employee_id => [code => [amount, quantity]]]. */
function rp_items(array $peIds): array
{
    if (!$peIds) return [];
    $out = [];
    foreach (db_rows('SELECT payroll_employee_id, code, item_type, SUM(amount) amt, SUM(quantity) qty FROM payroll_items WHERE payroll_employee_id IN (' . db_in(count($peIds)) . ') GROUP BY payroll_employee_id, code, item_type', array_values($peIds)) as $i) {
        $out[(int) $i['payroll_employee_id']][$i['code']] = [(float) $i['amt'], (float) $i['qty'], $i['item_type']];
    }
    return $out;
}

const RP_PAY_COLS = [
    'basic' => ['Basic', 'money', ['BASIC']], 'ot' => ['Overtime', 'money', ['OT']], 'hol' => ['Holiday / rest-day premium', 'money', ['HOLIDAY']], 'nd' => ['Night differential', 'money', ['NIGHT_DIFF']], 'allow' => ['Allowances', 'money', ['ALLOW']], 'adj' => ['Adjustments', 'money', ['ADJ']],
    'att' => ['Absent / late / UT / LWOP', 'money', ['ABSENT', 'LATE', 'UNDERTIME', 'LWOP']], 'sss' => ['SSS', 'money', ['SSS_EE']], 'phic' => ['PhilHealth', 'money', ['PHIC_EE']],
    'hdmf' => ['Pag-IBIG', 'money', ['HDMF_EE']], 'tax' => ['Withholding tax', 'money', ['WTAX']], 'loan' => ['Loans', 'money', ['LOAN']], 'benefit' => ['Benefits', 'money', ['BENEFIT']],
];

function rpt_pr_register(array $f): array
{
    $run = db_row('SELECT r.*, p.period_start, p.period_end, p.pay_date FROM payroll_runs r JOIN payroll_periods p ON p.id = r.payroll_period_id WHERE r.id = ? AND ' . company_filter('r.company_id'), [(int) $f['run']]);
    if (!$run) return ['cols' => [], 'rows' => [], 'note' => 'Choose a payroll run.'];
    $pes = db_rows('SELECT pe.*, e.employee_no, e.first_name, e.last_name, e.id AS employee_id, ou.name AS dept FROM payroll_employees pe JOIN employees e ON e.id = pe.employee_id
                    LEFT JOIN org_units ou ON ou.id = e.org_unit_id WHERE pe.payroll_run_id = ? ORDER BY e.last_name, e.first_name', [(int) $run['id']]);
    $items = rp_items(array_map(fn ($x) => (int) $x['id'], $pes));
    $cols = RP_EMP_COLS;
    foreach (RP_PAY_COLS as $k => [$l, $t]) $cols[$k] = [$l, $t];
    $cols += ['gross' => ['Gross', 'money'], 'deductions' => ['Total deductions', 'money'], 'net' => ['Net pay', 'money']];
    $rows = [];
    foreach ($pes as $pe) {
        $r = rp_emp_cells($pe);
        foreach (RP_PAY_COLS as $k => [, , $codes]) { $s = 0.0; foreach ($codes as $c) $s += abs($items[(int) $pe['id']][$c][0] ?? 0); $r[$k] = round($s, 2); }
        $r += ['gross' => (float) $pe['gross_pay'], 'deductions' => (float) $pe['total_deductions'], 'net' => (float) $pe['net_pay']];
        $rows[] = $r;
    }
    $tot = ['no' => count($rows) . ' employee(s)'];
    foreach (array_merge(array_keys(RP_PAY_COLS), ['gross', 'deductions', 'net']) as $k) $tot[$k] = round(array_sum(array_column($rows, $k)), 2);
    return ['cols' => $cols, 'rows' => $rows, 'totals' => $tot,
            'note' => 'Period ' . fmt_date($run['period_start'], 'M j') . ' – ' . fmt_date($run['period_end'], 'M j, Y') . ' · pay date ' . fmt_date($run['pay_date']) . ' · status ' . $run['status'] . '.'];
}

function rpt_pr_payslip(array $f): array
{
    $pes = db_rows('SELECT pe.*, e.employee_no, e.first_name, e.last_name, e.id AS employee_id, ou.name AS dept FROM payroll_employees pe JOIN payroll_runs r ON r.id = pe.payroll_run_id
                    JOIN employees e ON e.id = pe.employee_id LEFT JOIN org_units ou ON ou.id = e.org_unit_id WHERE r.id = ? AND ' . company_filter('r.company_id') . ' ORDER BY e.last_name, e.first_name', [(int) $f['run']]);
    $rows = [];
    foreach ($pes as $pe) $rows[] = rp_emp_cells($pe) + ['gross' => (float) $pe['gross_pay'], 'deductions' => (float) $pe['total_deductions'], 'net' => (float) $pe['net_pay'],
                                                        'ack' => $pe['acknowledged_at'] ? rp_chip('Received ' . fmt_date($pe['acknowledged_at']), 'enrolled') : rp_chip('Not yet', 'consent'),
                                                        'slip' => ['text' => 'Open payslip', 'href' => 'payroll.php?slip=' . (int) $pe['id']]];
    return ['cols' => RP_EMP_COLS + ['gross' => ['Gross', 'money'], 'deductions' => ['Deductions', 'money'], 'net' => ['Net pay', 'money'], 'ack' => ['Employee receipt', 'chip'], 'slip' => ['', 'link']],
            'rows' => $rows, 'totals' => ['no' => count($rows) . ' payslip(s)', 'gross' => round(array_sum(array_column($rows, 'gross')), 2), 'net' => round(array_sum(array_column($rows, 'net')), 2)]];
}

/** Released payroll employees in the period (by pay date) for the scope. */
function rp_released(array $f): array
{
    [$w, $p] = rp_emp_where($f);
    $p = array_merge($p, [$f['from'], $f['to']]);
    return db_rows("SELECT pe.*, e.employee_no, e.first_name, e.last_name, e.id AS employee_id, ou.name AS dept, pp.pay_date FROM payroll_employees pe
                    JOIN payroll_runs r ON r.id = pe.payroll_run_id JOIN payroll_periods pp ON pp.id = r.payroll_period_id JOIN employees e ON e.id = pe.employee_id
                    LEFT JOIN org_units ou ON ou.id = e.org_unit_id WHERE $w AND r.status = 'finalized' AND pp.pay_date BETWEEN ? AND ? ORDER BY e.last_name, e.first_name", $p);
}

/** Sums per employee of the chosen item codes over released payrolls. */
function rp_pay_summary(array $f, array $cols, bool $withTotals = true, ?string $qtyCode = null): array
{
    $pes = rp_released($f);
    $items = rp_items(array_map(fn ($x) => (int) $x['id'], $pes));
    $by = [];
    foreach ($pes as $pe) {
        $k = (int) $pe['employee_id'];
        $by[$k] ??= rp_emp_cells($pe) + ['runs' => 0] + array_fill_keys(array_keys($cols), 0.0) + ($withTotals ? ['gross' => 0.0, 'deductions' => 0.0, 'net' => 0.0] : []) + ($qtyCode ? ['qty' => 0.0] : []);
        $by[$k]['runs']++;
        foreach ($cols as $c => [, , $codes]) foreach ($codes as $code) $by[$k][$c] = round($by[$k][$c] + abs($items[(int) $pe['id']][$code][0] ?? 0), 2);
        if ($qtyCode) $by[$k]['qty'] = round($by[$k]['qty'] + ($items[(int) $pe['id']][$qtyCode][1] ?? 0), 2);
        if ($withTotals) { $by[$k]['gross'] += (float) $pe['gross_pay']; $by[$k]['deductions'] += (float) $pe['total_deductions']; $by[$k]['net'] += (float) $pe['net_pay']; }
    }
    $outCols = RP_EMP_COLS + ['runs' => ['Payrolls', 'num']] + ($qtyCode ? ['qty' => ['Hours', 'dec']] : []);
    foreach ($cols as $c => [$l, $t]) $outCols[$c] = [$l, $t];
    if ($withTotals) $outCols += ['gross' => ['Gross', 'money'], 'deductions' => ['Deductions', 'money'], 'net' => ['Net pay', 'money']];
    $rows = array_values($by);
    $tot = ['no' => count($rows) . ' employee(s)'];
    foreach (array_keys($outCols) as $c) if (!in_array($c, ['no', 'name', 'dept', 'runs'], true)) $tot[$c] = round(array_sum(array_column($rows, $c)), 2);
    return ['cols' => $outCols, 'rows' => $rows, 'totals' => $tot, 'note' => 'Released payrolls with pay dates from ' . fmt_date($f['from']) . ' to ' . fmt_date($f['to']) . '.'];
}

function rpt_pr_salary(array $f): array { return rp_pay_summary($f, ['basic' => RP_PAY_COLS['basic'], 'ot' => RP_PAY_COLS['ot'], 'allow' => RP_PAY_COLS['allow']]); }
function rpt_pr_overtime(array $f): array { return rp_pay_summary($f, ['ot' => ['Overtime pay', 'money', ['OT']]], false, 'OT'); }
function rpt_pr_allowance(array $f): array { return rp_pay_summary($f, ['allow' => ['Allowances', 'money', ['ALLOW']]], false); }
function rpt_pr_deduction(array $f): array
{
    return rp_pay_summary($f, ['absent' => ['Absences', 'money', ['ABSENT']], 'late' => ['Late', 'money', ['LATE']], 'ut' => ['Undertime', 'money', ['UNDERTIME']], 'lwop' => ['Leave without pay', 'money', ['LWOP']],
                               'loan' => RP_PAY_COLS['loan'], 'benefit' => RP_PAY_COLS['benefit'], 'tax' => RP_PAY_COLS['tax'], 'gov' => ['SSS / PhilHealth / Pag-IBIG', 'money', ['SSS_EE', 'PHIC_EE', 'HDMF_EE']]], false);
}

function rpt_pr_gov(array $f): array
{
    $f['from'] = $f['month'] . '-01';
    $f['to'] = date('Y-m-t', strtotime($f['from']));
    $pes = rp_released($f);
    $items = rp_items(array_map(fn ($x) => (int) $x['id'], $pes));
    $gov = [];
    $ids = array_values(array_unique(array_map(fn ($x) => (int) $x['employee_id'], $pes)));
    if ($ids) foreach (db_rows('SELECT employee_id, id_type, id_number FROM employee_government_ids WHERE employee_id IN (' . db_in(count($ids)) . ')', $ids) as $g) {
        $gov[(int) $g['employee_id']][$g['id_type']] = mask_value(dec_value($g['id_number']));   // masked: full numbers stay on the Government IDs page
    }
    $by = [];
    foreach ($pes as $pe) {
        $k = (int) $pe['employee_id'];
        $by[$k] ??= rp_emp_cells($pe) + ['sss_no' => $gov[$k]['sss'] ?? '', 'sss_ee' => 0.0, 'sss_er' => 0.0, 'phic_no' => $gov[$k]['philhealth'] ?? '', 'phic_ee' => 0.0, 'phic_er' => 0.0,
                                         'hdmf_no' => $gov[$k]['pagibig'] ?? '', 'hdmf_ee' => 0.0, 'hdmf_er' => 0.0];
        foreach (['sss' => 'SSS', 'phic' => 'PHIC', 'hdmf' => 'HDMF'] as $c => $code) {
            $by[$k][$c . '_ee'] = round($by[$k][$c . '_ee'] + abs($items[(int) $pe['id']][$code . '_EE'][0] ?? 0), 2);
            $by[$k][$c . '_er'] = round($by[$k][$c . '_er'] + abs($items[(int) $pe['id']][$code . '_ER'][0] ?? 0), 2);
        }
    }
    $rows = array_values($by);
    $tot = ['no' => count($rows) . ' employee(s)'];
    foreach (['sss_ee', 'sss_er', 'phic_ee', 'phic_er', 'hdmf_ee', 'hdmf_er'] as $c) $tot[$c] = round(array_sum(array_column($rows, $c)), 2);
    return ['cols' => RP_EMP_COLS + ['sss_no' => ['SSS no.', 'text'], 'sss_ee' => ['SSS EE', 'money'], 'sss_er' => ['SSS ER', 'money'], 'phic_no' => ['PhilHealth no.', 'text'],
                                     'phic_ee' => ['PhilHealth EE', 'money'], 'phic_er' => ['PhilHealth ER', 'money'], 'hdmf_no' => ['Pag-IBIG no.', 'text'], 'hdmf_ee' => ['Pag-IBIG EE', 'money'], 'hdmf_er' => ['Pag-IBIG ER', 'money']],
            'rows' => $rows, 'totals' => $tot, 'note' => 'Released payrolls paid in ' . date('F Y', strtotime($f['from'])) . '. Numbers are masked; the full numbers are on each employee\'s Government IDs page.'];
}

// ------------------------------------------------------------------ recruitment reports

/** recruitment_costs (added by rp_schema) */
function rp_schema(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        db()->query("CREATE TABLE IF NOT EXISTS recruitment_costs (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, requisition_id BIGINT UNSIGNED NOT NULL, cost_type VARCHAR(30) NOT NULL, amount NUMERIC(14,2) NOT NULL,
            cost_date DATE NOT NULL, description VARCHAR(300) NULL, created_by BIGINT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_recruitment_costs_req FOREIGN KEY (requisition_id) REFERENCES job_requisitions(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $have = array_column(db()->query('SHOW COLUMNS FROM requirements')->fetch_all(MYSQLI_ASSOC), 'Field');
        if (!in_array('is_required', $have, true)) db()->query('ALTER TABLE requirements ADD COLUMN is_required BOOLEAN NOT NULL DEFAULT TRUE, ADD COLUMN is_active BOOLEAN NOT NULL DEFAULT TRUE');
        db()->query("CREATE TABLE IF NOT EXISTS requirement_positions (
            requirement_id BIGINT UNSIGNED NOT NULL, position_id BIGINT UNSIGNED NOT NULL, PRIMARY KEY (requirement_id, position_id),
            CONSTRAINT fk_req_pos_req FOREIGN KEY (requirement_id) REFERENCES requirements(id) ON DELETE CASCADE,
            CONSTRAINT fk_req_pos_pos FOREIGN KEY (position_id) REFERENCES positions(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('rp_schema: ' . $e->getMessage());
    }
}
const RECRUIT_COST_TYPES = ['advertising' => 'Job posting / advertising', 'agency' => 'Agency / headhunter fee', 'assessment' => 'Assessment / testing', 'medical' => 'Pre-employment medical',
                            'travel' => 'Travel / interview expenses', 'referral' => 'Referral bonus', 'other' => 'Other'];

function rp_req_scope(array $f): array
{
    $w = [company_filter('r.company_id')];
    $p = [];
    if (!empty($f['dept'])) { $w[] = 'r.department_id = ?'; $p[] = (int) $f['dept']; }
    return [implode(' AND ', $w), $p];
}

function rpt_rc_vacancies(array $f): array
{
    [$w, $p] = rp_req_scope($f);
    $rows = [];
    foreach (db_rows("SELECT r.*, pos.title, ou.name AS dept, (SELECT COUNT(*) FROM applications a WHERE a.requisition_id = r.id AND a.status = 'hired') hired,
                             (SELECT COUNT(*) FROM applications a WHERE a.requisition_id = r.id) apps
                      FROM job_requisitions r JOIN positions pos ON pos.id = r.position_id LEFT JOIN org_units ou ON ou.id = r.department_id
                      WHERE $w AND r.status IN ('approved','posted') ORDER BY r.created_at", $p) as $r) {
        $since = $r['posted_at'] ?? $r['approved_at'] ?? $r['created_at'];
        $rows[] = ['req' => ['text' => $r['requisition_no'], 'href' => 'recruitment.php?req=' . (int) $r['id']], 'position' => $r['title'], 'dept' => (string) $r['dept'],
                   'vac' => (int) $r['vacancies'], 'hired' => (int) $r['hired'], 'open' => max(0, (int) $r['vacancies'] - (int) $r['hired']), 'apps' => (int) $r['apps'],
                   'posted' => $r['posted_at'] ? substr($r['posted_at'], 0, 10) : null, 'age' => (int) floor((time() - strtotime($since)) / 86400), 'needed' => $r['required_start_date'],
                   'status' => rp_chip(ucfirst($r['status']), $r['status'] === 'posted' ? 'ready' : 'processing')];
    }
    return ['cols' => ['req' => ['Requisition', 'link'], 'position' => ['Position', 'text'], 'dept' => ['Department', 'text'], 'vac' => ['Vacancies', 'num'], 'hired' => ['Hired', 'num'],
                       'open' => ['Still open', 'num'], 'apps' => ['Applicants', 'num'], 'posted' => ['Posted', 'date'], 'age' => ['Age (days)', 'num'], 'needed' => ['Needed by', 'date'], 'status' => ['Status', 'chip']],
            'rows' => $rows, 'totals' => ['req' => count($rows) . ' requisition(s)', 'vac' => array_sum(array_column($rows, 'vac')), 'hired' => array_sum(array_column($rows, 'hired')), 'open' => array_sum(array_column($rows, 'open'))]];
}

const RP_STAGES = ['screening' => ['Screening', ['new', 'initial_screening', 'qualified']], 'interview' => ['Interview', ['for_interview', 'interviewed', 'for_final_interview', 'for_reference_check']],
                   'assessment' => ['Assessment', ['for_assessment', 'passed_assessment']], 'offer' => ['Job offer', ['for_job_offer', 'accepted']], 'hired' => ['Hired', ['hired']],
                   'out' => ['Not continuing', ['disqualified', 'failed_assessment', 'declined', 'withdrawn']]];

function rpt_rc_pipeline(array $f): array
{
    [$w, $p] = rp_req_scope($f);
    $rows = [];
    $reqs = db_rows("SELECT r.id, r.requisition_no, r.status, pos.title, ou.name AS dept FROM job_requisitions r JOIN positions pos ON pos.id = r.position_id LEFT JOIN org_units ou ON ou.id = r.department_id
                     WHERE $w AND r.status IN ('approved','posted','filled') ORDER BY r.created_at DESC", $p);
    $counts = [];
    if ($reqs) foreach (db_rows('SELECT requisition_id, status, COUNT(*) n FROM applications WHERE requisition_id IN (' . db_in(count($reqs)) . ') GROUP BY requisition_id, status', array_map(fn ($r) => (int) $r['id'], $reqs)) as $c) $counts[(int) $c['requisition_id']][$c['status']] = (int) $c['n'];
    foreach ($reqs as $r) {
        $row = ['req' => ['text' => $r['requisition_no'], 'href' => 'recruitment.php?req=' . (int) $r['id']], 'position' => $r['title'], 'dept' => (string) $r['dept']];
        $total = 0;
        foreach (RP_STAGES as $k => [, $sts]) { $n = 0; foreach ($sts as $s) $n += $counts[(int) $r['id']][$s] ?? 0; $row[$k] = $n; $total += $n; }
        $row['total'] = $total;
        $rows[] = $row;
    }
    $cols = ['req' => ['Requisition', 'link'], 'position' => ['Position', 'text'], 'dept' => ['Department', 'text']];
    foreach (RP_STAGES as $k => [$l]) $cols[$k] = [$l, 'num'];
    $cols['total'] = ['Total', 'num'];
    $tot = ['req' => 'Total'];
    foreach (array_merge(array_keys(RP_STAGES), ['total']) as $k) $tot[$k] = array_sum(array_column($rows, $k));
    return ['cols' => $cols, 'rows' => $rows, 'totals' => $tot];
}

/** Hired applications in the period with the hire date (status history, else the employee's hire date). */
function rp_hires(array $f): array
{
    [$w, $p] = rp_req_scope($f);
    $p = array_merge($p, [$f['from'], $f['to']]);
    return db_rows("SELECT a.id, a.applied_at, ap.first_name, ap.last_name, ap.source, pos.title, ou.name AS dept, r.requisition_no, r.id AS req_id,
                           COALESCE(DATE((SELECT MIN(h.created_at) FROM application_status_history h WHERE h.application_id = a.id AND h.to_status = 'hired')), e.date_hired, DATE(a.updated_at)) AS hired_on
                    FROM applications a JOIN applicants ap ON ap.id = a.applicant_id JOIN job_requisitions r ON r.id = a.requisition_id JOIN positions pos ON pos.id = r.position_id
                    LEFT JOIN org_units ou ON ou.id = r.department_id LEFT JOIN employees e ON e.id = ap.converted_employee_id
                    WHERE $w AND a.status = 'hired' HAVING hired_on BETWEEN ? AND ? ORDER BY hired_on DESC", $p);
}

function rpt_rc_time(array $f): array
{
    $rows = [];
    foreach (rp_hires($f) as $h) $rows[] = ['name' => $h['last_name'] . ', ' . $h['first_name'], 'position' => $h['title'], 'dept' => (string) $h['dept'], 'req' => $h['requisition_no'],
                                           'applied' => $h['applied_at'], 'hired' => $h['hired_on'], 'days' => max(0, (int) round((strtotime($h['hired_on']) - strtotime($h['applied_at'])) / 86400))];
    $avg = $rows ? round(array_sum(array_column($rows, 'days')) / count($rows), 1) : null;
    return ['cols' => ['name' => ['Hire', 'text'], 'position' => ['Position', 'text'], 'dept' => ['Department', 'text'], 'req' => ['Requisition', 'text'], 'applied' => ['Applied', 'date'], 'hired' => ['Hired', 'date'], 'days' => ['Days to hire', 'num']],
            'rows' => $rows, 'totals' => ['name' => count($rows) . ' hire(s)', 'days' => $avg !== null ? 'avg ' . $avg : ''], 'note' => $avg !== null ? "Average time to hire: $avg day(s)." : null];
}

function rpt_rc_source(array $f): array
{
    $sources = ['website' => 'Company website', 'facebook' => 'Facebook', 'job_portal' => 'Job portal', 'referral' => 'Employee referral', 'walk_in' => 'Walk-in', 'other' => 'Other', '' => 'Not recorded'];
    $rows = [];
    foreach (db_rows("SELECT COALESCE(ap.source, '') src, COUNT(DISTINCT ap.id) applicants, COUNT(DISTINCT IF(a.status = 'hired', a.id, NULL)) hired
                      FROM applicants ap LEFT JOIN applications a ON a.applicant_id = ap.id WHERE " . company_filter('ap.company_id') . " AND DATE(ap.created_at) BETWEEN ? AND ?
                      GROUP BY src ORDER BY applicants DESC", [$f['from'], $f['to']]) as $r) {
        $rows[] = ['source' => $sources[$r['src']] ?? $r['src'], 'applicants' => (int) $r['applicants'], 'hired' => (int) $r['hired'], 'rate' => (int) $r['applicants'] ? round((int) $r['hired'] / (int) $r['applicants'] * 100, 1) : 0];
    }
    $ta = array_sum(array_column($rows, 'applicants')); $th = array_sum(array_column($rows, 'hired'));
    return ['cols' => ['source' => ['Source', 'text'], 'applicants' => ['Applicants', 'num'], 'hired' => ['Hired', 'num'], 'rate' => ['Conversion', 'pct']],
            'rows' => $rows, 'totals' => ['source' => 'Total', 'applicants' => $ta, 'hired' => $th, 'rate' => $ta ? round($th / $ta * 100, 1) : 0], 'note' => 'Applicants registered in the period.'];
}

function rpt_rc_status(array $f): array
{
    [$w, $p] = rp_req_scope($f);
    $p = array_merge($p, [$f['from'], $f['to']]);
    if (!empty($f['status'])) { $w .= ' AND a.status = ?'; $p[] = $f['status']; }
    $rows = [];
    foreach (db_rows("SELECT a.*, ap.applicant_no, ap.first_name, ap.last_name, ap.source, pos.title, ou.name AS dept, r.requisition_no FROM applications a JOIN applicants ap ON ap.id = a.applicant_id
                      JOIN job_requisitions r ON r.id = a.requisition_id JOIN positions pos ON pos.id = r.position_id LEFT JOIN org_units ou ON ou.id = r.department_id
                      WHERE $w AND a.applied_at BETWEEN ? AND ? ORDER BY a.applied_at DESC", $p) as $r) {
        $rows[] = ['app' => ['text' => $r['applicant_no'], 'href' => 'recruitment.php?app=' . (int) $r['id']], 'name' => $r['last_name'] . ', ' . $r['first_name'], 'position' => $r['title'],
                   'dept' => (string) $r['dept'], 'req' => $r['requisition_no'], 'applied' => $r['applied_at'], 'source' => ucwords(str_replace('_', ' ', (string) $r['source'])),
                   'status' => rp_chip(ucwords(str_replace('_', ' ', $r['status'])), $r['status'] === 'hired' ? 'enrolled' : (in_array($r['status'], ['disqualified', 'failed_assessment', 'declined', 'withdrawn'], true) ? 'muted' : 'processing')),
                   'updated' => $r['updated_at']];
    }
    return ['cols' => ['app' => ['Applicant no.', 'link'], 'name' => ['Applicant', 'text'], 'position' => ['Position', 'text'], 'dept' => ['Department', 'text'], 'req' => ['Requisition', 'text'],
                       'applied' => ['Applied', 'date'], 'source' => ['Source', 'text'], 'status' => ['Status', 'chip'], 'updated' => ['Last update', 'datetime']],
            'rows' => $rows, 'totals' => ['app' => count($rows) . ' application(s)']];
}

function rpt_rc_cost(array $f): array
{
    rp_schema();
    [$w, $p] = rp_req_scope($f);
    $p = array_merge([$f['from'], $f['to']], $p);
    $rows = [];
    foreach (db_rows("SELECT r.id, r.requisition_no, pos.title, ou.name AS dept, SUM(c.amount) cost, COUNT(c.id) n_lines,
                             (SELECT COUNT(*) FROM applications a WHERE a.requisition_id = r.id AND a.status = 'hired') hires
                      FROM job_requisitions r JOIN recruitment_costs c ON c.requisition_id = r.id AND c.cost_date BETWEEN ? AND ?
                      JOIN positions pos ON pos.id = r.position_id LEFT JOIN org_units ou ON ou.id = r.department_id
                      WHERE $w GROUP BY r.id, r.requisition_no, pos.title, ou.name ORDER BY cost DESC", $p) as $r) {
        $rows[] = ['req' => ['text' => $r['requisition_no'], 'href' => 'recruitment.php?req=' . (int) $r['id'] . '#costs'], 'position' => $r['title'], 'dept' => (string) $r['dept'],
                   'cost' => round((float) $r['cost'], 2), 'hires' => (int) $r['hires'], 'cph' => (int) $r['hires'] ? round((float) $r['cost'] / (int) $r['hires'], 2) : null];
    }
    $tc = array_sum(array_column($rows, 'cost')); $th = array_sum(array_column($rows, 'hires'));
    return ['cols' => ['req' => ['Requisition', 'link'], 'position' => ['Position', 'text'], 'dept' => ['Department', 'text'], 'cost' => ['Recruitment cost', 'money'], 'hires' => ['Hires', 'num'], 'cph' => ['Cost per hire', 'money']],
            'rows' => $rows, 'totals' => ['req' => 'Total', 'cost' => round($tc, 2), 'hires' => $th, 'cph' => $th ? round($tc / $th, 2) : null],
            'note' => 'Costs dated in the period, recorded on each requisition (Recruitment → requisition → Recruitment costs).'];
}

// ------------------------------------------------------------------ performance reports

function rpt_pf_evals(array $f): array
{
    [$w, $p] = rp_emp_where($f);
    $p = array_merge($p, [$f['from'], $f['to']]);
    if (!empty($f['status'])) { $w .= ' AND v.status = ?'; $p[] = $f['status']; }
    $rows = [];
    $tone = ['upcoming' => 'muted', 'pending' => 'processing', 'overdue' => 'deleted', 'submitted' => 'ready', 'reviewed' => 'enrolled', 'approved' => 'enrolled', 'cancelled' => 'muted'];
    foreach (db_rows("SELECT v.*, e.employee_no, e.first_name, e.last_name, e.id AS employee_id, ou.name AS dept, CONCAT(ev.first_name, ' ', ev.last_name) AS evaluator
                      FROM evaluations v JOIN employees e ON e.id = v.employee_id LEFT JOIN org_units ou ON ou.id = e.org_unit_id LEFT JOIN employees ev ON ev.id = v.evaluator_id
                      WHERE $w AND v.due_date BETWEEN ? AND ? ORDER BY v.due_date", $p) as $r) {
        $rows[] = rp_emp_cells($r) + ['type' => ucwords(str_replace(['_', 'probationary 3rd', 'probationary 5th'], [' ', 'Probationary 3rd month', 'Probationary 5th month'], $r['evaluation_type'])),
                  'period' => (string) $r['period_label'], 'due' => $r['due_date'], 'evaluator' => (string) $r['evaluator'], 'rating' => $r['overall_rating'] !== null ? (float) $r['overall_rating'] : null,
                  'rec' => ucwords(str_replace('_', ' ', (string) $r['recommendation'])), 'status' => rp_chip(ucfirst($r['status']), $tone[$r['status']] ?? 'muted'),
                  'ack' => $r['employee_acknowledged_at'] ? substr($r['employee_acknowledged_at'], 0, 10) : null];
    }
    return ['cols' => RP_EMP_COLS + ['type' => ['Evaluation', 'text'], 'period' => ['Period', 'text'], 'due' => ['Due', 'date'], 'evaluator' => ['Evaluator', 'text'], 'rating' => ['Rating', 'dec'],
                                     'rec' => ['Recommendation', 'text'], 'status' => ['Status', 'chip'], 'ack' => ['Acknowledged', 'date']],
            'rows' => $rows, 'totals' => ['no' => count($rows) . ' evaluation(s)']];
}

function rpt_pf_summary(array $f): array
{
    [$w, $p] = rp_emp_where($f);
    $y = (string) (int) $f['year'];
    $emps = db_rows("SELECT e.*, ou.name AS dept, p.title AS position FROM employees e LEFT JOIN org_units ou ON ou.id = e.org_unit_id LEFT JOIN positions p ON p.id = e.position_id
                     WHERE $w AND e.employment_status IN ('active','on_leave') ORDER BY e.last_name, e.first_name", $p);
    if (!$emps) return ['cols' => [], 'rows' => []];
    $ids = array_map(fn ($e) => (int) $e['id'], $emps);
    $kpi = []; $rev = []; $ev = [];
    foreach (db_rows('SELECT employee_id, COUNT(*) n, SUM(weight) w, SUM(score * weight) / NULLIF(SUM(IF(score IS NULL, 0, weight)), 0) s FROM kpis WHERE cycle = ? AND employee_id IN (' . db_in(count($ids)) . ') GROUP BY employee_id', array_merge([$y], $ids)) as $r) $kpi[(int) $r['employee_id']] = $r;
    foreach (db_rows("SELECT employee_id, phase, rating, status FROM performance_reviews WHERE cycle = ? AND status IN ('submitted','acknowledged') AND employee_id IN (" . db_in(count($ids)) . ") ORDER BY FIELD(phase,'goal_setting','q1','mid_year','q3','year_end')", array_merge([$y], $ids)) as $r) $rev[(int) $r['employee_id']] = $r;
    foreach (db_rows("SELECT employee_id, AVG(overall_rating) avg, COUNT(*) n FROM evaluations WHERE overall_rating IS NOT NULL AND YEAR(due_date) = ? AND employee_id IN (" . db_in(count($ids)) . ') GROUP BY employee_id', array_merge([(int) $y], $ids)) as $r) $ev[(int) $r['employee_id']] = $r;
    $rows = [];
    foreach ($emps as $e) {
        $k = $kpi[(int) $e['id']] ?? null; $r = $rev[(int) $e['id']] ?? null; $x = $ev[(int) $e['id']] ?? null;
        $rows[] = rp_emp_cells($e + ['employee_id' => $e['id']]) + ['position' => (string) $e['position'], 'kpis' => (int) ($k['n'] ?? 0), 'kpi_score' => $k && $k['s'] !== null ? round((float) $k['s'], 1) : null,
                  'review' => $r ? (PERF_PHASES[$r['phase']] ?? $r['phase']) : '', 'rating' => $r && $r['rating'] ? (int) $r['rating'] . ' · ' . (PERF_RATINGS[(int) $r['rating']] ?? '') : '',
                  'eval_avg' => $x ? round((float) $x['avg'], 2) : null, 'evals' => (int) ($x['n'] ?? 0)];
    }
    return ['cols' => RP_EMP_COLS + ['position' => ['Position', 'text'], 'kpis' => ['KPIs', 'num'], 'kpi_score' => ['Weighted KPI score %', 'dec'], 'review' => ['Latest review', 'text'],
                                     'rating' => ['Review rating', 'text'], 'eval_avg' => ['Evaluation rating (avg)', 'dec'], 'evals' => ['Evaluations', 'num']],
            'rows' => $rows, 'note' => "Cycle $y."];
}

function rpt_pf_needs(array $f): array
{
    [$w, $p] = rp_emp_where($f);
    if (!empty($f['status'])) { $w .= ' AND n.status = ?'; $p[] = $f['status']; }
    $rows = [];
    foreach (db_rows("SELECT n.*, e.employee_no, e.first_name, e.last_name, e.id AS employee_id, ou.name AS dept, t.title FROM training_needs n JOIN employees e ON e.id = n.employee_id
                      LEFT JOIN org_units ou ON ou.id = e.org_unit_id LEFT JOIN trainings t ON t.id = n.training_id WHERE $w ORDER BY FIELD(n.status,'open','scheduled','completed','cancelled'), n.target_date", $p) as $r) {
        $late = in_array($r['status'], ['open', 'scheduled'], true) && $r['target_date'] && $r['target_date'] < date('Y-m-d');
        $rows[] = rp_emp_cells($r) + ['gap' => $r['skill_gap'], 'training' => (string) $r['title'], 'priority' => rp_chip(ucfirst($r['priority']), NEED_PRIORITY[$r['priority']][1] ?? 'muted'),
                  'target' => $r['target_date'], 'status' => rp_chip(($late ? 'Overdue · ' : '') . ucfirst($r['status']), $late ? 'deleted' : (NEED_STATUS[$r['status']][1] ?? 'muted'))];
    }
    return ['cols' => RP_EMP_COLS + ['gap' => ['Identified skill gap', 'text'], 'training' => ['Required training', 'text'], 'priority' => ['Priority', 'chip'], 'target' => ['Target date', 'date'], 'status' => ['Status', 'chip']],
            'rows' => $rows, 'totals' => ['no' => count($rows) . ' need(s)']];
}

function rpt_pf_kpi(array $f): array
{
    [$w, $p] = rp_emp_where($f);
    $p[] = (string) (int) $f['year'];
    $rows = [];
    foreach (db_rows("SELECT k.*, e.employee_no, e.first_name, e.last_name, e.id AS employee_id, ou.name AS dept FROM kpis k JOIN employees e ON e.id = k.employee_id
                      LEFT JOIN org_units ou ON ou.id = e.org_unit_id WHERE $w AND k.cycle = ? ORDER BY e.last_name, e.first_name, k.weight DESC", $p) as $r) {
        $s = $r['score'] !== null ? (float) $r['score'] : null;
        $rows[] = rp_emp_cells($r) + ['kpi' => $r['name'], 'target' => $r['target'] !== null ? (float) $r['target'] : null, 'actual' => $r['actual'] !== null ? (float) $r['actual'] : null,
                  'unit' => (string) $r['unit'], 'weight' => (float) $r['weight'], 'score' => $s, 'weighted' => $s !== null ? round($s * (float) $r['weight'] / 100, 2) : null,
                  'result' => $s === null ? rp_chip('No actual yet', 'muted') : ($s >= 100 ? rp_chip('Met', 'enrolled') : ($s >= 80 ? rp_chip('Partly met', 'consent') : rp_chip('Not met', 'deleted')))];
    }
    return ['cols' => RP_EMP_COLS + ['kpi' => ['KPI', 'text'], 'target' => ['Target', 'dec'], 'actual' => ['Actual', 'dec'], 'unit' => ['Unit', 'text'], 'weight' => ['Weight %', 'dec'],
                                     'score' => ['Score %', 'dec'], 'weighted' => ['Weighted', 'dec'], 'result' => ['Result', 'chip']],
            'rows' => $rows, 'totals' => ['no' => count($rows) . ' KPI(s)'], 'note' => 'Cycle ' . (int) $f['year'] . '.'];
}

// ------------------------------------------------------------------ compliance reports

function rp_doc_rows(array $f, string $cond, array $cp): array
{
    [$w, $p] = rp_emp_where($f);
    $rows = [];
    foreach (db_rows("SELECT d.id, d.title, d.expiry_date, d.status, c.name AS category, e.employee_no, e.first_name, e.last_name, e.id AS employee_id, ou.name AS dept
                      FROM employee_documents d JOIN employees e ON e.id = d.employee_id LEFT JOIN document_categories c ON c.id = d.category_id LEFT JOIN org_units ou ON ou.id = e.org_unit_id
                      WHERE $w AND d.deleted_at IS NULL AND e.employment_status IN ('active','on_leave') AND d.expiry_date IS NOT NULL AND $cond", array_merge($p, $cp)) as $r) {
        $rows[] = ['expiry' => $r['expiry_date']] + rp_emp_cells($r) + ['kind' => 'Document', 'item' => $r['title'], 'category' => (string) $r['category']];
    }
    foreach (db_rows("SELECT g.id_type, g.expiry_date, e.employee_no, e.first_name, e.last_name, e.id AS employee_id, ou.name AS dept FROM employee_government_ids g JOIN employees e ON e.id = g.employee_id
                      LEFT JOIN org_units ou ON ou.id = e.org_unit_id WHERE $w AND e.employment_status IN ('active','on_leave') AND g.expiry_date IS NOT NULL AND " . str_replace('d.expiry_date', 'g.expiry_date', $cond), array_merge($p, $cp)) as $r) {
        $rows[] = ['expiry' => $r['expiry_date']] + rp_emp_cells($r) + ['kind' => 'Government ID', 'item' => strtoupper(str_replace('_', ' ', $r['id_type'])), 'category' => 'Government IDs'];
    }
    usort($rows, fn ($a, $b) => strcmp($a['expiry'], $b['expiry']));
    foreach ($rows as &$r) {
        $d = (int) floor((strtotime($r['expiry']) - strtotime(date('Y-m-d'))) / 86400);
        $r['left'] = $d;
        $r['state'] = $d < 0 ? rp_chip('Expired ' . abs($d) . ' day(s) ago', 'deleted') : ($d <= 30 ? rp_chip("In $d day(s)", 'consent') : rp_chip("In $d day(s)", 'processing'));
    }
    return $rows;
}

const RP_DOC_COLS = ['expiry' => ['Expiry date', 'date'], 'no' => ['Employee ID', 'text'], 'name' => ['Employee', 'link'], 'dept' => ['Department', 'text'],
                     'kind' => ['Kind', 'text'], 'item' => ['Document / ID', 'text'], 'category' => ['Category', 'text'], 'state' => ['Status', 'chip']];

function rpt_cp_expiring(array $f): array
{
    $rows = rp_doc_rows($f, 'd.expiry_date BETWEEN CURDATE() AND CURDATE() + INTERVAL ? DAY', [(int) $f['days']]);
    return ['cols' => RP_DOC_COLS, 'rows' => $rows, 'totals' => ['expiry' => count($rows) . ' item(s)'], 'note' => 'Expiring within ' . (int) $f['days'] . ' days.'];
}

function rpt_cp_expired(array $f): array
{
    $rows = rp_doc_rows($f, 'd.expiry_date < CURDATE()', []);
    return ['cols' => RP_DOC_COLS, 'rows' => $rows, 'totals' => ['expiry' => count($rows) . ' expired item(s)'], 'note' => 'Active employees only.'];
}

function rpt_cp_contracts(array $f): array
{
    [$w, $p] = rp_emp_where($f);
    $p[] = (int) $f['days'];
    $types = rp_type_names();
    $rows = [];
    foreach (db_rows("SELECT c.*, e.employee_no, e.first_name, e.last_name, e.id AS employee_id, e.employment_type AS etype, ou.name AS dept, pos.title FROM employment_contracts c JOIN employees e ON e.id = c.employee_id
                      LEFT JOIN org_units ou ON ou.id = e.org_unit_id LEFT JOIN positions pos ON pos.id = c.position_id
                      WHERE $w AND e.employment_status IN ('active','on_leave') AND c.end_date IS NOT NULL
                        AND c.status IN ('active','approved','signed','expiring','expired') AND c.end_date <= CURDATE() + INTERVAL ? DAY
                        AND NOT EXISTS (SELECT 1 FROM employment_contracts n WHERE n.renewed_from_id = c.id)
                      ORDER BY c.end_date", $p) as $r) {
        $d = (int) floor((strtotime($r['end_date']) - strtotime(date('Y-m-d'))) / 86400);
        $rows[] = ['end' => $r['end_date']] + rp_emp_cells($r) + ['contract' => $r['contract_no'], 'type' => $types[$r['etype']] ?? $r['etype'], 'position' => (string) $r['title'], 'start' => $r['start_date'],
                  'state' => $d < 0 ? rp_chip('Expired ' . abs($d) . ' day(s) ago', 'deleted') : rp_chip("Ends in $d day(s)", $d <= 15 ? 'consent' : 'processing')];
    }
    return ['cols' => ['end' => ['End date', 'date']] + RP_EMP_COLS + ['contract' => ['Contract no.', 'text'], 'type' => ['Employment type', 'text'], 'position' => ['Position', 'text'], 'start' => ['Start date', 'date'], 'state' => ['Status', 'chip']],
            'rows' => $rows, 'totals' => ['end' => count($rows) . ' contract(s)'], 'note' => 'Ending within ' . (int) $f['days'] . ' days, and expired contracts that were not renewed.'];
}

function rpt_cp_medical(array $f): array
{
    [$w, $p] = rp_emp_where($f);
    $emps = db_rows("SELECT e.*, ou.name AS dept FROM employees e LEFT JOIN org_units ou ON ou.id = e.org_unit_id WHERE $w AND e.employment_status IN ('active','on_leave') ORDER BY e.last_name, e.first_name", $p);
    if (!$emps) return ['cols' => [], 'rows' => []];
    $ids = array_map(fn ($e) => (int) $e['id'], $emps);
    $latest = [];
    foreach (db_rows('SELECT m.employee_id, m.exam_type, m.exam_date, m.result, m.next_due_date FROM medical_exams m WHERE m.id IN (SELECT MAX(x.id) FROM medical_exams x WHERE x.employee_id IN (' . db_in(count($ids)) . ') GROUP BY x.employee_id, x.exam_type)', $ids) as $m) $latest[(int) $m['employee_id']][] = $m;
    $rows = [];
    foreach ($emps as $e) {
        foreach ($latest[(int) $e['id']] ?? [null] as $m) {
            if (!$m) { $rows[] = rp_emp_cells($e + ['employee_id' => $e['id']]) + ['exam' => '—', 'date' => null, 'result' => '', 'next' => null, 'state' => rp_chip('No examination on file', 'consent')]; continue; }
            $d = $m['next_due_date'] ? (int) floor((strtotime($m['next_due_date']) - strtotime(date('Y-m-d'))) / 86400) : null;
            $rows[] = rp_emp_cells($e + ['employee_id' => $e['id']]) + ['exam' => ucwords(str_replace('_', ' ', $m['exam_type'])), 'date' => $m['exam_date'], 'result' => ucwords(str_replace('_', ' ', $m['result'])),
                      'next' => $m['next_due_date'], 'state' => $d === null ? rp_chip('No next due date', 'muted') : ($d < 0 ? rp_chip('Overdue ' . abs($d) . ' day(s)', 'deleted') : ($d <= 30 ? rp_chip("Due in $d day(s)", 'consent') : rp_chip('Up to date', 'enrolled')))];
        }
    }
    return ['cols' => RP_EMP_COLS + ['exam' => ['Examination', 'text'], 'date' => ['Last exam', 'date'], 'result' => ['Result', 'text'], 'next' => ['Next due', 'date'], 'state' => ['Status', 'chip']],
            'rows' => $rows, 'note' => 'Latest examination per type. Findings are confidential and are never included in reports.'];
}

function rpt_cp_training(array $f): array
{
    [$w, $p] = rp_emp_where($f);
    $rows = [];
    foreach (db_rows("SELECT et.*, t.title, t.is_mandatory, e.employee_no, e.first_name, e.last_name, e.id AS employee_id, ou.name AS dept FROM employee_trainings et JOIN trainings t ON t.id = et.training_id
                      JOIN employees e ON e.id = et.employee_id LEFT JOIN org_units ou ON ou.id = e.org_unit_id
                      WHERE $w AND e.employment_status IN ('active','on_leave') AND et.status = 'completed' AND et.expiry_date IS NOT NULL
                        AND NOT EXISTS (SELECT 1 FROM employee_trainings n WHERE n.employee_id = et.employee_id AND n.training_id = et.training_id AND n.status = 'completed' AND n.expiry_date > et.expiry_date)
                      ORDER BY et.expiry_date", $p) as $r) {
        $d = (int) floor((strtotime($r['expiry_date']) - strtotime(date('Y-m-d'))) / 86400);
        $rows[] = rp_emp_cells($r) + ['training' => $r['title'] . ((int) $r['is_mandatory'] ? ' (mandatory)' : ''), 'completed' => $r['date_to'] ?? $r['date_from'], 'expiry' => $r['expiry_date'],
                  'cert' => $r['certificate_document_id'] ? 'On file' : 'Missing', 'state' => $d < 0 ? rp_chip('Expired', 'deleted') : ($d <= (int) $f['days'] ? rp_chip("Expires in $d day(s)", 'consent') : rp_chip('Valid', 'enrolled'))];
    }
    foreach (db_rows("SELECT t.title, e.employee_no, e.first_name, e.last_name, e.id AS employee_id, ou.name AS dept FROM trainings t JOIN employees e ON e.company_id = t.company_id
                      LEFT JOIN org_units ou ON ou.id = e.org_unit_id WHERE $w AND e.employment_status IN ('active','on_leave') AND t.is_mandatory = 1
                        AND NOT EXISTS (SELECT 1 FROM employee_trainings et WHERE et.training_id = t.id AND et.employee_id = e.id AND et.status = 'completed' AND (et.expiry_date IS NULL OR et.expiry_date >= CURDATE()))", $p) as $r) {
        $rows[] = rp_emp_cells($r) + ['training' => $r['title'] . ' (mandatory)', 'completed' => null, 'expiry' => null, 'cert' => '—', 'state' => rp_chip('Mandatory training not completed', 'deleted')];
    }
    return ['cols' => RP_EMP_COLS + ['training' => ['Training', 'text'], 'completed' => ['Completed', 'date'], 'expiry' => ['Certificate expiry', 'date'], 'cert' => ['Certificate', 'text'], 'state' => ['Status', 'chip']],
            'rows' => $rows, 'totals' => ['no' => count($rows) . ' line(s)']];
}

/** 201-file requirements: master list of the company (requirements) and each employee's status (employee_requirements). */
function req_master(int $companyId): array
{
    return db_rows('SELECT * FROM requirements WHERE company_id = ? ORDER BY category, name', [$companyId]);
}

/**
 * Requirements that apply to an employee (requirement matrix): active requirements of the company that are linked to no position
 * (everyone) or to the employee's position. Each row has is_required (Required / Optional).
 */
function req_master_for(array $emp): array
{
    rp_schema();
    return db_rows('SELECT r.* FROM requirements r WHERE r.company_id = ? AND r.is_active = 1
                    AND (NOT EXISTS (SELECT 1 FROM requirement_positions x WHERE x.requirement_id = r.id)
                         OR EXISTS (SELECT 1 FROM requirement_positions x WHERE x.requirement_id = r.id AND x.position_id = ?))
                    ORDER BY r.is_required DESC, r.category, r.name', [(int) $emp['company_id'], (int) ($emp['position_id'] ?? 0)]);
}

function req_seed(int $companyId): void
{
    if (db_value('SELECT 1 FROM requirements WHERE company_id = ? LIMIT 1', [$companyId])) return;
    $list = [['PSA birth certificate', 'Personal', 0, null], ['NBI clearance', 'Clearances', 1, 12], ['Barangay clearance', 'Clearances', 1, 6], ['Police clearance', 'Clearances', 1, 6],
             ['Diploma / transcript of records', 'Education', 0, null], ['Certificate of employment (previous employer)', 'Employment', 0, null],
             ['BIR Form 2316 (previous employer)', 'Government', 0, null], ['SSS E-1 / number slip', 'Government', 0, null], ['PhilHealth member data record', 'Government', 0, null],
             ['Pag-IBIG MDF', 'Government', 0, null], ['TIN (BIR 1902 / 1905)', 'Government', 0, null], ['2x2 ID pictures', 'Personal', 0, null], ['Pre-employment medical certificate', 'Medical', 1, 12]];
    foreach ($list as [$n, $c, $exp, $m]) db_exec('INSERT INTO requirements (company_id, name, category, has_expiry, validity_months) VALUES (?, ?, ?, ?, ?)', [$companyId, $n, $c, $exp, $m]);
}

/** Latest status per requirement for employees: [employee_id][requirement_id] => row */
function req_status_map(array $employeeIds): array
{
    if (!$employeeIds) return [];
    $out = [];
    foreach (db_rows('SELECT er.* FROM employee_requirements er WHERE er.employee_id IN (' . db_in(count($employeeIds)) . ') AND er.id IN (SELECT MAX(x.id) FROM employee_requirements x WHERE x.employee_id = er.employee_id GROUP BY x.requirement_id)', array_values($employeeIds)) as $r) {
        if ($r['status'] === 'verified' && $r['expiry_date'] && $r['expiry_date'] < date('Y-m-d')) $r['status'] = 'expired';
        $out[(int) $r['employee_id']][(int) $r['requirement_id']] = $r;
    }
    return $out;
}

function rpt_cp_reqs(array $f): array
{
    [$w, $p] = rp_emp_where($f);
    $emps = db_rows("SELECT e.*, ou.name AS dept FROM employees e LEFT JOIN org_units ou ON ou.id = e.org_unit_id WHERE $w AND e.employment_status IN ('active','on_leave') ORDER BY e.last_name, e.first_name", $p);
    $masters = [];
    $map = req_status_map(array_map(fn ($e) => (int) $e['id'], $emps));
    $rows = [];
    foreach ($emps as $e) {
        $list = array_values(array_filter(req_master_for($e), fn ($m) => (int) $m['is_required']));
        $req = count($list);
        $ver = 0; $sub = 0; $missing = []; $exp = 0;
        foreach ($list as $m) {
            $s = $map[(int) $e['id']][(int) $m['id']]['status'] ?? 'pending';
            if ($s === 'expiring') $exp++;
            if (in_array($s, ['verified', 'expiring'], true)) $ver++;
            elseif (in_array($s, ['submitted', 'for_verification'], true)) $sub++;
            else $missing[] = $m['name'] . ($s === 'expired' ? ' (expired)' : ($s === 'rejected' ? ' (rejected)' : ''));
        }
        $pct = $req ? round($ver / $req * 100) : 0;
        $rows[] = rp_emp_cells($e + ['employee_id' => $e['id']]) + ['required' => $req, 'verified' => $ver, 'submitted' => $sub, 'missing' => count($missing), 'expiring' => $exp, 'pct' => $pct,
                  'list' => ['text' => $missing ? implode(', ', array_slice($missing, 0, 4)) . (count($missing) > 4 ? ' …' : '') : 'Complete', 'href' => 'requirements.php?employee=' . (int) $e['id']]];
    }
    return ['cols' => RP_EMP_COLS + ['required' => ['Required', 'num'], 'verified' => ['Verified', 'num'], 'submitted' => ['Waiting for verification', 'num'], 'missing' => ['Missing', 'num'], 'expiring' => ['Expiring', 'num'], 'pct' => ['Complete', 'pct'], 'list' => ['Missing requirements', 'link']],
            'rows' => $rows, 'note' => 'Required items that apply to each employee\'s position (requirement matrix). Set them up in Employees → 201 requirements.'];
}

// ------------------------------------------------------------------ monitoring reports

function rpt_mn_cash(array $f): array
{
    [$w, $p] = rp_emp_where($f);
    $status = $f['status'] ?: 'active';
    $sw = $status === 'all' ? '' : ' AND l.status = ?';
    if ($status !== 'all') $p[] = $status;
    $rows = [];
    foreach (db_rows("SELECT l.*, e.employee_no, e.first_name, e.last_name, e.id AS employee_id, ou.name AS dept, (SELECT COALESCE(SUM(amount), 0) FROM loan_payments lp WHERE lp.loan_id = l.id) paid
                      FROM loans l JOIN employees e ON e.id = l.employee_id LEFT JOIN org_units ou ON ou.id = e.org_unit_id
                      WHERE $w AND l.loan_type IN ('cash_advance','salary_advance') $sw ORDER BY l.date_granted", $p) as $r) {
        $age = (int) floor((time() - strtotime($r['date_granted'])) / 86400);
        $over = $r['liquidation_due_date'] && $r['liquidation_due_date'] < date('Y-m-d') && $r['status'] === 'active' ? (int) floor((time() - strtotime($r['liquidation_due_date'])) / 86400) : 0;
        $bucket = $age <= 30 ? '0–30 days' : ($age <= 60 ? '31–60 days' : ($age <= 90 ? '61–90 days' : 'Over 90 days'));
        $rows[] = rp_emp_cells($r) + ['type' => LOAN_TYPES[$r['loan_type']] ?? $r['loan_type'], 'ref' => ['text' => $r['reference_no'] ?: '#' . $r['id'], 'href' => 'loans.php?id=' . (int) $r['id']],
                  'granted' => $r['date_granted'], 'principal' => (float) $r['principal'], 'paid' => round((float) $r['paid'], 2), 'balance' => (float) $r['balance'],
                  'liq' => $r['liquidation_due_date'], 'aging' => $bucket,
                  'state' => $over ? rp_chip("Liquidation overdue $over day(s)", 'deleted') : rp_chip(LOAN_STATUS[$r['status']][0] ?? $r['status'], LOAN_STATUS[$r['status']][1] ?? 'muted')];
    }
    return ['cols' => RP_EMP_COLS + ['type' => ['Type', 'text'], 'ref' => ['Reference', 'link'], 'granted' => ['Granted', 'date'], 'principal' => ['Amount', 'money'], 'paid' => ['Paid / liquidated', 'money'],
                                     'balance' => ['Balance', 'money'], 'liq' => ['Liquidation due', 'date'], 'aging' => ['Aging', 'text'], 'state' => ['Status', 'chip']],
            'rows' => $rows, 'totals' => ['no' => count($rows) . ' advance(s)', 'principal' => round(array_sum(array_column($rows, 'principal')), 2), 'paid' => round(array_sum(array_column($rows, 'paid')), 2), 'balance' => round(array_sum(array_column($rows, 'balance')), 2)]];
}

function rpt_mn_tracking(array $f): array
{
    $emps = rp_att_employees($f);
    $depts = rp_dept_names();
    $sites = [];
    foreach (db_rows('SELECT id, name FROM work_locations WHERE ' . company_filter('company_id')) as $s) $sites[(int) $s['id']] = $s['name'];
    $devs = [];
    foreach (db_rows('SELECT id, name FROM devices WHERE ' . company_filter('company_id')) as $d) $devs[(int) $d['id']] = $d['name'];
    $leave = att_leave_map(array_map(fn ($e) => (int) $e['id'], $emps), date('Y-m-d'), date('Y-m-d'));
    $rows = [];
    $now = time();
    foreach ($emps as $e) {
        $full = att_employee((int) $e['id']);
        if (!$full) continue;
        $ses = att_session($full, $now);
        $p = $ses['punches'];
        $last = $p ? end($p) : null;
        $sch = $ses['schedule'];
        $state = $p ? ATT_STATES[$ses['state']][0] : (isset($leave[(int) $e['id']][date('Y-m-d')]) ? 'On leave' : ($sch && $sch['rest'] ? 'Rest day' : ($sch && $sch['am_in'] && $now > strtotime($sch['am_in']) ? 'Not yet in (late)' : 'Not yet in')));
        $tone = $p ? (ATT_STATES[$ses['state']][1] ?? 'ready') : ($state === 'On leave' ? 'processing' : ($state === 'Rest day' ? 'muted' : ($state === 'Not yet in (late)' ? 'deleted' : 'consent')));
        $rows[] = ['no' => $e['employee_no'], 'name' => rp_emp_link($e + ['employee_id' => $e['id']]), 'dept' => $depts[(int) $e['org_unit_id']] ?? '',
                   'state' => rp_chip($state, $tone), 'schedule' => att_schedule_text($sch, true),
                   'last' => $last ? ATT_STEPS[array_key_last($p)]['label'] . ' · ' . date('g:i A', strtotime($last['punched_at'])) : '',
                   'site' => $last ? ($last['work_location_id'] ? ($sites[(int) $last['work_location_id']] ?? '') : ($last['latitude'] !== null ? 'Outside a work site' : 'No location')) : '',
                   'source' => $last ? ($last['device_id'] ? 'Kiosk · ' . ($devs[(int) $last['device_id']] ?? '') : 'Own device') : '',
                   'flag' => $last && $last['status'] === 'flagged' ? rp_chip('For review', 'deleted') : ($last ? rp_chip('OK', 'enrolled') : rp_chip('—', 'muted')),
                   'hours' => rp_hours($ses['calc']['total'])];
    }
    return ['cols' => RP_EMP_COLS + ['state' => ['Now', 'chip'], 'schedule' => ['Schedule', 'text'], 'last' => ['Last punch', 'text'], 'site' => ['Work site', 'text'], 'source' => ['Source', 'text'], 'flag' => ['Check', 'chip'], 'hours' => ['Hours today', 'dec']],
            'rows' => $rows, 'note' => 'As of ' . date('M j, Y g:i A') . '. Locations are shown as work-site names only; exact GPS coordinates stay in the attendance records.'];
}

function rpt_mn_senior(array $f): array
{
    [$w, $p] = rp_emp_where($f);
    $rows = [];
    foreach (db_rows("SELECT e.*, ou.name AS dept, pos.title FROM employees e LEFT JOIN org_units ou ON ou.id = e.org_unit_id LEFT JOIN positions pos ON pos.id = e.position_id
                      WHERE $w AND e.employment_status IN ('active','on_leave') AND e.birth_date IS NOT NULL AND e.birth_date <= CURDATE() - INTERVAL 55 YEAR ORDER BY e.birth_date", $p) as $e) {
        $age = (int) (new DateTime($e['birth_date']))->diff(new DateTime('today'))->y;
        $svc = $e['date_hired'] ? round((time() - strtotime($e['date_hired'])) / 31557600, 1) : 0;
        $tags = [];
        $key = 'approaching';
        if ($age >= 65) { $tags[] = 'Compulsory retirement age'; $key = 'compulsory'; }
        if ($age >= 60) $tags[] = 'Senior citizen';
        if ($age >= 60 && $svc >= 5 && $age < 65) { $tags[] = 'Optional retirement eligible'; $key = 'optional'; }
        elseif ($age >= 60 && $age < 65) $key = 'senior';
        if ($age < 60) $tags[] = 'Senior in ' . (60 - $age) . ' year(s)';
        if (!empty($f['tag']) && $f['tag'] !== $key && !($f['tag'] === 'senior' && $age >= 60)) continue;
        $sixty = date('Y-m-d', strtotime($e['birth_date'] . ' +60 years'));
        $sixtyFive = date('Y-m-d', strtotime($e['birth_date'] . ' +65 years'));
        $rows[] = rp_emp_cells($e + ['employee_id' => $e['id']]) + ['position' => (string) $e['title'], 'birth' => $e['birth_date'], 'age' => $age, 'service' => $svc,
                  'tags' => rp_chip(implode(' · ', $tags), $age >= 65 ? 'deleted' : ($age >= 60 ? 'consent' : 'processing')), 'at60' => $sixty, 'at65' => $sixtyFive];
    }
    return ['cols' => RP_EMP_COLS + ['position' => ['Position', 'text'], 'birth' => ['Birth date', 'date'], 'age' => ['Age', 'num'], 'service' => ['Years of service', 'dec'], 'tags' => ['Tags', 'chip'],
                                     'at60' => ['Turns 60', 'date'], 'at65' => ['Turns 65', 'date']],
            'rows' => $rows, 'totals' => ['no' => count($rows) . ' employee(s)'],
            'note' => 'Senior citizen: 60 and over (RA 9994). Retirement (RA 7641): optional at 60 with at least 5 years of service, compulsory at 65 — unless the company retirement plan says otherwise.'];
}
