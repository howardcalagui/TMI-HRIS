-- =====================================================================
-- HRIS + FACIAL RECOGNITION ATTENDANCE — MySQL 8.0 SCHEMA (InnoDB, utf8mb4)
-- Conventions:
--   * snake_case, plural table names, BIGINT UNSIGNED identity PKs
--   * company_id on every business table (multi-company)
--   * money NUMERIC(14,2); rates NUMERIC(9,4); timestamps DATETIME
--   * status columns are VARCHAR(40) + CHECK (MySQL 8.0.16+ enforces CHECK; map to PHP enums)
--   * history tables are append-only (effective_date / effective_from)
--   * created_at/updated_at on all tables; deleted_at where soft delete
-- Order follows the build phases (0 → 5). Face matching runs in the Python service
-- (embeddings cached in memory / FAISS); MySQL only stores the encrypted templates.

SET NAMES utf8mb4;
SET time_zone = '+08:00';
-- =====================================================================


-- =====================================================================
-- PHASE 0 — FOUNDATION
-- =====================================================================

-- ---------- Company / organization ----------
CREATE TABLE companies (
    id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code                VARCHAR(20)  NOT NULL UNIQUE,
    name                VARCHAR(200) NOT NULL,
    registered_name     VARCHAR(200),
    trade_name          VARCHAR(200),
    tin                 VARCHAR(20),
    sss_employer_no     VARCHAR(20),
    philhealth_employer_no VARCHAR(20),
    pagibig_employer_no VARCHAR(20),
    address             TEXT,
    contact_number      VARCHAR(50),
    email               VARCHAR(150),
    logo_path           VARCHAR(500),
    payroll_settings    JSON NOT NULL DEFAULT ('{}'),   -- default period type, cutoffs, rounding
    is_active           BOOLEAN NOT NULL DEFAULT TRUE,
    created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE company_policies (
    id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id   BIGINT UNSIGNED NOT NULL,
    title        VARCHAR(200) NOT NULL,
    body         TEXT,
    file_path    VARCHAR(500),
    effective_date DATE,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_company_policies_company_id FOREIGN KEY (company_id) REFERENCES companies(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Generic hierarchy: business_unit > property > branch > department > section
CREATE TABLE org_units (
    id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id   BIGINT UNSIGNED NOT NULL,
    parent_id    BIGINT UNSIGNED,
    unit_type    VARCHAR(40) NOT NULL CHECK (unit_type IN ('business_unit','property','branch','department','section')),
    code         VARCHAR(30) NOT NULL,
    name         VARCHAR(200) NOT NULL,
    head_employee_id BIGINT UNSIGNED,                 -- FK added after employees
    is_active    BOOLEAN NOT NULL DEFAULT TRUE,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE (company_id, unit_type, code),
    CONSTRAINT fk_org_units_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_org_units_parent_id FOREIGN KEY (parent_id) REFERENCES org_units(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX idx_org_units_1 ON org_units (company_id, parent_id);

CREATE TABLE cost_centers (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id  BIGINT UNSIGNED NOT NULL,
    code        VARCHAR(30) NOT NULL,
    name        VARCHAR(200) NOT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE (company_id, code),
    CONSTRAINT fk_cost_centers_company_id FOREIGN KEY (company_id) REFERENCES companies(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Work locations double as geofences
CREATE TABLE work_locations (
    id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id    BIGINT UNSIGNED NOT NULL,
    org_unit_id   BIGINT UNSIGNED,
    name          VARCHAR(200) NOT NULL,
    address       TEXT,
    latitude      NUMERIC(10,7),
    longitude     NUMERIC(10,7),
    geofence_radius_m INTEGER NOT NULL DEFAULT 100,
    is_active     BOOLEAN NOT NULL DEFAULT TRUE,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_work_locations_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_work_locations_org_unit_id FOREIGN KEY (org_unit_id) REFERENCES org_units(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE salary_grades (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id  BIGINT UNSIGNED NOT NULL,
    grade       VARCHAR(20) NOT NULL,
    step        SMALLINT NOT NULL DEFAULT 1,
    min_salary  NUMERIC(14,2),
    max_salary  NUMERIC(14,2),
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE (company_id, grade, step),
    CONSTRAINT fk_salary_grades_company_id FOREIGN KEY (company_id) REFERENCES companies(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE positions (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id      BIGINT UNSIGNED NOT NULL,
    code            VARCHAR(30) NOT NULL,
    title           VARCHAR(200) NOT NULL,
    department_id   BIGINT UNSIGNED,
    reports_to_position_id BIGINT UNSIGNED,
    salary_grade_id BIGINT UNSIGNED,
    level           SMALLINT,                    -- rank for position hierarchy
    is_active       BOOLEAN NOT NULL DEFAULT TRUE,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE (company_id, code),
    CONSTRAINT fk_positions_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_positions_department_id FOREIGN KEY (department_id) REFERENCES org_units(id),
    CONSTRAINT fk_positions_reports_to_position_id FOREIGN KEY (reports_to_position_id) REFERENCES positions(id),
    CONSTRAINT fk_positions_salary_grade_id FOREIGN KEY (salary_grade_id) REFERENCES salary_grades(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Users, roles, permissions ----------
CREATE TABLE users (
    id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_id       BIGINT UNSIGNED,                 -- FK added after employees
    name              VARCHAR(200) NOT NULL,
    email             VARCHAR(150) NOT NULL UNIQUE,
    password          VARCHAR(255) NOT NULL,
    authority_level   SMALLINT NOT NULL DEFAULT 1,   -- approval ceiling
    two_factor_secret TEXT,
    is_active         BOOLEAN NOT NULL DEFAULT TRUE,
    last_login_at     DATETIME,
    created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE roles (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name        VARCHAR(100) NOT NULL UNIQUE,     -- super_admin, hr_officer, payroll, supervisor, employee...
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE permissions (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name        VARCHAR(150) NOT NULL UNIQUE,     -- e.g. payroll.approve, employees.view_salary
    module      VARCHAR(60) NOT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE role_permissions (
    role_id       BIGINT UNSIGNED NOT NULL,
    permission_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (role_id, permission_id),
    CONSTRAINT fk_role_permissions_role_id FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE,
    CONSTRAINT fk_role_permissions_permission_id FOREIGN KEY (permission_id) REFERENCES permissions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Role per company scope (a user can be HR in one company, viewer in another)
CREATE TABLE user_roles (
    user_id     BIGINT UNSIGNED NOT NULL,
    role_id     BIGINT UNSIGNED NOT NULL,
    company_id  BIGINT UNSIGNED NOT NULL,
    org_unit_id BIGINT UNSIGNED,  -- optional narrower scope
    PRIMARY KEY (user_id, role_id, company_id),
    CONSTRAINT fk_user_roles_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_user_roles_role_id FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE,
    CONSTRAINT fk_user_roles_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_user_roles_org_unit_id FOREIGN KEY (org_unit_id) REFERENCES org_units(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Audit trail ----------
CREATE TABLE audit_logs (
    id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id    BIGINT UNSIGNED,
    user_id       BIGINT UNSIGNED,
    auditable_type VARCHAR(150) NOT NULL,
    auditable_id  BIGINT UNSIGNED NOT NULL,
    event         VARCHAR(30) NOT NULL,          -- created, updated, deleted, viewed, approved
    old_values    JSON,
    new_values    JSON,
    reason        TEXT,
    ip_address    VARCHAR(45),
    user_agent    TEXT,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_audit_logs_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_audit_logs_user_id FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX idx_audit_logs_1 ON audit_logs (auditable_type, auditable_id);
CREATE INDEX idx_audit_logs_2 ON audit_logs (company_id, created_at);

-- ---------- Generic approval engine ----------
CREATE TABLE approval_workflows (
    id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id    BIGINT UNSIGNED NOT NULL,
    request_type  VARCHAR(60) NOT NULL,          -- leave, overtime, job_requisition, salary_adjustment...
    name          VARCHAR(150) NOT NULL,
    is_active     BOOLEAN NOT NULL DEFAULT TRUE,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE (company_id, request_type),
    CONSTRAINT fk_approval_workflows_company_id FOREIGN KEY (company_id) REFERENCES companies(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE approval_workflow_steps (
    id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    workflow_id    BIGINT UNSIGNED NOT NULL,
    step_order     SMALLINT NOT NULL,
    approver_type  VARCHAR(40) NOT NULL CHECK (approver_type IN ('immediate_supervisor','department_head','role','user')),
    role_id        BIGINT UNSIGNED,
    user_id        BIGINT UNSIGNED,
    escalate_after_hours INTEGER,
    UNIQUE (workflow_id, step_order),
    CONSTRAINT fk_approval_workflow_steps_workflow_id FOREIGN KEY (workflow_id) REFERENCES approval_workflows(id) ON DELETE CASCADE,
    CONSTRAINT fk_approval_workflow_steps_role_id FOREIGN KEY (role_id) REFERENCES roles(id),
    CONSTRAINT fk_approval_workflow_steps_user_id FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE approval_requests (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id      BIGINT UNSIGNED NOT NULL,
    workflow_id     BIGINT UNSIGNED NOT NULL,
    approvable_type VARCHAR(150) NOT NULL,
    approvable_id   BIGINT UNSIGNED NOT NULL,
    requested_by    BIGINT UNSIGNED NOT NULL,
    current_step    SMALLINT NOT NULL DEFAULT 1,
    status          VARCHAR(40) NOT NULL DEFAULT 'pending'
                    CHECK (status IN ('pending','approved','rejected','returned','cancelled')),
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_approval_requests_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_approval_requests_workflow_id FOREIGN KEY (workflow_id) REFERENCES approval_workflows(id),
    CONSTRAINT fk_approval_requests_requested_by FOREIGN KEY (requested_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX idx_approval_requests_1 ON approval_requests (approvable_type, approvable_id);
CREATE INDEX idx_approval_requests_2 ON approval_requests (company_id, status);

CREATE TABLE approval_actions (
    id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    approval_request_id BIGINT UNSIGNED NOT NULL,
    step_order          SMALLINT NOT NULL,
    assigned_to         BIGINT UNSIGNED,
    acted_by            BIGINT UNSIGNED,
    action              VARCHAR(40) CHECK (action IN ('approved','rejected','returned','delegated','escalated')),
    remarks             TEXT,
    acted_at            DATETIME,
    created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_approval_actions_approval_request_id FOREIGN KEY (approval_request_id) REFERENCES approval_requests(id) ON DELETE CASCADE,
    CONSTRAINT fk_approval_actions_assigned_to FOREIGN KEY (assigned_to) REFERENCES users(id),
    CONSTRAINT fk_approval_actions_acted_by FOREIGN KEY (acted_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX idx_approval_actions_1 ON approval_actions (assigned_to);

-- ---------- Notifications (idempotent alerts) ----------
CREATE TABLE notifications (
    id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id    BIGINT UNSIGNED,
    user_id       BIGINT UNSIGNED NOT NULL,
    type          VARCHAR(80) NOT NULL,
    dedupe_key    VARCHAR(200),                 -- e.g. doc_expiry:123:30d prevents duplicates
    title         VARCHAR(200) NOT NULL,
    body          TEXT,
    link          VARCHAR(500),
    channels      JSON NOT NULL DEFAULT ('["in_app"]'),
    read_at       DATETIME,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (user_id, dedupe_key),
    CONSTRAINT fk_notifications_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_notifications_user_id FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Employee master file ----------
CREATE TABLE employees (
    id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id          BIGINT UNSIGNED NOT NULL,
    employee_no         VARCHAR(30) NOT NULL,
    first_name          VARCHAR(100) NOT NULL,
    middle_name         VARCHAR(100),
    last_name           VARCHAR(100) NOT NULL,
    suffix              VARCHAR(10),
    preferred_name      VARCHAR(100),
    birth_date          DATE,
    sex                 VARCHAR(40) CHECK (sex IN ('male','female')),
    civil_status        VARCHAR(40) CHECK (civil_status IN ('single','married','widowed','separated','annulled')),
    nationality         VARCHAR(60) DEFAULT 'Filipino',
    present_address     TEXT,
    permanent_address   TEXT,
    mobile_no           VARCHAR(30),
    email               VARCHAR(150),
    photo_path          VARCHAR(500),
    id_photo_path       VARCHAR(500),
    -- current assignment (denormalized snapshot; history in employee_movements)
    org_unit_id         BIGINT UNSIGNED,      -- department/section
    branch_id           BIGINT UNSIGNED,
    position_id         BIGINT UNSIGNED,
    cost_center_id      BIGINT UNSIGNED,
    work_location_id    BIGINT UNSIGNED,
    supervisor_id       BIGINT UNSIGNED,
    employment_type     VARCHAR(40) NOT NULL CHECK (employment_type IN
                        ('probationary','regular','part_time','project_based','seasonal',
                         'independent_contractor','casual','other')),
    employment_status   VARCHAR(40) NOT NULL DEFAULT 'active'
                        CHECK (employment_status IN ('active','inactive','on_leave','separated')),
    date_hired          DATE NOT NULL,
    probation_end_date  DATE,
    regularization_date DATE,
    separation_date     DATE,
    is_senior_staff     BOOLEAN NOT NULL DEFAULT FALSE,     -- "senior tagging" for cash advance rules
    created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at          DATETIME,
    UNIQUE (company_id, employee_no),
    CONSTRAINT fk_employees_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_employees_org_unit_id FOREIGN KEY (org_unit_id) REFERENCES org_units(id),
    CONSTRAINT fk_employees_branch_id FOREIGN KEY (branch_id) REFERENCES org_units(id),
    CONSTRAINT fk_employees_position_id FOREIGN KEY (position_id) REFERENCES positions(id),
    CONSTRAINT fk_employees_cost_center_id FOREIGN KEY (cost_center_id) REFERENCES cost_centers(id),
    CONSTRAINT fk_employees_work_location_id FOREIGN KEY (work_location_id) REFERENCES work_locations(id),
    CONSTRAINT fk_employees_supervisor_id FOREIGN KEY (supervisor_id) REFERENCES employees(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX idx_employees_1 ON employees (company_id, employment_status);
CREATE INDEX idx_employees_2 ON employees (supervisor_id);
CREATE INDEX idx_employees_3 ON employees (last_name, first_name);

ALTER TABLE org_units ADD CONSTRAINT fk_org_units_head FOREIGN KEY (head_employee_id) REFERENCES employees(id);
ALTER TABLE users     ADD CONSTRAINT fk_users_employee FOREIGN KEY (employee_id) REFERENCES employees(id);

-- Encrypt these columns at application level (Laravel encrypted casts)
CREATE TABLE employee_government_ids (
    id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_id   BIGINT UNSIGNED NOT NULL,
    id_type       VARCHAR(40) NOT NULL CHECK (id_type IN ('tin','sss','philhealth','pagibig','passport','drivers_license','umid','prc','other')),
    id_number     TEXT NOT NULL,
    issued_date   DATE,
    expiry_date   DATE,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE (employee_id, id_type),
    CONSTRAINT fk_employee_government_ids_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE employee_bank_accounts (
    id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_id    BIGINT UNSIGNED NOT NULL,
    bank_name      VARCHAR(100) NOT NULL,
    account_name   VARCHAR(200) NOT NULL,
    account_number TEXT NOT NULL,                 -- encrypted
    status         VARCHAR(40) NOT NULL DEFAULT 'active' CHECK (status IN ('active','pending','closed')),
    is_payroll     BOOLEAN NOT NULL DEFAULT TRUE,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_employee_bank_accounts_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE employee_family_members (
    id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_id   BIGINT UNSIGNED NOT NULL,
    relationship  VARCHAR(40) NOT NULL CHECK (relationship IN ('spouse','child','parent','sibling','other')),
    full_name     VARCHAR(200) NOT NULL,
    birth_date    DATE,
    contact_number VARCHAR(30),
    is_dependent  BOOLEAN NOT NULL DEFAULT FALSE,
    is_emergency_contact BOOLEAN NOT NULL DEFAULT FALSE,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_employee_family_members_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Document repository ----------
CREATE TABLE document_categories (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name        VARCHAR(100) NOT NULL UNIQUE,     -- Personal, Government IDs, Contracts, Medical...
    access_level VARCHAR(40) NOT NULL DEFAULT 'hr' CHECK (access_level IN ('employee','hr','management','restricted')),
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE employee_documents (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id      BIGINT UNSIGNED NOT NULL,
    employee_id     BIGINT UNSIGNED NOT NULL,
    category_id     BIGINT UNSIGNED NOT NULL,
    requirement_id  BIGINT UNSIGNED,                      -- FK to requirements (Phase 3)
    title           VARCHAR(200) NOT NULL,
    file_path       VARCHAR(500) NOT NULL,
    mime_type       VARCHAR(100),
    file_size       BIGINT UNSIGNED,
    version         SMALLINT NOT NULL DEFAULT 1,
    replaces_document_id BIGINT UNSIGNED,  -- version history chain
    issued_date     DATE,
    expiry_date     DATE,
    status          VARCHAR(40) NOT NULL DEFAULT 'submitted'
                    CHECK (status IN ('submitted','pending','for_verification','verified','rejected','expired')),
    verified_by     BIGINT UNSIGNED,
    verified_at     DATETIME,
    remarks         TEXT,
    uploaded_by     BIGINT UNSIGNED,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at      DATETIME,
    CONSTRAINT fk_employee_documents_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_employee_documents_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id),
    CONSTRAINT fk_employee_documents_category_id FOREIGN KEY (category_id) REFERENCES document_categories(id),
    CONSTRAINT fk_employee_documents_replaces_document_id FOREIGN KEY (replaces_document_id) REFERENCES employee_documents(id),
    CONSTRAINT fk_employee_documents_verified_by FOREIGN KEY (verified_by) REFERENCES users(id),
    CONSTRAINT fk_employee_documents_uploaded_by FOREIGN KEY (uploaded_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX idx_employee_documents_1 ON employee_documents (employee_id);
CREATE INDEX idx_employee_documents_2 ON employee_documents (company_id, expiry_date);

-- =====================================================================
-- PHASE 1 — FACIAL RECOGNITION & ATTENDANCE
-- =====================================================================

CREATE TABLE biometric_consents (
    id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_id   BIGINT UNSIGNED NOT NULL,
    consent_version VARCHAR(20) NOT NULL,
    consented     BOOLEAN NOT NULL,
    signed_file_path VARCHAR(500),
    consented_at  DATETIME NOT NULL,
    revoked_at    DATETIME,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_biometric_consents_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE face_templates (
    id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id    BIGINT UNSIGNED NOT NULL,
    employee_id   BIGINT UNSIGNED NOT NULL,
    embedding     VARBINARY(2048) NOT NULL,     -- 512 x float32 ArcFace, AES-encrypted by app
    model_name    VARCHAR(50) NOT NULL DEFAULT 'arcface_buffalo_l',
    quality_score NUMERIC(5,4),
    sample_count  SMALLINT NOT NULL DEFAULT 1,
    is_active     BOOLEAN NOT NULL DEFAULT TRUE,
    enrolled_by   BIGINT UNSIGNED,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_face_templates_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_face_templates_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id),
    CONSTRAINT fk_face_templates_enrolled_by FOREIGN KEY (enrolled_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX idx_face_templates_1 ON face_templates (employee_id);

CREATE TABLE devices (
    id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id    BIGINT UNSIGNED NOT NULL,
    device_uid    VARCHAR(100) NOT NULL UNIQUE,
    name          VARCHAR(100) NOT NULL,
    device_type   VARCHAR(40) NOT NULL CHECK (device_type IN ('kiosk','mobile','biometric_terminal')),
    work_location_id BIGINT UNSIGNED,
    employee_id   BIGINT UNSIGNED,     -- personal phone binding
    is_active     BOOLEAN NOT NULL DEFAULT TRUE,
    last_seen_at  DATETIME,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_devices_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_devices_work_location_id FOREIGN KEY (work_location_id) REFERENCES work_locations(id),
    CONSTRAINT fk_devices_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Raw punches: every attempt is stored, including failures
CREATE TABLE attendance_punches (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id      BIGINT UNSIGNED NOT NULL,
    employee_id     BIGINT UNSIGNED,      -- null when unidentified
    client_uuid     CHAR(36) NOT NULL UNIQUE,                 -- idempotency
    punch_type      VARCHAR(40) NOT NULL CHECK (punch_type IN ('in','out','break_out','break_in')),
    punched_at      DATETIME NOT NULL,                 -- server-trusted time
    device_time     DATETIME,
    is_offline_sync BOOLEAN NOT NULL DEFAULT FALSE,
    device_id       BIGINT UNSIGNED,
    work_location_id BIGINT UNSIGNED,
    latitude        NUMERIC(10,7),
    longitude       NUMERIC(10,7),
    gps_accuracy_m  NUMERIC(8,2),
    distance_from_site_m NUMERIC(10,2),
    within_geofence BOOLEAN,
    face_match_score NUMERIC(5,4),
    liveness_score  NUMERIC(5,4),
    verification_result VARCHAR(40) NOT NULL CHECK (verification_result IN
                    ('verified','no_match','spoof_detected','no_face','low_quality','manual')),
    snapshot_path   VARCHAR(500),                         -- short retention
    status          VARCHAR(40) NOT NULL DEFAULT 'valid' CHECK (status IN ('valid','flagged','rejected','void')),
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_attendance_punches_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_attendance_punches_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id),
    CONSTRAINT fk_attendance_punches_device_id FOREIGN KEY (device_id) REFERENCES devices(id),
    CONSTRAINT fk_attendance_punches_work_location_id FOREIGN KEY (work_location_id) REFERENCES work_locations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX idx_attendance_punches_1 ON attendance_punches (employee_id, punched_at);
CREATE INDEX idx_attendance_punches_2 ON attendance_punches (company_id, status);

CREATE TABLE geofence_exceptions (
    id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id    BIGINT UNSIGNED NOT NULL,
    punch_id      BIGINT UNSIGNED NOT NULL,
    employee_id   BIGINT UNSIGNED NOT NULL,
    exception_type VARCHAR(40) NOT NULL CHECK (exception_type IN
                  ('outside_location','unauthorized_location','gps_disabled','location_mismatch')),
    employee_explanation TEXT,
    status        VARCHAR(40) NOT NULL DEFAULT 'awaiting_explanation'
                  CHECK (status IN ('awaiting_explanation','for_supervisor','for_hr','approved','rejected')),
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_geofence_exceptions_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_geofence_exceptions_punch_id FOREIGN KEY (punch_id) REFERENCES attendance_punches(id),
    CONSTRAINT fk_geofence_exceptions_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Shifts & schedules ----------
CREATE TABLE shifts (
    id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id        BIGINT UNSIGNED NOT NULL,
    code              VARCHAR(20) NOT NULL,
    name              VARCHAR(100) NOT NULL,
    start_time        TIME NOT NULL,
    end_time          TIME NOT NULL,                   -- end < start means overnight
    break_minutes     SMALLINT NOT NULL DEFAULT 60,
    grace_period_min  SMALLINT NOT NULL DEFAULT 0,
    required_hours    NUMERIC(4,2) NOT NULL DEFAULT 8,
    ot_min_minutes    SMALLINT NOT NULL DEFAULT 30,    -- OT counted only beyond this
    is_flexible       BOOLEAN NOT NULL DEFAULT FALSE,
    created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE (company_id, code),
    CONSTRAINT fk_shifts_company_id FOREIGN KEY (company_id) REFERENCES companies(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE schedule_templates (
    id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id   BIGINT UNSIGNED NOT NULL,
    name         VARCHAR(100) NOT NULL,
    pattern      JSON NOT NULL,   -- {"mon":shift_id,...,"sun":null(rest)}
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_schedule_templates_company_id FOREIGN KEY (company_id) REFERENCES companies(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE employee_schedules (
    id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id       BIGINT UNSIGNED NOT NULL,
    employee_id      BIGINT UNSIGNED NOT NULL,
    work_date        DATE NOT NULL,
    shift_id         BIGINT UNSIGNED,     -- null = rest day
    is_rest_day      BOOLEAN NOT NULL DEFAULT FALSE,
    work_location_id BIGINT UNSIGNED,
    created_by       BIGINT UNSIGNED,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE (employee_id, work_date),
    CONSTRAINT fk_employee_schedules_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_employee_schedules_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id),
    CONSTRAINT fk_employee_schedules_shift_id FOREIGN KEY (shift_id) REFERENCES shifts(id),
    CONSTRAINT fk_employee_schedules_work_location_id FOREIGN KEY (work_location_id) REFERENCES work_locations(id),
    CONSTRAINT fk_employee_schedules_created_by FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE schedule_change_requests (
    id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id       BIGINT UNSIGNED NOT NULL,
    employee_id      BIGINT UNSIGNED NOT NULL,
    request_type     VARCHAR(40) NOT NULL CHECK (request_type IN ('change','swap')),
    work_date        DATE NOT NULL,
    requested_shift_id BIGINT UNSIGNED,
    swap_with_employee_id BIGINT UNSIGNED,
    reason           TEXT,
    status           VARCHAR(40) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','approved','rejected','cancelled')),
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_schedule_change_requests_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_schedule_change_requests_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id),
    CONSTRAINT fk_schedule_change_requests_requested_shift_id FOREIGN KEY (requested_shift_id) REFERENCES shifts(id),
    CONSTRAINT fk_schedule_change_requests_swap_with_employee_id FOREIGN KEY (swap_with_employee_id) REFERENCES employees(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Holidays ----------
CREATE TABLE holidays (
    id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id    BIGINT UNSIGNED,       -- null = national
    org_unit_id   BIGINT UNSIGNED,       -- local/property-specific
    holiday_date  DATE NOT NULL,
    name          VARCHAR(150) NOT NULL,
    holiday_type  VARCHAR(40) NOT NULL CHECK (holiday_type IN
                  ('regular','special_non_working','special_working','company','local')),
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_holidays_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_holidays_org_unit_id FOREIGN KEY (org_unit_id) REFERENCES org_units(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX idx_holidays_1 ON holidays (holiday_date);

-- ---------- Computed daily time records ----------
CREATE TABLE daily_time_records (
    id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id       BIGINT UNSIGNED NOT NULL,
    employee_id      BIGINT UNSIGNED NOT NULL,
    work_date        DATE NOT NULL,
    schedule_id      BIGINT UNSIGNED,
    scheduled_in     DATETIME,
    scheduled_out    DATETIME,
    actual_in        DATETIME,
    actual_out       DATETIME,
    day_type         VARCHAR(40) NOT NULL DEFAULT 'regular' CHECK (day_type IN
                     ('regular','rest_day','regular_holiday','special_holiday',
                      'regular_holiday_rest_day','special_holiday_rest_day','double_holiday')),
    worked_minutes   INTEGER NOT NULL DEFAULT 0,
    late_minutes     INTEGER NOT NULL DEFAULT 0,
    undertime_minutes INTEGER NOT NULL DEFAULT 0,
    overtime_minutes INTEGER NOT NULL DEFAULT 0,   -- approved OT only
    night_diff_minutes INTEGER NOT NULL DEFAULT 0,
    is_absent        BOOLEAN NOT NULL DEFAULT FALSE,
    leave_application_id BIGINT UNSIGNED,                   -- FK after leave tables
    has_missing_log  BOOLEAN NOT NULL DEFAULT FALSE,
    status           VARCHAR(40) NOT NULL DEFAULT 'open' CHECK (status IN ('open','for_review','approved','locked')),
    payroll_period_id BIGINT UNSIGNED,                      -- set when locked
    computed_at      DATETIME,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE (employee_id, work_date),
    CONSTRAINT fk_daily_time_records_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_daily_time_records_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id),
    CONSTRAINT fk_daily_time_records_schedule_id FOREIGN KEY (schedule_id) REFERENCES employee_schedules(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX idx_daily_time_records_1 ON daily_time_records (company_id, work_date);

-- Manual corrections: original vs revised, full audit
CREATE TABLE time_corrections (
    id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id       BIGINT UNSIGNED NOT NULL,
    employee_id      BIGINT UNSIGNED NOT NULL,
    dtr_id           BIGINT UNSIGNED,
    work_date        DATE NOT NULL,
    correction_type  VARCHAR(40) NOT NULL CHECK (correction_type IN ('missing_in','missing_out','wrong_time','manual_log')),
    original_time    DATETIME,
    revised_time     DATETIME NOT NULL,
    reason           TEXT NOT NULL,
    requested_by     BIGINT UNSIGNED NOT NULL,
    approved_by      BIGINT UNSIGNED,
    approved_at      DATETIME,
    status           VARCHAR(40) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','approved','rejected')),
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_time_corrections_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_time_corrections_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id),
    CONSTRAINT fk_time_corrections_dtr_id FOREIGN KEY (dtr_id) REFERENCES daily_time_records(id),
    CONSTRAINT fk_time_corrections_requested_by FOREIGN KEY (requested_by) REFERENCES users(id),
    CONSTRAINT fk_time_corrections_approved_by FOREIGN KEY (approved_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tardiness memo (e.g. 100 minutes late in a month)
CREATE TABLE attendance_memos (
    id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id     BIGINT UNSIGNED NOT NULL,
    employee_id    BIGINT UNSIGNED NOT NULL,
    memo_type      VARCHAR(40) NOT NULL CHECK (memo_type IN ('tardiness','absences','undertime','missing_logs')),
    period_month   DATE NOT NULL,                  -- first day of month
    total_minutes  INTEGER,
    threshold_minutes INTEGER,
    document_path  VARCHAR(500),
    acknowledged_at DATETIME,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (employee_id, memo_type, period_month),
    CONSTRAINT fk_attendance_memos_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_attendance_memos_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Overtime ----------
CREATE TABLE overtime_requests (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id      BIGINT UNSIGNED NOT NULL,
    employee_id     BIGINT UNSIGNED NOT NULL,
    work_date       DATE NOT NULL,
    start_at        DATETIME NOT NULL,
    end_at          DATETIME NOT NULL,
    requested_minutes INTEGER NOT NULL,
    approved_minutes  INTEGER,
    reason          TEXT NOT NULL,
    work_performed  TEXT,
    attachment_path VARCHAR(500),
    is_pre_approved BOOLEAN NOT NULL DEFAULT TRUE,  -- false = filed after the fact
    status          VARCHAR(40) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','approved','rejected','cancelled')),
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CHECK (end_at > start_at),
    CONSTRAINT fk_overtime_requests_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_overtime_requests_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX idx_overtime_requests_1 ON overtime_requests (employee_id, work_date);

-- ---------- Leave ----------
CREATE TABLE leave_types (
    id                 BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id         BIGINT UNSIGNED NOT NULL,
    code               VARCHAR(20) NOT NULL,       -- VL, SL, EL, SIL, ML, PL, SPL, SOLO...
    name               VARCHAR(100) NOT NULL,
    is_paid            BOOLEAN NOT NULL DEFAULT TRUE,
    is_statutory       BOOLEAN NOT NULL DEFAULT FALSE,
    annual_credits     NUMERIC(6,2),
    accrual_method     VARCHAR(40) NOT NULL DEFAULT 'annual' CHECK (accrual_method IN ('annual','monthly','none')),
    requires_attachment_after_days NUMERIC(4,1),
    max_days_per_filing NUMERIC(5,1),
    min_service_months SMALLINT DEFAULT 0,
    is_convertible     BOOLEAN NOT NULL DEFAULT FALSE,
    carry_over_max     NUMERIC(6,2),
    gender_restriction VARCHAR(40) CHECK (gender_restriction IN ('male','female')),
    created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE (company_id, code),
    CONSTRAINT fk_leave_types_company_id FOREIGN KEY (company_id) REFERENCES companies(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE leave_applications (
    id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id     BIGINT UNSIGNED NOT NULL,
    employee_id    BIGINT UNSIGNED NOT NULL,
    leave_type_id  BIGINT UNSIGNED NOT NULL,
    date_from      DATE NOT NULL,
    date_to        DATE NOT NULL,
    is_half_day    BOOLEAN NOT NULL DEFAULT FALSE,
    days_requested NUMERIC(5,1) NOT NULL,          -- excludes rest days & holidays
    reason         TEXT,
    attachment_path VARCHAR(500),
    status         VARCHAR(40) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','approved','rejected','cancelled')),
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CHECK (date_to >= date_from),
    CONSTRAINT fk_leave_applications_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_leave_applications_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id),
    CONSTRAINT fk_leave_applications_leave_type_id FOREIGN KEY (leave_type_id) REFERENCES leave_types(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX idx_leave_applications_1 ON leave_applications (employee_id, date_from, date_to);

ALTER TABLE daily_time_records ADD CONSTRAINT fk_dtr_leave
    FOREIGN KEY (leave_application_id) REFERENCES leave_applications(id);

-- Append-only ledger; balance = SUM(days)
CREATE TABLE leave_ledger (
    id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id     BIGINT UNSIGNED NOT NULL,
    employee_id    BIGINT UNSIGNED NOT NULL,
    leave_type_id  BIGINT UNSIGNED NOT NULL,
    leave_year     SMALLINT NOT NULL,
    entry_type     VARCHAR(40) NOT NULL CHECK (entry_type IN ('beginning','earned','used','adjustment','expired','converted','reversal')),
    days           NUMERIC(6,2) NOT NULL,          -- + earned, - used
    leave_application_id BIGINT UNSIGNED,
    remarks        TEXT,
    created_by     BIGINT UNSIGNED,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_leave_ledger_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_leave_ledger_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id),
    CONSTRAINT fk_leave_ledger_leave_type_id FOREIGN KEY (leave_type_id) REFERENCES leave_types(id),
    CONSTRAINT fk_leave_ledger_leave_application_id FOREIGN KEY (leave_application_id) REFERENCES leave_applications(id),
    CONSTRAINT fk_leave_ledger_created_by FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX idx_leave_ledger_1 ON leave_ledger (employee_id, leave_type_id, leave_year);

CREATE TABLE leave_blackout_periods (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id  BIGINT UNSIGNED NOT NULL,
    org_unit_id BIGINT UNSIGNED,
    date_from   DATE NOT NULL,
    date_to     DATE NOT NULL,
    reason      VARCHAR(200),
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_leave_blackout_periods_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_leave_blackout_periods_org_unit_id FOREIGN KEY (org_unit_id) REFERENCES org_units(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- PHASE 2 — PAYROLL & COMPENSATION
-- =====================================================================

-- Configurable multipliers (OT, rest day, holiday, ND...) with effectivity
CREATE TABLE pay_rules (
    id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id     BIGINT UNSIGNED NOT NULL,
    rule_code      VARCHAR(50) NOT NULL,   -- e.g. OT_REGULAR, RD, RH, SH, RH_RD, ND, OT_RH
    description    VARCHAR(200),
    multiplier     NUMERIC(9,4) NOT NULL,
    effective_from DATE NOT NULL,
    effective_to   DATE,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (company_id, rule_code, effective_from),
    CONSTRAINT fk_pay_rules_company_id FOREIGN KEY (company_id) REFERENCES companies(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE contribution_tables (
    id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    agency         VARCHAR(40) NOT NULL CHECK (agency IN ('sss','philhealth','pagibig')),
    effective_from DATE NOT NULL,
    range_from     NUMERIC(14,2) NOT NULL,
    range_to       NUMERIC(14,2),
    msc            NUMERIC(14,2),                  -- monthly salary credit (SSS)
    rate_employee  NUMERIC(9,6),
    rate_employer  NUMERIC(9,6),
    fixed_employee NUMERIC(14,2),
    fixed_employer NUMERIC(14,2),
    ec_employer    NUMERIC(14,2),
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX idx_contribution_tables_1 ON contribution_tables (agency, effective_from);

CREATE TABLE tax_tables (
    id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    period_type    VARCHAR(40) NOT NULL CHECK (period_type IN ('daily','weekly','semi_monthly','monthly','annual')),
    effective_from DATE NOT NULL,
    range_from     NUMERIC(14,2) NOT NULL,
    range_to       NUMERIC(14,2),
    base_tax       NUMERIC(14,2) NOT NULL,
    excess_rate    NUMERIC(9,6) NOT NULL,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Effective-dated compensation (salary history lives here)
CREATE TABLE employee_compensations (
    id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id     BIGINT UNSIGNED NOT NULL,
    employee_id    BIGINT UNSIGNED NOT NULL,
    effective_date DATE NOT NULL,
    pay_basis      VARCHAR(40) NOT NULL CHECK (pay_basis IN ('monthly','daily','hourly')),
    basic_salary   NUMERIC(14,2) NOT NULL,
    daily_rate     NUMERIC(14,4) NOT NULL,
    hourly_rate    NUMERIC(14,4) NOT NULL,
    work_days_per_year SMALLINT NOT NULL DEFAULT 261,
    salary_grade_id BIGINT UNSIGNED,
    pay_frequency  VARCHAR(40) NOT NULL DEFAULT 'semi_monthly' CHECK (pay_frequency IN ('weekly','semi_monthly','monthly')),
    salary_adjustment_id BIGINT UNSIGNED,                   -- source request
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (employee_id, effective_date),
    CONSTRAINT fk_employee_compensations_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_employee_compensations_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id),
    CONSTRAINT fk_employee_compensations_salary_grade_id FOREIGN KEY (salary_grade_id) REFERENCES salary_grades(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE salary_adjustments (
    id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id       BIGINT UNSIGNED NOT NULL,
    employee_id      BIGINT UNSIGNED NOT NULL,
    current_salary   NUMERIC(14,2) NOT NULL,
    proposed_salary  NUMERIC(14,2) NOT NULL,
    difference       NUMERIC(14,2) GENERATED ALWAYS AS (proposed_salary - current_salary) STORED,
    percent_increase NUMERIC(7,3),
    effective_date   DATE NOT NULL,
    reason           VARCHAR(40) NOT NULL CHECK (reason IN ('promotion','regularization','merit','cola',
                     'position_change','market_adjustment','management_decision')),
    remarks          TEXT,
    supporting_doc_path VARCHAR(500),
    requested_by     BIGINT UNSIGNED NOT NULL,
    status           VARCHAR(40) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','approved','rejected','applied')),
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_salary_adjustments_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_salary_adjustments_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id),
    CONSTRAINT fk_salary_adjustments_requested_by FOREIGN KEY (requested_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
ALTER TABLE employee_compensations ADD CONSTRAINT fk_comp_adj
    FOREIGN KEY (salary_adjustment_id) REFERENCES salary_adjustments(id);

CREATE TABLE allowance_types (
    id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id   BIGINT UNSIGNED NOT NULL,
    code         VARCHAR(30) NOT NULL,           -- TRANSPO, MEAL, COMM, POSITION...
    name         VARCHAR(100) NOT NULL,
    is_taxable   BOOLEAN NOT NULL DEFAULT FALSE,
    is_de_minimis BOOLEAN NOT NULL DEFAULT FALSE,
    basis        VARCHAR(40) NOT NULL DEFAULT 'per_period' CHECK (basis IN ('per_period','per_day_present','monthly')),
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (company_id, code),
    CONSTRAINT fk_allowance_types_company_id FOREIGN KEY (company_id) REFERENCES companies(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE employee_allowances (
    id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_id       BIGINT UNSIGNED NOT NULL,
    allowance_type_id BIGINT UNSIGNED NOT NULL,
    amount            NUMERIC(14,2) NOT NULL,
    effective_from    DATE NOT NULL,
    effective_to      DATE,
    created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_employee_allowances_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id),
    CONSTRAINT fk_employee_allowances_allowance_type_id FOREIGN KEY (allowance_type_id) REFERENCES allowance_types(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Loans, salary advances, cash advances
CREATE TABLE loans (
    id                 BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id         BIGINT UNSIGNED NOT NULL,
    employee_id        BIGINT UNSIGNED NOT NULL,
    loan_type          VARCHAR(40) NOT NULL CHECK (loan_type IN ('salary_advance','cash_advance','company_loan','sss_loan','pagibig_loan','other')),
    reference_no       VARCHAR(50),
    principal          NUMERIC(14,2) NOT NULL,
    total_payable      NUMERIC(14,2) NOT NULL,
    date_granted       DATE NOT NULL,
    installments       SMALLINT NOT NULL,
    amount_per_deduction NUMERIC(14,2) NOT NULL,
    start_date         DATE NOT NULL,
    end_date           DATE,
    balance            NUMERIC(14,2) NOT NULL,
    purpose            TEXT,
    liquidation_due_date DATE,                      -- cash advance monitoring
    status             VARCHAR(40) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','active','paid','cancelled','written_off')),
    created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_loans_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_loans_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX idx_loans_1 ON loans (employee_id, status);

CREATE TABLE loan_payments (
    id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    loan_id           BIGINT UNSIGNED NOT NULL,
    payroll_run_id    BIGINT UNSIGNED,                       -- FK after payroll tables
    amount            NUMERIC(14,2) NOT NULL,
    payment_date      DATE NOT NULL,
    source            VARCHAR(40) NOT NULL DEFAULT 'payroll' CHECK (source IN ('payroll','cash','final_pay','adjustment')),
    created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_loan_payments_loan_id FOREIGN KEY (loan_id) REFERENCES loans(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Payroll
CREATE TABLE payroll_periods (
    id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id   BIGINT UNSIGNED NOT NULL,
    frequency    VARCHAR(40) NOT NULL CHECK (frequency IN ('weekly','semi_monthly','monthly')),
    period_start DATE NOT NULL,
    period_end   DATE NOT NULL,
    cutoff_start DATE NOT NULL,
    cutoff_end   DATE NOT NULL,
    pay_date     DATE NOT NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (company_id, frequency, period_start),
    CONSTRAINT fk_payroll_periods_company_id FOREIGN KEY (company_id) REFERENCES companies(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
ALTER TABLE daily_time_records ADD CONSTRAINT fk_dtr_period
    FOREIGN KEY (payroll_period_id) REFERENCES payroll_periods(id);

CREATE TABLE payroll_runs (
    id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id        BIGINT UNSIGNED NOT NULL,
    payroll_period_id BIGINT UNSIGNED NOT NULL,
    run_type          VARCHAR(40) NOT NULL DEFAULT 'regular' CHECK (run_type IN ('regular','special','13th_month','final_pay','adjustment')),
    status            VARCHAR(40) NOT NULL DEFAULT 'draft' CHECK (status IN
                      ('draft','attendance_locked','computed','for_review','approved','finalized','cancelled')),
    total_gross       NUMERIC(16,2),
    total_deductions  NUMERIC(16,2),
    total_net         NUMERIC(16,2),
    computed_at       DATETIME,
    finalized_at      DATETIME,
    finalized_by      BIGINT UNSIGNED,
    created_by        BIGINT UNSIGNED,
    created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_payroll_runs_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_payroll_runs_payroll_period_id FOREIGN KEY (payroll_period_id) REFERENCES payroll_periods(id),
    CONSTRAINT fk_payroll_runs_finalized_by FOREIGN KEY (finalized_by) REFERENCES users(id),
    CONSTRAINT fk_payroll_runs_created_by FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
ALTER TABLE loan_payments ADD CONSTRAINT fk_loanpay_run
    FOREIGN KEY (payroll_run_id) REFERENCES payroll_runs(id);

-- One row per employee per run (payslip header)
CREATE TABLE payroll_employees (
    id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    payroll_run_id   BIGINT UNSIGNED NOT NULL,
    employee_id      BIGINT UNSIGNED NOT NULL,
    compensation_id  BIGINT UNSIGNED NOT NULL,
    snapshot         JSON NOT NULL,     -- name, position, dept, bank at time of run
    basic_pay        NUMERIC(14,2) NOT NULL DEFAULT 0,
    gross_pay        NUMERIC(14,2) NOT NULL DEFAULT 0,
    taxable_income   NUMERIC(14,2) NOT NULL DEFAULT 0,
    total_deductions NUMERIC(14,2) NOT NULL DEFAULT 0,
    net_pay          NUMERIC(14,2) NOT NULL DEFAULT 0,
    payslip_path     VARCHAR(500),
    acknowledged_at  DATETIME,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (payroll_run_id, employee_id),
    CONSTRAINT fk_payroll_employees_payroll_run_id FOREIGN KEY (payroll_run_id) REFERENCES payroll_runs(id) ON DELETE CASCADE,
    CONSTRAINT fk_payroll_employees_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id),
    CONSTRAINT fk_payroll_employees_compensation_id FOREIGN KEY (compensation_id) REFERENCES employee_compensations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every earning/deduction line with its source
CREATE TABLE payroll_items (
    id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    payroll_employee_id BIGINT UNSIGNED NOT NULL,
    item_type           VARCHAR(40) NOT NULL CHECK (item_type IN ('earning','deduction','contribution_ee','contribution_er','tax','info')),
    code                VARCHAR(40) NOT NULL,     -- BASIC, OT_REG, ND, RH_PAY, ABSENT, LATE, SSS_EE, WTAX, LOAN...
    description         VARCHAR(200),
    quantity            NUMERIC(10,2),            -- hours/days/minutes
    rate                NUMERIC(14,4),
    multiplier          NUMERIC(9,4),
    amount              NUMERIC(14,2) NOT NULL,
    is_taxable          BOOLEAN NOT NULL DEFAULT TRUE,
    source_type         VARCHAR(100),             -- e.g. overtime_requests, loans
    source_id           BIGINT UNSIGNED,
    created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_payroll_items_payroll_employee_id FOREIGN KEY (payroll_employee_id) REFERENCES payroll_employees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX idx_payroll_items_1 ON payroll_items (payroll_employee_id);

CREATE TABLE payroll_adjustments (
    id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id       BIGINT UNSIGNED NOT NULL,
    employee_id      BIGINT UNSIGNED NOT NULL,
    payroll_period_id BIGINT UNSIGNED,
    adjustment_type  VARCHAR(40) NOT NULL CHECK (adjustment_type IN ('earning','deduction')),
    code             VARCHAR(40) NOT NULL,
    amount           NUMERIC(14,2) NOT NULL,
    is_taxable       BOOLEAN NOT NULL DEFAULT TRUE,
    reason           TEXT NOT NULL,
    status           VARCHAR(40) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','approved','rejected','applied')),
    created_by       BIGINT UNSIGNED,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_payroll_adjustments_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_payroll_adjustments_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id),
    CONSTRAINT fk_payroll_adjustments_payroll_period_id FOREIGN KEY (payroll_period_id) REFERENCES payroll_periods(id),
    CONSTRAINT fk_payroll_adjustments_created_by FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payroll_exceptions (
    id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    payroll_run_id   BIGINT UNSIGNED NOT NULL,
    employee_id      BIGINT UNSIGNED,
    exception_code   VARCHAR(40) NOT NULL CHECK (exception_code IN ('missing_time_log','negative_leave','excessive_ot',
                     'unapproved_ot','unapproved_leave','salary_change_pending','missing_bank',
                     'missing_gov_no','duplicate_employee','unusual_variance','manual_adjustment','negative_net')),
    details          JSON,
    severity         VARCHAR(40) NOT NULL DEFAULT 'warning' CHECK (severity IN ('info','warning','blocking')),
    resolved_by      BIGINT UNSIGNED,
    resolved_at      DATETIME,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_payroll_exceptions_payroll_run_id FOREIGN KEY (payroll_run_id) REFERENCES payroll_runs(id) ON DELETE CASCADE,
    CONSTRAINT fk_payroll_exceptions_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id),
    CONSTRAINT fk_payroll_exceptions_resolved_by FOREIGN KEY (resolved_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE bank_transmittals (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    payroll_run_id  BIGINT UNSIGNED NOT NULL,
    bank_name       VARCHAR(100) NOT NULL,
    file_path       VARCHAR(500) NOT NULL,
    total_amount    NUMERIC(16,2) NOT NULL,
    record_count    INTEGER NOT NULL,
    generated_by    BIGINT UNSIGNED,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_bank_transmittals_payroll_run_id FOREIGN KEY (payroll_run_id) REFERENCES payroll_runs(id),
    CONSTRAINT fk_bank_transmittals_generated_by FOREIGN KEY (generated_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- PHASE 3 — EMPLOYEE LIFECYCLE & COMPLIANCE
-- =====================================================================

CREATE TABLE employee_movements (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id      BIGINT UNSIGNED NOT NULL,
    employee_id     BIGINT UNSIGNED NOT NULL,
    movement_type   VARCHAR(40) NOT NULL CHECK (movement_type IN ('hired','regularized','promotion','demotion',
                    'transfer','salary_adjustment','status_change','contract_renewal','separated')),
    effective_date  DATE NOT NULL,
    from_values     JSON,        -- position, dept, branch, type, salary, supervisor
    to_values       JSON,
    reason          TEXT,
    supporting_doc_path VARCHAR(500),
    approved_by     BIGINT UNSIGNED,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_employee_movements_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_employee_movements_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id),
    CONSTRAINT fk_employee_movements_approved_by FOREIGN KEY (approved_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX idx_employee_movements_1 ON employee_movements (employee_id, effective_date);

CREATE TABLE employment_contracts (
    id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id       BIGINT UNSIGNED NOT NULL,
    employee_id      BIGINT UNSIGNED NOT NULL,
    contract_no      VARCHAR(40) NOT NULL,
    position_id      BIGINT UNSIGNED,
    employment_type  VARCHAR(30) NOT NULL,
    start_date       DATE NOT NULL,
    end_date         DATE,
    salary           NUMERIC(14,2),
    benefits         TEXT,
    working_hours    VARCHAR(100),
    duties           TEXT,
    probation_months SMALLINT,
    terms            TEXT,
    file_path        VARCHAR(500),
    renewed_from_id  BIGINT UNSIGNED,
    status           VARCHAR(40) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','for_approval','approved',
                     'for_signature','signed','active','expiring','expired','renewed','terminated')),
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE (company_id, contract_no),
    CONSTRAINT fk_employment_contracts_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_employment_contracts_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id),
    CONSTRAINT fk_employment_contracts_position_id FOREIGN KEY (position_id) REFERENCES positions(id),
    CONSTRAINT fk_employment_contracts_renewed_from_id FOREIGN KEY (renewed_from_id) REFERENCES employment_contracts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX idx_employment_contracts_1 ON employment_contracts (end_date);

CREATE TABLE requirements (
    id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id   BIGINT UNSIGNED NOT NULL,
    name         VARCHAR(150) NOT NULL,   -- NBI clearance, medical exam, food handler card...
    category     VARCHAR(60) NOT NULL,
    has_expiry   BOOLEAN NOT NULL DEFAULT FALSE,
    validity_months SMALLINT,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_requirements_company_id FOREIGN KEY (company_id) REFERENCES companies(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
ALTER TABLE employee_documents ADD CONSTRAINT fk_doc_requirement
    FOREIGN KEY (requirement_id) REFERENCES requirements(id);

-- Which requirements apply to which position/employment type
CREATE TABLE position_requirements (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    requirement_id  BIGINT UNSIGNED NOT NULL,
    position_id     BIGINT UNSIGNED,       -- null = all positions
    employment_type VARCHAR(30),
    is_required     BOOLEAN NOT NULL DEFAULT TRUE,
    stage           VARCHAR(40) NOT NULL DEFAULT 'pre_employment' CHECK (stage IN ('pre_employment','post_hire','periodic')),
    CONSTRAINT fk_position_requirements_requirement_id FOREIGN KEY (requirement_id) REFERENCES requirements(id),
    CONSTRAINT fk_position_requirements_position_id FOREIGN KEY (position_id) REFERENCES positions(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE employee_requirements (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id      BIGINT UNSIGNED NOT NULL,
    employee_id     BIGINT UNSIGNED,
    applicant_id    BIGINT UNSIGNED,                         -- FK after applicants (onboarding)
    requirement_id  BIGINT UNSIGNED NOT NULL,
    is_required     BOOLEAN NOT NULL DEFAULT TRUE,
    document_id     BIGINT UNSIGNED,
    submitted_date  DATE,
    expiry_date     DATE,
    status          VARCHAR(40) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','submitted','for_verification',
                    'verified','rejected','expiring','expired')),
    verified_by     BIGINT UNSIGNED,
    remarks         TEXT,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_employee_requirements_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_employee_requirements_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id),
    CONSTRAINT fk_employee_requirements_requirement_id FOREIGN KEY (requirement_id) REFERENCES requirements(id),
    CONSTRAINT fk_employee_requirements_document_id FOREIGN KEY (document_id) REFERENCES employee_documents(id),
    CONSTRAINT fk_employee_requirements_verified_by FOREIGN KEY (verified_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX idx_employee_requirements_1 ON employee_requirements (company_id, status, expiry_date);

CREATE TABLE job_descriptions (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id      BIGINT UNSIGNED NOT NULL,
    position_id     BIGINT UNSIGNED NOT NULL,
    version_no      SMALLINT NOT NULL DEFAULT 1,
    job_purpose     TEXT,
    duties          TEXT,
    key_result_areas TEXT,
    performance_indicators TEXT,
    education       TEXT,
    experience      TEXT,
    skills          TEXT,
    competencies    TEXT,
    physical_requirements TEXT,
    working_conditions TEXT,
    schedule        VARCHAR(150),
    supervises      TEXT,
    status          VARCHAR(40) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','for_approval','approved','archived')),
    approved_by     BIGINT UNSIGNED,
    approved_at     DATE,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE (position_id, version_no),
    CONSTRAINT fk_job_descriptions_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_job_descriptions_position_id FOREIGN KEY (position_id) REFERENCES positions(id),
    CONSTRAINT fk_job_descriptions_approved_by FOREIGN KEY (approved_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE jd_acknowledgments (
    id                 BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    job_description_id BIGINT UNSIGNED NOT NULL,
    employee_id        BIGINT UNSIGNED NOT NULL,
    acknowledged_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (job_description_id, employee_id),
    CONSTRAINT fk_jd_acknowledgments_job_description_id FOREIGN KEY (job_description_id) REFERENCES job_descriptions(id),
    CONSTRAINT fk_jd_acknowledgments_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Evaluations: probationary (3rd, 5th month), regular quarterly, annual
CREATE TABLE evaluation_templates (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id      BIGINT UNSIGNED NOT NULL,
    name            VARCHAR(150) NOT NULL,
    evaluation_type VARCHAR(40) NOT NULL CHECK (evaluation_type IN ('probationary_3rd','probationary_5th','quarterly','annual')),
    rating_scale    JSON NOT NULL DEFAULT ('{"min":1,"max":5}'),
    is_active       BOOLEAN NOT NULL DEFAULT TRUE,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_evaluation_templates_company_id FOREIGN KEY (company_id) REFERENCES companies(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE evaluation_criteria (
    id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    template_id  BIGINT UNSIGNED NOT NULL,
    name         VARCHAR(100) NOT NULL,    -- Attendance, Work Quality, Teamwork...
    weight       NUMERIC(5,2) NOT NULL DEFAULT 0,
    sort_order   SMALLINT NOT NULL DEFAULT 0,
    CONSTRAINT fk_evaluation_criteria_template_id FOREIGN KEY (template_id) REFERENCES evaluation_templates(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE evaluations (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id      BIGINT UNSIGNED NOT NULL,
    employee_id     BIGINT UNSIGNED NOT NULL,
    template_id     BIGINT UNSIGNED NOT NULL,
    evaluation_type VARCHAR(30) NOT NULL,
    period_label    VARCHAR(30),             -- 2026-Q1, PROB-3M
    due_date        DATE NOT NULL,
    evaluator_id    BIGINT UNSIGNED,
    overall_rating  NUMERIC(5,2),
    recommendation  VARCHAR(40) CHECK (recommendation IN ('regularize','extend','end_employment','continue','promote','pip')),
    strengths       TEXT,
    training_needs  TEXT,
    development_plan TEXT,
    comments        TEXT,
    status          VARCHAR(40) NOT NULL DEFAULT 'upcoming' CHECK (status IN ('upcoming','pending','submitted',
                    'reviewed','approved','overdue','cancelled')),
    submitted_at    DATETIME,
    employee_acknowledged_at DATETIME,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE (employee_id, evaluation_type, period_label),
    CONSTRAINT fk_evaluations_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_evaluations_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id),
    CONSTRAINT fk_evaluations_template_id FOREIGN KEY (template_id) REFERENCES evaluation_templates(id),
    CONSTRAINT fk_evaluations_evaluator_id FOREIGN KEY (evaluator_id) REFERENCES employees(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX idx_evaluations_1 ON evaluations (company_id, status, due_date);

CREATE TABLE evaluation_scores (
    id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    evaluation_id  BIGINT UNSIGNED NOT NULL,
    criterion_id   BIGINT UNSIGNED NOT NULL,
    score          NUMERIC(5,2) NOT NULL,
    remarks        TEXT,
    UNIQUE (evaluation_id, criterion_id),
    CONSTRAINT fk_evaluation_scores_evaluation_id FOREIGN KEY (evaluation_id) REFERENCES evaluations(id) ON DELETE CASCADE,
    CONSTRAINT fk_evaluation_scores_criterion_id FOREIGN KEY (criterion_id) REFERENCES evaluation_criteria(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- HR tickets / ESS requests
CREATE TABLE hr_tickets (
    id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id     BIGINT UNSIGNED NOT NULL,
    ticket_no      VARCHAR(30) NOT NULL UNIQUE,
    employee_id    BIGINT UNSIGNED NOT NULL,
    ticket_type    VARCHAR(40) NOT NULL CHECK (ticket_type IN ('coe','certificate_of_compensation','employment_verification',
                   'timekeeping_correction','salary_advance','loan_request','personal_data_update',
                   'document_submission','other')),
    subject        VARCHAR(200) NOT NULL,
    details        TEXT,
    attachment_path VARCHAR(500),
    assigned_to    BIGINT UNSIGNED,
    status         VARCHAR(40) NOT NULL DEFAULT 'submitted' CHECK (status IN ('submitted','received','under_review',
                   'for_approval','approved','rejected','completed')),
    output_file_path VARCHAR(500),
    completed_at   DATETIME,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_hr_tickets_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_hr_tickets_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id),
    CONSTRAINT fk_hr_tickets_assigned_to FOREIGN KEY (assigned_to) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE announcements (
    id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id       BIGINT UNSIGNED NOT NULL,
    title            VARCHAR(200) NOT NULL,
    body             TEXT NOT NULL,
    attachment_path  VARCHAR(500),
    target           JSON NOT NULL DEFAULT ('{"all":true}'),  -- org_unit_ids, branch_ids, employee_ids
    requires_ack     BOOLEAN NOT NULL DEFAULT FALSE,
    publish_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by       BIGINT UNSIGNED,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_announcements_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_announcements_created_by FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE announcement_reads (
    announcement_id  BIGINT UNSIGNED NOT NULL,
    employee_id      BIGINT UNSIGNED NOT NULL,
    read_at          DATETIME,
    acknowledged_at  DATETIME,
    signature_path   VARCHAR(500),
    PRIMARY KEY (announcement_id, employee_id),
    CONSTRAINT fk_announcement_reads_announcement_id FOREIGN KEY (announcement_id) REFERENCES announcements(id) ON DELETE CASCADE,
    CONSTRAINT fk_announcement_reads_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- PHASE 4 — TALENT (RECRUITMENT, PERFORMANCE, TRAINING, ER) & OFFBOARDING
-- =====================================================================

CREATE TABLE job_requisitions (
    id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id       BIGINT UNSIGNED NOT NULL,
    requisition_no   VARCHAR(30) NOT NULL UNIQUE,
    department_id    BIGINT UNSIGNED NOT NULL,
    position_id      BIGINT UNSIGNED NOT NULL,
    vacancies        SMALLINT NOT NULL DEFAULT 1,
    hiring_reason    VARCHAR(40) NOT NULL CHECK (hiring_reason IN ('new_position','replacement','additional','seasonal')),
    replaced_employee_id BIGINT UNSIGNED,
    employment_type  VARCHAR(30) NOT NULL,
    salary_min       NUMERIC(14,2),
    salary_max       NUMERIC(14,2),
    work_location_id BIGINT UNSIGNED,
    schedule         VARCHAR(150),
    required_start_date DATE,
    hiring_manager_id BIGINT UNSIGNED,
    job_description_id BIGINT UNSIGNED,
    min_qualifications TEXT,
    preferred_qualifications TEXT,
    status           VARCHAR(40) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','for_approval','approved',
                     'rejected','returned','posted','filled','cancelled')),
    created_by       BIGINT UNSIGNED,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_job_requisitions_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_job_requisitions_department_id FOREIGN KEY (department_id) REFERENCES org_units(id),
    CONSTRAINT fk_job_requisitions_position_id FOREIGN KEY (position_id) REFERENCES positions(id),
    CONSTRAINT fk_job_requisitions_replaced_employee_id FOREIGN KEY (replaced_employee_id) REFERENCES employees(id),
    CONSTRAINT fk_job_requisitions_work_location_id FOREIGN KEY (work_location_id) REFERENCES work_locations(id),
    CONSTRAINT fk_job_requisitions_hiring_manager_id FOREIGN KEY (hiring_manager_id) REFERENCES employees(id),
    CONSTRAINT fk_job_requisitions_job_description_id FOREIGN KEY (job_description_id) REFERENCES job_descriptions(id),
    CONSTRAINT fk_job_requisitions_created_by FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE applicants (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id      BIGINT UNSIGNED NOT NULL,
    applicant_no    VARCHAR(30) NOT NULL UNIQUE,
    first_name      VARCHAR(100) NOT NULL,
    last_name       VARCHAR(100) NOT NULL,
    email           VARCHAR(150),
    mobile_no       VARCHAR(30),
    address         TEXT,
    resume_path     VARCHAR(500),
    profile         JSON NOT NULL DEFAULT ('{}'),   -- education, employment history, skills, certs, references
    source          VARCHAR(40) CHECK (source IN ('website','facebook','job_portal','referral','walk_in','other')),
    referred_by_employee_id BIGINT UNSIGNED,
    converted_employee_id BIGINT UNSIGNED,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_applicants_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_applicants_referred_by_employee_id FOREIGN KEY (referred_by_employee_id) REFERENCES employees(id),
    CONSTRAINT fk_applicants_converted_employee_id FOREIGN KEY (converted_employee_id) REFERENCES employees(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
ALTER TABLE employee_requirements ADD CONSTRAINT fk_req_applicant
    FOREIGN KEY (applicant_id) REFERENCES applicants(id);

-- One applicant can apply to several requisitions
CREATE TABLE applications (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    applicant_id    BIGINT UNSIGNED NOT NULL,
    requisition_id  BIGINT UNSIGNED NOT NULL,
    applied_at      DATE NOT NULL DEFAULT (CURRENT_DATE),
    status          VARCHAR(40) NOT NULL DEFAULT 'new' CHECK (status IN ('new','initial_screening','qualified',
                    'disqualified','for_interview','interviewed','for_assessment','passed_assessment',
                    'failed_assessment','for_final_interview','for_reference_check','for_job_offer',
                    'accepted','declined','hired','withdrawn')),
    notes           TEXT,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE (applicant_id, requisition_id),
    CONSTRAINT fk_applications_applicant_id FOREIGN KEY (applicant_id) REFERENCES applicants(id),
    CONSTRAINT fk_applications_requisition_id FOREIGN KEY (requisition_id) REFERENCES job_requisitions(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE application_status_history (
    id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    application_id BIGINT UNSIGNED NOT NULL,
    from_status    VARCHAR(40),
    to_status      VARCHAR(40) NOT NULL,
    changed_by     BIGINT UNSIGNED,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_application_status_history_application_id FOREIGN KEY (application_id) REFERENCES applications(id) ON DELETE CASCADE,
    CONSTRAINT fk_application_status_history_changed_by FOREIGN KEY (changed_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE interviews (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    application_id  BIGINT UNSIGNED NOT NULL,
    interview_type  VARCHAR(40) NOT NULL CHECK (interview_type IN ('initial','technical','assessment','final','panel')),
    mode            VARCHAR(40) NOT NULL CHECK (mode IN ('online','face_to_face')),
    scheduled_at    DATETIME NOT NULL,
    location_or_link VARCHAR(500),
    interviewer_id  BIGINT UNSIGNED,
    rating          NUMERIC(5,2),
    answers         JSON,               -- questions + responses
    comments        TEXT,
    recommendation  VARCHAR(40) CHECK (recommendation IN ('proceed','hold','reject')),
    status          VARCHAR(40) NOT NULL DEFAULT 'scheduled' CHECK (status IN ('scheduled','rescheduled','completed','no_show','cancelled')),
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_interviews_application_id FOREIGN KEY (application_id) REFERENCES applications(id),
    CONSTRAINT fk_interviews_interviewer_id FOREIGN KEY (interviewer_id) REFERENCES employees(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE job_offers (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    application_id  BIGINT UNSIGNED NOT NULL,
    position_id     BIGINT UNSIGNED NOT NULL,
    department_id   BIGINT UNSIGNED,
    employment_type VARCHAR(30) NOT NULL,
    basic_salary    NUMERIC(14,2) NOT NULL,
    allowances      JSON,
    benefits        TEXT,
    work_schedule   VARCHAR(150),
    start_date      DATE,
    probation_months SMALLINT DEFAULT 6,
    conditions      TEXT,
    offer_file_path VARCHAR(500),
    expires_at      DATE,
    signature_path  VARCHAR(500),
    status          VARCHAR(40) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','for_approval','approved','sent',
                    'accepted','declined','expired')),
    responded_at    DATETIME,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_job_offers_application_id FOREIGN KEY (application_id) REFERENCES applications(id),
    CONSTRAINT fk_job_offers_position_id FOREIGN KEY (position_id) REFERENCES positions(id),
    CONSTRAINT fk_job_offers_department_id FOREIGN KEY (department_id) REFERENCES org_units(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- KPIs & performance cycles
CREATE TABLE kpis (
    id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id    BIGINT UNSIGNED NOT NULL,
    employee_id   BIGINT UNSIGNED NOT NULL,
    cycle         VARCHAR(20) NOT NULL,        -- 2026, 2026-H1, 2026-Q3
    name          VARCHAR(200) NOT NULL,
    target        NUMERIC(14,2),
    actual        NUMERIC(14,2),
    unit          VARCHAR(30),
    weight        NUMERIC(5,2) NOT NULL DEFAULT 0,
    score         NUMERIC(5,2),
    remarks       TEXT,
    employee_acknowledged_at DATETIME,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_kpis_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_kpis_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Training
CREATE TABLE trainings (
    id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id   BIGINT UNSIGNED NOT NULL,
    title        VARCHAR(200) NOT NULL,
    provider     VARCHAR(200),
    is_mandatory BOOLEAN NOT NULL DEFAULT FALSE,
    validity_months SMALLINT,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_trainings_company_id FOREIGN KEY (company_id) REFERENCES companies(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE employee_trainings (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    training_id     BIGINT UNSIGNED NOT NULL,
    employee_id     BIGINT UNSIGNED NOT NULL,
    date_from       DATE,
    date_to         DATE,
    duration_hours  NUMERIC(6,2),
    cost            NUMERIC(14,2),
    certificate_document_id BIGINT UNSIGNED,
    expiry_date     DATE,
    status          VARCHAR(40) NOT NULL DEFAULT 'planned' CHECK (status IN ('planned','ongoing','completed','failed','cancelled')),
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_employee_trainings_training_id FOREIGN KEY (training_id) REFERENCES trainings(id),
    CONSTRAINT fk_employee_trainings_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id),
    CONSTRAINT fk_employee_trainings_certificate_document_id FOREIGN KEY (certificate_document_id) REFERENCES employee_documents(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE training_needs (
    id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_id   BIGINT UNSIGNED NOT NULL,
    evaluation_id BIGINT UNSIGNED,
    skill_gap     TEXT NOT NULL,
    training_id   BIGINT UNSIGNED,
    priority      VARCHAR(40) NOT NULL DEFAULT 'medium' CHECK (priority IN ('low','medium','high')),
    target_date   DATE,
    status        VARCHAR(40) NOT NULL DEFAULT 'open' CHECK (status IN ('open','scheduled','completed','cancelled')),
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_training_needs_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id),
    CONSTRAINT fk_training_needs_evaluation_id FOREIGN KEY (evaluation_id) REFERENCES evaluations(id),
    CONSTRAINT fk_training_needs_training_id FOREIGN KEY (training_id) REFERENCES trainings(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Employee relations (restricted access)
CREATE TABLE disciplinary_cases (
    id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id       BIGINT UNSIGNED NOT NULL,
    case_no          VARCHAR(30) NOT NULL UNIQUE,
    employee_id      BIGINT UNSIGNED NOT NULL,
    incident_date    DATE NOT NULL,
    incident         TEXT NOT NULL,
    policy_violated  TEXT,
    reported_by      BIGINT UNSIGNED,
    status           VARCHAR(40) NOT NULL DEFAULT 'reported' CHECK (status IN ('reported','under_investigation',
                     'nte_issued','response_received','for_decision','resolved','closed')),
    decision         TEXT,
    corrective_action VARCHAR(40) CHECK (corrective_action IN ('none','verbal_warning','written_warning',
                     'suspension','termination','other')),
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_disciplinary_cases_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_disciplinary_cases_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id),
    CONSTRAINT fk_disciplinary_cases_reported_by FOREIGN KEY (reported_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE disciplinary_case_events (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    case_id     BIGINT UNSIGNED NOT NULL,
    event_type  VARCHAR(40) NOT NULL CHECK (event_type IN ('incident_report','nte','employee_response',
                'hearing','investigation_note','decision','notice_of_decision')),
    event_date  DATE NOT NULL,
    details     TEXT,
    document_path VARCHAR(500),
    response_due_date DATE,
    created_by  BIGINT UNSIGNED,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_disciplinary_case_events_case_id FOREIGN KEY (case_id) REFERENCES disciplinary_cases(id) ON DELETE CASCADE,
    CONSTRAINT fk_disciplinary_case_events_created_by FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Company property / accountability
CREATE TABLE company_assets (
    id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id    BIGINT UNSIGNED NOT NULL,
    asset_type    VARCHAR(40) NOT NULL CHECK (asset_type IN ('laptop','phone','uniform','keys','tools','equipment','id','other')),
    name          VARCHAR(200) NOT NULL,
    serial_number VARCHAR(100),
    custodian_department_id BIGINT UNSIGNED,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_company_assets_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_company_assets_custodian_department_id FOREIGN KEY (custodian_department_id) REFERENCES org_units(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE asset_assignments (
    id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    asset_id         BIGINT UNSIGNED NOT NULL,
    employee_id      BIGINT UNSIGNED NOT NULL,
    date_issued      DATE NOT NULL,
    condition_issued VARCHAR(100),
    return_date      DATE,
    condition_returned VARCHAR(100),
    received_by      BIGINT UNSIGNED,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_asset_assignments_asset_id FOREIGN KEY (asset_id) REFERENCES company_assets(id),
    CONSTRAINT fk_asset_assignments_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id),
    CONSTRAINT fk_asset_assignments_received_by FOREIGN KEY (received_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX idx_asset_assignments_1 ON asset_assignments (employee_id);

-- Benefits (HMO, insurance, company benefits)
CREATE TABLE benefit_plans (
    id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id    BIGINT UNSIGNED NOT NULL,
    name          VARCHAR(150) NOT NULL,
    benefit_type  VARCHAR(40) NOT NULL CHECK (benefit_type IN ('hmo','health_insurance','life_insurance','meal','transportation','other')),
    provider      VARCHAR(150),
    eligibility_months SMALLINT DEFAULT 0,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_benefit_plans_company_id FOREIGN KEY (company_id) REFERENCES companies(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE employee_benefits (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    benefit_plan_id BIGINT UNSIGNED NOT NULL,
    employee_id     BIGINT UNSIGNED NOT NULL,
    eligibility_date DATE,
    enrollment_date DATE,
    expiry_date     DATE,
    employee_share  NUMERIC(14,2) DEFAULT 0,
    company_share   NUMERIC(14,2) DEFAULT 0,
    dependents      JSON,               -- family_member ids covered
    status          VARCHAR(40) NOT NULL DEFAULT 'active' CHECK (status IN ('pending','active','expired','cancelled')),
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_employee_benefits_benefit_plan_id FOREIGN KEY (benefit_plan_id) REFERENCES benefit_plans(id),
    CONSTRAINT fk_employee_benefits_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Separation, clearance, final pay
CREATE TABLE separations (
    id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id       BIGINT UNSIGNED NOT NULL,
    employee_id      BIGINT UNSIGNED NOT NULL,
    separation_type  VARCHAR(40) NOT NULL CHECK (separation_type IN ('resignation','retirement','end_of_contract',
                     'non_regularization','termination','death','other')),
    notice_date      DATE,
    last_working_day DATE NOT NULL,
    reason           TEXT,
    resignation_letter_path VARCHAR(500),
    exit_interview   JSON,
    status           VARCHAR(40) NOT NULL DEFAULT 'filed' CHECK (status IN ('filed','accepted','clearance',
                     'final_pay','completed','cancelled')),
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_separations_company_id FOREIGN KEY (company_id) REFERENCES companies(id),
    CONSTRAINT fk_separations_employee_id FOREIGN KEY (employee_id) REFERENCES employees(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE clearance_items (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    separation_id   BIGINT UNSIGNED NOT NULL,
    department      VARCHAR(40) NOT NULL CHECK (department IN ('hr','finance','accounting','it','operations',
                    'property_custodian','department_head','admin')),
    item            VARCHAR(200) NOT NULL,   -- cash advance, laptop, ID, account deactivation...
    amount_due      NUMERIC(14,2) DEFAULT 0,
    status          VARCHAR(40) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','cleared','with_accountability','waived')),
    cleared_by      BIGINT UNSIGNED,
    cleared_at      DATETIME,
    remarks         TEXT,
    CONSTRAINT fk_clearance_items_separation_id FOREIGN KEY (separation_id) REFERENCES separations(id) ON DELETE CASCADE,
    CONSTRAINT fk_clearance_items_cleared_by FOREIGN KEY (cleared_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE final_pay (
    id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    separation_id    BIGINT UNSIGNED NOT NULL UNIQUE,
    payroll_run_id   BIGINT UNSIGNED,   -- run_type = final_pay
    unpaid_salary    NUMERIC(14,2) DEFAULT 0,
    leave_conversion NUMERIC(14,2) DEFAULT 0,
    prorated_13th    NUMERIC(14,2) DEFAULT 0,
    tax_refund_or_due NUMERIC(14,2) DEFAULT 0,
    deductions       NUMERIC(14,2) DEFAULT 0,      -- loans, accountabilities
    net_final_pay    NUMERIC(14,2) DEFAULT 0,
    computation      JSON,                         -- full breakdown
    release_date     DATE,
    status           VARCHAR(40) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','for_approval','approved','released')),
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_final_pay_separation_id FOREIGN KEY (separation_id) REFERENCES separations(id),
    CONSTRAINT fk_final_pay_payroll_run_id FOREIGN KEY (payroll_run_id) REFERENCES payroll_runs(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- PHASE 5 — REPORTING HELPERS (examples; add more as materialized views)
-- =====================================================================

CREATE VIEW v_leave_balances AS
SELECT employee_id, leave_type_id, leave_year, SUM(days) AS balance
FROM leave_ledger
GROUP BY employee_id, leave_type_id, leave_year;

CREATE VIEW v_expiring_documents AS
SELECT d.company_id, d.employee_id, d.id AS document_id, d.title, d.expiry_date,
       DATEDIFF(d.expiry_date, CURRENT_DATE) AS days_remaining
FROM employee_documents d
WHERE d.deleted_at IS NULL AND d.expiry_date IS NOT NULL
  AND d.expiry_date <= DATE_ADD(CURRENT_DATE, INTERVAL 90 DAY);

CREATE VIEW v_headcount AS
SELECT company_id, org_unit_id, employment_type, employment_status, COUNT(*) AS headcount
FROM employees
WHERE deleted_at IS NULL
GROUP BY company_id, org_unit_id, employment_type, employment_status;
