-- 10_hr_programs.sql — Benefits, Loans / advances, Performance, Training needs, Employee relations, Company property.
-- Safe to run more than once. The app also applies all of this by itself (includes/hrx_lib.php → hrx_schema()).
-- The main tables are in your original schema; these are the additions.

-- Benefits: SSS, PhilHealth, Pag-IBIG and company allowances are benefit types too. If the next line fails because your
-- benefit_plans has no such CHECK, ignore it.
ALTER TABLE benefit_plans MODIFY benefit_type VARCHAR(40) NOT NULL;
ALTER TABLE benefit_plans ADD COLUMN IF NOT EXISTS description TEXT NULL;
ALTER TABLE benefit_plans ADD COLUMN IF NOT EXISTS default_employee_share NUMERIC(14,2) NULL;
ALTER TABLE benefit_plans ADD COLUMN IF NOT EXISTS default_company_share NUMERIC(14,2) NULL;
ALTER TABLE benefit_plans ADD COLUMN IF NOT EXISTS is_active BOOLEAN NOT NULL DEFAULT TRUE;
ALTER TABLE employee_benefits ADD COLUMN IF NOT EXISTS membership_no VARCHAR(255) NULL;      -- encrypted by the app
ALTER TABLE employee_benefits ADD COLUMN IF NOT EXISTS contribution NUMERIC(14,2) NULL;
ALTER TABLE employee_benefits ADD COLUMN IF NOT EXISTS remarks TEXT NULL;
ALTER TABLE employee_benefits ADD COLUMN IF NOT EXISTS updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP;
ALTER TABLE employee_benefits ADD COLUMN IF NOT EXISTS created_by BIGINT UNSIGNED NULL;

-- Loans: approval and audit
ALTER TABLE loans ADD COLUMN IF NOT EXISTS remarks TEXT NULL;
ALTER TABLE loans ADD COLUMN IF NOT EXISTS created_by BIGINT UNSIGNED NULL;
ALTER TABLE loans ADD COLUMN IF NOT EXISTS approved_by BIGINT UNSIGNED NULL;
ALTER TABLE loans ADD COLUMN IF NOT EXISTS approved_at DATETIME NULL;
ALTER TABLE loan_payments ADD COLUMN IF NOT EXISTS remarks VARCHAR(300) NULL;
ALTER TABLE loan_payments ADD COLUMN IF NOT EXISTS created_by BIGINT UNSIGNED NULL;

-- Performance: KPI direction and the review cycle
ALTER TABLE kpis ADD COLUMN IF NOT EXISTS direction VARCHAR(10) NOT NULL DEFAULT 'higher';
ALTER TABLE kpis ADD COLUMN IF NOT EXISTS created_by BIGINT UNSIGNED NULL;
CREATE TABLE IF NOT EXISTS performance_reviews (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id BIGINT UNSIGNED NOT NULL,
    employee_id BIGINT UNSIGNED NOT NULL,
    cycle VARCHAR(20) NOT NULL,                 -- 2026
    phase VARCHAR(20) NOT NULL,                 -- goal_setting, q1, mid_year, q3, year_end
    reviewer_id BIGINT UNSIGNED NULL,
    review_date DATE NULL,
    kpi_score NUMERIC(6,2) NULL,
    rating SMALLINT NULL,                       -- 1 Poor … 5 Outstanding
    kpi_snapshot JSON NULL,
    strengths TEXT NULL, improvements TEXT NULL, comments TEXT NULL, employee_comments TEXT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'draft', -- draft, submitted, acknowledged
    submitted_at DATETIME NULL, acknowledged_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE (employee_id, cycle, phase),
    CONSTRAINT fk_perf_reviews_company FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_perf_reviews_employee FOREIGN KEY (employee_id) REFERENCES employees(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Training needs
ALTER TABLE training_needs ADD COLUMN IF NOT EXISTS remarks TEXT NULL;
ALTER TABLE training_needs ADD COLUMN IF NOT EXISTS employee_training_id BIGINT UNSIGNED NULL;
ALTER TABLE training_needs ADD COLUMN IF NOT EXISTS created_by BIGINT UNSIGNED NULL;
ALTER TABLE training_needs ADD COLUMN IF NOT EXISTS updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP;

-- Employee relations (texts are encrypted by the app)
ALTER TABLE disciplinary_cases ADD COLUMN IF NOT EXISTS decision_date DATE NULL;
ALTER TABLE disciplinary_cases ADD COLUMN IF NOT EXISTS closed_at DATETIME NULL;
ALTER TABLE disciplinary_cases ADD COLUMN IF NOT EXISTS created_by BIGINT UNSIGNED NULL;

-- Company property
ALTER TABLE company_assets ADD COLUMN IF NOT EXISTS asset_tag VARCHAR(50) NULL;
ALTER TABLE company_assets ADD COLUMN IF NOT EXISTS condition_now VARCHAR(20) NOT NULL DEFAULT 'good';
ALTER TABLE company_assets ADD COLUMN IF NOT EXISTS cost NUMERIC(14,2) NULL;
ALTER TABLE company_assets ADD COLUMN IF NOT EXISTS remarks TEXT NULL;
ALTER TABLE company_assets ADD COLUMN IF NOT EXISTS is_active BOOLEAN NOT NULL DEFAULT TRUE;
ALTER TABLE asset_assignments ADD COLUMN IF NOT EXISTS issued_by BIGINT UNSIGNED NULL;
ALTER TABLE asset_assignments ADD COLUMN IF NOT EXISTS remarks TEXT NULL;
ALTER TABLE asset_assignments ADD COLUMN IF NOT EXISTS acknowledged_at DATETIME NULL;
