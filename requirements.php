<?php
/**
 * requirements.php — 201-file requirements (tables requirements, employee_requirements from your schema).
 *   (no params)      employees with their completion · ?tab=list  the requirement list (name, category, expiry / validity)
 *   ?employee=ID     the employee's checklist: status, submitted date, expiry, remarks, scanned copy
 *   ?mine=1          the signed-in employee's own checklist (read only)
 *   ?file=ID         a scanned copy (same access as the checklist)
 * Who: documents.manage (HR) updates · employees.view reads · the employee reads their own.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/report_lib.php';

$user = require_login();
ensure_permissions();
$uid = (int) $user['id'];
$manage = user_can('documents.manage');
$view = $manage || user_can('employees.view');
rp_schema();
foreach (allowed_company_ids() as $cid) req_seed($cid);
const REQ_STATES = ['expiring' => ['Expiring', 'consent'], 'pending' => ['Missing', 'consent'], 'submitted' => ['Submitted', 'processing'], 'for_verification' => ['For verification', 'processing'],
                    'verified' => ['Verified', 'enrolled'], 'rejected' => ['Rejected', 'deleted'], 'expired' => ['Expired', 'deleted']];
const REQ_DOC_CATEGORY = '201 requirements';

// ------------------------------------------------------------------ scanned copy
if ($fid = get_id('file')) {
    $d = db_row('SELECT d.*, e.company_id FROM employee_documents d JOIN employees e ON e.id = d.employee_id WHERE d.id = ? AND d.deleted_at IS NULL', [$fid]);
    $ok = $d && ((int) $d['employee_id'] === my_employee_id() || ($view && in_array((int) $d['company_id'], allowed_company_ids(), true)))
          && db_value('SELECT 1 FROM employee_requirements WHERE document_id = ?', [$fid]);
    if (!$ok) { not_found('file'); }
    audit((int) $d['company_id'], $uid, 'employee_documents', $fid, 'requirement_file_viewed', []);
    hrx_send_file($d['file_path'], preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $d['title']) . '.' . pathinfo($d['file_path'], PATHINFO_EXTENSION));
}

// ------------------------------------------------------------------ POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect('requirements.php'); }
    if (!$manage) require_permission('documents.manage');
    $op = (string) ($_POST['op'] ?? '');
    if ($op === 'master_save') {
        $id = post_id('id');
        $name = post_str('name', 150); $catg = post_str('category', 60) ?: 'General';
        $exp = isset($_POST['has_expiry']) ? 1 : 0; $months = $exp ? max(1, min(120, (int) ($_POST['validity_months'] ?? 12))) : null;
        $required = isset($_POST['is_required']) ? 1 : 0;
        $cid = $id ? (int) db_value('SELECT company_id FROM requirements WHERE id = ? AND ' . company_filter('company_id'), [$id]) : (int) (allowed_company_ids()[0] ?? 0);
        if ($name === '' || !$cid) { flash('bad', 'Enter the requirement name.'); redirect('requirements.php?tab=list'); }
        if ($id) db_exec('UPDATE requirements SET name = ?, category = ?, has_expiry = ?, validity_months = ?, is_required = ? WHERE id = ?', [$name, $catg, $exp, $months, $required, $id]);
        else { db_exec('INSERT INTO requirements (company_id, name, category, has_expiry, validity_months, is_required) VALUES (?, ?, ?, ?, ?, ?)', [$cid, $name, $catg, $exp, $months, $required]); $id = (int) db()->insert_id; }
        // Requirement matrix: positions this requirement applies to (none = every employee). Only positions of the same company.
        $posIds = array_map('intval', (array) ($_POST['positions'] ?? []));
        $valid = $posIds ? array_map('intval', array_column(db_rows('SELECT id FROM positions WHERE company_id = ? AND id IN (' . db_in(count($posIds)) . ')', array_merge([$cid], $posIds)), 'id')) : [];
        db_exec('DELETE FROM requirement_positions WHERE requirement_id = ?', [$id]);
        foreach ($valid as $pid) db_exec('INSERT INTO requirement_positions (requirement_id, position_id) VALUES (?, ?)', [$id, $pid]);
        audit($cid, $uid, 'requirements', $id, 'saved', ['name' => $name]);
        flash('ok', "Requirement \"$name\" saved.");
        redirect('requirements.php?tab=list');
    }
    if ($op === 'master_delete') {
        $id = post_id('id') ?? 0;
        $row = db_row('SELECT * FROM requirements WHERE id = ? AND ' . company_filter('company_id'), [$id]);
        if ($row && !db_value('SELECT 1 FROM employee_requirements WHERE requirement_id = ?', [$id])) {
            db_exec('DELETE FROM requirements WHERE id = ?', [$id]);
            audit((int) $row['company_id'], $uid, 'requirements', $id, 'deleted', ['name' => $row['name']]);
            flash('ok', 'Requirement removed.');
        } else flash('bad', 'This requirement is already used in employee checklists and cannot be removed.');
        redirect('requirements.php?tab=list');
    }
    if ($op === 'item_save') {
        $eid = post_id('employee_id') ?? 0;
        $emp = hrx_employee($eid);
        $rq = $emp ? db_row('SELECT * FROM requirements WHERE id = ? AND company_id = ?', [post_id('requirement_id') ?? 0, (int) $emp['company_id']]) : null;
        if (!$emp || !$rq) { flash('bad', 'Not found.'); redirect('requirements.php'); }
        $status = (string) ($_POST['status'] ?? '');
        if (!isset(REQ_STATES[$status]) || $status === 'expired') { flash('bad', 'Choose a status.'); redirect('requirements.php?employee=' . $eid); }
        $sub = valid_date($_POST['submitted_date'] ?? '') ?? ($status === 'pending' ? null : date('Y-m-d'));
        $exp = valid_date($_POST['expiry_date'] ?? '');
        if (!$exp && (int) $rq['has_expiry'] && $sub && $rq['validity_months']) $exp = date('Y-m-d', strtotime($sub . ' +' . (int) $rq['validity_months'] . ' months'));
        $remarks = trim(limit_text((string) ($_POST['remarks'] ?? ''), 500)) ?: null;
        $moved = [];
        $docId = null;
        try {
            $files = hrx_save_files('scan', 'requirements/' . $eid, $moved, 1);
            if ($files) {
                [$rel, $orig, $mime, $size] = $files[0];
                $catId = (int) db_value('SELECT id FROM document_categories WHERE name = ?', [REQ_DOC_CATEGORY]);
                if (!$catId) { db_exec("INSERT INTO document_categories (name, access_level) VALUES (?, 'restricted')", [REQ_DOC_CATEGORY]); $catId = (int) db()->insert_id; }
                db_exec("INSERT INTO employee_documents (company_id, employee_id, category_id, title, file_path, mime_type, file_size, status, expiry_date, uploaded_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                        [(int) $emp['company_id'], $eid, $catId, $rq['name'], $rel, $mime, $size, $status === 'verified' ? 'verified' : 'for_verification', $exp, $uid]);
                $docId = (int) db()->insert_id;
            }
        } catch (InvalidArgumentException $ex) {
            foreach ($moved as $m) @unlink($m);
            flash('bad', $ex->getMessage()); redirect('requirements.php?employee=' . $eid);
        }
        $cur = db_row('SELECT * FROM employee_requirements WHERE employee_id = ? AND requirement_id = ? ORDER BY id DESC LIMIT 1', [$eid, (int) $rq['id']]);
        if ($cur) {
            db_exec('UPDATE employee_requirements SET status = ?, submitted_date = ?, expiry_date = ?, remarks = ?, document_id = COALESCE(?, document_id), verified_by = IF(? = \'verified\', ?, verified_by) WHERE id = ?',
                    [$status, $sub, $exp, $remarks, $docId, $status, $uid, (int) $cur['id']]);
        } else {
            db_exec('INSERT INTO employee_requirements (company_id, employee_id, requirement_id, is_required, document_id, submitted_date, expiry_date, status, verified_by, remarks) VALUES (?, ?, ?, 1, ?, ?, ?, ?, ?, ?)',
                    [(int) $emp['company_id'], $eid, (int) $rq['id'], $docId, $sub, $exp, $status, $status === 'verified' ? $uid : null, $remarks]);
        }
        audit((int) $emp['company_id'], $uid, 'employee_requirements', (int) $rq['id'], 'status', ['employee_id' => $eid, 'requirement' => $rq['name'], 'status' => $status, 'file' => (bool) $docId]);
        flash('ok', $rq['name'] . ': ' . REQ_STATES[$status][0] . '.');
        redirect('requirements.php?employee=' . $eid . '#rq' . (int) $rq['id']);
    }
    redirect('requirements.php');
}

// ------------------------------------------------------------------ checklist (one employee / mine)
$mine = !empty($_GET['mine']);
$eid = $mine ? my_employee_id() : (int) ($_GET['employee'] ?? 0);
if ($eid) {
    if (!$mine && !$view) require_permission('employees.view');
    $emp = hrx_employee($eid);
    if (!$emp) { flash('bad', $mine ? 'Your account is not linked to an employee record.' : 'Employee not found.'); redirect($mine ? home_page() : 'requirements.php'); }
    $edit = $manage && !$mine && $eid !== my_employee_id();
    $master = req_master_for($emp);
    $st = req_status_map([$eid])[$eid] ?? [];
    $requiredList = array_filter($master, fn ($m) => (int) $m['is_required']);
    $done = count(array_filter($requiredList, fn ($m) => in_array($st[(int) $m['id']]['status'] ?? '', ['verified', 'expiring'], true)));
    $pct = $requiredList ? (int) round($done / count($requiredList) * 100) : 100;
    layout_start($mine ? 'My 201 requirements' : '201 requirements · ' . $emp['first_name'] . ' ' . $emp['last_name'], $mine ? 'my_requirements' : 'requirements');
    ?>
    <section class="page-head"><div>
      <?php if (!$mine): ?><p class="crumbs"><a href="requirements.php">201 requirements</a> / <?= e($emp['last_name'] . ', ' . $emp['first_name']) ?></p><?php endif; ?>
      <h1><?= $mine ? 'My 201 requirements' : e($emp['first_name'] . ' ' . $emp['last_name']) ?></h1>
      <p class="muted"><?= e($emp['employee_no']) ?> · <?= $done ?> of <?= count($requiredList) ?> required item(s) verified · requirements for <?= e($emp['position'] ?? 'all positions') ?></p></div></section>
    <div class="late-meter"><div class="late-meter__head"><span>Completion</span><strong><?= $pct ?>%</strong></div><div class="late-meter__bar"><span style="width: <?= $pct ?>%"></span></div></div>
    <section class="panel mt-5"><div class="table-wrap"><table class="data rq-table">
      <thead><tr><th scope="col">Requirement</th><th scope="col">Status</th><th scope="col">Submitted</th><th scope="col">Expires</th><th scope="col">Copy</th><?php if ($edit): ?><th scope="col">Update</th><?php else: ?><th scope="col">Remarks</th><?php endif; ?></tr></thead>
      <tbody><?php foreach ($master as $m): $r = $st[(int) $m['id']] ?? null; $s = $r['status'] ?? 'pending'; ?>
        <tr id="rq<?= (int) $m['id'] ?>"><td><span class="emp-name"><?= e($m['name']) ?></span><span class="emp-no"><?= (int) $m['is_required'] ? 'Required' : 'Optional' ?> · <?= e($m['category']) ?><?= (int) $m['has_expiry'] ? ' · valid ' . (int) $m['validity_months'] . ' month(s)' : '' ?></span></td>
          <td><span class="chip chip--<?= REQ_STATES[$s][1] ?>"><?= e(REQ_STATES[$s][0]) ?></span></td>
          <td><?= $r && $r['submitted_date'] ? e(fmt_date($r['submitted_date'])) : '—' ?></td>
          <td class="<?= $r && $r['expiry_date'] && $r['expiry_date'] < date('Y-m-d') ? 'neg' : '' ?>"><?= $r && $r['expiry_date'] ? e(fmt_date($r['expiry_date'])) : '—' ?></td>
          <td><?= $r && $r['document_id'] ? '<a href="requirements.php?file=' . (int) $r['document_id'] . '" target="_blank" rel="noopener">View</a>' : '—' ?></td>
          <?php if ($edit): ?><td><details class="jd-archive"><summary>Update</summary>
            <form method="post" action="requirements.php" enctype="multipart/form-data" class="rq-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="item_save">
              <input type="hidden" name="employee_id" value="<?= $eid ?>"><input type="hidden" name="requirement_id" value="<?= (int) $m['id'] ?>">
              <select class="input" name="status" aria-label="Status"><?= ui_options(array_map(fn ($x) => $x[0], array_diff_key(REQ_STATES, ['expired' => 1, 'expiring' => 1])), $s === 'expired' ? 'pending' : ($s === 'expiring' ? 'verified' : $s)) ?></select>
              <input class="input" type="date" name="submitted_date" aria-label="Submitted" value="<?= e((string) ($r['submitted_date'] ?? '')) ?>">
              <?php if ((int) $m['has_expiry']): ?><input class="input" type="date" name="expiry_date" aria-label="Expires" value="<?= e((string) ($r['expiry_date'] ?? '')) ?>" title="Blank: computed from the validity"><?php endif; ?>
              <input class="input" name="remarks" maxlength="500" placeholder="Remarks" aria-label="Remarks" value="<?= e((string) ($r['remarks'] ?? '')) ?>">
              <input class="input" type="file" name="scan[]" accept="application/pdf,image/jpeg,image/png" aria-label="Scanned copy">
              <button class="btn btn--primary btn--sm" type="submit">Save</button></form></details></td>
          <?php else: ?><td class="small"><?= e((string) ($r['remarks'] ?? '')) ?></td><?php endif; ?></tr>
      <?php endforeach; ?></tbody></table></div></section>
    <?php
    layout_end();
    exit;
}
if (!$view) require_permission('employees.view');

// ------------------------------------------------------------------ requirement list
if (($_GET['tab'] ?? '') === 'list') {
    $rows = db_rows("SELECT r.*, (SELECT COUNT(*) FROM employee_requirements er WHERE er.requirement_id = r.id) used,
                            (SELECT GROUP_CONCAT(p.title ORDER BY p.title SEPARATOR ', ') FROM requirement_positions x JOIN positions p ON p.id = x.position_id WHERE x.requirement_id = r.id) AS for_positions
                     FROM requirements r WHERE " . company_filter('r.company_id') . ' ORDER BY r.is_required DESC, r.category, r.name');
    $positions = [];
    foreach (db_rows('SELECT id, title FROM positions WHERE ' . company_filter('company_id') . ' AND is_active = 1 ORDER BY title') as $pp) $positions[(int) $pp['id']] = $pp['title'];
    $edit = ($id = get_id('edit')) ? db_row('SELECT * FROM requirements WHERE id = ? AND ' . company_filter('company_id'), [$id]) : null;
    $v = $edit ?? ['name' => '', 'category' => '', 'has_expiry' => 0, 'validity_months' => 12, 'is_required' => 1];
    $selPos = $edit ? array_map('intval', array_column(db_rows('SELECT position_id FROM requirement_positions WHERE requirement_id = ?', [(int) $edit['id']]), 'position_id')) : [];
    layout_start('201 requirement list', 'requirements');
    ?>
    <section class="page-head"><div><p class="crumbs"><a href="requirements.php">201 requirements</a> / Requirement list</p><h1>Requirement list</h1>
      <p class="muted">Every active employee must complete these. Requirements with a validity expire and must be renewed.</p></div></section>
    <div class="grid gap-5 xl:grid-cols-5">
      <section class="panel xl:col-span-3"><div class="table-wrap"><table class="data"><thead><tr><th scope="col">Requirement</th><th scope="col">Category</th><th scope="col">Required</th><th scope="col">Applies to</th><th scope="col">Validity</th><th scope="col" class="num">In checklists</th><?php if ($manage): ?><th scope="col"><span class="visually-hidden">Actions</span></th><?php endif; ?></tr></thead><tbody>
        <?php foreach ($rows as $r): ?><tr><td class="emp-name"><?= e($r['name']) ?></td><td><?= e($r['category']) ?></td><td><?= (int) $r['is_required'] ? 'Required' : 'Optional' ?></td><td class="small"><?= e($r['for_positions'] ?: 'All positions') ?></td><td><?= (int) $r['has_expiry'] ? (int) $r['validity_months'] . ' month(s)' : 'No expiry' ?></td><td class="num"><?= (int) $r['used'] ?></td>
          <?php if ($manage): ?><td class="actions"><a class="btn btn--ghost btn--sm" href="requirements.php?tab=list&amp;edit=<?= (int) $r['id'] ?>">Edit</a><?php if (!(int) $r['used']): ?><?= ui_post_button('requirements.php', ['op' => 'master_delete', 'id' => (int) $r['id']], 'Delete', 'btn btn--ghost btn--sm', 'Remove this requirement?') ?><?php endif; ?></td><?php endif; ?></tr><?php endforeach; ?>
      </tbody></table></div></section>
      <?php if ($manage): ?>
      <form method="post" action="requirements.php" class="emp-form panel xl:col-span-2"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="master_save"><?php if ($edit): ?><input type="hidden" name="id" value="<?= (int) $edit['id'] ?>"><?php endif; ?>
        <h2><?= $edit ? 'Edit requirement' : 'Add a requirement' ?></h2>
        <label class="field"><span class="field__label">Name</span><input class="input" name="name" maxlength="150" required value="<?= e((string) $v['name']) ?>" placeholder="e.g. Food handler's certificate"></label>
        <label class="field"><span class="field__label">Category</span><input class="input" name="category" maxlength="60" value="<?= e((string) $v['category']) ?>" placeholder="Clearances, Government, Medical…"></label>
        <label class="check"><input type="checkbox" name="is_required" value="1"<?= (int) $v['is_required'] ? ' checked' : '' ?>> Required (unticked = optional)</label>
        <fieldset class="field"><legend class="field__label">Applies to positions <span class="muted">(none ticked = all employees)</span></legend>
          <div class="checks-row rq-positions"><?php foreach ($positions as $pid => $pt): ?><label class="check"><input type="checkbox" name="positions[]" value="<?= $pid ?>"<?= in_array($pid, $selPos, true) ? ' checked' : '' ?>> <?= e($pt) ?></label><?php endforeach; ?></div></fieldset>
        <label class="check"><input type="checkbox" name="has_expiry" value="1"<?= (int) $v['has_expiry'] ? ' checked' : '' ?>> Expires</label>
        <label class="field"><span class="field__label">Valid for (months)</span><input class="input" type="number" min="1" max="120" name="validity_months" value="<?= (int) ($v['validity_months'] ?? 12) ?>"></label>
        <div class="form-actions"><?php if ($edit): ?><a class="btn btn--ghost" href="requirements.php?tab=list">Cancel</a><?php endif; ?><button class="btn btn--primary" type="submit">Save</button></div></form>
      <?php endif; ?>
    </div>
    <?php
    layout_end();
    exit;
}

// ------------------------------------------------------------------ employees and completion
$data = rpt_cp_reqs(['dept' => get_id('dept'), 'etype' => '']);
$sum = ['complete' => 0, 'incomplete' => 0, 'expiring' => 0, 'expired' => 0];
foreach ($data['rows'] as $r) { if ($r['missing']) $sum['incomplete']++; else $sum['complete']++; if ($r['expiring']) $sum['expiring']++; if (str_contains((string) $r['list']['text'], '(expired)')) $sum['expired']++; }
layout_start('201 requirements', 'requirements');
?>
<section class="page-head"><div><h1>201 requirements</h1><p class="muted">Completion of each employee's 201-file requirements. Open an employee to update the checklist.</p></div>
  <div class="page-actions"><a class="btn btn--ghost" href="requirements.php?tab=list">Requirement list</a><a class="btn btn--ghost" href="hr_reports.php?r=cp_reqs" data-no-icon><?= icon('bar-chart') ?>Report</a></div></section>
<div class="kpis kpis--cards"><div class="kpi kpi--ok"><span class="kpi__label">Complete</span><span class="kpi__value"><?= $sum['complete'] ?></span></div>
  <div class="kpi kpi--warn"><span class="kpi__label">Incomplete</span><span class="kpi__value"><?= $sum['incomplete'] ?></span></div>
  <div class="kpi kpi--info"><span class="kpi__label">With expiring items</span><span class="kpi__value"><?= $sum['expiring'] ?></span></div>
  <div class="kpi kpi--bad"><span class="kpi__label">With expired items</span><span class="kpi__value"><?= $sum['expired'] ?></span></div></div>
<section class="panel"><?php if (!$data['rows']): ?><p class="empty">No active employees.</p><?php else: ?>
  <div class="table-wrap"><table class="data" data-datatable data-page-length="50" data-order='[[7,"asc"]]'>
    <thead><tr><th scope="col">Employee ID</th><th scope="col">Employee</th><th scope="col">Department</th><th scope="col" class="num">Required</th><th scope="col" class="num">Verified</th><th scope="col" class="num">Waiting</th><th scope="col" class="num">Missing</th><th scope="col" class="num">Complete</th><th scope="col"><span class="visually-hidden">Open</span></th></tr></thead>
    <tbody><?php foreach ($data['rows'] as $r): ?><tr><td><?= e($r['no']) ?></td><td class="emp-name"><?= e($r['name']['text']) ?></td><td><?= e($r['dept']) ?></td>
      <td class="num"><?= (int) $r['required'] ?></td><td class="num"><?= (int) $r['verified'] ?></td><td class="num"><?= (int) $r['submitted'] ?></td><td class="num<?= $r['missing'] ? ' neg' : '' ?>"><?= (int) $r['missing'] ?></td>
      <td class="num" data-order="<?= (int) $r['pct'] ?>"><strong><?= (int) $r['pct'] ?>%</strong></td><td class="actions"><a class="btn btn--ghost btn--sm" href="<?= e($r['list']['href']) ?>">Checklist</a></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
</section>
<?php layout_end();
