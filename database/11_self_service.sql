-- 11_self_service.sql — Announcements, HR tickets, schedule-change and time-correction requests (self-service portal).
-- Safe to run more than once. The app also applies it by itself (includes/ess_lib.php → ess_schema()).
ALTER TABLE announcements ADD COLUMN IF NOT EXISTS expires_at DATETIME NULL;
ALTER TABLE announcements ADD COLUMN IF NOT EXISTS attachment_name VARCHAR(200) NULL;
ALTER TABLE announcements ADD COLUMN IF NOT EXISTS is_archived BOOLEAN NOT NULL DEFAULT FALSE;
ALTER TABLE announcements ADD COLUMN IF NOT EXISTS priority VARCHAR(10) NOT NULL DEFAULT 'normal';
ALTER TABLE announcement_reads ADD COLUMN IF NOT EXISTS signed_name VARCHAR(200) NULL;
ALTER TABLE announcement_reads ADD COLUMN IF NOT EXISTS ack_ip VARCHAR(45) NULL;
ALTER TABLE hr_tickets ADD COLUMN IF NOT EXISTS purpose VARCHAR(300) NULL;
ALTER TABLE hr_tickets ADD COLUMN IF NOT EXISTS output_name VARCHAR(200) NULL;
ALTER TABLE hr_tickets ADD COLUMN IF NOT EXISTS attachment_name VARCHAR(200) NULL;
ALTER TABLE hr_tickets ADD COLUMN IF NOT EXISTS created_by BIGINT UNSIGNED NULL;
ALTER TABLE time_corrections ADD COLUMN IF NOT EXISTS punch_step SMALLINT NULL;          -- 1 AM in … 6 OT out
ALTER TABLE time_corrections ADD COLUMN IF NOT EXISTS decided_remarks TEXT NULL;
ALTER TABLE schedule_change_requests ADD COLUMN IF NOT EXISTS decided_by BIGINT UNSIGNED NULL;
ALTER TABLE schedule_change_requests ADD COLUMN IF NOT EXISTS decided_at DATETIME NULL;
ALTER TABLE schedule_change_requests ADD COLUMN IF NOT EXISTS decided_remarks TEXT NULL;
CREATE TABLE IF NOT EXISTS hr_ticket_events (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ticket_id BIGINT UNSIGNED NOT NULL,
    status_from VARCHAR(40) NULL,
    status_to VARCHAR(40) NULL,
    note TEXT NULL,
    internal BOOLEAN NOT NULL DEFAULT FALSE,     -- HR-only notes
    created_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_hr_ticket_events_ticket (ticket_id),
    CONSTRAINT fk_hr_ticket_events_ticket FOREIGN KEY (ticket_id) REFERENCES hr_tickets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
