<?php
/**
 * Separation / offboarding and Final pay / clearance.
 * Tables from your schema: separations, clearance_items, final_pay. Additions: offboarding_schema() (database/12_offboarding.sql):
 * separation_checklist (exit checklist) and a few columns.
 * Security: bound parameters everywhere, CSRF on every form, permission + company + ownership checks, files under storage/.
 */

require_once __DIR__ . '/hrx_lib.php';

const SEP_TYPES = ['resignation' => 'Resignation', 'retirement' => 'Retirement', 'end_of_contract' => 'End of contract', 'non_regularization' => 'Non-regularization',
                   'termination' => 'Termination', 'death' => 'Death', 'other' => 'Other applicable category'];
const SEP_STATUS = ['filed' => ['Filed · for approval', 'processing'], 'accepted' => ['Accepted', 'ready'], 'clearance' => ['Clearance', 'consent'],
                    'final_pay' => ['Final pay', 'consent'], 'completed' => ['Completed', 'enrolled'], 'cancelled' => ['Cancelled', 'muted']];
const EXIT_CHECKLIST = [
    'resignation_letter' => 'Resignation letter / notice', 'clearance' => 'Clearance (all departments)', 'property_return' => 'Company property returned',
    'id_return' => 'Company ID returned', 'keys_return' => 'Keys returned', 'account_deactivation' => 'System account deactivated',
    'final_payroll' => 'Final payroll processed', 'final_pay_documents' => 'Final pay documents signed (quitclaim / release)',
    'coe' => 'Certificate of Employment issued', 'exit_interview' => 'Exit interview done',
];
const CLEAR_DEPTS = ['hr' => 'HR', 'finance' => 'Finance', 'accounting' => 'Accounting', 'it' => 'IT', 'operations' => 'Operations',
                     'property_custodian' => 'Property custodian', 'department_head' => 'Department head'];
const CLEAR_STATUS = ['pending' => ['Pending', 'processing'], 'cleared' => ['Cleared', 'enrolled'], 'with_accountability' => ['With accountability', 'deleted'], 'waived' => ['Waived', 'muted']];
const FP_STATUS = ['draft' => ['Draft', 'muted'], 'for_approval' => ['For approval', 'processing'], 'approved' => ['Approved', 'ready'], 'released' => ['Released', 'enrolled']];
const EXIT_QUESTIONS = [
    'reason' => 'Main reason for leaving', 'liked' => 'What did you like most about working here?', 'improve' => 'What should the company improve?',
    'supervisor' => 'How was your relationship with your supervisor?', 'recommend' => 'Would you recommend the company to others? Why?', 'return' => 'Would you consider coming back?',
];

function offboarding_schema(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    hrx_schema();
    $db = db();
    try {
        $cols = fn (string $t) => array_column($db->query("SHOW COLUMNS FROM `$t`")->fetch_all(MYSQLI_ASSOC), 'Field');
        $add = function (string $t, array $want) use ($db, $cols) {
            $have = $cols($t); $sql = [];
            foreach ($want as $c => $d) if (!in_array($c, $have, true)) $sql[] = "ADD COLUMN `$c` $d";
            if ($sql) $db->query("ALTER TABLE `$t` " . implode(', ', $sql));
        };
        $add('separations', ['filed_by' => 'BIGINT UNSIGNED NULL', 'accepted_at' => 'DATETIME NULL', 'completed_at' => 'DATETIME NULL', 'remarks' => 'TEXT NULL']);
        $add('clearance_items', ['source' => 'VARCHAR(40) NULL', 'source_id' => 'BIGINT UNSIGNED NULL']);
        $add('final_pay', ['prepared_by' => 'BIGINT UNSIGNED NULL', 'approved_by' => 'BIGINT UNSIGNED NULL', 'approved_at' => 'DATETIME NULL', 'released_by' => 'BIGINT UNSIGNED NULL', 'remarks' => 'TEXT NULL']);
        $db->query("CREATE TABLE IF NOT EXISTS separation_checklist (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, separation_id BIGINT UNSIGNED NOT NULL, item_key VARCHAR(40) NOT NULL,
            done_at DATETIME NULL, done_by BIGINT UNSIGNED NULL, remarks VARCHAR(500) NULL,
            UNIQUE (separation_id, item_key),
            CONSTRAINT fk_sep_checklist_sep FOREIGN KEY (separation_id) REFERENCES separations(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('offboarding_schema: ' . $e->getMessage());
    }
}

function next_number(string $table, string $column, string $prefix): string
{
    $y = date('Y');
    $n = (int) db_value("SELECT COUNT(*) FROM `$table` WHERE `$column` LIKE ?", ["$prefix-$y-%"]) + 1;
    do { $no = sprintf('%s-%s-%04d', $prefix, $y, $n++); } while (db_value("SELECT 1 FROM `$table` WHERE `$column` = ?", [$no]));
    return $no;
}

/** Users who hold a permission (active), optionally in a company. */
function users_with_permission(string $perm, ?int $companyId = null): array
{
    $rows = db_rows('SELECT DISTINCT u.id FROM users u JOIN user_roles ur ON ur.user_id = u.id JOIN roles r ON r.id = ur.role_id
                     LEFT JOIN role_permissions rp ON rp.role_id = r.id LEFT JOIN permissions p ON p.id = rp.permission_id
                     WHERE u.is_active = 1 AND (p.name = ? OR r.name = \'super_admin\')' . ($companyId ? ' AND (ur.company_id = ? OR ur.company_id IS NULL)' : ''),
                    $companyId ? [$perm, $companyId] : [$perm]);
    return array_map(fn ($r) => (int) $r['id'], $rows);
}

/** One separation (company scope checked), with employee, position, department and department head. */
function sep_find(int $id): ?array
{
    return db_row('SELECT s.*, e.employee_no, e.first_name, e.last_name, e.middle_name, e.date_hired, e.org_unit_id, e.position_id, e.employment_status, e.company_id AS emp_company,
                          p.title AS position, ou.name AS dept, ou.head_employee_id, c.name AS company_name, uf.name AS filed_by_name
                   FROM separations s JOIN employees e ON e.id = s.employee_id LEFT JOIN positions p ON p.id = e.position_id
                   LEFT JOIN org_units ou ON ou.id = e.org_unit_id JOIN companies c ON c.id = s.company_id LEFT JOIN users uf ON uf.id = s.filed_by
                   WHERE s.id = ? AND ' . company_filter('s.company_id'), [$id]);
}

/** Exit checklist rows keyed by item_key (created on first use). */
function sep_checklist(int $sepId): array
{
    foreach (array_keys(EXIT_CHECKLIST) as $k) db_exec('INSERT IGNORE INTO separation_checklist (separation_id, item_key) VALUES (?, ?)', [$sepId, $k]);
    $out = [];
    foreach (db_rows('SELECT c.*, u.name AS done_by_name FROM separation_checklist c LEFT JOIN users u ON u.id = c.done_by WHERE c.separation_id = ?', [$sepId]) as $r) $out[$r['item_key']] = $r;
    return $out;
}

function sep_check(int $sepId, string $key, ?int $userId, ?string $remarks = null, bool $done = true): void
{
    sep_checklist($sepId);
    db_exec('UPDATE separation_checklist SET done_at = ' . ($done ? 'COALESCE(done_at, NOW())' : 'NULL') . ', done_by = ' . ($done ? 'COALESCE(done_by, ?)' : 'NULL') . ', remarks = COALESCE(?, remarks) WHERE separation_id = ? AND item_key = ?',
            $done ? [$userId, $remarks, $sepId, $key] : [$remarks, $sepId, $key]);
}

/** Creates the clearance items from the employee's data (once). */
function sep_generate_clearance(array $sep): int
{
    $sid = (int) $sep['id'];
    if (db_value('SELECT 1 FROM clearance_items WHERE separation_id = ? LIMIT 1', [$sid])) return 0;
    $items = [
        ['hr', 'Documents and 201-file requirements turned over', null, null, null],
        ['hr', 'Exit interview', null, null, null],
        ['accounting', 'Final pay computation reviewed', null, null, null],
        ['it', 'System accounts, e-mail and access deactivated', null, null, null],
        ['it', 'Company data on devices turned over', null, null, null],
        ['operations', 'Work turnover and pending tasks endorsed', null, null, null],
        ['department_head', 'Department clearance', null, null, null],
    ];
    foreach (db_rows("SELECT * FROM loans WHERE employee_id = ? AND status IN ('active','pending') AND balance > 0", [(int) $sep['employee_id']]) as $l) {
        $label = (LOAN_TYPES[$l['loan_type']] ?? 'Loan') . ($l['reference_no'] ? ' ' . $l['reference_no'] : ' #' . $l['id']) . ' — balance';
        $items[] = ['finance', $label, (float) $l['balance'], 'loan', (int) $l['id']];
    }
    $hasId = false;
    foreach (db_rows('SELECT x.id, a.asset_type, a.name, a.serial_number FROM asset_assignments x JOIN company_assets a ON a.id = x.asset_id WHERE x.employee_id = ? AND x.return_date IS NULL', [(int) $sep['employee_id']]) as $x) {
        $hasId = $hasId || $x['asset_type'] === 'id';
        $items[] = ['property_custodian', (ASSET_TYPES[$x['asset_type']] ?? 'Item') . ': ' . $x['name'] . ($x['serial_number'] ? ' (S/N ' . $x['serial_number'] . ')' : ''), null, 'asset', (int) $x['id']];
    }
    if (!$hasId) $items[] = ['property_custodian', 'Company ID surrendered', null, null, null];
    $items[] = ['property_custodian', 'Keys, uniforms and other company property', null, null, null];
    foreach ($items as [$dept, $item, $amt, $src, $srcId]) {
        db_exec('INSERT INTO clearance_items (separation_id, department, item, amount_due, source, source_id) VALUES (?, ?, ?, ?, ?, ?)', [$sid, $dept, $item, $amt ?? 0, $src, $srcId]);
    }
    return count($items);
}

/** Keeps linked items in step with the source records: returned property / paid loans clear themselves. */
function sep_sync_clearance(int $sepId): void
{
    db_exec("UPDATE clearance_items c JOIN asset_assignments x ON c.source = 'asset' AND x.id = c.source_id
             SET c.status = IF(x.condition_returned IN ('damaged','lost'), 'with_accountability', 'cleared'), c.cleared_at = NOW(), c.cleared_by = x.received_by,
                 c.remarks = CONCAT('Returned ', DATE_FORMAT(x.return_date, '%b %e, %Y'), ' — ', x.condition_returned)
             WHERE c.separation_id = ? AND c.status = 'pending' AND x.return_date IS NOT NULL", [$sepId]);
    db_exec("UPDATE clearance_items c JOIN loans l ON c.source = 'loan' AND l.id = c.source_id
             SET c.amount_due = l.balance, c.status = IF(l.balance <= 0, 'cleared', c.status), c.cleared_at = IF(l.balance <= 0, NOW(), c.cleared_at)
             WHERE c.separation_id = ? AND c.status IN ('pending','with_accountability')", [$sepId]);
}

/** May this user sign this department's clearance for this separation? */
function sep_can_clear(string $dept, array $sep, array $user): bool
{
    if (user_can('separation.manage') || is_super_admin()) return true;
    if (!user_can('clearance.sign')) return false;
    $roles = $user['roles'] ?? [];
    $isHead = $sep['head_employee_id'] && (int) $sep['head_employee_id'] === (int) ($user['employee_id'] ?? 0);
    return match ($dept) {
        'finance', 'accounting' => in_array('finance', $roles, true),
        'it' => in_array('it_admin', $roles, true),
        'property_custodian' => user_can('assets.manage') || in_array('it_admin', $roles, true),
        'department_head' => $isHead,
        'operations' => $isHead || in_array('management', $roles, true),
        'hr' => false,
        default => false,
    };
}

/** Departments the user signs for (any separation), for the "My clearances" list. */
function sep_my_depts(array $user): array
{
    $roles = $user['roles'] ?? [];
    if (user_can('separation.manage')) return array_keys(CLEAR_DEPTS);
    $d = [];
    if (in_array('finance', $roles, true)) array_push($d, 'finance', 'accounting');
    if (in_array('it_admin', $roles, true)) array_push($d, 'it', 'property_custodian');
    if (user_can('assets.manage')) $d[] = 'property_custodian';
    if (in_array('management', $roles, true)) $d[] = 'operations';
    return array_values(array_unique($d));
}

/** Moves the separation forward when its conditions are met. */
function sep_advance(array $sep, ?int $userId): void
{
    $sid = (int) $sep['id'];
    sep_sync_clearance($sid);
    $pending = (int) db_value("SELECT COUNT(*) FROM clearance_items WHERE separation_id = ? AND status = 'pending'", [$sid]);
    $total = (int) db_value('SELECT COUNT(*) FROM clearance_items WHERE separation_id = ?', [$sid]);
    if ($total && !$pending) sep_check($sid, 'clearance', $userId, 'All departments cleared.');
    if (!db_value("SELECT 1 FROM asset_assignments WHERE employee_id = ? AND return_date IS NULL", [(int) $sep['employee_id']])) sep_check($sid, 'property_return', $userId);
    if ($sep['status'] === 'clearance' && $total && !$pending) db_exec("UPDATE separations SET status = 'final_pay' WHERE id = ? AND status = 'clearance'", [$sid]);
}
