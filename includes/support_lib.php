<?php
/**
 * Report a problem (account menu, Ctrl+B): reports from any user, read and resolved in Administration → Problem reports
 * (Super Admin and IT / Admin: permission support.manage). The reporter is notified when it is resolved.
 */

require_once __DIR__ . '/db.php';

const PROBLEM_STATUS = ['open' => 'Open', 'in_progress' => 'In progress', 'resolved' => 'Resolved'];

function support_schema(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        db()->query("CREATE TABLE IF NOT EXISTS problem_reports (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id BIGINT UNSIGNED NULL, user_id BIGINT UNSIGNED NOT NULL,
            page VARCHAR(300) NULL, title VARCHAR(150) NOT NULL, details TEXT NOT NULL, user_agent VARCHAR(300) NULL,
            status VARCHAR(15) NOT NULL DEFAULT 'open', admin_note VARCHAR(1000) NULL, resolved_by BIGINT UNSIGNED NULL, resolved_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX (status), INDEX (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) { error_log('support_schema: ' . $e->getMessage()); }
}

/** People who receive problem reports: Super Admins and anyone with support.manage. */
function support_recipients(): array
{
    return array_map('intval', array_column(db_rows("SELECT DISTINCT ur.user_id FROM user_roles ur JOIN roles r ON r.id = ur.role_id JOIN users u ON u.id = ur.user_id
        LEFT JOIN role_permissions rp ON rp.role_id = r.id LEFT JOIN permissions p ON p.id = rp.permission_id
        WHERE u.is_active = 1 AND (r.name = 'super_admin' OR p.name = 'support.manage')"), 'user_id'));
}
