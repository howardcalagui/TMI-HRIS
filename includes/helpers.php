<?php

require_once __DIR__ . '/icons.php';
require_once __DIR__ . '/security.php';
// Every HTML page: add icons to buttons (see includes/icons.php). Not for the command line.
if (PHP_SAPI !== 'cli' && !defined('NO_ICON_FILTER')) ob_start('icon_output_filter');

/** employee_documents category that holds face enrollment photos */
const FACE_DOC_CATEGORY = 'Biometric enrollment';

function start_session(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_set_cookie_params([
            'lifetime' => 0,                       // ends when the browser closes
            'path'     => '/',
            'httponly' => true,                    // JavaScript cannot read the cookie
            'samesite' => 'Lax',
            'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        ]);
        ini_set('session.use_strict_mode', '1');      // never accept a session id the server did not create
        ini_set('session.use_only_cookies', '1');     // no session ids in URLs
        ini_set('session.use_trans_sid', '0');
        session_name('HRISSESSID');
        session_start();
    }
}

/** Token that proves the request came from our own page (CSRF protection). */
function csrf_token(): string
{
    start_session();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_valid(?string $token): bool
{
    start_session();
    return is_string($token)
        && !empty($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $token);
}

/** Send JSON and stop. */
function json_response(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data);
    exit;
}

function e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/** Shorten text without needing the mbstring extension. */
/** First letter of a name, upper-cased, for avatars. Works with or without the mbstring extension (ñ, é, …). */
function initial_letter(?string $name): string
{
    $name = trim((string) $name);
    if ($name === '') return '?';
    if (preg_match('/^./u', $name, $m)) $ch = $m[0]; else $ch = $name[0];
    return function_exists('mb_strtoupper') ? mb_strtoupper($ch, 'UTF-8') : strtoupper($ch);
}

function limit_text(string $text, int $max): string
{
    if (function_exists('mb_substr')) {
        return mb_substr($text, 0, $max, 'UTF-8');
    }
    // Fallback: cut, then drop a broken UTF-8 character at the end
    return preg_replace('/[\x80-\xBF]*[\xC0-\xFF]?$/', '', substr($text, 0, $max)) ?? '';
}

/** Any unexpected PHP error in an API file is returned as JSON the page can show. */
function json_error_handler(): void
{
    set_exception_handler(function (Throwable $ex): void {
        error_log('[hris] ' . $ex->getMessage() . ' in ' . $ex->getFile() . ':' . $ex->getLine());
        json_response(['status' => 'rejected',
            'message' => DEBUG ? 'Server error: ' . $ex->getMessage() : 'Server error.'], 500);
    });
}

/** One-time message shown on the next page (after a redirect). */
function flash(string $type, string $message): void
{
    start_session();
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function take_flash(): array
{
    start_session();
    $messages = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $messages;
}

function redirect(string $url): void
{
    header('Location: ' . $url);
    exit;
}

/** "2026-10-01" -> same string if it is a real date, else null. */
function valid_date(?string $value): ?string
{
    if ($value === null || $value === '') return null;
    $d = DateTime::createFromFormat('!Y-m-d', $value);
    return ($d && $d->format('Y-m-d') === $value) ? $value : null;
}

function valid_time(?string $value): ?string
{
    if ($value === null || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value)) return null;
    return $value;
}

/** Head tags shared by every page (also login, setup, install): styles + the saved appearance, applied before the page paints. */
function theme_head(bool $app = true): string
{
    $v = '?v=' . @filemtime(__DIR__ . '/../assets/theme.css');
    // Poppins is served from assets/fonts (no third-party request: faster, private, works without internet)
    return '<link rel="preload" href="assets/fonts/poppins-latin-400-normal.woff2" as="font" type="font/woff2" crossorigin>'
         . '<link rel="stylesheet" href="assets/fonts/poppins.css' . $v . '">'
         . ($app ? '<link rel="stylesheet" href="assets/vendor/dataTables.dataTables.min.css">' : '')
         . '<link rel="stylesheet" href="assets/admin.css' . $v . '"><link rel="stylesheet" href="assets/tailwind.css' . $v . '"><link rel="stylesheet" href="assets/theme.css' . $v . '">'
         . '<script>(function(){try{var d=document.documentElement,s=JSON.parse(localStorage.getItem("hris-appearance")||"{}"),m=s.mode||"light";'
         . 'if(m==="system")m=window.matchMedia&&matchMedia("(prefers-color-scheme: dark)").matches?"dark":"light";'
         . 'd.setAttribute("data-theme",m);d.setAttribute("data-accent",s.accent||"blue");d.setAttribute("data-sidebar",s.sidebar||"dark");'
         . 'd.setAttribute("data-density",s.density||"comfortable");d.setAttribute("data-text",s.text||"normal");'
         . 'if(localStorage.getItem("sb-collapsed")==="1")d.classList.add("sb-collapsed");}catch(e){}})();</script>';
}

/** Length of a text that works with or without the mbstring extension. */
function mb_strlen_safe(string $s): int
{
    return function_exists('mb_strlen') ? mb_strlen($s) : strlen($s);
}

/**
 * The HRIS "page not found" page (404), also used by Apache for missing and blocked addresses (404.php, .htaccess).
 * Works signed in or out; never shows why something is missing (no hints about protected files).
 */
function not_found(string $what = 'page'): never
{
    if (!headers_sent()) {
        http_response_code(404);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
    }
    $signedIn = function_exists('current_user') && session_status() === PHP_SESSION_ACTIVE && current_user();
    $base = preg_replace('#/[^/]*$#', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/'));
    if (str_ends_with($base, '/includes/')) $base = substr($base, 0, -9);
    $home = $base . ($signedIn ? 'index.php' : 'login.php');
    $fav = $base . 'assets/brand/favicon.png';
    $css = $base . 'assets/';
    $label = $what === 'file' ? 'This file is not available' : 'Page not found';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
       . '<meta name="robots" content="noindex"><title>' . e($label) . ' · HRIS</title><link rel="icon" type="image/png" href="' . e($fav) . '">'
       . '<link rel="stylesheet" href="' . e($css) . 'fonts/poppins.css"><link rel="stylesheet" href="' . e($css) . 'admin.css"><link rel="stylesheet" href="' . e($css) . 'theme.css">'
       . '</head><body><main class="auth"><div class="auth__card nf">'
       . '<p class="nf__code" aria-hidden="true">404</p><h1>' . e($label) . '</h1>'
       . '<p class="auth__lead">' . ($what === 'file'
            ? 'The file was moved, deleted, or you do not have access to it.'
            : 'The address may be mistyped, or the page was moved or removed.') . '</p>'
       . '<div class="nf__actions"><a class="btn btn--primary" href="' . e($home) . '">' . ($signedIn ? 'Go to the dashboard' : 'Go to sign in') . '</a>'
       . '<a class="btn btn--ghost" href="javascript:history.back()">Go back</a></div>'
       . '<p class="auth__foot">Still stuck? Tell HR or the system administrator what you were trying to open.</p>'
       . '</div></main></body></html>';
    exit;
}
