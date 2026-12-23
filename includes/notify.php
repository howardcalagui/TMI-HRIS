<?php
/**
 * In-app notifications (table notifications from your schema).
 * dedupe_key + user_id is unique, so the same alert is never sent twice to a person.
 */

function notify_user(int $userId, ?int $companyId, string $type, string $title, ?string $body = null, ?string $link = null, ?string $dedupe = null): void
{
    if ($userId <= 0) return;
    $stmt = db()->prepare('INSERT IGNORE INTO notifications (company_id, user_id, type, dedupe_key, title, body, link) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $stmt->bind_param('iisssss', $companyId, $userId, $type, $dedupe, $title, $body, $link);
    $stmt->execute();
    $stmt->close();
}

/** Active Administrator and HR Head accounts of the company (accounts without an employee record count for every company). */
function hr_user_ids(int $companyId): array
{
    $rows = db()->query("SELECT DISTINCT u.id FROM users u
        JOIN user_roles ur ON ur.user_id = u.id JOIN roles r ON r.id = ur.role_id
        LEFT JOIN employees e ON e.id = u.employee_id
        WHERE u.is_active = 1 AND r.name IN ('super_admin', 'hr_head') AND (u.employee_id IS NULL OR e.company_id = $companyId)")->fetch_all(MYSQLI_NUM);
    return array_map(fn ($r) => (int) $r[0], $rows);
}

/** The user account of an employee, or null. */
function user_of_employee(?int $employeeId): ?int
{
    if (!$employeeId) return null;
    $r = db()->query('SELECT id FROM users WHERE is_active = 1 AND employee_id = ' . (int) $employeeId . ' LIMIT 1')->fetch_row();
    return $r ? (int) $r[0] : null;
}

/** Unread notifications of the signed-in user (newest first). */
function my_notifications(int $userId, int $limit = 20, bool $unreadOnly = false): array
{
    $where = $unreadOnly ? ' AND read_at IS NULL' : '';
    return db()->query("SELECT * FROM notifications WHERE user_id = $userId$where ORDER BY created_at DESC, id DESC LIMIT " . max(1, $limit))->fetch_all(MYSQLI_ASSOC);
}

function unread_notification_count(int $userId): int
{
    return (int) db()->query("SELECT COUNT(*) FROM notifications WHERE user_id = $userId AND read_at IS NULL")->fetch_row()[0];
}
