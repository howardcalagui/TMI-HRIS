-- 28_two_factor_policy.sql — two-factor sign-in policy chosen by the System Administrator
-- (Administration → Company → Two-factor sign-in): off | optional (Yes / No pop-up after sign-in, the default) | required for
-- selected access levels. Safe to run more than once (also applied automatically).
CREATE TABLE IF NOT EXISTS app_settings (
    name VARCHAR(60) NOT NULL PRIMARY KEY,
    value TEXT NOT NULL,
    updated_by BIGINT UNSIGNED NULL,
    updated_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT IGNORE INTO app_settings (name, value, updated_at) VALUES ('twofa_mode', 'optional', NOW());
ALTER TABLE users ADD COLUMN IF NOT EXISTS two_factor_prompt_no_at DATETIME NULL;   -- when the user answered "No, not now" (asked again after 30 days)
