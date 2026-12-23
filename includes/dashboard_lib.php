<?php
/**
 * dashboard_lib.php — HR Dashboard helpers (Dec 21, 2026).
 *
 *  View:  each user chooses Classic or New on the dashboard; saved to the profile (users.ui_dashboard), so the choice
 *         follows the person to every device. Default: Classic (nothing changes until someone switches).
 *  Speed: the dashboard numbers are worked out once and kept in the user's session for 60 seconds (both views use them).
 *         "Refresh" works them out again at once; any form the user saves anywhere in the HRIS clears them (auth.php),
 *         so a user's own changes show immediately; other people's changes show within a minute.
 *         One index on attendance_punches(punched_at) makes the "today / last 7 days" counts fast on a long history.
 * Additive only: one column (users.ui_dashboard) and one index, both added once without changing data.
 */
declare(strict_types=1);

const DASH_VIEWS = ['classic' => 'Classic view', 'new' => 'New dashboard'];
const DASH_CACHE_SECONDS = 60;

function dash_schema(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $has = db_value("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = 'ui_dashboard'");
        if (!$has) db()->query("ALTER TABLE users ADD COLUMN ui_dashboard VARCHAR(10) NOT NULL DEFAULT 'classic'");
    } catch (Throwable $e) { error_log('dash_schema (column): ' . $e->getMessage()); }
    try {
        $idx = db_value("SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'attendance_punches'
                           AND index_name = 'idx_attendance_punches_time' LIMIT 1");
        if (!$idx) db()->query('ALTER TABLE attendance_punches ADD INDEX IF NOT EXISTS idx_attendance_punches_time (punched_at), ALGORITHM=INPLACE, LOCK=NONE');
    } catch (Throwable $e) { error_log('dash_schema (index): ' . $e->getMessage()); }   // the dashboard still works, only slower
}

function dash_view(int $userId): string
{
    try { $v = (string) db_value('SELECT ui_dashboard FROM users WHERE id = ?', [$userId]); } catch (Throwable $e) { $v = ''; }
    return isset(DASH_VIEWS[$v]) ? $v : 'classic';
}

function dash_view_save(int $userId, string $view): void
{
    if (isset(DASH_VIEWS[$view])) db_exec('UPDATE users SET ui_dashboard = ? WHERE id = ?', [$view, $userId]);
}

/** Cache key: the person, today, what they may see (companies, permissions version) and the edition. */
function dash_cache_key(array $user): string
{
    return hash('sha256', implode('|', [(int) $user['id'], date('Y-m-d'), implode(',', allowed_company_ids()), access_version(), app_edition()]));
}

function dash_cache_get(array $user): ?array
{
    $c = $_SESSION['hd_cache'] ?? null;
    if (!is_array($c) || ($c['key'] ?? '') !== dash_cache_key($user) || (time() - (int) ($c['at'] ?? 0)) > DASH_CACHE_SECONDS) return null;
    return $c;
}

function dash_cache_put(array $user, array $data): array
{
    $_SESSION['hd_cache'] = ['key' => dash_cache_key($user), 'at' => time(), 'data' => $data];
    return $_SESSION['hd_cache'];
}

/** Employees who timed in per day, last 7 days (index on punched_at), plus flagged punches per day. */
function dash_trend(callable $cf): array
{
    $days = [];
    for ($i = 6; $i >= 0; $i--) { $d = date('Y-m-d', strtotime("-$i day")); $days[$d] = ['label' => date('D j', strtotime($d)), 'date' => $d, 'in' => 0, 'flagged' => 0]; }
    try {
        foreach (db_rows("SELECT DATE(p.punched_at) AS d, COUNT(DISTINCT p.employee_id) AS n, SUM(p.status = 'flagged') AS f
                          FROM attendance_punches p WHERE p.punched_at >= CURDATE() - INTERVAL 6 DAY AND " . $cf('p.company_id') . ' GROUP BY d') as $r) {
            if (isset($days[$r['d']])) { $days[$r['d']]['in'] = (int) $r['n']; $days[$r['d']]['flagged'] = (int) $r['f']; }
        }
    } catch (Throwable $e) { error_log('dash_trend: ' . $e->getMessage()); }
    return array_values($days);
}
