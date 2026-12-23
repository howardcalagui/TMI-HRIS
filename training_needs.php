<?php
/**
 * training_needs.php — Training needs (table training_needs) and "My trainings".
 *   (no params)   needs: identified skill gap · required training · priority · target date · completion status
 *   ?edit=ID / ?new=1   form · "Schedule" creates the training record (employee_trainings) and links it
 *   ?mine=1       the signed-in employee's trainings, certificates and needs
 * A need linked to a training record completes itself when that training is completed.
 * Who: trainings.manage (everyone) · performance.review (needs of one's team).
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/hrx_lib.php';

$user = require_login();
ensure_permissions();
hrx_schema();
$uid = (int) $user['id'];
$all = user_can('trainings.manage');
$teamIds = (!$all && user_can('performance.review')) ? array_map('intval', team_employee_ids($user)) : [];

// Needs whose training record is completed are completed
db_exec("UPDATE training_needs n JOIN employee_trainings et ON et.id = n.employee_training_id SET n.status = 'completed'
         WHERE n.status IN ('open','scheduled') AND et.status = 'completed'");

function tn_scope_ok(int $employeeId, bool $all, array $teamIds): bool
{
    return $all || in_array($employeeId, $teamIds, true);
}

function tn_find(int $id): ?array
{
    return db_row('SELECT n.*, e.first_name, e.last_name, e.employee_no, e.company_id, t.title AS training_title FROM training_needs n JOIN employees e ON e.id = n.employee_id
                   LEFT JOIN trainings t ON t.id = n.training_id WHERE n.id = ? AND ' . company_filter('e.company_id'), [$id]);
}

// ------------------------------------------------------------------ my trainings
if (!empty($_GET['mine'])) {
    $me = my_employee_id();
    $recs = $me ? db_rows('SELECT et.*, t.title, t.provider, t.is_mandatory FROM employee_trainings et JOIN trainings t ON t.id = et.training_id WHERE et.employee_id = ? ORDER BY COALESCE(et.date_from, et.created_at) DESC', [$me]) : [];
    $needs = $me ? db_rows('SELECT n.*, t.title AS training_title FROM training_needs n LEFT JOIN trainings t ON t.id = n.training_id WHERE n.employee_id = ? AND n.status <> \'cancelled\' ORDER BY FIELD(n.status, \'open\', \'scheduled\', \'completed\'), n.target_date', [$me]) : [];
    $hours = array_sum(array_map(fn ($r) => $r['status'] === 'completed' ? (float) $r['duration_hours'] : 0, $recs));
    layout_start('My trainings', 'my_trainings');
    ?>
    <section class="page-head"><div><h1>My trainings</h1><p class="muted">Trainings you attended or are scheduled for, your certificates, and the development needs agreed with your supervisor.</p></div></section>
    <div class="kpis kpis--cards"><div class="kpi kpi--info"><span class="kpi__label">Completed trainings</span><span class="kpi__value"><?= count(array_filter($recs, fn ($r) => $r['status'] === 'completed')) ?></span></div>
      <div class="kpi"><span class="kpi__label">Training hours</span><span class="kpi__value"><?= e(rtrim(rtrim(number_format($hours, 1), '0'), '.')) ?></span></div>
      <div class="kpi kpi--warn"><span class="kpi__label">Open needs</span><span class="kpi__value"><?= count(array_filter($needs, fn ($n) => $n['status'] !== 'completed')) ?></span></div></div>
    <section class="panel"><h2>Training records</h2>
      <?php if (!$recs): ?><p class="empty">No trainings yet.</p><?php else: ?><div class="table-wrap"><table class="data"><thead><tr><th scope="col">Training</th><th scope="col">Date</th><th scope="col" class="num">Hours</th><th scope="col">Certificate</th><th scope="col">Expires</th><th scope="col">Status</th></tr></thead><tbody>
        <?php foreach ($recs as $r): $exp = $r['expiry_date']; ?><tr><td><span class="emp-name"><?= e($r['title']) ?></span><span class="emp-no"><?= e((string) $r['provider']) ?><?= (int) $r['is_mandatory'] ? ' · mandatory' : '' ?></span></td>
          <td class="nowrap"><?= $r['date_from'] ? e(fmt_date($r['date_from'])) : '—' ?></td><td class="num"><?= $r['duration_hours'] !== null ? e(rtrim(rtrim((string) $r['duration_hours'], '0'), '.')) : '—' ?></td>
          <td><?= $r['certificate_document_id'] ? '<a href="private_file.php?doc=' . (int) $r['certificate_document_id'] . '" target="_blank" rel="noopener">View</a>' : '—' ?></td>
          <td class="<?= $exp && $exp <= date('Y-m-d', strtotime('+60 day')) ? 'neg' : '' ?>"><?= $exp ? e(fmt_date($exp)) : '—' ?></td><td><?= e(ucfirst($r['status'])) ?></td></tr><?php endforeach; ?>
      </tbody></table></div><?php endif; ?></section>
    <section class="panel"><h2>Development needs</h2>
      <?php if (!$needs): ?><p class="empty">None recorded.</p><?php else: ?><ul class="line-list"><?php foreach ($needs as $n): ?>
        <li><strong><?= e($n['skill_gap']) ?></strong> <?= hrx_chip(NEED_STATUS, $n['status']) ?><br><span class="muted small"><?= e($n['training_title'] ?? 'Training to be decided') ?><?= $n['target_date'] ? ' · by ' . e(fmt_date($n['target_date'])) : '' ?></span></li>
      <?php endforeach; ?></ul><?php endif; ?></section>
    <?php
    layout_end();
    exit;
}
if (!$all && !$teamIds) require_permission('trainings.manage');

// ------------------------------------------------------------------ POST
$err = [];
$form = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect('training_needs.php'); }
    $op = (string) ($_POST['op'] ?? '');
    $id = post_id('id');
    $row = $id ? tn_find($id) : null;
    if ($id && (!$row || !tn_scope_ok((int) $row['employee_id'], $all, $teamIds))) { flash('bad', 'Training need not found.'); redirect('training_needs.php'); }

    if ($op === 'save') {
        $form = ['employee_id' => post_id('employee_id'), 'skill_gap' => trim(limit_text((string) ($_POST['skill_gap'] ?? ''), 2000)), 'training_id' => post_id('training_id'),
                 'priority' => (string) ($_POST['priority'] ?? 'medium'), 'target_date' => (string) ($_POST['target_date'] ?? ''), 'status' => (string) ($_POST['status'] ?? 'open'),
                 'remarks' => trim(limit_text((string) ($_POST['remarks'] ?? ''), 1000))];
        $emp = $form['employee_id'] ? hrx_employee($form['employee_id']) : null;
        if (!$emp || !tn_scope_ok((int) $emp['id'], $all, $teamIds)) $err['employee_id'] = 'Select an employee.';
        if ($form['skill_gap'] === '') $err['skill_gap'] = 'Describe the skill gap.';
        if ($form['training_id'] && $emp && !db_value('SELECT 1 FROM trainings WHERE id = ? AND company_id = ?', [$form['training_id'], (int) $emp['company_id']])) $err['training_id'] = 'Select a training from the catalog.';
        if (!isset(NEED_PRIORITY[$form['priority']])) $form['priority'] = 'medium';
        if (!isset(NEED_STATUS[$form['status']])) $form['status'] = 'open';
        $td = $form['target_date'] !== '' ? valid_date($form['target_date']) : null;
        if ($form['target_date'] !== '' && !$td) $err['target_date'] = 'Enter a valid date.';
        if (!$err) {
            $vals = [(int) $emp['id'], $form['skill_gap'], $form['training_id'], $form['priority'], $td, $form['status'], $form['remarks'] ?: null];
            if ($row) db_exec('UPDATE training_needs SET employee_id = ?, skill_gap = ?, training_id = ?, priority = ?, target_date = ?, status = ?, remarks = ? WHERE id = ?', array_merge($vals, [$id]));
            else { db_exec('INSERT INTO training_needs (employee_id, skill_gap, training_id, priority, target_date, status, remarks, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', array_merge($vals, [$uid])); $id = (int) db()->insert_id; }
            audit((int) $emp['company_id'], $uid, 'training_needs', $id, $row ? 'updated' : 'created', ['priority' => $form['priority'], 'status' => $form['status']]);
            flash('ok', 'Training need saved.');
            redirect('training_needs.php');
        }
    }
    if ($op === 'schedule' && $row) {
        if (!$all) require_permission('trainings.manage');
        $date = valid_date($_POST['date_from'] ?? '');
        if (!$row['training_id'] || !$date) { flash('bad', 'Choose the required training on the need, and the date.'); redirect('training_needs.php?edit=' . $id); }
        db_exec("INSERT INTO employee_trainings (training_id, employee_id, date_from, date_to, status) VALUES (?, ?, ?, ?, 'planned')", [(int) $row['training_id'], (int) $row['employee_id'], $date, $date]);
        $etid = (int) db()->insert_id;
        db_exec("UPDATE training_needs SET status = 'scheduled', employee_training_id = ? WHERE id = ?", [$etid, $id]);
        audit((int) $row['company_id'], $uid, 'training_needs', $id, 'scheduled', ['employee_training_id' => $etid, 'date' => $date]);
        if ($u = user_of_employee((int) $row['employee_id'])) notify_user($u, (int) $row['company_id'], 'training', 'Training scheduled: ' . $row['training_title'], 'On ' . date('M j, Y', strtotime($date)) . '.', 'training_needs.php?mine=1', 'tn_sched:' . $id);
        flash('ok', 'Training scheduled. Complete the record in Trainings after it is held; the need then completes itself.');
        redirect('training_needs.php');
    }
    if (!$err) redirect('training_needs.php');
}

$emps = hrx_employees($all ? null : $teamIds);
$courses = [];
foreach (db_rows('SELECT id, title, is_mandatory FROM trainings WHERE ' . company_filter('company_id') . ' ORDER BY title') as $c) $courses[(int) $c['id']] = $c['title'] . ((int) $c['is_mandatory'] ? ' (mandatory)' : '');
$editRow = ($e = get_id('edit')) ? tn_find($e) : null;
if ($editRow && !tn_scope_ok((int) $editRow['employee_id'], $all, $teamIds)) $editRow = null;
$showForm = $editRow || !empty($_GET['new']) || $form;

$status = isset(NEED_STATUS[$_GET['status'] ?? '']) ? $_GET['status'] : '';
$w = [company_filter('e.company_id')]; $p = [];
if (!$all) { $w[] = 'n.employee_id IN (' . db_in(count($teamIds)) . ')'; $p = array_merge($p, $teamIds); }
if ($status) { $w[] = 'n.status = ?'; $p[] = $status; } else { $w[] = "n.status IN ('open','scheduled')"; }
$rows = db_rows('SELECT n.*, e.first_name, e.last_name, e.employee_no, t.title AS training_title, et.date_from AS sched_date FROM training_needs n JOIN employees e ON e.id = n.employee_id
                 LEFT JOIN trainings t ON t.id = n.training_id LEFT JOIN employee_trainings et ON et.id = n.employee_training_id
                 WHERE ' . implode(' AND ', $w) . " ORDER BY FIELD(n.priority, 'high', 'medium', 'low'), n.target_date IS NULL, n.target_date", $p);
$overdue = count(array_filter($rows, fn ($r) => in_array($r['status'], ['open', 'scheduled'], true) && $r['target_date'] && $r['target_date'] < date('Y-m-d')));
layout_start('Training needs', 'training_needs');
?>
<section class="page-head"><div><h1>Training needs</h1><p class="muted">Skill gaps found in reviews or by supervisors, the training that closes them, and their progress.</p></div>
  <div class="page-actions"><a class="btn btn--primary" href="training_needs.php?new=1#tnForm" data-no-icon><?= icon('plus') ?>Add a need</a><?php if ($all): ?><a class="btn btn--ghost" href="trainings.php?tab=compliance">Training alerts</a><?php endif; ?></div></section>
<div class="kpis kpis--cards dl-kpis">
  <a class="kpi kpi--warn" href="training_needs.php?status=open"><span class="kpi__label">Open</span><span class="kpi__value"><?= (int) db_value("SELECT COUNT(*) FROM training_needs n JOIN employees e ON e.id = n.employee_id WHERE n.status = 'open' AND " . company_filter('e.company_id')) ?></span></a>
  <a class="kpi kpi--info" href="training_needs.php?status=scheduled"><span class="kpi__label">Scheduled</span><span class="kpi__value"><?= (int) db_value("SELECT COUNT(*) FROM training_needs n JOIN employees e ON e.id = n.employee_id WHERE n.status = 'scheduled' AND " . company_filter('e.company_id')) ?></span></a>
  <div class="kpi kpi--bad"><span class="kpi__label">Past target date</span><span class="kpi__value"><?= $overdue ?></span></div>
  <a class="kpi kpi--violet" href="training_needs.php?status=completed"><span class="kpi__label">Completed</span><span class="kpi__value"><?= (int) db_value("SELECT COUNT(*) FROM training_needs n JOIN employees e ON e.id = n.employee_id WHERE n.status = 'completed' AND " . company_filter('e.company_id')) ?></span></a>
</div>
<div class="grid gap-5 xl:grid-cols-<?= $showForm ? '5' : '1' ?>">
  <section class="panel<?= $showForm ? ' xl:col-span-3' : '' ?>">
    <div class="panel__head"><h2><?= $status ? e(NEED_STATUS[$status][0]) : 'Open and scheduled' ?></h2>
      <form method="get" action="training_needs.php" class="filters"><select class="input" name="status" aria-label="Status" onchange="this.form.submit()"><?= ui_options(array_map(fn ($s) => $s[0], NEED_STATUS), $status, 'Open and scheduled') ?></select></form></div>
    <?php if (!$rows): ?><p class="empty">No training needs here.</p><?php else: ?>
    <div class="table-wrap"><table class="data" data-datatable data-order='[]'>
      <thead><tr><th scope="col">Employee</th><th scope="col">Identified skill gap</th><th scope="col">Required training</th><th scope="col">Priority</th><th scope="col">Target date</th><th scope="col">Status</th><th scope="col" class="no-sort"><span class="visually-hidden">Actions</span></th></tr></thead>
      <tbody><?php foreach ($rows as $r): $late = in_array($r['status'], ['open', 'scheduled'], true) && $r['target_date'] && $r['target_date'] < date('Y-m-d'); ?>
        <tr><td><span class="emp-name"><?= e($r['last_name'] . ', ' . $r['first_name']) ?></span><span class="emp-no"><?= e($r['employee_no']) ?></span></td>
          <td class="small"><?= e(limit_text($r['skill_gap'], 160)) ?></td><td><?= e($r['training_title'] ?? '—') ?><?= $r['sched_date'] ? '<span class="emp-no">on ' . e(fmt_date($r['sched_date'])) . '</span>' : '' ?></td>
          <td data-order="<?= ['high' => 0, 'medium' => 1, 'low' => 2][$r['priority']] ?? 3 ?>"><?= hrx_chip(NEED_PRIORITY, $r['priority']) ?></td>
          <td data-order="<?= e((string) $r['target_date']) ?>" class="<?= $late ? 'neg' : '' ?>"><?= $r['target_date'] ? e(fmt_date($r['target_date'])) : '—' ?><?= $late ? '<span class="emp-no neg">overdue</span>' : '' ?></td>
          <td><?= hrx_chip(NEED_STATUS, $r['status']) ?></td><td class="actions"><a class="btn btn--ghost btn--sm" href="training_needs.php?edit=<?= (int) $r['id'] ?>#tnForm">Edit</a></td></tr>
      <?php endforeach; ?></tbody></table></div><?php endif; ?>
  </section>
  <?php if ($showForm):
      $v = $form ?? ($editRow ?? ['employee_id' => get_id('employee'), 'skill_gap' => '', 'training_id' => '', 'priority' => 'medium', 'target_date' => date('Y-m-d', strtotime('+3 months')), 'status' => 'open', 'remarks' => '']); ?>
  <div class="grid gap-5 content-start xl:col-span-2">
    <form method="post" action="training_needs.php" class="emp-form" id="tnForm" novalidate>
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="save"><?php if ($editRow): ?><input type="hidden" name="id" value="<?= (int) $editRow['id'] ?>"><?php endif; ?>
      <fieldset class="panel form-section"><legend><?= $editRow ? 'Edit training need' : 'New training need' ?></legend>
        <label class="field"><span class="field__label">Employee</span><select class="input" name="employee_id"<?= ui_aria($err, 'employee_id') ?>><?= ui_options(hrx_emp_options($emps), $v['employee_id'] ?? '', 'Select an employee') ?></select><?= ui_err($err, 'employee_id') ?></label>
        <label class="field"><span class="field__label">Identified skill gap</span><textarea class="input" name="skill_gap" rows="3" maxlength="2000"<?= ui_aria($err, 'skill_gap') ?>><?= e((string) $v['skill_gap']) ?></textarea><?= ui_err($err, 'skill_gap') ?></label>
        <label class="field"><span class="field__label">Required training</span><select class="input" name="training_id"<?= ui_aria($err, 'training_id') ?>><?= ui_options($courses, $v['training_id'] ?? '', 'To be decided') ?></select>
          <?php if ($all): ?><span class="field__hint"><a href="trainings.php?tab=catalog">Training catalog</a></span><?php endif; ?><?= ui_err($err, 'training_id') ?></label>
        <div class="form-grid">
          <label class="field"><span class="field__label">Priority</span><select class="input" name="priority"><?= ui_options(array_map(fn ($s) => $s[0], NEED_PRIORITY), $v['priority']) ?></select></label>
          <label class="field"><span class="field__label">Target date</span><input class="input" type="date" name="target_date" value="<?= e((string) $v['target_date']) ?>"<?= ui_aria($err, 'target_date') ?>><?= ui_err($err, 'target_date') ?></label>
          <label class="field"><span class="field__label">Completion status</span><select class="input" name="status"><?= ui_options(array_map(fn ($s) => $s[0], NEED_STATUS), $v['status']) ?></select></label>
        </div>
        <label class="field"><span class="field__label">Remarks</span><input class="input" name="remarks" maxlength="1000" value="<?= e((string) $v['remarks']) ?>"></label>
      </fieldset>
      <div class="form-actions"><a class="btn btn--ghost" href="training_needs.php">Cancel</a><button class="btn btn--primary" type="submit">Save</button></div>
    </form>
    <?php if ($editRow && $all && $editRow['status'] === 'open' && $editRow['training_id']): ?>
      <form method="post" action="training_needs.php" class="panel emp-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="schedule"><input type="hidden" name="id" value="<?= (int) $editRow['id'] ?>">
        <h2>Schedule the training</h2><p class="muted small">Creates a planned training record for <?= e($editRow['first_name']) ?> (<?= e((string) $editRow['training_title']) ?>).</p>
        <label class="field"><span class="field__label">Date</span><input class="input" type="date" name="date_from" required value="<?= e($editRow['target_date'] ?? date('Y-m-d')) ?>"></label>
        <button class="btn btn--primary btn--sm" type="submit" data-no-icon><?= icon('calendar-plus') ?>Schedule</button></form>
    <?php endif; ?>
  </div>
  <?php endif; ?>
</div>
<?php layout_end();
