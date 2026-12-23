-- 15_automation_history.sql — payroll attendance lock, evaluation workflow, requirement matrix. Safe to run more than once.
-- All of this is also applied automatically by the app.

-- Payroll: attendance of a cut-off is locked while its payroll is reviewed and after release
ALTER TABLE daily_time_records ADD COLUMN IF NOT EXISTS locked_run_id BIGINT UNSIGNED NULL;
ALTER TABLE daily_time_records ADD COLUMN IF NOT EXISTS pre_lock_status VARCHAR(40) NULL;

-- Evaluations: approval and the effective date of the regularization decision
ALTER TABLE evaluations ADD COLUMN IF NOT EXISTS rating_label VARCHAR(40) NULL;
ALTER TABLE evaluations ADD COLUMN IF NOT EXISTS approved_by BIGINT UNSIGNED NULL;
ALTER TABLE evaluations ADD COLUMN IF NOT EXISTS approved_at DATETIME NULL;
ALTER TABLE evaluations ADD COLUMN IF NOT EXISTS decision_effective_date DATE NULL;
ALTER TABLE evaluations ADD COLUMN IF NOT EXISTS return_remarks TEXT NULL;
-- Criteria (Attendance, Work quality, …) are seeded per evaluation template the first time an evaluation is opened.

-- Requirement matrix: required / optional, and the positions a requirement applies to (none = everyone)
ALTER TABLE requirements ADD COLUMN IF NOT EXISTS is_required BOOLEAN NOT NULL DEFAULT TRUE;
ALTER TABLE requirements ADD COLUMN IF NOT EXISTS is_active BOOLEAN NOT NULL DEFAULT TRUE;
CREATE TABLE IF NOT EXISTS requirement_positions (
    requirement_id BIGINT UNSIGNED NOT NULL,
    position_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (requirement_id, position_id),
    CONSTRAINT fk_req_pos_req FOREIGN KEY (requirement_id) REFERENCES requirements(id) ON DELETE CASCADE,
    CONSTRAINT fk_req_pos_pos FOREIGN KEY (position_id) REFERENCES positions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
