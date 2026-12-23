-- 07_job_descriptions.sql — extra columns for Job Description Management. Safe to run more than once.
-- (The app also adds them by itself the first time Job descriptions is opened.)
-- Everything else is in your original schema: positions, salary_grades, job_descriptions, jd_acknowledgments.

ALTER TABLE job_descriptions ADD COLUMN IF NOT EXISTS qualifications TEXT NULL AFTER performance_indicators;
ALTER TABLE job_descriptions ADD COLUMN IF NOT EXISTS change_notes   TEXT NULL;          -- what changed in this version
ALTER TABLE job_descriptions ADD COLUMN IF NOT EXISTS review_remarks TEXT NULL;          -- approver's remarks when returned
ALTER TABLE job_descriptions ADD COLUMN IF NOT EXISTS created_by     BIGINT UNSIGNED NULL;
ALTER TABLE job_descriptions ADD COLUMN IF NOT EXISTS submitted_by   BIGINT UNSIGNED NULL;
ALTER TABLE job_descriptions ADD COLUMN IF NOT EXISTS submitted_at   DATETIME NULL;
ALTER TABLE job_descriptions ADD COLUMN IF NOT EXISTS archived_at    DATETIME NULL;
ALTER TABLE job_descriptions ADD COLUMN IF NOT EXISTS archive_reason VARCHAR(300) NULL;
