<?php
/**
 * brand_logo.php?c=ID — a company's logo (public: used by the sign-in, careers and job-offer pages and on printed forms).
 * Serves only an uploaded JPEG / PNG / WebP image from storage; otherwise the default logo.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/brand.php';
$cid = (int) ($_GET['c'] ?? 0);
$p = $cid > 0 ? (string) db_value('SELECT logo_path FROM companies WHERE id = ?', [$cid]) : '';
$root = realpath(rtrim(STORAGE_PATH, '/\\'));
$abs = ($p !== '' && $root) ? realpath($root . '/' . $p) : false;
if ($abs && str_starts_with($abs, $root . DIRECTORY_SEPARATOR) && ($info = @getimagesize($abs)) && in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
    $file = $abs; $mime = $info['mime'];
} else {
    $file = __DIR__ . '/' . BRAND_LOGO; $mime = 'image/png';
}
header('Content-Type: ' . $mime);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=86400');
header('Content-Length: ' . filesize($file));
readfile($file);
