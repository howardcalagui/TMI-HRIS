<?php
/**
 * Password age policy.
 *   PASSWORD_MAX_AGE_DAYS (30)        a password this old is "due": the user gets an e-mail and an in-app reminder,
 *                                      repeated every PASSWORD_REMIND_EVERY_DAYS (7) until it is changed (daily tasks)
 *   PASSWORD_FORCE_CHANGE (false)     true: after PASSWORD_MAX_AGE_DAYS + PASSWORD_GRACE_DAYS (7) the user must change it at sign-in
 * Independent of the age: a password set by HR / an administrator (new account, reset) must be changed at the next sign-in.
 * Note: current NIST guidance (SP 800-63B) advises against forced periodic changes; the age and enforcement are configurable.
 */

require_once __DIR__ . '/mail_lib.php';
require_once __DIR__ . '/notify.php';

defined('PASSWORD_MAX_AGE_DAYS') || define('PASSWORD_MAX_AGE_DAYS', 30);
defined('PASSWORD_REMIND_EVERY_DAYS') || define('PASSWORD_REMIND_EVERY_DAYS', 7);
defined('PASSWORD_FORCE_CHANGE') || define('PASSWORD_FORCE_CHANGE', false);
defined('PASSWORD_GRACE_DAYS') || define('PASSWORD_GRACE_DAYS', 7);

function pp_schema(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $have = array_column(db()->query('SHOW COLUMNS FROM users')->fetch_all(MYSQLI_ASSOC), 'Field');
        $add = [];
        if (!in_array('password_changed_at', $have, true)) $add[] = 'ADD COLUMN password_changed_at DATETIME NULL';
        if (!in_array('password_reminded_at', $have, true)) $add[] = 'ADD COLUMN password_reminded_at DATETIME NULL';
        if (!in_array('must_change_password', $have, true)) $add[] = 'ADD COLUMN must_change_password BOOLEAN NOT NULL DEFAULT FALSE';
        if ($add) {
            db()->query('ALTER TABLE users ' . implode(', ', $add));
            // Existing accounts start counting from their last update (not from today) — the policy applies at once.
            db()->query('UPDATE users SET password_changed_at = COALESCE(updated_at, created_at) WHERE password_changed_at IS NULL');
        }
    } catch (Throwable $e) {
        error_log('pp_schema: ' . $e->getMessage());
    }
}

/** Call after a password is stored. $setByOther = an administrator / HR set it → the user must choose their own at the next sign-in. */
function pp_password_set(int $userId, bool $setByOther): void
{
    pp_schema();
    db_exec('UPDATE users SET password_changed_at = NOW(), password_reminded_at = NULL, must_change_password = ? WHERE id = ?', [$setByOther ? 1 : 0, $userId]);
}

/** Days since the password was changed (null when unknown). */
function pp_age_days(int $userId): ?int
{
    pp_schema();
    $at = db_value('SELECT password_changed_at FROM users WHERE id = ?', [$userId]);
    return $at ? (int) floor((time() - strtotime((string) $at)) / 86400) : null;
}

/** Reason the user must change the password now, or null. */
function pp_must_change(int $userId): ?string
{
    pp_schema();
    $u = db_row('SELECT password_changed_at, must_change_password FROM users WHERE id = ?', [$userId]);
    if (!$u) return null;
    if ((int) $u['must_change_password']) return 'Your password was set by an administrator. Choose your own password to continue.';
    if (PASSWORD_FORCE_CHANGE && $u['password_changed_at'] && (time() - strtotime($u['password_changed_at'])) / 86400 >= PASSWORD_MAX_AGE_DAYS + PASSWORD_GRACE_DAYS) {
        return 'Your password is more than ' . (PASSWORD_MAX_AGE_DAYS + PASSWORD_GRACE_DAYS) . ' days old. Change it to continue.';
    }
    return null;
}

/**
 * Daily task: reminds every active user whose password is PASSWORD_MAX_AGE_DAYS old or older, by e-mail (if configured) and
 * in-app, at most once every PASSWORD_REMIND_EVERY_DAYS. Returns [in-app reminders, e-mails sent, e-mails failed / skipped].
 */
function pp_send_reminders(): array
{
    pp_schema();
    $rows = db_rows('SELECT u.id, u.name, u.email, u.password_changed_at, (SELECT MIN(ur.company_id) FROM user_roles ur WHERE ur.user_id = u.id) AS company_id FROM users u
                     WHERE u.is_active = 1 AND u.password_changed_at IS NOT NULL AND u.password_changed_at <= NOW() - INTERVAL ? DAY
                       AND (u.password_reminded_at IS NULL OR u.password_reminded_at <= NOW() - INTERVAL ? DAY)', [PASSWORD_MAX_AGE_DAYS, PASSWORD_REMIND_EVERY_DAYS]);
    $inApp = 0; $sent = 0; $notSent = 0;
    $url = rtrim(APP_URL, '/') . '/settings.php';
    foreach ($rows as $u) {
        $days = (int) floor((time() - strtotime($u['password_changed_at'])) / 86400);
        $title = 'Time to update your HRIS password';
        $body = "Your password is $days days old. Please change it in Settings → Password.";
        notify_user((int) $u['id'], $u['company_id'] ? (int) $u['company_id'] : null, 'security', $title, $body, 'settings.php#password', 'pwd_rem:' . (int) $u['id'] . ':' . date('Y-m-d'));
        $inApp++;
        if ($u['email']) {
            $text = "Hello {$u['name']},\n\nYour HRIS password was last changed $days days ago. Company policy asks you to update it every " . PASSWORD_MAX_AGE_DAYS . " days.\n\n"
                  . 'Sign in to the HRIS' . (APP_URL ? " ($url)" : '') . " and open Settings → Password to choose a new one.\n"
                  . (PASSWORD_FORCE_CHANGE ? 'After ' . (PASSWORD_MAX_AGE_DAYS + PASSWORD_GRACE_DAYS) . " days you will be asked to change it when you sign in.\n" : '')
                  . "\nFor your security: HR will never ask for your password, and this e-mail contains no sign-in link other than the HRIS address.\n\n— HRIS";
            [$ok] = send_mail((string) $u['email'], $title, $text, null, 'password_reminder', (int) $u['id']);
            $ok ? $sent++ : $notSent++;
        }
        db_exec('UPDATE users SET password_reminded_at = NOW() WHERE id = ?', [(int) $u['id']]);
    }
    return [$inApp, $sent, $notSent];
}
