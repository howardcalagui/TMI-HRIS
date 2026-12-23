<?php
/**
 * Employee self-service: announcements, HR tickets, schedule-change and time-correction requests.
 * Tables from your schema: announcements, announcement_reads, hr_tickets, schedule_change_requests, time_corrections.
 * Additions (database/11_self_service.sql, also applied here once): see ess_schema().
 * Security: bound parameters everywhere (db_rows / db_exec), CSRF on every form, ownership / permission checks on every
 * record, uploads checked by content and served only through the module page, signatures validated as real PNG images.
 */

require_once __DIR__ . '/hrx_lib.php';

const TICKET_TYPES = [
    'coe' => 'Certificate of Employment', 'certificate_of_compensation' => 'Certificate of Compensation', 'employment_verification' => 'Employment verification',
    'timekeeping_correction' => 'Timekeeping correction', 'salary_advance' => 'Salary advance', 'loan_request' => 'Loan request',
    'personal_data_update' => 'Personal data update', 'document_submission' => 'Document submission', 'other' => 'Other HR concern',
];
/** Requests that have their own form elsewhere — the ticket form sends the employee there instead of duplicating them. */
const TICKET_ELSEWHERE = ['leave' => ['Leave request', 'leave.php?action=apply'], 'overtime' => ['Overtime request', 'overtime.php?action=file']];
const TICKET_STATUS = [
    'submitted' => ['Submitted', 'muted'], 'received' => ['Received', 'processing'], 'under_review' => ['Under review', 'processing'],
    'for_approval' => ['For approval', 'consent'], 'approved' => ['Approved', 'ready'], 'rejected' => ['Rejected', 'deleted'], 'completed' => ['Completed', 'enrolled'],
];
/** Allowed next statuses (HR). */
const TICKET_FLOW = [
    'submitted' => ['received', 'under_review', 'rejected'], 'received' => ['under_review', 'for_approval', 'rejected', 'completed'],
    'under_review' => ['for_approval', 'approved', 'rejected', 'completed'], 'for_approval' => ['approved', 'rejected'],
    'approved' => ['completed'], 'rejected' => ['under_review'], 'completed' => [],
];
const REQ_STATUS = ['pending' => ['For approval', 'processing'], 'approved' => ['Approved', 'enrolled'], 'rejected' => ['Rejected', 'deleted'], 'cancelled' => ['Cancelled', 'muted']];
const CORRECTION_TYPES = ['missing_in' => 'Missing time-in', 'missing_out' => 'Missing time-out', 'wrong_time' => 'Wrong time recorded', 'manual_log' => 'No punch (manual log)'];

function ess_schema(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    $db = db();
    $add = function (string $t, array $want) use ($db) {
        $have = array_column($db->query("SHOW COLUMNS FROM `$t`")->fetch_all(MYSQLI_ASSOC), 'Field');
        $sql = [];
        foreach ($want as $c => $d) if (!in_array($c, $have, true)) $sql[] = "ADD COLUMN `$c` $d";
        if ($sql) $db->query("ALTER TABLE `$t` " . implode(', ', $sql));
    };
    try {
        $add('announcements', ['expires_at' => 'DATETIME NULL', 'attachment_name' => 'VARCHAR(200) NULL', 'is_archived' => 'BOOLEAN NOT NULL DEFAULT FALSE', 'priority' => "VARCHAR(10) NOT NULL DEFAULT 'normal'"]);
        $add('announcement_reads', ['signed_name' => 'VARCHAR(200) NULL', 'ack_ip' => 'VARCHAR(45) NULL']);
        $add('hr_tickets', ['purpose' => 'VARCHAR(300) NULL', 'output_name' => 'VARCHAR(200) NULL', 'attachment_name' => 'VARCHAR(200) NULL', 'created_by' => 'BIGINT UNSIGNED NULL']);
        $add('time_corrections', ['punch_step' => 'SMALLINT NULL', 'decided_remarks' => 'TEXT NULL']);
        $add('schedule_change_requests', ['decided_by' => 'BIGINT UNSIGNED NULL', 'decided_at' => 'DATETIME NULL', 'decided_remarks' => 'TEXT NULL']);
        $db->query("CREATE TABLE IF NOT EXISTS hr_ticket_events (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            ticket_id BIGINT UNSIGNED NOT NULL,
            status_from VARCHAR(40) NULL,
            status_to VARCHAR(40) NULL,
            note TEXT NULL,
            internal BOOLEAN NOT NULL DEFAULT FALSE,
            created_by BIGINT UNSIGNED NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_hr_ticket_events_ticket (ticket_id),
            CONSTRAINT fk_hr_ticket_events_ticket FOREIGN KEY (ticket_id) REFERENCES hr_tickets(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('ess_schema: ' . $e->getMessage());
    }
}

/** Does an announcement's target include this employee? target JSON: {"all":true} or {"org_unit_ids":[],"branch_ids":[],"employee_ids":[]}. */
function ann_targets(array $ann, array $emp): bool
{
    if ((int) $ann['company_id'] !== (int) $emp['company_id']) return false;
    $t = json_decode((string) $ann['target'], true) ?: ['all' => true];
    if (!empty($t['all'])) return true;
    $in = fn (string $k, $v) => $v !== null && in_array((int) $v, array_map('intval', $t[$k] ?? []), true);
    return $in('employee_ids', $emp['id']) || $in('org_unit_ids', $emp['org_unit_id']) || $in('branch_ids', $emp['branch_id']);
}

/** Published, not archived, not expired announcements for an employee, newest first, with their read / ack row. */
function ann_for_employee(array $emp, int $limit = 50): array
{
    $rows = db_rows('SELECT a.*, r.read_at, r.acknowledged_at FROM announcements a
                     LEFT JOIN announcement_reads r ON r.announcement_id = a.id AND r.employee_id = ?
                     WHERE a.company_id = ? AND a.is_archived = 0 AND a.publish_at <= NOW() AND (a.expires_at IS NULL OR a.expires_at > NOW())
                     ORDER BY a.priority = \'high\' DESC, a.publish_at DESC LIMIT 300', [(int) $emp['id'], (int) $emp['company_id']]);
    return array_slice(array_values(array_filter($rows, fn ($a) => ann_targets($a, $emp))), 0, $limit);
}

/** Employees an announcement is for (active employees of its company). */
function ann_audience(array $ann): array
{
    $emps = db_rows("SELECT id, company_id, org_unit_id, branch_id, employee_no, first_name, last_name FROM employees
                     WHERE company_id = ? AND deleted_at IS NULL AND employment_status IN ('active','on_leave') ORDER BY last_name, first_name", [(int) $ann['company_id']]);
    return array_values(array_filter($emps, fn ($e) => ann_targets($ann, $e)));
}

/**
 * Saves a drawn signature (data:image/png;base64,…) under storage/$dir. Returns the relative path, or null when blank.
 * Rejects anything that is not a real PNG of a sensible size.
 */
function ess_save_signature(string $dataUrl, string $dir, string $name): ?string
{
    if ($dataUrl === '') return null;
    if (!preg_match('#^data:image/png;base64,([A-Za-z0-9+/=]+)$#', $dataUrl, $m)) throw new InvalidArgumentException('The signature could not be read.');
    $bin = base64_decode($m[1], true);
    if ($bin === false || strlen($bin) > 300 * 1024 || strlen($bin) < 100) throw new InvalidArgumentException('The signature could not be read.');
    $info = @getimagesizefromstring($bin);
    if (!$info || $info[2] !== IMAGETYPE_PNG || $info[0] > 2000 || $info[1] > 1000) throw new InvalidArgumentException('The signature could not be read.');
    $abs = rtrim(STORAGE_PATH, '/\\') . '/' . $dir;
    if (!is_dir($abs) && !mkdir($abs, 0750, true)) throw new RuntimeException('Cannot save the signature.');
    $rel = $dir . '/' . preg_replace('/[^A-Za-z0-9_-]/', '', $name) . '_' . bin2hex(random_bytes(4)) . '.png';
    if (file_put_contents(rtrim(STORAGE_PATH, '/\\') . '/' . $rel, $bin, LOCK_EX) === false) throw new RuntimeException('Cannot save the signature.');
    return $rel;
}

/** Next ticket number: TKT-2026-00001 */
function ticket_next_no(): string
{
    $y = date('Y');
    $n = (int) db_value('SELECT COUNT(*) FROM hr_tickets WHERE ticket_no LIKE ?', ["TKT-$y-%"]) + 1;
    do { $no = sprintf('TKT-%s-%05d', $y, $n++); } while (db_value('SELECT 1 FROM hr_tickets WHERE ticket_no = ?', [$no]));
    return $no;
}

/** Users who handle HR tickets for a company (tickets.manage). */
function ticket_handlers(int $companyId): array
{
    return array_map(fn ($r) => (int) $r['id'], db_rows("SELECT DISTINCT u.id FROM users u JOIN user_roles ur ON ur.user_id = u.id
        JOIN role_permissions rp ON rp.role_id = ur.role_id JOIN permissions p ON p.id = rp.permission_id
        LEFT JOIN employees e ON e.id = u.employee_id
        WHERE u.is_active = 1 AND p.name = 'tickets.manage' AND (u.employee_id IS NULL OR e.company_id = ?)", [$companyId]));
}

/** May the user decide this employee's schedule-change / time-correction request? HR, or the employee's supervisor. Never their own. */
function req_can_decide(int $employeeId, array $user): bool
{
    if ((int) ($user['employee_id'] ?? 0) === $employeeId) return false;
    if (user_can('attendance.manage')) return true;
    return user_can('team.view') && in_array($employeeId, array_map('intval', team_employee_ids($user)), true);
}

/** Access policy: may employees see their own salary history? config.php: define('ESS_SHOW_SALARY_HISTORY', false) to hide it. */
function ess_salary_history_allowed(): bool
{
    return !defined('ESS_SHOW_SALARY_HISTORY') || (bool) ESS_SHOW_SALARY_HISTORY;
}
