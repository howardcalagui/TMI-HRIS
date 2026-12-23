-- 31_problem_reports.sql — "Report a problem" from the account menu (Ctrl+B), read in Administration → Problem reports.
-- Safe to run more than once (also applied automatically). The permission support.manage ("Problem reports") is added to
-- IT / Admin by the system on the first page after the update; the Super Admin (Owner) always has it.
CREATE TABLE IF NOT EXISTS problem_reports (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id BIGINT UNSIGNED NULL, user_id BIGINT UNSIGNED NOT NULL,
    page VARCHAR(300) NULL,                               -- the HRIS page the report was sent from (page name and query only)
    title VARCHAR(150) NOT NULL, details TEXT NOT NULL, user_agent VARCHAR(300) NULL,
    status VARCHAR(15) NOT NULL DEFAULT 'open',           -- open, in_progress, resolved
    admin_note VARCHAR(1000) NULL, resolved_by BIGINT UNSIGNED NULL, resolved_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX (status), INDEX (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
