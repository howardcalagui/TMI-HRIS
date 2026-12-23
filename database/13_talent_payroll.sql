-- 13_talent_payroll.sql — Recruitment, onboarding, evaluations schedule, medical examinations, payroll processing.
-- Safe to run more than once. The app also applies it (includes/talent_lib.php → talent_schema()).
-- Recruitment (job_requisitions, applicants, applications, interviews, job_offers), evaluations and payroll tables
-- (payroll_periods, payroll_runs, payroll_employees, payroll_items, payroll_adjustments, payroll_exceptions) are in your schema.

ALTER TABLE job_requisitions ADD COLUMN IF NOT EXISTS approved_by BIGINT UNSIGNED NULL;
ALTER TABLE job_requisitions ADD COLUMN IF NOT EXISTS approved_at DATETIME NULL;
ALTER TABLE job_requisitions ADD COLUMN IF NOT EXISTS posted_at DATETIME NULL;
ALTER TABLE job_requisitions ADD COLUMN IF NOT EXISTS posting_text TEXT NULL;
ALTER TABLE job_requisitions ADD COLUMN IF NOT EXISTS remarks TEXT NULL;
ALTER TABLE job_offers ADD COLUMN IF NOT EXISTS created_by BIGINT UNSIGNED NULL;
ALTER TABLE job_offers ADD COLUMN IF NOT EXISTS employee_id BIGINT UNSIGNED NULL;
ALTER TABLE evaluations ADD COLUMN IF NOT EXISTS rating_label VARCHAR(40) NULL;

CREATE TABLE IF NOT EXISTS onboarding_tasks (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, employee_id BIGINT UNSIGNED NOT NULL, task_key VARCHAR(40) NOT NULL, label VARCHAR(200) NOT NULL,
    due_date DATE NULL, done_at DATETIME NULL, done_by BIGINT UNSIGNED NULL, remarks VARCHAR(500) NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (employee_id, task_key), CONSTRAINT fk_onboarding_employee FOREIGN KEY (employee_id) REFERENCES employees(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS medical_exams (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id BIGINT UNSIGNED NOT NULL, employee_id BIGINT UNSIGNED NOT NULL, exam_type VARCHAR(30) NOT NULL,
    exam_date DATE NULL, clinic VARCHAR(200) NULL, result VARCHAR(30) NOT NULL DEFAULT 'pending', findings TEXT NULL,   -- findings encrypted by the app
    next_due_date DATE NULL, document_path VARCHAR(500) NULL, created_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_medical_employee FOREIGN KEY (employee_id) REFERENCES employees(id), CONSTRAINT fk_medical_company FOREIGN KEY (company_id) REFERENCES companies(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
