<?php
require_once __DIR__ . '/brand.php';
require_once __DIR__ . '/access_lib.php';
/**
 * Shared layout: role-based sidebar with dropdown modules, top bar, main area, appearance theme.
 *   layout_start('Dashboard', 'dashboard');  ...page HTML...  layout_end(['assets/x.js']);
 * Every page also gets jQuery + DataTables (tables with data-datatable), assets/ui.js and the saved appearance
 * (light / dark / system, accent colour, sidebar style, density — see settings.php).
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/ui.php';
require_once __DIR__ . '/worktime.php';
require_once __DIR__ . '/approvals.php';

/** Which menu item is current, from the page key plus the URL (shared pages like leave.php have several entries). */
function nav_active_key(string $active, array $user): string
{
    $script = basename($_SERVER['SCRIPT_NAME'] ?? '');
    $a = (string) ($_GET['action'] ?? '');
    $tab = (string) ($_GET['tab'] ?? '');
    $hasEmp = !empty($user['employee_id']);
    return match (true) {
        $script === 'leave.php' && $a === 'apply'                          => 'leave_apply',
        $script === 'leave.php' && ($tab === 'all' || (!$hasEmp && $a === '')) => 'leave_all',
        $script === 'leave.php' && $tab === 'approve'                      => 'approvals',
        $script === 'overtime.php' && $a === 'file'                        => 'overtime_file',
        $script === 'overtime.php' && $tab === 'alerts'                    => 'overtime_alerts',
        $script === 'overtime.php' && ($tab === 'all' || (!$hasEmp && $a === '')) => 'overtime_all',
        $script === 'overtime.php' && $tab === 'approve'                   => 'approvals',
        $script === 'register_employee.php' && $a === 'create'             => 'employee_new',
        $script === 'employee_ids.php', $script === 'employee_profile.php'  => 'employees',
        $script === 'memos.php' && !user_can('memos.manage')               => 'attendance',
        $script === 'job_descriptions.php' && !empty($_GET['mine'])       => 'my_jd',
        $script === 'job_descriptions.php' && ($_GET['show'] ?? '') === 'pending' => 'jd_pending',
        default                                                            => $active,
    };
}

/**
 * The menu for the signed-in user. Each entry is a link ['link', key, href, label, icon, badge]
 * or a module with sub-modules ['group', id, label, icon, [[key, href, label, badge], …]].
 * Only modules the user's access level allows are listed; a module with one sub-module becomes a plain link.
 */
function nav_menu(array $user, int $approvalCount, int $faceWaiting): array
{
    $hasEmp = (bool) $user['employee_id'];
    $team = user_can('team.view') && team_employee_ids($user);
    $isApprover = $approvalCount > 0 || $team || user_can('leave.manage') || user_can('overtime.manage');
    $memoCount = 0;
    if (user_can('memos.manage')) {
        try { $memoCount = (int) db()->query('SELECT COUNT(*) FROM attendance_memos WHERE acknowledged_at IS NULL AND ' . company_filter('company_id'))->fetch_row()[0]; } catch (Throwable $ignored) {}
    }
    $m = [];
    if (user_can('dashboard.view'))                  $m[] = ['link', 'dashboard', 'dashboard.php', 'Dashboard', 'dashboard', null];
    elseif (user_can('team.view'))                   $m[] = ['link', 'team', 'team.php', 'Team dashboard', 'dashboard', null];
    if ($hasEmp)                                     $m[] = ['link', 'ess', 'ess.php', 'My portal', 'user', null];
    if ($isApprover) $m[] = ['link', 'approvals', 'approvals.php', 'Approvals', 'list-checks', $approvalCount ?: null];

    $g = [];
    $staffHome = !user_can('dashboard.view') && !user_can('team.view');
    if ($hasEmp && user_can('self.attendance'))      $g[] = ['attendance', 'attendance.php', 'Time clock', null];
    if ($hasEmp && user_can('self.attendance'))      $g[] = ['history', 'attendance_history.php', 'My history', null];
    if (user_can('attendance.manage'))               $g[] = ['records', 'attendance_records.php', 'Attendance records', null];
    elseif (user_can('team.view'))                   $g[] = ['records', 'attendance_records.php', 'Team attendance', null];
    if (user_can('attendance.manage') || $team)      $g[] = ['timelog', 'timelog.php', 'Time log', null];
    if (user_can('attendance.manage') || $team) {
        $excN = 0;
        try { require_once __DIR__ . '/exceptions_lib.php'; $excN = array_sum(exc_counts(user_can('attendance.manage') ? null : array_map('intval', team_employee_ids($user)))); } catch (Throwable $ignored) {}
        $g[] = ['exceptions', 'attendance_exceptions.php', 'Attendance exceptions', $excN ?: null];
    }
    if (user_can('dashboard.view') && $team)         $g[] = ['team', 'team.php', 'My team', null];
    if (user_can('attendance.manage') || $team) {
        $rqPending = 0;
        try {
            $scope = user_can('attendance.manage') ? company_filter('company_id') : 'employee_id IN (' . implode(',', array_map('intval', team_employee_ids($user)) ?: [0]) . ')';
            $rqPending = (int) db_value("SELECT (SELECT COUNT(*) FROM schedule_change_requests WHERE status = 'pending' AND $scope) + (SELECT COUNT(*) FROM time_corrections WHERE status = 'pending' AND $scope)");
        } catch (Throwable $ignored) {}
        $g[] = ['requests_approve', 'requests.php?tab=approve', 'Schedule & time requests', $rqPending ?: null];
    }
    if (user_can('attendance.ob'))                   $g[] = ['official_business', 'official_business.php', 'Official business (OB)', null];
    if (user_can('schedules.manage'))                $g[] = ['schedules', 'schedules.php', 'Schedules', null];
    if (user_can('memos.manage'))                    $g[] = ['memos', 'memos.php', 'Tardiness memos', $memoCount ?: null];
    if (user_can('kiosk.manage'))                    $g[] = ['kiosks', 'kiosks.php', 'Kiosk devices', null];
    $m[] = ['group', 'time', 'Time & Attendance', 'calendar-check', $g];

    $g = [];
    if (user_can('attendance.manage') || $team) $g[] = ['live_map', 'live_map.php', 'Live map', null];   // HR: everyone · supervisors: their team
    if (user_can('reports.view')) {
        $g[] = ['daily_logs', 'daily_logs.php', 'Daily logs', null];
        $g[] = ['reports', 'reports.php', 'Attendance summary & DTR', null];
    }
    $m[] = ['group', 'monitor', 'Monitoring & reports', 'bar-chart', $g];

    $g = [];
    if (user_can('face.enroll')) {
        $g[] = ['enroll', 'enroll.php', 'Enroll faces', null];
        $g[] = ['face_service', 'face_service.php', 'Face service', $faceWaiting ?: null];
        $g[] = ['face_test', 'face_test.php', 'Accuracy test', null];
    }
    $m[] = ['group', 'face', 'Face recognition', 'scan-face', $g];

    $g = [];
    if ($hasEmp && user_can('self.leave'))            $g[] = ['leave', 'leave.php?tab=mine', 'My leaves', null];
    if (($hasEmp && user_can('self.leave')) || user_can('leave.manage')) $g[] = ['leave_apply', 'leave.php?action=apply', 'Apply for leave', null];
    if (user_can('leave.manage'))                    $g[] = ['leave_all', 'leave.php?tab=all', 'Leave requests', null];
    if (user_can('leave.admin'))                     $g[] = ['leave_admin', 'leave_admin.php', 'Leave setup', null];
    $m[] = ['group', 'leave', 'Leave', 'calendar', $g];

    $g = [];
    if ($hasEmp && user_can('self.overtime'))         $g[] = ['overtime', 'overtime.php?tab=mine', 'My overtime', null];
    if (($hasEmp && user_can('self.overtime')) || user_can('overtime.manage')) $g[] = ['overtime_file', 'overtime.php?action=file', 'File overtime', null];
    if (user_can('overtime.manage')) {
        $g[] = ['overtime_all', 'overtime.php?tab=all', 'Overtime requests', null];
        $g[] = ['overtime_alerts', 'overtime.php?tab=alerts', 'Overtime alerts', null];
    }
    $m[] = ['group', 'overtime', 'Overtime', 'clock', $g];

    $g = [];
    if (user_can('employees.view'))                  $g[] = ['employees', 'register_employee.php', 'Employee list', null];
    if (user_can('employees.create'))                $g[] = ['employee_new', 'register_employee.php?action=create', 'Register employee', null];
    if (user_can('contracts.manage'))                $g[] = ['contracts', 'contracts.php', 'Contracts', null];
    if (user_can('medical.manage'))                  $g[] = ['medical', 'medical.php', 'Medical examinations', null];
    if (user_can('documents.manage') || user_can('reports.all')) $g[] = ['documents', 'documents.php', 'Document repository', null];
    if (user_can('documents.manage') || user_can('employees.view')) $g[] = ['requirements', 'requirements.php', '201 requirements', null];
    $m[] = ['group', 'people', 'Employees', 'users', $g];

    // Recruitment and onboarding
    $g = [];
    if (user_can('recruitment.manage') || user_can('recruitment.approve')) {
        $rqPending = 0;
        try { $rqPending = (int) db_value("SELECT COUNT(*) FROM job_requisitions WHERE status = 'for_approval' AND " . company_filter('company_id')); } catch (Throwable $ignored) {}
        $g[] = ['recruitment', 'recruitment.php', 'Requisitions', $rqPending ?: null];
        $g[] = ['rec_pipeline', 'recruitment.php?tab=pipeline', 'Applicants', null];
        $g[] = ['rec_interviews', 'recruitment.php?tab=interviews', 'Interviews', null];
    }
    if (user_can('onboarding.manage'))               $g[] = ['onboarding', 'onboarding.php', 'New hires & onboarding', null];
    $m[] = ['group', 'recruit', 'Recruitment & Onboarding', 'user-plus', $g];

    // Compensation: payroll, salary adjustment log, benefits, loans
    $g = [];
    if (user_can('payroll.manage') || user_can('payroll.approve')) {
        $prWait = 0;
        try { $prWait = (int) db_value("SELECT COUNT(*) FROM payroll_runs WHERE status = 'for_review' AND " . company_filter('company_id')); } catch (Throwable $ignored) {}
        $g[] = ['payroll', 'payroll.php', 'Payroll', $prWait ?: null];
        $g[] = ['payroll_adj', 'payroll.php?tab=adjustments', 'Payroll adjustments', null];
    }
    if (user_can('salary.view')) {
        $saPending = 0;
        try { $saPending = (int) db_value("SELECT COUNT(*) FROM salary_adjustments WHERE status = 'pending' AND " . company_filter('company_id')); } catch (Throwable $ignored) {}
        $g[] = ['salary', 'salary_adjustments.php', 'Salary adjustments', $saPending ?: null];
    }
    if (user_can('salary.request')) $g[] = ['salary_new', 'salary_adjustments.php?action=new', 'New salary request', null];
    if (user_can('benefits.manage')) $g[] = ['benefits', 'benefits.php', 'Benefits', null];
    if (user_can('loans.manage') || user_can('loans.approve')) {
        $lnPending = 0;
        try { $lnPending = (int) db_value("SELECT COUNT(*) FROM loans WHERE status = 'pending' AND " . company_filter('company_id')); } catch (Throwable $ignored) {}
        $g[] = ['loans', 'loans.php', 'Loans & advances', $lnPending ?: null];
    }
    if (user_can('salary.view')) $g[] = ['salary_history', 'salary_adjustments.php?tab=history', 'Salary history', null];
    if (user_can('payroll.manage') || user_can('payroll.approve')) $g[] = ['gov_rates', 'gov_rates.php', 'Government contribution rates', null];
    $m[] = ['group', 'comp', 'Compensation & Benefits', 'landmark', $g];

    // Performance & development
    $g = [];
    if (user_can('performance.manage') || (user_can('performance.review') && $team)) $g[] = ['performance', 'performance.php', 'KPIs & reviews', null];
    if (user_can('evaluations.manage') || (user_can('performance.review') && $team)) $g[] = ['evaluations', 'evaluations.php', 'Evaluations', null];
    if (user_can('trainings.manage'))                $g[] = ['trainings', 'trainings.php', 'Trainings', null];
    if (user_can('trainings.manage') || (user_can('performance.review') && $team)) $g[] = ['training_needs', 'training_needs.php', 'Training needs', null];
    $m[] = ['group', 'perf', 'Performance & Development', 'graduation', $g];

    // Employee relations (confidential) and company property
    $g = [];
    if (user_can('er.manage') || user_can('er.view')) $g[] = ['er', 'employee_relations.php', 'Disciplinary cases', null];
    if (user_can('assets.manage'))                   $g[] = ['property', 'property.php', 'Company property', null];
    $m[] = ['group', 'er_group', 'Employee Relations', 'shield', $g];

    $g = [];
    if (user_can('jd.manage') || user_can('jd.approve')) {
        $g[] = ['jd', 'job_descriptions.php', 'All job descriptions', null];
        $jdPending = 0;
        try { $jdPending = (int) db_value("SELECT COUNT(*) FROM job_descriptions WHERE status = 'for_approval' AND " . company_filter('company_id')); } catch (Throwable $ignored) {}
        if (user_can('jd.approve')) $g[] = ['jd_pending', 'job_descriptions.php?show=pending', 'For approval', $jdPending ?: null];
    }
    // Organization setup that job descriptions and employee records use
    if (user_can('jd.manage')) {
        $g[] = ['jd_positions', 'job_descriptions.php?tab=positions', 'Positions', null];
        $g[] = ['jd_grades', 'job_descriptions.php?tab=grades', 'Salary grades', null];
    }
    if (user_can('employees.view') || user_can('org.manage')) $g[] = ['org_chart', 'org_chart.php', 'Organization chart', null];
    if (user_can('org.manage')) {
        $g[] = ['org_approvers', 'org_chart.php?tab=approvers', 'Approvers', null];
        $g[] = ['org_departments', 'organization.php?tab=departments', 'Departments', null];
        $g[] = ['org_branches', 'organization.php?tab=branches', 'Branches', null];
        $g[] = ['org_locations', 'organization.php?tab=locations', 'Work locations', null];
        $g[] = ['org_cost_centers', 'organization.php?tab=cost_centers', 'Cost centers', null];
        $g[] = ['org_types', 'organization.php?tab=types', 'Employment types', null];
    }
    $m[] = ['group', 'jdm', 'Job descriptions', 'file-text', $g];

    $g = [];
    if (user_can('users.manage') || user_can('users.create')) $g[] = ['users', 'users.php', 'User accounts', null];   // HR Staff: add new users
    if (user_can('users.online')) {                                                    // Who's online (Super Admin, HR Supervisor)
        $olN = 0;
        try { $olN = (int) db_value('SELECT COUNT(DISTINCT user_id) FROM user_sessions WHERE ended_at IS NULL AND last_seen_at > NOW() - INTERVAL ? MINUTE', [PRESENCE_ONLINE_MINUTES]); } catch (Throwable $e) {}
        $g[] = ['online', 'online.php', "Who's online", $olN ?: null];
    }
    if (user_can('audit.view')) {                                                      // Audit trail (log trail monitoring)
        $atFail = 0;   // failed sign-ins today, shown as a badge
        try {
            require_once __DIR__ . '/audit_trail_lib.php';
            $atFail = (int) db_value("SELECT COUNT(*) FROM audit_logs a WHERE a.event = 'login_failed' AND a.created_at >= CURDATE() AND " . audit_scope_sql());
        } catch (Throwable $e) {}
        $g[] = ['audit_trail', 'audit_trail.php', 'Audit trail', $atFail ?: null];
    }
    if (user_can('support.manage')) {                                                  // Problem reports (Report a problem)
        $prN = 0;
        try { $prN = (int) db_value("SELECT COUNT(*) FROM problem_reports WHERE status <> 'resolved'"); } catch (Throwable $e) {}
        $g[] = ['problem_reports', 'problem_reports.php', 'Problem reports', $prN ?: null];
    }
    if (user_can('company.manage'))                  $g[] = ['company', 'company.php', 'Company profile', null];
    $m[] = ['group', 'admin', 'Administration', 'building', $g];

    // HR Reports: one entry per category the user may run (includes/report_lib.php decides per report)
    $g = [];
    require_once __DIR__ . '/report_registry.php';
    $cats = hr_report_categories_for_user();
    if ($cats) $g[] = ['rpt_all', 'hr_reports.php', 'All reports', null];
    foreach (REPORT_CATEGORIES as $c => [$label]) if (isset($cats[$c])) $g[] = ['rpt_' . $c, 'hr_reports.php?cat=' . $c, $label, null];
    $m[] = ['group', 'hrrep', 'HR Reports', 'file-text', $g];

    // Offboarding: separation, clearance, final pay
    $g = [];
    if (user_can('separation.manage')) {
        $sepOpen = 0;
        try { $sepOpen = (int) db_value("SELECT COUNT(*) FROM separations WHERE status IN ('filed','accepted','clearance','final_pay') AND " . company_filter('company_id')); } catch (Throwable $ignored) {}
        $g[] = ['separations', 'separations.php', 'Separations', $sepOpen ?: null];
    } elseif (user_can('clearance.sign')) {
        $g[] = ['separations', 'separations.php', 'Clearance to sign', null];
    }
    if (user_can('finalpay.manage') || user_can('finalpay.approve')) {
        $fpWait = 0;
        try { $fpWait = (int) db_value("SELECT COUNT(*) FROM final_pay f JOIN separations s ON s.id = f.separation_id WHERE f.status = 'for_approval' AND " . company_filter('s.company_id')); } catch (Throwable $ignored) {}
        $g[] = ['final_pay', 'final_pay.php', 'Final pay', $fpWait ?: null];
    }
    $m[] = ['group', 'offboard', 'Offboarding', 'log-out', $g];

    // HR service desk
    $g = [];
    if (user_can('announcements.manage')) $g[] = ['announcements', 'announcements.php', 'Announcements', null];
    if (user_can('tickets.manage')) {
        $tkOpen = 0;
        try { $tkOpen = (int) db_value("SELECT COUNT(*) FROM hr_tickets WHERE status IN ('submitted','received','under_review','for_approval','approved') AND " . company_filter('company_id')); } catch (Throwable $ignored) {}
        $g[] = ['tickets', 'hr_tickets.php', 'HR tickets', $tkOpen ?: null];
    }
    $m[] = ['group', 'desk', 'HR Service Desk', 'mail', $g];

    // Self-service: requests and announcements
    $g = [];
    if ($hasEmp) {
        $annUnread = 0;
        try {
            require_once __DIR__ . '/ess_lib.php';
            $meRow = db_row('SELECT id, company_id, org_unit_id, branch_id FROM employees WHERE id = ?', [(int) $user['employee_id']]);
            if ($meRow) $annUnread = count(array_filter(ann_for_employee($meRow, 100), fn ($a) => !$a['read_at'] || ((int) $a['requires_ack'] && !$a['acknowledged_at'])));
        } catch (Throwable $ignored) {}
        $g[] = ['my_requests', 'requests.php', 'All my requests', null];
        $g[] = ['my_tickets', 'hr_tickets.php?mine=1', 'HR requests', null];
        $g[] = ['my_announcements', 'announcements.php?mine=1', 'Announcements', $annUnread ?: null];
        $g[] = ['my_separation', 'separations.php?action=resign', 'Resignation', null];
    }
    $m[] = ['group', 'myreq', 'My requests', 'send', $g];

    // Self-service: the signed-in employee's own records
    $g = [];
    if ($hasEmp) {
        if (user_can('self.payslips')) {                                  // My records (access level: self.payslips)
            $g[] = ['my_documents', 'my_documents.php', 'My documents', null];
            $g[] = ['my_payslips', 'payroll_history.php', 'My payslips', null];
            $g[] = ['my_benefits', 'benefits.php?mine=1', 'My benefits', null];
            $g[] = ['my_loans', 'loans.php?mine=1', 'My loans', null];
        }
        $g[] = ['my_performance', 'performance.php?mine=1', 'My performance', null];
        $g[] = ['my_evaluations', 'evaluations.php?mine=1', 'My evaluations', null];
        $g[] = ['my_medical', 'medical.php?mine=1', 'My medical records', null];
        $g[] = ['my_trainings', 'training_needs.php?mine=1', 'My trainings', null];
        $g[] = ['my_property', 'property.php?mine=1', 'My property', null];
        $g[] = ['my_jd', 'job_descriptions.php?mine=1', 'My job description', null];
        $g[] = ['my_requirements', 'requirements.php?mine=1', 'My 201 requirements', null];
        $g[] = ['my_exceptions', 'attendance_exceptions.php?mine=1', 'My attendance exceptions', null];
    }
    $m[] = ['group', 'mine', 'My records', 'id-card', $g];

    // Edition (Administration → Company → System modules): only the modules that are switched on
    require_once __DIR__ . '/edition.php';
    if (app_edition() !== 'full') {
        foreach ($m as $i => $it) {
            if ($it[0] === 'link') { if (!app_module_allowed($it[2])) unset($m[$i]); }
            else $m[$i][4] = array_values(array_filter($it[4], fn ($x) => app_module_allowed($x[1])));
        }
    }

    // Drop empty modules; a module with a single entry becomes a plain link
    $icons = ['hrrep' => 'file-text', 'recruit' => 'user-plus', 'offboard' => 'log-out', 'desk' => 'mail', 'myreq' => 'send', 'mine' => 'id-card', 'perf' => 'graduation', 'er_group' => 'shield', 'comp' => 'landmark', 'jdm' => 'file-text', 'monitor' => 'bar-chart', 'time' => 'calendar-check', 'face' => 'scan-face', 'leave' => 'calendar', 'overtime' => 'clock', 'people' => 'users', 'admin' => 'building'];
    $out = [];
    foreach ($m as $it) {
        if ($it[0] === 'link') { $out[] = $it; continue; }
        if (!$it[4]) continue;
        if (count($it[4]) === 1) { [$k, $h, $l, $b] = $it[4][0]; $out[] = ['link', $k, $h, $l, $icons[$it[1]] ?? $it[3], $b]; continue; }
        $out[] = $it;
    }
    return $out;
}

/** Account menu (bottom of the sidebar). */
function nav_account(array $user): array
{
    $g = [];
    if ($user['employee_id']) $g[] = ['profile', 'my_profile.php', 'My profile', null];
    $g[] = ['settings', 'settings.php', 'Settings & appearance', null];
    $g[] = ['about', 'about.php', 'About', null];
    return ['group', 'account', 'My account', 'user', $g];
}

/** Title icon for the top bar. */
function nav_icon_for(array $menu, string $active): string
{
    foreach ($menu as $it) {
        if ($it[0] === 'link' && $it[1] === $active) return $it[4];
        if ($it[0] === 'group') foreach ($it[4] as $c) if ($c[0] === $active) return $it[3];
    }
    return ['profile' => 'user', 'settings' => 'settings', 'about' => 'info', 'payroll' => 'landmark', 'notifications' => 'mail'][$active] ?? 'dashboard';
}

function render_nav_item(array $it, string $active): string
{
    if ($it[0] === 'link') {
        [, $key, $href, $label, $ic, $badge] = $it;
        return '<a href="' . e($href) . '" class="sb__link"' . ($key === $active ? ' aria-current="page"' : '') . ' title="' . e($label) . '">'
             . icon($ic, 'icon sb__icon') . '<span class="sb__text">' . e($label) . '</span>'
             . ($badge ? '<span class="sb__count" aria-label="' . (int) $badge . ' waiting">' . (int) $badge . '</span>' : '') . '</a>';
    }
    [, $id, $label, $ic, $children] = $it;
    $open = (bool) array_filter($children, fn ($c) => $c[0] === $active);
    $badge = array_sum(array_map(fn ($c) => (int) ($c[3] ?? 0), $children));
    $html = '<div class="sb__group' . ($open ? ' has-current' : '') . '" data-group="' . e($id) . '">'
          . '<button type="button" class="sb__link sb__grouphead" aria-expanded="' . ($open ? 'true' : 'false') . '" aria-controls="sbg-' . e($id) . '" title="' . e($label) . '" data-no-icon>'
          . icon($ic, 'icon sb__icon') . '<span class="sb__text">' . e($label) . '</span>'
          . ($badge ? '<span class="sb__count sb__count--group">' . $badge . '</span>' : '')
          . '<svg class="sb__chev" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></button>'
          . '<div class="sb__sub" id="sbg-' . e($id) . '"' . ($open ? '' : ' hidden') . '>';
    foreach ($children as [$key, $href, $text, $b]) {
        $html .= '<a href="' . e($href) . '" class="sb__sublink"' . ($key === $active ? ' aria-current="page"' : '') . '><span class="sb__text">' . e($text) . '</span>'
               . ($b ? '<span class="sb__count">' . (int) $b . '</span>' : '') . '</a>';
    }
    return $html . '</div></div>';
}

function layout_start(string $title, string $active, array $extraCss = [], string $bodyClass = ''): void
{
    if (!empty($_SESSION['presence_key'])) presence_title(strip_tags((string) $title));   // Who's online: current page
    // Daily reminders and date-based status changes (contracts, documents, requirements, evaluations, offers…): once a day
    if (current_user()) { require_once __DIR__ . '/automation_lib.php'; automation_maybe_run(); }
    $user = current_user();
    $approvalCount = 0;
    $faceWaiting = 0;
    $company = null;
    if ($user) {
        $active = nav_active_key($active, $user);
        try { $approvalCount = count(approval_inbox($user)); } catch (Throwable $ignored) {}
        if (user_can('face.enroll')) {
            try {
                $faceWaiting = (int) db_value('SELECT COUNT(DISTINCT d.employee_id) FROM employee_documents d JOIN document_categories c ON c.id = d.category_id AND c.name = ?
                                               WHERE d.status = \'for_verification\' AND d.deleted_at IS NULL AND ' . company_filter('d.company_id'), [FACE_DOC_CATEGORY]);
            } catch (Throwable $ignored) {}
        }
        if (!empty($user['companies'])) {
            $company = db()->query('SELECT id, name, logo_path FROM companies WHERE id = ' . (int) $user['companies'][0])->fetch_assoc();
            // Use the logo only if the file is really there (otherwise the building icon, not a broken image)
            if ($company && $company['logo_path'] && !is_file(rtrim(STORAGE_PATH, '/\\') . '/' . $company['logo_path'])) $company['logo_path'] = null;
        }
    }
    $menu = $user ? nav_menu($user, $approvalCount, $faceWaiting) : [];
    $account = $user ? nav_account($user) : null;
    $pageIcon = nav_icon_for($account ? array_merge($menu, [$account]) : $menu, $active);
    $role = $user ? primary_role($user['roles']) : '';
    require_once __DIR__ . '/ui_prefs.php';
    $ui = $user ? ui_prefs((int) $user['id']) : ['layout' => 'sidebar', 'palette' => ''];   // saved to the profile (Settings)
    ?>
<!DOCTYPE html>
<html lang="en" data-layout="<?= e($ui['layout']) ?>"<?= $ui['palette'] !== '' ? ' data-palette="' . e($ui['palette']) . '"' : '' ?>>
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="theme-color" content="#0c1733">
  <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
  <title><?= e($title) ?> · HRIS</title>
  <?= brand_head() ?>
  <?= theme_head() ?>
  <?php foreach ($extraCss as $css): ?>
  <?php $cmt = !str_contains($css, '?') && !str_contains($css, '//') ? @filemtime(__DIR__ . '/../' . $css) : false; ?>
  <link rel="stylesheet" href="<?= e($css . ($cmt ? '?v=' . $cmt : '')) ?>">
  <?php endforeach; ?>
</head>
<body class="app <?= e($bodyClass) ?>">
  <a class="skip-link" href="#main">Skip to content</a>
  <?php if ($user): ?>
  <aside class="sb" id="sidebar" aria-label="Sidebar">
    <div class="sb__brand">
      <a href="index.php" class="sb__brandlink">
        <img class="sb__logo sb__logo--brand" src="<?= e(brand_logo_url(isset($company['id']) ? (int) $company['id'] : null)) ?>" alt="">
        <span class="sb__text sb__company"><?= e($company['name'] ?? 'HRIS') ?><small>HR Information System</small></span>
      </a>
      <button type="button" class="sb__toggle" id="sbToggle" aria-label="Collapse sidebar" aria-controls="sidebar" data-no-icon><?= icon('arrow-left') ?></button>
      <button type="button" class="sb__close" id="sbClose" aria-label="Close menu" data-no-icon><?= icon('x') ?></button>
    </div>
    <div class="sb__user">
      <span class="sb__avatar" aria-hidden="true"><?= e(initial_letter($user['name'])) ?></span>
      <div class="sb__who sb__text">
        <p class="sb__name"><?= e($user['name']) ?></p>
        <span class="sb__badge sb__badge--<?= e($role) ?>"><?= e(role_labels()[$role] ?? $role) ?></span>
      </div>
    </div>
    <nav class="sb__nav" aria-label="Main">
      <p class="sb__section sb__text">Menu</p>
      <?php foreach ($menu as $it) echo render_nav_item($it, $active); ?>
      <p class="sb__section sb__text">Account</p>
      <?= render_nav_item($account, $active) ?>
    </nav>
    <form method="post" action="logout.php" class="sb__foot">
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
      <button type="submit" class="sb__link sb__logout" title="Sign out" data-no-icon><?= icon('log-out', 'icon sb__icon') ?><span class="sb__text">Sign out</span></button>
    </form>
  </aside>
  <div class="sb-backdrop" id="sbBackdrop" hidden></div>
  <?php endif; ?>
  <div class="app__body">
    <?php if ($user): ?>
    <header class="topbar">
      <button type="button" class="topbar__menu" id="sbOpen" aria-label="Open menu" aria-controls="sidebar" aria-expanded="false" data-no-icon><?= icon('menu') ?></button>
      <h2 class="topbar__title"><?= icon($pageIcon) ?><span><?= e($title) ?></span></h2>
      <div class="topbar__end">
        <time class="topbar__clock" id="topClock" datetime="<?= e(date('c')) ?>"><?= e(date('D, M j, Y · g:i:s A')) ?></time>
        <button type="button" class="topbar__btn" id="themeQuick" aria-label="Switch light or dark mode" title="Light / dark" data-no-icon><?= icon('moon', 'icon icon--moon') ?><?= icon('sun', 'icon icon--sun') ?></button>
        <?php $unread = 0; try { require_once __DIR__ . '/notify.php'; $unread = unread_notification_count((int) $user['id']); } catch (Throwable $ignored) {} ?>
        <?php if ($approvalCount): ?><a class="topbar__btn" href="approvals.php" aria-label="<?= $approvalCount ?> waiting for your approval" title="Approvals"><?= icon('list-checks') ?><span class="topbar__dot"><?= $approvalCount ?></span></a><?php endif; ?>
        <?php require_once __DIR__ . '/account_menu.php'; render_account_menu($user, $company ?? null, $menu, $unread); ?>
      </div>
    </header>
    <?php endif; ?>
    <main class="main" id="main">
      <?= brand_letterhead(isset($user['companies'][0]) ? (int) $user['companies'][0] : null) ?>
    <?php foreach (take_flash() as $f): ?>
      <div class="alert alert--<?= $f['type'] === 'ok' ? 'ok' : ($f['type'] === 'bad' ? 'bad' : 'info') ?> flash" role="<?= $f['type'] === 'bad' ? 'alert' : 'status' ?>"><?= e($f['message']) ?></div>
    <?php endforeach; ?>
    <?php
}

function layout_end(array $scripts = []): void
{
    ?>
    </main>
    <?php if (!empty($_SESSION['twofa_prompt'])): unset($_SESSION['twofa_prompt']); $here = basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')) . (($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : ''); ?>
      <dialog class="tf-prompt" id="tfPrompt" aria-labelledby="tfPromptH">
        <div class="tf-prompt__icon" aria-hidden="true"><?= icon('shield') ?></div>
        <h2 id="tfPromptH">Protect your account with two-factor sign-in?</h2>
        <p>After your password, the HRIS will also ask for a 6-digit code from an app on your phone (Google or Microsoft Authenticator). Someone who learns your password still cannot sign in. It takes about two minutes.</p>
        <div class="tf-prompt__btns">
          <form method="post" action="settings.php"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="twofa_prompt_no"><input type="hidden" name="return" value="<?= e($here) ?>"><button class="btn btn--ghost" type="submit">No, not now</button></form>
          <form method="post" action="settings.php"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="twofa_begin"><button class="btn btn--primary" type="submit" autofocus>Yes, set it up</button></form>
        </div>
        <p class="muted small">You can turn it on any time in Settings → Two-factor sign-in.</p>
      </dialog>
      <script>(() => { const d = document.getElementById("tfPrompt"); if (d && d.showModal) d.showModal(); else if (d) d.setAttribute("open", ""); d.addEventListener("cancel", (e) => e.preventDefault()); })();</script>
    <?php endif; ?>
    <footer class="app__foot">© <?= date('Y') ?> HRIS · <a href="about.php">About</a></footer>
  </div>
  <script src="assets/vendor/dataTables.min.js"></script>
  <script src="assets/ui.js?v=<?= @filemtime(__DIR__ . '/../assets/ui.js') ?>"></script>
  <?php foreach ($scripts as $src): ?>
  <?php $mt = !str_contains($src, '?') && !str_contains($src, '//') ? @filemtime(__DIR__ . '/../' . $src) : false; ?>
  <script src="<?= e($src . ($mt ? '?v=' . $mt : '')) ?>"></script>
  <?php if (str_contains($src, 'chart.umd')): ?><script src="assets/chart-defaults.js?v=<?= @filemtime(__DIR__ . '/../assets/chart-defaults.js') ?>"></script><?php endif; ?>
  <?php endforeach; ?>
</body>
</html>
<?php
}
