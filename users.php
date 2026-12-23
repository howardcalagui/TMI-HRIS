<?php
/**
 * users.php — User accounts (permission users.manage: Administrator, HR Head).
 *   1. The employee is registered first (Employees → Register) and gets an Employee ID.
 *   2. Here an account is created for a registered employee; the username IS the Employee ID.
 *   3. The employee signs in with that Employee ID and lands on the dashboard of their access level.
 * Super Admin (Owner) gives every level, chooses each person's viewable companies, resets any password and manages the
 * access levels (?tab=levels): create / rename / delete levels and tick the modules and sub-modules each may use.
 * HR Supervisor gives staff-type and custom levels; HR Staff (users.create) adds Employee / Staff accounts only.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/accounts.php';
require_once __DIR__ . '/includes/access_lib.php';
require_once __DIR__ . '/includes/edition.php';

$user = require_login();
ensure_permissions();
if (!user_can('users.manage')) require_permission('users.create');      // HR Staff (Coordinator): add new users only
$full = user_can('users.manage');
$db = db();
access_schema();
$labels = role_labels();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The form expired. Please try again.'); redirect('users.php'); }
    $op = (string) ($_POST['op'] ?? '');
    $empId = (int) ($_POST['id'] ?? 0);
    // ---- access levels (Super Admin / Owner only)
    if (str_starts_with($op, 'level_')) {
        if (!is_super_admin()) { flash('bad', 'Only the Super Admin (Owner) manages access levels.'); redirect('users.php'); }
        $code = (string) ($_POST['role'] ?? '');
        $label = trim(limit_text((string) ($_POST['label'] ?? ''), 100));
        $desc = trim(limit_text((string) ($_POST['description'] ?? ''), 300));
        $perms = array_values(array_intersect(array_map('strval', (array) ($_POST['perms'] ?? [])), array_keys(APP_PERMISSIONS)));
        if ($op === 'level_create') {
            if ($label === '') { flash('bad', 'Enter the name of the access level.'); redirect('users.php?tab=levels'); }
            if (in_array(mb_strtolower($label), array_map('mb_strtolower', $labels), true)) { flash('bad', 'An access level with that name exists.'); redirect('users.php?tab=levels'); }
            $copy = (string) ($_POST['copy'] ?? '');
            $start = isset($labels[$copy]) ? ($copy === 'super_admin' ? array_keys(APP_PERMISSIONS) : role_permission_names($copy)) : [];
            $code = role_create($label, $desc, $start);
            access_bump();
            audit(null, (int) $user['id'], 'roles', 0, 'access_level_created', ['code' => $code, 'label' => $label, 'copied_from' => $copy ?: null]);
            flash('ok', "Access level “{$label}” created — tick its modules below.");
            redirect('users.php?tab=levels&role=' . urlencode($code));
        }
        if (!isset($labels[$code])) { flash('bad', 'Access level not found.'); redirect('users.php?tab=levels'); }
        if ($op === 'level_save') {
            if ($label === '') { flash('bad', 'Enter the name of the access level.'); redirect('users.php?tab=levels&role=' . urlencode($code)); }
            $before = $code === 'super_admin' ? [] : role_permission_names($code);
            db_exec('UPDATE roles SET label = ?, description = ? WHERE name = ?', [$label, $desc ?: null, $code]);
            if ($code !== 'super_admin') role_set_permissions($code, $perms);
            access_bump();
            audit(null, (int) $user['id'], 'roles', 0, 'access_level_saved', ['code' => $code, 'label' => $label, 'added' => array_values(array_diff($perms, $before)), 'removed' => array_values(array_diff($before, $perms))]);
            flash('ok', "“{$label}” saved. It applies at once to everyone with this access level.");
            redirect('users.php?tab=levels&role=' . urlencode($code));
        }
        if ($op === 'level_delete') {
            $custom = (int) db_value('SELECT is_custom FROM roles WHERE name = ?', [$code]);
            if (!$custom) { flash('bad', 'Built-in access levels cannot be deleted; untick their modules instead.'); redirect('users.php?tab=levels'); }
            if (role_user_count($code) || db_value('SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE r.name = ?', [$code])) { flash('bad', 'Give the people with this level another level first.'); redirect('users.php?tab=levels&role=' . urlencode($code)); }
            $rid = (int) db_value('SELECT id FROM roles WHERE name = ?', [$code]);
            db_exec('DELETE FROM role_permissions WHERE role_id = ?', [$rid]);
            db_exec('DELETE FROM roles WHERE id = ? AND is_custom = 1', [$rid]);
            access_bump();
            audit(null, (int) $user['id'], 'roles', $rid, 'access_level_deleted', ['code' => $code, 'label' => $labels[$code]]);
            flash('ok', "Access level “{$labels[$code]}” deleted.");
            redirect('users.php?tab=levels');
        }
        redirect('users.php?tab=levels');
    }
    if (str_starts_with($op, 'account_')) {
        $back = $op === 'account_create' ? 'users.php' : 'users.php?action=edit&employee=' . $empId;
        handle_account_post($op, $user, $back);
    }
    redirect('users.php');
}

$cf = company_filter('e.company_id');
$roleOf = "(SELECT GROUP_CONCAT(r.name) FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = u.id)";

// ---------------- Access levels (Super Admin / Owner) ----------------
$tabsNav = is_super_admin() ? '<nav class="subnav" aria-label="User accounts"><a href="users.php"' . (($_GET['tab'] ?? '') !== 'levels' ? ' aria-current="page"' : '') . '>Accounts</a>'
         . '<a href="users.php?tab=levels"' . (($_GET['tab'] ?? '') === 'levels' ? ' aria-current="page"' : '') . '>Access levels</a></nav>' : '';
if (($_GET['tab'] ?? '') === 'levels') {
    if (!is_super_admin()) { flash('bad', 'Only the Super Admin (Owner) manages access levels.'); redirect('users.php'); }
    $edit = (string) ($_GET['role'] ?? '');
    layout_start('Access levels', 'users');
    ?>
    <section class="page-head"><div><h1>Access levels</h1><p class="muted">Tick the modules and sub-modules each access level may use. The ticks are enforced on every page — an unticked sub-module is closed, not only hidden — and apply at once.</p></div></section>
    <?= $tabsNav ?>
    <?php if ($edit !== '' && isset($labels[$edit])):
        $row = db_row('SELECT * FROM roles WHERE name = ?', [$edit]) ?: [];
        $has = $edit === 'super_admin' ? array_keys(APP_PERMISSIONS) : role_permission_names($edit);
        $byModule = [];
        foreach (APP_PERMISSIONS as $perm => $mod) $byModule[$mod][] = $perm;
        $order = array_merge(array_keys(MODULE_LABELS), array_diff(array_keys($byModule), array_keys(MODULE_LABELS)));
        $owner = $edit === 'super_admin';
    ?>
      <form method="post" action="users.php" class="panel emp-form" id="levelForm"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="level_save"><input type="hidden" name="role" value="<?= e($edit) ?>">
        <p class="crumbs"><a href="users.php?tab=levels">Access levels</a> / <?= e($labels[$edit]) ?></p>
        <div class="form-grid"><label class="field"><span class="field__label">Name</span><input class="input" name="label" maxlength="100" required value="<?= e($labels[$edit]) ?>"></label>
          <label class="field"><span class="field__label">Description</span><input class="input" name="description" maxlength="300" value="<?= e((string) ($row['description'] ?? (ACCOUNT_ROLES[$edit] ?? ''))) ?>"></label></div>
        <p class="muted small"><?= role_user_count($edit) ?> active account(s) · <?= $owner ? 'every module (always)' : count($has) . ' sub-module(s) ticked' ?><?= (int) ($row['is_custom'] ?? 0) ? ' · custom level' : ' · built-in level' ?></p>
        <?php if ($owner): ?><div class="note note--info"><?= icon('info') ?><span>The Super Admin (Owner) always has every module and sub-module in every company; it cannot be limited, so the Owner can never be locked out.</span></div><?php endif; ?>
        <div class="acl-grid">
          <?php foreach ($order as $mod): if (empty($byModule[$mod])) continue; $off = false;
            foreach (['payroll' => 'payroll.php', 'recruitment' => 'recruitment.php', 'performance' => 'evaluations.php', 'trainings' => 'trainings.php', 'medical' => 'medical.php', 'employee_relations' => 'employee_relations.php', 'assets' => 'property.php', 'offboarding' => 'separations.php', 'communication' => 'announcements.php', 'tickets' => 'hr_tickets.php'] as $m => $pg) if ($m === $mod && !app_module_allowed($pg)) $off = true; ?>
            <fieldset class="acl-mod"><legend><label class="check"><input type="checkbox" class="js-mod"<?= $owner ? ' checked disabled' : '' ?>> <strong><?= e(MODULE_LABELS[$mod] ?? ucwords(str_replace('_', ' ', $mod))) ?></strong></label><?= $off ? ' <span class="chip chip--muted chip--xs">turned off in this edition</span>' : '' ?></legend>
              <?php foreach ($byModule[$mod] as $perm): ?>
                <label class="check acl-sub"><input type="checkbox" name="perms[]" value="<?= e($perm) ?>"<?= in_array($perm, $has, true) ? ' checked' : '' ?><?= $owner ? ' disabled' : '' ?>> <?= e(PERMISSION_LABELS[$perm] ?? $perm) ?> <span class="muted small mono"><?= e($perm) ?></span></label>
              <?php endforeach; ?>
            </fieldset>
          <?php endforeach; ?>
        </div>
        <div class="form-actions"><a class="btn btn--ghost" href="users.php?tab=levels">Back</a><button class="btn btn--primary" type="submit">Save access level</button></div>
      </form>
      <?php if ((int) ($row['is_custom'] ?? 0)): ?><div class="panel"><?= ui_post_button('users.php', ['op' => 'level_delete', 'role' => $edit], 'Delete this access level', 'btn btn--danger-ghost btn--sm', 'Delete this access level? Only possible when nobody has it.') ?></div><?php endif; ?>
      <script>(() => { document.querySelectorAll(".acl-mod").forEach((fs) => { const all = fs.querySelector(".js-mod"), subs = [...fs.querySelectorAll('input[name="perms[]"]')];
        const sync = () => { const n = subs.filter((x) => x.checked).length; all.checked = n === subs.length; all.indeterminate = n > 0 && n < subs.length; };
        all.addEventListener("change", () => { subs.forEach((x) => { if (!x.disabled) x.checked = all.checked; }); sync(); }); subs.forEach((x) => x.addEventListener("change", sync)); if (!all.disabled) sync(); }); })();</script>
    <?php else: ?>
      <div class="grid gap-5 xl:grid-cols-3">
        <form method="post" action="users.php" class="panel emp-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="level_create">
          <h2>New access level</h2>
          <label class="field"><span class="field__label">Name</span><input class="input" name="label" maxlength="100" required placeholder="e.g. Payroll Clerk"></label>
          <label class="field"><span class="field__label">Description</span><input class="input" name="description" maxlength="300"></label>
          <label class="field"><span class="field__label">Start from (optional)</span><select class="input" name="copy"><?= ui_options($labels, '', 'Nothing ticked') ?></select></label>
          <button class="btn btn--primary btn--sm" type="submit">Create and choose modules</button></form>
        <section class="panel xl:col-span-2"><h2>Access levels</h2>
          <div class="table-wrap"><table class="data"><thead><tr><th scope="col">Access level</th><th scope="col">Description</th><th scope="col" class="num">Accounts</th><th scope="col" class="num">Sub-modules</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead><tbody>
          <?php foreach ($labels as $code => $l): $rr = db_row('SELECT description, is_custom FROM roles WHERE name = ?', [$code]) ?: []; ?>
            <tr><td><strong><?= e($l) ?></strong><?= (int) ($rr['is_custom'] ?? 0) ? ' <span class="chip chip--xs chip--muted">custom</span>' : '' ?></td>
              <td class="small"><?= e((string) ($rr['description'] ?? '') ?: (string) preg_replace('/^[^—]*—\s*/', '', ACCOUNT_ROLES[$code] ?? '')) ?></td>
              <td class="num"><?= role_user_count($code) ?></td><td class="num"><?= $code === 'super_admin' ? 'all' : count(role_permission_names($code)) ?></td>
              <td class="actions"><a class="btn btn--ghost btn--sm" href="users.php?tab=levels&role=<?= e(urlencode($code)) ?>">Modules</a></td></tr>
          <?php endforeach; ?></tbody></table></div></section>
      </div>
    <?php endif;
    layout_end(); exit;
}

// ---------------- Edit one account ----------------
if (($_GET['action'] ?? '') === 'edit') {
    if (!$full) { flash('bad', 'Your access level may only add new user accounts.'); redirect('users.php'); }
    $emp = find_employee_basic((int) get_id('employee'));
    if (!$emp) { flash('bad', 'Employee not found.'); redirect('users.php'); }
    layout_start('User account', 'users');
    ?>
    <section class="page-head"><div><p class="crumbs"><a href="users.php">User accounts</a> / <?= e($emp['employee_no']) ?></p>
      <h1><?= e($emp['full_name']) ?></h1><p class="muted">Username <span class="mono"><?= e($emp['employee_no']) ?></span></p></div>
      <a class="btn btn--ghost" href="register_employee.php?action=view&id=<?= (int) $emp['id'] ?>" data-no-icon><?= icon('user') ?>Employee record</a></section>
    <div class="max-w-xl"><?php render_account_panel($emp, false, 'users.php'); ?></div>
    <?php layout_end(); exit;
}

// ---------------- List + create ----------------
$accounts = $db->query("SELECT u.id, u.email, u.is_active, u.last_login_at, u.created_at, e.id AS employee_id, e.employee_no, e.first_name, e.last_name,
                               e.employment_status, p.title AS position_title, $roleOf AS roles
                        FROM users u JOIN employees e ON e.id = u.employee_id LEFT JOIN positions p ON p.id = e.position_id
                        WHERE $cf ORDER BY e.last_name, e.first_name")->fetch_all(MYSQLI_ASSOC);
$without = $db->query("SELECT e.id, e.employee_no, e.first_name, e.last_name, e.email, p.title AS position_title FROM employees e
                       LEFT JOIN positions p ON p.id = e.position_id
                       WHERE e.deleted_at IS NULL AND e.employment_status IN ('active','on_leave') AND $cf
                       AND NOT EXISTS (SELECT 1 FROM users u WHERE u.employee_id = e.id) ORDER BY e.last_name, e.first_name")->fetch_all(MYSQLI_ASSOC);
$byRole = array_fill_keys(array_keys($labels), 0);
foreach ($accounts as &$a) {
    $a['roles'] = $a['roles'] ? explode(',', $a['roles']) : [];
    $a['primary'] = primary_role($a['roles']);
    if ($a['is_active'] && isset($byRole[$a['primary']])) $byRole[$a['primary']]++;
}
unset($a);
$roles = assignable_roles();
$badge = ['super_admin' => 'bg-orange-100 text-orange-800', 'hr_head' => 'bg-violet-100 text-violet-800', 'hr_staff' => 'bg-fuchsia-100 text-fuchsia-800',
          'supervisor' => 'bg-emerald-100 text-emerald-800', 'staff' => 'bg-blue-100 text-blue-800',
          'management' => 'bg-sky-100 text-sky-800', 'finance' => 'bg-amber-100 text-amber-800', 'it_admin' => 'bg-slate-200 text-slate-800'];
$preselect = (int) get_id('employee');

layout_start('User accounts', 'users');
?>
<section class="page-head"><div><h1>User accounts</h1>
  <p class="muted">Accounts are created for registered employees. The username is the Employee ID.</p></div>
  <?php if (user_can('employees.create')): ?><a class="btn btn--ghost" href="register_employee.php?action=create">Register employee</a><?php endif; ?></section>
<?= $tabsNav ?>

<ol class="mb-5 grid list-none gap-3 p-0 md:grid-cols-3">
  <?php foreach ([['1', 'Register the employee', 'Employees → Register. The system assigns the Employee ID.'],
                  ['2', 'Create the account', 'Pick the registered employee below. The Employee ID becomes the username.'],
                  ['3', 'Sign in and test', 'They sign in with the Employee ID and see the dashboard of their access level.']] as [$n, $t, $d]): ?>
    <li class="flex gap-3 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
      <span class="grid size-8 flex-none place-items-center rounded-full bg-blue-600 text-sm font-bold text-white"><?= $n ?></span>
      <div><p class="m-0 font-semibold text-slate-900"><?= $t ?></p><p class="m-0 text-sm text-slate-500"><?= $d ?></p></div></li>
  <?php endforeach; ?>
</ol>

<div class="mb-5 grid grid-cols-2 gap-4 lg:grid-cols-4">
  <?php foreach ($labels as $r => $label): ?>
    <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
      <span class="inline-block rounded-md px-2 py-0.5 text-[11px] font-bold tracking-wide uppercase <?= $badge[$r] ?? 'bg-slate-100 text-slate-700' ?>"><?= e($label) ?></span>
      <p class="m-0 mt-2 text-2xl font-semibold text-slate-900"><?= $byRole[$r] ?></p><p class="m-0 text-xs text-slate-500">active account(s)</p>
    </div>
  <?php endforeach; ?>
</div>

<div class="grid gap-5 xl:grid-cols-3">
  <section class="panel xl:col-span-1" id="create" aria-labelledby="createH">
    <h2 id="createH">Create an account</h2>
    <?php if (!$without): ?>
      <p class="muted">Every active registered employee already has an account. Register a new employee first.</p>
    <?php else: ?>
    <form method="post" action="users.php" class="grid gap-1" autocomplete="off" id="createForm">
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="account_create">
      <label class="field"><span class="field__label">Registered employee</span>
        <select class="input" name="id" id="newEmp" required>
          <option value="">Select an employee</option>
          <?php foreach ($without as $w): ?>
            <option value="<?= (int) $w['id'] ?>" data-no="<?= e($w['employee_no']) ?>" data-email="<?= e((string) $w['email']) ?>"<?= $preselect === (int) $w['id'] ? ' selected' : '' ?>><?= e($w['last_name'] . ', ' . $w['first_name'] . ' — ' . $w['employee_no']) ?></option>
          <?php endforeach; ?>
        </select>
        <span class="field__hint"><?= count($without) ?> registered employee(s) without an account.</span></label>
      <div class="field"><span class="field__label">Username (Employee ID)</span><span class="input input--static mono" id="newUsername">—</span></div>
      <label class="field"><span class="field__label">Access level</span><select class="input" name="role" id="newRole"><?= ui_options(array_map(fn ($d) => strtok($d, '—'), $roles), 'staff') ?></select>
        <span class="field__hint" id="roleHint"><?= e(ACCOUNT_ROLES['staff']) ?></span></label>
      <label class="field"><span class="field__label">Email (optional)</span><input class="input" type="email" name="email" id="newEmail" maxlength="150" placeholder="Uses the employee's email if blank"></label>
      <label class="field"><span class="field__label">Password</span><input class="input" type="password" name="password" minlength="<?= PASSWORD_MIN_LENGTH ?>" maxlength="72" autocomplete="new-password" required></label>
      <label class="field"><span class="field__label">Confirm password</span><input class="input" type="password" name="password_confirm" maxlength="72" autocomplete="new-password" required>
        <span class="field__hint">At least <?= PASSWORD_MIN_LENGTH ?> characters, letters and numbers.</span></label>
      <button class="btn btn--primary mt-2" type="submit">Create account</button>
    </form>
    <script>
      (() => { const sel = document.getElementById('newEmp'), u = document.getElementById('newUsername'), em = document.getElementById('newEmail');
        const role = document.getElementById('newRole'), hint = document.getElementById('roleHint');
        const hints = <?= json_encode(array_map(fn ($d) => $d, $roles), JSON_HEX_TAG) ?>;
        const sync = () => { const o = sel.selectedOptions[0]; u.textContent = o && o.dataset.no ? o.dataset.no : '—'; if (o && !em.value) em.placeholder = o.dataset.email || "Uses the employee's email if blank"; };
        sel.addEventListener('change', sync); sync(); role.addEventListener('change', () => { hint.textContent = hints[role.value] || ''; }); })();
    </script>
    <?php endif; ?>
  </section>

  <section class="panel xl:col-span-2" aria-labelledby="listH">
    <h2 id="listH">Accounts</h2>
    <?php if (!$accounts): ?><p class="empty">No accounts yet.</p><?php else: ?>
    <div class="table-wrap"><table class="data" data-datatable>
      <thead><tr><th scope="col">Username</th><th scope="col">Name</th><th scope="col">Access level</th><th scope="col">Status</th><th scope="col" class="col-opt">Last sign-in</th><th scope="col" class="no-sort"><span class="sr-only">Actions</span></th></tr></thead>
      <tbody><?php foreach ($accounts as $a): ?><tr>
        <td class="mono"><?= e($a['employee_no']) ?></td>
        <td><span class="emp-name"><?= e($a['last_name'] . ', ' . $a['first_name']) ?></span><span class="emp-no"><?= e($a['position_title'] ?? $a['email']) ?></span></td>
        <td data-order="<?= array_search($a['primary'], array_keys($labels), true) ?>"><span class="inline-block rounded-md px-2 py-0.5 text-[11px] font-bold tracking-wide uppercase <?= $badge[$a['primary']] ?? 'bg-slate-100 text-slate-700' ?>"><?= e(($labels[$a['primary']] ?? $a['primary']) ?? 'No role') ?></span></td>
        <td><?= $a['is_active'] ? ui_chip('active', 'Active') : ui_chip('cancelled', 'Disabled') ?></td>
        <td class="col-opt" data-order="<?= e((string) $a['last_login_at']) ?>"><?= $a['last_login_at'] ? e(date('M j, Y g:i A', strtotime($a['last_login_at']))) : '<span class="text-slate-400">Never</span>' ?></td>
        <td class="row-actions"><?php if ($full): ?><a class="btn btn--ghost btn--sm" href="users.php?action=edit&employee=<?= (int) $a['employee_id'] ?>"><?= is_super_admin() ? 'Edit · reset password' : 'Edit' ?></a><?php endif; ?></td>
      </tr><?php endforeach; ?></tbody></table></div>
    <?php endif; ?>
  </section>
</div>
<?php layout_end();
