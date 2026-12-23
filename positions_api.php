<?php
/**
 * positions_api.php — positions from the employee form (Register / edit employee → Position → Add / manage).
 * JSON, POST only, CSRF token, permission jd.manage (positions), companies the user may see. Every change is audited.
 *   op=list    company_id                         → positions of the company (active and inactive), with "used"
 *   op=create  company_id, title, code?, department_id?   → new position (code from the title when blank)
 *   op=rename  id, title
 *   op=delete  id   → deleted when nothing uses it; otherwise deactivated (employees, job descriptions, requisitions … keep it)
 *   op=restore id   → active again
 * The full set-up (reports to, salary grade, level) stays in Job descriptions → Positions.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';

$user = require_login_json();
ensure_permissions();
require_permission('jd.manage', true);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['ok' => false, 'message' => 'Use POST.'], 405);
if (!csrf_valid($_POST['csrf_token'] ?? null)) json_response(['ok' => false, 'message' => 'The page expired. Reload it.'], 403);
$uid = (int) $user['id'];
$op = (string) ($_POST['op'] ?? '');

/** Is anything linked to this position (found through the database's foreign keys)? */
function position_used(int $id): bool
{
    foreach (db_rows("SELECT TABLE_NAME t, COLUMN_NAME c FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = 'positions' AND REFERENCED_COLUMN_NAME = 'id'") as $r) {
        $childTable = (string) $r['t']; $childCol = (string) $r['c'];                     // from the catalogue, checked below
        if (!preg_match('/^[a-z0-9_]+$/i', $childTable . $childCol)) continue;
        if (db_value("SELECT 1 FROM `$childTable` WHERE `$childCol` = ? LIMIT 1", [$id])) return true;
    }
    return (bool) db_value('SELECT 1 FROM employees WHERE position_id = ? LIMIT 1', [$id]);
}

function position_row(int $id): ?array
{
    $p = db_row('SELECT id, company_id, code, title, is_active FROM positions WHERE id = ?', [$id]);
    return $p && in_array((int) $p['company_id'], allowed_company_ids(), true) ? $p : null;
}

$cid = (int) ($_POST['company_id'] ?? 0);
if (in_array($op, ['list', 'create'], true) && !in_array($cid, allowed_company_ids(), true)) json_response(['ok' => false, 'message' => 'Select a company you may see.'], 403);

if ($op === 'list') {
    $rows = db_rows('SELECT id, code, title, is_active FROM positions WHERE company_id = ? ORDER BY is_active DESC, title', [$cid]);
    foreach ($rows as &$r) { $r['id'] = (int) $r['id']; $r['is_active'] = (int) $r['is_active']; $r['used'] = position_used($r['id']); }
    json_response(['ok' => true, 'positions' => $rows]);
}

if ($op === 'create') {
    $title = trim(limit_text((string) ($_POST['title'] ?? ''), 150));
    $code = strtoupper(trim((string) ($_POST['code'] ?? '')));
    if ($code === '') $code = substr(trim(preg_replace('/[^A-Z0-9]+/', '-', strtoupper($title)), '-'), 0, 30);
    $dept = (int) ($_POST['department_id'] ?? 0) ?: null;
    if ($title === '') json_response(['ok' => false, 'message' => 'Enter the position title.'], 422);
    if (!preg_match('/^[A-Z0-9][A-Z0-9_-]{0,29}$/', $code)) json_response(['ok' => false, 'message' => 'The code may use letters, numbers, - or _ (e.g. CSH).'], 422);
    if (db_value('SELECT 1 FROM positions WHERE company_id = ? AND code = ?', [$cid, $code])) json_response(['ok' => false, 'message' => "Another position already uses the code $code."], 422);
    if (db_value('SELECT 1 FROM positions WHERE company_id = ? AND title = ? AND is_active = 1', [$cid, $title])) json_response(['ok' => false, 'message' => 'That position already exists.'], 422);
    if ($dept && !db_value("SELECT 1 FROM org_units WHERE id = ? AND company_id = ? AND unit_type IN ('department','section')", [$dept, $cid])) $dept = null;
    db_exec('INSERT INTO positions (company_id, code, title, department_id, is_active) VALUES (?, ?, ?, ?, 1)', [$cid, $code, $title, $dept]);
    $id = (int) db()->insert_id;
    audit($cid, $uid, 'positions', $id, 'saved', ['code' => $code, 'title' => $title, 'department_id' => $dept, 'from' => 'employee form']);
    json_response(['ok' => true, 'position' => ['id' => $id, 'code' => $code, 'title' => $title, 'company_id' => $cid], 'message' => "Position $title added."]);
}

$p = position_row((int) ($_POST['id'] ?? 0));
if (!$p) json_response(['ok' => false, 'message' => 'Position not found.'], 404);
$pid = (int) $p['id']; $pc = (int) $p['company_id'];

if ($op === 'rename') {
    $title = trim(limit_text((string) ($_POST['title'] ?? ''), 150));
    if ($title === '') json_response(['ok' => false, 'message' => 'Enter the position title.'], 422);
    db_exec('UPDATE positions SET title = ? WHERE id = ?', [$title, $pid]);
    audit($pc, $uid, 'positions', $pid, 'renamed', ['title' => $title], null, ['title' => $p['title']]);
    json_response(['ok' => true, 'message' => "Renamed to $title."]);
}
if ($op === 'delete') {
    if (position_used($pid)) {
        db_exec('UPDATE positions SET is_active = 0 WHERE id = ?', [$pid]);
        audit($pc, $uid, 'positions', $pid, 'active_toggled', ['is_active' => 0, 'reason' => 'in use: deactivated instead of deleted']);
        json_response(['ok' => true, 'deactivated' => true, 'message' => "{$p['title']} is in use (employees or records), so it was deactivated instead of deleted."]);
    }
    db_exec('DELETE FROM positions WHERE id = ?', [$pid]);
    audit($pc, $uid, 'positions', $pid, 'deleted', [], null, $p);
    json_response(['ok' => true, 'deleted' => true, 'message' => "{$p['title']} deleted."]);
}
if ($op === 'restore') {
    db_exec('UPDATE positions SET is_active = 1 WHERE id = ?', [$pid]);
    audit($pc, $uid, 'positions', $pid, 'active_toggled', ['is_active' => 1]);
    json_response(['ok' => true, 'message' => "{$p['title']} is active again."]);
}
json_response(['ok' => false, 'message' => 'Unknown action.'], 400);
