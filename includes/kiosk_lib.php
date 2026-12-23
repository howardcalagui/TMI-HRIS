<?php
/**
 * Attendance kiosk: one shared screen (tablet, laptop or PC with a camera) where every employee records their time by face.
 *   - HR registers the device once (kiosks.php). The browser then keeps a secret kiosk key in a cookie;
 *     devices.device_uid stores only its SHA-256 hash.
 *   - The kiosk needs no signed-in user. Each request proves the device with the cookie; a custom header
 *     (X-Kiosk) blocks cross-site requests.
 *   - Identify (1:N): the face is compared with every enrolled employee of the company. The best match must be within the
 *     strict rules (face_lib.php) AND clearly better than the second best (KIOSK_MARGIN) in each of KIOSK_FRAMES
 *     consecutive frames, all naming the same person, else the person is asked to try again.
 *   - Punch: a fresh face capture must match the identified employee again (1:1, incl. "nobody else is as close")
 *     before anything is saved.
 */

require_once __DIR__ . '/attendance_lib.php';
require_once __DIR__ . '/face_lib.php';

const KIOSK_COOKIE = 'hris_kiosk';
const KIOSK_MARGIN = 0.10;          // best match must beat the second best by this distance (strict since Dec 2026; was 0.06)
const KIOSK_FRAMES = 3;             // consecutive camera frames that must all name the same person
const KIOSK_TOKEN_TTL = 90;         // seconds between "identified" and "confirmed"

function kiosk_secure(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

/** The registered, active kiosk this browser belongs to (with its work location), or null. */
function kiosk_device(): ?array
{
    $key = (string) ($_COOKIE[KIOSK_COOKIE] ?? '');
    if (!preg_match('/^[a-f0-9]{48}$/', $key)) return null;
    $hash = hash('sha256', $key);
    $stmt = db()->prepare("SELECT d.*, wl.name AS site_name, wl.latitude, wl.longitude, wl.geofence_radius_m, c.name AS company_name, c.logo_path
                           FROM devices d LEFT JOIN work_locations wl ON wl.id = d.work_location_id JOIN companies c ON c.id = d.company_id
                           WHERE d.device_uid = ? AND d.device_type = 'kiosk' AND d.is_active = 1");
    $stmt->bind_param('s', $hash);
    $stmt->execute();
    $d = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $d ?: null;
}

/** Creates a kiosk device and gives this browser its key. Returns the device id. */
function kiosk_register(int $companyId, string $name, ?int $locationId): int
{
    $key = bin2hex(random_bytes(24));
    $hash = hash('sha256', $key);
    $stmt = db()->prepare("INSERT INTO devices (company_id, device_uid, name, device_type, work_location_id, is_active, last_seen_at) VALUES (?, ?, ?, 'kiosk', ?, 1, NOW())");
    $stmt->bind_param('issi', $companyId, $hash, $name, $locationId);
    $stmt->execute();
    $id = (int) db()->insert_id;
    $stmt->close();
    setcookie(KIOSK_COOKIE, $key, ['expires' => time() + 5 * 365 * 86400, 'path' => '/', 'secure' => kiosk_secure(), 'httponly' => true, 'samesite' => 'Strict']);
    $_COOKIE[KIOSK_COOKIE] = $key;
    return $id;
}

function kiosk_forget_cookie(): void
{
    setcookie(KIOSK_COOKIE, '', ['expires' => time() - 3600, 'path' => '/', 'secure' => kiosk_secure(), 'httponly' => true, 'samesite' => 'Strict']);
}

function kiosk_seen(int $deviceId): void
{
    db()->query("UPDATE devices SET last_seen_at = NOW() WHERE id = $deviceId AND (last_seen_at IS NULL OR last_seen_at < NOW() - INTERVAL 1 MINUTE)");
}

/** Short-lived proof that this device identified this employee: "employeeId.time.signature". */
function kiosk_token(int $deviceId, int $employeeId, ?int $time = null): string
{
    $time ??= time();
    return $employeeId . '.' . $time . '.' . hash_hmac('sha256', "kiosk|$deviceId|$employeeId|$time", face_key());
}

/** Employee id of a valid token, else null. */
function kiosk_token_employee(int $deviceId, string $token): ?int
{
    if (!preg_match('/^(\d+)\.(\d+)\.([a-f0-9]{64})$/', $token, $m)) return null;
    [$all, $eid, $t] = $m;
    if (time() - (int) $t > KIOSK_TOKEN_TTL || (int) $t > time() + 5) return null;
    return hash_equals(kiosk_token($deviceId, (int) $eid, (int) $t), $token) ? (int) $eid : null;
}

/** The work site a kiosk punch is recorded at (the device's location, or just its name). */
function kiosk_site(array $dev): array
{
    return $dev['work_location_id'] ? ['id' => (int) $dev['work_location_id'], 'name' => $dev['site_name'], 'geofence_radius_m' => $dev['geofence_radius_m']]
                                     : ['id' => null, 'name' => $dev['name']];
}

/** What the kiosk shows about an employee after identification. */
function kiosk_person(array $emp, array $ses): array
{
    $last = $ses['last'];
    $steps = [];
    foreach ($ses['allowed'] as $s) $steps[] = ['step' => $s, 'label' => att_step_label($s, $last), 'dir' => ATT_STEPS[$s]['dir'], 'optional' => $s === 5];
    $today = [];
    foreach ($ses['punches'] as $s => $p) $today[] = ['short' => ATT_STEPS[$s]['short'], 'time' => date('g:i A', strtotime($p['punched_at']))];
    $c = $ses['calc'];
    return [
        'id' => (int) $emp['id'], 'name' => $emp['first_name'] . ' ' . $emp['last_name'], 'first_name' => $emp['first_name'],
        'employee_no' => $emp['employee_no'], 'initial' => initial_letter($emp['first_name']), 'has_photo' => !empty($emp['photo_path']),
        'schedule' => att_schedule_text($ses['schedule']), 'state' => ATT_STATES[$ses['state']][0], 'steps' => $steps, 'today' => $today,
        'total' => fmt_minutes($c['total']), 'late' => $c['late'] ? fmt_minutes($c['late']) : null,
    ];
}

// ------------------------------------------------------------------------------------------------ Kiosk devices page (Dec 2026)

const KIOSK_ONLINE_MIN = 5;          // "Online" when the kiosk was heard from within this many minutes (heartbeat every 2)
const KIOSK_ACCESS_LOCKED = ['super_admin', 'hr_head'];   // always manage kiosks; cannot be switched off (no lock-out)

/** Who may change which access levels manage kiosks: the Super Admin (Owner) and the HR Supervisor. */
function kiosk_access_editor(): bool
{
    $u = current_user();
    return $u && (is_super_admin() || in_array('hr_head', $u['roles'], true));
}

/** [role code => ['label', 'on' => bool, 'locked' => bool, 'users' => int]] for every access level. */
function kiosk_access_matrix(): array
{
    require_once __DIR__ . '/access_lib.php';
    $on = array_flip(array_column(db_rows("SELECT r.name FROM role_permissions rp JOIN roles r ON r.id = rp.role_id
                                           JOIN permissions p ON p.id = rp.permission_id WHERE p.name = 'kiosk.manage'"), 'name'));
    $out = [];
    foreach (role_labels() as $code => $label) {
        $locked = in_array($code, KIOSK_ACCESS_LOCKED, true);
        $out[$code] = ['label' => $label, 'on' => $locked || isset($on[$code]), 'locked' => $locked, 'users' => role_user_count($code)];
    }
    return $out;
}

/**
 * Grants or removes only the "Kiosk devices" permission (kiosk.manage) per access level; every other permission of the
 * level stays as it is. Super Admin and HR Supervisor always keep it. Returns [added labels, removed labels].
 */
function kiosk_access_save(array $wanted, int $userId, int $companyId): array
{
    $matrix = kiosk_access_matrix();
    $pid = (int) db_value("SELECT id FROM permissions WHERE name = 'kiosk.manage'");
    if (!$pid) throw new RuntimeException('The kiosk permission is missing. Open Users once as the Super Admin.');
    $added = $removed = [];
    foreach ($matrix as $code => $m) {
        if ($code === 'super_admin') continue;                              // has every permission anyway
        $rid = (int) db_value('SELECT id FROM roles WHERE name = ?', [$code]);
        if (!$rid) continue;
        $has = (bool) db_value('SELECT 1 FROM role_permissions WHERE role_id = ? AND permission_id = ?', [$rid, $pid]);
        $want = $m['locked'] || in_array($code, $wanted, true);
        if ($want && !$has) {
            db_exec('INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES (?, ?)', [$rid, $pid]);
            $added[] = $m['label'];
        } elseif (!$want && $has) {
            db_exec('DELETE FROM role_permissions WHERE role_id = ? AND permission_id = ?', [$rid, $pid]);   // this one grant only
            $removed[] = $m['label'];
        }
    }
    if ($added || $removed) {
        if (function_exists('access_bump')) access_bump();                 // signed-in users reload their access
        audit($companyId ?: null, $userId, 'roles', 0, 'kiosk_access_changed', ['granted' => $added, 'removed' => $removed]);
    }
    return [$added, $removed];
}

/** ['key' => online|offline|never|disabled, 'label', 'chip'] */
function kiosk_status(array $d): array
{
    if (!(int) $d['is_active']) return ['key' => 'disabled', 'label' => 'Disabled', 'chip' => 'chip--muted'];
    if (!$d['last_seen_at']) return ['key' => 'never', 'label' => 'Not opened yet', 'chip' => 'chip--consent'];
    $mins = (time() - strtotime((string) $d['last_seen_at'])) / 60;
    return $mins <= KIOSK_ONLINE_MIN ? ['key' => 'online', 'label' => 'Online', 'chip' => 'chip--enrolled']
                                     : ['key' => 'offline', 'label' => 'Offline', 'chip' => 'chip--deleted'];
}

/** Renames a kiosk or moves it to another work site (its punches stay as they were recorded). */
function kiosk_update(int $id, string $name, ?int $locationId, int $userId): void
{
    $old = db_row("SELECT id, company_id, name, work_location_id FROM devices WHERE id = ? AND device_type = 'kiosk'", [$id]);
    if (!$old) return;
    db_exec("UPDATE devices SET name = ?, work_location_id = ? WHERE id = ? AND device_type = 'kiosk'", [$name, $locationId, $id]);
    audit((int) $old['company_id'], $userId, 'devices', $id, 'kiosk_updated',
          ['before' => ['name' => $old['name'], 'work_location_id' => $old['work_location_id']], 'after' => ['name' => $name, 'work_location_id' => $locationId]]);
}
