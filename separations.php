<?php
/**
 * separations.php — Separation / Offboarding and the clearance interface.
 *   (no params)        separations (HR) · clearance items waiting for my department (signatories)
 *   ?action=new        HR files a separation · ?action=resign  an employee files their own resignation
 *   ?id=ID             workflow (HR → Department head → Finance → IT/Admin → Management), exit checklist, clearance by department,
 *                      exit interview, links to final pay and the certificate of employment
 *   ?id=ID&coe=1       printable Certificate of Employment · ?file=ID  resignation letter
 * Types: resignation, retirement, end of contract, non-regularization, termination, death, other.
 * Status: Filed → Accepted → Clearance → Final pay → Completed (or Cancelled).
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/offboarding_lib.php';
require_once __DIR__ . '/includes/approvals.php';

$user = require_login();
ensure_permissions();
offboarding_schema();
$uid = (int) $user['id'];
$manage = user_can('separation.manage');
$me = my_employee_id();

/** Who may open a separation: HR, its approvers, clearance signatories of a department with items, and the employee (limited view). */
function sep_can_open(array $sep, array $user, bool $manage, int $me): bool
{
    if ($manage || (int) $sep['employee_id'] === $me) return true;
    foreach (array_keys(CLEAR_DEPTS) as $d) if (sep_can_clear($d, $sep, $user)) return true;
    $req = approval_for('separation', (int) $sep['id']);
    return $req && can_view_request('separation', $sep, $user, 'separation.manage');
}

// ------------------------------------------------------------------ files
if ($fid = get_id('file')) {
    $s = sep_find($fid);
    if (!$s || !sep_can_open($s, $user, $manage, $me) || !$s['resignation_letter_path']) { not_found('file'); }
    hrx_send_file($s['resignation_letter_path'], 'resignation-letter.' . pathinfo($s['resignation_letter_path'], PATHINFO_EXTENSION));
}

// ------------------------------------------------------------------ POST
$err = [];
$form = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect('separations.php'); }
    $op = (string) ($_POST['op'] ?? '');

    if ($op === 'file' || $op === 'resign') {
        $self = $op === 'resign';
        if (!$self && !$manage) require_permission('separation.manage');
        $form = ['employee_id' => $self ? $me : post_id('employee_id'), 'type' => $self ? 'resignation' : (string) ($_POST['separation_type'] ?? ''),
                 'notice_date' => (string) ($_POST['notice_date'] ?? date('Y-m-d')), 'lwd' => (string) ($_POST['last_working_day'] ?? ''), 'reason' => trim(limit_text((string) ($_POST['reason'] ?? ''), 4000))];
        $emp = $form['employee_id'] ? hrx_employee((int) $form['employee_id']) : null;
        if (!$emp || !in_array($emp['employment_status'], ['active', 'on_leave'], true)) $err['employee_id'] = 'Select an active employee.';
        elseif (db_value("SELECT 1 FROM separations WHERE employee_id = ? AND status NOT IN ('cancelled','completed')", [(int) $emp['id']])) $err['employee_id'] = 'A separation for this employee is already in progress.';
        if (!isset(SEP_TYPES[$form['type']])) $err['separation_type'] = 'Select the type.';
        $notice = valid_date($form['notice_date']); $lwd = valid_date($form['lwd']);
        if (!$notice) $err['notice_date'] = 'Enter the notice date.';
        if (!$lwd) $err['last_working_day'] = 'Enter the last working day.';
        elseif ($notice && $lwd < $notice && $form['type'] !== 'death') $err['last_working_day'] = 'The last working day is before the notice date.';
        elseif ($emp && $lwd < $emp['date_hired']) $err['last_working_day'] = 'The last working day is before the date hired.';
        if ($self && mb_strlen_safe($form['reason']) < 5) $err['reason'] = 'Give a short reason.';
        $moved = [];
        $files = [];
        if (!$err) { try { $files = hrx_save_files('letter', 'separations/' . (int) $emp['id'], $moved, 1); } catch (InvalidArgumentException $ex) { $err['letter'] = $ex->getMessage(); } }
        if (!$err) {
            db()->begin_transaction();
            try {
                db_exec("INSERT INTO separations (company_id, employee_id, separation_type, notice_date, last_working_day, reason, resignation_letter_path, status, filed_by) VALUES (?, ?, ?, ?, ?, ?, ?, 'filed', ?)",
                        [(int) $emp['company_id'], (int) $emp['id'], $form['type'], $notice, $lwd, $form['reason'] ?: null, $files[0][0] ?? null, $uid]);
                $sid = (int) db()->insert_id;
                sep_checklist($sid);
                if ($files) sep_check($sid, 'resignation_letter', $uid, 'Letter attached.');
                $start = approval_start((int) $emp['company_id'], 'separation', $sid, $uid);
                $reqId = (int) ($start['request_id'] ?? 0);
                $pa = $reqId ? approval_pending_action($reqId) : null;
                if ($pa && $pa['approver_type'] === 'role' && $pa['role_name'] === 'hr_head' && $manage) approval_act($reqId, $user, 'approved', 'Filed by HR.');
                db()->commit();
            } catch (Throwable $ex) {
                db()->rollback(); foreach ($moved as $m) @unlink($m);
                flash('bad', 'Not saved: ' . (DEBUG ? $ex->getMessage() : 'please try again.'));
                redirect('separations.php?action=' . ($self ? 'resign' : 'new'));
            }
            audit((int) $emp['company_id'], $uid, 'separations', $sid, 'filed', ['type' => $form['type'], 'last_working_day' => $lwd, 'self' => $self]);
            foreach (users_with_permission('separation.manage', (int) $emp['company_id']) as $u) if ($u !== $uid) {
                notify_user($u, (int) $emp['company_id'], 'separation', SEP_TYPES[$form['type']] . ': ' . $emp['first_name'] . ' ' . $emp['last_name'], 'Last working day ' . date('M j, Y', strtotime($lwd)) . '.', 'separations.php?id=' . $sid, 'sep_filed:' . $sid);
            }
            $req = approval_for('separation', $sid);
            if ($req && $req['status'] === 'approved') sep_on_accepted($sid, $uid);
            flash('ok', $self ? 'Your resignation was filed. HR will contact you about the clearance and your final pay.' : 'Separation filed and sent for approval.');
            redirect('separations.php?id=' . $sid);
        }
    }

    $sid = post_id('id') ?? 0;
    $s = $sid ? sep_find($sid) : null;
    if (!$s && !$form) { flash('bad', 'Separation not found.'); redirect('separations.php'); }

    if (in_array($op, ['approve', 'reject'], true)) {
        $req = approval_for('separation', $sid);
        if (!$req || !approval_can_act($req, $user)) { flash('bad', 'This step is not yours to decide.'); redirect('separations.php?id=' . $sid); }
        $remarks = trim(limit_text((string) ($_POST['remarks'] ?? ''), 1000)) ?: null;
        if ($op === 'reject' && !$remarks) { flash('bad', 'Give the reason.'); redirect('separations.php?id=' . $sid); }
        $st = approval_act((int) $req['id'], $user, $op === 'approve' ? 'approved' : 'rejected', $remarks);
        audit((int) $s['company_id'], $uid, 'separations', $sid, $op === 'approve' ? 'step_approved' : 'rejected', ['remarks' => $remarks]);
        if ($st === 'approved') { sep_on_accepted($sid, $uid); flash('ok', 'Approved by all. Clearance has started.'); }
        elseif ($st === 'rejected') { db_exec("UPDATE separations SET status = 'cancelled', remarks = ? WHERE id = ?", ['Not approved: ' . $remarks, $sid]); flash('ok', 'Returned / not approved.'); }
        else flash('ok', 'Approved. It goes to the next step.');
        redirect('separations.php?id=' . $sid);
    }
    if ($op === 'clear') {
        $item = db_row('SELECT * FROM clearance_items WHERE id = ? AND separation_id = ?', [post_id('item_id') ?? 0, $sid]);
        $to = (string) ($_POST['to'] ?? '');
        if (!$item || !isset(CLEAR_STATUS[$to]) || !sep_can_clear($item['department'], $s, $user)) { flash('bad', 'You cannot sign this clearance item.'); redirect('separations.php?id=' . $sid . '#clearance'); }
        [$amt, $e] = hrx_money($_POST['amount_due'] ?? '');
        $remarks = trim(limit_text((string) ($_POST['remarks'] ?? ''), 500)) ?: null;
        if ($to === 'with_accountability' && (!$amt || $amt <= 0) && !$remarks) { flash('bad', 'Give the amount or describe the accountability.'); redirect('separations.php?id=' . $sid . '#clearance'); }
        db_exec('UPDATE clearance_items SET status = ?, amount_due = COALESCE(?, amount_due), remarks = ?, cleared_by = ?, cleared_at = ' . ($to === 'pending' ? 'NULL' : 'NOW()') . ' WHERE id = ?',
                [$to, $amt, $remarks, $to === 'pending' ? null : $uid, (int) $item['id']]);
        audit((int) $s['company_id'], $uid, 'clearance_items', (int) $item['id'], 'signed', ['department' => $item['department'], 'status' => $to, 'amount' => $amt]);
        sep_advance(sep_find($sid), $uid);
        flash('ok', CLEAR_DEPTS[$item['department']] . ': ' . strtolower(CLEAR_STATUS[$to][0]) . '.');
        redirect('separations.php?id=' . $sid . '#clearance');
    }
    if (!$manage && !in_array($op, ['interview'], true)) require_permission('separation.manage');
    if ($op === 'add_item') {
        $dept = (string) ($_POST['department'] ?? ''); $item = post_str('item', 200);
        [$amt] = hrx_money($_POST['amount_due'] ?? '');
        if (isset(CLEAR_DEPTS[$dept]) && $item !== '') {
            db_exec('INSERT INTO clearance_items (separation_id, department, item, amount_due) VALUES (?, ?, ?, ?)', [$sid, $dept, $item, $amt ?? 0]);
            audit((int) $s['company_id'], $uid, 'clearance_items', (int) db()->insert_id, 'added', ['department' => $dept, 'item' => $item]);
        }
        redirect('separations.php?id=' . $sid . '#clearance');
    }
    if ($op === 'check') {
        $key = (string) ($_POST['key'] ?? '');
        if (isset(EXIT_CHECKLIST[$key]) && !in_array($key, ['clearance', 'property_return', 'account_deactivation'], true)) {
            sep_check($sid, $key, $uid, trim(limit_text((string) ($_POST['remarks'] ?? ''), 500)) ?: null, empty($_POST['undo']));
            audit((int) $s['company_id'], $uid, 'separations', $sid, empty($_POST['undo']) ? 'checklist_done' : 'checklist_undone', ['item' => $key]);
        }
        sep_try_complete($sid, $uid);
        redirect('separations.php?id=' . $sid . '#checklist');
    }
    if ($op === 'deactivate') {
        if (!$manage && !in_array('it_admin', $user['roles'], true)) require_permission('separation.manage');
        $n = db_exec('UPDATE users SET is_active = 0 WHERE employee_id = ?', [(int) $s['employee_id']]);
        sep_check($sid, 'account_deactivation', $uid, $n ? 'Login disabled.' : 'No login account.');
        audit((int) $s['company_id'], $uid, 'users', 0, 'deactivated_on_separation', ['employee_id' => (int) $s['employee_id'], 'separation_id' => $sid]);
        sep_try_complete($sid, $uid);
        flash('ok', $n ? 'The employee\'s login was disabled.' : 'The employee has no login account. Marked done.');
        redirect('separations.php?id=' . $sid . '#checklist');
    }
    if ($op === 'cancel') {
        db_exec("UPDATE separations SET status = 'cancelled', remarks = ? WHERE id = ? AND status NOT IN ('completed')", [post_str('remarks', 500) ?: 'Cancelled by HR.', $sid]);
        if ($req = approval_for('separation', $sid)) if ($req['status'] === 'pending') approval_cancel((int) $req['id'], 'Separation cancelled.');
        audit((int) $s['company_id'], $uid, 'separations', $sid, 'cancelled', []);
        flash('ok', 'Separation cancelled.');
        redirect('separations.php?id=' . $sid);
    }
    if ($op === 'interview') {
        if (!$manage && (int) $s['employee_id'] !== $me) require_permission('separation.manage');
        $ans = [];
        foreach (EXIT_QUESTIONS as $k => $q) $ans[$k] = trim(limit_text((string) ($_POST['q_' . $k] ?? ''), 2000));
        $ans['done_at'] = date('Y-m-d H:i:s');
        $ans['by'] = (int) $s['employee_id'] === $me ? 'employee' : 'hr';
        db_exec('UPDATE separations SET exit_interview = ? WHERE id = ?', [json_encode($ans), $sid]);
        sep_check($sid, 'exit_interview', $uid);
        audit((int) $s['company_id'], $uid, 'separations', $sid, 'exit_interview', []);
        sep_try_complete($sid, $uid);
        flash('ok', 'Exit interview saved. Thank you.');
        redirect('separations.php?id=' . $sid);
    }
    if (!$err) redirect('separations.php');
}

/** After the last approval: accepted → clearance items + checklist → status clearance. */
function sep_on_accepted(int $sid, int $uid): void
{
    $s = sep_find($sid);
    if (!$s || $s['status'] !== 'filed') return;
    db_exec("UPDATE separations SET status = 'clearance', accepted_at = NOW() WHERE id = ?", [$sid]);
    sep_checklist($sid);
    $n = sep_generate_clearance($s);
    audit((int) $s['company_id'], $uid, 'separations', $sid, 'accepted', ['clearance_items' => $n]);
    if ($u = user_of_employee((int) $s['employee_id'])) notify_user($u, (int) $s['company_id'], 'separation', 'Your separation was accepted', 'Please complete your clearance and exit interview.', 'separations.php?id=' . $sid, 'sep_ok:' . $sid);
    foreach (users_with_permission('clearance.sign', (int) $s['company_id']) as $u2) notify_user($u2, (int) $s['company_id'], 'clearance', 'Clearance: ' . $s['first_name'] . ' ' . $s['last_name'], 'Sign the items of your department.', 'separations.php?id=' . $sid . '#clearance', 'sep_clr:' . $sid);
}

/** Completed when final pay is released and every checklist item is done: the employee becomes separated. */
function sep_try_complete(int $sid, int $uid): void
{
    $s = sep_find($sid);
    if (!$s || !in_array($s['status'], ['final_pay', 'clearance'], true)) return;
    $chk = sep_checklist($sid);
    $open = array_filter($chk, fn ($c) => !$c['done_at']);
    $released = db_value("SELECT 1 FROM final_pay WHERE separation_id = ? AND status = 'released'", [$sid]);
    if ($open || !$released) return;
    db_exec("UPDATE separations SET status = 'completed', completed_at = NOW() WHERE id = ?", [$sid]);
    db_exec("UPDATE employees SET employment_status = 'separated', separation_date = ? WHERE id = ?", [$s['last_working_day'], (int) $s['employee_id']]);
    require_once __DIR__ . '/includes/history_lib.php';
    if (!db_value("SELECT 1 FROM employee_movements WHERE employee_id = ? AND movement_type = 'separated'", [(int) $s['employee_id']])) {
        job_history_record((int) $s['company_id'], (int) $s['employee_id'], 'separated', $s['last_working_day'], [], ['separation_type' => $s['separation_type']], (string) ($s['reason'] ?? 'Separation completed'), (int) current_user()['id']);
    }
    db_exec('UPDATE users SET is_active = 0 WHERE employee_id = ?', [(int) $s['employee_id']]);
    audit((int) $s['company_id'], $uid, 'separations', $sid, 'completed', ['employee_id' => (int) $s['employee_id']]);
}


// ------------------------------------------------------------------ certificate of employment
if (($id = get_id('id')) && !empty($_GET['coe'])) {
    $s = sep_find($id);
    if (!$s || !($manage || (int) $s['employee_id'] === $me) || !in_array($s['status'], ['clearance', 'final_pay', 'completed'], true)) { flash('bad', 'The certificate is available once the separation is accepted.'); redirect('separations.php' . ($s ? '?id=' . $id : '')); }
    if ($manage) sep_check($id, 'coe', $uid, 'Printed ' . date('M j, Y'));
    $logo = db_value('SELECT logo_path FROM companies WHERE id = ?', [(int) $s['company_id']]);
    $sex = db_value('SELECT sex FROM employees WHERE id = ?', [(int) $s['employee_id']]);
    $title = $sex === 'female' ? 'Ms.' : ($sex === 'male' ? 'Mr.' : '');
    layout_start('Certificate of Employment', 'separations', [], 'is-print');
    ?>
    <article class="memo panel coe">
      <header class="memo__head"><img class="memo__logo" src="<?= e(brand_logo_url((int) $s['company_id'])) ?>" alt=""><div><strong class="memo__company"><?= e($s['company_name']) ?></strong><span>Human Resources Department</span></div></header>
      <h2 class="memo__title">Certificate of Employment</h2>
      <div class="memo__body">
        <p>This is to certify that <strong><?= e(trim($title . ' ' . $s['first_name'] . ' ' . ($s['middle_name'] ? $s['middle_name'][0] . '. ' : '') . $s['last_name'])) ?></strong>
          was employed by <strong><?= e($s['company_name']) ?></strong> as <strong><?= e($s['position'] ?? 'employee') ?></strong><?= $s['dept'] ? ' in the ' . e($s['dept']) . ' department' : '' ?>
          from <strong><?= e(fmt_date($s['date_hired'], 'F j, Y')) ?></strong> to <strong><?= e(fmt_date($s['last_working_day'], 'F j, Y')) ?></strong>.</p>
        <p>This certification is issued upon the request of the above-named for whatever legal purpose it may serve.</p>
        <p>Issued this <?= e(date('jS \d\a\y \o\f F Y')) ?>.</p>
      </div>
      <footer class="memo__sign"><div></div><div><span class="memo__line"></span><span>HR Department · Authorized signatory</span></div></footer>
    </article>
    <script>window.addEventListener("load", () => setTimeout(() => window.print(), 300));</script>
    <?php
    layout_end();
    exit;
}

// ------------------------------------------------------------------ one separation
if ($id = get_id('id')) {
    $s = sep_find($id);
    if (!$s || !sep_can_open($s, $user, $manage, $me)) { flash('bad', 'Separation not found.'); redirect($manage ? 'separations.php' : home_page()); }
    $own = (int) $s['employee_id'] === $me && !$manage;
    if (in_array($s['status'], ['clearance', 'final_pay'], true)) { sep_advance($s, $uid); $s = sep_find($id); }
    $req = approval_for('separation', $id);
    $trail = $req ? approval_trail((int) $req['id']) : [];
    $canAct = $req && approval_can_act($req, $user);
    $pa = $req ? approval_pending_action((int) $req['id']) : null;
    $chk = sep_checklist($id);
    $items = db_rows('SELECT c.*, u.name AS by_name FROM clearance_items c LEFT JOIN users u ON u.id = c.cleared_by WHERE c.separation_id = ? ORDER BY FIELD(c.department, \'hr\',\'finance\',\'accounting\',\'it\',\'operations\',\'property_custodian\',\'department_head\'), c.id', [$id]);
    $fp = db_row('SELECT * FROM final_pay WHERE separation_id = ?', [$id]);
    $iv = json_decode((string) $s['exit_interview'], true) ?: [];
    $doneCount = count(array_filter($chk, fn ($c) => $c['done_at']));
    layout_start('Separation · ' . $s['first_name'] . ' ' . $s['last_name'], $own ? 'my_separation' : 'separations');
    ?>
    <section class="page-head"><div>
      <?php if ($manage): ?><p class="crumbs"><a href="separations.php">Separations</a> / <?= e($s['employee_no']) ?></p><?php endif; ?>
      <h1><?= e($s['first_name'] . ' ' . $s['last_name']) ?> <?= hrx_chip(SEP_STATUS, $s['status']) ?></h1>
      <p class="muted"><?= e(SEP_TYPES[$s['separation_type']] ?? $s['separation_type']) ?> · <?= e($s['position'] ?? '') ?><?= $s['dept'] ? ' · ' . e($s['dept']) : '' ?> · last working day <strong><?= e(fmt_date($s['last_working_day'], 'F j, Y')) ?></strong></p></div>
      <div class="page-actions">
        <?php if (in_array($s['status'], ['clearance', 'final_pay', 'completed'], true) && ($manage || $own)): ?><a class="btn btn--ghost" href="separations.php?id=<?= $id ?>&amp;coe=1" target="_blank" rel="noopener" data-no-icon><?= icon('printer') ?>Certificate of Employment</a><?php endif; ?>
        <?php if (user_can('finalpay.manage') || user_can('finalpay.approve')): ?><a class="btn btn--primary" href="final_pay.php?separation=<?= $id ?>" data-no-icon><?= icon('calculator') ?>Final pay<?= $fp ? ' · ' . e(FP_STATUS[$fp['status']][0]) : '' ?></a><?php endif; ?></div>
    </section>
    <ol class="er-steps" aria-label="Status"><?php $order = ['filed', 'accepted', 'clearance', 'final_pay', 'completed']; $at = array_search($s['status'], $order, true);
      foreach ($order as $i => $k): ?><li class="<?= $at !== false && $i < $at ? 'is-done' : ($i === $at ? 'is-current' : '') ?>"><?= e(SEP_STATUS[$k][0]) ?></li><?php endforeach; ?></ol>
    <div class="grid gap-5 xl:grid-cols-3">
      <div class="grid gap-5 content-start xl:col-span-2">
        <section class="panel" id="checklist"><div class="panel__head"><h2>Exit checklist</h2><span class="muted small"><?= $doneCount ?> of <?= count(EXIT_CHECKLIST) ?></span></div>
          <ul class="sep-check">
            <?php foreach (EXIT_CHECKLIST as $k => $label): $c = $chk[$k] ?? null; $auto = in_array($k, ['clearance', 'property_return'], true); ?>
              <li class="<?= $c && $c['done_at'] ? 'is-done' : '' ?>"><span class="sep-check__mark" aria-hidden="true"><?= $c && $c['done_at'] ? icon('check') : '' ?></span>
                <div><strong><?= e($label) ?></strong><span class="muted small"><?= $c && $c['done_at'] ? e(fmt_date($c['done_at'], 'M j, Y')) . ($c['done_by_name'] ? ' · ' . e($c['done_by_name']) : '') . ($c['remarks'] ? ' · ' . e($c['remarks']) : '') : ($auto ? 'Updates itself' : 'Pending') ?></span></div>
                <?php if ($manage && !$auto && $s['status'] !== 'cancelled'): ?>
                  <?php if ($k === 'account_deactivation'): ?><?= !$c || !$c['done_at'] ? ui_post_button('separations.php', ['op' => 'deactivate', 'id' => $id], 'Disable login now', 'btn btn--ghost btn--sm', 'Disable this employee\'s login now?') : '' ?>
                  <?php elseif ($k === 'final_payroll' || $k === 'final_pay_documents'): ?><?= !$c || !$c['done_at'] ? ui_post_button('separations.php', ['op' => 'check', 'id' => $id, 'key' => $k], 'Mark done', 'btn btn--ghost btn--sm') : '' ?>
                  <?php else: ?><?= ui_post_button('separations.php', ['op' => 'check', 'id' => $id, 'key' => $k] + ($c && $c['done_at'] ? ['undo' => 1] : []), $c && $c['done_at'] ? 'Undo' : 'Mark done', 'btn btn--ghost btn--sm') ?><?php endif; ?>
                <?php elseif ($k === 'account_deactivation' && in_array('it_admin', $user['roles'], true) && (!$c || !$c['done_at'])): ?><?= ui_post_button('separations.php', ['op' => 'deactivate', 'id' => $id], 'Disable login now', 'btn btn--ghost btn--sm', 'Disable this employee\'s login now?') ?><?php endif; ?>
              </li>
            <?php endforeach; ?>
          </ul>
        </section>

        <?php if ($items): ?>
        <section class="panel" id="clearance"><h2>Clearance</h2>
          <?php foreach (CLEAR_DEPTS as $d => $dl): $list = array_values(array_filter($items, fn ($x) => $x['department'] === $d)); if (!$list) continue; $can = sep_can_clear($d, $s, $user); ?>
            <div class="clr-dept"><h3><?= e($dl) ?> <?= count(array_filter($list, fn ($x) => $x['status'] === 'pending')) ? '<span class="chip chip--processing chip--xs">Pending</span>' : '<span class="chip chip--enrolled chip--xs">Done</span>' ?></h3>
              <ul class="clr-items"><?php foreach ($list as $x): ?>
                <li><div><strong><?= e($x['item']) ?></strong><span class="muted small"><?= (float) $x['amount_due'] > 0 ? 'Amount ' . e(hrx_peso($x['amount_due'])) . ' · ' : '' ?><?= $x['cleared_at'] ? e(fmt_date($x['cleared_at'], 'M j')) . ' · ' . e((string) $x['by_name']) : '' ?><?= $x['remarks'] ? ' · ' . e($x['remarks']) : '' ?></span></div>
                  <?= hrx_chip(CLEAR_STATUS, $x['status']) ?>
                  <?php if ($can && !$own && in_array($s['status'], ['clearance', 'final_pay'], true)): ?>
                    <details class="clr-sign"><summary>Sign</summary>
                      <form method="post" action="separations.php" class="emp-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="clear"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="item_id" value="<?= (int) $x['id'] ?>">
                        <select class="input" name="to" aria-label="Result"><?= ui_options(array_map(fn ($v) => $v[0], CLEAR_STATUS), $x['status'] === 'pending' ? 'cleared' : $x['status']) ?></select>
                        <input class="input" name="amount_due" inputmode="decimal" placeholder="Amount due (₱)" aria-label="Amount due" value="<?= (float) $x['amount_due'] > 0 ? e((string) $x['amount_due']) : '' ?>">
                        <input class="input" name="remarks" maxlength="500" placeholder="Remarks" aria-label="Remarks">
                        <button class="btn btn--primary btn--sm" type="submit">Save</button></form></details>
                  <?php endif; ?></li>
              <?php endforeach; ?></ul></div>
          <?php endforeach; ?>
          <?php if ($manage && in_array($s['status'], ['clearance', 'final_pay'], true)): ?>
            <form method="post" action="separations.php" class="filters filters--wrap mt-3"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="add_item"><input type="hidden" name="id" value="<?= $id ?>">
              <select class="input" name="department" aria-label="Department"><?= ui_options(CLEAR_DEPTS, 'hr') ?></select><input class="input" name="item" maxlength="200" placeholder="Other accountability" aria-label="Item" required>
              <input class="input" name="amount_due" inputmode="decimal" placeholder="Amount (₱)" aria-label="Amount"><button class="btn btn--ghost btn--sm" type="submit">Add item</button></form>
          <?php endif; ?>
        </section>
        <?php endif; ?>

        <section class="panel"><h2>Exit interview</h2>
          <?php if ($iv && empty($_GET['interview'])): ?><dl class="facts"><?php foreach (EXIT_QUESTIONS as $k => $q): ?><div><dt><?= e($q) ?></dt><dd class="wrap"><?= e($iv[$k] ?? '—') ?></dd></div><?php endforeach; ?></dl>
            <p class="muted small">Done <?= e(fmt_date($iv['done_at'] ?? '', 'M j, Y')) ?> by <?= ($iv['by'] ?? '') === 'employee' ? 'the employee' : 'HR' ?>.</p>
          <?php elseif (($manage || $own) && $s['status'] !== 'cancelled'): ?>
            <form method="post" action="separations.php" class="emp-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="interview"><input type="hidden" name="id" value="<?= $id ?>">
              <?php foreach (EXIT_QUESTIONS as $k => $q): ?><label class="field"><span class="field__label"><?= e($q) ?></span><textarea class="input" name="q_<?= $k ?>" rows="2" maxlength="2000"><?= e($iv[$k] ?? '') ?></textarea></label><?php endforeach; ?>
              <button class="btn btn--primary btn--sm" type="submit">Save exit interview</button></form>
          <?php else: ?><p class="muted">Not done yet.</p><?php endif; ?>
        </section>
      </div>
      <div class="grid gap-5 content-start">
        <section class="panel"><h2>Details</h2><dl class="facts">
          <div><dt>Type</dt><dd><?= e(SEP_TYPES[$s['separation_type']] ?? '') ?></dd></div>
          <div><dt>Notice date</dt><dd><?= $s['notice_date'] ? e(fmt_date($s['notice_date'])) : '—' ?></dd></div>
          <div><dt>Last working day</dt><dd><?= e(fmt_date($s['last_working_day'])) ?></dd></div>
          <div><dt>Date hired</dt><dd><?= e(fmt_date($s['date_hired'])) ?></dd></div>
          <div><dt>Reason</dt><dd class="wrap"><?= $s['reason'] ? nl2br(e($s['reason'])) : '—' ?></dd></div>
          <div><dt>Letter</dt><dd><?= $s['resignation_letter_path'] ? '<a href="separations.php?file=' . $id . '" target="_blank" rel="noopener">View</a>' : '—' ?></dd></div>
          <div><dt>Filed by</dt><dd><?= e((string) $s['filed_by_name']) ?> · <?= e(fmt_date($s['created_at'])) ?></dd></div>
          <?php if ($s['remarks']): ?><div><dt>Remarks</dt><dd><?= e($s['remarks']) ?></dd></div><?php endif; ?>
        </dl></section>
        <?php if (!$own): ?>
        <section class="panel"><h2>Approval</h2><p class="muted small">HR → Department head → Finance → IT / Admin → Management</p>
          <?php render_trail($trail); ?>
          <?php if ($canAct): ?>
            <form method="post" action="separations.php" class="mt-3"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="id" value="<?= $id ?>">
              <label class="field"><span class="field__label">Remarks</span><textarea class="input" name="remarks" rows="2" maxlength="1000"></textarea></label>
              <div class="sa-decide__btns"><button class="btn btn--primary" type="submit" name="op" value="approve">Approve as <?= e(step_label($pa)) ?></button><button class="btn btn--danger" type="submit" name="op" value="reject">Not approve</button></div></form>
          <?php endif; ?>
          <?php if ($manage && !in_array($s['status'], ['completed', 'cancelled'], true)): ?><details class="jd-archive mt-3"><summary>Cancel this separation</summary>
            <form method="post" action="separations.php"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="cancel"><input type="hidden" name="id" value="<?= $id ?>">
              <input class="input" name="remarks" maxlength="500" placeholder="Reason (e.g. resignation withdrawn)"><button class="btn btn--danger btn--sm mt-3" type="submit">Cancel separation</button></form></details><?php endif; ?>
        </section>
        <?php endif; ?>
      </div>
    </div>
    <?php
    layout_end();
    exit;
}

// ------------------------------------------------------------------ forms
if (in_array($_GET['action'] ?? '', ['new', 'resign'], true) || $form) {
    $self = ($_GET['action'] ?? '') === 'resign' || ($form && ($_POST['op'] ?? '') === 'resign');
    if (!$self && !$manage) require_permission('separation.manage');
    if ($self && !$me) { flash('bad', 'Your account is not linked to an employee record.'); redirect(home_page()); }
    $v = $form ?? ['employee_id' => get_id('employee'), 'type' => 'resignation', 'notice_date' => date('Y-m-d'), 'lwd' => date('Y-m-d', strtotime('+30 day')), 'reason' => ''];
    layout_start($self ? 'File my resignation' : 'New separation', $self ? 'my_separation' : 'separations_new');
    ?>
    <section class="page-head"><div><?php if (!$self): ?><p class="crumbs"><a href="separations.php">Separations</a> / New</p><?php endif; ?>
      <h1><?= $self ? 'File my resignation' : 'New separation' ?></h1><p class="muted"><?= $self ? 'Under the Labor Code, a resignation needs a written notice at least 30 days before your last working day, unless the company agrees otherwise.' : 'After filing it goes HR → Department head → Finance → IT/Admin → Management; then the clearance starts.' ?></p></div></section>
    <form method="post" action="separations.php" enctype="multipart/form-data" class="emp-form" novalidate>
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="<?= $self ? 'resign' : 'file' ?>">
      <fieldset class="panel form-section"><legend>Separation</legend>
        <div class="form-grid">
          <?php if (!$self): ?><label class="field"><span class="field__label">Employee</span><select class="input" name="employee_id"<?= ui_aria($err, 'employee_id') ?>><?= ui_options(hrx_emp_options(hrx_employees()), $v['employee_id'] ?? '', 'Select the employee') ?></select><?= ui_err($err, 'employee_id') ?></label>
            <label class="field"><span class="field__label">Separation type</span><select class="input" name="separation_type"<?= ui_aria($err, 'separation_type') ?>><?= ui_options(SEP_TYPES, $v['type']) ?></select><?= ui_err($err, 'separation_type') ?></label>
          <?php else: ?><?= ui_err($err, 'employee_id') ?><?php endif; ?>
          <label class="field"><span class="field__label">Notice date</span><input class="input" type="date" name="notice_date" value="<?= e($v['notice_date']) ?>"<?= ui_aria($err, 'notice_date') ?>><?= ui_err($err, 'notice_date') ?></label>
          <label class="field"><span class="field__label">Last working day</span><input class="input" type="date" name="last_working_day" value="<?= e($v['lwd']) ?>"<?= ui_aria($err, 'last_working_day') ?>><?= ui_err($err, 'last_working_day') ?></label>
        </div>
        <label class="field"><span class="field__label">Reason</span><textarea class="input" name="reason" rows="4" maxlength="4000"<?= ui_aria($err, 'reason') ?>><?= e($v['reason']) ?></textarea><?= ui_err($err, 'reason') ?></label>
        <label class="field"><span class="field__label"><?= $self ? 'Resignation letter (signed, PDF / JPG / PNG)' : 'Resignation letter / notice (optional)' ?></span><input class="input" type="file" name="letter[]" accept="application/pdf,image/jpeg,image/png"<?= ui_aria($err, 'letter') ?>><?= ui_err($err, 'letter') ?></label>
      </fieldset>
      <div class="form-actions"><a class="btn btn--ghost" href="<?= $self ? 'ess.php' : 'separations.php' ?>">Cancel</a><button class="btn btn--primary" type="submit" data-no-icon><?= icon('send') ?><?= $self ? 'File my resignation' : 'File separation' ?></button></div>
    </form>
    <?php
    layout_end();
    exit;
}

// ------------------------------------------------------------------ lists
$myDepts = sep_my_depts($user);
$mySep = $me ? db_row("SELECT id FROM separations WHERE employee_id = ? AND status <> 'cancelled' ORDER BY id DESC LIMIT 1", [$me]) : null;
if (!$manage && !$myDepts && !user_can('clearance.sign')) {
    if ($mySep) redirect('separations.php?id=' . (int) $mySep['id']);
    redirect('separations.php?action=resign');
}
$status = isset(SEP_STATUS[$_GET['status'] ?? '']) ? $_GET['status'] : '';
$rows = $manage ? db_rows('SELECT s.*, e.first_name, e.last_name, e.employee_no, ou.name AS dept,
                                  (SELECT COUNT(*) FROM clearance_items c WHERE c.separation_id = s.id AND c.status = \'pending\') AS pending_items,
                                  (SELECT COUNT(*) FROM clearance_items c WHERE c.separation_id = s.id) AS items,
                                  (SELECT f.status FROM final_pay f WHERE f.separation_id = s.id) AS fp_status
                           FROM separations s JOIN employees e ON e.id = s.employee_id LEFT JOIN org_units ou ON ou.id = e.org_unit_id
                           WHERE ' . company_filter('s.company_id') . ($status ? ' AND s.status = ?' : " AND s.status <> 'cancelled'") . ' ORDER BY FIELD(s.status, \'filed\',\'clearance\',\'final_pay\',\'accepted\',\'completed\',\'cancelled\'), s.last_working_day', $status ? [$status] : []) : [];
// Clearance items waiting for me (signatories), including department heads
$mine = db_rows("SELECT c.*, s.id AS sid, s.status AS sep_status, e.first_name, e.last_name, e.employee_no, ou.head_employee_id
                 FROM clearance_items c JOIN separations s ON s.id = c.separation_id JOIN employees e ON e.id = s.employee_id LEFT JOIN org_units ou ON ou.id = e.org_unit_id
                 WHERE c.status = 'pending' AND s.status IN ('clearance','final_pay') AND " . company_filter('s.company_id') . ' ORDER BY s.last_working_day');
$mine = array_values(array_filter($mine, fn ($x) => sep_can_clear($x['department'], $x + ['head_employee_id' => $x['head_employee_id']], $user)));
layout_start('Separations', 'separations');
?>
<section class="page-head"><div><h1>Separation &amp; offboarding</h1><p class="muted">Resignation, retirement, end of contract, non-regularization, termination, death — with clearance, exit checklist and final pay.</p></div>
  <?php if ($manage): ?><div class="page-actions"><a class="btn btn--primary" href="separations.php?action=new" data-no-icon><?= icon('plus') ?>New separation</a></div><?php endif; ?></section>
<?php if ($mine): ?>
<section class="panel"><h2>Clearance items waiting for my signature <span class="count"><?= count($mine) ?></span></h2>
  <ul class="line-list"><?php foreach ($mine as $x): ?><li><a href="separations.php?id=<?= (int) $x['sid'] ?>#clearance"><strong><?= e($x['last_name'] . ', ' . $x['first_name']) ?></strong></a> · <?= e(CLEAR_DEPTS[$x['department']] ?? '') ?> <span class="muted small"><?= e($x['item']) ?></span></li><?php endforeach; ?></ul></section>
<?php elseif (!$manage): ?><section class="panel"><p class="empty">No clearance items are waiting for you.</p></section><?php endif; ?>
<?php if ($manage): ?>
<section class="panel"><div class="panel__head"><h2><?= $status ? e(SEP_STATUS[$status][0]) : 'Open and recent' ?></h2>
  <form method="get" action="separations.php" class="filters"><select class="input" name="status" aria-label="Status" onchange="this.form.submit()"><?= ui_options(array_map(fn ($v) => $v[0], SEP_STATUS), $status, 'All except cancelled') ?></select></form></div>
  <?php if (!$rows): ?><p class="empty">No separations.</p><?php else: ?>
  <div class="table-wrap"><table class="data" data-datatable data-order='[]'>
    <thead><tr><th scope="col">Employee</th><th scope="col">Type</th><th scope="col">Last working day</th><th scope="col">Clearance</th><th scope="col">Final pay</th><th scope="col">Status</th></tr></thead>
    <tbody><?php foreach ($rows as $r): ?>
      <tr><td><a class="emp-name" href="separations.php?id=<?= (int) $r['id'] ?>"><?= e($r['last_name'] . ', ' . $r['first_name']) ?></a><span class="emp-no"><?= e($r['employee_no'] . ($r['dept'] ? ' · ' . $r['dept'] : '')) ?></span></td>
        <td><?= e(SEP_TYPES[$r['separation_type']] ?? $r['separation_type']) ?></td><td data-order="<?= e($r['last_working_day']) ?>"><?= e(fmt_date($r['last_working_day'])) ?></td>
        <td><?= (int) $r['items'] ? ((int) $r['pending_items'] ? (int) $r['pending_items'] . ' of ' . (int) $r['items'] . ' pending' : '<span class="chip chip--enrolled chip--xs">Cleared</span>') : '—' ?></td>
        <td><?= $r['fp_status'] ? hrx_chip(FP_STATUS, $r['fp_status']) : '—' ?></td><td><?= hrx_chip(SEP_STATUS, $r['status']) ?></td></tr>
    <?php endforeach; ?></tbody></table></div><?php endif; ?>
</section>
<?php endif;
layout_end();
