-- 29_access_levels.sql — access levels managed by the Super Admin (Owner): User accounts → Access levels.
-- Names / descriptions / custom levels on roles; longer settings values. The new built-in level HR Staff (Coordinator)
-- and the defaults of this version (Finance: payroll only; Employee / Staff: biometrics only) are applied by the system
-- once, on the first page after the update. Safe to run more than once.
ALTER TABLE roles ADD COLUMN IF NOT EXISTS label VARCHAR(100) NULL;
ALTER TABLE roles ADD COLUMN IF NOT EXISTS description VARCHAR(300) NULL;
ALTER TABLE roles ADD COLUMN IF NOT EXISTS is_custom BOOLEAN NOT NULL DEFAULT FALSE;
CREATE TABLE IF NOT EXISTS app_settings (name VARCHAR(60) NOT NULL PRIMARY KEY, value TEXT NOT NULL, updated_by BIGINT UNSIGNED NULL, updated_at DATETIME NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
ALTER TABLE app_settings MODIFY value TEXT NOT NULL;
