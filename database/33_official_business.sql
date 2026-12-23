-- Official business (OB), Dec 22, 2026. Additive only; also created automatically when the page opens (includes/ob_lib.php).
-- HR fills in Time Out – AM / Time In – PM for employees out on official business. Punches go to attendance_punches
-- (verification 'manual'), each change to time_corrections, and the OB details here. Nothing is deleted.
CREATE TABLE IF NOT EXISTS official_business (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id BIGINT UNSIGNED NOT NULL,
    employee_id BIGINT UNSIGNED NOT NULL,
    work_date DATE NOT NULL,
    am_out DATETIME NULL,
    pm_in DATETIME NULL,
    pm_out_moved DATETIME NULL,                 -- return punch taken as Time Out – AM, counted as Time Out – PM
    reason VARCHAR(20) NOT NULL,
    destination VARCHAR(200) NULL,
    justification TEXT NOT NULL,
    reference_no VARCHAR(60) NULL,
    authorized_by VARCHAR(120) NULL,
    changes TEXT NULL,                          -- JSON: added / voided punches, time_corrections ids, exceptions closed
    status VARCHAR(12) NOT NULL DEFAULT 'applied',
    filed_by BIGINT UNSIGNED NOT NULL,
    filed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    cancelled_by BIGINT UNSIGNED NULL,
    cancelled_at DATETIME NULL,
    cancel_reason VARCHAR(500) NULL,
    INDEX idx_ob_company_date (company_id, work_date),
    INDEX idx_ob_employee_date (employee_id, work_date),
    CONSTRAINT fk_ob_employee FOREIGN KEY (employee_id) REFERENCES employees(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS official_business_punches (
    punch_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    ob_id BIGINT UNSIGNED NOT NULL,
    INDEX idx_obp_ob (ob_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
