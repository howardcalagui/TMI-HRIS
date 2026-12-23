<?php
/**
 * dashboard.php — HR Dashboard for HR officers and Management.
 *   Workforce · Attendance summary (today) · Leave summary · Payroll · Recruitment · New hires · Compliance alerts ·
 *   Notifications (HR tasks, management approvals, employee alerts, evaluations, contractors' contracts) · Quick actions
 * Every number links to the page behind it. Counts follow the user's companies (company_filter); quick actions and links
 * appear only when the user has the permission.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/talent_lib.php';
require_once __DIR__ . '/includes/attendance_lib.php';
require_once __DIR__ . '/includes/approvals.php';
require_once __DIR__ . '/includes/payroll_lib.php';

$user = require_login();
ensure_permissions();
if (!user_can('dashboard.view')) { header('Location: ' . home_page()); exit; }
talent_schema();
evaluations_schedule();
$cf = fn (string $col) => company_filter($col);
$n = fn (string $sql, array $p = []) => (int) db_value($sql, $p);
$today = date('Y-m-d');
require_once __DIR__ . '/includes/edition.php';
require_once __DIR__ . '/includes/dashboard_lib.php';
gov_schema();
dash_schema();
$on = fn (string $page) => app_module_allowed($page);          // module switched on in this edition

// ---------- Classic / New view: saved to the user's profile
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['op'] ?? '') === 'view') {
    if (csrf_valid($_POST['csrf_token'] ?? null)) dash_view_save((int) $user['id'], (string) ($_POST['view'] ?? ''));
    redirect('dashboard.php');
}
$view = dash_view((int) $user['id']);

// ---------- The numbers: worked out once, kept 60 s in this session (both views); ?refresh=1 works them out again
const DASH_VARS = ['wf', 'att', 'lv', 'credits', 'period', 'prun', 'schedules', 'fb', 'pay', 'stage', 'rec', 'hires', 'comp', 'myApprovals', 'ev', 'ic', 'tasks', 'mgmt', 'trend'];
$cache = ($_GET['refresh'] ?? '') === '1' ? null : dash_cache_get($user);
if ($cache) {
    foreach (DASH_VARS as $dv) $$dv = $cache['data'][$dv] ?? null;
} else {

// ---------- Workforce
$wf = db_row("SELECT COUNT(*) total, SUM(employment_status IN ('active','on_leave')) active, SUM(employment_status IN ('active','on_leave') AND employment_type = 'probationary') prob,
                     SUM(employment_status IN ('active','on_leave') AND employment_type = 'regular') reg, SUM(employment_status IN ('active','on_leave') AND employment_type = 'independent_contractor') ic,
                     SUM(employment_status NOT IN ('active','on_leave')) inactive FROM employees WHERE deleted_at IS NULL AND " . $cf('company_id'));

// ---------- Attendance (today)
$emps = att_employees(null);
$rows = att_days($emps, $today, $today, true);
$att = ['present' => 0, 'late' => 0, 'absent' => 0, 'leave' => 0, 'undertime' => 0, 'notyet' => 0];
foreach ($rows as $r) {
    if ($r['punches']) $att['present']++;
    if ($r['calc']['late'] > 0) $att['late']++;
    if ($r['calc']['undertime'] > 0) $att['undertime']++;
    if ($r['status'] === 'Absent') $att['absent']++;
    if ($r['status'] === 'Not yet in') $att['notyet']++;
    if ($r['status'] === 'On leave') $att['leave']++;
}
$att['ot_month'] = (int) db_value("SELECT COALESCE(SUM(d.overtime_minutes), 0) FROM daily_time_records d WHERE d.work_date BETWEEN DATE_FORMAT(CURDATE(), '%Y-%m-01') AND CURDATE() AND " . $cf('d.company_id'));
$att['ot_pending'] = $n("SELECT COUNT(*) FROM overtime_requests o WHERE o.status = 'pending' AND " . $cf('o.company_id'));
$att['missing'] = $n("SELECT COUNT(*) FROM daily_time_records d WHERE d.has_missing_log = 1 AND d.work_date >= CURDATE() - INTERVAL 7 DAY AND d.status NOT IN ('approved','locked') AND " . $cf('d.company_id'));

// ---------- Leave
$lv = db_row("SELECT SUM(status = 'pending') pending, SUM(status = 'approved' AND updated_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')) approved,
                     SUM(status = 'rejected' AND updated_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')) rejected FROM leave_applications WHERE " . $cf('company_id'));
$credits = db_rows("SELECT t.code, t.name, COALESCE(SUM(b.balance), 0) bal FROM v_leave_balances b JOIN leave_types t ON t.id = b.leave_type_id JOIN employees e ON e.id = b.employee_id
                    WHERE b.leave_year = YEAR(CURDATE()) AND e.employment_status IN ('active','on_leave') AND " . $cf('e.company_id') . ' GROUP BY t.id ORDER BY t.name LIMIT 4');

// ---------- Payroll
$period = db_row('SELECT * FROM payroll_periods WHERE ' . $cf('company_id') . ' AND period_end >= CURDATE() ORDER BY period_start LIMIT 1')
       ?? db_row('SELECT * FROM payroll_periods WHERE ' . $cf('company_id') . ' ORDER BY period_start DESC LIMIT 1');
$prun = $period ? db_row("SELECT * FROM payroll_runs WHERE payroll_period_id = ? AND run_type = 'regular' AND status <> 'cancelled' ORDER BY id DESC LIMIT 1", [(int) $period['id']]) : null;
// Per pay schedule (weekly / 15-day / monthly): employees, the current period and its payroll status
$byFreq = [];
foreach (db_rows("SELECT c.PayFrequency f, COUNT(DISTINCT e.id) n FROM employees e JOIN Employee_Compensation c ON c.EmployeeID = e.id AND c.IsActive = 1
                  WHERE e.deleted_at IS NULL AND e.employment_status IN ('active','on_leave') AND " . $cf('e.company_id') . ' GROUP BY c.PayFrequency') as $r) $byFreq[$r['f']] = (int) $r['n'];
$schedules = [];
foreach (PAY_FREQUENCIES as $f => $fl) {
    $per = db_row('SELECT * FROM payroll_periods WHERE frequency = ? AND ' . $cf('company_id') . ' AND period_end >= CURDATE() ORDER BY period_start LIMIT 1', [$f])
        ?? db_row('SELECT * FROM payroll_periods WHERE frequency = ? AND ' . $cf('company_id') . ' ORDER BY period_start DESC LIMIT 1', [$f]);
    if (!$per && empty($byFreq[$f])) continue;
    $run = $per ? db_row("SELECT * FROM payroll_runs WHERE payroll_period_id = ? AND run_type = 'regular' AND status <> 'cancelled' ORDER BY id DESC LIMIT 1", [(int) $per['id']]) : null;
    $schedules[] = ['label' => $f === 'semi_monthly' ? '15-day (semi-monthly)' : $fl, 'employees' => $byFreq[$f] ?? 0, 'period' => $per, 'run' => $run];
}
// Face biometrics (last 7 days and today)
$fb = ['enrolled' => $n("SELECT COUNT(DISTINCT f.employee_id) FROM face_templates f JOIN employees e ON e.id = f.employee_id WHERE f.is_active = 1 AND e.deleted_at IS NULL AND e.employment_status IN ('active','on_leave') AND " . $cf('e.company_id')),
       'today' => $n("SELECT COUNT(*) FROM attendance_punches p WHERE p.punched_at >= CURDATE() AND " . $cf('p.company_id')),
       'flagged' => $n("SELECT COUNT(*) FROM attendance_punches p WHERE p.status = 'flagged' AND p.punched_at >= CURDATE() - INTERVAL 7 DAY AND " . $cf('p.company_id')),
       'kiosks' => $n("SELECT COUNT(*) FROM devices d WHERE d.device_type = 'kiosk' AND d.is_active = 1 AND " . $cf('d.company_id'))];
try { $fb['liveness'] = $n("SELECT COUNT(*) FROM attendance_punches p WHERE p.liveness_result IN ('failed','missing') AND p.punched_at >= CURDATE() - INTERVAL 7 DAY AND " . $cf('p.company_id')); }
catch (Throwable $e) { $fb['liveness'] = 0; }                  // before database/25_liveness.sql
$pay = ['for_review' => $n("SELECT COUNT(*) FROM payroll_runs WHERE status = 'for_review' AND " . $cf('company_id')),
        'adj' => $n("SELECT COUNT(*) FROM payroll_adjustments WHERE status = 'pending' AND " . $cf('company_id')),
        'exceptions' => $n("SELECT COUNT(*) FROM payroll_exceptions x JOIN payroll_runs r ON r.id = x.payroll_run_id WHERE x.resolved_at IS NULL AND x.severity <> 'info' AND r.status IN ('computed','for_review') AND " . $cf('r.company_id'))];

// ---------- Recruitment and new hires
$stage = array_fill_keys(array_keys(APP_STAGES), 0);
foreach (db_rows("SELECT a.status, COUNT(*) c FROM applications a JOIN job_requisitions r ON r.id = a.requisition_id WHERE r.status = 'posted' AND " . $cf('r.company_id') . ' GROUP BY a.status') as $s) $stage[app_stage($s['status'])] += (int) $s['c'];
$rec = db_row("SELECT SUM(status = 'posted') open, COALESCE(SUM(IF(status = 'posted', vacancies, 0)), 0) vac, SUM(status = 'for_approval') pending FROM job_requisitions WHERE " . $cf('company_id'));
$hires = ['month' => $n("SELECT COUNT(*) FROM employees WHERE deleted_at IS NULL AND date_hired BETWEEN DATE_FORMAT(CURDATE(), '%Y-%m-01') AND LAST_DAY(CURDATE()) AND " . $cf('company_id')),
          'week' => $n("SELECT COUNT(*) FROM employees WHERE deleted_at IS NULL AND YEARWEEK(date_hired, 1) = YEARWEEK(CURDATE(), 1) AND " . $cf('company_id')),
          'onboarding' => $n("SELECT COUNT(DISTINCT t.employee_id) FROM onboarding_tasks t JOIN employees e ON e.id = t.employee_id WHERE t.done_at IS NULL AND e.employment_status IN ('active','on_leave') AND " . $cf('e.company_id'))];

// ---------- Compliance alerts (next 30 days and overdue)
$comp = [
    'docs' => $n("SELECT COUNT(*) FROM employee_documents d JOIN employees e ON e.id = d.employee_id WHERE d.deleted_at IS NULL AND d.expiry_date IS NOT NULL AND d.expiry_date <= CURDATE() + INTERVAL 30 DAY AND e.employment_status IN ('active','on_leave') AND " . $cf('e.company_id')),
    'contracts' => $n("SELECT COUNT(*) FROM employment_contracts c JOIN employees e ON e.id = c.employee_id WHERE c.status = 'active' AND c.end_date IS NOT NULL AND c.end_date <= CURDATE() + INTERVAL 30 DAY AND " . $cf('e.company_id')),
    'ids' => $n("SELECT COUNT(*) FROM employee_government_ids g JOIN employees e ON e.id = g.employee_id WHERE g.expiry_date IS NOT NULL AND g.expiry_date <= CURDATE() + INTERVAL 30 DAY AND e.employment_status IN ('active','on_leave') AND " . $cf('e.company_id')),
    'clearance' => $n("SELECT COUNT(DISTINCT s.id) FROM separations s JOIN clearance_items c ON c.separation_id = s.id WHERE s.status = 'clearance' AND c.status = 'pending' AND " . $cf('s.company_id')),
    'medical' => $n("SELECT COUNT(*) FROM medical_exams m JOIN employees e ON e.id = m.employee_id WHERE m.id IN (SELECT MAX(x.id) FROM medical_exams x GROUP BY x.employee_id, x.exam_type) AND m.next_due_date <= CURDATE() + INTERVAL 30 DAY AND e.employment_status IN ('active','on_leave') AND " . $cf('m.company_id')),
    'training' => $n("SELECT COUNT(*) FROM employee_trainings et JOIN trainings t ON t.id = et.training_id JOIN employees e ON e.id = et.employee_id WHERE et.status = 'completed' AND et.expiry_date IS NOT NULL AND et.expiry_date <= CURDATE() + INTERVAL 60 DAY AND e.employment_status IN ('active','on_leave') AND " . $cf('t.company_id')),
];

// ---------- Notifications
$inbox = approval_inbox($user);
$myApprovals = count(array_filter($inbox, fn ($q) => approval_can_act($q, $user)));
$ev = db_row("SELECT SUM(evaluation_type = 'probationary_3rd' AND status IN ('pending','upcoming')) p3, SUM(evaluation_type = 'probationary_5th' AND status IN ('pending','upcoming')) p5,
                     SUM(evaluation_type = 'quarterly' AND status IN ('pending','upcoming')) q, SUM(status = 'overdue') overdue FROM evaluations WHERE " . $cf('company_id'));
$ic = db_row("SELECT SUM(c.end_date BETWEEN CURDATE() AND CURDATE() + INTERVAL 30 DAY) soon, SUM(c.end_date < CURDATE()) expired FROM employment_contracts c JOIN employees e ON e.id = c.employee_id
              WHERE e.employment_type = 'independent_contractor' AND e.employment_status IN ('active','on_leave') AND c.status = 'active' AND c.end_date IS NOT NULL AND " . $cf('e.company_id'));
$tasks = ['tickets' => $n("SELECT COUNT(*) FROM hr_tickets WHERE status NOT IN ('completed','rejected') AND " . $cf('company_id')),
          'separations' => $n("SELECT COUNT(*) FROM separations WHERE status IN ('filed','accepted','clearance','final_pay') AND " . $cf('company_id')),
          'onboarding_late' => $n("SELECT COUNT(*) FROM onboarding_tasks t JOIN employees e ON e.id = t.employee_id WHERE t.done_at IS NULL AND t.due_date < CURDATE() AND " . $cf('e.company_id')),
          'memos' => $n("SELECT COUNT(*) FROM attendance_memos WHERE acknowledged_at IS NULL AND " . $cf('company_id')),
          'face' => $n("SELECT COUNT(*) FROM employees e WHERE e.deleted_at IS NULL AND e.employment_status IN ('active','on_leave') AND NOT EXISTS (SELECT 1 FROM face_templates f WHERE f.employee_id = e.id AND f.is_active = 1) AND " . $cf('e.company_id'))];
$mgmt = ['requisitions' => (int) $rec['pending'], 'payroll' => $pay['for_review'], 'salary' => $n("SELECT COUNT(*) FROM salary_adjustments WHERE status = 'pending' AND " . $cf('company_id')),
         'jd' => $n("SELECT COUNT(*) FROM job_descriptions WHERE status = 'for_approval' AND " . $cf('company_id')),
         'loans' => $n("SELECT COUNT(*) FROM loans WHERE status = 'pending' AND " . $cf('company_id'))];
$trend = dash_trend($cf);                                        // employees who timed in, last 7 days (New dashboard)
$cache = dash_cache_put($user, compact(DASH_VARS));
}
$updatedAt = (int) $cache['at'];

/** A KPI tile linking to a page (link only with permission). */
function tile(string $label, $value, ?string $href, string $tone = '', ?string $sub = null): string
{
    $tag = $href ? 'a' : 'div';
    return '<' . $tag . ($href ? ' href="' . e($href) . '"' : '') . ' class="hd-tile' . ($tone ? ' hd-tile--' . $tone : '') . '"><span class="hd-tile__label">' . e($label) . '</span><strong class="hd-tile__value">' . e((string) $value) . '</strong>'
         . ($sub ? '<span class="hd-tile__sub">' . e($sub) . '</span>' : '') . '</' . $tag . '>';
}
/** A notification line. Every required check is always listed; a zero is shown muted (the check ran, nothing is due). */
function note_line(string $label, int $count, ?string $href, string $tone = 'warn'): string
{
    if ($count <= 0) $tone = 'zero';
    return '<li class="hd-note hd-note--' . $tone . '">' . ($href ? '<a href="' . e($href) . '">' : '<span>') . '<span>' . e($label) . '</span><strong>' . $count . '</strong>' . ($href ? '</a>' : '</span>') . '</li>';
}
$can = fn (string $p) => user_can($p);
$hour = (int) date('G');

/** Classic / New switch and "Updated … · Refresh" (both views). */
function dash_switch(string $view, int $updatedAt): string
{
    $other = $view === 'new' ? 'classic' : 'new';
    return '<div class="hd-switch no-print">'
        . '<span class="hd-switch__updated muted" title="The numbers are kept for up to a minute so the dashboard opens fast">Updated ' . e(date('g:i A', $updatedAt)) . ' · <a href="dashboard.php?refresh=1">' . icon('refresh') . ' Refresh</a></span>'
        . '<form method="post" action="dashboard.php" class="hd-switch__form"><input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">'
        . '<input type="hidden" name="op" value="view"><input type="hidden" name="view" value="' . $other . '">'
        . '<button class="btn ' . ($view === 'new' ? 'btn--ghost' : 'btn--primary') . ' btn--sm" type="submit">' . icon($view === 'new' ? 'layout-grid' : 'dashboard')
        . ($view === 'new' ? 'Switch to Classic view' : 'Switch to New dashboard') . '</button></form></div>';
}

if ($view === 'new') {                                      // the New dashboard (same numbers, new layout)
    require __DIR__ . '/includes/dashboard_new.php';
    exit;
}
layout_start('HR Dashboard', 'dashboard');
?>
<section class="page-head hd-head"><div>
  <p class="muted"><?= e(date('l, F j, Y')) ?></p>
  <h1><?= $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening') ?>, <?= e(explode(' ', (string) ($user['name'] ?? ''))[0] ?: 'there') ?></h1>
  <p class="muted"><?= app_edition() === 'full' ? 'Workforce, attendance, leave, payroll, recruitment and compliance at a glance.' : 'Workforce, attendance with face recognition, leave and payroll at a glance.' ?></p></div>
  <?= dash_switch('classic', $updatedAt) ?></section>

<section class="hd-quick panel" aria-label="Quick actions"><h2 class="visually-hidden">Quick actions</h2>
  <?php $qa = [
      ['Add employee', 'register_employee.php?action=create', 'user-plus', $can('employees.create')],
      ['Create job requisition', 'recruitment.php?action=new', 'file-text', $can('recruitment.manage')],
      ['Post vacancy', 'recruitment.php', 'send', $can('recruitment.manage')],
      ['Approve leave', 'leave.php?tab=all', 'calendar-check', $can('leave.manage')],
      ['Approve overtime', 'overtime.php?tab=all', 'clock', $can('overtime.manage')],
      ['Generate payroll', 'payroll.php', 'calculator', $can('payroll.manage')],
      ['Generate report', 'reports.php', 'bar-chart', $can('reports.view')],
  ];
  foreach ($qa as [$l, $h, $i, $ok]): if (!$ok || !$on($h)) continue; ?><a class="hd-quick__btn" href="<?= e($h) ?>"><?= icon($i) ?><span><?= e($l) ?></span></a><?php endforeach; ?>
</section>

<div class="hd-grid">
  <section class="panel hd-card hd-card--wide"><div class="panel__head"><h2>Workforce</h2><?php if ($can('employees.view')): ?><a class="link-more" href="register_employee.php">Employee list <?= icon('arrow-right') ?></a><?php endif; ?></div>
    <div class="hd-tiles">
      <?= tile('Total employees', (int) $wf['total'], $can('employees.view') ? 'register_employee.php' : null) ?>
      <?= tile('Active', (int) $wf['active'], $can('employees.view') ? 'register_employee.php?status=active' : null, 'ok') ?>
      <?= tile('Probationary', (int) $wf['prob'], $can('employees.view') ? 'register_employee.php?type=probationary' : null, 'info') ?>
      <?= tile('Regular', (int) $wf['reg'], $can('employees.view') ? 'register_employee.php?type=regular' : null) ?>
      <?= tile('Independent contractors', (int) $wf['ic'], $can('employees.view') ? 'register_employee.php?type=independent_contractor' : null, 'violet') ?>
      <?= tile('Inactive / separated', (int) $wf['inactive'], $can('employees.view') ? 'register_employee.php?status=separated' : null, 'muted') ?>
    </div></section>

  <section class="panel hd-card hd-card--wide"><div class="panel__head"><h2>Attendance today</h2><?php if ($can('reports.view')): ?><a class="link-more" href="daily_logs.php">Daily logs <?= icon('arrow-right') ?></a><?php endif; ?></div>
    <div class="hd-tiles">
      <?= tile('Present', $att['present'], $can('reports.view') ? 'daily_logs.php?show=in' : null, 'ok', $att['notyet'] ? $att['notyet'] . ' not yet in' : null) ?>
      <?= tile('Late', $att['late'], $can('reports.view') ? 'daily_logs.php?show=late' : null, 'warn') ?>
      <?= tile('Absent', $att['absent'], $can('reports.view') ? 'daily_logs.php?show=notyet' : null, 'bad') ?>
      <?= tile('On leave', $att['leave'], $can('leave.manage') ? 'leave.php?tab=all' : null, 'info') ?>
      <?= tile('Undertime', $att['undertime'], $can('attendance.manage') ? 'timelog.php?status=Undertime' : null, 'warn') ?>
      <?= tile('Overtime (month)', att_hm($att['ot_month']), $can('overtime.manage') ? 'overtime.php?tab=all' : null, 'violet', $att['ot_pending'] ? $att['ot_pending'] . ' request(s) pending' : 'approved hours') ?>
      <?= tile('Missing time log', $att['missing'], $can('attendance.manage') ? 'timelog.php?status=Incomplete&from=' . date('Y-m-d', strtotime('-7 day')) : null, 'bad', 'last 7 days') ?>
    </div></section>

  <section class="panel hd-card"><div class="panel__head"><h2>Leave</h2><?php if ($can('leave.manage')): ?><a class="link-more" href="leave.php?tab=all">Requests <?= icon('arrow-right') ?></a><?php endif; ?></div>
    <div class="hd-tiles hd-tiles--3">
      <?= tile('Pending', (int) $lv['pending'], $can('leave.manage') ? 'leave.php?tab=all&status=pending' : null, 'warn') ?>
      <?= tile('Approved', (int) $lv['approved'], $can('leave.manage') ? 'leave.php?tab=all&status=approved' : null, 'ok', 'this month') ?>
      <?= tile('Rejected', (int) $lv['rejected'], $can('leave.manage') ? 'leave.php?tab=all&status=rejected' : null, 'bad', 'this month') ?>
    </div>
    <?php if ($credits): ?><p class="hd-sub">Remaining leave credits (all employees, <?= date('Y') ?>)</p><ul class="hd-mini"><?php foreach ($credits as $c): ?><li><span><?= e($c['name']) ?></span><strong><?= e(rtrim(rtrim(number_format((float) $c['bal'], 1), '0'), '.')) ?> day(s)</strong></li><?php endforeach; ?></ul><?php endif; ?></section>

  <section class="panel hd-card"><div class="panel__head"><h2>Payroll</h2><?php if ($can('payroll.manage') || $can('payroll.approve')): ?><a class="link-more" href="payroll.php">Payroll <?= icon('arrow-right') ?></a><?php endif; ?></div>
    <?php if ($schedules): ?><ul class="hd-sched"><?php foreach ($schedules as $sc): ?>
      <li><div><strong><?= e($sc['label']) ?></strong><span class="muted small"><?= (int) $sc['employees'] ?> employee(s)</span></div>
        <div><?php if ($sc['period']): ?><span><?= e(fmt_date($sc['period']['period_start'], 'M j')) ?> – <?= e(fmt_date($sc['period']['period_end'], 'M j')) ?></span><span class="muted small">pay <?= e(fmt_date($sc['period']['pay_date'], 'M j')) ?></span><?php else: ?><span class="muted small">No period yet</span><?php endif; ?></div>
        <div><?php if ($sc['run'] && ($can('payroll.manage') || $can('payroll.approve'))): ?><a href="payroll.php?run=<?= (int) $sc['run']['id'] ?>"><?= hrx_chip(PAY_RUN_STATUS, $sc['run']['status']) ?></a><?php elseif ($sc['run']): ?><?= hrx_chip(PAY_RUN_STATUS, $sc['run']['status']) ?><?php else: ?><span class="chip chip--muted chip--xs"><?= $sc['period'] ? 'Not generated' : '—' ?></span><?php endif; ?></div></li>
    <?php endforeach; ?></ul><?php else: ?><p class="muted">No pay period yet — create them in Payroll → Pay periods.</p><?php endif; ?>
    <div class="hd-tiles hd-tiles--3">
      <?= tile('Pending approval', $pay['for_review'], ($can('payroll.approve') || $can('payroll.manage')) ? 'payroll.php' : null, 'warn') ?>
      <?= tile('Adjustments to approve', $pay['adj'], ($can('payroll.approve') || $can('payroll.manage')) ? 'payroll.php?tab=adjustments' : null) ?>
      <?= tile('Payroll exceptions', $pay['exceptions'], $prun && ($can('payroll.manage') || $can('payroll.approve')) ? 'payroll.php?run=' . (int) $prun['id'] . '#exceptions' : null, 'bad') ?>
    </div></section>

  <?php if ($on('enroll.php')): ?>
  <section class="panel hd-card"><div class="panel__head"><h2>Face biometrics</h2><?php if ($can('attendance.manage')): ?><a class="link-more" href="attendance_exceptions.php">Exceptions <?= icon('arrow-right') ?></a><?php endif; ?></div>
    <div class="hd-tiles hd-tiles--3">
      <?= tile('Faces enrolled', $fb['enrolled'] . ' / ' . (int) $wf['active'], $can('face.enroll') ? 'enroll.php' : null, $fb['enrolled'] >= (int) $wf['active'] ? 'ok' : 'warn', $tasks['face'] ? $tasks['face'] . ' not enrolled' : 'everyone enrolled') ?>
      <?= tile('Punches today', $fb['today'], $can('attendance.manage') ? 'timelog.php' : null, 'info') ?>
      <?= tile('Flagged punches', $fb['flagged'], $can('attendance.manage') ? 'attendance_exceptions.php' : null, 'bad', 'last 7 days — review') ?>
      <?= tile('Liveness not confirmed', $fb['liveness'], $can('attendance.manage') ? 'attendance_exceptions.php' : null, 'warn', 'last 7 days') ?>
      <?= tile('Kiosks', $fb['kiosks'], $can('attendance.manage') ? 'kiosks.php' : null, '', 'registered devices') ?>
    </div></section>
  <?php endif; ?>

  <?php if ($on('recruitment.php')): ?>
  <section class="panel hd-card"><div class="panel__head"><h2>Recruitment</h2><?php if ($can('recruitment.manage') || $can('recruitment.approve')): ?><a class="link-more" href="recruitment.php">Recruitment <?= icon('arrow-right') ?></a><?php endif; ?></div>
    <div class="hd-tiles hd-tiles--3">
      <?php $rl = ($can('recruitment.manage') || $can('recruitment.approve')); ?>
      <?= tile('Open positions', (int) $rec['open'], $rl ? 'recruitment.php' : null, 'info', (int) $rec['vac'] . ' vacancies') ?>
      <?= tile('Applicants', $stage['applied'], $rl ? 'recruitment.php?tab=pipeline' : null) ?>
      <?= tile('For interview', $stage['interview'], $rl ? 'recruitment.php?tab=interviews' : null, 'warn') ?>
      <?= tile('For assessment', $stage['assessment'], $rl ? 'recruitment.php?tab=pipeline' : null, 'warn') ?>
      <?= tile('Job offers', $stage['offer'], $rl ? 'recruitment.php?tab=pipeline' : null, 'violet') ?>
      <?= tile('Hired (open reqs)', $stage['hired'], $rl ? 'recruitment.php?tab=pipeline' : null, 'ok') ?>
    </div></section>

  <?php endif; ?>
  <?php if ($on('onboarding.php')): ?>
  <section class="panel hd-card"><div class="panel__head"><h2>New hires</h2><?php if ($can('onboarding.manage')): ?><a class="link-more" href="onboarding.php">Onboarding <?= icon('arrow-right') ?></a><?php endif; ?></div>
    <div class="hd-tiles hd-tiles--3">
      <?= tile('This month', $hires['month'], $can('onboarding.manage') ? 'onboarding.php' : null, 'info') ?>
      <?= tile('This week', $hires['week'], $can('onboarding.manage') ? 'onboarding.php' : null) ?>
      <?= tile('Pending onboarding', $hires['onboarding'], $can('onboarding.manage') ? 'onboarding.php' : null, 'warn') ?>
    </div></section>

  <?php endif; ?>
  <section class="panel hd-card"><div class="panel__head"><h2>Compliance alerts</h2><span class="muted small">due within 30 days or overdue</span></div>
    <ul class="hd-notes">
      <?= $on('documents.php') ? note_line('Expiring employee documents', $comp['docs'], $can('documents.manage') ? 'register_employee.php' : null) : '' ?>
      <?= $on('contracts.php') ? note_line('Expiring contracts', $comp['contracts'], $can('contracts.manage') ? 'contracts.php' : null) : '' ?>
      <?= note_line('Expiring IDs (government IDs)', $comp['ids'], $can('documents.manage') ? 'register_employee.php' : null) ?>
      <?= $on('separations.php') ? note_line('Clearances pending (separating employees)', $comp['clearance'], $can('separation.manage') ? 'separations.php' : null) : '' ?>
      <?= $on('medical.php') ? note_line('Medical examinations due', $comp['medical'], $can('medical.manage') ? 'medical.php' : null) : '' ?>
      <?= $on('trainings.php') ? note_line('Training / certification expiring (60 days)', $comp['training'], $can('trainings.manage') ? 'trainings.php?tab=compliance' : null) : '' ?>
      <?= note_line('Active employees without face enrollment', $tasks['face'], $can('face.enroll') ? 'enroll.php' : null, 'info') ?>
    </ul>
    </section>

  <section class="panel hd-card hd-card--wide"><div class="panel__head"><h2>Notifications</h2><a class="link-more" href="notifications.php">All notifications <?= icon('arrow-right') ?></a></div>
    <div class="hd-cols">
      <div><h3>HR tasks</h3><ul class="hd-notes">
        <?= $on('hr_tickets.php') ? note_line('HR request tickets open', $tasks['tickets'], $can('tickets.manage') ? 'hr_tickets.php' : null) : '' ?>
        <?= $on('separations.php') ? note_line('Separations in progress', $tasks['separations'], $can('separation.manage') ? 'separations.php' : null) : '' ?>
        <?= $on('onboarding.php') ? note_line('Onboarding tasks overdue', $tasks['onboarding_late'], $can('onboarding.manage') ? 'onboarding.php' : null, 'bad') : '' ?>
        <?= note_line('Overtime requests pending', $att['ot_pending'], $can('overtime.manage') ? 'overtime.php?tab=all' : null) ?>
      </ul></div>
      <div><h3>Management approvals</h3><ul class="hd-notes">
        <?= note_line('Waiting for your approval', $myApprovals, 'approvals.php', 'bad') ?>
        <?= $on('recruitment.php') ? note_line('Job requisitions', $mgmt['requisitions'], ($can('recruitment.approve') || $can('recruitment.manage')) ? 'recruitment.php' : null) : '' ?>
        <?= note_line('Payroll runs', $mgmt['payroll'], ($can('payroll.approve') || $can('payroll.manage')) ? 'payroll.php' : null) ?>
        <?= note_line('Salary adjustments', $mgmt['salary'], $can('salary.view') ? 'salary_adjustments.php?status=pending' : null) ?>
        <?= $on('job_descriptions.php?show=pending') ? note_line('Job descriptions', $mgmt['jd'], $can('jd.approve') ? 'job_descriptions.php?show=pending' : null) : '' ?>
        <?= note_line('Loans and advances', $mgmt['loans'], $can('loans.approve') ? 'loans.php?status=pending' : null) ?>
      </ul></div>
      <div><h3>Employee alerts</h3><ul class="hd-notes">
        <?= $on('evaluations.php') ? note_line('Evaluation for probationary — 3rd month', (int) $ev['p3'], ($can('evaluations.manage') ? 'evaluations.php' : null), 'info') : '' ?>
        <?= $on('evaluations.php') ? note_line('Evaluation for probationary — 5th month', (int) $ev['p5'], ($can('evaluations.manage') ? 'evaluations.php' : null), 'info') : '' ?>
        <?= $on('evaluations.php') ? note_line('Evaluation for regular — quarterly', (int) $ev['q'], ($can('evaluations.manage') ? 'evaluations.php' : null), 'info') : '' ?>
        <?= $on('evaluations.php') ? note_line('Overdue evaluations', (int) $ev['overdue'], ($can('evaluations.manage') ? 'evaluations.php' : null), 'bad') : '' ?>
        <?= $on('contracts.php') ? note_line('Independent contractors — contract expiring soon', (int) $ic['soon'], $can('contracts.manage') ? 'contracts.php' : null) : '' ?>
        <?= $on('contracts.php') ? note_line('Independent contractors — contract expired', (int) $ic['expired'], $can('contracts.manage') ? 'contracts.php' : null, 'bad') : '' ?>
        <?= note_line('Tardiness memos not acknowledged', $tasks['memos'], $can('memos.manage') ? 'memos.php' : null) ?>
      </ul></div>
    </div></section>
</div>
<?php layout_end();
