<?php
/**
 * Face data audit — checks every face registration in the database and fixes the safe problems.
 * Same checks as Face service → "Enrollment data audit" (includes/face_audit_lib.php).
 *
 *   C:\xampp\php\php.exe C:\xampp\htdocs\hris-php\tools\face_audit.php
 *       → report only (changes nothing)
 *   C:\xampp\php\php.exe C:\xampp\htdocs\hris-php\tools\face_audit.php --csv=C:\face_audit.csv
 *       → also writes every listed employee to a CSV file (open in Excel)
 *   C:\xampp\php\php.exe C:\xampp\htdocs\hris-php\tools\face_audit.php --fix=safe
 *       → fixes the safe problems: duplicate active templates, deleted/separated employees, wrong company,
 *         other face model, waiting batches with missing photo files
 *   C:\xampp\php\php.exe C:\xampp\htdocs\hris-php\tools\face_audit.php --fix=clash,legacy
 *       → also switches off the listed groups (those employees register again)
 * Fixes never delete anything (templates are switched off) and are recorded in audit_logs (face_audit_fix).
 * Command line only: whoever runs it already controls the server.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
require __DIR__ . '/../includes/auth.php';
require __DIR__ . '/../includes/face_audit_lib.php';

$fix = [];
$csv = null;
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--fix=([a-z_,]+)$/', $a, $m)) $fix = $m[1] === 'safe' ? face_data_safe_codes() : explode(',', $m[1]);
    elseif (preg_match('/^--csv=(.+)$/', $a, $m)) $csv = $m[1];
    elseif ($a === '--help' || $a === '-h') { echo "Usage: php tools/face_audit.php [--fix=safe|code,code] [--csv=FILE]\n"; exit(0); }
    else { echo "Unknown option: $a\n"; exit(2); }
}
$companies = array_map('intval', array_column(db_rows('SELECT id FROM companies'), 'id'));

echo "Face data audit — " . date('Y-m-d H:i') . ' — database ' . DB_NAME . "\n";
$keyFile = rtrim(STORAGE_PATH, '/\\') . '/.face_key';
echo 'Encryption key: ' . (defined('FACE_TEMPLATE_KEY') && FACE_TEMPLATE_KEY !== '' ? 'FACE_TEMPLATE_KEY in config.php'
     : ($keyFile && is_file($keyFile) ? (realpath($keyFile) ?: $keyFile) . ' (created ' . date('Y-m-d H:i', (int) filemtime($keyFile)) . ')' : 'storage/.face_key MISSING (a new one is made on first use)')) . "\n";
$tot = db_row('SELECT COUNT(*) AS n, SUM(samples IS NOT NULL) AS s, MIN(created_at) AS first, MAX(created_at) AS last FROM face_templates WHERE is_active = 1');
echo "Active templates: {$tot['n']} (with photos kept: " . (int) $tot['s'] . "), registered {$tot['first']} … {$tot['last']}\n";
echo 'Match threshold: ' . number_format(face_threshold(), 2) . "\n\n";

$checks = face_data_audit($companies);
$out = $csv ? fopen($csv, 'w') : null;
if ($out) fputcsv($out, ['Check', 'Severity', 'Employee no.', 'Name', 'Note']);
$problems = 0;
foreach ($checks as $c) {
    $n = count($c['rows']);
    $mark = !$n ? '  OK  ' : ['bad' => ' FIX  ', 'warn' => ' CHECK', 'info' => ' INFO '][$c['severity']];
    echo "[$mark] {$c['title']}: $n" . ($n && $c['fix'] ? "   (--fix={$c['code']}" . ($c['safe'] ? ', safe' : '') . ')' : '') . "\n";
    if ($n) {
        if ($c['severity'] !== 'info') $problems += $n;
        echo '         ' . wordwrap($c['detail'], 110, "\n         ") . "\n";
        foreach (array_slice($c['rows'], 0, 25) as $r) echo sprintf("           - %-16s %-32s %s\n", $r[1], mb_strimwidth($r[2], 0, 32, '…'), $r[3]);
        if ($n > 25) echo '           … and ' . ($n - 25) . " more" . ($csv ? '' : ' (use --csv=FILE for the full list)') . "\n";
        if ($out) foreach ($c['rows'] as $r) fputcsv($out, [$c['title'], $c['severity'], $r[1], $r[2], $r[3]]);
    }
}
if ($out) { fclose($out); echo "\nFull list written to $csv\n"; }

$calib = face_calibration($companies);
if ($calib) {
    echo "\nCalibration from {$calib['people']} registrations: same person usually " . number_format($calib['same_median'], 2)
       . ', other employees usually ' . number_format($calib['other_median'], 2) . ' (closest 5%: ' . number_format($calib['other_p05'], 2) . ')'
       . '; recommended threshold ' . number_format($calib['recommended'], 2) . "\n";
}

if ($fix) {
    echo "\nFixing…\n";
    $valid = array_column($checks, null, 'code');
    foreach ($fix as $code) {
        if (!isset($valid[$code]) || $valid[$code]['fix'] === null) { echo "  $code: no such fix\n"; continue; }
        if (!$valid[$code]['rows']) { echo "  $code: nothing to fix\n"; continue; }
        $n = face_data_fix($code, $companies, 0);
        echo "  $code: {$valid[$code]['fix']} — $n record(s) changed\n";
    }
    echo "Done. Run again without --fix to see the result.\n";
} elseif ($problems) {
    echo "\nNothing was changed. Fix the safe problems with --fix=safe; see the codes above for the others.\n";
}
