<?php
/**
 * report_problem.php — "Report a problem" from the account menu (Ctrl+B). JSON, POST, CSRF, any signed-in user,
 * at most 10 reports an hour per person. Saves the report with the page and browser; notifies Super Admins / IT / Admin.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/notify.php';
require_once __DIR__ . '/includes/support_lib.php';

$user = require_login_json();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['ok' => false, 'message' => 'Use POST.'], 405);
if (!csrf_valid($_POST['csrf_token'] ?? null)) json_response(['ok' => false, 'message' => 'The page expired. Reload it and try again.'], 403);
if (!rate_limit('report:' . (int) $user['id'], 10, 3600)) json_response(['ok' => false, 'message' => 'Thank you — you have sent many reports in the last hour. Please try again later.'], 429);
support_schema();
$title = trim(limit_text((string) ($_POST['title'] ?? ''), 150));
$details = trim(limit_text((string) ($_POST['details'] ?? ''), 3000));
// Only this system's page name and query (e.g. payroll.php?run=6): never a full address or a script link
$raw = (string) ($_POST['page'] ?? '');
$path = basename((string) parse_url($raw, PHP_URL_PATH));
$query = (string) parse_url($raw, PHP_URL_QUERY);
$page = preg_match('/^[a-z0-9_]+\.php$/', $path) ? limit_text($path . ($query !== '' ? '?' . preg_replace('/[^A-Za-z0-9_=&%.\-]/', '', $query) : ''), 300) : '';
if ($title === '' || $details === '') json_response(['ok' => false, 'message' => 'Please fill in both boxes.'], 422);
$cid = isset($user['companies'][0]) ? (int) $user['companies'][0] : null;
db_exec('INSERT INTO problem_reports (company_id, user_id, page, title, details, user_agent) VALUES (?, ?, ?, ?, ?, ?)',
        [$cid, (int) $user['id'], $page, $title, $details, limit_text((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 300)]);
$id = (int) db()->insert_id;
audit($cid, (int) $user['id'], 'problem_reports', $id, 'created', ['title' => $title, 'page' => $page]);
foreach (support_recipients() as $to) {
    if ($to === (int) $user['id']) continue;
    notify_user($to, $cid, 'problem_report', 'Problem reported: ' . $title, $user['name'] . ' · ' . $page, 'problem_reports.php?id=' . $id);
}
json_response(['ok' => true, 'message' => 'Thank you — your report was sent (no. ' . $id . '). The administrator will look into it.']);
