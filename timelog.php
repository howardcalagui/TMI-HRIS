<?php
/**
 * timelog.php — HR Time Log: one line per employee and day.
 *   Date · Employee · Scheduled In · Actual In · Scheduled Out · Actual Out · Late · Undertime · Overtime · Total Hours · Status
 *   Filters: dates, department, employee, status. ?export=csv downloads the same rows.
 *   Tardiness watch: late minutes this month against the memo limit (ATT_MEMO_LATE_MINUTES, default 100).
 * HR (attendance.manage) sees everyone; a supervisor (team.view) sees their team.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/attendance_lib.php';

$user = require_login();
ensure_permissions();
$all = user_can('attendance.manage');
if (!$all && !user_can('team.view')) require_permission('attendance.manage');
$db = db();

$scope = $all ? null : team_employee_ids($user);
$emps = att_employees($scope);
$depts = [];
if ($emps) {
    $ids = implode(',', array_map(fn ($e) => (int) $e['org_unit_id'], array_filter($emps, fn ($e) => $e['org_unit_id']))) ?: '0';
    foreach ($db->query("SELECT id, name FROM org_units WHERE id IN ($ids) ORDER BY name")->fetch_all(MYSQLI_ASSOC) as $d) $depts[(int) $d['id']] = $d['name'];
}
$empOpts = [];
foreach ($emps as $e) $empOpts[(int) $e['id']] = $e['last_name'] . ', ' . $e['first_name'] . ' (' . $e['employee_no'] . ')';

$from = valid_date($_GET['from'] ?? '') ?? date('Y-m-01');
$to = valid_date($_GET['to'] ?? '') ?? date('Y-m-d');
if ($to < $from) [$from, $to] = [$to, $from];
$maxTo = date('Y-m-d', strtotime("$from +92 day"));
$capped = $to > $maxTo;
if ($capped) $to = $maxTo;
$dept = get_id('dept');
$empId = get_id('employee');
$statuses = ['issues' => 'Late, undertime, absent or incomplete', 'Present' => 'Present', 'Late' => 'Late', 'Undertime' => 'Undertime', 'Late · Undertime' => 'Late · Undertime',
             'Half day' => 'Half day', 'Absent' => 'Absent', 'Incomplete' => 'Incomplete', 'On leave' => 'On leave', 'Rest day' => 'Rest day', 'Holiday' => 'Holiday', 'In progress' => 'In progress'];
$status = (string) ($_GET['status'] ?? '');
if ($status !== '' && !isset($statuses[$status])) $status = '';

$sel = array_values(array_filter($emps, fn ($e) => (!$dept || (int) $e['org_unit_id'] === $dept) && (!$empId || (int) $e['id'] === $empId)));
$rows = att_days($sel, $from, $to, true);
$issues = ['Late', 'Undertime', 'Late · Undertime', 'Half day', 'Absent', 'Incomplete'];
if ($status === 'issues') $rows = array_values(array_filter($rows, fn ($r) => in_array($r['status'], $issues, true)));
elseif ($status !== '') $rows = array_values(array_filter($rows, fn ($r) => $r['status'] === $status));

/** Actual in / out of a day (half days start at PM in or end at AM out). */
function tl_actual(array $r): array
{
    $p = $r['punches'];
    $in = $p[1]['punched_at'] ?? $p[3]['punched_at'] ?? null;
    $out = $p[4]['punched_at'] ?? (($r['calc']['half'] === 'pm') ? ($p[2]['punched_at'] ?? null) : null);
    return [$in, $out];
}

$fmtT = fn (?string $t) => $t ? date('g:i A', strtotime($t)) : '';

// ------------------------------------------------------------------ CSV
if (($_GET['export'] ?? '') === 'csv') {
    audit(null, (int) $user['id'], 'daily_time_records', 0, 'time_log_export', ['from' => $from, 'to' => $to, 'rows' => count($rows)]);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="time-log_' . $from . '_to_' . $to . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");   // Excel reads UTF-8
    fputcsv($out, ['Date', 'Employee ID', 'Employee', 'Schedule', 'Scheduled In', 'Actual In', 'Scheduled Out', 'Actual Out', 'AM Out', 'PM In',
                   'Late (min)', 'Undertime (min)', 'Overtime (min)', 'Approved OT (min)', 'Regular (min)', 'Total Hours', 'Status', 'For review']);
    foreach ($rows as $r) {
        [$in, $out2] = tl_actual($r);
        $s = $r['schedule'];
        $c = $r['calc'];
        fputcsv($out, array_map('csv_safe', [$r['work_date'], $r['employee_no'], $r['last_name'] . ', ' . $r['first_name'], $s ? ($s['rest'] ? 'Rest day' : ($s['code'] ?? '')) : 'None',
                       $fmtT($s['scheduled_in'] ?? null), $fmtT($in), $fmtT($s['scheduled_out'] ?? null), $fmtT($out2),
                       $fmtT($r['punches'][2]['punched_at'] ?? null), $fmtT($r['punches'][3]['punched_at'] ?? null),
                       $c['late'], $c['undertime'], $c['ot'], $r['overtime_minutes'], $c['regular'], number_format($c['total'] / 60, 2, '.', ''), $r['status'], $r['flagged'] ? 'yes' : '']));
    }
    fclose($out);
    exit;
}

// Summary
$k = ['days' => 0, 'present' => 0, 'late' => 0, 'late_min' => 0, 'ut_min' => 0, 'absent' => 0, 'incomplete' => 0, 'total' => 0, 'ot' => 0];
foreach ($rows as $r) {
    if ($r['punches']) { $k['present']++; $k['total'] += $r['calc']['total']; $k['ot'] += $r['calc']['ot']; }
    if ($r['calc']['late']) { $k['late']++; $k['late_min'] += $r['calc']['late']; }
    $k['ut_min'] += $r['calc']['undertime'];
    if ($r['status'] === 'Absent') $k['absent']++;
    if ($r['status'] === 'Incomplete') $k['incomplete']++;
}

// Tardiness watch: the month of the last date shown
$wMonth = date('Y-m-01', strtotime($to));
$limit = att_memo_threshold();
$watch = [];
if ($sel) {
    $ids = implode(',', array_map(fn ($e) => (int) $e['id'], $sel));
    $wEnd = date('Y-m-t', strtotime($wMonth));
    $late = [];
    $idList = array_map(fn ($e) => (int) $e['id'], $sel);
    foreach (db_rows('SELECT employee_id, SUM(late_minutes) m, SUM(late_minutes > 0) d FROM daily_time_records WHERE employee_id IN (' . db_in(count($idList)) . ') AND work_date BETWEEN ? AND ? GROUP BY employee_id HAVING m > 0',
                     array_merge($idList, [$wMonth, $wEnd])) as $x) $late[(int) $x['employee_id']] = $x;
    $memos = [];
    foreach (db_rows("SELECT id, employee_id, acknowledged_at FROM attendance_memos WHERE memo_type = 'tardiness' AND period_month = ? AND employee_id IN (" . db_in(count($idList)) . ')',
                     array_merge([$wMonth], $idList)) as $x) $memos[(int) $x['employee_id']] = $x;
    foreach ($sel as $e) {
        $x = $late[(int) $e['id']] ?? null;
        if (!$x) continue;
        $watch[] = ['emp' => $e, 'min' => (int) $x['m'], 'days' => (int) $x['d'], 'memo' => $memos[(int) $e['id']] ?? null];
    }
    usort($watch, fn ($a, $b) => $b['min'] <=> $a['min']);
}

$q = fn (array $o) => 'timelog.php?' . http_build_query(array_filter(array_merge(['from' => $from, 'to' => $to, 'dept' => $dept, 'employee' => $empId, 'status' => $status], $o), fn ($v) => $v !== null && $v !== ''));
layout_start('Time log', 'timelog');
?>
<section class="page-head"><div>
  <h1>Time log</h1>
  <p class="muted"><?= $all ? 'Every employee' : 'Your team' ?> · scheduled against actual time, with late, undertime and overtime.</p></div>
  <div class="page-actions"><a class="btn btn--ghost" href="<?= e($q(['export' => 'csv'])) ?>" data-no-icon><?= icon('download') ?>Export CSV</a>
    <button type="button" class="btn btn--ghost" onclick="window.print()" data-no-icon><?= icon('printer') ?>Print</button></div>
</section>

<section class="panel">
  <form method="get" action="timelog.php" class="filters filters--wrap">
    <label class="field"><span class="field__label">From</span><input class="input" type="date" name="from" value="<?= e($from) ?>"></label>
    <label class="field"><span class="field__label">To</span><input class="input" type="date" name="to" value="<?= e($to) ?>"></label>
    <?php if ($depts): ?><label class="field"><span class="field__label">Department</span><select class="input" name="dept"><?= ui_options($depts, $dept ?? '', 'All') ?></select></label><?php endif; ?>
    <label class="field"><span class="field__label">Employee</span><select class="input" name="employee"><?= ui_options($empOpts, $empId ?? '', 'All') ?></select></label>
    <label class="field"><span class="field__label">Status</span><select class="input" name="status"><?= ui_options($statuses, $status, 'All') ?></select></label>
    <div class="filters__go"><button class="btn btn--primary" type="submit" data-no-icon><?= icon('filter') ?>Show</button></div>
  </form>
  <?php if ($capped): ?><p class="note note--warn"><?= icon('info') ?>At most 3 months at a time — showing up to <?= e(fmt_date($to)) ?>.</p><?php endif; ?>
</section>

<div class="kpis kpis--cards">
  <div class="kpi"><span class="kpi__label">Days worked</span><span class="kpi__value"><?= $k['present'] ?></span></div>
  <div class="kpi kpi--warn"><span class="kpi__label">Late</span><span class="kpi__value"><?= $k['late'] ?><?= $k['late_min'] ? ' · ' . e(fmt_minutes($k['late_min'])) : '' ?></span></div>
  <div class="kpi kpi--warn"><span class="kpi__label">Undertime</span><span class="kpi__value"><?= e(att_hm($k['ut_min'])) ?></span></div>
  <div class="kpi kpi--bad"><span class="kpi__label">Absent</span><span class="kpi__value"><?= $k['absent'] ?></span></div>
  <div class="kpi kpi--bad"><span class="kpi__label">Incomplete</span><span class="kpi__value"><?= $k['incomplete'] ?></span></div>
  <div class="kpi kpi--info"><span class="kpi__label">Total hours</span><span class="kpi__value"><?= e(att_hm($k['total'])) ?></span></div>
</div>

<div class="grid gap-5 2xl:grid-cols-4">
  <section class="panel 2xl:col-span-3">
    <div class="panel__head"><h2><?= e(fmt_date($from, 'M j')) ?> – <?= e(fmt_date($to, 'M j, Y')) ?></h2><span class="muted small"><?= count($rows) ?> line(s)</span></div>
    <?php if (!$rows): ?><p class="empty">No time records for these filters.<?= !$emps ? ' No employees to show.' : '' ?></p><?php else: ?>
    <div class="table-wrap"><table class="data data--log" data-datatable data-order='[[0,"desc"],[1,"asc"]]' data-page-length="50">
      <thead><tr><th scope="col">Date</th><th scope="col">Employee</th><th scope="col">Scheduled In</th><th scope="col">Actual In</th><th scope="col">Scheduled Out</th>
        <th scope="col">Actual Out</th><th scope="col" class="num">Late</th><th scope="col" class="num">Undertime</th><th scope="col" class="num">Overtime</th><th scope="col" class="num">Total Hours</th><th scope="col">Status</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r): [$in, $out] = tl_actual($r); $s = $r['schedule']; $c = $r['calc']; $p = $r['punches']; ?>
        <tr>
          <td data-order="<?= e($r['work_date']) ?>"><span class="nowrap"><?= e(fmt_date($r['work_date'], 'D, M j')) ?></span><?php if ($r['holiday']): ?><span class="emp-no"><?= e($r['holiday']['name']) ?></span><?php endif; ?></td>
          <td data-order="<?= e($r['last_name'] . ' ' . $r['first_name']) ?>"><span class="emp-name"><?= e($r['last_name'] . ', ' . $r['first_name']) ?></span><span class="emp-no"><?= e($r['employee_no']) ?><?= $s && !$s['rest'] && $s['code'] ? ' · ' . e($s['code']) : '' ?></span></td>
          <td class="nowrap"><?= $s && !$s['rest'] ? e($fmtT($s['scheduled_in'])) . '<span class="emp-no">lunch ' . e(date('g:i', strtotime($s['am_out']))) . '–' . e(date('g:i', strtotime($s['pm_in']))) . '</span>' : '<span class="t-empty">—</span>' ?></td>
          <td class="nowrap<?= $c['late_am'] ? ' neg' : '' ?>"><?= $in ? e($fmtT($in)) : '<span class="t-empty">—</span>' ?><?php if (isset($p[2])): ?><span class="emp-no<?= $c['late_pm'] ? ' neg' : '' ?>">lunch <?= e(isset($p[2]) ? date('g:i', strtotime($p[2]['punched_at'])) : '—') ?>–<?= e(isset($p[3]) ? date('g:i', strtotime($p[3]['punched_at'])) : '—') ?></span><?php endif; ?></td>
          <td class="nowrap"><?= $s && !$s['rest'] ? e($fmtT($s['scheduled_out'])) : '<span class="t-empty">—</span>' ?></td>
          <td class="nowrap<?= $c['ut_pm'] && $c['half'] !== 'pm' ? ' neg' : '' ?>"><?= $out ? e($fmtT($out)) : '<span class="t-empty">—</span>' ?></td>
          <td class="num<?= $c['late'] ? ' neg' : '' ?>" data-order="<?= $c['late'] ?>"><?= e(att_hm($c['late'])) ?><?php if ($c['late_am'] && $c['late_pm']): ?><span class="emp-no">AM <?= $c['late_am'] ?> · PM <?= $c['late_pm'] ?></span><?php elseif ($c['late_pm']): ?><span class="emp-no">after lunch</span><?php endif; ?></td>
          <td class="num<?= $c['undertime'] ? ' neg' : '' ?>" data-order="<?= $c['undertime'] ?>"><?= e(att_hm($c['undertime'])) ?><?php if ($c['half']): ?><span class="emp-no"><?= strtoupper($c['half']) ?> absent</span><?php endif; ?></td>
          <td class="num" data-order="<?= $c['ot'] ?>"><?= e(att_hm($c['ot'])) ?><?php if ($c['ot']): ?><span class="emp-no"><?= $r['overtime_minutes'] ? e(fmt_minutes($r['overtime_minutes'])) . ' approved' : 'not approved' ?></span><?php endif; ?></td>
          <td class="num strong" data-order="<?= $c['total'] ?>"><?= $c['total'] ? e(number_format($c['total'] / 60, 2)) : '<span class="t-empty">—</span>' ?></td>
          <td><?= att_chip($r['status']) ?><?= $r['flagged'] ? '<span class="emp-no neg">For review</span>' : '' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody></table></div>
    <?php endif; ?>
  </section>

  <section class="panel">
    <div class="panel__head"><h2>Tardiness watch</h2><span class="muted small"><?= e(date('F Y', strtotime($wMonth))) ?></span></div>
    <p class="muted small">A memo is issued automatically at <strong><?= $limit ?> late minutes</strong> in a month.</p>
    <?php if (!$watch): ?><p class="empty">No late minutes this month.</p><?php else: ?>
    <ul class="watch">
      <?php foreach (array_slice($watch, 0, 15) as $w): $pct = min(100, (int) round($w['min'] * 100 / $limit)); ?>
        <li class="watch__item<?= $w['min'] >= $limit ? ' is-over' : ($pct >= 70 ? ' is-near' : '') ?>">
          <div class="watch__top"><span class="emp-name"><?= e($w['emp']['last_name'] . ', ' . $w['emp']['first_name']) ?></span><strong><?= $w['min'] ?>m</strong></div>
          <div class="late-meter__bar" aria-hidden="true"><span style="width: <?= $pct ?>%"></span></div>
          <div class="watch__meta"><span><?= $w['days'] ?> late day(s)</span>
            <?php if ($w['memo']): ?><a href="memos.php?id=<?= (int) $w['memo']['id'] ?>"><?= $w['memo']['acknowledged_at'] ? 'Memo acknowledged' : 'Memo issued' ?></a>
            <?php elseif ($w['min'] >= $limit): ?><span class="neg">Memo due</span><?php else: ?><span><?= $limit - $w['min'] ?>m to limit</span><?php endif; ?></div>
        </li>
      <?php endforeach; ?>
    </ul>
    <?php if (user_can('memos.manage')): ?><a class="link-more" href="memos.php">All memos <?= icon('arrow-right') ?></a><?php endif; ?>
    <?php endif; ?>
  </section>
</div>
<?php layout_end();
