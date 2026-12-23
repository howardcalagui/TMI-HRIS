<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/brand.php';

start_session();
ensure_permissions();   // roles and permissions exist before the session loads them

// Already signed in
if (session_is_valid()) {
    header('Location: ' . home_page());
    exit;
}

// No accounts yet: create the first administrator
$userCount = (int) db()->query('SELECT COUNT(*) FROM users')->fetch_row()[0];
if ($userCount === 0) {
    header('Location: setup.php');
    exit;
}

$next   = safe_next($_POST['next'] ?? $_GET['next'] ?? null);
$employeeNo = '';
$error  = null;
$notice = null;
if (($_GET['ended'] ?? '') === 'you') {
    $notice = 'You signed out of this device from another device. Sign in again to continue.';
} elseif (!empty($_GET['ended'])) {
    $notice = 'An administrator ended your session. Sign in again to continue.';
} elseif (!empty($_GET['expired'])) {
    $notice = 'You were signed out after ' . SESSION_IDLE_MINUTES . ' minutes without activity.';
} elseif (!empty($_GET['signed_out'])) {
    $notice = 'You are signed out.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Employee ID = employees.employee_no (stored in capitals, e.g. EMP-2026-0101)
    $employeeNo = strtoupper(limit_text(trim((string) ($_POST['employee_no'] ?? '')), 30));
    $password = (string) ($_POST['password'] ?? '');
    $ip       = $_SERVER['REMOTE_ADDR'] ?? '';

    // Locks: ONE account after LOGIN_MAX_PER_ACCOUNT wrong passwords (other accounts are not affected);
    // the whole computer only after LOGIN_MAX_ATTEMPTS failures across many accounts (password spraying)
    $recentFails = login_ip_failures($ip);

    if (!csrf_valid($_POST['csrf_token'] ?? null)) {
        $error = 'The form expired. Please sign in again.';
    } elseif ($recentFails >= LOGIN_MAX_ATTEMPTS) {
        $error = 'Too many failed sign-ins from this computer. Wait ' . LOGIN_LOCK_MINUTES . ' minutes, then try again.';
    } elseif ($employeeNo !== '' && login_account_failures($employeeNo) >= LOGIN_MAX_PER_ACCOUNT) {
        // Same answer for every Employee ID, so it does not reveal which ones exist
        $error = 'This account is locked after ' . LOGIN_MAX_PER_ACCOUNT . ' wrong passwords. Wait ' . LOGIN_LOCK_MINUTES . ' minutes or ask an administrator to unlock it. Other accounts can still sign in.';
    } elseif ($employeeNo === '' || $password === '') {
        $error = 'Enter your Employee ID and password.';
    } elseif (str_contains($employeeNo, '@') || str_contains($employeeNo, ' ') || !preg_match('/\d/', $employeeNo)) {
        // An email, a name or a word like "Administrator" — Employee IDs always contain numbers
        $error = 'Sign in with your Employee ID (for example EMP-2026-0101), not your email or name.';
    } else {
        // The account linked to this employee (users.employee_id -> employees.id)
        $stmt = db()->prepare('SELECT u.id, u.employee_id, u.name, u.email, u.password, u.is_active,
                                      e.employment_status, e.deleted_at
                               FROM employees e
                               JOIN users u ON u.employee_id = e.id
                               WHERE e.employee_no = ?
                               LIMIT 2');
        $stmt->bind_param('s', $employeeNo);
        $stmt->execute();
        $matches = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        // Employee numbers are unique per company; the same number in two companies is ambiguous
        $user = count($matches) === 1 ? $matches[0] : null;

        // Always run password_verify so timing does not reveal whether the Employee ID exists
        $passwordOk = password_verify($password, $user['password'] ?? DUMMY_PASSWORD_HASH);

        if (count($matches) > 1) {
            $error = 'This Employee ID is used in more than one company. Contact your administrator.';
        } elseif (!$user || !$passwordOk) {
            audit(null, $user ? (int) $user['id'] : null, 'users', $user ? (int) $user['id'] : 0,
                  'login_failed', ['employee_no' => $employeeNo]);
            $error = 'Employee ID or password is incorrect.';
        } elseif (!(int) $user['is_active'] || $user['deleted_at'] !== null
                  || in_array($user['employment_status'], ['inactive', 'separated'], true)) {
            // Checked only after the password is right, so it reveals nothing to guessers
            $error = 'This account is disabled. Contact your administrator.';
        } else {
            $userId = (int) $user['id'];
            if (password_needs_rehash($user['password'], PASSWORD_DEFAULT)) {
                $newHash = password_hash($password, PASSWORD_DEFAULT);
                $stmt = db()->prepare('UPDATE users SET password = ? WHERE id = ?');
                $stmt->bind_param('si', $newHash, $userId);
                $stmt->execute();
                $stmt->close();
            }
            $stmt = db()->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?');
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $stmt->close();

            // Two-factor: the password is right, but the sign-in completes only after the authenticator code (login_2fa.php)
            require_once __DIR__ . '/includes/twofa.php';
            if (twofa_active() && twofa_enabled($userId)) {          // Off (administrator): no code is asked
                session_regenerate_id(true);
                $_SESSION['twofa_pending'] = ['uid' => $userId, 'at' => time(), 'next' => $next, 'tries' => 0];
                audit(null, $userId, 'users', $userId, 'login_password_ok_2fa_pending');
                header('Location: login_2fa.php');
                exit;
            }
            login_user($user);
            audit(null, $userId, 'users', $userId, 'login');
            if (twofa_should_prompt($userId, current_user()['roles'] ?? [])) $_SESSION['twofa_prompt'] = 1;   // Yes / No pop-up on the next page
            header('Location: ' . $next);
            exit;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Sign in · <?= e(brand_company()['name']) ?> HRIS</title>
  <?= brand_head('Sign in to the ' . brand_company()['name'] . ' Human Resource Information System with your Employee ID.') ?>
  <?= theme_head(false) ?>
</head>
<body>
  <main class="auth">
    <div class="auth__card">
      <img class="auth__logo" src="<?= e(brand_logo_url(null, true)) ?>" alt="<?= e(brand_company()['name']) ?>" width="112" height="112">
      <div class="auth__brand auth__brand--center"><?= e(brand_company()['name']) ?> · HRIS</div>
      <h1>Sign in</h1>
      <p class="auth__lead">Sign in with your Employee ID and password.</p>

      <?php foreach (take_flash() as $f): ?>
        <div class="alert alert--<?= $f['type'] === 'bad' ? 'bad' : 'ok' ?>" role="status"><?= e($f['message']) ?></div>
      <?php endforeach; ?>
      <?php if ($error): ?>
        <div class="alert alert--bad" role="alert"><?= e($error) ?></div>
      <?php elseif ($notice): ?>
        <div class="alert alert--info" role="status"><?= e($notice) ?></div>
      <?php endif; ?>

      <form method="post" action="login.php" novalidate>
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="next" value="<?= e($next) ?>">
        <label class="field">
          <span class="field__label">Employee ID</span>
          <input class="input input--id" type="text" name="employee_no" value="<?= e($employeeNo) ?>"
                 placeholder="EMP-2026-0101" maxlength="30" autocomplete="username"
                 autocapitalize="characters" spellcheck="false" required autofocus>
          <span class="field__hint">Your employee number, not your name or email.</span>
        </label>
        <label class="field">
          <span class="field__label">Password</span>
          <input class="input" type="password" name="password" autocomplete="current-password" required>
        </label>
        <button type="submit" class="btn btn--primary btn--block">Sign in</button>
        <p class="auth__legal">By signing in, you agree to the <a href="terms.php" target="_blank" rel="noopener">Terms of Use</a>
          and acknowledge the <a href="privacy.php" target="_blank" rel="noopener">Data Privacy Notice</a>.</p>
      </form>
      <p class="auth__foot">Forgot your password? Ask an administrator to reset it.
        <?php if (account_recovery_allowed()): ?><br><a href="account_check.php">Can't sign in? Check accounts on this computer</a><?php endif; ?></p>
    </div>
  </main>
</body>
</html>
