<?php
require_once __DIR__ . '/presence_lib.php';
/**
 * Login, sessions and permissions (tables: users, roles, permissions,
 * role_permissions, user_roles, audit_logs).
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/schema_check.php';

// Missing tables or no database connection: go to install.php instead of a PHP error
require_schema();

const SESSION_IDLE_MINUTES = 30;   // sign out after 30 minutes without activity
const LOGIN_MAX_PER_ACCOUNT = 5;   // wrong passwords for ONE Employee ID → only that account is locked...
const LOGIN_LOCK_MINUTES   = 15;   // ...for this many minutes (or until an administrator unlocks it)
const LOGIN_MAX_ATTEMPTS   = 30;   // safety net: failed sign-ins from one computer across ALL accounts (password spraying)
const SESSION_MAX_HOURS    = 8;    // sign in again after this many hours, even when active
const PASSWORD_MIN_LENGTH  = 12;   // minimum when a password is set or changed (pass phrases welcome)

// Used when the email does not exist, so the response time does not reveal it
const DUMMY_PASSWORD_HASH = '$2y$10$PaDuPHj4OuzftGf2VeU0EuTSG.RuTQuw8cARG1hRXzqh.taSveLLa';

function current_user(): ?array
{
    start_session();
    return $_SESSION['user'] ?? null;
}

/** Loads roles, permissions and companies into the session after a successful login. */
/** A user's access levels, companies and permissions, read from the database. */
function load_access(int $userId): array
{
    $roles = []; $companies = [];
    foreach (db_rows('SELECT r.name, ur.company_id FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ?', [$userId]) as $row) {
        $roles[] = $row['name']; $companies[] = (int) $row['company_id'];
    }
    $permissions = array_column(db_rows('SELECT DISTINCT p.name FROM user_roles ur JOIN role_permissions rp ON rp.role_id = ur.role_id
                                         JOIN permissions p ON p.id = rp.permission_id WHERE ur.user_id = ?', [$userId]), 'name');
    return [array_values(array_unique($roles)), array_values(array_unique($companies)), $permissions];
}

/** Goes up whenever access levels, their modules or a person's level / companies change (signed-in users reload theirs). */
function access_version(): int
{
    try { return (int) db_value("SELECT value FROM app_settings WHERE name = 'access_version'"); } catch (Throwable $e) { return 0; }
}

function access_bump(): void
{
    try {
        db()->query("CREATE TABLE IF NOT EXISTS app_settings (name VARCHAR(60) NOT NULL PRIMARY KEY, value TEXT NOT NULL, updated_by BIGINT UNSIGNED NULL, updated_at DATETIME NULL) ENGINE=InnoDB");
        db()->query("INSERT INTO app_settings (name, value, updated_at) VALUES ('access_version', '1', NOW()) ON DUPLICATE KEY UPDATE value = value + 1, updated_at = NOW()");
    } catch (Throwable $e) { error_log('access_bump: ' . $e->getMessage()); }
}

function login_user(array $user): void
{
    start_session();
    session_regenerate_id(true);   // new session id: blocks session fixation
    $_SESSION['started_at'] = time();
    $_SESSION['ua_hash'] = hash('sha256', (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
    $db = db();
    $userId = (int) $user['id'];

    [$roles, $companies, $permissions] = load_access($userId);
    $_SESSION['access_version'] = access_version();
    $_SESSION['user'] = [
        'id'          => $userId,
        'employee_id' => $user['employee_id'] !== null ? (int) $user['employee_id'] : null,
        'name'        => $user['name'],
        'email'       => $user['email'],
        'roles'       => array_values(array_unique($roles)),
        'companies'   => array_values(array_unique($companies)),
        'permissions' => $permissions,
    ];
    $_SESSION['last_activity'] = time();
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    presence_start($userId);                                      // Who's online
}

function logout_user(string $reason = 'signed_out'): void
{
    start_session();
    presence_end($reason);                                        // Who's online: how the session ended
    $_SESSION = [];
    $p = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    session_destroy();
}

/** True when signed in, not idle too long, and the account is still active. */
function session_is_valid(): bool
{
    $user = current_user();
    if (!$user) {
        return false;
    }
    // A session copied to another browser, or older than SESSION_MAX_HOURS, ends
    $ua = hash('sha256', (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
    if ((isset($_SESSION['ua_hash']) && !hash_equals($_SESSION['ua_hash'], $ua))
        || (isset($_SESSION['started_at']) && time() - $_SESSION['started_at'] > SESSION_MAX_HOURS * 3600)) {
        logout_user('expired');
        $_GET['expired'] = '1';
        return false;
    }
    if (time() - ($_SESSION['last_activity'] ?? 0) > SESSION_IDLE_MINUTES * 60) {
        logout_user('timed_out');
        $_GET['expired'] = '1';
        return false;
    }
    $stmt = db()->prepare('SELECT u.is_active, e.employment_status, e.deleted_at
                           FROM users u LEFT JOIN employees e ON e.id = u.employee_id WHERE u.id = ?');
    $stmt->bind_param('i', $user['id']);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row || !(int) $row['is_active'] || $row['deleted_at'] !== null
        || in_array($row['employment_status'], ['inactive', 'separated'], true)) {
        logout_user('disabled');
        return false;
    }
    if (!presence_touch((int) $user['id'])) {                    // ended by an administrator (Who's online) or by the person on another device
        $why = $GLOBALS['presence_ended_reason'] ?? 'ended_by_admin';
        logout_user($why);
        $_GET['ended'] = $why === 'ended_by_user' ? 'you' : '1';
        return false;
    }
    $_SESSION['last_activity'] = time();
    return true;
}

/** For pages: sends visitors who are not signed in to login.php. */
function require_login(): array
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') { start_session(); unset($_SESSION['hd_cache']); }   // a saved change: the dashboard counts again
    require_once __DIR__ . '/edition.php';
    app_module_guard();                                   // modules switched off in this edition (Administration → Company)
    if (session_is_valid() && isset($_SESSION['user']['id']) && (int) ($_SESSION['access_version'] ?? -1) !== access_version()) {
        // the Owner changed access levels / modules / this person's level: apply at once (removed access closes now)
        [$r, $c, $p] = load_access((int) $_SESSION['user']['id']);
        $_SESSION['user']['roles'] = $r; $_SESSION['user']['companies'] = $c; $_SESSION['user']['permissions'] = $p;
        $_SESSION['access_version'] = access_version();
    }
    if (!session_is_valid()) {
        $page = basename($_SERVER['SCRIPT_NAME']);
        $qs   = $_SERVER['QUERY_STRING'] ?? '';
        $next = $page . ($qs !== '' ? '?' . $qs : '');
        $flag = !empty($_GET['ended']) ? '&ended=' . ($_GET['ended'] === 'you' ? 'you' : '1') : (!empty($_GET['expired']) ? '&expired=1' : '');
        header('Location: login.php?next=' . urlencode($next) . $flag);
        exit;
    }
    $u = current_user();
    // Password policy: a password set by an administrator, or (when enforced) an expired one, must be changed before anything else
    if (!in_array(basename($_SERVER['SCRIPT_NAME']), ['settings.php', 'logout.php'], true)) {
        require_once __DIR__ . '/password_policy.php';
        if ($why = pp_must_change((int) $u['id'])) { flash('bad', $why); header('Location: settings.php?change=1#pwH'); exit; }
        // Two-factor sign-in is required for the roles in TWO_FACTOR_REQUIRED_ROLES: set it up before anything else
        require_once __DIR__ . '/twofa.php';
        if (twofa_required($u['roles'] ?? []) && !twofa_enabled((int) $u['id']) && !twofa_exempt((int) $u['id'])) {
            flash('bad', 'Your access level requires two-factor sign-in. Set it up below to continue — it takes about two minutes.');
            header('Location: settings.php#twofa');
            exit;
        }
    }
    return $u;
}

/** For JSON endpoints: answers 401 instead of redirecting. */
function require_login_json(): array
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') { start_session(); unset($_SESSION['hd_cache']); }   // a saved change: the dashboard counts again
    if (!session_is_valid()) {
        json_response(['status' => 'rejected',
            'message' => 'You are signed out. Sign in again, then retake the photos.'], 401);
    }
    return current_user();
}

function is_super_admin(): bool
{
    $user = current_user();
    return $user && in_array('super_admin', $user['roles'], true);
}

function user_can(string $permission): bool
{
    $user = current_user();
    return $user && (is_super_admin() || in_array($permission, $user['permissions'], true));
}

function require_permission(string $permission, bool $json = false): void
{
    if (user_can($permission)) {
        return;
    }
    if ($json) {
        json_response(['status' => 'rejected', 'message' => 'Your account is not allowed to do this.'], 403);
    }
    http_response_code(403);
    require_once __DIR__ . '/layout.php';
    layout_start('Access denied', '');
    echo '<section class="page-head"><h1>Access denied</h1>
          <p class="muted">Your account does not have permission to open this page. Ask an administrator to add it to your role.</p>
          <p><a class="btn btn--primary" href="index.php">Back to dashboard</a></p></section>';
    layout_end();
    exit;
}

/** Companies the signed-in user may see (super admins see all). */
function allowed_company_ids(): array
{
    static $ids = null;
    if ($ids !== null) {
        return $ids;
    }
    if (is_super_admin()) {
        $ids = [];
        $res = db()->query('SELECT id FROM companies');
        while ($row = $res->fetch_row()) {
            $ids[] = (int) $row[0];
        }
    } else {
        $ids = current_user()['companies'] ?? [];
    }
    if (!$ids) {
        $ids = [0]; // matches nothing
    }
    return $ids;
}

/** SQL fragment like "e.company_id IN (1,2)" — values are integers, so safe to inline. */
function company_filter(string $column): string
{
    return $column . ' IN (' . implode(',', array_map('intval', allowed_company_ids())) . ')';
}

/** Only allow redirects to our own pages (prevents open-redirect attacks). */
function safe_next(?string $next): string
{
    if (is_string($next) && preg_match('/^[a-z_]+\.php(\?[A-Za-z0-9_=&%.\-]*)?$/', $next)
        && !str_starts_with($next, 'login.php') && !str_starts_with($next, 'logout.php')) {
        return $next;
    }
    return 'index.php';   // dashboard for HR/admins, Leave for employees
}

function audit(?int $companyId, ?int $userId, string $type, int $id, string $event,
               ?array $values = null, ?string $reason = null, ?array $oldValues = null): void
{
    $json = $values !== null ? json_encode($values) : null;
    $old  = $oldValues !== null ? json_encode($oldValues) : null;
    $ip   = $_SERVER['REMOTE_ADDR'] ?? null;
    $ua   = limit_text((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 500);
    $stmt = db()->prepare('INSERT INTO audit_logs
        (company_id, user_id, auditable_type, auditable_id, event, old_values, new_values, reason, ip_address, user_agent)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $stmt->bind_param('iisissssss', $companyId, $userId, $type, $id, $event, $old, $json, $reason, $ip, $ua);
    $stmt->execute();
    $stmt->close();
}

/** Standard permissions. Missing ones are added, and given to roles as in ROLE_PERMISSIONS (safe to run often). */
const APP_PERMISSIONS = [
    'dashboard.view'      => 'dashboard',    // company-wide dashboard
    'employees.view'      => 'employees',
    'employees.create'    => 'employees',
    'employees.update'    => 'employees',
    'employees.delete'    => 'employees',
    'compensation.manage' => 'payroll',      // salary rate, allowances, deductions
    'documents.manage'    => 'employees',    // government IDs and scans
    'contracts.manage'    => 'employees',
    'trainings.manage'    => 'trainings',
    'overtime.manage'     => 'attendance',   // see all overtime, file for others, alerts
    'leave.manage'        => 'leave',        // see all leave, file for others
    'leave.admin'         => 'leave',        // leave types, credits, blackout periods, holidays
    'attendance.manage'   => 'attendance',   // everyone's attendance, selfies and flagged punches
    'users.manage'        => 'users',        // user accounts
    'users.create'        => 'users',        // add accounts for employees (Employee / Staff level only)
    'users.online'        => 'users',        // Who's online: signed-in users, their page and device; end a session
    'audit.view'          => 'users',        // Audit trail: who did what, when and from where (read only)
    'support.manage'      => 'support',      // Problem reports sent by users (account menu → Report a problem)
    'company.manage'      => 'company',
    'face.enroll'         => 'attendance',
    'schedules.manage'    => 'attendance',   // shifts and employee schedules
    'memos.manage'        => 'attendance',   // tardiness memos
    'kiosk.manage'        => 'attendance',   // register / disable attendance kiosks
    'attendance.ob'       => 'attendance',   // official business: fill in Time Out – AM / Time In – PM with reason and justification
    'reports.view'        => 'reports',      // daily logs monitoring and report generation
    'jd.manage'           => 'job_descriptions', // create / edit / submit / new version / archive JDs, positions, salary grades
    'jd.approve'          => 'job_descriptions', // approve or return JDs (never one's own submission, except the Administrator)
    'org.manage'          => 'organization',  // departments, branches, work locations, cost centers, employment types
    'salary.request'      => 'salary',        // file salary adjustment requests
    'salary.view'         => 'salary',        // see salary adjustments and salary history
    'recruitment.manage'  => 'recruitment',   // requisitions, vacancies, applicants, interviews, offers, hiring
    'recruitment.approve' => 'recruitment',   // approve job requisitions (not one's own)
    'onboarding.manage'   => 'recruitment',   // onboarding checklists of new hires
    'evaluations.manage'  => 'performance',   // probationary / quarterly evaluations of everyone
    'medical.manage'      => 'medical',       // medical examinations (sensitive health data)
    'payroll.manage'      => 'payroll',       // pay periods, generate, adjustments, release
    'reports.all'         => 'reports',       // read every HR report (no other rights: cannot approve, edit or open the source records)
    'payroll.approve'     => 'payroll',       // approve payroll runs and adjustments (not one's own)
    'benefits.manage'     => 'benefits',      // benefit plans and employee enrollments
    'loans.manage'        => 'loans',         // file loans / advances, record payments, post payroll deductions
    'loans.approve'       => 'loans',         // approve loans (not one's own filing, except the Administrator)
    'performance.manage'  => 'performance',   // KPIs and reviews of every employee
    'performance.review'  => 'performance',   // KPIs and reviews of one's team
    'er.manage'           => 'employee_relations', // disciplinary cases (confidential): create, update
    'er.view'             => 'employee_relations', // disciplinary cases (confidential): read only
    'assets.manage'       => 'assets',        // company property and accountabilities
    'separation.manage'   => 'offboarding',   // separations, exit checklist, clearance set-up
    'clearance.sign'      => 'offboarding',   // clear one's own department's clearance items
    'finalpay.manage'     => 'offboarding',   // compute final pay
    'finalpay.approve'    => 'offboarding',   // approve / release final pay (not one's own computation)
    'announcements.manage' => 'communication', // publish announcements, see who read / acknowledged
    'tickets.manage'      => 'tickets',       // HR request tickets: receive, review, approve, complete
    'team.view'           => 'team',         // supervisor: own team's attendance, leave and overtime
    'self.attendance'     => 'self_service', // check in / out with selfie, own history
    'self.payslips'       => 'self_service', // My records: own payslips, documents, benefits, loans
    'self.leave'          => 'self_service', // file own leave
    'self.overtime'       => 'self_service', // file own overtime
];

/** The four access levels. super_admin can do everything without a list. */
const ROLE_LABELS = ['super_admin' => 'Super Admin (Owner)', 'hr_head' => 'HR Supervisor', 'hr_staff' => 'HR Staff (Coordinator)', 'management' => 'Management',
                     'finance' => 'Finance', 'it_admin' => 'IT / Admin', 'supervisor' => 'Supervisor', 'staff' => 'Employee / Staff'];

const ROLE_PERMISSIONS = [
    'hr_head'    => ['dashboard.view', 'employees.view', 'employees.create', 'employees.update', 'employees.delete',
                     'compensation.manage', 'documents.manage', 'contracts.manage', 'trainings.manage', 'overtime.manage',
                     'leave.manage', 'leave.admin', 'attendance.manage', 'users.manage', 'face.enroll', 'team.view',
                     'schedules.manage', 'memos.manage', 'kiosk.manage', 'attendance.ob', 'reports.view',
                     'jd.manage', 'jd.approve', 'org.manage', 'reports.all', 'salary.request', 'salary.view',
                     'benefits.manage', 'loans.manage', 'loans.approve', 'performance.manage', 'performance.review', 'er.manage', 'assets.manage',
                     'separation.manage', 'clearance.sign', 'finalpay.manage', 'finalpay.approve',
                     'announcements.manage', 'tickets.manage',
                     'recruitment.manage', 'onboarding.manage', 'evaluations.manage', 'medical.manage', 'payroll.manage',
                     'users.create', 'users.online', 'audit.view', 'self.attendance', 'self.leave', 'self.overtime', 'self.payslips'],
    // HR Staff (Coordinator): DTR and adding new users only — no 201 files
    'hr_staff'   => ['reports.view', 'users.create', 'self.attendance'],
    // Salary adjustment approvers (HR → Department head → Finance → Management)
    'management' => ['reports.all', 'employees.view', 'dashboard.view', 'recruitment.approve', 'payroll.approve', 'salary.view', 'reports.view', 'team.view', 'loans.approve', 'performance.review', 'er.view', 'clearance.sign', 'finalpay.approve', 'self.attendance', 'self.leave', 'self.overtime', 'self.payslips'],
    'finance'    => ['payroll.approve', 'attendance.ob', 'self.attendance'],    // payroll and official business (OB) time only — no 201 files
    'it_admin'   => ['clearance.sign', 'self.attendance', 'self.leave', 'self.overtime', 'self.payslips', 'support.manage'],   // IT / Admin: account deactivation, IT clearance
    'supervisor' => ['team.view', 'performance.review', 'clearance.sign', 'self.attendance', 'self.leave', 'self.overtime', 'self.payslips'],
    'staff'      => ['self.attendance'],                                         // Employee / Staff: biometrics only
];

/** Older role names from earlier versions, renamed in place (same id, so accounts and approval steps keep working). */
const ROLE_RENAMES = ['hr_officer' => 'hr_head', 'employee' => 'staff'];

function role_label(array $roles): string
{
    if (!$roles) return 'No role';
    require_once __DIR__ . '/access_lib.php';
    $l = role_labels();
    return implode(', ', array_map(fn ($r) => $l[$r] ?? ucwords(str_replace('_', ' ', $r)), $roles));
}

/** Highest access level of a user: super_admin > hr_head > supervisor > staff. */
function primary_role(array $roles): string
{
    foreach (array_keys(ROLE_LABELS) as $r) if (in_array($r, $roles, true)) return $r;
    return $roles[0] ?? 'staff';
}

function ensure_permissions(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    $db = db();
    $names = array_keys(APP_PERMISSIONS);
    $list  = "'" . implode("','", $names) . "'";   // constants above, not user input
    $rlist = "'" . implode("','", array_keys(ROLE_LABELS)) . "'";
    $setting = function (string $k) use ($db): string {
        try {
            $st = $db->prepare('SELECT value FROM app_settings WHERE name = ?');
            $st->bind_param('s', $k); $st->execute(); $r = $st->get_result()->fetch_row(); $st->close();
            return $r ? (string) $r[0] : '';
        } catch (Throwable $e) { return ''; }
    };
    $seeded = json_decode($setting('perm_seeded'), true) ?: [];
    $newPerms = array_values(array_diff($names, $seeded));
    $roleRows = $db->query("SELECT name FROM roles WHERE name IN ($rlist)")->fetch_all(MYSQLI_ASSOC);
    $missingRoles = array_values(array_diff(array_keys(ROLE_LABELS), array_column($roleRows, 'name')));
    $v2 = $setting('access_levels_v2') === '1';
    $v3 = $setting('access_levels_v3') === '1';
    if (!$newPerms && !$missingRoles && $v2 && $v3) return;
    foreach (ROLE_RENAMES as $old => $new) {
        $stmt = $db->prepare('UPDATE roles SET name = ? WHERE name = ? AND NOT EXISTS (SELECT 1 FROM (SELECT name FROM roles) x WHERE x.name = ?)');
        $stmt->bind_param('sss', $new, $old, $new);
        $stmt->execute();
        $stmt->close();
    }
    foreach (APP_PERMISSIONS as $name => $module) {
        $stmt = $db->prepare('INSERT IGNORE INTO permissions (name, module) VALUES (?, ?)');
        $stmt->bind_param('ss', $name, $module);
        $stmt->execute();
        $stmt->close();
    }
    foreach (array_keys(ROLE_LABELS) as $r) {
        $stmt = $db->prepare('INSERT IGNORE INTO roles (name) VALUES (?)');
        $stmt->bind_param('s', $r);
        $stmt->execute();
        $stmt->close();
    }
    // defaults: a level created just now gets all its defaults; existing levels get only permissions that are new
    foreach (ROLE_PERMISSIONS as $role => $perms) {
        $give = in_array($role, $missingRoles, true) ? $perms : array_values(array_intersect($perms, $newPerms));
        if (!$give) continue;
        $plist = "'" . implode("','", $give) . "'";      // constants above, not user input
        $stmt = $db->prepare("INSERT IGNORE INTO role_permissions (role_id, permission_id)
                              SELECT r.id, p.id FROM roles r JOIN permissions p ON p.name IN ($plist) WHERE r.name = ?");
        $stmt->bind_param('s', $role);
        $stmt->execute();
        $stmt->close();
    }
    // once: the access levels of this version (Finance: payroll only; Employee / Staff: biometrics only)
    if (!$v2) {
        foreach (['finance', 'staff'] as $role) {
            $plist = "'" . implode("','", ROLE_PERMISSIONS[$role]) . "'";
            $stmt = $db->prepare("DELETE rp FROM role_permissions rp JOIN roles r ON r.id = rp.role_id JOIN permissions p ON p.id = rp.permission_id WHERE r.name = ? AND p.name NOT IN ($plist)");
            $stmt->bind_param('s', $role); $stmt->execute(); $stmt->close();
            $stmt = $db->prepare("INSERT IGNORE INTO role_permissions (role_id, permission_id) SELECT r.id, p.id FROM roles r JOIN permissions p ON p.name IN ($plist) WHERE r.name = ?");
            $stmt->bind_param('s', $role); $stmt->execute(); $stmt->close();
        }
    }
    $db->query("CREATE TABLE IF NOT EXISTS app_settings (name VARCHAR(60) NOT NULL PRIMARY KEY, value TEXT NOT NULL, updated_by BIGINT UNSIGNED NULL, updated_at DATETIME NULL) ENGINE=InnoDB");
    // once (v3): "My records" (own payslips, documents, benefits, loans) for Supervisor, Management and IT / Admin —
    // the v2 update gave it to HR Supervisor only. Afterwards the Owner's choices stay.
    if (!$v3) {
        $db->query("INSERT IGNORE INTO role_permissions (role_id, permission_id) SELECT r.id, p.id FROM roles r JOIN permissions p ON p.name = 'self.payslips' WHERE r.name IN ('supervisor','management','it_admin')");
    }
    $db->query('ALTER TABLE app_settings MODIFY value TEXT NOT NULL');     // older installs had VARCHAR(500): the permission list is longer
    $stmt = $db->prepare("INSERT INTO app_settings (name, value, updated_at) VALUES ('perm_seeded', ?, NOW()), ('access_levels_v2', '1', NOW()), ('access_levels_v3', '1', NOW()) ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = NOW()");
    $js = json_encode($names); $stmt->bind_param('s', $js); $stmt->execute(); $stmt->close();
    access_bump();
}

/** Employee ids in the signed-in user's team: direct reports + people in departments they head. */
function team_employee_ids(?array $user = null): array
{
    $user ??= current_user();
    $me = (int) ($user['employee_id'] ?? 0);
    if (!$me) return [];
    static $cache = [];
    if (isset($cache[$me])) return $cache[$me];
    $rows = db()->query("SELECT e.id FROM employees e WHERE e.deleted_at IS NULL AND e.id <> $me
                         AND (e.supervisor_id = $me OR e.org_unit_id IN (SELECT id FROM org_units WHERE head_employee_id = $me))")->fetch_all(MYSQLI_NUM);
    return $cache[$me] = array_map(fn ($r) => (int) $r[0], $rows);
}

/**
 * Recent wrong passwords for one Employee ID: counted since the latest of (LOGIN_LOCK_MINUTES ago, the account's last
 * successful sign-in, an administrator's unlock). Unknown IDs count the same way, so the answer never reveals which exist.
 */
function login_account_failures(string $employeeNo): int
{
    if ($employeeNo === '') return 0;
    return (int) db_value("SELECT COUNT(*) FROM audit_logs f
        WHERE f.event = 'login_failed' AND JSON_UNQUOTE(JSON_EXTRACT(f.new_values, '$.employee_no')) = ?
          AND f.created_at > NOW() - INTERVAL ? MINUTE
          AND f.created_at > COALESCE((SELECT MAX(s.created_at) FROM audit_logs s JOIN users u ON u.id = s.auditable_id JOIN employees e ON e.id = u.employee_id
                                       WHERE s.event = 'login' AND s.auditable_type = 'users' AND e.employee_no = ?), '1970-01-01')
          AND f.created_at > COALESCE((SELECT MAX(k.created_at) FROM audit_logs k
                                       WHERE k.event = 'login_unlocked' AND JSON_UNQUOTE(JSON_EXTRACT(k.new_values, '$.employee_no')) = ?), '1970-01-01')",
        [$employeeNo, LOGIN_LOCK_MINUTES, $employeeNo, $employeeNo]);
}

/** Recent failed sign-ins from one computer, all accounts together (safety net against trying many accounts). */
function login_ip_failures(string $ip): int
{
    return (int) db_value("SELECT COUNT(*) FROM audit_logs WHERE event = 'login_failed' AND ip_address = ? AND created_at > NOW() - INTERVAL ? MINUTE", [$ip, LOGIN_LOCK_MINUTES]);
}

/** Where each access level lands after signing in. */
function home_page(): string
{
    $u = current_user();
    if (!$u) return 'login.php';
    if (user_can('dashboard.view')) return 'dashboard.php';
    if (user_can('team.view')) return 'team.php';
    require_once __DIR__ . '/edition.php';
    if ($u['employee_id']) return app_module_allowed('ess.php') ? 'ess.php' : 'attendance.php';   // employees: their portal (Payroll + FaceBio: the time clock)
    return 'leave.php';
}

/** Account check page: only from this computer, and only while enabled in config.php. */
function account_recovery_allowed(): bool
{
    $enabled = defined('ACCOUNT_RECOVERY') ? ACCOUNT_RECOVERY : DEBUG;
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    return $enabled && in_array($ip, ['127.0.0.1', '::1'], true);
}

/** True when the stored value is a real password hash (not plain text). */
function is_password_hash(?string $value): bool
{
    return is_string($value) && password_get_info($value)['algo'] !== null && password_get_info($value)['algo'] !== 0;
}
