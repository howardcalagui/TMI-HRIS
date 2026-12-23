<?php
/**
 * System edition — which modules are switched on (Administration → Company → System modules; Administrator only).
 *   full             the complete HRIS (default)
 *   payroll_facebio  Payroll + FaceBio: face enrollment and clock-in (kiosk / phone, liveness), schedules, time log / DTR,
 *                    attendance exceptions, leave and overtime (they feed payroll), approvals, salary rates, government
 *                    contributions, loans / cash advances, salary adjustments, benefits, payroll and payslips, reports,
 *                    and the setup pages (company, organization, positions, users, settings).
 * Turned-off modules disappear from the menu and their pages answer "turned off"; their data and code are kept, so switching
 * back to the full HRIS restores everything.
 */

require_once __DIR__ . '/db.php';

const EDITIONS = ['full' => 'Full HRIS (all modules)', 'payroll_facebio' => 'Payroll + FaceBio (attendance with face recognition, payroll and payslips)'];

/** Pages of the Payroll + FaceBio edition (sign-in, files and other shared pages are always allowed). */
const EDITION_PAYROLL_PAGES = [
    // attendance and face biometrics
    'attendance.php', 'attendance_punch.php', 'attendance_history.php', 'attendance_records.php', 'attendance_exceptions.php', 'timelog.php',
    'schedules.php', 'memos.php', 'daily_logs.php', 'reports.php', 'live_map.php', 'kiosks.php', 'kiosk.php', 'kiosk_api.php', 'kiosk_logo.php',
    'enroll.php', 'save_enrollment.php', 'face_service.php', 'face_test.php', 'requests.php', 'team.php',
    // leave and overtime (feed payroll), approvals
    'leave.php', 'leave_admin.php', 'overtime.php', 'approvals.php',
    // compensation and payroll
    'payroll.php', 'payroll_history.php', 'gov_rates.php', 'loans.php', 'salary_adjustments.php', 'benefits.php', 'hr_reports.php',
    // employees and setup
    'dashboard.php', 'register_employee.php', 'positions_api.php', 'employee_profile.php', 'employee_ids.php', 'users.php', 'company.php', 'organization.php',
    'job_descriptions.php', 'settings.php', 'my_profile.php', 'notifications.php', 'about.php', 'online.php', 'audit_trail.php', 'problem_reports.php', 'report_problem.php',
    // always: sign-in, files, setup
    'index.php', 'login.php', 'login_2fa.php', 'logout.php', 'setup.php', 'install.php', 'account_check.php', 'private_file.php', 'brand_logo.php',
];

function app_settings_schema(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try { db()->query('CREATE TABLE IF NOT EXISTS app_settings (name VARCHAR(60) NOT NULL PRIMARY KEY, value TEXT NOT NULL, updated_by BIGINT UNSIGNED NULL, updated_at DATETIME NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'); }
    catch (Throwable $e) { error_log('app_settings_schema: ' . $e->getMessage()); }
}

function app_edition(): string
{
    static $ed = null;
    if ($ed !== null) return $ed;
    app_settings_schema();
    try { $v = (string) db_value("SELECT value FROM app_settings WHERE name = 'edition'"); } catch (Throwable $e) { $v = ''; }
    return $ed = isset(EDITIONS[$v]) ? $v : 'full';
}

/** Menu links outside the edition although their page is shared (report categories, job-description management). */
const EDITION_PAYROLL_HIDDEN_LINKS = ['hr_reports.php?cat=recruitment', 'hr_reports.php?cat=performance', 'hr_reports.php?cat=compliance',
                                      'job_descriptions.php?show=', 'job_descriptions.php?mine'];

/** Is this page (file name or URL) part of the current edition? */
function app_module_allowed(string $pageOrUrl): bool
{
    if (app_edition() === 'full') return true;
    $page = basename((string) parse_url($pageOrUrl, PHP_URL_PATH));
    if (!in_array($page, EDITION_PAYROLL_PAGES, true)) return false;
    foreach (EDITION_PAYROLL_HIDDEN_LINKS as $h) if (str_starts_with($pageOrUrl, $h)) return false;
    if ($page === 'job_descriptions.php' && !str_contains($pageOrUrl, '?')) return false;    // "All job descriptions"
    return true;
}

/** Stops a page that is turned off in this edition (called by require_login and the public pages). */
function app_module_guard(): void
{
    $page = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    if (PHP_SAPI === 'cli' || app_module_allowed($page)) return;
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Module turned off</title>'
       . '<div style="font:15px/1.5 system-ui,sans-serif;max-width:520px;margin:12vh auto;padding:24px;border:1px solid #ddd;border-radius:12px">'
       . '<h1 style="font-size:20px;margin:0 0 8px">This module is turned off</h1><p>This system runs the <strong>' . htmlspecialchars(EDITIONS[app_edition()]) . '</strong> edition. '
       . 'An administrator can switch modules on in Administration → Company → System modules.</p><p><a href="index.php">Go to the start page</a></p></div>';
    exit;
}

function app_set_edition(string $edition, int $userId): void
{
    if (!isset(EDITIONS[$edition])) return;
    app_settings_schema();
    db_exec("INSERT INTO app_settings (name, value, updated_by, updated_at) VALUES ('edition', ?, ?, NOW()) ON DUPLICATE KEY UPDATE value = VALUES(value), updated_by = VALUES(updated_by), updated_at = NOW()", [$edition, $userId]);
}
