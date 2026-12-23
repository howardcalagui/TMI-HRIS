<?php
/**
 * save_enrollment.php
 * Receives the photos from enroll.php — the 5 angles, plus optional extra rounds of 5 (up to 20) — and saves them:
 *   - photo files         -> storage/face-enrollments/{employee}/{batch}/pose-N.jpg
 *   - employee_documents  -> one row per photo (5–20), category "Biometric enrollment" (restricted),
 *                            status 'for_verification' = waiting for the face service
 *   - audit_logs          -> 1 row
 * face_templates is NOT written here: the face service inserts it once it has
 * created the embedding (the column is NOT NULL in the schema).
 * All database writes happen in one transaction.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';
json_error_handler();

require_once __DIR__ . '/includes/face_lib.php';

const POSES = ['Front', 'Slight left', 'Slight right', 'Chin up', 'Chin down'];

// ---------- 1. Basic request checks ----------
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['status' => 'rejected', 'message' => 'Use POST.'], 405);
}

// Upload bigger than php.ini post_max_size: PHP empties $_POST and $_FILES
if (empty($_POST) && empty($_FILES) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    json_response(['status' => 'rejected',
        'message' => 'Upload too large. Raise post_max_size and upload_max_filesize in php.ini.'], 413);
}

$user = require_login_json();
require_permission('face.enroll', true);
$userId = (int) $user['id'];

if (!csrf_valid($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
    json_response(['status' => 'rejected', 'message' => 'Session expired. Reload the page.'], 419);
}

// ---------- 2. Validate input ----------
$employeeId = filter_var($_POST['employee_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$employeeId) {
    json_response(['status' => 'rejected', 'message' => 'Select an employee.'], 422);
}

$deviceLabel = isset($_POST['device_label']) ? limit_text(trim((string) $_POST['device_label']), 150) : null;
$poses       = $_POST['poses'] ?? [];
$brightness  = $_POST['brightness'] ?? [];
$sharpness   = $_POST['sharpness'] ?? [];
$files       = $_FILES['images'] ?? null;

// The 5 angles once (required), or in several equal rounds (optional extra photos for a stronger template)
$nPhotos = is_array($poses) ? count($poses) : 0;
$rounds = intdiv($nPhotos, count(POSES));
$poseCounts = is_array($poses) ? array_count_values(array_map('strval', $poses)) : [];
if ($nPhotos < FACE_MIN_PHOTOS || $nPhotos > FACE_MAX_PHOTOS || $nPhotos % count(POSES) !== 0 || array_diff($poses, POSES)
    || count($poseCounts) !== count(POSES) || array_unique(array_values($poseCounts)) !== [$rounds]) {
    json_response(['status' => 'rejected', 'message' => 'Take the ' . count(POSES) . ' angles (and any extra rounds) completely, then save. Up to ' . FACE_MAX_PHOTOS . ' photos.'], 422);
}
if (!$files || !is_array($files['tmp_name']) || count($files['tmp_name']) !== $nPhotos) {
    $max = (int) ini_get('max_file_uploads');
    json_response(['status' => 'rejected', 'message' => 'Not all photos arrived (' . (is_array($files['tmp_name'] ?? null) ? count($files['tmp_name']) : 0) . " of $nPhotos)."
        . ($max && $max < $nPhotos ? " The server accepts only $max files at once (max_file_uploads in php.ini): use fewer extra rounds." : ' Try again.')], 422);
}

for ($i = 0; $i < $nPhotos; $i++) {
    $reason = null;
    $error  = $files['error'][$i] ?? UPLOAD_ERR_NO_FILE;
    $tmp    = $files['tmp_name'][$i] ?? '';
    $size   = (int) ($files['size'][$i] ?? 0);
    $info   = null;

    if ($error !== UPLOAD_ERR_OK) {
        $reason = $error === UPLOAD_ERR_INI_SIZE ? 'Photo is larger than upload_max_filesize' : 'Upload failed';
    } elseif (!is_uploaded_file($tmp)) {
        $reason = 'Invalid upload';
    } elseif ($size > MAX_PHOTO_BYTES) {
        $reason = 'Photo is too large';
    } else {
        $info = @getimagesize($tmp);
        if ($info === false || $info[2] !== IMAGETYPE_JPEG) {
            $reason = 'Not a JPEG photo';
        }
    }

    $imageResults[] = ['index' => $i, 'accepted' => $reason === null, 'reason' => $reason];
    $photos[] = [
        'tmp'        => $tmp,
        'size'       => $size,
        'pose'       => $poses[$i],
        'brightness' => is_numeric($brightness[$i] ?? null) ? (float) $brightness[$i] : null,
        'sharpness'  => is_numeric($sharpness[$i] ?? null) ? (float) $sharpness[$i] : null,
    ];
}

// Tell the page exactly which photos to retake
if (array_filter($imageResults, fn ($r) => !$r['accepted'])) {
    json_response(['status' => 'rejected', 'images' => $imageResults], 422);
}

try {
    $db = db();

    // ---------- 3. Employee + consent ----------
    $stmt = $db->prepare('SELECT id, company_id FROM employees WHERE id = ? AND deleted_at IS NULL');
    $stmt->bind_param('i', $employeeId);
    $stmt->execute();
    $employee = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$employee) {
        json_response(['status' => 'rejected', 'message' => 'Employee not found.'], 422);
    }
    $companyId = (int) $employee['company_id'];
    if (!in_array($companyId, allowed_company_ids(), true)) {
        json_response(['status' => 'rejected', 'message' => 'This employee belongs to a company you cannot manage.'], 403);
    }

    $stmt = $db->prepare('SELECT 1 FROM biometric_consents
                          WHERE employee_id = ? AND consented = 1 AND revoked_at IS NULL LIMIT 1');
    $stmt->bind_param('i', $employeeId);
    $stmt->execute();
    $hasConsent = (bool) $stmt->get_result()->fetch_row();
    $stmt->close();

    if (!$hasConsent) {
        json_response(['status' => 'rejected',
            'message' => 'No signed biometric consent on file for this employee.'], 422);
    }
} catch (Throwable $ex) {
    error_log('[face enrollment] ' . $ex->getMessage());
    json_response(['status' => 'rejected',
        'message' => DEBUG ? 'Database error: ' . $ex->getMessage() : 'Database error.'], 500);
}

// ---------- 4. Save files + rows in one transaction ----------
$batch          = date('Ymd_His') . '_' . bin2hex(random_bytes(3));
$relativeFolder = sprintf('face-enrollments/%d/%s', $employeeId, $batch);
$absoluteFolder = rtrim(STORAGE_PATH, '/\\') . '/' . $relativeFolder;
$movedFiles  = [];
$documentIds = [];

try {
    if (!is_dir($absoluteFolder) && !mkdir($absoluteFolder, 0750, true)) {
        throw new RuntimeException('Cannot create folder ' . $relativeFolder . '. Check folder permissions.');
    }

    $db->begin_transaction();

    // Document category (created once if it does not exist yet)
    $categoryName = FACE_DOC_CATEGORY;
    $stmt = $db->prepare('SELECT id FROM document_categories WHERE name = ?');
    $stmt->bind_param('s', $categoryName);
    $stmt->execute();
    $categoryId = (int) ($stmt->get_result()->fetch_row()[0] ?? 0);
    $stmt->close();
    if ($categoryId === 0) {
        $stmt = $db->prepare("INSERT INTO document_categories (name, access_level) VALUES (?, 'restricted')");
        $stmt->bind_param('s', $categoryName);
        $stmt->execute();
        $categoryId = (int) $db->insert_id;
        $stmt->close();
    }

    // An older batch the face service has not processed yet is replaced by this one
    $stmt = $db->prepare("UPDATE employee_documents
            SET deleted_at = NOW(), remarks = CONCAT(COALESCE(remarks, ''), ' [superseded by batch ', ?, ']')
            WHERE employee_id = ? AND category_id = ? AND status = 'for_verification' AND deleted_at IS NULL");
    $stmt->bind_param('sii', $batch, $employeeId, $categoryId);
    $stmt->execute();
    $stmt->close();

    $stmt = $db->prepare("INSERT INTO employee_documents
            (company_id, employee_id, category_id, title, file_path, mime_type, file_size, status, remarks, uploaded_by)
            VALUES (?, ?, ?, ?, ?, 'image/jpeg', ?, 'for_verification', ?, ?)");

    foreach ($photos as $i => $photo) {
        $order = $i + 1;
        $relativePath = $relativeFolder . '/pose-' . $order . '.jpg';
        $absolutePath = $absoluteFolder . '/pose-' . $order . '.jpg';

        if (!move_uploaded_file($photo['tmp'], $absolutePath)) {
            throw new RuntimeException('Could not save photo ' . $order . '.');
        }
        $movedFiles[] = $absolutePath;

        $round = intdiv($i, count(POSES)) + 1;
        $title = 'Face enrollment: ' . $photo['pose'] . ($rounds > 1 ? ' (round ' . $round . ')' : '');
        $size  = $photo['size'];
        // Details the face service needs, kept in remarks as JSON
        $remarks = json_encode([
            'type'         => 'face_enrollment',
            'batch'        => $batch,
            'pose'         => $photo['pose'],
            'pose_order'   => $order,
            'round'        => $round,
            'device_label' => $deviceLabel,
            'brightness'   => $photo['brightness'],
            'sharpness'    => $photo['sharpness'],
        ]);
        $stmt->bind_param('iiissisi', $companyId, $employeeId, $categoryId, $title, $relativePath, $size, $remarks, $userId);
        $stmt->execute();
        $documentIds[] = (int) $db->insert_id;
    }
    $stmt->close();

    // audit_logs
    $newValues = json_encode(['batch' => $batch, 'document_ids' => $documentIds,
                              'status' => 'for_verification', 'device_label' => $deviceLabel]);
    $ip = $_SERVER['REMOTE_ADDR'] ?? null;
    $ua = limit_text((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 500);
    $stmt = $db->prepare("INSERT INTO audit_logs
            (company_id, user_id, auditable_type, auditable_id, event, new_values, reason, ip_address, user_agent)
            VALUES (?, ?, 'employees', ?, 'face_photos_captured', ?, 'Face enrollment photos captured', ?, ?)");
    $stmt->bind_param('iiisss', $companyId, $userId, $employeeId, $newValues, $ip, $ua);
    $stmt->execute();
    $stmt->close();

    $db->commit();
} catch (Throwable $ex) {
    // Undo everything: database rows and saved files
    try { $db->rollback(); } catch (Throwable $ignored) {}
    foreach ($movedFiles as $file) { @unlink($file); }
    @rmdir($absoluteFolder);

    error_log('[face enrollment] ' . $ex->getMessage());
    json_response(['status' => 'rejected',
        'message' => DEBUG ? 'Enrollment was not saved: ' . $ex->getMessage() : 'Enrollment was not saved.'], 500);
}

// ---------- 5. Success ----------
json_response([
    'status'           => 'enrolled',
    'batch'            => $batch,
    'document_ids'     => $documentIds,
    'template_status'  => 'pending',
    'template_quality' => null,
    'duplicate_of'     => null,
    'images'           => $imageResults,
]);
