<?php
/**
 * org_chart.php — Organization structure (section 2).
 *   ?tab=people       organizational chart by reporting line (immediate supervisor), filter by department
 *   ?tab=departments  department hierarchy (org_units.parent_id) with department heads and headcount
 *   ?tab=positions    position hierarchy (positions.reports_to_position_id) with the people in each position
 *   ?tab=approvers    approvers per company: immediate supervisor and department head (from the records), HR approver,
 *                     payroll approver, final management approver (company_approvers) — org.manage only
 * Problems are listed for HR: employees without a supervisor, circular reporting lines, departments without a head.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/approvals.php';

$user = require_login();
ensure_permissions();
$canView = user_can('employees.view') || user_can('reports.all') || user_can('org.manage');
$canEdit = user_can('org.manage');
if (!$canView) require_permission('employees.view');
company_approvers_schema();

$companies = [];
foreach (db_rows('SELECT id, name FROM companies WHERE ' . company_filter('id') . ' ORDER BY name') as $c) $companies[(int) $c['id']] = $c['name'];
$cid = (int) ($_POST['company_id'] ?? $_GET['company'] ?? array_key_first($companies));
if (!isset($companies[$cid])) $cid = (int) array_key_first($companies);
$tab = in_array($_GET['tab'] ?? '', ['people', 'departments', 'positions', 'approvers'], true) ? $_GET['tab'] : 'people';
if ($tab === 'approvers' && !$canEdit) require_permission('org.manage');
$base = 'org_chart.php?company=' . $cid . '&tab=';

// ------------------------------------------------------------------ save approvers
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect($base . 'approvers'); }
    if (!$canEdit) require_permission('org.manage');
    $changes = [];
    foreach (APPROVER_KEYS as $key => [$label, $role]) {
        $uidSel = post_id('approver_' . $key);
        $old = db_value('SELECT user_id FROM company_approvers WHERE company_id = ? AND approver_key = ?', [$cid, $key]);
        if ($uidSel) {
            // Only an active user of this company who holds the matching role (or the Administrator role) can be chosen
            $ok = db_value("SELECT 1 FROM users u JOIN user_roles ur ON ur.user_id = u.id JOIN roles r ON r.id = ur.role_id
                            WHERE u.id = ? AND u.is_active = 1 AND r.name IN (?, 'super_admin') AND (ur.company_id = ? OR ur.company_id IS NULL)", [$uidSel, $role, $cid]);
            if (!$ok) { flash('bad', "$label: choose a user who has the " . (ROLE_LABELS[$role] ?? $role) . ' role.'); redirect($base . 'approvers'); }
            db_exec('INSERT INTO company_approvers (company_id, approver_key, user_id, updated_by) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), updated_by = VALUES(updated_by)',
                    [$cid, $key, $uidSel, (int) $user['id']]);
        } else {
            db_exec('DELETE FROM company_approvers WHERE company_id = ? AND approver_key = ?', [$cid, $key]);
        }
        if ((int) $old !== (int) $uidSel) $changes[$key] = ['from' => $old ? (int) $old : null, 'to' => $uidSel];
    }
    if ($changes) audit($cid, (int) $user['id'], 'company_approvers', $cid, 'updated', $changes);
    flash('ok', $changes ? 'Approvers saved. New approval requests use them; requests already waiting keep their current approver.' : 'No changes.');
    redirect($base . 'approvers');
}

// ------------------------------------------------------------------ data
$emps = db_rows("SELECT e.id, e.employee_no, e.first_name, e.last_name, e.supervisor_id, e.org_unit_id, e.position_id, e.photo_path, p.title AS position, ou.name AS dept
                 FROM employees e LEFT JOIN positions p ON p.id = e.position_id LEFT JOIN org_units ou ON ou.id = e.org_unit_id
                 WHERE e.company_id = ? AND e.deleted_at IS NULL AND e.employment_status IN ('active','on_leave') ORDER BY e.last_name, e.first_name", [$cid]);
$byId = [];
foreach ($emps as $e) $byId[(int) $e['id']] = $e;
$units = db_rows("SELECT u.*, CONCAT(h.first_name, ' ', h.last_name) AS head_name FROM org_units u LEFT JOIN employees h ON h.id = u.head_employee_id
                  WHERE u.company_id = ? AND u.is_active = 1 ORDER BY u.name", [$cid]);
$unitById = [];
foreach ($units as $u) $unitById[(int) $u['id']] = $u;

/** Children map and roots of a tree; cycles are cut and reported. */
function oc_tree(array $items, string $parentKey): array
{
    $children = []; $roots = []; $cycles = [];
    foreach ($items as $id => $it) {
        $p = (int) ($it[$parentKey] ?? 0);
        if ($p && isset($items[$p]) && $p !== $id) $children[$p][] = $id; else $roots[] = $id;
    }
    // Items never reached from a root are in a cycle: show them as roots and report them
    $seen = [];
    $walk = function ($id) use (&$walk, &$seen, $children) { if (isset($seen[$id])) return; $seen[$id] = true; foreach ($children[$id] ?? [] as $c) $walk($c); };
    foreach ($roots as $r) $walk($r);
    foreach ($items as $id => $it) if (!isset($seen[$id])) { $cycles[] = $id; $roots[] = $id; $walk($id); }
    return [$children, $roots, $cycles];
}

function oc_initials(array $e): string
{
    return strtoupper(substr((string) $e['first_name'], 0, 1) . substr((string) $e['last_name'], 0, 1));
}

function oc_count(int $id, array $children, array &$seen = []): int
{
    $n = 0;
    foreach ($children[$id] ?? [] as $c) { if (isset($seen[$c])) continue; $seen[$c] = true; $n += 1 + oc_count($c, $children, $seen); }
    return $n;
}

function oc_render_people(array $ids, array $children, array $byId, int $depth = 0, array &$seen = []): void
{
    echo '<ul>';
    foreach ($ids as $id) {
        if (isset($seen[$id])) continue;
        $seen[$id] = true;
        $e = $byId[$id];
        $kids = $children[$id] ?? [];
        $team = oc_count($id, $children);
        echo '<li><div class="oc-node' . (!$e['supervisor_id'] ? ' is-top' : '') . '">'
           . ($e['photo_path'] ? '<img class="oc-photo" src="private_file.php?photo=' . (int) $id . '" alt="" loading="lazy" data-i="' . e(oc_initials($e)) . '" onerror="const s=document.createElement(\'span\');s.className=\'oc-photo oc-initials\';s.textContent=this.dataset.i;this.replaceWith(s)">' : '<span class="oc-photo oc-initials">' . e(oc_initials($e)) . '</span>')
           . '<span class="oc-text"><a href="register_employee.php?action=view&amp;id=' . (int) $id . '"><strong>' . e($e['first_name'] . ' ' . $e['last_name']) . '</strong></a>'
           . '<small>' . e((string) ($e['position'] ?? 'No position')) . '</small><small class="muted">' . e((string) ($e['dept'] ?? '')) . ($team ? ' · team of ' . $team : '') . '</small></span></div>';
        if ($kids && $depth < 15) oc_render_people($kids, $children, $byId, $depth + 1, $seen);
        echo '</li>';
    }
    echo '</ul>';
}

$tabs = ['people' => ['Reporting line', $base . 'people'], 'departments' => ['Departments', $base . 'departments'], 'positions' => ['Positions', $base . 'positions']];
if ($canEdit) $tabs['approvers'] = ['Approvers', $base . 'approvers'];
layout_start('Organization chart', $tab === 'approvers' ? 'org_approvers' : 'org_chart');
?>
<section class="page-head no-print"><div><h1>Organization structure</h1><p class="muted">Reporting lines, department and position hierarchy, and who approves what.</p></div>
  <div class="page-actions"><?php if (count($companies) > 1): ?><form method="get" action="org_chart.php" class="filters"><input type="hidden" name="tab" value="<?= e($tab) ?>"><select class="input" name="company" aria-label="Company" onchange="this.form.submit()"><?= ui_options($companies, $cid) ?></select></form><?php endif; ?>
    <button type="button" class="btn btn--ghost" onclick="window.print()" data-no-icon><?= icon('printer') ?>Print</button></div></section>
<?= ui_subnav($tabs, $tab) ?>

<?php if ($tab === 'people'):
    $dept = get_id('dept');
    $items = $dept ? array_filter($byId, fn ($e) => (int) $e['org_unit_id'] === $dept) : $byId;
    [$children, $roots, $cycles] = oc_tree($items, 'supervisor_id');
    $noSup = array_filter($items, fn ($e) => !$e['supervisor_id']);
    $deptOpts = [];
    foreach ($units as $u) if (in_array($u['unit_type'], ['department', 'section'], true)) $deptOpts[(int) $u['id']] = $u['name'];
?>
<section class="panel">
  <div class="panel__head"><h2><?= e($companies[$cid]) ?><?= $dept ? ' · ' . e($deptOpts[$dept] ?? '') : '' ?></h2>
    <form method="get" action="org_chart.php" class="filters no-print"><input type="hidden" name="company" value="<?= $cid ?>"><input type="hidden" name="tab" value="people">
      <select class="input" name="dept" aria-label="Department" onchange="this.form.submit()"><?= ui_options($deptOpts, $dept ?? '', 'Whole company') ?></select></form></div>
  <?php if ($cycles): ?><p class="note note--warn"><?= icon('alert-triangle') ?>Circular reporting line: <?= e(implode(', ', array_map(fn ($i) => $byId[$i]['first_name'] . ' ' . $byId[$i]['last_name'], $cycles))) ?> — fix the supervisors.</p><?php endif; ?>
  <?php if (count($noSup) > 1 && !$dept): ?><p class="note note--info"><?= icon('info') ?><?= count($noSup) ?> employees have no immediate supervisor (shown at the top level). Set one in each employee's record.</p><?php endif; ?>
  <?php if (!$items): ?><p class="empty">No active employees.</p><?php else: ?>
    <div class="oc-wrap"><div class="oc"><?php oc_render_people($roots, $children, $byId); ?></div></div>
  <?php endif; ?>
</section>

<?php elseif ($tab === 'departments'):
    $deps = []; foreach ($units as $u) $deps[(int) $u['id']] = $u;
    [$children, $roots] = oc_tree($deps, 'parent_id');
    $head = []; foreach ($emps as $e) if ($e['org_unit_id']) $head[(int) $e['org_unit_id']] = ($head[(int) $e['org_unit_id']] ?? 0) + 1;
    $render = function (array $ids) use (&$render, $children, $deps, $head, $cid) {
        echo '<ul>';
        foreach ($ids as $id) {
            $u = $deps[$id];
            echo '<li><div class="oc-node oc-node--unit"><span class="oc-text"><strong>' . e($u['name']) . '</strong><small>' . e(ucfirst($u['unit_type'])) . ' · ' . (int) ($head[$id] ?? 0) . ' employee(s)</small>'
               . '<small class="' . ($u['head_name'] ? 'muted' : 'neg') . '">' . ($u['head_name'] ? 'Head: ' . e($u['head_name']) : 'No head') . '</small></span></div>';
            if (!empty($children[$id])) $render($children[$id]);
            echo '</li>';
        }
        echo '</ul>';
    };
?>
<section class="panel"><h2>Department hierarchy</h2>
  <?php if (!$deps): ?><p class="empty">No departments. <a href="organization.php?tab=departments">Add them</a>.</p><?php else: ?><div class="oc-wrap"><div class="oc"><?php $render($roots); ?></div></div><?php endif; ?>
  <?php if ($canEdit): ?><p class="muted small no-print">Edit departments, their parent and their head in <a href="organization.php?tab=departments">Job descriptions → Departments</a>.</p><?php endif; ?>
</section>

<?php elseif ($tab === 'positions'):
    $pos = []; foreach (db_rows('SELECT p.*, sg.grade FROM positions p LEFT JOIN salary_grades sg ON sg.id = p.salary_grade_id WHERE p.company_id = ? AND p.is_active = 1 ORDER BY p.title', [$cid]) as $p) $pos[(int) $p['id']] = $p;
    [$children, $roots] = oc_tree($pos, 'reports_to_position_id');
    $inc = []; foreach ($emps as $e) if ($e['position_id']) $inc[(int) $e['position_id']][] = $e['first_name'] . ' ' . $e['last_name'];
    $render = function (array $ids) use (&$render, $children, $pos, $inc) {
        echo '<ul>';
        foreach ($ids as $id) {
            $p = $pos[$id]; $people = $inc[$id] ?? [];
            echo '<li><div class="oc-node oc-node--pos"><span class="oc-text"><strong>' . e($p['title']) . '</strong><small>' . e((string) $p['code']) . ($p['grade'] ? ' · ' . e($p['grade']) : '') . '</small>'
               . '<small class="muted">' . ($people ? e(implode(', ', array_slice($people, 0, 3))) . (count($people) > 3 ? ' +' . (count($people) - 3) : '') : 'Vacant') . '</small></span></div>';
            if (!empty($children[$id])) $render($children[$id]);
            echo '</li>';
        }
        echo '</ul>';
    };
?>
<section class="panel"><h2>Position hierarchy</h2>
  <?php if (!$pos): ?><p class="empty">No positions.</p><?php else: ?><div class="oc-wrap"><div class="oc"><?php $render($roots); ?></div></div><?php endif; ?>
  <?php if ($canEdit): ?><p class="muted small no-print">Set "Reports to" of each position in <a href="job_descriptions.php?tab=positions">Job descriptions → Positions</a>.</p><?php endif; ?>
</section>

<?php else:
    $cur = []; foreach (db_rows('SELECT approver_key, user_id FROM company_approvers WHERE company_id = ?', [$cid]) as $r) $cur[$r['approver_key']] = (int) $r['user_id'];
    $noHead = array_filter($units, fn ($u) => $u['unit_type'] === 'department' && !$u['head_employee_id']);
    $noSup = count(array_filter($emps, fn ($e) => !$e['supervisor_id']));
?>
<div class="grid gap-5 xl:grid-cols-2">
  <form method="post" action="org_chart.php" class="panel emp-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="company_id" value="<?= $cid ?>">
    <h2>Approvers of <?= e($companies[$cid]) ?></h2>
    <p class="muted small">When set, every approval chain sends that step to this person; when blank, anyone with the role can decide. Nobody approves their own request.</p>
    <?php foreach (APPROVER_KEYS as $key => [$label, $role]):
        $opts = [];
        foreach (db_rows("SELECT DISTINCT u.id, u.name FROM users u JOIN user_roles ur ON ur.user_id = u.id JOIN roles r ON r.id = ur.role_id
                          WHERE u.is_active = 1 AND r.name IN (?, 'super_admin') AND (ur.company_id = ? OR ur.company_id IS NULL) ORDER BY u.name", [$role, $cid]) as $o) $opts[(int) $o['id']] = $o['name'];
    ?>
      <label class="field"><span class="field__label"><?= e($label) ?> <span class="muted">· <?= e(ROLE_LABELS[$role] ?? $role) ?> step</span></span>
        <select class="input" name="approver_<?= $key ?>"><?= ui_options($opts, $cur[$key] ?? '', 'Anyone with the ' . (ROLE_LABELS[$role] ?? $role) . ' role') ?></select>
        <?php if ($key === 'payroll'): ?><span class="field__hint">Also the only one (besides the Administrator) who can approve payroll runs.</span><?php endif; ?></label>
    <?php endforeach; ?>
    <div class="form-actions"><button class="btn btn--primary" type="submit">Save approvers</button></div>
  </form>
  <section class="panel"><h2>Approvers taken from the records</h2>
    <dl class="facts">
      <div><dt>Immediate supervisor</dt><dd>Each employee's <strong>Supervisor</strong> (employee record). <?= $noSup ? '<span class="neg">' . $noSup . ' active employee(s) have none.</span>' : 'Every employee has one.' ?></dd></div>
      <div><dt>Department head</dt><dd>The <strong>Head</strong> of the employee's department (Departments). <?= $noHead ? '<span class="neg">' . count($noHead) . ' department(s) have no head.</span>' : 'Every department has one.' ?></dd></div>
    </dl>
    <h3 class="mt-3">Which chain uses which approver</h3>
    <div class="table-wrap"><table class="data"><thead><tr><th scope="col">Request</th><th scope="col">Approval chain</th></tr></thead><tbody>
      <?php foreach (WORKFLOW_DEFAULTS as $type => [$name, $steps]): ?><tr><td><?= e($name) ?></td><td class="small"><?= e(implode(' → ', array_map(fn ($s) => step_label(['approver_type' => $s[0], 'role_name' => $s[1], 'assigned_to' => null, 'user_name' => null]), $steps))) ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
  </section>
</div>
<?php endif;
layout_end();
