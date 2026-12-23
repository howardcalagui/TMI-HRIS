<?php
/**
 * Fresh start: remove all employees (and everything linked to them) but keep the setup and the Administrator login.
 *
 *   C:\xampp\php\php.exe C:\xampp\htdocs\hris-php\tools\reset_employees.php
 *       → DRY RUN: shows exactly what would be removed. Nothing changes.
 *   C:\xampp\php\php.exe C:\xampp\htdocs\hris-php\tools\reset_employees.php --execute
 *       → backs up the database to storage\backups\, then removes.
 *
 * Kept: every employee whose account has the Administrator role (so you can still sign in), plus --keep=EMP-…,EMP-…;
 *       company profile, branches, departments, positions, job descriptions, salary grades, shifts, schedules templates,
 *       holidays, leave types, pay rules, 201 requirement list, work locations, kiosk devices, settings.
 * Removed: all other employees and what is linked to them — accounts, attendance and selfies, schedules, leave,
 *       overtime, payroll lines, salary history, loans, benefits, evaluations, KPIs, trainings, documents, face enrollments,
 *       requirements, contracts, cases, property, separations, notifications… (found through the database's foreign keys)
 *       and their uploaded files. The audit log is kept (people are detached from it).
 * Options: --keep=EMP-2026-0101,EMP-2026-0107   also keep these employees
 *          --include-recruitment               also remove requisitions, applicants, interviews, offers
 *          --include-payroll                   also remove payroll periods and runs
 *          --skip-backup                       do not back up first (NOT recommended)
 * Command line only. Run it only when you mean it; the backup is your way back.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
require __DIR__ . '/../includes/auth.php';
require __DIR__ . '/../includes/purge_lib.php';

$o = getopt('', ['execute', 'keep::', 'include-recruitment', 'include-payroll', 'skip-backup']);
$execute = isset($o['execute']);
$keepNos = array_filter(array_map('trim', explode(',', (string) ($o['keep'] ?? ''))));

// ---- who stays
$admins = array_map('intval', array_column(db_rows("SELECT DISTINCT u.employee_id FROM users u JOIN user_roles ur ON ur.user_id = u.id JOIN roles r ON r.id = ur.role_id
                                                    WHERE r.name = 'super_admin' AND u.is_active = 1 AND u.employee_id IS NOT NULL"), 'employee_id'));
$extra = [];
foreach ($keepNos as $no) {
    $id = db_value('SELECT id FROM employees WHERE employee_no = ?', [$no]);
    if (!$id) { fwrite(STDERR, "No employee $no — check --keep.\n"); exit(2); }
    $extra[] = (int) $id;
}
$keep = array_values(array_unique(array_merge($admins, $extra)));
if (!$admins) { fwrite(STDERR, "No active Administrator account is linked to an employee — refusing (you would be locked out).\n"); exit(2); }
$remove = array_map('intval', array_column(db_rows('SELECT id FROM employees WHERE id NOT IN (' . db_in(count($keep)) . ')', $keep), 'id'));

echo $execute ? "FRESH START — removing employees\n" : "DRY RUN — nothing will be changed (add --execute to do it)\n";
echo "\nKept (" . count($keep) . "):\n";
foreach (db_rows('SELECT employee_no, first_name, last_name FROM employees WHERE id IN (' . db_in(count($keep)) . ') ORDER BY employee_no', $keep) as $e) {
    echo "   {$e['employee_no']}  {$e['first_name']} {$e['last_name']}\n";
}
echo 'To remove: ' . count($remove) . " employee(s)" . (isset($o['include-recruitment']) ? ' + all recruitment records' : '') . (isset($o['include-payroll']) ? ' + all payroll periods and runs' : '') . "\n";
if (!$remove && !isset($o['include-recruitment']) && !isset($o['include-payroll'])) { echo "Nothing to remove.\n"; exit(0); }

// ---- backup (real run only)
if ($execute && !isset($o['skip-backup'])) {
    $dir = rtrim(STORAGE_PATH, '/\\') . DIRECTORY_SEPARATOR . 'backups';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    $file = $dir . DIRECTORY_SEPARATOR . 'hris-before-reset-' . date('Ymd-His') . '.sql';
    $cnf = $dir . DIRECTORY_SEPARATOR . '.dump-' . bin2hex(random_bytes(6)) . '.cnf';       // password never on the command line
    file_put_contents($cnf, "[client]\nuser=" . DB_USER . "\npassword=\"" . addcslashes(DB_PASS, '"\\') . "\"\nhost=" . DB_HOST . "\nport=" . DB_PORT . "\n");
    @chmod($cnf, 0600);
    $cands = [dirname(PHP_BINARY) . '/../mysql/bin/mysqldump.exe', dirname(PHP_BINARY) . '/../mysql/bin/mysqldump', 'mysqldump', 'mariadb-dump'];
    $ok = false;
    foreach ($cands as $exe) {
        if (str_contains($exe, '/') && !is_file($exe)) continue;
        $cmd = escapeshellarg($exe) . ' --defaults-extra-file=' . escapeshellarg($cnf) . ' --single-transaction --routines --triggers --default-character-set=utf8mb4 '
             . escapeshellarg(DB_NAME) . ' > ' . escapeshellarg($file) . ' 2>&1';
        exec($cmd, $out, $rc);
        if ($rc === 0 && is_file($file) && filesize($file) > 1000) { $ok = true; break; }
    }
    @unlink($cnf);
    if (!$ok) { @unlink($file); fwrite(STDERR, "The backup failed, so nothing was removed. Check that MySQL/MariaDB tools are installed (C:\\xampp\\mysql\\bin), or back up yourself and use --skip-backup.\n"); exit(1); }
    echo "\nBackup: $file (" . round(filesize($file) / 1048576, 1) . " MB)\n";
}

// ---- remove (inside one transaction; the dry run rolls it back)
$p = new Purge();
db()->begin_transaction();
try {
    $p->ids('employees', $remove);
    if (isset($o['include-recruitment'])) {
        $p->ids('job_requisitions', array_column(db_rows('SELECT id FROM job_requisitions'), 'id'));
        $p->ids('applicants', array_column(db_rows('SELECT id FROM applicants'), 'id'));
    }
    if (isset($o['include-payroll'])) {
        $p->ids('payroll_runs', array_column(db_rows('SELECT id FROM payroll_runs'), 'id'));
        $p->ids('payroll_periods', array_column(db_rows('SELECT id FROM payroll_periods'), 'id'));
    }
    if ($execute) db()->commit(); else db()->rollback();
} catch (Throwable $e) {
    db()->rollback();
    fwrite(STDERR, "\nStopped: " . $e->getMessage() . "\nNothing was removed (the change was rolled back).\n");
    exit(1);
}

arsort($p->deleted);
echo "\n" . ($execute ? 'Removed' : 'Would remove') . " — records per table:\n";
foreach ($p->deleted as $t => $n) if ($n) printf("   %-34s %7d\n", $t, $n);
if ($p->cleared) {
    echo "Links cleared (records kept):\n";
    foreach ($p->cleared as $tc => $n) printf("   %-34s %7d\n", $tc, $n);
}
$files = count(array_unique($p->files));
if ($execute) {
    $gone = purge_delete_files($p->files);
    audit(null, null, 'employees', 0, 'fresh_start_reset', ['employees_removed' => count($remove), 'kept' => $keep, 'files_removed' => $gone,
          'recruitment' => isset($o['include-recruitment']), 'payroll' => isset($o['include-payroll'])]);
    echo "Uploaded files removed: $gone\n";
    echo "\nDone. Next: sign in as the Administrator → Employees → Register employee. Then set supervisors and department\n";
    echo "heads, create user accounts, and enroll faces (Face recognition → Enroll faces).\n";
} else {
    echo "Uploaded files that would be removed: $files\n";
    echo "\nNothing was changed. To do it: php tools/reset_employees.php --execute" . ($keepNos ? ' --keep=' . implode(',', $keepNos) : '') . "\n";
}
