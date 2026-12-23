<?php
/**
 * audit_trail_lib.php — read-only helpers for the Audit trail page (audit_trail.php), Dec 21, 2026.
 *
 * The system already writes every important action to audit_logs (audit() in includes/auth.php): sign-ins, changes,
 * approvals, views of confidential records, exports, face enrollment, kiosk events. This file only READS that table:
 * nothing here updates or deletes a log entry.
 *
 *  - categories (sign-ins & security / changes / views & exports / face & kiosk) from the event name and record type
 *  - readable labels for events and record types
 *  - values whose name looks secret (password, token, PIN, account number, face data …) are never shown or exported
 *  - scope: the Super Admin sees every entry; others see entries of the companies they may view (and system entries,
 *    such as sign-ins, of users who belong to those companies)
 */
declare(strict_types=1);

const AUDIT_CATEGORIES = [
    'security' => 'Sign-ins & security',
    'changes'  => 'Changes',
    'views'    => 'Views & exports',
    'face'     => 'Face & kiosk',
];

/** Category of an entry, as SQL (fixed text: event names and patterns written here, no request values). */
const AUDIT_CAT_SQL = "(CASE
    WHEN a.event IN ('login','login_failed','logout','login_unlocked','session_ended_by_admin','own_sessions_ended','role_changed',
                     'kiosk_access_changed','edition_changed','face_threshold_changed','legal_updated','legal_restored_default',
                     'companies_changed','fresh_start_reset')
      OR a.event LIKE 'password%' OR a.event LIKE 'two\\_factor%' OR a.event LIKE 'access\\_level%'
      OR a.auditable_type IN ('users','roles','user_sessions','role_permissions','app_settings') THEN 'security'
    WHEN a.event LIKE '%viewed' OR a.event LIKE '%\\_view' OR a.event LIKE '%export%' OR a.event LIKE '%printed' THEN 'views'
    WHEN a.event LIKE 'face%' OR a.event LIKE 'kiosk%' OR a.event IN ('consent_recorded','consent_revoked')
      OR a.auditable_type IN ('face_templates','devices','biometric_consents') THEN 'face'
    ELSE 'changes' END)";

/** Readable names for the events that need more than "snake_case → Sentence". */
const AUDIT_EVENT_LABELS = [
    'login' => 'Signed in', 'logout' => 'Signed out', 'login_failed' => 'Failed sign-in', 'login_unlocked' => 'Sign-in unlocked',
    'session_ended_by_admin' => 'Session ended by admin', 'own_sessions_ended' => 'Signed out other devices',
    'viewed' => 'Viewed', 'list_viewed' => 'Viewed list', 'report_view' => 'Viewed report', 'report_export' => 'Exported report',
    'history_viewed' => 'Viewed history', 'live_map_viewed' => 'Viewed live map', 'register_export' => 'Exported register',
    'face_template_created' => 'Face enrolled', 'face_enroll_rejected' => 'Face enrollment rejected',
    'face_enrollment_rejected' => 'Face enrollment rejected', 'face_punch_refused' => 'Face punch refused',
    'face_reenroll_required' => 'Face re-enrollment required', 'face_audit_fix' => 'Face data fixed',
    'face_batch_reprocess' => 'Face photos processed again', 'face_photos_captured' => 'Face photos captured',
    'face_threshold_changed' => 'Face match setting changed', 'kiosk_registered' => 'Kiosk registered',
    'kiosk_updated' => 'Kiosk updated', 'kiosk_access_changed' => 'Kiosk managers changed',
    'two_factor_reset' => 'Two-step sign-in reset', 'two_factor_policy_changed' => 'Two-step sign-in policy changed',
    'role_changed' => 'Access level changed', 'access_level_saved' => 'Access level saved',
    'access_level_created' => 'Access level created', 'access_level_deleted' => 'Access level deleted',
    'audit_trail_exported' => 'Exported audit trail', 'payslips_printed' => 'Printed payslips',
    'certificate_printed' => 'Printed certificate', 'compensation_set' => 'Compensation set',
];

const AUDIT_TYPE_LABELS = [
    'employees' => 'Employee', 'users' => 'User account', 'employee_documents' => 'Employee document',
    'face_templates' => 'Face template', 'devices' => 'Kiosk / device', 'reports' => 'Report', 'roles' => 'Access level',
    'app_settings' => 'System setting', 'attendance_punches' => 'Time record', 'payroll_runs' => 'Payroll run',
    'disciplinary_cases' => 'Disciplinary case', 'medical_exams' => 'Medical examination', 'audit_logs' => 'Audit trail',
    'leave_applications' => 'Leave application', 'overtime_requests' => 'Overtime request', 'companies' => 'Company',
];

function audit_event_label(string $event): string
{
    return AUDIT_EVENT_LABELS[$event] ?? ucfirst(str_replace('_', ' ', $event));
}

function audit_type_label(string $type): string
{
    if (isset(AUDIT_TYPE_LABELS[$type])) return AUDIT_TYPE_LABELS[$type];
    $t = str_replace('_', ' ', $type);
    $t = preg_replace('/ies$/', 'y', $t) ?? $t;
    $t = preg_replace('/(?<!s)s$/', '', $t) ?? $t;
    return ucfirst($t);
}

/** Names of values that are never shown: secrets, keys, account numbers and face data. */
function audit_secret_key(string $key): bool
{
    return (bool) preg_match('/pass|secret|token|otp|\bpin\b|_pin|pin_|hash|api_?key|private|descriptor|embedding|template_data|account_number|membership_no|session_key|cookie/i', $key);
}

/** Decodes a JSON value column; secret values are replaced, long text is shortened. Returns an array (or [] when empty). */
function audit_values(?string $json): array
{
    if ($json === null || $json === '') return [];
    $v = json_decode($json, true);
    if (!is_array($v)) return ['value' => audit_short(is_scalar($v) ? (string) $v : json_encode($v))];
    $out = [];
    foreach ($v as $k => $val) {
        $k = (string) $k;
        if (audit_secret_key($k)) { $out[$k] = '••• hidden'; continue; }
        if (is_array($val)) {
            $clean = [];
            array_walk_recursive($val, function ($x, $kk) use (&$clean) { $clean[] = audit_secret_key((string) $kk) ? '•••' : $x; });
            $val = count($val) === count($clean) && array_is_list($val) ? implode(', ', array_map(fn ($x) => is_scalar($x) || $x === null ? (string) $x : '…', $clean)) : json_encode(audit_mask_tree($val), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $out[$k] = $val === null ? '—' : audit_short(is_bool($val) ? ($val ? 'yes' : 'no') : (string) $val);
    }
    return $out;
}

function audit_mask_tree(array $a): array
{
    foreach ($a as $k => $v) {
        if (audit_secret_key((string) $k)) $a[$k] = '•••';
        elseif (is_array($v)) $a[$k] = audit_mask_tree($v);
    }
    return $a;
}

function audit_short(string $s, int $max = 240): string
{
    if (str_starts_with($s, 'enc1:')) return '••• encrypted';
    return mb_strlen($s) > $max ? mb_substr($s, 0, $max) . '…' : $s;
}

/** One-line summary of an entry: the first few values, or the reason. */
function audit_summary(array $new, array $old, ?string $reason): string
{
    $parts = [];
    $keys = array_unique(array_merge(array_keys($new), array_keys($old)));
    foreach ($keys as $k) {
        if (count($parts) >= 3) break;
        $o = $old[$k] ?? null;
        $n = $new[$k] ?? null;
        $label = str_replace('_', ' ', (string) $k);
        if ($o !== null && $n !== null && $o !== $n) $parts[] = "$label: " . audit_short((string) $o, 40) . ' → ' . audit_short((string) $n, 40);
        elseif ($n !== null) $parts[] = "$label: " . audit_short((string) $n, 60);
        elseif ($o !== null) $parts[] = "$label was " . audit_short((string) $o, 60);
    }
    $more = count($keys) - count($parts);
    $s = implode(' · ', $parts) . ($more > 0 ? " · +$more more" : '');
    if ($reason !== null && $reason !== '') $s = ($s !== '' ? $s . ' · ' : '') . 'Reason: ' . audit_short($reason, 80);
    return $s;
}

/** Entries the viewer may see (fixed SQL; company ids come from the signed-in user's rights). */
function audit_scope_sql(): string
{
    if (is_super_admin()) return '1 = 1';
    return '(' . company_filter('a.company_id') . ' OR (a.company_id IS NULL AND a.user_id IN (SELECT ur.user_id FROM user_roles ur WHERE '
        . company_filter('ur.company_id') . ')))';
}

/** Link to the record an entry is about, when the system has a page for it. */
function audit_record_link(array $r): ?string
{
    $id = (int) $r['auditable_id'];
    return match ($r['auditable_type']) {
        'employees' => $id ? 'register_employee.php?action=view&id=' . $id : null,
        'users'     => !empty($r['rec_employee_id']) ? 'users.php?action=edit&employee=' . (int) $r['rec_employee_id'] : null,
        'devices'   => 'kiosks.php',
        'payroll_runs' => $id ? 'payroll.php?run=' . $id : null,
        default     => null,
    };
}

/** Adds an index on the date (fast date filters on a large log). Additive only; done once, without locking the table. */
function audit_trail_schema(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $has = db_value("SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'audit_logs'
                           AND index_name = 'idx_audit_logs_created' LIMIT 1");
        if (!$has) db()->query('ALTER TABLE audit_logs ADD INDEX IF NOT EXISTS idx_audit_logs_created (created_at), ALGORITHM=INPLACE, LOCK=NONE');
    } catch (Throwable $e) {
        error_log('audit_trail_schema: ' . $e->getMessage());   // the page still works, only slower on a large log
    }
}
