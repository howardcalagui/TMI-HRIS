-- 27_payroll_facebio_edition.sql — settings table and pay frequency. The system stays the FULL HRIS (every module).
-- The Payroll + FaceBio edition (attendance with face recognition, payroll, payslips only) is optional: the Super Admin
-- chooses it in Administration → Company → System modules (Full HRIS brings every module back; no data is removed).
-- Also adds the pay frequency per salary rate (weekly / semi-monthly 15-day cut-off / monthly). Safe to run more than once.
CREATE TABLE IF NOT EXISTS app_settings (
    name VARCHAR(60) NOT NULL PRIMARY KEY,
    value TEXT NOT NULL,
    updated_by BIGINT UNSIGNED NULL,
    updated_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
ALTER TABLE Employee_Compensation ADD COLUMN IF NOT EXISTS PayFrequency VARCHAR(15) NOT NULL DEFAULT 'semi_monthly';   -- weekly | semi_monthly | monthly
