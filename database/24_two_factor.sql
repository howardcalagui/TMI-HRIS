-- 24_two_factor.sql — two-factor sign-in (TOTP authenticator app). Safe to run more than once (also applied automatically).
-- users.two_factor_secret already exists in the original schema; it holds the ENCRYPTED secret (AES-256-GCM, storage/.data_key).
ALTER TABLE users ADD COLUMN IF NOT EXISTS two_factor_enabled_at DATETIME NULL;
ALTER TABLE users ADD COLUMN IF NOT EXISTS two_factor_last_step BIGINT NULL;     -- last accepted 30-second step: a code works once
ALTER TABLE users ADD COLUMN IF NOT EXISTS two_factor_recovery TEXT NULL;        -- JSON list of password hashes of the recovery codes
ALTER TABLE users ADD COLUMN IF NOT EXISTS two_factor_exempt_until DATETIME NULL;      -- emergency password-only access until (tools/twofa_check.php --reset --grace=HOURS)
