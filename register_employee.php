<?php
/**
 * register_employee.php — Employees: list, register (create), view, edit (update), delete, restore.
 *
 *   register_employee.php                     list + search
 *   register_employee.php?action=create       register form
 *   register_employee.php?action=view&id=7    details, consent, face photos, job history
 *   register_employee.php?action=edit&id=7    edit form
 *   POST op=create|update|delete|restore      saves, then redirects (no double submit on refresh)
 *
 * Delete is a soft delete (employees.deleted_at), so history and payroll links stay intact.
 * After registering with signed consent, HR goes straight to face enrollment for the new employee.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/profile_lib.php';
require_once __DIR__ . '/includes/org_lib.php';
require_once __DIR__ . '/includes/compensation.php';
require_once __DIR__ . '/includes/accounts.php';

$user = require_login();
require_permission('employees.view');
ensure_permissions();
$db = db();

// Employment types come from Job descriptions → Employment types (employment_types table); this list is the fallback
const EMPLOYMENT_TYPES = [
    'probationary' => 'Probationary', 'regular' => 'Regular', 'part_time' => 'Part-time',
    'project_based' => 'Project-based', 'seasonal' => 'Seasonal',
    'independent_contractor' => 'Independent contractor', 'casual' => 'Casual', 'other' => 'Other',
];
const EMPLOYMENT_STATUSES = ['active' => 'Active', 'on_leave' => 'On leave', 'inactive' => 'Inactive', 'separated' => 'Separated'];
const SEX_OPTIONS = ['male' => 'Male', 'female' => 'Female'];
const CIVIL_STATUSES = ['single' => 'Single', 'married' => 'Married', 'widowed' => 'Widowed', 'separated' => 'Separated', 'annulled' => 'Annulled'];
const CONSENT_VERSION = 'v1';
const MAX_CONSENT_BYTES = 5 * 1024 * 1024;
const PAGE_SIZE = 25;

// Columns written by the form, with mysqli bind types (i = integer, s = text)
const EMPLOYEE_COLUMNS = [
    'company_id' => 'i', 'employee_no' => 's', 'first_name' => 's', 'middle_name' => 's', 'last_name' => 's',
    'suffix' => 's', 'preferred_name' => 's', 'birth_date' => 's', 'sex' => 's', 'civil_status' => 's',
    'nationality' => 's', 'present_address' => 's', 'permanent_address' => 's', 'mobile_no' => 's', 'email' => 's',
    'org_unit_id' => 'i', 'branch_id' => 'i', 'position_id' => 'i', 'cost_center_id' => 'i',
    'work_location_id' => 'i', 'supervisor_id' => 'i', 'employment_type' => 's', 'employment_status' => 's',
    'date_hired' => 's', 'probation_end_date' => 's', 'regularization_date' => 's', 'separation_date' => 's',
    'is_senior_staff' => 'i',
];

// =====================================================================
//  Data helpers
// =====================================================================

/** Options for the form selects, limited to the companies this user may manage. */
function load_lookups(): array
{
    $db = db();
    $cf = fn (string $col) => company_filter($col);
    $fetch = fn (string $sql) => $db->query($sql)->fetch_all(MYSQLI_ASSOC);
    return [
        'companies'      => $fetch('SELECT id, name FROM companies WHERE ' . $cf('id') . ' ORDER BY name'),
        'departments'    => $fetch("SELECT id, company_id, name, unit_type FROM org_units
                                    WHERE unit_type IN ('department','section') AND is_active = 1 AND " . $cf('company_id') . ' ORDER BY name'),
        'branches'       => $fetch("SELECT id, company_id, name, unit_type FROM org_units
                                    WHERE unit_type IN ('branch','property','business_unit') AND is_active = 1 AND " . $cf('company_id') . ' ORDER BY name'),
        'positions'      => $fetch('SELECT id, company_id, title AS name FROM positions WHERE is_active = 1 AND ' . $cf('company_id') . ' ORDER BY title'),
        'cost_centers'   => $fetch('SELECT id, company_id, CONCAT(code, " – ", name) AS name FROM cost_centers WHERE ' . $cf('company_id') . ' ORDER BY code'),
        'work_locations' => $fetch('SELECT id, company_id, name FROM work_locations WHERE is_active = 1 AND ' . $cf('company_id') . ' ORDER BY name'),
        'supervisors'    => $fetch("SELECT id, company_id, CONCAT(last_name, ', ', first_name, ' (', employee_no, ')') AS name FROM employees
                                    WHERE deleted_at IS NULL AND employment_status IN ('active','on_leave') AND " . $cf('company_id') . ' ORDER BY last_name, first_name'),
    ];
}

function find_employee(int $id, bool $includeDeleted = false): ?array
{
    $sql = 'SELECT e.*, c.name AS company_name, p.title AS position_name, d.name AS department_name,
                   b.name AS branch_name, cc.name AS cost_center_name, wl.name AS work_location_name,
                   CONCAT(s.first_name, " ", s.last_name) AS supervisor_name
            FROM employees e
            JOIN companies c ON c.id = e.company_id
            LEFT JOIN positions p ON p.id = e.position_id
            LEFT JOIN org_units d ON d.id = e.org_unit_id
            LEFT JOIN org_units b ON b.id = e.branch_id
            LEFT JOIN cost_centers cc ON cc.id = e.cost_center_id
            LEFT JOIN work_locations wl ON wl.id = e.work_location_id
            LEFT JOIN employees s ON s.id = e.supervisor_id
            WHERE e.id = ? AND ' . company_filter('e.company_id') . ($includeDeleted ? '' : ' AND e.deleted_at IS NULL');
    $stmt = db()->prepare($sql);
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

function active_consent(int $employeeId): ?array
{
    $stmt = db()->prepare('SELECT * FROM biometric_consents WHERE employee_id = ? AND consented = 1 AND revoked_at IS NULL
                           ORDER BY consented_at DESC LIMIT 1');
    $stmt->bind_param('i', $employeeId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/** Next number like EMP-2026-0104 for the company. HR can still type their own. */
function next_employee_no(int $companyId): string
{
    $prefix = 'EMP-' . date('Y') . '-';
    $like = $prefix . '%';
    $stmt = db()->prepare("SELECT MAX(CAST(SUBSTRING_INDEX(employee_no, '-', -1) AS UNSIGNED))
                           FROM employees WHERE company_id = ? AND employee_no LIKE ?");
    $stmt->bind_param('is', $companyId, $like);
    $stmt->execute();
    $max = (int) ($stmt->get_result()->fetch_row()[0] ?? 0);
    $stmt->close();
    return $prefix . str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
}

function blank_employee(array $lookups): array
{
    $companyId = (int) ($lookups['companies'][0]['id'] ?? 0);
    return [
        'company_id' => $companyId, 'employee_no' => $companyId ? next_employee_no($companyId) : '',
        'first_name' => '', 'middle_name' => '', 'last_name' => '', 'suffix' => '', 'preferred_name' => '',
        'birth_date' => '', 'sex' => '', 'civil_status' => '', 'nationality' => 'Filipino',
        'present_address' => '', 'permanent_address' => '', 'mobile_no' => '', 'email' => '',
        'org_unit_id' => '', 'branch_id' => '', 'position_id' => '', 'cost_center_id' => '',
        'work_location_id' => '', 'supervisor_id' => '', 'employment_type' => 'probationary',
        'employment_status' => 'active', 'date_hired' => date('Y-m-d'), 'probation_end_date' => '',
        'regularization_date' => '', 'separation_date' => '', 'is_senior_staff' => 0,
        'consent_received' => 0, 'consent_date' => date('Y-m-d'),
    ];
}


/** Reads and cleans the posted form. */
function read_form(): array
{
    $text = fn (string $k, int $max) => limit_text(trim((string) ($_POST[$k] ?? '')), $max);
    $int  = fn (string $k) => ($v = filter_var($_POST[$k] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) === false ? null : $v;
    return [
        'company_id' => $int('company_id'),
        'employee_no' => strtoupper($text('employee_no', 30)),
        'first_name' => $text('first_name', 100), 'middle_name' => $text('middle_name', 100),
        'last_name' => $text('last_name', 100), 'suffix' => $text('suffix', 10),
        'preferred_name' => $text('preferred_name', 100), 'birth_date' => $text('birth_date', 10),
        'sex' => $text('sex', 10), 'civil_status' => $text('civil_status', 20),
        'nationality' => $text('nationality', 60),
        'present_address' => $text('present_address', 1000), 'permanent_address' => $text('permanent_address', 1000),
        'mobile_no' => $text('mobile_no', 30), 'email' => strtolower($text('email', 150)),
        'org_unit_id' => $int('org_unit_id'), 'branch_id' => $int('branch_id'), 'position_id' => $int('position_id'),
        'cost_center_id' => $int('cost_center_id'), 'work_location_id' => $int('work_location_id'),
        'supervisor_id' => $int('supervisor_id'),
        'employment_type' => $text('employment_type', 40), 'employment_status' => $text('employment_status', 40),
        'date_hired' => $text('date_hired', 10), 'probation_end_date' => $text('probation_end_date', 10),
        'regularization_date' => $text('regularization_date', 10), 'separation_date' => $text('separation_date', 10),
        'is_senior_staff' => !empty($_POST['is_senior_staff']) ? 1 : 0,
        'consent_received' => !empty($_POST['consent_received']) ? 1 : 0,
        'consent_date' => $text('consent_date', 10),
        'revoke_consent' => !empty($_POST['revoke_consent']) ? 1 : 0,
    ];
}

/** Returns [cleanData, errors]. Errors are keyed by field name. */
function validate_employee(array $d, array $lookups, ?int $employeeId): array
{
    $errors = [];
    $inList = function (?int $id, string $list) use ($lookups, $d): bool {
        foreach ($lookups[$list] as $row) {
            if ((int) $row['id'] === $id && (!isset($row['company_id']) || (int) $row['company_id'] === $d['company_id'])) return true;
        }
        return false;
    };

    if (!$d['company_id'] || !$inList($d['company_id'], 'companies')) $errors['company_id'] = 'Choose a company.';
    if ($d['employee_no'] === '') $errors['employee_no'] = 'Enter the employee number.';
    elseif (!preg_match('/^[A-Z0-9][A-Z0-9\-\/_.]*$/', $d['employee_no'])) $errors['employee_no'] = 'Use letters, numbers and dashes only.';
    if ($d['first_name'] === '') $errors['first_name'] = 'Enter the first name.';
    if ($d['last_name'] === '') $errors['last_name'] = 'Enter the last name.';

    foreach (['birth_date', 'date_hired', 'probation_end_date', 'regularization_date', 'separation_date', 'consent_date'] as $f) {
        if ($d[$f] !== '' && valid_date($d[$f]) === null) $errors[$f] = 'Enter a valid date.';
    }
    if ($d['date_hired'] === '') $errors['date_hired'] = 'Enter the date hired.';

    $today = date('Y-m-d');
    if (!isset($errors['birth_date']) && $d['birth_date'] !== '') {
        if ($d['birth_date'] >= $today) $errors['birth_date'] = 'Birth date must be in the past.';
        elseif ((new DateTime($d['birth_date']))->diff(new DateTime($today))->y < 15) $errors['birth_date'] = 'Employee must be at least 15 years old.';
    }
    if (!isset($errors['date_hired']) && $d['date_hired'] > date('Y-m-d', strtotime('+1 year'))) {
        $errors['date_hired'] = 'Date hired is more than a year away.';
    }
    foreach (['probation_end_date' => 'Probation end', 'regularization_date' => 'Regularization date', 'separation_date' => 'Separation date'] as $f => $label) {
        if (!isset($errors[$f]) && !isset($errors['date_hired']) && $d[$f] !== '' && $d['date_hired'] !== '' && $d[$f] < $d['date_hired']) {
            $errors[$f] = $label . ' cannot be before the date hired.';
        }
    }

    if ($d['sex'] !== '' && !isset(SEX_OPTIONS[$d['sex']])) $errors['sex'] = 'Choose from the list.';
    if ($d['civil_status'] !== '' && !isset(CIVIL_STATUSES[$d['civil_status']])) $errors['civil_status'] = 'Choose from the list.';
    if (!isset(employment_type_names()[$d['employment_type']])) $errors['employment_type'] = 'Choose the employment type.';
    if (!isset(EMPLOYMENT_STATUSES[$d['employment_status']])) $errors['employment_status'] = 'Choose the status.';
    if ($d['employment_status'] === 'separated' && $d['separation_date'] === '') $errors['separation_date'] = 'Enter the separation date for a separated employee.';

    if ($d['email'] !== '' && !filter_var($d['email'], FILTER_VALIDATE_EMAIL)) $errors['email'] = 'Enter a valid email address.';
    if ($d['mobile_no'] !== '' && !preg_match('/^[0-9+\-\s()]{7,20}$/', $d['mobile_no'])) $errors['mobile_no'] = 'Use digits only, e.g. 0917 123 4567.';

    $refs = ['org_unit_id' => 'departments', 'branch_id' => 'branches', 'position_id' => 'positions',
             'cost_center_id' => 'cost_centers', 'work_location_id' => 'work_locations', 'supervisor_id' => 'supervisors'];
    foreach ($refs as $f => $list) {
        if ($d[$f] !== null && !$inList($d[$f], $list)) $errors[$f] = 'Choose an option from the selected company.';
    }
    if ($employeeId !== null && $d['supervisor_id'] === $employeeId) $errors['supervisor_id'] = 'An employee cannot supervise themself.';

    // Employee number must be unique per company (deleted employees keep their number)
    if (!isset($errors['employee_no']) && $d['company_id']) {
        $stmt = db()->prepare('SELECT deleted_at FROM employees WHERE company_id = ? AND employee_no = ? AND id <> ?');
        $self = $employeeId ?? 0;
        $stmt->bind_param('isi', $d['company_id'], $d['employee_no'], $self);
        $stmt->execute();
        $dup = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($dup) $errors['employee_no'] = $dup['deleted_at'] ? 'This number belongs to a deleted employee. Restore them or use another number.' : 'This employee number is already used.';
    }

    if ($d['consent_received']) {
        if ($d['consent_date'] === '') $errors['consent_date'] = 'Enter the date the consent form was signed.';
        elseif (!isset($errors['consent_date']) && $d['consent_date'] > $today) $errors['consent_date'] = 'Consent date cannot be in the future.';
    }

    // Probationary without an end date: default to 6 months after hiring (Labor Code maximum)
    if ($d['employment_type'] === 'probationary' && $d['probation_end_date'] === '' && !isset($errors['date_hired']) && $d['date_hired'] !== '') {
        $d['probation_end_date'] = date('Y-m-d', strtotime($d['date_hired'] . ' +6 months -1 day'));
    }
    if ($d['nationality'] === '') $d['nationality'] = 'Filipino';

    return [$d, $errors];
}

/** Checks the optional signed consent upload. Returns [tmpPath|null, extension|null, error|null]. */
function check_consent_upload(): array
{
    $f = $_FILES['consent_file'] ?? null;
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return [null, null, null];
    if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) return [null, null, 'The consent file could not be uploaded.'];
    if ($f['size'] > MAX_CONSENT_BYTES) return [null, null, 'The consent file must be 5 MB or smaller.'];
    $head = (string) file_get_contents($f['tmp_name'], false, null, 0, 5);
    if (str_starts_with($head, '%PDF')) return [$f['tmp_name'], 'pdf', null];
    $info = @getimagesize($f['tmp_name']);
    if ($info && $info[2] === IMAGETYPE_JPEG) return [$f['tmp_name'], 'jpg', null];
    if ($info && $info[2] === IMAGETYPE_PNG) return [$f['tmp_name'], 'png', null];
    return [null, null, 'Upload the signed consent as PDF, JPG or PNG.'];
}

function nullable(array $d): array
{
    $out = [];
    foreach (EMPLOYEE_COLUMNS as $col => $type) {
        $v = $d[$col] ?? null;
        $out[$col] = ($v === '' ? null : $v);
    }
    return $out;
}

/** Saves a consent row (+ optional file). Returns the stored relative path or null. */
function store_consent(int $employeeId, string $date, ?string $tmp, ?string $ext, array &$movedFiles): void
{
    $path = null;
    if ($tmp) {
        $dir = 'consents/' . $employeeId;
        $abs = rtrim(STORAGE_PATH, '/\\') . '/' . $dir;
        if (!is_dir($abs) && !mkdir($abs, 0750, true)) throw new RuntimeException('Cannot create the consent folder.');
        $name = 'consent_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
        if (!move_uploaded_file($tmp, $abs . '/' . $name)) throw new RuntimeException('Could not save the consent file.');
        $movedFiles[] = $abs . '/' . $name;
        $path = $dir . '/' . $name;
    }
    $at = $date . ' ' . date('H:i:s');
    $version = CONSENT_VERSION;
    $stmt = db()->prepare('INSERT INTO biometric_consents (employee_id, consent_version, consented, signed_file_path, consented_at)
                           VALUES (?, ?, 1, ?, ?)');
    $stmt->bind_param('isss', $employeeId, $version, $path, $at);
    $stmt->execute();
    $stmt->close();
}

/** Revoking consent also stops face clock-in: templates off, unprocessed photos withdrawn. */
function revoke_consent(int $employeeId): void
{
    $db = db();
    $stmt = $db->prepare('UPDATE biometric_consents SET revoked_at = NOW() WHERE employee_id = ? AND revoked_at IS NULL');
    $stmt->bind_param('i', $employeeId); $stmt->execute(); $stmt->close();
    $stmt = $db->prepare('UPDATE face_templates SET is_active = 0 WHERE employee_id = ?');
    $stmt->bind_param('i', $employeeId); $stmt->execute(); $stmt->close();
    $cat = FACE_DOC_CATEGORY;
    $stmt = $db->prepare("UPDATE employee_documents d JOIN document_categories dc ON dc.id = d.category_id
                          SET d.deleted_at = NOW(), d.remarks = CONCAT(COALESCE(d.remarks, ''), ' [consent revoked]')
                          WHERE d.employee_id = ? AND dc.name = ? AND d.deleted_at IS NULL");
    $stmt->bind_param('is', $employeeId, $cat); $stmt->execute(); $stmt->close();
}

function full_name(array $e): string
{
    return trim($e['first_name'] . ' ' . ($e['middle_name'] ? mb_initial($e['middle_name']) . '. ' : '') . $e['last_name'] . ' ' . ($e['suffix'] ?? ''));
}

function mb_initial(string $s): string
{
    return function_exists('mb_substr') ? mb_substr($s, 0, 1) : substr($s, 0, 1);
}

// =====================================================================
//  POST: create / update / delete / restore  (then redirect)
// =====================================================================
$formErrors = [];
$formData = null;
$formComp = null;                 // posted Salary / Allowances / Deductions tabs, shown again after an error
$canComp = user_can('compensation.manage');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        flash('bad', 'The upload was too large. Raise post_max_size in php.ini or use a smaller consent file.');
        redirect('register_employee.php');
    }
    if (!csrf_valid($_POST['csrf_token'] ?? null)) {
        flash('bad', 'The form expired. Please try again.');
        redirect('register_employee.php');
    }
    $op = (string) ($_POST['op'] ?? '');
    $lookups = load_lookups();
    if (str_starts_with($op, 'account_')) handle_account_post($op, $user);

    // ---------- CREATE ----------
    if ($op === 'create') {
        require_permission('employees.create');
        [$data, $formErrors] = validate_employee(read_form(), $lookups, null);
        [$tmp, $ext, $fileError] = $data['consent_received'] ? check_consent_upload() : [null, null, null];
        if ($fileError) $formErrors['consent_file'] = $fileError;
        if ($canComp) {
            $formComp = comp_read();
            [$comp, $compErrors] = comp_validate($formComp, (string) $data['date_hired'], null);
            $formErrors += $compErrors;
        }

        if (!$formErrors) {
            $moved = [];
            try {
                $db->begin_transaction();
                $values = nullable($data);
                $cols = array_keys(EMPLOYEE_COLUMNS);
                $sql = 'INSERT INTO employees (' . implode(', ', $cols) . ') VALUES (' . rtrim(str_repeat('?, ', count($cols)), ', ') . ')';
                $stmt = $db->prepare($sql);
                $params = array_values($values);
                $stmt->bind_param(implode('', EMPLOYEE_COLUMNS), ...$params);
                $stmt->execute();
                $newId = (int) $db->insert_id;
                $stmt->close();

                if ($data['consent_received']) {
                    store_consent($newId, $data['consent_date'], $tmp, $ext, $moved);
                }

                // Job history: the hiring record
                $toValues = json_encode(array_intersect_key($values, array_flip(
                    ['position_id', 'org_unit_id', 'branch_id', 'employment_type', 'employment_status', 'supervisor_id'])));
                $stmt = $db->prepare("INSERT INTO employee_movements (company_id, employee_id, movement_type, effective_date, to_values, reason, approved_by)
                                      VALUES (?, ?, 'hired', ?, ?, 'Registered in HRIS', ?)");
                $stmt->bind_param('iissi', $data['company_id'], $newId, $data['date_hired'], $toValues, $user['id']);
                $stmt->execute();
                $stmt->close();

                audit($data['company_id'], $user['id'], 'employees', $newId, 'created', $values + ['consent' => (bool) $data['consent_received']]);
                if ($canComp) {
                    $compLog = comp_save($newId, $comp, null);
                    audit($data['company_id'], $user['id'], 'employees', $newId, 'compensation_set', $compLog);
                }
                $db->commit();
            } catch (Throwable $ex) {
                try { $db->rollback(); } catch (Throwable $ignored) {}
                foreach ($moved as $f) @unlink($f);
                error_log('[employees] ' . $ex->getMessage());
                $formErrors['_'] = DEBUG ? 'Not saved: ' . $ex->getMessage() : 'The employee was not saved. Try again.';
            }

            if (!$formErrors) {
                $name = $data['first_name'] . ' ' . $data['last_name'];
                if ($data['consent_received'] && user_can('face.enroll')) {
                    flash('ok', "$name is registered ({$data['employee_no']}). Take their face photos now to finish setup.");
                    redirect('enroll.php?employee=' . $newId . '&from=register');
                }
                flash('ok', "$name is registered ({$data['employee_no']})." . ($data['consent_received'] ? '' : ' Record their signed biometric consent before face enrollment.'));
                redirect('register_employee.php?action=view&id=' . $newId);
            }
        }
        $formData = $data;
        $_GET['action'] = 'create';
    }

    // ---------- UPDATE ----------
    if ($op === 'update') {
        require_permission('employees.update');
        $id = (int) ($_POST['id'] ?? 0);
        $existing = find_employee($id);
        if (!$existing) {
            flash('bad', 'That employee no longer exists.');
            redirect('register_employee.php');
        }
        [$data, $formErrors] = validate_employee(read_form(), $lookups, $id);
        if ($canComp) {
            $currentComp = comp_load($id);
            $formComp = comp_read();
            [$comp, $compErrors] = comp_validate($formComp, (string) $data['date_hired'], $currentComp);
            $formErrors += $compErrors;
        }
        $consentNow = active_consent($id);
        if ($consentNow) $data['consent_received'] = 0;      // already on file
        [$tmp, $ext, $fileError] = $data['consent_received'] ? check_consent_upload() : [null, null, null];
        if ($fileError) $formErrors['consent_file'] = $fileError;

        // Someone else saved this employee after the form was opened
        if (($_POST['updated_at'] ?? '') !== $existing['updated_at']) {
            $formErrors['_'] = 'Someone else changed this employee while you were editing. Reload the page to see their changes, then edit again.';
        }

        if (!$formErrors) {
            $values = nullable($data);
            $old = []; $new = [];
            foreach ($values as $col => $v) {
                $before = $existing[$col] === null ? null : (string) $existing[$col];
                $after  = $v === null ? null : (string) $v;
                if ($before !== $after) { $old[$col] = $existing[$col]; $new[$col] = $v; }
            }
            $moved = [];
            try {
                $db->begin_transaction();
                if ($new) {
                    $set = implode(', ', array_map(fn ($c) => "$c = ?", array_keys(EMPLOYEE_COLUMNS)));
                    $stmt = $db->prepare("UPDATE employees SET $set WHERE id = ?");
                    $params = array_values($values);
                    $params[] = $id;
                    $stmt->bind_param(implode('', EMPLOYEE_COLUMNS) . 'i', ...$params);
                    $stmt->execute();
                    $stmt->close();
                    audit((int) $values['company_id'], $user['id'], 'employees', $id, 'updated', $new, null, $old);
                    require_once __DIR__ . '/includes/history_lib.php';
                    job_history_from_change($existing, $old, $new, (int) $user['id']);   // job history: promotion / transfer / status change
                }
                $compLog = [];
                if ($canComp) {
                    $compLog = comp_save($id, $comp, $currentComp);
                    if ($compLog) {
                        audit((int) $values['company_id'], $user['id'], 'employees', $id, 'compensation_updated', $compLog);
                    }
                }
                if ($data['consent_received']) {
                    store_consent($id, $data['consent_date'], $tmp, $ext, $moved);
                    audit((int) $values['company_id'], $user['id'], 'employees', $id, 'consent_recorded', ['date' => $data['consent_date']]);
                }
                if ($data['revoke_consent'] && $consentNow) {
                    revoke_consent($id);
                    audit((int) $values['company_id'], $user['id'], 'employees', $id, 'consent_revoked', null, 'Biometric consent revoked; face clock-in disabled');
                }
                $db->commit();
            } catch (Throwable $ex) {
                try { $db->rollback(); } catch (Throwable $ignored) {}
                foreach ($moved as $f) @unlink($f);
                error_log('[employees] ' . $ex->getMessage());
                $formErrors['_'] = DEBUG ? 'Not saved: ' . $ex->getMessage() : 'Changes were not saved. Try again.';
            }
            if (!$formErrors) {
                $parts = [];
                if ($new) $parts[] = 'Employee details saved.';
                if (!empty($compLog['salary'])) $parts[] = 'Salary rate: ' . $compLog['salary']['change'] . '.';
                $otherComp = array_diff_key($compLog, ['salary' => 1]);
                if ($otherComp) $parts[] = 'Allowances and deductions saved.';
                $msg = $parts ? implode(' ', $parts) : 'No changes.';
                if ($data['consent_received']) $msg .= ' Biometric consent recorded.';
                if ($data['revoke_consent'] && $consentNow) $msg .= ' Consent revoked: face clock-in is off for this employee.';
                flash('ok', $msg);
                if ($data['consent_received'] && user_can('face.enroll')) {
                    redirect('enroll.php?employee=' . $id);
                }
                redirect('register_employee.php?action=view&id=' . $id);
            }
        }
        $formData = $data + ['id' => $id, 'updated_at' => $existing['updated_at']];
        $_GET['action'] = 'edit';
        $_GET['id'] = (string) $id;
    }

    // ---------- DELETE (soft) / RESTORE ----------
    if ($op === 'delete' || $op === 'restore') {
        require_permission('employees.delete');
        $id = (int) ($_POST['id'] ?? 0);
        $emp = find_employee($id, true);
        if (!$emp) {
            flash('bad', 'That employee was not found.');
            redirect('register_employee.php');
        }
        $name = $emp['first_name'] . ' ' . $emp['last_name'];
        if ($op === 'delete' && !$emp['deleted_at']) {
            $stmt = $db->prepare('UPDATE employees SET deleted_at = NOW() WHERE id = ?');
            $stmt->bind_param('i', $id); $stmt->execute(); $stmt->close();
            audit((int) $emp['company_id'], $user['id'], 'employees', $id, 'deleted');
            flash('ok', "$name was deleted. You can restore them from the Deleted filter.");
        } elseif ($op === 'restore' && $emp['deleted_at']) {
            $stmt = $db->prepare('UPDATE employees SET deleted_at = NULL WHERE id = ?');
            $stmt->bind_param('i', $id); $stmt->execute(); $stmt->close();
            audit((int) $emp['company_id'], $user['id'], 'employees', $id, 'restored');
            flash('ok', "$name was restored.");
            redirect('register_employee.php?action=view&id=' . $id);
        }
        redirect('register_employee.php');
    }
}

// =====================================================================
//  Views
// =====================================================================
$action = (string) ($_GET['action'] ?? 'list');

/** Small helpers for the form markup */
function field_error(array $errors, string $f): string
{
    return isset($errors[$f]) ? '<span class="field__error" id="err-' . e($f) . '">' . e($errors[$f]) . '</span>' : '';
}
function aria_err(array $errors, string $f): string
{
    return isset($errors[$f]) ? ' aria-invalid="true" aria-describedby="err-' . e($f) . '"' : '';
}
function options(array $map, $selected, string $placeholder = ''): string
{
    $html = $placeholder !== '' ? '<option value="">' . e($placeholder) . '</option>' : '';
    foreach ($map as $value => $label) {
        $html .= '<option value="' . e((string) $value) . '"' . ((string) $selected === (string) $value ? ' selected' : '') . '>' . e($label) . '</option>';
    }
    return $html;
}
function company_options(array $rows, $selected, string $placeholder = 'None'): string
{
    $html = '<option value="">' . e($placeholder) . '</option>';
    foreach ($rows as $r) {
        $html .= '<option value="' . (int) $r['id'] . '" data-company="' . (int) $r['company_id'] . '"'
               . ((string) $selected === (string) $r['id'] ? ' selected' : '') . '>' . e($r['name']) . '</option>';
    }
    return $html;
}

// ---------- CREATE / EDIT FORM ----------
if ($action === 'create' || $action === 'edit') {
    $lookups = $lookups ?? load_lookups();
    $isEdit = $action === 'edit';
    require_permission($isEdit ? 'employees.update' : 'employees.create');

    if ($isEdit) {
        $id = (int) ($_GET['id'] ?? 0);
        $emp = find_employee($id);
        if (!$emp) {
            flash('bad', 'That employee was not found.');
            redirect('register_employee.php');
        }
        $v = $formData ?? ($emp + ['consent_received' => 0, 'consent_date' => date('Y-m-d'), 'revoke_consent' => 0]);
        $v['id'] = $id;
        $v['updated_at'] = $formData['updated_at'] ?? $emp['updated_at'];
        $consent = active_consent($id);
        $title = 'Edit ' . $emp['first_name'] . ' ' . $emp['last_name'];
    } else {
        if (!$lookups['companies']) {
            layout_start('Register employee', 'employees');
            echo '<section class="page-head"><h1>Register employee</h1></section><div class="alert alert--bad">No company found. Add your company to the <code>companies</code> table first.</div>';
            layout_end();
            exit;
        }
        $v = $formData ?? blank_employee($lookups);
        $consent = null;
        $title = 'Register employee';
    }
    $err = $formErrors;
    $oneCompany = count($lookups['companies']) === 1;

    // Salary / Allowances / Deductions tabs
    if ($canComp) {
        if ($isEdit) {
            $loaded = comp_load((int) $v['id']);
            $comp = $formComp ?? $loaded;
            $comp['current_salary'] = $loaded['salary'];
            $comp['history'] = $loaded['history'];
        } else {
            $comp = $formComp ?? comp_blank((string) $v['date_hired']);
        }
    }
    $tabErr = comp_tab_errors($err);
    $tabs = ['employee' => $isEdit ? 'Employee details' : 'Register Employee'];
    if ($canComp) $tabs += ['salary' => 'Salary Rate', 'allowances' => 'Allowances', 'deductions' => 'Deductions'];

    layout_start($title, 'employees', [], 'shell--form');
    ?>
    <section class="page-head">
      <div>
        <p class="crumbs"><a href="register_employee.php">Employees</a> / <?= $isEdit ? '<a href="register_employee.php?action=view&id=' . (int) $v['id'] . '">' . e($emp['first_name'] . ' ' . $emp['last_name']) . '</a> / Edit' : 'Register' ?></p>
        <h1><?= e($title) ?></h1>
      </div>
    </section>

    <?php if ($err): ?>
      <div class="alert alert--bad" role="alert">
        <?= isset($err['_']) ? e($err['_']) : 'Check the highlighted fields: ' . count($err) . ' ' . (count($err) === 1 ? 'problem' : 'problems') . ' found.' ?>
      </div>
    <?php endif; ?>

    <form method="post" action="register_employee.php" enctype="multipart/form-data" class="emp-form" novalidate>
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="op" value="<?= $isEdit ? 'update' : 'create' ?>">
      <?php if ($isEdit): ?>
        <input type="hidden" name="id" value="<?= (int) $v['id'] ?>">
        <input type="hidden" name="updated_at" value="<?= e($v['updated_at']) ?>">
      <?php endif; ?>

      <?php if (count($tabs) > 1): ?>
      <div class="tabs" role="tablist" aria-label="Employee record" hidden>
        <?php foreach ($tabs as $key => $label): ?>
          <button type="button" role="tab" class="tab" id="tab-<?= $key ?>" aria-controls="panel-<?= $key ?>" aria-selected="false" tabindex="-1"
                  data-has-errors="<?= $tabErr[$key] ? '1' : '0' ?>">
            <?= e($label) ?><?php if ($tabErr[$key]): ?> <span class="tab__badge" aria-label="<?= $tabErr[$key] ?> problem<?= $tabErr[$key] === 1 ? '' : 's' ?>"><?= $tabErr[$key] ?></span><?php endif; ?>
          </button>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>

      <div class="tabpanel" role="tabpanel" id="panel-employee" aria-labelledby="tab-employee">

      <fieldset class="panel form-section">
        <legend>Identification</legend>
        <div class="form-grid">
          <label class="field<?= $oneCompany ? ' is-hidden' : '' ?>">
            <span class="field__label">Company <span class="req">*</span></span>
            <select class="input" name="company_id" id="company_id"<?= aria_err($err, 'company_id') ?>>
              <?php foreach ($lookups['companies'] as $c): ?>
                <option value="<?= (int) $c['id'] ?>"<?= (string) $v['company_id'] === (string) $c['id'] ? ' selected' : '' ?>><?= e($c['name']) ?></option>
              <?php endforeach; ?>
            </select>
            <?= field_error($err, 'company_id') ?>
          </label>
          <label class="field">
            <span class="field__label">Employee no. <span class="req">*</span></span>
            <input class="input" name="employee_no" value="<?= e((string) $v['employee_no']) ?>" maxlength="30" required<?= aria_err($err, 'employee_no') ?>>
            <?php if (!$isEdit): ?><span class="field__hint">Suggested next number. You can change it.</span><?php endif; ?>
            <?= field_error($err, 'employee_no') ?>
          </label>
        </div>
      </fieldset>

      <fieldset class="panel form-section">
        <legend>Personal information</legend>
        <div class="form-grid form-grid--4">
          <label class="field">
            <span class="field__label">First name <span class="req">*</span></span>
            <input class="input" name="first_name" value="<?= e((string) $v['first_name']) ?>" maxlength="100" autocomplete="off" required<?= aria_err($err, 'first_name') ?>>
            <?= field_error($err, 'first_name') ?>
          </label>
          <label class="field">
            <span class="field__label">Middle name</span>
            <input class="input" name="middle_name" value="<?= e((string) $v['middle_name']) ?>" maxlength="100" autocomplete="off">
          </label>
          <label class="field">
            <span class="field__label">Last name <span class="req">*</span></span>
            <input class="input" name="last_name" value="<?= e((string) $v['last_name']) ?>" maxlength="100" autocomplete="off" required<?= aria_err($err, 'last_name') ?>>
            <?= field_error($err, 'last_name') ?>
          </label>
          <label class="field">
            <span class="field__label">Suffix</span>
            <input class="input" name="suffix" value="<?= e((string) $v['suffix']) ?>" maxlength="10" placeholder="Jr., III">
          </label>
          <label class="field">
            <span class="field__label">Preferred name</span>
            <input class="input" name="preferred_name" value="<?= e((string) $v['preferred_name']) ?>" maxlength="100">
          </label>
          <label class="field">
            <span class="field__label">Birth date</span>
            <input class="input" type="date" name="birth_date" value="<?= e((string) $v['birth_date']) ?>" max="<?= date('Y-m-d') ?>"<?= aria_err($err, 'birth_date') ?>>
            <?= field_error($err, 'birth_date') ?>
          </label>
          <label class="field">
            <span class="field__label">Sex</span>
            <select class="input" name="sex"<?= aria_err($err, 'sex') ?>><?= options(SEX_OPTIONS, $v['sex'], 'Select') ?></select>
            <?= field_error($err, 'sex') ?>
          </label>
          <label class="field">
            <span class="field__label">Civil status</span>
            <select class="input" name="civil_status"<?= aria_err($err, 'civil_status') ?>><?= options(CIVIL_STATUSES, $v['civil_status'], 'Select') ?></select>
            <?= field_error($err, 'civil_status') ?>
          </label>
          <label class="field">
            <span class="field__label">Nationality</span>
            <input class="input" name="nationality" value="<?= e((string) $v['nationality']) ?>" maxlength="60">
          </label>
        </div>
      </fieldset>

      <fieldset class="panel form-section">
        <legend>Contact</legend>
        <div class="form-grid">
          <label class="field">
            <span class="field__label">Mobile number</span>
            <input class="input" type="tel" name="mobile_no" value="<?= e((string) $v['mobile_no']) ?>" maxlength="30" placeholder="0917 123 4567"<?= aria_err($err, 'mobile_no') ?>>
            <?= field_error($err, 'mobile_no') ?>
          </label>
          <label class="field">
            <span class="field__label">Email</span>
            <input class="input" type="email" name="email" value="<?= e((string) $v['email']) ?>" maxlength="150"<?= aria_err($err, 'email') ?>>
            <?= field_error($err, 'email') ?>
          </label>
          <label class="field field--wide">
            <span class="field__label">Present address</span>
            <textarea class="input" name="present_address" id="present_address" rows="2" maxlength="1000"><?= e((string) $v['present_address']) ?></textarea>
          </label>
          <div class="field field--wide">
            <span class="field__label" id="perm-label">Permanent address</span>
            <label class="check"><input type="checkbox" id="same_address"> Same as present address</label>
            <textarea class="input" name="permanent_address" id="permanent_address" rows="2" maxlength="1000" aria-labelledby="perm-label"><?= e((string) $v['permanent_address']) ?></textarea>
          </div>
        </div>
      </fieldset>

<?php if (user_can('jd.manage')): ?>
      <dialog class="pos-dlg" id="posDlg" aria-labelledby="posDlgH">
        <div class="pos-dlg__head"><h2 id="posDlgH">Positions</h2><button type="button" class="btn btn--ghost btn--sm" id="posClose" data-no-icon>Close</button></div>
        <p class="muted small" id="posCompany"></p>
        <div class="pos-dlg__add">
          <label class="field"><span class="field__label">New position title</span><input class="input" id="posTitle" maxlength="150" placeholder="e.g. Line Cook"></label>
          <label class="field"><span class="field__label">Code (optional)</span><input class="input mono" id="posCode" maxlength="30" placeholder="from the title"></label>
          <button type="button" class="btn btn--primary btn--sm" id="posAdd">Add and select</button>
        </div>
        <p class="small" id="posMsg" role="status"></p>
        <div class="table-wrap"><table class="data"><thead><tr><th scope="col">Position</th><th scope="col">Code</th><th scope="col">Status</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead><tbody id="posRows"></tbody></table></div>
        <p class="muted small">Delete removes a position nobody uses; a position in use is deactivated instead. Reports to, salary grade and level: <a href="job_descriptions.php?tab=positions">Job descriptions → Positions</a>.</p>
      </dialog>
      <script>
      document.addEventListener("DOMContentLoaded", () => {             // the Position field comes later in the page
        const dlg = document.getElementById("posDlg"), sel = document.getElementById("posSelect"), co = document.getElementById("company_id"), dept = document.querySelector('select[name="org_unit_id"]');
        const rows = document.getElementById("posRows"), msg = document.getElementById("posMsg"), title = document.getElementById("posTitle"), code = document.getElementById("posCode");
        const token = <?= json_encode(csrf_token()) ?>;
        const call = async (data) => { const r = await fetch("positions_api.php", { method: "POST", credentials: "same-origin", headers: { Accept: "application/json" }, body: new URLSearchParams({ csrf_token: token, ...data }) }); return r.json(); };
        const el = (tag, text, cls) => { const x = document.createElement(tag); if (text != null) x.textContent = text; if (cls) x.className = cls; return x; };
        const say = (t, bad) => { msg.textContent = t || ""; msg.className = "small " + (bad ? "neg" : "pos"); };
        const option = (p) => { let o = sel.querySelector('option[value="' + p.id + '"]'); if (!o) { o = el("option", p.title); o.value = p.id; o.dataset.company = p.company_id; sel.append(o); } return o; };
        async function load() {
          rows.textContent = ""; if (!co.value) { say("Choose the company first.", true); return; }
          document.getElementById("posCompany").textContent = "Company: " + co.selectedOptions[0].textContent;
          const j = await call({ op: "list", company_id: co.value }); if (!j.ok) { say(j.message, true); return; }
          j.positions.forEach((p) => {
            const tr = document.createElement("tr");
            const name = el("td"); name.append(el("span", p.title)); tr.append(name, el("td", p.code, "mono"), el("td", p.is_active ? "Active" : "Inactive"));
            const act = el("td", null, "actions");
            const ren = el("button", "Rename", "btn btn--ghost btn--sm"); ren.type = "button";
            ren.onclick = async () => { const t = prompt("New name for " + p.title, p.title); if (!t || t.trim() === p.title) return; const r = await call({ op: "rename", id: p.id, title: t.trim() }); say(r.message, !r.ok); if (r.ok) { const o = sel.querySelector('option[value="' + p.id + '"]'); if (o) o.textContent = t.trim(); load(); } };
            const del = el("button", p.is_active ? (p.used ? "Deactivate" : "Delete") : "Restore", "btn btn--ghost btn--sm"); del.type = "button";
            del.onclick = async () => {
              if (p.is_active && !confirm((p.used ? "Deactivate " : "Delete ") + p.title + "?")) return;
              const r = await call({ op: p.is_active ? "delete" : "restore", id: p.id }); say(r.message, !r.ok);
              if (r.ok && r.deleted) { const o = sel.querySelector('option[value="' + p.id + '"]'); if (o && !o.selected) o.remove(); }
              if (r.ok && !p.is_active) option({ id: p.id, title: p.title, company_id: co.value });
              load();
            };
            act.append(ren, del); tr.append(act); rows.append(tr);
          });
        }
        document.getElementById("posManage").addEventListener("click", () => { say(""); dlg.showModal(); load(); title.focus(); });
        document.getElementById("posClose").addEventListener("click", () => dlg.close());
        document.getElementById("posAdd").addEventListener("click", async () => {
          if (!co.value) { say("Choose the company first.", true); return; }
          const j = await call({ op: "create", company_id: co.value, title: title.value.trim(), code: code.value.trim(), department_id: dept ? dept.value : "" });
          say(j.message, !j.ok); if (!j.ok) return;
          const o = option(j.position); o.selected = true; sel.dispatchEvent(new Event("change", { bubbles: true }));
          title.value = ""; code.value = ""; load();
        });
      });
      </script>
      <?php endif; ?>
      <fieldset class="panel form-section">
        <legend>Employment</legend>
        <div class="form-grid form-grid--3">
          <div class="field">
            <span class="field__label" id="posLabel">Position<?php if (user_can('jd.manage')): ?> <button type="button" class="link-btn" id="posManage" data-no-icon>+ Add / manage</button><?php endif; ?></span>
            <select class="input js-company-filter" name="position_id" id="posSelect" aria-labelledby="posLabel"<?= aria_err($err, 'position_id') ?>><?= company_options($lookups['positions'], $v['position_id']) ?></select>
            <?= field_error($err, 'position_id') ?>
          </div>
          <label class="field">
            <span class="field__label">Department</span>
            <select class="input js-company-filter" name="org_unit_id"<?= aria_err($err, 'org_unit_id') ?>><?= company_options($lookups['departments'], $v['org_unit_id']) ?></select>
            <?= field_error($err, 'org_unit_id') ?>
          </label>
          <label class="field">
            <span class="field__label">Branch</span>
            <select class="input js-company-filter" name="branch_id"<?= aria_err($err, 'branch_id') ?>><?= company_options($lookups['branches'], $v['branch_id']) ?></select>
            <?= field_error($err, 'branch_id') ?>
          </label>
          <label class="field">
            <span class="field__label">Immediate supervisor</span>
            <select class="input js-company-filter" name="supervisor_id"<?= aria_err($err, 'supervisor_id') ?>>
              <?= company_options(array_values(array_filter($lookups['supervisors'], fn ($s) => !$isEdit || (int) $s['id'] !== (int) $v['id'])), $v['supervisor_id']) ?>
            </select>
            <?= field_error($err, 'supervisor_id') ?>
          </label>
          <label class="field">
            <span class="field__label">Work location</span>
            <select class="input js-company-filter" name="work_location_id"<?= aria_err($err, 'work_location_id') ?>><?= company_options($lookups['work_locations'], $v['work_location_id']) ?></select>
            <span class="field__hint">Used for the clock-in geofence.</span>
            <?= field_error($err, 'work_location_id') ?>
          </label>
          <label class="field">
            <span class="field__label">Cost center</span>
            <select class="input js-company-filter" name="cost_center_id"<?= aria_err($err, 'cost_center_id') ?>><?= company_options($lookups['cost_centers'], $v['cost_center_id']) ?></select>
            <?= field_error($err, 'cost_center_id') ?>
          </label>
          <label class="field">
            <span class="field__label">Employment type <span class="req">*</span></span>
            <select class="input" name="employment_type" id="employment_type"<?= aria_err($err, 'employment_type') ?>><?= options(employment_type_names(null, true) + array_intersect_key(employment_type_names(), [$v['employment_type'] => 1]), $v['employment_type']) ?></select>
            <?= field_error($err, 'employment_type') ?>
          </label>
          <label class="field">
            <span class="field__label">Status <span class="req">*</span></span>
            <select class="input" name="employment_status" id="employment_status"<?= aria_err($err, 'employment_status') ?>><?= options(EMPLOYMENT_STATUSES, $v['employment_status']) ?></select>
            <?= field_error($err, 'employment_status') ?>
          </label>
          <label class="field">
            <span class="field__label">Date hired <span class="req">*</span></span>
            <input class="input" type="date" name="date_hired" id="date_hired" value="<?= e((string) $v['date_hired']) ?>" required<?= aria_err($err, 'date_hired') ?>>
            <?= field_error($err, 'date_hired') ?>
          </label>
          <label class="field">
            <span class="field__label">Probation end date</span>
            <input class="input" type="date" name="probation_end_date" id="probation_end_date" value="<?= e((string) $v['probation_end_date']) ?>"<?= aria_err($err, 'probation_end_date') ?>>
            <span class="field__hint">Left blank for probationary: set to 6 months after hiring.</span>
            <?= field_error($err, 'probation_end_date') ?>
          </label>
          <label class="field">
            <span class="field__label">Regularization date</span>
            <input class="input" type="date" name="regularization_date" value="<?= e((string) $v['regularization_date']) ?>"<?= aria_err($err, 'regularization_date') ?>>
            <?= field_error($err, 'regularization_date') ?>
          </label>
          <label class="field" id="separation_field">
            <span class="field__label">Separation date</span>
            <input class="input" type="date" name="separation_date" value="<?= e((string) $v['separation_date']) ?>"<?= aria_err($err, 'separation_date') ?>>
            <?= field_error($err, 'separation_date') ?>
          </label>
          <label class="check field--wide">
            <input type="checkbox" name="is_senior_staff" value="1"<?= !empty($v['is_senior_staff']) ? ' checked' : '' ?>>
            Senior staff (used for cash advance rules)
          </label>
        </div>
      </fieldset>

      <fieldset class="panel form-section consent-section">
        <legend>Biometric consent</legend>
        <?php if ($consent): ?>
          <p class="consent-on">Signed consent on file since <?= e(date('F j, Y', strtotime($consent['consented_at']))) ?> (version <?= e($consent['consent_version']) ?>).
            <?php if ($consent['signed_file_path']): ?><a href="private_file.php?consent=<?= (int) $consent['id'] ?>" target="_blank" rel="noopener">View signed form</a><?php endif; ?></p>
          <label class="check check--danger">
            <input type="checkbox" name="revoke_consent" value="1"<?= !empty($v['revoke_consent']) ? ' checked' : '' ?>>
            Employee withdrew consent. Revoke it and turn off face clock-in.
          </label>
        <?php else: ?>
          <p class="muted">Face enrollment needs the employee's signed biometric consent form (Data Privacy Act).</p>
          <label class="check">
            <input type="checkbox" name="consent_received" id="consent_received" value="1"<?= !empty($v['consent_received']) ? ' checked' : '' ?>>
            I received the employee's signed biometric consent form
          </label>
          <div class="form-grid consent-fields" id="consent_fields">
            <label class="field">
              <span class="field__label">Date signed</span>
              <input class="input" type="date" name="consent_date" value="<?= e((string) ($v['consent_date'] ?? date('Y-m-d'))) ?>" max="<?= date('Y-m-d') ?>"<?= aria_err($err, 'consent_date') ?>>
              <?= field_error($err, 'consent_date') ?>
            </label>
            <label class="field">
              <span class="field__label">Signed form (optional)</span>
              <input class="input" type="file" name="consent_file" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png"<?= aria_err($err, 'consent_file') ?>>
              <span class="field__hint">PDF, JPG or PNG, up to 5 MB. Choose the file again if the form shows an error.</span>
              <?= field_error($err, 'consent_file') ?>
            </label>
          </div>
        <?php endif; ?>
      </fieldset>

        <?php if ($canComp): ?><div class="panel-next"><button type="button" class="btn btn--ghost" data-go-tab="salary">Next: Salary Rate</button></div><?php endif; ?>
      </div>

      <?php if ($canComp): ?>
      <div class="tabpanel" role="tabpanel" id="panel-salary" aria-labelledby="tab-salary">
        <?php render_salary_panel($comp, $err, $isEdit); ?>
        <div class="panel-next"><button type="button" class="btn btn--ghost" data-go-tab="allowances">Next: Allowances</button></div>
      </div>
      <div class="tabpanel" role="tabpanel" id="panel-allowances" aria-labelledby="tab-allowances">
        <?php render_allowances_panel($comp, $err); ?>
        <div class="panel-next"><button type="button" class="btn btn--ghost" data-go-tab="deductions">Next: Deductions</button></div>
      </div>
      <div class="tabpanel" role="tabpanel" id="panel-deductions" aria-labelledby="tab-deductions">
        <?php render_deductions_panel($comp, $err); ?>
      </div>
      <?php endif; ?>

      <div class="form-actions">
        <a class="btn btn--ghost" href="<?= $isEdit ? 'register_employee.php?action=view&id=' . (int) $v['id'] : 'register_employee.php' ?>">Cancel</a>
        <?php if ($isEdit): ?>
          <button class="btn btn--primary" type="submit">Save changes</button>
        <?php else: ?>
          <button class="btn btn--primary" type="submit" id="submit_btn" data-with-consent="Register and enroll face" data-without-consent="Register employee">Register employee</button>
        <?php endif; ?>
      </div>
    </form>
    <?php
    layout_end(['assets/employees.js']);
    exit;
}

// ---------- VIEW ----------
if ($action === 'view') {
    $id = (int) ($_GET['id'] ?? 0);
    $emp = find_employee($id, true);
    if (!$emp) {
        flash('bad', 'That employee was not found.');
        redirect('register_employee.php');
    }
    $consent = active_consent($id);

    // Face status
    $stmt = $db->prepare('SELECT MAX(created_at) FROM face_templates WHERE employee_id = ? AND is_active = 1');
    $stmt->bind_param('i', $id); $stmt->execute();
    $templateAt = $stmt->get_result()->fetch_row()[0]; $stmt->close();

    $cat = FACE_DOC_CATEGORY;
    $stmt = $db->prepare("SELECT d.id, d.title, d.status, d.created_at, d.remarks FROM employee_documents d
                          JOIN document_categories dc ON dc.id = d.category_id
                          WHERE d.employee_id = ? AND dc.name = ? AND d.deleted_at IS NULL
                          ORDER BY d.created_at DESC, d.id ASC LIMIT 10");
    $stmt->bind_param('is', $id, $cat); $stmt->execute();
    $facePhotos = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
    // keep only the latest batch
    if ($facePhotos) {
        $batchOf = fn ($d) => json_decode((string) $d['remarks'], true)['batch'] ?? '';
        $latest = $batchOf($facePhotos[0]);
        $facePhotos = array_values(array_filter($facePhotos, fn ($d) => $batchOf($d) === $latest));
        usort($facePhotos, fn ($a, $b) => (json_decode((string) $a['remarks'], true)['pose_order'] ?? 0) <=> (json_decode((string) $b['remarks'], true)['pose_order'] ?? 0));
    }
    if ($templateAt)      { $faceStatus = ['enrolled', 'Enrolled', 'Face clock-in is active.']; }
    elseif ($facePhotos)  { $faceStatus = ['processing', 'Processing', 'Photos saved ' . date('M j, Y', strtotime($facePhotos[0]['created_at'])) . '. Waiting for the face service.']; }
    elseif ($consent)     { $faceStatus = ['ready', 'Ready to enroll', 'Consent is signed. Take their face photos.']; }
    else                  { $faceStatus = ['consent', 'Needs consent', 'Record the signed biometric consent first.']; }

    $stmt = $db->prepare('SELECT movement_type, effective_date, reason FROM employee_movements WHERE employee_id = ? ORDER BY effective_date DESC, id DESC');
    $stmt->bind_param('i', $id); $stmt->execute();
    $movements = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();

    $d = fn ($v) => $v ? date('M j, Y', strtotime($v)) : '—';
    $t = fn ($v) => ($v === null || $v === '') ? '—' : $v;
    $isDeleted = (bool) $emp['deleted_at'];

    $master = $isDeleted ? null : profile_load($id);
    $family = $master ? profile_family($id) : [];
    $emergency = array_values(array_filter($family, fn ($f) => (int) $f['is_emergency_contact']));
    $govIds = $master ? $db->query("SELECT id_type, id_number FROM employee_government_ids WHERE employee_id = $id")->fetch_all(MYSQLI_ASSOC) : [];
    $payroll = $master ? (array_values(array_filter(profile_banks($id), fn ($b) => (int) $b['is_payroll'] && $b['status'] !== 'closed'))[0] ?? null) : null;

    layout_start($emp['first_name'] . ' ' . $emp['last_name'], 'employees');
    if ($master) profile_header($master, 'overview');
    ?>
    <section class="<?= $master ? 'profile-actions' : 'page-head' ?>">
      <?php if (!$master): ?>
      <div>
        <p class="crumbs"><a href="register_employee.php">Employees</a> / <?= e($emp['employee_no']) ?></p>
        <h1><?= e(full_name($emp)) ?></h1>
        <p class="muted"><?= e($emp['position_name'] ?? 'No position') ?> · <?= e($emp['department_name'] ?? 'No department') ?> · <?= e($emp['branch_name'] ?? 'No branch') ?></p>
      </div>
      <?php endif; ?>
      <div class="head-actions">
        <?php if ($isDeleted): ?>
          <?php if (user_can('employees.delete')): ?>
          <form method="post" action="register_employee.php" class="inline-form">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="op" value="restore"><input type="hidden" name="id" value="<?= $id ?>">
            <button class="btn btn--primary" type="submit">Restore employee</button>
          </form>
          <?php endif; ?>
        <?php else: ?>
          <?php if (user_can('face.enroll') && $consent): ?>
            <a class="btn btn--primary" href="enroll.php?employee=<?= $id ?>"><?= $faceStatus[0] === 'ready' ? 'Enroll face' : 'Update face photos' ?></a>
          <?php endif; ?>
          <?php if (user_can('employees.update')): ?><a class="btn btn--ghost" href="register_employee.php?action=edit&id=<?= $id ?>">Edit</a><?php endif; ?>
          <?php if (user_can('employees.delete')): ?>
          <form method="post" action="register_employee.php" class="inline-form js-confirm" data-confirm="Delete <?= e($emp['first_name'] . ' ' . $emp['last_name']) ?>? You can restore them later.">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="op" value="delete"><input type="hidden" name="id" value="<?= $id ?>">
            <button class="btn btn--danger" type="submit">Delete</button>
          </form>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    </section>

    <?php if ($isDeleted): ?>
      <div class="alert alert--bad">This employee was deleted on <?= e($d($emp['deleted_at'])) ?>. Restore them to edit or enroll.</div>
    <?php endif; ?>

    <div class="detail-grid">
      <section class="panel face-panel">
        <div class="panel__head">
          <h2>Face enrollment</h2>
          <span class="chip chip--<?= $faceStatus[0] ?>"><?= e($faceStatus[1]) ?></span>
        </div>
        <p class="muted"><?= e($faceStatus[2]) ?></p>
        <?php if ($facePhotos): ?>
          <ul class="thumbs">
            <?php foreach ($facePhotos as $ph): ?>
              <li><img src="private_file.php?doc=<?= (int) $ph['id'] ?>" alt="<?= e($ph['title']) ?>" loading="lazy"><span><?= e(str_replace('Face enrollment: ', '', $ph['title'])) ?></span></li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
        <dl class="facts">
          <div><dt>Biometric consent</dt><dd><?= $consent ? 'Signed ' . e($d($consent['consented_at'])) : 'Not on file' ?>
            <?php if ($consent && $consent['signed_file_path']): ?> · <a href="private_file.php?consent=<?= (int) $consent['id'] ?>" target="_blank" rel="noopener">View form</a><?php endif; ?></dd></div>
        </dl>
        <?php if (!$consent && !$isDeleted && user_can('employees.update')): ?>
          <p><a href="register_employee.php?action=edit&id=<?= $id ?>#consent_received">Record signed consent</a></p>
        <?php endif; ?>
      </section>

      <section class="panel">
        <h2>Employment</h2>
        <dl class="facts">
          <div><dt>Employee no.</dt><dd><?= e($emp['employee_no']) ?></dd></div>
          <div><dt>Company</dt><dd><?= e($emp['company_name']) ?></dd></div>
          <div><dt>Type</dt><dd><?= e(employment_type_names()[$emp['employment_type']] ?? $emp['employment_type']) ?></dd></div>
          <div><dt>Status</dt><dd><span class="chip chip--st-<?= e($emp['employment_status']) ?>"><?= e(EMPLOYMENT_STATUSES[$emp['employment_status']] ?? $emp['employment_status']) ?></span></dd></div>
          <div><dt>Date hired</dt><dd><?= e($d($emp['date_hired'])) ?></dd></div>
          <?php if ($emp['probation_end_date']): ?><div><dt>Probation ends</dt><dd><?= e($d($emp['probation_end_date'])) ?></dd></div><?php endif; ?>
          <?php if ($emp['regularization_date']): ?><div><dt>Regularized</dt><dd><?= e($d($emp['regularization_date'])) ?></dd></div><?php endif; ?>
          <?php if ($emp['separation_date']): ?><div><dt>Separated</dt><dd><?= e($d($emp['separation_date'])) ?></dd></div><?php endif; ?>
          <div><dt>Supervisor</dt><dd><?= e($t($emp['supervisor_name'])) ?></dd></div>
          <div><dt>Work location</dt><dd><?= e($t($emp['work_location_name'])) ?></dd></div>
          <div><dt>Cost center</dt><dd><?= e($t($emp['cost_center_name'])) ?></dd></div>
          <div><dt>Senior staff</dt><dd><?= $emp['is_senior_staff'] ? 'Yes' : 'No' ?></dd></div>
        </dl>
      </section>

      <section class="panel">
        <h2>Personal and contact</h2>
        <dl class="facts">
          <div><dt>Preferred name</dt><dd><?= e($t($emp['preferred_name'])) ?></dd></div>
          <div><dt>Birth date</dt><dd><?= e($d($emp['birth_date'])) ?><?= $emp['birth_date'] ? ' (' . (new DateTime($emp['birth_date']))->diff(new DateTime())->y . ')' : '' ?></dd></div>
          <div><dt>Sex</dt><dd><?= e(SEX_OPTIONS[$emp['sex'] ?? ''] ?? '—') ?></dd></div>
          <div><dt>Civil status</dt><dd><?= e(CIVIL_STATUSES[$emp['civil_status'] ?? ''] ?? '—') ?></dd></div>
          <div><dt>Nationality</dt><dd><?= e($t($emp['nationality'])) ?></dd></div>
          <div><dt>Mobile</dt><dd><?= e($t($emp['mobile_no'])) ?></dd></div>
          <div><dt>Email</dt><dd><?= e($t($emp['email'])) ?></dd></div>
          <div><dt>Present address</dt><dd class="wrap"><?= e($t($emp['present_address'])) ?></dd></div>
          <div><dt>Permanent address</dt><dd class="wrap"><?= e($t($emp['permanent_address'])) ?></dd></div>
          <div><dt>Emergency contact</dt><dd><?php if ($emergency): foreach ($emergency as $f): ?><?= e($f['full_name']) ?> (<?= e(strtolower(FAMILY_RELATIONSHIPS[$f['relationship']] ?? $f['relationship'])) ?>) · <?= e((string) $f['contact_number']) ?><br><?php endforeach; else: ?>—<?php endif; ?>
            <?php if ($master): ?><a class="small" href="employee_profile.php?id=<?= $id ?>&amp;tab=family"><?= $emergency ? 'Family &amp; dependents' : 'Add an emergency contact' ?></a><?php endif; ?></dd></div>
        </dl>
      </section>

      <?php if ($master): ?>
      <section class="panel">
        <h2>Government IDs &amp; banking</h2>
        <dl class="facts">
          <?php foreach (['tin' => 'TIN', 'sss' => 'SSS', 'philhealth' => 'PhilHealth', 'pagibig' => 'Pag-IBIG'] as $k => $l):
              $g = array_values(array_filter($govIds, fn ($x) => $x['id_type'] === $k))[0] ?? null; ?>
            <div><dt><?= $l ?></dt><dd class="mono"><?= $g ? e(mask_value(dec_value($g['id_number']))) : '<span class="neg">Missing</span>' ?></dd></div>
          <?php endforeach; ?>
          <?php $others = count(array_filter($govIds, fn ($x) => !in_array($x['id_type'], ['tin', 'sss', 'philhealth', 'pagibig'], true))); ?>
          <?php if ($others): ?><div><dt>Other IDs</dt><dd><?= $others ?></dd></div><?php endif; ?>
          <div><dt>Payroll account</dt><dd><?= $payroll ? e($payroll['bank_name']) . ' · <span class="mono">' . e(mask_value($payroll['account_number'])) . '</span> · ' . e(BANK_STATUSES[$payroll['status']] ?? $payroll['status']) : '<span class="neg">None</span>' ?></dd></div>
        </dl>
        <p class="small"><?php if (user_can('documents.manage')): ?><a href="employee_ids.php?employee=<?= $id ?>">Government IDs</a> · <?php endif; ?><a href="employee_profile.php?id=<?= $id ?>&amp;tab=bank">Banking</a></p>
      </section>
      <?php endif; ?>

      <section class="panel">
        <h2>Job history</h2>
        <?php if (!$movements): ?>
          <p class="muted">No movements recorded.</p>
        <?php else: ?>
          <ol class="timeline">
            <?php foreach ($movements as $m): ?>
              <li><time><?= e($d($m['effective_date'])) ?></time> <?= e(ucwords(str_replace('_', ' ', $m['movement_type']))) ?><?= $m['reason'] ? ' · <span class="muted">' . e($m['reason']) . '</span>' : '' ?></li>
            <?php endforeach; ?>
          </ol>
        <?php endif; ?>
      </section>
      <?php render_records_panel($emp); ?>
      <?php if (user_can('users.manage')) render_account_panel($emp, $isDeleted); ?>
    </div>
    <?php if ($canComp): ?>
      <div class="section-title-row"><h2 class="section-title">Compensation</h2>
        <?php if (user_can('salary.request') && !$isDeleted): ?><a class="btn btn--ghost btn--sm" href="salary_adjustments.php?action=new&amp;employee=<?= $id ?>" data-no-icon><?= icon('plus') ?>Salary adjustment</a><?php endif; ?>
        <?php if (user_can('salary.view')): ?><a class="btn btn--ghost btn--sm" href="salary_adjustments.php?tab=history&amp;employee=<?= $id ?>" data-no-icon><?= icon('history') ?>Salary history</a><?php endif; ?></div>
      <div class="detail-grid detail-grid--3">
        <?php render_compensation_summary($id, user_can('employees.update') && !$isDeleted); ?>
      </div>
    <?php endif; ?>
    <?php
    layout_end(['assets/employees.js']);
    exit;
}

// ---------- LIST (tabs: List · Summary · Dashboard) ----------
require_once __DIR__ . '/includes/employee_insights.php';
$tab = in_array($_GET['tab'] ?? '', ['summary', 'dashboard'], true) ? (string) $_GET['tab'] : 'list';
const PER_PAGE_CHOICES = [10, 25, 50, 100];
$per = in_array((int) ($_GET['per'] ?? 10), PER_PAGE_CHOICES, true) ? (int) ($_GET['per'] ?? 10) : 10;   // rows per page, default 10
$q = trim((string) ($_GET['q'] ?? ''));
$status = (string) ($_GET['status'] ?? '');
$validStatus = array_merge(array_keys(EMPLOYMENT_STATUSES), ['deleted', 'current', 'all']);   // current = active and on leave; all = every status (also with Type / Position)
if (!in_array($status, $validStatus, true)) $status = '';
$page = max(1, (int) ($_GET['page'] ?? 1));

$where = [company_filter('e.company_id')];
$types = '';
$params = [];
if ($status === 'deleted') {
    $where[] = 'e.deleted_at IS NOT NULL';
} else {
    $where[] = 'e.deleted_at IS NULL';
    if ($status === 'current') $where[] = "e.employment_status IN ('active','on_leave')";
    elseif ($status === 'all') { /* every status */ }
    elseif ($status !== '') { $where[] = 'e.employment_status = ?'; $types .= 's'; $params[] = $status; }
}
// Employment type filter (?type=probationary …), checked against the known codes
$etype = (string) ($_GET['type'] ?? '');
if ($etype !== '' && preg_match('/^[a-z_]{2,40}$/', $etype) && db_value('SELECT 1 FROM employees WHERE employment_type = ? LIMIT 1', [$etype])) {
    $where[] = 'e.employment_type = ?'; $types .= 's'; $params[] = $etype;
    if ($status === '') { $where[] = "e.employment_status IN ('active','on_leave')"; }
} else {
    $etype = '';
}
// Branch filter (?branch=ID, or ?branch=none for employees without a branch) — only branches this user may see
// Branch filter shows active branches only (Dec 21, 2026: inactive branches are not listed)
$branchList = db_rows("SELECT o.id, o.name, c.name AS company_name FROM org_units o JOIN companies c ON c.id = o.company_id
                       WHERE o.unit_type IN ('branch','property','business_unit') AND o.is_active = 1 AND " . company_filter('o.company_id') . "
                       ORDER BY c.name, o.name");
$branchNames = array_column($branchList, 'name', 'id');
$multiCompany = count(array_unique(array_column($branchList, 'company_name'))) > 1;
$branch = (string) ($_GET['branch'] ?? '');
// A link from the Summary tab may name a branch that is no longer active (its employees are still counted there):
// it is accepted as a filter and shown only while selected, never offered in the list of branches.
if ($branch !== '' && ctype_digit($branch) && !isset($branchNames[(int) $branch])) {
    $old = db_row("SELECT o.id, o.name, c.name AS company_name FROM org_units o JOIN companies c ON c.id = o.company_id
                   WHERE o.id = ? AND o.unit_type IN ('branch','property','business_unit') AND " . company_filter('o.company_id'), [(int) $branch]);
    if ($old) { $branchNames[(int) $old['id']] = $old['name']; $branchSelectedOld = $old; }
}
if ($branch === 'none') {
    $where[] = 'e.branch_id IS NULL';
} elseif ($branch !== '' && ctype_digit($branch) && isset($branchNames[(int) $branch])) {
    $where[] = 'e.branch_id = ?'; $types .= 'i'; $params[] = (int) $branch;
} else {
    $branch = '';
}
// Identification (face recognition) status — the same order of checks as the Face column:
// Enrolled → Processing (photos waiting) → Ready (consent, no photos yet) → Needs consent
$cat = FACE_DOC_CATEGORY;
$faceSql = [
    'tpl'     => 'EXISTS (SELECT 1 FROM face_templates t WHERE t.employee_id = e.id AND t.is_active = 1)',
    'photos'  => "EXISTS (SELECT 1 FROM employee_documents dd JOIN document_categories dc ON dc.id = dd.category_id
                   WHERE dd.employee_id = e.id AND dc.name = ? AND dd.status = 'for_verification' AND dd.deleted_at IS NULL)",
    'consent' => 'EXISTS (SELECT 1 FROM biometric_consents c WHERE c.employee_id = e.id AND c.consented = 1 AND c.revoked_at IS NULL)',
];
const FACE_FILTERS = ['enrolled' => 'Enrolled', 'processing' => 'Processing', 'ready' => 'Ready to enroll', 'consent' => 'Needs consent'];
$face = (string) ($_GET['face'] ?? '');
if (!isset(FACE_FILTERS[$face])) $face = '';
// Position filter (?position=ID or none) — used by the links in the Summary tab
$position = (string) ($_GET['position'] ?? '');
$positionName = null;
if ($position === 'none') {
    $where[] = 'e.position_id IS NULL'; $positionName = 'No position';
} elseif ($position !== '' && ctype_digit($position) && ($positionName = db_value('SELECT title FROM positions WHERE id = ? AND ' . company_filter('company_id'), [(int) $position]))) {
    $where[] = 'e.position_id = ?'; $types .= 'i'; $params[] = (int) $position;
} else {
    $position = ''; $positionName = null;
}
// like the Type filter: a position shows current employees (active, on leave) unless a status is chosen
if ($position !== '' && $status === '' && $etype === '') $where[] = "e.employment_status IN ('active','on_leave')";

// Summary and Dashboard tabs (read-only; follow the Branch filter)
if ($tab !== 'list') {
    require __DIR__ . '/includes/employee_tabs.php';
    exit;
}
if ($q !== '') {
    $where[] = "(CONCAT(e.first_name, ' ', e.last_name) LIKE ? OR CONCAT(e.last_name, ', ', e.first_name) LIKE ? OR e.employee_no LIKE ? OR e.email LIKE ?)";
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
    $types .= 'ssss';
    array_push($params, $like, $like, $like, $like);
}
// Identification summary: how many of the listed employees are in each face status (all other filters applied)
$baseWhere = implode(' AND ', $where);
$stmt = $db->prepare("SELECT SUM(x.tpl) AS enrolled, SUM(NOT x.tpl AND x.photos) AS processing,
                             SUM(NOT x.tpl AND NOT x.photos AND x.consent) AS ready, SUM(NOT x.tpl AND NOT x.photos AND NOT x.consent) AS consent
                      FROM (SELECT {$faceSql['tpl']} AS tpl, {$faceSql['photos']} AS photos, {$faceSql['consent']} AS consent
                            FROM employees e WHERE $baseWhere) x");
$stmt->bind_param('s' . $types, ...array_merge([$cat], $params));
$stmt->execute();
$faceCounts = array_map('intval', $stmt->get_result()->fetch_assoc() ?: []);
$stmt->close();

if ($face === 'enrolled')       { $where[] = $faceSql['tpl']; }
elseif ($face === 'processing') { $where[] = "NOT {$faceSql['tpl']} AND {$faceSql['photos']}"; $types .= 's'; $params[] = $cat; }
elseif ($face === 'ready')      { $where[] = "NOT {$faceSql['tpl']} AND NOT {$faceSql['photos']} AND {$faceSql['consent']}"; $types .= 's'; $params[] = $cat; }
elseif ($face === 'consent')    { $where[] = "NOT {$faceSql['tpl']} AND NOT {$faceSql['photos']} AND NOT {$faceSql['consent']}"; $types .= 's'; $params[] = $cat; }
$whereSql = implode(' AND ', $where);

$stmt = $db->prepare("SELECT COUNT(*) FROM employees e WHERE $whereSql");
if ($types) $stmt->bind_param($types, ...$params);
$stmt->execute();
$total = (int) $stmt->get_result()->fetch_row()[0];
$stmt->close();
$pages = max(1, (int) ceil($total / $per));
$page = min($page, $pages);
$offset = ($page - 1) * $per;

$stmt = $db->prepare("
    SELECT e.id, e.employee_no, e.first_name, e.last_name, e.employment_type, e.employment_status, e.deleted_at,
           p.title AS position, d.name AS department, b.name AS branch, e.branch_id,
           (SELECT 1 FROM face_templates t WHERE t.employee_id = e.id AND t.is_active = 1 LIMIT 1) AS has_template,
           (SELECT 1 FROM employee_documents dd JOIN document_categories dc ON dc.id = dd.category_id
             WHERE dd.employee_id = e.id AND dc.name = ? AND dd.status = 'for_verification' AND dd.deleted_at IS NULL LIMIT 1) AS has_photos,
           (SELECT 1 FROM biometric_consents c WHERE c.employee_id = e.id AND c.consented = 1 AND c.revoked_at IS NULL LIMIT 1) AS has_consent
    FROM employees e
    LEFT JOIN positions p ON p.id = e.position_id
    LEFT JOIN org_units d ON d.id = e.org_unit_id
    LEFT JOIN org_units b ON b.id = e.branch_id
    WHERE $whereSql
    ORDER BY e.last_name, e.first_name
    LIMIT " . $per . " OFFSET $offset");
$allTypes = 's' . $types;
$allParams = array_merge([$cat], $params);
$stmt->bind_param($allTypes, ...$allParams);
$stmt->execute();
$list = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$qs = fn (array $over) => 'register_employee.php?' . http_build_query(array_filter(array_merge(['q' => $q, 'status' => $status, 'type' => $etype, 'branch' => $branch, 'face' => $face, 'position' => $position, 'per' => $per === 10 ? '' : $per, 'page' => $page], $over), fn ($v) => $v !== '' && $v !== null && $v !== 1));

layout_start('Employees', 'employees');
?>
<section class="page-head">
  <div>
    <h1>Employees</h1>
    <p class="muted"><?= $total ?> <?= $status === 'deleted' ? 'deleted' : ($status === 'current' ? 'current (active and on leave)' : ($status === 'all' ? '' : ($status ? strtolower(EMPLOYMENT_STATUSES[$status]) : ''))) ?> employee<?= $total === 1 ? '' : 's' ?><?= $branch === 'none' ? ' without a branch' : ($branch !== '' ? ' in ' . e($branchNames[(int) $branch]) : '') ?><?= $face !== '' ? ' · ' . e(strtolower(FACE_FILTERS[$face])) : '' ?><?= $q !== '' ? ' matching “' . e($q) . '”' : '' ?></p>
  </div>
  <?php if (user_can('employees.create')): ?>
    <a class="btn btn--primary" href="register_employee.php?action=create">Register employee</a>
  <?php endif; ?>
</section>
<?php emp_tabs_nav('list', $branch); ?>

<section class="panel">
  <form class="filters" method="get" action="register_employee.php" role="search">
    <label class="visually-hidden" for="q">Search</label>
    <input class="input" id="q" name="q" value="<?= e($q) ?>" placeholder="Search name, employee no., email">
    <label class="visually-hidden" for="status">Status</label>
    <select class="input" id="status" name="status" onchange="this.form.submit()">
      <option value="">All current</option>
      <?= options(['current' => 'Active & on leave'] + EMPLOYMENT_STATUSES + ['all' => 'All statuses', 'deleted' => 'Deleted'], $status) ?>
    </select>
    <label class="visually-hidden" for="branch">Branch</label>
    <select class="input" id="branch" name="branch" onchange="this.form.submit()">
      <option value="">All branches</option>
      <?php foreach ($branchList as $b): ?>
        <option value="<?= (int) $b['id'] ?>"<?= $branch === (string) $b['id'] ? ' selected' : '' ?>><?= e($b['name'] . ($multiCompany ? ' — ' . $b['company_name'] : '')) ?></option>
      <?php endforeach; ?>
      <?php if (!empty($branchSelectedOld)): ?><option value="<?= (int) $branchSelectedOld['id'] ?>" selected><?= e($branchSelectedOld['name']) ?></option><?php endif; ?>
      <option value="none"<?= $branch === 'none' ? ' selected' : '' ?>>No branch assigned</option>
    </select>
    <label class="visually-hidden" for="face">Identification</label>
    <select class="input" id="face" name="face" onchange="this.form.submit()">
      <option value="">All identification</option>
      <?= options(FACE_FILTERS, $face) ?>
    </select>
    <?php if ($etype !== ''): ?><input type="hidden" name="type" value="<?= e($etype) ?>"><?php endif; ?>
    <?php if ($position !== ''): ?><input type="hidden" name="position" value="<?= e($position) ?>"><?php endif; ?>
    <?php if ($per !== 10): ?><input type="hidden" name="per" value="<?= $per ?>"><?php endif; ?>
    <button class="btn btn--ghost btn--sm" type="submit">Search</button>
    <?php if ($q !== '' || $status !== '' || $branch !== '' || $face !== '' || $etype !== '' || $position !== ''): ?><a href="register_employee.php<?= $per !== 10 ? '?per=' . $per : '' ?>">Clear</a><?php endif; ?>
  </form>
  <?php if ($etype !== '' || $position !== ''): ?>
  <p class="emp-chips">
    <?php if ($etype !== ''): ?><a class="chip" href="<?= e($qs(['type' => '', 'page' => 1])) ?>" title="Remove this filter">Type: <?= e(employment_type_names()[$etype] ?? $etype) ?> ×</a><?php endif; ?>
    <?php if ($position !== ''): ?><a class="chip" href="<?= e($qs(['position' => '', 'page' => 1])) ?>" title="Remove this filter">Position: <?= e((string) $positionName) ?> ×</a><?php endif; ?>
  </p>
  <?php endif; ?>

  <?php // Identification control: face recognition status of the employees listed (other filters applied); click to filter ?>
  <nav class="id-summary" aria-label="Identification status">
    <span class="id-summary__label">Identification</span>
    <?php foreach (FACE_FILTERS as $fk => $fl): $on = $face === $fk; ?>
      <a class="id-summary__item chip chip--<?= $fk ?><?= $on ? ' is-on' : '' ?>" href="<?= e($qs(['face' => $on ? '' : $fk, 'page' => 1])) ?>"<?= $on ? ' aria-current="true" title="Show all again"' : '' ?>>
        <?= e($fl) ?> <strong><?= (int) ($faceCounts[$fk] ?? 0) ?></strong><?= $on ? ' <span aria-hidden="true">×</span>' : '' ?></a>
    <?php endforeach; ?>
  </nav>

  <?php if (!$list): ?>
    <?php $filtered = $q !== '' || $status !== '' || $branch !== '' || $face !== '' || $etype !== '' || $position !== ''; ?>
    <p class="empty"><?= $filtered ? 'No employees match these filters.' : 'No employees yet.' ?>
      <?php if (!$filtered && user_can('employees.create')): ?><br><a href="register_employee.php?action=create">Register the first employee</a><?php endif; ?></p>
  <?php else: ?>
  <div class="dt-bar">
    <form method="get" action="register_employee.php" class="dt-length">
      <?php foreach (['q' => $q, 'status' => $status, 'type' => $etype, 'branch' => $branch, 'face' => $face, 'position' => $position] as $hk => $hv): if ($hv === '') continue; ?>
        <input type="hidden" name="<?= $hk ?>" value="<?= e($hv) ?>">
      <?php endforeach; ?>
      <label>Show <select class="input input--sm" name="per" onchange="this.form.submit()" aria-label="Rows per page"><?php foreach (PER_PAGE_CHOICES as $c): ?><option value="<?= $c ?>"<?= $c === $per ? ' selected' : '' ?>><?= $c ?></option><?php endforeach; ?></select> rows</label>
      <noscript><button class="btn btn--ghost btn--sm" type="submit">Apply</button></noscript>
    </form>
    <span class="muted dt-info">Showing <?= $offset + 1 ?>–<?= $offset + count($list) ?> of <?= $total ?></span>
  </div>
  <div class="table-wrap">
    <table class="data">
      <thead><tr>
        <th scope="col">Employee</th><th scope="col" class="col-opt">Position</th><th scope="col" class="col-opt">Department</th><th scope="col">Branch</th>
        <th scope="col" class="col-opt">Type</th><th scope="col">Status</th><th scope="col">Identification</th>
        <th scope="col"><span class="visually-hidden">Actions</span></th>
      </tr></thead>
      <tbody>
      <?php foreach ($list as $r):
          if ($r['has_template'])     [$fk, $fl] = ['enrolled', 'Enrolled'];
          elseif ($r['has_photos'])   [$fk, $fl] = ['processing', 'Processing'];
          elseif ($r['has_consent'])  [$fk, $fl] = ['ready', 'Ready'];
          else                        [$fk, $fl] = ['consent', 'Needs consent'];
          $name = $r['last_name'] . ', ' . $r['first_name']; ?>
        <tr>
          <td><a class="emp-name" href="register_employee.php?action=view&id=<?= (int) $r['id'] ?>"><?= e($name) ?></a><span class="emp-no"><?= e($r['employee_no']) ?></span></td>
          <td class="col-opt"><?= e($r['position'] ?? '—') ?></td>
          <td class="col-opt"><?= e($r['department'] ?? '—') ?></td>
          <td><?php if ($r['branch'] !== null): ?><a class="branch-link" href="<?= e($qs(['branch' => (string) (int) $r['branch_id'], 'page' => 1])) ?>" title="Show only <?= e($r['branch']) ?>"><?= e($r['branch']) ?></a><?php else: ?><span class="muted">—</span><?php endif; ?></td>
          <td class="col-opt"><?= e(employment_type_names()[$r['employment_type']] ?? $r['employment_type']) ?></td>
          <td><?php if ($r['deleted_at']): ?><span class="chip chip--deleted">Deleted</span><?php else: ?><span class="chip chip--st-<?= e($r['employment_status']) ?>"><?= e(EMPLOYMENT_STATUSES[$r['employment_status']]) ?></span><?php endif; ?></td>
          <td><span class="chip chip--<?= $fk ?>"><?= $fl ?></span></td>
          <td class="actions">
            <?php if ($r['deleted_at']): ?>
              <?php if (user_can('employees.delete')): ?>
              <form method="post" action="register_employee.php" class="inline-form">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="op" value="restore"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                <button class="btn btn--ghost btn--sm" type="submit">Restore</button>
              </form>
              <?php endif; ?>
            <?php else: ?>
              <?php if (user_can('face.enroll') && $r['has_consent']): ?><a class="btn btn--ghost btn--sm" href="enroll.php?employee=<?= (int) $r['id'] ?>"><?= $fk === 'ready' ? 'Enroll' : 'Face' ?></a><?php endif; ?>
              <?php if (user_can('employees.update')): ?><a class="btn btn--ghost btn--sm" href="register_employee.php?action=edit&id=<?= (int) $r['id'] ?>">Edit</a><?php endif; ?>
              <?php if (user_can('employees.delete')): ?>
              <form method="post" action="register_employee.php" class="inline-form js-confirm" data-confirm="Delete <?= e($r['first_name'] . ' ' . $r['last_name']) ?>? You can restore them later.">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="op" value="delete"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                <button class="btn btn--danger-ghost btn--sm" type="submit" aria-label="Delete <?= e($r['first_name'] . ' ' . $r['last_name']) ?>">Delete</button>
              </form>
              <?php endif; ?>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php if ($pages > 1):
      $win = array_unique(array_merge([1, $pages], range(max(1, $page - 2), min($pages, $page + 2)))); sort($win); ?>
    <nav class="pager dt-pager" aria-label="Pages">
      <?php if ($page > 1): ?><a class="btn btn--ghost btn--sm" href="<?= e($qs(['page' => $page - 1])) ?>" aria-label="Previous page">Previous</a><?php endif; ?>
      <?php $prev = 0; foreach ($win as $pn): if ($pn - $prev > 1): ?><span class="muted">…</span><?php endif; $prev = $pn; ?>
        <?php if ($pn === $page): ?><span class="btn btn--sm dt-pager__on" aria-current="page"><?= $pn ?></span>
        <?php else: ?><a class="btn btn--ghost btn--sm" href="<?= e($qs(['page' => $pn])) ?>"><?= $pn ?></a><?php endif; ?>
      <?php endforeach; ?>
      <?php if ($page < $pages): ?><a class="btn btn--ghost btn--sm" href="<?= e($qs(['page' => $page + 1])) ?>" aria-label="Next page">Next</a><?php endif; ?>
    </nav>
  <?php endif; ?>
  <?php endif; ?>
</section>
<?php layout_end(['assets/employees.js']); ?>
