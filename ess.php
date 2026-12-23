<?php
/**
 * ess.php — Employee Self-Service portal: the employee's own dashboard.
 *   Action needed (memos, announcements, job description, reviews, property to acknowledge) · today's attendance and schedule ·
 *   leave balances · latest payslip · open requests · performance · announcements · next 7 days of schedule · shortcuts.
 * Everything shown belongs to the signed-in employee only.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/ess_lib.php';
require_once __DIR__ . '/includes/attendance_lib.php';
require_once __DIR__ . '/includes/leave_lib.php';
require_once __DIR__ . '/includes/payroll_view.php';
require_once __DIR__ . '/includes/profile_lib.php';

$user = require_login();
ensure_permissions();
ess_schema();
hrx_schema();
$me = my_employee_id();
if (!$me) { flash('bad', 'Your account is not linked to an employee record, so there is no self-service portal for it.'); redirect(home_page() === 'ess.php' ? 'settings.php' : home_page()); }
$emp = profile_load($me) ?? db_row('SELECT e.*, NULL AS position, NULL AS dept FROM employees e WHERE e.id = ?', [$me]);
$att = att_employee($me);

// Action needed
$todo = [];
foreach (db_rows('SELECT id, period_month FROM attendance_memos WHERE employee_id = ? AND acknowledged_at IS NULL', [$me]) as $m) $todo[] = ['Tardiness memo — ' . date('F Y', strtotime($m['period_month'])), 'memos.php?id=' . (int) $m['id'], 'alert-triangle'];
$anns = ann_for_employee($att + ['org_unit_id' => $emp['org_unit_id'], 'branch_id' => $emp['branch_id']], 30);
foreach ($anns as $a) if ((int) $a['requires_ack'] && !$a['acknowledged_at']) $todo[] = ['Acknowledge: ' . $a['title'], 'announcements.php?id=' . (int) $a['id'], 'mail'];
if (is_file(__DIR__ . '/includes/jd_lib.php')) { require_once __DIR__ . '/includes/jd_lib.php'; if (function_exists('jd_pending_for_employee') && ($jd = jd_pending_for_employee($me))) $todo[] = ['Acknowledge your job description (v' . (int) $jd['version_no'] . ')', 'job_descriptions.php?mine=1', 'file-text']; }
foreach (db_rows("SELECT phase, cycle FROM performance_reviews WHERE employee_id = ? AND status = 'submitted'", [$me]) as $r) $todo[] = ['Acknowledge: ' . (PERF_PHASES[$r['phase']] ?? $r['phase']) . ' ' . $r['cycle'], 'performance.php?mine=1&cycle=' . $r['cycle'], 'graduation'];
foreach (db_rows('SELECT x.id, a.name FROM asset_assignments x JOIN company_assets a ON a.id = x.asset_id WHERE x.employee_id = ? AND x.return_date IS NULL AND x.acknowledged_at IS NULL', [$me]) as $r) $todo[] = ['Confirm receipt: ' . $r['name'], 'property.php?mine=1', 'key'];

// Today
$ses = att_session($att);
$sch = $ses['schedule'];
$c = $ses['calc'];
$next = $ses['next'] ? att_step_label($ses['next'], $ses['last']) : null;
$sum = att_month_summary($att);
$ytd = att_tardiness_year($att);     // accumulated tardiness this year

// Leave
$year = (int) date('Y');
$leave = [];
foreach (leave_types_for((int) $emp['company_id']) as $t) {
    if (!leave_type_applies($t, $emp)) continue;
    $b = leave_balance($me, $t, $year);
    if ($b['tracked']) $leave[] = ['name' => $t['name'], 'available' => $b['available'], 'pending' => $b['pending']];
}

$slip = payslips_of($me, null, 1)[0] ?? null;
$openReq = (int) db_value("SELECT (SELECT COUNT(*) FROM leave_applications WHERE employee_id = ? AND status = 'pending')
                         + (SELECT COUNT(*) FROM overtime_requests WHERE employee_id = ? AND status = 'pending')
                         + (SELECT COUNT(*) FROM schedule_change_requests WHERE employee_id = ? AND status = 'pending')
                         + (SELECT COUNT(*) FROM time_corrections WHERE employee_id = ? AND status = 'pending')
                         + (SELECT COUNT(*) FROM hr_tickets WHERE employee_id = ? AND status NOT IN ('completed','rejected'))", [$me, $me, $me, $me, $me]);
$kpi = db_row('SELECT COUNT(*) n, SUM(score * weight) / NULLIF(SUM(IF(score IS NULL, 0, weight)), 0) s FROM kpis WHERE employee_id = ? AND cycle = ?', [$me, (string) $year]);
$week = att_schedule_map([$me => $att], date('Y-m-d'), date('Y-m-d', strtotime('+6 day')))[$me] ?? [];
$h = (int) date('G');
layout_start('My portal', 'ess');
?>
<section class="ess-hero panel">
  <?= employee_photo_html($emp, 'ess-hero__photo') ?>
  <div class="ess-hero__main"><p class="muted"><?= $h < 12 ? 'Good morning' : ($h < 18 ? 'Good afternoon' : 'Good evening') ?>,</p>
    <h1><?= e($emp['first_name'] . ' ' . $emp['last_name']) ?></h1>
    <p class="muted"><?= e($emp['employee_no']) ?><?= !empty($emp['position']) ? ' · ' . e($emp['position']) : '' ?><?= !empty($emp['dept']) ? ' · ' . e($emp['dept']) : '' ?></p></div>
  <div class="ess-hero__today">
    <span class="ess-hero__label">Today</span>
    <strong><?= e(ATT_STATES[$ses['state']][0]) ?></strong>
    <span class="muted small"><?= e(att_schedule_text($sch)) ?></span>
    <?php if ($next): ?><a class="btn btn--primary btn--sm" href="attendance.php" data-no-icon><?= icon('camera') ?><?= e($next) ?></a><?php else: ?><a class="btn btn--ghost btn--sm" href="attendance.php">Time clock</a><?php endif; ?>
  </div>
</section>

<?php if ($todo): ?>
<section class="panel ess-todo"><h2><?= icon('alert-triangle') ?> Action needed <span class="count"><?= count($todo) ?></span></h2>
  <ul><?php foreach ($todo as [$label, $href, $ic]): ?><li><a href="<?= e($href) ?>"><?= icon($ic) ?><span><?= e($label) ?></span><?= icon('arrow-right') ?></a></li><?php endforeach; ?></ul></section>
<?php endif; ?>

<div class="ess-grid">
  <section class="panel ess-card"><div class="ess-card__head"><h2><?= icon('clock') ?>My attendance</h2><a class="link-more" href="attendance_history.php">Time logs <?= icon('arrow-right') ?></a></div>
    <dl class="ess-stats"><div><dt>Today</dt><dd><?= e(fmt_minutes($c['total'])) ?></dd></div><div><dt>This month</dt><dd><?= e(fmt_minutes($sum['regular_minutes'] + $sum['ot_minutes'])) ?></dd></div>
      <div><dt>Late (month)</dt><dd class="<?= $sum['late_minutes'] >= $sum['memo_limit'] ? 'neg' : '' ?>"><?= (int) $sum['late_minutes'] ?> min</dd></div><div><dt>Overtime (month)</dt><dd><?= e(fmt_minutes($sum['ot_minutes'])) ?></dd></div>
      <div><dt>Late (<?= date('Y') ?>)</dt><dd><?= (int) $ytd['times'] ?> time<?= $ytd['times'] === 1 ? '' : 's' ?><?= $ytd['minutes'] ? ' · ' . e(fmt_minutes($ytd['minutes'])) : '' ?></dd></div></dl>
    <p class="small"><a href="overtime.php?tab=mine">My overtime</a> · <a href="requests.php?action=correction">Correct a punch</a></p></section>

  <section class="panel ess-card"><div class="ess-card__head"><h2><?= icon('calendar') ?>My leave</h2><a class="link-more" href="leave.php?tab=mine">History <?= icon('arrow-right') ?></a></div>
    <?php if (!$leave): ?><p class="muted small">No leave credits set up yet.</p><?php else: ?><ul class="ess-leave"><?php foreach (array_slice($leave, 0, 4) as $l): ?>
      <li><span><?= e($l['name']) ?></span><strong><?= e(fmt_days((float) $l['available'])) ?></strong><small><?= $l['pending'] > 0 ? e(fmt_days((float) $l['pending'])) . ' pending' : 'days available' ?></small></li><?php endforeach; ?></ul><?php endif; ?>
    <a class="btn btn--primary btn--sm" href="leave.php?action=apply">Apply for leave</a></section>

  <section class="panel ess-card"><div class="ess-card__head"><h2><?= icon('landmark') ?>My payroll</h2><a class="link-more" href="payroll_history.php">Payslips <?= icon('arrow-right') ?></a></div>
    <?php if ($slip): ?><p class="ess-big">₱<?= e(number_format((float) $slip['net_pay'], 2)) ?></p><p class="muted small">Net pay · <?= e(fmt_date($slip['period_start'], 'M j')) ?>–<?= e(fmt_date($slip['period_end'], 'M j, Y')) ?></p>
      <a class="btn btn--ghost btn--sm" href="payroll_history.php?id=<?= (int) $slip['id'] ?>">View payslip</a>
    <?php else: ?><p class="muted small">No released payslips yet.</p><?php endif; ?>
    <?php if (ess_salary_history_allowed()): ?><p class="small"><a href="payroll_history.php?tab=salary">Salary history</a></p><?php endif; ?></section>

  <section class="panel ess-card"><div class="ess-card__head"><h2><?= icon('send') ?>My requests</h2><a class="link-more" href="requests.php">All <?= icon('arrow-right') ?></a></div>
    <p class="ess-big"><?= $openReq ?></p><p class="muted small">open request(s)</p>
    <p class="small"><a href="requests.php?action=schedule">Schedule change</a> · <a href="hr_tickets.php?action=new&amp;type=coe">Certificate</a> · <a href="hr_tickets.php?action=new">Other HR request</a></p></section>

  <section class="panel ess-card"><div class="ess-card__head"><h2><?= icon('graduation') ?>My performance</h2><a class="link-more" href="performance.php?mine=1">Scorecard <?= icon('arrow-right') ?></a></div>
    <?php if ((int) $kpi['n']): ?><p class="ess-big"><?= $kpi['s'] !== null ? e(number_format((float) $kpi['s'], 1)) . '%' : '—' ?></p><p class="muted small"><?= (int) $kpi['n'] ?> KPI(s) for <?= $year ?></p>
    <?php else: ?><p class="muted small">No KPIs for <?= $year ?> yet.</p><?php endif; ?>
    <p class="small"><a href="training_needs.php?mine=1">Development plan &amp; trainings</a></p></section>

  <section class="panel ess-card"><div class="ess-card__head"><h2><?= icon('calendar-clock') ?>My schedule</h2><a class="link-more" href="attendance.php">Today <?= icon('arrow-right') ?></a></div>
    <ul class="ess-week"><?php foreach ($week as $d => $s): ?><li class="<?= $d === date('Y-m-d') ? 'is-today' : '' ?>"><span><?= e(date('D j', strtotime($d))) ?></span><strong><?= e(att_schedule_text($s, true)) ?></strong></li><?php endforeach; ?></ul></section>
</div>

<div class="grid gap-5 xl:grid-cols-3">
  <section class="panel xl:col-span-2"><div class="panel__head"><h2>Announcements</h2><a class="link-more" href="announcements.php?mine=1">All <?= icon('arrow-right') ?></a></div>
    <?php if (!$anns): ?><p class="empty">No announcements.</p><?php else: ?><ul class="ann-feed"><?php foreach (array_slice($anns, 0, 4) as $a): ?>
      <li class="ann-item<?= !$a['read_at'] ? ' is-new' : '' ?>"><a href="announcements.php?id=<?= (int) $a['id'] ?>"><span class="ann-item__top"><strong><?= e($a['title']) ?></strong><span class="ann-item__chips"><?= !$a['read_at'] ? '<span class="chip chip--ready chip--xs">New</span>' : '' ?><?= (int) $a['requires_ack'] && !$a['acknowledged_at'] ? '<span class="chip chip--consent chip--xs">Acknowledge</span>' : '' ?></span></span>
        <span class="ann-item__snip"><?= e(limit_text(preg_replace('/\s+/', ' ', $a['body']), 140)) ?></span><small><?= e(fmt_date($a['publish_at'], 'M j, Y')) ?></small></a></li><?php endforeach; ?></ul><?php endif; ?></section>
  <section class="panel"><h2>My records</h2>
    <nav class="ess-links">
      <a href="my_profile.php"><?= icon('user') ?>Profile &amp; emergency contact</a><a href="my_documents.php"><?= icon('file-text') ?>My documents</a>
      <a href="benefits.php?mine=1"><?= icon('heart') ?>Benefits</a><a href="loans.php?mine=1"><?= icon('landmark') ?>Loans</a>
      <a href="property.php?mine=1"><?= icon('key') ?>Company property</a><a href="job_descriptions.php?mine=1"><?= icon('id-card') ?>Job description</a>
    </nav></section>
</div>
<?php layout_end();
