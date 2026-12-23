<?php
/**
 * HR Reports — the list of reports, their categories and who may run them. Small on purpose: the sidebar loads it on
 * every page; the builders live in includes/report_lib.php and are loaded only by hr_reports.php.
 */

const REPORT_CATEGORIES = [
    'employees'   => ['Employee reports', 'users', 'Master list, active and separated employees, new hires, movements, headcount, employment type.'],
    'attendance'  => ['Attendance reports', 'calendar-check', 'Daily and monthly attendance, late, absences, undertime, overtime, missing logs and exceptions.'],
    'leave'       => ['Leave reports', 'calendar', 'Balances, utilization, history and pending leave.'],
    'payroll'     => ['Payroll reports', 'landmark', 'Payroll register, payslips, salary, overtime, allowance and deduction summaries, government contributions.'],
    'recruitment' => ['Recruitment reports', 'user-plus', 'Vacancies, pipeline, hiring time and source, applicant status, cost per hire.'],
    'performance' => ['Performance reports', 'graduation', 'Evaluation status, performance summary, training needs, KPI results.'],
    'compliance'  => ['Compliance reports', 'shield', 'Expiring and expired documents, contracts, medical examinations, certifications, 201-file requirements.'],
    'monitoring'  => ['Monitoring reports', 'bar-chart', 'Cash advance monitoring, employee tracking, senior tagging.'],
];

/** Every report. perm = any of these permissions. filters: range, date, month, year, dept, etype, status, run, days, tag */
function hr_report_registry(): array
{
    $emp = ['employees.view'];
    $att = ['reports.view', 'attendance.manage'];
    $lv = ['leave.manage', 'leave.admin'];
    $pay = ['payroll.manage', 'payroll.approve'];
    $rec = ['recruitment.manage', 'recruitment.approve'];
    $perf = ['evaluations.manage', 'performance.manage'];
    $cmp = ['documents.manage', 'employees.view'];
    return [
        // ---- employees
        'master'        => ['employees', 'Master employee list', 'Every employee record with position, department, branch, type, status and contact details.', $emp, ['dept', 'etype', 'status'], 'rpt_master'],
        'active'        => ['employees', 'Active employees', 'Employees who are active or on leave.', $emp, ['dept', 'etype'], 'rpt_active'],
        'separated'     => ['employees', 'Separated employees', 'Employees separated in the period, with the type and reason of separation.', $emp, ['range', 'dept'], 'rpt_separated'],
        'new_hires'     => ['employees', 'New hires', 'Employees hired in the period.', $emp, ['range', 'dept', 'etype'], 'rpt_new_hires'],
        'movement'      => ['employees', 'Employee movement', 'Hiring, regularization, promotions, transfers, salary adjustments, status changes and separations in the period.', $emp, ['range', 'dept'], 'rpt_movement'],
        'headcount'     => ['employees', 'Department headcount', 'Active headcount per department by employment type and sex.', $emp, [], 'rpt_headcount'],
        'etype'         => ['employees', 'Employment type', 'Active headcount per employment type.', $emp, ['dept'], 'rpt_etype'],
        // ---- attendance
        'att_daily'     => ['attendance', 'Daily attendance', 'Every employee on one day: schedule, the four punches, overtime, late, undertime and status.', $att, ['date', 'dept'], 'rpt_att_daily'],
        'att_monthly'   => ['attendance', 'Monthly attendance', 'Per employee for a month: days present, absent, late, undertime, leave, regular and overtime hours.', $att, ['month', 'dept'], 'rpt_att_monthly'],
        'att_late'      => ['attendance', 'Late report', 'Every day with late minutes (morning and after lunch).', $att, ['range', 'dept'], 'rpt_att_late'],
        'att_absence'   => ['attendance', 'Absence report', 'Absent days and half days on scheduled working days.', $att, ['range', 'dept'], 'rpt_att_absence'],
        'att_undertime' => ['attendance', 'Undertime report', 'Every day with undertime minutes.', $att, ['range', 'dept'], 'rpt_att_undertime'],
        'att_overtime'  => ['attendance', 'Overtime report', 'Overtime rendered against approved overtime, per day.', $att, ['range', 'dept'], 'rpt_att_overtime'],
        'att_missing'   => ['attendance', 'Missing logs', 'Days with a missing time-out (incomplete time records).', $att, ['range', 'dept'], 'rpt_att_missing'],
        'att_except'    => ['attendance', 'Attendance exceptions', 'Punches flagged for review: face not matched or not detected, outside the work site, no or poor GPS.', $att, ['range', 'dept'], 'rpt_att_except'],
        // ---- leave
        'lv_balance'    => ['leave', 'Leave balance', 'Per employee and leave type: credits, used, pending and available.', $lv, ['year', 'dept'], 'rpt_lv_balance'],
        'lv_util'       => ['leave', 'Leave utilization', 'Per leave type: employees who used it, days used, applications and average per employee.', $lv, ['year', 'dept'], 'rpt_lv_util'],
        'lv_history'    => ['leave', 'Leave history', 'Every leave application in the period with its status.', $lv, ['range', 'dept', 'status'], 'rpt_lv_history'],
        'lv_pending'    => ['leave', 'Pending leave', 'Leave applications waiting for approval and how long they have waited.', $lv, ['dept'], 'rpt_lv_pending'],
        // ---- payroll
        'pr_register'   => ['payroll', 'Payroll register', 'Every employee of one payroll run: earnings, deductions, contributions, tax and net pay.', $pay, ['run'], 'rpt_pr_register'],
        'pr_payslip'    => ['payroll', 'Payslips', 'The payslips of one payroll run, with a link to each.', $pay, ['run'], 'rpt_pr_payslip'],
        'pr_salary'     => ['payroll', 'Salary summary', 'Per employee for released payrolls in the period: basic, gross, deductions and net pay.', $pay, ['range', 'dept'], 'rpt_pr_salary'],
        'pr_overtime'   => ['payroll', 'Overtime summary', 'Overtime pay per employee for released payrolls in the period.', $pay, ['range', 'dept'], 'rpt_pr_overtime'],
        'pr_allowance'  => ['payroll', 'Allowance summary', 'Allowances paid per employee for released payrolls in the period.', $pay, ['range', 'dept'], 'rpt_pr_allowance'],
        'pr_deduction'  => ['payroll', 'Deduction summary', 'Deductions per employee (absences, late, undertime, leave without pay, loans, benefits, tax) for released payrolls.', $pay, ['range', 'dept'], 'rpt_pr_deduction'],
        'pr_gov'        => ['payroll', 'Government contributions', 'SSS, PhilHealth and Pag-IBIG employee and employer shares per employee for a month.', $pay, ['month', 'dept'], 'rpt_pr_gov'],
        // ---- recruitment
        'rc_vacancies'  => ['recruitment', 'Vacancies', 'Approved and posted requisitions: vacancies, hired, remaining and age.', $rec, ['dept'], 'rpt_rc_vacancies'],
        'rc_pipeline'   => ['recruitment', 'Applicant pipeline', 'Applications per requisition by stage.', $rec, ['dept'], 'rpt_rc_pipeline'],
        'rc_time'       => ['recruitment', 'Hiring time', 'Days from application to hiring for every hire in the period.', $rec, ['range', 'dept'], 'rpt_rc_time'],
        'rc_source'     => ['recruitment', 'Hiring source', 'Applicants and hires per source, with the conversion rate.', $rec, ['range'], 'rpt_rc_source'],
        'rc_status'     => ['recruitment', 'Applicant status', 'Every application with its current status.', $rec, ['range', 'dept', 'status'], 'rpt_rc_status'],
        'rc_cost'       => ['recruitment', 'Cost per hire', 'Recruitment costs per requisition divided by hires.', $rec, ['range', 'dept'], 'rpt_rc_cost'],
        // ---- performance
        'pf_evals'      => ['performance', 'Evaluation status', 'Probationary and quarterly evaluations: due date, evaluator, status, rating.', $perf, ['range', 'dept', 'status'], 'rpt_pf_evals'],
        'pf_summary'    => ['performance', 'Performance summary', 'Per employee for the year: KPI score, latest review rating, evaluation ratings.', $perf, ['year', 'dept'], 'rpt_pf_summary'],
        'pf_needs'      => ['performance', 'Training needs', 'Skill gaps, required training, priority, target date and status.', array_merge($perf, ['trainings.manage']), ['dept', 'status'], 'rpt_pf_needs'],
        'pf_kpi'        => ['performance', 'KPI results', 'Every KPI for the year: target, actual, weight and score.', $perf, ['year', 'dept'], 'rpt_pf_kpi'],
        // ---- compliance
        'cp_expiring'   => ['compliance', 'Expiring documents', 'Employee documents and government IDs expiring within the chosen number of days.', $cmp, ['days', 'dept'], 'rpt_cp_expiring'],
        'cp_expired'    => ['compliance', 'Expired documents', 'Employee documents and government IDs already expired (active employees).', $cmp, ['dept'], 'rpt_cp_expired'],
        'cp_contracts'  => ['compliance', 'Contract expiry', 'Contracts ending within the chosen number of days, and expired contracts not yet renewed.', array_merge(['contracts.manage'], $cmp), ['days', 'dept'], 'rpt_cp_contracts'],
        'cp_medical'    => ['compliance', 'Medical examination status', 'Latest examination per employee and type, next due date and status. Findings are never shown here.', ['medical.manage'], ['dept'], 'rpt_cp_medical'],
        'cp_training'   => ['compliance', 'Training certification', 'Completed trainings with certificates: valid, expiring or expired; mandatory trainings not completed.', array_merge(['trainings.manage'], $cmp), ['days', 'dept'], 'rpt_cp_training'],
        'cp_reqs'       => ['compliance', 'Requirement completion', '201-file requirements per employee: required, verified, missing and % complete.', $cmp, ['dept'], 'rpt_cp_reqs'],
        // ---- monitoring
        'mn_cash'       => ['monitoring', 'Cash advance monitoring', 'Cash and salary advances: balance, liquidation due date, aging and overdue liquidation.', ['loans.manage', 'loans.approve'], ['status', 'dept'], 'rpt_mn_cash'],
        'mn_tracking'   => ['monitoring', 'Employee tracking', 'Where every employee stands now: on duty, on lunch, done, on leave, not yet in — last punch, site and device.', $att, ['dept'], 'rpt_mn_tracking'],
        'mn_senior'     => ['monitoring', 'Senior tagging', 'Employees aged 55 and over: senior citizens (60+), optional retirement (60+, 5 years of service) and compulsory retirement (65).', $emp, ['dept', 'tag'], 'rpt_mn_senior'],
    ];
}

/** May the signed-in user run this report? */
function hr_report_allowed(array $def): bool
{
    if (is_super_admin() || user_can('reports.all')) return true;   // Management and HR Head: every report, read only
    foreach ($def[3] as $p) if (user_can($p)) return true;
    return false;
}

/** Categories the user can open (at least one report). */
function hr_report_categories_for_user(): array
{
    $out = [];
    foreach (hr_report_registry() as $k => $def) if (hr_report_allowed($def)) $out[$def[0]][] = $k;
    return $out;
}

