-- 26_gov_contributions_payslip.sql — government contribution rates maintained by Finance, payroll contribution settings,
-- daily-paid workers and the company payslip format. Safe to run more than once (also applied automatically).
ALTER TABLE Employee_Compensation ADD COLUMN IF NOT EXISTS PayBasis VARCHAR(10) NOT NULL DEFAULT 'monthly';     -- monthly | daily
ALTER TABLE employment_types ADD COLUMN IF NOT EXISTS gov_contributions BOOLEAN NOT NULL DEFAULT TRUE;
UPDATE employment_types SET gov_contributions = 0 WHERE code = 'independent_contractor';

CREATE TABLE IF NOT EXISTS gov_contribution_rates (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    agency VARCHAR(20) NOT NULL,                       -- sss, philhealth, pagibig
    effective_from DATE NOT NULL,
    ee_rate DECIMAL(7,5) NOT NULL, er_rate DECIMAL(7,5) NOT NULL,
    floor_amount DECIMAL(12,2) NULL, ceiling_amount DECIMAL(12,2) NULL, bracket_step DECIMAL(10,2) NULL,
    ec_low DECIMAL(10,2) NULL, ec_high DECIMAL(10,2) NULL, ec_threshold DECIMAL(12,2) NULL,
    low_threshold DECIMAL(12,2) NULL, low_ee_rate DECIMAL(7,5) NULL,
    source VARCHAR(300) NULL, notes VARCHAR(1000) NULL, created_by BIGINT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_gov_rate (agency, effective_from)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO gov_contribution_rates (agency, effective_from, ee_rate, er_rate, floor_amount, ceiling_amount, bracket_step, ec_low, ec_high, ec_threshold, source, notes) VALUES
 ('sss', '2025-01-01', 0.05, 0.10, 5000, 35000, 500, 10, 30, 15000, 'RA 11199 (Social Security Act of 2018); SSS 2026 contribution schedule',
  '15% of the Monthly Salary Credit: employee 5%, employer 10% plus EC (P10 below P15,000 MSC, P30 at/above). MSC P5,000-P35,000 in P500 brackets; maximum employee share P1,750/month.'),
 ('philhealth', '2024-01-01', 0.025, 0.025, 10000, 100000, NULL, NULL, NULL, NULL, 'RA 11223 (Universal Health Care Act); PhilHealth premium rate 2026 per approved schedule',
  '5% of the monthly basic salary, shared equally (employee 2.5%). Salary floor P10,000, ceiling P100,000.');
INSERT IGNORE INTO gov_contribution_rates (agency, effective_from, ee_rate, er_rate, ceiling_amount, low_threshold, low_ee_rate, source, notes) VALUES
 ('pagibig', '2024-02-01', 0.02, 0.02, 10000, 1500, 0.01, 'RA 9679 (HDMF Law of 2009); HDMF Circular No. 460 (effective Feb 2024)',
  'Employee 2% of monthly compensation (1% if P1,500 or less), employer 2%. Maximum Fund Salary P10,000: maximum employee share P200/month.');

CREATE TABLE IF NOT EXISTS payroll_settings (
    company_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    daily_factor DECIMAL(6,2) NOT NULL DEFAULT 26.00,  -- monthly equivalent of a daily rate (days)
    split_mode VARCHAR(10) NOT NULL DEFAULT 'spread',  -- spread | last
    updated_by BIGINT UNSIGNED NULL, updated_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
