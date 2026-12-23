<?php
/**
 * account_check.php — finds out why an account cannot sign in, and fixes it.
 *
 * Works ONLY from this computer (localhost) and only while ACCOUNT_RECOVERY is true
 * in includes/config.php. Set ACCOUNT_RECOVERY to false on a live server.
 *
 * Checks each user for: password stored as plain text, no linked Employee ID,
 * inactive account, inactive/separated/deleted employee, no role, sign-in lockout.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';

start_session();

if (!account_recovery_allowed()) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Account check is only available on the computer running the server (localhost),\n"
       . "and only while ACCOUNT_RECOVERY is true in includes/config.php.";
    exit;
}

$db = db();
$ip = $_SERVER['REMOTE_ADDR'] ?? '';
$errors = [];

/** Recent failed sign-ins from this computer (the lockout counter). */
function failed_attempts(string $ip): int
{
    $stmt = db()->prepare("SELECT COUNT(*) FROM audit_logs WHERE event = 'login_failed' AND ip_address = ?
                           AND created_at > NOW() - INTERVAL ? MINUTE");
    $m = LOGIN_LOCK_MINUTES;
    $stmt->bind_param('si', $ip, $m);
    $stmt->execute();
    $n = (int) $stmt->get_result()->fetch_row()[0];
    $stmt->close();
    return $n;
}

// ---------------- Apply a fix ----------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $userId     = (int) ($_POST['user_id'] ?? 0);
    $employeeNo = strtoupper(limit_text(trim((string) ($_POST['employee_no'] ?? '')), 30));
    $password   = (string) ($_POST['password'] ?? '');
    $confirm    = (string) ($_POST['password_confirm'] ?? '');
    $makeAdmin  = !empty($_POST['make_admin']);

    $stmt = $db->prepare('SELECT * FROM users WHERE id = ?');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $target = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $employee = null;
    if (!csrf_valid($_POST['csrf_token'] ?? null)) $errors[$userId][] = 'The form expired. Try again.';
    if (!$target) $errors[$userId][] = 'That account no longer exists.';

    if ($employeeNo === '') {
        $errors[$userId][] = 'Enter the Employee ID this account signs in with.';
    } else {
        $stmt = $db->prepare('SELECT id, company_id, first_name, last_name, employment_status, deleted_at
                              FROM employees WHERE employee_no = ?');
        $stmt->bind_param('s', $employeeNo);
        $stmt->execute();
        $found = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        if (!$found) {
            $errors[$userId][] = "No employee has the ID $employeeNo. Register them under Employees first, or use an existing ID.";
        } elseif (count($found) > 1) {
            $errors[$userId][] = "$employeeNo exists in more than one company. Give one of them a different number.";
        } else {
            $employee = $found[0];
            if ($employee['deleted_at'] !== null || in_array($employee['employment_status'], ['inactive', 'separated'], true)) {
                $errors[$userId][] = "$employeeNo is inactive, separated or deleted. Use an active employee.";
            }
            $stmt = $db->prepare('SELECT name FROM users WHERE employee_id = ? AND id <> ?');
            $stmt->bind_param('ii', $employee['id'], $userId);
            $stmt->execute();
            $other = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($other) $errors[$userId][] = "$employeeNo already signs in to another account ({$other['name']}).";
        }
    }

    $needsPassword = $target && !is_password_hash($target['password']);
    if ($password !== '' || $needsPassword) {
        if (strlen($password) < PASSWORD_MIN_LENGTH) $errors[$userId][] = 'Enter a new password of at least ' . PASSWORD_MIN_LENGTH . ' characters.';
        elseif ($password !== $confirm) $errors[$userId][] = 'The two passwords do not match.';
    }

    if (empty($errors[$userId])) {
        try {
            $db->begin_transaction();
            $employeeId = (int) $employee['id'];

            $stmt = $db->prepare('UPDATE users SET employee_id = ?, is_active = 1 WHERE id = ?');
            $stmt->bind_param('ii', $employeeId, $userId);
            $stmt->execute();
            $stmt->close();

            if ($password !== '') {
                $hash = password_hash($password, PASSWORD_DEFAULT);   // stored encrypted, never as plain text
                $stmt = $db->prepare('UPDATE users SET password = ? WHERE id = ?');
                $stmt->bind_param('si', $hash, $userId);
                $stmt->execute();
                $stmt->close();
                require_once __DIR__ . '/includes/password_policy.php';
                pp_password_set($userId, false);   // the owner (administrator on this computer) chose it
            }

            if ($makeAdmin) {
                $db->query("INSERT IGNORE INTO roles (name) VALUES ('super_admin')");
                $roleId = (int) $db->query("SELECT id FROM roles WHERE name = 'super_admin'")->fetch_row()[0];
                $companyId = (int) $employee['company_id'];
                $stmt = $db->prepare('INSERT IGNORE INTO user_roles (user_id, role_id, company_id) VALUES (?, ?, ?)');
                $stmt->bind_param('iii', $userId, $roleId, $companyId);
                $stmt->execute();
                $stmt->close();
            }

            // Clear the lockout for this computer
            $stmt = $db->prepare("DELETE FROM audit_logs WHERE event = 'login_failed' AND ip_address = ?");
            $stmt->bind_param('s', $ip);
            $stmt->execute();
            $stmt->close();

            audit((int) $employee['company_id'], null, 'users', $userId, 'account_recovered',
                  ['employee_no' => $employeeNo, 'password_changed' => $password !== '', 'made_admin' => $makeAdmin],
                  'Fixed with account_check.php on localhost');
            $db->commit();

            flash('ok', "Fixed. Sign in with Employee ID $employeeNo" . ($password !== '' ? ' and the new password.' : ' and the existing password.'));
            redirect('login.php');
        } catch (Throwable $ex) {
            try { $db->rollback(); } catch (Throwable $ignored) {}
            $errors[$userId][] = 'Not saved: ' . $ex->getMessage();
        }
    }
}

// ---------------- Diagnose every account ----------------
$users = $db->query("
    SELECT u.id, u.name, u.email, u.password, u.is_active, u.employee_id, u.last_login_at,
           e.employee_no, e.employment_status, e.deleted_at AS employee_deleted,
           (SELECT GROUP_CONCAT(DISTINCT r.name ORDER BY r.name SEPARATOR ', ')
              FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = u.id) AS roles
    FROM users u
    LEFT JOIN employees e ON e.id = u.employee_id
    ORDER BY u.id")->fetch_all(MYSQLI_ASSOC);

$fails = failed_attempts($ip);
$locked = $fails >= LOGIN_MAX_ATTEMPTS;
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Account check · HRIS Attendance</title>
  <link rel="icon" type="image/png" href="assets/brand/favicon.png"><link rel="apple-touch-icon" href="assets/brand/logo-round.png">
  <?= theme_head(false) ?>
</head>
<body>
  <main class="auth auth--top">
    <div class="auth__card auth__card--xwide">
      <div class="auth__brand"><span class="brand-mark" aria-hidden="true"></span>HRIS Attendance</div>
      <h1>Account check</h1>
      <p class="auth__lead">Why an account cannot sign in, and a fix for each problem. This page only opens on this computer.</p>

      <?php if ($locked): ?>
        <div class="alert alert--bad">This computer is locked out after <?= $fails ?> failed sign-ins. Saving a fix below clears the lockout.</div>
      <?php elseif ($fails > 0): ?>
        <div class="alert alert--info"><?= $fails ?> failed sign-in<?= $fails === 1 ? '' : 's' ?> from this computer in the last <?= LOGIN_LOCK_MINUTES ?> minutes (locks at <?= LOGIN_MAX_ATTEMPTS ?>).</div>
      <?php endif; ?>

      <?php if (!$users): ?>
        <div class="alert alert--info">There are no accounts yet. Create the administrator on the setup page.</div>
        <a class="btn btn--primary btn--block" href="setup.php">Create the administrator</a>
      <?php endif; ?>

      <?php foreach ($users as $u):
          $problems = [];
          if (!is_password_hash($u['password'])) {
              $problems[] = 'The password is saved as plain text (typed into the database directly), so it can never match. Set it again below; it will be stored encrypted.';
          }
          if (!$u['employee_id']) {
              $problems[] = 'Not linked to an employee, so no Employee ID can sign in to it. Enter the Employee ID below.';
          } elseif ($u['employee_no'] === null) {
              $problems[] = 'Linked to an employee record that no longer exists. Enter the Employee ID below.';
          } elseif ($u['employee_deleted'] !== null || in_array($u['employment_status'], ['inactive', 'separated'], true)) {
              $problems[] = "Employee {$u['employee_no']} is inactive, separated or deleted. Link an active Employee ID.";
          }
          if (!(int) $u['is_active']) $problems[] = 'The account is switched off (is_active = 0). Saving below switches it on.';
          if (!$u['roles']) $problems[] = 'No role, so every page says Access denied. Tick "Make administrator" below.';
          $isOk = !$problems;
      ?>
        <section class="acct<?= $isOk ? ' acct--ok' : '' ?>">
          <div class="acct__head">
            <div>
              <p class="acct__name"><?= e($u['name']) ?></p>
              <p class="acct__meta"><?= e($u['email']) ?> · Employee ID: <strong><?= e($u['employee_no'] ?? 'not linked') ?></strong> · Role: <?= e($u['roles'] ?: 'none') ?></p>
            </div>
            <span class="chip chip--<?= $isOk ? 'enrolled' : 'consent' ?>"><?= $isOk ? 'Can sign in' : count($problems) . ' problem' . (count($problems) === 1 ? '' : 's') ?></span>
          </div>

          <?php if ($isOk): ?>
            <p class="acct__ok">Sign in with Employee ID <strong><?= e($u['employee_no']) ?></strong> and this account's password<?= $locked ? ' (after clearing the lockout)' : '' ?>. If you forgot the password, set a new one below.</p>
          <?php else: ?>
            <ul class="acct__problems"><?php foreach ($problems as $pr): ?><li><?= e($pr) ?></li><?php endforeach; ?></ul>
          <?php endif; ?>

          <?php if (!empty($errors[(int) $u['id']])): ?>
            <div class="alert alert--bad" role="alert"><?= implode('<br>', array_map('e', $errors[(int) $u['id']])) ?></div>
          <?php endif; ?>

          <details<?= (!$isOk || !empty($errors[(int) $u['id']]) || $locked) ? ' open' : '' ?>>
            <summary>Fix this account</summary>
            <form method="post" action="account_check.php" class="acct__form">
              <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
              <label class="field">
                <span class="field__label">Employee ID to sign in with</span>
                <input class="input input--id" name="employee_no" value="<?= e((int) ($_POST['user_id'] ?? 0) === (int) $u['id'] ? (string) ($_POST['employee_no'] ?? '') : (string) ($u['employee_no'] ?? '')) ?>" placeholder="EMP-2026-0101" maxlength="30" required>
              </label>
              <div class="field-row">
                <label class="field">
                  <span class="field__label">New password<?= is_password_hash($u['password']) ? ' (optional)' : '' ?></span>
                  <input class="input" type="password" name="password" autocomplete="new-password" minlength="<?= PASSWORD_MIN_LENGTH ?>"<?= is_password_hash($u['password']) ? '' : ' required' ?>>
                </label>
                <label class="field">
                  <span class="field__label">Confirm password</span>
                  <input class="input" type="password" name="password_confirm" autocomplete="new-password">
                </label>
              </div>
              <p class="field__hint setup-note">At least <?= PASSWORD_MIN_LENGTH ?> characters.<?= is_password_hash($u['password']) ? ' Leave blank to keep the current password.' : '' ?></p>
              <label class="check"><input type="checkbox" name="make_admin" value="1"<?= !$u['roles'] ? ' checked' : '' ?>> Make administrator (super_admin)</label>
              <button type="submit" class="btn btn--primary btn--block">Save fix and clear lockout</button>
            </form>
          </details>
        </section>
      <?php endforeach; ?>

      <p class="auth__foot"><a href="login.php">Back to sign in</a></p>
    </div>
  </main>
</body>
</html>
