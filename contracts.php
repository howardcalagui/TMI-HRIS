<?php
/**
 * contracts.php — Employment contracts (employment_contracts).
 *   list (filters) · ?action=create[&employee=] · ?action=view&id= · ?action=edit&id= · ?action=renew&id=
 *   POST op=save|status|delete
 * Status: draft -> for_approval -> approved -> for_signature -> signed -> active -> (expiring -> expired) | renewed | terminated
 * Active/signed contracts become "expiring" 30 days before the end date and "expired" after it (updated on every visit).
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/org_lib.php';
require_once __DIR__ . '/includes/uploads.php';

$user = require_login();
ensure_permissions();
require_permission('contracts.manage');
$db = db();

const CONTRACT_STATUSES = ['draft' => 'Draft', 'for_approval' => 'For approval', 'approved' => 'Approved', 'for_signature' => 'For signature',
    'signed' => 'Signed', 'active' => 'Active', 'expiring' => 'Expiring', 'expired' => 'Expired', 'renewed' => 'Renewed', 'terminated' => 'Terminated'];
const CONTRACT_NEXT = ['draft' => ['for_approval'], 'for_approval' => ['approved', 'draft'], 'approved' => ['for_signature'],
    'for_signature' => ['signed'], 'signed' => ['active', 'terminated'], 'active' => ['terminated'], 'expiring' => ['terminated'], 'expired' => []];
const CONTRACT_TYPES = ['probationary' => 'Probationary', 'regular' => 'Regular', 'part_time' => 'Part-time', 'project_based' => 'Project-based',
    'seasonal' => 'Seasonal', 'independent_contractor' => 'Independent contractor', 'casual' => 'Casual', 'other' => 'Other'];
const EXPIRING_DAYS = 30;

// Keep time-based statuses current
$db->query("UPDATE employment_contracts SET status = 'expired' WHERE status IN ('active','signed','expiring') AND end_date IS NOT NULL AND end_date < CURDATE()");
$db->query("UPDATE employment_contracts SET status = 'expiring' WHERE status IN ('active','signed') AND end_date IS NOT NULL
            AND end_date BETWEEN CURDATE() AND CURDATE() + INTERVAL " . EXPIRING_DAYS . " DAY");

function contract_row(int $id): ?array
{
    $stmt = db()->prepare('SELECT c.*, e.first_name, e.last_name, e.employee_no, p.title AS position_title, r.contract_no AS renewed_from_no,
                                  (SELECT n.id FROM employment_contracts n WHERE n.renewed_from_id = c.id LIMIT 1) AS renewal_id
                           FROM employment_contracts c JOIN employees e ON e.id = c.employee_id
                           LEFT JOIN positions p ON p.id = c.position_id LEFT JOIN employment_contracts r ON r.id = c.renewed_from_id
                           WHERE c.id = ? AND ' . company_filter('c.company_id'));
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

function next_contract_no(int $companyId): string
{
    $prefix = 'CTR-' . date('Y') . '-';
    $like = $prefix . '%';
    $stmt = db()->prepare("SELECT MAX(CAST(SUBSTRING_INDEX(contract_no, '-', -1) AS UNSIGNED)) FROM employment_contracts WHERE company_id = ? AND contract_no LIKE ?");
    $stmt->bind_param('is', $companyId, $like);
    $stmt->execute();
    $max = (int) ($stmt->get_result()->fetch_row()[0] ?? 0);
    $stmt->close();
    return $prefix . str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
}

function position_options(int $companyId): array
{
    $out = [];
    $stmt = db()->prepare('SELECT id, title FROM positions WHERE company_id = ? AND is_active = 1 ORDER BY title');
    $stmt->bind_param('i', $companyId);
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $p) $out[(int) $p['id']] = $p['title'];
    $stmt->close();
    return $out;
}

$errors = [];
$form = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The form expired. Please try again.'); redirect('contracts.php'); }
    $op = (string) ($_POST['op'] ?? '');
    $id = post_id('id');
    $existing = $id ? contract_row($id) : null;
    if ($id && !$existing) { flash('bad', 'Contract not found.'); redirect('contracts.php'); }

    if ($op === 'save') {
        $renewFrom = post_id('renewed_from_id');
        $renewOf = $renewFrom ? contract_row($renewFrom) : null;
        $form = [
            'employee_id' => post_id('employee_id'), 'contract_no' => strtoupper(post_str('contract_no', 40)),
            'position_id' => post_id('position_id'), 'employment_type' => post_str('employment_type', 30),
            'start_date' => post_str('start_date', 10), 'end_date' => post_str('end_date', 10),
            'salary' => post_str('salary', 20), 'benefits' => post_str('benefits', 2000), 'working_hours' => post_str('working_hours', 100),
            'duties' => post_str('duties', 4000), 'probation_months' => post_str('probation_months', 3), 'terms' => post_str('terms', 8000),
            'status' => $existing ? $existing['status'] : 'draft', 'renewed_from_id' => $renewOf ? (int) $renewOf['id'] : null,
        ];
        $emp = $form['employee_id'] ? find_employee_basic($form['employee_id']) : null;
        if (!$emp) $errors['employee_id'] = 'Choose the employee.';
        if ($existing && in_array($existing['status'], ['renewed', 'terminated', 'expired'], true)) $errors['_'] = 'A ' . strtolower(CONTRACT_STATUSES[$existing['status']]) . ' contract can no longer be edited.';
        if ($form['contract_no'] === '' || !preg_match('/^[A-Z0-9][A-Z0-9\-\/_.]*$/', $form['contract_no'])) $errors['contract_no'] = 'Enter a contract number (letters, numbers, dashes).';
        if (!isset(employment_type_names()[$form['employment_type']])) $errors['employment_type'] = 'Choose the employment type.';
        if (!valid_date($form['start_date'])) $errors['start_date'] = 'Enter the start date.';
        if ($form['end_date'] !== '' && !valid_date($form['end_date'])) $errors['end_date'] = 'Enter a valid end date.';
        if (!isset($errors['start_date']) && !isset($errors['end_date']) && $form['end_date'] !== '' && $form['end_date'] < $form['start_date']) $errors['end_date'] = 'The end date cannot be before the start date.';
        if (in_array($form['employment_type'], ['probationary', 'project_based', 'seasonal', 'independent_contractor'], true) && $form['end_date'] === '') {
            $errors['end_date'] = 'A ' . strtolower(employment_type_names()[$form['employment_type']] ?? 'fixed-term') . ' contract needs an end date.';
        }
        if ($form['employment_type'] === 'probationary' && !isset($errors['end_date']) && $form['end_date'] !== ''
            && $form['end_date'] > date('Y-m-d', strtotime($form['start_date'] . ' +6 months -1 day'))) {
            $errors['end_date'] = 'Probation cannot exceed 6 months (Labor Code, Art. 296).';
        }
        $salary = null;
        if ($form['salary'] !== '') {
            $s = str_replace([',', '₱', ' '], '', $form['salary']);
            if (!preg_match('/^\d{1,10}(\.\d{1,2})?$/', $s)) $errors['salary'] = 'Enter an amount like 18000.00.';
            else $salary = $s;
        }
        if ($form['probation_months'] !== '' && (!ctype_digit($form['probation_months']) || (int) $form['probation_months'] > 6)) $errors['probation_months'] = 'Enter 0 to 6 months.';
        if ($emp && $form['position_id'] && !isset(position_options((int) $emp['company_id'])[$form['position_id']])) $errors['position_id'] = 'Choose a position from the employee\'s company.';
        if ($emp && !isset($errors['contract_no'])) {
            $stmt = $db->prepare('SELECT id FROM employment_contracts WHERE company_id = ? AND contract_no = ? AND id <> ?');
            $cid = (int) $emp['company_id'];
            $self = $id ?? 0;
            $stmt->bind_param('isi', $cid, $form['contract_no'], $self);
            $stmt->execute();
            if ($stmt->get_result()->fetch_row()) $errors['contract_no'] = 'This contract number is already used.';
            $stmt->close();
        }
        // No two current contracts for the same employee and dates
        if ($emp && !isset($errors['start_date']) && !isset($errors['end_date'])) {
            $end = $form['end_date'] ?: '9999-12-31';
            $stmt = $db->prepare("SELECT contract_no FROM employment_contracts WHERE employee_id = ? AND id NOT IN (?, ?)
                                  AND status NOT IN ('renewed','terminated','expired','draft') AND start_date <= ? AND COALESCE(end_date, '9999-12-31') >= ? LIMIT 1");
            $eid = (int) $emp['id'];
            $self = $id ?? 0;
            $rf = $renewOf ? (int) $renewOf['id'] : 0;
            $stmt->bind_param('iiiss', $eid, $self, $rf, $end, $form['start_date']);
            $stmt->execute();
            $clash = $stmt->get_result()->fetch_row();
            $stmt->close();
            if ($clash) $errors['start_date'] = 'These dates overlap contract ' . $clash[0] . '.';
        }
        [$tmp, $ext, $size, $fileErr] = check_upload('contract_file', ['pdf', 'jpg', 'png'], null, 10 * 1024 * 1024);
        if ($fileErr) $errors['contract_file'] = $fileErr;

        if (!$errors) {
            $moved = [];
            try {
                $db->begin_transaction();
                $n = fn ($v) => $v === '' ? null : $v;
                $pm = $form['probation_months'] === '' ? null : (int) $form['probation_months'];
                $cid = (int) $emp['company_id'];
                $eid = (int) $emp['id'];
                $endDate = $n($form['end_date']);
                $benefits = $n($form['benefits']); $hours = $n($form['working_hours']); $duties = $n($form['duties']); $terms = $n($form['terms']);
                if ($existing) {
                    $stmt = $db->prepare('UPDATE employment_contracts SET employee_id=?, contract_no=?, position_id=?, employment_type=?, start_date=?, end_date=?,
                        salary=?, benefits=?, working_hours=?, duties=?, probation_months=?, terms=? WHERE id=?');
                    $stmt->bind_param('isisssssssisi', $eid, $form['contract_no'], $form['position_id'], $form['employment_type'], $form['start_date'],
                        $endDate, $salary, $benefits, $hours, $duties, $pm, $terms, $id);
                    $stmt->execute();
                    $stmt->close();
                    audit($cid, $user['id'], 'employment_contracts', $id, 'updated', ['contract_no' => $form['contract_no']]);
                } else {
                    $stmt = $db->prepare("INSERT INTO employment_contracts (company_id, employee_id, contract_no, position_id, employment_type, start_date,
                        end_date, salary, benefits, working_hours, duties, probation_months, terms, renewed_from_id, status)
                        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,'draft')");
                    $stmt->bind_param('iisisssssssisi', $cid, $eid, $form['contract_no'], $form['position_id'], $form['employment_type'], $form['start_date'],
                        $endDate, $salary, $benefits, $hours, $duties, $pm, $terms, $form['renewed_from_id']);
                    $stmt->execute();
                    $id = (int) $db->insert_id;
                    $stmt->close();
                    if ($renewOf) {
                        $rid = (int) $renewOf['id'];
                        $db->query("UPDATE employment_contracts SET status = 'renewed' WHERE id = $rid");
                        db_exec("INSERT INTO employee_movements (company_id, employee_id, movement_type, effective_date, reason, approved_by)
                                 VALUES (?, ?, 'contract_renewal', ?, ?, ?)",
                                [(int) $cid, (int) $eid, $form['start_date'], 'Contract ' . $form['contract_no'] . ' renews ' . $renewOf['contract_no'], (int) $user['id']]);
                    }
                    audit($cid, $user['id'], 'employment_contracts', $id, 'created', ['contract_no' => $form['contract_no'], 'renews' => $renewOf['contract_no'] ?? null]);
                }
                if ($tmp) {
                    $path = save_upload($tmp, $ext, "contracts/$eid", $form['contract_no'], $moved);
                    $stmt = $db->prepare('UPDATE employment_contracts SET file_path = ? WHERE id = ?');
                    $stmt->bind_param('si', $path, $id);
                    $stmt->execute();
                    $stmt->close();
                }
                $db->commit();
                if ($tmp && !empty($existing['file_path'])) delete_stored_file($existing['file_path']);
                flash('ok', 'Contract ' . $form['contract_no'] . ($existing ? ' saved.' : ($renewOf ? ' created as the renewal of ' . $renewOf['contract_no'] . '.' : ' created as a draft.')));
                redirect('contracts.php?action=view&id=' . $id);
            } catch (Throwable $ex) {
                try { $db->rollback(); } catch (Throwable $ignored) {}
                foreach ($moved as $f) @unlink($f);
                $errors['_'] = DEBUG ? 'Not saved: ' . $ex->getMessage() : 'Not saved. Try again.';
            }
        }
        $_GET['action'] = $existing ? 'edit' : ($renewOf ? 'renew' : 'create');
        $_GET['id'] = (string) ($existing['id'] ?? ($renewOf['id'] ?? ''));
    }

    if ($op === 'status' && $existing) {
        $to = post_str('to', 20);
        $allowed = CONTRACT_NEXT[$existing['status']] ?? [];
        if (!in_array($to, $allowed, true)) {
            flash('bad', 'That status change is not allowed.');
        } elseif ($to === 'signed' && !$existing['file_path']) {
            flash('bad', 'Upload the signed contract (Edit) before marking it signed.');
        } else {
            $stmt = $db->prepare('UPDATE employment_contracts SET status = ? WHERE id = ?');
            $stmt->bind_param('si', $to, $id);
            $stmt->execute();
            $stmt->close();
            audit((int) $existing['company_id'], $user['id'], 'employment_contracts', $id, 'status_' . $to, ['from' => $existing['status']], post_str('remarks', 500) ?: null);
            flash('ok', 'Contract ' . $existing['contract_no'] . ' is now ' . strtolower(CONTRACT_STATUSES[$to]) . '.');
        }
        redirect('contracts.php?action=view&id=' . $id);
    }

    if ($op === 'delete' && $existing) {
        if (!in_array($existing['status'], ['draft', 'for_approval'], true)) {
            flash('bad', 'Only draft contracts can be deleted. Terminate it instead.');
            redirect('contracts.php?action=view&id=' . $id);
        }
        $db->query('DELETE FROM employment_contracts WHERE id = ' . (int) $id);
        delete_stored_file($existing['file_path']);
        audit((int) $existing['company_id'], $user['id'], 'employment_contracts', $id, 'deleted', ['contract_no' => $existing['contract_no']]);
        flash('ok', 'Draft ' . $existing['contract_no'] . ' deleted.');
        redirect('contracts.php');
    }
}

$action = (string) ($_GET['action'] ?? 'list');

// ---------------- FORM (create / edit / renew) ----------------
if (in_array($action, ['create', 'edit', 'renew'], true)) {
    $row = in_array($action, ['edit', 'renew'], true) ? contract_row((int) get_id('id')) : null;
    if ($action !== 'create' && !$row) { flash('bad', 'Contract not found.'); redirect('contracts.php'); }
    $renewOf = $action === 'renew' ? $row : null;
    if ($renewOf && !in_array($renewOf['status'], ['active', 'expiring', 'expired', 'signed'], true)) {
        flash('bad', 'Only signed, active, expiring or expired contracts can be renewed.');
        redirect('contracts.php?action=view&id=' . (int) $renewOf['id']);
    }
    $preEmployee = $row ? (int) $row['employee_id'] : (int) get_id('employee');
    $preEmp = $preEmployee ? find_employee_basic($preEmployee) : null;
    if ($form) {
        $v = $form;
    } elseif ($action === 'edit') {
        $v = $row;
    } elseif ($renewOf) {
        $start = $renewOf['end_date'] ? date('Y-m-d', strtotime($renewOf['end_date'] . ' +1 day')) : date('Y-m-d');
        $v = $renewOf;
        $v['contract_no'] = next_contract_no((int) $renewOf['company_id']);
        $v['start_date'] = $start;
        $v['end_date'] = '';
        $v['file_path'] = null;
        $v['renewed_from_id'] = $renewOf['id'];
        if ($v['employment_type'] === 'probationary') $v['employment_type'] = 'regular';
    } else {
        $v = ['employee_id' => $preEmp['id'] ?? '', 'contract_no' => next_contract_no((int) ($preEmp['company_id'] ?? allowed_company_ids()[0])),
              'position_id' => $preEmp['position_id'] ?? '', 'employment_type' => $preEmp['employment_type'] ?? 'probationary',
              'start_date' => $preEmp['date_hired'] ?? date('Y-m-d'), 'end_date' => $preEmp['probation_end_date'] ?? '', 'salary' => '',
              'benefits' => '', 'working_hours' => 'Monday to Saturday, 8:00 AM to 5:00 PM, 1-hour break', 'duties' => '',
              'probation_months' => ($preEmp['employment_type'] ?? 'probationary') === 'probationary' ? '6' : '', 'terms' => ''];
    }
    $companyForPositions = (int) ($preEmp['company_id'] ?? allowed_company_ids()[0]);
    $err = $errors;
    $title = $action === 'edit' ? 'Edit contract ' . $row['contract_no'] : ($renewOf ? 'Renew contract ' . $renewOf['contract_no'] : 'New contract');
    layout_start($title, 'contracts');
    ?>
    <section class="page-head"><div><p class="crumbs"><a href="contracts.php">Contracts</a> / <?= $row ? e($row['contract_no']) . ' / ' : '' ?><?= $action === 'edit' ? 'Edit' : ($renewOf ? 'Renew' : 'New') ?></p>
      <h1><?= e($title) ?></h1>
      <?php if ($renewOf): ?><p class="muted">Saving creates a new draft and marks <?= e($renewOf['contract_no']) ?> as renewed.</p><?php endif; ?></div></section>
    <?php if ($err): ?><div class="alert alert--bad" role="alert"><?= isset($err['_']) ? e($err['_']) : 'Check the highlighted fields. Choose the file again if you had selected one.' ?></div><?php endif; ?>
    <form method="post" action="contracts.php" enctype="multipart/form-data" class="emp-form" novalidate>
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="op" value="save">
      <?php if ($action === 'edit'): ?><input type="hidden" name="id" value="<?= (int) $row['id'] ?>"><?php endif; ?>
      <?php if ($renewOf): ?><input type="hidden" name="renewed_from_id" value="<?= (int) $renewOf['id'] ?>"><?php endif; ?>
      <fieldset class="panel form-section"><legend>Contract</legend>
        <div class="form-grid form-grid--3">
          <label class="field"><span class="field__label">Employee</span>
            <select class="input" name="employee_id"<?= $renewOf ? ' disabled' : '' ?><?= ui_aria($err, 'employee_id') ?>><?= ui_options(employee_options(), $v['employee_id'], 'Select') ?></select>
            <?php if ($renewOf): ?><input type="hidden" name="employee_id" value="<?= (int) $renewOf['employee_id'] ?>"><?php endif; ?>
            <?= ui_err($err, 'employee_id') ?></label>
          <label class="field"><span class="field__label">Contract no.</span>
            <input class="input input--id" name="contract_no" value="<?= e((string) $v['contract_no']) ?>" maxlength="40"<?= ui_aria($err, 'contract_no') ?>><?= ui_err($err, 'contract_no') ?></label>
          <label class="field"><span class="field__label">Employment type</span>
            <select class="input" name="employment_type"<?= ui_aria($err, 'employment_type') ?>><?= ui_options(employment_type_names(null, true) + array_intersect_key(employment_type_names(), [(string) $v['employment_type'] => 1]), $v['employment_type']) ?></select><?= ui_err($err, 'employment_type') ?></label>
          <label class="field"><span class="field__label">Position</span>
            <select class="input" name="position_id"<?= ui_aria($err, 'position_id') ?>><?= ui_options(position_options($companyForPositions), $v['position_id'], 'None') ?></select><?= ui_err($err, 'position_id') ?></label>
          <label class="field"><span class="field__label">Start date</span>
            <input class="input" type="date" name="start_date" value="<?= e((string) $v['start_date']) ?>"<?= ui_aria($err, 'start_date') ?>><?= ui_err($err, 'start_date') ?></label>
          <label class="field"><span class="field__label">End date</span>
            <input class="input" type="date" name="end_date" value="<?= e((string) $v['end_date']) ?>"<?= ui_aria($err, 'end_date') ?>>
            <span class="field__hint">Blank for regular employment without an end date.</span><?= ui_err($err, 'end_date') ?></label>
          <label class="field"><span class="field__label">Monthly salary</span>
            <span class="money"><span aria-hidden="true">₱</span><input class="input" name="salary" value="<?= e((string) $v['salary']) ?>" inputmode="decimal"<?= ui_aria($err, 'salary') ?>></span><?= ui_err($err, 'salary') ?></label>
          <label class="field"><span class="field__label">Probation (months)</span>
            <input class="input" type="number" name="probation_months" value="<?= e((string) $v['probation_months']) ?>" min="0" max="6"<?= ui_aria($err, 'probation_months') ?>><?= ui_err($err, 'probation_months') ?></label>
          <label class="field"><span class="field__label">Working hours</span>
            <input class="input" name="working_hours" value="<?= e((string) $v['working_hours']) ?>" maxlength="100"></label>
        </div>
      </fieldset>
      <fieldset class="panel form-section"><legend>Terms</legend>
        <div class="form-grid">
          <label class="field field--wide"><span class="field__label">Duties and responsibilities</span><textarea class="input" name="duties" rows="3"><?= e((string) $v['duties']) ?></textarea></label>
          <label class="field field--wide"><span class="field__label">Benefits</span><textarea class="input" name="benefits" rows="2"><?= e((string) $v['benefits']) ?></textarea></label>
          <label class="field field--wide"><span class="field__label">Other terms and conditions</span><textarea class="input" name="terms" rows="4"><?= e((string) $v['terms']) ?></textarea></label>
          <label class="field field--wide"><span class="field__label"><?= !empty($v['file_path']) ? 'Replace signed contract' : 'Signed contract (optional)' ?></span>
            <input class="input" type="file" name="contract_file" accept="application/pdf,image/jpeg,image/png"<?= ui_aria($err, 'contract_file') ?>>
            <span class="field__hint">PDF, JPG or PNG, up to 10 MB. Needed before marking the contract signed.</span><?= ui_err($err, 'contract_file') ?></label>
        </div>
      </fieldset>
      <div class="form-actions"><a class="btn btn--ghost" href="<?= $row ? 'contracts.php?action=view&id=' . (int) $row['id'] : 'contracts.php' ?>">Cancel</a>
        <button class="btn btn--primary" type="submit"><?= $action === 'edit' ? 'Save changes' : ($renewOf ? 'Create renewal' : 'Create contract') ?></button></div>
    </form>
    <?php
    layout_end(['assets/employees.js']);
    exit;
}

// ---------------- VIEW ----------------
if ($action === 'view') {
    $c = contract_row((int) get_id('id'));
    if (!$c) { flash('bad', 'Contract not found.'); redirect('contracts.php'); }
    $daysLeft = $c['end_date'] ? (int) floor((strtotime($c['end_date']) - strtotime(date('Y-m-d'))) / 86400) : null;
    layout_start('Contract ' . $c['contract_no'], 'contracts');
    ?>
    <section class="page-head"><div><p class="crumbs"><a href="contracts.php">Contracts</a> / <?= e($c['contract_no']) ?></p>
      <h1><?= e($c['contract_no']) ?> <?= ui_chip($c['status'], CONTRACT_STATUSES[$c['status']]) ?></h1>
      <p class="muted"><a href="register_employee.php?action=view&id=<?= (int) $c['employee_id'] ?>"><?= e($c['first_name'] . ' ' . $c['last_name']) ?></a> · <?= e($c['employee_no']) ?></p></div>
      <div class="head-actions">
        <?php foreach (CONTRACT_NEXT[$c['status']] ?? [] as $to): ?>
          <?= ui_post_button('contracts.php', ['op' => 'status', 'id' => $c['id'], 'to' => $to],
              ['for_approval' => 'Submit for approval', 'approved' => 'Approve', 'draft' => 'Return to draft', 'for_signature' => 'Send for signature',
               'signed' => 'Mark signed', 'active' => 'Activate', 'terminated' => 'Terminate'][$to],
              $to === 'terminated' ? 'btn btn--danger-ghost' : 'btn btn--primary', $to === 'terminated' ? 'Terminate contract ' . $c['contract_no'] . '?' : null) ?>
        <?php endforeach; ?>
        <?php if (in_array($c['status'], ['active', 'expiring', 'expired', 'signed'], true) && !$c['renewal_id']): ?><a class="btn btn--primary" href="contracts.php?action=renew&id=<?= (int) $c['id'] ?>">Renew</a><?php endif; ?>
        <?php if (!in_array($c['status'], ['renewed', 'terminated', 'expired'], true)): ?><a class="btn btn--ghost" href="contracts.php?action=edit&id=<?= (int) $c['id'] ?>">Edit</a><?php endif; ?>
        <?php if (in_array($c['status'], ['draft', 'for_approval'], true)): ?><?= ui_post_button('contracts.php', ['op' => 'delete', 'id' => $c['id']], 'Delete', 'btn btn--danger', 'Delete draft ' . $c['contract_no'] . '?') ?><?php endif; ?>
      </div></section>
    <?php if ($c['status'] === 'expiring'): ?><div class="alert alert--info">Ends in <?= $daysLeft ?> day<?= $daysLeft === 1 ? '' : 's' ?> (<?= e(fmt_date($c['end_date'])) ?>). Renew or let it end.</div><?php endif; ?>
    <div class="detail-grid">
      <section class="panel"><h2>Contract</h2><dl class="facts">
        <div><dt>Employment type</dt><dd><?= e(employment_type_names()[$c['employment_type']] ?? $c['employment_type']) ?></dd></div>
        <div><dt>Position</dt><dd><?= e($c['position_title'] ?? '—') ?></dd></div>
        <div><dt>Period</dt><dd><?= e(fmt_date($c['start_date'])) ?> to <?= e($c['end_date'] ? fmt_date($c['end_date']) : 'no end date') ?></dd></div>
        <div><dt>Monthly salary</dt><dd><?= $c['salary'] !== null ? '₱' . number_format((float) $c['salary'], 2) : '—' ?></dd></div>
        <div><dt>Probation</dt><dd><?= $c['probation_months'] !== null ? (int) $c['probation_months'] . ' months' : '—' ?></dd></div>
        <div><dt>Working hours</dt><dd><?= e($c['working_hours'] ?: '—') ?></dd></div>
        <?php if ($c['renewed_from_no']): ?><div><dt>Renews</dt><dd><a href="contracts.php?action=view&id=<?= (int) $c['renewed_from_id'] ?>"><?= e($c['renewed_from_no']) ?></a></dd></div><?php endif; ?>
        <?php if ($c['renewal_id']): ?><div><dt>Renewed by</dt><dd><a href="contracts.php?action=view&id=<?= (int) $c['renewal_id'] ?>">View renewal</a></dd></div><?php endif; ?>
        <div><dt>Signed copy</dt><dd><?= $c['file_path'] ? '<a href="private_file.php?contract=' . (int) $c['id'] . '" target="_blank" rel="noopener">Open file</a>' : 'Not uploaded' ?></dd></div>
      </dl></section>
      <section class="panel"><h2>Terms</h2>
        <?php foreach (['duties' => 'Duties', 'benefits' => 'Benefits', 'terms' => 'Other terms'] as $f => $label): ?>
          <h3 class="subhead"><?= $label ?></h3><p class="prewrap"><?= e($c[$f] ?: '—') ?></p>
        <?php endforeach; ?></section>
    </div>
    <?php
    layout_end(['assets/employees.js']);
    exit;
}

// ---------------- LIST ----------------
$status = (string) ($_GET['status'] ?? '');
$q = trim((string) ($_GET['q'] ?? ''));
$where = [company_filter('c.company_id')];
$types = '';
$params = [];
if ($status === 'current') $where[] = "c.status IN ('signed','active','expiring')";
elseif (isset(CONTRACT_STATUSES[$status])) { $where[] = 'c.status = ?'; $types .= 's'; $params[] = $status; }
if ($q !== '') {
    $where[] = "(CONCAT(e.first_name, ' ', e.last_name) LIKE ? OR e.employee_no LIKE ? OR c.contract_no LIKE ?)";
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
    $types .= 'sss';
    array_push($params, $like, $like, $like);
}
$stmt = $db->prepare('SELECT c.*, e.first_name, e.last_name, e.employee_no FROM employment_contracts c JOIN employees e ON e.id = c.employee_id
                      WHERE ' . implode(' AND ', $where) . ' ORDER BY FIELD(c.status, "expiring", "for_approval", "for_signature", "approved", "draft") DESC, c.end_date IS NULL, c.end_date, c.id DESC LIMIT 200');
if ($types) $stmt->bind_param($types, ...$params);
$stmt->execute();
$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();
$counts = $db->query('SELECT status, COUNT(*) FROM employment_contracts c WHERE ' . company_filter('c.company_id') . ' GROUP BY status')->fetch_all(MYSQLI_NUM);
$count = array_column($counts, 1, 0);

layout_start('Contracts', 'contracts');
?>
<section class="page-head"><div><h1>Contracts</h1>
  <p class="muted"><?= (int) ($count['expiring'] ?? 0) ?> expiring within <?= EXPIRING_DAYS ?> days · <?= (int) ($count['for_approval'] ?? 0) + (int) ($count['for_signature'] ?? 0) ?> waiting for approval or signature</p></div>
  <a class="btn btn--primary" href="contracts.php?action=create">New contract</a></section>
<?= ui_subnav(['' => ['All', 'contracts.php'], 'current' => ['Current', 'contracts.php?status=current'],
    'expiring' => ['Expiring', 'contracts.php?status=expiring', $count['expiring'] ?? 0], 'draft' => ['Drafts', 'contracts.php?status=draft', $count['draft'] ?? 0],
    'for_approval' => ['For approval', 'contracts.php?status=for_approval', $count['for_approval'] ?? 0], 'expired' => ['Expired', 'contracts.php?status=expired']], $status) ?>
<section class="panel">
  <form class="filters" method="get" action="contracts.php" role="search">
    <?php if ($status !== ''): ?><input type="hidden" name="status" value="<?= e($status) ?>"><?php endif; ?>
    <label class="visually-hidden" for="q">Search</label><input class="input" id="q" name="q" value="<?= e($q) ?>" placeholder="Employee or contract no.">
    <button class="btn btn--ghost btn--sm" type="submit">Search</button></form>
  <?php if (!$rows): ?><p class="empty">No contracts here.</p><?php else: ?>
  <div class="table-wrap"><table class="data">
    <thead><tr><th scope="col">Contract</th><th scope="col">Employee</th><th scope="col" class="col-opt">Type</th><th scope="col">Period</th><th scope="col">Status</th></tr></thead>
    <tbody><?php foreach ($rows as $c): ?>
      <tr><td><a class="emp-name" href="contracts.php?action=view&id=<?= (int) $c['id'] ?>"><?= e($c['contract_no']) ?></a></td>
        <td><?= e($c['last_name'] . ', ' . $c['first_name']) ?><span class="emp-no"><?= e($c['employee_no']) ?></span></td>
        <td class="col-opt"><?= e(employment_type_names()[$c['employment_type']] ?? $c['employment_type']) ?></td>
        <td><?= e(fmt_date($c['start_date'])) ?> – <?= e($c['end_date'] ? fmt_date($c['end_date']) : 'open') ?></td>
        <td><?= ui_chip($c['status'], CONTRACT_STATUSES[$c['status']]) ?></td></tr>
    <?php endforeach; ?></tbody></table></div><?php endif; ?>
</section>
<?php layout_end(['assets/employees.js']);
