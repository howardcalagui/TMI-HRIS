<?php
/**
 * Face liveness (anti-photo) for clock-in: an ACTIVE challenge chosen by the server.
 *
 *  1. When the camera is ready the page asks the server for a challenge (attendance_punch.php?liveness=1):
 *     blink ("close your eyes for a moment, then open them") or turn ("turn your head slowly to one side, then back").
 *     The challenge has a random one-use code, belongs to this employee, and expires after LIVENESS_TTL seconds.
 *  2. The page follows the face (68 landmarks) for a few seconds and measures, per frame:
 *       ear — eye aspect ratio (eye height ÷ width): drops sharply when the eyes close;
 *       yaw — nose offset from the middle of the eyes ÷ distance between the eyes: changes when a real head turns.
 *     A printed photo or a phone screen cannot blink; tilting or rotating a FLAT picture shrinks every horizontal distance
 *     in proportion, so its yaw ratio does not change — it fails the turn challenge.
 *  3. The punch carries the challenge code and the measured samples, plus one evidence frame from the moment of the action.
 *     THE SERVER re-evaluates the samples against its own rules (never trusts a "passed" flag from the page),
 *     checks the code (right employee, not expired, used once) and stores a liveness score with the punch.
 *  4. Not confirmed → LIVENESS_MODE: 'flag' (default) saves the punch flagged for review (Attendance exceptions:
 *     employee explanation → supervisor → HR) · 'block' refuses it · 'off' skips the check.
 * Limits: this stops photos and screens held to the camera. It cannot fully stop someone who modifies the page itself;
 * the evidence frame and HR review are the safeguard there. Calibrate the thresholds during the field test.
 */

require_once __DIR__ . '/crypto.php';

if (!defined('LIVENESS_MODE')) define('LIVENESS_MODE', 'flag');      // off | flag | block (override in includes/config.php)
const LIVENESS_TTL = 120;                                             // seconds a challenge stays valid
const LIVENESS_CHALLENGES = [
    'blink' => 'Close your eyes for a moment, then open them',
    'turn'  => 'Turn your head slowly to one side, then back',
];
const LIVENESS_BLINK_RATIO = 0.65;     // eyes count as closed when the eye ratio falls below 65 % of the open-eye level
const LIVENESS_BLINK_OPEN_MIN = 0.20;  // open-eye ratio below this = eyes not clearly visible
const LIVENESS_TURN_MIN = 0.18;        // head turn: nose offset must change by at least this share of the eye distance

function liveness_enabled(): bool
{
    return in_array(LIVENESS_MODE, ['flag', 'block'], true);
}

/** A new challenge for this employee, kept in the session (at most 5 open at a time). */
function liveness_issue(int $employeeId): array
{
    $type = array_keys(LIVENESS_CHALLENGES)[random_int(0, count(LIVENESS_CHALLENGES) - 1)];
    $nonce = bin2hex(random_bytes(16));
    $open = array_filter($_SESSION['liveness'] ?? [], fn ($c) => $c['exp'] > time() && !$c['used']);
    $open[$nonce] = ['type' => $type, 'emp' => $employeeId, 'exp' => time() + LIVENESS_TTL, 'used' => false];
    $_SESSION['liveness'] = array_slice($open, -5, 5, true);
    return ['nonce' => $nonce, 'type' => $type, 'prompt' => LIVENESS_CHALLENGES[$type], 'seconds' => 7];
}

/** Server-side rules on the measured samples. Returns [passed, score 0–1, detail]. */
function liveness_evaluate(string $type, array $samples): array
{
    $clean = [];
    $lastT = -1;
    foreach (array_slice($samples, 0, 120) as $s) {
        if (!is_array($s)) continue;
        $t = $s['t'] ?? null; $ear = $s['ear'] ?? null; $yaw = $s['yaw'] ?? null;
        if (!is_numeric($t) || !is_numeric($ear) || !is_numeric($yaw)) continue;
        $t = (float) $t; $ear = (float) $ear; $yaw = (float) $yaw;
        if ($t <= $lastT || $t > 20000 || $ear < 0 || $ear > 0.8 || abs($yaw) > 2) continue;     // ordered, within the window, plausible
        $clean[] = ['t' => $t, 'ear' => $ear, 'yaw' => $yaw];
        $lastT = $t;
    }
    if (count($clean) < 4) return [false, 0.0, 'too few face frames'];
    if (end($clean)['t'] - $clean[0]['t'] < 400) return [false, 0.0, 'too short'];
    $med = function (array $v): float { sort($v); $n = count($v); return $n ? ($n % 2 ? $v[intdiv($n, 2)] : ($v[$n / 2 - 1] + $v[$n / 2]) / 2) : 0.0; };
    if ($type === 'blink') {
        $ears = array_column($clean, 'ear');
        $open = $med($ears);
        $min = min($ears);
        $at = array_search($min, $ears, true);
        $reopened = false;
        foreach (array_slice($ears, $at + 1) as $e) if ($e >= $open * 0.85) { $reopened = true; break; }
        $score = $open > 0 ? max(0.0, min(1.0, ($open - $min) / $open)) : 0.0;
        if ($open < LIVENESS_BLINK_OPEN_MIN) return [false, $score, 'eyes not clearly visible'];
        $ok = $min <= $open * LIVENESS_BLINK_RATIO && $reopened;
        return [$ok, round($score, 3), $ok ? 'blink seen' : 'no blink seen'];
    }
    if ($type === 'turn') {
        $yaws = array_column($clean, 'yaw');
        $base = $med(array_slice($yaws, 0, 3));
        $dev = 0.0;
        foreach ($yaws as $y) $dev = max($dev, abs($y - $base));
        $ok = $dev >= LIVENESS_TURN_MIN;
        return [$ok, round(min(1.0, $dev / (LIVENESS_TURN_MIN * 2)), 3), $ok ? 'head turn seen' : 'no head turn seen'];
    }
    return [false, 0.0, 'unknown challenge'];
}

/**
 * Checks the liveness data sent with a punch. Returns ['result' => passed|failed|missing|off, 'score', 'reason'].
 * The challenge must belong to this employee, be unexpired and unused; it is used up here.
 */
function liveness_verify(int $employeeId, $payload): array
{
    if (!liveness_enabled()) return ['result' => 'off', 'score' => null, 'reason' => null];
    $p = is_string($payload) ? json_decode($payload, true) : $payload;
    if (!is_array($p) || empty($p['nonce']) || !is_string($p['nonce'])) return ['result' => 'missing', 'score' => null, 'reason' => 'liveness check not done'];
    $c = $_SESSION['liveness'][$p['nonce']] ?? null;
    if (!$c || $c['used'] || $c['exp'] < time() || (int) $c['emp'] !== $employeeId) return ['result' => 'failed', 'score' => null, 'reason' => 'liveness challenge invalid or expired'];
    $_SESSION['liveness'][$p['nonce']]['used'] = true;
    [$ok, $score, $detail] = liveness_evaluate($c['type'], (array) ($p['samples'] ?? []));
    return $ok ? ['result' => 'passed', 'score' => $score, 'reason' => null, 'detail' => $detail]
               : ['result' => 'failed', 'score' => $score, 'reason' => 'liveness not confirmed (' . $detail . ')', 'detail' => $detail];
}

// ---------------------------------------------------------------- signed challenges (kiosk: no signed-in session)

function liveness_secret(): string
{
    return hash_hmac('sha256', 'hris-liveness-v1', data_key(), true);     // a key derived for this purpose only
}

/** A challenge bound to an employee and a device, signed by the server (kiosk). */
function liveness_issue_signed(int $employeeId, string $bind): array
{
    $type = array_keys(LIVENESS_CHALLENGES)[random_int(0, count(LIVENESS_CHALLENGES) - 1)];
    $body = $employeeId . '|' . $bind . '|' . $type . '|' . (time() + LIVENESS_TTL) . '|' . bin2hex(random_bytes(12));
    $nonce = rtrim(strtr(base64_encode($body), '+/', '-_'), '=') . '.' . hash_hmac('sha256', $body, liveness_secret());
    return ['nonce' => $nonce, 'type' => $type, 'prompt' => LIVENESS_CHALLENGES[$type], 'seconds' => 7];
}

/** Checks a signed challenge (signature, employee, device, expiry, used once) and the samples. Same answer shape as liveness_verify(). */
function liveness_verify_signed(int $employeeId, string $bind, $payload): array
{
    if (!liveness_enabled()) return ['result' => 'off', 'score' => null, 'reason' => null];
    $p = is_string($payload) ? json_decode($payload, true) : $payload;
    if (!is_array($p) || empty($p['nonce']) || !is_string($p['nonce'])) return ['result' => 'missing', 'score' => null, 'reason' => 'liveness check not done'];
    $bad = ['result' => 'failed', 'score' => null, 'reason' => 'liveness challenge invalid or expired'];
    [$b64, $sig] = array_pad(explode('.', $p['nonce'], 2), 2, '');
    $body = (string) base64_decode(strtr($b64, '-_', '+/'), true);
    if ($body === '' || !hash_equals(hash_hmac('sha256', $body, liveness_secret()), $sig)) return $bad;
    [$emp, $bnd, $type, $exp] = array_pad(explode('|', $body), 5, '');
    if ((int) $emp !== $employeeId || !hash_equals($bnd, $bind) || (int) $exp < time() || !isset(LIVENESS_CHALLENGES[$type])) return $bad;
    liveness_schema();
    try {
        if (random_int(1, 50) === 1) db_exec('DELETE FROM liveness_used WHERE used_at < NOW() - INTERVAL 1 DAY');
        db_exec('INSERT INTO liveness_used (nonce_hash) VALUES (?)', [hash('sha256', $p['nonce'])]);     // used once
    } catch (Throwable $e) {
        return $bad;                                                                                      // already used
    }
    [$ok, $score, $detail] = liveness_evaluate($type, (array) ($p['samples'] ?? []));
    return $ok ? ['result' => 'passed', 'score' => $score, 'reason' => null, 'detail' => $detail]
               : ['result' => 'failed', 'score' => $score, 'reason' => 'liveness not confirmed (' . $detail . ')', 'detail' => $detail];
}

function liveness_schema(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $have = array_column(db()->query('SHOW COLUMNS FROM attendance_punches')->fetch_all(MYSQLI_ASSOC), 'Field');
        if (!in_array('liveness_snapshot_path', $have, true)) db()->query('ALTER TABLE attendance_punches ADD COLUMN liveness_snapshot_path VARCHAR(500) NULL');
        if (!in_array('liveness_result', $have, true)) db()->query('ALTER TABLE attendance_punches ADD COLUMN liveness_result VARCHAR(10) NULL');
        db()->query('CREATE TABLE IF NOT EXISTS liveness_used (nonce_hash CHAR(64) NOT NULL PRIMARY KEY, used_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX (used_at)) ENGINE=InnoDB');
    } catch (Throwable $e) {
        error_log('liveness_schema: ' . $e->getMessage());
    }
}
