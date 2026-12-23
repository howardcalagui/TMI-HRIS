<?php
/**
 * overtime.php — Overtime requests.
 *   ?tab=mine (default) · ?tab=approve · ?tab=all · ?tab=alerts · ?action=file · ?action=view&id=
 *   POST op=file|decide|cancel
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/uploads.php';
require_once __DIR__ . '/includes/leave_lib.php';
require_once __DIR__ . '/includes/overtime_lib.php';

$user = require_login();
ensure_permissions();
if (!user_can('self.overtime') && !user_can('overtime.manage')) require_permission('self.overtime');
$db = db();
$canManage = user_can('overtime.manage');
$me = $user['employee_id'] ? find_employee_basic((int) $user['employee_id']) : null;

$errors = [];
$form = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The form expired. Please try again.'); redirect('overtime.php'); }
    $op = (string) ($_POST['op'] ?? '');

    // ----- File a request -----
    if ($op === 'file') {
        $form = ['employee_id' => $canManage ? post_id('employee_id') : ($me['id'] ?? null), 'work_date' => post_str('work_date', 10),
                 'start_time' => post_str('start_time', 5), 'end_time' => post_str('end_time', 5),
                 'reason' => post_str('reason', 2000), 'work_performed' => post_str('work_performed', 2000)];
        $emp = $form['employee_id'] ? find_employee_basic((int) $form['employee_id']) : null;
        if (!$emp) $errors['employee_id'] = $canManage ? 'Choose the employee.' : 'Your account is not linked to an employee record.';
        $forOther = $emp && $me && (int) $emp['id'] !== (int) $me['id'];
        if ($emp && !$canManage && $forOther) $errors['employee_id'] = 'You can only file your own overtime.';
        [$tmp, $ext, $size, $fileErr] = check_upload('attachment', ['pdf', 'jpg', 'png']);
        if ($fileErr) $errors['attachment'] = $fileErr;
        if ($emp && !$errors) {
            [$clean, $vErrors, $preview] = validate_overtime($emp, $form, $canManage);
            $errors += $vErrors;
        }
        if (!$errors) {
            $moved = [];
            try {
                $db->begin_transaction();
                $cid = (int) $emp['company_id'];
                $eid = (int) $emp['id'];
                $stmt = $db->prepare("INSERT INTO overtime_requests (company_id, employee_id, work_date, start_at, end_at, requested_minutes, reason,
                                      work_performed, is_pre_approved, status) VALUES (?,?,?,?,?,?,?,?,?,'pending')");
                $stmt->bind_param('iisssissi', $cid, $eid, $clean['work_date'], $clean['start_at'], $clean['end_at'], $clean['minutes'],
                                  $clean['reason'], $clean['work_performed'], $clean['is_pre_approved']);
                $stmt->execute();
                $otId = (int) $db->insert_id;
                $stmt->close();
                if ($tmp) {
                    $path = save_upload($tmp, $ext, "overtime/$eid", 'ot_' . $otId, $moved);
                    $stmt = $db->prepare('UPDATE overtime_requests SET attachment_path = ? WHERE id = ?');
                    $stmt->bind_param('si', $path, $otId);
                    $stmt->execute();
                    $stmt->close();
                }
                save_overtime_computation($otId, $preview);
                $flow = approval_start($cid, 'overtime', $otId, (int) $user['id']);
                if ($flow['status'] === 'approved') overtime_finalize($otId, 'approved');
                audit($cid, $user['id'], 'overtime_requests', $otId, 'filed', ['minutes' => $clean['minutes'], 'work_date' => $clean['work_date'],
                      'for_other' => $forOther, 'prior' => (bool) $clean['is_pre_approved']]);
                $db->commit();
                flash('ok', 'Overtime request filed: ' . fmt_minutes($clean['minutes']) . ' on ' . fmt_date($clean['work_date']) . '.'
                    . (!$clean['is_pre_approved'] ? ' It was filed after the overtime started, so it is flagged as without prior authorization.' : ''));
                redirect('overtime.php?action=view&id=' . $otId);
            } catch (Throwable $ex) {
                try { $db->rollback(); } catch (Throwable $ignored) {}
                foreach ($moved as $f) @unlink($f);
                $errors['_'] = DEBUG ? 'Not filed: ' . $ex->getMessage() : 'Not filed. Try again.';
            }
        }
        $_GET['action'] = 'file';
    }

    // ----- Approve / reject -----
    if ($op === 'decide') {
        $id = (int) post_id('id');
        $ot = overtime_request($id);
        $req = $ot ? approval_for('overtime', $id) : null;
        $decision = (string) ($_POST['decision'] ?? '');
        $remarks = post_str('remarks', 1000);
        if (!$ot || !$req || !approval_can_act($req, $user)) {
            flash('bad', 'You cannot act on this request now.');
        } elseif (!in_array($decision, ['approved', 'rejected'], true)) {
            flash('bad', 'Choose approve or reject.');
        } elseif ($decision === 'rejected' && $remarks === '') {
            flash('bad', 'Give a reason when rejecting.');
            redirect('overtime.php?action=view&id=' . $id . '#decide');
        } else {
            $hours = trim((string) ($_POST['approved_hours'] ?? ''));
            $approvedMinutes = null;
            if ($decision === 'approved' && $hours !== '') {
                if (!is_numeric($hours) || (float) $hours <= 0 || round((float) $hours * 60) > (int) $ot['requested_minutes']) {
                    flash('bad', 'Approved hours must be more than 0 and at most the ' . fmt_minutes((int) $ot['requested_minutes']) . ' requested.');
                    redirect('overtime.php?action=view&id=' . $id . '#decide');
                }
                $approvedMinutes = (int) round((float) $hours * 60);
            }
            $db->begin_transaction();
            if ($approvedMinutes !== null) {
                $stmt = $db->prepare('UPDATE overtime_requests SET approved_minutes = ? WHERE id = ?');
                $stmt->bind_param('ii', $approvedMinutes, $id);
                $stmt->execute();
                $stmt->close();
                if ($approvedMinutes < (int) $ot['requested_minutes']) $remarks = trim($remarks . ' (approved ' . fmt_minutes($approvedMinutes) . ' of ' . fmt_minutes((int) $ot['requested_minutes']) . ')');
            }
            $status = approval_act((int) $req['id'], $user, $decision, $remarks ?: null);
            if ($status !== 'pending') overtime_finalize($id, $status);
            audit((int) $ot['company_id'], $user['id'], 'overtime_requests', $id, 'approval_' . $decision, ['result' => $status, 'approved_minutes' => $approvedMinutes]);
            $db->commit();
            flash('ok', $status === 'pending' ? 'Approved. Sent to the next approver.' : 'Overtime request ' . $status . '.');
        }
        redirect('overtime.php?action=view&id=' . $id);
    }

    // ----- Cancel (requester, while pending) -----
    if ($op === 'cancel') {
        $id = (int) post_id('id');
        $ot = overtime_request($id);
        $isOwner = $ot && $me && (int) $ot['employee_id'] === (int) $me['id'];
        if (!$ot || $ot['status'] !== 'pending' || (!$isOwner && !$canManage)) {
            flash('bad', 'Only a pending request can be cancelled.');
        } else {
            $db->begin_transaction();
            $db->query("UPDATE overtime_requests SET status = 'cancelled' WHERE id = $id");
            if ($req = approval_for('overtime', $id)) approval_cancel((int) $req['id'], $isOwner ? 'Cancelled by the requester.' : 'Cancelled by HR.');
            audit((int) $ot['company_id'], $user['id'], 'overtime_requests', $id, 'cancelled');
            $db->commit();
            flash('ok', 'Overtime request cancelled.');
        }
        redirect('overtime.php?action=view&id=' . $id);
    }
}

$action = (string) ($_GET['action'] ?? '');
$tab = (string) ($_GET['tab'] ?? ($me ? 'mine' : ($canManage ? 'all' : 'mine')));

// ---------------- File form ----------------
if ($action === 'file') {
    $v = $form ?? ['employee_id' => $me['id'] ?? '', 'work_date' => date('Y-m-d'), 'start_time' => '17:00', 'end_time' => '19:00', 'reason' => '', 'work_performed' => ''];
    $err = $errors;
    $policy = $me ? hr_policy((int) $me['company_id']) : hr_policy(allowed_company_ids()[0]);
    layout_start('File overtime', 'overtime');
    ?>
    <section class="page-head"><div><p class="crumbs"><a href="overtime.php">Overtime</a> / File</p><h1>File overtime</h1>
      <p class="muted">File before the overtime starts when you can. Late filing is allowed up to <?= (int) $policy['ot_late_filing_days'] ?> days after.</p></div></section>
    <?php if ($err): ?><div class="alert alert--bad" role="alert"><?= isset($err['_']) ? e($err['_']) : 'Check the highlighted fields. Choose the document again if you had selected one.' ?></div><?php endif; ?>
    <form method="post" action="overtime.php" enctype="multipart/form-data" class="emp-form" novalidate id="ot_form">
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="file">
      <fieldset class="panel form-section"><legend>Overtime</legend><div class="form-grid form-grid--4">
        <?php if ($canManage): ?>
          <label class="field field--wide"><span class="field__label">Employee</span>
            <select class="input" name="employee_id"<?= ui_aria($err, 'employee_id') ?>><?= ui_options(employee_options(), $v['employee_id'], 'Select') ?></select>
            <span class="field__hint">HR can file for anyone, including late filings.</span><?= ui_err($err, 'employee_id') ?></label>
        <?php else: ?>
          <?= ui_err($err, 'employee_id') ?>
        <?php endif; ?>
        <label class="field"><span class="field__label">Date</span><input class="input" type="date" name="work_date" id="ot_date" value="<?= e((string) $v['work_date']) ?>"<?= ui_aria($err, 'work_date') ?>><?= ui_err($err, 'work_date') ?></label>
        <label class="field"><span class="field__label">Start time</span><input class="input" type="time" name="start_time" id="ot_start" value="<?= e((string) $v['start_time']) ?>"<?= ui_aria($err, 'start_time') ?>><?= ui_err($err, 'start_time') ?></label>
        <label class="field"><span class="field__label">End time</span><input class="input" type="time" name="end_time" id="ot_end" value="<?= e((string) $v['end_time']) ?>"<?= ui_aria($err, 'end_time') ?>><?= ui_err($err, 'end_time') ?></label>
        <div class="field"><span class="field__label">Number of hours</span><output class="calc-output" id="ot_hours" for="ot_start ot_end">—</output>
          <span class="field__hint">An end time earlier than the start means past midnight.</span></div>
        <label class="field field--wide"><span class="field__label">Reason</span><textarea class="input" name="reason" rows="2" maxlength="2000"<?= ui_aria($err, 'reason') ?>><?= e((string) $v['reason']) ?></textarea><?= ui_err($err, 'reason') ?></label>
        <label class="field field--wide"><span class="field__label">Work performed</span><textarea class="input" name="work_performed" rows="3" maxlength="2000"<?= ui_aria($err, 'work_performed') ?>><?= e((string) $v['work_performed']) ?></textarea><?= ui_err($err, 'work_performed') ?></label>
        <label class="field field--wide"><span class="field__label">Supporting document (optional)</span>
          <input class="input" type="file" name="attachment" accept="application/pdf,image/jpeg,image/png"<?= ui_aria($err, 'attachment') ?>>
          <span class="field__hint">e.g. supervisor's instruction or job order. PDF, JPG or PNG, up to 5 MB.</span><?= ui_err($err, 'attachment') ?></label>
      </div></fieldset>
      <p class="note">After filing, the system classifies the time (regular, rest day, holiday, special holiday, night differential) and sends it to
        your supervisor, then the department head, then HR/Payroll.</p>
      <div class="form-actions"><a class="btn btn--ghost" href="overtime.php">Cancel</a><button class="btn btn--primary" type="submit">File overtime</button></div>
    </form>
    <script>
      (() => { const s = document.getElementById('ot_start'), en = document.getElementById('ot_end'), out = document.getElementById('ot_hours');
        const calc = () => { if (!s.value || !en.value) { out.textContent = '—'; return; }
          const [sh, sm] = s.value.split(':').map(Number), [eh, em] = en.value.split(':').map(Number);
          let m = (eh * 60 + em) - (sh * 60 + sm); if (m <= 0) m += 1440;
          out.textContent = Math.floor(m / 60) + 'h ' + (m % 60) + 'm' + ((eh * 60 + em) <= (sh * 60 + sm) ? ' (ends next day)' : ''); };
        [s, en].forEach((i) => i.addEventListener('input', calc)); calc(); })();
    </script>
    <?php layout_end(['assets/employees.js']); exit;
}

// ---------------- View ----------------
if ($action === 'view') {
    $id = (int) get_id('id');
    $ot = overtime_request($id);
    if (!$ot || !can_view_request('overtime', $ot, $user, 'overtime.manage')) { flash('bad', 'Overtime request not found.'); redirect('overtime.php'); }
    $calc = overtime_computation($id);
    $req = approval_for('overtime', $id);
    $trail = $req ? approval_trail((int) $req['id']) : [];
    $canAct = $req && approval_can_act($req, $user);
    $isOwner = $me && (int) $ot['employee_id'] === (int) $me['id'];
    $minutes = (int) ($ot['approved_minutes'] ?? $ot['requested_minutes']);
    layout_start('Overtime request', 'overtime');
    ?>
    <section class="page-head"><div><p class="crumbs"><a href="overtime.php">Overtime</a> / Request #<?= $id ?></p>
      <h1><?= e(fmt_minutes((int) $ot['requested_minutes'])) ?> overtime <?= ui_chip($ot['status']) ?></h1>
      <p class="muted"><?= e($ot['first_name'] . ' ' . $ot['last_name']) ?> · <?= e(date('l, M j, Y', strtotime($ot['work_date']))) ?>,
        <?= e(date('g:i A', strtotime($ot['start_at']))) ?> to <?= e(date('g:i A', strtotime($ot['end_at']))) ?><?= substr($ot['end_at'], 0, 10) !== $ot['work_date'] ? ' (next day)' : '' ?></p></div>
      <div class="head-actions"><?php if ($ot['status'] === 'pending' && ($isOwner || $canManage)): ?>
        <?= ui_post_button('overtime.php', ['op' => 'cancel', 'id' => $id], 'Cancel request', 'btn btn--danger-ghost', 'Cancel this overtime request?') ?><?php endif; ?></div></section>
    <?php if (!(int) $ot['is_pre_approved']): ?><div class="alert alert--info">Filed after the overtime started (without prior authorization).</div><?php endif; ?>

    <div class="detail-grid">
      <section class="panel"><h2>Request</h2><dl class="facts">
        <div><dt>Requested</dt><dd><?= e(fmt_minutes((int) $ot['requested_minutes'])) ?></dd></div>
        <?php if ($ot['approved_minutes'] !== null): ?><div><dt>Approved</dt><dd><?= e(fmt_minutes((int) $ot['approved_minutes'])) ?></dd></div><?php endif; ?>
        <div><dt>Reason</dt><dd class="wrap"><?= e($ot['reason']) ?></dd></div>
        <div><dt>Work performed</dt><dd class="wrap"><?= e($ot['work_performed'] ?: '—') ?></dd></div>
        <div><dt>Supporting document</dt><dd><?= $ot['attachment_path'] ? '<a href="private_file.php?ot=' . $id . '" target="_blank" rel="noopener">Open</a>' : 'None' ?></dd></div>
        <div><dt>Filed</dt><dd><?= e(date('M j, Y g:i A', strtotime($ot['created_at']))) ?></dd></div>
      </dl></section>

      <section class="panel"><h2>Computation</h2>
        <?php if (!$calc): ?><p class="muted">Not computed.</p><?php else: ?>
        <p class="muted small"><?= e(DAY_TYPE_LABELS[$calc['day_type']] ?? $calc['day_type']) ?><?= $calc['holiday_name'] ? ' · ' . e($calc['holiday_name']) : '' ?></p>
        <dl class="facts">
          <?php foreach (['regular_ot_minutes' => 'Regular OT', 'rest_day_ot_minutes' => 'Rest day OT', 'holiday_ot_minutes' => 'Holiday OT',
                          'special_holiday_ot_minutes' => 'Special holiday OT', 'night_diff_minutes' => 'Night differential'] as $f => $label): ?>
            <div><dt><?= $label ?></dt><dd<?= (int) $calc[$f] ? '' : ' class="muted"' ?>><?= (int) $calc[$f] ? e(fmt_minutes((int) $calc[$f])) : '—' ?></dd></div>
          <?php endforeach; ?>
          <?php $pct = fn ($m) => rtrim(rtrim(number_format((float) $m * 100, 1), '0'), '.') . '%'; ?>
          <div><dt>Rates</dt><dd><?= e(($calc['first8_multiplier'] !== null ? $pct($calc['first8_multiplier']) . ' first ' . fmt_days((float) hr_policy((int) $ot['company_id'])['regular_hours_per_day']) . 'h, then ' : '')
              . $pct($calc['excess_multiplier']) . ((int) $calc['night_diff_minutes'] ? ' + ' . $pct($calc['night_diff_rate']) . ' night' : '')) ?></dd></div>
          <div><dt>Estimated pay</dt><dd><?= $calc['estimated_amount'] !== null ? '₱' . number_format((float) $calc['estimated_amount'], 2) . ' <span class="muted">at ₱' . number_format((float) $calc['hourly_rate'], 2) . '/hr</span>' : '<span class="muted">No salary rate on file</span>' ?></dd></div>
        </dl>
        <p class="field__hint">Based on <?= e(fmt_minutes((int) $calc['counted_minutes'])) ?><?= $ot['status'] === 'approved' ? ' approved' : ' requested' ?>. Final pay is computed in payroll.</p>
        <?php endif; ?>
      </section>
    </div>

    <section class="panel trail-panel"><h2>Approval</h2><?php render_trail($trail); ?>
      <?php if ($canAct): ?>
        <form method="post" action="overtime.php" class="decide" id="decide">
          <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="decide"><input type="hidden" name="id" value="<?= $id ?>">
          <div class="form-grid">
            <label class="field"><span class="field__label">Approve hours (optional)</span>
              <input class="input" type="number" name="approved_hours" step="0.25" min="0.25" max="<?= (int) $ot['requested_minutes'] / 60 ?>" placeholder="<?= e(rtrim(rtrim(number_format($minutes / 60, 2), '0'), '.')) ?>">
              <span class="field__hint">Leave blank to approve all <?= e(fmt_minutes($minutes)) ?>.</span></label>
            <label class="field"><span class="field__label">Remarks</span><input class="input" name="remarks" maxlength="1000" placeholder="Required when rejecting"></label>
          </div>
          <div class="decide__buttons"><button class="btn btn--danger-ghost" type="submit" name="decision" value="rejected">Reject</button>
            <button class="btn btn--primary" type="submit" name="decision" value="approved">Approve</button></div>
        </form>
      <?php endif; ?>
    </section>
    <?php layout_end(['assets/employees.js']); exit;
}

// ---------------- Lists ----------------
$inbox = array_values(array_filter(approval_inbox($user), fn ($q) => $q['approvable_type'] === 'overtime_requests'));
$tabs = [];
if ($me) $tabs['mine'] = ['My overtime', 'overtime.php?tab=mine'];
$tabs['approve'] = ['To approve', 'overtime.php?tab=approve', count($inbox)];
if ($canManage) {
    $tabs['all'] = ['All requests', 'overtime.php?tab=all'];
    $tabs['alerts'] = ['Alerts', 'overtime.php?tab=alerts'];
}
if (!isset($tabs[$tab])) $tab = array_key_first($tabs);

layout_start('Overtime', 'overtime');
?>
<section class="page-head"><div><h1>Overtime</h1></div>
  <?php if ($me || $canManage): ?><a class="btn btn--primary" href="overtime.php?action=file">File overtime</a><?php endif; ?></section>
<?= ui_subnav($tabs, $tab) ?>
<?php
$listSql = 'SELECT o.*, e.first_name, e.last_name, e.employee_no, c.day_type, c.night_diff_minutes FROM overtime_requests o
            JOIN employees e ON e.id = o.employee_id LEFT JOIN overtime_computations c ON c.overtime_request_id = o.id WHERE ';
$rows = [];
if ($tab === 'mine') {
    $rows = $db->query($listSql . 'o.employee_id = ' . (int) $me['id'] . ' ORDER BY o.work_date DESC, o.id DESC LIMIT 100')->fetch_all(MYSQLI_ASSOC);
} elseif ($tab === 'approve') {
    $ids = array_map(fn ($q) => (int) $q['approvable_id'], $inbox);
    $rows = $ids ? $db->query($listSql . 'o.id IN (' . implode(',', $ids) . ') ORDER BY o.work_date')->fetch_all(MYSQLI_ASSOC) : [];
} elseif ($tab === 'all') {
    $status = (string) ($_GET['status'] ?? '');
    $st = in_array($status, ['pending', 'approved', 'rejected', 'cancelled'], true) ? " AND o.status = '$status'" : '';
    $rows = $db->query($listSql . company_filter('o.company_id') . $st . ' ORDER BY o.work_date DESC, o.id DESC LIMIT 200')->fetch_all(MYSQLI_ASSOC);
}

if ($tab === 'alerts'):
    $from = valid_date((string) ($_GET['from'] ?? '')) ?? date('Y-m-01');
    $to = valid_date((string) ($_GET['to'] ?? '')) ?? date('Y-m-t');
    $alerts = overtime_alerts($from, $to);
    $groups = ['excessive' => ['Excessive OT', 'Over the daily, weekly or monthly limit in the HR policy.'],
               'unapproved' => ['Unapproved OT', 'Attendance shows work past the schedule with no approved overtime.'],
               'no_prior' => ['OT without prior authorization', 'Filed after the overtime had started.'],
               'missing' => ['Missing approval', 'Still waiting for an approver past the allowed time, or the date has passed.']]; ?>
  <form class="filters panel filters--panel" method="get" action="overtime.php"><input type="hidden" name="tab" value="alerts">
    <label class="field"><span class="field__label">From</span><input class="input" type="date" name="from" value="<?= e($from) ?>"></label>
    <label class="field"><span class="field__label">To</span><input class="input" type="date" name="to" value="<?= e($to) ?>"></label>
    <button class="btn btn--ghost btn--sm" type="submit">Show</button></form>
  <div class="alert-groups">
  <?php foreach ($groups as $k => [$title, $hint]): ?>
    <section class="panel"><h2><?= e($title) ?> <span class="count"><?= count($alerts[$k]) ?></span></h2><p class="muted small"><?= e($hint) ?></p>
      <?php if (!$alerts[$k]): ?><p class="muted">None.</p><?php else: ?><ul class="line-list">
        <?php foreach ($alerts[$k] as $a): ?><li><span><strong><?= e($a['name']) ?></strong> · <?= e($a['detail']) ?></span>
          <?php if ($a['id']): ?><a href="overtime.php?action=view&id=<?= (int) $a['id'] ?>">Open</a><?php endif; ?></li><?php endforeach; ?></ul><?php endif; ?>
    </section>
  <?php endforeach; ?></div>
<?php else: ?>
  <section class="panel">
    <?php if ($tab === 'all'): ?><form class="filters" method="get" action="overtime.php"><input type="hidden" name="tab" value="all">
      <select class="input" name="status" aria-label="Status" onchange="this.form.submit()"><?= ui_options(['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled'], $_GET['status'] ?? '', 'All statuses') ?></select></form><?php endif; ?>
    <?php if (!$rows): ?><p class="empty"><?= $tab === 'approve' ? 'Nothing waiting for your approval.' : 'No overtime requests yet.' ?></p><?php else: ?>
    <div class="table-wrap"><table class="data"><thead><tr><?php if ($tab !== 'mine'): ?><th scope="col">Employee</th><?php endif; ?><th scope="col">Date</th><th scope="col">Time</th><th scope="col">Hours</th><th scope="col" class="col-opt">Type</th><th scope="col">Status</th></tr></thead>
      <tbody><?php foreach ($rows as $r): ?><tr>
        <?php if ($tab !== 'mine'): ?><td><?= e($r['last_name'] . ', ' . $r['first_name']) ?><span class="emp-no"><?= e($r['employee_no']) ?></span></td><?php endif; ?>
        <td><a class="emp-name" href="overtime.php?action=view&id=<?= (int) $r['id'] ?>"><?= e(fmt_date($r['work_date'], 'D, M j')) ?></a></td>
        <td><?= e(date('g:i A', strtotime($r['start_at']))) ?> – <?= e(date('g:i A', strtotime($r['end_at']))) ?></td>
        <td><?= e(fmt_minutes((int) ($r['approved_minutes'] ?? $r['requested_minutes']))) ?><?= !(int) $r['is_pre_approved'] ? ' <span class="chip chip--consent chip--xs" title="Filed after the overtime started">Late</span>' : '' ?></td>
        <td class="col-opt"><?= e(DAY_TYPE_LABELS[$r['day_type']] ?? '—') ?><?= (int) $r['night_diff_minutes'] ? ' <span class="muted">+ night</span>' : '' ?></td>
        <td><?= ui_chip($r['status']) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
  </section>
<?php endif; ?>
<?php layout_end(['assets/employees.js']);
