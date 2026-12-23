<?php
/**
 * First-run setup: creates the first administrator account, the standard
 * roles and permissions. Works ONLY while the users table is empty.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';

start_session();
$db = db();

$userCount = (int) $db->query('SELECT COUNT(*) FROM users')->fetch_row()[0];
if ($userCount > 0) {
    header('Location: login.php');
    exit;
}

$company = $db->query('SELECT id, name FROM companies ORDER BY id LIMIT 1')->fetch_assoc();

// Roles and what each may do (super_admin may do everything)
const SETUP_PERMISSIONS = APP_PERMISSIONS;
const SETUP_ROLES = [
    'super_admin' => [],
    'hr_head'     => ROLE_PERMISSIONS['hr_head'],
    'supervisor'  => ROLE_PERMISSIONS['supervisor'],
    'staff'       => ROLE_PERMISSIONS['staff'],
];

$errors = [];
$employeeNo = '';
$firstName = '';
$lastName = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $company) {
    $employeeNo = strtoupper(limit_text(trim((string) ($_POST['employee_no'] ?? '')), 30));
    $firstName  = limit_text(trim((string) ($_POST['first_name'] ?? '')), 100);
    $lastName   = limit_text(trim((string) ($_POST['last_name'] ?? '')), 100);
    $email      = strtolower(limit_text(trim((string) ($_POST['email'] ?? '')), 150));
    $password   = (string) ($_POST['password'] ?? '');
    $confirm    = (string) ($_POST['password_confirm'] ?? '');
    $companyId  = (int) $company['id'];

    // Is this Employee ID already an employee?
    $employee = null;
    if ($employeeNo !== '') {
        $stmt = $db->prepare('SELECT id, first_name, last_name, email, employment_status, deleted_at
                              FROM employees WHERE company_id = ? AND employee_no = ?');
        $stmt->bind_param('is', $companyId, $employeeNo);
        $stmt->execute();
        $employee = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    }
    if ($employee && $email === '' && $employee['email']) {
        $email = strtolower($employee['email']);   // use the email already on the employee record
    }

    if (!csrf_valid($_POST['csrf_token'] ?? null)) $errors[] = 'The form expired. Try again.';
    if ($employeeNo === '') $errors[] = 'Enter your Employee ID.';
    elseif (!preg_match('/^[A-Z0-9][A-Z0-9\-\/_.]*$/', $employeeNo)) $errors[] = 'Employee ID: use letters, numbers and dashes only.';
    if ($employee && ($employee['deleted_at'] !== null || in_array($employee['employment_status'], ['inactive', 'separated'], true))) {
        $errors[] = 'That employee is inactive, separated or deleted. Use an active employee.';
    }
    if (!$employee && $employeeNo !== '' && ($firstName === '' || $lastName === '')) {
        $errors[] = 'No employee has this ID yet. Enter your first and last name to create your employee record.';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Enter a valid email address (used for password resets).';
    if (strlen($password) < PASSWORD_MIN_LENGTH)     $errors[] = 'Use a password of at least ' . PASSWORD_MIN_LENGTH . ' characters.';
    if ($password !== $confirm)                      $errors[] = 'The two passwords do not match.';

    if (!$errors) {
        try {
            $db->begin_transaction();

            // Re-check inside the transaction so setup cannot run twice
            if ((int) $db->query('SELECT COUNT(*) FROM users FOR UPDATE')->fetch_row()[0] > 0) {
                throw new RuntimeException('An account already exists.');
            }

            // New Employee ID: create the administrator's own employee record
            if (!$employee) {
                $stmt = $db->prepare("INSERT INTO employees (company_id, employee_no, first_name, last_name, email,
                                         employment_type, employment_status, date_hired)
                                      VALUES (?, ?, ?, ?, ?, 'regular', 'active', CURDATE())");
                $stmt->bind_param('issss', $companyId, $employeeNo, $firstName, $lastName, $email);
                $stmt->execute();
                $employee = ['id' => (int) $db->insert_id, 'first_name' => $firstName, 'last_name' => $lastName];
                $stmt->close();
            }
            $employeeId = (int) $employee['id'];
            $name = trim($employee['first_name'] . ' ' . $employee['last_name']);

            $permIds = [];
            foreach (SETUP_PERMISSIONS as $perm => $module) {
                $stmt = $db->prepare('INSERT INTO permissions (name, module) VALUES (?, ?)
                                      ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)');
                $stmt->bind_param('ss', $perm, $module);
                $stmt->execute();
                $permIds[$perm] = (int) $db->insert_id;
                $stmt->close();
            }

            $roleIds = [];
            foreach (SETUP_ROLES as $role => $perms) {
                $stmt = $db->prepare('INSERT INTO roles (name) VALUES (?)
                                      ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)');
                $stmt->bind_param('s', $role);
                $stmt->execute();
                $roleIds[$role] = (int) $db->insert_id;
                $stmt->close();
                foreach ($perms as $perm) {
                    $stmt = $db->prepare('INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES (?, ?)');
                    $stmt->bind_param('ii', $roleIds[$role], $permIds[$perm]);
                    $stmt->execute();
                    $stmt->close();
                }
            }

            $hash = password_hash($password, PASSWORD_DEFAULT);
            $authority = 9;
            $stmt = $db->prepare('INSERT INTO users (employee_id, name, email, password, authority_level, is_active)
                                  VALUES (?, ?, ?, ?, ?, 1)');
            $stmt->bind_param('isssi', $employeeId, $name, $email, $hash, $authority);
            $stmt->execute();
            $userId = (int) $db->insert_id;
            $stmt->close();
            require_once __DIR__ . '/includes/password_policy.php';
            pp_password_set($userId, false);

            $stmt = $db->prepare('INSERT INTO user_roles (user_id, role_id, company_id) VALUES (?, ?, ?)');
            $stmt->bind_param('iii', $userId, $roleIds['super_admin'], $companyId);
            $stmt->execute();
            $stmt->close();

            audit($companyId, $userId, 'users', $userId, 'created',
                  ['role' => 'super_admin', 'employee_no' => $employeeNo], 'First administrator created by setup');
            $db->commit();

            login_user(['id' => $userId, 'employee_id' => $employeeId, 'name' => $name, 'email' => $email]);
            flash('ok', "Administrator account created. Next time, sign in with Employee ID $employeeNo.");
            header('Location: dashboard.php');
            exit;
        } catch (Throwable $ex) {
            try { $db->rollback(); } catch (Throwable $ignored) {}
            $errors[] = DEBUG ? 'Setup failed: ' . $ex->getMessage() : 'Setup failed.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Set up · HRIS Attendance</title>
  <link rel="icon" type="image/png" href="assets/brand/favicon.png"><link rel="apple-touch-icon" href="assets/brand/logo-round.png">
  <?= theme_head(false) ?>
</head>
<body>
  <main class="auth">
    <div class="auth__card">
      <div class="auth__brand"><span class="brand-mark" aria-hidden="true"></span>HRIS Attendance</div>
      <h1>Create the administrator</h1>

      <?php if (!$company): ?>
        <div class="alert alert--bad" role="alert">
          No company found in the database. Import <strong>database/02_sample_data.sql</strong>
          (or add your company to the <code>companies</code> table), then reload this page.
        </div>
      <?php else: ?>
        <?php foreach (take_flash() as $f): ?>
          <div class="alert alert--ok"><?= e($f['message']) ?></div>
        <?php endforeach; ?>
        <p class="auth__lead">This account can manage everything for <?= e($company['name']) ?>. This page only works once, while no accounts exist.</p>

        <?php if ($errors): ?>
          <div class="alert alert--bad" role="alert"><?= implode('<br>', array_map('e', $errors)) ?></div>
        <?php endif; ?>

        <form method="post" action="setup.php" novalidate>
          <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
          <label class="field">
            <span class="field__label">Your Employee ID</span>
            <input class="input input--id" name="employee_no" value="<?= e($employeeNo) ?>" placeholder="EMP-2026-0101"
                   maxlength="30" autocapitalize="characters" spellcheck="false" required autofocus>
            <span class="field__hint">You will sign in with this. If you are already in the employee list, use your number; otherwise enter a new one and your name below.</span>
          </label>
          <div class="field-row">
            <label class="field">
              <span class="field__label">First name</span>
              <input class="input" name="first_name" value="<?= e($firstName) ?>" autocomplete="given-name">
            </label>
            <label class="field">
              <span class="field__label">Last name</span>
              <input class="input" name="last_name" value="<?= e($lastName) ?>" autocomplete="family-name">
            </label>
          </div>
          <p class="field__hint setup-note">Name is only needed for a new Employee ID.</p>
          <label class="field">
            <span class="field__label">Email</span>
            <input class="input" type="email" name="email" value="<?= e($email) ?>" autocomplete="email">
            <span class="field__hint">For password resets. Leave blank to use the email on your employee record.</span>
          </label>
          <label class="field">
            <span class="field__label">Password</span>
            <input class="input" type="password" name="password" autocomplete="new-password" minlength="<?= PASSWORD_MIN_LENGTH ?>" required>
            <span class="field__hint">At least <?= PASSWORD_MIN_LENGTH ?> characters.</span>
          </label>
          <label class="field">
            <span class="field__label">Confirm password</span>
            <input class="input" type="password" name="password_confirm" autocomplete="new-password" required>
          </label>
          <button type="submit" class="btn btn--primary btn--block">Create account and sign in</button>
        </form>
      <?php endif; ?>
    </div>
  </main>
</body>
</html>
