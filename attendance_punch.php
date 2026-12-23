<?php
/**
 * attendance_punch.php — POST (multipart): one step of the daily time cycle, with a selfie.
 *   csrf_token, step (1–6, must be an allowed step: the next one, or 3 to start an afternoon half day), photo (JPEG from the camera), lat, lng, accuracy (meters, optional),
 *   face (JSON from assets/face.js: {descriptor[128], score, faces} or {error}), client_uuid (one per attempt), device_time
 * Answers JSON: {ok, message, step, next, punch:{time, status, location, accuracy, reasons, face}}
 * Face: when the employee has a template, the selfie must match it under the strict rules (face_lib.php); a mismatch is
 * refused (default) — or saved but flagged for HR when FACE_BLOCK_MISMATCH is false in config.php.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/ui.php';
require_once __DIR__ . '/includes/worktime.php';
require_once __DIR__ . '/includes/attendance_lib.php';
require_once __DIR__ . '/includes/face_lib.php';
require_once __DIR__ . '/includes/liveness_lib.php';

const SELFIE_MAX_BYTES = 3 * 1024 * 1024;

$user = require_login_json();
ensure_permissions();
require_permission('self.attendance', true);
liveness_schema();
// Liveness challenge for the next clock-in (chosen by the server; one use; expires in LIVENESS_TTL seconds)
if ($_SERVER['REQUEST_METHOD'] === 'GET' && !empty($_GET['liveness'])) {
    if (!liveness_enabled() || !$user['employee_id']) json_response(['ok' => true, 'mode' => 'off']);
    if (!rate_limit('liveness:' . (int) $user['id'], 20, 60)) json_response(['ok' => false, 'message' => 'Too many attempts. Wait a minute.'], 429);
    json_response(['ok' => true, 'mode' => LIVENESS_MODE] + liveness_issue((int) $user['employee_id']));
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['ok' => false, 'message' => 'Use POST.'], 405);
if (!csrf_valid($_POST['csrf_token'] ?? null)) json_response(['ok' => false, 'message' => 'The page expired. Reload it and try again.'], 419);
if (!rate_limit('punch:' . (int) $user['id'], 10, 60)) json_response(['ok' => false, 'message' => 'Too many attempts. Wait a minute.'], 429);

$emp = $user['employee_id'] ? att_employee((int) $user['employee_id']) : null;
if (!$emp) json_response(['ok' => false, 'message' => 'Your account is not linked to an employee record. Ask HR.'], 422);
if (!in_array($emp['employment_status'], ['active', 'on_leave'], true)) json_response(['ok' => false, 'message' => 'Only active employees can check in.'], 422);

$step = (int) ($_POST['step'] ?? 0);
if (!isset(ATT_STEPS[$step])) json_response(['ok' => false, 'message' => 'Unknown action.'], 422);

$uuid = strtolower(trim((string) ($_POST['client_uuid'] ?? '')));
if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $uuid)) json_response(['ok' => false, 'message' => 'Missing request id. Reload the page.'], 422);
$stmt = db()->prepare('SELECT punch_type, punched_at, status FROM attendance_punches WHERE client_uuid = ?');
$stmt->bind_param('s', $uuid);
$stmt->execute();
$dup = $stmt->get_result()->fetch_assoc();
$stmt->close();
if ($dup) json_response(['ok' => true, 'duplicate' => true, 'message' => 'Already saved.', 'next' => att_session($emp)['next'],
                         'punch' => ['time' => date('g:i:s A', strtotime($dup['punched_at'])), 'status' => $dup['status']]]);

// The cycle: steps happen in order (1 AM in, 2 AM out, 3 PM in, 4 PM out, then optional 5 OT in, 6 OT out)
$ses = att_session($emp);
if ($why = att_check_step($ses, $step)) json_response(['ok' => false, 'message' => $why, 'next' => $ses['next']], 409);

// Selfie: required, must really be a JPEG/PNG image
$f = $_FILES['photo'] ?? null;
if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) json_response(['ok' => false, 'message' => 'Take a selfie first.'], 422);
if ($f['size'] > SELFIE_MAX_BYTES) json_response(['ok' => false, 'message' => 'The photo is too large.'], 422);
$info = @getimagesize($f['tmp_name']);
if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true) || $info[0] < 160 || $info[1] < 120) json_response(['ok' => false, 'message' => 'The selfie could not be read. Try again.'], 422);
$ext = $info[2] === IMAGETYPE_PNG ? 'png' : 'jpg';

// GPS (optional: no GPS is saved but flagged)
$num = function (string $k, float $min, float $max): ?float {
    $v = $_POST[$k] ?? '';
    return (is_numeric($v) && (float) $v >= $min && (float) $v <= $max) ? (float) $v : null;
};
$lat = $num('lat', -90, 90);
$lng = $num('lng', -180, 180);
if ($lat === null || $lng === null) { $lat = null; $lng = null; }
$acc = $lat !== null ? $num('accuracy', 0, 100000) : null;
$deviceTime = null;
if (!empty($_POST['device_time']) && ($t = strtotime((string) $_POST['device_time'])) !== false) $deviceTime = date('Y-m-d H:i:s', $t);

// Face check against the enrolled template (1:1). Not enrolled = selfie kept for manual review.
$fin = json_decode((string) ($_POST['face'] ?? ''), true);
$face = face_verify_punch((int) $emp['id'], is_array($fin) ? ($fin['descriptor'] ?? null) : null);
if ($face['result'] !== 'verified' && $face['result'] !== 'manual' && (!defined('FACE_BLOCK_MISMATCH') || FACE_BLOCK_MISMATCH)) {
    audit((int) $emp['company_id'], (int) $user['id'], 'employees', (int) $emp['id'], 'face_punch_refused', ['result' => $face['result'], 'reason' => $face['reason']]);
    json_response(['ok' => false, 'message' => $face['label'] . '. Face the camera in good light and try again.'], 422);
}

// Liveness (anti-photo): only when the face check applies (the employee has a face template)
$live = $face['result'] === 'manual' ? ['result' => 'off', 'score' => null, 'reason' => null] : liveness_verify((int) $emp['id'], (string) ($_POST['liveness'] ?? ''));
if (LIVENESS_MODE === 'block' && in_array($live['result'], ['failed', 'missing'], true)) {
    json_response(['ok' => false, 'message' => 'We could not confirm a live face. Follow the on-screen instruction and try again.'], 422);
}
$lf = $_FILES['live_frame'] ?? null;          // evidence frame from the moment of the challenge (optional)
$liveExt = null;
if ($lf && ($lf['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && $lf['size'] <= 1024 * 1024 && $live['result'] !== 'off') {
    $li = @getimagesize($lf['tmp_name']);
    if ($li && $li[2] === IMAGETYPE_JPEG && $li[0] >= 120 && $li[1] >= 90) $liveExt = 'jpg';
}

$now = date('Y-m-d H:i:s');   // server time is the official time
$dir = rtrim(STORAGE_PATH, '/\\') . '/attendance/' . (int) $emp['id'] . '/' . date('Y-m');
$rel = 'attendance/' . (int) $emp['id'] . '/' . date('Y-m') . '/' . ATT_STEPS[$step]['key'] . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
$db = db();
try {
    if (!is_dir($dir) && !mkdir($dir, 0750, true)) throw new RuntimeException('Cannot create storage/attendance.');
    if (!move_uploaded_file($f['tmp_name'], rtrim(STORAGE_PATH, '/\\') . '/' . $rel)) throw new RuntimeException('Could not save the selfie.');
    $relLive = null;
    if ($liveExt) { $relLive = preg_replace('/\.(jpg|png)$/', '_live.jpg', $rel); if (!move_uploaded_file($lf['tmp_name'], rtrim(STORAGE_PATH, '/\\') . '/' . $relLive)) $relLive = null; }
    $db->begin_transaction();
    $p = att_save_punch($emp, ['step' => $step, 'at' => $now, 'lat' => $lat, 'lng' => $lng, 'accuracy' => $acc, 'snapshot' => $rel,
                               'client_uuid' => $uuid, 'device_time' => $deviceTime, 'face' => $face, 'session' => $ses, 'liveness' => $live + ['evidence' => $relLive]]);
    $db->commit();
} catch (Throwable $ex) {
    try { $db->rollback(); } catch (Throwable $ignored) {}
    @unlink(rtrim(STORAGE_PATH, '/\\') . '/' . $rel);
    if (!empty($relLive)) @unlink(rtrim(STORAGE_PATH, '/\\') . '/' . $relLive);
    json_response(['ok' => false, 'message' => DEBUG ? 'Not saved: ' . $ex->getMessage() : 'Not saved. Try again.'], 500);
}

$after = att_session($emp);
$msg = att_punch_message($step, $ses['last'], $now, $after);
if ($p['status'] === 'flagged') $msg .= ' Flagged for review: ' . implode(', ', $p['reasons']) . '.';
json_response(['ok' => true, 'message' => $msg, 'step' => $step, 'next' => $after['next'],
               'punch' => ['id' => $p['id'], 'time' => date('H:i:s', strtotime($now)), 'status' => $p['status'], 'location' => $p['location'],
                           'accuracy' => $acc !== null ? round($acc) : null, 'reasons' => $p['reasons'], 'face' => $face['label'], 'face_result' => $face['result'], 'liveness' => $live['result']]]);
