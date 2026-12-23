<?php
/**
 * Secure uploads into the protected storage folder.
 * Files are checked by their content (not the name the user gave them).
 */

const UPLOAD_MAX_BYTES = 5 * 1024 * 1024;
const UPLOAD_MIME = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'png' => 'image/png'];

/**
 * Checks $_FILES[$field] (or $_FILES[$field][...][$sub] for arrays like ids[front]).
 * Returns [tmpPath|null, ext|null, size, error|null]. No file chosen = [null, null, 0, null].
 */
function check_upload(string $field, array $allowed = ['pdf', 'jpg', 'png'], ?string $sub = null, int $maxBytes = UPLOAD_MAX_BYTES): array
{
    $f = $_FILES[$field] ?? null;
    if (!$f) return [null, null, 0, null];
    $pick = fn ($k) => $sub === null ? ($f[$k] ?? null) : ($f[$k][$sub] ?? null);
    $error = $pick('error');
    if ($error === null || $error === UPLOAD_ERR_NO_FILE) return [null, null, 0, null];
    $tmp = (string) $pick('tmp_name');
    $size = (int) $pick('size');
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) return [null, null, 0, 'The file is larger than the server allows.'];
    if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) return [null, null, 0, 'The file could not be uploaded. Try again.'];
    if ($size > $maxBytes) return [null, null, 0, 'The file must be ' . round($maxBytes / 1048576) . ' MB or smaller.'];

    $head = (string) file_get_contents($tmp, false, null, 0, 5);
    $ext = null;
    if (str_starts_with($head, '%PDF')) {
        $ext = 'pdf';
    } else {
        $info = @getimagesize($tmp);
        if ($info && $info[2] === IMAGETYPE_JPEG) $ext = 'jpg';
        elseif ($info && $info[2] === IMAGETYPE_PNG) $ext = 'png';
    }
    if ($ext === null || !in_array($ext, $allowed, true)) {
        return [null, null, 0, 'Upload a ' . strtoupper(implode(', ', $allowed)) . ' file.'];
    }
    return [$tmp, $ext, $size, null];
}

/** Moves a checked upload into storage/$dir/ and returns the relative path. Adds the file to $moved for rollback. */
function save_upload(string $tmp, string $ext, string $dir, string $prefix, array &$moved): string
{
    $dir = trim($dir, '/');
    $abs = rtrim(STORAGE_PATH, '/\\') . '/' . $dir;
    if (!is_dir($abs) && !mkdir($abs, 0750, true)) {
        throw new RuntimeException("Cannot create the folder storage/$dir. Check folder permissions.");
    }
    $name = preg_replace('/[^a-z0-9_-]/i', '_', $prefix) . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
    if (!move_uploaded_file($tmp, $abs . '/' . $name)) {
        throw new RuntimeException('Could not save the uploaded file.');
    }
    $moved[] = $abs . '/' . $name;
    return $dir . '/' . $name;
}

function delete_stored_file(?string $relPath): void
{
    if (!$relPath) return;
    $base = realpath(STORAGE_PATH);
    $file = realpath(rtrim(STORAGE_PATH, '/\\') . '/' . $relPath);
    if ($base && $file && str_starts_with($file, $base . DIRECTORY_SEPARATOR) && is_file($file)) {
        @unlink($file);
    }
}

function document_category_id(string $name, string $access = 'hr'): int
{
    $db = db();
    $stmt = $db->prepare('SELECT id FROM document_categories WHERE name = ?');
    $stmt->bind_param('s', $name);
    $stmt->execute();
    $id = (int) ($stmt->get_result()->fetch_row()[0] ?? 0);
    $stmt->close();
    if ($id) return $id;
    $stmt = $db->prepare('INSERT INTO document_categories (name, access_level) VALUES (?, ?)');
    $stmt->bind_param('ss', $name, $access);
    $stmt->execute();
    $id = (int) $db->insert_id;
    $stmt->close();
    return $id;
}

/** Records an uploaded file in employee_documents and returns its id. */
function add_employee_document(int $companyId, int $employeeId, string $category, string $title, string $relPath,
                               string $ext, int $size, ?string $issued, ?string $expiry, int $userId): int
{
    $categoryId = document_category_id($category);
    $mime = UPLOAD_MIME[$ext] ?? 'application/octet-stream';
    $stmt = db()->prepare("INSERT INTO employee_documents
        (company_id, employee_id, category_id, title, file_path, mime_type, file_size, issued_date, expiry_date,
         status, verified_by, verified_at, uploaded_by)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'verified', ?, NOW(), ?)");
    $stmt->bind_param('iiisssissii', $companyId, $employeeId, $categoryId, $title, $relPath, $mime, $size, $issued, $expiry, $userId, $userId);
    $stmt->execute();
    $id = (int) db()->insert_id;
    $stmt->close();
    return $id;
}
