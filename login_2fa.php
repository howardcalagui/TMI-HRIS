<?php
/**
 * login_2fa.php — second step of sign-in for accounts with two-factor on (includes/twofa.php).
 * Reached only after a correct password (login.php sets $_SESSION['twofa_pending'] for 5 minutes).
 * Accepts the 6-digit authenticator code or a one-time recovery code. Wrong codes: at most TWO_FACTOR_MAX_TRIES,
 * then the sign-in starts over; also rate limited per IP. The account is re-checked (active) before signing in.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/twofa.php';
require_once __DIR__ . '/includes/brand.php';
start_session();
header('Cache-Control: no-store');

$pending = $_SESSION['twofa_pending'] ?? null;
if (!is_array($pending) || empty($pending['uid']) || time() - (int) $pending['at'] > TWO_FACTOR_PENDING_SECONDS) {
    unset($_SESSION['twofa_pending']);
    flash('bad', 'Please sign in again.');
    header('Location: login.php');
    exit;
}
$uid = (int) $pending['uid'];
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) {
        $error = 'The page expired. Please try again.';
    } elseif (!rate_limit('twofa:' . ($_SERVER['REMOTE_ADDR'] ?? ''), 20, 600)) {
        $error = 'Too many attempts. Please wait a few minutes.';
    } else {
        $kind = twofa_check($uid, (string) ($_POST['code'] ?? ''));
        if ($kind) {
            $user = db_row("SELECT u.*, e.employment_status, e.deleted_at FROM users u LEFT JOIN employees e ON e.id = u.employee_id WHERE u.id = ?", [$uid]);
            if (!$user || !(int) $user['is_active'] || $user['deleted_at'] !== null || in_array($user['employment_status'], ['inactive', 'separated'], true)) {
                unset($_SESSION['twofa_pending']);
                flash('bad', 'This account is disabled. Contact your administrator.');
                header('Location: login.php');
                exit;
            }
            $next = (string) $pending['next'];
            unset($_SESSION['twofa_pending']);
            login_user($user);
            audit(null, $uid, 'users', $uid, 'login', ['two_factor' => $kind]);
            if ($kind === 'recovery') flash('ok', 'Signed in with a recovery code. ' . twofa_recovery_left($uid) . ' left — if your phone is lost, set up two-factor again in Settings.');
            header('Location: ' . $next);
            exit;
        }
        $_SESSION['twofa_pending']['tries'] = (int) $pending['tries'] + 1;
        audit(null, $uid, 'users', $uid, 'login_2fa_failed');
        if ($_SESSION['twofa_pending']['tries'] >= TWO_FACTOR_MAX_TRIES) {
            unset($_SESSION['twofa_pending']);
            flash('bad', 'Too many wrong codes. Sign in again.');
            header('Location: login.php');
            exit;
        }
        $tu = twofa_user($uid);
        $error = twofa_refusal_hint(b32_decode(dec_value((string) ($tu['two_factor_secret'] ?? ''))), (string) ($_POST['code'] ?? ''),
                                    isset($tu['two_factor_last_step']) ? (int) $tu['two_factor_last_step'] : null);
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Two-factor sign-in · HRIS</title>
  <?= brand_head() ?>
  <?= theme_head(false) ?>
</head>
<body>
  <main class="auth">
    <div class="auth__card">
      <img class="auth__logo" src="<?= e(brand_logo_url(null, true)) ?>" alt="<?= e(brand_company()['name']) ?>" width="112" height="112">
      <div class="auth__brand auth__brand--center"><?= e(brand_company()['name']) ?> · HRIS</div>
      <h1>Enter your code</h1>
      <p class="auth__lead">Open your authenticator app and enter the 6-digit code for HRIS.</p>
      <?php if ($error): ?><div class="alert alert--bad" role="alert"><?= e($error) ?></div><?php endif; ?>
      <form method="post" action="login_2fa.php" novalidate>
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <label class="field">
          <span class="field__label">Code</span>
          <input class="input input--id" type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="12" pattern="[0-9 ]*|[A-Za-z2-7-]*" placeholder="123 456" required autofocus>
          <span class="field__hint">Lost your phone? Enter one of your recovery codes (like abcd-2345) instead.</span>
        </label>
        <button type="submit" class="btn btn--primary btn--block">Verify and sign in</button>
      </form>
      <p class="auth__foot"><a href="login.php">Start over</a> · No phone and no recovery codes? Ask an administrator to reset your two-factor sign-in.</p>
    </div>
  </main>
</body>
</html>
