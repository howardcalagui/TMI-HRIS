<?php
/**
 * trainings.php — Training records (employee_trainings) and the catalog (trainings).
 *   ?tab=records (default) · ?tab=catalog · ?tab=compliance
 *   ?action=record&id= (edit) · ?action=record (new) · ?action=course&id= / ?action=course (catalog form)
 * Certificates are saved as employee_documents ("Training Certificates") and linked by certificate_document_id.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/uploads.php';

$user = require_login();
ensure_permissions();
require_permission('trainings.manage');
$db = db();

const TRAINING_STATUSES = ['planned' => 'Planned', 'ongoing' => 'Ongoing', 'completed' => 'Completed', 'failed' => 'Failed', 'cancelled' => 'Cancelled'];
const CERT_CATEGORY = 'Training Certificates';
const DUE_DAYS = 14;
const CERT_WARN_DAYS = 60;

function course(int $id): ?array
{
    $stmt = db()->prepare('SELECT t.*, (SELECT COUNT(*) FROM employee_trainings et WHERE et.training_id = t.id) AS records
                           FROM trainings t WHERE t.id = ? AND ' . company_filter('t.company_id'));
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $r = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $r ?: null;
}

function training_record(int $id): ?array
{
    $stmt = db()->prepare('SELECT et.*, t.title, t.company_id, t.validity_months, t.is_mandatory, e.first_name, e.last_name, e.employee_no
                           FROM employee_trainings et JOIN trainings t ON t.id = et.training_id JOIN employees e ON e.id = et.employee_id
                           WHERE et.id = ? AND ' . company_filter('t.company_id'));
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $r = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $r ?: null;
}

function course_options(): array
{
    $out = [];
    foreach (db()->query('SELECT id, title, company_id FROM trainings WHERE ' . company_filter('company_id') . ' ORDER BY title')->fetch_all(MYSQLI_ASSOC) as $t) {
        $out[(int) $t['id']] = $t['title'];
    }
    return $out;
}

$errors = [];
$form = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The form expired. Please try again.'); redirect('trainings.php'); }
    $op = (string) ($_POST['op'] ?? '');
    $id = post_id('id');

    // ----- Catalog -----
    if ($op === 'save_course') {
        $existing = $id ? course($id) : null;
        $form = ['title' => post_str('title', 200), 'provider' => post_str('provider', 200), 'is_mandatory' => (int) !empty($_POST['is_mandatory']),
                 'validity_months' => post_str('validity_months', 4), 'company_id' => post_id('company_id') ?? allowed_company_ids()[0]];
        if ($form['title'] === '') $errors['title'] = 'Enter the training title.';
        if ($form['validity_months'] !== '' && (!ctype_digit($form['validity_months']) || (int) $form['validity_months'] < 1 || (int) $form['validity_months'] > 120)) {
            $errors['validity_months'] = 'Enter 1 to 120 months, or leave blank if it does not expire.';
        }
        if (!in_array($form['company_id'], allowed_company_ids(), true)) $errors['title'] = 'Choose a company you manage.';
        if (!$errors) {
            $valid = $form['validity_months'] === '' ? null : (int) $form['validity_months'];
            $prov = $form['provider'] ?: null;
            if ($existing) {
                $stmt = $db->prepare('UPDATE trainings SET title = ?, provider = ?, is_mandatory = ?, validity_months = ? WHERE id = ?');
                $stmt->bind_param('ssiii', $form['title'], $prov, $form['is_mandatory'], $valid, $id);
            } else {
                $stmt = $db->prepare('INSERT INTO trainings (company_id, title, provider, is_mandatory, validity_months) VALUES (?, ?, ?, ?, ?)');
                $stmt->bind_param('issii', $form['company_id'], $form['title'], $prov, $form['is_mandatory'], $valid);
            }
            $stmt->execute();
            $id = $id ?: (int) $db->insert_id;
            $stmt->close();
            audit((int) $form['company_id'], $user['id'], 'trainings', $id, $existing ? 'updated' : 'created', $form);
            flash('ok', 'Training "' . $form['title'] . '" saved.');
            redirect('trainings.php?tab=catalog');
        }
        $_GET['action'] = 'course';
        $_GET['id'] = (string) ($existing['id'] ?? '');
    }
    if ($op === 'delete_course' && $id && ($c = course($id))) {
        if ((int) $c['records'] > 0) {
            flash('bad', '"' . $c['title'] . '" has ' . $c['records'] . ' employee record(s). Delete those first.');
        } else {
            $db->query('UPDATE training_needs SET training_id = NULL WHERE training_id = ' . $id);
            $db->query('DELETE FROM trainings WHERE id = ' . $id);
            audit((int) $c['company_id'], $user['id'], 'trainings', $id, 'deleted', ['title' => $c['title']]);
            flash('ok', '"' . $c['title'] . '" deleted.');
        }
        redirect('trainings.php?tab=catalog');
    }

    // ----- Employee records -----
    if ($op === 'save_record') {
        $existing = $id ? training_record($id) : null;
        if ($id && !$existing) { flash('bad', 'Record not found.'); redirect('trainings.php'); }
        $form = ['employee_id' => post_id('employee_id'), 'training_id' => post_id('training_id'), 'date_from' => post_str('date_from', 10),
                 'date_to' => post_str('date_to', 10), 'duration_hours' => post_str('duration_hours', 8), 'cost' => post_str('cost', 16),
                 'status' => post_str('status', 20), 'expiry_date' => post_str('expiry_date', 10)];
        $emp = $form['employee_id'] ? find_employee_basic($form['employee_id']) : null;
        $c = $form['training_id'] ? course($form['training_id']) : null;
        if (!$emp) $errors['employee_id'] = 'Choose the employee.';
        if (!$c) $errors['training_id'] = 'Choose the training.';
        if ($emp && $c && (int) $c['company_id'] !== (int) $emp['company_id']) $errors['training_id'] = 'This training belongs to another company.';
        if (!isset(TRAINING_STATUSES[$form['status']])) $errors['status'] = 'Choose the status.';
        foreach (['date_from', 'date_to', 'expiry_date'] as $f) if ($form[$f] !== '' && !valid_date($form[$f])) $errors[$f] = 'Enter a valid date.';
        if ($form['date_from'] === '' && in_array($form['status'], ['ongoing', 'completed', 'failed'], true)) $errors['date_from'] = 'Enter when the training started.';
        if (!isset($errors['date_from']) && !isset($errors['date_to']) && $form['date_to'] !== '' && $form['date_from'] !== '' && $form['date_to'] < $form['date_from']) $errors['date_to'] = 'The end cannot be before the start.';
        if ($form['status'] === 'completed' && $form['date_to'] === '') $errors['date_to'] = 'Enter when the training was completed.';
        if ($form['status'] === 'completed' && $form['date_to'] > date('Y-m-d')) $errors['date_to'] = 'A completed training cannot end in the future.';
        if ($form['duration_hours'] !== '' && (!is_numeric($form['duration_hours']) || (float) $form['duration_hours'] <= 0 || (float) $form['duration_hours'] > 2000)) $errors['duration_hours'] = 'Enter hours, e.g. 8 or 16.5.';
        $cost = null;
        if ($form['cost'] !== '') {
            $cs = str_replace([',', '₱', ' '], '', $form['cost']);
            if (!preg_match('/^\d{1,10}(\.\d{1,2})?$/', $cs)) $errors['cost'] = 'Enter an amount like 3500.00.';
            else $cost = $cs;
        }
        [$tmp, $ext, $size, $fileErr] = check_upload('certificate', ['pdf', 'jpg', 'png']);
        if ($fileErr) $errors['certificate'] = $fileErr;
        if ($tmp && $form['status'] !== 'completed') $errors['certificate'] = 'Certificates can be attached once the training is completed.';
        // Certificate expiry: blank = date completed + validity months
        if (!$errors && $form['status'] === 'completed' && $form['expiry_date'] === '' && $c['validity_months']) {
            $form['expiry_date'] = date('Y-m-d', strtotime($form['date_to'] . ' +' . (int) $c['validity_months'] . ' months'));
        }

        if (!$errors) {
            $moved = [];
            try {
                $db->begin_transaction();
                $n = fn ($v) => $v === '' ? null : $v;
                $from = $n($form['date_from']); $to = $n($form['date_to']); $hours = $n($form['duration_hours']); $exp = $n($form['expiry_date']);
                $eid = (int) $emp['id']; $tid = (int) $c['id'];
                if ($existing) {
                    $stmt = $db->prepare('UPDATE employee_trainings SET training_id=?, employee_id=?, date_from=?, date_to=?, duration_hours=?, cost=?, expiry_date=?, status=? WHERE id=?');
                    $stmt->bind_param('iissssssi', $tid, $eid, $from, $to, $hours, $cost, $exp, $form['status'], $id);
                } else {
                    $stmt = $db->prepare('INSERT INTO employee_trainings (training_id, employee_id, date_from, date_to, duration_hours, cost, expiry_date, status) VALUES (?,?,?,?,?,?,?,?)');
                    $stmt->bind_param('iissssss', $tid, $eid, $from, $to, $hours, $cost, $exp, $form['status']);
                }
                $stmt->execute();
                $id = $id ?: (int) $db->insert_id;
                $stmt->close();
                if ($tmp) {
                    $path = save_upload($tmp, $ext, "training-certificates/$eid", 'cert_' . $tid, $moved);
                    $docId = add_employee_document((int) $emp['company_id'], $eid, CERT_CATEGORY, 'Certificate: ' . $c['title'], $path, $ext, $size, $to, $exp, (int) $user['id']);
                    if (!empty($existing['certificate_document_id'])) $db->query('UPDATE employee_documents SET deleted_at = NOW() WHERE id = ' . (int) $existing['certificate_document_id']);
                    $db->query("UPDATE employee_trainings SET certificate_document_id = $docId WHERE id = $id");
                } elseif (!empty($existing['certificate_document_id'])) {
                    $stmt = $db->prepare('UPDATE employee_documents SET expiry_date = ? WHERE id = ?');
                    $doc = (int) $existing['certificate_document_id'];
                    $stmt->bind_param('si', $exp, $doc);
                    $stmt->execute();
                    $stmt->close();
                }
                audit((int) $emp['company_id'], $user['id'], 'employee_trainings', $id, $existing ? 'updated' : 'created',
                      ['training' => $c['title'], 'employee_id' => $eid, 'status' => $form['status']]);
                $db->commit();
                flash('ok', 'Training record saved for ' . $emp['full_name'] . '.');
                redirect('trainings.php');
            } catch (Throwable $ex) {
                try { $db->rollback(); } catch (Throwable $ignored) {}
                foreach ($moved as $f) @unlink($f);
                $errors['_'] = DEBUG ? 'Not saved: ' . $ex->getMessage() : 'Not saved. Try again.';
            }
        }
        $_GET['action'] = 'record';
        $_GET['id'] = (string) ($existing['id'] ?? '');
    }
    if ($op === 'delete_record' && $id && ($r = training_record($id))) {
        $db->begin_transaction();
        $db->query('DELETE FROM employee_trainings WHERE id = ' . $id);
        if ($r['certificate_document_id']) $db->query('UPDATE employee_documents SET deleted_at = NOW() WHERE id = ' . (int) $r['certificate_document_id']);
        audit((int) $r['company_id'], $user['id'], 'employee_trainings', $id, 'deleted', ['training' => $r['title']]);
        $db->commit();
        flash('ok', 'Training record deleted.');
        redirect('trainings.php');
    }
}

$action = (string) ($_GET['action'] ?? '');
$tab = (string) ($_GET['tab'] ?? 'records');

// ---------------- Forms ----------------
if ($action === 'course') {
    $row = get_id('id') ? course((int) get_id('id')) : null;
    $v = $form ?? ($row ?? ['title' => '', 'provider' => '', 'is_mandatory' => 0, 'validity_months' => '', 'company_id' => allowed_company_ids()[0]]);
    $err = $errors;
    layout_start($row ? 'Edit training' : 'Add training', 'trainings');
    $companies = [];
    foreach (db()->query('SELECT id, name FROM companies WHERE ' . company_filter('id'))->fetch_all(MYSQLI_ASSOC) as $co) $companies[(int) $co['id']] = $co['name'];
    ?>
    <section class="page-head"><div><p class="crumbs"><a href="trainings.php?tab=catalog">Trainings</a> / Catalog</p><h1><?= $row ? 'Edit training' : 'Add training' ?></h1></div></section>
    <form method="post" action="trainings.php" class="emp-form" novalidate>
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="save_course">
      <?php if ($row): ?><input type="hidden" name="id" value="<?= (int) $row['id'] ?>"><?php endif; ?>
      <fieldset class="panel form-section"><legend>Training</legend><div class="form-grid">
        <label class="field field--wide"><span class="field__label">Title</span><input class="input" name="title" value="<?= e((string) $v['title']) ?>" maxlength="200"<?= ui_aria($err, 'title') ?>><?= ui_err($err, 'title') ?></label>
        <label class="field"><span class="field__label">Provider</span><input class="input" name="provider" value="<?= e((string) $v['provider']) ?>" maxlength="200" placeholder="e.g. TESDA, in-house"></label>
        <label class="field"><span class="field__label">Certificate valid for (months)</span><input class="input" type="number" name="validity_months" value="<?= e((string) $v['validity_months']) ?>" min="1" max="120"<?= ui_aria($err, 'validity_months') ?>>
          <span class="field__hint">Blank if the certificate does not expire.</span><?= ui_err($err, 'validity_months') ?></label>
        <?php if (!$row && count($companies) > 1): ?><label class="field"><span class="field__label">Company</span><select class="input" name="company_id"><?= ui_options($companies, $v['company_id']) ?></select></label><?php endif; ?>
        <label class="check field--wide"><input type="checkbox" name="is_mandatory" value="1"<?= (int) $v['is_mandatory'] ? ' checked' : '' ?>> Mandatory for every active employee (shows in Compliance until completed)</label>
      </div></fieldset>
      <div class="form-actions"><a class="btn btn--ghost" href="trainings.php?tab=catalog">Cancel</a><button class="btn btn--primary" type="submit">Save training</button></div>
    </form>
    <?php layout_end(['assets/employees.js']); exit;
}

if ($action === 'record') {
    $row = get_id('id') ? training_record((int) get_id('id')) : null;
    if (get_id('id') && !$row) { flash('bad', 'Record not found.'); redirect('trainings.php'); }
    $courses = course_options();
    if (!$courses) { flash('bad', 'Add a training to the catalog first.'); redirect('trainings.php?action=course'); }
    $v = $form ?? ($row ?? ['employee_id' => get_id('employee') ?? '', 'training_id' => get_id('training') ?? '', 'date_from' => '', 'date_to' => '',
                            'duration_hours' => '', 'cost' => '', 'status' => 'planned', 'expiry_date' => '']);
    $err = $errors;
    layout_start($row ? 'Edit training record' : 'Add training record', 'trainings');
    ?>
    <section class="page-head"><div><p class="crumbs"><a href="trainings.php">Trainings</a> / Records</p><h1><?= $row ? 'Edit training record' : 'Add training record' ?></h1></div></section>
    <?php if ($err): ?><div class="alert alert--bad" role="alert"><?= isset($err['_']) ? e($err['_']) : 'Check the highlighted fields. Choose the certificate again if you had selected one.' ?></div><?php endif; ?>
    <form method="post" action="trainings.php" enctype="multipart/form-data" class="emp-form" novalidate>
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="save_record">
      <?php if ($row): ?><input type="hidden" name="id" value="<?= (int) $row['id'] ?>"><?php endif; ?>
      <fieldset class="panel form-section"><legend>Record</legend><div class="form-grid form-grid--3">
        <label class="field"><span class="field__label">Employee</span><select class="input" name="employee_id"<?= ui_aria($err, 'employee_id') ?>><?= ui_options(employee_options(), $v['employee_id'], 'Select') ?></select><?= ui_err($err, 'employee_id') ?></label>
        <label class="field"><span class="field__label">Training</span><select class="input" name="training_id"<?= ui_aria($err, 'training_id') ?>><?= ui_options($courses, $v['training_id'], 'Select') ?></select><?= ui_err($err, 'training_id') ?></label>
        <label class="field"><span class="field__label">Status</span><select class="input" name="status"<?= ui_aria($err, 'status') ?>><?= ui_options(TRAINING_STATUSES, $v['status']) ?></select><?= ui_err($err, 'status') ?></label>
        <label class="field"><span class="field__label">From</span><input class="input" type="date" name="date_from" value="<?= e((string) $v['date_from']) ?>"<?= ui_aria($err, 'date_from') ?>><?= ui_err($err, 'date_from') ?></label>
        <label class="field"><span class="field__label">To</span><input class="input" type="date" name="date_to" value="<?= e((string) $v['date_to']) ?>"<?= ui_aria($err, 'date_to') ?>><?= ui_err($err, 'date_to') ?></label>
        <label class="field"><span class="field__label">Duration (hours)</span><input class="input" name="duration_hours" value="<?= e((string) $v['duration_hours']) ?>" inputmode="decimal"<?= ui_aria($err, 'duration_hours') ?>><?= ui_err($err, 'duration_hours') ?></label>
        <label class="field"><span class="field__label">Cost</span><span class="money"><span aria-hidden="true">₱</span><input class="input" name="cost" value="<?= e((string) $v['cost']) ?>" inputmode="decimal"<?= ui_aria($err, 'cost') ?>></span><?= ui_err($err, 'cost') ?></label>
        <label class="field"><span class="field__label">Certificate expires</span><input class="input" type="date" name="expiry_date" value="<?= e((string) $v['expiry_date']) ?>"<?= ui_aria($err, 'expiry_date') ?>>
          <span class="field__hint">Blank: computed from the training's validity.</span><?= ui_err($err, 'expiry_date') ?></label>
        <label class="field"><span class="field__label"><?= !empty($row['certificate_document_id']) ? 'Replace certificate' : 'Certificate' ?></span>
          <input class="input" type="file" name="certificate" accept="application/pdf,image/jpeg,image/png"<?= ui_aria($err, 'certificate') ?>>
          <?php if (!empty($row['certificate_document_id'])): ?><span class="field__hint"><a href="private_file.php?doc=<?= (int) $row['certificate_document_id'] ?>" target="_blank" rel="noopener">Current certificate</a></span><?php endif; ?><?= ui_err($err, 'certificate') ?></label>
      </div></fieldset>
      <div class="form-actions"><a class="btn btn--ghost" href="trainings.php">Cancel</a><button class="btn btn--primary" type="submit">Save record</button></div>
    </form>
    <?php layout_end(['assets/employees.js']); exit;
}

// ---------------- Compliance data (also used for tab counts) ----------------
$cf = company_filter('t.company_id');
$due = $db->query("SELECT et.*, t.title, e.first_name, e.last_name FROM employee_trainings et JOIN trainings t ON t.id = et.training_id JOIN employees e ON e.id = et.employee_id
                   WHERE $cf AND et.status = 'planned' AND et.date_from BETWEEN CURDATE() AND CURDATE() + INTERVAL " . DUE_DAYS . " DAY ORDER BY et.date_from")->fetch_all(MYSQLI_ASSOC);
$expiring = $db->query("SELECT et.*, t.title, e.first_name, e.last_name FROM employee_trainings et JOIN trainings t ON t.id = et.training_id JOIN employees e ON e.id = et.employee_id
                        WHERE $cf AND et.status = 'completed' AND et.expiry_date IS NOT NULL AND et.expiry_date <= CURDATE() + INTERVAL " . CERT_WARN_DAYS . " DAY
                          AND e.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM employee_trainings n WHERE n.employee_id = et.employee_id AND n.training_id = et.training_id
                                                                  AND n.status = 'completed' AND (n.expiry_date IS NULL OR n.expiry_date > et.expiry_date))
                        ORDER BY et.expiry_date")->fetch_all(MYSQLI_ASSOC);
$missing = $db->query("SELECT t.id AS training_id, t.title, e.id AS employee_id, e.first_name, e.last_name, e.employee_no FROM trainings t
                       JOIN employees e ON e.company_id = t.company_id AND e.deleted_at IS NULL AND e.employment_status IN ('active','on_leave')
                       WHERE $cf AND t.is_mandatory = 1 AND NOT EXISTS (SELECT 1 FROM employee_trainings et WHERE et.training_id = t.id AND et.employee_id = e.id
                             AND et.status = 'completed' AND (et.expiry_date IS NULL OR et.expiry_date >= CURDATE()))
                       ORDER BY t.title, e.last_name")->fetch_all(MYSQLI_ASSOC);
$alertCount = count($due) + count($expiring) + count($missing);

layout_start('Trainings', 'trainings');
?>
<section class="page-head"><div><h1>Trainings</h1></div>
  <div class="head-actions"><?php if ($tab === 'catalog'): ?><a class="btn btn--primary" href="trainings.php?action=course">Add training</a>
    <?php else: ?><a class="btn btn--primary" href="trainings.php?action=record">Add training record</a><?php endif; ?></div></section>
<?= ui_subnav(['records' => ['Records', 'trainings.php'], 'catalog' => ['Catalog', 'trainings.php?tab=catalog'], 'compliance' => ['Compliance', 'trainings.php?tab=compliance', $alertCount]], $tab) ?>

<?php if ($tab === 'catalog'):
    $courses = $db->query('SELECT t.*, (SELECT COUNT(*) FROM employee_trainings et WHERE et.training_id = t.id) AS records,
                                  (SELECT COUNT(*) FROM employee_trainings et WHERE et.training_id = t.id AND et.status = \'completed\') AS completed
                           FROM trainings t WHERE ' . company_filter('t.company_id') . ' ORDER BY t.title')->fetch_all(MYSQLI_ASSOC); ?>
  <section class="panel">
    <?php if (!$courses): ?><p class="empty">No trainings yet. <a href="trainings.php?action=course">Add the first one</a>.</p><?php else: ?>
    <div class="table-wrap"><table class="data"><thead><tr><th scope="col">Training</th><th scope="col" class="col-opt">Provider</th><th scope="col">Validity</th><th scope="col">Completed</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead>
      <tbody><?php foreach ($courses as $c): ?><tr>
        <td class="emp-name"><?= e($c['title']) ?> <?= (int) $c['is_mandatory'] ? '<span class="chip chip--consent chip--xs">Mandatory</span>' : '' ?></td>
        <td class="col-opt"><?= e($c['provider'] ?: '—') ?></td>
        <td><?= $c['validity_months'] ? (int) $c['validity_months'] . ' months' : 'No expiry' ?></td>
        <td><?= (int) $c['completed'] ?> of <?= (int) $c['records'] ?></td>
        <td class="actions"><a class="btn btn--ghost btn--sm" href="trainings.php?action=record&training=<?= (int) $c['id'] ?>">Assign</a>
          <a class="btn btn--ghost btn--sm" href="trainings.php?action=course&id=<?= (int) $c['id'] ?>">Edit</a>
          <?= ui_post_button('trainings.php', ['op' => 'delete_course', 'id' => $c['id']], 'Delete', 'btn btn--danger-ghost btn--sm', 'Delete "' . $c['title'] . '"?') ?></td>
      </tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
  </section>

<?php elseif ($tab === 'compliance'): ?>
  <div class="alert-groups">
    <section class="panel"><h2>Training due in <?= DUE_DAYS ?> days <span class="count"><?= count($due) ?></span></h2>
      <?php if (!$due): ?><p class="muted">None.</p><?php else: ?><ul class="line-list"><?php foreach ($due as $r): ?>
        <li><span><?= e($r['last_name'] . ', ' . $r['first_name']) ?> · <?= e($r['title']) ?></span><a href="trainings.php?action=record&id=<?= (int) $r['id'] ?>"><?= e(fmt_date($r['date_from'])) ?></a></li><?php endforeach; ?></ul><?php endif; ?></section>
    <section class="panel"><h2>Certificates expiring or expired <span class="count"><?= count($expiring) ?></span></h2>
      <?php if (!$expiring): ?><p class="muted">None.</p><?php else: ?><ul class="line-list"><?php foreach ($expiring as $r): ?>
        <li><span><?= e($r['last_name'] . ', ' . $r['first_name']) ?> · <?= e($r['title']) ?></span>
          <span><?= $r['expiry_date'] < date('Y-m-d') ? ui_chip('expired', 'Expired') : ui_chip('expiring', 'Expires') ?> <?= e(fmt_date($r['expiry_date'])) ?></span></li><?php endforeach; ?></ul><?php endif; ?></section>
    <section class="panel"><h2>Mandatory training not completed <span class="count"><?= count($missing) ?></span></h2>
      <?php if (!$missing): ?><p class="muted">Everyone is up to date.</p><?php else: ?><ul class="line-list"><?php foreach ($missing as $r): ?>
        <li><span><?= e($r['last_name'] . ', ' . $r['first_name']) ?> · <?= e($r['title']) ?></span>
          <a href="trainings.php?action=record&employee=<?= (int) $r['employee_id'] ?>&training=<?= (int) $r['training_id'] ?>">Schedule</a></li><?php endforeach; ?></ul><?php endif; ?></section>
  </div>

<?php else:
    $status = (string) ($_GET['status'] ?? '');
    $q = trim((string) ($_GET['q'] ?? ''));
    $where = [company_filter('t.company_id')];
    $types = ''; $params = [];
    if (isset(TRAINING_STATUSES[$status])) { $where[] = 'et.status = ?'; $types .= 's'; $params[] = $status; }
    if ($q !== '') { $where[] = "(CONCAT(e.first_name, ' ', e.last_name) LIKE ? OR t.title LIKE ?)"; $like = '%' . $q . '%'; $types .= 'ss'; array_push($params, $like, $like); }
    $stmt = $db->prepare('SELECT et.*, t.title, t.is_mandatory, e.first_name, e.last_name, e.employee_no FROM employee_trainings et
                          JOIN trainings t ON t.id = et.training_id JOIN employees e ON e.id = et.employee_id
                          WHERE ' . implode(' AND ', $where) . ' ORDER BY COALESCE(et.date_from, et.created_at) DESC LIMIT 200');
    if ($types) $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close(); ?>
  <section class="panel">
    <form class="filters" method="get" action="trainings.php" role="search">
      <input class="input" name="q" value="<?= e($q) ?>" placeholder="Employee or training" aria-label="Search">
      <select class="input" name="status" aria-label="Status" onchange="this.form.submit()"><?= ui_options(TRAINING_STATUSES, $status, 'All statuses') ?></select>
      <button class="btn btn--ghost btn--sm" type="submit">Search</button></form>
    <?php if (!$rows): ?><p class="empty">No training records yet.</p><?php else: ?>
    <div class="table-wrap"><table class="data"><thead><tr><th scope="col">Employee</th><th scope="col">Training</th><th scope="col" class="col-opt">Dates</th><th scope="col" class="col-opt">Hours</th><th scope="col">Status</th><th scope="col">Certificate</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead>
      <tbody><?php foreach ($rows as $r): ?><tr>
        <td><?= e($r['last_name'] . ', ' . $r['first_name']) ?><span class="emp-no"><?= e($r['employee_no']) ?></span></td>
        <td><?= e($r['title']) ?></td>
        <td class="col-opt"><?= e(fmt_date($r['date_from'])) ?><?= $r['date_to'] && $r['date_to'] !== $r['date_from'] ? ' – ' . e(fmt_date($r['date_to'])) : '' ?></td>
        <td class="col-opt"><?= $r['duration_hours'] !== null ? e(rtrim(rtrim($r['duration_hours'], '0'), '.')) : '—' ?></td>
        <td><?= ui_chip($r['status'], TRAINING_STATUSES[$r['status']]) ?></td>
        <td><?php if ($r['certificate_document_id']): ?><a href="private_file.php?doc=<?= (int) $r['certificate_document_id'] ?>" target="_blank" rel="noopener">View</a><?php endif; ?>
          <?php if ($r['expiry_date']): ?><span class="emp-no"><?= $r['expiry_date'] < date('Y-m-d') ? 'Expired ' : 'Until ' ?><?= e(fmt_date($r['expiry_date'])) ?></span><?php elseif (!$r['certificate_document_id']): ?><span class="muted">—</span><?php endif; ?></td>
        <td class="actions"><a class="btn btn--ghost btn--sm" href="trainings.php?action=record&id=<?= (int) $r['id'] ?>">Edit</a>
          <?= ui_post_button('trainings.php', ['op' => 'delete_record', 'id' => $r['id']], 'Delete', 'btn btn--danger-ghost btn--sm', 'Delete this training record?') ?></td>
      </tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
  </section>
<?php endif; ?>
<?php layout_end(['assets/employees.js']);
