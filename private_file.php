<?php
/**
 * private_file.php — serves files from the protected storage folder to signed-in users who may see them.
 *   ?doc=ID       employee_documents (face photos, government ID scans, training certificates)
 *   ?consent=ID   signed biometric consent form
 *   ?contract=ID  signed employment contract
 *   ?leave=ID     leave application attachment
 *   ?ot=ID        overtime supporting document
 *   ?logo=ID      company logo
 *   ?punch=ID     attendance selfie (the employee, their supervisor / department head, or HR)
 *   ?photo=ID     employee profile picture (&kind=id: ID picture) — the employee, their team leader, or HR
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/ui.php';
require_once __DIR__ . '/includes/worktime.php';
require_once __DIR__ . '/includes/approvals.php';
require_once __DIR__ . '/includes/attendance_lib.php';
require_once __DIR__ . '/includes/documents_lib.php';

function deny(int $code = 404): void
{
    if ($code === 404) not_found('file');
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    echo $code === 403 ? 'Not allowed.' : 'File not found.';
    exit;
}

if (!session_is_valid()) deny(403);
$user = current_user();
$db = db();
$row = null;
$ownerEmployee = null;

$one = function (string $sql, int $id) use ($db): ?array {
    $stmt = $db->prepare($sql);
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $r = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $r ?: null;
};

if ($id = get_id('doc')) {
    $row = $one('SELECT d.id, d.title, d.file_path, d.company_id, d.employee_id, dc.name AS category, dc.access_level FROM employee_documents d
                 JOIN document_categories dc ON dc.id = d.category_id WHERE d.id = ? AND d.deleted_at IS NULL', $id);
    if ($row) {
        // The category's access level decides (employee / hr / management / restricted) — see includes/documents_lib.php
        if (!doc_can_view($row, $user)) deny(403);
        $download = !empty($_GET['download']);
        audit((int) $row['company_id'], (int) $user['id'], 'employee_documents', (int) $row['id'], $download ? 'downloaded' : 'viewed', []);
    }
} elseif ($id = get_id('photo')) {
    $col = ($_GET['kind'] ?? '') === 'id' ? 'id_photo_path' : 'photo_path';
    $row = $one("SELECT $col AS file_path, company_id, id AS employee_id FROM employees WHERE id = ? AND deleted_at IS NULL", $id);
    if ($row) {
        $mine = $user['employee_id'] && (int) $row['employee_id'] === (int) $user['employee_id'];
        $team = user_can('team.view') && in_array((int) $row['employee_id'], team_employee_ids($user), true);
        if (!$mine && !$team && !user_can('employees.view') && !user_can('attendance.manage')) deny(403);
    }
} elseif ($id = get_id('consent')) {
    $row = $one('SELECT c.signed_file_path AS file_path, e.company_id FROM biometric_consents c JOIN employees e ON e.id = c.employee_id WHERE c.id = ?', $id);
    if ($row && !user_can('employees.view') && !user_can('face.enroll')) deny(403);
} elseif ($id = get_id('contract')) {
    $row = $one('SELECT file_path, company_id, employee_id FROM employment_contracts WHERE id = ?', $id);
    if ($row && !user_can('contracts.manage') && !($user['employee_id'] && (int) $row['employee_id'] === (int) $user['employee_id'])) deny(403);
} elseif ($id = get_id('leave')) {
    $row = $one('SELECT id, attachment_path AS file_path, company_id, employee_id FROM leave_applications WHERE id = ?', $id);
    if ($row && !can_view_request('leave', $row, $user, 'leave.manage')) deny(403);
} elseif ($id = get_id('ot')) {
    $row = $one('SELECT id, attachment_path AS file_path, company_id, employee_id FROM overtime_requests WHERE id = ?', $id);
    if ($row && !can_view_request('overtime', $row, $user, 'overtime.manage')) deny(403);
} elseif ($id = get_id('punch')) {
    $row = $one('SELECT snapshot_path AS file_path, company_id, employee_id FROM attendance_punches WHERE id = ?', $id);
    if ($row && (!$row['employee_id'] || !can_view_attendance((int) $row['employee_id']))) deny(403);
} elseif ($id = get_id('punch_live')) {          // liveness evidence frame of a punch (same people as the selfie)
    $row = $one('SELECT liveness_snapshot_path AS file_path, company_id, employee_id FROM attendance_punches WHERE id = ?', $id);
    if ($row && (!$row['employee_id'] || !can_view_attendance((int) $row['employee_id']))) deny(403);
} elseif ($id = get_id('logo')) {
    $row = $one('SELECT logo_path AS file_path, id AS company_id FROM companies WHERE id = ?', $id);
}

if (!$row || !$row['file_path']) deny();
if (!in_array((int) $row['company_id'], allowed_company_ids(), true)) deny(403);

// The real path must stay inside the storage folder
$base = realpath(STORAGE_PATH);
$file = realpath(rtrim(STORAGE_PATH, '/\\') . '/' . $row['file_path']);
if ($base === false || $file === false || !str_starts_with($file, $base . DIRECTORY_SEPARATOR) || !is_file($file)) deny();

$types = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'pdf' => 'application/pdf'];
$ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
if (!isset($types[$ext])) deny();

header('Content-Type: ' . $types[$ext]);
header('Content-Length: ' . filesize($file));
$dlName = !empty($download) && !empty($row['title']) ? preg_replace('/[^A-Za-z0-9._-]+/', '_', (string) $row['title']) . '.' . pathinfo($file, PATHINFO_EXTENSION) : basename($file);
header('Content-Disposition: ' . (!empty($download) ? 'attachment' : 'inline') . '; filename="' . $dlName . '"');
header('Cache-Control: private, no-store');   // personal files are never kept in a browser or proxy cache
header('X-Content-Type-Options: nosniff');
while (ob_get_level() > 0) ob_end_clean();   // stream the file directly, not through the page filter
readfile($file);
