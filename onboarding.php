<?php
/**
 * onboarding.php — New hires and their onboarding checklist (table onboarding_tasks).
 *   (no params)      new hires this month / this week, pending onboarding with progress
 *   ?employee=ID     the checklist; tasks the system can see (government IDs, bank account, system account, face enrollment,
 *                    company ID, job description, contract) tick themselves; others are ticked by HR
 * Who: onboarding.manage (HR).
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/talent_lib.php';

$user = require_login();
ensure_permissions();
require_permission('onboarding.manage');
talent_schema();
$uid = (int) $user['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect('onboarding.php'); }
    $eid = post_id('employee_id') ?? 0;
    $emp = hrx_employee($eid);
    if (!$emp) { flash('bad', 'Employee not found.'); redirect('onboarding.php'); }
    $op = (string) ($_POST['op'] ?? '');
    if ($op === 'start') {
        onboarding_create($eid, max($emp['date_hired'], date('Y-m-d', strtotime('-60 day'))));
        audit((int) $emp['company_id'], $uid, 'onboarding_tasks', $eid, 'started', []);
        flash('ok', 'Onboarding checklist created.');
    } elseif ($op === 'toggle') {
        $key = (string) ($_POST['task'] ?? '');
        $t = db_row('SELECT * FROM onboarding_tasks WHERE employee_id = ? AND task_key = ?', [$eid, $key]);
        if ($t) {
            $remarks = post_str('remarks', 500) ?: null;
            if ($t['done_at']) db_exec('UPDATE onboarding_tasks SET done_at = NULL, done_by = NULL, remarks = ? WHERE id = ?', [$remarks, (int) $t['id']]);
            else db_exec('UPDATE onboarding_tasks SET done_at = NOW(), done_by = ?, remarks = ? WHERE id = ?', [$uid, $remarks, (int) $t['id']]);
            audit((int) $emp['company_id'], $uid, 'onboarding_tasks', (int) $t['id'], $t['done_at'] ? 'reopened' : 'done', ['task' => $key]);
        }
    }
    redirect('onboarding.php?employee=' . $eid);
}

if ($eid = get_id('employee')) {
    $emp = hrx_employee($eid);
    if (!$emp) { flash('bad', 'Employee not found.'); redirect('onboarding.php'); }
    onboarding_sync($eid);
    $tasks = db_rows('SELECT t.*, u.name AS by_name FROM onboarding_tasks t LEFT JOIN users u ON u.id = t.done_by WHERE t.employee_id = ? ORDER BY t.id', [$eid]);
    $done = count(array_filter($tasks, fn ($t) => $t['done_at']));
    $links = ['gov_ids' => 'employee_ids.php?employee=' . $eid, 'bank' => 'employee_profile.php?id=' . $eid . '&tab=bank', 'account' => 'users.php', 'face' => 'enroll.php',
              'id' => 'property.php?tab=inventory', 'equipment' => 'property.php?tab=inventory', 'jd' => 'job_descriptions.php', 'contract' => 'contracts.php'];
    layout_start('Onboarding · ' . $emp['first_name'] . ' ' . $emp['last_name'], 'onboarding');
    ?>
    <section class="page-head"><div><p class="crumbs"><a href="onboarding.php">Onboarding</a> / <?= e($emp['last_name'] . ', ' . $emp['first_name']) ?></p>
      <h1><?= e($emp['first_name'] . ' ' . $emp['last_name']) ?></h1><p class="muted"><?= e($emp['employee_no']) ?> · <?= e($emp['position'] ?? 'No position') ?> · <?= e($emp['dept'] ?? 'No department') ?> · started <?= e(fmt_date($emp['date_hired'])) ?></p></div>
      <div class="page-actions"><a class="btn btn--ghost" href="register_employee.php?action=view&amp;id=<?= $eid ?>">Employee record</a></div></section>
    <?php if (!$tasks): ?>
      <section class="panel"><p class="empty">No onboarding checklist yet.</p><?= ui_post_button('onboarding.php', ['op' => 'start', 'employee_id' => $eid], 'Start onboarding', 'btn btn--primary') ?></section>
    <?php else: $pct = (int) round($done * 100 / count($tasks)); ?>
      <div class="late-meter"><div class="late-meter__head"><span>Onboarding progress</span><strong><?= $done ?> of <?= count($tasks) ?></strong></div><div class="late-meter__bar"><span style="width: <?= $pct ?>%"></span></div></div>
      <section class="panel mt-5"><ul class="ob-list">
        <?php foreach ($tasks as $t): $late = !$t['done_at'] && $t['due_date'] && $t['due_date'] < date('Y-m-d'); ?>
          <li class="<?= $t['done_at'] ? 'is-done' : ($late ? 'is-late' : '') ?>">
            <span class="ob-check" aria-hidden="true"><?= $t['done_at'] ? icon('check') : '' ?></span>
            <div><strong><?= e($t['label']) ?></strong><span class="muted small"><?= $t['done_at'] ? 'Done ' . e(fmt_date($t['done_at'], 'M j')) . ($t['by_name'] ? ' · ' . e($t['by_name']) : '') : ($t['due_date'] ? 'Due ' . e(fmt_date($t['due_date'])) . ($late ? ' · overdue' : '') : '') ?><?= $t['remarks'] ? ' · ' . e($t['remarks']) : '' ?></span>
              <?php if (isset($links[$t['task_key']]) && !$t['done_at']): ?><a class="small" href="<?= e($links[$t['task_key']]) ?>">Go there</a><?php endif; ?></div>
            <form method="post" action="onboarding.php"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="toggle"><input type="hidden" name="employee_id" value="<?= $eid ?>"><input type="hidden" name="task" value="<?= e($t['task_key']) ?>">
              <button class="btn btn--<?= $t['done_at'] ? 'ghost' : 'primary' ?> btn--sm" type="submit"><?= $t['done_at'] ? 'Undo' : 'Mark done' ?></button></form>
          </li>
        <?php endforeach; ?>
      </ul></section>
    <?php endif;
    layout_end();
    exit;
}

$cf = company_filter('e.company_id');
$rows = db_rows("SELECT e.id, e.employee_no, e.first_name, e.last_name, e.date_hired, ou.name AS dept, p.title AS position,
                        COUNT(t.id) total, SUM(t.done_at IS NOT NULL) done, SUM(t.done_at IS NULL AND t.due_date < CURDATE()) late
                 FROM employees e LEFT JOIN onboarding_tasks t ON t.employee_id = e.id LEFT JOIN org_units ou ON ou.id = e.org_unit_id LEFT JOIN positions p ON p.id = e.position_id
                 WHERE e.deleted_at IS NULL AND e.employment_status IN ('active','on_leave') AND $cf AND (e.date_hired >= CURDATE() - INTERVAL 90 DAY OR t.id IS NOT NULL)
                 GROUP BY e.id ORDER BY e.date_hired DESC");
foreach ($rows as $r) if ((int) $r['total']) onboarding_sync((int) $r['id']);
$month = (int) db_value("SELECT COUNT(*) FROM employees e WHERE e.deleted_at IS NULL AND e.date_hired BETWEEN DATE_FORMAT(CURDATE(), '%Y-%m-01') AND LAST_DAY(CURDATE()) AND $cf");
$week = (int) db_value("SELECT COUNT(*) FROM employees e WHERE e.deleted_at IS NULL AND YEARWEEK(e.date_hired, 1) = YEARWEEK(CURDATE(), 1) AND $cf");
$pending = count(array_filter($rows, fn ($r) => (int) $r['total'] && (int) $r['done'] < (int) $r['total']));
layout_start('Onboarding', 'onboarding');
?>
<section class="page-head"><div><h1>New hires &amp; onboarding</h1><p class="muted">Employees hired in the last 90 days and every onboarding checklist that is not finished.</p></div>
  <div class="page-actions"><a class="btn btn--primary" href="register_employee.php?action=create" data-no-icon><?= icon('user-plus') ?>Add employee</a><a class="btn btn--ghost" href="recruitment.php">Recruitment</a></div></section>
<div class="kpis kpis--cards"><div class="kpi kpi--info"><span class="kpi__label">New hires this month</span><span class="kpi__value"><?= $month ?></span></div>
  <div class="kpi"><span class="kpi__label">This week</span><span class="kpi__value"><?= $week ?></span></div>
  <div class="kpi kpi--warn"><span class="kpi__label">Pending onboarding</span><span class="kpi__value"><?= $pending ?></span></div></div>
<section class="panel"><?php if (!$rows): ?><p class="empty">No recent hires.</p><?php else: ?><div class="table-wrap"><table class="data" data-datatable data-order='[[2,"desc"]]'>
  <thead><tr><th scope="col">Employee</th><th scope="col">Position</th><th scope="col">Date hired</th><th scope="col">Onboarding</th><th scope="col" class="no-sort"><span class="visually-hidden">Open</span></th></tr></thead><tbody>
  <?php foreach ($rows as $r): $t = (int) $r['total']; $d = (int) $r['done']; ?><tr><td><span class="emp-name"><?= e($r['last_name'] . ', ' . $r['first_name']) ?></span><span class="emp-no"><?= e($r['employee_no']) ?></span></td>
    <td><?= e($r['position'] ?? '—') ?><span class="emp-no"><?= e($r['dept'] ?? '') ?></span></td><td data-order="<?= e($r['date_hired']) ?>"><?= e(fmt_date($r['date_hired'])) ?></td>
    <td data-order="<?= $t ? round($d / $t, 2) : -1 ?>"><?php if (!$t): ?><span class="chip chip--muted">Not started</span><?php else: ?><div class="late-meter__bar" style="max-width: 160px"><span style="width: <?= (int) round($d * 100 / $t) ?>%"></span></div><span class="emp-no"><?= $d ?> of <?= $t ?><?= (int) $r['late'] ? ' · ' . (int) $r['late'] . ' overdue' : '' ?></span><?php endif; ?></td>
    <td class="actions"><a class="btn btn--ghost btn--sm" href="onboarding.php?employee=<?= (int) $r['id'] ?>">Open</a></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
<?php layout_end();
