<?php
/**
 * Two-factor sign-in (TOTP, RFC 6238): 6-digit codes that change every 30 seconds, from an authenticator app
 * (Google Authenticator, Microsoft Authenticator, Authy, …). No SMS, no internet needed on the phone.
 *
 *  - Policy set by the System Administrator (Administration → Company → Two-factor sign-in):
 *      off       no codes are asked (setups are kept and work again when turned back on)
 *      optional  (default) users without two-factor get a Yes / No pop-up after signing in; No asks again after 30 days
 *      required  forced set-up for the selected access levels (default list: TWO_FACTOR_REQUIRED_ROLES); optional for the rest
 *  - Secret: 160 random bits, stored ENCRYPTED (users.two_factor_secret, enc_value → AES-256-GCM with storage/.data_key).
 *  - A code is accepted within ±30 seconds (clock drift) and only once (users.two_factor_last_step blocks replay).
 *  - 10 one-time recovery codes for a lost phone, stored only as password hashes (users.two_factor_recovery).
 *  - Sign-in: password first, then login_2fa.php; wrong codes are limited (TWO_FACTOR_MAX_TRIES, then back to the password).
 *  - An administrator (users.manage) can reset a user's two-factor; every change is audited.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/crypto.php';
require_once __DIR__ . '/edition.php';           // app_settings (the administrator's two-factor policy)

if (!defined('TWO_FACTOR_REQUIRED_ROLES')) define('TWO_FACTOR_REQUIRED_ROLES', ['super_admin', 'hr_head', 'finance', 'management']);
const TWO_FACTOR_ISSUER = 'HRIS';
const TWO_FACTOR_MAX_TRIES = 5;           // wrong codes before the sign-in starts over
const TWO_FACTOR_PENDING_SECONDS = 300;   // time allowed between the password and the code
const TWO_FACTOR_RECOVERY_COUNT = 10;

function twofa_schema(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $have = array_column(db()->query('SHOW COLUMNS FROM users')->fetch_all(MYSQLI_ASSOC), 'Field');
        $add = [];
        if (!in_array('two_factor_enabled_at', $have, true)) $add[] = 'ADD COLUMN two_factor_enabled_at DATETIME NULL';
        if (!in_array('two_factor_last_step', $have, true)) $add[] = 'ADD COLUMN two_factor_last_step BIGINT NULL';
        if (!in_array('two_factor_recovery', $have, true)) $add[] = 'ADD COLUMN two_factor_recovery TEXT NULL';
        if (!in_array('two_factor_exempt_until', $have, true)) $add[] = 'ADD COLUMN two_factor_exempt_until DATETIME NULL';
        if (!in_array('two_factor_prompt_no_at', $have, true)) $add[] = 'ADD COLUMN two_factor_prompt_no_at DATETIME NULL';
        if ($add) db()->query('ALTER TABLE users ' . implode(', ', $add));
    } catch (Throwable $e) {
        error_log('twofa_schema: ' . $e->getMessage());
    }
}

// ---------------------------------------------------------------- Base32 (RFC 4648) and TOTP (RFC 6238 / RFC 4226)

function b32_encode(string $bin): string
{
    $alpha = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split($bin) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    $out = '';
    foreach (str_split($bits, 5) as $chunk) $out .= $alpha[bindec(str_pad($chunk, 5, '0', STR_PAD_RIGHT))];
    return $out;
}

function b32_decode(string $s): string
{
    $alpha = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $s = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $s));
    $bits = '';
    foreach (str_split($s) as $c) { $i = strpos($alpha, $c); if ($i === false) return ''; $bits .= str_pad(decbin($i), 5, '0', STR_PAD_LEFT); }
    $out = '';
    foreach (str_split($bits, 8) as $byte) if (strlen($byte) === 8) $out .= chr(bindec($byte));
    return $out;
}

/** The 6-digit code for a key (raw bytes) at a 30-second step. */
function totp_code(string $key, int $step, int $digits = 6): string
{
    // 8-byte big-endian counter, built from two 32-bit halves so it also works on 32-bit PHP builds (pack 'J' does not)
    $h = hash_hmac('sha1', pack('NN', intdiv($step, 4294967296), $step % 4294967296), $key, true);
    $o = ord($h[19]) & 0x0f;
    $v = ((ord($h[$o]) & 0x7f) << 24) | (ord($h[$o + 1]) << 16) | (ord($h[$o + 2]) << 8) | ord($h[$o + 3]);
    return str_pad((string) ($v % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
}

function totp_step(?int $time = null): int
{
    return intdiv($time ?? time(), 30);
}

/** Matches a code against a key within ±1 step; returns the matching step or null. $after: steps already used. */
function totp_match(string $key, string $code, ?int $after = null, ?int $time = null): ?int
{
    $code = preg_replace('/\D/', '', $code);
    if (strlen($code) !== 6) return null;
    $now = totp_step($time);
    foreach ([0, -1, 1] as $w) {
        $step = $now + $w;
        if ($after !== null && $step <= $after) continue;               // a code is used once
        if (hash_equals(totp_code($key, $step), $code)) return $step;
    }
    return null;
}

/**
 * Why a 6-digit code was refused, in plain words (shown only after the password was accepted, or during set-up):
 * the code was already used, the clocks differ (matches at another time), or it belongs to another / older app entry.
 */
function twofa_refusal_hint(string $key, string $code, ?int $lastStep): string
{
    $code = preg_replace('/\D/', '', $code);
    if ($key === '' || strlen($code) !== 6) return 'Enter the 6-digit code shown in your authenticator app.';
    $now = totp_step();
    for ($k = 0; $k <= 20; $k++) {
        foreach ($k ? [$k, -$k] : [0] as $off) {
            if (!hash_equals(totp_code($key, $now + $off), $code)) continue;
            if (abs($off) <= 1) return ($lastStep !== null && $now + $off <= $lastStep) ? 'That code was already used. Wait for the next code (it changes every 30 seconds).' : 'That code just expired. Enter the newest code.';
            $min = max(1, (int) round(abs($off) * 30 / 60));
            return "The code is correct, but your phone's clock and the server's clock differ by about $min minute(s). Set the date and time to automatic on your phone; if it already is, ask IT to check the server clock (time zone UTC+08:00, set automatically).";
        }
    }
    if (($h = totp_hour_offset($key, $code)) !== null) {
        return "The code is correct, but the clocks differ by about $h hour(s). This usually means the SERVER PC's time zone is wrong: ask IT to set it to UTC+08:00 with the time set automatically (and the phone's time to automatic).";
    }
    return 'That code does not match. If you set up two-factor more than once, delete the older "HRIS" entries in your authenticator app and use the newest one.';
}

/** Whole-hour clock difference (wrong time zone with a hand-set clock): hours, or null. Checks ±14 hours. */
function totp_hour_offset(string $key, string $code): ?int
{
    $now = totp_step();
    for ($h = 1; $h <= 14; $h++) foreach ([$h, -$h] as $sign) foreach ([0, -1, 1] as $w) {
        if (hash_equals(totp_code($key, $now + $sign * 120 + $w), $code)) return $h;
    }
    return null;
}

// ---------------------------------------------------------------- per user

function twofa_user(int $uid): ?array
{
    twofa_schema();
    return db_row('SELECT id, name, two_factor_secret, two_factor_enabled_at, two_factor_last_step, two_factor_recovery FROM users WHERE id = ?', [$uid]);
}

function twofa_enabled(int $uid): bool
{
    $u = twofa_user($uid);
    return $u && $u['two_factor_enabled_at'] && $u['two_factor_secret'];
}

/** Temporarily exempt from the requirement (set on the server: tools/twofa_check.php ID --reset --grace=HOURS)? */
function twofa_exempt(int $uid): bool
{
    twofa_schema();
    return (bool) db_value('SELECT 1 FROM users WHERE id = ? AND two_factor_exempt_until > NOW()', [$uid]);
}

const TWO_FACTOR_MODES = ['off' => 'Off', 'optional' => 'Optional — ask each user Yes / No after signing in', 'required' => 'Required for selected access levels'];
const TWO_FACTOR_PROMPT_DAYS = 30;                 // after "No", ask again after this many days

/** The administrator's policy: ['mode' => off|optional|required, 'roles' => [...]] (default: optional). */
function twofa_policy(): array
{
    static $p = null;
    if ($p !== null) return $p;
    app_settings_schema();
    $mode = 'optional'; $roles = TWO_FACTOR_REQUIRED_ROLES;
    try {
        $m = (string) db_value("SELECT value FROM app_settings WHERE name = 'twofa_mode'");
        if (isset(TWO_FACTOR_MODES[$m])) $mode = $m;
        $r = json_decode((string) db_value("SELECT value FROM app_settings WHERE name = 'twofa_roles'"), true);
        if (is_array($r)) $roles = array_values(array_filter($r, 'is_string'));
    } catch (Throwable $e) { error_log('twofa_policy: ' . $e->getMessage()); }
    return $p = ['mode' => $mode, 'roles' => $roles];
}

function twofa_set_policy(string $mode, array $roles, int $userId): void
{
    if (!isset(TWO_FACTOR_MODES[$mode])) return;
    app_settings_schema();
    foreach (['twofa_mode' => $mode, 'twofa_roles' => json_encode(array_values($roles))] as $k => $v) {
        db_exec('INSERT INTO app_settings (name, value, updated_by, updated_at) VALUES (?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE value = VALUES(value), updated_by = VALUES(updated_by), updated_at = NOW()', [$k, $v, $userId]);
    }
}

/** Is two-factor in use at all (asked at sign-in for those who set it up)? */
function twofa_active(): bool
{
    return twofa_policy()['mode'] !== 'off';
}

/** Is two-factor required for these roles? Only in "required" mode, for the selected access levels. */
function twofa_required(array $roles): bool
{
    $p = twofa_policy();
    return $p['mode'] === 'required' && (bool) array_intersect($roles, $p['roles']);
}

/** Should this user get the Yes / No pop-up after signing in? */
function twofa_should_prompt(int $uid, array $roles): bool
{
    if (!twofa_active() || twofa_required($roles) || twofa_enabled($uid)) return false;
    return !db_value('SELECT 1 FROM users WHERE id = ? AND two_factor_prompt_no_at > NOW() - INTERVAL ? DAY', [$uid, TWO_FACTOR_PROMPT_DAYS]);
}

/** New secret for set-up (Base32, 32 characters = 160 bits). */
function twofa_new_secret(): string
{
    return b32_encode(random_bytes(20));
}

function twofa_uri(string $secretB32, string $account, string $issuer): string
{
    $issuer = trim($issuer) !== '' ? $issuer : TWO_FACTOR_ISSUER;
    return 'otpauth://totp/' . rawurlencode($issuer . ':' . $account) . '?secret=' . $secretB32 . '&issuer=' . rawurlencode($issuer) . '&algorithm=SHA1&digits=6&period=30';
}

/** Recovery codes: returns the plain codes (shown once); stores only their hashes. */
function twofa_new_recovery(int $uid): array
{
    $codes = [];
    for ($i = 0; $i < TWO_FACTOR_RECOVERY_COUNT; $i++) {
        $raw = strtolower(b32_encode(random_bytes(5)));              // 8 characters
        $codes[] = substr($raw, 0, 4) . '-' . substr($raw, 4, 4);
    }
    db_exec('UPDATE users SET two_factor_recovery = ? WHERE id = ?', [json_encode(array_map(fn ($c) => password_hash(str_replace('-', '', $c), PASSWORD_DEFAULT), $codes)), $uid]);
    return $codes;
}

function twofa_recovery_left(int $uid): int
{
    $u = twofa_user($uid);
    $h = json_decode((string) ($u['two_factor_recovery'] ?? ''), true);
    return is_array($h) ? count($h) : 0;
}

/** Turns two-factor on with a confirmed secret. Returns the recovery codes. */
function twofa_enable(int $uid, string $secretB32, int $usedStep): array
{
    twofa_schema();
    db_exec('UPDATE users SET two_factor_secret = ?, two_factor_enabled_at = NOW(), two_factor_last_step = ?, two_factor_exempt_until = NULL WHERE id = ?', [enc_value($secretB32), $usedStep, $uid]);
    return twofa_new_recovery($uid);
}

function twofa_disable(int $uid): void
{
    twofa_schema();
    db_exec('UPDATE users SET two_factor_secret = NULL, two_factor_enabled_at = NULL, two_factor_last_step = NULL, two_factor_recovery = NULL WHERE id = ?', [$uid]);
}

/**
 * Checks a sign-in code: an authenticator code (once per step) or a recovery code (used up).
 * Returns 'code', 'recovery' or null.
 */
function twofa_check(int $uid, string $input): ?string
{
    $u = twofa_user($uid);
    if (!$u || !$u['two_factor_enabled_at']) return null;
    $digits = preg_replace('/\D/', '', $input);
    if (strlen($digits) === 6 && !preg_match('/[A-Za-z]/', $input)) {          // 6 digits with any separators (space, NBSP, dash)
        $key = b32_decode(dec_value($u['two_factor_secret']));
        if ($key === '') return null;
        $step = totp_match($key, $digits, $u['two_factor_last_step'] !== null ? (int) $u['two_factor_last_step'] : null);
        if ($step === null) return null;
        // Record the step; the WHERE makes two simultaneous uses of the same code impossible
        $ok = db_exec('UPDATE users SET two_factor_last_step = ? WHERE id = ? AND (two_factor_last_step IS NULL OR two_factor_last_step < ?)', [$step, $uid, $step]);
        return $ok ? 'code' : null;
    }
    $plain = strtolower(preg_replace('/[^A-Za-z2-7]/', '', $input));
    if (strlen($plain) !== 8) return null;
    $hashes = json_decode((string) $u['two_factor_recovery'], true) ?: [];
    foreach ($hashes as $i => $h) {
        if (password_verify($plain, $h)) {
            unset($hashes[$i]);
            db_exec('UPDATE users SET two_factor_recovery = ? WHERE id = ?', [json_encode(array_values($hashes)), $uid]);
            return 'recovery';
        }
    }
    return null;
}
