<?php
/**
 * medical.php — Medical examinations (table medical_exams): pre-employment, annual physical exam, drug test, fit-to-work, X-ray.
 *   (no params)   due / overdue (next due date) and recent exams · ?employee=ID history + add · ?file=ID result document · ?mine=1 own
 * Health data is sensitive: medical.manage (HR) only; findings are encrypted; every view of a record is audited.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/talent_lib.php';

$user = require_login();
ensure_permissions();
talent_schema();
$uid = (int) $user['id'];
$manage = user_can('medical.manage');
$me = my_employee_id();
header('Cache-Control: private, no-store');

if ($fid = get_id('file')) {
    $m = db_row('SELECT * FROM medical_exams WHERE id = ? AND ' . company_filter('company_id'), [$fid]);
    if (!$m || !$m['document_path'] || (!$manage && (int) $m['employee_id'] !== $me)) { not_found('file'); }
    audit((int) $m['company_id'], $uid, 'medical_exams', $fid, 'document_viewed', []);
    hrx_send_file($m['document_path'], 'medical-' . $fid . '.' . pathinfo($m['document_path'], PATHINFO_EXTENSION));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect('medical.php'); }
    if (!$manage) require_permission('medical.manage');
    $eid = post_id('employee_id') ?? 0;
    $emp = hrx_employee($eid);
    if (!$emp) { flash('bad', 'Employee not found.'); redirect('medical.php'); }
    $type = (string) ($_POST['exam_type'] ?? '');
    $res = (string) ($_POST['result'] ?? 'pending');
    $date = valid_date($_POST['exam_date'] ?? '');
    $next = ($_POST['next_due_date'] ?? '') !== '' ? valid_date($_POST['next_due_date']) : ($type === 'annual' && $date ? date('Y-m-d', strtotime("$date +1 year")) : null);
    if (!isset(MEDICAL_TYPES[$type]) || !isset(MEDICAL_RESULTS[$res]) || !$date || $date > date('Y-m-d')) { flash('bad', 'Choose the type, a valid exam date (not in the future) and the result.'); redirect('medical.php?employee=' . $eid); }
    $moved = [];
    try { $files = hrx_save_files('doc', 'medical/' . $eid, $moved, 1); }
    catch (InvalidArgumentException $ex) { flash('bad', $ex->getMessage()); redirect('medical.php?employee=' . $eid); }
    $findings = trim(limit_text((string) ($_POST['findings'] ?? ''), 4000));
    db_exec('INSERT INTO medical_exams (company_id, employee_id, exam_type, exam_date, clinic, result, findings, next_due_date, document_path, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [(int) $emp['company_id'], $eid, $type, $date, post_str('clinic', 200) ?: null, $res, $findings !== '' ? enc_value($findings) : null, $next, $files[0][0] ?? null, $uid]);
    audit((int) $emp['company_id'], $uid, 'medical_exams', (int) db()->insert_id, 'recorded', ['type' => $type, 'result' => $res]);
    flash('ok', MEDICAL_TYPES[$type] . ' recorded.');
    redirect('medical.php?employee=' . $eid);
}

$eid = !empty($_GET['mine']) ? $me : (int) ($_GET['employee'] ?? 0);
if ($eid) {
    if (!$manage && $eid !== $me) require_permission('medical.manage');
    $emp = hrx_employee($eid);
    if (!$emp) { flash('bad', 'Employee not found.'); redirect($manage ? 'medical.php' : home_page()); }
    audit((int) $emp['company_id'], $uid, 'medical_exams', $eid, 'history_viewed', []);
    $rows = db_rows('SELECT m.*, u.name AS by_name FROM medical_exams m LEFT JOIN users u ON u.id = m.created_by WHERE m.employee_id = ? ORDER BY m.exam_date DESC, m.id DESC', [$eid]);
    layout_start($eid === $me ? 'My medical records' : 'Medical · ' . $emp['first_name'] . ' ' . $emp['last_name'], $eid === $me && !$manage ? 'my_medical' : 'medical');
    ?>
    <div class="er-banner" role="note"><?= icon('shield') ?><span><strong>Confidential health information.</strong> Visible only to HR and the employee. Access is logged.</span></div>
    <section class="page-head"><div><?php if ($manage): ?><p class="crumbs"><a href="medical.php">Medical examinations</a> / <?= e($emp['last_name'] . ', ' . $emp['first_name']) ?></p><?php endif; ?>
      <h1><?= e($emp['first_name'] . ' ' . $emp['last_name']) ?></h1><p class="muted"><?= e($emp['employee_no']) ?> · <?= e($emp['position'] ?? '') ?></p></div></section>
    <div class="grid gap-5 xl:grid-cols-<?= $manage ? '3' : '1' ?>">
      <section class="panel<?= $manage ? ' xl:col-span-2' : '' ?>"><h2>Examinations</h2>
        <?php if (!$rows): ?><p class="empty">No medical examinations recorded.</p><?php else: ?><div class="table-wrap"><table class="data"><thead><tr><th scope="col">Examination</th><th scope="col">Date</th><th scope="col">Result</th><th scope="col">Next due</th><th scope="col">Findings</th><th scope="col">Document</th></tr></thead><tbody>
          <?php foreach ($rows as $m): ?><tr><td><?= e(MEDICAL_TYPES[$m['exam_type']] ?? $m['exam_type']) ?><span class="emp-no"><?= e((string) $m['clinic']) ?></span></td><td><?= e(fmt_date($m['exam_date'])) ?></td>
            <td><?= hrx_chip(MEDICAL_RESULTS, $m['result']) ?></td><td class="<?= $m['next_due_date'] && $m['next_due_date'] < date('Y-m-d') ? 'neg' : '' ?>"><?= $m['next_due_date'] ? e(fmt_date($m['next_due_date'])) : '—' ?></td>
            <td class="small wrap"><?= e(dec_value($m['findings'])) ?: '—' ?></td><td><?= $m['document_path'] ? '<a href="medical.php?file=' . (int) $m['id'] . '" target="_blank" rel="noopener">View</a>' : '—' ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
      <?php if ($manage): ?><form method="post" action="medical.php" enctype="multipart/form-data" class="panel emp-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="employee_id" value="<?= $eid ?>">
        <h2>Record an examination</h2>
        <label class="field"><span class="field__label">Type</span><select class="input" name="exam_type"><?= ui_options(MEDICAL_TYPES, 'annual') ?></select></label>
        <div class="form-grid"><label class="field"><span class="field__label">Exam date</span><input class="input" type="date" name="exam_date" max="<?= date('Y-m-d') ?>" required></label>
          <label class="field"><span class="field__label">Result</span><select class="input" name="result"><?= ui_options(array_map(fn ($r) => $r[0], MEDICAL_RESULTS), 'fit') ?></select></label></div>
        <label class="field"><span class="field__label">Clinic</span><input class="input" name="clinic" maxlength="200"></label>
        <label class="field"><span class="field__label">Next due</span><input class="input" type="date" name="next_due_date"><span class="field__hint">Blank for an annual exam = one year after the exam.</span></label>
        <label class="field"><span class="field__label">Findings (encrypted)</span><textarea class="input" name="findings" rows="3" maxlength="4000"></textarea></label>
        <label class="field"><span class="field__label">Result document</span><input class="input" type="file" name="doc[]" accept="application/pdf,image/jpeg,image/png"></label>
        <button class="btn btn--primary btn--sm" type="submit">Save</button></form><?php endif; ?>
    </div>
    <?php
    layout_end();
    exit;
}
if (!$manage) { if ($me) redirect('medical.php?mine=1'); require_permission('medical.manage'); }

// Latest exam per employee and type; due = next due date within 30 days or past; never examined = no annual exam on record
$due = db_rows("SELECT m.*, e.first_name, e.last_name, e.employee_no FROM medical_exams m JOIN employees e ON e.id = m.employee_id
                WHERE m.id IN (SELECT MAX(x.id) FROM medical_exams x GROUP BY x.employee_id, x.exam_type) AND m.next_due_date IS NOT NULL AND m.next_due_date <= CURDATE() + INTERVAL 30 DAY
                  AND e.employment_status IN ('active','on_leave') AND " . company_filter('m.company_id') . ' ORDER BY m.next_due_date');
$never = db_rows("SELECT e.id, e.first_name, e.last_name, e.employee_no, e.date_hired FROM employees e WHERE e.deleted_at IS NULL AND e.employment_status IN ('active','on_leave') AND e.date_hired <= CURDATE() - INTERVAL 1 YEAR
                  AND NOT EXISTS (SELECT 1 FROM medical_exams m WHERE m.employee_id = e.id AND m.exam_type = 'annual') AND " . company_filter('e.company_id') . ' ORDER BY e.last_name');
$recent = db_rows('SELECT m.*, e.first_name, e.last_name, e.employee_no FROM medical_exams m JOIN employees e ON e.id = m.employee_id WHERE ' . company_filter('m.company_id') . ' ORDER BY m.created_at DESC LIMIT 20');
layout_start('Medical examinations', 'medical');
?>
<section class="page-head"><div><h1>Medical examinations</h1><p class="muted">Pre-employment, annual physical examination, drug tests and fit-to-work, with due dates.</p></div>
  <form method="get" action="medical.php" class="filters"><select class="input" name="employee" aria-label="Open an employee" onchange="this.form.submit()"><?= ui_options(hrx_emp_options(hrx_employees()), '', 'Open employee…') ?></select></form></section>
<div class="kpis kpis--cards"><div class="kpi kpi--bad"><span class="kpi__label">Due in 30 days or overdue</span><span class="kpi__value"><?= count($due) ?></span></div>
  <div class="kpi kpi--warn"><span class="kpi__label">No annual exam on record (1+ year of service)</span><span class="kpi__value"><?= count($never) ?></span></div></div>
<div class="grid gap-5 xl:grid-cols-2">
  <section class="panel"><h2>Due / overdue</h2><?php if (!$due): ?><p class="empty">None.</p><?php else: ?><ul class="line-list"><?php foreach ($due as $m): ?>
    <li><a href="medical.php?employee=<?= (int) $m['employee_id'] ?>"><strong><?= e($m['last_name'] . ', ' . $m['first_name']) ?></strong></a> · <?= e(MEDICAL_TYPES[$m['exam_type']] ?? '') ?> <span class="<?= $m['next_due_date'] < date('Y-m-d') ? 'neg' : 'muted' ?> small">due <?= e(fmt_date($m['next_due_date'])) ?></span></li><?php endforeach; ?></ul><?php endif; ?></section>
  <section class="panel"><h2>No annual exam on record</h2><?php if (!$never): ?><p class="empty">None.</p><?php else: ?><ul class="line-list"><?php foreach ($never as $n): ?>
    <li><a href="medical.php?employee=<?= (int) $n['id'] ?>"><strong><?= e($n['last_name'] . ', ' . $n['first_name']) ?></strong></a> <span class="muted small">hired <?= e(fmt_date($n['date_hired'])) ?></span></li><?php endforeach; ?></ul><?php endif; ?></section>
</div>
<section class="panel"><h2>Recently recorded</h2><?php if (!$recent): ?><p class="empty">None yet.</p><?php else: ?><ul class="line-list"><?php foreach ($recent as $m): ?>
  <li><a href="medical.php?employee=<?= (int) $m['employee_id'] ?>"><?= e($m['last_name'] . ', ' . $m['first_name']) ?></a> · <?= e(MEDICAL_TYPES[$m['exam_type']] ?? '') ?> · <?= e(fmt_date($m['exam_date'])) ?> <?= hrx_chip(MEDICAL_RESULTS, $m['result']) ?></li><?php endforeach; ?></ul><?php endif; ?></section>
<?php layout_end();
