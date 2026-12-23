-- 09_salary_adjustments.sql — Salary Adjustment Log. Safe to run more than once.
-- (The app also adds these columns by itself the first time Salary adjustments is opened.)
-- salary_adjustments is in your original schema; these columns link it to the salary rates and record the final decision.

ALTER TABLE salary_adjustments ADD COLUMN IF NOT EXISTS compensation_id INT UNSIGNED NULL;      -- the Employee_Compensation row it created
ALTER TABLE salary_adjustments ADD COLUMN IF NOT EXISTS approved_by     BIGINT UNSIGNED NULL;   -- final (Management) approver
ALTER TABLE salary_adjustments ADD COLUMN IF NOT EXISTS approved_at     DATETIME NULL;
ALTER TABLE salary_adjustments ADD COLUMN IF NOT EXISTS applied_at      DATETIME NULL;          -- when it became the active pay rate
ALTER TABLE salary_adjustments ADD COLUMN IF NOT EXISTS decided_remarks TEXT NULL;
ALTER TABLE Employee_Compensation ADD COLUMN IF NOT EXISTS SalaryAdjustmentID BIGINT UNSIGNED NULL;

-- Roles for the approval chain HR → Department head → Finance → Management (also created automatically):
INSERT IGNORE INTO roles (name) VALUES ('finance'), ('management');
-- Department head = org_units.head_employee_id of the employee's department (set it in Job descriptions → Departments).
