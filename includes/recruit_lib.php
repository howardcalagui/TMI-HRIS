<?php
/**
 * Recruitment extensions (sections 3–5 of the requirements):
 *   Requisition approval chain  Department head → HR → Management → Budget (Finance) — approval engine type "requisition"
 *   Required documents on the requisition
 *   Applicant profile           education, employment history, skills, certifications, references (applicants.profile JSON)
 *   Communication history       applicant_communications (call, e-mail, SMS, message, meeting, letter, other)
 *   Interviews                  question sets per type, evaluation form (1–5 per question → rating), rescheduling, no-show tracking,
 *                               invitation message (copy / e-mail / SMS), automatic applicant status
 *   Job offer                   HR → Management approval (engine type "job_offer"), printable offer letter, secure one-time link
 *                               where the applicant reads, signs and accepts / declines (offer.php); expiry handled by the daily automation
 * Offer link security: 32 random bytes; only the SHA-256 hash is stored; valid until the offer expires (max 30 days); cleared on answer;
 * the public page is rate limited, CSRF-protected and shows only the offer letter.
 */

require_once __DIR__ . '/approvals.php';
require_once __DIR__ . '/notify.php';

const COMM_CHANNELS = ['call' => 'Phone call', 'email' => 'E-mail', 'sms' => 'SMS / text', 'message' => 'Messenger / chat', 'meeting' => 'Meeting / walk-in', 'letter' => 'Letter', 'other' => 'Other'];
const INTERVIEW_QUESTIONS = [
    'initial'    => ['Tell us about yourself and your work experience.', 'Why are you interested in this position?', 'What do you know about our company?',
                     'What are your salary expectations and availability?', 'Describe how you handle pressure or a difficult customer.'],
    'technical'  => ['Walk us through how you would perform the main duties of this position.', 'Describe a work problem you solved and how.', 'Which tools or equipment can you use well?',
                     'How do you make sure your work is accurate?', 'What would you need to learn in your first month?'],
    'assessment' => ['Written / practical test result', 'Accuracy', 'Speed', 'Following instructions', 'Overall assessment'],
    'final'      => ['Why should we hire you for this position?', 'Where do you see yourself in two years?', 'How do you work with a team and a supervisor?',
                     'Are you willing to work the required schedule and location?', 'Do you have questions for us?'],
    'panel'      => ['Communication', 'Job knowledge', 'Problem solving', 'Attitude and values', 'Fit with the team'],
];
const MAX_NO_SHOWS = 2;     // after this many no-shows the application is withdrawn automatically

function recruit_schema(): void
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
        $add('job_requisitions', ['required_documents' => 'TEXT NULL']);
        $add('interviews', ['reschedule_count' => 'SMALLINT NOT NULL DEFAULT 0', 'reschedule_reason' => 'VARCHAR(300) NULL', 'invitation_sent_at' => 'DATETIME NULL']);
        $add('job_offers', ['approved_by' => 'BIGINT UNSIGNED NULL', 'approved_at' => 'DATETIME NULL', 'sent_at' => 'DATETIME NULL', 'accept_token_hash' => 'CHAR(64) NULL',
                            'token_expires_at' => 'DATETIME NULL', 'signed_name' => 'VARCHAR(150) NULL', 'response_ip' => 'VARCHAR(45) NULL', 'decline_reason' => 'VARCHAR(500) NULL']);
        $db->query("CREATE TABLE IF NOT EXISTS applicant_communications (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, applicant_id BIGINT UNSIGNED NOT NULL, application_id BIGINT UNSIGNED NULL,
            channel VARCHAR(20) NOT NULL, direction VARCHAR(10) NOT NULL DEFAULT 'out', summary TEXT NOT NULL,
            created_by BIGINT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX (applicant_id, created_at),
            CONSTRAINT fk_app_comm_applicant FOREIGN KEY (applicant_id) REFERENCES applicants(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $have = array_column($db->query('SHOW COLUMNS FROM applicant_communications')->fetch_all(MYSQLI_ASSOC), 'Field');
        if (!in_array('summary', $have, true)) $db->query('ALTER TABLE applicant_communications ADD COLUMN summary TEXT NULL');
    } catch (Throwable $e) {
        error_log('recruit_schema: ' . $e->getMessage());
    }
}

function comm_log(int $applicantId, ?int $applicationId, string $channel, string $direction, string $summary, ?int $userId): void
{
    db_exec('INSERT INTO applicant_communications (applicant_id, application_id, channel, direction, summary, created_by) VALUES (?, ?, ?, ?, ?, ?)',
            [$applicantId, $applicationId, isset(COMM_CHANNELS[$channel]) ? $channel : 'other', $direction === 'in' ? 'in' : 'out', limit_text($summary, 2000), $userId]);
}

function applicant_profile(?string $json): array
{
    $p = json_decode((string) $json, true);
    $p = is_array($p) ? $p : [];
    foreach (['education', 'employment', 'certifications', 'references'] as $k) $p[$k] = array_values(array_filter((array) ($p[$k] ?? []), 'is_array'));
    foreach (['skills', 'birth_date', 'sex', 'civil_status'] as $k) $p[$k] = (string) ($p[$k] ?? '');
    return $p;
}

function user_is_hr_head(int $userId): bool
{
    return (bool) db_value("SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? AND r.name = 'hr_head'", [$userId]);
}

/** When HR prepared it, the HR step is recorded as HR's own endorsement as soon as it becomes the current step. Returns the request status. */
function recruit_auto_hr(int $requestId, int $preparedBy): string
{
    for ($i = 0; $i < 3; $i++) {
        $pa = approval_pending_action($requestId);
        if (!$pa || $pa['approver_type'] !== 'role' || ($pa['role_name'] ?? '') !== 'hr_head' || !user_is_hr_head($preparedBy)) break;
        if ($pa['assigned_to'] !== null && (int) $pa['assigned_to'] !== $preparedBy) break;   // a designated HR approver decides
        $actor = db_row('SELECT id, employee_id, name FROM users WHERE id = ?', [$preparedBy]);
        if (!$actor) break;
        approval_act($requestId, $actor, 'approved', 'Prepared and endorsed by HR.');
    }
    return (string) db_value('SELECT status FROM approval_requests WHERE id = ?', [$requestId]);
}

function recruit_notify_next(int $requestId, int $companyId, string $title, string $body, string $link): void
{
    $pa = approval_pending_action($requestId);
    if (!$pa) return;
    $to = $pa['assigned_to'] !== null ? [(int) $pa['assigned_to']]
        : array_map('intval', array_column(db_rows('SELECT ur.user_id FROM user_roles ur JOIN users u ON u.id = ur.user_id WHERE ur.role_id = ? AND u.is_active = 1', [(int) $pa['role_id']]), 'user_id'));
    foreach (array_unique($to) as $u) notify_user($u, $companyId, 'recruitment', $title, step_label($pa) . ' step. ' . $body, $link, 'rc_step:' . $requestId . ':' . (int) $pa['step_order']);
}

/** Questions of an interview with their scores: [['q', 'score' 1–5|null, 'note']] */
function interview_questions(array $iv): array
{
    $a = json_decode((string) ($iv['answers'] ?? ''), true);
    if (is_array($a) && $a) return array_values(array_filter($a, fn ($x) => is_array($x) && isset($x['q'])));
    return array_map(fn ($q) => ['q' => $q, 'score' => null, 'note' => ''], INTERVIEW_QUESTIONS[$iv['interview_type']] ?? INTERVIEW_QUESTIONS['initial']);
}

function interview_invitation(array $iv, array $app, string $company): string
{
    $when = date('l, F j, Y \a\t g:i A', strtotime($iv['scheduled_at']));
    $where = $iv['mode'] === 'online' ? 'online' . ($iv['location_or_link'] ? ' — ' . $iv['location_or_link'] : '') : ($iv['location_or_link'] ?: 'our office');
    $company = rtrim($company, '.');
    return "Dear {$app['first_name']},\n\nThank you for applying for the position of {$app['position']} at {$company}. We would like to invite you to a "
         . strtolower(INTERVIEW_TYPES[$iv['interview_type']] ?? 'interview') . " on {$when}, {$where}.\n\n"
         . "Please bring a valid ID and a copy of your résumé, and reply to confirm your attendance.\n\nThank you,\n{$company} — Human Resources";
}

function offer_issue_token(int $offerId, ?string $expiresAt): string
{
    $token = bin2hex(random_bytes(32));
    $until = $expiresAt ? min(strtotime($expiresAt . ' 23:59:59'), strtotime('+30 days')) : strtotime('+14 days');
    db_exec('UPDATE job_offers SET accept_token_hash = ?, token_expires_at = ? WHERE id = ?', [hash('sha256', $token), date('Y-m-d H:i:s', $until), $offerId]);
    return $token;
}

function offer_by_token(string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
    $h = hash('sha256', $token);
    $o = db_row('SELECT o.*, ap.first_name, ap.last_name, ap.id AS applicant_id, ap.company_id, a.id AS app_id, p.title AS position, ou.name AS dept, c.name AS company_name
                 FROM job_offers o JOIN applications a ON a.id = o.application_id JOIN applicants ap ON ap.id = a.applicant_id JOIN positions p ON p.id = o.position_id
                 LEFT JOIN org_units ou ON ou.id = o.department_id JOIN companies c ON c.id = ap.company_id WHERE o.accept_token_hash = ?', [$h]);
    if (!$o || !hash_equals((string) $o['accept_token_hash'], $h)) return null;
    if ($o['status'] !== 'sent' || ($o['token_expires_at'] && strtotime($o['token_expires_at']) < time())) return null;
    return $o;
}

/** Offer letter body (escaped HTML). */
function offer_letter_html(array $o, array $types): string
{
    $allow = json_decode((string) $o['allowances'], true) ?: [];
    $rows = [['Position', $o['position'] . (!empty($o['dept']) ? ' · ' . $o['dept'] : '')],
             ['Employment type', $types[$o['employment_type']] ?? ucwords(str_replace('_', ' ', $o['employment_type']))],
             ['Basic salary', '₱' . number_format((float) $o['basic_salary'], 2) . ' per month']];
    if ($allow) $rows[] = ['Allowances', implode('; ', array_map(fn ($k, $v) => $k . ': ₱' . number_format((float) $v, 2), array_keys($allow), $allow))];
    if ($o['benefits']) $rows[] = ['Benefits', $o['benefits']];
    if ($o['work_schedule']) $rows[] = ['Work schedule', $o['work_schedule']];
    $rows[] = ['Start date', $o['start_date'] ? date('F j, Y', strtotime($o['start_date'])) : 'To be agreed'];
    if ((int) $o['probation_months']) $rows[] = ['Probationary period', (int) $o['probation_months'] . ' month(s)'];
    $h = '<p>Dear ' . e($o['first_name'] . ' ' . $o['last_name']) . ',</p><p>We are pleased to offer you employment with <strong>' . e($o['company_name']) . '</strong> under the following terms:</p><table class="memo__table">';
    foreach ($rows as [$k, $v]) $h .= '<tr><th scope="row">' . e($k) . '</th><td>' . e((string) $v) . '</td></tr>';
    $h .= '</table>';
    if ($o['conditions']) $h .= '<p><strong>Conditions of employment:</strong><br>' . nl2br(e($o['conditions'])) . '</p>';
    $h .= '<p>This offer is valid until <strong>' . ($o['expires_at'] ? e(date('F j, Y', strtotime($o['expires_at']))) : 'further notice') . '</strong> and is subject to the completion of the pre-employment requirements.</p>';
    return $h;
}
