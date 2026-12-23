-- 20_org_approvers.sql — designated approvers per company (Organization → Approvers). Safe to run more than once
-- (also applied automatically). The org chart uses existing data: employees.supervisor_id, org_units.parent_id /
-- head_employee_id, positions.reports_to_position_id.
CREATE TABLE IF NOT EXISTS company_approvers (
    company_id BIGINT UNSIGNED NOT NULL,
    approver_key VARCHAR(20) NOT NULL,        -- hr, payroll, management
    user_id BIGINT UNSIGNED NOT NULL,
    updated_by BIGINT UNSIGNED NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (company_id, approver_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
