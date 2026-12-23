<?php
/**
 * Pre-deployment readiness check — run it on the server before testing with real data and again before going live:
 *     C:\xampp\php\php.exe C:\xampp\htdocs\hris-php\tools\preflight.php
 * Command line only (the tools folder is also blocked from the web). Prints PASS / WARN / FAIL per check; exit code 1 if anything FAILs.
 * It reads settings and the database; it changes nothing.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
require __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/config_defaults.php';
mysqli_report(MYSQLI_REPORT_OFF);
$probe = @new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, (int) DB_PORT);
if ($probe->connect_errno) {
    echo "FAIL  Database    Cannot connect to " . DB_NAME . ' on ' . DB_HOST . ': ' . $probe->connect_error . "\n\nStart MariaDB (XAMPP Control Panel) and check includes/config.php, then run this again.\n";
    exit(1);
}
$probe->close();
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
require __DIR__ . '/../includes/hrx_lib.php';

$results = [];
$add = function (string $status, string $area, string $msg) use (&$results) { $results[] = [$status, $area, $msg]; };
$root = dirname(__DIR__);
$storage = rtrim(STORAGE_PATH, '/\\');

// ---- PHP and extensions
version_compare(PHP_VERSION, '8.1.0', '>=') ? $add('PASS', 'PHP', 'PHP ' . PHP_VERSION) : $add('FAIL', 'PHP', 'PHP ' . PHP_VERSION . ' — 8.1 or newer is required');
foreach (['mysqli', 'openssl', 'mbstring', 'fileinfo', 'gd', 'json'] as $x) extension_loaded($x) ? $add('PASS', 'PHP', "extension $x") : $add($x === 'gd' ? 'WARN' : 'FAIL', 'PHP', "extension $x is not loaded (php.ini)");

// ---- Configuration (includes/config.php)
DEBUG ? $add('FAIL', 'Config', 'DEBUG is true — set it to false (errors would show technical details)') : $add('PASS', 'Config', 'DEBUG is off');
ACCOUNT_RECOVERY ? $add('FAIL', 'Config', 'ACCOUNT_RECOVERY is true — set it to false (account_check.php must not stay open)') : $add('PASS', 'Config', 'Account recovery is off');
DB_USER === 'root' ? $add('WARN', 'Database', 'Connecting as root — create a dedicated MariaDB user with rights on ' . DB_NAME . ' only') : $add('PASS', 'Database', 'Dedicated database user ' . DB_USER);
DB_PASS === '' ? $add('FAIL', 'Database', 'The database password is empty — set a strong password for the database user') : $add('PASS', 'Database', 'Database password is set');
ini_get('display_errors') && strtolower((string) ini_get('display_errors')) !== 'off' ? $add('WARN', 'PHP', 'display_errors is on in php.ini (the app turns it off when DEBUG is false)') : $add('PASS', 'PHP', 'display_errors off');
(int) ini_get('session.use_strict_mode') ? $add('PASS', 'PHP', 'session.use_strict_mode') : $add('WARN', 'PHP', 'session.use_strict_mode is off in php.ini (the app sets it at runtime)');

// ---- Files and keys
foreach (['.data_key' => 'Government IDs, bank numbers, case and medical texts', '.face_key' => 'face templates'] as $k => $what) {
    is_file("$storage/$k") ? $add('WARN', 'Keys', "storage/$k exists — BACK IT UP to a safe place outside the server ($what cannot be read without it)")
                           : $add('PASS', 'Keys', "storage/$k not created yet (created on first use; back it up afterwards)");
}
is_writable($storage) ? $add('PASS', 'Files', 'storage/ is writable') : $add('FAIL', 'Files', 'storage/ is not writable by PHP');
is_file("$storage/.htaccess") ? $add('PASS', 'Files', 'storage/.htaccess blocks web access') : $add('FAIL', 'Files', 'storage/.htaccess is missing — uploaded files could be downloaded directly');
is_file("$root/.htaccess") ? $add('PASS', 'Files', 'root .htaccess (security headers, blocked folders)') : $add('FAIL', 'Files', 'root .htaccess is missing');
foreach (['install.php', 'setup.php', 'account_check.php'] as $f) if (is_file("$root/$f")) $add('WARN', 'Files', "$f is present — delete it (or move it out of the web folder) after installation");
foreach (glob("$root/*.{sql,bak,zip,log}", GLOB_BRACE) ?: [] as $f) $add('WARN', 'Files', basename($f) . ' in the web folder — move it out');

// ---- Accounts
$defaults = ['Welcome2026', 'Admin2026x', 'admin', 'admin123', 'password', 'Password1', '12345678'];
$weak = 0;
foreach (db_rows('SELECT id, name, password AS password_hash FROM users WHERE is_active = 1') as $u) {
    foreach ($defaults as $pw) if ($u['password_hash'] && password_verify($pw, $u['password_hash'])) { $add('FAIL', 'Accounts', "User \"{$u['name']}\" still uses a default / test password"); $weak++; break; }
}
if (!$weak) $add('PASS', 'Accounts', 'No active account uses a known default password');
$admins = (int) db_value("SELECT COUNT(DISTINCT ur.user_id) FROM user_roles ur JOIN roles r ON r.id = ur.role_id JOIN users u ON u.id = ur.user_id WHERE r.name = 'super_admin' AND u.is_active = 1");
$admins >= 1 && $admins <= 3 ? $add('PASS', 'Accounts', "$admins active Administrator account(s)") : $add('WARN', 'Accounts', "$admins active Administrator accounts — keep 1 to 3");
require_once __DIR__ . '/../includes/access_lib.php';
foreach (array_intersect_key(role_labels(), ['hr_head' => 1, 'finance' => 1, 'management' => 1, 'it_admin' => 1]) as $r => $l) {   // names as set in Access levels
    $n = (int) db_value("SELECT COUNT(*) FROM user_roles ur JOIN roles r ON r.id = ur.role_id JOIN users u ON u.id = ur.user_id WHERE r.name = ? AND u.is_active = 1", [$r]);
    $n ? $add('PASS', 'Approvers', "$l: $n user(s)") : $add('WARN', 'Approvers', "No active $l user — approval steps for this role fall to the Administrator");
}

// ---- Two-factor sign-in (policy set by the administrator in Administration → Company)
require_once __DIR__ . '/../includes/twofa.php';
twofa_schema();
$tfp = twofa_policy();
if ($tfp['mode'] === 'off') $add('WARN', 'Accounts', 'Two-factor sign-in is turned OFF — consider Optional or Required for administrators and HR');
elseif ($tfp['mode'] === 'optional') {
    $on = (int) db_value("SELECT COUNT(DISTINCT u.id) FROM users u JOIN user_roles ur ON ur.user_id = u.id JOIN roles r ON r.id = ur.role_id WHERE u.is_active = 1 AND u.two_factor_enabled_at IS NOT NULL AND r.name IN ('super_admin','hr_head','finance','management')");
    $add('PASS', 'Accounts', "Two-factor sign-in is optional (users are asked Yes / No); $on administrator / HR / Finance / Management account(s) have it on");
} else {
    $missing = $tfp['roles'] ? db_rows('SELECT DISTINCT u.name FROM users u JOIN user_roles ur ON ur.user_id = u.id JOIN roles r ON r.id = ur.role_id
                        WHERE u.is_active = 1 AND u.two_factor_enabled_at IS NULL AND r.name IN (' . db_in(count($tfp['roles'])) . ')', $tfp['roles']) : [];
    $missing ? $add('WARN', 'Accounts', count($missing) . ' account(s) that require two-factor have not set it up yet (they must on next sign-in): ' . implode(', ', array_slice(array_column($missing, 'name'), 0, 6)))
             : $add('PASS', 'Accounts', 'Every account that requires two-factor sign-in has it on');
}

// ---- Master data needed by the workflows
$q = fn (string $sql) => (int) db_value($sql);
$noRate = $q("SELECT COUNT(*) FROM employees e WHERE e.deleted_at IS NULL AND e.employment_status IN ('active','on_leave') AND NOT EXISTS (SELECT 1 FROM Employee_Compensation c WHERE c.EmployeeID = e.id AND c.IsActive = 1)");
$noRate ? $add('WARN', 'Data', "$noRate active employee(s) without a salary rate (payroll and final pay skip them)") : $add('PASS', 'Data', 'Every active employee has a salary rate');
$noSup = $q("SELECT COUNT(*) FROM employees WHERE deleted_at IS NULL AND employment_status IN ('active','on_leave') AND supervisor_id IS NULL");
$noSup ? $add('WARN', 'Data', "$noSup active employee(s) without a supervisor (evaluations and approvals go to HR)") : $add('PASS', 'Data', 'Every active employee has a supervisor');
$noHead = $q("SELECT COUNT(*) FROM org_units WHERE unit_type = 'department' AND is_active = 1 AND head_employee_id IS NULL");
$noHead ? $add('WARN', 'Data', "$noHead department(s) without a head (department-head steps are skipped)") : $add('PASS', 'Data', 'Every department has a head');
$dups = db_rows("SELECT first_name, last_name, birth_date, COUNT(*) n FROM employees WHERE deleted_at IS NULL AND employment_status IN ('active','on_leave') GROUP BY company_id, first_name, last_name, birth_date HAVING n > 1");
foreach ($dups as $d) $add('FAIL', 'Data', "Possible duplicate employee: {$d['first_name']} {$d['last_name']} ({$d['n']} records, same birth date) — payroll blocks them");
if (!$dups) $add('PASS', 'Data', 'No duplicate employees (same name and birth date)');
$noBank = $q("SELECT COUNT(*) FROM employees e WHERE e.deleted_at IS NULL AND e.employment_status IN ('active','on_leave') AND NOT EXISTS (SELECT 1 FROM employee_bank_accounts b WHERE b.employee_id = e.id AND b.is_payroll = 1 AND b.status = 'active')");
$noBank ? $add('WARN', 'Data', "$noBank active employee(s) without a payroll bank account") : $add('PASS', 'Data', 'Every active employee has a payroll account');
$hol = $q("SELECT COUNT(*) FROM holidays WHERE YEAR(holiday_date) = YEAR(CURDATE())");
$hol >= 10 ? $add('PASS', 'Data', "$hol holidays for " . date('Y')) : $add('WARN', 'Data', "Only $hol holiday(s) for " . date('Y') . ' — load the year\'s proclamation (Leave setup → Holidays)');
$loc = $q('SELECT COUNT(*) FROM work_locations WHERE is_active = 1');
$loc ? $add('PASS', 'Data', "$loc active work location(s) with geofence") : $add('WARN', 'Data', 'No work location — GPS clock-in cannot be checked');

// ---- E-mail and password policy
require_once __DIR__ . '/../includes/password_policy.php';
mail_configured() ? $add('PASS', 'E-mail', 'SMTP configured (' . SMTP_HOST . ':' . SMTP_PORT . ') — test it with tools\\test_mail.php')
                  : $add('WARN', 'E-mail', 'E-mail is off — password reminders are in-app only. Set MAIL_ENABLED and the SMTP settings in includes/config.php');
if (mail_configured() && APP_URL === '') $add('WARN', 'E-mail', 'APP_URL is empty — e-mails cannot include the HRIS address');
if (mail_configured() && APP_URL !== '' && !str_starts_with(APP_URL, 'https://')) $add('WARN', 'E-mail', 'APP_URL is not https://');
$noMail = (int) db_value("SELECT COUNT(*) FROM users WHERE is_active = 1 AND (email IS NULL OR email = '')");
$noMail ? $add('WARN', 'Accounts', "$noMail active account(s) without an e-mail address (no e-mail reminders)") : $add('PASS', 'Accounts', 'Every active account has an e-mail address');
$add('PASS', 'Passwords', 'Policy: remind after ' . PASSWORD_MAX_AGE_DAYS . ' days, every ' . PASSWORD_REMIND_EVERY_DAYS . ' days' . (PASSWORD_FORCE_CHANGE ? '; change required after ' . (PASSWORD_MAX_AGE_DAYS + PASSWORD_GRACE_DAYS) . ' days' : '; change not enforced'));

// ---- Automation
$stamp = glob("$storage/.automation-*") ?: [];
$stamp ? $add('PASS', 'Automation', 'Daily tasks last ran ' . substr(basename(end($stamp)), 12)) : $add('WARN', 'Automation', 'Daily tasks have not run on this server — schedule tools\\daily_tasks.php in Windows Task Scheduler');

// ---- Report
$c = ['PASS' => 0, 'WARN' => 0, 'FAIL' => 0];
foreach ($results as [$s, $a, $m]) { $c[$s]++; printf("%-4s  %-10s  %s\n", $s, $a, $m); }
printf("\n%d passed, %d warning(s), %d failure(s).%s\n", $c['PASS'], $c['WARN'], $c['FAIL'], $c['FAIL'] ? ' Fix the FAIL lines before going live.' : ' Review the warnings before going live.');
exit($c['FAIL'] ? 1 : 0);
