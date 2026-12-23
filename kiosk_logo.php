<?php
/** kiosk_logo.php — the company logo for a registered kiosk (the kiosk has no signed-in user). */
declare(strict_types=1);
require_once __DIR__ . '/includes/kiosk_lib.php';

$dev = kiosk_device();
$path = $dev && $dev['logo_path'] ? rtrim(STORAGE_PATH, '/\\') . '/' . $dev['logo_path'] : null;
if (!$path || !is_file($path) || str_contains((string) $dev['logo_path'], '..')) {
    if (!$dev) { http_response_code(404); exit; }
    $path = __DIR__ . '/assets/brand/logo.png';                          // default logo (Tuguegarao Memorial Park)
}
$info = @getimagesize($path);
if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) { http_response_code(404); exit; }
header('Content-Type: ' . $info['mime']);
header('Cache-Control: private, max-age=3600');
header('X-Content-Type-Options: nosniff');
readfile($path);
