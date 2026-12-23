<?php
/**
 * Web security for every request (loaded from helpers.php):
 *   - security headers: Content-Security-Policy, clickjacking, MIME sniffing, referrer, permissions (camera / location only here)
 *   - rate_limit(): simple per-key limiter (files in storage/.ratelimit) for kiosk, face and punch endpoints
 *   - csv_safe(): stops spreadsheet formula injection in exports
 * SQL injection: all request data goes into SQL through prepared statements (db_rows / db_exec / bind_param);
 * numbers that are put into SQL text are cast with (int) first. See tools/sql_audit.php.
 */

if (is_file(__DIR__ . '/config.php')) require_once __DIR__ . '/config.php';   // FORCE_HTTPS, STORAGE_PATH
require_once __DIR__ . '/config_defaults.php';   // defaults for missing settings + storage/.htaccess if missing

function send_security_headers(): void
{
    if (PHP_SAPI === 'cli' || headers_sent()) return;
    header_remove('X-Powered-By');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: same-origin');
    header('Cross-Origin-Opener-Policy: same-origin');
    header('Permissions-Policy: camera=(self), geolocation=(self), microphone=(), payment=(), usb=()');
    // Scripts, styles and fonts only from this site; the face engine needs WebAssembly and blob: workers.
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' 'wasm-unsafe-eval'; "
         . "style-src 'self' 'unsafe-inline'; font-src 'self' data:; "
         . "img-src 'self' data: blob:; media-src 'self' blob:; connect-src 'self'; worker-src 'self' blob:; "
         . "frame-ancestors 'self'; base-uri 'self'; form-action 'self'; object-src 'none'");
    if (request_is_https()) header('Strict-Transport-Security: max-age=31536000');
    // Internal system: keep it out of search engines (public pages such as careers.php send their own "index")
    if (!defined('ALLOW_INDEXING')) header('X-Robots-Tag: noindex, nofollow');
}

function request_is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

/**
 * Force HTTPS without locking anyone out. Each host name on which the HRIS was opened over HTTPS is remembered with
 * its port (storage/.https_hosts); a later plain-HTTP request for that host is redirected there (301). So
 * http://58.69.200.6/hris-php/… goes to https://58.69.200.6:8443/hris-php/… once 8443 has been used, and a new server
 * without a certificate keeps working until HTTPS is set up. localhost stays as it is (browsers treat it as secure).
 * config.php: define('FORCE_HTTPS', false) turns this off; define('FORCE_HTTPS', true) also redirects hosts not seen yet (port 443).
 */
function force_https(): void
{
    if (PHP_SAPI === 'cli' || headers_sent() || !defined('STORAGE_PATH')) return;
    if (defined('FORCE_HTTPS') && FORCE_HTTPS === false) return;
    $host = strtolower(preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
    if ($host === '' || !preg_match('/^[a-z0-9.\-]+$|^\[[0-9a-f:]+\]$/', $host)) return;
    $file = rtrim(STORAGE_PATH, '/\\') . '/.https_hosts';
    $known = is_file($file) ? (json_decode((string) @file_get_contents($file), true) ?: []) : [];
    if (request_is_https()) {
        $port = (int) ($_SERVER['HTTP_X_FORWARDED_PORT'] ?? $_SERVER['SERVER_PORT'] ?? 443);
        if (($known[$host] ?? null) !== $port && count($known) < 50) { $known[$host] = $port; @file_put_contents($file, json_encode($known), LOCK_EX); }
        return;
    }
    if (in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)) return;
    $port = $known[$host] ?? ((defined('FORCE_HTTPS') && FORCE_HTTPS === true) ? 443 : null);
    if (!$port) return;
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
    if ($uri === '' || $uri[0] !== '/') $uri = '/';
    header('Location: https://' . $host . ($port === 443 ? '' : ':' . $port) . $uri, true, 301);
    header('Cache-Control: no-store');
    exit;
}
force_https();
send_security_headers();

/**
 * Allows at most $max hits per $seconds for $key (e.g. "kiosk:4"). Returns false when the limit is reached.
 * Stored in storage/.ratelimit (one small file per key); works without extra PHP extensions.
 */
function rate_limit(string $key, int $max, int $seconds): bool
{
    if (!defined('STORAGE_PATH')) return true;
    $dir = rtrim(STORAGE_PATH, '/\\') . '/.ratelimit';
    if (!is_dir($dir) && !@mkdir($dir, 0750, true)) return true;
    $file = $dir . '/' . hash('sha256', $key);
    $fh = @fopen($file, 'c+');
    if (!$fh) return true;
    flock($fh, LOCK_EX);
    $now = time();
    $hits = array_filter(array_map('intval', explode(',', (string) stream_get_contents($fh))), fn ($t) => $t > $now - $seconds);
    $ok = count($hits) < $max;
    if ($ok) $hits[] = $now;
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, implode(',', $hits));
    flock($fh, LOCK_UN);
    fclose($fh);
    return $ok;
}

/** A value that is safe to put in a CSV cell: Excel / Sheets will not run it as a formula. */
function csv_safe($v)
{
    return (is_string($v) && $v !== '' && preg_match('/^[=+\-@\t\r]/', $v)) ? "'" . $v : $v;
}

/**
 * Unexpected errors: the details go to the PHP error log only; the browser gets a plain page with a reference code.
 * (DEBUG = true in config.php also shows the message, for development on your own PC.) API files replace this with
 * json_error_handler().
 */
if (PHP_SAPI !== 'cli') {
    ini_set('log_errors', '1');
    if (!defined('DEBUG') || !DEBUG) ini_set('display_errors', '0');
    set_exception_handler(function (Throwable $ex): void {
        $ref = strtoupper(bin2hex(random_bytes(4)));
        error_log("[hris $ref] " . get_class($ex) . ': ' . $ex->getMessage() . ' in ' . $ex->getFile() . ':' . $ex->getLine());
        if (!headers_sent()) { http_response_code(500); header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store'); }
        $detail = (defined('DEBUG') && DEBUG) ? '<p style="color:#b42318;font-size:13px">' . htmlspecialchars($ex->getMessage(), ENT_QUOTES, 'UTF-8') . '</p>' : '';
        echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Something went wrong</title>'
           . '<div style="font-family:system-ui,Segoe UI,sans-serif;max-width:520px;margin:12vh auto;padding:24px;border:1px solid #e5e7eb;border-radius:14px">'
           . '<h1 style="font-size:20px">Something went wrong</h1><p>The request could not be completed. Go back, check whether your change was saved, and try again.</p>'
           . '<p style="color:#667085;font-size:13px">If it happens again, give this code to the administrator: <strong>' . $ref . '</strong></p>' . $detail
           . '<p><a href="javascript:history.back()">Go back</a> · <a href="index.php">Home</a></p></div>';
    });
}
