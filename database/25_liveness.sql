-- 25_liveness.sql — face liveness (anti-photo) at clock-in. Safe to run more than once (also applied automatically).
-- attendance_punches.liveness_score already exists in the original schema.
ALTER TABLE attendance_punches ADD COLUMN IF NOT EXISTS liveness_result VARCHAR(10) NULL;          -- passed, failed, missing (NULL = not checked)
ALTER TABLE attendance_punches ADD COLUMN IF NOT EXISTS liveness_snapshot_path VARCHAR(500) NULL;  -- evidence frame from the moment of the challenge
CREATE TABLE IF NOT EXISTS liveness_used (                                                         -- kiosk challenges: each signed challenge works once
    nonce_hash CHAR(64) NOT NULL PRIMARY KEY,
    used_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX (used_at)
) ENGINE=InnoDB;
