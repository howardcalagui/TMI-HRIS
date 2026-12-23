-- 16_recruitment.sql — requisition approval chain, applicant profile, communication history, interview evaluation,
-- job offer approval and online acceptance. Safe to run more than once (also applied automatically).

ALTER TABLE job_requisitions ADD COLUMN IF NOT EXISTS required_documents TEXT NULL;

ALTER TABLE interviews ADD COLUMN IF NOT EXISTS reschedule_count SMALLINT NOT NULL DEFAULT 0;
ALTER TABLE interviews ADD COLUMN IF NOT EXISTS reschedule_reason VARCHAR(300) NULL;
ALTER TABLE interviews ADD COLUMN IF NOT EXISTS invitation_sent_at DATETIME NULL;
-- interviews.answers (JSON, in your schema) holds the questions with their 1–5 scores and notes.

ALTER TABLE job_offers ADD COLUMN IF NOT EXISTS approved_by BIGINT UNSIGNED NULL;
ALTER TABLE job_offers ADD COLUMN IF NOT EXISTS approved_at DATETIME NULL;
ALTER TABLE job_offers ADD COLUMN IF NOT EXISTS sent_at DATETIME NULL;
ALTER TABLE job_offers ADD COLUMN IF NOT EXISTS accept_token_hash CHAR(64) NULL;      -- SHA-256 of the one-time link; the link itself is never stored
ALTER TABLE job_offers ADD COLUMN IF NOT EXISTS token_expires_at DATETIME NULL;
ALTER TABLE job_offers ADD COLUMN IF NOT EXISTS signed_name VARCHAR(150) NULL;
ALTER TABLE job_offers ADD COLUMN IF NOT EXISTS response_ip VARCHAR(45) NULL;
ALTER TABLE job_offers ADD COLUMN IF NOT EXISTS decline_reason VARCHAR(500) NULL;

CREATE TABLE IF NOT EXISTS applicant_communications (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    applicant_id BIGINT UNSIGNED NOT NULL,
    application_id BIGINT UNSIGNED NULL,
    channel VARCHAR(20) NOT NULL,             -- call, email, sms, message, meeting, letter, other
    direction VARCHAR(10) NOT NULL DEFAULT 'out',
    summary TEXT NOT NULL,
    created_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX (applicant_id, created_at),
    CONSTRAINT fk_app_comm_applicant FOREIGN KEY (applicant_id) REFERENCES applicants(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- Approval chains (created automatically): "requisition" Department head → HR → Management → Finance (budget); "job_offer" HR → Management.
