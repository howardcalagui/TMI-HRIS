<?php
/**
 * Company branding: the logo on every printable form, the sign-in page and public pages.
 *   Default logo: assets/brand/logo.png (Tuguegarao Memorial Park). A company logo uploaded in Administration → Company
 *   replaces it automatically. brand_logo.php serves the company logo publicly (logos are not confidential; the sign-in,
 *   careers and job-offer pages have no signed-in user) and falls back to the default.
 *   Print letterhead (logo, company name, address, contact) is added by the layout to every page and shown only on paper;
 *   documents with their own header (memos, payslips, certificates, offer letters, final pay) carry the logo in it instead.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';

const BRAND_LOGO = 'assets/brand/logo.png';
const BRAND_LOGO_ROUND = 'assets/brand/logo-round.png';
const BRAND_FAVICON = 'assets/brand/favicon.png';
const BRAND_SOCIAL = 'assets/brand/social.jpg';     // 1200×630 link preview for the public careers page

/** Has this company uploaded its own logo (and does the file exist)? */
function brand_has_company_logo(?int $companyId): bool
{
    if (!$companyId) return false;
    $p = (string) db_value('SELECT logo_path FROM companies WHERE id = ?', [$companyId]);
    return $p !== '' && !str_contains($p, '..') && is_file(rtrim(STORAGE_PATH, '/\\') . '/' . $p);
}

/** Logo URL for a company: its own logo when uploaded, otherwise the default logo. $round: the round sign-in version. */
function brand_logo_url(?int $companyId = null, bool $round = false): string
{
    $companyId ??= (int) db_value('SELECT MIN(id) FROM companies WHERE is_active = 1');
    if (brand_has_company_logo($companyId)) return 'brand_logo.php?c=' . (int) $companyId;
    $f = $round ? BRAND_LOGO_ROUND : BRAND_LOGO;
    return $f . '?v=' . (int) @filemtime(__DIR__ . '/../' . $f);
}

/** Name, address and contact line for letterheads. */
function brand_company(?int $companyId = null): array
{
    $companyId ??= (int) db_value('SELECT MIN(id) FROM companies WHERE is_active = 1');
    $c = db_row('SELECT name, registered_name, address, contact_number, email, tin FROM companies WHERE id = ?', [(int) $companyId]) ?: [];
    $contact = implode(' · ', array_filter([$c['contact_number'] ?? '', $c['email'] ?? '']));
    return ['id' => (int) $companyId, 'name' => (string) (($c['registered_name'] ?? '') ?: ($c['name'] ?? '')), 'address' => (string) ($c['address'] ?? ''), 'contact' => $contact];
}

/** The print letterhead (hidden on screen, shown when printing). */
function brand_letterhead(?int $companyId = null): string
{
    $b = brand_company($companyId);
    return '<div class="print-letterhead" aria-hidden="true"><img src="' . e(brand_logo_url($b['id'])) . '" alt="">'
         . '<div><strong>' . e($b['name']) . '</strong>' . ($b['address'] !== '' ? '<span>' . e($b['address']) . '</span>' : '')
         . ($b['contact'] !== '' ? '<span>' . e($b['contact']) . '</span>' : '') . '</div></div>';
}

/** Absolute URL of a file in this HRIS folder (for social previews): https://host[:port]/hris-php/<path>. */
function brand_abs_url(string $path = ''): string
{
    if (defined('APP_URL') && APP_URL !== '') return rtrim(APP_URL, '/') . '/' . ltrim($path, '/');
    $https = function_exists('request_is_https') ? request_is_https() : (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    $host = preg_replace('/[^A-Za-z0-9.:\[\]\-]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $dir = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
    return ($https ? 'https' : 'http') . '://' . $host . $dir . '/' . ltrim($path, '/');
}

/**
 * Head tags shared by every page: favicon, home-screen icon, theme colour, and — when given — the description and
 * social preview (Open Graph / link previews in Messenger, Viber, Facebook). Internal pages need no description:
 * they are kept out of search engines (X-Robots-Tag, includes/security.php).
 */
function brand_head(string $description = '', ?array $og = null): string
{
    $v = '?v=' . (int) @filemtime(__DIR__ . '/../' . BRAND_FAVICON);
    $h = '<link rel="icon" type="image/png" href="' . e(BRAND_FAVICON . $v) . '">'
       . '<link rel="apple-touch-icon" href="' . e(BRAND_LOGO_ROUND) . '">'
       . '<meta name="theme-color" content="#0f1b33">';
    if ($description !== '') $h .= '<meta name="description" content="' . e($description) . '">';
    if ($og !== null) {
        $co = brand_company()['name'] ?? 'HRIS';
        $h .= '<meta property="og:type" content="website"><meta property="og:site_name" content="' . e($co) . '">'
            . '<meta property="og:title" content="' . e($og['title'] ?? $co) . '">'
            . '<meta property="og:description" content="' . e($og['description'] ?? $description) . '">'
            . '<meta property="og:image" content="' . e(brand_abs_url($og['image'] ?? BRAND_SOCIAL)) . '">'
            . '<meta property="og:image:width" content="1200"><meta property="og:image:height" content="630">'
            . '<meta property="og:url" content="' . e(brand_abs_url($og['path'] ?? basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')))) . '">'
            . '<meta name="twitter:card" content="summary_large_image">';
    }
    return $h;
}
