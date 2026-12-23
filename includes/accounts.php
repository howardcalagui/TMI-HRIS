<?php
/**
 * Login account for an employee (users + user_roles), managed from the employee profile.
 * Employees sign in with their Employee ID; the email is the account's contact address and must be unique.
 *   handle_account_post($op, $user)   ops: account_create, account_password, account_2fa_reset, account_unlock, account_companies, account_toggle, account_role
 *   render_account_panel($emp)
 */

require_once __DIR__ . '/twofa.php';
require_once __DIR__ . '/access_lib.php';

/** Access levels with what each one gets (shown when creating an account). */
const ACCOUNT_ROLES = [
    'staff'       => 'Employee / Staff — biometrics: face clock-in and own attendance',
    'hr_staff'    => 'HR Staff (Coordinator) — DTR and adding new users; no 201 files',
    'supervisor'  => 'Supervisor — own team\'s attendance, leave and overtime, team approvals',
    'finance'     => 'Finance — payroll only; no 201 files',
    'it_admin'    => 'IT / Admin — IT clearance (account deactivation) and separation approval (IT/Admin step)',
    'management'  => 'Management — salary adjustment final approval, reports and team view',
    'hr_head'     => 'HR Supervisor — all HR modules for the assigned company, including 201 files and user accounts',
    'super_admin' => 'Super Admin (Owner) — every module, every company, all accounts and access levels',
];

/** Placeholder email when the employee has none (users.email is required and unique). */
function account_email(array $emp, string $typed): string
{
    $typed = strtolower(trim($typed));
    if ($typed !== '') return $typed;
    if (!empty($emp['email'])) return strtolower($emp['email']);
    return strtolower(preg_replace('/[^A-Za-z0-9._-]/', '', $emp['employee_no'])) . '@hris.local';
}

/**
 * Creates the login of a registered employee. Username = Employee ID (employees.employee_no).
 * Returns [user id, null] or [null, error message].
 */
function create_user_account(array $emp, string $email, string $role, string $password, string $confirm, array $actor): array
{
    $db = db();
    if (account_for_employee((int) $emp['id'])) return [null, 'This employee already has an account.'];
    if (in_array($emp['employment_status'], ['separated', 'inactive'], true) || $emp['deleted_at'] !== null) return [null, 'Only active employees can get an account.'];
    if (!isset(assignable_roles()[$role])) return [null, 'Choose an access level you are allowed to give.'];
    $email = account_email($emp, $email);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return [null, 'Enter a valid email address, or leave it blank.'];
    if ($msg = account_password_error($password, $confirm)) return [null, $msg];
    $stmt = $db->prepare('SELECT 1 FROM users WHERE email = ?');
    $stmt->bind_param('s', $email);
    $stmt->execute();
    $dup = (bool) $stmt->get_result()->fetch_row();
    $stmt->close();
    if ($dup) return [null, 'Another account already uses ' . $email . '.'];
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $name = $emp['first_name'] . ' ' . $emp['last_name'];
    $eid = (int) $emp['id'];
    $cid = (int) $emp['company_id'];
    $db->begin_transaction();
    $stmt = $db->prepare('INSERT INTO users (employee_id, name, email, password, is_active) VALUES (?, ?, ?, ?, 1)');
    $stmt->bind_param('isss', $eid, $name, $email, $hash);
    $stmt->execute();
    $uid = (int) $db->insert_id;
    $stmt->close();
    set_account_role($uid, $cid, $role);
    audit($cid, (int) $actor['id'], 'users', $uid, 'created', ['username' => $emp['employee_no'], 'email' => $email, 'role' => $role]);
    $db->commit();
    require_once __DIR__ . '/password_policy.php';
    pp_password_set($uid, true);          // set by HR / admin: the employee chooses their own password at the first sign-in
    return [$uid, null];
}

function account_for_employee(int $employeeId): ?array
{
    $stmt = db()->prepare('SELECT * FROM users WHERE employee_id = ? ORDER BY is_active DESC, id LIMIT 1');
    $stmt->bind_param('i', $employeeId);
    $stmt->execute();
    $u = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$u) return null;
    $u['roles'] = array_column(db()->query('SELECT r.name FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ' . (int) $u['id'])->fetch_all(MYSQLI_ASSOC), 'name');
    return $u;
}

/** Roles the signed-in user may hand out. */
function assignable_roles(): array
{
    $all = [];
    foreach (role_labels() as $code => $label) $all[$code] = ACCOUNT_ROLES[$code] ?? ($label . ' — custom access level');
    if (is_super_admin()) return $all;                                                   // Owner: every level
    if (!user_can('users.manage')) return array_intersect_key($all, ['staff' => 1]);      // "add new users" only: Employee / Staff
    unset($all['super_admin'], $all['hr_head'], $all['finance'], $all['management'], $all['it_admin']);   // HR Supervisor: staff-type levels and custom levels
    return $all;
}

/** May the signed-in user change this account? Only administrators change Administrator and HR Head accounts. */
function can_manage_account(array $acct): bool
{
    return is_super_admin() || !array_intersect(['super_admin', 'hr_head'], $acct['roles']);
}

function account_password_error(string $pw, string $confirm): ?string
{
    if (strlen($pw) < PASSWORD_MIN_LENGTH) return 'Use at least ' . PASSWORD_MIN_LENGTH . ' characters.';
    if (strlen($pw) > 72) return 'Use at most 72 characters.';
    if (!preg_match('/[A-Za-z]/', $pw) || !preg_match('/\d/', $pw)) return 'Use both letters and numbers.';
    if ($pw !== $confirm) return 'The two passwords do not match.';
    return null;
}

function set_account_role(int $userId, int $companyId, string $role): void
{
    $roleId = ensure_role($role);
    // the person keeps the companies they can see; the access level is the same in each
    $companies = array_map('intval', array_column(db_rows('SELECT DISTINCT company_id FROM user_roles WHERE user_id = ?', [$userId]), 'company_id'));
    if (!in_array($companyId, $companies, true)) $companies[] = $companyId;
    db_exec('DELETE FROM user_roles WHERE user_id = ?', [$userId]);
    foreach ($companies as $c) db_exec('INSERT INTO user_roles (user_id, role_id, company_id) VALUES (?, ?, ?)', [$userId, $roleId, $c]);
    access_bump();
}

function handle_account_post(string $op, array $user, ?string $back = null): void
{
    if (!user_can('users.manage')) {
        require_permission('users.create');                                              // HR Staff (Coordinator): new accounts only
        if ($op !== 'account_create') { flash('bad', 'Your access level may only add new user accounts.'); redirect($back ?? 'users.php'); }
    }
    $db = db();
    $empId = (int) ($_POST['id'] ?? 0);
    $emp = find_employee_basic($empId);
    $back ??= 'register_employee.php?action=view&id=' . $empId . '#account';
    if (!$emp) { flash('bad', 'That employee was not found.'); redirect('register_employee.php'); }
    $cid = (int) $emp['company_id'];
    $acct = account_for_employee($empId);
    $isSelf = $acct && (int) $acct['id'] === (int) $user['id'];
    $roles = assignable_roles();

    if ($op === 'account_create') {
        $full = db()->query('SELECT * FROM employees WHERE id = ' . $empId)->fetch_assoc();
        [$uid, $err] = create_user_account($full, post_str('email', 150), (string) ($_POST['role'] ?? 'staff'),
                                           (string) ($_POST['password'] ?? ''), (string) ($_POST['password_confirm'] ?? ''), $user);
        if ($err) flash('bad', 'Account not created: ' . $err);
        else flash('ok', 'Account created. Username: ' . $emp['employee_no'] . ' (the Employee ID) with the password you set.');
        redirect($back);
    }

    if (!$acct) { flash('bad', 'This employee has no login yet.'); redirect($back); }
    $uid = (int) $acct['id'];
    if (!can_manage_account($acct)) { flash('bad', 'Only an administrator can change Administrator and HR Head accounts.'); redirect($back); }

    if ($op === 'account_password') {
        $msg = account_password_error((string) ($_POST['password'] ?? ''), (string) ($_POST['password_confirm'] ?? ''));
        if ($msg) { flash('bad', 'Password not changed: ' . $msg); redirect($back); }
        $hash = password_hash((string) $_POST['password'], PASSWORD_DEFAULT);
        $stmt = $db->prepare('UPDATE users SET password = ? WHERE id = ?');
        $stmt->bind_param('si', $hash, $uid);
        $stmt->execute();
        $stmt->close();
        audit($cid, (int) $user['id'], 'users', $uid, 'password_reset');
        require_once __DIR__ . '/password_policy.php';
        pp_password_set($uid, (int) $uid !== (int) $user['id']);   // reset by someone else: must be changed at the next sign-in
        flash('ok', 'Password changed. Give it to the employee privately.');
    } elseif ($op === 'account_2fa_reset') {
        // Lost phone: clears the user's two-factor; they set it up again at their next sign-in (required roles are sent to Settings)
        if ($isSelf) { flash('bad', 'Reset your own two-factor in Settings.'); redirect($back); }
        require_once __DIR__ . '/twofa.php';
        twofa_disable($uid);
        audit($cid, (int) $user['id'], 'users', $uid, 'two_factor_reset');
        flash('ok', 'Two-factor sign-in was reset. The employee sets it up again after signing in with their password.');
    } elseif ($op === 'account_toggle') {
        if ($isSelf) { flash('bad', 'You cannot disable your own login.'); redirect($back); }
        $active = (int) !$acct['is_active'];
        $db->query("UPDATE users SET is_active = $active WHERE id = $uid");
        audit($cid, (int) $user['id'], 'users', $uid, $active ? 'enabled' : 'disabled');
        flash('ok', $active ? 'Login enabled.' : 'Login disabled. They are signed out on their next click.');
    } elseif ($op === 'account_unlock') {
        // Locked after wrong passwords: unlock now instead of waiting (only this account; the count starts again)
        audit($cid, (int) $user['id'], 'users', $uid, 'login_unlocked', ['employee_no' => $emp['employee_no']]);
        flash('ok', 'Sign-in unlocked for ' . $emp['employee_no'] . '. They can sign in now.');
    } elseif ($op === 'account_companies') {
        // Super Admin (Owner): the companies this person can see (the same access level in each)
        if (!is_super_admin()) { flash('bad', 'Only the Super Admin chooses viewable companies.'); redirect($back); }
        $pick = array_values(array_intersect(array_map('intval', (array) ($_POST['companies'] ?? [])), array_map('intval', array_column(db_rows('SELECT id FROM companies'), 'id'))));
        if (!$pick) { flash('bad', 'Keep at least one company.'); redirect($back); }
        $role = primary_role($acct['roles']);
        $roleId = ensure_role($role);
        $phList = db_in(count($pick));                      // ?, ?, … placeholders; the ids are bound
        db_exec("DELETE FROM user_roles WHERE user_id = ? AND company_id NOT IN ($phList)", array_merge([$uid], $pick));
        foreach ($pick as $c) {
            if (!db_value('SELECT 1 FROM user_roles WHERE user_id = ? AND company_id = ?', [$uid, $c])) db_exec('INSERT INTO user_roles (user_id, role_id, company_id) VALUES (?, ?, ?)', [$uid, $roleId, $c]);
        }
        access_bump();
        audit($cid, (int) $user['id'], 'users', $uid, 'companies_changed', ['companies' => $pick]);
        flash('ok', 'Viewable companies saved (' . count($pick) . ').');
    } elseif ($op === 'account_role') {
        $role = (string) ($_POST['role'] ?? '');
        if (!isset($roles[$role])) { flash('bad', 'Choose an access level you are allowed to give.'); redirect($back); }
        if ($isSelf && $role !== 'super_admin' && in_array('super_admin', $acct['roles'], true)) { flash('bad', 'You cannot remove your own administrator role.'); redirect($back); }
        set_account_role($uid, $cid, $role);
        audit($cid, (int) $user['id'], 'users', $uid, 'role_changed', ['role' => $role], null, ['roles' => $acct['roles']]);
        flash('ok', 'Access level changed to ' . (role_labels()[$role] ?? $role) . '. It applies at once.');
    }
    redirect($back);
}

function render_account_panel(array $emp, bool $isDeleted, string $action = 'register_employee.php'): void
{
    $acct = account_for_employee((int) $emp['id']);
    $roles = assignable_roles();
    $csrf = e(csrf_token());
    $id = (int) $emp['id'];
    $locked = $acct && !can_manage_account($acct);
    $pwFields = '<label class="field"><span class="field__label">Password</span><input class="input" type="password" name="password" minlength="' . PASSWORD_MIN_LENGTH . '" maxlength="72" autocomplete="new-password" required></label>'
              . '<label class="field"><span class="field__label">Confirm password</span><input class="input" type="password" name="password_confirm" maxlength="72" autocomplete="new-password" required></label>';
    echo '<section class="panel" id="account"><div class="panel__head"><h2>Login account</h2>';
    if ($acct) echo $acct['is_active'] ? ui_chip('active', 'Active') : ui_chip('cancelled', 'Disabled');
    echo '</div>';
    if (!$acct) {
        echo '<p class="muted">No login yet. Employees need one to file leave and overtime, and supervisors need one to approve.</p>';
        if ($isDeleted) { echo '</section>'; return; }
        echo '<form method="post" action="' . e($action) . '" class="form-grid" autocomplete="off"><input type="hidden" name="csrf_token" value="' . $csrf . '">'
           . '<input type="hidden" name="op" value="account_create"><input type="hidden" name="id" value="' . $id . '">'
           . '<div class="field field--wide"><span class="field__label">Username</span><span class="input input--static mono">' . e($emp['employee_no']) . '</span><span class="field__hint">The Employee ID is the username.</span></div>'
           . '<label class="field field--wide"><span class="field__label">Email (optional)</span><input class="input" type="email" name="email" maxlength="150" value="' . e((string) ($emp['email'] ?? '')) . '"></label>'
           . '<label class="field field--wide"><span class="field__label">Access level</span><select class="input" name="role">' . ui_options($roles, 'staff') . '</select></label>'
           . $pwFields
           . '<p class="field__hint field--wide">Signs in with Employee ID <strong>' . e($emp['employee_no']) . '</strong>. At least ' . PASSWORD_MIN_LENGTH . ' characters with letters and numbers.</p>'
           . '<div class="form-actions field--wide"><button class="btn btn--primary btn--sm" type="submit">Create login</button></div></form></section>';
        return;
    }
    echo '<dl class="facts"><div><dt>Username</dt><dd class="mono">' . e($emp['employee_no']) . '</dd></div>'
       . '<div><dt>Email</dt><dd>' . e($acct['email']) . '</dd></div>'
       . '<div><dt>Access level</dt><dd>' . e(role_label($acct['roles'])) . '</dd></div>'
       . '<div><dt>Last sign-in</dt><dd>' . ($acct['last_login_at'] ? e(date('M j, Y g:i A', strtotime($acct['last_login_at']))) : 'Never') . '</dd></div>'
       . (function () use ($acct) { require_once __DIR__ . '/twofa.php'; $t = twofa_user((int) $acct['id']);
            return '<div><dt>Two-factor sign-in</dt><dd>' . ($t && $t['two_factor_enabled_at'] ? 'On since ' . e(date('M j, Y', strtotime($t['two_factor_enabled_at']))) : (twofa_required($acct['roles']) ? '<span class="neg">Not set up (required)</span>' : 'Off')) . '</dd></div>'; })()
       . '</dl>';
    if ($locked) { echo '<p class="field__hint">Only an administrator can change Administrator and HR Head accounts.</p></section>'; return; }
    if (!user_can('users.manage')) { echo '<p class="muted small">Your access level may add new accounts only.</p></section>'; return; }
    $current = primary_role($acct['roles']);
    echo '<details class="acct-actions"><summary>Change access level</summary><form method="post" action="' . e($action) . '" class="inline-row"><input type="hidden" name="csrf_token" value="' . $csrf . '">'
       . '<input type="hidden" name="op" value="account_role"><input type="hidden" name="id" value="' . $id . '">'
       . '<select class="input" name="role" aria-label="Role">' . ui_options($roles, $current) . '</select><button class="btn btn--ghost btn--sm" type="submit">Save access level</button></form></details>';
    $fails = login_account_failures((string) $emp['employee_no']);
    if ($fails >= LOGIN_MAX_PER_ACCOUNT) {
        echo '<div class="note note--warn"><span><strong>Sign-in locked</strong> after ' . (int) $fails . ' wrong passwords (unlocks by itself within '
           . LOGIN_LOCK_MINUTES . ' minutes). Other accounts are not affected.</span> '
           . ui_post_button($action, ['op' => 'account_unlock', 'id' => $id], 'Unlock now', 'btn btn--primary btn--sm', 'Unlock sign-in for this account now?') . '</div>';
    } elseif ($fails > 0) {
        echo '<p class="muted small">' . (int) $fails . ' wrong password(s) recently; the account locks at ' . LOGIN_MAX_PER_ACCOUNT . '.</p>';
    }
    if (is_super_admin()) {
        $mine = array_map('intval', array_column(db_rows('SELECT DISTINCT company_id FROM user_roles WHERE user_id = ?', [(int) $acct['id']]), 'company_id'));
        $boxes = '';
        foreach (db_rows('SELECT id, name FROM companies ORDER BY name') as $co) {
            $boxes .= '<label class="check"><input type="checkbox" name="companies[]" value="' . (int) $co['id'] . '"' . (in_array((int) $co['id'], $mine, true) ? ' checked' : '') . '> ' . e($co['name']) . '</label>';
        }
        echo '<details class="acct-actions"><summary>Viewable companies (' . count($mine) . ')</summary><form method="post" action="' . e($action) . '"><input type="hidden" name="csrf_token" value="' . $csrf . '">'
           . '<input type="hidden" name="op" value="account_companies"><input type="hidden" name="id" value="' . $id . '"><div class="checks-row">' . $boxes . '</div>'
           . '<p class="field__hint">The person sees the records of the ticked companies only, with the same access level in each.</p><button class="btn btn--ghost btn--sm" type="submit">Save companies</button></form></details>';
    }
    echo '<details class="acct-actions"><summary>Reset password</summary><form method="post" action="' . e($action) . '" class="form-grid" autocomplete="off"><input type="hidden" name="csrf_token" value="' . $csrf . '">'
       . '<input type="hidden" name="op" value="account_password"><input type="hidden" name="id" value="' . $id . '">' . $pwFields
       . '<div class="form-actions field--wide"><button class="btn btn--ghost btn--sm" type="submit">Set password</button></div></form></details>';
    if (($t2 = twofa_user((int) $acct['id'])) && $t2['two_factor_enabled_at'] && (int) $acct['id'] !== (int) (current_user()['id'] ?? 0)) {
        echo '<div class="acct-toggle">' . ui_post_button($action, ['op' => 'account_2fa_reset', 'id' => $id], 'Reset two-factor (lost phone)', 'btn btn--ghost btn--sm',
                                                         'Reset this employee\'s two-factor sign-in? They will set it up again after signing in with their password.') . '</div>';
    }
    echo '<div class="acct-toggle">' . ui_post_button($action, ['op' => 'account_toggle', 'id' => $id], $acct['is_active'] ? 'Disable login' : 'Enable login',
            $acct['is_active'] ? 'btn btn--danger-ghost btn--sm' : 'btn btn--ghost btn--sm', $acct['is_active'] ? 'Disable this login? The employee cannot sign in until it is enabled again.' : null) . '</div>';
    echo '</section>';
}

/** Links to the employee's HR records with counts. */
function render_records_panel(array $emp): void
{
    $employeeId = (int) $emp['id'];
    $cid = (int) $emp['company_id'];
    $q = fn (string $v) => urlencode($v);
    $count = fn (string $sql) => (int) db()->query($sql)->fetch_row()[0];
    $links = [];
    if (user_can('documents.manage')) $links[] = ['employee_ids.php?employee=' . $employeeId, 'Government IDs', 'id-card', $count("SELECT COUNT(*) FROM employee_government_ids WHERE employee_id = $employeeId")];
    if (user_can('contracts.manage')) $links[] = ['contracts.php?q=' . $q($emp['employee_no']), 'Contracts', 'file-text', $count("SELECT COUNT(*) FROM employment_contracts WHERE employee_id = $employeeId")];
    if (user_can('trainings.manage')) $links[] = ['trainings.php?tab=records&q=' . $q($emp['first_name'] . ' ' . $emp['last_name']), 'Trainings', 'graduation', $count("SELECT COUNT(*) FROM employee_trainings WHERE employee_id = $employeeId")];
    if (user_can('leave.manage'))     $links[] = ['leave.php?action=apply&employee_id=' . $employeeId, 'File leave for them', 'calendar-plus', null];
    if (user_can('leave.admin'))      $links[] = ['leave_admin.php?company=' . $cid . '&tab=credits&employee=' . $employeeId, 'Leave credits', 'calendar', null];
    if (user_can('overtime.manage'))  $links[] = ['overtime.php?tab=all', 'Overtime requests', 'clock', $count("SELECT COUNT(*) FROM overtime_requests WHERE employee_id = $employeeId")];
    if (!$links) return;
    echo '<section class="panel"><h2>HR records</h2><ul class="line-list">';
    foreach ($links as [$url, $label, $ic, $n]) {
        echo '<li><a class="link-icon" href="' . e($url) . '">' . icon($ic) . e($label) . '</a>' . ($n !== null ? '<span class="muted">' . $n . '</span>' : '') . '</li>';
    }
    echo '</ul></section>';
}
