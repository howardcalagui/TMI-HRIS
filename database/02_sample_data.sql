-- Sample data so the enrollment page has employees to pick.
-- Same people as the test-mode list (IDs 101-103). Safe to delete later.

INSERT INTO companies (id, code, name, registered_name, address)
VALUES (1, 'MAIN', 'Sample Company Inc.', 'Sample Company Inc.', 'Quezon City, Metro Manila');

INSERT INTO org_units (id, company_id, parent_id, unit_type, code, name) VALUES
 (1, 1, NULL, 'branch',     'QC',   'Quezon City'),
 (2, 1, NULL, 'branch',     'MKT',  'Makati'),
 (3, 1, NULL, 'branch',     'PSG',  'Pasig'),
 (4, 1, NULL, 'department', 'HR',   'Human Resources'),
 (5, 1, NULL, 'department', 'OPS',  'Operations'),
 (6, 1, NULL, 'department', 'KIT',  'Kitchen');

INSERT INTO positions (id, company_id, code, title, department_id) VALUES
 (1, 1, 'HRO',  'HR Officer', 4),
 (2, 1, 'CSH',  'Cashier',    5),
 (3, 1, 'LCK',  'Line Cook',  6);

INSERT INTO employees (id, company_id, employee_no, first_name, last_name, sex, org_unit_id, branch_id,
                       position_id, employment_type, employment_status, date_hired) VALUES
 (101, 1, 'EMP-2026-0101', 'Maria',  'Santos',    'female', 4, 1, 1, 'regular',      'active', '2024-03-01'),
 (102, 1, 'EMP-2026-0102', 'Jose',   'Dela Cruz', 'male',   5, 2, 2, 'regular',      'active', '2025-01-15'),
 (103, 1, 'EMP-2026-0103', 'Andrea', 'Reyes',     'female', 6, 3, 3, 'probationary', 'active', '2026-08-01');

-- Maria and Jose signed biometric consent; Andrea did not (to test the block)
INSERT INTO biometric_consents (employee_id, consent_version, consented, consented_at) VALUES
 (101, 'v1', TRUE, '2026-09-15 09:00:00'),
 (102, 'v1', TRUE, '2026-09-20 09:00:00');

-- Document category for enrollment photos (the code also creates it if missing)
INSERT INTO document_categories (name, access_level) VALUES ('Biometric enrollment', 'restricted');
