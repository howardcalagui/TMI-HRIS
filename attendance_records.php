<?php
/**
 * attendance_records.php — HR (attendance.manage): everyone. Supervisor (team.view): their team only.
 * Date range, employee and "for review only" filters; selfies open in a new tab.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/attendance_lib.php';

$user = require_login();
ensure_permissions();
if (!user_can('attendance.manage') && !user_can('team.view')) require_permission('attendance.manage');
$all = user_can('attendance.manage');
$scope = $all ? null : team_employee_ids($user);

$from = valid_date((string) ($_GET['from'] ?? '')) ?? date('Y-m-d');
$to = valid_date((string) ($_GET['to'] ?? '')) ?? $from;
if ($to < $from) [$from, $to] = [$to, $from];
if ((strtotime($to) - strtotime($from)) / 86400 > 92) $to = date('Y-m-d', strtotime("$from +92 day"));
$review = !empty($_GET['review']);

$rows = att_records($scope, $from, $to);
if ($review) $rows = array_values(array_filter($rows, fn ($r) => $r['flagged'] || ($r['record']['status'] ?? '') === 'for_review'));
$flagged = count(array_filter($rows, fn ($r) => $r['flagged'] || ($r['record']['status'] ?? '') === 'for_review'));

layout_start($all ? 'Attendance records' : 'Team attendance', 'records');
?>
<section class="page-head"><div><h1><?= $all ? 'Attendance records' : 'Team attendance' ?></h1>
  <p class="muted"><?= $all ? 'Every employee in your companies.' : count($scope) . ' people in your team.' ?> Time-ins without GPS, outside the work site, with weak GPS, or whose face did not match are marked for review.</p></div></section>

<form method="get" class="filters panel filters--panel">
  <label class="field"><span class="field__label">From</span><input class="input" type="date" name="from" value="<?= e($from) ?>"></label>
  <label class="field"><span class="field__label">To</span><input class="input" type="date" name="to" value="<?= e($to) ?>"></label>
  <label class="check"><input type="checkbox" name="review" value="1"<?= $review ? ' checked' : '' ?>> For review only</label>
  <button class="btn btn--primary btn--sm" type="submit">Show</button>
</form>

<section class="panel">
  <div class="panel__head"><h2><?= e(fmt_date($from)) ?><?= $to !== $from ? ' – ' . e(fmt_date($to)) : '' ?></h2>
    <span class="muted small"><?= count($rows) ?> record(s)<?= $flagged ? ' · <span class="neg">' . $flagged . ' for review</span>' : '' ?></span></div>
  <?php render_dtr_table($rows, true, 'No time records for these dates.'); ?>
</section>
<?php layout_end();
