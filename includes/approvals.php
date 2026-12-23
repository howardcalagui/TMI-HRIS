<?php
/**
 * Approval engine on the schema's approval tables:
 *   approval_workflows (one per company + request type) -> approval_workflow_steps (ordered)
 *   approval_requests (one per leave / overtime request) -> approval_actions (one row per step reached)
 *   approval_step_rules (new) -> a step that applies only from N days ("final approval, if applicable")
 *
 * Default chains:
 *   overtime: Immediate supervisor -> Department head -> HR / Payroll (hr_officer)
 *   leave:    Immediate supervisor -> HR (hr_officer) -> Final approval (super_admin), only for long leave
 *
 * A supervisor or department-head step is skipped (and the reason recorded) when there is no such
 * person with an active login, when it would be the requester, or when that person already approved.
 * Role steps are never skipped for lack of people: administrators can always act on them.
 */

const WORKFLOW_DEFAULTS = [
    'overtime' => ['Overtime approval', [
        ['immediate_supervisor', null, false],
        ['department_head', null, false],
        ['role', 'hr_head', false],
    ]],
    'requisition' => ['Job requisition approval', [
        ['department_head', null, false],      // head of the requesting department
        ['role', 'hr_head', false],
        ['role', 'management', false],
        ['role', 'finance', false],            // budget approval
    ]],
    'job_offer' => ['Job offer approval', [
        ['role', 'hr_head', false],
        ['role', 'management', false],
    ]],
    'regularization' => ['Regularization (5th-month evaluation) approval', [
        ['department_head', null, false],      // Supervisor submits the evaluation → Department head → HR → Management
        ['role', 'hr_head', false],
        ['role', 'management', false],
    ]],
    'separation' => ['Separation / offboarding approval', [
        ['role', 'hr_head', false],            // HR (recorded automatically when HR files it)
        ['department_head', null, false],
        ['role', 'finance', false],
        ['role', 'it_admin', false],
        ['role', 'management', false],
    ]],
    'salary_adjustment' => ['Salary adjustment approval', [
        ['role', 'hr_head', false],            // HR (recorded automatically when HR files the request)
        ['department_head', null, false],      // head of the employee's department
        ['role', 'finance', false],
        ['role', 'management', false],
    ]],
    'leave' => ['Leave approval', [
        ['immediate_supervisor', null, false],
        ['role', 'hr_head', false],
        ['role', 'super_admin', true],      // final approval, only from leave_final_approval_min_days
    ]],
];

const APPROVABLE_TYPES = ['overtime' => 'overtime_requests', 'leave' => 'leave_applications', 'salary_adjustment' => 'salary_adjustments', 'separation' => 'separations', 'regularization' => 'evaluations', 'requisition' => 'job_requisitions', 'job_offer' => 'job_offers'];

function ensure_role(string $name): int
{
    $stmt = db()->prepare('INSERT IGNORE INTO roles (name) VALUES (?)');
    $stmt->bind_param('s', $name);
    $stmt->execute();
    $stmt->close();
    $stmt = db()->prepare('SELECT id FROM roles WHERE name = ?');
    $stmt->bind_param('s', $name);
    $stmt->execute();
    $id = (int) $stmt->get_result()->fetch_row()[0];
    $stmt->close();
    return $id;
}

/** Workflow for a company + type, created with the default steps the first time. */
function ensure_workflow(int $companyId, string $type): int
{
    $db = db();
    $stmt = $db->prepare('SELECT id FROM approval_workflows WHERE company_id = ? AND request_type = ?');
    $stmt->bind_param('is', $companyId, $type);
    $stmt->execute();
    $id = (int) ($stmt->get_result()->fetch_row()[0] ?? 0);
    $stmt->close();
    if ($id) return $id;

    [$name, $steps] = WORKFLOW_DEFAULTS[$type];
    $stmt = $db->prepare('INSERT INTO approval_workflows (company_id, request_type, name) VALUES (?, ?, ?)');
    $stmt->bind_param('iss', $companyId, $type, $name);
    $stmt->execute();
    $id = (int) $db->insert_id;
    $stmt->close();
    $policy = hr_policy($companyId);
    foreach ($steps as $i => [$approverType, $roleName, $isFinal]) {
        $order = $i + 1;
        $roleId = $roleName ? ensure_role($roleName) : null;
        $hours = (int) $policy['approval_overdue_hours'];
        $stmt = $db->prepare('INSERT INTO approval_workflow_steps (workflow_id, step_order, approver_type, role_id, escalate_after_hours)
                              VALUES (?, ?, ?, ?, ?)');
        $stmt->bind_param('iisii', $id, $order, $approverType, $roleId, $hours);
        $stmt->execute();
        $stepId = (int) $db->insert_id;
        $stmt->close();
        if ($isFinal) {
            $min = (float) $policy['leave_final_approval_min_days'];
            $stmt = $db->prepare('INSERT INTO approval_step_rules (step_id, min_days) VALUES (?, ?)');
            $stmt->bind_param('id', $stepId, $min);
            $stmt->execute();
            $stmt->close();
        }
    }
    return $id;
}

/**
 * Configurable approvers per company (Organization → Approvers): the HR approver, the payroll approver and the final
 * management approver. When one is set (and still active), the matching role step of every approval chain is assigned to
 * that person instead of to everyone who holds the role; the payroll approver also approves payroll runs.
 */
const APPROVER_KEYS = ['hr' => ['HR approver', 'hr_head'], 'payroll' => ['Payroll approver', 'finance'], 'management' => ['Final management approver', 'management']];

function company_approvers_schema(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    db()->query("CREATE TABLE IF NOT EXISTS company_approvers (
        company_id BIGINT UNSIGNED NOT NULL, approver_key VARCHAR(20) NOT NULL, user_id BIGINT UNSIGNED NOT NULL,
        updated_by BIGINT UNSIGNED NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (company_id, approver_key)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

/** The configured approver (active user id) of a company for an approver key, or null. */
function company_approver(int $companyId, string $key): ?int
{
    company_approvers_schema();
    $u = db_value('SELECT ca.user_id FROM company_approvers ca JOIN users u ON u.id = ca.user_id AND u.is_active = 1 WHERE ca.company_id = ? AND ca.approver_key = ?', [$companyId, $key]);
    return $u ? (int) $u : null;
}

/** The configured approver for a role step (hr_head / finance / management), or null. */
function company_approver_for_role(int $companyId, ?string $roleName): ?int
{
    foreach (APPROVER_KEYS as $key => [, $role]) if ($role === $roleName) return company_approver($companyId, $key);
    return null;
}

function workflow_steps(int $workflowId): array
{
    $stmt = db()->prepare('SELECT s.*, r.name AS role_name, ru.min_days FROM approval_workflow_steps s
                           LEFT JOIN roles r ON r.id = s.role_id
                           LEFT JOIN approval_step_rules ru ON ru.step_id = s.id
                           WHERE s.workflow_id = ? ORDER BY s.step_order');
    $stmt->bind_param('i', $workflowId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

function step_label(array $step): string
{
    $roles = ['hr_head' => 'HR Head / Payroll', 'hr_officer' => 'HR Head / Payroll', 'super_admin' => 'Final approval (management)',
              'finance' => 'Finance', 'management' => 'Management', 'it_admin' => 'IT / Admin'];
    return match ($step['approver_type']) {
        'immediate_supervisor' => 'Immediate supervisor',
        'department_head' => 'Department head',
        'role' => $roles[$step['role_name']] ?? ucwords(str_replace('_', ' ', (string) $step['role_name'])),
        default => 'Assigned approver',
    };
}

/** Active user account of an employee. */
function user_for_employee(?int $employeeId): ?int
{
    if (!$employeeId) return null;
    $stmt = db()->prepare('SELECT u.id FROM users u JOIN employees e ON e.id = u.employee_id
                           WHERE u.employee_id = ? AND u.is_active = 1 AND e.deleted_at IS NULL
                             AND e.employment_status NOT IN (\'inactive\',\'separated\') LIMIT 1');
    $stmt->bind_param('i', $employeeId);
    $stmt->execute();
    $id = $stmt->get_result()->fetch_row()[0] ?? null;
    $stmt->close();
    return $id !== null ? (int) $id : null;
}

/** Head of the employee's department (walks up to parent units if the department has none). */
function department_head_of(array $emp): ?int
{
    $unit = $emp['org_unit_id'] ? (int) $emp['org_unit_id'] : null;
    for ($guard = 0; $unit && $guard < 10; $guard++) {
        $stmt = db()->prepare('SELECT head_employee_id, parent_id FROM org_units WHERE id = ?');
        $stmt->bind_param('i', $unit);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) return null;
        if ($row['head_employee_id']) return (int) $row['head_employee_id'];
        $unit = $row['parent_id'] ? (int) $row['parent_id'] : null;
    }
    return null;
}

/** The leave / overtime record behind an approval, with its employee. */
function approval_subject(string $approvableType, int $id): ?array
{
    if ($approvableType === 'overtime_requests') {
        $stmt = db()->prepare('SELECT o.*, 0 AS days FROM overtime_requests o WHERE o.id = ?');
    } elseif ($approvableType === 'leave_applications') {
        $stmt = db()->prepare('SELECT l.*, l.days_requested AS days FROM leave_applications l WHERE l.id = ?');
    } elseif ($approvableType === 'job_requisitions') {
        $stmt = db()->prepare('SELECT r.*, 0 AS days, r.department_id AS subject_unit FROM job_requisitions r WHERE r.id = ?');
    } elseif ($approvableType === 'job_offers') {
        $stmt = db()->prepare('SELECT o.*, 0 AS days, o.department_id AS subject_unit, ap.company_id FROM job_offers o JOIN applications a ON a.id = o.application_id JOIN applicants ap ON ap.id = a.applicant_id WHERE o.id = ?');
    } elseif ($approvableType === 'evaluations') {
        $stmt = db()->prepare('SELECT v.*, 0 AS days FROM evaluations v WHERE v.id = ?');
    } elseif ($approvableType === 'separations') {
        $stmt = db()->prepare('SELECT s.*, 0 AS days FROM separations s WHERE s.id = ?');
    } elseif ($approvableType === 'salary_adjustments') {
        $stmt = db()->prepare('SELECT s.*, 0 AS days FROM salary_adjustments s WHERE s.id = ?');
    } else {
        return null;
    }
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) return null;
    if (array_key_exists('subject_unit', $row)) {
        // Requisitions and job offers have no employee yet: the department stands in (its head approves; no supervisor step)
        $row['employee'] = ['id' => 0, 'company_id' => (int) $row['company_id'], 'org_unit_id' => $row['subject_unit'], 'supervisor_id' => null];
        return $row;
    }
    $stmt = db()->prepare('SELECT * FROM employees WHERE id = ?');
    $empId = (int) $row['employee_id'];
    $stmt->bind_param('i', $empId);
    $stmt->execute();
    $row['employee'] = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row;
}

/** Starts approval for a new request and routes it to the first approver. Returns the final status if no one needs to act. */
function approval_start(int $companyId, string $type, int $approvableId, int $requestedBy): array
{
    $db = db();
    $workflowId = ensure_workflow($companyId, $type);
    $approvableType = APPROVABLE_TYPES[$type];
    $stmt = $db->prepare('INSERT INTO approval_requests (company_id, workflow_id, approvable_type, approvable_id, requested_by, current_step, status)
                          VALUES (?, ?, ?, ?, ?, 0, \'pending\')');
    $stmt->bind_param('iisii', $companyId, $workflowId, $approvableType, $approvableId, $requestedBy);
    $stmt->execute();
    $requestId = (int) $db->insert_id;
    $stmt->close();
    return ['request_id' => $requestId, 'status' => approval_advance($requestId)];
}

function approval_request(int $requestId): ?array
{
    $stmt = db()->prepare('SELECT * FROM approval_requests WHERE id = ?');
    $stmt->bind_param('i', $requestId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

function approval_for(string $type, int $approvableId): ?array
{
    $approvableType = APPROVABLE_TYPES[$type];
    $stmt = db()->prepare('SELECT * FROM approval_requests WHERE approvable_type = ? AND approvable_id = ? ORDER BY id DESC LIMIT 1');
    $stmt->bind_param('si', $approvableType, $approvableId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/**
 * Moves to the next step that needs someone. Returns 'pending' (waiting for a person) or 'approved'.
 */
function approval_advance(int $requestId): string
{
    $db = db();
    $req = approval_request($requestId);
    $subject = approval_subject($req['approvable_type'], (int) $req['approvable_id']);
    $emp = $subject['employee'];
    $requester = (int) $req['requested_by'];
    $requesterEmployeeUser = user_for_employee((int) $emp['id']);
    $days = (float) $subject['days'];

    // users who already approved this request
    $stmt = $db->prepare("SELECT acted_by FROM approval_actions WHERE approval_request_id = ? AND action = 'approved'");
    $stmt->bind_param('i', $requestId);
    $stmt->execute();
    $already = array_map('intval', array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'acted_by'));
    $stmt->close();

    foreach (workflow_steps((int) $req['workflow_id']) as $step) {
        $order = (int) $step['step_order'];
        if ($order <= (int) $req['current_step']) continue;

        $assigned = null;
        $skip = null;
        if ($step['min_days'] !== null && $days < (float) $step['min_days']) {
            $skip = 'Not needed for requests under ' . rtrim(rtrim($step['min_days'], '0'), '.') . ' days.';
        } elseif ($step['approver_type'] === 'immediate_supervisor') {
            $assigned = user_for_employee($emp['supervisor_id'] ? (int) $emp['supervisor_id'] : null);
            if (!$assigned) $skip = 'No immediate supervisor with an active login.';
        } elseif ($step['approver_type'] === 'department_head') {
            $head = department_head_of($emp);
            $assigned = ($head && $head !== (int) $emp['id']) ? user_for_employee($head) : null;
            if (!$assigned) $skip = $head === (int) $emp['id'] ? 'The employee is the department head.' : 'No department head with an active login.';
        } elseif ($step['approver_type'] === 'user') {
            $assigned = $step['user_id'] ? (int) $step['user_id'] : null;
            if (!$assigned) $skip = 'No approver set for this step.';
        } elseif ($step['approver_type'] === 'role' && ($designated = company_approver_for_role((int) $req['company_id'], $step['role_name'] ?? null))) {
            $assigned = $designated;            // Organization → Approvers: this company's designated HR / payroll / final approver
        }
        if (!$skip && $assigned !== null && $assigned === $requester && $step['approver_type'] === 'role' && ($step['role_name'] ?? '') === 'hr_head'
            && $assigned !== $requesterEmployeeUser) {
            // The designated HR approver filed it: their filing is HR's endorsement (recorded as an approval, never for the
            // final management step and never when the request concerns themselves)
            db_exec("INSERT INTO approval_actions (approval_request_id, step_order, assigned_to, acted_by, action, remarks, acted_at) VALUES (?, ?, ?, ?, 'approved', ?, NOW())",
                    [$requestId, $order, $assigned, $assigned, 'Prepared and endorsed by HR (designated HR approver).']);
            db_exec('UPDATE approval_requests SET current_step = ? WHERE id = ?', [$order, $requestId]);
            $already[] = $assigned;
            continue;
        }
        if (!$skip && $assigned !== null && ($assigned === $requester || $assigned === $requesterEmployeeUser)) {
            $skip = 'The approver is the requester.';
        }
        if (!$skip && $assigned !== null && in_array($assigned, $already, true)) {
            $skip = 'Already approved at an earlier step by the same person.';
        }
        // Role step: skip when everyone who holds the role (other than the requester) already approved this request,
        // e.g. the only administrator approved as HR and would otherwise have to approve again as "final approval".
        if (!$skip && $step['approver_type'] === 'role' && $already) {
            $stmt = $db->prepare('SELECT DISTINCT ur.user_id FROM user_roles ur JOIN users u ON u.id = ur.user_id
                                  WHERE ur.role_id = ? AND ur.company_id = ? AND u.is_active = 1');
            $roleId = (int) $step['role_id'];
            $cid = (int) $req['company_id'];
            $stmt->bind_param('ii', $roleId, $cid);
            $stmt->execute();
            $holders = array_map('intval', array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'user_id'));
            $stmt->close();
            $holders = array_values(array_diff($holders, [$requester, (int) $requesterEmployeeUser]));
            if ($holders && !array_diff($holders, $already)) {
                $skip = 'Already approved at an earlier step by everyone who holds this role.';
            }
        }

        if ($skip) {
            $stmt = $db->prepare("INSERT INTO approval_actions (approval_request_id, step_order, assigned_to, action, remarks, acted_at)
                                  VALUES (?, ?, NULL, 'escalated', ?, NOW())");
            $remarks = 'Skipped: ' . $skip;
            $stmt->bind_param('iis', $requestId, $order, $remarks);
            $stmt->execute();
            $stmt->close();
            $stmt = $db->prepare('UPDATE approval_requests SET current_step = ? WHERE id = ?');
            $stmt->bind_param('ii', $order, $requestId);
            $stmt->execute();
            $stmt->close();
            continue;
        }

        // Waiting for a person (assigned user, or anyone holding the role)
        $stmt = $db->prepare('INSERT INTO approval_actions (approval_request_id, step_order, assigned_to) VALUES (?, ?, ?)');
        $stmt->bind_param('iii', $requestId, $order, $assigned);
        $stmt->execute();
        $stmt->close();
        $stmt = $db->prepare('UPDATE approval_requests SET current_step = ? WHERE id = ?');
        $stmt->bind_param('ii', $order, $requestId);
        $stmt->execute();
        $stmt->close();
        return 'pending';
    }

    $stmt = $db->prepare("UPDATE approval_requests SET status = 'approved' WHERE id = ?");
    $stmt->bind_param('i', $requestId);
    $stmt->execute();
    $stmt->close();
    return 'approved';
}

function approval_pending_action(int $requestId): ?array
{
    $stmt = db()->prepare('SELECT a.*, s.approver_type, r.name AS role_name, s.role_id
                           FROM approval_actions a
                           JOIN approval_requests q ON q.id = a.approval_request_id
                           JOIN approval_workflow_steps s ON s.workflow_id = q.workflow_id AND s.step_order = a.step_order
                           LEFT JOIN roles r ON r.id = s.role_id
                           WHERE a.approval_request_id = ? AND a.acted_at IS NULL ORDER BY a.id DESC LIMIT 1');
    $stmt->bind_param('i', $requestId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/** Can this user decide the current step? (never their own request) */
function approval_can_act(array $req, array $user): bool
{
    if ($req['status'] !== 'pending') return false;
    $pending = approval_pending_action((int) $req['id']);
    if (!$pending) return false;
    $subject = approval_subject($req['approvable_type'], (int) $req['approvable_id']);
    if ($user['employee_id'] && (int) ($subject['employee_id'] ?? 0) === (int) $user['employee_id']) return false;
    if ((int) $req['requested_by'] === (int) $user['id'] && !is_super_admin()) return false;
    if (!in_array((int) $req['company_id'], allowed_company_ids(), true)) return false;
    if ($pending['assigned_to'] !== null) {
        return (int) $pending['assigned_to'] === (int) $user['id'] || is_super_admin();
    }
    return is_super_admin() || in_array($pending['role_name'], $user['roles'], true);
}

/** Records a decision. Returns the request's new status: pending | approved | rejected. */
function approval_act(int $requestId, array $user, string $decision, ?string $remarks): string
{
    $db = db();
    $pending = approval_pending_action($requestId);
    $userId = (int) $user['id'];
    $stmt = $db->prepare('UPDATE approval_actions SET acted_by = ?, action = ?, remarks = ?, acted_at = NOW() WHERE id = ?');
    $actionId = (int) $pending['id'];
    $stmt->bind_param('issi', $userId, $decision, $remarks, $actionId);
    $stmt->execute();
    $stmt->close();
    if ($decision === 'rejected') {
        $stmt = $db->prepare("UPDATE approval_requests SET status = 'rejected' WHERE id = ?");
        $stmt->bind_param('i', $requestId);
        $stmt->execute();
        $stmt->close();
        return 'rejected';
    }
    return approval_advance($requestId);
}

function approval_cancel(int $requestId, ?string $remarks = null): void
{
    $db = db();
    $stmt = $db->prepare("UPDATE approval_requests SET status = 'cancelled' WHERE id = ? AND status = 'pending'");
    $stmt->bind_param('i', $requestId);
    $stmt->execute();
    $stmt->close();
    $note = $remarks ?? 'Cancelled by the requester.';
    $stmt = $db->prepare("UPDATE approval_actions SET remarks = ?, acted_at = NOW() WHERE approval_request_id = ? AND acted_at IS NULL");
    $stmt->bind_param('si', $note, $requestId);
    $stmt->execute();
    $stmt->close();
}

/** Steps with what happened (or who it waits for), for the request page. */
function approval_trail(int $requestId): array
{
    $req = approval_request($requestId);
    if (!$req) return [];
    $stmt = db()->prepare('SELECT a.*, ua.name AS assigned_name, ub.name AS acted_name FROM approval_actions a
                           LEFT JOIN users ua ON ua.id = a.assigned_to LEFT JOIN users ub ON ub.id = a.acted_by
                           WHERE a.approval_request_id = ? ORDER BY a.step_order, a.id');
    $stmt->bind_param('i', $requestId);
    $stmt->execute();
    $byStep = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $a) $byStep[(int) $a['step_order']] = $a;
    $stmt->close();
    $trail = [];
    foreach (workflow_steps((int) $req['workflow_id']) as $s) {
        $a = $byStep[(int) $s['step_order']] ?? null;
        if (!$a) { $state = $req['status'] === 'pending' ? 'upcoming' : 'not_reached'; }
        elseif ($a['acted_at'] === null) { $state = 'waiting'; }
        elseif ($a['action'] === 'escalated') { $state = 'skipped'; }
        elseif ($a['action'] === null) { $state = 'cancelled'; }
        else { $state = $a['action']; }
        $trail[] = ['label' => step_label($s), 'state' => $state, 'action' => $a,
                    'rule' => $s['min_days'] !== null ? 'Only for ' . rtrim(rtrim($s['min_days'], '0'), '.') . '+ days' : null];
    }
    return $trail;
}

/** Pending requests this user can decide now. */
function approval_inbox(array $user): array
{
    $rows = db()->query("SELECT q.* FROM approval_requests q WHERE q.status = 'pending' AND " . company_filter('q.company_id') . ' ORDER BY q.created_at')
                ->fetch_all(MYSQLI_ASSOC);
    return array_values(array_filter($rows, fn ($q) => approval_can_act($q, $user)));
}

/** May this user open the request? Owner, managers, and anyone in its approval chain. */
function can_view_request(string $type, array $record, array $user, string $managePermission): bool
{
    if (!in_array((int) $record['company_id'], allowed_company_ids(), true)) return false;
    if ($user['employee_id'] && (int) $record['employee_id'] === (int) $user['employee_id']) return true;
    if (user_can($managePermission)) return true;
    $req = approval_for($type, (int) $record['id']);
    if (!$req) return false;
    if (approval_can_act($req, $user)) return true;
    $stmt = db()->prepare('SELECT 1 FROM approval_actions WHERE approval_request_id = ? AND (assigned_to = ? OR acted_by = ?) LIMIT 1');
    $rid = (int) $req['id'];
    $uid = (int) $user['id'];
    $stmt->bind_param('iii', $rid, $uid, $uid);
    $stmt->execute();
    $ok = (bool) $stmt->get_result()->fetch_row();
    $stmt->close();
    return $ok;
}

/** Approval steps as a vertical list. */
function render_trail(array $trail): void
{
    if (!$trail) { echo '<p class="muted">No approval chain.</p>'; return; }
    $labels = ['approved' => 'Approved', 'rejected' => 'Rejected', 'returned' => 'Returned', 'skipped' => 'Skipped', 'waiting' => 'Waiting',
               'upcoming' => 'Next', 'not_reached' => 'Not reached', 'cancelled' => 'Cancelled'];
    echo '<ol class="trail">';
    foreach ($trail as $t) {
        $a = $t['action'];
        $who = $a ? ($a['acted_name'] ?? $a['assigned_name'] ?? null) : null;
        $when = $a && $a['acted_at'] ? date('M j, g:i A', strtotime($a['acted_at'])) : null;
        echo '<li class="trail__step trail__step--' . e($t['state']) . '"><div class="trail__head"><strong>' . e($t['label']) . '</strong> '
           . '<span class="trail__state">' . e($labels[$t['state']] ?? $t['state']) . '</span></div>';
        $line = [];
        if ($who && $t['state'] !== 'skipped') $line[] = ($t['state'] === 'waiting' ? 'Assigned to ' : '') . $who;
        elseif ($t['state'] === 'waiting') $line[] = 'Anyone with this role can decide';
        if ($when) $line[] = $when;
        if ($t['rule']) $line[] = $t['rule'];
        if ($line) echo '<div class="trail__meta">' . e(implode(' · ', $line)) . '</div>';
        if ($a && $a['remarks']) echo '<div class="trail__remarks">' . e($a['remarks']) . '</div>';
        echo '</li>';
    }
    echo '</ol>';
}
