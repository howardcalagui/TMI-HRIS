<?php
/**
 * Organization setup: departments and branches (org_units), work locations, cost centers and employment types.
 * Tables from your schema: org_units, work_locations, cost_centers. New (database/08_organization.sql, also created here):
 *   employment_types — code, name, description, leave rules (earns credits, credit rate %), regular / probation / contract flags.
 * employees.employment_type keeps the code; its fixed CHECK list is removed so new types can be used
 * (the application checks the code against employment_types instead).
 */

require_once __DIR__ . '/auth.php';

const ORG_DEPT_TYPES = ['department' => 'Department', 'section' => 'Section'];
const ORG_BRANCH_TYPES = ['branch' => 'Branch', 'property' => 'Property', 'business_unit' => 'Business unit'];
const DEFAULT_EMPLOYMENT_TYPES = [
    // code => [name, is_regular, leave_eligible, credit_rate, probation_months, contract_required, description]
    'regular'                => ['Regular', 1, 1, 100, null, 0, 'Permanent employee after the probationary period.'],
    'probationary'           => ['Probationary', 0, 1, 100, 6, 1, 'On probation for up to 6 months before regularization (Labor Code Art. 296).'],
    'part_time'              => ['Part-time', 0, 1, 50, null, 1, 'Works fewer than the normal hours; leave credits are prorated.'],
    'project_based'          => ['Project-based', 0, 1, 100, null, 1, 'Employed for a specific project; employment ends with the project.'],
    'seasonal'               => ['Seasonal', 0, 0, 0, null, 1, 'Works only during a season of the year.'],
    'casual'                 => ['Casual', 0, 0, 0, null, 1, 'Work not usually necessary or desirable to the business.'],
    'independent_contractor' => ['Independent contractor', 0, 0, 0, null, 1, 'Not an employee; paid by output under a service contract.'],
    'other'                  => ['Other', 0, 0, 0, null, 0, ''],
];

/** Creates employment_types (seeded), removes the fixed CHECK on employees.employment_type, adds cost center columns. */
function org_schema(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    $db = db();
    try {
        $db->query("CREATE TABLE IF NOT EXISTS employment_types (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            company_id BIGINT UNSIGNED NOT NULL,
            code VARCHAR(40) NOT NULL,
            name VARCHAR(100) NOT NULL,
            description TEXT NULL,
            is_regular BOOLEAN NOT NULL DEFAULT FALSE,
            leave_eligible BOOLEAN NOT NULL DEFAULT TRUE,
            leave_credit_rate DECIMAL(5,2) NOT NULL DEFAULT 100.00,
            probation_months SMALLINT NULL,
            contract_required BOOLEAN NOT NULL DEFAULT FALSE,
            sort_order SMALLINT NOT NULL DEFAULT 0,
            is_active BOOLEAN NOT NULL DEFAULT TRUE,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE (company_id, code),
            CONSTRAINT fk_employment_types_company_id FOREIGN KEY (company_id) REFERENCES companies(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        org_seed_employment_types();
    } catch (Throwable $e) {
        error_log('org_schema employment_types: ' . $e->getMessage());
    }
    // The fixed list of employment types on employees is replaced by the employment_types table.
    // MariaDB keeps a CHECK written on the column inside the column definition, so the column is redefined without it;
    // a table-level CHECK is dropped by name.
    try {
        foreach (db_rows("SELECT CONSTRAINT_NAME FROM information_schema.CHECK_CONSTRAINTS
                          WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'employees' AND CHECK_CLAUSE LIKE '%independent_contractor%'") as $c) {
            $chkName = str_replace('`', '', (string) $c['CONSTRAINT_NAME']);
            if ($chkName === 'employment_type') $db->query('ALTER TABLE employees MODIFY employment_type VARCHAR(40) NOT NULL');
            else $db->query("ALTER TABLE employees DROP CONSTRAINT `$chkName`");
        }
    } catch (Throwable $e) {
        error_log('org_schema employees check: ' . $e->getMessage());
    }
    try {
        $cols = array_column($db->query('SHOW COLUMNS FROM cost_centers')->fetch_all(MYSQLI_ASSOC), 'Field');
        if (!in_array('description', $cols, true)) $db->query('ALTER TABLE cost_centers ADD COLUMN description VARCHAR(300) NULL AFTER name');
        if (!in_array('is_active', $cols, true)) $db->query('ALTER TABLE cost_centers ADD COLUMN is_active BOOLEAN NOT NULL DEFAULT TRUE AFTER description');
    } catch (Throwable $e) {
        // Pages still work with the default list (org_employment_types falls back to it)
    }
}

/** Adds the standard employment types to every company that has none. */
function org_seed_employment_types(): void
{
    $order = 0;
    foreach (db_rows('SELECT id FROM companies WHERE id NOT IN (SELECT DISTINCT company_id FROM employment_types)') as $c) {
        foreach (DEFAULT_EMPLOYMENT_TYPES as $code => [$name, $reg, $leave, $rate, $prob, $contract, $desc]) {
            db_exec('INSERT IGNORE INTO employment_types (company_id, code, name, description, is_regular, leave_eligible, leave_credit_rate, probation_months, contract_required, sort_order)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [(int) $c['id'], $code, $name, $desc, $reg, $leave, (float) $rate, $prob, $contract, ++$order]);
        }
    }
}

/**
 * Employment types: [code => row]. $companyId null = the user's companies (codes merged; the first name wins).
 * Falls back to the standard list when the table is not there yet.
 */
function org_employment_types(?int $companyId = null, bool $activeOnly = false): array
{
    org_schema();
    try {
        $where = ($companyId ? 'company_id = ' . (int) $companyId : company_filter('company_id')) . ($activeOnly ? ' AND is_active = 1' : '');
        $rows = db()->query("SELECT * FROM employment_types WHERE $where ORDER BY sort_order, name")->fetch_all(MYSQLI_ASSOC);
    } catch (Throwable $e) {
        $rows = [];
    }
    $out = [];
    foreach ($rows as $r) $out[$r['code']] ??= $r;
    if (!$out) {
        foreach (DEFAULT_EMPLOYMENT_TYPES as $code => [$name, $reg, $leave, $rate]) {
            $out[$code] = ['code' => $code, 'name' => $name, 'is_regular' => $reg, 'leave_eligible' => $leave, 'leave_credit_rate' => $rate, 'is_active' => 1];
        }
    }
    return $out;
}

/** [code => name] for selects and labels. */
function employment_type_names(?int $companyId = null, bool $activeOnly = false): array
{
    return array_map(fn ($r) => $r['name'], org_employment_types($companyId, $activeOnly));
}

/** Org units of a kind ('dept' = department / section, 'branch' = branch / property / business unit): [id => name]. */
function org_unit_names(int $companyId, string $kind, bool $activeOnly = true): array
{
    $types = array_keys($kind === 'dept' ? ORG_DEPT_TYPES : ORG_BRANCH_TYPES);
    $rows = db_rows('SELECT id, name FROM org_units WHERE company_id = ? AND unit_type IN (' . db_in(count($types)) . ')' . ($activeOnly ? ' AND is_active = 1' : '') . ' ORDER BY name',
                    array_merge([$companyId], $types));
    return array_column($rows, 'name', 'id');
}
