-- 12_offboarding.sql — Separation / offboarding and Final pay / clearance. Safe to run more than once.
-- The app also applies this by itself (includes/offboarding_lib.php → offboarding_schema()).
-- separations, clearance_items and final_pay are in your original schema; these are the additions.

ALTER TABLE separations ADD COLUMN IF NOT EXISTS filed_by BIGINT UNSIGNED NULL;
ALTER TABLE separations ADD COLUMN IF NOT EXISTS accepted_at DATETIME NULL;
ALTER TABLE separations ADD COLUMN IF NOT EXISTS completed_at DATETIME NULL;
ALTER TABLE separations ADD COLUMN IF NOT EXISTS remarks TEXT NULL;
ALTER TABLE clearance_items ADD COLUMN IF NOT EXISTS source VARCHAR(40) NULL;          -- loan, asset, … (generated items)
ALTER TABLE clearance_items ADD COLUMN IF NOT EXISTS source_id BIGINT UNSIGNED NULL;
ALTER TABLE final_pay ADD COLUMN IF NOT EXISTS prepared_by BIGINT UNSIGNED NULL;
ALTER TABLE final_pay ADD COLUMN IF NOT EXISTS approved_by BIGINT UNSIGNED NULL;
ALTER TABLE final_pay ADD COLUMN IF NOT EXISTS approved_at DATETIME NULL;
ALTER TABLE final_pay ADD COLUMN IF NOT EXISTS released_by BIGINT UNSIGNED NULL;
ALTER TABLE final_pay ADD COLUMN IF NOT EXISTS remarks TEXT NULL;

-- Exit checklist (resignation letter, clearance, property / ID / keys return, account deactivation, final payroll,
-- final pay documents, certificate of employment, exit interview)
CREATE TABLE IF NOT EXISTS separation_checklist (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    separation_id BIGINT UNSIGNED NOT NULL,
    item_key VARCHAR(40) NOT NULL,
    done_at DATETIME NULL,
    done_by BIGINT UNSIGNED NULL,
    remarks VARCHAR(500) NULL,
    UNIQUE (separation_id, item_key),
    CONSTRAINT fk_sep_checklist_sep FOREIGN KEY (separation_id) REFERENCES separations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Role for the IT / Admin approval and clearance step (also created automatically)
INSERT IGNORE INTO roles (name) VALUES ('it_admin');
