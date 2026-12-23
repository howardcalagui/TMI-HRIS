<?php
/** attendance_history.php — My History: own time records (AM/PM/overtime punches, selfies, hours) by month. */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/attendance_lib.php';
require_once __DIR__ . '/includes/leave_lib.php';

$user = require_login();
ensure_permissions();
require_permission('self.attendance');
$emp = $user['employee_id'] ? att_employee((int) $user['employee_id']) : null;
if (!$emp) { flash('bad', 'Your account is not linked to an employee record.'); redirect(home_page()); }

$month = preg_match('/^\d{4}-\d{2}$/', (string) ($_GET['month'] ?? '')) ? $_GET['month'] : date('Y-m');
$from = "$month-01";
$to = date('Y-m-t', strtotime($from));
$rows = att_records([(int) $emp['id']], $from, $to, true);
$sum = att_month_summary($emp, $month);
$ytd = att_tardiness_year($emp, (int) substr($month, 0, 4));   // accumulated tardiness of that year
$months = [];
for ($i = 0; $i < 12; $i++) { $m = date('Y-m', strtotime(date('Y-m-01') . " -$i month")); $months[$m] = date('F Y', strtotime("$m-01")); }
$h = fn (int $m) => $m > 0 ? fmt_minutes($m) : '0h';

layout_start('My History', 'history');
?>
<section class="page-head"><div><h1>My attendance history</h1><p class="muted">Every time-in and time-out with its selfie, and the hours computed from them.</p></div>
  <form method="get" class="filters"><select class="input" name="month" aria-label="Month" onchange="this.form.submit()"><?= ui_options($months, $month) ?></select>
    <noscript><button class="btn btn--ghost btn--sm" type="submit">Show</button></noscript></form></section>

<div class="kpis kpis--cards mb-5">
  <div class="kpi"><span class="kpi__label">Days present</span><span class="kpi__value"><?= $sum['distribution']['On time'] + $sum['distribution']['Late'] ?></span></div>
  <div class="kpi kpi--info"><span class="kpi__label">Regular hours</span><span class="kpi__value"><?= e($h($sum['regular_minutes'])) ?></span></div>
  <div class="kpi kpi--violet"><span class="kpi__label">Overtime</span><span class="kpi__value"><?= e($h($sum['ot_minutes'])) ?></span></div>
  <div class="kpi"><span class="kpi__label">Total rendered</span><span class="kpi__value"><?= e($h($sum['worked_minutes'])) ?></span></div>
  <div class="kpi kpi--warn"><span class="kpi__label">Late</span><span class="kpi__value"><?= $sum['distribution']['Late'] ?><?= $sum['late_minutes'] ? ' · ' . e(fmt_minutes($sum['late_minutes'])) : '' ?></span></div>
  <div class="kpi kpi--warn"><span class="kpi__label">Late in <?= (int) substr($month, 0, 4) ?> (to date)</span><span class="kpi__value"><?= (int) $ytd['times'] ?><?= $ytd['minutes'] ? ' · ' . e(fmt_minutes($ytd['minutes'])) : '' ?></span></div>
  <div class="kpi kpi--warn"><span class="kpi__label">Undertime</span><span class="kpi__value"><?= e($h($sum['undertime_minutes'])) ?></span></div>
  <div class="kpi kpi--bad"><span class="kpi__label">Absent</span><span class="kpi__value"><?= $sum['distribution']['Absent'] ?></span></div>
</div>

<section class="panel">
  <div class="panel__head"><h2><?= e($months[$month] ?? $month) ?></h2><span class="muted small"><?= count($rows) ?> day(s)</span></div>
  <?php render_dtr_table($rows, false, 'No time records for this month.'); ?>
</section>
<?php layout_end();
