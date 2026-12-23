<?php
/**
 * salary_adjustments.php — Salary Adjustment Log (separate from payroll).
 *   (no params)             requests: waiting, approved (scheduled), applied, rejected
 *   ?action=new[&employee]  new salary adjustment request (salary.request)
 *   ?id=7                   one request: details, approval trail (HR → Department head → Finance → Management), decision
 *   ?tab=history            salary history report: Effective date | Previous salary | New salary | Reason | Approved by (CSV, print)
 *   ?doc=12                 a supporting document (same access as the request)
 * See includes/salary_lib.php for the payroll integration.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/uploads.php';
require_once __DIR__ . '/includes/salary_lib.php';

$user = require_login();
ensure_permissions();
sa_columns();
sa_apply_due();
$db = db();
$uid = (int) $user['id'];
$canView = user_can('salary.view');
$canRequest = user_can('salary.request');

/** May the user open this request? Salary viewers, and everyone in its approval chain (e.g. the department head). */
function sa_can_open(array $s, array $user): bool
{
    if (user_can('salary.view')) return true;
    // The employee concerned does not see the deliberation; approvers in the chain (e.g. the department head) do.
    if ($user['employee_id'] && (int) $s['employee_id'] === (int) $user['employee_id']) return false;
    return can_view_request('salary_adjustment', $s, $user, 'salary.view');
}

/** Tells whoever must decide next (assigned person, or everyone holding the role). */
function sa_notify_next(int $reqId, array $s): void
{
    $pa = approval_pending_action($reqId);
    if (!$pa) return;
    $to = [];
    if ($pa['assigned_to'] !== null) $to[] = (int) $pa['assigned_to'];
    elseif ($pa['role_id']) {
        foreach (db_rows('SELECT DISTINCT ur.user_id FROM user_roles ur JOIN users u ON u.id = ur.user_id WHERE ur.role_id = ? AND u.is_active = 1 AND (ur.company_id = ? OR ur.company_id IS NULL)',
                         [(int) $pa['role_id'], (int) $s['company_id']]) as $r) $to[] = (int) $r['user_id'];
    }
    $name = $s['first_name'] . ' ' . $s['last_name'];
    foreach (array_unique($to) as $u) {
        notify_user($u, (int) $s['company_id'], 'salary_adjustment', 'Salary adjustment for approval: ' . $name,
                    step_label($pa) . ' step · ' . peso_fmt($s['current_salary']) . ' → ' . peso_fmt($s['proposed_salary']) . ' from ' . date('M j, Y', strtotime($s['effective_date'])) . '.',
                    'salary_adjustments.php?id=' . (int) $s['id'], 'sa_step:' . (int) $s['id'] . ':' . (int) $pa['step_order']);
    }
}

// ------------------------------------------------------------------ supporting document download
if ($docId = get_id('doc')) {
    $d = db_row('SELECT * FROM employee_documents WHERE id = ? AND deleted_at IS NULL', [$docId]);
    $said = $d ? (int) (json_decode((string) $d['remarks'], true)['salary_adjustment_id'] ?? 0) : 0;
    $s = $said ? sa_find($said) : null;
    if (!$s || !sa_can_open($s, $user)) { not_found('file'); }
    $file = realpath(rtrim(STORAGE_PATH, '/\\') . '/' . $d['file_path']);
    $base = realpath(STORAGE_PATH);
    if (!$file || !$base || !str_starts_with($file, $base . DIRECTORY_SEPARATOR) || !is_file($file)) { not_found('file'); }
    header('Content-Type: ' . ($d['mime_type'] ?: 'application/octet-stream'));
    header('Content-Disposition: inline; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $d['title']) . '.' . pathinfo($file, PATHINFO_EXTENSION) . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    readfile($file);
    exit;
}

// ------------------------------------------------------------------ POST
$err = [];
$form = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect('salary_adjustments.php'); }
    $op = (string) ($_POST['op'] ?? '');

    if ($op === 'create') {
        if (!$canRequest) require_permission('salary.request');
        $form = ['employee_id' => post_id('employee_id'), 'proposed' => trim((string) ($_POST['proposed_salary'] ?? '')), 'effective_date' => (string) ($_POST['effective_date'] ?? ''),
                 'reason' => (string) ($_POST['reason'] ?? ''), 'remarks' => trim(limit_text((string) ($_POST['remarks'] ?? ''), 4000))];
        $emp = $form['employee_id'] ? db_row("SELECT * FROM employees WHERE id = ? AND deleted_at IS NULL AND employment_status IN ('active','on_leave') AND " . company_filter('company_id'), [$form['employee_id']]) : null;
        $cur = $emp ? sa_current_rate((int) $emp['id']) : null;
        if (!$emp) $err['employee_id'] = 'Select an active employee.';
        elseif (!$cur) $err['employee_id'] = 'This employee has no salary rate yet. Set it first on the employee\'s Compensation tab.';
        elseif (sa_open_for((int) $emp['id'])) $err['employee_id'] = 'This employee already has a salary adjustment waiting for approval.';
        $proposed = is_numeric(str_replace(',', '', $form['proposed'])) ? round((float) str_replace(',', '', $form['proposed']), 2) : null;
        if ($proposed === null || $proposed <= 0) $err['proposed_salary'] = 'Enter the proposed monthly basic salary.';
        elseif ($proposed > 10000000) $err['proposed_salary'] = 'The amount is too large.';
        elseif ($cur && abs($proposed - (float) $cur['BasicSalary']) < 0.005) $err['proposed_salary'] = 'The proposed salary is the same as the current salary.';
        $eff = valid_date($form['effective_date']);
        if (!$eff) $err['effective_date'] = 'Enter the effective date.';
        elseif ($emp && $eff < $emp['date_hired']) $err['effective_date'] = 'The effective date is before the date hired.';
        elseif ($cur && $eff <= $cur['EffectiveDate']) $err['effective_date'] = 'The effective date must be after the current rate\'s effective date (' . fmt_date($cur['EffectiveDate']) . ').';
        elseif ($eff > date('Y-m-d', strtotime('+1 year'))) $err['effective_date'] = 'At most one year ahead.';
        if (!isset(SA_REASONS[$form['reason']])) $err['reason'] = 'Select the reason.';
        // supporting documents (optional, up to 5)
        $files = [];
        $n = is_array($_FILES['docs']['name'] ?? null) ? count($_FILES['docs']['name']) : 0;
        for ($i = 0; $i < min($n, 5); $i++) {
            [$tmp, $ext, $size, $upErr] = check_upload('docs', ['pdf', 'jpg', 'png'], (string) $i, SA_DOC_MAX);
            if ($upErr) { $err['docs'] = ($_FILES['docs']['name'][$i] ?? 'File') . ': ' . $upErr; break; }
            if ($tmp) $files[] = [$tmp, $ext, $size, (string) $_FILES['docs']['name'][$i]];
        }
        if ($n > 5) $err['docs'] = 'Attach at most 5 files.';
        if (!$err) {
            $current = (float) $cur['BasicSalary'];
            $pct = sa_percent($current, $proposed);
            $moved = [];
            $db->begin_transaction();
            try {
                $cid = (int) $emp['company_id'];
                db_exec('INSERT INTO salary_adjustments (company_id, employee_id, current_salary, proposed_salary, percent_increase, effective_date, reason, remarks, requested_by)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                        [$cid, (int) $emp['id'], number_format($current, 2, '.', ''), number_format($proposed, 2, '.', ''), $pct, $eff, $form['reason'], $form['remarks'] ?: null, $uid]);
                $said = (int) $db->insert_id;
                $cat = sa_doc_category();
                foreach ($files as $k => [$tmp, $ext, $size, $orig]) {
                    $rel = save_upload($tmp, $ext, 'salary-adjustments/' . $said, 'doc' . ($k + 1), $moved);
                    $title = 'Salary adjustment #' . $said . ': ' . limit_text(pathinfo($orig, PATHINFO_FILENAME), 120);
                    $mime = $ext === 'pdf' ? 'application/pdf' : ($ext === 'png' ? 'image/png' : 'image/jpeg');
                    db_exec("INSERT INTO employee_documents (company_id, employee_id, category_id, title, file_path, mime_type, file_size, status, remarks, uploaded_by)
                             VALUES (?, ?, ?, ?, ?, ?, ?, 'verified', ?, ?)",
                            [$cid, (int) $emp['id'], $cat, $title, $rel, $mime, $size, json_encode(['salary_adjustment_id' => $said]), $uid]);
                    if ($k === 0) db_exec('UPDATE salary_adjustments SET supporting_doc_path = ? WHERE id = ?', [$rel, $said]);
                }
                $start = approval_start($cid, 'salary_adjustment', $said, $uid);
                $reqId = (int) ($start['request_id'] ?? (approval_for('salary_adjustment', $said)['id'] ?? 0));
                // Filed by HR: the HR step is HR's own endorsement
                $pa = $reqId ? approval_pending_action($reqId) : null;
                if ($pa && $pa['approver_type'] === 'role' && $pa['role_name'] === 'hr_head' && (in_array('hr_head', $user['roles'], true) || is_super_admin())
                    && ($pa['assigned_to'] === null || (int) $pa['assigned_to'] === $uid)) {     // not when another person is the designated HR approver
                    approval_act($reqId, $user, 'approved', 'Prepared and endorsed by HR.');
                }
                $db->commit();
            } catch (Throwable $ex) {
                $db->rollback();
                foreach ($moved as $m) @unlink($m);
                flash('bad', 'Not saved: ' . (DEBUG ? $ex->getMessage() : 'please try again.'));
                redirect('salary_adjustments.php?action=new');
            }
            audit((int) $emp['company_id'], $uid, 'salary_adjustments', $said, 'requested',
                  ['employee_id' => (int) $emp['id'], 'current' => $current, 'proposed' => $proposed, 'percent' => $pct, 'effective_date' => $eff, 'reason' => $form['reason'], 'documents' => count($files)]);
            $s = sa_find($said);
            $req = approval_for('salary_adjustment', $said);
            if ($req && $req['status'] === 'approved') {
                sa_on_approved($said, $uid, 'No approver needed.');
            } elseif ($req) {
                sa_notify_next((int) $req['id'], $s);
            }
            flash('ok', 'Salary adjustment request filed for ' . $emp['first_name'] . ' ' . $emp['last_name'] . '.');
            redirect('salary_adjustments.php?id=' . $said);
        }
    }

    if (in_array($op, ['approve', 'reject', 'withdraw'], true)) {
        $said = post_id('id') ?? 0;
        $s = sa_find($said);
        $req = $s ? approval_for('salary_adjustment', $said) : null;
        if (!$s || !$req || $s['status'] !== 'pending') { flash('bad', 'This request is no longer waiting for a decision.'); redirect('salary_adjustments.php' . ($s ? '?id=' . $said : '')); }
        $remarks = trim(limit_text((string) ($_POST['remarks'] ?? ''), 1000)) ?: null;
        if ($op === 'withdraw') {
            if ((int) $s['requested_by'] !== $uid && !is_super_admin()) { flash('bad', 'Only the requester can withdraw it.'); redirect('salary_adjustments.php?id=' . $said); }
            approval_cancel((int) $req['id'], 'Withdrawn by the requester.');
            db_exec("UPDATE salary_adjustments SET status = 'rejected', decided_remarks = ? WHERE id = ?", ['Withdrawn by the requester.' . ($remarks ? ' ' . $remarks : ''), $said]);
            audit((int) $s['company_id'], $uid, 'salary_adjustments', $said, 'withdrawn', ['remarks' => $remarks]);
            flash('ok', 'Request withdrawn.');
            redirect('salary_adjustments.php?id=' . $said);
        }
        if (!approval_can_act($req, $user)) { flash('bad', 'This step is not yours to decide.'); redirect('salary_adjustments.php?id=' . $said); }
        if ($op === 'reject' && !$remarks) { flash('bad', 'Give the reason for rejecting.'); redirect('salary_adjustments.php?id=' . $said); }
        $pa = approval_pending_action((int) $req['id']);
        $status = approval_act((int) $req['id'], $user, $op === 'approve' ? 'approved' : 'rejected', $remarks);
        audit((int) $s['company_id'], $uid, 'salary_adjustments', $said, $op === 'approve' ? 'step_approved' : 'rejected', ['step' => $pa ? step_label($pa) : null, 'remarks' => $remarks]);
        $who = $s['first_name'] . ' ' . $s['last_name'];
        if ($status === 'approved') {
            sa_on_approved($said, $uid, $remarks);
            $s2 = sa_find($said);
            notify_user((int) $s['requested_by'], (int) $s['company_id'], 'salary_adjustment', 'Salary adjustment approved: ' . $who,
                        'New salary ' . peso_fmt($s['proposed_salary']) . ' from ' . date('M j, Y', strtotime($s['effective_date'])) . '.', 'salary_adjustments.php?id=' . $said, 'sa_done:' . $said);
            flash('ok', 'Approved. ' . ($s2['status'] === 'applied' ? 'The new salary is now the active pay rate.' : 'The new salary becomes the pay rate on ' . fmt_date($s['effective_date']) . '.'));
        } elseif ($status === 'rejected') {
            db_exec("UPDATE salary_adjustments SET status = 'rejected', decided_remarks = ? WHERE id = ?", [$remarks, $said]);
            notify_user((int) $s['requested_by'], (int) $s['company_id'], 'salary_adjustment', 'Salary adjustment rejected: ' . $who, (string) $remarks, 'salary_adjustments.php?id=' . $said, 'sa_done:' . $said);
            flash('ok', 'Rejected. The requester was notified.');
        } else {
            sa_notify_next((int) $req['id'], $s);
            flash('ok', 'Approved. It now goes to the next step.');
        }
        redirect('salary_adjustments.php?id=' . $said);
    }
    redirect('salary_adjustments.php');
}

// ------------------------------------------------------------------ one request
if ($id = get_id('id')) {
    $s = sa_find($id);
    if (!$s || !sa_can_open($s, $user)) { flash('bad', 'Request not found.'); redirect($canView ? 'salary_adjustments.php' : home_page()); }
    $req = approval_for('salary_adjustment', $id);
    $trail = $req ? approval_trail((int) $req['id']) : [];
    $canAct = $req && approval_can_act($req, $user);
    $pa = $req ? approval_pending_action((int) $req['id']) : null;
    $docs = sa_docs($id);
    $grade = db_row('SELECT sg.grade, sg.step, sg.min_salary, sg.max_salary FROM employees e JOIN positions p ON p.id = e.position_id JOIN salary_grades sg ON sg.id = p.salary_grade_id WHERE e.id = ?', [(int) $s['employee_id']]);
    $diff = (float) $s['difference'];
    $pct = (float) $s['percent_increase'];
    $hist = sa_history(['employee' => (int) $s['employee_id']]);
    layout_start('Salary adjustment', 'salary');
    ?>
    <section class="page-head"><div>
      <p class="crumbs"><?php if ($canView): ?><a href="salary_adjustments.php">Salary adjustments</a> / <?php endif; ?>#<?= (int) $s['id'] ?></p>
      <h1><?= e($s['first_name'] . ' ' . $s['last_name']) ?> <?= sa_chip($s['status']) ?></h1>
      <p class="muted"><?= e($s['employee_no']) ?><?= $s['position'] ? ' · ' . e($s['position']) : '' ?><?= $s['dept'] ? ' · ' . e($s['dept']) : '' ?></p></div>
      <div class="page-actions"><button type="button" class="btn btn--ghost" onclick="window.print()" data-no-icon><?= icon('printer') ?>Print</button></div>
    </section>
    <?php if ($s['status'] === 'pending' && $pa): ?><div class="note note--info"><?= icon('clock') ?><span>Waiting for <strong><?= e(step_label($pa)) ?></strong><?= !empty($pa['assigned_name']) ? ' · ' . e($pa['assigned_name']) : '' ?>.</span></div><?php endif; ?>
    <?php if ($s['status'] === 'approved'): ?><div class="note note--info"><?= icon('calendar-check') ?><span>Approved. The new salary becomes the pay rate automatically on <strong><?= e(fmt_date($s['effective_date'], 'F j, Y')) ?></strong>.</span></div><?php endif; ?>
    <?php if ($s['status'] === 'applied'): ?><div class="note note--ok"><?= icon('check-circle') ?><span>Applied <?= e(fmt_date($s['applied_at'] ?? $s['effective_date'])) ?>. Payroll uses <?= e(peso_fmt($s['proposed_salary'])) ?> from <?= e(fmt_date($s['effective_date'])) ?>; the previous rate stays in the salary history.</span></div><?php endif; ?>
    <?php if ($s['status'] === 'rejected' && $s['decided_remarks']): ?><div class="note note--warn"><?= icon('alert-triangle') ?><span><?= e($s['decided_remarks']) ?></span></div><?php endif; ?>

    <?php $done = in_array($s['status'], ['approved', 'applied'], true); ?>
    <div class="sa-figures">
      <div><span><?= $done ? 'Previous salary' : 'Current salary' ?></span><strong><?= e(peso_fmt($s['current_salary'])) ?></strong></div>
      <div class="sa-arrow" aria-hidden="true"><?= icon('arrow-right') ?></div>
      <div class="is-new"><span><?= $done ? 'New salary' : 'Proposed salary' ?></span><strong><?= e(peso_fmt($s['proposed_salary'])) ?></strong></div>
      <div class="<?= $diff >= 0 ? 'is-up' : 'is-down' ?>"><span>Difference</span><strong><?= $diff >= 0 ? '+' : '−' ?><?= e(peso_fmt(abs($diff))) ?></strong></div>
      <div class="<?= $pct >= 0 ? 'is-up' : 'is-down' ?>"><span>Percentage</span><strong><?= $pct >= 0 ? '+' : '−' ?><?= e(rtrim(rtrim(number_format(abs($pct), 3), '0'), '.')) ?>%</strong></div>
    </div>

    <div class="grid gap-5 xl:grid-cols-3">
      <section class="panel xl:col-span-2">
        <h2>Request</h2>
        <dl class="facts">
          <div><dt>Effective date</dt><dd><?= e(fmt_date($s['effective_date'], 'F j, Y')) ?><?= $s['effective_date'] < substr((string) $s['created_at'], 0, 10) ? ' <span class="chip chip--consent chip--xs">Retroactive</span>' : '' ?></dd></div>
          <div><dt>Reason</dt><dd><?= e(SA_REASONS[$s['reason']] ?? $s['reason']) ?></dd></div>
          <div><dt>Remarks</dt><dd class="wrap"><?= $s['remarks'] ? nl2br(e($s['remarks'])) : '—' ?></dd></div>
          <div><dt>Salary grade</dt><dd><?php if ($grade): ?><?= e($grade['grade']) ?><?= $grade['min_salary'] !== null ? ' · ' . e(peso_fmt($grade['min_salary'])) . '–' . e(peso_fmt($grade['max_salary'])) : '' ?>
            <?php $out = $grade['max_salary'] !== null && ((float) $s['proposed_salary'] > (float) $grade['max_salary'] || ($grade['min_salary'] !== null && (float) $s['proposed_salary'] < (float) $grade['min_salary'])); ?>
            <?= $out ? ' <span class="chip chip--consent chip--xs">Outside the grade range</span>' : '' ?><?php else: ?>—<?php endif; ?></dd></div>
          <div><dt>Requested by</dt><dd><?= e((string) $s['requested_by_name']) ?> · <?= e(fmt_date($s['created_at'], 'M j, Y g:i A')) ?></dd></div>
          <div><dt>Approved by</dt><dd><?= $s['approved_by_name'] ? e($s['approved_by_name']) . ' · ' . e(fmt_date($s['approved_at'], 'M j, Y g:i A')) : '—' ?></dd></div>
        </dl>
        <h3 class="mt-5">Supporting documents</h3>
        <?php if (!$docs): ?><p class="muted small">None attached.</p><?php else: ?>
          <ul class="sa-docs"><?php foreach ($docs as $d): ?><li><a href="salary_adjustments.php?doc=<?= (int) $d['id'] ?>" target="_blank" rel="noopener"><?= icon('file-text') ?><?= e(preg_replace('/^Salary adjustment #\d+: /', '', (string) $d['title'])) ?></a><span class="muted small"><?= e(strtoupper(pathinfo((string) $d['file_path'], PATHINFO_EXTENSION))) ?> · <?= e(number_format((int) $d['file_size'] / 1024)) ?> KB</span></li><?php endforeach; ?></ul>
        <?php endif; ?>
      </section>

      <div class="grid gap-5 content-start">
        <section class="panel"><h2>Approval</h2>
          <p class="muted small">HR → Department head → Finance → Management</p>
          <?php render_trail($trail); ?>
          <?php if ($canAct): ?>
            <form method="post" action="salary_adjustments.php" class="sa-decide mt-3">
              <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="id" value="<?= (int) $s['id'] ?>">
              <label class="field"><span class="field__label">Remarks <span class="muted">(required to reject)</span></span><textarea class="input" name="remarks" rows="2" maxlength="1000"></textarea></label>
              <div class="sa-decide__btns"><button class="btn btn--primary" type="submit" name="op" value="approve" data-no-icon><?= icon('check') ?>Approve as <?= e(step_label($pa)) ?></button>
                <button class="btn btn--danger" type="submit" name="op" value="reject" data-no-icon><?= icon('x') ?>Reject</button></div>
            </form>
          <?php elseif ($s['status'] === 'pending' && ((int) $s['requested_by'] === $uid || is_super_admin())): ?>
            <form method="post" action="salary_adjustments.php" class="mt-3" onsubmit="return confirm('Withdraw this request?')">
              <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="id" value="<?= (int) $s['id'] ?>"><input type="hidden" name="op" value="withdraw">
              <button class="btn btn--ghost btn--sm" type="submit">Withdraw request</button></form>
          <?php endif; ?>
        </section>
        <?php if ($canView): ?>
        <section class="panel"><h2>Salary history</h2>
          <?php if (!$hist): ?><p class="muted small">No earlier approved adjustments.</p><?php else: ?>
          <ul class="sa-hist"><?php foreach ($hist as $h): ?>
            <li><a href="salary_adjustments.php?id=<?= (int) $h['id'] ?>"><strong><?= e(fmt_date($h['effective_date'])) ?></strong><span><?= e(peso_fmt($h['current_salary'])) ?> → <?= e(peso_fmt($h['proposed_salary'])) ?></span><small><?= e(SA_REASONS[$h['reason']] ?? $h['reason']) ?></small></a></li>
          <?php endforeach; ?></ul><?php endif; ?>
          <a class="link-more" href="salary_adjustments.php?tab=history&amp;employee=<?= (int) $s['employee_id'] ?>">Full history <?= icon('arrow-right') ?></a>
        </section>
        <?php endif; ?>
      </div>
    </div>
    <?php
    layout_end();
    exit;
}

// ------------------------------------------------------------------ new request
if (($_GET['action'] ?? '') === 'new' || $form) {
    if (!$canRequest) require_permission('salary.request');
    $emps = db_rows("SELECT e.id, e.employee_no, e.first_name, e.last_name, e.date_hired, c.BasicSalary, c.EffectiveDate, p.title AS position,
                            sg.grade, sg.min_salary, sg.max_salary,
                            (SELECT s.id FROM salary_adjustments s WHERE s.employee_id = e.id AND s.status = 'pending' LIMIT 1) AS open_id
                     FROM employees e
                     LEFT JOIN Employee_Compensation c ON c.EmployeeID = e.id AND c.IsActive = 1
                       AND c.CompensationID = (SELECT MAX(c2.CompensationID) FROM Employee_Compensation c2 WHERE c2.EmployeeID = e.id AND c2.IsActive = 1)
                     LEFT JOIN positions p ON p.id = e.position_id LEFT JOIN salary_grades sg ON sg.id = p.salary_grade_id
                     WHERE e.deleted_at IS NULL AND e.employment_status IN ('active','on_leave') AND " . company_filter('e.company_id') . '
                     ORDER BY e.last_name, e.first_name');
    $v = $form ?? ['employee_id' => get_id('employee'), 'proposed' => '', 'effective_date' => date('Y-m-d', strtotime('first day of next month')), 'reason' => '', 'remarks' => ''];
    layout_start('New salary adjustment', 'salary_new');
    ?>
    <section class="page-head"><div>
      <p class="crumbs"><a href="salary_adjustments.php">Salary adjustments</a> / New request</p>
      <h1>Salary adjustment request</h1>
      <p class="muted">Approval: HR → Department head → Finance → Management. After the last approval the new salary becomes the pay rate on the effective date.</p></div>
    </section>
    <form method="post" action="salary_adjustments.php" enctype="multipart/form-data" class="emp-form" id="saForm" novalidate>
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="create">
      <div class="grid gap-5 xl:grid-cols-3">
        <div class="grid gap-5 content-start xl:col-span-2">
          <fieldset class="panel form-section"><legend>Employee and salary</legend>
            <label class="field"><span class="field__label">Employee</span>
              <select class="input" name="employee_id" id="saEmp"<?= ui_aria($err, 'employee_id') ?>>
                <option value="">Select an employee</option>
                <?php foreach ($emps as $e): ?>
                  <option value="<?= (int) $e['id'] ?>" data-salary="<?= e((string) $e['BasicSalary']) ?>" data-since="<?= e((string) $e['EffectiveDate']) ?>"
                    data-position="<?= e((string) $e['position']) ?>" data-grade="<?= e((string) $e['grade']) ?>" data-min="<?= e((string) $e['min_salary']) ?>" data-max="<?= e((string) $e['max_salary']) ?>"
                    data-open="<?= (int) $e['open_id'] ?>"<?= (int) $v['employee_id'] === (int) $e['id'] ? ' selected' : '' ?><?= $e['BasicSalary'] === null || $e['open_id'] ? ' disabled' : '' ?>>
                    <?= e($e['last_name'] . ', ' . $e['first_name'] . ' (' . $e['employee_no'] . ')') ?><?= $e['BasicSalary'] === null ? ' — no salary rate yet' : ($e['open_id'] ? ' — request already waiting' : '') ?></option>
                <?php endforeach; ?>
              </select><?= ui_err($err, 'employee_id') ?></label>
            <div class="sa-figures sa-figures--form">
              <div><span>Current salary</span><strong id="saCur">—</strong><small id="saSince"></small></div>
              <div class="is-new"><label for="saProp"><span>Proposed salary (monthly basic)</span></label>
                <input class="input sa-money" id="saProp" name="proposed_salary" inputmode="decimal" autocomplete="off" placeholder="0.00" value="<?= e((string) $v['proposed']) ?>"<?= ui_aria($err, 'proposed_salary') ?>><?= ui_err($err, 'proposed_salary') ?></div>
              <div id="saDiffBox"><span>Difference</span><strong id="saDiff">—</strong></div>
              <div id="saPctBox"><span>Percentage</span><strong id="saPct">—</strong></div>
            </div>
            <p class="field__hint" id="saGrade"></p>
          </fieldset>
          <fieldset class="panel form-section"><legend>Reason</legend>
            <div class="seg-choice sa-reasons<?= isset($err['reason']) ? ' has-error' : '' ?>">
              <?php foreach (SA_REASONS as $k => $l): ?><label class="choice-card"><input type="radio" name="reason" value="<?= $k ?>"<?= $v['reason'] === $k ? ' checked' : '' ?>><span><strong><?= e($l) ?></strong></span></label><?php endforeach; ?>
            </div><?= ui_err($err, 'reason') ?>
            <label class="field"><span class="field__label">Remarks / justification</span><textarea class="input" name="remarks" rows="4" maxlength="4000" placeholder="E.g. passed the 6-month probation with a rating of Very Satisfactory."><?= e((string) $v['remarks']) ?></textarea></label>
          </fieldset>
        </div>
        <div class="grid gap-5 content-start">
          <fieldset class="panel form-section"><legend>Effectivity</legend>
            <label class="field"><span class="field__label">Effective date</span><input class="input" type="date" name="effective_date" value="<?= e((string) $v['effective_date']) ?>"<?= ui_aria($err, 'effective_date') ?>><?= ui_err($err, 'effective_date') ?>
              <span class="field__hint">Payroll uses the new rate from this date. A date in the past is retroactive: earlier pay periods are not recomputed.</span></label>
          </fieldset>
          <fieldset class="panel form-section"><legend>Supporting documents</legend>
            <input class="input" type="file" name="docs[]" accept="application/pdf,image/jpeg,image/png" multiple aria-label="Supporting documents"<?= ui_aria($err, 'docs') ?>><?= ui_err($err, 'docs') ?>
            <span class="field__hint">E.g. performance evaluation, promotion memo, board resolution. PDF, JPG or PNG, up to 5 files of 5 MB.</span>
          </fieldset>
          <div class="form-actions"><a class="btn btn--ghost" href="salary_adjustments.php">Cancel</a><button class="btn btn--primary" type="submit" data-no-icon><?= icon('send') ?>Submit for approval</button></div>
        </div>
      </div>
    </form>
    <script>
    (() => {
      const sel = document.getElementById("saEmp"), prop = document.getElementById("saProp");
      const peso = (n) => "₱" + Math.abs(n).toLocaleString("en-PH", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
      const box = (id, up) => { const el = document.getElementById(id); el.classList.toggle("is-up", up === true); el.classList.toggle("is-down", up === false); };
      function calc() {
        const o = sel.selectedOptions[0];
        const cur = o && o.dataset.salary ? Number(o.dataset.salary) : null;
        const p = Number(String(prop.value).replace(/,/g, ""));
        document.getElementById("saCur").textContent = cur !== null ? peso(cur) : "—";
        document.getElementById("saSince").textContent = o && o.dataset.since ? "since " + new Date(o.dataset.since + "T00:00").toLocaleDateString("en-US", { month: "short", day: "numeric", year: "numeric" }) : "";
        const g = document.getElementById("saGrade");
        g.textContent = o && o.dataset.grade ? (o.dataset.position ? o.dataset.position + " · " : "") + "Salary grade " + o.dataset.grade + (o.dataset.min ? ": " + peso(Number(o.dataset.min)) + " – " + peso(Number(o.dataset.max)) : "") : (o && o.dataset.position ? o.dataset.position : "");
        if (cur !== null && p > 0) {
          const d = p - cur, pct = cur > 0 ? d / cur * 100 : 0;
          document.getElementById("saDiff").textContent = (d >= 0 ? "+" : "−") + peso(d);
          document.getElementById("saPct").textContent = (pct >= 0 ? "+" : "−") + Math.abs(pct).toFixed(2) + "%";
          box("saDiffBox", d >= 0); box("saPctBox", d >= 0);
          if (o.dataset.max && (p > Number(o.dataset.max) || (o.dataset.min && p < Number(o.dataset.min)))) g.textContent += " — the proposed salary is outside this range";
        } else {
          document.getElementById("saDiff").textContent = "—"; document.getElementById("saPct").textContent = "—"; box("saDiffBox", null); box("saPctBox", null);
        }
      }
      sel.addEventListener("change", calc); prop.addEventListener("input", calc); calc();
    })();
    </script>
    <?php
    layout_end();
    exit;
}

// ------------------------------------------------------------------ salary history report
$tab = (string) ($_GET['tab'] ?? 'requests');
if ($tab === 'history') {
    if (!$canView) require_permission('salary.view');
    $f = ['employee' => get_id('employee'), 'dept' => get_id('dept'), 'reason' => isset(SA_REASONS[$_GET['reason'] ?? '']) ? $_GET['reason'] : '',
          'from' => valid_date($_GET['from'] ?? '') ?? '', 'to' => valid_date($_GET['to'] ?? '') ?? ''];
    $rows = sa_history($f);
    if (($_GET['export'] ?? '') === 'csv') {
        audit(null, $uid, 'salary_adjustments', 0, 'history_export', ['rows' => count($rows)] + $f);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="salary-history_' . date('Y-m-d') . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Effective Date', 'Employee ID', 'Employee', 'Department', 'Previous Salary', 'New Salary', 'Difference', 'Percent', 'Reason', 'Approved By', 'Status']);
        foreach ($rows as $r) fputcsv($out, array_map('csv_safe', [$r['effective_date'], $r['employee_no'], $r['last_name'] . ', ' . $r['first_name'], (string) $r['dept'],
            $r['current_salary'], $r['proposed_salary'], $r['difference'], $r['percent_increase'], SA_REASONS[$r['reason']] ?? $r['reason'], (string) $r['approved_by_name'], $r['status']]));
        fclose($out);
        exit;
    }
    $empOpts = [];
    foreach (db_rows('SELECT id, employee_no, first_name, last_name FROM employees WHERE deleted_at IS NULL AND ' . company_filter('company_id') . ' ORDER BY last_name, first_name') as $e) $empOpts[(int) $e['id']] = $e['last_name'] . ', ' . $e['first_name'] . ' (' . $e['employee_no'] . ')';
    $depts = [];
    foreach (db_rows("SELECT id, name FROM org_units WHERE unit_type IN ('department','section') AND " . company_filter('company_id') . ' ORDER BY name') as $d) $depts[(int) $d['id']] = $d['name'];
    $q = fn (array $o) => 'salary_adjustments.php?' . http_build_query(array_filter(array_merge(['tab' => 'history'] + $f, $o), fn ($x) => $x !== null && $x !== ''));
    $one = $f['employee'] ? db_row('SELECT e.*, p.title AS position FROM employees e LEFT JOIN positions p ON p.id = e.position_id WHERE e.id = ? AND ' . company_filter('e.company_id'), [$f['employee']]) : null;
    $sumInc = array_sum(array_map(fn ($r) => (float) $r['difference'], $rows));
    layout_start('Salary history', 'salary_history');
    ?>
    <section class="page-head no-print"><div><h1>Salary history</h1><p class="muted">Every approved salary adjustment. The previous rates also stay on each employee's Compensation tab.</p></div>
      <div class="page-actions"><a class="btn btn--ghost" href="<?= e($q(['export' => 'csv'])) ?>" data-no-icon><?= icon('download') ?>Export CSV</a>
        <button type="button" class="btn btn--primary" onclick="window.print()" data-no-icon><?= icon('printer') ?>Print / PDF</button></div></section>
    <section class="panel no-print">
      <form method="get" action="salary_adjustments.php" class="filters filters--wrap"><input type="hidden" name="tab" value="history">
        <label class="field"><span class="field__label">Employee</span><select class="input" name="employee"><?= ui_options($empOpts, $f['employee'] ?? '', 'All') ?></select></label>
        <?php if ($depts): ?><label class="field"><span class="field__label">Department</span><select class="input" name="dept"><?= ui_options($depts, $f['dept'] ?? '', 'All') ?></select></label><?php endif; ?>
        <label class="field"><span class="field__label">Reason</span><select class="input" name="reason"><?= ui_options(SA_REASONS, $f['reason'], 'All') ?></select></label>
        <label class="field"><span class="field__label">Effective from</span><input class="input" type="date" name="from" value="<?= e($f['from']) ?>"></label>
        <label class="field"><span class="field__label">to</span><input class="input" type="date" name="to" value="<?= e($f['to']) ?>"></label>
        <div class="filters__go"><button class="btn btn--primary" type="submit" data-no-icon><?= icon('filter') ?>Show</button></div>
      </form>
    </section>
    <section class="panel report">
      <header class="report__head"><h2>Salary history</h2>
        <p class="muted"><?= $one ? e($one['last_name'] . ', ' . $one['first_name'] . ' · ' . $one['employee_no'] . ($one['position'] ? ' · ' . $one['position'] : '')) : 'All employees' ?>
          <?= $f['from'] || $f['to'] ? ' · ' . e(($f['from'] ? fmt_date($f['from']) : '…') . ' – ' . ($f['to'] ? fmt_date($f['to']) : '…')) : '' ?> · printed <?= e(date('M j, Y')) ?></p></header>
      <?php if (!$rows): ?><p class="empty">No approved salary adjustments for these filters.</p><?php else: ?>
      <div class="table-wrap"><table class="data" data-datatable data-order='[[0,"desc"]]' data-page-length="50">
        <thead><tr><th scope="col">Effective Date</th><?php if (!$one): ?><th scope="col">Employee</th><?php endif; ?><th scope="col" class="num">Previous Salary</th><th scope="col" class="num">New Salary</th>
          <th scope="col" class="num">Difference</th><th scope="col">Reason</th><th scope="col">Approved By</th><th scope="col">Status</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
          <tr><td data-order="<?= e($r['effective_date']) ?>"><a href="salary_adjustments.php?id=<?= (int) $r['id'] ?>"><?= e(fmt_date($r['effective_date'])) ?></a></td>
            <?php if (!$one): ?><td><span class="emp-name"><?= e($r['last_name'] . ', ' . $r['first_name']) ?></span><span class="emp-no"><?= e($r['employee_no'] . ($r['dept'] ? ' · ' . $r['dept'] : '')) ?></span></td><?php endif; ?>
            <td class="num"><?= e(peso_fmt($r['current_salary'])) ?></td><td class="num strong"><?= e(peso_fmt($r['proposed_salary'])) ?></td>
            <td class="num <?= (float) $r['difference'] >= 0 ? 'pos' : 'neg' ?>"><?= (float) $r['difference'] >= 0 ? '+' : '−' ?><?= e(peso_fmt(abs((float) $r['difference']))) ?><span class="emp-no"><?= e(rtrim(rtrim(number_format((float) $r['percent_increase'], 2), '0'), '.')) ?>%</span></td>
            <td><?= e(SA_REASONS[$r['reason']] ?? $r['reason']) ?></td>
            <td><?= e((string) $r['approved_by_name']) ?><span class="emp-no"><?= $r['approved_at'] ? e(fmt_date($r['approved_at'])) : '' ?></span></td>
            <td><?= sa_chip($r['status']) ?></td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
      <p class="muted small"><?= count($rows) ?> adjustment(s) · total monthly change <?= e(peso_fmt($sumInc)) ?></p><?php endif; ?>
    </section>
    <?php
    layout_end();
    exit;
}

// ------------------------------------------------------------------ requests list
if (!$canView) {
    // Department heads and other approvers without salary.view reach requests from their Approvals inbox
    redirect('approvals.php');
}
$status = (string) ($_GET['status'] ?? '');
$statuses = ['pending' => 'For approval', 'approved' => 'Approved · scheduled', 'applied' => 'Applied', 'rejected' => 'Rejected'];
if ($status !== '' && !isset($statuses[$status])) $status = '';
$where = [company_filter('s.company_id')];
$p = [];
if ($status) { $where[] = 's.status = ?'; $p[] = $status; }
$rows = db_rows('SELECT s.*, e.employee_no, e.first_name, e.last_name, ou.name AS dept, ur.name AS requested_by_name
                 FROM salary_adjustments s JOIN employees e ON e.id = s.employee_id LEFT JOIN org_units ou ON ou.id = e.org_unit_id
                 LEFT JOIN users ur ON ur.id = s.requested_by WHERE ' . implode(' AND ', $where) . ' ORDER BY s.created_at DESC LIMIT 1000', $p);
$k = ['pending' => 0, 'approved' => 0, 'applied_year' => 0, 'increase_year' => 0.0];
foreach (db_rows('SELECT status, effective_date, difference FROM salary_adjustments s WHERE ' . company_filter('s.company_id')) as $r) {
    if ($r['status'] === 'pending') $k['pending']++;
    if ($r['status'] === 'approved') $k['approved']++;
    if (in_array($r['status'], ['approved', 'applied'], true) && substr($r['effective_date'], 0, 4) === date('Y')) { $k['applied_year']++; $k['increase_year'] += (float) $r['difference']; }
}
$steps = [];
foreach ($rows as $r) if ($r['status'] === 'pending' && ($req = approval_for('salary_adjustment', (int) $r['id'])) && ($pa = approval_pending_action((int) $req['id']))) $steps[(int) $r['id']] = step_label($pa);
layout_start('Salary adjustments', 'salary');
?>
<section class="page-head"><div><h1>Salary adjustments</h1>
  <p class="muted">Requests, approvals (HR → Department head → Finance → Management) and automatic effectivity in payroll.</p></div>
  <?php if ($canRequest): ?><div class="page-actions"><a class="btn btn--primary" href="salary_adjustments.php?action=new" data-no-icon><?= icon('plus') ?>New request</a></div><?php endif; ?>
</section>
<div class="kpis kpis--cards dl-kpis">
  <a class="kpi kpi--warn" href="salary_adjustments.php?status=pending"><span class="kpi__label">For approval</span><span class="kpi__value"><?= $k['pending'] ?></span></a>
  <a class="kpi kpi--info" href="salary_adjustments.php?status=approved"><span class="kpi__label">Approved · waiting for effectivity</span><span class="kpi__value"><?= $k['approved'] ?></span></a>
  <a class="kpi" href="salary_adjustments.php?tab=history&amp;from=<?= date('Y') ?>-01-01"><span class="kpi__label">Adjustments in <?= date('Y') ?></span><span class="kpi__value"><?= $k['applied_year'] ?></span></a>
  <div class="kpi kpi--violet"><span class="kpi__label">Monthly payroll change <?= date('Y') ?></span><span class="kpi__value"><?= e(peso_fmt($k['increase_year'])) ?></span></div>
</div>
<section class="panel">
  <div class="panel__head"><h2><?= e($status ? $statuses[$status] : 'All requests') ?></h2>
    <form method="get" action="salary_adjustments.php" class="filters"><select class="input" name="status" aria-label="Status" onchange="this.form.submit()"><?= ui_options($statuses, $status, 'All statuses') ?></select></form></div>
  <?php if (!$rows): ?><p class="empty">No salary adjustment requests<?= $status ? ' with this status' : '' ?>.<?= $canRequest ? ' <a href="salary_adjustments.php?action=new">File the first request</a>.' : '' ?></p><?php else: ?>
  <div class="table-wrap"><table class="data" data-datatable data-order='[[6,"desc"]]'>
    <thead><tr><th scope="col">Employee</th><th scope="col" class="num">Current</th><th scope="col" class="num">Proposed</th><th scope="col" class="num">Difference</th><th scope="col">Reason</th><th scope="col">Effective</th><th scope="col">Filed</th><th scope="col">Status</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr><td><a class="emp-name" href="salary_adjustments.php?id=<?= (int) $r['id'] ?>"><?= e($r['last_name'] . ', ' . $r['first_name']) ?></a><span class="emp-no"><?= e($r['employee_no'] . ($r['dept'] ? ' · ' . $r['dept'] : '')) ?></span></td>
        <td class="num"><?= e(peso_fmt($r['current_salary'])) ?></td><td class="num strong"><?= e(peso_fmt($r['proposed_salary'])) ?></td>
        <td class="num <?= (float) $r['difference'] >= 0 ? 'pos' : 'neg' ?>" data-order="<?= e((string) $r['difference']) ?>"><?= (float) $r['difference'] >= 0 ? '+' : '−' ?><?= e(peso_fmt(abs((float) $r['difference']))) ?><span class="emp-no"><?= e(rtrim(rtrim(number_format((float) $r['percent_increase'], 2), '0'), '.')) ?>%</span></td>
        <td><?= e(SA_REASONS[$r['reason']] ?? $r['reason']) ?></td>
        <td data-order="<?= e($r['effective_date']) ?>"><?= e(fmt_date($r['effective_date'])) ?></td>
        <td data-order="<?= e($r['created_at']) ?>"><?= e(fmt_date($r['created_at'])) ?><span class="emp-no"><?= e((string) $r['requested_by_name']) ?></span></td>
        <td><?= sa_chip($r['status']) ?><?= isset($steps[(int) $r['id']]) ? '<span class="emp-no">' . e($steps[(int) $r['id']]) . '</span>' : '' ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div><?php endif; ?>
</section>
<?php layout_end();
