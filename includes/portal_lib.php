<?php
/**
 * Applicant self-service (section 6 — pre-employment onboarding):
 *   careers.php          public list of posted vacancies + online application (résumé, Data Privacy consent)
 *   portal.php?t=TOKEN   secure link where an applicant uploads the pre-employment requirements of the position
 *   recruitment.php      HR sends the link, reviews (verify / reject) the uploads; on hire they move to the 201 file
 * Security: links are 32 random bytes, only the SHA-256 hash is stored, valid 30 days, revocable, one active link per application;
 * public pages are rate limited, CSRF-protected, never cached or framed, send no Referer; uploads are checked by content
 * (PDF / JPG / PNG, 5 MB) and stored outside the web folder; a public application never changes an existing applicant record.
 */

require_once __DIR__ . '/hrx_lib.php';
require_once __DIR__ . '/report_lib.php';
require_once __DIR__ . '/mail_lib.php';
require_once __DIR__ . '/notify.php';

const PORTAL_LINK_DAYS = 30;
const APPDOC_STATUS = ['submitted' => ['Submitted', 'processing'], 'verified' => ['Verified', 'enrolled'], 'rejected' => ['Rejected — upload again', 'deleted']];

function portal_schema(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    db()->query("CREATE TABLE IF NOT EXISTS applicant_documents (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, application_id BIGINT UNSIGNED NOT NULL, requirement_id BIGINT UNSIGNED NULL,
        doc_type VARCHAR(20) NOT NULL DEFAULT 'requirement', file_path VARCHAR(500) NOT NULL, original_name VARCHAR(200) NULL,
        mime_type VARCHAR(100) NULL, file_size BIGINT UNSIGNED NULL, status VARCHAR(20) NOT NULL DEFAULT 'submitted', remarks VARCHAR(500) NULL,
        uploaded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, reviewed_by BIGINT UNSIGNED NULL, reviewed_at DATETIME NULL, imported_document_id BIGINT UNSIGNED NULL,
        INDEX (application_id, requirement_id),
        CONSTRAINT fk_appdoc_application FOREIGN KEY (application_id) REFERENCES applications(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    db()->query("CREATE TABLE IF NOT EXISTS applicant_portal_tokens (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, application_id BIGINT UNSIGNED NOT NULL, token_hash CHAR(64) NOT NULL UNIQUE,
        expires_at DATETIME NOT NULL, created_by BIGINT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        revoked_at DATETIME NULL, last_used_at DATETIME NULL,
        INDEX (application_id),
        CONSTRAINT fk_portal_token_application FOREIGN KEY (application_id) REFERENCES applications(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

/** The public base address for links: APP_URL when set, else the current host. */
function portal_base_url(): string
{
    if (defined('APP_URL') && APP_URL !== '') return rtrim(APP_URL, '/');
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = preg_replace('/[^A-Za-z0-9.:\-\[\]]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
    return $scheme . '://' . $host . rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
}

/** New requirements link for an application (earlier links stop working). Returns the full URL (shown once). */
function portal_issue_link(int $applicationId, int $userId): string
{
    portal_schema();
    db_exec('UPDATE applicant_portal_tokens SET revoked_at = NOW() WHERE application_id = ? AND revoked_at IS NULL', [$applicationId]);
    $token = bin2hex(random_bytes(32));
    db_exec('INSERT INTO applicant_portal_tokens (application_id, token_hash, expires_at, created_by) VALUES (?, ?, ?, ?)',
            [$applicationId, hash('sha256', $token), date('Y-m-d H:i:s', strtotime('+' . PORTAL_LINK_DAYS . ' days')), $userId]);
    return portal_base_url() . '/portal.php?t=' . $token;
}

function portal_revoke(int $applicationId): void
{
    portal_schema();
    db_exec('UPDATE applicant_portal_tokens SET revoked_at = NOW() WHERE application_id = ? AND revoked_at IS NULL', [$applicationId]);
}

/** Application of a valid, unrevoked, unexpired link — or null. */
function portal_by_token(string $token): ?array
{
    portal_schema();
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
    $h = hash('sha256', $token);
    $t = db_row('SELECT * FROM applicant_portal_tokens WHERE token_hash = ?', [$h]);
    if (!$t || !hash_equals((string) $t['token_hash'], $h) || $t['revoked_at'] || strtotime($t['expires_at']) < time()) return null;
    $a = db_row("SELECT a.*, ap.first_name, ap.last_name, ap.email, ap.company_id, ap.id AS applicant_id, r.position_id, p.title AS position, c.name AS company_name
                 FROM applications a JOIN applicants ap ON ap.id = a.applicant_id JOIN job_requisitions r ON r.id = a.requisition_id
                 JOIN positions p ON p.id = r.position_id JOIN companies c ON c.id = ap.company_id WHERE a.id = ?", [(int) $t['application_id']]);
    if (!$a || in_array($a['status'], ['disqualified', 'failed_assessment', 'declined', 'withdrawn'], true)) return null;
    db_exec('UPDATE applicant_portal_tokens SET last_used_at = NOW() WHERE id = ?', [(int) $t['id']]);
    return $a + ['token_expires_at' => $t['expires_at']];
}

/** Pre-employment requirements of the application's position (requirement matrix). */
function portal_requirements(array $app): array
{
    return req_master_for(['company_id' => (int) $app['company_id'], 'position_id' => (int) $app['position_id']]);
}

/** Latest upload per requirement: [requirement_id => row] */
function portal_uploads(int $applicationId): array
{
    portal_schema();
    $out = [];
    foreach (db_rows("SELECT * FROM applicant_documents WHERE application_id = ? AND doc_type = 'requirement' ORDER BY id", [$applicationId]) as $d) $out[(int) $d['requirement_id']] = $d;
    return $out;
}

/** On hire: uploaded requirements become employee documents and checklist entries (status kept). Returns the number moved. */
function portal_import_on_hire(int $applicationId, int $employeeId, int $companyId, int $userId): int
{
    portal_schema();
    $cat = (int) db_value("SELECT id FROM document_categories WHERE name = '201 requirements'");
    if (!$cat) { db_exec("INSERT INTO document_categories (name, access_level) VALUES ('201 requirements', 'hr')"); $cat = (int) db()->insert_id; }
    $n = 0;
    foreach (portal_uploads($applicationId) as $rid => $d) {
        if ($d['status'] === 'rejected' || $d['imported_document_id']) continue;
        $rq = db_row('SELECT * FROM requirements WHERE id = ?', [$rid]);
        if (!$rq) continue;
        $status = $d['status'] === 'verified' ? 'verified' : 'for_verification';
        $exp = (int) $rq['has_expiry'] && $rq['validity_months'] ? date('Y-m-d', strtotime(substr($d['uploaded_at'], 0, 10) . ' +' . (int) $rq['validity_months'] . ' months')) : null;
        db_exec('INSERT INTO employee_documents (company_id, employee_id, category_id, requirement_id, title, file_path, mime_type, file_size, expiry_date, status, verified_by, verified_at, remarks, uploaded_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$companyId, $employeeId, $cat, $rid, $rq['name'], $d['file_path'], $d['mime_type'], $d['file_size'], $exp, $status,
                 $status === 'verified' ? $d['reviewed_by'] : null, $status === 'verified' ? $d['reviewed_at'] : null, 'Submitted by the applicant through the requirements portal', $userId]);
        $docId = (int) db()->insert_id;
        db_exec('INSERT INTO employee_requirements (company_id, employee_id, requirement_id, is_required, document_id, submitted_date, expiry_date, status, verified_by, remarks) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$companyId, $employeeId, $rid, (int) $rq['is_required'], $docId, substr($d['uploaded_at'], 0, 10), $exp, $status === 'verified' ? 'verified' : 'submitted', $status === 'verified' ? $d['reviewed_by'] : null, 'From the applicant portal']);
        db_exec('UPDATE applicant_documents SET imported_document_id = ? WHERE id = ?', [$docId, (int) $d['id']]);
        $n++;
    }
    portal_revoke($applicationId);
    return $n;
}

/** Sends an applicant e-mail when e-mail is configured and the applicant has an address; logs it in the communication history. */
function applicant_mail(array $app, string $subject, string $text, string $purpose, ?int $userId): bool
{
    if (empty($app['email']) || !mail_configured()) return false;
    [$ok] = send_mail((string) $app['email'], $subject, $text, null, $purpose, null);
    if ($ok && function_exists('comm_log') && !empty($app['applicant_id'])) comm_log((int) $app['applicant_id'], (int) ($app['app_id'] ?? $app['id'] ?? 0) ?: null, 'email', 'out', 'E-mail sent: ' . $subject, $userId);
    return (bool) $ok;
}
