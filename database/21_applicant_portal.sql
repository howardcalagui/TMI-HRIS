-- 21_applicant_portal.sql — public careers page, online applications and the applicant requirements portal.
-- Safe to run more than once (also applied automatically).
CREATE TABLE IF NOT EXISTS applicant_documents (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    application_id BIGINT UNSIGNED NOT NULL,
    requirement_id BIGINT UNSIGNED NULL,
    doc_type VARCHAR(20) NOT NULL DEFAULT 'requirement',   -- resume, requirement
    file_path VARCHAR(500) NOT NULL, original_name VARCHAR(200) NULL, mime_type VARCHAR(100) NULL, file_size BIGINT UNSIGNED NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'submitted',      -- submitted, verified, rejected
    remarks VARCHAR(500) NULL,
    uploaded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, reviewed_by BIGINT UNSIGNED NULL, reviewed_at DATETIME NULL,
    imported_document_id BIGINT UNSIGNED NULL,            -- employee_documents row created on hire
    INDEX (application_id, requirement_id),
    CONSTRAINT fk_appdoc_application FOREIGN KEY (application_id) REFERENCES applications(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS applicant_portal_tokens (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    application_id BIGINT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL UNIQUE,                   -- SHA-256 of the link; the link itself is never stored
    expires_at DATETIME NOT NULL, created_by BIGINT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    revoked_at DATETIME NULL, last_used_at DATETIME NULL,
    INDEX (application_id),
    CONSTRAINT fk_portal_token_application FOREIGN KEY (application_id) REFERENCES applications(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
