-- 30_user_sessions.sql — Who's online (Administration → Who's online): one row per sign-in session.
-- Safe to run more than once (also applied automatically). The permission users.online ("Who's online") is added to the
-- HR Supervisor level by the system on the first page after the update; the Super Admin (Owner) always has it.
CREATE TABLE IF NOT EXISTS user_sessions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    session_key CHAR(64) NOT NULL UNIQUE,                 -- SHA-256 of a random key kept in the PHP session
    user_id BIGINT UNSIGNED NOT NULL,
    ip_address VARCHAR(45) NULL, user_agent VARCHAR(300) NULL,
    started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_page VARCHAR(120) NULL, last_title VARCHAR(150) NULL,
    ended_at DATETIME NULL, ended_reason VARCHAR(20) NULL, ended_by BIGINT UNSIGNED NULL,   -- signed_out, timed_out, ended_by_admin, disabled, expired
    INDEX (user_id), INDEX (last_seen_at), INDEX (ended_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
