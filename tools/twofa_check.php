<?php
/**
 * Two-factor sign-in diagnosis — run on the HRIS server when authenticator codes are refused.
 *
 *   C:\xampp\php\php.exe C:\xampp\htdocs\hris-php\tools\twofa_check.php EMP-2026-0101 123456
 *       → checks the server clock, whether the saved secret can be read, and whether the code from the app matches
 *         at ANY time offset within ±10 minutes (which reveals a wrong server or phone clock)
 *   C:\xampp\php\php.exe C:\xampp\htdocs\hris-php\tools\twofa_check.php EMP-2026-0101 --diagnose
 *       → full report to send to IT / support: PHP build, code self-test, server clock, sign-in lockouts, two-factor
 *         state, session settings, and the codes the server expects right now (compare with the app)
 *   C:\xampp\php\php.exe C:\xampp\htdocs\hris-php\tools\twofa_check.php EMP-2026-0101 --reset --grace=24
 *       → turns two-factor off AND lets the account sign in with the password only for 24 hours (emergency access while
 *         the cause is fixed); audited
 *   C:\xampp\php\php.exe C:\xampp\htdocs\hris-php\tools\twofa_check.php EMP-2026-0101 --reset
 *       → turns two-factor off for that account (lost phone / locked out); the person sets it up again after signing in
 *         with the password. Recorded in the audit log.
 * Command line only: whoever runs it already controls the server.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
require __DIR__ . '/../includes/auth.php';
require __DIR__ . '/../includes/twofa.php';

$no = (string) ($argv[1] ?? '');
$arg = (string) ($argv[2] ?? '');
if ($no === '' || $arg === '') { echo "Usage: php tools/twofa_check.php EMPLOYEE-ID CODE | --diagnose | --reset [--grace=HOURS]\n"; exit(2); }
$grace = 0;
foreach (array_slice($argv, 2) as $a) if (preg_match('/^--grace=(\d{1,3})$/', $a, $m)) $grace = min(168, (int) $m[1]);
twofa_schema();
$u = db_row('SELECT u.id, u.name, u.two_factor_secret, u.two_factor_enabled_at, u.two_factor_last_step FROM users u JOIN employees e ON e.id = u.employee_id WHERE e.employee_no = ? AND e.deleted_at IS NULL', [$no]);
if (!$u) { echo "No account with Employee ID $no.\n"; exit(1); }
echo "Account: {$u['name']} ($no)\n";

if ($arg === '--diagnose') {
    $ok = function (bool $c, string $s) { echo ($c ? '   OK    ' : '   CHECK ') . $s . "\n"; };
    echo "\nPHP and code calculation\n";
    $ok(true, 'PHP ' . PHP_VERSION . ', ' . (PHP_INT_SIZE * 8) . '-bit build');
    $k = '12345678901234567890'; $pass = 0;
    foreach ([[59, '94287082'], [1111111109, '07081804'], [1234567890, '89005924'], [2000000000, '69279037']] as [$t, $w]) $pass += totp_code($k, intdiv($t, 30), 8) === $w;
    $ok($pass === 4, "Authenticator code self-test (RFC 6238 vectors): $pass/4");
    echo "\nServer clock\n";
    $ok(true, 'UTC now: ' . gmdate('Y-m-d H:i:s') . '   ·   ' . date_default_timezone_get() . ': ' . date('Y-m-d H:i:s'));
    echo "          Compare with the real time (phone with automatic time). Philippine time = UTC + 8 hours.\n";
    echo "\nAccount\n";
    $acc = db_row('SELECT u.is_active, e.employment_status, u.two_factor_exempt_until, u.must_change_password FROM users u JOIN employees e ON e.id = u.employee_id WHERE u.id = ?', [(int) $u['id']]);
    $ok((bool) $acc['is_active'], 'Login enabled: ' . ($acc['is_active'] ? 'yes' : 'NO — enable it on the employee page'));
    $ok(in_array($acc['employment_status'], ['active', 'on_leave'], true), 'Employment status: ' . $acc['employment_status']);
    $fails = (int) db_value("SELECT COUNT(*) FROM audit_logs WHERE event = 'login_failed' AND created_at > NOW() - INTERVAL ? MINUTE AND JSON_UNQUOTE(JSON_EXTRACT(new_values, '$.employee_no')) = ?", [LOGIN_LOCK_MINUTES, $no]);
    $ok($fails < LOGIN_MAX_PER_ACCOUNT, "Failed password sign-ins in the last " . LOGIN_LOCK_MINUTES . " min: $fails" . ($fails >= LOGIN_MAX_PER_ACCOUNT ? ' — LOCKED: wait ' . LOGIN_LOCK_MINUTES . ' minutes' : ''));
    $roles = array_column(db_rows('SELECT r.name FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ?', [(int) $u['id']]), 'name');
    echo "\nTwo-factor\n";
    $ok(true, 'Required for this account: ' . (twofa_required($roles) ? 'yes (' . implode(', ', $roles) . ')' : 'no'));
    $ok(true, 'Set up: ' . ($u['two_factor_enabled_at'] ? 'yes, since ' . $u['two_factor_enabled_at'] : 'no'));
    if ($acc['two_factor_exempt_until']) $ok(true, 'Emergency password-only access until: ' . $acc['two_factor_exempt_until']);
    $f2 = (int) db_value("SELECT COUNT(*) FROM audit_logs WHERE event = 'login_2fa_failed' AND auditable_id = ? AND created_at > NOW() - INTERVAL 1 HOUR", [(int) $u['id']]);
    $ok($f2 < 10, "Wrong codes in the last hour: $f2");
    if ($u['two_factor_enabled_at']) {
        $key = b32_decode(dec_value($u['two_factor_secret']));
        $ok($key !== '', $key !== '' ? 'Saved secret can be decrypted' : 'Saved secret CANNOT be decrypted (storage/.data_key changed) — reset');
        if ($key !== '') {
            $n = totp_step();
            echo '          Codes the server accepts right now: ' . totp_code($key, $n - 1) . '  ' . totp_code($key, $n) . '  ' . totp_code($key, $n + 1) . "\n";
            echo "          Compare with the HRIS entry in your app. If none is equal, the app entry is old or the clocks differ.\n";
            $last = $u['two_factor_last_step'] !== null ? (int) $u['two_factor_last_step'] : null;
            if ($last !== null) $ok($last <= $n + 1, 'Last used code time: ' . ($last > $n + 1 ? 'IN THE FUTURE by ' . round(($last - $n) * 30 / 60) . ' min (the clock was moved back) — reset fixes it' : 'normal'));
        }
    }
    echo "\nSession / browser\n";
    $ok(!ini_get('session.cookie_secure'), 'php.ini session.cookie_secure = ' . (ini_get('session.cookie_secure') ? '1 — sign-in sessions need HTTPS; open the HRIS with https:// or set it to 0 until HTTPS is ready' : '0'));
    echo "          Sign in with ONE address consistently (e.g. always http://localhost/hris-php, not sometimes 127.0.0.1).\n";
    exit(0);
}

if ($arg === '--reset') {
    twofa_disable((int) $u['id']);
    if ($grace) db_exec('UPDATE users SET two_factor_exempt_until = NOW() + INTERVAL ? HOUR WHERE id = ?', [$grace, (int) $u['id']]);
    audit(null, null, 'users', (int) $u['id'], 'two_factor_reset', ['by' => 'server command line (tools/twofa_check.php)', 'grace_hours' => $grace]);
    echo "Two-factor sign-in is now OFF for this account.\n";
    if ($grace) echo "Emergency access: this account can sign in with the PASSWORD ONLY for the next $grace hour(s). Set up two-factor again in Settings before then.\n";
    echo "Sign in with the password; if the role requires it you will be taken to Settings to set it up again.\n";
    echo "First DELETE every old \"HRIS\" entry in the authenticator app, then scan the NEW QR code.\n";
    exit(0);
}

// 1. Server clock
$tz = date_default_timezone_get();
echo "\n1. Server clock\n";
echo '   Server time (UTC):   ' . gmdate('Y-m-d H:i:s') . "\n";
echo '   Server time (' . $tz . '): ' . date('Y-m-d H:i:s') . "\n";
echo "   Compare with the real time now (e.g. time.gov or your phone with automatic time).\n";
echo "   Philippine time is UTC+8. If the time above is wrong by more than 30 seconds, codes will be refused.\n";

// 2. Secret
echo "\n2. Saved two-factor secret\n";
if (!$u['two_factor_enabled_at'] || !$u['two_factor_secret']) {
    echo "   Two-factor is not set up for this account (nothing to check). If the code is refused during SET-UP, the cause is the clock (1)\n";
    echo "   or an old entry in the app: delete old \"HRIS\" entries, press Cancel then Set up again, and scan the new QR code.\n";
    exit(0);
}
$b32 = dec_value($u['two_factor_secret']);
$key = b32_decode($b32);
if ($key === '' || strlen($key) < 10) {
    echo "   PROBLEM: the secret cannot be decrypted. storage/.data_key is not the key it was saved with\n";
    echo "   (the HRIS was reinstalled or the key replaced). Restore the original .data_key from your key backup,\n";
    echo "   or reset two-factor with:  php tools/twofa_check.php $no --reset\n";
    exit(1);
}
echo "   OK: the secret can be read (enabled " . $u['two_factor_enabled_at'] . ").\n";

// 3. Code match at any offset
echo "\n3. Your code\n";
$code = preg_replace('/\D/', '', $arg);
if (strlen($code) !== 6) { echo "   Give the 6-digit code shown in the app right now.\n"; exit(2); }
$now = totp_step();
$found = null;
for ($k = 0; $k <= 20 && $found === null; $k++) {
    foreach ($k ? [$k, -$k] : [0] as $off) if (hash_equals(totp_code($key, $now + $off), $code)) { $found = $off; break; }
}
if ($found === null && ($h = totp_hour_offset($key, $code)) !== null) {
    echo "   The code matches, but the clocks differ by about $h hour(s).\n";
    echo "   This is almost always the SERVER PC's time zone: Windows Settings → Time & language → Date & time →\n";
    echo "   set the time zone to (UTC+08:00) and turn on \"Set time automatically\". Then try again — no reset needed.\n";
    exit(1);
}
if ($found === null) {
    echo "   The code does not match this account's secret at any time within ±10 minutes.\n";
    echo "   Most likely the app entry is from an OLDER set-up (each Set up creates a new secret), or it is another account's entry.\n";
    echo "   Fix: delete the old \"HRIS\" entries in the app, then reset:  php tools/twofa_check.php $no --reset\n";
    echo "   and set it up again. (If the server clock is wrong by hours — see 1 — fix the clock first.)\n";
    exit(1);
}
$sec = $found * 30;
if (abs($found) <= 1) {
    echo "   The code MATCHES (within the allowed ±30 seconds).\n";
    $last = $u['two_factor_last_step'] !== null ? (int) $u['two_factor_last_step'] : null;
    if ($last !== null && $now + $found <= $last) echo "   Note: this exact code was already used once; codes work once. Wait for the next code (30 s).\n";
    else echo "   Sign-in should accept it. If it was refused, the code may have been typed after it changed — use the newest code.\n";
    exit(0);
}
echo "   The code matches, but " . abs($sec) . " seconds " . ($found > 0 ? 'AHEAD of' : 'BEHIND') . " the server clock.\n";
echo "   Only ±30 seconds are allowed, so the code is refused.\n";
echo "   Fix: set the clock to automatic on BOTH the server PC (Windows: Settings → Time & language → Set time automatically,\n";
echo "   time zone UTC+08:00) and the phone (Settings → Date & time → Automatic). Then try again — no reset needed.\n";
exit(1);
