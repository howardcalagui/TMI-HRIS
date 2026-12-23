<?php
/**
 * leave.php — Leave applications.
 *   ?tab=mine (default) · ?tab=approve · ?tab=all · ?action=apply · ?action=view&id= · ?action=preview (JSON)
 *   POST op=apply|decide|cancel
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/uploads.php';
require_once __DIR__ . '/includes/leave_lib.php';

$user = require_login();
ensure_permissions();
if (!user_can('self.leave') && !user_can('leave.manage')) require_permission('self.leave');
$db = db();
$canManage = user_can('leave.manage');
$me = $user['employee_id'] ? find_employee_basic((int) $user['employee_id']) : null;

/** Employee the form is for: HR may choose; everyone else files for themselves. */
function leave_target(?array $me, bool $canManage, ?int $chosen): ?array
{
    if ($canManage && $chosen) return find_employee_basic($chosen);
    return $me;
}

// ---------------- Live preview (JSON) ----------------
if (($_GET['action'] ?? '') === 'preview') {
    $emp = leave_target($me, $canManage, get_id('employee_id'));
    if (!$emp) json_response(['ok' => false, 'message' => 'Choose the employee.']);
    $in = ['leave_type_id' => get_id('leave_type_id'), 'date_from' => (string) ($_GET['date_from'] ?? ''),
           'date_to' => (string) ($_GET['date_to'] ?? ''), 'is_half_day' => !empty($_GET['is_half_day']), 'reason' => 'preview'];
    if (!$in['leave_type_id'] || !valid_date($in['date_from'])) json_response(['ok' => false, 'message' => '']);
    [, $err, $p] = validate_leave($emp, $in, !empty($_GET['has_file']));
    $b = $p['balance'];
    json_response([
        'ok' => true,
        'count' => $p['count'],
        'skipped' => array_map(fn ($d, $why) => fmt_date($d, 'D, M j') . ' — ' . $why, array_keys($p['skipped']), $p['skipped']),
        'tracked' => $b ? $b['tracked'] : false,
        'available' => $b ? $b['available'] : null,
        'after' => $b && $b['tracked'] ? $b['available'] - $p['count'] : null,
        'errors' => array_values($err),
    ]);
}

$errors = [];
$form = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The form expired. Please try again.'); redirect('leave.php'); }
    $op = (string) ($_POST['op'] ?? '');

    // ----- Apply -----
    if ($op === 'apply') {
        $form = ['employee_id' => $canManage ? post_id('employee_id') : ($me['id'] ?? null), 'leave_type_id' => post_id('leave_type_id'),
                 'date_from' => post_str('date_from', 10), 'date_to' => post_str('date_to', 10),
                 'is_half_day' => !empty($_POST['is_half_day']), 'reason' => post_str('reason', 2000)];
        $emp = leave_target($me, $canManage, $form['employee_id']);
        if (!$emp) $errors['employee_id'] = $canManage ? 'Choose the employee.' : 'Your account is not linked to an employee record.';
        $forOther = $emp && (!$me || (int) $emp['id'] !== (int) $me['id']);
        [$tmp, $ext, $size, $fileErr] = check_upload('attachment', ['pdf', 'jpg', 'png']);
        if ($fileErr) $errors['attachment'] = $fileErr;
        if ($emp && !$errors) {
            [$clean, $vErrors, $preview] = validate_leave($emp, $form, (bool) $tmp);
            $errors += $vErrors;
        }
        if (!$errors) {
            $moved = [];
            try {
                $db->begin_transaction();
                $cid = (int) $emp['company_id'];
                $eid = (int) $emp['id'];
                $count = (float) $preview['count'];
                $stmt = $db->prepare("INSERT INTO leave_applications (company_id, employee_id, leave_type_id, date_from, date_to, is_half_day,
                                      days_requested, reason, status) VALUES (?,?,?,?,?,?,?,?,'pending')");
                $stmt->bind_param('iiissids', $cid, $eid, $clean['leave_type_id'], $clean['date_from'], $clean['date_to'],
                                  $clean['is_half_day'], $count, $clean['reason']);
                $stmt->execute();
                $appId = (int) $db->insert_id;
                $stmt->close();
                $stmt = $db->prepare('INSERT INTO leave_application_days (leave_application_id, employee_id, leave_date, day_fraction) VALUES (?,?,?,?)');
                foreach ($preview['days'] as $d) {
                    $stmt->bind_param('iisd', $appId, $eid, $d['date'], $d['fraction']);
                    $stmt->execute();
                }
                $stmt->close();
                if ($tmp) {
                    $path = save_upload($tmp, $ext, "leave/$eid", 'leave_' . $appId, $moved);
                    $stmt = $db->prepare('UPDATE leave_applications SET attachment_path = ? WHERE id = ?');
                    $stmt->bind_param('si', $path, $appId);
                    $stmt->execute();
                    $stmt->close();
                }
                $flow = approval_start($cid, 'leave', $appId, (int) $user['id']);
                if ($flow['status'] === 'approved') leave_finalize($appId, 'approved', (int) $user['id']);
                audit($cid, $user['id'], 'leave_applications', $appId, 'filed', ['type' => $preview['type']['code'], 'days' => $count,
                      'from' => $clean['date_from'], 'to' => $clean['date_to'], 'for_other' => $forOther]);
                $db->commit();
                flash('ok', $preview['type']['name'] . ' filed: ' . fmt_days($count) . ' day(s).'
                    . ($flow['status'] === 'approved' ? ' No approver was needed, so it is approved.' : ' Sent for approval.'));
                redirect('leave.php?action=view&id=' . $appId);
            } catch (Throwable $ex) {
                try { $db->rollback(); } catch (Throwable $ignored) {}
                foreach ($moved as $f) @unlink($f);
                $errors['_'] = DEBUG ? 'Not filed: ' . $ex->getMessage() : 'Not filed. Try again.';
            }
        }
        $_GET['action'] = 'apply';
    }

    // ----- Approve / reject -----
    if ($op === 'decide') {
        $id = (int) post_id('id');
        $app = leave_application($id);
        $req = $app ? approval_for('leave', $id) : null;
        $decision = (string) ($_POST['decision'] ?? '');
        $remarks = post_str('remarks', 1000);
        if (!$app || !$req || !approval_can_act($req, $user)) {
            flash('bad', 'You cannot act on this application now.');
        } elseif (!in_array($decision, ['approved', 'rejected'], true)) {
            flash('bad', 'Choose approve or reject.');
        } elseif ($decision === 'rejected' && $remarks === '') {
            flash('bad', 'Give a reason when rejecting.');
            redirect('leave.php?action=view&id=' . $id . '#decide');
        } else {
            // Balance may have changed since filing (another leave approved, credits adjusted)
            if ($decision === 'approved') {
                $type = leave_type((int) $app['leave_type_id']);
                $bal = leave_balance((int) $app['employee_id'], $type, (int) substr($app['date_from'], 0, 4));
                $availableForThis = $bal['ending'] - ($bal['pending'] - (float) $app['days_requested']);
                if ($bal['tracked'] && (float) $app['days_requested'] > $availableForThis + 0.0001) {
                    flash('bad', 'Insufficient leave balance now: ' . fmt_days($availableForThis) . ' day(s) available for this application. Reject it, or ask HR to adjust credits first.');
                    redirect('leave.php?action=view&id=' . $id . '#decide');
                }
            }
            $db->begin_transaction();
            $status = approval_act((int) $req['id'], $user, $decision, $remarks ?: null);
            if ($status !== 'pending') leave_finalize($id, $status, (int) $user['id']);
            audit((int) $app['company_id'], $user['id'], 'leave_applications', $id, 'approval_' . $decision, ['result' => $status]);
            $db->commit();
            flash('ok', $status === 'pending' ? 'Approved. Sent to the next approver.' : 'Leave application ' . $status . '.');
        }
        redirect('leave.php?action=view&id=' . $id);
    }

    // ----- Cancel: requester while pending; HR also after approval (days go back) -----
    if ($op === 'cancel') {
        $id = (int) post_id('id');
        $app = leave_application($id);
        $isOwner = $app && $me && (int) $app['employee_id'] === (int) $me['id'];
        $ok = $app && ($app['status'] === 'pending' && ($isOwner || $canManage) || $app['status'] === 'approved' && $canManage);
        $why = post_str('remarks', 500);
        if (!$ok) {
            flash('bad', 'This application cannot be cancelled.');
        } elseif ($app['status'] === 'approved' && $why === '') {
            flash('bad', 'Give a reason for cancelling an approved leave.');
        } else {
            $db->begin_transaction();
            $wasApproved = $app['status'] === 'approved';
            $db->query("UPDATE leave_applications SET status = 'cancelled' WHERE id = $id");
            if ($wasApproved) {
                leave_reverse($id, (int) $user['id'], 'Cancelled after approval: ' . $why);
            } elseif ($req = approval_for('leave', $id)) {
                approval_cancel((int) $req['id'], $isOwner ? 'Cancelled by the requester.' : 'Cancelled by HR.');
            }
            audit((int) $app['company_id'], $user['id'], 'leave_applications', $id, 'cancelled', ['was' => $app['status'], 'reason' => $why ?: null]);
            $db->commit();
            flash('ok', 'Leave cancelled.' . ($wasApproved && $app['annual_credits'] !== null ? ' ' . fmt_days((float) $app['days_requested']) . ' day(s) returned to the balance.' : ''));
        }
        redirect('leave.php?action=view&id=' . $id);
    }
}

$action = (string) ($_GET['action'] ?? '');
$tab = (string) ($_GET['tab'] ?? ($me ? 'mine' : 'all'));
$year = (int) ($_GET['year'] ?? date('Y'));
if ($year < 2000 || $year > 2100) $year = (int) date('Y');

/** Balance table rows for one employee and year. */
function balance_rows(array $emp, int $year): array
{
    $rows = [];
    foreach (leave_types_for((int) $emp['company_id']) as $t) {
        if (!leave_type_applies($t, $emp)) continue;
        $rows[] = ['type' => $t, 'b' => leave_balance((int) $emp['id'], $t, $year)];
    }
    return $rows;
}

function render_balances(array $rows, bool $compact = false): void
{
    if (!$rows) { echo '<p class="muted">No leave types.</p>'; return; }
    echo '<div class="table-wrap"><table class="data data--num"><thead><tr><th scope="col">Leave type</th>';
    $cols = $compact ? ['ending' => 'Balance', 'pending' => 'Pending', 'available' => 'Available']
                     : ['beginning' => 'Beginning', 'earned' => 'Earned', 'used' => 'Used', 'adjustment' => 'Adjustment',
                        'pending' => 'Pending', 'approved' => 'Approved', 'ending' => 'Ending', 'available' => 'Available'];
    foreach ($cols as $label) echo '<th scope="col" class="num">' . $label . '</th>';
    echo '</tr></thead><tbody>';
    foreach ($rows as $r) {
        $t = $r['type'];
        $b = $r['b'];
        echo '<tr><th scope="row">' . e($t['name']) . ($t['is_paid'] ? '' : ' <span class="muted small">(unpaid)</span>') . '</th>';
        foreach (array_keys($cols) as $k) {
            if (!$b['tracked'] && !in_array($k, ['pending', 'approved', 'used'], true)) {
                $note = $t['max_days_per_filing'] !== null ? 'Up to ' . fmt_days((float) $t['max_days_per_filing']) . ' per filing' : 'Per occurrence';
                echo '<td class="num muted"' . ($k === 'available' ? ' title="' . e($note) . '"' : '') . '>' . ($k === 'available' ? e($note) : '—') . '</td>';
                continue;
            }
            $v = (float) $b[$k];
            $cls = $k === 'available' ? ($v <= 0 ? ' neg' : ' strong') : '';
            echo '<td class="num' . $cls . '">' . ($v == 0.0 && $k !== 'available' && $k !== 'ending' ? '<span class="muted">0</span>' : e(fmt_days($v))) . '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></div>';
}

// ---------------- Apply form ----------------
if ($action === 'apply') {
    $v = $form ?? ['employee_id' => $me['id'] ?? ($canManage ? get_id('employee_id') : null), 'leave_type_id' => null,
                   'date_from' => date('Y-m-d', strtotime('+1 day')), 'date_to' => '', 'is_half_day' => false, 'reason' => ''];
    $err = $errors;
    $target = leave_target($me, $canManage, $v['employee_id'] ? (int) $v['employee_id'] : null);
    $types = [];
    if ($target) {
        foreach (leave_types_for((int) $target['company_id']) as $t) if (leave_type_applies($t, $target)) $types[(int) $t['id']] = $t;
    }
    layout_start('Apply for leave', 'leave');
    ?>
    <section class="page-head"><div><p class="crumbs"><a href="leave.php">Leave</a> / Apply</p><h1>Apply for leave</h1>
      <p class="muted">Rest days and holidays inside the dates are not counted.</p></div></section>
    <?php if ($err): ?><div class="alert alert--bad" role="alert"><?= isset($err['_']) ? e($err['_']) : 'Check the highlighted fields. Choose the attachment again if you had selected one.' ?></div><?php endif; ?>
    <?php if ($canManage): ?>
      <form method="get" action="leave.php" class="filters panel filters--panel"><input type="hidden" name="action" value="apply">
        <label class="field field--wide"><span class="field__label">Employee</span>
          <select class="input" name="employee_id" onchange="this.form.submit()"<?= ui_aria($err, 'employee_id') ?>><?= ui_options(employee_options(), $v['employee_id'] ?? '', 'Select') ?></select>
          <span class="field__hint">HR can file for any employee.</span><?= ui_err($err, 'employee_id') ?></label>
        <noscript><button class="btn btn--ghost btn--sm" type="submit">Load</button></noscript></form>
    <?php endif; ?>
    <?php if (!$target): ?>
      <section class="panel"><p class="empty"><?= $canManage ? 'Choose an employee to file for.' : 'Your account is not linked to an employee record. Ask HR to link it.' ?></p></section>
    <?php else: ?>
    <form method="post" action="leave.php" enctype="multipart/form-data" class="emp-form" novalidate id="leave_form">
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="apply">
      <input type="hidden" name="employee_id" value="<?= (int) $target['id'] ?>">
      <div class="leave-layout">
        <fieldset class="panel form-section"><legend>Leave<?= $canManage && (!$me || (int) $me['id'] !== (int) $target['id']) ? ' for ' . e($target['full_name']) : '' ?></legend>
          <div class="form-grid">
            <label class="field field--wide"><span class="field__label">Leave type</span>
              <select class="input" name="leave_type_id" id="lv_type"<?= ui_aria($err, 'leave_type_id') ?>><?= ui_options(array_map(fn ($t) => $t['name'], $types), $v['leave_type_id'] ?? '', 'Select') ?></select>
              <?= ui_err($err, 'leave_type_id') ?></label>
            <label class="field"><span class="field__label">Date from</span><input class="input" type="date" name="date_from" id="lv_from" value="<?= e((string) $v['date_from']) ?>"<?= ui_aria($err, 'date_from') ?>><?= ui_err($err, 'date_from') ?></label>
            <label class="field"><span class="field__label">Date to</span><input class="input" type="date" name="date_to" id="lv_to" value="<?= e((string) $v['date_to']) ?>"<?= ui_aria($err, 'date_to') ?>>
              <span class="field__hint">Leave blank for one day.</span><?= ui_err($err, 'date_to') ?></label>
            <label class="check field--wide"><input type="checkbox" name="is_half_day" value="1" id="lv_half"<?= $v['is_half_day'] ? ' checked' : '' ?>> Half day (single date only)</label>
            <?= ui_err($err, 'is_half_day') ?>
            <label class="field field--wide"><span class="field__label">Reason</span><textarea class="input" name="reason" rows="3" maxlength="2000"<?= ui_aria($err, 'reason') ?>><?= e((string) $v['reason']) ?></textarea><?= ui_err($err, 'reason') ?></label>
            <label class="field field--wide"><span class="field__label">Attachment</span>
              <input class="input" type="file" name="attachment" id="lv_file" accept="application/pdf,image/jpeg,image/png"<?= ui_aria($err, 'attachment') ?>>
              <span class="field__hint" id="lv_attach_hint">e.g. medical certificate. PDF, JPG or PNG, up to 5 MB.</span><?= ui_err($err, 'attachment') ?></label>
          </div>
        </fieldset>
        <aside class="panel leave-summary" aria-live="polite">
          <h2>Summary</h2>
          <dl class="facts">
            <div><dt>Number of days</dt><dd id="lv_count">—</dd></div>
            <div><dt>Available now</dt><dd id="lv_avail">—</dd></div>
            <div><dt>Remaining after</dt><dd id="lv_after">—</dd></div>
          </dl>
          <div id="lv_skipped" class="small muted"></div>
          <ul id="lv_problems" class="problems"></ul>
        </aside>
      </div>
      <p class="note">Goes to your supervisor, then HR. Longer leave also needs final approval.</p>
      <div class="form-actions"><a class="btn btn--ghost" href="leave.php">Cancel</a><button class="btn btn--primary" type="submit">Submit application</button></div>
    </form>
    <script>
      (() => {
        const f = document.getElementById('leave_form'); if (!f) return;
        const $ = (id) => document.getElementById(id);
        const types = <?= json_encode(array_map(fn ($t) => ['attach' => $t['requires_attachment_after_days'] === null ? null : (float) $t['requires_attachment_after_days'],
                                                          'max' => $t['max_days_per_filing'] === null ? null : (float) $t['max_days_per_filing']], $types), JSON_HEX_TAG) ?>;
        const fmt = (n) => (Math.round(n * 100) / 100).toString();
        let timer = null, seq = 0;
        const run = async () => {
          const t = $('lv_type').value, from = $('lv_from').value;
          const tt = types[t];
          $('lv_attach_hint').textContent = !tt || tt.attach === null ? 'Optional. PDF, JPG or PNG, up to 5 MB.'
            : (tt.attach === 0 ? 'Required for this leave type. PDF, JPG or PNG, up to 5 MB.' : 'Required for more than ' + fmt(tt.attach) + ' day(s). PDF, JPG or PNG, up to 5 MB.');
          if (!t || !from) { ['lv_count', 'lv_avail', 'lv_after'].forEach((i) => $(i).textContent = '—'); $('lv_problems').innerHTML = ''; $('lv_skipped').textContent = ''; return; }
          const q = new URLSearchParams({ action: 'preview', employee_id: f.employee_id.value, leave_type_id: t, date_from: from,
            date_to: $('lv_to').value, is_half_day: $('lv_half').checked ? 1 : '', has_file: $('lv_file').files.length ? 1 : '' });
          const my = ++seq;
          try {
            const r = await (await fetch('leave.php?' + q, { headers: { Accept: 'application/json' } })).json();
            if (my !== seq || !r.ok) return;
            $('lv_count').textContent = fmt(r.count) + ' day(s)';
            $('lv_avail').textContent = r.tracked ? fmt(r.available) + ' day(s)' : (tt && tt.max !== null ? 'Up to ' + fmt(tt.max) + ' per filing' : 'Not credit-based');
            $('lv_after').textContent = r.tracked ? fmt(r.after) + ' day(s)' : '—';
            $('lv_after').classList.toggle('neg', r.tracked && r.after < 0);
            $('lv_skipped').textContent = r.skipped.length ? 'Not counted: ' + r.skipped.join('; ') : '';
            $('lv_problems').innerHTML = '';
            r.errors.forEach((m) => { const li = document.createElement('li'); li.textContent = m; $('lv_problems').appendChild(li); });
          } catch (e) { /* the server checks again on submit */ }
        };
        const later = () => { clearTimeout(timer); timer = setTimeout(run, 250); };
        ['lv_type', 'lv_from', 'lv_to', 'lv_half', 'lv_file'].forEach((i) => { $(i).addEventListener('input', later); $(i).addEventListener('change', later); });
        run();
      })();
    </script>
    <?php endif; ?>
    <?php layout_end(['assets/employees.js']); exit;
}

// ---------------- View ----------------
if ($action === 'view') {
    $id = (int) get_id('id');
    $app = leave_application($id);
    if (!$app || !can_view_request('leave', $app, $user, 'leave.manage')) { flash('bad', 'Leave application not found.'); redirect('leave.php'); }
    $req = approval_for('leave', $id);
    $trail = $req ? approval_trail((int) $req['id']) : [];
    $canAct = $req && approval_can_act($req, $user);
    $isOwner = $me && (int) $app['employee_id'] === (int) $me['id'];
    $emp = $db->query('SELECT * FROM employees WHERE id = ' . (int) $app['employee_id'])->fetch_assoc();
    $type = leave_type((int) $app['leave_type_id']);
    $bal = leave_balance((int) $app['employee_id'], $type, (int) substr($app['date_from'], 0, 4));
    $days = $db->query('SELECT leave_date, day_fraction FROM leave_application_days WHERE leave_application_id = ' . $id . ' ORDER BY leave_date')->fetch_all(MYSQLI_ASSOC);
    $skipped = leave_day_list($emp, $app['date_from'], $app['date_to'], false)['skipped'];
    layout_start('Leave application', 'leave');
    ?>
    <section class="page-head"><div><p class="crumbs"><a href="leave.php">Leave</a> / Application #<?= $id ?></p>
      <h1><?= e($app['type_name']) ?> <?= ui_chip($app['status']) ?></h1>
      <p class="muted"><?= e($app['first_name'] . ' ' . $app['last_name']) ?> · <?= e(fmt_date($app['date_from'])) ?><?= $app['date_to'] !== $app['date_from'] ? ' to ' . e(fmt_date($app['date_to'])) : '' ?>
        · <?= e(fmt_days((float) $app['days_requested'])) ?> day(s)<?= (int) $app['is_half_day'] ? ' (half day)' : '' ?></p></div>
      <div class="head-actions">
        <?php if ($app['status'] === 'pending' && ($isOwner || $canManage)): ?>
          <?= ui_post_button('leave.php', ['op' => 'cancel', 'id' => $id], 'Cancel application', 'btn btn--danger-ghost', 'Cancel this leave application?') ?>
        <?php endif; ?>
      </div></section>

    <div class="detail-grid">
      <section class="panel"><h2>Application</h2><dl class="facts">
        <div><dt>Leave type</dt><dd><?= e($app['type_name']) ?> <span class="muted">(<?= e($app['type_code']) ?>)</span></dd></div>
        <div><dt>Dates</dt><dd><?= e(fmt_date($app['date_from'], 'D, M j, Y')) ?><?= $app['date_to'] !== $app['date_from'] ? ' to ' . e(fmt_date($app['date_to'], 'D, M j, Y')) : '' ?></dd></div>
        <div><dt>Days counted</dt><dd><?= e(fmt_days((float) $app['days_requested'])) ?></dd></div>
        <div><dt>Reason</dt><dd class="wrap"><?= e($app['reason'] ?: '—') ?></dd></div>
        <div><dt>Attachment</dt><dd><?= $app['attachment_path'] ? '<a href="private_file.php?leave=' . $id . '" target="_blank" rel="noopener">Open</a>' : 'None' ?></dd></div>
        <div><dt>Filed</dt><dd><?= e(date('M j, Y g:i A', strtotime($app['created_at']))) ?></dd></div>
      </dl></section>

      <section class="panel"><h2>Days and balance</h2>
        <?php if ($days): ?><p class="small"><strong>Counted:</strong> <?= e(implode(', ', array_map(fn ($d) => fmt_date($d['leave_date'], 'M j') . ((float) $d['day_fraction'] < 1 ? ' (½)' : ''), $days))) ?></p><?php endif; ?>
        <?php if ($skipped): ?><p class="small muted"><strong>Not counted:</strong> <?= e(implode('; ', array_map(fn ($d, $w) => fmt_date($d, 'M j') . ' — ' . $w, array_keys($skipped), $skipped))) ?></p><?php endif; ?>
        <?php if ($bal['tracked']): ?>
        <dl class="facts">
          <div><dt>Ending balance <?= e(substr($app['date_from'], 0, 4)) ?></dt><dd><?= e(fmt_days($bal['ending'])) ?></dd></div>
          <div><dt>Pending (all)</dt><dd><?= e(fmt_days($bal['pending'])) ?></dd></div>
          <div><dt>Available</dt><dd class="<?= $bal['available'] < 0 ? 'neg' : 'strong' ?>"><?= e(fmt_days($bal['available'])) ?></dd></div>
        </dl>
        <?php else: ?><p class="muted small">This leave type is granted per occurrence and does not use credits.</p><?php endif; ?>
      </section>
    </div>

    <section class="panel trail-panel"><h2>Approval</h2><?php render_trail($trail); ?>
      <?php if ($canAct): ?>
        <form method="post" action="leave.php" class="decide" id="decide">
          <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="decide"><input type="hidden" name="id" value="<?= $id ?>">
          <label class="field"><span class="field__label">Remarks</span><input class="input" name="remarks" maxlength="1000" placeholder="Required when rejecting"></label>
          <div class="decide__buttons"><button class="btn btn--danger-ghost" type="submit" name="decision" value="rejected">Reject</button>
            <button class="btn btn--primary" type="submit" name="decision" value="approved">Approve</button></div>
        </form>
      <?php endif; ?>
      <?php if ($app['status'] === 'approved' && $canManage): ?>
        <form method="post" action="leave.php" class="decide decide--muted js-confirm" data-confirm="Cancel this approved leave? The days go back to the balance.">
          <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="cancel"><input type="hidden" name="id" value="<?= $id ?>">
          <label class="field"><span class="field__label">Cancel approved leave (HR)</span><input class="input" name="remarks" maxlength="500" required placeholder="Reason, e.g. employee reported for work"></label>
          <div class="decide__buttons"><button class="btn btn--danger-ghost" type="submit">Cancel leave</button></div>
        </form>
      <?php endif; ?>
    </section>
    <?php layout_end(['assets/employees.js']); exit;
}

// ---------------- Lists ----------------
$inbox = array_values(array_filter(approval_inbox($user), fn ($q) => $q['approvable_type'] === 'leave_applications'));
$tabs = [];
if ($me) $tabs['mine'] = ['My leave', 'leave.php?tab=mine'];
$tabs['approve'] = ['To approve', 'leave.php?tab=approve', count($inbox)];
if ($canManage) $tabs['all'] = ['All applications', 'leave.php?tab=all'];
if (!isset($tabs[$tab])) $tab = array_key_first($tabs);

layout_start('Leave', 'leave');
?>
<section class="page-head"><div><h1>Leave</h1></div>
  <div class="head-actions">
    <?php if (user_can('leave.admin')): ?><a class="btn btn--ghost" href="leave_admin.php">Leave setup</a><?php endif; ?>
    <?php if ($me || $canManage): ?><a class="btn btn--primary" href="leave.php?action=apply">Apply for leave</a><?php endif; ?>
  </div></section>
<?= ui_subnav($tabs, $tab) ?>
<?php
$listSql = 'SELECT a.*, t.name AS type_name, e.first_name, e.last_name, e.employee_no FROM leave_applications a
            JOIN leave_types t ON t.id = a.leave_type_id JOIN employees e ON e.id = a.employee_id WHERE ';
$rows = [];
if ($tab === 'mine') {
    $rows = $db->query($listSql . 'a.employee_id = ' . (int) $me['id'] . ' ORDER BY a.date_from DESC, a.id DESC LIMIT 100')->fetch_all(MYSQLI_ASSOC);
} elseif ($tab === 'approve') {
    $ids = array_map(fn ($q) => (int) $q['approvable_id'], $inbox);
    $rows = $ids ? $db->query($listSql . 'a.id IN (' . implode(',', $ids) . ') ORDER BY a.date_from')->fetch_all(MYSQLI_ASSOC) : [];
} else {
    $status = (string) ($_GET['status'] ?? '');
    $st = in_array($status, ['pending', 'approved', 'rejected', 'cancelled'], true) ? " AND a.status = '$status'" : '';
    $rows = $db->query($listSql . company_filter('a.company_id') . $st . ' ORDER BY a.date_from DESC, a.id DESC LIMIT 200')->fetch_all(MYSQLI_ASSOC);
}

if ($tab === 'mine'): ?>
  <section class="panel"><div class="panel__head"><h2>My leave credits</h2>
    <form method="get" action="leave.php" class="filters"><input type="hidden" name="tab" value="mine">
      <select class="input" name="year" aria-label="Year" onchange="this.form.submit()"><?= ui_options(array_combine($r = range((int) date('Y') + 1, (int) date('Y') - 3), $r), $year) ?></select></form></div>
    <?php render_balances(balance_rows($me, $year)); ?>
    <p class="field__hint">Pending is not yet deducted from the ending balance; available = ending − pending.</p>
  </section>
<?php endif; ?>
<section class="panel">
  <?php if ($tab === 'all'): ?><form class="filters" method="get" action="leave.php"><input type="hidden" name="tab" value="all">
    <select class="input" name="status" aria-label="Status" onchange="this.form.submit()"><?= ui_options(['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled'], $_GET['status'] ?? '', 'All statuses') ?></select></form><?php endif; ?>
  <?php if ($tab === 'mine'): ?><h2>My applications</h2><?php endif; ?>
  <?php if (!$rows): ?><p class="empty"><?= $tab === 'approve' ? 'Nothing waiting for your approval.' : 'No leave applications yet.' ?></p><?php else: ?>
  <div class="table-wrap"><table class="data"><thead><tr><?php if ($tab !== 'mine'): ?><th scope="col">Employee</th><?php endif; ?><th scope="col">Leave type</th><th scope="col">Dates</th><th scope="col">Days</th><th scope="col">Status</th></tr></thead>
    <tbody><?php foreach ($rows as $r): ?><tr>
      <?php if ($tab !== 'mine'): ?><td><?= e($r['last_name'] . ', ' . $r['first_name']) ?><span class="emp-no"><?= e($r['employee_no']) ?></span></td><?php endif; ?>
      <td><a class="emp-name" href="leave.php?action=view&id=<?= (int) $r['id'] ?>"><?= e($r['type_name']) ?></a></td>
      <td><?= e(fmt_date($r['date_from'], 'M j')) ?><?= $r['date_to'] !== $r['date_from'] ? ' – ' . e(fmt_date($r['date_to'], 'M j')) : '' ?>, <?= e(substr($r['date_from'], 0, 4)) ?></td>
      <td><?= e(fmt_days((float) $r['days_requested'])) ?></td>
      <td><?= ui_chip($r['status']) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
</section>
<?php layout_end(['assets/employees.js']);
