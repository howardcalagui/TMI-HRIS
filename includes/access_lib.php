<?php
/**
 * Access levels (roles) and their modules / sub-modules (permissions), managed by the Super Admin (Owner) in
 * User accounts → Access levels:
 *   - built-in levels (code in ROLE_LABELS) can be renamed and their sub-modules changed; they cannot be deleted
 *   - custom levels can be created, renamed, changed and deleted (when nobody has them)
 *   - Super Admin (Owner) always has every module (it is not stored as a list)
 * The ticks ARE the permissions every page checks (user_can / require_permission), so an unticked sub-module is closed,
 * not only hidden from the menu. Defaults (ROLE_PERMISSIONS) are applied once, when a level or a permission is first
 * created (ensure_permissions); after that the Owner's choices stay.
 */

require_once __DIR__ . '/db.php';

/** Modules in the order shown, with their names. */
const MODULE_LABELS = [
    'dashboard' => 'Dashboard', 'self_service' => 'My records (self-service)', 'attendance' => 'Time & Attendance / Face recognition',
    'team' => 'Team (supervisors)', 'leave' => 'Leave', 'employees' => 'Employees and 201 files', 'payroll' => 'Payroll and compensation',
    'salary' => 'Salary adjustments', 'loans' => 'Loans and advances', 'benefits' => 'Benefits', 'reports' => 'Reports and monitoring',
    'recruitment' => 'Recruitment and onboarding', 'performance' => 'Performance and evaluations', 'trainings' => 'Trainings',
    'medical' => 'Medical examinations', 'employee_relations' => 'Employee relations', 'assets' => 'Company property',
    'offboarding' => 'Offboarding and final pay', 'communication' => 'Announcements', 'tickets' => 'HR service desk',
    'job_descriptions' => 'Positions and job descriptions', 'organization' => 'Organization set-up', 'company' => 'Company set-up',
    'users' => 'User accounts', 'support' => 'Support',
];

/** Sub-module (permission) names. */
const PERMISSION_LABELS = [
    'dashboard.view' => 'Company dashboard',
    'self.attendance' => 'Biometrics: time clock (face clock-in) and my attendance history', 'self.payslips' => 'My records: payslips, documents, benefits, loans',
    'self.leave' => 'File my own leave', 'self.overtime' => 'File my own overtime',
    'attendance.manage' => "Everyone's attendance, time log, selfies, flagged punches, exceptions", 'face.enroll' => 'Face enrollment',
    'schedules.manage' => 'Shifts and schedules', 'memos.manage' => 'Tardiness memos', 'kiosk.manage' => 'Kiosk devices',
    'attendance.ob' => 'Official business (OB): fill in Time Out – AM / Time In – PM with reason and justification',
    'overtime.manage' => "Everyone's overtime and overtime alerts",
    'team.view' => "Own team's attendance, leave and overtime",
    'leave.manage' => "Everyone's leave requests", 'leave.admin' => 'Leave types, credits, holidays',
    'employees.view' => 'Employee list and profiles (201 master file)', 'employees.create' => 'Register employees',
    'employees.update' => 'Edit employees', 'employees.delete' => 'Delete employees',
    'documents.manage' => '201 files: documents, government IDs, requirements', 'contracts.manage' => 'Employment contracts',
    'compensation.manage' => 'Salary rate, allowances and deductions', 'payroll.manage' => 'Prepare payroll: periods, generate, adjustments, release',
    'payroll.approve' => 'View and approve payroll runs and payslips',
    'salary.request' => 'File salary adjustments', 'salary.view' => 'Salary adjustments and salary history',
    'loans.manage' => 'File loans and record payments', 'loans.approve' => 'Approve loans',
    'benefits.manage' => 'Benefit plans and enrollments',
    'reports.view' => 'DTR, attendance summary and daily logs', 'reports.all' => 'All HR reports (read only)',
    'recruitment.manage' => 'Requisitions, applicants, interviews, offers', 'recruitment.approve' => 'Approve job requisitions',
    'onboarding.manage' => 'Onboarding checklists',
    'evaluations.manage' => 'Probationary and quarterly evaluations', 'performance.manage' => "Everyone's KPIs and reviews",
    'performance.review' => "Own team's KPIs and reviews", 'trainings.manage' => 'Trainings and training needs',
    'medical.manage' => 'Medical examinations (health data)', 'er.manage' => 'Disciplinary cases: create and update',
    'er.view' => 'Disciplinary cases: read only', 'assets.manage' => 'Company property and accountabilities',
    'separation.manage' => 'Separations and clearance set-up', 'clearance.sign' => "Sign own department's clearance items",
    'finalpay.manage' => 'Compute final pay', 'finalpay.approve' => 'Approve final pay',
    'announcements.manage' => 'Publish announcements', 'tickets.manage' => 'HR request tickets',
    'jd.manage' => 'Positions, salary grades and job descriptions', 'jd.approve' => 'Approve job descriptions',
    'org.manage' => 'Departments, branches, work locations', 'company.manage' => 'Company profile',
    'users.manage' => 'Manage user accounts (create, reset passwords, access levels of others)',
    'users.create' => 'Add new user accounts (Employee / Staff level only)',
    'users.online' => "Who's online: signed-in users, their page and device; end a session",
    'audit.view' => 'Audit trail: who did what, when and from where (read only)',
    'support.manage' => 'Problem reports sent by users (Report a problem)',
];

function access_schema(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $have = array_column(db()->query('SHOW COLUMNS FROM roles')->fetch_all(MYSQLI_ASSOC), 'Field');
        $add = [];
        if (!in_array('label', $have, true)) $add[] = 'ADD COLUMN label VARCHAR(100) NULL';
        if (!in_array('description', $have, true)) $add[] = 'ADD COLUMN description VARCHAR(300) NULL';
        if (!in_array('is_custom', $have, true)) $add[] = 'ADD COLUMN is_custom BOOLEAN NOT NULL DEFAULT FALSE';
        if ($add) db()->query('ALTER TABLE roles ' . implode(', ', $add));
    } catch (Throwable $e) {
        error_log('access_schema: ' . $e->getMessage());
    }
}

/** Every access level: code => name (built-in first in their order, then custom levels by name). */
function role_labels(): array
{
    static $all = null;
    if ($all !== null) return $all;
    access_schema();
    $all = ROLE_LABELS;
    try {
        foreach (db_rows('SELECT name, label, is_custom FROM roles ORDER BY is_custom, label, name') as $r) {
            if (isset($all[$r['name']])) { if ($r['label']) $all[$r['name']] = $r['label']; }
            elseif ((int) $r['is_custom']) $all[$r['name']] = $r['label'] ?: ucwords(str_replace('_', ' ', $r['name']));
        }
    } catch (Throwable $e) { error_log('role_labels: ' . $e->getMessage()); }
    return $all;
}

/** The permission names of an access level. */
function role_permission_names(string $role): array
{
    return array_column(db_rows('SELECT p.name FROM role_permissions rp JOIN roles r ON r.id = rp.role_id JOIN permissions p ON p.id = rp.permission_id WHERE r.name = ?', [$role]), 'name');
}

/** Replaces the sub-modules of an access level (Super Admin cannot be changed: it always has everything). */
function role_set_permissions(string $role, array $perms): void
{
    if ($role === 'super_admin') return;
    $perms = array_values(array_intersect($perms, array_keys(APP_PERMISSIONS)));
    $rid = (int) db_value('SELECT id FROM roles WHERE name = ?', [$role]);
    if (!$rid) return;
    db()->begin_transaction();
    try {
        db_exec('DELETE FROM role_permissions WHERE role_id = ?', [$rid]);
        $phList = db_in(count($perms));                     // ?, ?, … placeholders; the names are bound
        if ($perms) db_exec("INSERT INTO role_permissions (role_id, permission_id) SELECT ?, id FROM permissions WHERE name IN ($phList)", array_merge([$rid], $perms));
        db()->commit();
    } catch (Throwable $e) { db()->rollback(); throw $e; }
}

/** Creates a custom access level; returns its code. */
function role_create(string $label, string $description, array $perms): string
{
    access_schema();
    $base = trim(preg_replace('/[^a-z0-9]+/', '_', strtolower($label)), '_') ?: 'level';
    $code = 'c_' . substr($base, 0, 40);
    for ($i = 2; db_value('SELECT 1 FROM roles WHERE name = ?', [$code]) || isset(ROLE_LABELS[$code]); $i++) $code = 'c_' . substr($base, 0, 36) . '_' . $i;
    db_exec('INSERT INTO roles (name, label, description, is_custom) VALUES (?, ?, ?, 1)', [$code, $label, $description ?: null]);
    role_set_permissions($code, $perms);
    return $code;
}

/** How many active accounts have this access level (in any company). */
function role_user_count(string $role): int
{
    return (int) db_value('SELECT COUNT(DISTINCT ur.user_id) FROM user_roles ur JOIN roles r ON r.id = ur.role_id JOIN users u ON u.id = ur.user_id WHERE r.name = ? AND u.is_active = 1', [$role]);
}
