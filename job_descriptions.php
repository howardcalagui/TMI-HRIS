<?php
/**
 * job_descriptions.php — Job Description Management.
 *   (no params)                  all positions with their current JD, open drafts and acknowledgment progress
 *   ?tab=positions | grades      positions (title, code, department, reports to, salary grade) and salary grades
 *   ?id=7                        one JD version: actions, version history, acknowledgments; &print=1 print layout
 *   ?action=new&position=3       create the first JD of a position · ?action=edit&id=7 edit a draft
 *   ?action=compare&a=5&b=7      compare two versions
 *   ?mine=1                      the signed-in employee's own JD (read and acknowledge)
 *   ?employee=12                 the current JD of that employee's position, with their acknowledgment
 * Permissions: jd.manage (create, edit, submit, new version, archive, positions, grades), jd.approve (approve / return).
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/jd_lib.php';

$user = require_login();
ensure_permissions();
jd_columns();
$db = db();
$uid = (int) $user['id'];
$canManage = user_can('jd.manage');
$canApprove = user_can('jd.approve');
$canView = $canManage || $canApprove || user_can('employees.view');
$myEmp = (int) ($user['employee_id'] ?? 0);

/** Reads the JD form. */
function jd_read_form(): array
{
    $v = ['schedule' => post_str('schedule', 150), 'change_notes' => trim(limit_text((string) ($_POST['change_notes'] ?? ''), 2000))];
    foreach (array_keys(JD_SECTIONS) as $c) $v[$c] = trim(limit_text(str_replace("\r\n", "\n", (string) ($_POST[$c] ?? '')), 20000));
    return $v;
}

// ------------------------------------------------------------------ POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect('job_descriptions.php'); }
    $op = (string) ($_POST['op'] ?? '');

    // ---- employee acknowledgment
    if ($op === 'ack') {
        $jd = jd_find(post_id('id') ?? 0);
        $emp = $myEmp ? db_row('SELECT id, position_id, company_id FROM employees WHERE id = ?', [$myEmp]) : null;
        if (!$jd || !$emp || $jd['status'] !== 'approved' || (int) $emp['position_id'] !== (int) $jd['position_id']) { flash('bad', 'This job description is not yours to acknowledge.'); redirect('job_descriptions.php?mine=1'); }
        db_exec('INSERT IGNORE INTO jd_acknowledgments (job_description_id, employee_id) VALUES (?, ?)', [(int) $jd['id'], $myEmp]);
        audit((int) $jd['company_id'], $uid, 'jd_acknowledgments', (int) $jd['id'], 'jd_acknowledged', ['version' => (int) $jd['version_no']]);
        flash('ok', 'Thank you. Your acknowledgment of the job description was recorded.');
        redirect('job_descriptions.php?mine=1');
    }

    // ---- positions and salary grades
    if (in_array($op, ['position_save', 'position_toggle', 'grade_save', 'grade_delete'], true)) {
        if (!$canManage) { flash('bad', 'You may not change positions.'); redirect('job_descriptions.php'); }
        $cid = (int) ($_POST['company_id'] ?? 0);
        if (!in_array($cid, allowed_company_ids(), true)) { flash('bad', 'Select a company.'); redirect('job_descriptions.php?tab=positions'); }
        if ($op === 'position_toggle') {
            $id = post_id('id') ?? 0;
            $n = db_exec('UPDATE positions SET is_active = 1 - is_active WHERE id = ? AND company_id = ?', [$id, $cid]);
            if ($n) audit($cid, $uid, 'positions', $id, 'active_toggled', []);
            redirect('job_descriptions.php?tab=positions');
        }
        if ($op === 'grade_delete') {
            $id = post_id('id') ?? 0;
            if ((int) db_value('SELECT COUNT(*) FROM positions WHERE salary_grade_id = ?', [$id]) || (int) db_value('SELECT COUNT(*) FROM employee_compensations WHERE salary_grade_id = ?', [$id])) {
                flash('bad', 'This salary grade is in use, so it cannot be deleted.');
            } else {
                db_exec('DELETE FROM salary_grades WHERE id = ? AND company_id = ?', [$id, $cid]);
                audit($cid, $uid, 'salary_grades', $id, 'deleted', []);
                flash('ok', 'Salary grade deleted.');
            }
            redirect('job_descriptions.php?tab=grades');
        }
        if ($op === 'grade_save') {
            $id = post_id('id');
            $g = ['grade' => strtoupper(post_str('grade', 20)), 'step' => (int) ($_POST['step'] ?? 1),
                  'min' => ($_POST['min_salary'] ?? '') === '' ? null : (float) $_POST['min_salary'], 'max' => ($_POST['max_salary'] ?? '') === '' ? null : (float) $_POST['max_salary']];
            $e = null;
            if (!preg_match('/^[A-Z0-9][A-Z0-9 .-]{0,19}$/', $g['grade'])) $e = 'Enter the grade, e.g. SG-11 or 5.';
            elseif ($g['step'] < 1 || $g['step'] > 50) $e = 'The step must be 1 to 50.';
            elseif (($g['min'] !== null && $g['min'] < 0) || ($g['max'] !== null && $g['max'] < 0)) $e = 'Salaries cannot be negative.';
            elseif ($g['min'] !== null && $g['max'] !== null && $g['min'] > $g['max']) $e = 'The minimum is higher than the maximum.';
            elseif (db_value('SELECT id FROM salary_grades WHERE company_id = ? AND grade = ? AND step = ? AND id <> ?', [$cid, $g['grade'], $g['step'], $id ?? 0])) $e = 'This grade and step already exist.';
            if ($e) { flash('bad', $e); redirect('job_descriptions.php?tab=grades' . ($id ? '&edit=' . $id : '')); }
            if ($id) db_exec('UPDATE salary_grades SET grade = ?, step = ?, min_salary = ?, max_salary = ? WHERE id = ? AND company_id = ?', [$g['grade'], $g['step'], $g['min'], $g['max'], $id, $cid]);
            else { db_exec('INSERT INTO salary_grades (company_id, grade, step, min_salary, max_salary) VALUES (?, ?, ?, ?, ?)', [$cid, $g['grade'], $g['step'], $g['min'], $g['max']]); $id = (int) $db->insert_id; }
            audit($cid, $uid, 'salary_grades', $id, 'saved', $g);
            flash('ok', 'Salary grade ' . $g['grade'] . ' saved.');
            redirect('job_descriptions.php?tab=grades');
        }
        // position_save
        $id = post_id('id');
        $p = ['code' => strtoupper(post_str('code', 30)), 'title' => post_str('title', 200), 'department_id' => post_id('department_id'),
              'reports_to' => post_id('reports_to_position_id'), 'grade' => post_id('salary_grade_id'),
              'level' => ($_POST['level'] ?? '') === '' ? null : (int) $_POST['level'], 'active' => isset($_POST['is_active']) ? 1 : 0];
        $e = null;
        if (!preg_match('/^[A-Z0-9][A-Z0-9_-]{0,29}$/', $p['code'])) $e = 'Enter a code of letters, numbers, - or _ (e.g. CSH).';
        elseif ($p['title'] === '') $e = 'Enter the position title.';
        elseif (db_value('SELECT id FROM positions WHERE company_id = ? AND code = ? AND id <> ?', [$cid, $p['code'], $id ?? 0])) $e = 'Another position already uses this code.';
        elseif ($p['department_id'] && !db_value("SELECT id FROM org_units WHERE id = ? AND company_id = ? AND unit_type IN ('department','section')", [$p['department_id'], $cid])) $e = 'Select a department of this company.';
        elseif ($p['grade'] && !db_value('SELECT id FROM salary_grades WHERE id = ? AND company_id = ?', [$p['grade'], $cid])) $e = 'Select a salary grade of this company.';
        elseif ($p['level'] !== null && ($p['level'] < 1 || $p['level'] > 99)) $e = 'The level must be 1 to 99.';
        elseif ($p['reports_to']) {
            if (!db_value('SELECT id FROM positions WHERE id = ? AND company_id = ?', [$p['reports_to'], $cid])) $e = 'Select a position of this company for "Reports to".';
            else {
                // no loops: walking up from "reports to" must never reach this position
                $walk = $p['reports_to']; $seen = [];
                while ($walk && !isset($seen[$walk])) {
                    if ($id && $walk === $id) { $e = 'This would make the position report to itself (a loop).'; break; }
                    $seen[$walk] = true;
                    $walk = (int) db_value('SELECT reports_to_position_id FROM positions WHERE id = ?', [$walk]);
                }
            }
        }
        if ($e) { flash('bad', $e); redirect('job_descriptions.php?tab=positions' . ($id ? '&edit=' . $id : '')); }
        if ($id) {
            db_exec('UPDATE positions SET code = ?, title = ?, department_id = ?, reports_to_position_id = ?, salary_grade_id = ?, level = ?, is_active = ? WHERE id = ? AND company_id = ?',
                    [$p['code'], $p['title'], $p['department_id'], $p['reports_to'], $p['grade'], $p['level'], $p['active'], $id, $cid]);
        } else {
            db_exec('INSERT INTO positions (company_id, code, title, department_id, reports_to_position_id, salary_grade_id, level, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    [$cid, $p['code'], $p['title'], $p['department_id'], $p['reports_to'], $p['grade'], $p['level'], $p['active']]);
            $id = (int) $db->insert_id;
        }
        audit($cid, $uid, 'positions', $id, 'saved', $p);
        flash('ok', 'Position ' . $p['title'] . ' saved.');
        redirect('job_descriptions.php?tab=positions');
    }

    // ---- JD workflow
    if (!$canManage && !$canApprove) { flash('bad', 'You may not change job descriptions.'); redirect('job_descriptions.php'); }
    if ($op === 'save' || $op === 'save_submit') {
        if (!$canManage) { flash('bad', 'You may not edit job descriptions.'); redirect('job_descriptions.php'); }
        $id = post_id('id');
        $v = jd_read_form();
        if ($id) {
            $jd = jd_find($id);
            if (!$jd || $jd['status'] !== 'draft') { flash('bad', 'Only a draft can be edited. Create a new version instead.'); redirect('job_descriptions.php' . ($jd ? '?id=' . $id : '')); }
            $pos = $jd['position'];
        } else {
            $pos = jd_position(post_id('position_id') ?? 0);
            if (!$pos) { flash('bad', 'Position not found.'); redirect('job_descriptions.php'); }
            if (db_value("SELECT id FROM job_descriptions WHERE position_id = ? AND status IN ('draft','for_approval')", [(int) $pos['id']])) {
                flash('bad', 'This position already has an open draft. Continue that one.'); redirect('job_descriptions.php');
            }
        }
        $cols = array_merge(array_keys(JD_SECTIONS), ['schedule', 'change_notes']);
        $vals = array_map(fn ($c) => $v[$c] === '' ? null : $v[$c], $cols);
        if ($id) {
            db_exec('UPDATE job_descriptions SET ' . implode(', ', array_map(fn ($c) => "$c = ?", $cols)) . ' WHERE id = ?', array_merge($vals, [$id]));
        } else {
            $ver = (int) db_value('SELECT COALESCE(MAX(version_no), 0) + 1 FROM job_descriptions WHERE position_id = ?', [(int) $pos['id']]);
            db_exec('INSERT INTO job_descriptions (company_id, position_id, version_no, status, created_by, ' . implode(', ', $cols) . ') VALUES (?, ?, ?, \'draft\', ?, ' . db_in(count($cols)) . ')',
                    array_merge([(int) $pos['cid'], (int) $pos['id'], $ver, $uid], $vals));
            $id = (int) $db->insert_id;
        }
        audit((int) $pos['cid'], $uid, 'job_descriptions', $id, 'saved', ['position' => $pos['code']]);
        if ($op === 'save_submit') $op = 'submit'; else { flash('ok', 'Draft saved.'); redirect('job_descriptions.php?id=' . $id); }
        $_POST['id'] = (string) $id;
    }

    $jd = jd_find(post_id('id') ?? 0);
    if (!$jd) { flash('bad', 'Job description not found.'); redirect('job_descriptions.php'); }
    $jid = (int) $jd['id'];
    $pos = $jd['position'];
    $back = 'job_descriptions.php?id=' . $jid;

    if ($op === 'submit') {
        if (!$canManage || $jd['status'] !== 'draft') { flash('bad', 'Only a draft can be submitted.'); redirect($back); }
        if ($miss = jd_missing($jd)) { flash('bad', 'Complete these sections before submitting: ' . implode(', ', $miss) . '.'); redirect('job_descriptions.php?action=edit&id=' . $jid); }
        db_exec("UPDATE job_descriptions SET status = 'for_approval', submitted_by = ?, submitted_at = NOW(), review_remarks = NULL WHERE id = ?", [$uid, $jid]);
        audit((int) $jd['company_id'], $uid, 'job_descriptions', $jid, 'submitted', ['version' => (int) $jd['version_no']]);
        foreach (hr_user_ids((int) $jd['company_id']) as $hu) {
            if ($hu !== $uid) notify_user($hu, (int) $jd['company_id'], 'jd_approval', 'JD for approval: ' . $pos['title'] . ' v' . (int) $jd['version_no'], 'Submitted by ' . ($user['name'] ?? 'HR') . '.', $back, 'jd_submit:' . $jid . ':' . time());
        }
        flash('ok', 'Submitted for approval.');
        redirect($back);
    }
    if ($op === 'approve' || $op === 'return') {
        if (!$canApprove || $jd['status'] !== 'for_approval') { flash('bad', 'Only a JD waiting for approval can be approved or returned.'); redirect($back); }
        if ((int) $jd['submitted_by'] === $uid && !is_super_admin()) { flash('bad', 'You submitted this version, so another approver has to approve it.'); redirect($back); }
        $remarks = trim(limit_text((string) ($_POST['remarks'] ?? ''), 1000));
        if ($op === 'return') {
            if ($remarks === '') { flash('bad', 'Write what needs to change.'); redirect($back); }
            db_exec("UPDATE job_descriptions SET status = 'draft', review_remarks = ? WHERE id = ?", [$remarks, $jid]);
            audit((int) $jd['company_id'], $uid, 'job_descriptions', $jid, 'returned', ['remarks' => $remarks]);
            if ($jd['submitted_by']) notify_user((int) $jd['submitted_by'], (int) $jd['company_id'], 'jd_returned', 'JD returned: ' . $pos['title'], $remarks, $back, 'jd_return:' . $jid . ':' . time());
            flash('ok', 'Returned to draft with your remarks.');
            redirect($back);
        }
        $db->begin_transaction();
        try {
            db_exec("UPDATE job_descriptions SET status = 'archived', archived_at = NOW(), archive_reason = ? WHERE position_id = ? AND status = 'approved' AND id <> ?",
                    ['Superseded by version ' . (int) $jd['version_no'], (int) $pos['id'], $jid]);
            db_exec("UPDATE job_descriptions SET status = 'approved', approved_by = ?, approved_at = CURDATE(), review_remarks = ? WHERE id = ?", [$uid, $remarks ?: null, $jid]);
            $db->commit();
        } catch (Throwable $ex) {
            $db->rollback();
            flash('bad', 'Not approved: ' . (DEBUG ? $ex->getMessage() : 'database error.'));
            redirect($back);
        }
        audit((int) $jd['company_id'], $uid, 'job_descriptions', $jid, 'approved', ['version' => (int) $jd['version_no']]);
        jd_notify_position($jd);
        flash('ok', 'Approved. Version ' . (int) $jd['version_no'] . ' is now the job description of ' . $pos['title'] . '; employees in this position were asked to acknowledge it.');
        redirect($back);
    }
    if ($op === 'new_version') {
        if (!$canManage) { flash('bad', 'You may not create versions.'); redirect($back); }
        if ($open = db_value("SELECT id FROM job_descriptions WHERE position_id = ? AND status IN ('draft','for_approval')", [(int) $pos['id']])) {
            flash('bad', 'This position already has an open version.'); redirect('job_descriptions.php?id=' . (int) $open);
        }
        $ver = (int) db_value('SELECT COALESCE(MAX(version_no), 0) + 1 FROM job_descriptions WHERE position_id = ?', [(int) $pos['id']]);
        $cols = array_merge(array_keys(JD_SECTIONS), ['schedule']);
        db_exec('INSERT INTO job_descriptions (company_id, position_id, version_no, status, created_by, ' . implode(', ', $cols) . ')
                 SELECT company_id, position_id, ?, \'draft\', ?, ' . implode(', ', $cols) . ' FROM job_descriptions WHERE id = ?', [$ver, $uid, $jid]);
        $new = (int) $db->insert_id;
        audit((int) $jd['company_id'], $uid, 'job_descriptions', $new, 'new_version', ['from_version' => (int) $jd['version_no'], 'version' => $ver]);
        flash('ok', 'Version ' . $ver . ' created from version ' . (int) $jd['version_no'] . '. Edit it, then submit it for approval.');
        redirect('job_descriptions.php?action=edit&id=' . $new);
    }
    if ($op === 'archive') {
        if (!$canManage || $jd['status'] === 'archived') { flash('bad', 'This version cannot be archived.'); redirect($back); }
        $reason = trim(limit_text((string) ($_POST['reason'] ?? ''), 300));
        if ($reason === '') { flash('bad', 'Give a reason for archiving.'); redirect($back); }
        db_exec("UPDATE job_descriptions SET status = 'archived', archived_at = NOW(), archive_reason = ? WHERE id = ?", [$reason, $jid]);
        audit((int) $jd['company_id'], $uid, 'job_descriptions', $jid, 'archived', ['reason' => $reason]);
        flash('ok', 'Version ' . (int) $jd['version_no'] . ' archived.' . ($jd['status'] === 'approved' ? ' The position has no current job description until a new version is approved.' : ''));
        redirect($back);
    }
    redirect($back);
}

// ------------------------------------------------------------------ employee: my JD, or HR: an employee's JD
$forEmployee = null;
if (!empty($_GET['mine']) || ($eidReq = get_id('employee'))) {
    $eid = !empty($_GET['mine']) ? $myEmp : (int) $eidReq;
    if (empty($_GET['mine']) && !$canView) require_permission('jd.manage');
    $forEmployee = $eid ? db_row('SELECT e.id, e.employee_no, e.first_name, e.last_name, e.position_id, e.company_id FROM employees e WHERE e.id = ? AND e.deleted_at IS NULL AND ' . company_filter('e.company_id'), [$eid]) : null;
    if (!$forEmployee) { flash('bad', 'Employee not found.'); redirect(home_page()); }
    $cur = $forEmployee['position_id'] ? jd_current((int) $forEmployee['position_id']) : null;
    if (!$cur) {
        layout_start('Job description', !empty($_GET['mine']) ? 'my_jd' : 'jd');
        echo '<section class="page-head"><div><h1>Job description</h1></div></section><section class="panel"><p class="empty">'
           . ($forEmployee['position_id'] ? 'The position has no approved job description yet.' : 'No position is assigned in the employee record yet.') . ' Please see HR.</p></section>';
        layout_end();
        exit;
    }
    $_GET['id'] = (string) $cur['id'];
}

// ------------------------------------------------------------------ one JD (view / print)
$action = (string) ($_GET['action'] ?? '');
if (($id = get_id('id')) && $action === '') {
    $jd = jd_find($id);
    if (!$jd) { flash('bad', 'Job description not found.'); redirect('job_descriptions.php'); }
    $pos = $jd['position'];
    $mineView = $forEmployee && (int) $forEmployee['id'] === $myEmp;
    if (!$canView && !($forEmployee && (int) $forEmployee['position_id'] === (int) $jd['position_id'] && $mineView)) require_permission('jd.manage');
    $versions = jd_versions((int) $pos['id']);
    $acks = $jd['status'] === 'approved' ? jd_ack_list((int) $pos['id'], (int) $jd['id']) : [];
    $myAck = $forEmployee ? db_value('SELECT acknowledged_at FROM jd_acknowledgments WHERE job_description_id = ? AND employee_id = ?', [(int) $jd['id'], (int) $forEmployee['id']]) : null;
    $supervises = trim((string) $jd['supervises']) !== '' ? null : jd_reporting_positions((int) $pos['id']);
    $print = !empty($_GET['print']);
    $logo = db_value('SELECT logo_path FROM companies WHERE id = ?', [(int) $jd['company_id']]);
    $latest = $versions[0] ?? null;
    $hasOpen = (bool) array_filter($versions, fn ($v) => in_array($v['status'], ['draft', 'for_approval'], true));
    layout_start('Job description · ' . $pos['title'], $mineView ? 'my_jd' : 'jd', [], $print ? 'is-print' : '');
    ?>
    <section class="page-head no-print"><div>
      <p class="crumbs"><?php if ($canView): ?><a href="job_descriptions.php">Job descriptions</a> / <?php endif; ?><?= e($pos['title']) ?></p>
      <h1><?= e($pos['title']) ?> <span class="jd-ver">v<?= (int) $jd['version_no'] ?></span> <?= jd_chip($jd['status']) ?></h1>
      <?php if ($forEmployee): ?><p class="muted"><?= e($forEmployee['first_name'] . ' ' . $forEmployee['last_name']) ?> · <?= $myAck ? 'acknowledged ' . e(fmt_date($myAck, 'M j, Y g:i A')) : '<span class="neg">not yet acknowledged</span>' ?></p><?php endif; ?></div>
      <div class="page-actions">
        <a class="btn btn--ghost" href="job_descriptions.php?id=<?= (int) $jd['id'] ?>&amp;print=1<?= $forEmployee ? '&amp;for=' . (int) $forEmployee['id'] : '' ?>" target="_blank" rel="noopener" data-no-icon><?= icon('printer') ?>Print</a>
        <?php if ($canManage && $jd['status'] === 'draft'): ?><a class="btn btn--primary" href="job_descriptions.php?action=edit&amp;id=<?= (int) $jd['id'] ?>">Edit</a><?php endif; ?>
      </div>
    </section>
    <?php if ($mineView && !$myAck && $jd['status'] === 'approved'): ?>
      <div class="note note--warn no-print"><?= icon('alert-triangle') ?><span>Please read your job description, then confirm at the bottom of the page.</span></div>
    <?php endif; ?>
    <?php if ($jd['review_remarks'] && $jd['status'] === 'draft' && $canManage): ?>
      <div class="note note--warn no-print"><?= icon('alert-triangle') ?><span><strong>Returned by the approver:</strong> <?= e($jd['review_remarks']) ?></span></div>
    <?php endif; ?>

    <div class="jd-layout">
      <article class="panel jd-doc">
        <header class="jd-doc__head">
          <?php if ($logo): ?><img class="memo__logo" src="private_file.php?logo=<?= (int) $jd['company_id'] ?>" alt="" onerror="this.remove()"><?php endif; ?>
          <div><strong class="memo__company"><?= e($pos['company_name']) ?></strong><span>Job Description</span></div>
          <dl class="jd-doc__ver"><div><dt>Version</dt><dd><?= (int) $jd['version_no'] ?></dd></div><div><dt>Approved</dt><dd><?= $jd['approved_at'] ? e(fmt_date($jd['approved_at'])) : '—' ?></dd></div></dl>
        </header>
        <h2 class="jd-doc__title"><?= e($pos['title']) ?></h2>
        <dl class="jd-facts">
          <div><dt>Position code</dt><dd class="mono"><?= e($pos['code']) ?></dd></div>
          <div><dt>Department</dt><dd><?= e($pos['dept'] ?? '—') ?></dd></div>
          <div><dt>Reports to</dt><dd><?= e($pos['reports_to'] ?? '—') ?></dd></div>
          <div><dt>Salary grade</dt><dd><?= $pos['grade'] ? e($pos['grade'] . ((int) $pos['step'] > 1 ? ' step ' . (int) $pos['step'] : '')) : '—' ?></dd></div>
          <div><dt>Schedule</dt><dd><?= e($jd['schedule'] ?: '—') ?></dd></div>
          <div><dt>Status</dt><dd><?= e(JD_STATUS[$jd['status']][0]) ?><?= $jd['archive_reason'] ? ' · ' . e($jd['archive_reason']) : '' ?></dd></div>
        </dl>
        <?php foreach (JD_GROUPS as $g => $gLabel): $cols = array_keys(array_filter(JD_SECTIONS, fn ($s) => $s[3] === $g)); if (!$cols) continue; ?>
          <section class="jd-group">
            <?php if ($g !== 'purpose'): ?><h3 class="jd-group__title"><?= e($gLabel) ?></h3><?php endif; ?>
            <?php foreach ($cols as $c): ?>
              <div class="jd-sec"><h4><?= e(JD_SECTIONS[$c][0]) ?></h4>
                <?php if ($c === 'supervises' && $supervises !== null): ?>
                  <?= $supervises ? '<ul>' . implode('', array_map(fn ($t) => '<li>' . e($t) . '</li>', $supervises)) . '</ul>' : '<p class="jd-empty">None</p>' ?>
                <?php else: ?><?= jd_html($c, $jd[$c]) ?><?php endif; ?>
              </div>
            <?php endforeach; ?>
            <?php if ($g === 'work'): ?><div class="jd-sec"><h4>Schedule</h4><?= $jd['schedule'] ? '<p>' . e($jd['schedule']) . '</p>' : '<p class="jd-empty">Not specified</p>' ?></div><?php endif; ?>
          </section>
        <?php endforeach; ?>
        <footer class="memo__sign jd-sign">
          <div><span class="memo__line"><?= e((string) $jd['created_by_name']) ?></span><span>Prepared by</span></div>
          <div><span class="memo__line"><?= $jd['approved_by_name'] ? e($jd['approved_by_name'] . ' · ' . fmt_date($jd['approved_at'])) : '' ?></span><span>Approved by / date</span></div>
          <?php $printFor = $forEmployee ?: (get_id('for') ? db_row('SELECT id, first_name, last_name FROM employees WHERE id = ? AND ' . company_filter('company_id'), [get_id('for')]) : null);
                $printAck = $printFor ? db_value('SELECT acknowledged_at FROM jd_acknowledgments WHERE job_description_id = ? AND employee_id = ?', [(int) $jd['id'], (int) $printFor['id']]) : null; ?>
          <div class="jd-sign__wide"><span class="memo__line"><?= $printAck ? 'Acknowledged electronically ' . e(fmt_date($printAck, 'M j, Y g:i A')) : '' ?></span>
            <span>Conforme: I have read and understood this job description · <?= $printFor ? e($printFor['first_name'] . ' ' . $printFor['last_name']) : 'Employee name, signature and date' ?></span></div>
        </footer>
      </article>

      <aside class="jd-side no-print">
        <?php if ($mineView && $jd['status'] === 'approved'): ?>
          <section class="panel">
            <h2>Acknowledgment</h2>
            <?php if ($myAck): ?><p class="note note--ok"><?= icon('check-circle') ?><span>You acknowledged this version on <?= e(fmt_date($myAck, 'M j, Y g:i A')) ?>.</span></p>
            <?php else: ?>
              <form method="post" action="job_descriptions.php"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="ack"><input type="hidden" name="id" value="<?= (int) $jd['id'] ?>">
                <label class="check"><input type="checkbox" required> I have read and understood my job description (version <?= (int) $jd['version_no'] ?>).</label>
                <button class="btn btn--primary btn--block mt-3" type="submit" data-no-icon><?= icon('check') ?>Acknowledge</button></form>
            <?php endif; ?>
          </section>
        <?php endif; ?>

        <?php if ($canManage || $canApprove): ?>
        <section class="panel">
          <h2>Actions</h2>
          <div class="jd-actions">
            <?php if ($jd['status'] === 'draft' && $canManage): ?>
              <a class="btn btn--ghost btn--block" href="job_descriptions.php?action=edit&amp;id=<?= (int) $jd['id'] ?>">Edit draft</a>
              <?= ui_post_button('job_descriptions.php', ['op' => 'submit', 'id' => (int) $jd['id']], 'Submit for approval', 'btn btn--primary btn--block') ?>
              <?php if ($miss = jd_missing($jd)): ?><p class="field__hint">Still missing: <?= e(implode(', ', $miss)) ?>.</p><?php endif; ?>
            <?php endif; ?>
            <?php if ($jd['status'] === 'for_approval'): ?>
              <?php if ($canApprove && ((int) $jd['submitted_by'] !== $uid || is_super_admin())): ?>
                <form method="post" action="job_descriptions.php" class="jd-approve"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="id" value="<?= (int) $jd['id'] ?>">
                  <label class="field"><span class="field__label">Remarks</span><textarea class="input" name="remarks" rows="3" maxlength="1000" placeholder="Required when returning"></textarea></label>
                  <button class="btn btn--primary btn--block" type="submit" name="op" value="approve" data-no-icon><?= icon('check') ?>Approve version <?= (int) $jd['version_no'] ?></button>
                  <button class="btn btn--ghost btn--block" type="submit" name="op" value="return" data-no-icon><?= icon('undo') ?>Return to draft</button></form>
              <?php else: ?><p class="muted small">Waiting for approval<?= $jd['submitted_by_name'] ? ' (submitted by ' . e($jd['submitted_by_name']) . ', ' . e(fmt_date($jd['submitted_at'])) . ')' : '' ?>. <?= $canApprove ? 'Another approver must approve a version you submitted.' : '' ?></p><?php endif; ?>
            <?php endif; ?>
            <?php if ($canManage && in_array($jd['status'], ['approved', 'archived'], true) && !$hasOpen && (int) $latest['id'] === (int) $jd['id']): ?>
              <?= ui_post_button('job_descriptions.php', ['op' => 'new_version', 'id' => (int) $jd['id']], 'Create version ' . ((int) $jd['version_no'] + 1), 'btn btn--primary btn--block') ?>
            <?php endif; ?>
            <?php if ($canManage && $jd['status'] !== 'archived'): ?>
              <details class="jd-archive"><summary>Archive this version</summary>
                <form method="post" action="job_descriptions.php"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="archive"><input type="hidden" name="id" value="<?= (int) $jd['id'] ?>">
                  <input class="input" name="reason" maxlength="300" placeholder="Reason, e.g. position abolished" required>
                  <button class="btn btn--danger btn--sm mt-3" type="submit" data-no-icon>Archive</button></form></details>
            <?php endif; ?>
          </div>
        </section>
        <?php endif; ?>

        <?php if ($canView): ?>
        <section class="panel">
          <h2>Version history</h2>
          <ol class="jd-versions">
            <?php foreach ($versions as $v): ?>
              <li class="<?= (int) $v['id'] === (int) $jd['id'] ? 'is-current' : '' ?>"><a href="job_descriptions.php?id=<?= (int) $v['id'] ?>"><strong>Version <?= (int) $v['version_no'] ?></strong> <?= jd_chip($v['status']) ?></a>
                <small><?= $v['approved_at'] ? 'Approved ' . e(fmt_date($v['approved_at'])) . ($v['approved_by_name'] ? ' by ' . e($v['approved_by_name']) : '') : 'Created ' . e(fmt_date($v['created_at'])) ?></small>
                <?php if ($v['change_notes']): ?><small class="jd-versions__notes"><?= e(limit_text($v['change_notes'], 160)) ?></small><?php endif; ?></li>
            <?php endforeach; ?>
          </ol>
          <?php if (count($versions) > 1): ?>
            <form method="get" action="job_descriptions.php" class="jd-compare"><input type="hidden" name="action" value="compare">
              <select class="input" name="a" aria-label="Older version"><?php foreach ($versions as $v): ?><option value="<?= (int) $v['id'] ?>"<?= (int) $v['id'] === (int) ($versions[1]['id'] ?? 0) ? ' selected' : '' ?>>v<?= (int) $v['version_no'] ?></option><?php endforeach; ?></select>
              <span>→</span>
              <select class="input" name="b" aria-label="Newer version"><?php foreach ($versions as $v): ?><option value="<?= (int) $v['id'] ?>"<?= (int) $v['id'] === (int) $versions[0]['id'] ? ' selected' : '' ?>>v<?= (int) $v['version_no'] ?></option><?php endforeach; ?></select>
              <button class="btn btn--ghost btn--sm" type="submit">Compare</button></form>
          <?php endif; ?>
        </section>
        <?php endif; ?>

        <?php if ($canView && $jd['status'] === 'approved'): $done = count(array_filter($acks, fn ($a) => $a['acknowledged_at'])); ?>
        <section class="panel">
          <h2>Acknowledgments <span class="muted small"><?= $done ?> of <?= count($acks) ?></span></h2>
          <?php if (!$acks): ?><p class="muted small">No active employee holds this position.</p><?php else: ?>
          <ul class="jd-acks">
            <?php foreach ($acks as $a): ?>
              <li><span><?= e($a['last_name'] . ', ' . $a['first_name']) ?><small><?= e($a['employee_no']) ?></small></span>
                <?= $a['acknowledged_at'] ? '<span class="chip chip--enrolled">' . e(fmt_date($a['acknowledged_at'])) . '</span>' : '<span class="chip chip--consent">Waiting</span>' ?>
                <a class="small" href="job_descriptions.php?id=<?= (int) $jd['id'] ?>&amp;print=1&amp;for=<?= (int) $a['id'] ?>" target="_blank" rel="noopener">Print</a></li>
            <?php endforeach; ?>
          </ul><?php endif; ?>
        </section>
        <?php endif; ?>
      </aside>
    </div>
    <?php if ($print): ?><script>window.addEventListener("load", () => setTimeout(() => window.print(), 300));</script><?php endif; ?>
    <?php
    layout_end();
    exit;
}

// ------------------------------------------------------------------ compare two versions
if ($action === 'compare') {
    if (!$canView) require_permission('jd.manage');
    $a = jd_find(get_id('a') ?? 0);
    $b = jd_find(get_id('b') ?? 0);
    if (!$a || !$b || (int) $a['position_id'] !== (int) $b['position_id']) { flash('bad', 'Choose two versions of the same position.'); redirect('job_descriptions.php'); }
    if ((int) $a['version_no'] > (int) $b['version_no']) [$a, $b] = [$b, $a];
    $pos = $a['position'];
    $changed = 0;
    layout_start('Compare versions · ' . $pos['title'], 'jd');
    ?>
    <section class="page-head"><div>
      <p class="crumbs"><a href="job_descriptions.php">Job descriptions</a> / <a href="job_descriptions.php?id=<?= (int) $b['id'] ?>"><?= e($pos['title']) ?></a> / Compare</p>
      <h1>Version <?= (int) $a['version_no'] ?> → version <?= (int) $b['version_no'] ?></h1>
      <p class="muted"><span class="diff-legend diff-legend--del">removed</span> <span class="diff-legend diff-legend--add">added</span></p></div></section>
    <section class="panel">
      <?php foreach (array_merge(JD_SECTIONS, ['schedule' => ['Schedule', 'text', '', 'work']]) as $c => $s):
          $la = $s[1] === 'list' ? jd_lines($a[$c]) : (trim((string) $a[$c]) === '' ? [] : [trim((string) $a[$c])]);
          $lb = $s[1] === 'list' ? jd_lines($b[$c]) : (trim((string) $b[$c]) === '' ? [] : [trim((string) $b[$c])]);
          if ($la === $lb) continue;
          $changed++; ?>
        <div class="diff-sec"><h3><?= e($s[0]) ?></h3><ul class="diff">
          <?php foreach (jd_diff($la, $lb) as [$k, $line]): ?><li class="diff--<?= $k ?>"><?= $k === 'add' ? '+ ' : ($k === 'del' ? '− ' : '') ?><?= e($line) ?></li><?php endforeach; ?>
        </ul></div>
      <?php endforeach; ?>
      <?php if (!$changed): ?><p class="empty">No differences in the content.</p><?php endif; ?>
      <?php if ($b['change_notes']): ?><p class="muted small">Change notes of version <?= (int) $b['version_no'] ?>: <?= e($b['change_notes']) ?></p><?php endif; ?>
    </section>
    <?php
    layout_end();
    exit;
}

// ------------------------------------------------------------------ create / edit a draft
if ($action === 'new' || $action === 'edit') {
    if (!$canManage) require_permission('jd.manage');
    if ($action === 'edit') {
        $jd = jd_find(get_id('id') ?? 0);
        if (!$jd || $jd['status'] !== 'draft') { flash('bad', 'Only a draft can be edited.'); redirect($jd ? 'job_descriptions.php?id=' . (int) $jd['id'] : 'job_descriptions.php'); }
        $pos = $jd['position'];
        $v = $jd;
    } else {
        $pos = jd_position(get_id('position') ?? 0);
        if (!$pos) { flash('bad', 'Choose a position.'); redirect('job_descriptions.php'); }
        if ($open = db_value("SELECT id FROM job_descriptions WHERE position_id = ? AND status IN ('draft','for_approval')", [(int) $pos['id']])) redirect('job_descriptions.php?id=' . (int) $open);
        if ($cur = jd_current((int) $pos['id'])) redirect('job_descriptions.php?id=' . (int) $cur['id']);
        $v = array_fill_keys(array_keys(JD_SECTIONS), '') + ['schedule' => '', 'change_notes' => 'First version', 'version_no' => (int) db_value('SELECT COALESCE(MAX(version_no), 0) + 1 FROM job_descriptions WHERE position_id = ?', [(int) $pos['id']])];
    }
    $rep = jd_reporting_positions((int) $pos['id']);
    layout_start(($action === 'new' ? 'New' : 'Edit') . ' job description', 'jd');
    ?>
    <section class="page-head"><div>
      <p class="crumbs"><a href="job_descriptions.php">Job descriptions</a> / <?= e($pos['title']) ?></p>
      <h1><?= $action === 'new' ? 'New job description' : 'Edit draft' ?> · <?= e($pos['title']) ?> <span class="jd-ver">v<?= (int) $v['version_no'] ?></span></h1>
      <p class="muted">Position code <span class="mono"><?= e($pos['code']) ?></span> · <?= e($pos['dept'] ?? 'No department') ?> · reports to <?= e($pos['reports_to'] ?? '—') ?> · salary grade <?= e($pos['grade'] ?? '—') ?>.
        <a href="job_descriptions.php?tab=positions&amp;edit=<?= (int) $pos['id'] ?>">Change position details</a></p></div></section>
    <form method="post" action="job_descriptions.php" class="emp-form jd-form" novalidate>
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
      <?php if ($action === 'edit'): ?><input type="hidden" name="id" value="<?= (int) $jd['id'] ?>"><?php else: ?><input type="hidden" name="position_id" value="<?= (int) $pos['id'] ?>"><?php endif; ?>
      <?php foreach (JD_GROUPS as $g => $gLabel): $cols = array_keys(array_filter(JD_SECTIONS, fn ($s) => $s[3] === $g)); ?>
        <fieldset class="panel form-section"><legend><?= e($gLabel) ?></legend>
          <div class="jd-form__grid">
          <?php foreach ($cols as $c): [$label, $kind, $hint] = JD_SECTIONS[$c]; ?>
            <label class="field<?= $kind === 'text' || in_array($c, ['duties'], true) ? ' field--wide' : '' ?>"><span class="field__label"><?= e($label) ?><?= in_array($c, JD_REQUIRED, true) ? ' <span class="req" aria-hidden="true">*</span>' : '' ?></span>
              <textarea class="input jd-text" name="<?= $c ?>" rows="<?= $c === 'duties' ? 8 : ($kind === 'text' ? 3 : 4) ?>" maxlength="20000"<?= $c === 'supervises' && $rep ? ' placeholder="' . e(implode("\n", $rep)) . '"' : '' ?>><?= e((string) $v[$c]) ?></textarea>
              <span class="field__hint"><?= e($hint) ?></span></label>
          <?php endforeach; ?>
          <?php if ($g === 'work'): ?>
            <label class="field"><span class="field__label">Schedule</span><input class="input" name="schedule" maxlength="150" value="<?= e((string) $v['schedule']) ?>" placeholder="e.g. Monday–Saturday, 8:00 AM–5:00 PM; shifting">
              <span class="field__hint">Working days and hours. Daily schedules are assigned in Time & Attendance → Schedules.</span></label>
          <?php endif; ?>
          </div>
        </fieldset>
      <?php endforeach; ?>
      <fieldset class="panel form-section"><legend>Version notes</legend>
        <label class="field"><span class="field__label">What changed in this version</span><textarea class="input" name="change_notes" rows="2" maxlength="2000"><?= e((string) $v['change_notes']) ?></textarea></label>
      </fieldset>
      <div class="form-actions jd-form__actions">
        <a class="btn btn--ghost" href="<?= $action === 'edit' ? 'job_descriptions.php?id=' . (int) $jd['id'] : 'job_descriptions.php' ?>">Cancel</a>
        <button class="btn btn--ghost" type="submit" name="op" value="save" data-no-icon><?= icon('save') ?>Save draft</button>
        <button class="btn btn--primary" type="submit" name="op" value="save_submit" data-no-icon><?= icon('send') ?>Save and submit for approval</button>
      </div>
    </form>
    <script>
    // Grow text areas with their content
    document.querySelectorAll(".jd-text").forEach((t) => { const fit = () => { t.style.height = "auto"; t.style.height = Math.max(t.scrollHeight + 2, 60) + "px"; }; t.addEventListener("input", fit); fit(); });
    </script>
    <?php
    layout_end();
    exit;
}

// ------------------------------------------------------------------ lists
if (!$canView) {
    if ($myEmp) redirect('job_descriptions.php?mine=1');
    require_permission('jd.manage');
}
$tab = (string) ($_GET['tab'] ?? 'jds');
if (!in_array($tab, ['jds', 'positions', 'grades'], true)) $tab = 'jds';
$companies = [];
foreach ($db->query('SELECT id, name FROM companies WHERE ' . company_filter('id') . ' ORDER BY name')->fetch_all(MYSQLI_ASSOC) as $c) $companies[(int) $c['id']] = $c['name'];
$cid = (int) ($_GET['company'] ?? array_key_first($companies));
if (!isset($companies[$cid])) $cid = (int) array_key_first($companies);
$positions = jd_positions($cid);
$tabs = ['jds' => ['Job descriptions', 'job_descriptions.php?company=' . $cid]];
if ($canManage) $tabs += ['positions' => ['Positions', 'job_descriptions.php?tab=positions&company=' . $cid, count($positions)], 'grades' => ['Salary grades', 'job_descriptions.php?tab=grades&company=' . $cid]];
layout_start('Job descriptions', $tab === 'jds' ? 'jd' : 'jd_' . $tab);
?>
<section class="page-head"><div>
  <h1>Job descriptions</h1>
  <p class="muted">One standardized job description per position, with approval, version control and employee acknowledgment.</p></div>
  <?php if (count($companies) > 1): ?><form method="get" action="job_descriptions.php" class="filters"><input type="hidden" name="tab" value="<?= e($tab) ?>">
    <select class="input" name="company" aria-label="Company" onchange="this.form.submit()"><?= ui_options($companies, $cid) ?></select></form><?php endif; ?>
</section>
<?= count($tabs) > 1 ? ui_subnav($tabs, $tab) : '' ?>

<?php if ($tab === 'jds'):
    $k = ['positions' => 0, 'approved' => 0, 'pending' => 0, 'draft' => 0, 'none' => 0, 'ack' => 0, 'heads' => 0];
    foreach ($positions as $p) {
        if (!(int) $p['is_active']) continue;
        $k['positions']++;
        if ($p['current']) { $k['approved']++; $k['ack'] += $p['acks']; $k['heads'] += (int) $p['headcount']; }
        if ($p['open'] && $p['open']['status'] === 'for_approval') $k['pending']++;
        if ($p['open'] && $p['open']['status'] === 'draft') $k['draft']++;
        if (!$p['current'] && !$p['open']) $k['none']++;
    }
    $show = (string) ($_GET['show'] ?? '');
    $list = array_values(array_filter($positions, fn ($p) => match ($show) {
        'none' => (int) $p['is_active'] && !$p['current'] && !$p['open'],
        'pending' => $p['open'] && $p['open']['status'] === 'for_approval',
        'draft' => $p['open'] && $p['open']['status'] === 'draft',
        'ack' => $p['current'] && $p['acks'] < (int) $p['headcount'],
        default => (int) $p['is_active'] || $p['versions'],
    }));
    $sq = fn ($s) => 'job_descriptions.php?company=' . $cid . ($s ? '&show=' . $s : '');
?>
<div class="kpis kpis--cards dl-kpis">
  <a class="kpi" href="<?= e($sq('')) ?>"><span class="kpi__label">Active positions</span><span class="kpi__value"><?= $k['positions'] ?></span></a>
  <div class="kpi kpi--info"><span class="kpi__label">With approved JD</span><span class="kpi__value"><?= $k['approved'] ?></span></div>
  <a class="kpi kpi--warn" href="<?= e($sq('pending')) ?>"><span class="kpi__label">Waiting for approval</span><span class="kpi__value"><?= $k['pending'] ?></span></a>
  <a class="kpi" href="<?= e($sq('draft')) ?>"><span class="kpi__label">Drafts</span><span class="kpi__value"><?= $k['draft'] ?></span></a>
  <a class="kpi kpi--bad" href="<?= e($sq('none')) ?>"><span class="kpi__label">No JD yet</span><span class="kpi__value"><?= $k['none'] ?></span></a>
  <a class="kpi kpi--violet" href="<?= e($sq('ack')) ?>"><span class="kpi__label">Acknowledged</span><span class="kpi__value"><?= $k['ack'] ?> / <?= $k['heads'] ?></span></a>
</div>
<section class="panel">
  <div class="panel__head"><h2><?= e(['' => 'All positions', 'none' => 'Positions without a JD', 'pending' => 'Waiting for approval', 'draft' => 'Drafts', 'ack' => 'Acknowledgments missing'][$show] ?? 'All positions') ?></h2><span class="muted small"><?= count($list) ?></span></div>
  <?php if (!$positions): ?><p class="empty">No positions yet.<?= $canManage ? ' <a href="job_descriptions.php?tab=positions">Add the first position</a>.' : '' ?></p>
  <?php elseif (!$list): ?><p class="empty">Nothing here.</p><?php else: ?>
  <div class="table-wrap"><table class="data" data-datatable data-order='[[1,"asc"]]'>
    <thead><tr><th scope="col">Position</th><th scope="col">Department</th><th scope="col">Reports to</th><th scope="col">Grade</th><th scope="col">Current JD</th><th scope="col">In progress</th><th scope="col" class="num">Acknowledged</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead>
    <tbody>
    <?php foreach ($list as $p): $cur = $p['current']; $open = $p['open']; ?>
      <tr<?= (int) $p['is_active'] ? '' : ' class="is-muted"' ?>>
        <td data-order="<?= e($p['title']) ?>"><span class="emp-name"><?= e($p['title']) ?></span><span class="emp-no"><span class="mono"><?= e($p['code']) ?></span><?= (int) $p['is_active'] ? '' : ' · inactive' ?></span></td>
        <td><?= e($p['dept'] ?? '—') ?></td><td><?= e($p['reports_to'] ?? '—') ?></td>
        <td><?= e($p['grade'] ? $p['grade'] . ((int) $p['step'] > 1 ? '-' . (int) $p['step'] : '') : '—') ?></td>
        <td><?= $cur ? '<a href="job_descriptions.php?id=' . (int) $cur['id'] . '">Version ' . (int) $cur['version_no'] . '</a><span class="emp-no">approved ' . e(fmt_date($cur['approved_at'])) . '</span>' : '<span class="t-empty">None</span>' ?></td>
        <td><?= $open ? '<a href="job_descriptions.php?id=' . (int) $open['id'] . '">v' . (int) $open['version_no'] . '</a> ' . jd_chip($open['status']) : '<span class="t-empty">—</span>' ?></td>
        <td class="num" data-order="<?= (int) $p['headcount'] ? $p['acks'] / (int) $p['headcount'] : -1 ?>"><?= $cur ? $p['acks'] . ' / ' . (int) $p['headcount'] : '—' ?></td>
        <td class="actions">
          <?php if ($canManage && !$cur && !$open && (int) $p['is_active']): ?><a class="btn btn--primary btn--sm" href="job_descriptions.php?action=new&amp;position=<?= (int) $p['id'] ?>">Create JD</a>
          <?php elseif ($open && $open['status'] === 'draft' && $canManage): ?><a class="btn btn--ghost btn--sm" href="job_descriptions.php?action=edit&amp;id=<?= (int) $open['id'] ?>">Continue draft</a>
          <?php elseif ($open && $open['status'] === 'for_approval' && $canApprove): ?><a class="btn btn--primary btn--sm" href="job_descriptions.php?id=<?= (int) $open['id'] ?>">Review</a>
          <?php elseif ($cur): ?><a class="btn btn--ghost btn--sm" href="job_descriptions.php?id=<?= (int) $cur['id'] ?>">View</a><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody></table></div><?php endif; ?>
</section>

<?php elseif ($tab === 'positions'):
    if (!$canManage) require_permission('jd.manage');
    $editRow = null;
    if ($eId = get_id('edit')) foreach ($positions as $p) if ((int) $p['id'] === $eId) $editRow = $p;
    $v = $editRow ?? ['code' => '', 'title' => '', 'department_id' => null, 'reports_to_position_id' => null, 'salary_grade_id' => null, 'level' => null, 'is_active' => 1];
    $deptOpts = [];
    foreach (db_rows("SELECT id, name FROM org_units WHERE company_id = ? AND unit_type IN ('department','section') AND is_active = 1 ORDER BY name", [$cid]) as $d) $deptOpts[(int) $d['id']] = $d['name'];
    $posOpts = [];
    foreach ($positions as $p) if (!$editRow || (int) $p['id'] !== (int) $editRow['id']) $posOpts[(int) $p['id']] = $p['title'] . ' (' . $p['code'] . ')';
    $gradeOpts = [];
    foreach (db_rows('SELECT id, grade, step, min_salary, max_salary FROM salary_grades WHERE company_id = ? ORDER BY grade, step', [$cid]) as $g)
        $gradeOpts[(int) $g['id']] = $g['grade'] . ((int) $g['step'] > 1 ? ' step ' . (int) $g['step'] : '') . ($g['min_salary'] !== null ? ' · ₱' . number_format((float) $g['min_salary']) . '–' . number_format((float) $g['max_salary']) : '');
?>
<div class="grid gap-5 xl:grid-cols-5">
  <form method="post" action="job_descriptions.php" class="emp-form xl:col-span-2" novalidate>
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="position_save"><input type="hidden" name="company_id" value="<?= $cid ?>">
    <?php if ($editRow): ?><input type="hidden" name="id" value="<?= (int) $editRow['id'] ?>"><?php endif; ?>
    <fieldset class="panel form-section"><legend><?= $editRow ? 'Edit position' : 'New position' ?></legend>
      <div class="form-grid">
        <label class="field"><span class="field__label">Position code</span><input class="input mono" name="code" maxlength="30" value="<?= e((string) $v['code']) ?>" required></label>
        <label class="field"><span class="field__label">Level</span><input class="input" type="number" min="1" max="99" name="level" value="<?= e((string) $v['level']) ?>"><span class="field__hint">Rank, 1 = highest (optional)</span></label>
      </div>
      <label class="field"><span class="field__label">Position title</span><input class="input" name="title" maxlength="200" value="<?= e((string) $v['title']) ?>" required></label>
      <label class="field"><span class="field__label">Department</span><select class="input" name="department_id"><?= ui_options($deptOpts, $v['department_id'] ?? '', 'None') ?></select></label>
      <label class="field"><span class="field__label">Reports to</span><select class="input" name="reports_to_position_id"><?= ui_options($posOpts, $v['reports_to_position_id'] ?? '', 'Nobody (top position)') ?></select></label>
      <label class="field"><span class="field__label">Salary grade</span><select class="input" name="salary_grade_id"><?= ui_options($gradeOpts, $v['salary_grade_id'] ?? '', 'None') ?></select>
        <span class="field__hint"><a href="job_descriptions.php?tab=grades&amp;company=<?= $cid ?>">Manage salary grades</a></span></label>
      <label class="check"><input type="checkbox" name="is_active" value="1"<?= (int) $v['is_active'] ? ' checked' : '' ?>> Active</label>
    </fieldset>
    <div class="form-actions"><?php if ($editRow): ?><a class="btn btn--ghost" href="job_descriptions.php?tab=positions&amp;company=<?= $cid ?>">Cancel</a><?php endif; ?><button class="btn btn--primary" type="submit">Save position</button></div>
  </form>
  <section class="panel xl:col-span-3"><div class="panel__head"><h2>Positions</h2><span class="muted small"><?= count($positions) ?></span></div>
    <?php if (!$positions): ?><p class="empty">No positions yet.</p><?php else: ?>
    <div class="table-wrap"><table class="data" data-datatable>
      <thead><tr><th scope="col">Position</th><th scope="col">Department</th><th scope="col">Reports to</th><th scope="col">Grade</th><th scope="col" class="num">People</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead>
      <tbody>
      <?php foreach ($positions as $p): ?>
        <tr<?= (int) $p['is_active'] ? '' : ' class="is-muted"' ?>><td><span class="emp-name"><?= e($p['title']) ?></span><span class="emp-no mono"><?= e($p['code']) ?><?= (int) $p['is_active'] ? '' : ' · inactive' ?></span></td>
          <td><?= e($p['dept'] ?? '—') ?></td><td><?= e($p['reports_to'] ?? '—') ?></td><td><?= e($p['grade'] ?? '—') ?></td><td class="num"><?= (int) $p['headcount'] ?></td>
          <td class="actions"><a class="btn btn--ghost btn--sm" href="job_descriptions.php?tab=positions&amp;company=<?= $cid ?>&amp;edit=<?= (int) $p['id'] ?>">Edit</a>
            <?= ui_post_button('job_descriptions.php', ['op' => 'position_toggle', 'id' => (int) $p['id'], 'company_id' => $cid], (int) $p['is_active'] ? 'Deactivate' : 'Activate', 'btn btn--ghost btn--sm') ?></td></tr>
      <?php endforeach; ?>
      </tbody></table></div><?php endif; ?>
  </section>
</div>

<?php else:
    if (!$canManage) require_permission('jd.manage');
    $grades = db_rows('SELECT g.*, (SELECT COUNT(*) FROM positions p WHERE p.salary_grade_id = g.id) AS used FROM salary_grades g WHERE g.company_id = ? ORDER BY g.grade, g.step', [$cid]);
    $editRow = null;
    if ($eId = get_id('edit')) foreach ($grades as $g) if ((int) $g['id'] === $eId) $editRow = $g;
    $v = $editRow ?? ['grade' => '', 'step' => 1, 'min_salary' => '', 'max_salary' => ''];
?>
<div class="grid gap-5 xl:grid-cols-5">
  <form method="post" action="job_descriptions.php" class="emp-form xl:col-span-2" novalidate>
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="grade_save"><input type="hidden" name="company_id" value="<?= $cid ?>">
    <?php if ($editRow): ?><input type="hidden" name="id" value="<?= (int) $editRow['id'] ?>"><?php endif; ?>
    <fieldset class="panel form-section"><legend><?= $editRow ? 'Edit salary grade' : 'New salary grade' ?></legend>
      <div class="form-grid">
        <label class="field"><span class="field__label">Grade</span><input class="input mono" name="grade" maxlength="20" value="<?= e((string) $v['grade']) ?>" placeholder="SG-11" required></label>
        <label class="field"><span class="field__label">Step</span><input class="input" type="number" min="1" max="50" name="step" value="<?= (int) $v['step'] ?>"></label>
        <label class="field"><span class="field__label">Minimum monthly salary (₱)</span><input class="input" type="number" min="0" step="0.01" name="min_salary" value="<?= e((string) $v['min_salary']) ?>"></label>
        <label class="field"><span class="field__label">Maximum monthly salary (₱)</span><input class="input" type="number" min="0" step="0.01" name="max_salary" value="<?= e((string) $v['max_salary']) ?>"></label>
      </div>
    </fieldset>
    <div class="form-actions"><?php if ($editRow): ?><a class="btn btn--ghost" href="job_descriptions.php?tab=grades&amp;company=<?= $cid ?>">Cancel</a><?php endif; ?><button class="btn btn--primary" type="submit">Save grade</button></div>
  </form>
  <section class="panel xl:col-span-3"><div class="panel__head"><h2>Salary grades</h2><span class="muted small"><?= count($grades) ?></span></div>
    <?php if (!$grades): ?><p class="empty">No salary grades yet.</p><?php else: ?>
    <div class="table-wrap"><table class="data">
      <thead><tr><th scope="col">Grade</th><th scope="col" class="num">Step</th><th scope="col" class="num">Minimum</th><th scope="col" class="num">Maximum</th><th scope="col" class="num">Positions</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead>
      <tbody>
      <?php foreach ($grades as $g): ?>
        <tr><td class="mono strong"><?= e($g['grade']) ?></td><td class="num"><?= (int) $g['step'] ?></td>
          <td class="num"><?= $g['min_salary'] !== null ? '₱' . e(number_format((float) $g['min_salary'], 2)) : '—' ?></td><td class="num"><?= $g['max_salary'] !== null ? '₱' . e(number_format((float) $g['max_salary'], 2)) : '—' ?></td>
          <td class="num"><?= (int) $g['used'] ?></td>
          <td class="actions"><a class="btn btn--ghost btn--sm" href="job_descriptions.php?tab=grades&amp;company=<?= $cid ?>&amp;edit=<?= (int) $g['id'] ?>">Edit</a>
            <?php if (!(int) $g['used']): ?><?= ui_post_button('job_descriptions.php', ['op' => 'grade_delete', 'id' => (int) $g['id'], 'company_id' => $cid], 'Delete', 'btn btn--ghost btn--sm', 'Delete grade ' . $g['grade'] . '?') ?><?php endif; ?></td></tr>
      <?php endforeach; ?>
      </tbody></table></div><?php endif; ?>
  </section>
</div>
<?php endif;
layout_end();
