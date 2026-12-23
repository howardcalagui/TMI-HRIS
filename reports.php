<?php
/**
 * reports.php — Administrator / HR Head: attendance reports for a period (up to 3 months), on screen, as CSV, or printed.
 *   ?type=summary    Attendance summary per employee (days present / absent / half day, late, undertime, hours, overtime)
 *   ?type=late       Late and undertime, day by day
 *   ?type=absences   Absences, half days and incomplete days (missing logs)
 *   ?type=overtime   Overtime rendered vs approved
 *   ?type=dtr        Daily Time Record per employee (printable, with signature lines)
 *   &from=&to=&dept=&employee=&export=csv
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/attendance_lib.php';

$user = require_login();
ensure_permissions();
require_permission('reports.view');
$db = db();

const REPORT_TYPES = [
    'summary'  => ['Attendance summary', 'Per employee: days present, absent and half days, late, undertime, regular and overtime hours.'],
    'late'     => ['Late and undertime', 'Every day with late or undertime minutes, with the times.'],
    'absences' => ['Absences and missing logs', 'Absent days, half days and days with a missing time-out.'],
    'overtime' => ['Overtime', 'Overtime rendered against the approved overtime requests.'],
    'dtr'      => ['Daily Time Record (DTR)', 'Printable time record per employee with AM / PM arrival and departure and signature lines.'],
];
$type = (string) ($_GET['type'] ?? 'summary');
if (!isset(REPORT_TYPES[$type])) $type = 'summary';
$from = valid_date($_GET['from'] ?? '') ?? date('Y-m-01');
$to = valid_date($_GET['to'] ?? '') ?? date('Y-m-d');
if ($to < $from) [$from, $to] = [$to, $from];
if ($to > date('Y-m-d')) $to = date('Y-m-d');
if ($from > $to) $from = $to;
$capped = (strtotime($to) - strtotime($from)) / 86400 > 92;
if ($capped) $to = date('Y-m-d', strtotime("$from +92 day"));
$dept = get_id('dept');
$empId = get_id('employee');

$all = att_employees(null);
$depts = [];
$ids = implode(',', array_map(fn ($e) => (int) $e['org_unit_id'], array_filter($all, fn ($e) => $e['org_unit_id']))) ?: '0';
foreach ($db->query("SELECT id, name FROM org_units WHERE id IN ($ids) ORDER BY name")->fetch_all(MYSQLI_ASSOC) as $d) $depts[(int) $d['id']] = $d['name'];
$empOpts = [];
foreach ($all as $e) $empOpts[(int) $e['id']] = $e['last_name'] . ', ' . $e['first_name'] . ' (' . $e['employee_no'] . ')';
$sel = array_values(array_filter($all, fn ($e) => (!$dept || (int) $e['org_unit_id'] === $dept) && (!$empId || (int) $e['id'] === $empId)));
$rows = att_days($sel, $from, $to, true);
usort($rows, fn ($a, $b) => [$a['last_name'], $a['first_name'], $a['work_date']] <=> [$b['last_name'], $b['first_name'], $b['work_date']]);
$h2 = fn (int $m) => number_format($m / 60, 2);
$t = fn (?array $p) => $p ? date('g:i A', strtotime($p['punched_at'])) : '';

// ------------------------------------------------------------------ build the report
$head = [];
$lines = [];
if ($type === 'summary') {
    $head = ['Employee ID', 'Employee', 'Scheduled days', 'Present', 'Absent', 'Half days', 'Incomplete', 'On leave', 'Late days', 'Late (min)', 'Undertime (min)', 'Regular hours', 'Overtime hours', 'Approved OT hours', 'Total hours'];
    $by = [];
    foreach ($rows as $r) {
        $k = $r['employee_id'];
        $by[$k] ??= ['id' => $r['employee_no'], 'name' => $r['last_name'] . ', ' . $r['first_name'], 'sched' => 0, 'present' => 0, 'absent' => 0, 'half' => 0, 'inc' => 0,
                     'leave' => 0, 'latedays' => 0, 'late' => 0, 'ut' => 0, 'reg' => 0, 'ot' => 0, 'otok' => 0, 'tot' => 0];
        $x = &$by[$k];
        if ($r['schedule'] && !$r['schedule']['rest']) $x['sched']++;
        if ($r['punches']) $x['present']++;
        $x['absent'] += (int) ($r['status'] === 'Absent');
        $x['half'] += (int) ($r['status'] === 'Half day');
        $x['inc'] += (int) ($r['status'] === 'Incomplete');
        $x['leave'] += (int) ($r['status'] === 'On leave');
        $x['latedays'] += (int) ($r['calc']['late'] > 0);
        $x['late'] += $r['calc']['late']; $x['ut'] += $r['calc']['undertime'];
        $x['reg'] += $r['calc']['regular']; $x['ot'] += $r['calc']['ot']; $x['otok'] += $r['overtime_minutes']; $x['tot'] += $r['calc']['total'];
        unset($x);
    }
    foreach ($by as $x) $lines[] = [$x['id'], $x['name'], $x['sched'], $x['present'], $x['absent'], $x['half'], $x['inc'], $x['leave'], $x['latedays'], $x['late'], $x['ut'],
                                    $h2($x['reg']), $h2($x['ot']), $h2($x['otok']), $h2($x['tot'])];
} elseif ($type === 'late') {
    $head = ['Date', 'Employee ID', 'Employee', 'Schedule', 'AM In', 'AM Out', 'PM In', 'PM Out', 'Late AM', 'Late PM', 'Undertime AM', 'Undertime PM', 'Status'];
    foreach ($rows as $r) {
        $c = $r['calc'];
        if (!$c['late'] && !$c['undertime']) continue;
        $p = $r['punches'];
        $lines[] = [$r['work_date'], $r['employee_no'], $r['last_name'] . ', ' . $r['first_name'], att_schedule_text($r['schedule'], true),
                    $t($p[1] ?? null), $t($p[2] ?? null), $t($p[3] ?? null), $t($p[4] ?? null), $c['late_am'], $c['late_pm'], $c['ut_am'], $c['ut_pm'], $r['status']];
    }
} elseif ($type === 'absences') {
    $head = ['Date', 'Employee ID', 'Employee', 'Schedule', 'Status', 'Details'];
    foreach ($rows as $r) {
        if (!in_array($r['status'], ['Absent', 'Half day', 'Incomplete'], true)) continue;
        $d = match ($r['status']) {
            'Half day' => 'No ' . strtoupper((string) $r['calc']['half']) . ' punches',
            'Incomplete' => 'Missing time-out',
            default => 'No punches on a working day',
        };
        $lines[] = [$r['work_date'], $r['employee_no'], $r['last_name'] . ', ' . $r['first_name'], att_schedule_text($r['schedule'], true), $r['status'], $d];
    }
} elseif ($type === 'overtime') {
    $head = ['Date', 'Employee ID', 'Employee', 'OT In', 'OT Out', 'Rendered (h)', 'Approved (h)', 'Not approved (h)'];
    foreach ($rows as $r) {
        $c = $r['calc'];
        if (!$c['ot']) continue;
        $p = $r['punches'];
        $lines[] = [$r['work_date'], $r['employee_no'], $r['last_name'] . ', ' . $r['first_name'], $t($p[5] ?? null), $t($p[6] ?? null),
                    $h2($c['ot']), $h2($r['overtime_minutes']), $h2(max(0, $c['ot'] - $r['overtime_minutes']))];
    }
}

if (($_GET['export'] ?? '') === 'csv' && $type !== 'dtr') {
    audit(null, (int) $user['id'], 'reports', 0, 'report_export', ['type' => $type, 'from' => $from, 'to' => $to, 'rows' => count($lines)]);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $type . '-report_' . $from . '_to_' . $to . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $head);
    foreach ($lines as $l) fputcsv($out, array_map('csv_safe', $l));   // no spreadsheet formulas
    fclose($out);
    exit;
}

$q = fn (array $o) => 'reports.php?' . http_build_query(array_filter(array_merge(['type' => $type, 'from' => $from, 'to' => $to, 'dept' => $dept, 'employee' => $empId], $o), fn ($v) => $v !== null && $v !== ''));
$company = $db->query('SELECT name FROM companies WHERE ' . company_filter('id') . ' ORDER BY id LIMIT 1')->fetch_row()[0] ?? '';
layout_start('Reports', 'reports');
?>
<section class="page-head no-print"><div>
  <h1>Reports</h1>
  <p class="muted"><?= e(REPORT_TYPES[$type][1]) ?></p></div>
  <div class="page-actions">
    <?php if ($type !== 'dtr'): ?><a class="btn btn--ghost" href="<?= e($q(['export' => 'csv'])) ?>" data-no-icon><?= icon('download') ?>Export CSV</a><?php endif; ?>
    <button type="button" class="btn btn--primary" onclick="window.print()" data-no-icon><?= icon('printer') ?>Print / PDF</button></div>
</section>
<nav class="report-types no-print" aria-label="Report type">
  <?php foreach (REPORT_TYPES as $k => [$label]): ?><a href="<?= e($q(['type' => $k])) ?>"<?= $k === $type ? ' aria-current="page"' : '' ?>><?= e($label) ?></a><?php endforeach; ?>
</nav>
<section class="panel no-print">
  <form method="get" action="reports.php" class="filters filters--wrap">
    <input type="hidden" name="type" value="<?= e($type) ?>">
    <label class="field"><span class="field__label">From</span><input class="input" type="date" name="from" value="<?= e($from) ?>" max="<?= date('Y-m-d') ?>"></label>
    <label class="field"><span class="field__label">To</span><input class="input" type="date" name="to" value="<?= e($to) ?>" max="<?= date('Y-m-d') ?>"></label>
    <?php if ($depts): ?><label class="field"><span class="field__label">Department</span><select class="input" name="dept"><?= ui_options($depts, $dept ?? '', 'All') ?></select></label><?php endif; ?>
    <label class="field"><span class="field__label">Employee</span><select class="input" name="employee"><?= ui_options($empOpts, $empId ?? '', 'All') ?></select></label>
    <div class="filters__go"><button class="btn btn--primary" type="submit" data-no-icon><?= icon('filter') ?>Generate</button></div>
  </form>
  <p class="field__hint">Quick ranges:
    <a href="<?= e($q(['from' => date('Y-m-d'), 'to' => date('Y-m-d')])) ?>">Today</a> ·
    <a href="<?= e($q(['from' => date('Y-m-d', strtotime('monday this week')), 'to' => date('Y-m-d')])) ?>">This week</a> ·
    <a href="<?= e($q(['from' => date('Y-m-01'), 'to' => date('Y-m-d')])) ?>">This month</a> ·
    <a href="<?= e($q(['from' => date('Y-m-01', strtotime('first day of last month')), 'to' => date('Y-m-t', strtotime('first day of last month'))])) ?>">Last month</a> ·
    <a href="<?= e($q(['from' => date('Y-m-01'), 'to' => min(date('Y-m-15'), date('Y-m-d'))])) ?>">1st cut-off (1–15)</a> ·
    <a href="<?= e($q(['from' => date('Y-m-16', strtotime(date('d') > 15 ? 'now' : 'first day of last month')), 'to' => min(date('Y-m-t', strtotime(date('d') > 15 ? 'now' : 'first day of last month')), date('Y-m-d'))])) ?>">2nd cut-off (16–end)</a></p>
  <?php if ($capped): ?><p class="note note--warn"><?= icon('info') ?>At most 3 months at a time — the report ends on <?= e(fmt_date($to)) ?>.</p><?php endif; ?>
</section>

<?php if ($type === 'dtr'):
    $byEmp = [];
    foreach ($rows as $r) $byEmp[$r['employee_id']][] = $r;
    if (!$byEmp): ?><section class="panel"><p class="empty">No records for these filters.</p></section><?php endif;
    foreach ($byEmp as $eid => $days):
        $f = $days[0]; $sum = ['reg' => 0, 'ot' => 0, 'late' => 0, 'ut' => 0];
        foreach ($days as $d) { $sum['reg'] += $d['calc']['regular']; $sum['ot'] += $d['calc']['ot']; $sum['late'] += $d['calc']['late']; $sum['ut'] += $d['calc']['undertime']; } ?>
  <article class="panel dtr">
    <header class="dtr__head"><strong><?= e($company) ?></strong><h2>Daily Time Record</h2>
      <p><?= e($f['last_name'] . ', ' . $f['first_name']) ?> · <?= e($f['employee_no']) ?></p><p class="muted">For <?= e(fmt_date($from, 'F j')) ?> – <?= e(fmt_date($to, 'F j, Y')) ?></p></header>
    <div class="table-wrap"><table class="memo__table dtr__table">
      <thead><tr><th scope="col" rowspan="2">Day</th><th scope="colgroup" colspan="2">A.M.</th><th scope="colgroup" colspan="2">P.M.</th><th scope="colgroup" colspan="2">Overtime</th>
        <th scope="col" rowspan="2" class="num">Late</th><th scope="col" rowspan="2" class="num">Under-time</th><th scope="col" rowspan="2" class="num">Hours</th><th scope="col" rowspan="2">Remarks</th></tr>
        <tr><th scope="col">Arrival</th><th scope="col">Departure</th><th scope="col">Arrival</th><th scope="col">Departure</th><th scope="col">In</th><th scope="col">Out</th></tr></thead>
      <tbody>
      <?php foreach ($days as $d): $p = $d['punches']; $c = $d['calc']; ?>
        <tr><td class="nowrap"><?= e(date('D j', strtotime($d['work_date']))) ?></td>
          <td><?= e($t($p[1] ?? null)) ?></td><td><?= e($t($p[2] ?? null)) ?></td><td><?= e($t($p[3] ?? null)) ?></td><td><?= e($t($p[4] ?? null)) ?></td>
          <td><?= e($t($p[5] ?? null)) ?></td><td><?= e($t($p[6] ?? null)) ?></td>
          <td class="num"><?= $c['late'] ?: '' ?></td><td class="num"><?= $c['undertime'] ?: '' ?></td><td class="num"><?= $c['total'] ? e($h2($c['total'])) : '' ?></td>
          <td class="small"><?= in_array($d['status'], ['Present', 'Complete', 'In progress'], true) ? '' : e($d['status']) ?></td></tr>
      <?php endforeach; ?>
      </tbody>
      <tfoot><tr><th scope="row" colspan="7">Total</th><td class="num"><?= $sum['late'] ?></td><td class="num"><?= $sum['ut'] ?></td><td class="num"><?= e($h2($sum['reg'] + $sum['ot'])) ?></td><td class="small">Reg <?= e($h2($sum['reg'])) ?> · OT <?= e($h2($sum['ot'])) ?></td></tr></tfoot>
    </table></div>
    <p class="small dtr__cert">I certify on my honor that the above is a true and correct report of the hours of work performed, record of which was made daily at the time of arrival and departure from office.</p>
    <footer class="memo__sign"><div><span class="memo__line"></span><span>Employee signature</span></div><div><span class="memo__line"></span><span>Verified by (In-charge / HR)</span></div></footer>
  </article>
<?php endforeach; else: ?>
<section class="panel report">
  <header class="report__head"><strong><?= e($company) ?></strong><h2><?= e(REPORT_TYPES[$type][0]) ?></h2>
    <p class="muted"><?= e(fmt_date($from, 'F j, Y')) ?> – <?= e(fmt_date($to, 'F j, Y')) ?><?= $dept ? ' · ' . e($depts[$dept] ?? '') : '' ?> · generated <?= e(date('M j, Y g:i A')) ?> by <?= e($user['name'] ?? 'HR') ?></p></header>
  <?php if (!$lines): ?><p class="empty">Nothing to report for these filters.</p><?php else: ?>
  <div class="table-wrap"><table class="data data--log" data-datatable data-page-length="100">
    <thead><tr><?php foreach ($head as $i => $hcol): ?><th scope="col"<?= $i >= ($type === 'summary' ? 2 : 99) || in_array($hcol, ['Late AM', 'Late PM', 'Undertime AM', 'Undertime PM', 'Rendered (h)', 'Approved (h)', 'Not approved (h)'], true) ? ' class="num"' : '' ?>><?= e($hcol) ?></th><?php endforeach; ?></tr></thead>
    <tbody><?php foreach ($lines as $l): ?><tr><?php foreach ($l as $i => $v): ?><td<?= is_int($v) || (is_string($v) && is_numeric($v)) ? ' class="num"' : '' ?>><?= e((string) $v) ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody>
  </table></div>
  <p class="muted small"><?= count($lines) ?> line(s)</p><?php endif; ?>
</section>
<?php endif;
layout_end();
