-- =====================================================================
-- Compensation tables: Employee_Compensation, Employee_Allowances, Employee_Deductions
-- Your design, converted from SQL Server to MySQL/MariaDB:
--   IDENTITY(1,1) -> AUTO_INCREMENT     BIT -> TINYINT(1)
--   Employees(EmployeeID) -> employees(id); EmployeeID is BIGINT UNSIGNED NOT NULL
--   so the foreign key matches employees.id exactly.
-- Table and column names are kept as designed.
--
-- install.php runs this automatically. Running it by hand in phpMyAdmin?
-- If your database has the older employee_allowances table (from hris_schema_mysql.sql),
-- first run:   RENAME TABLE employee_allowances TO employee_allowances_legacy;
-- (On Windows, MySQL table names ignore upper/lower case, so the two names clash.)
-- Safe to run more than once (IF NOT EXISTS).
-- =====================================================================

-- 1. CORE SALARY PROFILE: base compensation, rates and grade, one row per version
CREATE TABLE IF NOT EXISTS Employee_Compensation (
    CompensationID INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    EmployeeID     BIGINT UNSIGNED NOT NULL,

    -- Salary breakdown
    BasicSalary    DECIMAL(18,2) NOT NULL,
    MonthlyRate    DECIMAL(18,2) NOT NULL,
    DailyRate      DECIMAL(18,2) NOT NULL,
    HourlyRate     DECIMAL(18,2) NOT NULL,

    -- Grade and classification
    SalaryGrade    VARCHAR(50) NULL,
    SalaryStep     VARCHAR(50) NULL,

    -- Version control: a salary change adds a new row; older rows get IsActive = 0
    EffectiveDate  DATE NOT NULL,
    IsActive       TINYINT(1) NOT NULL DEFAULT 1,

    KEY idx_ecomp_employee (EmployeeID, IsActive, EffectiveDate),
    CONSTRAINT fk_ecomp_employee FOREIGN KEY (EmployeeID) REFERENCES employees(id),
    CONSTRAINT chk_ecomp_amounts CHECK (BasicSalary >= 0 AND MonthlyRate >= 0 AND DailyRate >= 0 AND HourlyRate >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. EMPLOYEE ALLOWANCES: any number per employee (Transportation, Meal, Communication, Position, Other)
CREATE TABLE IF NOT EXISTS Employee_Allowances (
    AllowanceID    INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    EmployeeID     BIGINT UNSIGNED NOT NULL,

    AllowanceType  VARCHAR(50) NOT NULL,
    AllowanceName  VARCHAR(100) NULL,

    Amount         DECIMAL(18,2) NOT NULL,
    Frequency      VARCHAR(20) NOT NULL DEFAULT 'Monthly',
    IsTaxable      TINYINT(1) NOT NULL DEFAULT 0,     -- used for withholding tax computation

    IsActive       TINYINT(1) NOT NULL DEFAULT 1,

    KEY idx_eallow_employee (EmployeeID, IsActive),
    CONSTRAINT fk_eallow_employee FOREIGN KEY (EmployeeID) REFERENCES employees(id),
    CONSTRAINT chk_eallow_amount CHECK (Amount >= 0),
    CONSTRAINT chk_eallow_frequency CHECK (Frequency IN ('Monthly', 'Semi-Monthly', 'Daily'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. EMPLOYEE DEDUCTIONS & CONTRIBUTIONS: statutory settings and recurring deductions
CREATE TABLE IF NOT EXISTS Employee_Deductions (
    DeductionID       INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    EmployeeID        BIGINT UNSIGNED NOT NULL,

    DeductionCategory VARCHAR(50) NOT NULL,          -- 'Statutory', 'Tax', 'Other'
    DeductionType     VARCHAR(50) NOT NULL,          -- 'SSS', 'PhilHealth', 'Pag-IBIG', 'Withholding Tax', or the name of another authorized deduction

    -- Both NULL = payroll computes it from the official table/bracket
    FixedAmount       DECIMAL(18,2) NULL,
    PercentageRate    DECIMAL(5,2) NULL,

    IsActive          TINYINT(1) NOT NULL DEFAULT 1,

    KEY idx_eded_employee (EmployeeID, IsActive),
    CONSTRAINT fk_eded_employee FOREIGN KEY (EmployeeID) REFERENCES employees(id),
    CONSTRAINT chk_eded_category CHECK (DeductionCategory IN ('Statutory', 'Tax', 'Other')),
    CONSTRAINT chk_eded_amount CHECK (FixedAmount IS NULL OR FixedAmount >= 0),
    CONSTRAINT chk_eded_rate CHECK (PercentageRate IS NULL OR (PercentageRate >= 0 AND PercentageRate <= 100))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
