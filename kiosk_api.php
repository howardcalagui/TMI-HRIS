<?php
/**
 * kiosk_api.php — the attendance kiosk's server side (no signed-in user; the device proves itself with its kiosk cookie).
 *   POST ?action=identify   JSON {descriptor[128]}            → who is in front of the camera, and their next step
 *   POST ?action=punch      multipart token, step, photo, face → saves the step after a fresh 1:1 face check
 *   GET  ?action=photo&t=…  the identified employee's profile picture (token-bound)
 * Every request needs the header X-Kiosk: 1 (browsers cannot send it cross-site without permission).
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/kiosk_lib.php';
require_once __DIR__ . '/includes/liveness_lib.php';
liveness_schema();

const KIOSK_SELFIE_MAX = 3 * 1024 * 1024;

$action = (string) ($_GET['action'] ?? '');
if (($_SERVER['HTTP_X_KIOSK'] ?? '') !== '1') json_response(['ok' => false, 'message' => 'Not allowed.'], 403);
$dev = kiosk_device();
if (!$dev) json_response(['ok' => false, 'code' => 'unregistered', 'message' => 'This device is not registered as a kiosk. HR: sign in and open Kiosk devices.'], 401);
kiosk_seen((int) $dev['id']);
if (!rate_limit('kiosk:' . (int) $dev['id'], 90, 60)) json_response(['ok' => false, 'code' => 'busy', 'message' => 'Too many requests. Please wait a moment.'], 429);
$cid = (int) $dev['company_id'];

/** Active employee of the kiosk's company, else null. */
function kiosk_employee(int $id, int $cid): ?array
{
    $e = att_employee($id);
    return ($e && (int) $e['company_id'] === $cid && in_array($e['employment_status'], ['active', 'on_leave'], true)) ? $e : null;
}

// Heartbeat (every 2 minutes from kiosk.js): "last seen" stays current while nobody punches, so Kiosk devices can
// tell an idle kiosk from one that is switched off or offline. Changes nothing else.
if ($action === 'ping') json_response(['ok' => true]);

if ($action === 'photo') {
    $eid = kiosk_token_employee((int) $dev['id'], (string) ($_GET['t'] ?? ''));
    $e = $eid ? kiosk_employee($eid, $cid) : null;
    $path = $e && $e['photo_path'] ? rtrim(STORAGE_PATH, '/\\') . '/' . $e['photo_path'] : null;
    if (!$path || !is_file($path)) { http_response_code(404); exit; }
    header('Content-Type: ' . (str_ends_with($path, '.png') ? 'image/png' : 'image/jpeg'));
    header('Cache-Control: private, max-age=300');
    header('X-Content-Type-Options: nosniff');
    readfile($path);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['ok' => false, 'message' => 'Use POST.'], 405);

if ($action === 'identify') {
    // Strict 1:N: several consecutive frames; every frame must name the same employee, under the strict rules,
    // clearly ahead of the runner-up. One frame alone is never enough (it caused wrong-person matches).
    $in = json_decode((string) file_get_contents('php://input'), true);
    $raw = is_array($in) ? ($in['descriptors'] ?? null) : null;
    if (!is_array($raw)) {
        json_response(['ok' => false, 'code' => 'reload', 'message' => 'This kiosk screen is out of date. Press F5 (or reopen the kiosk) to load the update.']);
    }
    $frames = [];
    foreach (array_slice(array_values($raw), 0, 6) as $d) if ($c = face_clean_descriptor($d)) $frames[] = $c;
    if (!$frames) json_response(['ok' => false, 'code' => 'no_face', 'message' => 'No face found. Look at the camera.'], 422);
    if (count($frames) < KIOSK_FRAMES) json_response(['ok' => false, 'code' => 'unsure', 'message' => 'Hold still and look at the camera.']);
    $templates = face_all_templates([$cid]);
    $winner = null;
    $worst = null;
    foreach ($frames as $desc) {
        $rank = face_rank($desc, $templates, 2);
        if (!$rank || !$rank[0]['match']) {
            json_response(['ok' => false, 'code' => 'unknown', 'message' => 'Face not recognized. If you are not enrolled yet, please see HR.']);
        }
        if (isset($rank[1]) && $rank[1]['distance'] - $rank[0]['distance'] < KIOSK_MARGIN) {
            json_response(['ok' => false, 'code' => 'unsure', 'message' => 'Not sure who you are. Come a little closer and look straight at the camera.']);
        }
        if ($winner !== null && $winner !== $rank[0]['employee_id']) {
            json_response(['ok' => false, 'code' => 'unsure', 'message' => 'Not sure who you are. One person at a time, and hold still.']);
        }
        $winner = $rank[0]['employee_id'];
        if (!$worst || $rank[0]['distance'] > $worst['distance']) $worst = $rank[0];
    }
    $rank = [$worst];
    $emp = kiosk_employee($rank[0]['employee_id'], $cid);
    if (!$emp) json_response(['ok' => false, 'code' => 'inactive', 'message' => 'Your record is not active. Please see HR.']);
    $ses = att_session($emp);
    $token = kiosk_token((int) $dev['id'], (int) $emp['id']);
    json_response(['ok' => true, 'token' => $token, 'score' => $rank[0]['score'], 'person' => kiosk_person($emp, $ses),
                   'photo' => $emp['photo_path'] ? 'kiosk_api.php?action=photo&t=' . rawurlencode($token) : null,
                   // liveness challenge for this person at this kiosk (signed; one use)
                   'liveness' => liveness_enabled() ? ['mode' => LIVENESS_MODE] + liveness_issue_signed((int) $emp['id'], 'kiosk' . (int) $dev['id']) : null]);
}

if ($action === 'punch') {
    $eid = kiosk_token_employee((int) $dev['id'], (string) ($_POST['token'] ?? ''));
    $emp = $eid ? kiosk_employee($eid, $cid) : null;
    if (!$emp) json_response(['ok' => false, 'code' => 'expired', 'message' => 'Took too long. Please look at the camera again.'], 409);
    $step = (int) ($_POST['step'] ?? 0);
    if (!isset(ATT_STEPS[$step])) json_response(['ok' => false, 'message' => 'Unknown action.'], 422);

    // The person confirming must still be the identified employee
    $fin = json_decode((string) ($_POST['face'] ?? ''), true);
    $face = face_verify_punch((int) $emp['id'], is_array($fin) ? ($fin['descriptor'] ?? null) : null);
    if ($face['result'] !== 'verified') {
        json_response(['ok' => false, 'code' => 'face', 'message' => $face['label'] . '. Look straight at the camera and try again.'], 422);
    }
    // Liveness (anti-photo): the signed challenge issued at identification, for this employee at this kiosk
    $live = liveness_verify_signed((int) $emp['id'], 'kiosk' . (int) $dev['id'], (string) ($_POST['liveness'] ?? ''));
    if (LIVENESS_MODE === 'block' && in_array($live['result'], ['failed', 'missing'], true)) {
        json_response(['ok' => false, 'code' => 'liveness', 'message' => 'We could not confirm a live face. Follow the instruction on the screen and try again.'], 422);
    }
    $ses = att_session($emp);
    if ($why = att_check_step($ses, $step)) json_response(['ok' => false, 'code' => 'step', 'message' => $why, 'person' => kiosk_person($emp, $ses)], 409);

    $f = $_FILES['photo'] ?? null;
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || $f['size'] > KIOSK_SELFIE_MAX) json_response(['ok' => false, 'message' => 'The photo could not be taken. Try again.'], 422);
    $info = @getimagesize($f['tmp_name']);
    if (!$info || $info[2] !== IMAGETYPE_JPEG || $info[0] < 160) json_response(['ok' => false, 'message' => 'The photo could not be read. Try again.'], 422);

    $now = date('Y-m-d H:i:s');
    $folder = 'attendance/' . (int) $emp['id'] . '/' . date('Y-m');
    $rel = $folder . '/kiosk_' . ATT_STEPS[$step]['key'] . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.jpg';
    $abs = rtrim(STORAGE_PATH, '/\\') . '/' . $rel;
    $h = bin2hex(random_bytes(16));
    $uuid = sprintf('%s-%s-4%s-%x%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 13, 3), 8 + random_int(0, 3), substr($h, 17, 3), substr($h, 20, 12));
    $db = db();
    try {
        if (!is_dir(dirname($abs)) && !mkdir(dirname($abs), 0750, true)) throw new RuntimeException('Cannot create storage/attendance.');
        if (!move_uploaded_file($f['tmp_name'], $abs)) throw new RuntimeException('Could not save the photo.');
        $relLive = null;
        $lf = $_FILES['live_frame'] ?? null;                 // evidence frame from the moment of the challenge
        if ($live['result'] !== 'off' && $lf && ($lf['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && $lf['size'] <= 1024 * 1024
            && ($li = @getimagesize($lf['tmp_name'])) && $li[2] === IMAGETYPE_JPEG && $li[0] >= 120) {
            $relLive = preg_replace('/\.jpg$/', '_live.jpg', $rel);
            if (!move_uploaded_file($lf['tmp_name'], rtrim(STORAGE_PATH, '/\\') . '/' . $relLive)) $relLive = null;
        }
        $db->begin_transaction();
        $p = att_save_punch($emp, ['step' => $step, 'at' => $now, 'lat' => null, 'lng' => null, 'accuracy' => null, 'snapshot' => $rel,
                                   'client_uuid' => $uuid, 'device_time' => null, 'face' => $face, 'session' => $ses,
                                   'device_id' => (int) $dev['id'], 'kiosk_site' => kiosk_site($dev), 'liveness' => $live + ['evidence' => $relLive ?? null]]);
        $db->commit();
    } catch (Throwable $ex) {
        try { $db->rollback(); } catch (Throwable $ignored) {}
        @unlink($abs);
        if (!empty($relLive)) @unlink(rtrim(STORAGE_PATH, '/\\') . '/' . $relLive);
        json_response(['ok' => false, 'message' => DEBUG ? 'Not saved: ' . $ex->getMessage() : 'Not saved. Please try again.'], 500);
    }
    $after = att_session($emp);
    json_response(['ok' => true, 'message' => att_punch_message($step, $ses['last'], $now, $after), 'time' => date('g:i A', strtotime($now)),
                   'date' => date('l, F j, Y', strtotime($now)), 'step' => $step,
                   'label' => att_step_label($step, $ses['last']), 'dir' => ATT_STEPS[$step]['dir'], 'person' => kiosk_person($emp, $after)]);
}

json_response(['ok' => false, 'message' => 'Unknown action.'], 404);
