<?php
/**
 * Update guard — enforces the Data Safety Policy (docs/DATA_SAFETY_POLICY.md) around every update.
 * Read-only toward the HRIS data: it never changes a table or a record. Command line only.
 *
 *   php tools/update_guard.php --before [--backup-dir=D:\HRIS-Backups] [--max-age-hours=24]
 *       Before copying a new release: checks the latest backup, the key files and the database, then saves a snapshot
 *       (tables, columns, record counts, key fingerprints) in tools/update-snapshots/. Ends with GO or NO-GO.
 *       Nothing is written into storage/ (registered faces, keys and uploads are only read).
 *   php tools/update_guard.php --after [--snapshot=FILE]
 *       After the update: compares with the latest snapshot. Ends with PASS or FAIL (exit code 1).
 *   php tools/update_guard.php --scan
 *       Before a release is packaged: scans database/*.sql and the PHP code for statements that could remove data
 *       (DROP, TRUNCATE, RENAME, DELETE without WHERE, column narrowing). Ends with CLEAN or BLOCKED (exit code 1).
 *
 * Windows: C:\xampp\php\php.exe C:\xampp\htdocs\hris-php\tools\update_guard.php --before --backup-dir=D:\HRIS-Backups
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = dirname(__DIR__);
$opt = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) $opt[$m[1]] = $m[2] ?? true;
    else { fwrite(STDERR, "Unknown argument: $a\n"); exit(2); }
}
$mode = isset($opt['scan']) ? 'scan' : (isset($opt['before']) ? 'before' : (isset($opt['after']) ? 'after' : null));
if (!$mode) { echo "Usage: php tools/update_guard.php --before [--backup-dir=DIR] | --after [--snapshot=FILE] | --scan\n"; exit(2); }

$issues = [];   // [level, text]  level: FAIL | WARN | OK
$say = function (string $level, string $text) use (&$issues) { $issues[] = [$level, $text]; printf("  [%-4s] %s\n", $level, $text); };

// ------------------------------------------------------------------------------------------------ scan (release check)
if ($mode === 'scan') {
    echo "Release scan — statements that could remove HRIS data\n";
    // Reviewed and allowed: they keep every record (column widened, legacy table kept under a new name).
    $allowed = [
        'database/08_organization.sql|MODIFY employment_type'  => 'widens employment_type to VARCHAR(40); no data lost',
        'database/10_hr_programs.sql|MODIFY benefit_type'      => 'widens benefit_type to VARCHAR(40); no data lost',
        'database/29_access_levels.sql|MODIFY value TEXT'      => 'widens app_settings.value to TEXT; no data lost',
        'includes/schema_check.php|RENAME TABLE'               => 'one-time: keeps the old allowance table as employee_allowances_legacy',
        'includes/auth.php|MODIFY value TEXT'                  => 'widens app_settings.value to TEXT (runs only when permissions change)',
        'includes/hrx_lib.php|MODIFY benefit_type VARCHAR(40)' => 'removes an old value check; type stays VARCHAR(40)',
        'includes/org_lib.php|MODIFY employment_type VARCHAR(40)' => 'removes an old value check; type stays VARCHAR(40)',
        'tools/update_guard.php|'                              => 'this scanner (patterns only)',
    ];
    $sqlPatterns = [
        '/\bDROP\s+(TABLE|DATABASE|SCHEMA|VIEW|TRIGGER|PROCEDURE|FUNCTION|INDEX)\b/i' => 'DROP',
        // DROP CONSTRAINT / CHECK / INDEX / KEY removes a rule or an index, never stored data
        '/\bALTER\s+TABLE\b[^;]*\bDROP\s+(?!CONSTRAINT\b|CHECK\b|INDEX\b|KEY\b|FOREIGN\s+KEY\b|PRIMARY\s+KEY\b)/is' => 'ALTER … DROP (column/partition)',
        '/\bTRUNCATE\b/i'                                                            => 'TRUNCATE',
        '/\bRENAME\s+TABLE\b/i'                                                      => 'RENAME TABLE',
        '/\bALTER\s+TABLE\b[^;]*\b(MODIFY|CHANGE)\b[^;]*/is'                         => 'MODIFY/CHANGE (must only widen)',
        '/\bDELETE\s+FROM\s+[`\w]+\s*;/i'                                            => 'DELETE without WHERE',
        '/\bUPDATE\s+[`\w]+\s+SET\b(?:(?!\bWHERE\b)[^;])*;/is'                       => 'UPDATE without WHERE',
    ];
    $files = glob($root . '/database/*.sql') ?: [];
    // Plain recursive scandir (works on every file system; some report no entries to RecursiveDirectoryIterator)
    $walk = function (string $dir) use (&$walk, &$files, $root): void {
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') continue;
            $path = $dir . '/' . $name;
            $rel = substr($path, strlen($root) + 1);
            if (is_dir($path)) { if (!in_array($rel, ['includes/vendor', 'assets', 'storage', '.git'], true)) $walk($path); }
            elseif (str_ends_with($name, '.php')) $files[] = $path;
        }
    };
    $walk($root);
    $phpCount = count(array_filter($files, fn ($f) => str_ends_with($f, '.php')));
    if ($phpCount < 50) { echo "  [FAIL] Only $phpCount PHP files found — the scan cannot be trusted. Run it from the HRIS folder.\n"; exit(1); }
    echo "  Scanning " . count($files) . " files ($phpCount PHP, " . (count($files) - $phpCount) . " SQL)\n";
    $found = 0;
    foreach ($files as $file) {
        $rel = str_replace('\\', '/', substr($file, strlen($root) + 1));
        $text = (string) file_get_contents($file);
        if (str_ends_with($rel, '.php')) {
            // PHP: only SQL inside string literals counts (comments and code do not) — PHP's own tokenizer, no regex limits
            $parts = [];
            foreach (token_get_all($text) as $tok) {
                if (is_array($tok) && in_array($tok[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) $parts[] = $tok[1];
            }
            $text = implode(";\n", $parts);
            $patterns = array_filter($sqlPatterns, fn ($k) => !str_contains($k, 'UPDATE') && !str_contains($k, 'DELETE'), ARRAY_FILTER_USE_KEY);
        } else {
            $text = preg_replace('/--[^\n]*/', '', $text);     // SQL comments
            $patterns = $sqlPatterns;
        }
        foreach ($patterns as $re => $label) {
            if (!preg_match_all($re, $text, $hits)) continue;
            foreach ($hits[0] as $hit) {
                $snippet = trim(preg_replace('/\s+/', ' ', mb_substr($hit, 0, 110)));
                if (preg_match('/^(ftruncate|truncate\()/i', $snippet)) continue;
                $ok = null;
                foreach ($allowed as $key => $why) {
                    [$af, $as] = explode('|', $key, 2);
                    if ($rel === $af && ($as === '' || stripos($snippet, $as) !== false)) { $ok = $why; break; }
                }
                if ($ok) { $say('OK', "$rel: $label — allowed: $ok"); continue; }
                $found++;
                $say('FAIL', "$rel: $label — $snippet");
            }
        }
    }
    echo $found ? "\nBLOCKED: $found statement(s) could remove or overwrite data. Make them additive, or review and add them to the allow-list with the reason.\n"
                : "\nCLEAN: no statement in the release removes or overwrites existing data.\n";
    exit($found ? 1 : 0);
}

// ------------------------------------------------------------------------------------------------ before / after
require $root . '/includes/config.php';
require_once $root . '/includes/config_defaults.php';
require_once $root . '/includes/db.php';
$storage = rtrim(realpath(STORAGE_PATH) ?: STORAGE_PATH, '/\\');
$snapDir = __DIR__ . '/update-snapshots';          // outside storage/: updates and checks never write there (tools/ is closed to the web)
$oldSnapDir = $storage . '/update-snapshots';      // snapshots made by earlier versions (read only)

/** Current state: tables (columns + record counts) and key fingerprints. Read-only. */
$state = function () use ($storage): array {
    $db = db();
    $tables = [];
    $rows = $db->query("SELECT table_name, table_type FROM information_schema.tables WHERE table_schema = DATABASE() ORDER BY table_name")->fetch_all(MYSQLI_NUM);
    foreach ($rows as [$t, $type]) {
        if ($type !== 'BASE TABLE') continue;
        $cols = array_column($db->query("SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = '" . $db->real_escape_string($t) . "' ORDER BY ordinal_position")->fetch_all(MYSQLI_NUM), 0);
        $count = (int) $db->query('SELECT COUNT(*) FROM `' . str_replace('`', '', $t) . '`')->fetch_row()[0];
        $tables[$t] = ['rows' => $count, 'columns' => $cols];
    }
    $keys = [];
    foreach (['.face_key' => 'FACE_TEMPLATE_KEY', '.data_key' => 'DATA_ENCRYPTION_KEY'] as $file => $const) {
        $val = defined($const) && constant($const) !== '' ? (string) constant($const) : (is_file("$storage/$file") ? (string) file_get_contents("$storage/$file") : null);
        $keys[$file] = $val === null ? null : substr(hash('sha256', 'fingerprint|' . trim($val)), 0, 16);   // fingerprint only, never the key
    }
    return ['taken_at' => date('c'), 'database' => DB_NAME, 'tables' => $tables, 'keys' => $keys];
};

/**
 * Can the current keys open the data already stored? Read-only: decrypts ONE stored sample per key, never creates a key.
 * Returns [file => ['used' => bool, 'present' => bool, 'opens' => ?bool]].
 */
$keyTest = function () use ($storage): array {
    $db = db();
    $load = function (string $const, string $file) use ($storage): ?string {
        $b64 = defined($const) && constant($const) !== '' ? (string) constant($const) : (is_file("$storage/$file") ? trim((string) file_get_contents("$storage/$file")) : null);
        if ($b64 === null) return null;
        $k = base64_decode($b64, true);
        return ($k !== false && strlen($k) === 32) ? $k : '';
    };
    $gcm = fn (string $key, string $blob) => openssl_decrypt(substr($blob, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($blob, 0, 12), substr($blob, 12, 16)) !== false;
    $out = [];
    // Face templates: "\x01" + iv(12) + tag(16) + ciphertext
    $face = null;
    try { $face = $db->query("SELECT embedding FROM face_templates WHERE embedding IS NOT NULL AND LEFT(embedding, 1) = CHAR(1) ORDER BY id DESC LIMIT 1")->fetch_row()[0] ?? null; } catch (Throwable $e) { $face = null; }
    $fk = $load('FACE_TEMPLATE_KEY', '.face_key');
    $out['.face_key'] = ['used' => $face !== null, 'present' => $fk !== null, 'opens' => ($face !== null && $fk) ? $gcm($fk, substr($face, 1)) : null];
    // Encrypted ID / bank numbers and case notes: "enc1:" + base64(iv + tag + ciphertext)
    $enc = null;
    foreach (['employee_bank_accounts' => 'account_number', 'employee_benefits' => 'membership_no', 'disciplinary_cases' => 'incident', 'disciplinary_case_events' => 'details'] as $t => $c) {
        try { $enc = $db->query("SELECT `$c` FROM `$t` WHERE `$c` LIKE 'enc1:%' LIMIT 1")->fetch_row()[0] ?? null; } catch (Throwable $e) { $enc = null; }
        if ($enc) break;
    }
    $dk = $load('DATA_ENCRYPTION_KEY', '.data_key');
    $raw = $enc ? base64_decode(substr($enc, 5), true) : false;
    $out['.data_key'] = ['used' => (bool) $enc, 'present' => $dk !== null, 'opens' => ($enc && $dk && $raw !== false) ? $gcm($dk, $raw) : null];
    return $out;
};
$reportKeys = function (array $kt) use ($say): void {
    foreach ($kt as $file => $k) {
        if ($k['used'] && !$k['present']) $say('FAIL', "storage/$file is MISSING but the database holds data locked with it. Restore the original key file from its offline copy first.");
        elseif ($k['used'] && $k['opens'] === false) $say('FAIL', "storage/$file does NOT open the stored data (wrong key, e.g. from another server or a new install). Restore the original key file.");
        elseif ($k['used']) $say('OK', "storage/$file opens the stored data — keep its offline copy");
        elseif ($k['present']) $say('OK', "storage/$file present (no data locked with it yet)");
        else $say('OK', "storage/$file not created yet (nothing locked with it)");
    }
};

// Short-lived tables: fewer records after an update is normal (expired sessions, attempts, one-time codes)
$volatile = fn (string $t) => (bool) preg_match('/session|attempt|token|challenge|rate|cache|queue|otp|reset|presence|lock/i', $t);

if ($mode === 'before') {
    echo "Pre-update check — " . date('Y-m-d H:i') . " — database " . DB_NAME . "\n";
    // 1. Backup
    $dir = $opt['backup-dir'] ?? (defined('BACKUP_DIR') ? BACKUP_DIR : null);
    $maxAge = (float) ($opt['max-age-hours'] ?? 24);
    if (!$dir || $dir === true) {
        $say('FAIL', 'No backup folder given. Run tools\\backup_hris.bat, then add --backup-dir=<its BACKUP_ROOT> (e.g. D:\\HRIS-Backups).');
    } elseif (!is_dir($dir)) {
        $say('FAIL', "Backup folder not found: $dir");
    } else {
        $latest = null;
        foreach (glob(rtrim($dir, '/\\') . '/*/hris.sql') ?: [] as $f) if (!$latest || filemtime($f) > filemtime($latest)) $latest = $f;
        if (!$latest) $say('FAIL', "No database backup (…\\<date>\\hris.sql) in $dir. Run tools\\backup_hris.bat first.");
        else {
            $age = (time() - filemtime($latest)) / 3600;
            $size = filesize($latest);
            if ($size < 1000) $say('FAIL', "Latest backup is empty or broken ($size bytes): $latest");
            elseif ($age > $maxAge) $say('FAIL', sprintf('Latest backup is %.0f hours old (limit %.0f): %s — run tools\\backup_hris.bat now.', $age, $maxAge, $latest));
            else $say('OK', sprintf('Backup %s, %.1f MB, %.1f hours old', $latest, $size / 1048576, $age));
        }
    }
    // 2. Database + keys
    try {
        $s = $state();
        $total = array_sum(array_column($s['tables'], 'rows'));
        $say('OK', count($s['tables']) . " tables, $total records readable");
        $reportKeys($keyTest());
        if (!array_filter($issues, fn ($i) => $i[0] === 'FAIL')) {      // a snapshot only for an update that may go ahead
            if (!is_dir($snapDir)) @mkdir($snapDir, 0770, true);
            $file = $snapDir . '/before_' . date('Ymd_His') . '.json';
            if (@file_put_contents($file, json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) === false) $say('FAIL', "Could not save the snapshot in $snapDir (folder not writable).");
            else $say('OK', 'Snapshot saved: ' . (realpath($file) ?: $file));
        }
    } catch (Throwable $e) {
        $say('FAIL', 'Database not readable: ' . $e->getMessage());
    }
    $fail = count(array_filter($issues, fn ($i) => $i[0] === 'FAIL'));
    echo $fail ? "\nNO-GO: fix the $fail item(s) above before updating. Nothing was changed.\n"
               : "\nGO: back-up confirmed and snapshot saved. Copy the new files (the release has no includes/config.php and no storage/), open the HRIS once, then run --after.\n";
    exit($fail ? 1 : 0);
}

// after
echo "Post-update check — " . date('Y-m-d H:i') . " — database " . DB_NAME . "\n";
$snap = $opt['snapshot'] ?? null;
if (!$snap || $snap === true) {
    $all = array_merge(glob($snapDir . '/before_*.json') ?: [], glob($oldSnapDir . '/before_*.json') ?: []);
    usort($all, fn ($a, $b) => strcmp(basename($a), basename($b)));   // newest last, wherever it was saved
    $snap = end($all) ?: null;
}
if (!$snap || !is_file($snap)) { echo "  [FAIL] No snapshot found. Run --before before an update.\n"; exit(1); }
$old = json_decode((string) file_get_contents($snap), true);
echo "  Comparing with $snap (" . ($old['taken_at'] ?? '?') . ")\n";
try { $now = $state(); } catch (Throwable $e) { echo '  [FAIL] Database not readable: ' . $e->getMessage() . "\n"; exit(1); }
foreach ($old['tables'] as $t => $info) {
    if (!isset($now['tables'][$t])) { $say('FAIL', "Table `$t` is missing (had {$info['rows']} records)."); continue; }
    $lostCols = array_diff($info['columns'], $now['tables'][$t]['columns']);
    if ($lostCols) $say('FAIL', "Table `$t` lost column(s): " . implode(', ', $lostCols));
    $diff = $now['tables'][$t]['rows'] - $info['rows'];
    if ($diff < 0) $say($volatile($t) ? 'WARN' : 'FAIL', "Table `$t` has " . abs($diff) . " fewer records ({$info['rows']} → {$now['tables'][$t]['rows']})" . ($volatile($t) ? ' — short-lived records, normal' : ''));
}
$new = array_diff(array_keys($now['tables']), array_keys($old['tables']));
if ($new) $say('OK', 'New tables added by the update: ' . implode(', ', $new));
foreach ($old['keys'] as $k => $fp) {
    $cur = $now['keys'][$k] ?? null;
    if ($fp !== null && $cur !== $fp) $say('FAIL', "storage/$k changed or is missing — encrypted data and face registrations cannot be read. Restore the original key file now.");
}
$reportKeys($keyTest());
$fail = count(array_filter($issues, fn ($i) => $i[0] === 'FAIL'));
if (!$fail) $say('OK', count($now['tables']) . ' tables checked: no table, column or record lost; keys unchanged');
echo $fail ? "\nFAIL: $fail problem(s). Do not continue: restore the previous folder and the backup taken before the update (docs/DATA_SAFETY_POLICY.md, step 6).\n"
           : "\nPASS: the update kept all existing HRIS data.\n";
exit($fail ? 1 : 0);
