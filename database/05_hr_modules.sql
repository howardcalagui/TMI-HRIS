-- =====================================================================
-- 05_hr_modules.sql — tables that complete Company, Government IDs, Contracts,
-- Trainings, Overtime and Leave. Every new table links to existing ones:
--
--   companies 1──1 hr_policies                       rest days, OT limits, night-differential window, leave rules
--   overtime_requests 1──1 overtime_computations     Regular / Rest day / Holiday / Special holiday OT, night diff, estimate
--        └─ uses Employee_Compensation (hourly rate), holidays, employee_schedules, pay_rules
--   leave_applications 1──n leave_application_days   each counted date (rest days and holidays left out)
--   approval_workflow_steps 1──1 approval_step_rules "final approval, if applicable" (e.g. leave of 5+ days)
--   employee_government_ids 1──n employee_government_id_documents ──1 employee_documents (scanned IDs)
--
-- Existing tables used as they are: employment_contracts, trainings, employee_trainings,
-- overtime_requests, leave_types, leave_applications, leave_ledger, leave_blackout_periods,
-- holidays, pay_rules, approval_workflows / _steps / _requests / _actions, employee_documents.
--
-- install.php runs this automatically. Safe to run more than once.
-- =====================================================================

-- 1. Company HR policy (one row per company)
CREATE TABLE IF NOT EXISTS hr_policies (
    company_id                    BIGINT UNSIGNED PRIMARY KEY,
    rest_days                     VARCHAR(30) NOT NULL DEFAULT 'sun',      -- comma list: mon,tue,wed,thu,fri,sat,sun
    regular_hours_per_day         DECIMAL(4,2) NOT NULL DEFAULT 8.00,
    ot_min_minutes                SMALLINT NOT NULL DEFAULT 30,             -- shorter requests are refused
    ot_max_daily_minutes          SMALLINT NOT NULL DEFAULT 240,            -- "Excessive OT" alert above these
    ot_max_weekly_minutes         SMALLINT NOT NULL DEFAULT 720,
    ot_max_monthly_minutes        SMALLINT NOT NULL DEFAULT 2400,
    ot_require_prior_approval     TINYINT(1) NOT NULL DEFAULT 1,            -- filed after the OT started = alert
    ot_late_filing_days           SMALLINT NOT NULL DEFAULT 3,              -- filing allowed up to N days after
    night_diff_start              TIME NOT NULL DEFAULT '22:00:00',
    night_diff_end                TIME NOT NULL DEFAULT '06:00:00',
    leave_final_approval_min_days DECIMAL(5,1) NOT NULL DEFAULT 5.0,        -- final approval needed from this many days
    approval_overdue_hours        SMALLINT NOT NULL DEFAULT 48,             -- "Missing approval" alert after
    updated_at                    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_hr_policies_company FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE CASCADE,
    CONSTRAINT chk_hr_policies_ot CHECK (ot_min_minutes >= 0 AND ot_max_daily_minutes > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Overtime computation (one per request; recomputed when approved)
CREATE TABLE IF NOT EXISTS overtime_computations (
    id                          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    overtime_request_id         BIGINT UNSIGNED NOT NULL,
    day_type                    VARCHAR(40) NOT NULL,
    holiday_id                  BIGINT UNSIGNED NULL,
    compensation_id             INT UNSIGNED NULL,                      -- Employee_Compensation row used
    hourly_rate                 DECIMAL(18,2) NULL,
    counted_minutes             INT NOT NULL,                           -- requested, or approved once approved
    regular_ot_minutes          INT NOT NULL DEFAULT 0,
    rest_day_ot_minutes         INT NOT NULL DEFAULT 0,
    holiday_ot_minutes          INT NOT NULL DEFAULT 0,                 -- regular (and double) holiday
    special_holiday_ot_minutes  INT NOT NULL DEFAULT 0,
    night_diff_minutes          INT NOT NULL DEFAULT 0,
    first8_rule_code            VARCHAR(50) NULL,                       -- pay_rules codes used
    excess_rule_code            VARCHAR(50) NOT NULL,
    first8_multiplier           DECIMAL(9,4) NULL,
    excess_multiplier           DECIMAL(9,4) NOT NULL,
    night_diff_rate             DECIMAL(9,4) NOT NULL,
    estimated_amount            DECIMAL(18,2) NULL,
    computed_at                 DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_otc_request (overtime_request_id),
    CONSTRAINT fk_otc_request FOREIGN KEY (overtime_request_id) REFERENCES overtime_requests(id) ON DELETE CASCADE,
    CONSTRAINT fk_otc_holiday FOREIGN KEY (holiday_id) REFERENCES holidays(id),
    CONSTRAINT fk_otc_compensation FOREIGN KEY (compensation_id) REFERENCES Employee_Compensation(CompensationID),
    CONSTRAINT chk_otc_day_type CHECK (day_type IN ('regular','rest_day','regular_holiday','special_holiday',
                                       'regular_holiday_rest_day','special_holiday_rest_day','double_holiday','double_holiday_rest_day'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Each counted day of a leave (used for overlap checks and attendance)
CREATE TABLE IF NOT EXISTS leave_application_days (
    id                   BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    leave_application_id BIGINT UNSIGNED NOT NULL,
    employee_id          BIGINT UNSIGNED NOT NULL,
    leave_date           DATE NOT NULL,
    day_fraction         DECIMAL(3,1) NOT NULL DEFAULT 1.0,
    UNIQUE KEY uq_lad_app_date (leave_application_id, leave_date),
    KEY idx_lad_employee_date (employee_id, leave_date),
    CONSTRAINT fk_lad_application FOREIGN KEY (leave_application_id) REFERENCES leave_applications(id) ON DELETE CASCADE,
    CONSTRAINT fk_lad_employee FOREIGN KEY (employee_id) REFERENCES employees(id),
    CONSTRAINT chk_lad_fraction CHECK (day_fraction IN (0.5, 1.0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Conditions on approval steps ("Final approval, if applicable")
CREATE TABLE IF NOT EXISTS approval_step_rules (
    step_id   BIGINT UNSIGNED PRIMARY KEY,
    min_days  DECIMAL(5,1) NULL,          -- step applies only to requests of at least this many days
    CONSTRAINT fk_asr_step FOREIGN KEY (step_id) REFERENCES approval_workflow_steps(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Scanned government IDs (front / back), stored as employee_documents
CREATE TABLE IF NOT EXISTS employee_government_id_documents (
    id                 BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    government_id_id   BIGINT UNSIGNED NOT NULL,
    document_id        BIGINT UNSIGNED NOT NULL,
    side               VARCHAR(10) NOT NULL DEFAULT 'front',
    UNIQUE KEY uq_egid_side (government_id_id, side),
    CONSTRAINT fk_egid_government_id FOREIGN KEY (government_id_id) REFERENCES employee_government_ids(id) ON DELETE CASCADE,
    CONSTRAINT fk_egid_document FOREIGN KEY (document_id) REFERENCES employee_documents(id),
    CONSTRAINT chk_egid_side CHECK (side IN ('front','back'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Defaults for existing companies
INSERT IGNORE INTO hr_policies (company_id) SELECT id FROM companies;

-- Philippine premium pay (DOLE Handbook on Workers' Statutory Monetary Benefits).
-- Multipliers of the hourly rate. Verify against current issuances; edit in pay_rules if your company pays more.
INSERT IGNORE INTO pay_rules (company_id, rule_code, description, multiplier, effective_from)
SELECT c.id, r.code, r.description, r.multiplier, '2000-01-01'
FROM companies c
JOIN (
          SELECT 'OT_REG'   AS code, 'Overtime on an ordinary working day'          AS description, 1.2500 AS multiplier
    UNION SELECT 'RD',       'Work on a rest day (first 8 hours)',                    1.3000
    UNION SELECT 'RD_OT',    'Overtime on a rest day',                                1.6900
    UNION SELECT 'SH',       'Work on a special non-working day (first 8 hours)',     1.3000
    UNION SELECT 'SH_OT',    'Overtime on a special non-working day',                 1.6900
    UNION SELECT 'SH_RD',    'Special day that is also a rest day (first 8 hours)',   1.5000
    UNION SELECT 'SH_RD_OT', 'Overtime on a special day that is also a rest day',     1.9500
    UNION SELECT 'RH',       'Work on a regular holiday (first 8 hours)',             2.0000
    UNION SELECT 'RH_OT',    'Overtime on a regular holiday',                         2.6000
    UNION SELECT 'RH_RD',    'Regular holiday that is also a rest day (first 8 hours)', 2.6000
    UNION SELECT 'RH_RD_OT', 'Overtime on a regular holiday that is also a rest day', 3.3800
    UNION SELECT 'DH',       'Work on a double holiday (first 8 hours)',              3.0000
    UNION SELECT 'DH_OT',    'Overtime on a double holiday',                          3.9000
    UNION SELECT 'DH_RD',    'Double holiday that is also a rest day (first 8 hours)', 3.9000
    UNION SELECT 'DH_RD_OT', 'Overtime on a double holiday that is also a rest day',  5.0700
    UNION SELECT 'ND',       'Night differential (10% of the applicable hourly rate)', 0.1000
) r;
