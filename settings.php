<?php
/** settings.php — layout and colour theme (saved to the profile), appearance (theme, sidebar, density, text size; saved in this browser) and password change. */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/accounts.php';
require_once __DIR__ . '/includes/ui_prefs.php';
require_once __DIR__ . '/includes/twofa.php';
require_once __DIR__ . '/includes/presence_lib.php';

$user = require_login();
ensure_permissions();
$errors = [];
// Two-factor sign-in: set up (QR + confirm), new recovery codes, turn off (only when not required by the role)
twofa_schema();
if ($_SERVER['REQUEST_METHOD'] === 'POST' && str_starts_with((string) ($_POST['op'] ?? ''), 'twofa_')) {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The form expired. Please try again.'); redirect('settings.php#twofa'); }
    $uid = (int) $user['id'];
    $op = (string) $_POST['op'];
    $code = (string) ($_POST['code'] ?? '');
    if (!rate_limit('twofa-set:' . $uid, 20, 600)) { flash('bad', 'Too many attempts. Wait a few minutes.'); redirect('settings.php#twofa'); }
    if ($op === 'twofa_prompt_no') {                      // pop-up after sign-in: "No, not now" — ask again in TWO_FACTOR_PROMPT_DAYS days
        db_exec('UPDATE users SET two_factor_prompt_no_at = NOW() WHERE id = ?', [$uid]);
        audit($user['companies'][0] ?? null, $uid, 'users', $uid, 'two_factor_prompt_declined');
        $ret = (string) ($_POST['return'] ?? '');
        redirect(preg_match('/^[a-z0-9_]+\.php(\?[A-Za-z0-9_=&%.\-]*)?$/', $ret) ? $ret : 'index.php');   // a page of this system only
    }
    if ($op === 'twofa_begin' && !twofa_active()) { flash('bad', 'Two-factor sign-in is turned off by the administrator.'); redirect('settings.php#twofa'); }
    if ($op === 'twofa_begin' && !twofa_enabled($uid)) {
        $_SESSION['twofa_setup'] = ['secret' => twofa_new_secret(), 'at' => time()];
    } elseif ($op === 'twofa_cancel') {
        unset($_SESSION['twofa_setup']);
    } elseif ($op === 'twofa_confirm') {
        $set = $_SESSION['twofa_setup'] ?? null;
        if (!$set || time() - (int) $set['at'] > 900) { unset($_SESSION['twofa_setup']); flash('bad', 'The set-up expired. Start again.'); redirect('settings.php#twofa'); }
        $step = totp_match(b32_decode($set['secret']), $code);
        if ($step === null) { flash('bad', twofa_refusal_hint(b32_decode($set['secret']), $code, null)); redirect('settings.php#twofa'); }
        $_SESSION['twofa_codes'] = twofa_enable($uid, $set['secret'], $step);   // shown once below
        unset($_SESSION['twofa_setup']);
        audit($user['companies'][0] ?? null, $uid, 'users', $uid, 'two_factor_enabled');
        flash('ok', 'Two-factor sign-in is on. Save your recovery codes now.');
    } elseif ($op === 'twofa_recovery' && twofa_enabled($uid)) {
        if (twofa_check($uid, $code) !== 'code') { flash('bad', 'Enter a current code from your authenticator app.'); redirect('settings.php#twofa'); }
        $_SESSION['twofa_codes'] = twofa_new_recovery($uid);
        audit($user['companies'][0] ?? null, $uid, 'users', $uid, 'two_factor_recovery_renewed');
        flash('ok', 'New recovery codes created; the old ones no longer work.');
    } elseif ($op === 'twofa_off' && twofa_enabled($uid)) {
        if (twofa_required($user['roles'])) { flash('bad', 'Your access level requires two-factor sign-in, so it cannot be turned off.'); redirect('settings.php#twofa'); }
        $hash = (string) db_value('SELECT password FROM users WHERE id = ?', [$uid]);
        if (!password_verify((string) ($_POST['current_password'] ?? ''), $hash) || twofa_check($uid, $code) !== 'code') { flash('bad', 'Enter your password and a current code to turn it off.'); redirect('settings.php#twofa'); }
        twofa_disable($uid);
        audit($user['companies'][0] ?? null, $uid, 'users', $uid, 'two_factor_disabled');
        flash('ok', 'Two-factor sign-in is off.');
    }
    redirect('settings.php#twofa');
}

// Where you're signed in: end one of my other sessions, or all of them
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['op'] ?? '', ['session_end', 'sessions_end_others'], true)) {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect('settings.php#sessions'); }
    presence_schema();
    $mineKey = hash('sha256', (string) ($_SESSION['presence_key'] ?? ''));
    if ($_POST['op'] === 'session_end') {
        $n = db_exec("UPDATE user_sessions SET ended_at = NOW(), ended_reason = 'ended_by_user', ended_by = ? WHERE id = ? AND user_id = ? AND ended_at IS NULL AND session_key <> ?",
                     [(int) $user['id'], post_id('session') ?? 0, (int) $user['id'], $mineKey]);
    } else {
        $n = db_exec("UPDATE user_sessions SET ended_at = NOW(), ended_reason = 'ended_by_user', ended_by = ? WHERE user_id = ? AND ended_at IS NULL AND session_key <> ?",
                     [(int) $user['id'], (int) $user['id'], $mineKey]);
    }
    audit($user['companies'][0] ?? null, (int) $user['id'], 'users', (int) $user['id'], 'own_sessions_ended', ['count' => $n]);
    flash('ok', $n ? "Signed out of $n other device(s)." : 'No other device was signed in.');
    redirect('settings.php#sessions');
}

// Layout and colour theme: saved to the user's profile (JSON for the instant save; a plain form post also works)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['op'] ?? '') === 'ui_prefs') {
    $json = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch';
    if (!csrf_valid($_POST['csrf_token'] ?? null)) {
        if ($json) { http_response_code(403); header('Content-Type: application/json'); echo json_encode(['ok' => false, 'error' => 'The page expired. Reload it.']); exit; }
        flash('bad', 'The form expired. Please try again.'); redirect('settings.php');
    }
    $saved = ui_prefs_save((int) $user['id'], isset($_POST['layout']) ? (string) $_POST['layout'] : null, isset($_POST['palette']) ? (string) $_POST['palette'] : null);
    if ($json) { header('Content-Type: application/json'); header('Cache-Control: no-store'); echo json_encode(['ok' => true] + $saved); exit; }
    flash('ok', 'Saved to your profile.'); redirect('settings.php');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The form expired. Please try again.'); redirect('settings.php'); }
    $uid = (int) $user['id'];
    $hash = (string) db()->query("SELECT password FROM users WHERE id = $uid")->fetch_row()[0];
    $cur = (string) ($_POST['current_password'] ?? '');
    $new = (string) ($_POST['password'] ?? '');
    if (!password_verify($cur, $hash)) $errors['current_password'] = 'Your current password is not correct.';
    elseif ($msg = account_password_error($new, (string) ($_POST['password_confirm'] ?? ''))) $errors['password'] = $msg;
    elseif (password_verify($new, $hash)) $errors['password'] = 'Choose a password different from the current one.';
    if (!$errors) {
        $h = password_hash($new, PASSWORD_DEFAULT);
        $stmt = db()->prepare('UPDATE users SET password = ? WHERE id = ?');
        $stmt->bind_param('si', $h, $uid);
        $stmt->execute();
        $stmt->close();
        audit($user['companies'][0] ?? null, $uid, 'users', $uid, 'password_changed');
        require_once __DIR__ . '/includes/password_policy.php';
        pp_password_set($uid, false);
        session_regenerate_id(true);
        flash('ok', 'Password changed. Use the new password next time you sign in.');
        redirect('settings.php');
    }
}
layout_start('Settings & appearance', 'settings');
?>
<section class="page-head"><div><h1>Settings</h1><p class="muted">Your username is your Employee ID<?= $user['employee_id'] ? ': <span class="mono">' . e((string) db()->query('SELECT employee_no FROM employees WHERE id = ' . (int) $user['employee_id'])->fetch_row()[0]) . '</span>' : '' ?>.</p></div></section>
<?php $ui = ui_prefs((int) $user['id']); ?>
<form method="post" action="settings.php" id="uiPrefs" class="ui-prefs">
  <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="ui_prefs">
  <section class="panel" aria-labelledby="layoutH">
    <div class="panel__head"><h2 id="layoutH" class="flex items-center gap-2"><?= icon('layout-grid') ?>Layout</h2><span class="muted small">Sidebar (vertical) or Tabs (horizontal)</span></div>
    <div class="layout-cards" role="radiogroup" aria-label="Layout">
      <?php foreach (UI_LAYOUTS as $k => [$l, $d]): ?>
        <label class="layout-card"><input type="radio" name="layout" value="<?= $k ?>"<?= $ui['layout'] === $k ? ' checked' : '' ?>>
          <span class="layout-card__check" aria-hidden="true"><?= icon('check') ?></span>
          <span class="layout-card__icon" aria-hidden="true"><?php if ($k === 'sidebar'): ?><i></i><i></i><i></i><?php else: ?><i></i><i></i><?php endif; ?></span>
          <strong><?= e($l) ?></strong><small><?= e($d) ?></small></label>
      <?php endforeach; ?>
    </div>
    <p class="muted small mt-3">On phones and small tablets the menu always opens from the side.</p>
  </section>
  <section class="panel" aria-labelledby="paletteH">
    <div class="panel__head"><h2 id="paletteH" class="flex items-center gap-2"><?= icon('palette') ?>Color Theme</h2><span class="muted small" id="uiSaved" role="status">Pick a palette — saved to your profile</span></div>
    <div class="palette-cards" role="radiogroup" aria-label="Color theme">
      <?php foreach (UI_PALETTES as $k => [$l, $sw]): ?>
        <label class="palette-card"><input type="radio" name="palette" value="<?= $k ?>"<?= $ui['palette'] === $k ? ' checked' : '' ?>>
          <span class="palette-card__check" aria-hidden="true"><?= icon('check') ?></span>
          <strong><?= e($l) ?></strong>
          <span class="palette-card__sw" aria-hidden="true"><?php foreach ($sw as $hex): ?><i style="background: <?= e($hex) ?>"></i><?php endforeach; ?></span>
          <span class="palette-card__bar" aria-hidden="true" style="background: linear-gradient(90deg, <?= e($sw[1]) ?>, <?= e($sw[3]) ?>)"></span></label>
      <?php endforeach; ?>
    </div>
    <noscript><button class="btn btn--primary btn--sm mt-3" type="submit">Save</button></noscript>
  </section>
</form>
<script>
  (() => {
    const f = document.getElementById("uiPrefs"), html = document.documentElement, out = document.getElementById("uiSaved");
    f.addEventListener("change", async (ev) => {
      const el = ev.target; if (!el.name) return;
      if (el.name === "palette") html.setAttribute("data-palette", el.value);      // apply at once
      if (el.name === "layout") html.setAttribute("data-layout", el.value);
      const body = new URLSearchParams({ op: "ui_prefs", csrf_token: f.csrf_token.value, [el.name]: el.value });
      try {
        const r = await fetch("settings.php", { method: "POST", body, credentials: "same-origin", headers: { "X-Requested-With": "fetch" } });
        const j = await r.json();
        out.textContent = j.ok ? "Saved to your profile." : (j.error || "Not saved.");
        if (j.ok && el.name === "layout") location.reload();                      // the menu is rebuilt for the new layout
      } catch (e) { out.textContent = "Not saved — check the connection."; }
    });
  })();
</script>
<section class="panel" aria-labelledby="appH">
  <div class="panel__head"><h2 id="appH" class="flex items-center gap-2"><?= icon('palette') ?>Appearance</h2><span class="muted small" id="appSaved" role="status"></span></div>
  <form class="appear" id="appearance" onsubmit="return false">
    <div class="appear__group"><h3>Theme</h3><p>Light, dark, or follow your device.</p>
      <div class="choice-grid">
        <?php foreach (['light' => ['Light', 'sun', ''], 'dark' => ['Dark', 'moon', 'preview--dark'], 'system' => ['System', 'monitor', 'preview--system']] as $v => [$l, $ic, $pv]): ?>
        <label class="choice"><input type="radio" name="mode" value="<?= $v ?>"><span class="preview <?= $pv ?>"><i class="preview__side"></i><i class="preview__main"><b></b><b></b><b></b></i></span>
          <span class="choice__name"><?= icon($ic) ?><?= $l ?></span></label>
        <?php endforeach; ?>
      </div></div>
    <div class="appear__group"><h3>Sidebar</h3><p>Dark navy or light.</p>
      <div class="choice-grid">
        <label class="choice"><input type="radio" name="sidebar" value="dark"><span class="preview"><i class="preview__side"></i><i class="preview__main"><b></b><b></b></i></span><span class="choice__name">Dark sidebar</span></label>
        <label class="choice"><input type="radio" name="sidebar" value="light"><span class="preview preview--lightside"><i class="preview__side"></i><i class="preview__main"><b></b><b></b></i></span><span class="choice__name">Light sidebar</span></label>
      </div></div>
    <div class="grid gap-5 sm:grid-cols-2">
      <div class="appear__group"><h3>Density</h3><p>Compact fits more on the screen.</p>
        <div class="toggle-row"><label class="pill"><input type="radio" name="density" value="comfortable"><span>Comfortable</span></label><label class="pill"><input type="radio" name="density" value="compact"><span>Compact</span></label></div></div>
      <div class="appear__group"><h3>Text size</h3><p>Larger text is easier to read.</p>
        <div class="toggle-row"><label class="pill"><input type="radio" name="text" value="normal"><span>Normal</span></label><label class="pill"><input type="radio" name="text" value="large"><span>Large</span></label></div></div>
    </div>
    <div><button type="button" class="btn btn--ghost btn--sm" id="appReset">Reset to default</button></div>
  </form>
  <p class="field__hint mt-3 mb-0">Saved on this browser. Use the moon/sun button in the top bar to switch light and dark quickly.</p>
</section>

<?php
  $tf = twofa_user((int) $user['id']); $tfOn = $tf && $tf['two_factor_enabled_at']; $tfReq = twofa_required($user['roles']);
  $tfSetup = $_SESSION['twofa_setup'] ?? null; $tfCodes = $_SESSION['twofa_codes'] ?? null; unset($_SESSION['twofa_codes']);
  $tfAccount = (string) db_value('SELECT employee_no FROM employees WHERE id = ?', [(int) ($user['employee_id'] ?? 0)]) ?: (string) $user['name'];
  $tfIssuer = 'HRIS' . (!empty($user['companies']) ? ' · ' . (string) db_value('SELECT name FROM companies WHERE id = ?', [(int) $user['companies'][0]]) : '');
?>
<?php presence_sweep(); $mineKey = hash('sha256', (string) ($_SESSION['presence_key'] ?? ''));
  $mySessions = db_rows('SELECT * FROM user_sessions WHERE user_id = ? AND ended_at IS NULL ORDER BY session_key = ? DESC, last_seen_at DESC', [(int) $user['id'], $mineKey]); ?>
<section class="panel max-w-xl" id="sessions" aria-labelledby="sesH">
  <div class="panel__head"><h2 id="sesH" class="flex items-center gap-2"><?= icon('monitor') ?>Where you're signed in</h2><span class="muted small"><?= count($mySessions) ?> device(s)</span></div>
  <ul class="ses-list">
  <?php foreach ($mySessions as $ms): $this1 = $ms['session_key'] === $mineKey; ?>
    <li><span class="acct-ico"><?= icon(str_contains((string) $ms['user_agent'], 'Mobile') ? 'smartphone' : 'monitor') ?></span>
      <div><strong><?= e(presence_device($ms['user_agent'])) ?><?= $this1 ? ' <span class="chip chip--ready chip--xs">This device</span>' : '' ?></strong>
        <small class="muted"><?= e((string) $ms['ip_address']) ?> · signed in <?= e(fmt_date($ms['started_at'], 'M j, g:i A')) ?> · active <?= e(fmt_date($ms['last_seen_at'], 'g:i A')) ?></small></div>
      <?php if (!$this1): ?><?= ui_post_button('settings.php', ['op' => 'session_end', 'session' => (int) $ms['id']], 'Sign out', 'btn btn--ghost btn--sm', 'Sign out of this device?') ?><?php endif; ?></li>
  <?php endforeach; ?>
  </ul>
  <?php if (count($mySessions) > 1): ?><?= ui_post_button('settings.php', ['op' => 'sessions_end_others'], 'Sign out of all other devices', 'btn btn--ghost btn--sm', 'Sign out everywhere except this device?') ?><?php endif; ?>
  <p class="muted small mt-3">Don't recognise a device? Sign it out and change your password.</p>
</section>

<section class="panel max-w-xl" id="twofa" aria-labelledby="tfH">
  <div class="panel__head"><h2 id="tfH" class="flex items-center gap-2"><?= icon('shield') ?>Two-factor sign-in</h2>
    <span class="chip chip--<?= !twofa_active() ? 'muted' : ($tfOn ? 'enrolled' : ($tfReq ? 'deleted' : 'muted')) ?> chip--xs"><?= !twofa_active() ? 'Turned off by the administrator' : ($tfOn ? 'On' : ($tfReq ? 'Required — not set up' : 'Off')) ?></span></div>
  <?php if (!twofa_active()): ?>
    <p>Two-factor sign-in is <strong>turned off</strong> by the system administrator, so no code is asked at sign-in.<?= $tfOn ? ' Your set-up is kept and will be used again if it is turned back on.' : '' ?></p>
  <?php elseif ($tfCodes): ?>
    <div class="note note--warn"><?= icon('alert-triangle') ?><span><strong>Your recovery codes — shown only now.</strong> Each works once if you lose your phone. Print them or keep them somewhere safe (not on the same phone).</span></div>
    <ol class="tf-codes mono" id="tfCodes"><?php foreach ($tfCodes as $c): ?><li><?= e($c) ?></li><?php endforeach; ?></ol>
    <div class="sa-decide__btns"><button type="button" class="btn btn--ghost btn--sm" onclick="navigator.clipboard && navigator.clipboard.writeText([...document.querySelectorAll('#tfCodes li')].map(l => l.textContent).join('\n'))">Copy</button>
      <button type="button" class="btn btn--ghost btn--sm" onclick="window.print()" data-no-icon><?= icon('printer') ?>Print</button></div>
  <?php elseif ($tfSetup && !$tfOn): $uri = twofa_uri($tfSetup['secret'], $tfAccount, $tfIssuer); ?>
    <ol class="tf-steps">
      <li>Install an authenticator app on your phone: <strong>Google Authenticator</strong> or <strong>Microsoft Authenticator</strong> (free).</li>
      <li>In the app, add an account and <strong>scan this QR code</strong>:
        <div class="tf-qr" id="tfQr" data-uri="<?= e($uri) ?>" role="img" aria-label="QR code for your authenticator app"></div>
        <span class="small muted">Can't scan? Enter this key in the app instead (time-based):</span><br><code class="tf-key"><?= e(trim(chunk_split($tfSetup['secret'], 4, ' '))) ?></code></li>
      <li>Enter the 6-digit code the app shows:</li>
    </ol>
    <form method="post" action="settings.php" class="inline-row"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="twofa_confirm">
      <input class="input input--id" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="7" placeholder="123456" required aria-label="Code from the app">
      <button class="btn btn--primary" type="submit">Turn on</button></form>
    <form method="post" action="settings.php" class="mt-3"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="twofa_cancel"><button class="btn btn--ghost btn--sm" type="submit">Cancel</button></form>
    <script src="assets/vendor/qrcode/qrcode.js?v=<?= (int) @filemtime(__DIR__ . '/assets/vendor/qrcode/qrcode.js') ?>"></script>
    <script>(() => { const el = document.getElementById("tfQr"); try { const q = qrcode(0, "M"); q.addData(el.dataset.uri); q.make(); el.innerHTML = q.createSvgTag(5, 8); } catch (e) { el.textContent = "Enter the key below in your app."; } })();</script>
  <?php elseif ($tfOn): ?>
    <p>On since <?= e(fmt_date($tf['two_factor_enabled_at'], 'F j, Y')) ?>. Each sign-in asks for a code from your authenticator app after your password.
      <?= twofa_recovery_left((int) $user['id']) ?> recovery code(s) left.</p>
    <details class="jd-archive"><summary>Create new recovery codes</summary>
      <form method="post" action="settings.php" class="inline-row"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="twofa_recovery">
        <input class="input input--id" name="code" inputmode="numeric" maxlength="7" placeholder="Current code" required aria-label="Current code"><button class="btn btn--ghost btn--sm" type="submit">Create</button></form></details>
    <?php if (!$tfReq): ?>
    <details class="jd-archive"><summary>Turn off two-factor sign-in</summary>
      <form method="post" action="settings.php" class="form-grid"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="twofa_off">
        <label class="field"><span class="field__label">Password</span><input class="input" type="password" name="current_password" autocomplete="current-password" required></label>
        <label class="field"><span class="field__label">Current code</span><input class="input" name="code" inputmode="numeric" maxlength="7" required></label>
        <div class="form-actions field--wide"><button class="btn btn--danger btn--sm" type="submit">Turn off</button></div></form></details>
    <?php endif; ?>
  <?php else: ?>
    <p>Protect your account with a second step at sign-in: a 6-digit code from an app on your phone. Someone who learns your password still cannot sign in without your phone.<?= $tfReq ? ' <strong>Your access level requires it.</strong>' : '' ?></p>
    <form method="post" action="settings.php"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="twofa_begin">
      <button class="btn btn--primary" type="submit" data-no-icon><?= icon('shield') ?>Set up two-factor sign-in</button></form>
  <?php endif; ?>
</section>

<section class="panel max-w-xl" aria-labelledby="pwH">
  <h2 id="pwH">Change password</h2>
  <?php require_once __DIR__ . '/includes/password_policy.php'; $pwAge = pp_age_days((int) $user['id']); $pwMust = pp_must_change((int) $user['id']); ?>
  <?php if ($pwMust): ?><p class="note note--warn" role="alert"><?= icon('alert-triangle') ?><?= e($pwMust) ?></p>
  <?php elseif ($pwAge !== null && $pwAge >= PASSWORD_MAX_AGE_DAYS): ?><p class="note note--warn"><?= icon('alert-triangle') ?>Your password is <?= $pwAge ?> days old. Company policy asks you to change it every <?= PASSWORD_MAX_AGE_DAYS ?> days.</p>
  <?php elseif ($pwAge !== null): ?><p class="muted small">Last changed <?= $pwAge ?> day(s) ago. You will be reminded after <?= PASSWORD_MAX_AGE_DAYS ?> days.</p><?php endif; ?>
  <form method="post" action="settings.php" class="grid gap-1" novalidate>
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
    <label class="field"><span class="field__label">Current password</span><input class="input" type="password" name="current_password" autocomplete="current-password"<?= ui_aria($errors, 'current_password') ?>><?= ui_err($errors, 'current_password') ?></label>
    <label class="field"><span class="field__label">New password</span><input class="input" type="password" name="password" maxlength="72" autocomplete="new-password"<?= ui_aria($errors, 'password') ?>>
      <span class="field__hint">At least <?= PASSWORD_MIN_LENGTH ?> characters with letters and numbers.</span><?= ui_err($errors, 'password') ?></label>
    <label class="field"><span class="field__label">Confirm new password</span><input class="input" type="password" name="password_confirm" maxlength="72" autocomplete="new-password"></label>
    <div><button class="btn btn--primary mt-2" type="submit">Change password</button></div>
  </form>
</section>
<script>
(() => {
  const form = document.getElementById("appearance"), saved = document.getElementById("appSaved");
  const defaults = { mode: "light", accent: "blue", sidebar: "dark", density: "comfortable", text: "normal" };
  const read = () => { try { return Object.assign({}, defaults, JSON.parse(localStorage.getItem("hris-appearance") || "{}")); } catch (e) { return { ...defaults }; } };
  const fill = (s) => Object.entries(s).forEach(([k, v]) => { const i = form.querySelector(`input[name="${k}"][value="${v}"]`); if (i) i.checked = true; });
  fill(read());
  let t;
  form.addEventListener("change", () => {
    const s = {}; new FormData(form).forEach((v, k) => { s[k] = v; });
    window.HRIS.applyAppearance(Object.assign({}, defaults, s));
    saved.textContent = "Saved"; clearTimeout(t); t = setTimeout(() => { saved.textContent = ""; }, 1500);
  });
  document.getElementById("appReset").addEventListener("click", () => { window.HRIS.applyAppearance({ ...defaults }); fill(defaults); saved.textContent = "Reset"; });
  document.addEventListener("hris:appearance", (e) => fill(Object.assign({}, defaults, e.detail)));
})();
</script>
<?php layout_end();
