<?php
/**
 * employee_profile.php — Employee master file tabs.
 *   ?id=7&tab=family   Family & dependents (spouse, children, dependents, emergency contacts)
 *   ?id=7&tab=bank     Banking (bank, account name, account number — encrypted, payroll account status)
 *   ?id=7&tab=photos   Profile picture and ID picture
 * View: employees.view. Edit family and photos: employees.update. Full bank numbers and bank changes: compensation.manage.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/uploads.php';
require_once __DIR__ . '/includes/profile_lib.php';

$user = require_login();
ensure_permissions();
require_permission('employees.view');
$db = db();

$id = get_id('id') ?? post_id('id') ?? 0;
$emp = profile_load($id);
if (!$emp) { flash('bad', 'Employee not found.'); redirect('register_employee.php'); }
$tab = (string) ($_GET['tab'] ?? $_POST['tab'] ?? 'family');
if (!in_array($tab, ['family', 'bank', 'photos', 'history'], true)) $tab = 'family';
$base = 'employee_profile.php?id=' . $id . '&tab=';
$cid = (int) $emp['company_id'];
$canEdit = user_can('employees.update');
$canBank = user_can('compensation.manage');
const PHOTO_MAX = 3 * 1024 * 1024;
$err = [];
$form = null;

// ------------------------------------------------------------------ POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect($base . $tab); }
    $op = (string) ($_POST['op'] ?? '');

    // ---- family
    if (in_array($op, ['family_save', 'family_delete'], true)) {
        if (!$canEdit) { flash('bad', 'You may not change this record.'); redirect($base . 'family'); }
        $fid = post_id('fid');
        $row = $fid ? $db->query("SELECT * FROM employee_family_members WHERE id = $fid AND employee_id = $id")->fetch_assoc() : null;
        if ($fid && !$row) { flash('bad', 'Family member not found.'); redirect($base . 'family'); }
        if ($op === 'family_delete') {
            $db->query("DELETE FROM employee_family_members WHERE id = $fid");
            audit($cid, (int) $user['id'], 'employee_family_members', (int) $fid, 'deleted', ['relationship' => $row['relationship']]);
            flash('ok', $row['full_name'] . ' removed.');
            redirect($base . 'family');
        }
        $form = ['relationship' => post_str('relationship', 40), 'full_name' => post_str('full_name', 200), 'birth_date' => (string) ($_POST['birth_date'] ?? ''),
                 'contact_number' => post_str('contact_number', 30), 'is_dependent' => isset($_POST['is_dependent']) ? 1 : 0,
                 'is_emergency_contact' => isset($_POST['is_emergency_contact']) ? 1 : 0];
        if (!isset(FAMILY_RELATIONSHIPS[$form['relationship']])) $err['relationship'] = 'Select the relationship.';
        if ($form['full_name'] === '') $err['full_name'] = 'Enter the full name.';
        $bd = null;
        if ($form['birth_date'] !== '') {
            $bd = valid_date($form['birth_date']);
            if (!$bd) $err['birth_date'] = 'Enter a valid date.';
            elseif ($bd > date('Y-m-d')) $err['birth_date'] = 'The birth date is in the future.';
        }
        if ($form['contact_number'] !== '' && !preg_match('/^\+?[0-9][0-9\s\-()]{6,28}$/', $form['contact_number'])) $err['contact_number'] = 'Enter a phone number, e.g. 0917 123 4567.';
        if ($form['is_emergency_contact'] && $form['contact_number'] === '') $err['contact_number'] = 'An emergency contact needs a contact number.';
        if ($form['relationship'] === 'spouse' && !isset($err['relationship'])) {
            $other = (int) $db->query("SELECT COUNT(*) FROM employee_family_members WHERE employee_id = $id AND relationship = 'spouse' AND id <> " . (int) $fid)->fetch_row()[0];
            if ($other) $err['relationship'] = 'A spouse is already recorded. Edit that entry instead.';
        }
        if (!$err) {
            if ($fid) {
                $stmt = $db->prepare('UPDATE employee_family_members SET relationship = ?, full_name = ?, birth_date = ?, contact_number = ?, is_dependent = ?, is_emergency_contact = ? WHERE id = ?');
                $stmt->bind_param('ssssiii', $form['relationship'], $form['full_name'], $bd, $form['contact_number'], $form['is_dependent'], $form['is_emergency_contact'], $fid);
            } else {
                $stmt = $db->prepare('INSERT INTO employee_family_members (employee_id, relationship, full_name, birth_date, contact_number, is_dependent, is_emergency_contact) VALUES (?, ?, ?, ?, ?, ?, ?)');
                $stmt->bind_param('issssii', $id, $form['relationship'], $form['full_name'], $bd, $form['contact_number'], $form['is_dependent'], $form['is_emergency_contact']);
            }
            $stmt->execute();
            $newId = $fid ?: (int) $db->insert_id;
            $stmt->close();
            audit($cid, (int) $user['id'], 'employee_family_members', $newId, $fid ? 'updated' : 'created', ['relationship' => $form['relationship'], 'dependent' => $form['is_dependent'], 'emergency' => $form['is_emergency_contact']]);
            flash('ok', $form['full_name'] . ' saved.');
            redirect($base . 'family');
        }
        $tab = 'family';
    }

    // ---- bank
    if (in_array($op, ['bank_save', 'bank_delete'], true)) {
        if (!$canBank) { flash('bad', 'Only payroll (compensation) managers may change bank accounts.'); redirect($base . 'bank'); }
        $bid = post_id('bid');
        $row = $bid ? $db->query("SELECT * FROM employee_bank_accounts WHERE id = $bid AND employee_id = $id")->fetch_assoc() : null;
        if ($bid && !$row) { flash('bad', 'Bank account not found.'); redirect($base . 'bank'); }
        if ($op === 'bank_delete') {
            $db->query("DELETE FROM employee_bank_accounts WHERE id = $bid");
            audit($cid, (int) $user['id'], 'employee_bank_accounts', (int) $bid, 'deleted', ['bank' => $row['bank_name']]);
            flash('ok', 'Bank account removed.');
            redirect($base . 'bank');
        }
        $form = ['bank_name' => post_str('bank_name', 100), 'account_name' => post_str('account_name', 200), 'account_number' => post_str('account_number', 40),
                 'status' => post_str('status', 20), 'is_payroll' => isset($_POST['is_payroll']) ? 1 : 0];
        $num = preg_replace('/[\s\-]/', '', $form['account_number']);
        if ($form['bank_name'] === '') $err['bank_name'] = 'Enter the bank.';
        if ($form['account_name'] === '') $err['account_name'] = 'Enter the account name.';
        if (!preg_match('/^[0-9]{6,20}$/', $num)) $err['account_number'] = 'Enter 6 to 20 digits (dashes and spaces are optional).';
        if (!isset(BANK_STATUSES[$form['status']])) $err['status'] = 'Select the status.';
        if ($form['is_payroll'] && $form['status'] === 'closed') $err['is_payroll'] = 'A closed account cannot be the payroll account.';
        if (!$err) {
            $db->begin_transaction();
            try {
                if ($form['is_payroll']) $db->query("UPDATE employee_bank_accounts SET is_payroll = 0 WHERE employee_id = $id" . ($bid ? " AND id <> $bid" : ''));
                $encNum = enc_value($num);
                if ($bid) {
                    $stmt = $db->prepare('UPDATE employee_bank_accounts SET bank_name = ?, account_name = ?, account_number = ?, status = ?, is_payroll = ? WHERE id = ?');
                    $stmt->bind_param('ssssii', $form['bank_name'], $form['account_name'], $encNum, $form['status'], $form['is_payroll'], $bid);
                } else {
                    $stmt = $db->prepare('INSERT INTO employee_bank_accounts (employee_id, bank_name, account_name, account_number, status, is_payroll) VALUES (?, ?, ?, ?, ?, ?)');
                    $stmt->bind_param('issssi', $id, $form['bank_name'], $form['account_name'], $encNum, $form['status'], $form['is_payroll']);
                }
                $stmt->execute();
                $newId = $bid ?: (int) $db->insert_id;
                $stmt->close();
                $db->commit();
            } catch (Throwable $ex) {
                $db->rollback();
                flash('bad', 'Not saved: ' . (DEBUG ? $ex->getMessage() : 'database error.'));
                redirect($base . 'bank');
            }
            audit($cid, (int) $user['id'], 'employee_bank_accounts', $newId, $bid ? 'updated' : 'created',
                  ['bank' => $form['bank_name'], 'number_last4' => substr($num, -4), 'status' => $form['status'], 'payroll' => $form['is_payroll']]);
            flash('ok', 'Bank account saved.');
            redirect($base . 'bank');
        }
        $tab = 'bank';
    }

    // ---- photos
    if (in_array($op, ['photo_upload', 'photo_remove'], true)) {
        if (!$canEdit) { flash('bad', 'You may not change this record.'); redirect($base . 'photos'); }
        $kind = ($_POST['kind'] ?? '') === 'id' ? 'id' : 'profile';
        $col = $kind === 'id' ? 'id_photo_path' : 'photo_path';
        $label = $kind === 'id' ? 'ID picture' : 'Profile picture';
        $old = $emp[$col];
        if ($op === 'photo_remove') {
            $db->query("UPDATE employees SET $col = NULL WHERE id = $id");
            delete_stored_file($old);
            audit($cid, (int) $user['id'], 'employees', $id, 'photo_removed', ['kind' => $kind]);
            flash('ok', "$label removed.");
            redirect($base . 'photos');
        }
        [$tmp, $ext, , $upErr] = check_upload('photo', ['jpg', 'png'], null, PHOTO_MAX);
        if (!$upErr && !$tmp) $upErr = 'Choose a photo first.';
        if (!$upErr) {
            $info = @getimagesize($tmp);
            if (!$info || $info[0] < 200 || $info[1] < 200) $upErr = 'The photo must be at least 200 × 200 pixels.';
        }
        if ($upErr) { flash('bad', "$label: $upErr"); redirect($base . 'photos'); }
        $moved = [];
        try {
            $rel = save_upload($tmp, $ext, 'employee-photos/' . $id, $kind, $moved);
            $stmt = $db->prepare("UPDATE employees SET $col = ? WHERE id = ?");
            $stmt->bind_param('si', $rel, $id);
            $stmt->execute();
            $stmt->close();
        } catch (Throwable $ex) {
            foreach ($moved as $m) @unlink($m);
            flash('bad', "$label not saved: " . (DEBUG ? $ex->getMessage() : 'try again.'));
            redirect($base . 'photos');
        }
        delete_stored_file($old);
        audit($cid, (int) $user['id'], 'employees', $id, 'photo_uploaded', ['kind' => $kind]);
        flash('ok', "$label saved.");
        redirect($base . 'photos');
    }
    if (!$err) redirect($base . $tab);   // with validation errors, the form is shown again with the messages
}

layout_start($emp['full_name'] . ' · Master file', 'employees');
profile_header($emp, $tab);

// ------------------------------------------------------------------ family
if ($tab === 'family'):
    $family = profile_family($id);
    $editRow = null;
    if ($e = get_id('edit')) foreach ($family as $f) if ((int) $f['id'] === $e) $editRow = $f;
    $v = $form ?? ($editRow ?? ['relationship' => '', 'full_name' => '', 'birth_date' => '', 'contact_number' => '', 'is_dependent' => 0, 'is_emergency_contact' => 0]);
    $fidEdit = $editRow['id'] ?? post_id('fid');
    $emergency = array_values(array_filter($family, fn ($f) => (int) $f['is_emergency_contact']));
    $deps = count(array_filter($family, fn ($f) => (int) $f['is_dependent']));
?>
<div class="grid gap-5 xl:grid-cols-5">
  <div class="grid gap-5 content-start xl:col-span-3">
    <section class="panel">
      <div class="panel__head"><h2><?= icon('phone') ?> Emergency contact</h2></div>
      <?php if (!$emergency): ?><p class="note note--warn"><?= icon('alert-triangle') ?><span>No emergency contact yet. Add a family member and tick “Emergency contact”.</span></p>
      <?php else: ?><dl class="kv-grid">
        <?php foreach ($emergency as $f): ?>
          <div><dt><?= e(FAMILY_RELATIONSHIPS[$f['relationship']] ?? $f['relationship']) ?></dt><dd><?= e($f['full_name']) ?><br><a href="tel:<?= e(preg_replace('/[^0-9+]/', '', (string) $f['contact_number'])) ?>"><?= e((string) $f['contact_number']) ?></a></dd></div>
        <?php endforeach; ?></dl><?php endif; ?>
    </section>
    <section class="panel">
      <div class="panel__head"><h2>Family &amp; dependents</h2><span class="muted small"><?= count($family) ?> member(s) · <?= $deps ?> dependent(s)</span></div>
      <?php if (!$family): ?><p class="empty">No family members recorded.</p><?php else: ?>
      <div class="table-wrap"><table class="data">
        <thead><tr><th scope="col">Name</th><th scope="col">Relationship</th><th scope="col">Birth date</th><th scope="col">Contact</th><th scope="col">Tags</th><?php if ($canEdit): ?><th scope="col"><span class="visually-hidden">Actions</span></th><?php endif; ?></tr></thead>
        <tbody>
        <?php foreach ($family as $f): $age = employee_age($f['birth_date']); ?>
          <tr><td><span class="emp-name"><?= e($f['full_name']) ?></span></td>
            <td><?= e(FAMILY_RELATIONSHIPS[$f['relationship']] ?? $f['relationship']) ?></td>
            <td class="nowrap"><?= $f['birth_date'] ? e(fmt_date($f['birth_date'])) . '<span class="emp-no">' . $age . ' yrs</span>' : '—' ?></td>
            <td class="nowrap"><?= e($f['contact_number'] ?: '—') ?></td>
            <td><span class="tag-list"><?= (int) $f['is_dependent'] ? '<span class="chip chip--processing chip--xs">Dependent</span>' : '' ?><?= (int) $f['is_emergency_contact'] ? '<span class="chip chip--consent chip--xs">Emergency</span>' : '' ?></span></td>
            <?php if ($canEdit): ?><td class="actions"><a class="btn btn--ghost btn--sm" href="<?= e($base . 'family&edit=' . (int) $f['id']) ?>">Edit</a>
              <?= ui_post_button('employee_profile.php', ['op' => 'family_delete', 'id' => $id, 'fid' => (int) $f['id'], 'tab' => 'family'], 'Delete', 'btn btn--ghost btn--sm', 'Remove ' . $f['full_name'] . '?') ?></td><?php endif; ?></tr>
        <?php endforeach; ?>
        </tbody></table></div><?php endif; ?>
    </section>
  </div>
  <?php if ($canEdit): ?>
  <form method="post" action="employee_profile.php" class="emp-form xl:col-span-2" novalidate>
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="family_save"><input type="hidden" name="tab" value="family">
    <input type="hidden" name="id" value="<?= $id ?>"><?php if ($fidEdit): ?><input type="hidden" name="fid" value="<?= (int) $fidEdit ?>"><?php endif; ?>
    <fieldset class="panel form-section"><legend><?= $fidEdit ? 'Edit family member' : 'Add family member' ?></legend>
      <label class="field"><span class="field__label">Relationship</span><select class="input" name="relationship"<?= ui_aria($err, 'relationship') ?>><?= ui_options(FAMILY_RELATIONSHIPS, $v['relationship'], 'Select') ?></select><?= ui_err($err, 'relationship') ?></label>
      <label class="field"><span class="field__label">Full name</span><input class="input" name="full_name" maxlength="200" value="<?= e((string) $v['full_name']) ?>"<?= ui_aria($err, 'full_name') ?>><?= ui_err($err, 'full_name') ?></label>
      <div class="form-grid">
        <label class="field"><span class="field__label">Birth date</span><input class="input" type="date" name="birth_date" max="<?= date('Y-m-d') ?>" value="<?= e((string) $v['birth_date']) ?>"<?= ui_aria($err, 'birth_date') ?>><?= ui_err($err, 'birth_date') ?></label>
        <label class="field"><span class="field__label">Contact number</span><input class="input" type="tel" name="contact_number" maxlength="30" value="<?= e((string) $v['contact_number']) ?>"<?= ui_aria($err, 'contact_number') ?>><?= ui_err($err, 'contact_number') ?></label>
      </div>
      <div class="checks-row">
        <label class="check"><input type="checkbox" name="is_dependent" value="1"<?= (int) $v['is_dependent'] ? ' checked' : '' ?>> Dependent</label>
        <label class="check"><input type="checkbox" name="is_emergency_contact" value="1"<?= (int) $v['is_emergency_contact'] ? ' checked' : '' ?>> Emergency contact</label>
      </div>
    </fieldset>
    <div class="form-actions"><?php if ($fidEdit): ?><a class="btn btn--ghost" href="<?= e($base . 'family') ?>">Cancel</a><?php endif; ?><button class="btn btn--primary" type="submit">Save</button></div>
  </form>
  <?php endif; ?>
</div>

<?php elseif ($tab === 'bank'):
    $banks = profile_banks($id);
    $editRow = null;
    if ($canBank && ($e = get_id('edit'))) foreach ($banks as $b) if ((int) $b['id'] === $e) $editRow = $b;
    $v = $form ?? ($editRow ?? ['bank_name' => '', 'account_name' => trim($emp['first_name'] . ' ' . $emp['last_name']), 'account_number' => '', 'status' => 'active', 'is_payroll' => $banks ? 0 : 1]);
    $bidEdit = $editRow['id'] ?? post_id('bid');
?>
<div class="grid gap-5 xl:grid-cols-5">
  <section class="panel xl:col-span-3">
    <div class="panel__head"><h2>Bank accounts</h2><span class="muted small">Account numbers are stored encrypted<?= $canBank ? '' : ' and shown masked' ?>.</span></div>
    <?php if (!$banks): ?><p class="empty">No bank account recorded. Payroll needs an active payroll account.</p><?php else: ?>
    <div class="table-wrap"><table class="data">
      <thead><tr><th scope="col">Bank</th><th scope="col">Account name</th><th scope="col">Account number</th><th scope="col">Status</th><?php if ($canBank): ?><th scope="col"><span class="visually-hidden">Actions</span></th><?php endif; ?></tr></thead>
      <tbody>
      <?php foreach ($banks as $b): ?>
        <tr><td><span class="emp-name"><?= e($b['bank_name']) ?></span><?= (int) $b['is_payroll'] ? '<span class="chip chip--enrolled chip--xs">Payroll account</span>' : '' ?></td>
          <td><?= e($b['account_name']) ?></td>
          <td class="mono"><?= e($canBank ? $b['account_number'] : mask_value($b['account_number'])) ?></td>
          <td><span class="chip chip--<?= ['active' => 'enrolled', 'pending' => 'processing', 'closed' => 'muted'][$b['status']] ?? 'muted' ?>"><?= e(BANK_STATUSES[$b['status']] ?? $b['status']) ?></span></td>
          <?php if ($canBank): ?><td class="actions"><a class="btn btn--ghost btn--sm" href="<?= e($base . 'bank&edit=' . (int) $b['id']) ?>">Edit</a>
            <?= ui_post_button('employee_profile.php', ['op' => 'bank_delete', 'id' => $id, 'bid' => (int) $b['id'], 'tab' => 'bank'], 'Delete', 'btn btn--ghost btn--sm', 'Remove this bank account?') ?></td><?php endif; ?></tr>
      <?php endforeach; ?>
      </tbody></table></div><?php endif; ?>
  </section>
  <?php if ($canBank): ?>
  <form method="post" action="employee_profile.php" class="emp-form xl:col-span-2" novalidate>
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="bank_save"><input type="hidden" name="tab" value="bank">
    <input type="hidden" name="id" value="<?= $id ?>"><?php if ($bidEdit): ?><input type="hidden" name="bid" value="<?= (int) $bidEdit ?>"><?php endif; ?>
    <fieldset class="panel form-section"><legend><?= $bidEdit ? 'Edit bank account' : 'Add bank account' ?></legend>
      <label class="field"><span class="field__label">Bank</span><input class="input" name="bank_name" list="phBanks" maxlength="100" value="<?= e((string) $v['bank_name']) ?>"<?= ui_aria($err, 'bank_name') ?>><?= ui_err($err, 'bank_name') ?></label>
      <datalist id="phBanks"><?php foreach (PH_BANKS as $bk): ?><option value="<?= e($bk) ?>"><?php endforeach; ?></datalist>
      <label class="field"><span class="field__label">Account name</span><input class="input" name="account_name" maxlength="200" value="<?= e((string) $v['account_name']) ?>"<?= ui_aria($err, 'account_name') ?>><?= ui_err($err, 'account_name') ?></label>
      <div class="form-grid">
        <label class="field"><span class="field__label">Account number</span><input class="input mono" name="account_number" inputmode="numeric" autocomplete="off" maxlength="40" value="<?= e((string) $v['account_number']) ?>"<?= ui_aria($err, 'account_number') ?>><?= ui_err($err, 'account_number') ?></label>
        <label class="field"><span class="field__label">Status</span><select class="input" name="status"<?= ui_aria($err, 'status') ?>><?= ui_options(BANK_STATUSES, $v['status']) ?></select><?= ui_err($err, 'status') ?></label>
      </div>
      <label class="check"><input type="checkbox" name="is_payroll" value="1"<?= (int) $v['is_payroll'] ? ' checked' : '' ?>> Payroll account (salary is credited here)</label><?= ui_err($err, 'is_payroll') ?>
    </fieldset>
    <div class="form-actions"><?php if ($bidEdit): ?><a class="btn btn--ghost" href="<?= e($base . 'bank') ?>">Cancel</a><?php endif; ?><button class="btn btn--primary" type="submit">Save</button></div>
  </form>
  <?php endif; ?>
</div>

<?php elseif ($tab === 'photos'): ?>
<section class="panel">
  <div class="panel__head"><h2>Employee photos</h2><span class="muted small">JPG or PNG, at least 200 × 200 pixels, up to 3 MB.</span></div>
  <div class="photo-cards">
    <?php foreach (['profile' => ['Profile picture', 'Shown on the dashboard, the attendance kiosk and the team pages.'], 'id' => ['ID picture', 'Formal photo for the company ID (plain background, 1×1 or 2×2).']] as $kind => [$label, $hint]): $col = $kind === 'id' ? 'id_photo_path' : 'photo_path'; ?>
      <div class="photo-card">
        <h3><?= e($label) ?></h3>
        <?= $emp[$col] ? employee_photo_html($emp, 'photo-card__img' . ($kind === 'id' ? ' photo-card__img--id' : ''), $kind) : '<span class="photo-card__img' . ($kind === 'id' ? ' photo-card__img--id' : '') . '">' . icon('image') . '</span>' ?>
        <p class="muted small"><?= e($hint) ?></p>
        <?php if ($canEdit): ?>
          <form method="post" action="employee_profile.php" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="photo_upload"><input type="hidden" name="tab" value="photos">
            <input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="kind" value="<?= $kind ?>">
            <input class="input" type="file" name="photo" accept="image/jpeg,image/png" capture="user" required aria-label="<?= e($label) ?>">
            <button class="btn btn--primary btn--sm" type="submit" data-no-icon><?= icon('upload') ?><?= $emp[$col] ? 'Replace' : 'Upload' ?></button>
          </form>
          <?php if ($emp[$col]): ?><?= ui_post_button('employee_profile.php', ['op' => 'photo_remove', 'id' => $id, 'kind' => $kind, 'tab' => 'photos'], 'Remove', 'btn btn--ghost btn--sm', 'Remove the ' . strtolower($label) . '?') ?><?php endif; ?>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
  </div>
</section>
<?php elseif ($tab === 'history'):
    require_once __DIR__ . '/includes/history_lib.php';
    $tl = job_history_timeline($id);
    $types = array_values(array_unique(array_column($tl, 'type')));
    $cur = db_row("SELECT e.date_hired, e.employment_type, e.regularization_date, p.title AS position, ou.name AS dept, br.name AS branch, CONCAT(s.first_name, ' ', s.last_name) AS supervisor
                   FROM employees e LEFT JOIN positions p ON p.id = e.position_id LEFT JOIN org_units ou ON ou.id = e.org_unit_id LEFT JOIN org_units br ON br.id = e.branch_id
                   LEFT JOIN employees s ON s.id = e.supervisor_id WHERE e.id = ?", [$id]);
    $sal = $canBank ? db_value('SELECT BasicSalary FROM Employee_Compensation WHERE EmployeeID = ? AND IsActive = 1 ORDER BY EffectiveDate DESC LIMIT 1', [$id]) : null;
    $etNames = function_exists('employment_type_names') ? employment_type_names($cid) : [];
?>
<section class="panel">
  <h2>Current assignment</h2>
  <dl class="facts facts--grid">
    <div><dt>Date hired</dt><dd><?= e(fmt_date($cur['date_hired'], 'F j, Y')) ?></dd></div>
    <div><dt>Position</dt><dd><?= e($cur['position'] ?? '—') ?></dd></div>
    <div><dt>Department</dt><dd><?= e($cur['dept'] ?? '—') ?></dd></div>
    <div><dt>Branch</dt><dd><?= e($cur['branch'] ?? '—') ?></dd></div>
    <div><dt>Employment type</dt><dd><?= e($etNames[$cur['employment_type']] ?? ucwords(str_replace('_', ' ', (string) $cur['employment_type']))) ?><?= $cur['regularization_date'] ? ' · regular from ' . e(fmt_date($cur['regularization_date'])) : '' ?></dd></div>
    <div><dt>Salary</dt><dd><?= $canBank ? ($sal !== null ? '₱' . e(number_format((float) $sal, 2)) : '—') : '<span class="muted">Restricted</span>' ?></dd></div>
    <div><dt>Supervisor</dt><dd><?= e($cur['supervisor'] ?? '—') ?></dd></div>
  </dl>
</section>
<section class="panel">
  <div class="panel__head"><h2>Job history</h2>
    <?php if (count($types) > 1): ?><div class="jh-filter" role="group" aria-label="Show"><button type="button" class="chip chip--ready" data-jh="">All</button><?php foreach ($types as $t): ?><button type="button" class="chip chip--muted" data-jh="<?= e($t) ?>"><?= e(MOVEMENT_LABELS[$t] ?? $t) ?></button><?php endforeach; ?></div><?php endif; ?></div>
  <?php if (!$tl): ?><p class="empty">No movements recorded yet.</p><?php else: ?>
  <ol class="jh-timeline">
    <?php foreach ($tl as $m): $hideSal = $m['type'] === 'salary_adjustment' && !$canBank; ?>
      <li class="jh jh--<?= e($m['type']) ?>" data-type="<?= e($m['type']) ?>">
        <time datetime="<?= e($m['date']) ?>"><?= e($m['date']) ?></time>
        <div><strong>→ <?= e($hideSal ? 'Salary adjusted' : $m['sentence']) ?></strong>
          <?php if (!$hideSal && ($m['from'] || $m['to']) && !in_array($m['type'], ['hired'], true)): ?>
            <p class="small muted"><?php $parts = []; foreach ($m['to'] as $k => $v) $parts[] = e($k) . ': ' . (isset($m['from'][$k]) ? e($m['from'][$k]) . ' → ' : '') . '<strong>' . e($v) . '</strong>'; echo implode(' · ', $parts); ?></p><?php endif; ?>
          <?php if ($m['reason']): ?><p class="small"><?= e($hideSal ? '' : $m['reason']) ?></p><?php endif; ?>
          <p class="small muted"><?= e(MOVEMENT_LABELS[$m['type']] ?? $m['type']) ?><?= $m['by'] ? ' · recorded by ' . e($m['by']) : '' ?></p></div>
      </li>
    <?php endforeach; ?>
  </ol><?php endif; ?>
</section>
<script>
  document.querySelectorAll("[data-jh]").forEach((b) => b.addEventListener("click", () => {
    const t = b.dataset.jh;
    document.querySelectorAll("[data-jh]").forEach((x) => x.className = "chip " + (x === b ? "chip--ready" : "chip--muted"));
    document.querySelectorAll(".jh-timeline > li").forEach((li) => { li.hidden = t !== "" && li.dataset.type !== t; });
  }));
</script>
<?php endif;
layout_end();
