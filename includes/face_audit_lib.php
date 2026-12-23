<?php
declare(strict_types=1);

/**
 * Face data audit — checks the face enrollments already in the database and fixes the safe problems.
 * Used by Face service → "Enrollment data audit" and by tools/face_audit.php (command line).
 *
 * Each check returns: ['code', 'severity' (bad|warn|info), 'title', 'detail', 'rows' => [[employee_id, employee_no, name, note], …],
 *                      'fix' => text of what the fix does | null, 'safe' => bool (part of "Fix all safe problems")].
 * Fixes never delete data: templates are switched off (is_active = 0), company ids corrected, stuck photo batches
 * marked rejected. Every fix is written to audit_logs (face_audit_fix).
 */

require_once __DIR__ . '/face_lib.php';

const FACE_AUDIT_STALE_DAYS = 3;       // enrollment photos waiting longer than this in Face service
const FACE_AUDIT_PUNCH_DAYS = 30;      // punch history window for the "often not recognized" check

function face_audit_name(array $r): string
{
    return trim(($r['last_name'] ?? '') . ', ' . ($r['first_name'] ?? ''), ', ') ?: ('Employee #' . ($r['employee_id'] ?? '?'));
}

/** Runs every check. $companyIds limits it to the companies the user manages. */
function face_data_audit(array $companyIds): array
{
    face_schema();
    $companyIds = array_values(array_map('intval', $companyIds ?: [0]));
    $phList = db_in(count($companyIds));
    $checks = [];
    $row = fn (array $r, string $note) => [(int) $r['employee_id'], (string) ($r['employee_no'] ?? ''), face_audit_name($r), $note];

    // All active templates with their employee (LEFT JOIN: catches templates whose employee row is gone)
    $tpls = db_rows("SELECT t.id, t.employee_id, t.company_id, t.model_name, t.embedding, t.samples, t.quality_score, t.created_at,
                            e.employee_no, e.first_name, e.last_name, e.company_id AS emp_company, e.deleted_at, e.separation_date, e.employment_status
                     FROM face_templates t LEFT JOIN employees e ON e.id = t.employee_id
                     WHERE t.is_active = 1 AND (t.company_id IN ($phList) OR e.company_id IN ($phList)) ORDER BY e.last_name, e.first_name, t.id DESC",
                    array_merge($companyIds, $companyIds));

    // 1. Cannot be decrypted: storage/.face_key (or FACE_TEMPLATE_KEY) differs from the one used at enrollment
    $bad = [];
    $tpls1 = array_values(array_filter($tpls, fn ($t) => $t['model_name'] === FACE_MODEL));
    foreach ($tpls1 as $t) if (face_decrypt((string) $t['embedding']) === null) $bad[] = $row($t, 'template #' . $t['id'] . ' from ' . substr((string) $t['created_at'], 0, 10));
    $all = count($tpls1);
    $checks[] = ['code' => 'undecryptable', 'severity' => 'bad', 'rows' => $bad, 'safe' => false,
        'title' => 'Face templates that cannot be read (wrong encryption key)',
        'detail' => $bad && count($bad) === $all
            ? 'NONE of the ' . $all . ' templates can be read. The key file storage/.face_key on this server is not the one they were made with '
              . '(new install, storage folder replaced, or database copied from another server). Copy the original storage/.face_key back — then everything works again. '
              . 'Only if the original key is lost: use the fix, and everyone registers again.'
            : 'These employees cannot be recognized (they show as "Not enrolled"). Usually their template was copied from another server. Fix: turn them off so they register again.',
        'fix' => 'Turn off these templates (employees register again)'];

    // 2. More than one active template for the same employee (only the newest is used)
    $seen = [];
    $multi = [];
    foreach ($tpls as $t) {
        $e = (int) $t['employee_id'];
        if (isset($seen[$e])) $multi[$e] = $row($t, 'older template #' . $t['id'] . ' still active');
        $seen[$e] = true;
    }
    $checks[] = ['code' => 'multiple_active', 'severity' => 'warn', 'rows' => array_values($multi), 'safe' => true,
        'title' => 'Employees with more than one active template',
        'detail' => 'Only the newest is used; the older ones clutter the identification at the kiosk.',
        'fix' => 'Keep only the newest template per employee'];

    // 3. Employee deleted or separated, but the face template is still active
    $today = date('Y-m-d');
    $sep = [];
    $sepSeen = [];
    foreach ($tpls as $t) {
        if (isset($sepSeen[(int) $t['employee_id']])) continue;
        $sepSeen[(int) $t['employee_id']] = true;
        if ($t['employee_no'] === null) $sep[] = [(int) $t['employee_id'], '', 'Employee #' . $t['employee_id'], 'employee record no longer exists'];
        elseif ($t['deleted_at'] !== null) $sep[] = $row($t, 'employee record deleted ' . substr((string) $t['deleted_at'], 0, 10));
        elseif ($t['separation_date'] !== null && $t['separation_date'] <= $today) $sep[] = $row($t, 'separated ' . $t['separation_date']);
        elseif (in_array(strtolower((string) $t['employment_status']), ['resigned', 'terminated', 'separated', 'inactive', 'retired', 'end_of_contract'], true)) $sep[] = $row($t, 'status: ' . $t['employment_status']);
    }
    $checks[] = ['code' => 'separated', 'severity' => 'bad', 'rows' => $sep, 'safe' => true,
        'title' => 'Face still active for deleted or separated employees',
        'detail' => 'A former employee could still be recognized at the kiosk, and their face could be confused with someone else\'s.',
        'fix' => 'Turn off their face templates'];

    // 4. Template saved under another company than the employee (the kiosk searches per company: never found)
    $cm = [];
    foreach ($tpls as $t) if ($t['emp_company'] !== null && (int) $t['emp_company'] !== (int) $t['company_id']) $cm[(int) $t['employee_id']] = $row($t, 'template company ' . $t['company_id'] . ', employee company ' . $t['emp_company']);
    $checks[] = ['code' => 'company_mismatch', 'severity' => 'bad', 'rows' => array_values($cm), 'safe' => true,
        'title' => 'Template filed under the wrong company',
        'detail' => 'The kiosk and the "nobody else as close" check search per company, so these employees are not recognized or not compared with their colleagues.',
        'fix' => 'Move the template to the employee\'s company'];

    // 5. Made with another face model (ignored by the system)
    $wm = [];
    foreach ($tpls as $t) if ($t['model_name'] !== FACE_MODEL) $wm[] = $row($t, 'model ' . $t['model_name']);
    $checks[] = ['code' => 'wrong_model', 'severity' => 'warn', 'rows' => $wm, 'safe' => true,
        'title' => 'Templates from another face model',
        'detail' => 'They are ignored, so the employee appears enrolled but is never recognized.',
        'fix' => 'Turn them off (employees register again)'];

    // 6. No valid biometric consent (Data Privacy Act): consent missing or revoked
    $noc = [];
    $consented = array_flip(array_map('intval', array_column(db_rows('SELECT DISTINCT employee_id FROM biometric_consents WHERE consented = 1 AND revoked_at IS NULL'), 'employee_id')));
    foreach ($tpls as $t) if ($t['employee_no'] !== null && !isset($consented[(int) $t['employee_id']])) $noc[(int) $t['employee_id']] = $row($t, 'no signed consent, or consent revoked');
    $noc = array_values($noc);
    $checks[] = ['code' => 'no_consent', 'severity' => 'warn', 'rows' => $noc, 'safe' => false,
        'title' => 'Face enrolled without a valid biometric consent',
        'detail' => 'Record the signed consent in the employee profile, or turn the face off if the employee revoked it.',
        'fix' => 'Turn off their face templates'];

    // 7–9. Strict-check results (only readable templates of this model)
    $check = face_enrollment_check($companyIds);
    $legacy = $clash = $weak = $similar = [];
    foreach ($check as $c) {
        $r = ['employee_id' => $c['employee_id'], 'employee_no' => $c['employee_no'], 'first_name' => $c['first_name'], 'last_name' => $c['last_name']];
        if ($c['status'] === 'clash') $clash[] = $row($r, implode('; ', $c['issues']));
        elseif ($c['status'] === 'similar') $similar[] = $row($r, implode('; ', $c['issues']));
        if (!$c['samples']) $legacy[] = $row($r, 'registered ' . substr((string) $c['created_at'], 0, 10));
        elseif ($c['status'] === 'reenroll') $weak[] = $row($r, implode('; ', $c['issues']));
    }
    $checks[] = ['code' => 'clash', 'severity' => 'bad', 'rows' => $clash, 'safe' => false,
        'title' => 'Faces recognized as another employee',
        'detail' => 'Most of this person\'s photos are taken for someone else (or the same person is registered under two records). '
                  . 'Open both in Face service, compare the photos, then register both again in good light — or remove the duplicate record.',
        'fix' => 'Turn off these templates (they register again)'];
    $checks[] = ['code' => 'legacy', 'severity' => 'warn', 'rows' => $legacy, 'safe' => false,
        'title' => 'Old registrations (before Dec 7) — photos not kept for the strict check',
        'detail' => 'They still work with a stricter distance, but are weaker against look-alikes. Register them again (5 angles) when convenient, starting with anyone involved in a wrong match.',
        'fix' => 'Turn off these templates now (punches are kept for HR review until they register)'];
    $checks[] = ['code' => 'weak', 'severity' => 'warn', 'rows' => $weak, 'safe' => false,
        'title' => 'Weak registrations (poor photos)',
        'detail' => 'Few photos pass against their own template, or the template quality is low. Expect retries; register again in good, even light.',
        'fix' => 'Turn off these templates (they register again)'];
    $checks[] = ['code' => 'similar', 'severity' => 'info', 'rows' => $similar, 'safe' => false,
        'title' => 'Look-alikes (working, watch their punches)',
        'detail' => 'At check-in each must be clearly closer to their own face, so a retry may sometimes be needed. Extra photo rounds help.',
        'fix' => null];

    // 10. Often not recognized at punch in the last 30 days (bad template, or someone else using the account)
    $since = date('Y-m-d H:i:s', time() - FACE_AUDIT_PUNCH_DAYS * 86400);
    $pr = db_rows("SELECT p.employee_id, e.employee_no, e.first_name, e.last_name,
                          SUM(p.verification_result = 'verified') AS ok_n, SUM(p.verification_result IN ('no_match', 'no_face')) AS bad_n
                   FROM attendance_punches p JOIN employees e ON e.id = p.employee_id
                   WHERE p.punched_at >= ? AND p.company_id IN ($phList) GROUP BY p.employee_id, e.employee_no, e.first_name, e.last_name
                   HAVING bad_n >= 3 AND bad_n >= 0.3 * (ok_n + bad_n) ORDER BY bad_n DESC", array_merge([$since], $companyIds));
    $checks[] = ['code' => 'punch_failures', 'severity' => 'warn', 'safe' => false,
        'rows' => array_map(fn ($r) => $row($r, $r['bad_n'] . ' not recognized vs ' . $r['ok_n'] . ' verified'), $pr),
        'title' => 'Often not recognized at clock-in (last ' . FACE_AUDIT_PUNCH_DAYS . ' days)',
        'detail' => 'Usually a weak registration — register again in good light. Check the kept selfies too: a different person may be using the account.',
        'fix' => null];

    // 11. Enrollment photos waiting in Face service too long, or whose files are missing
    $cat = FACE_DOC_CATEGORY;
    $pend = db_rows("SELECT d.id, d.employee_id, d.file_path, d.created_at, e.employee_no, e.first_name, e.last_name
                     FROM employee_documents d JOIN document_categories c ON c.id = d.category_id JOIN employees e ON e.id = d.employee_id
                     WHERE c.name = ? AND d.status = 'for_verification' AND d.deleted_at IS NULL AND d.company_id IN ($phList) ORDER BY d.employee_id, d.id",
                    array_merge([$cat], $companyIds));
    $stale = $missing = [];
    $base = rtrim(STORAGE_PATH, '/\\') . '/';
    foreach ($pend as $p) {
        $e = (int) $p['employee_id'];
        if (!is_file($base . ltrim((string) $p['file_path'], '/\\'))) $missing[$e] = $row($p, 'photo file missing on the server');
        elseif (strtotime((string) $p['created_at']) < time() - FACE_AUDIT_STALE_DAYS * 86400) $stale[$e] = $row($p, 'waiting since ' . substr((string) $p['created_at'], 0, 10));
    }
    $checks[] = ['code' => 'pending_missing', 'severity' => 'bad', 'rows' => array_values($missing), 'safe' => true,
        'title' => 'Waiting registrations whose photo files are missing',
        'detail' => 'They can never be processed (files deleted or the storage folder was replaced). The employee must register again.',
        'fix' => 'Close these batches (marked rejected) so they can register again'];
    $checks[] = ['code' => 'pending_stale', 'severity' => 'info', 'rows' => array_values(array_diff_key($stale, $missing)), 'safe' => false,
        'title' => 'Registrations waiting more than ' . FACE_AUDIT_STALE_DAYS . ' days',
        'detail' => 'Open Face service and click Process all — until then these employees cannot use face check-in.',
        'fix' => null];

    // 12. Consent signed but no face at all (information)
    $none = db_rows("SELECT e.id AS employee_id, e.employee_no, e.first_name, e.last_name FROM employees e
                     JOIN biometric_consents b ON b.employee_id = e.id AND b.consented = 1 AND b.revoked_at IS NULL
                     WHERE e.deleted_at IS NULL AND e.company_id IN ($phList) AND (e.separation_date IS NULL OR e.separation_date > CURDATE())
                       AND NOT EXISTS (SELECT 1 FROM face_templates t WHERE t.employee_id = e.id AND t.is_active = 1)
                     GROUP BY e.id, e.employee_no, e.first_name, e.last_name ORDER BY e.last_name", $companyIds);
    $checks[] = ['code' => 'not_enrolled', 'severity' => 'info', 'rows' => array_map(fn ($r) => $row($r, 'consent signed, no face registered'), $none), 'safe' => false,
        'title' => 'Consent signed but not registered yet', 'detail' => 'Their punches are kept as selfies for HR review until they register.', 'fix' => null];

    return $checks;
}

/** Applies one fix. Returns the number of records changed. */
function face_data_fix(string $code, array $companyIds, int $userId): int
{
    $checks = array_column(face_data_audit($companyIds), null, 'code');
    if (!isset($checks[$code]) || $checks[$code]['fix'] === null || !$checks[$code]['rows']) return 0;
    $ids = array_values(array_unique(array_map(fn ($r) => (int) $r[0], $checks[$code]['rows'])));
    $phList = db_in(count($ids));
    $cid = (int) ($companyIds[0] ?? 0);
    $n = 0;
    switch ($code) {
        case 'multiple_active':
            foreach ($ids as $e) {
                $keep = (int) db_value('SELECT MAX(id) FROM face_templates WHERE employee_id = ? AND is_active = 1', [$e]);
                $n += db_exec('UPDATE face_templates SET is_active = 0 WHERE employee_id = ? AND is_active = 1 AND id <> ?', [$e, $keep]);
            }
            break;
        case 'company_mismatch':
            $n = db_exec("UPDATE face_templates t JOIN employees e ON e.id = t.employee_id SET t.company_id = e.company_id
                          WHERE t.is_active = 1 AND t.company_id <> e.company_id AND t.employee_id IN ($phList)", $ids);
            break;
        case 'wrong_model':
            $n = db_exec("UPDATE face_templates SET is_active = 0 WHERE is_active = 1 AND model_name <> ? AND employee_id IN ($phList)", array_merge([FACE_MODEL], $ids));
            break;
        case 'pending_missing':
            $n = db_exec("UPDATE employee_documents d JOIN document_categories c ON c.id = d.category_id
                          SET d.status = 'rejected', d.remarks = JSON_SET(COALESCE(IF(JSON_VALID(d.remarks), d.remarks, NULL), '{}'), '$.face_result', 'Not used: photo files missing (face data audit)')
                          WHERE c.name = ? AND d.status = 'for_verification' AND d.deleted_at IS NULL AND d.employee_id IN ($phList)", array_merge([FACE_DOC_CATEGORY], $ids));
            break;
        case 'undecryptable':
            // Only the templates that cannot be read; readable ones of the same employee stay
            foreach (db_rows("SELECT id, embedding FROM face_templates WHERE is_active = 1 AND employee_id IN ($phList)", $ids) as $t) {
                if (face_decrypt((string) $t['embedding']) === null) $n += db_exec('UPDATE face_templates SET is_active = 0 WHERE id = ?', [(int) $t['id']]);
            }
            break;
        default:   // separated, no_consent, clash, legacy, weak: switch the templates off
            $n = db_exec("UPDATE face_templates SET is_active = 0 WHERE is_active = 1 AND employee_id IN ($phList)", $ids);
    }
    audit($cid ?: null, $userId ?: null, 'face_templates', 0, 'face_audit_fix', ['check' => $code, 'employees' => $ids, 'changed' => $n]);
    return $n;
}

/** The checks included in "Fix all safe problems". */
function face_data_safe_codes(): array
{
    return ['multiple_active', 'separated', 'company_mismatch', 'wrong_model', 'pending_missing'];
}
