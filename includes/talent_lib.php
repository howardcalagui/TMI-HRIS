<?php
/**
 * Recruitment, onboarding, evaluation schedule and medical examinations.
 * Tables from your schema: job_requisitions, applicants, applications, application_status_history, interviews, job_offers,
 * evaluations. New (database/13_talent_payroll.sql, also created here): onboarding_tasks, medical_exams.
 * Security: bound parameters everywhere; callers check permission + company scope; uploads go through check_upload.
 */

require_once __DIR__ . '/hrx_lib.php';

const JOBREQ_STATUS = ['draft' => ['Draft', 'muted'], 'for_approval' => ['For approval', 'processing'], 'approved' => ['Approved', 'ready'], 'rejected' => ['Rejected', 'deleted'],
                    'returned' => ['Returned', 'consent'], 'posted' => ['Posted · open', 'enrolled'], 'filled' => ['Filled', 'muted'], 'cancelled' => ['Cancelled', 'muted']];
const HIRING_REASONS = ['new_position' => 'New position', 'replacement' => 'Replacement', 'additional' => 'Additional manpower', 'seasonal' => 'Seasonal'];
/** Pipeline stages (applications.status) grouped for the board. */
const APP_STAGES = [
    'applied'    => ['Applied', ['new', 'initial_screening', 'qualified']],
    'interview'  => ['For interview', ['for_interview', 'interviewed', 'for_final_interview']],
    'assessment' => ['For assessment', ['for_assessment', 'passed_assessment', 'for_reference_check']],
    'offer'      => ['Job offer', ['for_job_offer', 'accepted']],
    'hired'      => ['Hired', ['hired']],
    'closed'     => ['Not continued', ['disqualified', 'failed_assessment', 'declined', 'withdrawn']],
];
const APP_STATUS = ['new' => 'New', 'initial_screening' => 'Initial screening', 'qualified' => 'Qualified', 'disqualified' => 'Disqualified', 'for_interview' => 'For interview',
                    'interviewed' => 'Interviewed', 'for_assessment' => 'For assessment', 'passed_assessment' => 'Passed assessment', 'failed_assessment' => 'Failed assessment',
                    'for_final_interview' => 'For final interview', 'for_reference_check' => 'For reference check', 'for_job_offer' => 'For job offer',
                    'accepted' => 'Offer accepted', 'declined' => 'Offer declined', 'hired' => 'Hired', 'withdrawn' => 'Withdrawn'];
const APP_SOURCES = ['website' => 'Website', 'facebook' => 'Facebook', 'job_portal' => 'Job portal', 'referral' => 'Referral', 'walk_in' => 'Walk-in', 'other' => 'Other'];
const INTERVIEW_TYPES = ['initial' => 'Initial interview', 'technical' => 'Technical interview', 'assessment' => 'Assessment / exam', 'final' => 'Final interview', 'panel' => 'Panel interview'];
const OFFER_STATUS = ['draft' => ['Draft · returned', 'muted'], 'for_approval' => ['For approval', 'processing'], 'approved' => ['Approved · not yet sent', 'ready'], 'sent' => ['Sent', 'processing'], 'accepted' => ['Accepted', 'enrolled'], 'declined' => ['Declined', 'deleted'], 'expired' => ['Expired', 'muted']];
const ONBOARDING_TEMPLATE = [
    'contract' => 'Employment contract signed', 'requirements' => 'Pre-employment requirements (NBI, medical, IDs) complete', 'gov_ids' => 'SSS, PhilHealth, Pag-IBIG and TIN numbers on file',
    'bank' => 'Payroll bank account opened', 'account' => 'System account created', 'face' => 'Face enrolled for attendance', 'orientation' => 'Company orientation attended',
    'id' => 'Company ID issued', 'equipment' => 'Tools / equipment / uniform issued', 'jd' => 'Job description acknowledged',
];
const MEDICAL_TYPES = ['pre_employment' => 'Pre-employment medical', 'annual' => 'Annual physical examination', 'drug_test' => 'Drug test', 'fit_to_work' => 'Fit-to-work',
                       'x_ray' => 'Chest X-ray', 'other' => 'Other medical examination'];
const MEDICAL_RESULTS = ['fit' => ['Fit to work', 'enrolled'], 'fit_with_findings' => ['Fit with findings', 'consent'], 'unfit' => ['Unfit', 'deleted'], 'pending' => ['Pending result', 'processing']];
const EVAL_TYPES = ['probationary_3rd' => 'Probationary · 3rd month', 'probationary_5th' => 'Probationary · 5th month', 'quarterly' => 'Quarterly (regular)', 'annual' => 'Annual'];
const EVAL_RECOMMEND = ['regularize' => 'Regularize', 'extend' => 'Extend probation', 'end_employment' => 'End employment', 'continue' => 'Continue', 'promote' => 'Promote', 'pip' => 'Performance improvement plan'];

function talent_schema(): void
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
        $add('job_requisitions', ['approved_by' => 'BIGINT UNSIGNED NULL', 'approved_at' => 'DATETIME NULL', 'posted_at' => 'DATETIME NULL', 'posting_text' => 'TEXT NULL', 'remarks' => 'TEXT NULL']);
        $add('job_offers', ['created_by' => 'BIGINT UNSIGNED NULL', 'employee_id' => 'BIGINT UNSIGNED NULL']);
        $add('evaluations', ['rating_label' => 'VARCHAR(40) NULL', 'approved_by' => 'BIGINT UNSIGNED NULL', 'approved_at' => 'DATETIME NULL', 'decision_effective_date' => 'DATE NULL', 'return_remarks' => 'TEXT NULL']);
        $db->query("CREATE TABLE IF NOT EXISTS onboarding_tasks (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, employee_id BIGINT UNSIGNED NOT NULL, task_key VARCHAR(40) NOT NULL, label VARCHAR(200) NOT NULL,
            due_date DATE NULL, done_at DATETIME NULL, done_by BIGINT UNSIGNED NULL, remarks VARCHAR(500) NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (employee_id, task_key), CONSTRAINT fk_onboarding_employee FOREIGN KEY (employee_id) REFERENCES employees(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $db->query("CREATE TABLE IF NOT EXISTS medical_exams (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id BIGINT UNSIGNED NOT NULL, employee_id BIGINT UNSIGNED NOT NULL, exam_type VARCHAR(30) NOT NULL,
            exam_date DATE NULL, clinic VARCHAR(200) NULL, result VARCHAR(30) NOT NULL DEFAULT 'pending', findings TEXT NULL, next_due_date DATE NULL,
            document_path VARCHAR(500) NULL, created_by BIGINT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_medical_employee FOREIGN KEY (employee_id) REFERENCES employees(id), CONSTRAINT fk_medical_company FOREIGN KEY (company_id) REFERENCES companies(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        // A default evaluation template per company (evaluations.template_id is required by your schema)
        foreach (db_rows('SELECT id FROM companies') as $c) {
            foreach (['probationary_3rd' => 'Probationary evaluation (3rd month)', 'probationary_5th' => 'Probationary evaluation (5th month)', 'quarterly' => 'Quarterly evaluation', 'annual' => 'Annual evaluation'] as $t => $n) {
                if (!db_value('SELECT 1 FROM evaluation_templates WHERE company_id = ? AND evaluation_type = ?', [(int) $c['id'], $t])) {
                    db_exec('INSERT INTO evaluation_templates (company_id, name, evaluation_type) VALUES (?, ?, ?)', [(int) $c['id'], $n, $t]);
                }
            }
        }
    } catch (Throwable $e) {
        error_log('talent_schema: ' . $e->getMessage());
    }
}

/** RQ-2026-0001, APL-2026-0001 … */
function talent_next_no(string $table, string $column, string $prefix): string
{
    $y = date('Y');
    $n = (int) db_value("SELECT COUNT(*) FROM `$table` WHERE `$column` LIKE ?", ["$prefix-$y-%"]) + 1;
    do { $no = sprintf('%s-%s-%04d', $prefix, $y, $n++); } while (db_value("SELECT 1 FROM `$table` WHERE `$column` = ?", [$no]));
    return $no;
}

/** Next employee number like EMP-2026-0109 (same rule as the employee form). */
function talent_next_employee_no(int $companyId): string
{
    $prefix = 'EMP-' . date('Y') . '-';
    $max = (int) db_value("SELECT MAX(CAST(SUBSTRING_INDEX(employee_no, '-', -1) AS UNSIGNED)) FROM employees WHERE company_id = ? AND employee_no LIKE ?", [$companyId, $prefix . '%']);
    return $prefix . str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
}

function app_stage(string $status): string
{
    foreach (APP_STAGES as $k => [, $list]) if (in_array($status, $list, true)) return $k;
    return 'applied';
}

/** Changes an application's status and keeps its history. */
function app_set_status(int $appId, string $to, ?int $userId, ?string $notes = null): void
{
    $from = db_value('SELECT status FROM applications WHERE id = ?', [$appId]);
    if ($from === $to) return;
    db_exec('UPDATE applications SET status = ?' . ($notes ? ', notes = CONCAT_WS(\'\n\', notes, ?)' : '') . ' WHERE id = ?', $notes ? [$to, $notes, $appId] : [$to, $appId]);
    db_exec('INSERT INTO application_status_history (application_id, from_status, to_status, changed_by) VALUES (?, ?, ?, ?)', [$appId, $from, $to, $userId]);
}

/** Creates the onboarding checklist of a new hire (once). */
function onboarding_create(int $employeeId, string $startDate): void
{
    talent_schema();
    $i = 0;
    foreach (ONBOARDING_TEMPLATE as $k => $label) {
        $due = date('Y-m-d', strtotime($startDate . ' +' . (in_array($k, ['contract', 'requirements', 'account', 'id'], true) ? 0 : 14) . ' day'));
        db_exec('INSERT IGNORE INTO onboarding_tasks (employee_id, task_key, label, due_date) VALUES (?, ?, ?, ?)', [$employeeId, $k, $label, $due]);
        $i++;
    }
}

/** Ticks onboarding tasks that the system can see are done. */
function onboarding_sync(int $employeeId): void
{
    $checks = [
        'gov_ids' => "SELECT COUNT(DISTINCT id_type) >= 4 FROM employee_government_ids WHERE employee_id = ? AND id_type IN ('sss','philhealth','pagibig','tin')",
        'bank' => "SELECT 1 FROM employee_bank_accounts WHERE employee_id = ? AND is_payroll = 1 AND status = 'active' LIMIT 1",
        'account' => 'SELECT 1 FROM users WHERE employee_id = ? LIMIT 1',
        'face' => 'SELECT 1 FROM face_templates WHERE employee_id = ? AND is_active = 1 LIMIT 1',
        'id' => "SELECT 1 FROM asset_assignments x JOIN company_assets a ON a.id = x.asset_id WHERE x.employee_id = ? AND a.asset_type = 'id' LIMIT 1",
        'jd' => 'SELECT 1 FROM jd_acknowledgments WHERE employee_id = ? LIMIT 1',
        'contract' => 'SELECT 1 FROM employment_contracts WHERE employee_id = ? LIMIT 1',
    ];
    foreach ($checks as $k => $sql) {
        try {
            if (db_value($sql, [$employeeId])) db_exec("UPDATE onboarding_tasks SET done_at = NOW(), remarks = COALESCE(remarks, 'Done in the system') WHERE employee_id = ? AND task_key = ? AND done_at IS NULL", [$employeeId, $k]);
        } catch (Throwable $e) { /* table may be absent on older installs */ }
    }
}

/**
 * Creates the evaluations that are due by schedule (once each):
 *   probationary employees — 3rd month and 5th month after the date hired;
 *   regular employees — every quarter (due at the end of the quarter).
 */
function evaluations_schedule(): int
{
    talent_schema();
    $n = 0;
    $tpl = [];
    foreach (db_rows('SELECT id, company_id, evaluation_type FROM evaluation_templates WHERE is_active = 1') as $t) $tpl[(int) $t['company_id']][$t['evaluation_type']] ??= (int) $t['id'];
    $emps = db_rows("SELECT id, company_id, date_hired, employment_type, supervisor_id FROM employees WHERE deleted_at IS NULL AND employment_status IN ('active','on_leave')");
    $evaluator = function (?int $supId): ?int { return $supId ?: null; };   // evaluations.evaluator_id → employees (the supervisor)
    foreach ($emps as $e) {
        $cid = (int) $e['company_id'];
        if ($e['employment_type'] === 'probationary') {
            foreach (['probationary_3rd' => 3, 'probationary_5th' => 5] as $type => $m) {
                $due = date('Y-m-d', strtotime($e['date_hired'] . " +$m month"));
                // created 30 days ahead; not for dates long past (older records still marked probationary)
                if ($due > date('Y-m-d', strtotime('+30 day')) || $due < date('Y-m-d', strtotime('-60 day')) || !isset($tpl[$cid][$type])) continue;
                $n += db_exec('INSERT INTO evaluations (company_id, employee_id, template_id, evaluation_type, period_label, due_date, evaluator_id, status) VALUES (?, ?, ?, ?, ?, ?, ?, \'pending\') ON DUPLICATE KEY UPDATE id = id',
                              [$cid, (int) $e['id'], $tpl[$cid][$type], $type, 'PROB-' . $m . 'M', $due, $evaluator($e['supervisor_id'] ? (int) $e['supervisor_id'] : null)]);
            }
        } elseif ($e['employment_type'] === 'regular' && isset($tpl[$cid]['quarterly'])) {
            $q = (int) ceil((int) date('n') / 3);
            $label = date('Y') . '-Q' . $q;
            $due = date('Y-m-t', strtotime(date('Y') . '-' . str_pad((string) ($q * 3), 2, '0', STR_PAD_LEFT) . '-01'));
            if ($e['date_hired'] > $due) continue;
            $n += db_exec('INSERT INTO evaluations (company_id, employee_id, template_id, evaluation_type, period_label, due_date, evaluator_id, status) VALUES (?, ?, ?, \'quarterly\', ?, ?, ?, \'pending\') ON DUPLICATE KEY UPDATE id = id',
                          [$cid, (int) $e['id'], $tpl[$cid]['quarterly'], $label, $due, $evaluator($e['supervisor_id'] ? (int) $e['supervisor_id'] : null)]);
        }
    }
    db_exec("UPDATE evaluations SET status = 'overdue' WHERE status IN ('upcoming','pending') AND due_date < CURDATE()");
    ev_apply_due_regularizations();
    return $n;
}

// ------------------------------------------------------------------ evaluation criteria, reminders and regularization

const EVAL_CRITERIA_DEFAULT = [
    'probationary' => ['Attendance', 'Work quality', 'Productivity', 'Work attitude', 'Teamwork', 'Professionalism', 'Customer service', 'Job knowledge', 'Initiative', 'Dependability'],
    'quarterly'    => ['Attendance', 'Productivity', 'Quality', 'Customer service', 'Teamwork', 'Initiative', 'Work attitude', 'Professionalism', 'Leadership', 'Compliance', 'KPI achievement'],
];
const EVAL_REMIND_DAYS = [30, 15, 7, 0];

/** Employees whose approved regularization date has come become Regular (runs on evaluation / dashboard pages). */
function ev_apply_due_regularizations(): int
{
    return db_exec("UPDATE employees e SET e.employment_type = 'regular' WHERE e.employment_type = 'probationary' AND e.regularization_date IS NOT NULL AND e.regularization_date <= CURDATE()
                    AND EXISTS (SELECT 1 FROM evaluations v WHERE v.employee_id = e.id AND v.evaluation_type = 'probationary_5th' AND v.status = 'approved' AND v.recommendation = 'regularize')");
}           // days before the due date (0 = on the due date); overdue: every 7 days

/** The criteria of a template; seeds the default list (equal weights) the first time. */
function ev_criteria(int $templateId): array
{
    $rows = db_rows('SELECT * FROM evaluation_criteria WHERE template_id = ? ORDER BY sort_order, id', [$templateId]);
    if ($rows) return $rows;
    $t = db_row('SELECT evaluation_type FROM evaluation_templates WHERE id = ?', [$templateId]);
    if (!$t) return [];
    $list = EVAL_CRITERIA_DEFAULT[str_starts_with($t['evaluation_type'], 'probationary') ? 'probationary' : 'quarterly'];
    $w = round(100 / count($list), 2);
    foreach ($list as $i => $name) db_exec('INSERT INTO evaluation_criteria (template_id, name, weight, sort_order) VALUES (?, ?, ?, ?)', [$templateId, $name, $w, $i + 1]);
    return db_rows('SELECT * FROM evaluation_criteria WHERE template_id = ? ORDER BY sort_order, id', [$templateId]);
}

/** Reminders to the evaluator (supervisor) and HR: 30, 15 and 7 days before, on the due date, and weekly when overdue. Runs once per day per evaluation step. */
function ev_reminders(): int
{
    static $ran = false;
    if ($ran) return 0;
    $ran = true;
    $n = 0;
    foreach (db_rows("SELECT v.id, v.company_id, v.evaluation_type, v.due_date, v.evaluator_id, v.status, e.first_name, e.last_name FROM evaluations v JOIN employees e ON e.id = v.employee_id
                      WHERE v.status IN ('upcoming','pending','overdue') AND v.due_date <= CURDATE() + INTERVAL 30 DAY") as $v) {
        $days = (int) floor((strtotime($v['due_date']) - strtotime(date('Y-m-d'))) / 86400);
        if (!in_array($days, EVAL_REMIND_DAYS, true) && !($days < 0 && (-$days) % 7 === 1)) continue;
        $what = (EVAL_TYPES[$v['evaluation_type']] ?? 'Evaluation') . ': ' . $v['first_name'] . ' ' . $v['last_name'];
        $msg = $days > 0 ? "Due in $days day(s), on " . date('M j, Y', strtotime($v['due_date'])) . '.' : ($days === 0 ? 'Due today.' : 'Overdue by ' . (-$days) . ' day(s).');
        $to = hr_user_ids((int) $v['company_id']);
        if ($v['evaluator_id'] && ($u = user_of_employee((int) $v['evaluator_id']))) $to[] = $u;
        foreach (array_unique($to) as $u) {
            notify_user((int) $u, (int) $v['company_id'], 'evaluation', ($days < 0 ? 'Overdue — ' : 'Reminder — ') . $what, $msg, 'evaluations.php?id=' . (int) $v['id'], 'ev_rem:' . (int) $v['id'] . ':' . $days);
            $n++;
        }
    }
    return $n;
}

/**
 * Applies the final decision of an approved 5th-month (regularization) evaluation:
 *   regularize → employment type Regular, regularization date, movement "regularized";
 *   extend → movement "status_change" (probation extended, where lawful and agreed);
 *   end_employment → HR is asked to open a separation (Non-regularization) — due process applies.
 * The employee is notified of the decision and effective date.
 */
function ev_apply_regularization(int $evalId, string $effective, int $userId): string
{
    $v = db_row('SELECT v.*, e.first_name, e.last_name, e.employment_type, e.company_id AS emp_company FROM evaluations v JOIN employees e ON e.id = v.employee_id WHERE v.id = ?', [$evalId]);
    if (!$v) return '';
    $eid = (int) $v['employee_id'];
    $cid = (int) $v['company_id'];
    $rec = (string) $v['recommendation'];
    $msg = '';
    if ($rec === 'regularize') {
        // Probation ends the day before; the employment type changes on the effective date (today, or later via ev_apply_due_regularizations)
        db_exec('UPDATE employees SET regularization_date = ?, probation_end_date = COALESCE(probation_end_date, DATE_SUB(?, INTERVAL 1 DAY)) WHERE id = ?', [$effective, $effective, $eid]);
        ev_apply_due_regularizations();
        db_exec("INSERT INTO employee_movements (company_id, employee_id, movement_type, effective_date, from_values, to_values, reason, approved_by) VALUES (?, ?, 'regularized', ?, ?, ?, ?, ?)",
                [$cid, $eid, $effective, json_encode(['employment_type' => $v['employment_type']]), json_encode(['employment_type' => 'regular']), '5th-month evaluation approved', $userId]);
        $msg = 'Congratulations — you are a regular employee effective ' . date('F j, Y', strtotime($effective)) . '. Please update your 201 requirements if HR asks for any.';
    } elseif ($rec === 'extend') {
        db_exec("INSERT INTO employee_movements (company_id, employee_id, movement_type, effective_date, from_values, to_values, reason, approved_by) VALUES (?, ?, 'status_change', ?, ?, ?, ?, ?)",
                [$cid, $eid, $effective, json_encode(['employment_type' => $v['employment_type']]), json_encode(['employment_type' => $v['employment_type'], 'note' => 'probation extended']), 'Probation extended after the 5th-month evaluation', $userId]);
        $msg = 'Your probationary period was extended. HR will explain the terms and the next evaluation date.';
    } elseif ($rec === 'end_employment') {
        foreach (hr_user_ids($cid) as $h) notify_user($h, $cid, 'evaluation', 'Non-regularization: ' . $v['first_name'] . ' ' . $v['last_name'],
                                                    'Approved. Open the separation (Non-regularization) and observe due process before the end of probation.', 'separations.php?action=new&employee=' . $eid, 'ev_endemp:' . $evalId);
        $msg = 'HR will meet you about the result of your probationary evaluation.';
    }
    if ($msg && ($u = user_of_employee($eid))) notify_user($u, $cid, 'evaluation', 'Result of your probationary evaluation', $msg, 'evaluations.php?id=' . $evalId, 'ev_result:' . $evalId);
    audit($cid, $userId, 'evaluations', $evalId, 'regularization_applied', ['recommendation' => $rec, 'effective' => $effective]);
    return $msg;
}
