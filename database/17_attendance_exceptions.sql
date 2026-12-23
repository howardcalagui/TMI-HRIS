-- 17_attendance_exceptions.sql — geofencing exception workflow and supervisor attendance approval (sections 18 and 20).
-- Safe to run more than once (also applied automatically). Manual adjustments use time_corrections (in your schema).
CREATE TABLE IF NOT EXISTS attendance_exceptions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id BIGINT UNSIGNED NOT NULL,
    employee_id BIGINT UNSIGNED NOT NULL,
    work_date DATE NOT NULL,
    exc_type VARCHAR(20) NOT NULL,            -- location, missing, late, undertime, absence, overtime, schedule
    punch_id BIGINT UNSIGNED NULL,            -- the flagged punch (location exceptions); 0 for day-level exceptions
    details VARCHAR(500) NOT NULL,
    minutes INT NULL,
    status VARCHAR(30) NOT NULL DEFAULT 'open', -- open, explanation_requested, explained, escalated, approved, rejected, corrected
    explanation TEXT NULL, explained_at DATETIME NULL,
    requested_by BIGINT UNSIGNED NULL, requested_at DATETIME NULL,
    supervisor_decision VARCHAR(20) NULL, supervisor_remarks VARCHAR(1000) NULL, supervisor_by BIGINT UNSIGNED NULL, supervisor_at DATETIME NULL,
    escalated_by BIGINT UNSIGNED NULL, escalated_at DATETIME NULL,
    hr_decision VARCHAR(20) NULL, hr_remarks VARCHAR(1000) NULL, hr_by BIGINT UNSIGNED NULL, hr_at DATETIME NULL,
    correction_id BIGINT UNSIGNED NULL,       -- time_corrections row (original / revised time, reason, requested / approved by)
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_exc (employee_id, work_date, exc_type, punch_id),
    INDEX (company_id, status),
    CONSTRAINT fk_att_exc_emp FOREIGN KEY (employee_id) REFERENCES employees(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- Note: punches with status 'rejected' (HR rejected a location exception) no longer count in the hours, like 'void'.
