<?php
/**
 * Face recognition ("face service") — server side.
 *
 * The browser runs the face model (assets/vendor/face-api, ResNet-34 → 128 numbers per face, called a "descriptor").
 * The server keeps the templates and does every comparison, so templates never leave the server:
 *   face_templates.embedding = AES-256-GCM encrypted 128 × float32 (mean of the enrollment photos)
 *
 * Distance = Euclidean distance between two descriptors (0 = identical). Same person ≈ 0.25–0.45, different people ≈ 0.55+.
 * Match score shown to people (0–100): the threshold maps to 60, so "60 or more = match".
 *
 * Strict matching (December 2026 — after wrong-person matches in production). A face is accepted only when ALL hold:
 *   1. distance to the employee's average template ≤ FACE_MATCH_THRESHOLD (default 0.45, was 0.55);
 *   2. the employee's 3 closest enrollment photos (stored encrypted as "samples") average within threshold + 0.12,
 *      so a face that is only near the average cannot pass; old templates without samples need threshold − 0.04;
 *   3. no other enrolled employee of the company is as close (FACE_IMPOSTOR_MARGIN) — "looks more like someone else" = no;
 *   4. kiosk (1:N): 3 consecutive camera frames must all name the same person, each clearly ahead of the runner-up.
 * Registration takes the 5 angles (5 photos) plus optional extra rounds of 5 (up to 20). Most photos must be clear and agree
 * with each other; it is stopped only when the face cannot be told apart from someone already enrolled (HR compares photos).
 *
 * Optional settings in includes/config.php:
 *   define('FACE_MATCH_THRESHOLD', 0.45);   // lower = stricter (0.30–0.60)
 *   define('FACE_TEMPLATE_KEY', '…');        // base64 32-byte key; default: storage/.face_key (created automatically)
 */

const FACE_MODEL = 'faceapi_resnet34_128';
const FACE_DIM = 128;
const FACE_MIN_PHOTOS = 5;               // registration: the 5 angles (front, left, right, chin up, chin down) …
const FACE_MAX_PHOTOS = 20;              // … plus optional extra rounds of 5, up to 4 rounds (PHP max_file_uploads is 20)

/** Usable photos needed: 4 of 5; with extra rounds 70% (e.g. 7 of 10, 11 of 15). */
function face_min_good(int $taken): int
{
    return $taken <= 5 ? 4 : max(4, (int) ceil($taken * 0.7));
}
const FACE_MIN_DETECTION = 0.85;         // detector confidence for enrollment photos
const FACE_ROUND_MAX = 0.30;             // round 1 and round 2 averages must agree this closely
const FACE_SAMPLE_K = 3;                 // the person's 3 closest enrollment photos …
const FACE_SAMPLE_SLACK = 0.12;          // … must average within threshold + this (photo-to-photo distances run higher
                                         // than photo-to-average; "half of all photos" was too strict for turned poses)
const FACE_LEGACY_PENALTY = 0.04;        // templates made before samples were stored need a closer match
const FACE_IMPOSTOR_MARGIN = 0.05;       // the claimed person must beat every other enrolled person by this distance
const FACE_ENROLL_SPREAD = 0.52;         // enrollment: a photo farther than this from the others' average is not used
                                         // (chin up/down legitimately differ from the front photos; was 0.43, too tight)
const FACE_SELF_SHARE = 0.6;             // enrollment self-test: this share of the photos must pass against the new template
const FACE_DUPLICATE_MAX = 0.30;         // enrollment: averages this close = most likely the SAME person enrolled twice
const FACE_GOOD_SEPARATION = 0.0;        // nearest other person's average within threshold + this = "Similar face"

/**
 * Match threshold. Order: Face service setting (app_settings 'face_threshold', set by the Super Admin from the
 * calibration panel) → FACE_MATCH_THRESHOLD in config.php → 0.45.
 */
function face_threshold(): float
{
    static $t = null;
    if ($t !== null) return $t;
    $v = null;
    try {
        if (function_exists('app_settings_schema')) app_settings_schema();
        $v = db_value("SELECT value FROM app_settings WHERE name = 'face_threshold'");
    } catch (Throwable $e) { $v = null; }
    $t = is_numeric($v) ? (float) $v : (defined('FACE_MATCH_THRESHOLD') ? (float) FACE_MATCH_THRESHOLD : 0.45);
    return $t = min(0.6, max(0.35, $t));
}

function face_set_threshold(float $value, int $userId, int $companyId): float
{
    $value = round(min(0.55, max(0.38, $value)), 2);
    if (function_exists('app_settings_schema')) app_settings_schema();
    db_exec("INSERT INTO app_settings (name, value, updated_by, updated_at) VALUES ('face_threshold', ?, ?, NOW()) ON DUPLICATE KEY UPDATE value = VALUES(value), updated_by = VALUES(updated_by), updated_at = NOW()", [(string) $value, $userId]);
    audit($companyId, $userId, 'app_settings', 0, 'face_threshold_changed', ['from' => face_threshold(), 'to' => $value]);
    return $value;
}

/** A photo farther than this from the other photos' average is not used (different person, blur, odd angle). */
function face_max_spread(): float
{
    return FACE_ENROLL_SPREAD;
}

/** Adds face_templates.samples (encrypted enrollment descriptors) on first use; same as database/32_face_strict.sql. */
function face_schema(): bool
{
    static $ok = null;
    if ($ok !== null) return $ok;
    try {
        $have = array_column(db()->query('SHOW COLUMNS FROM face_templates')->fetch_all(MYSQLI_ASSOC), 'Field');
        if (!in_array('samples', $have, true)) db()->query('ALTER TABLE face_templates ADD COLUMN samples MEDIUMBLOB NULL AFTER embedding');
        return $ok = true;
    } catch (Throwable $e) {
        error_log('face_schema: ' . $e->getMessage());
        return $ok = false;
    }
}

/** 32-byte key: from config, else storage/.face_key (made once; storage/ is closed to the web). */
function face_key(): string
{
    static $key = null;
    if ($key !== null) return $key;
    if (defined('FACE_TEMPLATE_KEY') && FACE_TEMPLATE_KEY !== '') {
        $k = base64_decode((string) FACE_TEMPLATE_KEY, true);
        if ($k === false || strlen($k) !== 32) throw new RuntimeException('FACE_TEMPLATE_KEY must be 32 bytes, base64-encoded.');
        return $key = $k;
    }
    $file = rtrim(STORAGE_PATH, '/\\') . '/.face_key';
    if (!is_file($file)) {
        // Registered faces exist → they were locked with the old key. Never make a new key (they could no longer be
        // read); the old key file must be restored from backup. A new key is made only on a new installation.
        $existing = null;
        try { $existing = db_rows("SELECT id FROM face_templates WHERE embedding IS NOT NULL AND LEFT(embedding, 1) = CHAR(1) LIMIT 1"); } catch (Throwable $e) { $existing = null; }
        if ($existing) throw new RuntimeException('storage/.face_key is missing, but registered faces exist. Restore storage/.face_key from your backup. No new key was made, so the registered faces are kept.');
        if (!is_dir(dirname($file))) mkdir(dirname($file), 0750, true);
        $fh = fopen($file, 'x');               // 'x' fails if another request made it first
        if ($fh) { fwrite($fh, base64_encode(random_bytes(32))); fclose($fh); @chmod($file, 0600); }
    }
    $k = base64_decode(trim((string) file_get_contents($file)), true);
    if ($k === false || strlen($k) !== 32) throw new RuntimeException('storage/.face_key is damaged. Restore it from backup (templates cannot be read without it).');
    return $key = $k;
}

function face_encrypt(array $v): string
{
    if (!function_exists('openssl_encrypt')) throw new RuntimeException('The PHP openssl extension is needed for face templates.');
    $iv = random_bytes(12);
    $tag = '';
    $ct = openssl_encrypt(pack('g*', ...$v), 'aes-256-gcm', face_key(), OPENSSL_RAW_DATA, $iv, $tag);
    if ($ct === false) throw new RuntimeException('Could not encrypt the face template.');
    return "\x01" . $iv . $tag . $ct;        // version byte + iv(12) + tag(16) + data
}

function face_decrypt(string $blob): ?array
{
    if (strlen($blob) < 29 || $blob[0] !== "\x01") return null;
    $pt = openssl_decrypt(substr($blob, 29), 'aes-256-gcm', face_key(), OPENSSL_RAW_DATA, substr($blob, 1, 12), substr($blob, 13, 16));
    if ($pt === false || strlen($pt) !== FACE_DIM * 4) return null;
    return array_values(unpack('g*', $pt));
}

/** Several descriptors in one encrypted blob (version byte 2): the enrollment photos kept as "samples". */
function face_encrypt_many(array $vectors): string
{
    $iv = random_bytes(12);
    $tag = '';
    $flat = [];
    foreach ($vectors as $v) foreach ($v as $x) $flat[] = $x;
    $ct = openssl_encrypt(pack('g*', ...$flat), 'aes-256-gcm', face_key(), OPENSSL_RAW_DATA, $iv, $tag);
    if ($ct === false) throw new RuntimeException('Could not encrypt the face samples.');
    return "\x02" . $iv . $tag . $ct;
}

function face_decrypt_many(?string $blob): array
{
    if ($blob === null || strlen($blob) < 29 || $blob[0] !== "\x02") return [];
    $pt = openssl_decrypt(substr($blob, 29), 'aes-256-gcm', face_key(), OPENSSL_RAW_DATA, substr($blob, 1, 12), substr($blob, 13, 16));
    if ($pt === false || strlen($pt) % (FACE_DIM * 4) !== 0) return [];
    $all = array_values(unpack('g*', $pt));
    return array_chunk($all, FACE_DIM);
}

/** A descriptor sent by the browser: exactly 128 finite numbers in a sane range. */
function face_clean_descriptor($d): ?array
{
    if (is_string($d)) $d = json_decode($d, true);
    if (!is_array($d) || count($d) !== FACE_DIM) return null;
    $out = [];
    $norm = 0.0;
    foreach (array_values($d) as $x) {
        if (!is_int($x) && !is_float($x)) return null;
        $x = (float) $x;
        if (!is_finite($x) || abs($x) > 2) return null;
        $out[] = $x;
        $norm += $x * $x;
    }
    return ($norm > 0.05 && $norm < 25) ? $out : null;
}

function face_distance(array $a, array $b): float
{
    $s = 0.0;
    for ($i = 0; $i < FACE_DIM; $i++) { $d = $a[$i] - $b[$i]; $s += $d * $d; }
    return sqrt($s);
}

function face_mean(array $vectors): array
{
    $m = array_fill(0, FACE_DIM, 0.0);
    foreach ($vectors as $v) for ($i = 0; $i < FACE_DIM; $i++) $m[$i] += $v[$i];
    $n = max(1, count($vectors));
    return array_map(fn ($x) => $x / $n, $m);
}

/** 0–100, where the threshold = 60. */
function face_score(float $distance): int
{
    $t = face_threshold();
    $s = $distance <= $t ? 60 + 40 * ($t - $distance) / $t : 60 * max(0.0, 1 - $distance) / (1 - $t);
    return (int) round(max(0, min(100, $s)));
}

function face_is_match(float $distance): bool
{
    return $distance <= face_threshold();
}

/**
 * Strict comparison of one descriptor with one template (see the rules at the top).
 * Returns ['distance' => effective distance (sorting/score), 'raw' => distance to the average, 'match' => bool,
 *          'samples' => stored photos, 'near' => stored photos that support the match, 'legacy' => no stored photos].
 */
function face_compare(array $desc, array $tpl): array
{
    $t = face_threshold();
    $raw = face_distance($desc, $tpl['descriptor']);
    $samples = $tpl['samples'] ?? [];
    $n = count($samples);
    $near = 0;
    $ds = [];
    foreach ($samples as $s) { $d = face_distance($desc, $s); $ds[] = $d; if ($d <= $t + FACE_SAMPLE_SLACK) $near++; }
    $knn = null;
    if ($n) {
        sort($ds);
        $k = array_slice($ds, 0, min(FACE_SAMPLE_K, $n));
        $knn = array_sum($k) / count($k);
        $match = $raw <= $t && $knn <= $t + FACE_SAMPLE_SLACK;
        // Own photos do not agree: never report it as a match-level distance
        $eff = $match || $raw > $t ? $raw : max($raw, $t + 0.001);
    } else {
        $eff = $raw + FACE_LEGACY_PENALTY;
        $match = $eff <= $t;
    }
    return ['distance' => $eff, 'raw' => $raw, 'match' => $match, 'samples' => $n, 'near' => $near, 'knn' => $knn, 'legacy' => $n === 0];
}

/** Active template of an employee: ['id','company_id','descriptor','samples','quality_score','sample_count','created_at'] or null. */
function face_template(int $employeeId): ?array
{
    face_schema();
    $stmt = db()->prepare("SELECT * FROM face_templates WHERE employee_id = ? AND is_active = 1 AND model_name = ? ORDER BY id DESC LIMIT 1");
    $m = FACE_MODEL;
    $stmt->bind_param('is', $employeeId, $m);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) return null;
    $row['descriptor'] = face_decrypt($row['embedding']);
    $row['samples'] = face_decrypt_many($row['samples'] ?? null);
    unset($row['embedding']);
    return $row['descriptor'] ? $row : null;
}

/** Every active template in the given companies (for 1:N identification, impostor and duplicate checks). */
function face_all_templates(array $companyIds): array
{
    $companyIds = array_values(array_map('intval', $companyIds ?: [0]));
    $sampleCol = face_schema() ? 't.samples' : 'NULL AS samples';     // fixed text, never from the request
    $rows = db_rows('SELECT t.id, t.employee_id, t.company_id, t.embedding, ' . $sampleCol . ', t.quality_score, t.sample_count, t.created_at,
                            e.first_name, e.last_name, e.employee_no FROM face_templates t
                     JOIN employees e ON e.id = t.employee_id
                     WHERE t.is_active = 1 AND t.model_name = ? AND t.company_id IN (' . db_in(count($companyIds)) . ') AND e.deleted_at IS NULL ORDER BY t.employee_id, t.id DESC',
                    array_merge([FACE_MODEL], $companyIds));
    $out = [];
    $seen = [];
    foreach ($rows as $r) {
        // One template per employee (the newest): a leftover older active copy would make the kiosk see the same
        // person twice and refuse ("not sure who you are") because the runner-up is themself.
        if (isset($seen[(int) $r['employee_id']])) continue;
        $d = face_decrypt($r['embedding']);
        if (!$d) continue;
        $r['samples'] = face_decrypt_many($r['samples']);
        unset($r['embedding']);
        $r['descriptor'] = $d;
        $seen[(int) $r['employee_id']] = true;
        $out[] = $r;
    }
    return $out;
}

/** Ranks templates by (strict) distance to a descriptor: [['employee_id','name','employee_no','distance','score','match','near','samples'], …]. */
function face_rank(array $descriptor, array $templates, int $limit = 5): array
{
    $rank = [];
    foreach ($templates as $t) {
        $c = face_compare($descriptor, $t);
        $rank[] = ['employee_id' => (int) $t['employee_id'], 'name' => $t['first_name'] . ' ' . $t['last_name'], 'employee_no' => $t['employee_no'],
                   'distance' => round($c['distance'], 4), 'score' => face_score($c['distance']), 'match' => $c['match'],
                   'near' => $c['near'], 'samples' => $c['samples'], 'legacy' => $c['legacy']];
    }
    usort($rank, fn ($a, $b) => $a['distance'] <=> $b['distance']);
    return array_slice($rank, 0, $limit);
}

/**
 * Is somebody else enrolled who looks at least as much like this descriptor as the claimed employee?
 * Returns that person's rank row, or null when the claimed employee is clearly the closest.
 */
function face_impostor(array $descriptor, int $employeeId, int $companyId, float $claimedDistance): ?array
{
    $others = array_filter(face_all_templates([$companyId]), fn ($t) => (int) $t['employee_id'] !== $employeeId);
    $top = face_rank($descriptor, $others, 1)[0] ?? null;
    // Relative test: the claimed person must be clearly the closest (another person inside the threshold is fine if farther)
    return $top && $top['distance'] < $claimedDistance + FACE_IMPOSTOR_MARGIN ? $top : null;
}

/**
 * 1:1 check of a selfie descriptor against the employee's template, as stored on the punch — strict rules 1–3.
 * Returns ['result' => verified|no_match|no_face|manual, 'score' => 0..1|null, 'reason' => flag text|null, 'label' => text for the person].
 */
function face_verify_punch(int $employeeId, $descriptor): array
{
    $tpl = face_template($employeeId);
    if (!$tpl) return ['result' => 'manual', 'score' => null, 'reason' => null, 'label' => 'Not enrolled — selfie kept for review'];
    $desc = face_clean_descriptor($descriptor);
    if (!$desc) return ['result' => 'no_face', 'score' => null, 'reason' => 'face not detected in the selfie', 'label' => 'No face detected'];
    $c = face_compare($desc, $tpl);
    $sc = face_score($c['distance']);
    if (!$c['match']) {
        $why = $c['samples'] && $c['raw'] <= face_threshold() ? ', closest enrollment photos too far (' . round((float) $c['knn'], 2) . ')' : '';
        return ['result' => 'no_match', 'score' => round($sc / 100, 4), 'reason' => "face did not match (score $sc$why)", 'label' => "Face not recognized (score $sc)"];
    }
    // Rule 3: nobody else may look as much like this selfie (the name stays in the HR flag, not on the person's screen)
    $other = face_impostor($desc, $employeeId, (int) $tpl['company_id'], $c['distance']);
    if ($other) {
        return ['result' => 'no_match', 'score' => round($sc / 100, 4),
                'reason' => 'face is as close to another enrolled employee (' . $other['employee_no'] . ', score ' . $other['score'] . ") as to this one (score $sc)",
                'label' => 'Face not confirmed — please look straight at the camera'];
    }
    return ['result' => 'verified', 'score' => round($sc / 100, 4), 'reason' => null, 'label' => "Face verified (score $sc)"];
}

/** The pending (not yet processed) enrollment photos of an employee. */
function face_pending_photos(int $employeeId): array
{
    $cat = (string) FACE_DOC_CATEGORY;
    $stmt = db()->prepare("SELECT d.id, d.file_path, d.remarks, d.created_at FROM employee_documents d JOIN document_categories c ON c.id = d.category_id
                           WHERE d.employee_id = ? AND c.name = ? AND d.status = 'for_verification' AND d.deleted_at IS NULL ORDER BY d.id");
    $stmt->bind_param('is', $employeeId, $cat);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/**
 * Builds the template from the browser's per-photo results and saves it.
 *   $photos: [doc_id => ['descriptor' => [128], 'score' => detector confidence, 'faces' => number of faces found] or ['error' => 'No face found']]
 *   $confirmDifferent: HR confirmed that a "too similar" enrolled person is someone else (allowed only outside the match zone)
 * Returns ['ok' => bool, 'message', 'quality', 'photos' => [doc_id => ['accepted', 'reason', 'distance']], 'duplicate' => ?array,
 *          'confirm' => true when HR may confirm "different people" and send again (the batch is then kept, not rejected)].
 */
function face_build_template(array $emp, array $pending, array $photos, int $userId, bool $confirmDifferent = false): array
{
    $db = db();
    face_schema();
    $t = face_threshold();
    $results = [];
    $good = [];
    foreach ($pending as $p) {
        $id = (int) $p['id'];
        $r = $photos[$id] ?? null;
        $desc = $r ? face_clean_descriptor($r['descriptor'] ?? null) : null;
        if (!$r) $results[$id] = ['accepted' => false, 'reason' => 'Not processed'];
        elseif (!empty($r['error'])) $results[$id] = ['accepted' => false, 'reason' => (string) $r['error']];
        elseif ((int) ($r['faces'] ?? 1) > 1) $results[$id] = ['accepted' => false, 'reason' => 'More than one face in the photo'];
        elseif (!$desc) $results[$id] = ['accepted' => false, 'reason' => 'No usable face'];
        elseif ((float) ($r['score'] ?? 0) < FACE_MIN_DETECTION) $results[$id] = ['accepted' => false, 'reason' => 'Face not clear enough (' . round((float) $r['score'] * 100) . '%)'];
        else { $results[$id] = ['accepted' => true, 'reason' => null, 'score' => (float) $r['score']]; $good[$id] = $desc; }
    }
    // Every rejected attempt is audited with its numbers, so the settings can be tuned from real faces
    $fail = function (array $res, array $metrics = []) use ($emp, $userId, $t) {
        audit((int) $emp['company_id'], $userId, 'employees', (int) $emp['id'], 'face_enroll_rejected', $metrics + [
            'message' => $res['message'], 'threshold' => $t, 'photos' => count($res['photos'] ?? []),
            'used' => count(array_filter($res['photos'] ?? [], fn ($r) => !empty($r['accepted']))),
            'unused' => array_values(array_filter(array_map(fn ($r) => $r['reason'] ?? null, $res['photos'] ?? [])))]);
        return $res;
    };
    // Consistency: every photo must look like the others (catches a different person or a bad photo).
    // The single worst photo is removed per pass, so one bad photo cannot drag good ones out with it.
    $maxSpread = face_max_spread();
    for ($pass = 0; $pass < 4 && count($good) >= 3; $pass++) {
        $worst = null;
        foreach ($good as $id => $v) {
            $d = face_distance($v, face_mean(array_values(array_diff_key($good, [$id => true]))));
            $results[$id]['distance'] = round($d, 3);
            if ($d > $maxSpread && (!$worst || $d > $worst[1])) $worst = [$id, $d];
        }
        if (!$worst) break;
        $results[$worst[0]] = ['accepted' => false, 'reason' => 'Does not match the other photos (' . round($worst[1], 2) . ')', 'distance' => round($worst[1], 3)];
        unset($good[$worst[0]]);
    }
    $minGood = face_min_good(count($pending));
    if (count($pending) < FACE_MIN_PHOTOS || count($good) < $minGood) {
        $msg = count($pending) < FACE_MIN_PHOTOS
            ? 'Only ' . count($pending) . ' photos were taken; registration needs the ' . FACE_MIN_PHOTOS . ' angles. Retake the registration.'
            : count($good) . ' of ' . count($pending) . ' photos are usable; at least ' . $minGood . ' are needed. '
              . (count(array_filter($results, fn ($r) => str_starts_with((string) ($r['reason'] ?? ''), 'Does not match'))) >= 3
                  ? 'Several photos do not look like the same person: only the employee should be in front of the camera, and turn the head only slightly. Retake the enrollment.'
                  : 'Retake the enrollment in good, even light (no cap, mask or dark glasses).');
        return $fail(['ok' => false, 'photos' => $results, 'quality' => null, 'duplicate' => null, 'message' => $msg]);
    }
    // Round 1 (first half of the photos) and round 2 must describe the same face
    $ids = array_keys($good);
    $half = intdiv(count($pending), 2);
    $firstIds = array_column(array_slice($pending, 0, $half), 'id');
    $r1 = array_intersect_key($good, array_flip(array_map('intval', $firstIds)));
    $r2 = array_diff_key($good, $r1);
    $roundGap = (count($r1) >= 3 && count($r2) >= 3) ? face_distance(face_mean(array_values($r1)), face_mean(array_values($r2))) : 0.0;
    if ($roundGap > FACE_ROUND_MAX) {
        return $fail(['ok' => false, 'photos' => $results, 'quality' => null, 'duplicate' => null,
                'message' => 'The two rounds of photos do not look like the same face (' . round($roundGap, 2) . '). Retake the enrollment with the employee alone in front of the camera.'],
                ['round_gap' => round($roundGap, 4)]);
    }
    $mean = face_mean(array_values($good));
    $spread = array_sum(array_map(fn ($v) => face_distance($v, $mean), $good)) / count($good);
    $detAvg = array_sum(array_map(fn ($id) => $results[$id]['score'], $ids)) / count($good);
    // Quality: confident detections and tight agreement between photos
    $quality = round(max(0, min(1, 0.5 * $detAvg + 0.5 * (1 - $spread / $maxSpread))), 4);

    // Self-test: most of its own photos must pass against the new template (extreme poses may miss)
    $selfOk = 0;
    foreach ($good as $id => $v) {
        $rest = array_values(array_diff_key($good, [$id => true]));
        if (face_compare($v, ['descriptor' => face_mean($rest), 'samples' => $rest])['match']) $selfOk++;
    }
    if ($selfOk < (int) ceil(count($good) * FACE_SELF_SHARE)) {
        return $fail(['ok' => false, 'photos' => $results, 'quality' => $quality, 'duplicate' => null,
                'message' => "Only $selfOk of " . count($good) . ' photos pass against this new template. Retake the enrollment facing the light (no cap, mask or dark glasses).'],
                ['self_ok' => $selfOk, 'spread' => round($spread, 4)]);
    }

    // Someone already enrolled? Different employees often look alike, so a look-alike does NOT stop enrollment
    // (at check-in the claimed person must still be clearly closer than everyone else). Enrollment stops only when
    // the two cannot be told apart: averages within FACE_DUPLICATE_MAX, or most photos taken for that person.
    $others = array_filter(face_all_templates([(int) $emp['company_id']]), fn ($o) => (int) $o['employee_id'] !== (int) $emp['id']);
    $top = face_rank($mean, $others, 1)[0] ?? null;
    $topRaw = $top ? face_distance($mean, array_values(array_filter($others, fn ($o) => (int) $o['employee_id'] === $top['employee_id']))[0]['descriptor']) : null;
    $hits = [];
    foreach ($good as $id => $v) {
        $own = face_distance($v, face_mean(array_values(array_diff_key($good, [$id => true]))));
        $hit = face_rank($v, $others, 1)[0] ?? null;
        if ($hit && $hit['match'] && $hit['distance'] < $own) $hits[$hit['employee_id']][] = $hit;
    }
    uasort($hits, fn ($a, $b) => count($b) <=> count($a));
    $hitWho = $hits ? reset($hits)[0] : null;
    $hitN = $hits ? count(reset($hits)) : 0;
    $metrics = ['nearest_other' => $top ? ['employee_id' => $top['employee_id'], 'employee_no' => $top['employee_no'], 'distance' => round((float) $topRaw, 4)] : null,
                'photos_taken_for_other' => $hitN, 'spread' => round($spread, 4), 'round_gap' => round($roundGap, 4), 'self_ok' => $selfOk];
    $isDuplicate = ($top && $topRaw <= FACE_DUPLICATE_MAX) || $hitN > count($good) / 2;
    $similar = null;
    if ($isDuplicate) {
        $dup = ($top && $topRaw <= FACE_DUPLICATE_MAX) ? $top : $hitWho;
        if (!$confirmDifferent) {
            return $fail(['ok' => false, 'confirm' => true, 'photos' => $results, 'quality' => $quality, 'duplicate' => $dup + ['photos' => face_photo_ids((int) $dup['employee_id'], 5)],
                    'message' => 'These photos look like ' . $dup['name'] . ' (' . $dup['employee_no'] . '), who is already enrolled'
                               . ($hitN ? " ($hitN of " . count($good) . ' photos)' : '') . '. Compare the photos below. '
                               . 'If it is the same person enrolled under two records, do not continue. If they are different people (e.g. siblings), click "They are different people — enroll".'], $metrics);
        }
        $similar = $dup;
    } elseif (($top && $topRaw <= $t) || $hitN >= max(3, (int) ceil(count($good) * 0.3))) {
        $similar = $hitWho ?: $top;   // enrolled; shown as "Similar face" in the Enrollment check
    }

    $eid = (int) $emp['id'];
    $cid = (int) $emp['company_id'];
    $blob = face_encrypt($mean);
    $samplesBlob = face_encrypt_many(array_values($good));
    $model = FACE_MODEL;
    $n = count($good);
    $db->begin_transaction();
    try {
        $db->query("UPDATE face_templates SET is_active = 0 WHERE employee_id = $eid AND is_active = 1");
        $stmt = $db->prepare('INSERT INTO face_templates (company_id, employee_id, embedding, samples, model_name, quality_score, sample_count, is_active, enrolled_by) VALUES (?,?,?,?,?,?,?,1,?)');
        $null = null;
        $null2 = null;
        $stmt->bind_param('iibbsdii', $cid, $eid, $null, $null2, $model, $quality, $n, $userId);
        $stmt->send_long_data(2, $blob);
        $stmt->send_long_data(3, $samplesBlob);
        $stmt->execute();
        $tid = (int) $db->insert_id;
        $stmt->close();
        foreach ($results as $docId => $r) {
            $status = $r['accepted'] ? 'verified' : 'rejected';
            $note = $r['accepted'] ? 'Used in face template #' . $tid : 'Not used: ' . $r['reason'];
            $stmt = $db->prepare("UPDATE employee_documents SET status = ?, remarks = JSON_SET(COALESCE(IF(JSON_VALID(remarks), remarks, NULL), '{}'), '$.face_result', ?) WHERE id = ?");
            $stmt->bind_param('ssi', $status, $note, $docId);
            $stmt->execute();
            $stmt->close();
        }
        audit($cid, $userId, 'face_templates', $tid, 'face_template_created', ['employee_id' => $eid, 'photos_used' => $n, 'quality' => $quality,
              'spread' => round($spread, 4), 'round_gap' => round($roundGap, 4), 'model' => $model, 'threshold' => $t,
              'confirmed_different' => $confirmDifferent && $isDuplicate] + $metrics);
        $db->commit();
    } catch (Throwable $ex) {
        $db->rollback();
        throw $ex;
    }
    return ['ok' => true, 'photos' => $results, 'quality' => $quality, 'duplicate' => null, 'template_id' => $tid,
            'similar' => $similar ? ['name' => $similar['name'], 'employee_no' => $similar['employee_no']] : null,
            'message' => $emp['first_name'] . ' ' . $emp['last_name'] . " is enrolled: $n of " . count($pending) . ' photos used, template quality ' . round($quality * 100) . '%.'
                       . ($similar ? ' Looks similar to ' . $similar['name'] . ' (' . $similar['employee_no'] . '): at check-in each must be clearly closer to their own face, so a retry may sometimes be needed.' : '')];
}

/** Latest verified enrollment photo ids of an employee (for side-by-side comparison in Face service). */
function face_photo_ids(int $employeeId, int $limit = 5): array
{
    $rows = db_rows("SELECT d.id FROM employee_documents d JOIN document_categories c ON c.id = d.category_id
                     WHERE d.employee_id = ? AND c.name = ? AND d.status = 'verified' AND d.deleted_at IS NULL ORDER BY d.id DESC LIMIT 10",
                    [$employeeId, FACE_DOC_CATEGORY]);
    return array_slice(array_map('intval', array_column($rows, 'id')), 0, max(1, $limit));
}

/**
 * Accuracy check of every enrolled employee (Face service → "Enrollment check").
 * Per template: photos stored, quality, self-check (own photos that pass), nearest other employee and how many of this
 * person's photos would be taken for someone else. Status: ok | reenroll | similar | clash.
 */
function face_enrollment_check(array $companyIds): array
{
    $t = face_threshold();
    $all = face_all_templates($companyIds);
    $out = [];
    foreach ($all as $tpl) {
        $eid = (int) $tpl['employee_id'];
        $others = array_values(array_filter($all, fn ($o) => (int) $o['employee_id'] !== $eid && (int) $o['company_id'] === (int) $tpl['company_id']));
        $n = count($tpl['samples']);
        $selfOk = 0;
        $cross = 0;
        $crossWho = null;
        foreach ($tpl['samples'] as $i => $s) {
            $rest = $tpl['samples'];
            unset($rest[$i]);
            $rest = array_values($rest);
            $own = face_compare($s, ['descriptor' => $rest ? face_mean($rest) : $tpl['descriptor'], 'samples' => $rest]);
            if ($own['match']) $selfOk++;
            $hit = face_rank($s, $others, 1)[0] ?? null;
            if ($hit && $hit['distance'] < $own['distance'] + FACE_IMPOSTOR_MARGIN) { $cross++; $crossWho = $hit; }
        }
        // Nearest other: average-to-average distance (the same measure used when enrolling)
        $nearest = null;
        foreach ($others as $o) {
            $d = face_distance($tpl['descriptor'], $o['descriptor']);
            if (!$nearest || $d < $nearest['distance']) $nearest = ['employee_id' => (int) $o['employee_id'], 'name' => $o['first_name'] . ' ' . $o['last_name'], 'employee_no' => $o['employee_no'], 'distance' => round($d, 4)];
        }
        $issues = [];
        $status = 'ok';
        if (($n && $cross > $n / 2) || ($nearest && $nearest['distance'] <= FACE_DUPLICATE_MAX)) {
            $status = 'clash';
            $who = $crossWho ?: $nearest;
            $issues[] = ($cross ? "$cross of $n photos are" : 'The template is') . ' recognized as ' . $who['name'] . ' (' . $who['employee_no'] . ')';
        } elseif (($n && $cross >= max(3, (int) ceil($n * 0.3))) || ($nearest && $nearest['distance'] <= $t)) {
            $status = 'similar';
            $who = $crossWho ?: $nearest;
            $issues[] = 'Close to ' . $who['name'] . ' (' . $who['employee_no'] . ($cross ? ", $cross of $n photos" : ', ' . number_format($nearest['distance'], 2)) . ')';
        }
        if (!$n) { $issues[] = 'Old enrollment (photos not kept for the strict check)'; if ($status === 'ok') $status = 'reenroll'; }
        elseif ($n < 4) { $issues[] = "Only $n photos"; if ($status === 'ok') $status = 'reenroll'; }
        if ($n && $selfOk < max(1, (int) ceil($n * FACE_SELF_SHARE))) { $issues[] = "Only $selfOk of $n own photos pass"; if ($status === 'ok') $status = 'reenroll'; }
        if ((float) $tpl['quality_score'] < 0.55) { $issues[] = 'Low quality (' . round((float) $tpl['quality_score'] * 100) . '%)'; if ($status === 'ok') $status = 'reenroll'; }
        $out[] = ['template_id' => (int) $tpl['id'], 'employee_id' => $eid, 'name' => $tpl['first_name'] . ' ' . $tpl['last_name'],
                  'first_name' => $tpl['first_name'], 'last_name' => $tpl['last_name'], 'employee_no' => $tpl['employee_no'],
                  'quality' => (float) $tpl['quality_score'], 'samples' => $n, 'self_ok' => $selfOk, 'cross' => $cross,
                  'nearest' => $nearest, 'status' => $status, 'issues' => $issues, 'created_at' => $tpl['created_at']];
    }
    return $out;
}

/** Turns off an employee's face template so they must enroll again (punches meanwhile go to "selfie kept for review"). */
function face_require_reenroll(int $employeeId, int $userId, string $reason): bool
{
    $tpl = face_template($employeeId);
    if (!$tpl) return false;
    $tid = (int) $tpl['id'];
    $stmt = db()->prepare('UPDATE face_templates SET is_active = 0 WHERE id = ?');
    $stmt->bind_param('i', $tid);
    $stmt->execute();
    $stmt->close();
    audit((int) $tpl['company_id'], $userId, 'face_templates', $tid, 'face_reenroll_required', ['employee_id' => $employeeId, 'reason' => $reason]);
    return true;
}

/** Marks a failed batch so the employee shows "Ready to enroll" again (photos kept for reference). */
function face_reject_batch(array $emp, array $results, string $message, int $userId): void
{
    $db = db();
    foreach ($results as $docId => $r) {
        $note = $r['accepted'] ? 'Batch rejected: ' . $message : 'Rejected: ' . $r['reason'];
        $docId = (int) $docId;
        $stmt = $db->prepare("UPDATE employee_documents SET status = 'rejected', remarks = JSON_SET(COALESCE(IF(JSON_VALID(remarks), remarks, NULL), '{}'), '$.face_result', ?) WHERE id = ? AND status = 'for_verification'");
        $stmt->bind_param('si', $note, $docId);
        $stmt->execute();
        $stmt->close();
    }
    audit((int) $emp['company_id'], $userId, 'employees', (int) $emp['id'], 'face_enrollment_rejected', ['reason' => $message]);
}

/**
 * Calibration from the company's own enrolled faces (templates with stored photos):
 *   same person  = each enrollment photo against the average of the person's OTHER photos (like a new selfie);
 *   other people = each enrollment photo against the nearest OTHER employee's average.
 * Returns null with fewer than 3 such templates. 'recommended' sits between the two groups.
 */
function face_calibration(array $companyIds): ?array
{
    $all = array_values(array_filter(face_all_templates($companyIds), fn ($t) => count($t['samples']) >= 3));
    if (count($all) < 3) return null;
    $same = [];
    $other = [];
    foreach ($all as $tpl) {
        $n = count($tpl['samples']);
        foreach ($tpl['samples'] as $i => $s) {
            $rest = $tpl['samples'];
            unset($rest[$i]);
            $same[] = face_distance($s, face_mean(array_values($rest)));
            $best = INF;
            foreach ($all as $o) if ((int) $o['employee_id'] !== (int) $tpl['employee_id'] && (int) $o['company_id'] === (int) $tpl['company_id']) $best = min($best, face_distance($s, $o['descriptor']));
            if ($best < INF) $other[] = $best;
        }
    }
    sort($same);
    sort($other);
    $pct = fn (array $a, float $p) => $a ? $a[(int) min(count($a) - 1, max(0, floor($p * (count($a) - 1))))] : null;
    $t = face_threshold();
    $s95 = $pct($same, 0.95);
    $o05 = $pct($other, 0.05);
    $rec = $o05 !== null ? round(min(0.55, max(0.38, ($pct($same, 0.90) + $o05) / 2)), 2) : $t;
    $over = fn (array $a, float $x) => $a ? count(array_filter($a, fn ($d) => $d > $x)) / count($a) : 0;
    return ['people' => count($all), 'photos' => count($same),
            'same_median' => round($pct($same, 0.5), 3), 'same_p95' => round($s95, 3),
            'other_p05' => $o05 !== null ? round($o05, 3) : null, 'other_min' => $other ? round($other[0], 3) : null,
            'other_median' => $other ? round($pct($other, 0.5), 3) : null,
            'overlap' => $o05 !== null && $o05 <= $s95,
            'recommended' => $rec, 'threshold' => $t,
            // Shares of enrollment photos that would be refused / taken for someone else at the current threshold
            'same_refused' => round($over($same, $t), 3), 'other_accepted' => round(1 - $over($other, $t), 3),
            'same_refused_at_rec' => round($over($same, $rec), 3), 'other_accepted_at_rec' => round(1 - $over($other, $rec), 3)];
}

/**
 * Moves refused registrations back to "Waiting to process" so they are checked again with the current rules
 * (e.g. batches refused by the stricter rules of the morning of Dec 7). Only the latest refused batch per employee,
 * only when nothing newer exists and at least FACE_MIN_PHOTOS of its photo files are still on the server.
 * Returns the number of employees whose batch was moved back.
 */
function face_reprocess_rejected(array $companyIds, ?int $employeeId, int $userId): int
{
    $companyIds = array_values(array_map('intval', $companyIds ?: [0]));
    $params = array_merge([FACE_DOC_CATEGORY], $companyIds, [(int) $employeeId, (int) $employeeId]);
    $rows = db_rows("SELECT d.id, d.employee_id, d.company_id, d.file_path, d.remarks, d.updated_at FROM employee_documents d
                     JOIN document_categories c ON c.id = d.category_id AND c.name = ? JOIN employees e ON e.id = d.employee_id
                     WHERE d.status = 'rejected' AND d.deleted_at IS NULL AND e.deleted_at IS NULL AND d.company_id IN (" . db_in(count($companyIds)) . ") AND (? = 0 OR d.employee_id = ?)
                       AND d.updated_at >= NOW() - INTERVAL 60 DAY
                       AND NOT EXISTS (SELECT 1 FROM face_templates t WHERE t.employee_id = d.employee_id AND t.is_active = 1 AND t.created_at > d.updated_at)
                       AND NOT EXISTS (SELECT 1 FROM employee_documents d2 WHERE d2.employee_id = d.employee_id AND d2.category_id = d.category_id AND d2.status = 'for_verification' AND d2.deleted_at IS NULL)
                     ORDER BY d.employee_id, d.id DESC", $params);
    $batches = [];
    foreach ($rows as $r) {
        $e = (int) $r['employee_id'];
        $rm = json_decode((string) $r['remarks'], true) ?: [];
        $b = (string) ($rm['batch'] ?? substr((string) $r['updated_at'], 0, 16));
        $batches[$e] ??= ['batch' => $b, 'company' => (int) $r['company_id'], 'ids' => []];
        if ($batches[$e]['batch'] !== $b) continue;
        if (is_file(rtrim(STORAGE_PATH, '/\\') . '/' . ltrim((string) $r['file_path'], '/\\'))) $batches[$e]['ids'][] = (int) $r['id'];
    }
    $n = 0;
    foreach ($batches as $e => $b) {
        if (count($b['ids']) < FACE_MIN_PHOTOS || count($b['ids']) > FACE_MAX_PHOTOS) continue;
        $phList = db_in(count($b['ids']));
        $done = db_exec("UPDATE employee_documents SET status = 'for_verification', remarks = JSON_REMOVE(IF(JSON_VALID(remarks), remarks, '{}'), '$.face_result')
                         WHERE status = 'rejected' AND id IN ($phList)", $b['ids']);
        if ($done) {
            $n++;
            audit($b['company'], $userId, 'employees', $e, 'face_batch_reprocess', ['batch' => $b['batch'], 'photos' => $done]);
        }
    }
    return $n;
}
