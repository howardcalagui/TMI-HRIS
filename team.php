<?php
/**
 * team.php — Supervisor dashboard: the team (direct reports + departments they head) today,
 * what is waiting for their approval, and upcoming team leave.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/attendance_lib.php';
require_once __DIR__ . '/includes/leave_lib.php';

$user = require_login();
ensure_permissions();
require_permission('team.view');
$db = db();
$ids = team_employee_ids($user);
$me = $user['employee_id'] ? att_employee((int) $user['employee_id']) : null;
$today = date('Y-m-d');

$team = [];
if ($ids) {
    $list = implode(',', $ids);
    $team = $db->query("SELECT e.*, p.title AS position_title, o.name AS dept_name,
                (SELECT t.name FROM leave_application_days ld JOIN leave_applications la ON la.id = ld.leave_application_id
                   JOIN leave_types t ON t.id = la.leave_type_id WHERE ld.employee_id = e.id AND ld.leave_date = CURDATE() AND la.status = 'approved' LIMIT 1) AS leave_name
            FROM employees e LEFT JOIN positions p ON p.id = e.position_id LEFT JOIN org_units o ON o.id = e.org_unit_id
            WHERE e.id IN ($list) AND e.employment_status IN ('active','on_leave') ORDER BY e.last_name, e.first_name")->fetch_all(MYSQLI_ASSOC);
}
$policyCache = [];
foreach ($team as &$t) {
    $pol = $policyCache[$t['company_id']] ??= hr_policy((int) $t['company_id']);
    $t['ses'] = att_session($t);
    $n = $t['ses']['count'];
    if ($n > 0)                $t['today'] = [ATT_STATES[$t['ses']['state']][1], ATT_STATES[$t['ses']['state']][0]];
    elseif ($t['leave_name'])  $t['today'] = ['planned', 'On leave'];
    elseif (holidays_on($t, $today) || is_rest_day($t, $today, $pol)) $t['today'] = ['cancelled', 'Day off'];
    else                       $t['today'] = ['expiring', 'Not in yet'];
    $t['late_minutes'] = $t['ses']['calc']['late'];
}
unset($t);
$count = fn (string $label) => count(array_filter($team, fn ($t) => $t['today'][1] === $label));
$in = count(array_filter($team, fn ($t) => $t['ses']['count'] > 0));
$inbox = approval_inbox($user);
$upcoming = $ids ? $db->query("SELECT a.*, t.name AS type_name, e.first_name, e.last_name FROM leave_applications a
                               JOIN leave_types t ON t.id = a.leave_type_id JOIN employees e ON e.id = a.employee_id
                               WHERE a.employee_id IN (" . implode(',', $ids) . ") AND a.status IN ('approved','pending')
                               AND a.date_to >= CURDATE() AND a.date_from <= DATE_ADD(CURDATE(), INTERVAL 14 DAY) ORDER BY a.date_from LIMIT 10")->fetch_all(MYSQLI_ASSOC) : [];
$myState = $me ? att_state($me) : null;

layout_start('Team dashboard', 'team');
?>
<section class="page-head"><div><h1>Good <?= (int) date('G') < 12 ? 'morning' : ((int) date('G') < 18 ? 'afternoon' : 'evening') ?>, <?= e($me['first_name'] ?? $user['name']) ?></h1>
  <p class="muted">Your team today, <?= e(date('l, F j')) ?>.</p></div>
  <?php if ($myState && user_can('self.attendance')): ?>
    <a class="btn <?= $myState['state'] === 'out' ? 'btn--primary' : 'btn--ghost' ?>" href="attendance.php" data-no-icon><?= icon('camera') ?><?= $myState['session']['next'] ? e(ATT_STEPS[$myState['session']['next']]['label']) : 'My attendance' ?></a>
  <?php endif; ?></section>

<div class="mb-5 grid grid-cols-2 gap-4 lg:grid-cols-4">
  <?php foreach ([['Team members', count($team), 'users', 'text-blue-600 bg-blue-50', 'attendance_records.php'],
                  ['Checked in today', $in . ' / ' . max(0, count($team) - $count('On leave') - $count('Day off')), 'calendar-check', 'text-emerald-600 bg-emerald-50', 'attendance_records.php'],
                  ['On leave today', $count('On leave'), 'calendar', 'text-violet-600 bg-violet-50', 'leave.php?tab=approve'],
                  ['Waiting for you', count($inbox), 'list-checks', 'text-amber-600 bg-amber-50', 'approvals.php']] as [$l, $v, $ic, $c, $href]): ?>
    <a href="<?= $href ?>" class="flex items-center gap-4 rounded-2xl border border-slate-200 bg-white p-5 text-inherit no-underline shadow-sm transition hover:border-blue-300 hover:shadow-md">
      <span class="grid size-11 place-items-center rounded-xl <?= $c ?>"><?= icon($ic) ?></span>
      <div><p class="m-0 text-xs font-medium text-slate-500"><?= $l ?></p><p class="m-0 text-2xl font-semibold text-slate-900"><?= e((string) $v) ?></p></div>
    </a>
  <?php endforeach; ?>
</div>

<div class="grid gap-5 xl:grid-cols-3">
  <section class="panel min-w-0 xl:col-span-2">
    <h2>Team today</h2>
    <?php if (!$team): ?>
      <p class="empty">No team members yet. HR sets each employee's supervisor (and department heads) on the employee record.</p>
    <?php else: ?>
    <div class="table-wrap"><table class="data" data-datatable>
      <thead><tr><th scope="col">Employee</th><th scope="col" class="col-opt">Position</th><th scope="col">Now</th><th scope="col" class="no-sort">Time in – AM</th><th scope="col" class="no-sort">Last punch</th><th scope="col" class="num">Today</th></tr></thead>
      <tbody><?php foreach ($team as $t): $ps = $t['ses']['punches']; $lastStep = $ps ? max(array_keys($ps)) : null; ?><tr>
        <td><span class="emp-name"><?= e($t['last_name'] . ', ' . $t['first_name']) ?></span><span class="emp-no"><?= e($t['employee_no']) ?></span></td>
        <td class="col-opt"><?= e($t['position_title'] ?? '—') ?><span class="emp-no"><?= e($t['dept_name'] ?? '') ?></span></td>
        <td><?= ui_chip($t['today'][0], $t['today'][1]) ?><?= $t['leave_name'] ? '<span class="emp-no">' . e($t['leave_name']) . '</span>' : '' ?>
          <?= (int) $t['late_minutes'] ? '<span class="emp-no neg">' . e(fmt_minutes((int) $t['late_minutes'])) . ' late</span>' : '' ?></td>
        <td><?= att_punch_cell($ps[1] ?? null) ?></td>
        <td><?= $lastStep && $lastStep > 1 ? att_punch_cell($ps[$lastStep]) . '<span class="emp-no">' . e(ATT_STEPS[$lastStep]['label']) . '</span>' : '<span class="t-empty">—</span>' ?></td>
        <td class="num" data-order="<?= $t['ses']['calc']['total'] ?>"><?= e(att_hm($t['ses']['calc']['total'])) ?></td>
      </tr><?php endforeach; ?></tbody></table></div>
    <?php endif; ?>
  </section>

  <div class="grid min-w-0 content-start gap-5">
    <section class="panel">
      <div class="panel__head"><h2>Waiting for your approval</h2><a href="approvals.php" class="small">Open all</a></div>
      <?php if (!$inbox): ?><p class="muted">Nothing waiting. 🎉</p><?php else: ?>
      <ul class="line-list"><?php foreach (array_slice($inbox, 0, 6) as $q):
          $isOt = $q['approvable_type'] === 'overtime_requests';
          $s = approval_subject($q['approvable_type'], (int) $q['approvable_id']); ?>
        <li><span><strong><?= $isOt ? 'Overtime' : 'Leave' ?></strong> · <?= e(($s['employee']['first_name'] ?? '') . ' ' . ($s['employee']['last_name'] ?? '')) ?></span>
          <a href="<?= $isOt ? 'overtime.php' : 'leave.php' ?>?action=view&id=<?= (int) $q['approvable_id'] ?>">Review</a></li>
      <?php endforeach; ?></ul><?php endif; ?>
    </section>
    <section class="panel">
      <h2>Team leave · next 14 days</h2>
      <?php if (!$upcoming): ?><p class="muted">No leave coming up.</p><?php else: ?>
      <ul class="line-list"><?php foreach ($upcoming as $a): ?>
        <li><span><strong><?= e($a['first_name'] . ' ' . $a['last_name']) ?></strong><span class="emp-no"><?= e($a['type_name']) ?> · <?= e(fmt_date($a['date_from'], 'M j')) ?><?= $a['date_to'] !== $a['date_from'] ? '–' . e(fmt_date($a['date_to'], 'M j')) : '' ?></span></span>
          <?= ui_chip($a['status']) ?></li>
      <?php endforeach; ?></ul><?php endif; ?>
    </section>
  </div>
</div>
<?php layout_end();
