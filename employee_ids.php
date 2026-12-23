<?php
/**
 * employee_ids.php — Government IDs of one employee (employee_government_ids) with scanned copies.
 *   ?employee=ID · &action=create · &action=edit&id= · POST op=save|delete
 * Scans are saved as employee_documents (category "Government IDs") and linked through
 * employee_government_id_documents (front / back).
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/uploads.php';
require_once __DIR__ . '/includes/crypto.php';
require_once __DIR__ . '/includes/profile_lib.php';

$user = require_login();
ensure_permissions();
require_permission('documents.manage');
$db = db();

const ID_TYPES = [
    'tin' => ['TIN', '/^\d{9}(\d{3})?(\d{2})?$/', '9 or 12 digits, e.g. 123-456-789-000'],
    'sss' => ['SSS', '/^\d{10}$/', '10 digits, e.g. 34-1234567-8'],
    'philhealth' => ['PhilHealth (PIN)', '/^\d{12}$/', '12 digits, e.g. 12-345678901-2'],
    'pagibig' => ['Pag-IBIG (MID)', '/^\d{12}$/', '12 digits, e.g. 1234-5678-9012'],
    'umid' => ['UMID (CRN)', '/^\d{12}$/', '12 digits'],
    'passport' => ['Passport', '/^[A-Z]{1,2}\d{6,8}[A-Z]?$/', 'e.g. P1234567A'],
    'drivers_license' => ["Driver's license", '/^[A-Z]\d{2}\d{2}\d{6}$/', 'e.g. N01-23-456789'],
    'prc' => ['PRC license', '/^\d{5,8}$/', '5 to 8 digits'],
    'other' => ['Other ID', '/^.{3,50}$/', 'Any ID number'],
];
const GOV_DOC_CATEGORY = 'Government IDs';

$employee = find_employee_basic((int) get_id('employee') ?: (int) post_id('employee_id'));
if (!$employee) { flash('bad', 'Choose an employee first.'); redirect('register_employee.php'); }
$empId = (int) $employee['id'];
$base = 'employee_ids.php?employee=' . $empId;

function gov_ids(int $empId): array
{
    $stmt = db()->prepare('SELECT g.* FROM employee_government_ids g WHERE g.employee_id = ? ORDER BY FIELD(g.id_type, ' .
        "'" . implode("','", array_keys(ID_TYPES)) . "'" . ')');
    $stmt->bind_param('i', $empId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    foreach ($rows as &$r) { $r['id_number'] = dec_value($r['id_number']); $r['scans'] = gov_scans((int) $r['id']); }
    return $rows;
}

function gov_scans(int $govId): array
{
    $stmt = db()->prepare('SELECT l.side, d.id AS document_id, d.mime_type FROM employee_government_id_documents l
                           JOIN employee_documents d ON d.id = l.document_id WHERE l.government_id_id = ? AND d.deleted_at IS NULL');
    $stmt->bind_param('i', $govId);
    $stmt->execute();
    $out = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $s) $out[$s['side']] = $s;
    $stmt->close();
    return $out;
}

function mask_number(string $n): string
{
    $digits = preg_replace('/\s+/', '', $n);
    return strlen($digits) <= 4 ? $digits : str_repeat('•', max(0, strlen($digits) - 4)) . substr($digits, -4);
}

$errors = [];
$form = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The form expired. Please try again.'); redirect($base); }
    $op = (string) ($_POST['op'] ?? '');
    $id = post_id('id');
    $existing = null;
    if ($id) {
        $stmt = $db->prepare('SELECT * FROM employee_government_ids WHERE id = ? AND employee_id = ?');
        $stmt->bind_param('ii', $id, $empId);
        $stmt->execute();
        $existing = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$existing) { flash('bad', 'That ID was not found.'); redirect($base); }
    }

    if ($op === 'save') {
        $form = ['id_type' => post_str('id_type', 40), 'id_number' => post_str('id_number', 50),
                 'issued_date' => post_str('issued_date', 10), 'expiry_date' => post_str('expiry_date', 10)];
        if (!isset(ID_TYPES[$form['id_type']])) $errors['id_type'] = 'Choose the ID type.';
        $normalized = strtoupper(preg_replace('/[\s\-]/', '', $form['id_number']));
        if ($form['id_number'] === '') $errors['id_number'] = 'Enter the ID number.';
        elseif (isset(ID_TYPES[$form['id_type']]) && !preg_match(ID_TYPES[$form['id_type']][1], $form['id_type'] === 'other' ? $form['id_number'] : $normalized)) {
            $errors['id_number'] = 'Check the number: ' . ID_TYPES[$form['id_type']][2] . '.';
        }
        foreach (['issued_date', 'expiry_date'] as $f) if ($form[$f] !== '' && !valid_date($form[$f])) $errors[$f] = 'Enter a valid date.';
        if (!isset($errors['issued_date']) && $form['issued_date'] > date('Y-m-d')) $errors['issued_date'] = 'The issue date cannot be in the future.';
        if (!isset($errors['expiry_date']) && !isset($errors['issued_date']) && $form['expiry_date'] !== '' && $form['issued_date'] !== '' && $form['expiry_date'] <= $form['issued_date']) {
            $errors['expiry_date'] = 'The expiry date must be after the issue date.';
        }
        if (!isset($errors['id_type'])) {
            $stmt = $db->prepare('SELECT id FROM employee_government_ids WHERE employee_id = ? AND id_type = ? AND id <> ?');
            $self = $id ?? 0;
            $stmt->bind_param('isi', $empId, $form['id_type'], $self);
            $stmt->execute();
            if ($stmt->get_result()->fetch_row()) $errors['id_type'] = 'This employee already has a ' . ID_TYPES[$form['id_type']][0] . '. Edit that one instead.';
            $stmt->close();
        }
        $uploads = [];
        foreach (['front', 'back'] as $side) {
            [$tmp, $ext, $size, $err] = check_upload('scan', ['jpg', 'png', 'pdf'], $side);
            if ($err) $errors["scan_$side"] = $err;
            elseif ($tmp) $uploads[$side] = [$tmp, $ext, $size];
        }

        if (!$errors) {
            $moved = [];
            $oldDocs = [];
            try {
                $db->begin_transaction();
                $store = $form['id_type'] === 'other' ? $form['id_number'] : $normalized;   // stored without dashes/spaces
                $last4 = substr($store, -4);
                $store = enc_value($store);                                                   // encrypted (includes/crypto.php)
                $issued = $form['issued_date'] ?: null;
                $expiry = $form['expiry_date'] ?: null;
                if ($existing) {
                    $stmt = $db->prepare('UPDATE employee_government_ids SET id_type = ?, id_number = ?, issued_date = ?, expiry_date = ? WHERE id = ?');
                    $stmt->bind_param('ssssi', $form['id_type'], $store, $issued, $expiry, $id);
                    $stmt->execute();
                    $stmt->close();
                    audit((int) $employee['company_id'], $user['id'], 'employee_government_ids', $id, 'updated',
                          ['id_type' => $form['id_type'], 'number_last4' => $last4, 'expiry' => $expiry]);
                } else {
                    $stmt = $db->prepare('INSERT INTO employee_government_ids (employee_id, id_type, id_number, issued_date, expiry_date) VALUES (?, ?, ?, ?, ?)');
                    $stmt->bind_param('issss', $empId, $form['id_type'], $store, $issued, $expiry);
                    $stmt->execute();
                    $id = (int) $db->insert_id;
                    $stmt->close();
                    audit((int) $employee['company_id'], $user['id'], 'employee_government_ids', $id, 'created',
                          ['id_type' => $form['id_type'], 'number_last4' => $last4]);
                }
                $current = gov_scans($id);
                foreach ($uploads as $side => [$tmp, $ext, $size]) {
                    $path = save_upload($tmp, $ext, "government-ids/$empId", $form['id_type'] . '_' . $side, $moved);
                    $title = ID_TYPES[$form['id_type']][0] . ' (' . $side . ')';
                    $docId = add_employee_document((int) $employee['company_id'], $empId, GOV_DOC_CATEGORY, $title, $path, $ext, $size, $issued, $expiry, (int) $user['id']);
                    $stmt = $db->prepare('INSERT INTO employee_government_id_documents (government_id_id, document_id, side) VALUES (?, ?, ?)
                                          ON DUPLICATE KEY UPDATE document_id = VALUES(document_id)');
                    $stmt->bind_param('iis', $id, $docId, $side);
                    $stmt->execute();
                    $stmt->close();
                    if (isset($current[$side])) $oldDocs[] = (int) $current[$side]['document_id'];
                }
                // keep expiry on the linked scans in step with the ID
                $stmt = $db->prepare('UPDATE employee_documents d JOIN employee_government_id_documents l ON l.document_id = d.id
                                      SET d.expiry_date = ?, d.issued_date = ? WHERE l.government_id_id = ?');
                $stmt->bind_param('ssi', $expiry, $issued, $id);
                $stmt->execute();
                $stmt->close();
                foreach ($oldDocs as $docId) $db->query('UPDATE employee_documents SET deleted_at = NOW() WHERE id = ' . $docId);
                $db->commit();
                flash('ok', ID_TYPES[$form['id_type']][0] . ' saved' . ($uploads ? ' with ' . count($uploads) . ' scan' . (count($uploads) === 1 ? '' : 's') : '') . '.');
                redirect($base);
            } catch (Throwable $ex) {
                try { $db->rollback(); } catch (Throwable $ignored) {}
                foreach ($moved as $f) @unlink($f);
                $errors['_'] = DEBUG ? 'Not saved: ' . $ex->getMessage() : 'Not saved. Try again.';
            }
        }
        $_GET['action'] = $existing ? 'edit' : 'create';
        $_GET['id'] = (string) ($existing['id'] ?? '');
    }

    if ($op === 'delete' && $existing) {
        $db->begin_transaction();
        $db->query('UPDATE employee_documents d JOIN employee_government_id_documents l ON l.document_id = d.id
                    SET d.deleted_at = NOW() WHERE l.government_id_id = ' . (int) $existing['id']);
        $db->query('DELETE FROM employee_government_ids WHERE id = ' . (int) $existing['id']);
        audit((int) $employee['company_id'], $user['id'], 'employee_government_ids', (int) $existing['id'], 'deleted', ['id_type' => $existing['id_type']]);
        $db->commit();
        flash('ok', ID_TYPES[$existing['id_type']][0] . ' deleted.');
        redirect($base);
    }
}

$action = (string) ($_GET['action'] ?? 'list');
$title = 'Government IDs · ' . $employee['full_name'];

if ($action === 'create' || $action === 'edit') {
    $row = null;
    if ($action === 'edit') {
        foreach (gov_ids($empId) as $g) if ((int) $g['id'] === (int) get_id('id')) $row = $g;
        if (!$row) { flash('bad', 'That ID was not found.'); redirect($base); }
    }
    $v = $form ?? ($row ?? ['id_type' => '', 'id_number' => '', 'issued_date' => '', 'expiry_date' => '']);
    $err = $errors;
    $taken = array_column(gov_ids($empId), 'id_type');
    $typeOptions = [];
    foreach (ID_TYPES as $k => $t) if (!in_array($k, $taken, true) || ($row && $row['id_type'] === $k)) $typeOptions[$k] = $t[0];
    layout_start($title, 'employees');
    ?>
    <section class="page-head"><div>
      <p class="crumbs"><a href="register_employee.php">Employees</a> / <a href="register_employee.php?action=view&id=<?= $empId ?>"><?= e($employee['full_name']) ?></a> / <a href="<?= e($base) ?>">Government IDs</a></p>
      <h1><?= $row ? 'Edit ' . e(ID_TYPES[$row['id_type']][0]) : 'Add government ID' ?></h1></div></section>
    <?php if ($err): ?><div class="alert alert--bad" role="alert"><?= isset($err['_']) ? e($err['_']) : 'Check the highlighted fields. Choose the scans again if you had selected any.' ?></div><?php endif; ?>
    <form method="post" action="employee_ids.php" enctype="multipart/form-data" class="emp-form" novalidate>
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="op" value="save">
      <input type="hidden" name="employee_id" value="<?= $empId ?>">
      <?php if ($row): ?><input type="hidden" name="id" value="<?= (int) $row['id'] ?>"><?php endif; ?>
      <fieldset class="panel form-section"><legend>ID details</legend>
        <div class="form-grid form-grid--4">
          <label class="field"><span class="field__label">ID type</span>
            <select class="input" name="id_type" id="id_type"<?= ui_aria($err, 'id_type') ?>><?= ui_options($typeOptions, $v['id_type'], 'Select') ?></select><?= ui_err($err, 'id_type') ?></label>
          <label class="field"><span class="field__label">ID number</span>
            <input class="input input--id" name="id_number" value="<?= e((string) $v['id_number']) ?>" maxlength="50" autocomplete="off"<?= ui_aria($err, 'id_number') ?>>
            <span class="field__hint" id="id_hint">Dashes and spaces are optional.</span><?= ui_err($err, 'id_number') ?></label>
          <label class="field"><span class="field__label">Issued</span>
            <input class="input" type="date" name="issued_date" value="<?= e((string) $v['issued_date']) ?>" max="<?= date('Y-m-d') ?>"<?= ui_aria($err, 'issued_date') ?>><?= ui_err($err, 'issued_date') ?></label>
          <label class="field"><span class="field__label">Expires</span>
            <input class="input" type="date" name="expiry_date" value="<?= e((string) $v['expiry_date']) ?>"<?= ui_aria($err, 'expiry_date') ?>>
            <span class="field__hint">Leave blank if it does not expire.</span><?= ui_err($err, 'expiry_date') ?></label>
        </div>
      </fieldset>
      <fieldset class="panel form-section"><legend>Scanned copy</legend>
        <div class="form-grid">
          <?php foreach (['front' => 'Front', 'back' => 'Back'] as $side => $label): $scan = $row['scans'][$side] ?? null; ?>
            <div class="field scan-field">
              <?php if ($scan): ?>
                <a href="private_file.php?doc=<?= (int) $scan['document_id'] ?>" target="_blank" rel="noopener" class="scan-thumb">
                  <?php if ($scan['mime_type'] === 'application/pdf'): ?><span class="pdf-badge">PDF</span><?php else: ?><img src="private_file.php?doc=<?= (int) $scan['document_id'] ?>" alt="<?= e($label) ?> scan"><?php endif; ?></a>
              <?php endif; ?>
              <label class="field"><span class="field__label"><?= $scan ? "Replace $label" : $label ?></span>
                <input class="input" type="file" name="scan[<?= $side ?>]" accept="image/jpeg,image/png,application/pdf"<?= ui_aria($err, "scan_$side") ?>>
                <span class="field__hint">JPG, PNG or PDF, up to 5 MB.</span><?= ui_err($err, "scan_$side") ?></label>
            </div>
          <?php endforeach; ?>
        </div>
      </fieldset>
      <div class="form-actions"><a class="btn btn--ghost" href="<?= e($base) ?>">Cancel</a><button class="btn btn--primary" type="submit">Save ID</button></div>
    </form>
    <script>
      (() => { const hints = <?= json_encode(array_map(fn ($t) => $t[2], ID_TYPES)) ?>;
        const sel = document.getElementById('id_type'), hint = document.getElementById('id_hint');
        const show = () => { hint.textContent = hints[sel.value] ? 'Format: ' + hints[sel.value] + '. Dashes and spaces are optional.' : 'Dashes and spaces are optional.'; };
        sel.addEventListener('change', show); show(); })();
    </script>
    <?php
    layout_end(['assets/employees.js']);
    exit;
}

$ids = gov_ids($empId);
$today = date('Y-m-d');
layout_start($title, 'employees');
?>
<?php if ($master = profile_load($empId)): profile_header($master, 'ids'); ?>
<section class="profile-actions"><?php if (count($ids) < count(ID_TYPES)): ?><a class="btn btn--primary" href="<?= e($base) ?>&action=create">Add ID</a><?php endif; ?></section>
<?php else: ?>
<section class="page-head"><div>
  <p class="crumbs"><a href="register_employee.php">Employees</a> / <a href="register_employee.php?action=view&id=<?= $empId ?>"><?= e($employee['full_name']) ?></a></p>
  <h1>Government IDs</h1><p class="muted"><?= e($employee['full_name']) ?> · <?= e($employee['employee_no']) ?></p></div>
  <?php if (count($ids) < count(ID_TYPES)): ?><a class="btn btn--primary" href="<?= e($base) ?>&action=create">Add ID</a><?php endif; ?></section>
<?php endif; ?>
<?php $missing = array_diff(['tin', 'sss', 'philhealth', 'pagibig'], array_column($ids, 'id_type')); if ($missing): ?>
  <div class="alert alert--info">Missing for payroll: <?= e(implode(', ', array_map(fn ($k) => ID_TYPES[$k][0], $missing))) ?>.</div>
<?php endif; ?>
<section class="panel">
  <?php if (!$ids): ?><p class="empty">No government IDs yet.</p><?php else: ?>
  <div class="table-wrap"><table class="data">
    <thead><tr><th scope="col">ID</th><th scope="col">Number</th><th scope="col" class="col-opt">Issued</th><th scope="col">Expires</th><th scope="col">Scans</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead>
    <tbody><?php foreach ($ids as $g):
        $exp = $g['expiry_date'];
        $state = !$exp ? null : ($exp < $today ? ['expired', 'Expired'] : ($exp <= date('Y-m-d', strtotime('+90 days')) ? ['expiring', 'Expires soon'] : null)); ?>
      <tr>
        <td class="emp-name"><?= e(ID_TYPES[$g['id_type']][0]) ?></td>
        <td><span class="mono" title="Edit to see the full number"><?= e(mask_number($g['id_number'])) ?></span></td>
        <td class="col-opt"><?= e(fmt_date($g['issued_date'])) ?></td>
        <td><?= e(fmt_date($exp)) ?> <?= $state ? ui_chip($state[0], $state[1]) : '' ?></td>
        <td><?php foreach (['front' => 'Front', 'back' => 'Back'] as $side => $label): if (isset($g['scans'][$side])): ?>
            <a href="private_file.php?doc=<?= (int) $g['scans'][$side]['document_id'] ?>" target="_blank" rel="noopener"><?= $label ?></a>
          <?php endif; endforeach; ?><?= $g['scans'] ? '' : '<span class="muted">None</span>' ?></td>
        <td class="actions"><a class="btn btn--ghost btn--sm" href="<?= e($base) ?>&action=edit&id=<?= (int) $g['id'] ?>">Edit</a>
          <?= ui_post_button('employee_ids.php', ['op' => 'delete', 'id' => $g['id'], 'employee_id' => $empId], 'Delete', 'btn btn--danger-ghost btn--sm', 'Delete this ' . ID_TYPES[$g['id_type']][0] . ' and its scans?') ?></td>
      </tr>
    <?php endforeach; ?></tbody></table></div>
  <?php endif; ?>
</section>
<?php layout_end(['assets/employees.js']);
