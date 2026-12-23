<?php
/**
 * Checks that the database has the tables this app uses.
 * Pages call require_schema() (via auth.php); if something is missing the
 * visitor is sent to install.php, which explains or fixes it.
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';

const REQUIRED_TABLES = [
    'core' => ['companies', 'org_units', 'positions', 'cost_centers', 'work_locations', 'employees',
               'employee_movements', 'biometric_consents', 'document_categories', 'employee_documents',
               'face_templates', 'employee_government_ids', 'employment_contracts', 'trainings', 'employee_trainings',
               'leave_types', 'leave_ledger', 'leave_blackout_periods', 'holidays', 'pay_rules', 'approval_workflows',
               'approval_workflow_steps', 'approval_requests', 'approval_actions', 'employee_schedules', 'daily_time_records'],
    // Created automatically by install.php from database/03_account_tables.sql
    'account' => ['users', 'roles', 'permissions', 'role_permissions', 'user_roles', 'audit_logs'],
    'attendance' => ['attendance_punches', 'leave_applications', 'overtime_requests'],
    // Created automatically by install.php from database/04_compensation_tables.sql
    'compensation' => ['Employee_Compensation', 'Employee_Allowances', 'Employee_Deductions'],
    // Created automatically by install.php from database/05_hr_modules.sql
    'hr_modules' => ['hr_policies', 'overtime_computations', 'leave_application_days', 'approval_step_rules',
                     'employee_government_id_documents'],
];

/** Tables that only count as present when they have this column (same name, different design). */
const REQUIRED_KEY_COLUMNS = [
    'employee_compensation' => 'compensationid',
    'employee_allowances'   => 'allowanceid',
    'employee_deductions'   => 'deductionid',
];

/** Groups install.php can create by itself, with their SQL file. */
const AUTO_CREATE_GROUPS = [            // created in this order (later groups need the earlier ones)
    'account'      => 'database/03_account_tables.sql',
    'compensation' => 'database/04_compensation_tables.sql',
    'hr_modules'   => 'database/05_hr_modules.sql',
];

/** Returns ['ok' => bool, 'error' => ?string, 'missing' => [group => [tables]]]. */
function schema_status(bool $fresh = false): array
{
    static $cache = null;
    if ($cache !== null && !$fresh) {
        return $cache;
    }
    try {
        $present = [];
        $res = db()->query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()');
        while ($row = $res->fetch_row()) {
            $present[strtolower($row[0])] = true;
        }
        // Columns of tables whose name alone is not enough (case-insensitive on Windows)
        $columns = [];
        $res = db()->query("SELECT LOWER(table_name), LOWER(column_name) FROM information_schema.columns
                            WHERE table_schema = DATABASE()
                              AND LOWER(table_name) IN ('" . implode("','", array_keys(REQUIRED_KEY_COLUMNS)) . "')");
        while ($row = $res->fetch_row()) {
            $columns[$row[0]][$row[1]] = true;
        }
        $has = function (string $table) use ($present, $columns): bool {
            $t = strtolower($table);
            if (!isset($present[$t])) return false;
            return !isset(REQUIRED_KEY_COLUMNS[$t]) || isset($columns[$t][REQUIRED_KEY_COLUMNS[$t]]);
        };
        $missing = [];
        foreach (REQUIRED_TABLES as $group => $tables) {
            $gone = array_values(array_filter($tables, fn ($t) => !$has($t)));
            if ($gone) $missing[$group] = $gone;
        }
        $cache = ['ok' => !$missing, 'error' => null, 'missing' => $missing];
    } catch (Throwable $ex) {
        $cache = ['ok' => false, 'error' => $ex->getMessage(), 'missing' => []];
    }
    return $cache;
}

function require_schema(): void
{
    if (schema_status()['ok']) {
        return;
    }
    $wantsJson = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
    if ($wantsJson) {
        json_response(['status' => 'rejected',
            'message' => 'The database is not set up completely. Open install.php to fix it.'], 503);
    }
    header('Location: install.php');
    exit;
}

/**
 * The schema's older employee_allowances table (allowance_type_id design) has the same name as
 * Employee_Allowances on Windows. Rename it so the new table can be created. Data is kept.
 */
function rename_legacy_allowances_table(): bool
{
    $res = db()->query("SELECT table_name FROM information_schema.columns
                        WHERE table_schema = DATABASE() AND LOWER(table_name) = 'employee_allowances'
                          AND LOWER(column_name) = 'allowance_type_id' LIMIT 1");
    $row = $res->fetch_row();
    if (!$row) {
        return false;
    }
    $legacy = db()->query("SELECT COUNT(*) FROM information_schema.tables
                           WHERE table_schema = DATABASE() AND LOWER(table_name) = 'employee_allowances_legacy'")->fetch_row()[0];
    if ((int) $legacy > 0) {
        throw new RuntimeException('Both employee_allowances (old design) and employee_allowances_legacy exist. Rename or drop one of them in phpMyAdmin first.');
    }
    db()->query('RENAME TABLE `' . str_replace('`', '', $row[0]) . '` TO employee_allowances_legacy');
    return true;
}

/** Runs a .sql file with several statements. */
function run_sql_file(string $relativePath): void
{
    $sql = file_get_contents(__DIR__ . '/../' . $relativePath);
    if ($sql === false) {
        throw new RuntimeException($relativePath . ' is missing from the project folder.');
    }
    $db = db();
    $db->multi_query($sql);
    do {
        if ($r = $db->store_result()) $r->free();
    } while ($db->more_results() && $db->next_result());
}
