<?php
/**
 * Clock-in load test — "all staff clock in within the morning rush, each punch under 2 seconds".
 *
 * RUN IT ON A TEST COPY of the HRIS (same server hardware, a copy of the database), never on the live system.
 * It sends REAL clock-in requests to attendance_punch.php over HTTP, the same request a phone sends (selfie, GPS,
 * face descriptor), so it measures the whole stack: Apache, PHP, face check, selfie storage, database.
 *
 *   C:\xampp\php\php.exe C:\xampp\htdocs\hris-php\tools\load_test_clockin.php --url=https://hris-test.local/hris-php --confirm-test-copy
 *
 * Options:
 *   --url=URL             the HRIS address to test (required), e.g. http://localhost/hris-php
 *   --employees=N         simulated employees, one clock-in each (default 50; use your real headcount)
 *   --window=MIN          minutes in which everyone clocks in (default 15)
 *   --target=SEC          pass mark per punch in seconds (default 2)
 *   --company=ID          company the test employees belong to (default: the first company)
 *   --insecure            accept a self-signed HTTPS certificate (test servers only)
 *   --keep                do not delete the test employees afterwards (for inspection)
 *   --confirm-test-copy   required: confirms this is a test copy
 *
 * What it does: (1) creates N test employees "LT-<run>-0001…" with staff logins and enrolled face templates;
 * (2) signs each one in over HTTP; (3) during the window, each sends one Time In at a random moment (arrivals peak in the
 * middle of the window, like a real rush); (4) prints average, 95th percentile and slowest time per punch, errors and peak
 * concurrency, PASS / FAIL against the target, and writes the results to a CSV next to this file; (5) deletes everything
 * it created (punches, time records, selfies, templates, accounts, employees) — also when interrupted by an error.
 * Command line only (the tools folder is blocked from the web). Needs no PHP extension beyond the standard ones.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
require __DIR__ . '/../includes/attendance_lib.php';
require __DIR__ . '/../includes/face_lib.php';
require __DIR__ . '/../includes/approvals.php';
require __DIR__ . '/../includes/accounts.php';
require __DIR__ . '/../includes/password_policy.php';

$o = getopt('', ['url:', 'employees::', 'window::', 'target::', 'company::', 'insecure', 'keep', 'confirm-test-copy']);
$url = rtrim((string) ($o['url'] ?? ''), '/');
if ($url === '' || !preg_match('#^https?://#', $url)) { fwrite(STDERR, "Give the HRIS address: --url=http://localhost/hris-php\n"); exit(2); }
if (!isset($o['confirm-test-copy'])) {
    fwrite(STDERR, "This test creates employees and clock-ins. Run it only on a TEST COPY, then add --confirm-test-copy.\n"); exit(2);
}
$n = max(1, min(5000, (int) ($o['employees'] ?? 50)));
$window = max(0.1, (float) ($o['window'] ?? 15));
$target = max(0.1, (float) ($o['target'] ?? 2));
$insecure = isset($o['insecure']);
$cid = (int) ($o['company'] ?? 0) ?: (int) db_value('SELECT MIN(id) FROM companies');
$site = db_row('SELECT id, latitude, longitude FROM work_locations WHERE company_id = ? AND is_active = 1 AND latitude IS NOT NULL ORDER BY id LIMIT 1', [$cid]);
$photo = (string) @file_get_contents(__DIR__ . '/load_test_selfie.jpg');
if ($photo === '') { fwrite(STDERR, "tools/load_test_selfie.jpg is missing.\n"); exit(2); }
$run = date('md-His');
$created = [];          // employee ids
$ua = 'HRIS-LoadTest/1.0';
$t0 = microtime(true);

function say(string $s): void { echo $s, PHP_EOL; }

/** One HTTP request (blocking) — used for the sign-ins. Returns [status, headers, body]. */
function http_once(string $method, string $url, array $headers, string $body, bool $insecure): array
{
    $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'content' => $body, 'ignore_errors' => true,
                                             'follow_location' => 0, 'timeout' => 30],
                                  'ssl' => ['verify_peer' => !$insecure, 'verify_peer_name' => !$insecure]]);
    $res = @file_get_contents($url, false, $ctx);
    $hdr = $http_response_header ?? [];
    $status = 0;
    if ($hdr && preg_match('#HTTP/\S+ (\d{3})#', $hdr[0], $m)) $status = (int) $m[1];
    return [$status, $hdr, (string) $res];
}

function cookie_from(array $hdr, string &$jar): void
{
    foreach ($hdr as $h) if (stripos($h, 'Set-Cookie:') === 0 && preg_match('/Set-Cookie:\s*([^=]+)=([^;]*)/i', $h, $m)) {
        $jar = preg_replace('/(^|; )' . preg_quote($m[1], '/') . '=[^;]*/', '', $jar);
        $jar = trim($jar . '; ' . $m[1] . '=' . $m[2], '; ');
    }
}

/** Tables that reference $table.id (from the database's own catalogue): [[child table, column, nullable], …] */
function lt_children(string $table): array
{
    static $cache = [];
    if (isset($cache[$table])) return $cache[$table];
    $rows = db_rows("SELECT k.TABLE_NAME t, k.COLUMN_NAME c, c.IS_NULLABLE n FROM information_schema.KEY_COLUMN_USAGE k
                     JOIN information_schema.COLUMNS c ON c.TABLE_SCHEMA = k.TABLE_SCHEMA AND c.TABLE_NAME = k.TABLE_NAME AND c.COLUMN_NAME = k.COLUMN_NAME
                     WHERE k.TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = ? AND k.REFERENCED_COLUMN_NAME = 'id'", [$table]);
    $out = [];
    foreach ($rows as $r) if (preg_match('/^[a-z0-9_]+$/i', $r['t'] . $r['c'])) $out[] = [$r['t'], $r['c'], $r['n'] === 'YES'];
    return $cache[$table] = $out;
}

/**
 * Deletes rows of $table by id, after their dependants: rows OWNED by them (an employee_id / user_id link, or a required link)
 * are deleted the same way; optional links elsewhere (e.g. approved_by) are cleared; the audit log is kept (user detached).
 */
function lt_purge(string $table, array $ids, int $depth = 0): void
{
    $ids = array_values(array_unique(array_map('intval', $ids)));
    if (!$ids || $depth > 6 || !preg_match('/^[a-z0-9_]+$/i', $table)) return;
    $in = db_in(count($ids));
    foreach (lt_children($table) as [$ct, $cc, $nullable]) {
        $owned = !$nullable || in_array($cc, ['employee_id', 'user_id'], true);
        if ($ct === 'audit_logs' || ($nullable && !$owned) || $ct === $table) {
            if ($nullable) db_exec("UPDATE `$ct` SET `$cc` = NULL WHERE `$cc` IN ($in)", $ids);
            continue;
        }
        $hasId = (bool) db_value("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'id'", [$ct]);
        if ($hasId) lt_purge($ct, array_column(db_rows("SELECT id FROM `$ct` WHERE `$cc` IN ($in)", $ids), 'id'), $depth + 1);
        else db_exec("DELETE FROM `$ct` WHERE `$cc` IN ($in)", $ids);
    }
    db_exec("DELETE FROM `$table` WHERE id IN ($in)", $ids);
}

function cleanup(array $ids): void
{
    if (!$ids) return;
    $in = db_in(count($ids));
    foreach (db_rows("SELECT snapshot_path FROM attendance_punches WHERE employee_id IN ($in)", $ids) as $p) {
        if ($p['snapshot_path']) @unlink(rtrim(STORAGE_PATH, '/\\') . '/' . $p['snapshot_path']);
    }
    foreach ($ids as $id) { $dir = rtrim(STORAGE_PATH, '/\\') . '/attendance/' . $id; if (is_dir($dir)) { foreach (glob("$dir/*/*") ?: [] as $f) @unlink($f); foreach (glob("$dir/*") ?: [] as $d) @rmdir($d); @rmdir($dir); } }
    $users = array_map('intval', array_column(db_rows("SELECT id FROM users WHERE employee_id IN ($in)", $ids), 'id'));
    db()->begin_transaction();
    try {
        lt_purge('users', $users);
        lt_purge('employees', $ids);
        db()->commit();
    } catch (Throwable $e) {
        db()->rollback();
        fwrite(STDERR, 'Cleanup failed (' . $e->getMessage() . '). Test employees are marked "LT-…"; run the tool again or remove them by hand.' . PHP_EOL);
    }
}

register_shutdown_function(function () use (&$created, $o) {
    if (!$created) return;
    if (isset($o['keep'])) { say('Kept ' . count($created) . ' test employees (LT-…). Delete them by running this tool again without --keep, or by hand.'); return; }
    cleanup($created);
    say('Cleaned up: ' . count($created) . ' test employees and everything they created.');
});

say("HRIS clock-in load test — $n employees within $window min, target $target s per punch, $url");
say('1/4 Creating test employees with logins and face templates…');
$pw = 'Lt-' . bin2hex(random_bytes(8)) . '!a';
$hash = password_hash($pw, PASSWORD_DEFAULT);
$clients = [];
for ($i = 1; $i <= $n; $i++) {
    $no = sprintf('LT-%s-%04d', $run, $i);
    db_exec("INSERT INTO employees (company_id, employee_no, first_name, last_name, employment_type, date_hired, employment_status) VALUES (?, ?, 'Loadtest', ?, 'regular', CURDATE() - INTERVAL 30 DAY, 'active')",
            [$cid, $no, sprintf('User %04d', $i)]);
    $eid = (int) db()->insert_id;
    $created[] = $eid;
    db_exec('INSERT INTO users (employee_id, name, email, password, is_active) VALUES (?, ?, ?, ?, 1)', [$eid, 'Loadtest ' . $i, strtolower($no) . '@loadtest.invalid', $hash]);
    $uid = (int) db()->insert_id;
    set_account_role($uid, $cid, 'staff');
    pp_password_set($uid, false);
    $desc = []; for ($k = 0; $k < 128; $k++) $desc[] = (mt_rand(-1000, 1000) / 10000);
    db_exec('INSERT INTO face_templates (company_id, employee_id, embedding, model_name, quality_score, sample_count, is_active) VALUES (?, ?, ?, ?, 0.9, 5, 1)',
            [$cid, $eid, face_encrypt($desc), FACE_MODEL]);
    $clients[] = ['no' => $no, 'eid' => $eid, 'desc' => $desc, 'jar' => '', 'csrf' => ''];
}

say('2/4 Signing in each test employee over HTTP…');
foreach ($clients as $i => &$c) {
    [$s, $h, $b] = http_once('GET', "$url/login.php", ["User-Agent: $ua"], '', $insecure);
    cookie_from($h, $c['jar']);
    if (!preg_match('/name="csrf_token" value="([^"]+)"/', $b, $m)) { fwrite(STDERR, "Cannot read the sign-in page at $url/login.php (HTTP $s).\n"); exit(1); }
    $body = http_build_query(['csrf_token' => html_entity_decode($m[1]), 'next' => 'attendance.php', 'employee_no' => $c['no'], 'password' => $pw]);
    [$s, $h] = http_once('POST', "$url/login.php", ["User-Agent: $ua", 'Cookie: ' . $c['jar'], 'Content-Type: application/x-www-form-urlencoded'], $body, $insecure);
    cookie_from($h, $c['jar']);
    [$s, $h, $b] = http_once('GET', "$url/attendance.php", ["User-Agent: $ua", 'Cookie: ' . $c['jar']], '', $insecure);
    cookie_from($h, $c['jar']);
    if ($s !== 200 || !preg_match('/name="csrf-token" content="([^"]+)"/', $b, $m)) { fwrite(STDERR, "Sign-in failed for {$c['no']} (HTTP $s). Is two-factor required for Staff, or is the URL right?\n"); exit(1); }
    $c['csrf'] = html_entity_decode($m[1]);
    if (($i + 1) % 25 === 0) say('    ' . ($i + 1) . " of $n signed in");
}
unset($c);

// Arrival times: the sum of two uniform randoms peaks in the middle of the window, like a real rush
$span = $window * 60;
foreach ($clients as &$c) $c['at'] = (mt_rand() / mt_getrandmax() + mt_rand() / mt_getrandmax()) / 2 * $span;
unset($c);
usort($clients, fn ($a, $b) => $a['at'] <=> $b['at']);

say("3/4 Clock-in burst: $n Time In requests over $window minute(s)…");
$parts = parse_url($url);
$https = ($parts['scheme'] ?? 'http') === 'https';
$host = $parts['host'];
$port = (int) ($parts['port'] ?? ($https ? 443 : 80));
$path = rtrim($parts['path'] ?? '', '/') . '/attendance_punch.php';
$ctx = stream_context_create(['ssl' => ['verify_peer' => !$insecure, 'verify_peer_name' => !$insecure, 'peer_name' => $host]]);
$lat0 = $site ? (float) $site['latitude'] : 17.6132; $lng0 = $site ? (float) $site['longitude'] : 121.7270;

$build = function (array $c) use ($photo, $lat0, $lng0, $host, $path, $ua): string {
    $b = '----hrislt' . bin2hex(random_bytes(8));
    $desc = array_map(fn ($v) => round($v + mt_rand(-50, 50) / 100000, 5), $c['desc']);   // same face, slightly different photo
    $fields = ['csrf_token' => $c['csrf'], 'step' => '1', 'client_uuid' => sprintf('%s-%s-4%s-a%s-%s', bin2hex(random_bytes(4)), bin2hex(random_bytes(2)), substr(bin2hex(random_bytes(2)), 1), substr(bin2hex(random_bytes(2)), 1), bin2hex(random_bytes(6))),
               'lat' => (string) ($lat0 + mt_rand(-30, 30) / 100000), 'lng' => (string) ($lng0 + mt_rand(-30, 30) / 100000), 'accuracy' => (string) mt_rand(8, 25),
               'face' => json_encode(['descriptor' => $desc, 'score' => 0.92, 'faces' => 1]), 'device_time' => date('c')];
    $body = '';
    foreach ($fields as $k => $v) $body .= "--$b\r\nContent-Disposition: form-data; name=\"$k\"\r\n\r\n$v\r\n";
    $body .= "--$b\r\nContent-Disposition: form-data; name=\"photo\"; filename=\"selfie.jpg\"\r\nContent-Type: image/jpeg\r\n\r\n$photo\r\n--$b--\r\n";
    return "POST $path HTTP/1.1\r\nHost: $host\r\nUser-Agent: $ua\r\nCookie: {$c['jar']}\r\nAccept: application/json\r\nConnection: close\r\n"
         . "Content-Type: multipart/form-data; boundary=$b\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body;
};

$start = microtime(true);
$queue = $clients; $active = []; $results = []; $peak = 0; $nextLog = 60;
while ($queue || $active) {
    $now = microtime(true) - $start;
    while ($queue && $queue[0]['at'] <= $now) {                      // time to send the next clock-ins
        $c = array_shift($queue);
        $t = microtime(true);
        $s = @stream_socket_client(($https ? 'ssl' : 'tcp') . "://$host:$port", $errno, $errstr, 30, STREAM_CLIENT_CONNECT, $ctx);
        if (!$s) { $results[] = ['no' => $c['no'], 'sec' => microtime(true) - $t, 'status' => 0, 'ok' => false, 'msg' => "connect: $errstr"]; continue; }
        stream_set_blocking($s, false);
        $active[(int) $s] = ['s' => $s, 'c' => $c, 't' => $t, 'out' => $build($c), 'in' => ''];
    }
    $peak = max($peak, count($active));
    if ($active) {
        $r = []; $w = [];
        foreach ($active as $a) { $r[] = $a['s']; if ($a['out'] !== '') $w[] = $a['s']; }
        $e = null;
        if (@stream_select($r, $w, $e, 0, 50000) !== false) {
            foreach ($w as $s) { $k = (int) $s; $done = @fwrite($s, $active[$k]['out']); if ($done) $active[$k]['out'] = (string) substr($active[$k]['out'], $done); }
            foreach ($r as $s) {
                $k = (int) $s; $chunk = @fread($s, 65536);
                if ($chunk !== false && $chunk !== '') { $active[$k]['in'] .= $chunk; continue; }
                if (feof($s) || $chunk === false) {
                    $a = $active[$k]; fclose($s); unset($active[$k]);
                    [$head, $body] = array_pad(explode("\r\n\r\n", $a['in'], 2), 2, '');
                    $status = preg_match('#^HTTP/\S+ (\d{3})#', $head, $m) ? (int) $m[1] : 0;
                    if (stripos($head, 'Transfer-Encoding: chunked') !== false) { $plain = ''; while (preg_match('/^([0-9a-f]+)\r\n/i', $body, $m) && hexdec($m[1]) > 0) { $len = hexdec($m[1]); $plain .= substr($body, strlen($m[0]), $len); $body = substr($body, strlen($m[0]) + $len + 2); } $body = $plain; }
                    $j = json_decode($body, true);
                    $results[] = ['no' => $a['c']['no'], 'sec' => microtime(true) - $a['t'], 'status' => $status, 'ok' => $status === 200 && !empty($j['ok']), 'msg' => (string) ($j['message'] ?? ('HTTP ' . $status))];
                }
            }
        }
        foreach ($active as $k => $a) if (microtime(true) - $a['t'] > 60) { fclose($a['s']); unset($active[$k]); $results[] = ['no' => $a['c']['no'], 'sec' => 60.0, 'status' => 0, 'ok' => false, 'msg' => 'timeout after 60 s']; }
    } else {
        usleep((int) min(200000, max(1000, ($queue[0]['at'] - $now) * 1e6)));
    }
    if ($now >= $nextLog) { say(sprintf('    %d min: %d of %d sent', $now / 60, count($results) + count($active), $n)); $nextLog += 60; }
}

say('4/4 Results');
$secs = array_column($results, 'sec');
sort($secs);
$okCount = count(array_filter($results, fn ($r) => $r['ok']));
$avg = $secs ? array_sum($secs) / count($secs) : 0;
$p95 = $secs ? $secs[(int) max(0, ceil(0.95 * count($secs)) - 1)] : 0;
$max = $secs ? end($secs) : 0;
$errors = [];
foreach ($results as $r) if (!$r['ok']) $errors[$r['msg']] = ($errors[$r['msg']] ?? 0) + 1;
$pass = $okCount === $n && $max < $target;
printf("    Punches sent ............ %d (accepted %d, errors %d)\n", count($results), $okCount, count($results) - $okCount);
printf("    Average time per punch .. %.2f s\n", $avg);
printf("    95th percentile ......... %.2f s\n", $p95);
printf("    Slowest punch ........... %.2f s\n", $max);
printf("    Peak simultaneous ....... %d request(s)\n", $peak);
printf("    Required rate ........... %.1f punches per minute\n", $n / $window);
foreach ($errors as $m => $k) printf("    Error x%d: %s\n", $k, $m);
say('    RESULT: ' . ($pass ? "PASS — every punch under $target s" : "FAIL — " . ($okCount < $n ? 'some punches were not accepted' : "the slowest punch took more than $target s")));
$csv = __DIR__ . '/load_test_results_' . $run . '.csv';
$fh = fopen($csv, 'w');
fputcsv($fh, ['measure', 'value']);
foreach ([['employees', $n], ['window_minutes', $window], ['target_seconds', $target], ['accepted', $okCount], ['average_seconds', round($avg, 3)], ['p95_seconds', round($p95, 3)],
          ['slowest_seconds', round($max, 3)], ['peak_concurrent', $peak], ['result', $pass ? 'PASS' : 'FAIL'], ['url', $url], ['run', $run]] as $row) fputcsv($fh, $row);
fputcsv($fh, []); fputcsv($fh, ['employee', 'seconds', 'http_status', 'accepted', 'message']);
foreach ($results as $r) fputcsv($fh, [$r['no'], round($r['sec'], 3), $r['status'], $r['ok'] ? 'yes' : 'no', $r['msg']]);
fclose($fh);
say("    Details: $csv");
say(sprintf('    Total test time: %.1f min', (microtime(true) - $t0) / 60));
exit($pass ? 0 : 1);
