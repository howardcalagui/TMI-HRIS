<?php
/**
 * organization.php — organization setup (Job descriptions menu):
 *   ?tab=departments   departments and sections (org_units)
 *   ?tab=branches      branches, properties, business units (org_units)
 *   ?tab=locations     work locations with GPS geofence (work_locations) — used by attendance and kiosks
 *   ?tab=cost_centers  cost centers (cost_centers)
 *   ?tab=types         employment types with their leave rules (employment_types)
 * Create · edit (&edit=ID) · activate / deactivate · delete (only when nothing uses the record).
 * Permission: org.manage (HR Head, Administrator).
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/org_lib.php';
require_once __DIR__ . '/includes/map_lib.php';
map_schema();

$user = require_login();
ensure_permissions();
require_permission('org.manage');
org_schema();
$db = db();
$uid = (int) $user['id'];

const ORG_TABS = [
    'departments'  => ['Departments', 'Departments and sections of the company.', 'department'],
    'branches'     => ['Branches', 'Branches, properties and business units.', 'branch'],
    'locations'    => ['Work locations', 'Places where employees work; the GPS circle decides "inside the site" for attendance.', 'location'],
    'cost_centers' => ['Cost centers', 'Accounting units that salary costs are charged to.', 'cost center'],
    'types'        => ['Employment types', 'Kinds of employment and their leave rules.', 'employment type'],
];
$companies = [];
foreach ($db->query('SELECT id, name FROM companies WHERE ' . company_filter('id') . ' ORDER BY name')->fetch_all(MYSQLI_ASSOC) as $c) $companies[(int) $c['id']] = $c['name'];
if (!$companies) { flash('bad', 'Add a company first.'); redirect('company.php'); }
$cid = (int) ($_POST['company_id'] ?? $_GET['company'] ?? array_key_first($companies));
if (!isset($companies[$cid])) $cid = (int) array_key_first($companies);
$tab = (string) ($_GET['tab'] ?? $_POST['tab'] ?? 'departments');
if (!isset(ORG_TABS[$tab])) $tab = 'departments';
$base = 'organization.php?company=' . $cid . '&tab=';

/** How many records use this one: [label => count]. */
function org_usage(string $tab, int $id, int $cid, string $code = ''): array
{
    $c = fn (string $sql, array $p) => (int) db_value($sql, $p);
    return match ($tab) {
        'departments' => ['employees' => $c('SELECT COUNT(*) FROM employees WHERE org_unit_id = ? AND deleted_at IS NULL', [$id]),
                          'positions' => $c('SELECT COUNT(*) FROM positions WHERE department_id = ?', [$id]),
                          'sub-units' => $c('SELECT COUNT(*) FROM org_units WHERE parent_id = ?', [$id]),
                          'work locations' => $c('SELECT COUNT(*) FROM work_locations WHERE org_unit_id = ?', [$id])],
        'branches' => ['employees' => $c('SELECT COUNT(*) FROM employees WHERE branch_id = ? AND deleted_at IS NULL', [$id]),
                       'sub-units' => $c('SELECT COUNT(*) FROM org_units WHERE parent_id = ?', [$id]),
                       'work locations' => $c('SELECT COUNT(*) FROM work_locations WHERE org_unit_id = ?', [$id])],
        'locations' => ['employees' => $c('SELECT COUNT(*) FROM employees WHERE work_location_id = ? AND deleted_at IS NULL', [$id]),
                        'punches' => $c('SELECT COUNT(*) FROM attendance_punches WHERE work_location_id = ?', [$id]),
                        'kiosks' => $c('SELECT COUNT(*) FROM devices WHERE work_location_id = ?', [$id])],
        'cost_centers' => ['employees' => $c('SELECT COUNT(*) FROM employees WHERE cost_center_id = ? AND deleted_at IS NULL', [$id])],
        'types' => ['employees' => $c('SELECT COUNT(*) FROM employees WHERE employment_type = ? AND company_id = ? AND deleted_at IS NULL', [$code, $cid]),
                    'contracts' => $c('SELECT COUNT(*) FROM employment_contracts WHERE employment_type = ? AND company_id = ?', [$code, $cid])],
        default => [],
    };
}

function org_usage_text(array $u): string
{
    $parts = [];
    foreach ($u as $label => $n) if ($n) $parts[] = "$n $label";
    return implode(', ', $parts);
}

/** The record of a tab (company checked), or null. */
function org_find(string $tab, int $id, int $cid): ?array
{
    $sql = match ($tab) {
        'departments', 'branches' => 'SELECT * FROM org_units WHERE id = ? AND company_id = ?',
        'locations' => 'SELECT * FROM work_locations WHERE id = ? AND company_id = ?',
        'cost_centers' => 'SELECT * FROM cost_centers WHERE id = ? AND company_id = ?',
        'types' => 'SELECT * FROM employment_types WHERE id = ? AND company_id = ?',
    };
    $r = db_row($sql, [$id, $cid]);
    if ($r && $tab === 'departments' && !isset(ORG_DEPT_TYPES[$r['unit_type']])) return null;
    if ($r && $tab === 'branches' && !isset(ORG_BRANCH_TYPES[$r['unit_type']])) return null;
    return $r;
}

$err = [];
$form = null;

// ------------------------------------------------------------------ POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect($base . $tab); }
    $op = (string) ($_POST['op'] ?? '');
    $id = post_id('id');
    $row = $id ? org_find($tab, $id, $cid) : null;
    if ($id && !$row) { flash('bad', 'Record not found.'); redirect($base . $tab); }
    $table = in_array($tab, ['departments', 'branches'], true) ? 'org_units' : ['locations' => 'work_locations', 'cost_centers' => 'cost_centers', 'types' => 'employment_types'][$tab];
    $label = ORG_TABS[$tab][2];

    if ($op === 'toggle' && $row) {
        $new = (int) !$row['is_active'];
        db_exec("UPDATE $table SET is_active = ? WHERE id = ?", [$new, $id]);
        audit($cid, $uid, $table, $id, $new ? 'activated' : 'deactivated', []);
        flash('ok', ucfirst($label) . ' "' . ($row['name']) . '" ' . ($new ? 'activated.' : 'deactivated. It is no longer offered for new records; existing records keep it.'));
        redirect($base . $tab);
    }
    if ($op === 'delete' && $row) {
        $used = org_usage($tab, $id, $cid, (string) ($row['code'] ?? ''));
        if (array_sum($used)) { flash('bad', 'Cannot delete "' . $row['name'] . '": used by ' . org_usage_text($used) . '. Deactivate it instead.'); redirect($base . $tab); }
        try {
            db_exec("DELETE FROM $table WHERE id = ?", [$id]);
        } catch (Throwable $ex) {
            flash('bad', 'Cannot delete "' . $row['name'] . '": other records still refer to it. Deactivate it instead.');
            redirect($base . $tab);
        }
        audit($cid, $uid, $table, $id, 'deleted', ['name' => $row['name']]);
        flash('ok', ucfirst($label) . ' "' . $row['name'] . '" deleted.');
        redirect($base . $tab);
    }

    if ($op === 'save') {
        $f = ['code' => strtoupper(post_str('code', 30)), 'name' => post_str('name', 200), 'is_active' => isset($_POST['is_active']) ? 1 : 0];
        if ($tab !== 'types' && $tab !== 'locations' && !preg_match('/^[A-Z0-9][A-Z0-9_.-]{0,29}$/', $f['code'])) $err['code'] = 'Use 1–30 letters, numbers, dot, dash or underscore.';
        if ($f['name'] === '') $err['name'] = 'Enter the name.';

        if ($tab === 'departments' || $tab === 'branches') {
            $kinds = $tab === 'departments' ? ORG_DEPT_TYPES : ORG_BRANCH_TYPES;
            $f['unit_type'] = (string) ($_POST['unit_type'] ?? '');
            $f['parent_id'] = post_id('parent_id');
            $f['head_employee_id'] = post_id('head_employee_id');
            if (!isset($kinds[$f['unit_type']])) $err['unit_type'] = 'Choose the kind.';
            if ($f['parent_id'] && ($f['parent_id'] === $id || !db_value('SELECT 1 FROM org_units WHERE id = ? AND company_id = ?', [$f['parent_id'], $cid]))) $err['parent_id'] = 'Choose another parent unit.';
            if ($f['parent_id'] && $id) {
                // no loops: the parent must not be one of this unit's own sub-units
                $p = $f['parent_id']; $guard = 0;
                while ($p && $guard++ < 50) { if ($p === $id) { $err['parent_id'] = 'A unit cannot be placed under its own sub-unit.'; break; } $p = (int) db_value('SELECT parent_id FROM org_units WHERE id = ?', [$p]); }
            }
            if ($f['head_employee_id'] && !db_value('SELECT 1 FROM employees WHERE id = ? AND company_id = ? AND deleted_at IS NULL', [$f['head_employee_id'], $cid])) $err['head_employee_id'] = 'Choose an employee of this company.';
            if (!$err && db_value('SELECT 1 FROM org_units WHERE company_id = ? AND unit_type = ? AND code = ? AND id <> ?', [$cid, $f['unit_type'], $f['code'], (int) $id])) $err['code'] = 'This code is already used.';
            if (!$err) {
                if ($id) db_exec('UPDATE org_units SET unit_type = ?, code = ?, name = ?, parent_id = ?, head_employee_id = ?, is_active = ? WHERE id = ?',
                                 [$f['unit_type'], $f['code'], $f['name'], $f['parent_id'], $f['head_employee_id'], $f['is_active'], $id]);
                else db_exec('INSERT INTO org_units (company_id, unit_type, code, name, parent_id, head_employee_id, is_active) VALUES (?, ?, ?, ?, ?, ?, ?)',
                             [$cid, $f['unit_type'], $f['code'], $f['name'], $f['parent_id'], $f['head_employee_id'], $f['is_active']]);
            }
        } elseif ($tab === 'locations') {
            $f['org_unit_id'] = post_id('org_unit_id');
            $f['address'] = trim(limit_text((string) ($_POST['address'] ?? ''), 500));
            $lat = trim((string) ($_POST['latitude'] ?? ''));
            $lng = trim((string) ($_POST['longitude'] ?? ''));
            $f['latitude'] = $lat === '' ? null : (is_numeric($lat) ? (float) $lat : 'x');
            $f['longitude'] = $lng === '' ? null : (is_numeric($lng) ? (float) $lng : 'x');
            $f['geofence_radius_m'] = (int) ($_POST['geofence_radius_m'] ?? 100);
            if ($f['latitude'] === 'x' || ($f['latitude'] !== null && abs($f['latitude']) > 90)) $err['latitude'] = 'Latitude is a number from −90 to 90 (Tuguegarao ≈ 17.61).';
            if ($f['longitude'] === 'x' || ($f['longitude'] !== null && abs($f['longitude']) > 180)) $err['longitude'] = 'Longitude is a number from −180 to 180 (Tuguegarao ≈ 121.73).';
            if (($f['latitude'] === null) !== ($f['longitude'] === null)) $err['latitude'] = 'Enter both latitude and longitude, or neither.';
            if ($f['geofence_radius_m'] < 20 || $f['geofence_radius_m'] > 5000) $err['geofence_radius_m'] = 'Between 20 and 5,000 meters.';
            require_once __DIR__ . '/includes/map_lib.php';
            map_schema();
            $f['route_text'] = limit_text((string) ($_POST['route_path'] ?? ''), 20000);
            [$route, $routeErr] = map_parse_route($f['route_text']);
            if ($routeErr) $err['route_path'] = $routeErr;
            if ($f['org_unit_id'] && !db_value('SELECT 1 FROM org_units WHERE id = ? AND company_id = ?', [$f['org_unit_id'], $cid])) $err['org_unit_id'] = 'Choose a branch of this company.';
            if (!$err && db_value('SELECT 1 FROM work_locations WHERE company_id = ? AND name = ? AND id <> ?', [$cid, $f['name'], (int) $id])) $err['name'] = 'A work location with this name already exists.';
            if (!$err) {
                $p = [$f['org_unit_id'], $f['name'], $f['address'] ?: null, $f['latitude'], $f['longitude'], $f['geofence_radius_m'], $f['is_active']];
                if ($id) db_exec('UPDATE work_locations SET org_unit_id = ?, name = ?, address = ?, latitude = ?, longitude = ?, geofence_radius_m = ?, is_active = ? WHERE id = ?', array_merge($p, [$id]));
                else db_exec('INSERT INTO work_locations (org_unit_id, name, address, latitude, longitude, geofence_radius_m, is_active, company_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', array_merge($p, [$cid]));
                $wid = $id ?: (int) db()->insert_id;
                db_exec('UPDATE work_locations SET route_path = ? WHERE id = ? AND company_id = ?', [$route ? json_encode($route) : null, $wid, $cid]);   // project route (Live map)
            }
        } elseif ($tab === 'cost_centers') {
            $f['description'] = post_str('description', 300);
            if (!$err && db_value('SELECT 1 FROM cost_centers WHERE company_id = ? AND code = ? AND id <> ?', [$cid, $f['code'], (int) $id])) $err['code'] = 'This code is already used.';
            if (!$err) {
                if ($id) db_exec('UPDATE cost_centers SET code = ?, name = ?, description = ?, is_active = ? WHERE id = ?', [$f['code'], $f['name'], $f['description'] ?: null, $f['is_active'], $id]);
                else db_exec('INSERT INTO cost_centers (company_id, code, name, description, is_active) VALUES (?, ?, ?, ?, ?)', [$cid, $f['code'], $f['name'], $f['description'] ?: null, $f['is_active']]);
            }
        } else { // employment types
            $f['code'] = strtolower(preg_replace('/[^a-z0-9_]+/i', '_', post_str('code', 40)));
            $f['description'] = trim(limit_text((string) ($_POST['description'] ?? ''), 1000));
            $f['is_regular'] = isset($_POST['is_regular']) ? 1 : 0;
            $f['leave_eligible'] = isset($_POST['leave_eligible']) ? 1 : 0;
            $f['leave_credit_rate'] = (float) ($_POST['leave_credit_rate'] ?? 100);
            $pm = trim((string) ($_POST['probation_months'] ?? ''));
            $f['probation_months'] = $pm === '' ? null : (int) $pm;
            $f['contract_required'] = isset($_POST['contract_required']) ? 1 : 0;
            if (!preg_match('/^[a-z][a-z0-9_]{1,39}$/', $f['code'])) $err['code'] = 'Use 2–40 lowercase letters, numbers or underscores, e.g. "on_call".';
            if ($row && $row['code'] !== $f['code'] && array_sum(org_usage('types', $id, $cid, $row['code']))) $err['code'] = 'The code is used by employees or contracts and cannot change.';
            if ($f['leave_credit_rate'] < 0 || $f['leave_credit_rate'] > 100) $err['leave_credit_rate'] = 'From 0 to 100 percent.';
            if ($f['probation_months'] !== null && ($f['probation_months'] < 1 || $f['probation_months'] > 24)) $err['probation_months'] = 'From 1 to 24 months, or empty.';
            if (!$err && db_value('SELECT 1 FROM employment_types WHERE company_id = ? AND code = ? AND id <> ?', [$cid, $f['code'], (int) $id])) $err['code'] = 'This code is already used.';
            if (!$err) {
                $p = [$f['code'], $f['name'], $f['description'] ?: null, $f['is_regular'], $f['leave_eligible'], $f['leave_eligible'] ? $f['leave_credit_rate'] : 0.0, $f['probation_months'], $f['contract_required'], $f['is_active']];
                if ($id) db_exec('UPDATE employment_types SET code = ?, name = ?, description = ?, is_regular = ?, leave_eligible = ?, leave_credit_rate = ?, probation_months = ?, contract_required = ?, is_active = ? WHERE id = ?', array_merge($p, [$id]));
                else db_exec('INSERT INTO employment_types (code, name, description, is_regular, leave_eligible, leave_credit_rate, probation_months, contract_required, is_active, company_id, sort_order)
                              VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 99)', array_merge($p, [$cid]));
            }
        }
        if (!$err) {
            $newId = $id ?: (int) $db->insert_id;
            audit($cid, $uid, $table, $newId, $id ? 'updated' : 'created', $f);
            flash('ok', ucfirst($label) . ' "' . $f['name'] . '" saved.');
            redirect($base . $tab);
        }
        $form = $f + ['id' => $id];
    }
}

// ------------------------------------------------------------------ data
$empNames = array_column(db_rows("SELECT id, CONCAT(last_name, ', ', first_name) n FROM employees WHERE company_id = ? AND deleted_at IS NULL AND employment_status IN ('active','on_leave') ORDER BY last_name, first_name", [$cid]), 'n', 'id');
$rows = match ($tab) {
    'departments', 'branches' => db_rows("SELECT u.*, p.name AS parent_name, CONCAT(h.first_name, ' ', h.last_name) AS head_name,
                                                 (SELECT COUNT(*) FROM employees e WHERE (e.org_unit_id = u.id OR e.branch_id = u.id) AND e.deleted_at IS NULL AND e.employment_status IN ('active','on_leave')) AS people
                                          FROM org_units u LEFT JOIN org_units p ON p.id = u.parent_id LEFT JOIN employees h ON h.id = u.head_employee_id
                                          WHERE u.company_id = ? AND u.unit_type IN (" . db_in(2 + ($tab === 'branches' ? 1 : 0)) . ') ORDER BY u.is_active DESC, u.name',
                                         array_merge([$cid], array_keys($tab === 'departments' ? ORG_DEPT_TYPES : ORG_BRANCH_TYPES))),
    'locations' => db_rows("SELECT w.*, u.name AS unit_name,
                                   (SELECT COUNT(*) FROM employees e WHERE e.work_location_id = w.id AND e.deleted_at IS NULL AND e.employment_status IN ('active','on_leave')) AS people,
                                   (SELECT COUNT(*) FROM devices d WHERE d.work_location_id = w.id AND d.is_active = 1) AS kiosks
                            FROM work_locations w LEFT JOIN org_units u ON u.id = w.org_unit_id WHERE w.company_id = ? ORDER BY w.is_active DESC, w.name", [$cid]),
    'cost_centers' => db_rows("SELECT c.*, (SELECT COUNT(*) FROM employees e WHERE e.cost_center_id = c.id AND e.deleted_at IS NULL AND e.employment_status IN ('active','on_leave')) AS people
                               FROM cost_centers c WHERE c.company_id = ? ORDER BY c.is_active DESC, c.code", [$cid]),
    'types' => db_rows("SELECT t.*, (SELECT COUNT(*) FROM employees e WHERE e.employment_type = t.code AND e.company_id = t.company_id AND e.deleted_at IS NULL AND e.employment_status IN ('active','on_leave')) AS people
                        FROM employment_types t WHERE t.company_id = ? ORDER BY t.is_active DESC, t.sort_order, t.name", [$cid]),
};
$editRow = null;
if ($e = get_id('edit')) foreach ($rows as $r) if ((int) $r['id'] === $e) $editRow = $r;
$v = $form ?? $editRow ?? match ($tab) {
    'departments' => ['code' => '', 'name' => '', 'unit_type' => 'department', 'parent_id' => null, 'head_employee_id' => null, 'is_active' => 1],
    'branches' => ['code' => '', 'name' => '', 'unit_type' => 'branch', 'parent_id' => null, 'head_employee_id' => null, 'is_active' => 1],
    'locations' => ['name' => '', 'org_unit_id' => null, 'address' => '', 'latitude' => '', 'longitude' => '', 'geofence_radius_m' => 150, 'is_active' => 1],
    'cost_centers' => ['code' => '', 'name' => '', 'description' => '', 'is_active' => 1],
    'types' => ['code' => '', 'name' => '', 'description' => '', 'is_regular' => 0, 'leave_eligible' => 1, 'leave_credit_rate' => 100, 'probation_months' => null, 'contract_required' => 0, 'is_active' => 1],
};
$editing = (bool) ($editRow || ($form && !empty($form['id'])));
$editId = $editRow['id'] ?? ($form['id'] ?? null);
$parentOpts = in_array($tab, ['departments', 'branches'], true)
    ? array_column(db_rows('SELECT id, CONCAT(name, " (", REPLACE(unit_type, "_", " "), ")") n FROM org_units WHERE company_id = ? AND is_active = 1 AND id <> ? ORDER BY name', [$cid, (int) $editId]), 'n', 'id') : [];
$branchOpts = $tab === 'locations' ? org_unit_names($cid, 'branch') + org_unit_names($cid, 'dept') : [];
[$tabTitle, $tabHint, $label] = ORG_TABS[$tab];
$subnav = [];
foreach (ORG_TABS as $k => [$t]) $subnav[$k] = [$t, $base . $k];
$activeCount = count(array_filter($rows, fn ($r) => (int) $r['is_active']));

layout_start($tabTitle, 'org_' . $tab);
?>
<section class="page-head"><div>
  <p class="crumbs"><a href="job_descriptions.php">Job descriptions</a> / Organization</p>
  <h1><?= e($tabTitle) ?></h1>
  <p class="muted"><?= e($tabHint) ?></p></div>
  <?php if (count($companies) > 1): ?><form method="get" action="organization.php" class="filters"><input type="hidden" name="tab" value="<?= e($tab) ?>">
    <select class="input" name="company" aria-label="Company" onchange="this.form.submit()"><?= ui_options($companies, $cid) ?></select></form><?php endif; ?>
</section>
<?= ui_subnav($subnav, $tab) ?>

<div class="grid gap-5 xl:grid-cols-5">
  <form method="post" action="organization.php" class="emp-form xl:col-span-2 org-form" novalidate>
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="save">
    <input type="hidden" name="tab" value="<?= e($tab) ?>"><input type="hidden" name="company_id" value="<?= $cid ?>">
    <?php if ($editId): ?><input type="hidden" name="id" value="<?= (int) $editId ?>"><?php endif; ?>
    <fieldset class="panel form-section"><legend><?= $editing ? 'Edit ' . e($label) : 'New ' . e($label) ?></legend>

    <?php if ($tab === 'departments' || $tab === 'branches'): ?>
      <div class="form-grid">
        <label class="field"><span class="field__label">Code</span><input class="input mono" name="code" maxlength="30" value="<?= e((string) $v['code']) ?>" placeholder="<?= $tab === 'departments' ? 'OPS' : 'TUG' ?>"<?= ui_aria($err, 'code') ?>><?= ui_err($err, 'code') ?></label>
        <label class="field"><span class="field__label">Kind</span><select class="input" name="unit_type"<?= ui_aria($err, 'unit_type') ?>><?= ui_options($tab === 'departments' ? ORG_DEPT_TYPES : ORG_BRANCH_TYPES, $v['unit_type']) ?></select><?= ui_err($err, 'unit_type') ?></label>
      </div>
      <label class="field"><span class="field__label">Name</span><input class="input" name="name" maxlength="200" value="<?= e((string) $v['name']) ?>"<?= ui_aria($err, 'name') ?>><?= ui_err($err, 'name') ?></label>
      <label class="field"><span class="field__label">Belongs to</span><select class="input" name="parent_id"<?= ui_aria($err, 'parent_id') ?>><?= ui_options($parentOpts, $v['parent_id'] ?? '', 'None (top level)') ?></select>
        <span class="field__hint"><?= $tab === 'departments' ? 'E.g. a section under its department, or a department under a branch.' : 'E.g. a branch under a business unit.' ?></span><?= ui_err($err, 'parent_id') ?></label>
      <label class="field"><span class="field__label">Head</span><select class="input" name="head_employee_id"<?= ui_aria($err, 'head_employee_id') ?>><?= ui_options($empNames, $v['head_employee_id'] ?? '', 'Not set') ?></select>
        <span class="field__hint">The head approves as "department head" in approval workflows.</span><?= ui_err($err, 'head_employee_id') ?></label>

    <?php elseif ($tab === 'locations'): ?>
      <label class="field"><span class="field__label">Name</span><input class="input" name="name" maxlength="200" value="<?= e((string) $v['name']) ?>" placeholder="Tuguegarao Main Office"<?= ui_aria($err, 'name') ?>><?= ui_err($err, 'name') ?></label>
      <label class="field"><span class="field__label">Branch / unit</span><select class="input" name="org_unit_id"<?= ui_aria($err, 'org_unit_id') ?>><?= ui_options($branchOpts, $v['org_unit_id'] ?? '', 'Not set') ?></select><?= ui_err($err, 'org_unit_id') ?></label>
      <label class="field"><span class="field__label">Address</span><textarea class="input" name="address" rows="2" maxlength="500"><?= e((string) $v['address']) ?></textarea></label>
      <div class="form-grid">
        <label class="field"><span class="field__label">Latitude</span><input class="input mono" name="latitude" id="locLat" inputmode="decimal" value="<?= e((string) $v['latitude']) ?>" placeholder="17.6132"<?= ui_aria($err, 'latitude') ?>><?= ui_err($err, 'latitude') ?></label>
        <label class="field"><span class="field__label">Longitude</span><input class="input mono" name="longitude" id="locLng" inputmode="decimal" value="<?= e((string) $v['longitude']) ?>" placeholder="121.7270"<?= ui_aria($err, 'longitude') ?>><?= ui_err($err, 'longitude') ?></label>
      </div>
      <div class="org-geo"><button type="button" class="btn btn--ghost btn--sm" id="locHere" data-no-icon><?= icon('map-pin') ?>Use this device's location</button><span class="muted small" id="locMsg" aria-live="polite">Or in Google Maps: right-click the building → click the numbers to copy them.</span></div>
      <label class="field"><span class="field__label">Geofence radius (meters)</span><input class="input" type="number" name="geofence_radius_m" min="20" max="5000" value="<?= (int) $v['geofence_radius_m'] ?>"<?= ui_aria($err, 'geofence_radius_m') ?>>
        <span class="field__hint">Time-ins farther than this from the point are flagged "outside the site". 100–200 m suits most offices.</span><?= ui_err($err, 'geofence_radius_m') ?></label>
      <label class="field field--wide"><span class="field__label">Project route (optional)</span>
        <textarea class="input mono" name="route_path" rows="4" maxlength="20000" placeholder="17.6132, 121.7270&#10;17.6150, 121.7301&#10;17.6181, 121.7342"><?= e($form['route_text'] ?? map_route_text($v['route_path'] ?? null)) ?></textarea>
        <span class="field__hint">For road, pipeline or delivery projects: one "latitude, longitude" per line, in order. Drawn as a line on the Live map.</span><?= ui_err($err, 'route_path') ?></label>

    <?php elseif ($tab === 'cost_centers'): ?>
      <div class="form-grid">
        <label class="field"><span class="field__label">Code</span><input class="input mono" name="code" maxlength="30" value="<?= e((string) $v['code']) ?>" placeholder="CC-100"<?= ui_aria($err, 'code') ?>><?= ui_err($err, 'code') ?></label>
        <label class="field"><span class="field__label">Name</span><input class="input" name="name" maxlength="200" value="<?= e((string) $v['name']) ?>" placeholder="Store operations"<?= ui_aria($err, 'name') ?>><?= ui_err($err, 'name') ?></label>
      </div>
      <label class="field"><span class="field__label">Description</span><input class="input" name="description" maxlength="300" value="<?= e((string) ($v['description'] ?? '')) ?>"></label>

    <?php else: ?>
      <div class="form-grid">
        <label class="field"><span class="field__label">Name</span><input class="input" name="name" maxlength="100" value="<?= e((string) $v['name']) ?>" placeholder="On-call"<?= ui_aria($err, 'name') ?>><?= ui_err($err, 'name') ?></label>
        <label class="field"><span class="field__label">Code</span><input class="input mono" name="code" maxlength="40" value="<?= e((string) $v['code']) ?>" placeholder="on_call"<?= ui_aria($err, 'code') ?>>
          <span class="field__hint">Saved on each employee; cannot change once used.</span><?= ui_err($err, 'code') ?></label>
      </div>
      <label class="field"><span class="field__label">Description</span><textarea class="input" name="description" rows="2" maxlength="1000"><?= e((string) ($v['description'] ?? '')) ?></textarea></label>
      <div class="org-rules">
        <h3>Leave credits</h3>
        <label class="check"><input type="checkbox" name="leave_eligible" value="1" id="typeLeave"<?= (int) $v['leave_eligible'] ? ' checked' : '' ?>> Earns leave credits</label>
        <label class="field" id="typeRate"><span class="field__label">Credit rate (%)</span><input class="input" type="number" name="leave_credit_rate" min="0" max="100" step="5" value="<?= e(rtrim(rtrim(number_format((float) $v['leave_credit_rate'], 2, '.', ''), '0'), '.')) ?>"<?= ui_aria($err, 'leave_credit_rate') ?>>
          <span class="field__hint">Share of each leave type's yearly credits, e.g. 50 for part-time.</span><?= ui_err($err, 'leave_credit_rate') ?></label>
        <h3>Employment rules</h3>
        <label class="check"><input type="checkbox" name="is_regular" value="1"<?= (int) $v['is_regular'] ? ' checked' : '' ?>> Counts as regular (permanent) employment</label>
        <label class="check"><input type="checkbox" name="contract_required" value="1"<?= (int) $v['contract_required'] ? ' checked' : '' ?>> Needs an employment contract</label>
        <label class="field"><span class="field__label">Probation (months)</span><input class="input" type="number" name="probation_months" min="1" max="24" value="<?= e((string) ($v['probation_months'] ?? '')) ?>" placeholder="None"<?= ui_aria($err, 'probation_months') ?>><?= ui_err($err, 'probation_months') ?></label>
      </div>
    <?php endif; ?>
      <label class="check mt-3"><input type="checkbox" name="is_active" value="1"<?= (int) $v['is_active'] ? ' checked' : '' ?>> Active (offered when adding or editing employees)</label>
    </fieldset>
    <div class="form-actions"><?php if ($editing): ?><a class="btn btn--ghost" href="<?= e($base . $tab) ?>">Cancel</a><?php endif; ?><button class="btn btn--primary" type="submit"><?= $editing ? 'Save changes' : 'Add ' . e($label) ?></button></div>
  </form>

  <section class="panel xl:col-span-3">
    <div class="panel__head"><h2><?= e($tabTitle) ?></h2><span class="muted small"><?= $activeCount ?> active<?= count($rows) > $activeCount ? ' · ' . (count($rows) - $activeCount) . ' inactive' : '' ?></span></div>
    <?php if (!$rows): ?><p class="empty">None yet. Add the first <?= e($label) ?> with the form.</p><?php else: ?>
    <div class="table-wrap"><table class="data" data-datatable data-order='[]'>
      <thead><tr>
        <?php if ($tab === 'locations'): ?><th scope="col">Work location</th><th scope="col">Branch / unit</th><th scope="col">GPS</th><th scope="col" class="num">Radius</th>
        <?php elseif ($tab === 'types'): ?><th scope="col">Employment type</th><th scope="col">Leave credits</th><th scope="col">Rules</th>
        <?php else: ?><th scope="col">Code</th><th scope="col">Name</th><?php if ($tab !== 'cost_centers'): ?><th scope="col">Belongs to</th><th scope="col">Head</th><?php else: ?><th scope="col">Description</th><?php endif; ?><?php endif; ?>
        <th scope="col" class="num">People</th><th scope="col">Status</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r): $active = (int) $r['is_active']; ?>
        <tr<?= $active ? '' : ' class="is-muted"' ?>>
        <?php if ($tab === 'locations'): ?>
          <td><span class="emp-name"><?= e($r['name']) ?></span><?php if ($r['address']): ?><span class="emp-no"><?= e(limit_text($r['address'], 70)) ?></span><?php endif; ?><?= (int) $r['kiosks'] ? '<span class="chip chip--ready chip--xs">' . (int) $r['kiosks'] . ' kiosk' . ((int) $r['kiosks'] > 1 ? 's' : '') . '</span>' : '' ?></td>
          <td><?= e($r['unit_name'] ?? '—') ?></td>
          <td class="nowrap"><?php if ($r['latitude'] !== null): ?><a class="mono small" href="https://www.google.com/maps?q=<?= e($r['latitude'] . ',' . $r['longitude']) ?>" target="_blank" rel="noopener"><?= e(round((float) $r['latitude'], 5) . ', ' . round((float) $r['longitude'], 5)) ?></a><?php else: ?><span class="neg small">Not set</span><?php endif; ?></td>
          <td class="num"><?= (int) $r['geofence_radius_m'] ?> m</td>
        <?php elseif ($tab === 'types'): ?>
          <td><span class="emp-name"><?= e($r['name']) ?></span><span class="emp-no mono"><?= e($r['code']) ?></span></td>
          <td><?= (int) $r['leave_eligible'] ? '<span class="chip chip--enrolled chip--xs">' . e(rtrim(rtrim(number_format((float) $r['leave_credit_rate'], 2), '0'), '.')) . '%</span>' : '<span class="chip chip--muted chip--xs">None</span>' ?></td>
          <td class="small"><?= e(implode(' · ', array_filter([(int) $r['is_regular'] ? 'Regular' : null, $r['probation_months'] ? (int) $r['probation_months'] . '-month probation' : null, (int) $r['contract_required'] ? 'Contract' : null]))) ?: '—' ?></td>
        <?php else: ?>
          <td class="mono strong"><?= e($r['code']) ?></td>
          <td><span class="emp-name"><?= e($r['name']) ?></span><?php if (isset($r['unit_type']) && $r['unit_type'] !== ($tab === 'departments' ? 'department' : 'branch')): ?><span class="emp-no"><?= e(ucfirst(str_replace('_', ' ', $r['unit_type']))) ?></span><?php endif; ?></td>
          <?php if ($tab !== 'cost_centers'): ?><td><?= e($r['parent_name'] ?? '—') ?></td><td><?= e($r['head_name'] ?? '—') ?></td>
          <?php else: ?><td class="small"><?= e($r['description'] ?? '') ?: '—' ?></td><?php endif; ?>
        <?php endif; ?>
          <td class="num"><?= (int) $r['people'] ?></td>
          <td><?= $active ? '<span class="chip chip--enrolled">Active</span>' : '<span class="chip chip--muted">Inactive</span>' ?></td>
          <td class="actions"><a class="btn btn--ghost btn--sm" href="<?= e($base . $tab . '&edit=' . (int) $r['id']) ?>">Edit</a>
            <?= ui_post_button('organization.php', ['op' => 'toggle', 'id' => (int) $r['id'], 'tab' => $tab, 'company_id' => $cid], $active ? 'Deactivate' : 'Activate', 'btn btn--ghost btn--sm') ?>
            <?php if (!(int) $r['people']): ?><?= ui_post_button('organization.php', ['op' => 'delete', 'id' => (int) $r['id'], 'tab' => $tab, 'company_id' => $cid], 'Delete', 'btn btn--danger-ghost btn--sm', 'Delete "' . $r['name'] . '"? This cannot be undone.') ?><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody></table></div><?php endif; ?>
  </section>
</div>
<?php if ($tab === 'locations' || $tab === 'types'): ?>
<script>
(() => {
  const here = document.getElementById("locHere");
  if (here) here.addEventListener("click", () => {
    const msg = document.getElementById("locMsg");
    if (!navigator.geolocation) { msg.textContent = "This browser cannot read the location."; return; }
    msg.textContent = "Reading the location…";
    navigator.geolocation.getCurrentPosition((p) => {
      document.getElementById("locLat").value = p.coords.latitude.toFixed(7);
      document.getElementById("locLng").value = p.coords.longitude.toFixed(7);
      msg.textContent = "Location filled in (accuracy about " + Math.round(p.coords.accuracy) + " m). Stand inside the building for the best result.";
    }, (e) => { msg.textContent = "Location not available: " + e.message + " (needs localhost or https)."; }, { enableHighAccuracy: true, timeout: 15000 });
  });
  const leave = document.getElementById("typeLeave"), rate = document.getElementById("typeRate");
  if (leave && rate) { const s = () => { rate.hidden = !leave.checked; }; leave.addEventListener("change", s); s(); }
})();
</script>
<?php endif;
layout_end();
