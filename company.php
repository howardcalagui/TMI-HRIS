<?php
/**
 * company.php — Company profile (companies) with logo, plus its HR policy (hr_policies).
 *   list · ?action=create · ?action=view&id= · ?action=edit&id= · POST op=save|delete|activate
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/access_lib.php';
require_once __DIR__ . '/includes/uploads.php';
require_once __DIR__ . '/includes/leave_lib.php';

$user = require_login();
ensure_permissions();
require_permission('company.manage');
$db = db();

const COMPANY_FIELDS = [
    'code' => 20, 'name' => 200, 'registered_name' => 200, 'trade_name' => 200, 'tin' => 20,
    'sss_employer_no' => 20, 'philhealth_employer_no' => 20, 'pagibig_employer_no' => 20,
    'address' => 1000, 'contact_number' => 50, 'email' => 150,
];
const LOGO_MAX_BYTES = 2 * 1024 * 1024;

function company_row(int $id): ?array
{
    $stmt = db()->prepare('SELECT c.*, (SELECT COUNT(*) FROM employees e WHERE e.company_id = c.id AND e.deleted_at IS NULL) AS employee_count
                           FROM companies c WHERE c.id = ? AND ' . company_filter('c.id'));
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/** HR policy + pay rules + leave types for a new company. */
function seed_company_defaults(int $companyId): void
{
    $db = db();
    $stmt = $db->prepare('INSERT IGNORE INTO hr_policies (company_id) VALUES (?)');
    $stmt->bind_param('i', $companyId);
    $stmt->execute();
    $stmt->close();
    foreach (DEFAULT_PAY_RULES as $code => $mult) {
        $desc = 'Default (DOLE)';
        $stmt = $db->prepare("INSERT IGNORE INTO pay_rules (company_id, rule_code, description, multiplier, effective_from) VALUES (?, ?, ?, ?, '2000-01-01')");
        $stmt->bind_param('issd', $companyId, $code, $desc, $mult);
        $stmt->execute();
        $stmt->close();
    }
    seed_leave_types($companyId);
}

$errors = [];
$form = null;
$policyForm = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) {
        flash('bad', 'The form expired. Please try again.');
        redirect('company.php');
    }
    $op = (string) ($_POST['op'] ?? '');
    $id = post_id('id');

    if ($op === 'twofa_policy') {
        if (!is_super_admin()) { flash('bad', 'Only an administrator can change two-factor sign-in.'); redirect('company.php'); }
        require_once __DIR__ . '/includes/twofa.php';
        $mode = (string) ($_POST['twofa_mode'] ?? '');
        $roles = array_values(array_intersect(array_map('strval', (array) ($_POST['twofa_roles'] ?? [])), array_keys(role_labels())));
        if (isset(TWO_FACTOR_MODES[$mode])) {
            if ($mode === 'required' && !$roles) { flash('bad', 'Choose at least one access level for “Required”.'); redirect('company.php#twofa-policy'); }
            $before = twofa_policy();
            twofa_set_policy($mode, $roles ?: $before['roles'], (int) $user['id']);
            audit(null, (int) $user['id'], 'app_settings', 0, 'two_factor_policy_changed', ['mode' => $mode, 'roles' => $roles], null, $before);
            flash('ok', 'Two-factor sign-in: ' . TWO_FACTOR_MODES[$mode] . ($mode === 'required' ? ' (' . implode(', ', array_map(fn ($r) => role_labels()[$r] ?? $r, $roles)) . ')' : '') . '.');
        }
        redirect('company.php#twofa-policy');
    }

    if ($op === 'edition') {
        if (!is_super_admin()) { flash('bad', 'Only an administrator can change the system modules.'); redirect('company.php'); }
        require_once __DIR__ . '/includes/edition.php';
        $ed = (string) ($_POST['edition'] ?? '');
        if (isset(EDITIONS[$ed])) {
            $before = app_edition();
            app_set_edition($ed, (int) $user['id']);
            audit(null, (int) $user['id'], 'app_settings', 0, 'edition_changed', ['edition' => $ed], null, ['edition' => $before]);
            flash('ok', 'System modules: ' . EDITIONS[$ed] . '.');
        }
        redirect('company.php#modules');
    }

    if ($op === 'save') {
        $existing = $id ? company_row($id) : null;
        if ($id && !$existing) { flash('bad', 'Company not found.'); redirect('company.php'); }
        $form = [];
        foreach (COMPANY_FIELDS as $f => $max) $form[$f] = post_str($f, $max);
        $form['code'] = strtoupper($form['code']);
        $form['email'] = strtolower($form['email']);
        $form['is_active'] = $id ? (int) !empty($_POST['is_active']) : 1;

        if ($form['code'] === '') $errors['code'] = 'Enter a short company code, e.g. MAIN.';
        elseif (!preg_match('/^[A-Z0-9][A-Z0-9_-]*$/', $form['code'])) $errors['code'] = 'Use letters, numbers, dashes or underscores.';
        if ($form['name'] === '') $errors['name'] = 'Enter the company name.';
        if ($form['email'] !== '' && !filter_var($form['email'], FILTER_VALIDATE_EMAIL)) $errors['email'] = 'Enter a valid email address.';
        if ($form['tin'] !== '' && !preg_match('/^\d{3}-?\d{3}-?\d{3}(-?\d{3,5})?$/', $form['tin'])) $errors['tin'] = 'Use the format 000-000-000-000.';
        foreach (['sss_employer_no' => 'SSS', 'philhealth_employer_no' => 'PhilHealth', 'pagibig_employer_no' => 'Pag-IBIG'] as $f => $label) {
            if ($form[$f] !== '' && !preg_match('/^[0-9-]{6,20}$/', $form[$f])) $errors[$f] = "$label number: digits and dashes only.";
        }
        if ($form['contact_number'] !== '' && !preg_match('/^[0-9+\-\s()\/]{7,50}$/', $form['contact_number'])) $errors['contact_number'] = 'Digits only, e.g. (02) 8123 4567.';
        if (!isset($errors['code'])) {
            $stmt = $db->prepare('SELECT id FROM companies WHERE code = ? AND id <> ?');
            $self = $id ?? 0;
            $stmt->bind_param('si', $form['code'], $self);
            $stmt->execute();
            if ($stmt->get_result()->fetch_row()) $errors['code'] = 'Another company already uses this code.';
            $stmt->close();
        }

        // HR policy
        $restDays = array_values(array_intersect(array_keys(WEEKDAYS), (array) ($_POST['rest_days'] ?? [])));
        $num = fn (string $k, float $min, float $max) => is_numeric($_POST[$k] ?? null) && (float) $_POST[$k] >= $min && (float) $_POST[$k] <= $max ? (float) $_POST[$k] : null;
        $policyForm = [
            'rest_days' => implode(',', $restDays),
            'regular_hours_per_day' => $num('regular_hours_per_day', 1, 24),
            'ot_min_minutes' => $num('ot_min_minutes', 0, 240),
            'ot_max_daily_minutes' => ($v = $num('ot_max_daily_hours', 0.5, 16)) !== null ? (int) round($v * 60) : null,
            'ot_max_weekly_minutes' => ($v = $num('ot_max_weekly_hours', 1, 80)) !== null ? (int) round($v * 60) : null,
            'ot_max_monthly_minutes' => ($v = $num('ot_max_monthly_hours', 1, 300)) !== null ? (int) round($v * 60) : null,
            'ot_require_prior_approval' => (int) !empty($_POST['ot_require_prior_approval']),
            'ot_late_filing_days' => $num('ot_late_filing_days', 0, 60),
            'night_diff_start' => valid_time((string) ($_POST['night_diff_start'] ?? '')),
            'night_diff_end' => valid_time((string) ($_POST['night_diff_end'] ?? '')),
            'leave_final_approval_min_days' => $num('leave_final_approval_min_days', 0.5, 365),
            'approval_overdue_hours' => $num('approval_overdue_hours', 1, 720),
        ];
        $labels = ['regular_hours_per_day' => 'Regular hours: 1 to 24.', 'ot_min_minutes' => 'Minimum overtime: 0 to 240 minutes.',
                   'ot_max_daily_minutes' => 'Daily limit: 0.5 to 16 hours.', 'ot_max_weekly_minutes' => 'Weekly limit: 1 to 80 hours.',
                   'ot_max_monthly_minutes' => 'Monthly limit: 1 to 300 hours.', 'ot_late_filing_days' => 'Late filing: 0 to 60 days.',
                   'night_diff_start' => 'Enter a time, e.g. 22:00.', 'night_diff_end' => 'Enter a time, e.g. 06:00.',
                   'leave_final_approval_min_days' => 'Enter 0.5 to 365 days.', 'approval_overdue_hours' => 'Enter 1 to 720 hours.'];
        foreach ($labels as $k => $msg) if ($policyForm[$k] === null) $errors["p_$k"] = $msg;

        [$tmp, $ext, $size, $logoError] = check_upload('logo', ['jpg', 'png'], null, LOGO_MAX_BYTES);
        if ($logoError) $errors['logo'] = $logoError;

        if (!$errors) {
            $moved = [];
            try {
                $db->begin_transaction();
                $vals = array_map(fn ($v) => $v === '' ? null : $v, $form);
                $vals['code'] = $form['code'];
                $vals['name'] = $form['name'];
                if ($id) {
                    $stmt = $db->prepare('UPDATE companies SET code=?, name=?, registered_name=?, trade_name=?, tin=?, sss_employer_no=?,
                        philhealth_employer_no=?, pagibig_employer_no=?, address=?, contact_number=?, email=?, is_active=? WHERE id=?');
                    $stmt->bind_param('sssssssssssii', $vals['code'], $vals['name'], $vals['registered_name'], $vals['trade_name'], $vals['tin'],
                        $vals['sss_employer_no'], $vals['philhealth_employer_no'], $vals['pagibig_employer_no'], $vals['address'],
                        $vals['contact_number'], $vals['email'], $vals['is_active'], $id);
                    $stmt->execute();
                    $stmt->close();
                    audit($id, $user['id'], 'companies', $id, 'updated', $form, null, array_intersect_key($existing, $form));
                } else {
                    $stmt = $db->prepare('INSERT INTO companies (code, name, registered_name, trade_name, tin, sss_employer_no,
                        philhealth_employer_no, pagibig_employer_no, address, contact_number, email, is_active) VALUES (?,?,?,?,?,?,?,?,?,?,?,1)');
                    $stmt->bind_param('sssssssssss', $vals['code'], $vals['name'], $vals['registered_name'], $vals['trade_name'], $vals['tin'],
                        $vals['sss_employer_no'], $vals['philhealth_employer_no'], $vals['pagibig_employer_no'], $vals['address'],
                        $vals['contact_number'], $vals['email']);
                    $stmt->execute();
                    $id = (int) $db->insert_id;
                    $stmt->close();
                    seed_company_defaults($id);
                    audit($id, $user['id'], 'companies', $id, 'created', $form);
                }
                if ($tmp) {
                    $path = save_upload($tmp, $ext, 'logos', 'company_' . $id, $moved);
                    $stmt = $db->prepare('UPDATE companies SET logo_path = ? WHERE id = ?');
                    $stmt->bind_param('si', $path, $id);
                    $stmt->execute();
                    $stmt->close();
                }
                if (!empty($_POST['remove_logo']) && !$tmp) {
                    $db->query('UPDATE companies SET logo_path = NULL WHERE id = ' . (int) $id);
                }

                $p = $policyForm;
                $stmt = $db->prepare('INSERT INTO hr_policies (company_id, rest_days, regular_hours_per_day, ot_min_minutes, ot_max_daily_minutes,
                        ot_max_weekly_minutes, ot_max_monthly_minutes, ot_require_prior_approval, ot_late_filing_days, night_diff_start,
                        night_diff_end, leave_final_approval_min_days, approval_overdue_hours)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)
                    ON DUPLICATE KEY UPDATE rest_days=VALUES(rest_days), regular_hours_per_day=VALUES(regular_hours_per_day),
                        ot_min_minutes=VALUES(ot_min_minutes), ot_max_daily_minutes=VALUES(ot_max_daily_minutes),
                        ot_max_weekly_minutes=VALUES(ot_max_weekly_minutes), ot_max_monthly_minutes=VALUES(ot_max_monthly_minutes),
                        ot_require_prior_approval=VALUES(ot_require_prior_approval), ot_late_filing_days=VALUES(ot_late_filing_days),
                        night_diff_start=VALUES(night_diff_start), night_diff_end=VALUES(night_diff_end),
                        leave_final_approval_min_days=VALUES(leave_final_approval_min_days), approval_overdue_hours=VALUES(approval_overdue_hours)');
                $ndS = $p['night_diff_start'] . ':00';
                $ndE = $p['night_diff_end'] . ':00';
                $otMin = (int) $p['ot_min_minutes'];
                $late = (int) $p['ot_late_filing_days'];
                $over = (int) $p['approval_overdue_hours'];
                $stmt->bind_param('isdiiiiiissdi', $id, $p['rest_days'], $p['regular_hours_per_day'], $otMin, $p['ot_max_daily_minutes'],
                    $p['ot_max_weekly_minutes'], $p['ot_max_monthly_minutes'], $p['ot_require_prior_approval'], $late, $ndS, $ndE,
                    $p['leave_final_approval_min_days'], $over);
                $stmt->execute();
                $stmt->close();
                // keep the leave "final approval" rule in step with the policy
                $stmt = $db->prepare("UPDATE approval_step_rules r JOIN approval_workflow_steps s ON s.id = r.step_id
                                      JOIN approval_workflows w ON w.id = s.workflow_id
                                      SET r.min_days = ? WHERE w.company_id = ? AND w.request_type = 'leave'");
                $stmt->bind_param('di', $p['leave_final_approval_min_days'], $id);
                $stmt->execute();
                $stmt->close();
                $db->commit();
                if ($tmp && !empty($existing['logo_path'])) delete_stored_file($existing['logo_path']);
                flash('ok', $existing ? 'Company profile saved.' : 'Company created with default HR policy, pay rules and leave types.');
                redirect('company.php?action=view&id=' . $id);
            } catch (Throwable $ex) {
                try { $db->rollback(); } catch (Throwable $ignored) {}
                foreach ($moved as $f) @unlink($f);
                $errors['_'] = DEBUG ? 'Not saved: ' . $ex->getMessage() : 'Not saved. Try again.';
            }
        }
        $_GET['action'] = $id ? 'edit' : 'create';
        $_GET['id'] = (string) $id;
    }

    if ($op === 'delete' && $id) {
        $c = company_row($id);
        if (!$c) redirect('company.php');
        if ((int) $c['employee_count'] > 0) {
            $db->query('UPDATE companies SET is_active = 0 WHERE id = ' . $id);
            audit($id, $user['id'], 'companies', $id, 'deactivated');
            flash('ok', $c['name'] . ' has employees, so it was deactivated instead of deleted.');
            redirect('company.php');
        }
        try {
            $db->begin_transaction();
            foreach (['pay_rules', 'leave_types', 'hr_policies'] as $t) $db->query("DELETE FROM $t WHERE company_id = $id");
            $db->query("DELETE FROM approval_workflows WHERE company_id = $id");
            $db->query("DELETE FROM user_roles WHERE company_id = $id");
            // Keep the audit trail: entries stay, they just no longer point at the deleted company (entity_id still records it)
            $db->query("UPDATE audit_logs SET company_id = NULL WHERE company_id = $id");
            $db->query("DELETE FROM companies WHERE id = $id");
            $db->commit();
            delete_stored_file($c['logo_path']);
            audit(null, $user['id'], 'companies', $id, 'deleted', ['name' => $c['name'], 'code' => $c['code']]);
            flash('ok', $c['name'] . ' was deleted.');
        } catch (Throwable $ex) {
            try { $db->rollback(); } catch (Throwable $ignored) {}
            $db->query('UPDATE companies SET is_active = 0 WHERE id = ' . $id);
            flash('bad', $c['name'] . ' still has records (departments, positions, documents), so it was deactivated instead.');
        }
        redirect('company.php');
    }
}

$action = (string) ($_GET['action'] ?? 'list');

// ---------------- FORM ----------------
if ($action === 'create' || $action === 'edit') {
    $id = get_id('id');
    $c = $id ? company_row($id) : null;
    if ($action === 'edit' && !$c) { flash('bad', 'Company not found.'); redirect('company.php'); }
    $v = $form ?? ($c ?? array_fill_keys(array_keys(COMPANY_FIELDS), '') + ['is_active' => 1]);
    $pol = $id ? hr_policy($id) : ['rest_days' => 'sun', 'regular_hours_per_day' => 8, 'ot_min_minutes' => 30, 'ot_max_daily_minutes' => 240,
        'ot_max_weekly_minutes' => 720, 'ot_max_monthly_minutes' => 2400, 'ot_require_prior_approval' => 1, 'ot_late_filing_days' => 3,
        'night_diff_start' => '22:00:00', 'night_diff_end' => '06:00:00', 'leave_final_approval_min_days' => 5, 'approval_overdue_hours' => 48];
    if ($policyForm) $pol = array_merge($pol, array_filter($policyForm, fn ($x) => $x !== null));
    $restKeys = explode(',', (string) $pol['rest_days']);
    $err = $errors;
    $title = $c ? 'Edit ' . $c['name'] : 'Add company';
    layout_start($title, 'company');
    ?>
    <section class="page-head"><div>
      <p class="crumbs"><a href="company.php">Company</a> / <?= $c ? e($c['name']) . ' / Edit' : 'Add' ?></p>
      <h1><?= e($title) ?></h1></div></section>
    <?php if ($err): ?><div class="alert alert--bad" role="alert"><?= isset($err['_']) ? e($err['_']) : 'Check the highlighted fields.' ?></div><?php endif; ?>

    <form method="post" action="company.php" enctype="multipart/form-data" class="emp-form" novalidate>
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="op" value="save">
      <?php if ($c): ?><input type="hidden" name="id" value="<?= (int) $c['id'] ?>"><?php endif; ?>

      <fieldset class="panel form-section">
        <legend>Company details</legend>
        <div class="form-grid form-grid--3">
          <?php foreach (['code' => 'Company code *', 'name' => 'Company name *', 'registered_name' => 'Registered name (SEC/DTI)', 'trade_name' => 'Trade name'] as $f => $label): ?>
            <label class="field"><span class="field__label"><?= e($label) ?></span>
              <input class="input<?= $f === 'code' ? ' input--id' : '' ?>" name="<?= $f ?>" value="<?= e((string) $v[$f]) ?>" maxlength="<?= COMPANY_FIELDS[$f] ?>"<?= ui_aria($err, $f) ?>>
              <?= ui_err($err, $f) ?></label>
          <?php endforeach; ?>
        </div>
      </fieldset>

      <fieldset class="panel form-section">
        <legend>Government registration</legend>
        <div class="form-grid form-grid--4">
          <?php foreach (['tin' => 'TIN', 'sss_employer_no' => 'SSS employer no.', 'philhealth_employer_no' => 'PhilHealth employer no.', 'pagibig_employer_no' => 'Pag-IBIG employer no.'] as $f => $label): ?>
            <label class="field"><span class="field__label"><?= e($label) ?></span>
              <input class="input" name="<?= $f ?>" value="<?= e((string) $v[$f]) ?>" maxlength="20" inputmode="numeric"<?= ui_aria($err, $f) ?>>
              <?= ui_err($err, $f) ?></label>
          <?php endforeach; ?>
        </div>
      </fieldset>

      <fieldset class="panel form-section">
        <legend>Contact and logo</legend>
        <div class="form-grid">
          <label class="field field--wide"><span class="field__label">Address</span>
            <textarea class="input" name="address" rows="2" maxlength="1000"><?= e((string) $v['address']) ?></textarea></label>
          <label class="field"><span class="field__label">Contact number</span>
            <input class="input" name="contact_number" value="<?= e((string) $v['contact_number']) ?>" maxlength="50"<?= ui_aria($err, 'contact_number') ?>><?= ui_err($err, 'contact_number') ?></label>
          <label class="field"><span class="field__label">Email</span>
            <input class="input" type="email" name="email" value="<?= e((string) $v['email']) ?>" maxlength="150"<?= ui_aria($err, 'email') ?>><?= ui_err($err, 'email') ?></label>
          <div class="field field--wide logo-field">
            <?php if (!empty($c['logo_path'])): ?><img class="logo-preview" src="private_file.php?logo=<?= (int) $c['id'] ?>" alt="Current logo"><?php endif; ?>
            <label class="field"><span class="field__label"><?= !empty($c['logo_path']) ? 'Replace logo' : 'Logo' ?></span>
              <input class="input" type="file" name="logo" accept="image/png,image/jpeg"<?= ui_aria($err, 'logo') ?>>
              <span class="field__hint">PNG or JPG, up to 2 MB. Square logos look best in the sidebar.</span><?= ui_err($err, 'logo') ?></label>
            <?php if (!empty($c['logo_path'])): ?><label class="check"><input type="checkbox" name="remove_logo" value="1"> Remove the logo</label><?php endif; ?>
          </div>
          <?php if ($c): ?><label class="check field--wide"><input type="checkbox" name="is_active" value="1"<?= (int) $v['is_active'] ? ' checked' : '' ?>> Active</label><?php endif; ?>
        </div>
      </fieldset>

      <fieldset class="panel form-section">
        <legend>HR policy</legend>
        <p class="note">Used by Overtime and Leave: rest days are not counted as leave days, overtime limits raise alerts,
          and night differential applies between the hours below.</p>
        <div class="field"><span class="field__label">Rest days</span>
          <div class="checks-row"><?php foreach (WEEKDAYS as $k => $label): ?>
            <label class="check"><input type="checkbox" name="rest_days[]" value="<?= $k ?>"<?= in_array($k, $restKeys, true) ? ' checked' : '' ?>> <?= e(substr($label, 0, 3)) ?></label>
          <?php endforeach; ?></div>
          <span class="field__hint">Used when an employee has no schedule for that date.</span></div>
        <div class="form-grid form-grid--4">
          <?php
          $pf = [
              ['regular_hours_per_day', 'Regular hours per day', $pol['regular_hours_per_day'], '0.5'],
              ['ot_min_minutes', 'Minimum overtime (minutes)', $pol['ot_min_minutes'], '1'],
              ['ot_max_daily_hours', 'Overtime limit per day (hours)', $pol['ot_max_daily_minutes'] / 60, '0.5', 'ot_max_daily_minutes'],
              ['ot_max_weekly_hours', 'Limit per week (hours)', $pol['ot_max_weekly_minutes'] / 60, '0.5', 'ot_max_weekly_minutes'],
              ['ot_max_monthly_hours', 'Limit per month (hours)', $pol['ot_max_monthly_minutes'] / 60, '0.5', 'ot_max_monthly_minutes'],
              ['ot_late_filing_days', 'Overtime filing allowed up to (days after)', $pol['ot_late_filing_days'], '1'],
              ['leave_final_approval_min_days', 'Leave needs final approval from (days)', $pol['leave_final_approval_min_days'], '0.5'],
              ['approval_overdue_hours', '"Missing approval" alert after (hours)', $pol['approval_overdue_hours'], '1'],
          ];
          foreach ($pf as $row): [$name, $label, $val, $step] = $row; $ek = 'p_' . ($row[4] ?? $name); ?>
            <label class="field"><span class="field__label"><?= e($label) ?></span>
              <input class="input" type="number" name="<?= $name ?>" value="<?= e(rtrim(rtrim(number_format((float) $val, 2, '.', ''), '0'), '.')) ?>" step="<?= $step ?>" min="0"<?= ui_aria($err, $ek) ?>><?= ui_err($err, $ek) ?></label>
          <?php endforeach; ?>
          <label class="field"><span class="field__label">Night differential from</span>
            <input class="input" type="time" name="night_diff_start" value="<?= e(substr((string) $pol['night_diff_start'], 0, 5)) ?>"<?= ui_aria($err, 'p_night_diff_start') ?>><?= ui_err($err, 'p_night_diff_start') ?></label>
          <label class="field"><span class="field__label">Night differential until</span>
            <input class="input" type="time" name="night_diff_end" value="<?= e(substr((string) $pol['night_diff_end'], 0, 5)) ?>"<?= ui_aria($err, 'p_night_diff_end') ?>><?= ui_err($err, 'p_night_diff_end') ?></label>
          <label class="check field--wide"><input type="checkbox" name="ot_require_prior_approval" value="1"<?= (int) $pol['ot_require_prior_approval'] ? ' checked' : '' ?>>
            Overtime should be filed before it starts (otherwise flagged "without prior authorization")</label>
        </div>
      </fieldset>

      <div class="form-actions">
        <a class="btn btn--ghost" href="<?= $c ? 'company.php?action=view&id=' . (int) $c['id'] : 'company.php' ?>">Cancel</a>
        <button class="btn btn--primary" type="submit"><?= $c ? 'Save changes' : 'Create company' ?></button>
      </div>
    </form>
    <?php
    layout_end(['assets/employees.js']);
    exit;
}

// ---------------- VIEW ----------------
if ($action === 'view') {
    $c = company_row((int) get_id('id'));
    if (!$c) { flash('bad', 'Company not found.'); redirect('company.php'); }
    $pol = hr_policy((int) $c['id']);
    $rest = array_map(fn ($k) => WEEKDAYS[$k] ?? $k, $pol['rest_day_keys']);
    layout_start($c['name'], 'company');
    ?>
    <section class="page-head">
      <div class="company-head">
        <?php if ($c['logo_path']): ?><img class="logo-preview logo-preview--lg" src="private_file.php?logo=<?= (int) $c['id'] ?>" alt="<?= e($c['name']) ?> logo"><?php endif; ?>
        <div><p class="crumbs"><a href="company.php">Company</a> / <?= e($c['code']) ?></p>
          <h1><?= e($c['name']) ?></h1>
          <p class="muted"><?= (int) $c['employee_count'] ?> employee<?= (int) $c['employee_count'] === 1 ? '' : 's' ?> · <?= $c['is_active'] ? 'Active' : 'Inactive' ?></p></div>
      </div>
      <div class="head-actions">
        <a class="btn btn--ghost" href="company.php?action=edit&id=<?= (int) $c['id'] ?>">Edit</a>
        <?= ui_post_button('company.php', ['op' => 'delete', 'id' => $c['id']], (int) $c['employee_count'] ? 'Deactivate' : 'Delete', 'btn btn--danger',
             (int) $c['employee_count'] ? 'Deactivate ' . $c['name'] . '? It has employees, so it cannot be deleted.' : 'Delete ' . $c['name'] . '?') ?>
      </div>
    </section>
    <div class="detail-grid">
      <section class="panel"><h2>Registration</h2><dl class="facts">
        <?php foreach (['registered_name' => 'Registered name', 'trade_name' => 'Trade name', 'tin' => 'TIN', 'sss_employer_no' => 'SSS employer no.',
                        'philhealth_employer_no' => 'PhilHealth employer no.', 'pagibig_employer_no' => 'Pag-IBIG employer no.'] as $f => $label): ?>
          <div><dt><?= e($label) ?></dt><dd><?= e($c[$f] ?: '—') ?></dd></div>
        <?php endforeach; ?></dl></section>
      <section class="panel"><h2>Contact</h2><dl class="facts">
        <div><dt>Address</dt><dd class="wrap"><?= e($c['address'] ?: '—') ?></dd></div>
        <div><dt>Contact number</dt><dd><?= e($c['contact_number'] ?: '—') ?></dd></div>
        <div><dt>Email</dt><dd><?= e($c['email'] ?: '—') ?></dd></div></dl></section>
      <section class="panel"><h2>HR policy</h2><dl class="facts">
        <div><dt>Rest days</dt><dd><?= e($rest ? implode(', ', $rest) : 'None') ?></dd></div>
        <div><dt>Regular hours per day</dt><dd><?= e(fmt_days((float) $pol['regular_hours_per_day'])) ?></dd></div>
        <div><dt>Overtime limits</dt><dd><?= fmt_minutes((int) $pol['ot_max_daily_minutes']) ?> / day · <?= fmt_minutes((int) $pol['ot_max_weekly_minutes']) ?> / week · <?= fmt_minutes((int) $pol['ot_max_monthly_minutes']) ?> / month</dd></div>
        <div><dt>Minimum overtime</dt><dd><?= fmt_minutes((int) $pol['ot_min_minutes']) ?></dd></div>
        <div><dt>Night differential</dt><dd><?= e(date('g:i A', strtotime($pol['night_diff_start']))) ?> to <?= e(date('g:i A', strtotime($pol['night_diff_end']))) ?></dd></div>
        <div><dt>Leave final approval</dt><dd>From <?= e(fmt_days((float) $pol['leave_final_approval_min_days'])) ?> days</dd></div>
      </dl></section>
    </div>
    <?php
    layout_end(['assets/employees.js']);
    exit;
}

// ---------------- LIST ----------------
$rows = $db->query('SELECT c.*, (SELECT COUNT(*) FROM employees e WHERE e.company_id = c.id AND e.deleted_at IS NULL) AS employee_count
                    FROM companies c WHERE ' . company_filter('c.id') . ' ORDER BY c.is_active DESC, c.name')->fetch_all(MYSQLI_ASSOC);
layout_start('Company', 'company');
?>
<section class="page-head"><div><h1>Company</h1><p class="muted"><?= count($rows) ?> compan<?= count($rows) === 1 ? 'y' : 'ies' ?></p></div>
  <?php if (is_super_admin()): ?><a class="btn btn--primary" href="company.php?action=create">Add company</a><?php endif; ?></section>
<?php if (is_super_admin()): require_once __DIR__ . '/includes/edition.php'; ?>
<form method="post" action="company.php" class="panel emp-form" id="modules"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="edition">
  <h2>System modules</h2>
  <div class="checks-row"><?php foreach (EDITIONS as $k => $l): ?><label class="check"><input type="radio" name="edition" value="<?= e($k) ?>"<?= app_edition() === $k ? ' checked' : '' ?>> <?= e($l) ?></label><?php endforeach; ?></div>
  <p class="field__hint">Payroll + FaceBio shows only attendance with face recognition, schedules, leave and overtime, payroll, payslips, contributions, loans and the setup pages. Other modules are hidden and their pages turned off — their data stays, and choosing Full HRIS brings them back.</p>
  <button class="btn btn--primary btn--sm" type="submit">Save</button></form>
<?php require_once __DIR__ . '/includes/twofa.php'; $tfp = twofa_policy(); ?>
<form method="post" action="company.php" class="panel emp-form" id="twofa-policy"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="twofa_policy">
  <h2>Two-factor sign-in</h2>
  <div class="tf-modes"><?php foreach (TWO_FACTOR_MODES as $k => $l): ?><label class="check"><input type="radio" name="twofa_mode" value="<?= e($k) ?>"<?= $tfp['mode'] === $k ? ' checked' : '' ?>> <?= e($l) ?></label><?php endforeach; ?></div>
  <fieldset class="field" id="tfRoles"><legend class="field__label">Access levels that must set it up (Required only)</legend>
    <div class="checks-row"><?php foreach (role_labels() as $rk => $rl): ?><label class="check"><input type="checkbox" name="twofa_roles[]" value="<?= e($rk) ?>"<?= in_array($rk, $tfp['roles'], true) ? ' checked' : '' ?>> <?= e($rl) ?></label><?php endforeach; ?></div></fieldset>
  <p class="field__hint"><strong>Off:</strong> no code is asked at sign-in; people's set-ups are kept for later. <strong>Optional:</strong> after signing in, users without two-factor are asked “Yes / No”; No asks again after 30 days. <strong>Required:</strong> the selected access levels must set it up before using the system.</p>
  <button class="btn btn--primary btn--sm" type="submit">Save</button></form>
<script>(() => { const f = document.getElementById("twofa-policy"), r = document.getElementById("tfRoles"); const t = () => { r.hidden = f.twofa_mode.value !== "required"; }; f.addEventListener("change", t); t(); })();</script>
<?php endif; ?>
<section class="panel"><div class="table-wrap"><table class="data">
  <thead><tr><th scope="col">Company</th><th scope="col" class="col-opt">TIN</th><th scope="col" class="col-opt">Contact</th><th scope="col">Employees</th><th scope="col">Status</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead>
  <tbody><?php foreach ($rows as $c): ?>
    <tr>
      <td><div class="with-logo"><?php if ($c['logo_path']): ?><img src="private_file.php?logo=<?= (int) $c['id'] ?>" alt=""><?php endif; ?>
        <div><a class="emp-name" href="company.php?action=view&id=<?= (int) $c['id'] ?>"><?= e($c['name']) ?></a><span class="emp-no"><?= e($c['code']) ?></span></div></div></td>
      <td class="col-opt"><?= e($c['tin'] ?: '—') ?></td>
      <td class="col-opt"><?= e($c['email'] ?: ($c['contact_number'] ?: '—')) ?></td>
      <td><?= (int) $c['employee_count'] ?></td>
      <td><?= ui_chip($c['is_active'] ? 'active' : 'terminated', $c['is_active'] ? 'Active' : 'Inactive') ?></td>
      <td class="actions"><a class="btn btn--ghost btn--sm" href="company.php?action=edit&id=<?= (int) $c['id'] ?>">Edit</a></td>
    </tr>
  <?php endforeach; ?></tbody></table></div></section>
<?php layout_end(['assets/employees.js']);
