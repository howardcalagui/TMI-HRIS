<?php
/**
 * requests.php — "My requests" and the approval of schedule changes and time corrections.
 *   (no params)          my requests: leave, overtime, schedule change, time correction, HR tickets — one list
 *   ?action=schedule     request a schedule change (another shift on a date, or a swap with a colleague)
 *   ?action=correction   request a time correction (missing / wrong punch; one of the 6 steps)
 *   ?tab=approve         schedule changes and time corrections waiting for the signed-in approver (HR or the supervisor)
 * Approval applies the change: the schedule of that date is replaced (both people on a swap), or the punch is corrected
 * and the day recomputed (includes/attendance_lib.php → att_apply_correction). Nobody decides their own request.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/ess_lib.php';
require_once __DIR__ . '/includes/attendance_lib.php';

$user = require_login();
ensure_permissions();
ess_schema();
att_shift_columns();
$uid = (int) $user['id'];
$me = my_employee_id();
$meRow = $me ? hrx_employee($me) : null;
const CORRECTION_DAYS = 30;     // a correction may be filed for the last 30 days

function rq_notify_approvers(array $emp, string $title, string $body, string $link, string $key): void
{
    $to = [];
    if ($emp['supervisor_id'] && ($u = user_of_employee((int) $emp['supervisor_id']))) $to[] = $u;
    foreach (db_rows("SELECT DISTINCT u.id FROM users u JOIN user_roles ur ON ur.user_id = u.id JOIN role_permissions rp ON rp.role_id = ur.role_id
                      JOIN permissions p ON p.id = rp.permission_id LEFT JOIN employees e ON e.id = u.employee_id
                      WHERE u.is_active = 1 AND p.name = 'attendance.manage' AND (u.employee_id IS NULL OR e.company_id = ?)", [(int) $emp['company_id']]) as $r) $to[] = (int) $r['id'];
    $self = user_of_employee((int) $emp['id']);
    foreach (array_unique($to) as $u) if ($u !== $self) notify_user($u, (int) $emp['company_id'], 'request', $title, $body, $link, $key);
}

/** Sets the schedule of one date: a shift id, or null = rest day. */
function rq_set_schedule(array $emp, string $date, ?int $shiftId, int $uid): void
{
    db_exec('INSERT INTO employee_schedules (company_id, employee_id, work_date, shift_id, is_rest_day, created_by) VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE shift_id = VALUES(shift_id), is_rest_day = VALUES(is_rest_day), created_by = VALUES(created_by)',
            [(int) $emp['company_id'], (int) $emp['id'], $date, $shiftId, $shiftId ? 0 : 1, $uid]);
    if (($r = att_record((int) $emp['id'], $date)) && $r['actual_in']) att_recompute_day($emp, $date);
}

// ------------------------------------------------------------------ POST
$err = [];
$form = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect('requests.php'); }
    $op = (string) ($_POST['op'] ?? '');

    if ($op === 'schedule' || $op === 'correction') {
        if (!$meRow) { flash('bad', 'Your account is not linked to an employee record.'); redirect(home_page()); }
        if (!rate_limit('req:' . $uid, 15, 3600)) { flash('bad', 'Too many requests in the last hour. Please wait.'); redirect('requests.php'); }
        $cid = (int) $meRow['company_id'];
        if ($op === 'schedule') {
            $form = ['kind' => ($_POST['request_type'] ?? '') === 'swap' ? 'swap' : 'change', 'work_date' => (string) ($_POST['work_date'] ?? ''), 'shift' => post_id('requested_shift_id'),
                     'rest' => !empty($_POST['rest_day']), 'swap' => post_id('swap_with_employee_id'), 'reason' => trim(limit_text((string) ($_POST['reason'] ?? ''), 1000))];
            $d = valid_date($form['work_date']);
            if (!$d) $err['work_date'] = 'Enter the date.';
            elseif ($d < date('Y-m-d')) $err['work_date'] = 'Choose today or a future date.';
            elseif ($d > date('Y-m-d', strtotime('+90 day'))) $err['work_date'] = 'At most 90 days ahead.';
            if ($form['kind'] === 'change' && !$form['rest'] && (!$form['shift'] || !db_value('SELECT 1 FROM shifts WHERE id = ? AND company_id = ?', [$form['shift'], $cid]))) $err['requested_shift_id'] = 'Choose the shift you want (or a rest day).';
            if ($form['kind'] === 'swap') {
                $other = $form['swap'] ? db_row("SELECT id FROM employees WHERE id = ? AND company_id = ? AND id <> ? AND deleted_at IS NULL AND employment_status IN ('active','on_leave')", [$form['swap'], $cid, $me]) : null;
                if (!$other) $err['swap_with_employee_id'] = 'Choose the colleague you swap with.';
            }
            if ($form['reason'] === '') $err['reason'] = 'Give the reason.';
            if ($d && db_value("SELECT 1 FROM schedule_change_requests WHERE employee_id = ? AND work_date = ? AND status = 'pending'", [$me, $d])) $err['work_date'] = 'You already have a request waiting for that date.';
            if (!$err) {
                db_exec('INSERT INTO schedule_change_requests (company_id, employee_id, request_type, work_date, requested_shift_id, swap_with_employee_id, reason) VALUES (?, ?, ?, ?, ?, ?, ?)',
                        [$cid, $me, $form['kind'], $d, $form['kind'] === 'change' && !$form['rest'] ? $form['shift'] : null, $form['kind'] === 'swap' ? $form['swap'] : null, $form['reason']]);
                $id = (int) db()->insert_id;
                audit($cid, $uid, 'schedule_change_requests', $id, 'requested', ['date' => $d, 'type' => $form['kind']]);
                rq_notify_approvers($meRow, 'Schedule change request: ' . $meRow['first_name'] . ' ' . $meRow['last_name'], ($form['kind'] === 'swap' ? 'Swap' : 'Change') . ' on ' . date('M j, Y', strtotime($d)) . '.', 'requests.php?tab=approve', 'sc:' . $id);
                flash('ok', 'Schedule change requested. Your supervisor or HR will decide.');
                redirect('requests.php');
            }
        } else {
            $form = ['work_date' => (string) ($_POST['work_date'] ?? ''), 'type' => (string) ($_POST['correction_type'] ?? ''), 'step' => (int) ($_POST['punch_step'] ?? 0),
                     'time' => (string) ($_POST['revised_time'] ?? ''), 'reason' => trim(limit_text((string) ($_POST['reason'] ?? ''), 1000))];
            $d = valid_date($form['work_date']);
            if (!$d) $err['work_date'] = 'Enter the date.';
            elseif ($d > date('Y-m-d')) $err['work_date'] = 'The date is in the future.';
            elseif ($d < date('Y-m-d', strtotime('-' . CORRECTION_DAYS . ' day'))) $err['work_date'] = 'Corrections can be filed for the last ' . CORRECTION_DAYS . ' days. Contact HR for older dates.';
            if (!isset(CORRECTION_TYPES[$form['type']])) $err['correction_type'] = 'Choose what is wrong.';
            if (!isset(ATT_STEPS[$form['step']])) $err['punch_step'] = 'Choose the punch.';
            $t = valid_time($form['time']);
            if (!$t) $err['revised_time'] = 'Enter the correct time.';
            if ($form['reason'] === '') $err['reason'] = 'Explain what happened.';
            $orig = null; $dtr = null;
            if (!$err) {
                $rev = "$d $t:00";
                // After midnight on a night shift the time belongs to the next calendar day
                $rec = att_record($me, $d);
                if ($rec && $rec['actual_in'] && strtotime($rev) < strtotime($rec['actual_in']) && in_array($form['step'], [4, 6], true)) $rev = date('Y-m-d H:i:s', strtotime("$rev +1 day"));
                if ($rev > date('Y-m-d H:i:s')) $err['revised_time'] = 'That time has not happened yet.';
                if ($rec) {
                    $dtr = (int) $rec['id'];
                    if (in_array($rec['status'], ['approved', 'locked'], true)) $err['work_date'] = 'That day is already approved or locked for payroll. Contact HR.';
                    $p = $rec['actual_in'] ? att_day_punches($me, $rec['actual_in']) : [];
                    $orig = $p[$form['step']]['punched_at'] ?? null;
                }
                if ($form['type'] === 'wrong_time' && !$orig) $err['punch_step'] = 'There is no ' . ATT_STEPS[$form['step']]['label'] . ' on that day to correct — choose "Missing" instead.';
                if (in_array($form['type'], ['missing_in', 'missing_out', 'manual_log'], true) && $orig) $err['punch_step'] = 'That punch exists (' . date('g:i A', strtotime($orig)) . '). Choose "Wrong time" to change it.';
                if (db_value("SELECT 1 FROM time_corrections WHERE employee_id = ? AND work_date = ? AND punch_step = ? AND status = 'pending'", [$me, $d, $form['step']])) $err['punch_step'] = 'You already have a correction waiting for this punch.';
            }
            if (!$err) {
                db_exec('INSERT INTO time_corrections (company_id, employee_id, dtr_id, work_date, correction_type, original_time, revised_time, reason, requested_by, punch_step) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                        [$cid, $me, $dtr, $d, $form['type'], $orig, $rev, $form['reason'], $uid, $form['step']]);
                $id = (int) db()->insert_id;
                audit($cid, $uid, 'time_corrections', $id, 'requested', ['date' => $d, 'step' => $form['step'], 'time' => $rev]);
                rq_notify_approvers($meRow, 'Time correction: ' . $meRow['first_name'] . ' ' . $meRow['last_name'], ATT_STEPS[$form['step']]['label'] . ' on ' . date('M j', strtotime($d)) . ' → ' . date('g:i A', strtotime($rev)), 'requests.php?tab=approve', 'tc:' . $id);
                flash('ok', 'Time correction requested. Your supervisor or HR will decide.');
                redirect('requests.php');
            }
        }
    }

    if (in_array($op, ['decide_sc', 'decide_tc'], true)) {
        $id = post_id('id') ?? 0;
        $approve = ($_POST['decision'] ?? '') === 'approve';
        $remarks = trim(limit_text((string) ($_POST['remarks'] ?? ''), 500)) ?: null;
        $table = $op === 'decide_sc' ? 'schedule_change_requests' : 'time_corrections';
        $r = db_row("SELECT * FROM $table WHERE id = ? AND status = 'pending' AND " . company_filter('company_id'), [$id]);
        if (!$r || !req_can_decide((int) $r['employee_id'], $user)) { flash('bad', 'Request not found, already decided, or not yours to decide.'); redirect('requests.php?tab=approve'); }
        if (!$approve && !$remarks) { flash('bad', 'Give the reason for rejecting.'); redirect('requests.php?tab=approve'); }
        $emp = att_employee((int) $r['employee_id']);
        try {
            if ($approve && $op === 'decide_sc') {
                if ($r['request_type'] === 'swap') {
                    $other = att_employee((int) $r['swap_with_employee_id']);
                    $mine = att_schedule($emp, $r['work_date']); $theirs = att_schedule($other, $r['work_date']);
                    rq_set_schedule($emp, $r['work_date'], $theirs && !$theirs['rest'] ? (int) $theirs['shift_id'] : null, $uid);
                    rq_set_schedule($other, $r['work_date'], $mine && !$mine['rest'] ? (int) $mine['shift_id'] : null, $uid);
                    if ($u = user_of_employee((int) $other['id'])) notify_user($u, (int) $r['company_id'], 'request', 'Shift swap approved', 'You swap shifts with ' . $emp['first_name'] . ' ' . $emp['last_name'] . ' on ' . date('M j, Y', strtotime($r['work_date'])) . '.', 'attendance.php', 'sc_swap:' . $id);
                } else {
                    rq_set_schedule($emp, $r['work_date'], $r['requested_shift_id'] ? (int) $r['requested_shift_id'] : null, $uid);
                }
            }
            if ($approve && $op === 'decide_tc') att_apply_correction($emp, $r['work_date'], (int) $r['punch_step'], $r['revised_time'], $uid, 'Time correction #' . $id);
        } catch (Throwable $ex) {
            flash('bad', 'Not applied: ' . $ex->getMessage()); redirect('requests.php?tab=approve');
        }
        if ($op === 'decide_sc') db_exec("UPDATE schedule_change_requests SET status = ?, decided_by = ?, decided_at = NOW(), decided_remarks = ? WHERE id = ?", [$approve ? 'approved' : 'rejected', $uid, $remarks, $id]);
        else db_exec("UPDATE time_corrections SET status = ?, approved_by = ?, approved_at = NOW(), decided_remarks = ? WHERE id = ?", [$approve ? 'approved' : 'rejected', $uid, $remarks, $id]);
        audit((int) $r['company_id'], $uid, $table, $id, $approve ? 'approved' : 'rejected', ['remarks' => $remarks]);
        if ($u = user_of_employee((int) $r['employee_id'])) notify_user($u, (int) $r['company_id'], 'request', ($op === 'decide_sc' ? 'Schedule change ' : 'Time correction ') . ($approve ? 'approved' : 'rejected'),
                                                                   $remarks ?? ($approve ? 'Your record was updated.' : ''), 'requests.php', 'rq_dec:' . $table . ':' . $id);
        flash('ok', $approve ? 'Approved and applied.' : 'Rejected. The employee was notified.');
        redirect('requests.php?tab=approve');
    }
    if ($op === 'cancel') {
        $kind = ($_POST['kind'] ?? '') === 'tc' ? 'time_corrections' : 'schedule_change_requests';
        $id = post_id('id') ?? 0;
        if ($kind === 'schedule_change_requests') $n = db_exec("UPDATE schedule_change_requests SET status = 'cancelled' WHERE id = ? AND employee_id = ? AND status = 'pending'", [$id, $me]);
        else $n = db_exec("UPDATE time_corrections SET status = 'rejected', decided_remarks = 'Withdrawn by the employee' WHERE id = ? AND employee_id = ? AND status = 'pending'", [$id, $me]);
        flash($n ? 'ok' : 'bad', $n ? 'Request withdrawn.' : 'Only your own waiting requests can be withdrawn.');
        redirect('requests.php');
    }
    if (!$err) redirect('requests.php');
}

// ------------------------------------------------------------------ forms
$action = (string) ($_GET['action'] ?? ($form ? ($_POST['op'] ?? '') : ''));
if (in_array($action, ['schedule', 'correction'], true)) {
    if (!$meRow) { flash('bad', 'Your account is not linked to an employee record.'); redirect(home_page()); }
    $shifts = [];
    foreach (db_rows('SELECT * FROM shifts WHERE company_id = ? ORDER BY code', [(int) $meRow['company_id']]) as $s) { [$a1, $a2, $p1, $p2] = att_shift_times($s); $shifts[(int) $s['id']] = $s['code'] . ' · ' . date('g:i', strtotime("2000-01-01 $a1")) . '–' . date('g:i A', strtotime("2000-01-01 $p2")); }
    $colleagues = hrx_emp_options(array_filter(hrx_employees(), fn ($e) => (int) $e['id'] !== $me && (int) $e['company_id'] === (int) $meRow['company_id']));
    layout_start($action === 'schedule' ? 'Schedule change' : 'Time correction', 'my_requests');
    ?>
    <section class="page-head"><div><p class="crumbs"><a href="requests.php">My requests</a> / <?= $action === 'schedule' ? 'Schedule change' : 'Time correction' ?></p>
      <h1><?= $action === 'schedule' ? 'Request a schedule change' : 'Request a time correction' ?></h1>
      <p class="muted">Your supervisor or HR decides. Once approved, your <?= $action === 'schedule' ? 'schedule' : 'time record' ?> is updated automatically.</p></div></section>
    <?php if ($action === 'schedule'): $v = $form ?? ['kind' => 'change', 'work_date' => date('Y-m-d', strtotime('+1 day')), 'shift' => '', 'rest' => false, 'swap' => '', 'reason' => '']; $cur = att_schedule($meRow, valid_date($v['work_date']) ?? date('Y-m-d')); ?>
      <form method="post" action="requests.php" class="emp-form panel" id="scForm" novalidate>
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="schedule">
        <div class="seg-choice"><label class="choice-card"><input type="radio" name="request_type" value="change"<?= $v['kind'] === 'change' ? ' checked' : '' ?>><span><strong>Change my shift</strong><small>Work another shift (or rest) on a date</small></span></label>
          <label class="choice-card"><input type="radio" name="request_type" value="swap"<?= $v['kind'] === 'swap' ? ' checked' : '' ?>><span><strong>Swap with a colleague</strong><small>Exchange shifts for one day</small></span></label></div>
        <div class="form-grid">
          <label class="field"><span class="field__label">Date</span><input class="input" type="date" name="work_date" min="<?= date('Y-m-d') ?>" value="<?= e($v['work_date']) ?>"<?= ui_aria($err, 'work_date') ?>><span class="field__hint">Your schedule now: <?= e(att_schedule_text($cur)) ?></span><?= ui_err($err, 'work_date') ?></label>
          <label class="field" data-k="change"><span class="field__label">Shift I want</span><select class="input" name="requested_shift_id"<?= ui_aria($err, 'requested_shift_id') ?>><?= ui_options($shifts, $v['shift'] ?? '', 'Select a shift') ?></select>
            <label class="check mt-3"><input type="checkbox" name="rest_day" value="1"<?= $v['rest'] ? ' checked' : '' ?>> Make it a rest day instead</label><?= ui_err($err, 'requested_shift_id') ?></label>
          <label class="field" data-k="swap"><span class="field__label">Swap with</span><select class="input" name="swap_with_employee_id"<?= ui_aria($err, 'swap_with_employee_id') ?>><?= ui_options($colleagues, $v['swap'] ?? '', 'Select a colleague') ?></select><?= ui_err($err, 'swap_with_employee_id') ?></label>
        </div>
        <label class="field"><span class="field__label">Reason</span><textarea class="input" name="reason" rows="3" maxlength="1000"<?= ui_aria($err, 'reason') ?>><?= e($v['reason']) ?></textarea><?= ui_err($err, 'reason') ?></label>
        <div class="form-actions"><a class="btn btn--ghost" href="requests.php">Cancel</a><button class="btn btn--primary" type="submit" data-no-icon><?= icon('send') ?>Submit</button></div>
      </form>
      <script>(() => { const f = document.getElementById("scForm"); const s = () => { const k = f.querySelector('[name="request_type"]:checked').value; f.querySelectorAll("[data-k]").forEach((el) => { el.hidden = el.dataset.k !== k; }); }; f.addEventListener("change", s); s(); })();</script>
    <?php else: $v = $form ?? ['work_date' => date('Y-m-d'), 'type' => 'missing_out', 'step' => 4, 'time' => '', 'reason' => '']; ?>
      <form method="post" action="requests.php" class="emp-form panel" novalidate>
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="correction">
        <div class="form-grid form-grid--4">
          <label class="field"><span class="field__label">Date</span><input class="input" type="date" name="work_date" max="<?= date('Y-m-d') ?>" min="<?= date('Y-m-d', strtotime('-' . CORRECTION_DAYS . ' day')) ?>" value="<?= e($v['work_date']) ?>"<?= ui_aria($err, 'work_date') ?>><?= ui_err($err, 'work_date') ?></label>
          <label class="field"><span class="field__label">What is wrong</span><select class="input" name="correction_type"<?= ui_aria($err, 'correction_type') ?>><?= ui_options(CORRECTION_TYPES, $v['type']) ?></select><?= ui_err($err, 'correction_type') ?></label>
          <label class="field"><span class="field__label">Punch</span><select class="input" name="punch_step"<?= ui_aria($err, 'punch_step') ?>><?php foreach (ATT_STEPS as $n => $s): ?><option value="<?= $n ?>"<?= (int) $v['step'] === $n ? ' selected' : '' ?>><?= e($s['label']) ?></option><?php endforeach; ?></select><?= ui_err($err, 'punch_step') ?></label>
          <label class="field"><span class="field__label">Correct time</span><input class="input" type="time" name="revised_time" value="<?= e($v['time']) ?>"<?= ui_aria($err, 'revised_time') ?>><?= ui_err($err, 'revised_time') ?></label>
        </div>
        <label class="field"><span class="field__label">What happened</span><textarea class="input" name="reason" rows="3" maxlength="1000" placeholder="e.g. The kiosk was offline at 5:02 PM; my supervisor saw me leave."<?= ui_aria($err, 'reason') ?>><?= e($v['reason']) ?></textarea><?= ui_err($err, 'reason') ?></label>
        <p class="field__hint">Corrections for the last <?= CORRECTION_DAYS ?> days. A wrong punch is kept (voided) for the audit trail; the corrected one is marked as a manual log.</p>
        <div class="form-actions"><a class="btn btn--ghost" href="requests.php">Cancel</a><button class="btn btn--primary" type="submit" data-no-icon><?= icon('send') ?>Submit</button></div>
      </form>
    <?php endif;
    layout_end();
    exit;
}

// ------------------------------------------------------------------ approvals
if (($_GET['tab'] ?? '') === 'approve') {
    $all = user_can('attendance.manage');
    $team = $all ? [] : array_map('intval', team_employee_ids($user));
    if (!$all && !$team) require_permission('attendance.manage');
    $scope = $all ? company_filter('r.company_id') : 'r.employee_id IN (' . db_in(count($team)) . ')';
    $p = $all ? [] : $team;
    $sc = db_rows("SELECT r.*, e.first_name, e.last_name, e.employee_no, sh.code AS shift_code, o.first_name AS o_first, o.last_name AS o_last FROM schedule_change_requests r JOIN employees e ON e.id = r.employee_id
                   LEFT JOIN shifts sh ON sh.id = r.requested_shift_id LEFT JOIN employees o ON o.id = r.swap_with_employee_id WHERE r.status = 'pending' AND $scope AND r.employee_id <> ? ORDER BY r.work_date", array_merge($p, [$me]));
    $tc = db_rows("SELECT r.*, e.first_name, e.last_name, e.employee_no FROM time_corrections r JOIN employees e ON e.id = r.employee_id WHERE r.status = 'pending' AND $scope AND r.employee_id <> ? ORDER BY r.work_date", array_merge($p, [$me]));
    $decide = function (string $op, int $id): string {
        return '<form method="post" action="requests.php" class="rq-decide"><input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '"><input type="hidden" name="op" value="' . $op . '"><input type="hidden" name="id" value="' . $id . '">'
             . '<input class="input" name="remarks" maxlength="500" placeholder="Remarks (required to reject)" aria-label="Remarks">'
             . '<button class="btn btn--primary btn--sm" type="submit" name="decision" value="approve" data-no-icon>Approve</button><button class="btn btn--ghost btn--sm" type="submit" name="decision" value="reject" data-no-icon>Reject</button></form>';
    };
    layout_start('Requests to approve', 'requests_approve');
    ?>
    <section class="page-head"><div><h1>Schedule changes &amp; time corrections</h1><p class="muted"><?= $all ? 'All employees' : 'Your team' ?>. Approving applies the change right away.</p></div></section>
    <section class="panel"><h2>Time corrections <span class="count"><?= count($tc) ?></span></h2>
      <?php if (!$tc): ?><p class="empty">Nothing waiting.</p><?php else: ?><div class="table-wrap"><table class="data"><thead><tr><th scope="col">Employee</th><th scope="col">Date</th><th scope="col">Punch</th><th scope="col">Recorded</th><th scope="col">Correct time</th><th scope="col">Reason</th><th scope="col">Decision</th></tr></thead><tbody>
        <?php foreach ($tc as $r): ?><tr><td><span class="emp-name"><?= e($r['last_name'] . ', ' . $r['first_name']) ?></span><span class="emp-no"><?= e($r['employee_no']) ?></span></td><td><?= e(fmt_date($r['work_date'])) ?></td>
          <td><?= e(ATT_STEPS[(int) $r['punch_step']]['label'] ?? '—') ?><span class="emp-no"><?= e(CORRECTION_TYPES[$r['correction_type']] ?? '') ?></span></td><td><?= $r['original_time'] ? e(date('g:i A', strtotime($r['original_time']))) : '<span class="t-empty">none</span>' ?></td>
          <td class="strong"><?= e(date('g:i A', strtotime($r['revised_time']))) ?></td><td class="small wrap"><?= e($r['reason']) ?></td><td><?= $decide('decide_tc', (int) $r['id']) ?></td></tr><?php endforeach; ?>
      </tbody></table></div><?php endif; ?></section>
    <section class="panel"><h2>Schedule changes <span class="count"><?= count($sc) ?></span></h2>
      <?php if (!$sc): ?><p class="empty">Nothing waiting.</p><?php else: ?><div class="table-wrap"><table class="data"><thead><tr><th scope="col">Employee</th><th scope="col">Date</th><th scope="col">Now</th><th scope="col">Requested</th><th scope="col">Reason</th><th scope="col">Decision</th></tr></thead><tbody>
        <?php foreach ($sc as $r): $emp = att_employee((int) $r['employee_id']); ?><tr><td><span class="emp-name"><?= e($r['last_name'] . ', ' . $r['first_name']) ?></span><span class="emp-no"><?= e($r['employee_no']) ?></span></td><td><?= e(fmt_date($r['work_date'])) ?></td>
          <td class="small"><?= e(att_schedule_text(att_schedule($emp, $r['work_date']), true)) ?></td>
          <td><?= $r['request_type'] === 'swap' ? 'Swap with ' . e($r['o_first'] . ' ' . $r['o_last']) : ($r['shift_code'] ? 'Shift ' . e($r['shift_code']) : 'Rest day') ?></td><td class="small wrap"><?= e((string) $r['reason']) ?></td><td><?= $decide('decide_sc', (int) $r['id']) ?></td></tr><?php endforeach; ?>
      </tbody></table></div><?php endif; ?></section>
    <?php
    layout_end();
    exit;
}

// ------------------------------------------------------------------ my requests (all kinds)
if (!$meRow) { flash('bad', 'Your account is not linked to an employee record.'); redirect(home_page()); }
$items = [];
foreach (db_rows('SELECT l.id, l.date_from, l.date_to, l.days_requested, l.status, l.created_at, t.name AS type_name FROM leave_applications l JOIN leave_types t ON t.id = l.leave_type_id WHERE l.employee_id = ? ORDER BY l.created_at DESC LIMIT 50', [$me]) as $r)
    $items[] = ['kind' => 'Leave', 'what' => $r['type_name'] . ' · ' . fmt_date($r['date_from'], 'M j') . ($r['date_to'] !== $r['date_from'] ? '–' . fmt_date($r['date_to'], 'M j') : '') . ' (' . rtrim(rtrim((string) $r['days_requested'], '0'), '.') . ' d)', 'status' => $r['status'], 'at' => $r['created_at'], 'url' => 'leave.php?action=view&id=' . (int) $r['id']];
foreach (db_rows('SELECT id, work_date, status, created_at, requested_minutes FROM overtime_requests WHERE employee_id = ? ORDER BY created_at DESC LIMIT 50', [$me]) as $r)
    $items[] = ['kind' => 'Overtime', 'what' => fmt_date($r['work_date'], 'M j, Y') . (isset($r['requested_minutes']) ? ' · ' . fmt_minutes((int) $r['requested_minutes']) : ''), 'status' => $r['status'], 'at' => $r['created_at'], 'url' => 'overtime.php?action=view&id=' . (int) $r['id']];
foreach (db_rows('SELECT r.*, sh.code FROM schedule_change_requests r LEFT JOIN shifts sh ON sh.id = r.requested_shift_id WHERE r.employee_id = ? ORDER BY r.created_at DESC LIMIT 50', [$me]) as $r)
    $items[] = ['kind' => 'Schedule change', 'what' => fmt_date($r['work_date'], 'M j, Y') . ' · ' . ($r['request_type'] === 'swap' ? 'swap' : ($r['code'] ? 'shift ' . $r['code'] : 'rest day')) . ($r['decided_remarks'] ? ' — ' . $r['decided_remarks'] : ''), 'status' => $r['status'], 'at' => $r['created_at'], 'url' => null, 'cancel' => $r['status'] === 'pending' ? ['sc', (int) $r['id']] : null];
foreach (db_rows('SELECT * FROM time_corrections WHERE employee_id = ? ORDER BY created_at DESC LIMIT 50', [$me]) as $r)
    $items[] = ['kind' => 'Time correction', 'what' => fmt_date($r['work_date'], 'M j') . ' · ' . (ATT_STEPS[(int) $r['punch_step']]['short'] ?? '') . ' → ' . date('g:i A', strtotime($r['revised_time'])) . ($r['decided_remarks'] ? ' — ' . $r['decided_remarks'] : ''), 'status' => $r['status'], 'at' => $r['created_at'], 'url' => null, 'cancel' => $r['status'] === 'pending' ? ['tc', (int) $r['id']] : null];
foreach (db_rows('SELECT id, ticket_no, subject, status, created_at FROM hr_tickets WHERE employee_id = ? ORDER BY created_at DESC LIMIT 50', [$me]) as $r)
    $items[] = ['kind' => 'HR request', 'what' => $r['ticket_no'] . ' · ' . $r['subject'], 'status' => $r['status'], 'at' => $r['created_at'], 'url' => 'hr_tickets.php?id=' . (int) $r['id']];
usort($items, fn ($a, $b) => strcmp($b['at'], $a['at']));
$chipOf = fn (string $s) => hrx_chip(REQ_STATUS + TICKET_STATUS + ['draft' => ['Draft', 'muted']], $s);
$open = count(array_filter($items, fn ($i) => in_array($i['status'], ['pending', 'submitted', 'received', 'under_review', 'for_approval'], true)));
layout_start('My requests', 'my_requests');
?>
<section class="page-head"><div><h1>My requests</h1><p class="muted">Everything you asked HR or your supervisor for, in one place.</p></div></section>
<div class="rq-actions">
  <a class="rq-action" href="leave.php?action=apply"><?= icon('calendar') ?><strong>Leave</strong><span>Apply for leave</span></a>
  <a class="rq-action" href="overtime.php?action=file"><?= icon('clock') ?><strong>Overtime</strong><span>File overtime</span></a>
  <a class="rq-action" href="requests.php?action=schedule"><?= icon('calendar-clock') ?><strong>Schedule change</strong><span>Another shift or a swap</span></a>
  <a class="rq-action" href="requests.php?action=correction"><?= icon('pencil') ?><strong>Time correction</strong><span>Missing or wrong punch</span></a>
  <a class="rq-action" href="hr_tickets.php?action=new&amp;type=coe"><?= icon('file-text') ?><strong>Certificate</strong><span>COE, compensation, verification</span></a>
  <a class="rq-action" href="hr_tickets.php?action=new"><?= icon('send') ?><strong>Other HR request</strong><span>Loan, data update, documents…</span></a>
</div>
<section class="panel"><div class="panel__head"><h2>All my requests</h2><span class="muted small"><?= $open ?> open</span></div>
  <?php if (!$items): ?><p class="empty">You have not made any requests yet.</p><?php else: ?><div class="table-wrap"><table class="data" data-datatable data-order='[[3,"desc"]]'>
    <thead><tr><th scope="col">Type</th><th scope="col">Request</th><th scope="col">Status</th><th scope="col">Filed</th><th scope="col" class="no-sort"><span class="visually-hidden">Actions</span></th></tr></thead>
    <tbody><?php foreach ($items as $i): ?><tr><td><?= e($i['kind']) ?></td><td><?= $i['url'] ? '<a href="' . e($i['url']) . '">' . e($i['what']) . '</a>' : e($i['what']) ?></td><td><?= $chipOf($i['status']) ?></td>
      <td data-order="<?= e($i['at']) ?>"><?= e(fmt_date($i['at'])) ?></td>
      <td class="actions"><?php if (!empty($i['cancel'])): ?><?= ui_post_button('requests.php', ['op' => 'cancel', 'kind' => $i['cancel'][0], 'id' => $i['cancel'][1]], 'Withdraw', 'btn btn--ghost btn--sm', 'Withdraw this request?') ?><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
</section>
<?php layout_end();
