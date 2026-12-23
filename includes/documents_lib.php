<?php
/**
 * Employee document repository (section 8) — tables document_categories, employee_documents (your schema).
 *
 * Access levels (document_categories.access_level) — enforced for every file by doc_can_view():
 *   employee    the employee, HR (documents.manage / employees.view of HR), Management
 *   hr          the employee and HR
 *   management  HR and Management (not the employee)
 *   restricted  HR document managers (documents.manage) and the Administrator only
 * Module files keep their own rules on top: training certificates (trainings.manage), face enrollment photos (face.enroll).
 *
 * Versions: "Replace" uploads a new row with version + 1 and replaces_document_id → the previous row; the previous rows stay as
 * the version history. The current version is the row that no other row replaces. Every view, download, upload, replacement,
 * verification and deletion is written to audit_logs (the document's audit trail).
 */

require_once __DIR__ . '/auth.php';

const DOC_CATEGORIES_DEFAULT = [
    'Personal Documents' => 'employee', 'Government IDs' => 'hr', 'Employment Documents' => 'employee', 'Contracts' => 'employee',
    'Medical Records' => 'restricted', 'Clearances' => 'hr', 'Training Certificates' => 'hr', 'Licenses' => 'employee',
    'Performance Evaluations' => 'hr', 'Disciplinary Records' => 'restricted', 'Company Issuances' => 'employee',
    'Payroll Documents' => 'hr', 'Separation Documents' => 'hr',
];
const DOC_ACCESS_LABELS = ['employee' => 'Employee, HR and Management', 'hr' => 'Employee and HR', 'management' => 'HR and Management', 'restricted' => 'Restricted (HR only)'];
const DOC_STATUS = ['submitted' => ['Submitted', 'processing'], 'pending' => ['Pending', 'consent'], 'for_verification' => ['For verification', 'processing'],
                    'verified' => ['Verified', 'enrolled'], 'rejected' => ['Rejected', 'deleted'], 'expired' => ['Expired', 'deleted']];
const DOC_MAX_BYTES = 10 * 1024 * 1024;

/** Adds the standard categories that are missing (existing categories keep their access level). */
function doc_seed_categories(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    foreach (DOC_CATEGORIES_DEFAULT as $name => $level) {
        if (!db_value('SELECT 1 FROM document_categories WHERE name = ?', [$name])) db_exec('INSERT INTO document_categories (name, access_level) VALUES (?, ?)', [$name, $level]);
    }
}

function doc_is_hr(): bool
{
    return is_super_admin() || user_can('documents.manage');
}

function doc_is_management(): bool
{
    return user_can('reports.all') || in_array('management', current_user()['roles'] ?? [], true);
}

/** May the signed-in user open this document? $row needs employee_id, company_id, access_level, category (name). */
function doc_can_view(array $row, ?array $user = null): bool
{
    $user ??= current_user();
    if (!$user) return false;
    if (!in_array((int) $row['company_id'], allowed_company_ids(), true) && !is_super_admin()) return false;
    $own = !empty($user['employee_id']) && (int) $row['employee_id'] === (int) $user['employee_id'];
    $level = (string) ($row['access_level'] ?? 'hr');
    if (doc_is_hr()) return true;
    if (($row['category'] ?? '') === 'Training Certificates' && user_can('trainings.manage')) return true;
    if (defined('FACE_DOC_CATEGORY') && ($row['category'] ?? '') === FACE_DOC_CATEGORY && user_can('face.enroll')) return true;
    return match ($level) {
        'employee'   => $own || doc_is_management(),
        'hr'         => $own,
        'management' => doc_is_management(),
        default      => false,                       // restricted
    };
}

/** May the user upload / replace / verify documents? (HR document managers; never their own verification) */
function doc_can_manage(): bool
{
    return doc_is_hr();
}

/** Current documents of an employee (the latest version of each chain), with category and people. */
function doc_current(int $employeeId): array
{
    return db_rows('SELECT d.*, c.name AS category, c.access_level, uu.name AS uploaded_by_name, uv.name AS verified_by_name
                    FROM employee_documents d JOIN document_categories c ON c.id = d.category_id
                    LEFT JOIN users uu ON uu.id = d.uploaded_by LEFT JOIN users uv ON uv.id = d.verified_by
                    WHERE d.employee_id = ? AND d.deleted_at IS NULL
                      AND NOT EXISTS (SELECT 1 FROM employee_documents n WHERE n.replaces_document_id = d.id AND n.deleted_at IS NULL)
                    ORDER BY c.name, d.title', [$employeeId]);
}

/** Version history of a document: the chain from the current version back to version 1 (newest first). */
function doc_versions(int $docId): array
{
    $out = [];
    for ($id = $docId, $guard = 0; $id && $guard < 50; $guard++) {
        $r = db_row('SELECT d.*, uu.name AS uploaded_by_name, uv.name AS verified_by_name FROM employee_documents d LEFT JOIN users uu ON uu.id = d.uploaded_by
                     LEFT JOIN users uv ON uv.id = d.verified_by WHERE d.id = ?', [$id]);
        if (!$r) break;
        $out[] = $r;
        $id = $r['replaces_document_id'] ? (int) $r['replaces_document_id'] : 0;
    }
    return $out;
}

/** Expiry state: [label, tone] — expired, 15 / 30 / 60 / 90 days, or valid. */
function doc_expiry_state(?string $expiry): ?array
{
    if (!$expiry) return null;
    $d = (int) floor((strtotime($expiry) - strtotime(date('Y-m-d'))) / 86400);
    if ($d < 0) return ['Expired ' . -$d . ' day(s) ago', 'deleted'];
    foreach ([15, 30, 60, 90] as $w) if ($d <= $w) return ["Expires in $d day(s)", $w <= 30 ? 'consent' : 'processing'];
    return ['Valid', 'enrolled'];
}
