<?php
/**
 * dashboard_new.php — the New HR dashboard (included by dashboard.php when the user chose it). Same numbers as the Classic
 * view (worked out once in dashboard.php, cached 60 s), shown as:
 *   headline cards · "Needs attention" (only what has something due, most urgent first) · attendance today (chart + 7-day
 *   trend) · workforce (chart) · face biometrics · payroll schedules · recruitment funnel · leave · new hires · quick actions.
 * Interactive: every number, bar and slice opens the page behind it (only when the user may open it); cards can be
 * collapsed and hidden (Customize; remembered in this browser). Charts load only on this view and draw when they scroll
 * into sight, so the page opens fast. Read-only.
 */
declare(strict_types=1);

$empLink  = $can('employees.view');
$repLink  = $can('reports.view');
$firstName = explode(' ', (string) ($user['name'] ?? ''))[0] ?: 'there';

// Attendance rate: present out of those expected today (present + absent + not yet in; on leave not expected)
$expected = $att['present'] + $att['absent'] + $att['notyet'];
$rate = $expected ? (int) round($att['present'] * 100 / $expected) : 0;

// Next pay day: the soonest current pay period
$next = null;
foreach ($schedules as $sc) if ($sc['period'] && (!$next || $sc['period']['pay_date'] < $next['period']['pay_date'])) $next = $sc;

// "Needs attention": every check of the Classic view; only those with something due are shown, most urgent first
$items = [];
$add = function (string $label, int $n, ?string $href, string $tone, string $group) use (&$items): void {
    $items[] = ['label' => $label, 'n' => $n, 'href' => $href, 'tone' => $tone, 'group' => $group];
};
$add('Waiting for your approval', (int) $myApprovals, 'approvals.php', 'bad', 'Approvals');
$add('Missing time logs (last 7 days)', (int) $att['missing'], $can('attendance.manage') ? 'timelog.php?status=Incomplete&from=' . date('Y-m-d', strtotime('-7 day')) : null, 'bad', 'Attendance');
if ($on('enroll.php')) $add('Flagged punches (last 7 days)', (int) $fb['flagged'], $can('attendance.manage') ? 'attendance_exceptions.php' : null, 'bad', 'Attendance');
$add('Overtime requests pending', (int) $att['ot_pending'], $can('overtime.manage') ? 'overtime.php?tab=all' : null, 'warn', 'Attendance');
$add('Leave requests pending', (int) $lv['pending'], $can('leave.manage') ? 'leave.php?tab=all&status=pending' : null, 'warn', 'Leave');
if ($on('documents.php')) $add('Expiring employee documents', (int) $comp['docs'], $can('documents.manage') ? 'register_employee.php' : null, 'warn', 'Compliance');
if ($on('contracts.php')) $add('Expiring contracts', (int) $comp['contracts'], $can('contracts.manage') ? 'contracts.php' : null, 'warn', 'Compliance');
$add('Expiring government IDs', (int) $comp['ids'], $can('documents.manage') ? 'register_employee.php' : null, 'warn', 'Compliance');
if ($on('separations.php')) $add('Clearances pending', (int) $comp['clearance'], $can('separation.manage') ? 'separations.php' : null, 'warn', 'Compliance');
if ($on('medical.php')) $add('Medical examinations due', (int) $comp['medical'], $can('medical.manage') ? 'medical.php' : null, 'warn', 'Compliance');
if ($on('trainings.php')) $add('Training / certification expiring', (int) $comp['training'], $can('trainings.manage') ? 'trainings.php?tab=compliance' : null, 'warn', 'Compliance');
$add('Payroll runs to approve', (int) $mgmt['payroll'], ($can('payroll.approve') || $can('payroll.manage')) ? 'payroll.php' : null, 'warn', 'Payroll');
$add('Payroll adjustments to approve', (int) $pay['adj'], ($can('payroll.approve') || $can('payroll.manage')) ? 'payroll.php?tab=adjustments' : null, 'warn', 'Payroll');
$add('Payroll exceptions', (int) $pay['exceptions'], $prun && ($can('payroll.manage') || $can('payroll.approve')) ? 'payroll.php?run=' . (int) $prun['id'] . '#exceptions' : null, 'bad', 'Payroll');
$add('Salary adjustments', (int) $mgmt['salary'], $can('salary.view') ? 'salary_adjustments.php?status=pending' : null, 'warn', 'Approvals');
$add('Loans and advances', (int) $mgmt['loans'], $can('loans.approve') ? 'loans.php?status=pending' : null, 'warn', 'Approvals');
if ($on('recruitment.php')) $add('Job requisitions', (int) $mgmt['requisitions'], ($can('recruitment.approve') || $can('recruitment.manage')) ? 'recruitment.php' : null, 'warn', 'Approvals');
if ($on('job_descriptions.php?show=pending')) $add('Job descriptions', (int) $mgmt['jd'], $can('jd.approve') ? 'job_descriptions.php?show=pending' : null, 'warn', 'Approvals');
if ($on('hr_tickets.php')) $add('HR request tickets open', (int) $tasks['tickets'], $can('tickets.manage') ? 'hr_tickets.php' : null, 'warn', 'HR tasks');
if ($on('separations.php')) $add('Separations in progress', (int) $tasks['separations'], $can('separation.manage') ? 'separations.php' : null, 'info', 'HR tasks');
if ($on('onboarding.php')) $add('Onboarding tasks overdue', (int) $tasks['onboarding_late'], $can('onboarding.manage') ? 'onboarding.php' : null, 'bad', 'HR tasks');
$add('Tardiness memos not acknowledged', (int) $tasks['memos'], $can('memos.manage') ? 'memos.php' : null, 'warn', 'HR tasks');
if ($on('evaluations.php')) {
    $add('Overdue evaluations', (int) $ev['overdue'], $can('evaluations.manage') ? 'evaluations.php' : null, 'bad', 'Evaluations');
    $add('Probationary evaluations — 3rd month', (int) $ev['p3'], $can('evaluations.manage') ? 'evaluations.php' : null, 'info', 'Evaluations');
    $add('Probationary evaluations — 5th month', (int) $ev['p5'], $can('evaluations.manage') ? 'evaluations.php' : null, 'info', 'Evaluations');
    $add('Quarterly evaluations (regular)', (int) $ev['q'], $can('evaluations.manage') ? 'evaluations.php' : null, 'info', 'Evaluations');
}
if ($on('contracts.php')) {
    $add('Contractor contracts expired', (int) $ic['expired'], $can('contracts.manage') ? 'contracts.php' : null, 'bad', 'Contracts');
    $add('Contractor contracts expiring soon', (int) $ic['soon'], $can('contracts.manage') ? 'contracts.php' : null, 'warn', 'Contracts');
}
$add('Active employees without face enrollment', (int) $tasks['face'], $can('face.enroll') ? 'enroll.php' : null, 'info', 'Face');
$rank = ['bad' => 0, 'warn' => 1, 'info' => 2];
usort($items, fn ($a, $b) => [$rank[$a['tone']], -$a['n']] <=> [$rank[$b['tone']], -$b['n']]);
$due = array_values(array_filter($items, fn ($i) => $i['n'] > 0));
$dueTotal = array_sum(array_column($due, 'n'));
$compTotal = array_sum(array_map('intval', $comp));

$quick = array_values(array_filter([
    ['Add employee', 'register_employee.php?action=create', 'user-plus', $can('employees.create')],
    ['Approvals', 'approvals.php', 'check-circle', true],
    ['Approve leave', 'leave.php?tab=all', 'calendar-check', $can('leave.manage')],
    ['Approve overtime', 'overtime.php?tab=all', 'clock', $can('overtime.manage')],
    ['Daily logs', 'daily_logs.php', 'list-checks', $can('reports.view')],
    ['Generate payroll', 'payroll.php', 'calculator', $can('payroll.manage')],
    ['Job requisition', 'recruitment.php?action=new', 'file-text', $can('recruitment.manage')],
    ['Generate report', 'reports.php', 'bar-chart', $can('reports.view')],
], fn ($q) => $q[3] && $on($q[1])));

// chart data (numbers only; links are decided here so a click never opens a page the user may not use)
$onTime = max(0, $att['present'] - $att['late']);
$others = max(0, (int) $wf['active'] - (int) $wf['prob'] - (int) $wf['reg'] - (int) $wf['ic']);
$chart = [
    'att' => [
        ['label' => 'On time', 'n' => $onTime, 'color' => '#16a34a', 'href' => $repLink ? 'daily_logs.php?show=in' : null],
        ['label' => 'Late', 'n' => (int) $att['late'], 'color' => '#f59e0b', 'href' => $repLink ? 'daily_logs.php?show=late' : null],
        ['label' => 'Absent', 'n' => (int) $att['absent'], 'color' => '#ef4444', 'href' => $repLink ? 'daily_logs.php?show=notyet' : null],
        ['label' => 'On leave', 'n' => (int) $att['leave'], 'color' => '#0ea5e9', 'href' => $can('leave.manage') ? 'leave.php?tab=all' : null],
        ['label' => 'Not yet in', 'n' => (int) $att['notyet'], 'color' => '#94a3b8', 'href' => $repLink ? 'daily_logs.php?show=notyet' : null],
    ],
    'trend' => array_map(fn ($t) => $t + ['href' => $repLink ? 'daily_logs.php?date=' . $t['date'] : null], $trend),
    'wf' => [
        ['label' => 'Regular', 'n' => (int) $wf['reg'], 'color' => '#2563eb', 'href' => $empLink ? 'register_employee.php?type=regular&status=current' : null],
        ['label' => 'Probationary', 'n' => (int) $wf['prob'], 'color' => '#8b5cf6', 'href' => $empLink ? 'register_employee.php?type=probationary&status=current' : null],
        ['label' => 'Independent contractors', 'n' => (int) $wf['ic'], 'color' => '#0d9488', 'href' => $empLink ? 'register_employee.php?type=independent_contractor&status=current' : null],
        ['label' => 'Other types', 'n' => $others, 'color' => '#f59e0b', 'href' => $empLink ? 'register_employee.php?status=current' : null],
    ],
];
$chart['att'] = array_values(array_filter($chart['att'], fn ($s) => $s['n'] > 0));
$chart['wf'] = array_values(array_filter($chart['wf'], fn ($s) => $s['n'] > 0));

/** One card: header with title, optional link, collapse button. */
function hd2_card_open(string $key, string $title, string $icon, ?string $href = null, ?string $linkText = null, string $class = ''): string
{
    return '<section class="hd2-card ' . $class . '" data-card="' . e($key) . '" aria-labelledby="hd2-' . e($key) . '-t">'
        . '<header class="hd2-card__head"><h2 id="hd2-' . e($key) . '-t">' . icon($icon) . e($title) . '</h2>'
        . ($href ? '<a class="hd2-card__more" href="' . e($href) . '">' . e($linkText ?? 'Open') . icon('arrow-right') . '</a>' : '')
        . '<button class="hd2-card__toggle" type="button" aria-expanded="true" aria-label="Collapse ' . e($title) . '" title="Collapse">' . icon('chevron-down') . '</button></header>'
        . '<div class="hd2-card__body">';
}
function hd2_stat(string $label, $value, ?string $href, string $tone = '', ?string $sub = null): string
{
    $tag = $href ? 'a' : 'div';
    return '<' . $tag . ($href ? ' href="' . e($href) . '"' : '') . ' class="hd2-stat' . ($tone ? ' hd2-stat--' . $tone : '') . '"><span class="hd2-stat__value">' . e((string) $value) . '</span><span class="hd2-stat__label">' . e($label) . '</span>'
        . ($sub ? '<span class="hd2-stat__sub">' . e($sub) . '</span>' : '') . '</' . $tag . '>';
}
$cards = ['actions' => 'Needs attention', 'attendance' => 'Attendance today', 'workforce' => 'Workforce', 'quick' => 'Quick actions', 'leave' => 'Leave', 'payroll' => 'Payroll'];
if ($on('enroll.php')) $cards['face'] = 'Face biometrics';
if ($on('recruitment.php')) $cards['recruitment'] = 'Recruitment';

layout_start('HR Dashboard', 'dashboard');
?>
<div class="hd2" id="hd2" data-user="<?= (int) $user['id'] ?>">
<section class="page-head hd2-head">
  <div>
    <p class="muted"><?= e(date('l, F j, Y')) ?></p>
    <h1><?= $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening') ?>, <?= e($firstName) ?></h1>
    <p class="muted"><?= $dueTotal ? 'You have ' . count($due) . ' item' . (count($due) === 1 ? '' : 's') . ' that need attention.' : 'Everything is up to date.' ?></p>
  </div>
  <div class="hd2-head__tools">
    <?= dash_switch('new', $updatedAt) ?>
    <button class="btn btn--ghost btn--sm no-print" type="button" id="hd2Customize" aria-expanded="false" aria-controls="hd2Custom"><?= icon('sliders') ?>Customize</button>
  </div>
</section>

<section class="panel hd2-custom no-print" id="hd2Custom" hidden aria-label="Customize the dashboard">
  <p class="hd2-custom__title">Show these cards <span class="muted">(remembered in this browser)</span></p>
  <div class="hd2-custom__list">
    <?php foreach ($cards as $ck => $cl): ?><label><input type="checkbox" value="<?= e($ck) ?>" checked> <?= e($cl) ?></label><?php endforeach; ?>
  </div>
  <button class="btn btn--ghost btn--sm" type="button" id="hd2Reset">Show all and expand all</button>
</section>

<div class="hd2-kpis">
  <a class="hd2-kpi" href="<?= e($empLink ? 'register_employee.php?tab=dashboard' : '#') ?>"<?= $empLink ? '' : ' aria-disabled="true"' ?>>
    <span class="hd2-kpi__icon hd2-kpi__icon--blue"><?= icon('users') ?></span>
    <span class="hd2-kpi__label">Active employees</span><strong class="hd2-kpi__value"><?= (int) $wf['active'] ?></strong>
    <span class="hd2-kpi__sub"><?= (int) $wf['total'] ?> records · <?= (int) $wf['prob'] ?> probationary</span></a>
  <a class="hd2-kpi" href="<?= e($repLink ? 'daily_logs.php' : '#') ?>">
    <span class="hd2-ring" style="--p: <?= $rate ?>" role="img" aria-label="Attendance <?= $rate ?> percent"><span><?= $rate ?>%</span></span>
    <span class="hd2-kpi__label">Attendance today</span><strong class="hd2-kpi__value"><?= (int) $att['present'] ?><small> / <?= $expected ?></small></strong>
    <span class="hd2-kpi__sub"><?= (int) $att['late'] ?> late · <?= (int) $att['notyet'] ?> not yet in</span></a>
  <a class="hd2-kpi<?= $myApprovals ? ' hd2-kpi--alert' : '' ?>" href="approvals.php">
    <span class="hd2-kpi__icon hd2-kpi__icon--red"><?= icon('check-circle') ?></span>
    <span class="hd2-kpi__label">Your approvals</span><strong class="hd2-kpi__value"><?= (int) $myApprovals ?></strong>
    <span class="hd2-kpi__sub"><?= $myApprovals ? 'waiting for you' : 'nothing waiting' ?></span></a>
  <a class="hd2-kpi" href="<?= e($can('leave.manage') ? 'leave.php?tab=all&status=pending' : '#') ?>">
    <span class="hd2-kpi__icon hd2-kpi__icon--amber"><?= icon('calendar') ?></span>
    <span class="hd2-kpi__label">Leave pending</span><strong class="hd2-kpi__value"><?= (int) $lv['pending'] ?></strong>
    <span class="hd2-kpi__sub"><?= (int) $att['leave'] ?> on leave today</span></a>
  <a class="hd2-kpi" href="<?= e(($can('payroll.manage') || $can('payroll.approve')) ? 'payroll.php' : '#') ?>">
    <span class="hd2-kpi__icon hd2-kpi__icon--violet"><?= icon('landmark') ?></span>
    <span class="hd2-kpi__label">Next pay day</span><strong class="hd2-kpi__value hd2-kpi__value--sm"><?= $next ? e(fmt_date($next['period']['pay_date'], 'M j')) : '—' ?></strong>
    <span class="hd2-kpi__sub"><?= $next ? e($next['label']) . ' · ' . e($next['run'] ? PAY_RUN_STATUS[$next['run']['status']][0] ?? $next['run']['status'] : 'not generated') : 'no pay period yet' ?></span></a>
  <a class="hd2-kpi<?= $compTotal ? ' hd2-kpi--warn' : '' ?>" href="#hd2-actions">
    <span class="hd2-kpi__icon hd2-kpi__icon--teal"><?= icon('shield') ?></span>
    <span class="hd2-kpi__label">Compliance alerts</span><strong class="hd2-kpi__value"><?= $compTotal ?></strong>
    <span class="hd2-kpi__sub">due within 30 days or overdue</span></a>
</div>

<div class="hd2-grid">
  <div class="hd2-col hd2-col--main">
    <?= hd2_card_open('attendance', 'Attendance today', 'calendar-check', $repLink ? 'daily_logs.php' : null, 'Daily logs') ?>
      <div class="hd2-att">
        <div class="hd2-chart hd2-chart--donut"><canvas id="hd2AttChart" role="img" aria-label="Attendance today"></canvas>
          <div class="hd2-donut-center"><strong><?= (int) $att['present'] ?></strong><span>present</span></div></div>
        <ul class="hd2-legend">
          <?php foreach ($chart['att'] as $s): ?><li><?= $s['href'] ? '<a href="' . e($s['href']) . '">' : '<span>' ?><i style="background: <?= e($s['color']) ?>"></i><?= e($s['label']) ?><strong><?= (int) $s['n'] ?></strong><?= $s['href'] ? '</a>' : '</span>' ?></li><?php endforeach; ?>
          <?php if (!$chart['att']): ?><li class="muted">No one is scheduled yet today.</li><?php endif; ?>
        </ul>
      </div>
      <div class="hd2-stats hd2-stats--4">
        <?= hd2_stat('Undertime', (int) $att['undertime'], $can('attendance.manage') ? 'timelog.php?status=Undertime' : null, 'warn') ?>
        <?= hd2_stat('Overtime this month', att_hm($att['ot_month']), $can('overtime.manage') ? 'overtime.php?tab=all' : null, 'violet', $att['ot_pending'] ? $att['ot_pending'] . ' pending' : null) ?>
        <?= hd2_stat('Missing time logs', (int) $att['missing'], $can('attendance.manage') ? 'timelog.php?status=Incomplete&from=' . date('Y-m-d', strtotime('-7 day')) : null, 'bad', 'last 7 days') ?>
        <?= hd2_stat('On leave', (int) $att['leave'], $can('leave.manage') ? 'leave.php?tab=all' : null, 'info') ?>
      </div>
      <p class="hd2-sub">Employees who timed in · last 7 days</p>
      <div class="hd2-chart hd2-chart--bar"><canvas id="hd2TrendChart" role="img" aria-label="Employees who timed in, last 7 days"></canvas></div>
    </div></section>

    <?= hd2_card_open('workforce', 'Workforce', 'users', $empLink ? 'register_employee.php?tab=dashboard' : null, 'Employee dashboard') ?>
      <div class="hd2-att">
        <div class="hd2-chart hd2-chart--donut"><canvas id="hd2WfChart" role="img" aria-label="Active employees by employment type"></canvas>
          <div class="hd2-donut-center"><strong><?= (int) $wf['active'] ?></strong><span>active</span></div></div>
        <ul class="hd2-legend">
          <?php foreach ($chart['wf'] as $s): ?><li><?= $s['href'] ? '<a href="' . e($s['href']) . '">' : '<span>' ?><i style="background: <?= e($s['color']) ?>"></i><?= e($s['label']) ?><strong><?= (int) $s['n'] ?></strong><?= $s['href'] ? '</a>' : '</span>' ?></li><?php endforeach; ?>
          <li><?= $empLink ? '<a href="register_employee.php?status=separated">' : '<span>' ?><i style="background: #cbd5e1"></i>Inactive / separated<strong><?= (int) $wf['inactive'] ?></strong><?= $empLink ? '</a>' : '</span>' ?></li>
        </ul>
      </div>
      <?php if ($on('onboarding.php')): ?>
      <div class="hd2-stats hd2-stats--3">
        <?= hd2_stat('Hired this month', (int) $hires['month'], $can('onboarding.manage') ? 'onboarding.php' : null, 'info') ?>
        <?= hd2_stat('Hired this week', (int) $hires['week'], $can('onboarding.manage') ? 'onboarding.php' : null) ?>
        <?= hd2_stat('Pending onboarding', (int) $hires['onboarding'], $can('onboarding.manage') ? 'onboarding.php' : null, 'warn') ?>
      </div>
      <?php endif; ?>
    </div></section>

    <?php if ($on('enroll.php')): $act = max(1, (int) $wf['active']); $pct = min(100, (int) round($fb['enrolled'] * 100 / $act)); ?>
    <?= hd2_card_open('face', 'Face biometrics', 'scan-face', $can('attendance.manage') ? 'attendance_exceptions.php' : null, 'Exceptions') ?>
      <div class="hd2-progress" role="img" aria-label="<?= $pct ?> percent of active employees enrolled">
        <div class="hd2-progress__top"><span><strong><?= (int) $fb['enrolled'] ?></strong> of <?= (int) $wf['active'] ?> active employees enrolled</span><span><?= $pct ?>%</span></div>
        <div class="hd2-progress__bar"><span style="width: <?= $pct ?>%"></span></div>
        <?php if ($tasks['face'] && $can('face.enroll')): ?><a class="hd2-progress__link" href="enroll.php"><?= (int) $tasks['face'] ?> not enrolled yet — enroll <?= icon('arrow-right') ?></a><?php endif; ?>
      </div>
      <div class="hd2-stats hd2-stats--4">
        <?= hd2_stat('Punches today', (int) $fb['today'], $can('attendance.manage') ? 'timelog.php' : null, 'info') ?>
        <?= hd2_stat('Flagged', (int) $fb['flagged'], $can('attendance.manage') ? 'attendance_exceptions.php' : null, 'bad', 'last 7 days') ?>
        <?= hd2_stat('Liveness not confirmed', (int) $fb['liveness'], $can('attendance.manage') ? 'attendance_exceptions.php' : null, 'warn', 'last 7 days') ?>
        <?= hd2_stat('Kiosks', (int) $fb['kiosks'], $can('kiosk.manage') ? 'kiosks.php' : null, '', 'registered') ?>
      </div>
    </div></section>
    <?php endif; ?>

    <?= hd2_card_open('payroll', 'Payroll', 'landmark', ($can('payroll.manage') || $can('payroll.approve')) ? 'payroll.php' : null, 'Payroll') ?>
      <?php if ($schedules): ?><ul class="hd2-sched"><?php foreach ($schedules as $sc): ?>
        <li><div><strong><?= e($sc['label']) ?></strong><span class="muted"><?= (int) $sc['employees'] ?> employee(s)</span></div>
          <div><?php if ($sc['period']): ?><span><?= e(fmt_date($sc['period']['period_start'], 'M j')) ?> – <?= e(fmt_date($sc['period']['period_end'], 'M j')) ?></span><span class="muted">pay <?= e(fmt_date($sc['period']['pay_date'], 'M j')) ?></span><?php else: ?><span class="muted">No period yet</span><?php endif; ?></div>
          <div><?php if ($sc['run'] && ($can('payroll.manage') || $can('payroll.approve'))): ?><a href="payroll.php?run=<?= (int) $sc['run']['id'] ?>"><?= hrx_chip(PAY_RUN_STATUS, $sc['run']['status']) ?></a><?php elseif ($sc['run']): ?><?= hrx_chip(PAY_RUN_STATUS, $sc['run']['status']) ?><?php else: ?><span class="chip chip--muted chip--xs"><?= $sc['period'] ? 'Not generated' : '—' ?></span><?php endif; ?></div></li>
      <?php endforeach; ?></ul><?php else: ?><p class="muted">No pay period yet — create them in Payroll → Pay periods.</p><?php endif; ?>
      <div class="hd2-stats hd2-stats--3">
        <?= hd2_stat('Pending approval', (int) $pay['for_review'], ($can('payroll.approve') || $can('payroll.manage')) ? 'payroll.php' : null, 'warn') ?>
        <?= hd2_stat('Adjustments', (int) $pay['adj'], ($can('payroll.approve') || $can('payroll.manage')) ? 'payroll.php?tab=adjustments' : null) ?>
        <?= hd2_stat('Exceptions', (int) $pay['exceptions'], $prun && ($can('payroll.manage') || $can('payroll.approve')) ? 'payroll.php?run=' . (int) $prun['id'] . '#exceptions' : null, 'bad') ?>
      </div>
    </div></section>

    <?php if ($on('recruitment.php')): $rl = ($can('recruitment.manage') || $can('recruitment.approve')); $maxStage = max(1, ...array_values(array_map('intval', $stage))); ?>
    <?= hd2_card_open('recruitment', 'Recruitment', 'user-plus', $rl ? 'recruitment.php' : null, 'Recruitment') ?>
      <p class="hd2-sub"><?= (int) $rec['open'] ?> open position(s) · <?= (int) $rec['vac'] ?> vacancies</p>
      <ul class="hd2-funnel">
        <?php foreach (APP_STAGES as $sk => [$sl]): if (!isset($stage[$sk])) continue; $w = (int) round($stage[$sk] * 100 / $maxStage); ?>
          <li><?= $rl ? '<a href="recruitment.php?tab=' . ($sk === 'interview' ? 'interviews' : 'pipeline') . '">' : '<span>' ?><span class="hd2-funnel__label"><?= e($sl) ?></span>
            <span class="hd2-funnel__bar"><span style="width: <?= max(2, $w) ?>%"></span></span><strong><?= (int) $stage[$sk] ?></strong><?= $rl ? '</a>' : '</span>' ?></li>
        <?php endforeach; ?>
      </ul>
    </div></section>
    <?php endif; ?>
  </div>

  <div class="hd2-col hd2-col--side">
    <?= hd2_card_open('actions', 'Needs attention', 'bell', 'notifications.php', 'All notifications', 'hd2-card--actions') ?>
      <div id="hd2-actions"></div>
      <?php if (!$due): ?>
        <p class="hd2-clear"><?= icon('check-circle') ?> All caught up — nothing is due.</p>
      <?php else: ?>
      <ul class="hd2-actions">
        <?php foreach ($due as $it): ?>
          <li class="hd2-action hd2-action--<?= e($it['tone']) ?>"><?= $it['href'] ? '<a href="' . e($it['href']) . '">' : '<span>' ?>
            <span class="hd2-action__dot" aria-hidden="true"></span><span class="hd2-action__text"><?= e($it['label']) ?><small><?= e($it['group']) ?></small></span><strong><?= (int) $it['n'] ?></strong><?= $it['href'] ? '</a>' : '</span>' ?></li>
        <?php endforeach; ?>
      </ul>
      <?php endif; ?>
      <details class="hd2-allchecks"><summary>Show all <?= count($items) ?> checks</summary>
        <ul class="hd2-actions hd2-actions--all"><?php foreach ($items as $it): ?><li class="hd2-action hd2-action--<?= $it['n'] ? e($it['tone']) : 'zero' ?>"><span><span class="hd2-action__dot"></span><span class="hd2-action__text"><?= e($it['label']) ?></span><strong><?= (int) $it['n'] ?></strong></span></li><?php endforeach; ?></ul>
      </details>
    </div></section>

    <?php if ($quick): ?>
    <?= hd2_card_open('quick', 'Quick actions', 'command') ?>
      <div class="hd2-quick"><?php foreach ($quick as [$l, $h, $i]): ?><a href="<?= e($h) ?>"><?= icon($i) ?><span><?= e($l) ?></span></a><?php endforeach; ?></div>
    </div></section>
    <?php endif; ?>

    <?= hd2_card_open('leave', 'Leave', 'calendar', $can('leave.manage') ? 'leave.php?tab=all' : null, 'Requests') ?>
      <div class="hd2-stats hd2-stats--3">
        <?= hd2_stat('Pending', (int) $lv['pending'], $can('leave.manage') ? 'leave.php?tab=all&status=pending' : null, 'warn') ?>
        <?= hd2_stat('Approved', (int) $lv['approved'], $can('leave.manage') ? 'leave.php?tab=all&status=approved' : null, 'ok', 'this month') ?>
        <?= hd2_stat('Rejected', (int) $lv['rejected'], $can('leave.manage') ? 'leave.php?tab=all&status=rejected' : null, 'bad', 'this month') ?>
      </div>
      <?php if ($credits): ?><p class="hd2-sub">Remaining leave credits (<?= date('Y') ?>)</p><ul class="hd2-mini"><?php foreach ($credits as $c): ?><li><span><?= e($c['name']) ?></span><strong><?= e(rtrim(rtrim(number_format((float) $c['bal'], 1), '0'), '.')) ?> day(s)</strong></li><?php endforeach; ?></ul><?php endif; ?>
    </div></section>
  </div>
</div>
<script type="application/json" id="hd2Data"><?= json_encode($chart, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
</div>
<?php layout_end(['assets/vendor/chart.umd.min.js', 'assets/dashboard_new.js']);
