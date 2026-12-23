-- 14_reports.sql — HR Reports module. Safe to run more than once (also applied automatically).
-- Recruitment costs per requisition, used by the Cost per hire report. Everything else the reports read is already
-- in your schema (201-file requirements use the existing tables requirements and employee_requirements).
CREATE TABLE IF NOT EXISTS recruitment_costs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    requisition_id BIGINT UNSIGNED NOT NULL,
    cost_type VARCHAR(30) NOT NULL,          -- advertising, agency, assessment, medical, travel, referral, other
    amount NUMERIC(14,2) NOT NULL,
    cost_date DATE NOT NULL,
    description VARCHAR(300) NULL,
    created_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_recruitment_costs_req FOREIGN KEY (requisition_id) REFERENCES job_requisitions(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
