<?php
/**
 * attendance_exceptions.php — supervisor dashboard and workflow for attendance exceptions (sections 18 and 20).
 *   (no params)  exceptions of the team (supervisor) or everyone (HR): missing logs, late, undertime, absence, unapproved overtime,
 *                schedule discrepancies, location / verification exceptions — filter by type and status
 *   ?id=ID       one exception: details, explanation, decisions, actions
 *   ?mine=1      the signed-in employee's exceptions — write explanations
 * Actions: Approve · Reject · Request explanation · Correct time / Add manual log · Escalate to HR (see includes/exceptions_lib.php).
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/hrx_lib.php';
require_once __DIR__ . '/includes/exceptions_lib.php';

$user = require_login();
ensure_permissions();
exc_schema();
$uid = (int) $user['id'];
$isHr = user_can('attendance.manage');
$teamIds = (!$isHr && user_can('team.view')) ? array_map('intval', team_employee_ids($user)) : [];
$me = (int) ($user['employee_id'] ?? 0);
if ($isHr || $teamIds) exc_detect(7);

/** May the user act (as supervisor or HR) on this exception? Never on their own. */
function exc_can_manage(array $x, bool $isHr, array $teamIds, int $me): bool
{
    if ((int) $x['employee_id'] === $me) return false;
    return $isHr || in_array((int) $x['employee_id'], $teamIds, true);
}

function exc_notify_supervisor(array $x, string $title, string $body): void
{
    $to = [];
    if ($x['supervisor_id'] && ($u = user_of_employee((int) $x['supervisor_id']))) $to[] = $u;
    if (!$to) $to = hr_user_ids((int) $x['company_id']);
    foreach ($to as $u) notify_user((int) $u, (int) $x['company_id'], 'attendance', $title, $body, 'attendance_exceptions.php?id=' . (int) $x['id'], 'exc_sup:' . (int) $x['id'] . ':' . md5($title));
}

// ------------------------------------------------------------------ POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect('attendance_exceptions.php'); }
    $x = exc_find(post_id('id') ?? 0);
    if (!$x) { flash('bad', 'Exception not found.'); redirect('attendance_exceptions.php'); }
    $op = (string) ($_POST['op'] ?? '');
    $xid = (int) $x['id'];
    $back = 'attendance_exceptions.php?id=' . $xid;
    $remarks = trim(limit_text((string) ($_POST['remarks'] ?? ''), 1000)) ?: null;
    $name = $x['first_name'] . ' ' . $x['last_name'];
    $open = in_array($x['status'], EXC_OPEN, true);

    if ($op === 'explain') {
        if ((int) $x['employee_id'] !== $me || !in_array($x['status'], ['open', 'explanation_requested'], true)) { flash('bad', 'Nothing to explain here.'); redirect('attendance_exceptions.php?mine=1'); }
        $text = trim(limit_text((string) ($_POST['explanation'] ?? ''), 2000));
        if (mb_strlen_safe($text) < 5) { flash('bad', 'Write your explanation.'); redirect('attendance_exceptions.php?mine=1#x' . $xid); }
        db_exec("UPDATE attendance_exceptions SET explanation = ?, explained_at = NOW(), status = 'explained' WHERE id = ?", [$text, $xid]);
        audit((int) $x['company_id'], $uid, 'attendance_exceptions', $xid, 'explained', []);
        exc_notify_supervisor($x, 'Explanation received: ' . $name, EXC_TYPES[$x['exc_type']] . ' on ' . date('M j', strtotime($x['work_date'])) . '.');
        flash('ok', 'Thank you. Your explanation was sent to your supervisor.');
        redirect('attendance_exceptions.php?mine=1');
    }

    if (!exc_can_manage($x, $isHr, $teamIds, $me)) { flash('bad', 'You cannot act on this exception.'); redirect('attendance_exceptions.php'); }
    if (!$open && $op !== 'reopen') { flash('bad', 'This exception is already closed.'); redirect($back); }

    if ($op === 'request_explanation') {
        db_exec("UPDATE attendance_exceptions SET status = 'explanation_requested', requested_by = ?, requested_at = NOW() WHERE id = ?", [$uid, $xid]);
        if ($u = user_of_employee((int) $x['employee_id'])) notify_user($u, (int) $x['company_id'], 'attendance', 'Please explain: ' . EXC_TYPES[$x['exc_type']] . ' on ' . date('M j', strtotime($x['work_date'])),
                                                           $x['details'] . ($remarks ? ' — ' . $remarks : ''), 'attendance_exceptions.php?mine=1', 'exc_req:' . $xid . ':' . time());
        audit((int) $x['company_id'], $uid, 'attendance_exceptions', $xid, 'explanation_requested', ['remarks' => $remarks]);
        flash('ok', 'The employee was asked to explain.');
    } elseif ($op === 'escalate') {
        db_exec("UPDATE attendance_exceptions SET status = 'escalated', escalated_by = ?, escalated_at = NOW(), supervisor_remarks = COALESCE(?, supervisor_remarks) WHERE id = ?", [$uid, $remarks, $xid]);
        foreach (hr_user_ids((int) $x['company_id']) as $u) notify_user($u, (int) $x['company_id'], 'attendance', 'Escalated to HR: ' . $name, EXC_TYPES[$x['exc_type']] . ' on ' . date('M j', strtotime($x['work_date'])) . ($remarks ? ' — ' . $remarks : ''), $back, 'exc_esc:' . $xid);
        audit((int) $x['company_id'], $uid, 'attendance_exceptions', $xid, 'escalated', ['remarks' => $remarks]);
        flash('ok', 'Escalated to HR.');
    } elseif ($op === 'approve' || $op === 'reject') {
        if ($op === 'reject' && !$remarks) { flash('bad', 'Give the reason.'); redirect($back); }
        if ($x['exc_type'] === 'location' && !$isHr) {
            // Geofence workflow: the supervisor reviews, HR approves
            db_exec("UPDATE attendance_exceptions SET supervisor_decision = ?, supervisor_remarks = ?, supervisor_by = ?, supervisor_at = NOW(), status = 'escalated', escalated_by = ?, escalated_at = NOW() WHERE id = ?",
                    [$op === 'approve' ? 'endorsed' : 'rejected', $remarks, $uid, $uid, $xid]);
            foreach (hr_user_ids((int) $x['company_id']) as $u) notify_user($u, (int) $x['company_id'], 'attendance', 'For HR approval: location exception of ' . $name, 'Supervisor ' . ($op === 'approve' ? 'endorsed' : 'recommends rejecting') . ' it.', $back, 'exc_hr:' . $xid);
            audit((int) $x['company_id'], $uid, 'attendance_exceptions', $xid, 'supervisor_' . $op, ['remarks' => $remarks]);
            flash('ok', 'Reviewed. It goes to HR for approval.');
        } else {
            $final = $op === 'approve' ? 'approved' : 'rejected';
            if ($isHr) db_exec('UPDATE attendance_exceptions SET hr_decision = ?, hr_remarks = ?, hr_by = ?, hr_at = NOW(), status = ? WHERE id = ?', [$final, $remarks, $uid, $final, $xid]);
            else db_exec('UPDATE attendance_exceptions SET supervisor_decision = ?, supervisor_remarks = ?, supervisor_by = ?, supervisor_at = NOW(), status = ? WHERE id = ?', [$final, $remarks, $uid, $final, $xid]);
            if ($x['exc_type'] === 'location' && $x['punch_id']) {
                // HR decision on the flagged punch: valid (counts) or rejected (no longer counts); the day is recomputed
                db_exec('UPDATE attendance_punches SET status = ? WHERE id = ? AND employee_id = ?', [$final === 'approved' ? 'valid' : 'rejected', (int) $x['punch_id'], (int) $x['employee_id']]);
                if ($emp = att_employee((int) $x['employee_id'])) att_recompute_day($emp, $x['work_date']);
            }
            if ($u = user_of_employee((int) $x['employee_id'])) notify_user($u, (int) $x['company_id'], 'attendance', EXC_TYPES[$x['exc_type']] . ' on ' . date('M j', strtotime($x['work_date'])) . ': ' . $final, (string) $remarks, 'attendance_exceptions.php?mine=1', 'exc_fin:' . $xid);
            audit((int) $x['company_id'], $uid, 'attendance_exceptions', $xid, $final, ['remarks' => $remarks, 'by' => $isHr ? 'hr' : 'supervisor']);
            flash('ok', ucfirst($final) . '.' . ($x['exc_type'] === 'location' ? ($final === 'approved' ? ' The punch counts as valid.' : ' The punch no longer counts.') : ''));
        }
    } elseif ($op === 'correct') {
        $step = (int) ($_POST['step'] ?? 0);
        $time = (string) ($_POST['time'] ?? '');
        $reason = trim(limit_text((string) ($_POST['reason'] ?? ''), 1000));
        if (!isset(ATT_STEPS[$step]) || !preg_match('/^\d{2}:\d{2}$/', $time) || mb_strlen_safe($reason) < 5) { flash('bad', 'Choose the punch, the correct time and the reason.'); redirect($back . '#correct'); }
        $at = $x['work_date'] . ' ' . $time . ':00';
        if (in_array($step, [5, 6], true) && $time < '06:00') $at = date('Y-m-d', strtotime($x['work_date'] . ' +1 day')) . ' ' . $time . ':00';   // overtime after midnight
        $emp = att_employee((int) $x['employee_id']);
        try {
            $cid = exc_correct($emp, $x['work_date'], $step, $at, $reason, $uid);
        } catch (Throwable $ex) {
            flash('bad', $ex instanceof RuntimeException || $ex instanceof InvalidArgumentException ? $ex->getMessage() : 'Not corrected.'); redirect($back . '#correct');
        }
        if ($isHr) db_exec("UPDATE attendance_exceptions SET status = 'corrected', correction_id = ?, hr_by = ?, hr_at = NOW(), hr_decision = 'corrected', hr_remarks = ? WHERE id = ?", [$cid, $uid, $reason, $xid]);
        else db_exec("UPDATE attendance_exceptions SET status = 'corrected', correction_id = ?, supervisor_by = ?, supervisor_at = NOW(), supervisor_decision = 'corrected', supervisor_remarks = ? WHERE id = ?", [$cid, $uid, $reason, $xid]);
        if ($u = user_of_employee((int) $x['employee_id'])) notify_user($u, (int) $x['company_id'], 'attendance', 'Time corrected: ' . date('M j', strtotime($x['work_date'])), ATT_STEPS[$step]['label'] . ' set to ' . date('g:i A', strtotime($at)) . '. ' . $reason, 'attendance_history.php', 'exc_cor:' . $xid);
        audit((int) $x['company_id'], $uid, 'attendance_exceptions', $xid, 'corrected', ['correction_id' => $cid, 'step' => $step, 'time' => $at]);
        flash('ok', 'Time corrected and recorded in the audit trail. The day was recomputed.');
    }
    redirect($back);
}

// ------------------------------------------------------------------ mine
if (!empty($_GET['mine']) || (!$isHr && !$teamIds)) {
    $rows = $me ? db_rows('SELECT * FROM attendance_exceptions WHERE employee_id = ? ORDER BY FIELD(status, \'explanation_requested\', \'open\', \'explained\', \'escalated\') DESC, work_date DESC LIMIT 200', [$me]) : [];
    usort($rows, fn ($a, $b) => [(int) !in_array($a['status'], ['explanation_requested', 'open'], true), $b['work_date']] <=> [(int) !in_array($b['status'], ['explanation_requested', 'open'], true), $a['work_date']]);
    layout_start('My attendance exceptions', 'my_exceptions');
    ?>
    <section class="page-head"><div><h1>My attendance exceptions</h1><p class="muted">Late, undertime, absences, missing logs and punches outside the work site. Explain the ones your supervisor asks about.</p></div></section>
    <section class="panel"><?php if (!$rows): ?><p class="empty">Nothing to explain. 👍</p><?php else: ?><ul class="line-list exc-mine">
      <?php foreach ($rows as $r): $ask = in_array($r['status'], ['explanation_requested', 'open'], true); ?>
        <li id="x<?= (int) $r['id'] ?>"><strong><?= e(fmt_date($r['work_date'], 'D, M j')) ?> · <?= e(EXC_TYPES[$r['exc_type']] ?? $r['exc_type']) ?></strong> <?= hrx_chip(EXC_STATUS, $r['status']) ?>
          <br><span class="small muted"><?= e($r['details']) ?></span>
          <?php if ($r['explanation']): ?><br><span class="small"><strong>Your explanation:</strong> <?= e($r['explanation']) ?></span><?php endif; ?>
          <?php $dec = $r['hr_remarks'] ?: $r['supervisor_remarks']; if ($dec && !$ask): ?><br><span class="small"><strong>Remarks:</strong> <?= e($dec) ?></span><?php endif; ?>
          <?php if ($ask): ?><form method="post" action="attendance_exceptions.php" class="emp-form mt-3"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="explain"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
            <label class="field"><span class="field__label">Your explanation</span><textarea class="input" name="explanation" rows="2" maxlength="2000" required></textarea></label>
            <button class="btn btn--primary btn--sm" type="submit">Send explanation</button></form><?php endif; ?></li>
      <?php endforeach; ?></ul><?php endif; ?></section>
    <?php
    layout_end();
    exit;
}

// ------------------------------------------------------------------ one exception
if ($id = get_id('id')) {
    $x = exc_find($id);
    if (!$x || (!exc_can_manage($x, $isHr, $teamIds, $me) && (int) $x['employee_id'] !== $me)) { flash('bad', 'Exception not found.'); redirect('attendance_exceptions.php'); }
    $canAct = exc_can_manage($x, $isHr, $teamIds, $me) && in_array($x['status'], EXC_OPEN, true);
    $day = att_days(att_employees([(int) $x['employee_id']]), $x['work_date'], $x['work_date'], true)[0] ?? null;
    $punch = $x['punch_id'] ? db_row('SELECT p.*, wl.name AS site FROM attendance_punches p LEFT JOIN work_locations wl ON wl.id = p.work_location_id WHERE p.id = ?', [(int) $x['punch_id']]) : null;
    $corr = $x['correction_id'] ? db_row('SELECT t.*, ur.name AS req_name, ua.name AS appr_name FROM time_corrections t LEFT JOIN users ur ON ur.id = t.requested_by LEFT JOIN users ua ON ua.id = t.approved_by WHERE t.id = ?', [(int) $x['correction_id']]) : null;
    layout_start('Attendance exception', 'exceptions');
    ?>
    <section class="page-head"><div><p class="crumbs"><a href="attendance_exceptions.php">Attendance exceptions</a> / #<?= (int) $x['id'] ?></p>
      <h1><?= e(EXC_TYPES[$x['exc_type']] ?? $x['exc_type']) ?> · <?= e($x['first_name'] . ' ' . $x['last_name']) ?> <?= hrx_chip(EXC_STATUS, $x['status']) ?></h1>
      <p class="muted"><?= e($x['employee_no']) ?> · <?= e((string) $x['dept']) ?> · <?= e(fmt_date($x['work_date'], 'l, F j, Y')) ?></p></div></section>
    <div class="grid gap-5 xl:grid-cols-3">
      <div class="grid gap-5 content-start xl:col-span-2">
        <section class="panel"><h2>Details</h2><dl class="facts">
          <div><dt>Exception</dt><dd><?= e($x['details']) ?></dd></div>
          <?php if ($day): ?><div><dt>Schedule</dt><dd><?= e(att_schedule_text($day['schedule'], true)) ?></dd></div>
            <div><dt>Punches</dt><dd><?php $ps = []; foreach ($day['punches'] as $s => $p) $ps[] = ATT_STEPS[$s]['label'] . ' ' . date('g:i A', strtotime($p['punched_at'])) . ($p['status'] === 'flagged' ? ' ⚑' : ''); echo e($ps ? implode(' · ', $ps) : 'None'); ?></dd></div>
            <div><dt>Day status</dt><dd><?= e($day['status']) ?> · late <?= (int) $day['calc']['late'] ?> min · undertime <?= (int) $day['calc']['undertime'] ?> min</dd></div><?php endif; ?>
          <?php if ($punch): ?><div><dt>Punch checked</dt><dd><?= e(date('g:i A', strtotime($punch['punched_at']))) ?> · <?= e($punch['site'] ?? 'no work site') ?> · <?= e(implode('; ', exc_punch_reasons($punch))) ?> · now <strong><?= e($punch['status']) ?></strong>
            <?php if ($punch['snapshot_path'] ?? null): ?> · <a href="private_file.php?punch=<?= (int) $punch['id'] ?>" target="_blank" rel="noopener">selfie</a><?php endif; ?>
            <?php if ($punch['liveness_snapshot_path'] ?? null): ?> · <a href="private_file.php?punch_live=<?= (int) $punch['id'] ?>" target="_blank" rel="noopener">liveness frame</a><?php endif; ?>
            <?php if ($punch['liveness_result'] ?? null): ?> · liveness <strong><?= e($punch['liveness_result']) ?></strong><?= $punch['liveness_score'] !== null ? ' (' . e(number_format((float) $punch['liveness_score'], 2)) . ')' : '' ?><?php endif; ?></dd></div><?php endif; ?>
        </dl></section>
        <section class="panel"><h2>Workflow</h2><ol class="er-timeline">
          <li class="er-ev"><div class="er-ev__head"><strong>Detected</strong><span class="muted small"><?= e(fmt_date($x['created_at'], 'M j, g:i A')) ?></span></div></li>
          <?php if ($x['requested_at']): ?><li class="er-ev er-ev--nte"><div class="er-ev__head"><strong>Explanation requested</strong><span class="muted small"><?= e(fmt_date($x['requested_at'], 'M j, g:i A')) ?><?= $x['requested_by_name'] ? ' · ' . e($x['requested_by_name']) : ' · automatic' ?></span></div></li><?php endif; ?>
          <?php if ($x['explained_at']): ?><li class="er-ev er-ev--employee_response"><div class="er-ev__head"><strong>Employee explanation</strong><span class="muted small"><?= e(fmt_date($x['explained_at'], 'M j, g:i A')) ?></span></div><p class="wrap"><?= nl2br(e((string) $x['explanation'])) ?></p></li><?php endif; ?>
          <?php if ($x['supervisor_at']): ?><li class="er-ev"><div class="er-ev__head"><strong>Supervisor: <?= e(ucfirst((string) $x['supervisor_decision'])) ?></strong><span class="muted small"><?= e(fmt_date($x['supervisor_at'], 'M j, g:i A')) ?> · <?= e((string) $x['supervisor_name']) ?></span></div><?php if ($x['supervisor_remarks']): ?><p class="wrap"><?= e($x['supervisor_remarks']) ?></p><?php endif; ?></li><?php endif; ?>
          <?php if ($x['escalated_at']): ?><li class="er-ev er-ev--nte"><div class="er-ev__head"><strong>Escalated to HR</strong><span class="muted small"><?= e(fmt_date($x['escalated_at'], 'M j, g:i A')) ?></span></div></li><?php endif; ?>
          <?php if ($x['hr_at']): ?><li class="er-ev er-ev--decision"><div class="er-ev__head"><strong>HR: <?= e(ucfirst((string) $x['hr_decision'])) ?></strong><span class="muted small"><?= e(fmt_date($x['hr_at'], 'M j, g:i A')) ?> · <?= e((string) $x['hr_name']) ?></span></div><?php if ($x['hr_remarks']): ?><p class="wrap"><?= e($x['hr_remarks']) ?></p><?php endif; ?></li><?php endif; ?>
        </ol>
        <?php if ($corr): ?><h3 class="mt-3">Audit trail of the correction</h3><dl class="facts">
          <div><dt>Original time</dt><dd><?= $corr['original_time'] ? e(fmt_date($corr['original_time'], 'M j, Y g:i A')) : 'None (manual log added)' ?></dd></div>
          <div><dt>Revised time</dt><dd><?= e(fmt_date($corr['revised_time'], 'M j, Y g:i A')) ?></dd></div>
          <div><dt>Reason</dt><dd><?= e($corr['reason']) ?></dd></div>
          <div><dt>Requested by · approved by</dt><dd><?= e((string) $corr['req_name']) ?> · <?= e((string) $corr['appr_name']) ?></dd></div>
          <div><dt>Date / time</dt><dd><?= e(fmt_date($corr['approved_at'], 'M j, Y g:i A')) ?></dd></div></dl><?php endif; ?>
        </section>
      </div>
      <div class="grid gap-5 content-start">
        <?php if ($canAct): $locSup = $x['exc_type'] === 'location' && !$isHr; ?>
          <form method="post" action="attendance_exceptions.php" class="panel emp-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="id" value="<?= (int) $x['id'] ?>">
            <h2>Decide</h2><?php if ($x['exc_type'] === 'location'): ?><p class="muted small">Employee explanation → supervisor review → HR approval.</p><?php endif; ?>
            <label class="field"><span class="field__label">Remarks (required to reject)</span><textarea class="input" name="remarks" rows="2" maxlength="1000"></textarea></label>
            <div class="sa-decide__btns"><button class="btn btn--primary btn--sm" type="submit" name="op" value="approve"><?= $locSup ? 'Endorse to HR' : 'Approve' ?></button>
              <button class="btn btn--danger btn--sm" type="submit" name="op" value="reject"><?= $locSup ? 'Recommend rejecting' : 'Reject' ?></button></div>
            <div class="sa-decide__btns mt-3"><?php if ($x['status'] !== 'explanation_requested'): ?><button class="btn btn--ghost btn--sm" type="submit" name="op" value="request_explanation">Request explanation</button><?php endif; ?>
              <?php if (!$isHr && $x['status'] !== 'escalated'): ?><button class="btn btn--ghost btn--sm" type="submit" name="op" value="escalate">Escalate to HR</button><?php endif; ?></div></form>
          <?php if ($x['exc_type'] !== 'location' || $isHr): ?>
          <form method="post" action="attendance_exceptions.php" class="panel emp-form" id="correct"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="correct"><input type="hidden" name="id" value="<?= (int) $x['id'] ?>">
            <h2>Correct time / add manual log</h2>
            <div class="form-grid"><label class="field"><span class="field__label">Punch</span><select class="input" name="step"><?php foreach (ATT_STEPS as $s => $st): ?><option value="<?= $s ?>"><?= e($st['label']) ?><?= $day && isset($day['punches'][$s]) ? ' (now ' . e(date('g:i A', strtotime($day['punches'][$s]['punched_at']))) . ')' : ' (missing)' ?></option><?php endforeach; ?></select></label>
              <label class="field"><span class="field__label">Correct time</span><input class="input" type="time" name="time" required></label></div>
            <label class="field"><span class="field__label">Reason</span><input class="input" name="reason" maxlength="1000" required placeholder="e.g. Kiosk was offline; confirmed by the guard's logbook"></label>
            <p class="muted small">Recorded with the original and revised time, reason, who requested and approved it, and when. Payroll-locked days cannot be changed.</p>
            <button class="btn btn--primary btn--sm" type="submit">Correct</button></form>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    </div>
    <?php
    layout_end();
    exit;
}

// ------------------------------------------------------------------ dashboard
$type = isset(EXC_TYPES[$_GET['type'] ?? '']) ? $_GET['type'] : '';
$status = ($_GET['status'] ?? 'open') === 'all' ? 'all' : (isset(EXC_STATUS[$_GET['status'] ?? '']) ? $_GET['status'] : 'open');
$w = [company_filter('x.company_id')]; $p = [];
if (!$isHr) { $w[] = 'x.employee_id IN (' . db_in(count($teamIds)) . ')'; $p = $teamIds; }
if ($type) { $w[] = 'x.exc_type = ?'; $p[] = $type; }
if ($status === 'open') { $w[] = 'x.status IN (' . db_in(count(EXC_OPEN)) . ')'; $p = array_merge($p, EXC_OPEN); }
elseif ($status !== 'all') { $w[] = 'x.status = ?'; $p[] = $status; }
$rows = db_rows('SELECT x.*, e.first_name, e.last_name, e.employee_no, ou.name AS dept FROM attendance_exceptions x JOIN employees e ON e.id = x.employee_id LEFT JOIN org_units ou ON ou.id = e.org_unit_id
                 WHERE ' . implode(' AND ', $w) . ' ORDER BY x.work_date DESC, e.last_name LIMIT 1000', $p);
$cnt = exc_counts($isHr ? null : $teamIds);
layout_start('Attendance exceptions', 'exceptions');
?>
<section class="page-head"><div><h1>Attendance exceptions</h1><p class="muted"><?= $isHr ? 'Every employee.' : 'Your team.' ?> Detected automatically from the time records. Approve, reject, request an explanation, correct the time, or escalate to HR.</p></div></section>
<div class="kpis kpis--cards dl-kpis">
  <?php foreach (['missing' => 'Missing logs', 'late' => 'Late', 'undertime' => 'Undertime', 'absence' => 'Absence', 'overtime' => 'Overtime', 'schedule' => 'Schedule discrepancies', 'location' => 'Location / GPS'] as $k => $l): ?>
    <a class="kpi<?= ($cnt[$k] ?? 0) ? ' kpi--warn' : '' ?><?= $type === $k ? ' is-active' : '' ?>" href="attendance_exceptions.php?type=<?= $k ?>"><span class="kpi__label"><?= e($l) ?></span><span class="kpi__value"><?= (int) ($cnt[$k] ?? 0) ?></span></a>
  <?php endforeach; ?>
</div>
<section class="panel">
  <div class="panel__head"><h2><?= $type ? e(EXC_TYPES[$type]) : 'All exceptions' ?></h2>
    <form method="get" action="attendance_exceptions.php" class="filters"><select class="input" name="type" aria-label="Type" onchange="this.form.submit()"><?= ui_options(EXC_TYPES, $type, 'All types') ?></select>
      <select class="input" name="status" aria-label="Status" onchange="this.form.submit()"><?= ui_options(['open' => 'Open (needs action)', 'all' => 'All'] + array_map(fn ($s) => $s[0], array_diff_key(EXC_STATUS, array_flip(EXC_OPEN))), $status) ?></select></form></div>
  <?php if (!$rows): ?><p class="empty">No exceptions here.</p><?php else: ?>
  <div class="table-wrap"><table class="data" data-datatable data-order='[]' data-page-length="50">
    <thead><tr><th scope="col">Date</th><th scope="col">Employee</th><th scope="col">Exception</th><th scope="col">Details</th><th scope="col">Explanation</th><th scope="col">Status</th></tr></thead>
    <tbody><?php foreach ($rows as $r): ?>
      <tr><td data-order="<?= e($r['work_date']) ?>"><a href="attendance_exceptions.php?id=<?= (int) $r['id'] ?>"><?= e(fmt_date($r['work_date'], 'D, M j')) ?></a></td>
        <td><span class="emp-name"><?= e($r['last_name'] . ', ' . $r['first_name']) ?></span><span class="emp-no"><?= e($r['employee_no'] . ($r['dept'] ? ' · ' . $r['dept'] : '')) ?></span></td>
        <td><?= e(EXC_TYPES[$r['exc_type']] ?? $r['exc_type']) ?></td><td class="small"><?= e(limit_text($r['details'], 140)) ?></td>
        <td class="small"><?= $r['explanation'] ? e(limit_text($r['explanation'], 100)) : '—' ?></td><td><?= hrx_chip(EXC_STATUS, $r['status']) ?></td></tr>
    <?php endforeach; ?></tbody></table></div><?php endif; ?>
</section>
<?php layout_end();
