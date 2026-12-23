<?php
/**
 * Who's online — one row per sign-in session (user_sessions), kept up to date by session_is_valid() on every request.
 *   Online  activity in the last PRESENCE_ONLINE_MINUTES · Idle  until SESSION_IDLE_MINUTES (then the session times out)
 *   The page title comes from layout_start(); device = browser + system from the user agent; IP address.
 *   Ended sessions keep how they ended: signed out · timed out · ended by an administrator · account disabled.
 * An administrator (users.online) can end another person's session: they are signed out on their next click.
 * Rows are identified by a random key kept in the PHP session (not the session id, which changes at sign-in).
 */

require_once __DIR__ . '/db.php';

const PRESENCE_ONLINE_MINUTES = 5;
const PRESENCE_KEEP_DAYS = 90;            // ended sessions older than this are removed
const PRESENCE_ENDED = ['signed_out' => 'Signed out', 'timed_out' => 'Timed out', 'ended_by_admin' => 'Ended by an administrator', 'ended_by_user' => 'Signed out from another device',
                        'disabled' => 'Account disabled', 'expired' => 'Session expired'];

function presence_schema(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        db()->query("CREATE TABLE IF NOT EXISTS user_sessions (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            session_key CHAR(64) NOT NULL UNIQUE,
            user_id BIGINT UNSIGNED NOT NULL,
            ip_address VARCHAR(45) NULL, user_agent VARCHAR(300) NULL,
            started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_page VARCHAR(120) NULL, last_title VARCHAR(150) NULL,
            ended_at DATETIME NULL, ended_reason VARCHAR(20) NULL, ended_by BIGINT UNSIGNED NULL,
            INDEX (user_id), INDEX (last_seen_at), INDEX (ended_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('presence_schema: ' . $e->getMessage());
    }
}

/** A new session row at sign-in. */
function presence_start(int $userId): void
{
    presence_schema();
    $key = bin2hex(random_bytes(32));
    $_SESSION['presence_key'] = $key;
    try {
        db_exec('INSERT INTO user_sessions (session_key, user_id, ip_address, user_agent, last_page) VALUES (?, ?, ?, ?, ?)',
                [hash('sha256', $key), $userId, substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
                 substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 300), basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''))]);
        if (random_int(1, 50) === 1) db_exec('DELETE FROM user_sessions WHERE ended_at < NOW() - INTERVAL ? DAY', [PRESENCE_KEEP_DAYS]);
    } catch (Throwable $e) { error_log('presence_start: ' . $e->getMessage()); }
}

/**
 * Activity on every request. Returns false when an administrator ended this session (the caller signs the person out).
 * Sessions from before this feature get a row on their next request.
 */
function presence_touch(int $userId): bool
{
    static $done = null;
    if ($done !== null) return $done;
    presence_schema();
    try {
        $key = (string) ($_SESSION['presence_key'] ?? '');
        if ($key === '') { presence_start($userId); return $done = true; }
        $h = hash('sha256', $key);
        $n = db_exec('UPDATE user_sessions SET last_seen_at = NOW(), last_page = ?, ip_address = ? WHERE session_key = ? AND ended_at IS NULL',
                     [basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')), substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45), $h]);
        if ($n) return $done = true;
        $row = db_row('SELECT ended_reason FROM user_sessions WHERE session_key = ?', [$h]);
        if ($row && in_array($row['ended_reason'], ['ended_by_admin', 'ended_by_user'], true)) { $GLOBALS['presence_ended_reason'] = $row['ended_reason']; return $done = false; }
        if (!$row) { presence_start($userId); return $done = true; }
        return $done = true;                         // ended within the same second (e.g. sign-out) — nothing to do
    } catch (Throwable $e) {
        error_log('presence_touch: ' . $e->getMessage());
        return $done = true;                         // presence must never block the system
    }
}

/** The current page's title (from layout_start). */
function presence_title(string $title): void
{
    $key = (string) ($_SESSION['presence_key'] ?? '');
    if ($key === '') return;
    try { db_exec('UPDATE user_sessions SET last_title = ? WHERE session_key = ? AND ended_at IS NULL', [mb_substr($title, 0, 150), hash('sha256', $key)]); }
    catch (Throwable $e) { error_log('presence_title: ' . $e->getMessage()); }
}

/** Marks the current session ended (sign-out, timeout, disabled). */
function presence_end(string $reason): void
{
    $key = (string) ($_SESSION['presence_key'] ?? '');
    if ($key === '') return;
    try { db_exec('UPDATE user_sessions SET ended_at = NOW(), ended_reason = ? WHERE session_key = ? AND ended_at IS NULL', [$reason, hash('sha256', $key)]); }
    catch (Throwable $e) { error_log('presence_end: ' . $e->getMessage()); }
}

/** Closes sessions whose browser simply went away (no request for SESSION_IDLE_MINUTES). */
function presence_sweep(): void
{
    presence_schema();
    db_exec("UPDATE user_sessions SET ended_at = last_seen_at + INTERVAL ? MINUTE, ended_reason = 'timed_out'
             WHERE ended_at IS NULL AND last_seen_at < NOW() - INTERVAL ? MINUTE", [SESSION_IDLE_MINUTES, SESSION_IDLE_MINUTES]);
}

/** "Chrome · Windows" from a user agent. */
function presence_device(?string $ua): string
{
    $ua = (string) $ua;
    $b = match (true) {
        str_contains($ua, 'Edg/') => 'Edge', str_contains($ua, 'OPR/') || str_contains($ua, 'Opera') => 'Opera',
        str_contains($ua, 'Firefox/') => 'Firefox', str_contains($ua, 'Chrome/') => 'Chrome',
        str_contains($ua, 'Safari/') => 'Safari', default => 'Browser' };
    $o = match (true) {
        str_contains($ua, 'Android') => 'Android', str_contains($ua, 'iPhone') || str_contains($ua, 'iPad') => 'iOS',
        str_contains($ua, 'Windows') => 'Windows', str_contains($ua, 'Mac OS') => 'macOS', str_contains($ua, 'Linux') => 'Linux',
        default => '' };
    $mobile = str_contains($ua, 'Mobile') || str_contains($ua, 'Android') || str_contains($ua, 'iPhone');
    return $b . ($o ? ' · ' . $o : '') . ($mobile ? ' (phone)' : '');
}
