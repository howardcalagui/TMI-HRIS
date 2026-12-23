<?php
/**
 * property.php — Company property / employee accountability (company_assets, asset_assignments).
 *   (no params)        items currently issued: Item · Serial number · Date issued · Condition · Employee · Custodian
 *   ?tab=inventory     all company property (laptop, phone, uniform, keys, tools, equipment, ID, other) — add / edit
 *   ?tab=history       returned items: Return date · Condition upon return · Received by
 *   ?issue=ASSET_ID    issue an item to an employee · ?return=ASSIGNMENT_ID  receive it back
 *   ?employee=ID       one employee's accountabilities (for clearance)
 *   ?mine=1            the signed-in employee's accountabilities, with acknowledgment of receipt
 * Who: assets.manage (HR / admin). The custodian is the department responsible for the item (e.g. IT for laptops).
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/hrx_lib.php';

$user = require_login();
ensure_permissions();
hrx_schema();
$uid = (int) $user['id'];
$manage = user_can('assets.manage');

function ast_find(int $id): ?array
{
    return db_row('SELECT a.*, ou.name AS custodian, (SELECT x.id FROM asset_assignments x WHERE x.asset_id = a.id AND x.return_date IS NULL LIMIT 1) AS open_assignment
                   FROM company_assets a LEFT JOIN org_units ou ON ou.id = a.custodian_department_id WHERE a.id = ? AND ' . company_filter('a.company_id'), [$id]);
}

function asg_find(int $id): ?array
{
    return db_row('SELECT x.*, a.name, a.asset_type, a.serial_number, a.asset_tag, a.company_id, e.first_name, e.last_name, e.employee_no
                   FROM asset_assignments x JOIN company_assets a ON a.id = x.asset_id JOIN employees e ON e.id = x.employee_id WHERE x.id = ? AND ' . company_filter('a.company_id'), [$id]);
}

function ast_rows(string $where, array $p = []): array
{
    return db_rows("SELECT x.*, a.name, a.asset_type, a.serial_number, a.asset_tag, ou.name AS custodian, e.first_name, e.last_name, e.employee_no, ui.name AS issued_by_name, ur.name AS received_by_name
                    FROM asset_assignments x JOIN company_assets a ON a.id = x.asset_id JOIN employees e ON e.id = x.employee_id
                    LEFT JOIN org_units ou ON ou.id = a.custodian_department_id LEFT JOIN users ui ON ui.id = x.issued_by LEFT JOIN users ur ON ur.id = x.received_by
                    WHERE " . company_filter('a.company_id') . " AND $where ORDER BY x.date_issued DESC, x.id DESC", $p);
}

/** Table of accountabilities. */
function ast_table(array $rows, bool $withEmployee, bool $returned, bool $manage): void
{
    if (!$rows) { echo '<p class="empty">' . ($returned ? 'No returned items.' : 'No items issued.') . '</p>'; return; }
    ?>
    <div class="table-wrap"><table class="data" data-datatable data-order='[]'>
      <thead><tr><th scope="col">Item</th><th scope="col">Serial number</th><?php if ($withEmployee): ?><th scope="col">Employee</th><?php endif; ?><th scope="col">Date issued</th><th scope="col">Condition</th><th scope="col">Custodian</th>
        <?php if ($returned): ?><th scope="col">Return date</th><th scope="col">Condition upon return</th><?php else: ?><th scope="col">Received by employee</th><?php endif; ?><?php if ($manage && !$returned): ?><th scope="col" class="no-sort"><span class="visually-hidden">Actions</span></th><?php endif; ?></tr></thead>
      <tbody><?php foreach ($rows as $r): ?>
        <tr><td><span class="emp-name"><?= e($r['name']) ?></span><span class="emp-no"><?= e(ASSET_TYPES[$r['asset_type']] ?? $r['asset_type']) ?><?= $r['asset_tag'] ? ' · ' . e($r['asset_tag']) : '' ?></span></td>
          <td class="mono"><?= e($r['serial_number'] ?: '—') ?></td>
          <?php if ($withEmployee): ?><td><a href="property.php?employee=<?= (int) $r['employee_id'] ?>"><?= e($r['last_name'] . ', ' . $r['first_name']) ?></a><span class="emp-no"><?= e($r['employee_no']) ?></span></td><?php endif; ?>
          <td data-order="<?= e($r['date_issued']) ?>"><?= e(fmt_date($r['date_issued'])) ?><span class="emp-no"><?= e((string) $r['issued_by_name']) ?></span></td>
          <td><?= e(ASSET_CONDITIONS[$r['condition_issued']] ?? (string) $r['condition_issued']) ?></td><td><?= e($r['custodian'] ?? '—') ?></td>
          <?php if ($returned): ?><td data-order="<?= e((string) $r['return_date']) ?>"><?= e(fmt_date($r['return_date'])) ?><span class="emp-no"><?= e((string) $r['received_by_name']) ?></span></td>
            <td class="<?= in_array($r['condition_returned'], ['damaged', 'lost'], true) ? 'neg' : '' ?>"><?= e(ASSET_CONDITIONS[$r['condition_returned']] ?? (string) $r['condition_returned']) ?></td>
          <?php else: ?><td><?= $r['acknowledged_at'] ? '<span class="chip chip--enrolled chip--xs">' . e(fmt_date($r['acknowledged_at'])) . '</span>' : '<span class="chip chip--consent chip--xs">Not yet</span>' ?></td><?php endif; ?>
          <?php if ($manage && !$returned): ?><td class="actions"><a class="btn btn--ghost btn--sm" href="property.php?return=<?= (int) $r['id'] ?>">Receive back</a></td><?php endif; ?></tr>
      <?php endforeach; ?></tbody></table></div>
    <?php
}

// ------------------------------------------------------------------ POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect('property.php'); }
    $op = (string) ($_POST['op'] ?? '');
    if ($op === 'ack') {
        $x = asg_find(post_id('id') ?? 0);
        if ($x && (int) $x['employee_id'] === my_employee_id() && !$x['acknowledged_at'] && !$x['return_date']) {
            db_exec('UPDATE asset_assignments SET acknowledged_at = NOW() WHERE id = ?', [(int) $x['id']]);
            audit((int) $x['company_id'], $uid, 'asset_assignments', (int) $x['id'], 'acknowledged', []);
            flash('ok', 'Receipt of ' . $x['name'] . ' acknowledged.');
        }
        redirect('property.php?mine=1');
    }
    if (!$manage) require_permission('assets.manage');
    if ($op === 'asset_save') {
        $id = post_id('id');
        $row = $id ? ast_find($id) : null;
        if ($id && !$row) { flash('bad', 'Item not found.'); redirect('property.php?tab=inventory'); }
        $f = ['type' => (string) ($_POST['asset_type'] ?? ''), 'name' => post_str('name', 200), 'serial' => post_str('serial_number', 100), 'tag' => post_str('asset_tag', 50),
              'cust' => post_id('custodian_department_id'), 'cond' => (string) ($_POST['condition_now'] ?? 'good'), 'remarks' => trim(limit_text((string) ($_POST['remarks'] ?? ''), 1000))];
        [$cost, $ce] = hrx_money($_POST['cost'] ?? '');
        $cid = $row ? (int) $row['company_id'] : (int) (allowed_company_ids()[0] ?? 0);
        if (!isset(ASSET_TYPES[$f['type']]) || $f['name'] === '' || $ce || !isset(ASSET_CONDITIONS[$f['cond']])) { flash('bad', 'Enter the item, its type and condition (and a valid cost).'); redirect('property.php?tab=inventory' . ($id ? '&edit=' . $id : '')); }
        if ($f['cust'] && !db_value('SELECT 1 FROM org_units WHERE id = ? AND company_id = ?', [$f['cust'], $cid])) $f['cust'] = null;
        if ($f['serial'] !== '' && db_value('SELECT 1 FROM company_assets WHERE company_id = ? AND serial_number = ? AND id <> ?', [$cid, $f['serial'], $id ?? 0])) { flash('bad', 'Another item already has serial number ' . $f['serial'] . '.'); redirect('property.php?tab=inventory' . ($id ? '&edit=' . $id : '')); }
        $vals = [$f['type'], $f['name'], $f['serial'] ?: null, $f['tag'] ?: null, $f['cust'], $f['cond'], $cost, $f['remarks'] ?: null];
        if ($row) db_exec('UPDATE company_assets SET asset_type = ?, name = ?, serial_number = ?, asset_tag = ?, custodian_department_id = ?, condition_now = ?, cost = ?, remarks = ? WHERE id = ?', array_merge($vals, [$id]));
        else { db_exec('INSERT INTO company_assets (asset_type, name, serial_number, asset_tag, custodian_department_id, condition_now, cost, remarks, company_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', array_merge($vals, [$cid])); $id = (int) db()->insert_id; }
        audit($cid, $uid, 'company_assets', $id, $row ? 'updated' : 'created', ['name' => $f['name'], 'serial' => $f['serial']]);
        flash('ok', $f['name'] . ' saved.');
        redirect('property.php?tab=inventory');
    }
    if ($op === 'issue') {
        $a = ast_find(post_id('asset_id') ?? 0);
        $emp = post_id('employee_id') ? hrx_employee(post_id('employee_id')) : null;
        $date = valid_date($_POST['date_issued'] ?? '');
        $cond = (string) ($_POST['condition_issued'] ?? '');
        if (!$a || !(int) $a['is_active']) { flash('bad', 'Item not found.'); redirect('property.php?tab=inventory'); }
        if ($a['open_assignment']) { flash('bad', $a['name'] . ' is already issued. Receive it back first.'); redirect('property.php?tab=inventory'); }
        if (!$emp || (int) $emp['company_id'] !== (int) $a['company_id'] || !$date || !isset(ASSET_CONDITIONS[$cond]) || in_array($cond, ['lost'], true)) { flash('bad', 'Choose the employee, the date and the condition.'); redirect('property.php?issue=' . (int) $a['id']); }
        db_exec('INSERT INTO asset_assignments (asset_id, employee_id, date_issued, condition_issued, issued_by, remarks) VALUES (?, ?, ?, ?, ?, ?)',
                [(int) $a['id'], (int) $emp['id'], $date, $cond, $uid, trim(limit_text((string) ($_POST['remarks'] ?? ''), 500)) ?: null]);
        $xid = (int) db()->insert_id;
        audit((int) $a['company_id'], $uid, 'asset_assignments', $xid, 'issued', ['asset' => $a['name'], 'employee_id' => (int) $emp['id']]);
        if ($u = user_of_employee((int) $emp['id'])) notify_user($u, (int) $a['company_id'], 'property', 'Company property issued to you: ' . $a['name'], 'Please confirm that you received it.', 'property.php?mine=1', 'ast_issue:' . $xid);
        flash('ok', $a['name'] . ' issued to ' . $emp['first_name'] . ' ' . $emp['last_name'] . '.');
        redirect('property.php');
    }
    if ($op === 'return') {
        $x = asg_find(post_id('id') ?? 0);
        $date = valid_date($_POST['return_date'] ?? '');
        $cond = (string) ($_POST['condition_returned'] ?? '');
        if (!$x || $x['return_date']) { flash('bad', 'This item is not out.'); redirect('property.php'); }
        if (!$date || $date < $x['date_issued'] || !isset(ASSET_CONDITIONS[$cond])) { flash('bad', 'Enter the return date (not before the issue date) and the condition upon return.'); redirect('property.php?return=' . (int) $x['id']); }
        db_exec('UPDATE asset_assignments SET return_date = ?, condition_returned = ?, received_by = ?, remarks = CONCAT_WS(\'\n\', remarks, ?) WHERE id = ?',
                [$date, $cond, $uid, trim(limit_text((string) ($_POST['remarks'] ?? ''), 500)) ?: null, (int) $x['id']]);
        db_exec('UPDATE company_assets SET condition_now = ?, is_active = IF(? = \'lost\', 0, is_active) WHERE id = ?', [$cond, $cond, (int) $x['asset_id']]);
        audit((int) $x['company_id'], $uid, 'asset_assignments', (int) $x['id'], 'returned', ['condition' => $cond]);
        flash('ok', $x['name'] . ' received back' . (in_array($cond, ['damaged', 'lost'], true) ? ' as ' . strtolower(ASSET_CONDITIONS[$cond]) . '. Settle the accountability with the employee if needed.' : '.'));
        redirect('property.php?tab=history');
    }
    redirect('property.php');
}

// ------------------------------------------------------------------ my accountabilities
if (!empty($_GET['mine'])) {
    $me = my_employee_id();
    $open = $me ? ast_rows('x.employee_id = ? AND x.return_date IS NULL', [$me]) : [];
    $done = $me ? ast_rows('x.employee_id = ? AND x.return_date IS NOT NULL', [$me]) : [];
    layout_start('My property', 'my_property');
    ?>
    <section class="page-head"><div><h1>My company property</h1><p class="muted">Items issued to you. You are accountable for them until they are returned and received by HR.</p></div></section>
    <section class="panel"><h2>Issued to me <span class="count"><?= count($open) ?></span></h2>
      <?php if (!$open): ?><p class="empty">No company property is issued to you.</p><?php else: ?><ul class="ast-mine">
        <?php foreach ($open as $r): ?><li><div><strong><?= e($r['name']) ?></strong><span class="muted small"><?= e(ASSET_TYPES[$r['asset_type']] ?? '') ?><?= $r['serial_number'] ? ' · S/N ' . e($r['serial_number']) : '' ?> · issued <?= e(fmt_date($r['date_issued'])) ?> · <?= e(ASSET_CONDITIONS[$r['condition_issued']] ?? '') ?></span></div>
          <?php if ($r['acknowledged_at']): ?><span class="chip chip--enrolled">Received <?= e(fmt_date($r['acknowledged_at'])) ?></span>
          <?php else: ?><form method="post" action="property.php"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="ack"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
            <button class="btn btn--primary btn--sm" type="submit" data-no-icon><?= icon('check') ?>I received this</button></form><?php endif; ?></li><?php endforeach; ?>
      </ul><?php endif; ?></section>
    <?php if ($done): ?><section class="panel"><h2>Returned</h2><?php ast_table($done, false, true, false); ?></section><?php endif; ?>
    <?php
    layout_end();
    exit;
}
if (!$manage) require_permission('assets.manage');

// ------------------------------------------------------------------ issue / return forms
if ($aid = get_id('issue')) {
    $a = ast_find($aid);
    if (!$a || $a['open_assignment'] || !(int) $a['is_active']) { flash('bad', 'This item cannot be issued now.'); redirect('property.php?tab=inventory'); }
    $emps = array_filter(hrx_employees(), fn ($e) => (int) $e['company_id'] === (int) $a['company_id']);
    layout_start('Issue company property', 'property');
    ?>
    <section class="page-head"><div><p class="crumbs"><a href="property.php?tab=inventory">Company property</a> / Issue</p><h1>Issue <?= e($a['name']) ?></h1>
      <p class="muted"><?= e(ASSET_TYPES[$a['asset_type']] ?? '') ?><?= $a['serial_number'] ? ' · S/N ' . e($a['serial_number']) : '' ?> · custodian <?= e($a['custodian'] ?? '—') ?></p></div></section>
    <form method="post" action="property.php" class="emp-form panel"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="issue"><input type="hidden" name="asset_id" value="<?= (int) $a['id'] ?>">
      <div class="form-grid form-grid--3">
        <label class="field"><span class="field__label">Employee</span><select class="input" name="employee_id" required><?= ui_options(hrx_emp_options($emps), get_id('employee') ?? '', 'Select the employee') ?></select></label>
        <label class="field"><span class="field__label">Date issued</span><input class="input" type="date" name="date_issued" value="<?= date('Y-m-d') ?>" required></label>
        <label class="field"><span class="field__label">Condition</span><select class="input" name="condition_issued"><?= ui_options(array_diff_key(ASSET_CONDITIONS, ['lost' => 1]), $a['condition_now'] === 'lost' ? 'good' : $a['condition_now']) ?></select></label>
      </div>
      <label class="field"><span class="field__label">Remarks</span><input class="input" name="remarks" maxlength="500" placeholder="Accessories included, e.g. charger and bag"></label>
      <div class="form-actions"><a class="btn btn--ghost" href="property.php?tab=inventory">Cancel</a><button class="btn btn--primary" type="submit">Issue</button></div>
    </form>
    <?php
    layout_end();
    exit;
}
if ($xid = get_id('return')) {
    $x = asg_find($xid);
    if (!$x || $x['return_date']) { flash('bad', 'This item is not out.'); redirect('property.php'); }
    layout_start('Receive company property', 'property');
    ?>
    <section class="page-head"><div><p class="crumbs"><a href="property.php">Company property</a> / Receive back</p><h1>Receive <?= e($x['name']) ?></h1>
      <p class="muted">From <?= e($x['first_name'] . ' ' . $x['last_name']) ?> · issued <?= e(fmt_date($x['date_issued'])) ?> in <?= e(strtolower(ASSET_CONDITIONS[$x['condition_issued']] ?? '')) ?> condition<?= $x['serial_number'] ? ' · S/N ' . e($x['serial_number']) : '' ?></p></div></section>
    <form method="post" action="property.php" class="emp-form panel"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="return"><input type="hidden" name="id" value="<?= (int) $x['id'] ?>">
      <div class="form-grid">
        <label class="field"><span class="field__label">Return date</span><input class="input" type="date" name="return_date" min="<?= e($x['date_issued']) ?>" value="<?= date('Y-m-d') ?>" required></label>
        <label class="field"><span class="field__label">Condition upon return</span><select class="input" name="condition_returned"><?= ui_options(ASSET_CONDITIONS, 'good') ?></select><span class="field__hint">"Lost" retires the item from the inventory.</span></label>
      </div>
      <label class="field"><span class="field__label">Remarks</span><input class="input" name="remarks" maxlength="500" placeholder="e.g. screen scratched; charger missing"></label>
      <div class="form-actions"><a class="btn btn--ghost" href="property.php">Cancel</a><button class="btn btn--primary" type="submit">Receive</button></div>
    </form>
    <?php
    layout_end();
    exit;
}

// ------------------------------------------------------------------ one employee (clearance)
if ($eid = get_id('employee')) {
    $emp = hrx_employee($eid);
    if (!$emp) { flash('bad', 'Employee not found.'); redirect('property.php'); }
    $open = ast_rows('x.employee_id = ? AND x.return_date IS NULL', [$eid]);
    $done = ast_rows('x.employee_id = ? AND x.return_date IS NOT NULL', [$eid]);
    layout_start('Accountabilities · ' . $emp['first_name'] . ' ' . $emp['last_name'], 'property');
    ?>
    <section class="page-head"><div><p class="crumbs"><a href="property.php">Company property</a> / <?= e($emp['last_name'] . ', ' . $emp['first_name']) ?></p>
      <h1><?= e($emp['first_name'] . ' ' . $emp['last_name']) ?></h1><p class="muted"><?= e($emp['employee_no']) ?> · <?= count($open) ? count($open) . ' item(s) not yet returned — not cleared' : 'All items returned — cleared for property' ?></p></div>
      <div class="page-actions"><button type="button" class="btn btn--ghost" onclick="window.print()" data-no-icon><?= icon('printer') ?>Print</button></div></section>
    <section class="panel"><h2>Not yet returned <span class="count"><?= count($open) ?></span></h2><?php ast_table($open, false, false, true); ?></section>
    <section class="panel"><h2>Returned</h2><?php ast_table($done, false, true, false); ?></section>
    <?php
    layout_end();
    exit;
}

// ------------------------------------------------------------------ tabs
$tab = in_array($_GET['tab'] ?? '', ['inventory', 'history'], true) ? $_GET['tab'] : 'issued';
$k = db_row('SELECT COUNT(*) total, SUM(is_active = 1) active, SUM(is_active = 1 AND EXISTS (SELECT 1 FROM asset_assignments x WHERE x.asset_id = a.id AND x.return_date IS NULL)) issued
             FROM company_assets a WHERE ' . company_filter('a.company_id'));
$unack = (int) db_value('SELECT COUNT(*) FROM asset_assignments x JOIN company_assets a ON a.id = x.asset_id WHERE x.return_date IS NULL AND x.acknowledged_at IS NULL AND ' . company_filter('a.company_id'));
layout_start('Company property', $tab === 'inventory' ? 'property_inventory' : 'property');
?>
<section class="page-head"><div><h1>Company property</h1><p class="muted">Laptops, phones, uniforms, keys, tools, equipment and IDs issued to employees, and their return.</p></div>
  <div class="page-actions"><a class="btn btn--primary" href="property.php?tab=inventory#astForm" data-no-icon><?= icon('plus') ?>Add item</a></div></section>
<div class="kpis kpis--cards">
  <div class="kpi"><span class="kpi__label">Items in inventory</span><span class="kpi__value"><?= (int) $k['active'] ?></span></div>
  <div class="kpi kpi--info"><span class="kpi__label">Issued now</span><span class="kpi__value"><?= (int) $k['issued'] ?></span></div>
  <div class="kpi kpi--violet"><span class="kpi__label">Available</span><span class="kpi__value"><?= (int) $k['active'] - (int) $k['issued'] ?></span></div>
  <div class="kpi kpi--warn"><span class="kpi__label">Receipt not acknowledged</span><span class="kpi__value"><?= $unack ?></span></div>
</div>
<?= ui_subnav(['issued' => ['Issued', 'property.php'], 'inventory' => ['Inventory', 'property.php?tab=inventory'], 'history' => ['Returned', 'property.php?tab=history']], $tab) ?>
<?php if ($tab === 'issued'): ?>
  <section class="panel"><?php ast_table(ast_rows('x.return_date IS NULL'), true, false, true); ?></section>
<?php elseif ($tab === 'history'): ?>
  <section class="panel"><?php ast_table(ast_rows('x.return_date IS NOT NULL'), true, true, false); ?></section>
<?php else:
    $assets = db_rows('SELECT a.*, ou.name AS custodian, x.id AS open_id, e.first_name, e.last_name FROM company_assets a LEFT JOIN org_units ou ON ou.id = a.custodian_department_id
                       LEFT JOIN asset_assignments x ON x.asset_id = a.id AND x.return_date IS NULL LEFT JOIN employees e ON e.id = x.employee_id
                       WHERE ' . company_filter('a.company_id') . ' ORDER BY a.is_active DESC, a.asset_type, a.name');
    $edit = ($ed = get_id('edit')) ? ast_find($ed) : null;
    $v = $edit ?? ['asset_type' => 'laptop', 'name' => '', 'serial_number' => '', 'asset_tag' => '', 'custodian_department_id' => '', 'condition_now' => 'new', 'cost' => '', 'remarks' => ''];
    $depts = [];
    foreach (db_rows("SELECT id, name FROM org_units WHERE unit_type IN ('department','section') AND is_active = 1 AND " . company_filter('company_id') . ' ORDER BY name') as $d) $depts[(int) $d['id']] = $d['name'];
?>
<div class="grid gap-5 xl:grid-cols-5">
  <section class="panel xl:col-span-3"><div class="panel__head"><h2>Inventory</h2><span class="muted small"><?= count($assets) ?></span></div>
    <?php if (!$assets): ?><p class="empty">No company property yet.</p><?php else: ?>
    <div class="table-wrap"><table class="data" data-datatable data-order='[]'>
      <thead><tr><th scope="col">Item</th><th scope="col">Serial number</th><th scope="col">Custodian</th><th scope="col">Condition</th><th scope="col">Status</th><th scope="col" class="no-sort"><span class="visually-hidden">Actions</span></th></tr></thead>
      <tbody><?php foreach ($assets as $a): ?>
        <tr<?= (int) $a['is_active'] ? '' : ' class="is-muted"' ?>><td><span class="emp-name"><?= e($a['name']) ?></span><span class="emp-no"><?= e(ASSET_TYPES[$a['asset_type']] ?? $a['asset_type']) ?><?= $a['asset_tag'] ? ' · ' . e($a['asset_tag']) : '' ?></span></td>
          <td class="mono"><?= e($a['serial_number'] ?: '—') ?></td><td><?= e($a['custodian'] ?? '—') ?></td><td><?= e(ASSET_CONDITIONS[$a['condition_now']] ?? $a['condition_now']) ?></td>
          <td><?= !(int) $a['is_active'] ? '<span class="chip chip--muted">Retired</span>' : ($a['open_id'] ? '<span class="chip chip--ready">Issued</span><span class="emp-no">' . e($a['first_name'] . ' ' . $a['last_name']) . '</span>' : '<span class="chip chip--enrolled">Available</span>') ?></td>
          <td class="actions"><a class="btn btn--ghost btn--sm" href="property.php?tab=inventory&amp;edit=<?= (int) $a['id'] ?>#astForm">Edit</a>
            <?php if ((int) $a['is_active'] && !$a['open_id']): ?><a class="btn btn--primary btn--sm" href="property.php?issue=<?= (int) $a['id'] ?>">Issue</a><?php elseif ($a['open_id']): ?><a class="btn btn--ghost btn--sm" href="property.php?return=<?= (int) $a['open_id'] ?>">Receive</a><?php endif; ?></td></tr>
      <?php endforeach; ?></tbody></table></div><?php endif; ?>
  </section>
  <form method="post" action="property.php" class="emp-form xl:col-span-2" id="astForm" novalidate>
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="asset_save"><?php if ($edit): ?><input type="hidden" name="id" value="<?= (int) $edit['id'] ?>"><?php endif; ?>
    <fieldset class="panel form-section"><legend><?= $edit ? 'Edit item' : 'New item' ?></legend>
      <div class="form-grid">
        <label class="field"><span class="field__label">Type</span><select class="input" name="asset_type"><?= ui_options(ASSET_TYPES, $v['asset_type']) ?></select></label>
        <label class="field"><span class="field__label">Item</span><input class="input" name="name" maxlength="200" required value="<?= e((string) $v['name']) ?>" placeholder="e.g. Lenovo ThinkPad E14"></label>
        <label class="field"><span class="field__label">Serial number</span><input class="input mono" name="serial_number" maxlength="100" value="<?= e((string) $v['serial_number']) ?>"></label>
        <label class="field"><span class="field__label">Asset tag</span><input class="input mono" name="asset_tag" maxlength="50" value="<?= e((string) $v['asset_tag']) ?>"></label>
        <label class="field"><span class="field__label">Custodian (department)</span><select class="input" name="custodian_department_id"><?= ui_options($depts, $v['custodian_department_id'] ?? '', 'None') ?></select></label>
        <label class="field"><span class="field__label">Condition</span><select class="input" name="condition_now"><?= ui_options(ASSET_CONDITIONS, $v['condition_now']) ?></select></label>
        <label class="field"><span class="field__label">Cost (₱)</span><input class="input" name="cost" inputmode="decimal" value="<?= e((string) $v['cost']) ?>"></label>
      </div>
      <label class="field"><span class="field__label">Remarks</span><input class="input" name="remarks" maxlength="1000" value="<?= e((string) $v['remarks']) ?>"></label>
    </fieldset>
    <div class="form-actions"><?php if ($edit): ?><a class="btn btn--ghost" href="property.php?tab=inventory">Cancel</a><?php endif; ?><button class="btn btn--primary" type="submit">Save item</button></div>
  </form>
</div>
<?php endif;
layout_end();
