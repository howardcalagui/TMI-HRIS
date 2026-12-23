-- 08_organization.sql — employment types table and cost center columns. Safe to run more than once.
-- (The app does the same by itself the first time Organization or Leave credits is opened.)

CREATE TABLE IF NOT EXISTS employment_types (
    id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id        BIGINT UNSIGNED NOT NULL,
    code              VARCHAR(40) NOT NULL,              -- saved in employees.employment_type
    name              VARCHAR(100) NOT NULL,
    description       TEXT NULL,
    is_regular        BOOLEAN NOT NULL DEFAULT FALSE,
    leave_eligible    BOOLEAN NOT NULL DEFAULT TRUE,     -- earns leave credits
    leave_credit_rate DECIMAL(5,2) NOT NULL DEFAULT 100.00, -- % of each leave type's yearly credits
    probation_months  SMALLINT NULL,
    contract_required BOOLEAN NOT NULL DEFAULT FALSE,
    sort_order        SMALLINT NOT NULL DEFAULT 0,
    is_active         BOOLEAN NOT NULL DEFAULT TRUE,
    created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE (company_id, code),
    CONSTRAINT fk_employment_types_company_id FOREIGN KEY (company_id) REFERENCES companies(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The standard Philippine employment types for every company (edit them in Job descriptions → Employment types)
INSERT IGNORE INTO employment_types (company_id, code, name, is_regular, leave_eligible, leave_credit_rate, probation_months, contract_required, sort_order)
SELECT c.id, t.code, t.name, t.reg, t.lv, t.rate, t.prob, t.ctr, t.ord FROM companies c
CROSS JOIN (SELECT 'regular' code, 'Regular' name, 1 reg, 1 lv, 100 rate, NULL prob, 0 ctr, 1 ord
            UNION ALL SELECT 'probationary', 'Probationary', 0, 1, 100, 6, 1, 2
            UNION ALL SELECT 'part_time', 'Part-time', 0, 1, 50, NULL, 1, 3
            UNION ALL SELECT 'project_based', 'Project-based', 0, 1, 100, NULL, 1, 4
            UNION ALL SELECT 'seasonal', 'Seasonal', 0, 0, 0, NULL, 1, 5
            UNION ALL SELECT 'casual', 'Casual', 0, 0, 0, NULL, 1, 6
            UNION ALL SELECT 'independent_contractor', 'Independent contractor', 0, 0, 0, NULL, 1, 7
            UNION ALL SELECT 'other', 'Other', 0, 0, 0, NULL, 0, 8) t;

ALTER TABLE cost_centers ADD COLUMN IF NOT EXISTS description VARCHAR(300) NULL AFTER name;
ALTER TABLE cost_centers ADD COLUMN IF NOT EXISTS is_active BOOLEAN NOT NULL DEFAULT TRUE AFTER description;

-- employees.employment_type: the fixed CHECK list is replaced by the employment_types table.
-- MariaDB stores a CHECK written on a column inside the column definition (DROP CONSTRAINT cannot remove it),
-- so the column is redefined without it. Existing values are kept.
ALTER TABLE employees MODIFY employment_type VARCHAR(40) NOT NULL;
