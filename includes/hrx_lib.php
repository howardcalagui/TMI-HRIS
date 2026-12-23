<?php
/**
 * Shared code for Benefits, Loans / advances, Performance, Training needs, Employee relations and Company property.
 * Tables from your schema: benefit_plans, employee_benefits, loans, loan_payments, kpis, trainings, employee_trainings,
 * training_needs, disciplinary_cases, disciplinary_case_events, company_assets, asset_assignments.
 * Additions (database/10_hr_programs.sql, also applied here once): see hrx_schema().
 *
 * Security: every query uses bound parameters (db_rows / db_exec); every page checks permission + company scope;
 * files are stored under storage/ (blocked from the web) and served only through the module page after the same check;
 * employee-relations texts are encrypted at rest (includes/crypto.php) and every view is written to audit_logs.
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/crypto.php';
require_once __DIR__ . '/notify.php';

const BENEFIT_TYPES = [
    'sss' => 'SSS', 'philhealth' => 'PhilHealth', 'pagibig' => 'Pag-IBIG', 'health_insurance' => 'Health insurance', 'hmo' => 'HMO',
    'life_insurance' => 'Life insurance', 'allowance' => 'Company allowance', 'meal' => 'Meal benefit', 'transportation' => 'Transportation',
    'other' => 'Other company benefit',
];
const BENEFIT_STATUS = ['pending' => ['Pending', 'processing'], 'active' => ['Active', 'enrolled'], 'expired' => ['Expired', 'deleted'], 'cancelled' => ['Cancelled', 'muted']];
const LOAN_TYPES = ['salary_advance' => 'Salary advance', 'cash_advance' => 'Cash advance', 'company_loan' => 'Company loan', 'sss_loan' => 'SSS loan',
                    'pagibig_loan' => 'Pag-IBIG loan', 'rice' => 'Rice (deducted from pay)', 'other' => 'Other authorized loan'];
const LOAN_STATUS = ['pending' => ['For approval', 'processing'], 'active' => ['Active', 'ready'], 'paid' => ['Fully paid', 'enrolled'],
                     'cancelled' => ['Cancelled', 'muted'], 'written_off' => ['Written off', 'deleted']];
const PERF_PHASES = [
    'goal_setting' => 'Goal setting', 'q1' => 'Q1 quarterly review', 'mid_year' => 'Mid-year review', 'q3' => 'Q3 quarterly review', 'year_end' => 'Year-end review',
];
const PERF_RATINGS = [5 => 'Outstanding', 4 => 'Very satisfactory', 3 => 'Satisfactory', 2 => 'Needs improvement', 1 => 'Poor'];
const ER_STATUS = [
    'reported' => ['Reported', 'muted'], 'under_investigation' => ['Under investigation', 'processing'], 'nte_issued' => ['NTE issued', 'consent'],
    'response_received' => ['Response received', 'ready'], 'for_decision' => ['For decision', 'processing'], 'resolved' => ['Resolved', 'enrolled'], 'closed' => ['Closed', 'muted'],
];
const ER_EVENTS = [
    'incident_report' => 'Incident report', 'nte' => 'Notice to Explain (NTE)', 'employee_response' => 'Employee response',
    'investigation_note' => 'Investigation note', 'hearing' => 'Administrative hearing / conference', 'decision' => 'Decision', 'notice_of_decision' => 'Notice of decision',
];
/** An event moves the case to this status. */
const ER_EVENT_STATUS = ['incident_report' => 'reported', 'investigation_note' => 'under_investigation', 'hearing' => 'under_investigation', 'nte' => 'nte_issued',
                         'employee_response' => 'response_received', 'decision' => 'resolved', 'notice_of_decision' => 'resolved'];
const ER_ACTIONS = ['none' => 'No action', 'verbal_warning' => 'Verbal warning', 'written_warning' => 'Written warning', 'suspension' => 'Suspension',
                    'termination' => 'Termination', 'other' => 'Other'];
const ASSET_TYPES = ['laptop' => 'Laptop', 'phone' => 'Phone', 'uniform' => 'Uniform', 'keys' => 'Keys', 'tools' => 'Tools', 'equipment' => 'Equipment',
                     'id' => 'Company ID', 'other' => 'Other company property'];
const ASSET_CONDITIONS = ['new' => 'New', 'good' => 'Good', 'fair' => 'Fair', 'damaged' => 'Damaged', 'lost' => 'Lost'];
const NEED_PRIORITY = ['high' => ['High', 'deleted'], 'medium' => ['Medium', 'consent'], 'low' => ['Low', 'muted']];
const NEED_STATUS = ['open' => ['Open', 'consent'], 'scheduled' => ['Scheduled', 'processing'], 'completed' => ['Completed', 'enrolled'], 'cancelled' => ['Cancelled', 'muted']];
const HRX_FILE_MAX = 5 * 1024 * 1024;

/** Columns and tables the modules need beyond your schema. Safe to call on every request (runs once). */
function hrx_schema(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    $db = db();
    $cols = fn (string $t) => array_column($db->query("SHOW COLUMNS FROM `$t`")->fetch_all(MYSQLI_ASSOC), 'Field');
    $add = function (string $t, array $want) use ($db, $cols) {
        $have = $cols($t);
        $sql = [];
        foreach ($want as $c => $d) if (!in_array($c, $have, true)) $sql[] = "ADD COLUMN `$c` $d";
        if ($sql) $db->query("ALTER TABLE `$t` " . implode(', ', $sql));
    };
    try {
        // benefit_plans: statutory and allowance types (the schema's fixed list is replaced by BENEFIT_TYPES, checked in PHP)
        foreach (db_rows("SELECT CONSTRAINT_NAME FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()
                          AND TABLE_NAME = 'benefit_plans' AND CHECK_CLAUSE LIKE '%life_insurance%'") as $c) {
            $n = str_replace('`', '', (string) $c['CONSTRAINT_NAME']);
            if ($n === 'benefit_type') $db->query('ALTER TABLE benefit_plans MODIFY benefit_type VARCHAR(40) NOT NULL');
            else $db->query("ALTER TABLE benefit_plans DROP CONSTRAINT `$n`");
        }
        $add('benefit_plans', ['description' => 'TEXT NULL', 'default_employee_share' => 'NUMERIC(14,2) NULL', 'default_company_share' => 'NUMERIC(14,2) NULL',
                               'is_active' => 'BOOLEAN NOT NULL DEFAULT TRUE']);
        $add('employee_benefits', ['membership_no' => 'VARCHAR(255) NULL', 'contribution' => 'NUMERIC(14,2) NULL', 'remarks' => 'TEXT NULL',
                                   'updated_at' => 'DATETIME NULL ON UPDATE CURRENT_TIMESTAMP', 'created_by' => 'BIGINT UNSIGNED NULL']);
        $add('loans', ['remarks' => 'TEXT NULL', 'created_by' => 'BIGINT UNSIGNED NULL', 'approved_by' => 'BIGINT UNSIGNED NULL', 'approved_at' => 'DATETIME NULL']);
        $add('loan_payments', ['remarks' => 'VARCHAR(300) NULL', 'created_by' => 'BIGINT UNSIGNED NULL']);
        $add('kpis', ['direction' => "VARCHAR(10) NOT NULL DEFAULT 'higher'", 'created_by' => 'BIGINT UNSIGNED NULL']);
        $add('training_needs', ['remarks' => 'TEXT NULL', 'employee_training_id' => 'BIGINT UNSIGNED NULL', 'created_by' => 'BIGINT UNSIGNED NULL',
                                'updated_at' => 'DATETIME NULL ON UPDATE CURRENT_TIMESTAMP']);
        $add('disciplinary_cases', ['decision_date' => 'DATE NULL', 'closed_at' => 'DATETIME NULL', 'created_by' => 'BIGINT UNSIGNED NULL']);
        $add('company_assets', ['asset_tag' => 'VARCHAR(50) NULL', 'condition_now' => "VARCHAR(20) NOT NULL DEFAULT 'good'", 'cost' => 'NUMERIC(14,2) NULL',
                                'remarks' => 'TEXT NULL', 'is_active' => 'BOOLEAN NOT NULL DEFAULT TRUE']);
        $add('asset_assignments', ['issued_by' => 'BIGINT UNSIGNED NULL', 'remarks' => 'TEXT NULL', 'acknowledged_at' => 'DATETIME NULL']);
        $db->query("CREATE TABLE IF NOT EXISTS performance_reviews (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            company_id BIGINT UNSIGNED NOT NULL,
            employee_id BIGINT UNSIGNED NOT NULL,
            cycle VARCHAR(20) NOT NULL,
            phase VARCHAR(20) NOT NULL,
            reviewer_id BIGINT UNSIGNED NULL,
            review_date DATE NULL,
            kpi_score NUMERIC(6,2) NULL,
            rating SMALLINT NULL,
            kpi_snapshot JSON NULL,
            strengths TEXT NULL,
            improvements TEXT NULL,
            comments TEXT NULL,
            employee_comments TEXT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'draft',
            submitted_at DATETIME NULL,
            acknowledged_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE (employee_id, cycle, phase),
            CONSTRAINT fk_perf_reviews_company FOREIGN KEY (company_id) REFERENCES companies(id),
            CONSTRAINT fk_perf_reviews_employee FOREIGN KEY (employee_id) REFERENCES employees(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        // Statutory plans exist for every company
        foreach (db_rows('SELECT id FROM companies') as $c) {
            foreach (['sss' => 'SSS', 'philhealth' => 'PhilHealth', 'pagibig' => 'Pag-IBIG (HDMF)'] as $type => $name) {
                if (!db_value('SELECT 1 FROM benefit_plans WHERE company_id = ? AND benefit_type = ?', [(int) $c['id'], $type])) {
                    db_exec('INSERT INTO benefit_plans (company_id, name, benefit_type, provider, eligibility_months) VALUES (?, ?, ?, ?, 0)',
                            [(int) $c['id'], $name, $type, ['sss' => 'Social Security System', 'philhealth' => 'PhilHealth', 'pagibig' => 'Home Development Mutual Fund'][$type]]);
                }
            }
        }
    } catch (Throwable $e) {
        error_log('hrx_schema: ' . $e->getMessage());
    }
}

function hrx_chip(array $map, string $key): string
{
    [$l, $c] = $map[$key] ?? [ucwords(str_replace('_', ' ', $key)), 'muted'];
    return '<span class="chip chip--' . $c . '">' . e($l) . '</span>';
}

function hrx_peso($v): string
{
    return $v === null || $v === '' ? '—' : '₱' . number_format((float) $v, 2);
}

/** Money from a form: [value|null, error|null]. Blank = null. */
function hrx_money($raw, bool $required = false): array
{
    $v = trim(str_replace([',', '₱', 'PHP', ' '], '', (string) $raw));
    if ($v === '') return [null, $required ? 'Enter an amount.' : null];
    if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/', $v)) return [null, 'Enter an amount like 15000 or 15000.50.'];
    return [round((float) $v, 2), null];
}

/** Active employees in the user's companies (optionally only these ids), for selects and lists. */
function hrx_employees(?array $onlyIds = null): array
{
    if ($onlyIds !== null && !$onlyIds) return [];
    $where = 'e.deleted_at IS NULL AND e.employment_status IN (\'active\',\'on_leave\') AND ' . company_filter('e.company_id');
    $p = [];
    if ($onlyIds !== null) { $where .= ' AND e.id IN (' . db_in(count($onlyIds)) . ')'; $p = array_values(array_map('intval', $onlyIds)); }
    return db_rows("SELECT e.id, e.company_id, e.employee_no, e.first_name, e.last_name, e.date_hired, e.org_unit_id, e.position_id, e.supervisor_id,
                           ou.name AS dept, p.title AS position
                    FROM employees e LEFT JOIN org_units ou ON ou.id = e.org_unit_id LEFT JOIN positions p ON p.id = e.position_id
                    WHERE $where ORDER BY e.last_name, e.first_name", $p);
}

/** One employee (any status) in the user's companies, with department and position, or null. */
function hrx_employee(int $id): ?array
{
    return db_row('SELECT e.*, ou.name AS dept, p.title AS position FROM employees e LEFT JOIN org_units ou ON ou.id = e.org_unit_id
                   LEFT JOIN positions p ON p.id = e.position_id WHERE e.id = ? AND e.deleted_at IS NULL AND ' . company_filter('e.company_id'), [$id]);
}

function hrx_emp_options(array $emps): array
{
    $o = [];
    foreach ($emps as $e) $o[(int) $e['id']] = $e['last_name'] . ', ' . $e['first_name'] . ' (' . $e['employee_no'] . ')';
    return $o;
}

/**
 * Saves the uploaded files of a multiple file input ($field[]) under storage/$dir. Returns [[rel path, original name, mime, size], …]
 * or throws with a readable message. PDF / JPG / PNG only (checked by content), at most $max files.
 */
function hrx_save_files(string $field, string $dir, array &$moved, int $max = 5): array
{
    require_once __DIR__ . '/uploads.php';
    $n = is_array($_FILES[$field]['name'] ?? null) ? count($_FILES[$field]['name']) : 0;
    if ($n > $max) throw new InvalidArgumentException("Attach at most $max files.");
    $out = [];
    for ($i = 0; $i < $n; $i++) {
        [$tmp, $ext, $size, $err] = check_upload($field, ['pdf', 'jpg', 'png'], (string) $i, HRX_FILE_MAX);
        if ($err) throw new InvalidArgumentException(($_FILES[$field]['name'][$i] ?? 'File') . ': ' . $err);
        if (!$tmp) continue;
        $rel = save_upload($tmp, $ext, $dir, 'file' . ($i + 1), $moved);
        $out[] = [$rel, limit_text((string) $_FILES[$field]['name'][$i], 150), $ext === 'pdf' ? 'application/pdf' : ($ext === 'png' ? 'image/png' : 'image/jpeg'), $size];
    }
    return $out;
}

/** Sends a stored file (path relative to storage/) after the caller checked access. */
function hrx_send_file(string $rel, string $downloadName): never
{
    $base = realpath(STORAGE_PATH);
    $file = realpath(rtrim(STORAGE_PATH, '/\\') . '/' . $rel);
    if (!$base || !$file || !str_starts_with($file, $base . DIRECTORY_SEPARATOR) || !is_file($file)) not_found('file');
    $info = @getimagesize($file);
    $mime = $info ? $info['mime'] : (str_ends_with(strtolower($file), '.pdf') ? 'application/pdf' : 'application/octet-stream');
    header('Content-Type: ' . $mime);
    header('Content-Disposition: inline; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $downloadName) . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    readfile($file);
    exit;
}

/** Signed-in user's employee id (0 when the account has none). */
function my_employee_id(): int
{
    return (int) (current_user()['employee_id'] ?? 0);
}
