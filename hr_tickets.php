<?php
/**
 * hr_tickets.php — HR request ticketing.
 *   Employees: ?action=new (submit) · (no params) my tickets · ?id=ID view, add a comment, download the result
 *   HR (tickets.manage): queue (?status=, ?type=) · ?id=ID assign, change status, notes (public or internal), upload the result
 *   ?id=ID&cert=1   printable certificate (COE, Certificate of Compensation, employment verification) filled from the records
 *   ?file=ID&kind=attachment|output   files (employee's own ticket, or HR)
 * Types: Certificate of Employment, Certificate of Compensation, Employment verification, Timekeeping correction, Salary advance,
 *        Loan request, Personal data update, Document submission, Other HR concern. Leave and overtime use their own forms.
 * Status: Submitted → Received → Under review → For approval → Approved / Rejected → Completed (see TICKET_FLOW).
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/ess_lib.php';

$user = require_login();
ensure_permissions();
ess_schema();
$uid = (int) $user['id'];
$hr = user_can('tickets.manage');
$me = my_employee_id();

function tk_find(int $id): ?array
{
    return db_row('SELECT t.*, e.first_name, e.last_name, e.middle_name, e.employee_no, e.date_hired, e.employment_type, e.employment_status, e.company_id AS emp_company,
                          p.title AS position, ou.name AS dept, ua.name AS assigned_name, c.name AS company_name, c.address AS company_address
                   FROM hr_tickets t JOIN employees e ON e.id = t.employee_id LEFT JOIN positions p ON p.id = e.position_id LEFT JOIN org_units ou ON ou.id = e.org_unit_id
                   LEFT JOIN users ua ON ua.id = t.assigned_to JOIN companies c ON c.id = t.company_id WHERE t.id = ?', [$id]);
}

/** HR of the ticket's company, or the employee who filed it. */
function tk_can_open(?array $t, bool $hr, int $me): bool
{
    if (!$t) return false;
    if ($hr && in_array((int) $t['company_id'], allowed_company_ids(), true)) return true;
    return $me && (int) $t['employee_id'] === $me;
}

function tk_event(int $ticketId, ?string $from, ?string $to, ?string $note, bool $internal, int $uid): void
{
    db_exec('INSERT INTO hr_ticket_events (ticket_id, status_from, status_to, note, internal, created_by) VALUES (?, ?, ?, ?, ?, ?)', [$ticketId, $from, $to, $note, $internal ? 1 : 0, $uid]);
}

// ------------------------------------------------------------------ files
if ($fid = get_id('file')) {
    $t = tk_find($fid);
    if (!tk_can_open($t, $hr, $me)) { not_found('file'); }
    $kind = ($_GET['kind'] ?? '') === 'output' ? 'output' : 'attachment';
    $path = $kind === 'output' ? $t['output_file_path'] : $t['attachment_path'];
    if (!$path || ($kind === 'output' && !$hr && $t['status'] !== 'completed')) { not_found('file'); }
    hrx_send_file($path, ($kind === 'output' ? ($t['output_name'] ?: $t['ticket_no'] . '-result') : ($t['attachment_name'] ?: $t['ticket_no'] . '-attachment')) . '.' . pathinfo($path, PATHINFO_EXTENSION));
}

// ------------------------------------------------------------------ POST
$err = [];
$form = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect('hr_tickets.php'); }
    $op = (string) ($_POST['op'] ?? '');

    if ($op === 'create') {
        $emp = $me ? db_row('SELECT * FROM employees WHERE id = ? AND deleted_at IS NULL', [$me]) : null;
        if (!$emp) { flash('bad', 'Your account is not linked to an employee record.'); redirect(home_page()); }
        if (!rate_limit('ticket:' . $uid, 10, 3600)) { flash('bad', 'You filed many tickets in the last hour. Please wait before filing another.'); redirect('hr_tickets.php'); }
        $form = ['type' => (string) ($_POST['ticket_type'] ?? ''), 'subject' => post_str('subject', 200), 'purpose' => post_str('purpose', 300), 'details' => trim(limit_text((string) ($_POST['details'] ?? ''), 5000))];
        if (!isset(TICKET_TYPES[$form['type']])) $err['ticket_type'] = 'Choose what you need.';
        if ($form['subject'] === '' && isset(TICKET_TYPES[$form['type']])) $form['subject'] = TICKET_TYPES[$form['type']];
        if (in_array($form['type'], ['coe', 'certificate_of_compensation', 'employment_verification'], true) && $form['purpose'] === '') $err['purpose'] = 'State the purpose (e.g. bank loan, visa application).';
        if (in_array($form['type'], ['personal_data_update', 'other', 'document_submission'], true) && $form['details'] === '') $err['details'] = 'Describe your request.';
        $moved = [];
        $file = null;
        if (!$err) { try { $file = hrx_save_files('attachment', 'tickets/' . $me, $moved, 1)[0] ?? null; } catch (InvalidArgumentException $ex) { $err['attachment'] = $ex->getMessage(); } }
        if ($form['type'] === 'document_submission' && !$file && !$err) $err['attachment'] = 'Attach the document you are submitting.';
        if (!$err) {
            $no = ticket_next_no();
            db_exec('INSERT INTO hr_tickets (company_id, ticket_no, employee_id, ticket_type, subject, details, purpose, attachment_path, attachment_name, status, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, \'submitted\', ?)',
                    [(int) $emp['company_id'], $no, $me, $form['type'], $form['subject'], $form['details'] ?: null, $form['purpose'] ?: null, $file[0] ?? null, $file[1] ?? null, $uid]);
            $id = (int) db()->insert_id;
            tk_event($id, null, 'submitted', null, false, $uid);
            audit((int) $emp['company_id'], $uid, 'hr_tickets', $id, 'submitted', ['ticket_no' => $no, 'type' => $form['type']]);
            foreach (ticket_handlers((int) $emp['company_id']) as $h) {
                if ($h !== $uid) notify_user($h, (int) $emp['company_id'], 'ticket', "New HR ticket $no: " . TICKET_TYPES[$form['type']], $emp['first_name'] . ' ' . $emp['last_name'] . ' — ' . $form['subject'], 'hr_tickets.php?id=' . $id, 'tk_new:' . $id);
            }
            flash('ok', "Ticket $no submitted. You will be notified when HR updates it.");
            redirect('hr_tickets.php?id=' . $id);
        }
        foreach ($moved as $m) @unlink($m);
    }

    if (in_array($op, ['comment', 'status', 'assign', 'output'], true)) {
        $t = tk_find(post_id('id') ?? 0);
        if (!tk_can_open($t, $hr, $me)) { flash('bad', 'Ticket not found.'); redirect('hr_tickets.php'); }
        $id = (int) $t['id'];
        $isHr = $hr && in_array((int) $t['company_id'], allowed_company_ids(), true);
        $note = trim(limit_text((string) ($_POST['note'] ?? ''), 3000)) ?: null;
        $notifyEmp = function (string $title, string $body) use ($t, $id) {
            if ($u = user_of_employee((int) $t['employee_id'])) notify_user($u, (int) $t['company_id'], 'ticket', $t['ticket_no'] . ': ' . $title, $body, 'hr_tickets.php?id=' . $id, 'tk:' . $id . ':' . microtime(true));
        };
        if ($op === 'comment') {
            if (!$note) { flash('bad', 'Write your message.'); redirect('hr_tickets.php?id=' . $id); }
            $internal = $isHr && !empty($_POST['internal']);
            tk_event($id, null, null, $note, $internal, $uid);
            if (!$isHr) foreach (ticket_handlers((int) $t['company_id']) as $h) notify_user($h, (int) $t['company_id'], 'ticket', $t['ticket_no'] . ': new message from the employee', limit_text($note, 160), 'hr_tickets.php?id=' . $id, 'tk_msg:' . $id . ':' . microtime(true));
            elseif (!$internal) $notifyEmp('message from HR', limit_text($note, 160));
            flash('ok', $internal ? 'Internal note added (not visible to the employee).' : 'Message added.');
            redirect('hr_tickets.php?id=' . $id);
        }
        if (!$isHr) require_permission('tickets.manage');
        if ($op === 'assign') {
            $to = post_id('assigned_to');
            if ($to && !in_array($to, ticket_handlers((int) $t['company_id']), true)) $to = null;
            db_exec('UPDATE hr_tickets SET assigned_to = ? WHERE id = ?', [$to, $id]);
            tk_event($id, null, null, 'Assigned to ' . ($to ? (string) db_value('SELECT name FROM users WHERE id = ?', [$to]) : 'nobody'), true, $uid);
            if ($to && $to !== $uid) notify_user($to, (int) $t['company_id'], 'ticket', 'Ticket assigned to you: ' . $t['ticket_no'], $t['subject'], 'hr_tickets.php?id=' . $id, 'tk_asg:' . $id . ':' . $to);
            flash('ok', 'Assignment saved.');
        } elseif ($op === 'status') {
            $to = (string) ($_POST['status'] ?? '');
            if (!in_array($to, TICKET_FLOW[$t['status']] ?? [], true)) { flash('bad', 'That status change is not allowed from "' . TICKET_STATUS[$t['status']][0] . '".'); redirect('hr_tickets.php?id=' . $id); }
            if ($to === 'rejected' && !$note) { flash('bad', 'Give the reason for rejecting (the employee sees it).'); redirect('hr_tickets.php?id=' . $id); }
            db_exec('UPDATE hr_tickets SET status = ?, completed_at = IF(? = \'completed\', NOW(), completed_at), assigned_to = COALESCE(assigned_to, ?) WHERE id = ?', [$to, $to, $uid, $id]);
            tk_event($id, $t['status'], $to, $note, false, $uid);
            audit((int) $t['company_id'], $uid, 'hr_tickets', $id, 'status', ['from' => $t['status'], 'to' => $to]);
            $notifyEmp(TICKET_STATUS[$to][0], $note ?? ('Your request is now ' . strtolower(TICKET_STATUS[$to][0]) . '.'));
            flash('ok', 'Status changed to ' . TICKET_STATUS[$to][0] . '. The employee was notified.');
        } else {
            $moved = [];
            try { $file = hrx_save_files('output', 'tickets/out/' . $id, $moved, 1)[0] ?? null; } catch (InvalidArgumentException $ex) { flash('bad', $ex->getMessage()); redirect('hr_tickets.php?id=' . $id); }
            if (!$file) { flash('bad', 'Choose the file to release.'); redirect('hr_tickets.php?id=' . $id); }
            db_exec('UPDATE hr_tickets SET output_file_path = ?, output_name = ? WHERE id = ?', [$file[0], limit_text(pathinfo($file[1], PATHINFO_FILENAME), 150), $id]);
            tk_event($id, null, null, 'Result file attached: ' . $file[1], false, $uid);
            audit((int) $t['company_id'], $uid, 'hr_tickets', $id, 'output_attached', []);
            flash('ok', 'File attached. Mark the ticket Completed to release it to the employee.');
        }
        redirect('hr_tickets.php?id=' . $id);
    }
    if (!$err) redirect('hr_tickets.php');
}

// ------------------------------------------------------------------ printable certificate
if (($id = get_id('id')) && !empty($_GET['cert'])) {
    $t = tk_find($id);
    if (!$t || !$hr || !in_array((int) $t['company_id'], allowed_company_ids(), true)) { flash('bad', 'Ticket not found.'); redirect('hr_tickets.php'); }
    if (!in_array($t['ticket_type'], ['coe', 'certificate_of_compensation', 'employment_verification'], true)) redirect('hr_tickets.php?id=' . $id);
    audit((int) $t['company_id'], $uid, 'hr_tickets', $id, 'certificate_printed', []);
    $rate = db_row('SELECT BasicSalary, MonthlyRate FROM Employee_Compensation WHERE EmployeeID = ? AND IsActive = 1 ORDER BY EffectiveDate DESC LIMIT 1', [(int) $t['employee_id']]);
    $allow = []; try { $allow = db_rows('SELECT AllowanceName, AllowanceType, Amount, Frequency FROM Employee_Allowances WHERE EmployeeID = ? AND IsActive = 1', [(int) $t['employee_id']]); } catch (Throwable $e) {}
    $signer = db_row("SELECT u.name, p.title FROM users u JOIN user_roles ur ON ur.user_id = u.id JOIN roles r ON r.id = ur.role_id LEFT JOIN employees e ON e.id = u.employee_id LEFT JOIN positions p ON p.id = e.position_id
                      WHERE r.name = 'hr_head' AND u.is_active = 1 ORDER BY u.id LIMIT 1");
    $name = trim($t['first_name'] . ' ' . ($t['middle_name'] ? $t['middle_name'][0] . '. ' : '') . $t['last_name']);
    $title = ['coe' => 'Certificate of Employment', 'certificate_of_compensation' => 'Certificate of Compensation', 'employment_verification' => 'Employment Verification'][$t['ticket_type']];
    $current = in_array($t['employment_status'], ['active', 'on_leave'], true);
    layout_start($title, 'tickets', [], 'is-print');
    ?>
    <article class="panel cert-doc">
      <header class="cert-doc__head"><?php if (db_value('SELECT logo_path FROM companies WHERE id = ?', [(int) $t['company_id']])): ?><img src="private_file.php?logo=<?= (int) $t['company_id'] ?>" alt="" onerror="this.remove()"><?php endif; ?>
        <div><strong><?= e($t['company_name']) ?></strong><span><?= e((string) $t['company_address']) ?></span></div></header>
      <h1 class="cert-doc__title"><?= e($title) ?></h1>
      <p class="cert-doc__salut">To whom it may concern:</p>
      <p>This is to certify that <strong><?= e(strtoupper($name)) ?></strong> <?= $current ? 'is' : 'was' ?> employed by <strong><?= e($t['company_name']) ?></strong>
        as <strong><?= e($t['position'] ?? 'an employee') ?></strong><?= $t['dept'] ? ' in the ' . e($t['dept']) . ' department' : '' ?>,
        on <?= e(str_replace('_', ' ', $t['employment_type'])) ?> status, from <strong><?= e(fmt_date($t['date_hired'], 'F j, Y')) ?></strong> <?= $current ? 'up to the present' : '' ?>.</p>
      <?php if ($t['ticket_type'] === 'certificate_of_compensation'): ?>
        <p>The employee's current compensation is as follows:</p>
        <table class="memo__table cert-doc__pay"><tbody>
          <tr><td>Monthly basic salary</td><td class="num"><?= $rate ? e(hrx_peso($rate['BasicSalary'])) : '—' ?></td></tr>
          <?php $annual = $rate ? (float) $rate['BasicSalary'] * 12 : 0; foreach ($allow as $al): $mult = ['MONTHLY' => 12, 'SEMI-MONTHLY' => 24, 'DAILY' => 261, 'ANNUAL' => 1][strtoupper((string) $al['Frequency'])] ?? 12; $annual += (float) $al['Amount'] * $mult; ?>
            <tr><td><?= e($al['AllowanceName'] ?: $al['AllowanceType']) ?> (<?= e(strtolower((string) $al['Frequency'])) ?>)</td><td class="num"><?= e(hrx_peso($al['Amount'])) ?></td></tr>
          <?php endforeach; ?>
          <tr><th scope="row">Estimated annual compensation</th><td class="num"><strong><?= e(hrx_peso($annual)) ?></strong></td></tr>
        </tbody></table>
      <?php endif; ?>
      <p>This certification is issued upon the request of the employee <?= $t['purpose'] ? 'for <strong>' . e($t['purpose']) . '</strong>' : 'for whatever legal purpose it may serve' ?>.</p>
      <p>Issued this <?= e(date('jS \d\a\y \o\f F Y')) ?>.</p>
      <footer class="cert-doc__sign"><span class="memo__line"></span><strong><?= e($signer['name'] ?? 'HR Head') ?></strong><span><?= e($signer['title'] ?? 'Human Resources') ?></span></footer>
      <p class="cert-doc__ref muted small">Reference: <?= e($t['ticket_no']) ?> · Not valid without signature and company seal.</p>
    </article>
    <script>window.addEventListener("load", () => setTimeout(() => window.print(), 300));</script>
    <?php
    layout_end();
    exit;
}

// ------------------------------------------------------------------ one ticket
if ($id = get_id('id')) {
    $t = tk_find($id);
    if (!tk_can_open($t, $hr, $me)) { flash('bad', 'Ticket not found.'); redirect('hr_tickets.php'); }
    $isHr = $hr && in_array((int) $t['company_id'], allowed_company_ids(), true);
    $events = db_rows('SELECT ev.*, u.name AS by_name, u.employee_id AS by_emp FROM hr_ticket_events ev LEFT JOIN users u ON u.id = ev.created_by WHERE ev.ticket_id = ?' . ($isHr ? '' : ' AND ev.internal = 0') . ' ORDER BY ev.created_at, ev.id', [$id]);
    $isCert = in_array($t['ticket_type'], ['coe', 'certificate_of_compensation', 'employment_verification'], true);
    layout_start('Ticket ' . $t['ticket_no'], $isHr ? 'tickets' : 'my_tickets');
    ?>
    <section class="page-head"><div>
      <p class="crumbs"><a href="hr_tickets.php<?= $isHr ? '' : '?mine=1' ?>"><?= $isHr ? 'HR tickets' : 'My HR requests' ?></a> / <?= e($t['ticket_no']) ?></p>
      <h1><?= e($t['subject']) ?> <?= hrx_chip(TICKET_STATUS, $t['status']) ?></h1>
      <p class="muted"><?= e($t['ticket_no']) ?> · <?= e(TICKET_TYPES[$t['ticket_type']] ?? $t['ticket_type']) ?> · <?= e($t['first_name'] . ' ' . $t['last_name']) ?> (<?= e($t['employee_no']) ?>) · filed <?= e(fmt_date($t['created_at'], 'M j, Y g:i A')) ?></p></div>
      <?php if ($isHr && $isCert): ?><div class="page-actions"><a class="btn btn--primary" href="hr_tickets.php?id=<?= $id ?>&amp;cert=1" target="_blank" rel="noopener" data-no-icon><?= icon('printer') ?>Print certificate</a></div><?php endif; ?>
    </section>
    <ol class="er-steps" aria-label="Ticket status"><?php $order = ['submitted', 'received', 'under_review', 'for_approval', 'approved', 'completed']; $at = array_search($t['status'], $order, true);
      foreach ($order as $i => $k): ?><li class="<?= $t['status'] === 'rejected' ? '' : ($at !== false && $i < $at ? 'is-done' : ($i === $at ? 'is-current' : '')) ?>"><?= e(TICKET_STATUS[$k][0]) ?></li><?php endforeach; ?>
      <?php if ($t['status'] === 'rejected'): ?><li class="is-current">Rejected</li><?php endif; ?></ol>
    <div class="grid gap-5 xl:grid-cols-3">
      <div class="grid gap-5 content-start xl:col-span-2">
        <section class="panel"><h2>Request</h2><dl class="facts">
          <div><dt>Type</dt><dd><?= e(TICKET_TYPES[$t['ticket_type']] ?? $t['ticket_type']) ?></dd></div>
          <?php if ($t['purpose']): ?><div><dt>Purpose</dt><dd><?= e($t['purpose']) ?></dd></div><?php endif; ?>
          <div><dt>Details</dt><dd class="wrap"><?= $t['details'] ? nl2br(e($t['details'])) : '—' ?></dd></div>
          <div><dt>Attachment</dt><dd><?= $t['attachment_path'] ? '<a href="hr_tickets.php?file=' . $id . '&amp;kind=attachment" target="_blank" rel="noopener">' . e($t['attachment_name'] ?: 'Open') . '</a>' : '—' ?></dd></div>
          <?php if ($isHr): ?><div><dt>Employee</dt><dd><?= e($t['position'] ?? '—') ?> · <?= e($t['dept'] ?? '—') ?> · hired <?= e(fmt_date($t['date_hired'])) ?></dd></div><?php endif; ?>
          <div><dt>Handled by</dt><dd><?= e($t['assigned_name'] ?? 'Not yet assigned') ?></dd></div>
          <?php if ($t['output_file_path'] && ($isHr || $t['status'] === 'completed')): ?><div><dt>Result</dt><dd><a class="btn btn--primary btn--sm" href="hr_tickets.php?file=<?= $id ?>&amp;kind=output" target="_blank" rel="noopener" data-no-icon><?= icon('download') ?><?= e($t['output_name'] ?: 'Download') ?></a></dd></div><?php endif; ?>
        </dl>
        <?php if ($isHr && in_array($t['ticket_type'], ['salary_advance', 'loan_request'], true) && user_can('loans.manage')): ?><p class="mt-3"><a class="btn btn--ghost btn--sm" href="loans.php?action=new&amp;employee=<?= (int) $t['employee_id'] ?>">Create the loan / advance</a></p><?php endif; ?>
        <?php if ($isHr && $t['ticket_type'] === 'personal_data_update' && user_can('employees.update')): ?><p class="mt-3"><a class="btn btn--ghost btn--sm" href="register_employee.php?action=edit&amp;id=<?= (int) $t['employee_id'] ?>">Open the employee record</a></p><?php endif; ?>
        </section>
        <section class="panel"><h2>Activity</h2>
          <ol class="er-timeline"><?php foreach ($events as $ev): ?>
            <li class="er-ev<?= (int) $ev['internal'] ? ' is-internal' : '' ?>"><div class="er-ev__head"><strong><?= $ev['status_to'] ? e(TICKET_STATUS[$ev['status_to']][0] ?? $ev['status_to']) : ((int) $ev['internal'] ? 'Internal note' : 'Message') ?></strong>
              <span class="muted small"><?= e(fmt_date($ev['created_at'], 'M j, Y g:i A')) ?> · <?= e((string) $ev['by_name']) ?></span></div>
              <?php if ($ev['note']): ?><p class="wrap"><?= nl2br(e($ev['note'])) ?></p><?php endif; ?></li>
          <?php endforeach; ?></ol>
          <form method="post" action="hr_tickets.php" class="emp-form mt-3"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="comment"><input type="hidden" name="id" value="<?= $id ?>">
            <label class="field"><span class="field__label">Add a message</span><textarea class="input" name="note" rows="2" maxlength="3000" required></textarea></label>
            <div class="checks-row"><?php if ($isHr): ?><label class="check"><input type="checkbox" name="internal" value="1"> Internal note (HR only)</label><?php endif; ?><button class="btn btn--ghost btn--sm" type="submit">Send</button></div></form>
        </section>
      </div>
      <?php if ($isHr): ?>
      <div class="grid gap-5 content-start">
        <?php if (TICKET_FLOW[$t['status']] ?? []): ?>
        <form method="post" action="hr_tickets.php" class="panel emp-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="status"><input type="hidden" name="id" value="<?= $id ?>">
          <h2>Update status</h2>
          <select class="input" name="status" aria-label="New status"><?php foreach (TICKET_FLOW[$t['status']] as $s): ?><option value="<?= $s ?>"><?= e(TICKET_STATUS[$s][0]) ?></option><?php endforeach; ?></select>
          <label class="field"><span class="field__label">Message to the employee <span class="muted">(required to reject)</span></span><textarea class="input" name="note" rows="2" maxlength="3000"></textarea></label>
          <button class="btn btn--primary btn--sm" type="submit">Update</button></form>
        <?php endif; ?>
        <form method="post" action="hr_tickets.php" class="panel emp-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="assign"><input type="hidden" name="id" value="<?= $id ?>">
          <h2>Assigned to</h2><?php $hs = ticket_handlers((int) $t['company_id']); $ho = []; foreach ($hs ? db_rows('SELECT id, name FROM users WHERE id IN (' . db_in(count($hs)) . ') ORDER BY name', $hs) : [] as $h) $ho[(int) $h['id']] = $h['name']; ?>
          <select class="input" name="assigned_to" aria-label="Assigned to"><?= ui_options($ho, $t['assigned_to'] ?? '', 'Nobody') ?></select>
          <button class="btn btn--ghost btn--sm" type="submit">Assign</button></form>
        <?php if ($t['status'] !== 'completed' && $t['status'] !== 'rejected'): ?>
        <form method="post" action="hr_tickets.php" enctype="multipart/form-data" class="panel emp-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="output"><input type="hidden" name="id" value="<?= $id ?>">
          <h2>Result for the employee</h2><p class="muted small"><?= $isCert ? 'Print the certificate, sign it, scan it and attach it here. ' : '' ?>The employee can download it once the ticket is Completed.</p>
          <input class="input" type="file" name="output[]" accept="application/pdf,image/jpeg,image/png" required><button class="btn btn--ghost btn--sm mt-3" type="submit">Attach</button></form>
        <?php endif; ?>
      </div>
      <?php endif; ?>
    </div>
    <?php
    layout_end();
    exit;
}

// ------------------------------------------------------------------ new ticket (employee)
if (($_GET['action'] ?? '') === 'new' || $form) {
    if (!$me) { flash('bad', 'Your account is not linked to an employee record.'); redirect(home_page()); }
    $v = $form ?? ['type' => (string) ($_GET['type'] ?? ''), 'subject' => '', 'purpose' => '', 'details' => ''];
    if (!isset(TICKET_TYPES[$v['type']])) $v['type'] = '';
    layout_start('New HR request', 'tickets_new');
    ?>
    <section class="page-head"><div><p class="crumbs"><a href="hr_tickets.php?mine=1">My HR requests</a> / New</p><h1>New HR request</h1><p class="muted">HR receives it right away; you are notified at every step.</p></div></section>
    <form method="post" action="hr_tickets.php" enctype="multipart/form-data" class="emp-form" novalidate>
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="create">
      <fieldset class="panel form-section"><legend>What do you need?</legend>
        <div class="seg-choice tk-types<?= isset($err['ticket_type']) ? ' has-error' : '' ?>">
          <?php foreach (TICKET_TYPES as $k => $l): if ($k === 'timekeeping_correction') continue; ?><label class="choice-card"><input type="radio" name="ticket_type" value="<?= $k ?>"<?= $v['type'] === $k ? ' checked' : '' ?>><span><strong><?= e($l) ?></strong></span></label><?php endforeach; ?>
        </div><?= ui_err($err, 'ticket_type') ?>
        <p class="field__hint">For these, use the dedicated forms (they update your records directly once approved):
          <a href="requests.php?action=correction">Timekeeping correction</a> · <?php foreach (TICKET_ELSEWHERE as [$l, $href]): ?><a href="<?= e($href) ?>"><?= e($l) ?></a> · <?php endforeach; ?><a href="requests.php?action=schedule">Schedule change</a></p>
      </fieldset>
      <fieldset class="panel form-section"><legend>Details</legend>
        <div class="form-grid">
          <label class="field"><span class="field__label">Subject</span><input class="input" name="subject" maxlength="200" value="<?= e($v['subject']) ?>" placeholder="Leave blank to use the request type"></label>
          <label class="field"><span class="field__label">Purpose (certificates)</span><input class="input" name="purpose" maxlength="300" value="<?= e($v['purpose']) ?>" placeholder="e.g. bank loan application"<?= ui_aria($err, 'purpose') ?>><?= ui_err($err, 'purpose') ?></label>
        </div>
        <label class="field"><span class="field__label">Details</span><textarea class="input" name="details" rows="5" maxlength="5000"<?= ui_aria($err, 'details') ?> placeholder="For a personal data update: what to change and the new value."><?= e($v['details']) ?></textarea><?= ui_err($err, 'details') ?></label>
        <label class="field"><span class="field__label">Attachment (PDF, JPG, PNG, up to 5 MB)</span><input class="input" type="file" name="attachment[]" accept="application/pdf,image/jpeg,image/png"<?= ui_aria($err, 'attachment') ?>><?= ui_err($err, 'attachment') ?></label>
      </fieldset>
      <div class="form-actions"><a class="btn btn--ghost" href="hr_tickets.php?mine=1">Cancel</a><button class="btn btn--primary" type="submit" data-no-icon><?= icon('send') ?>Submit</button></div>
    </form>
    <?php
    layout_end();
    exit;
}

// ------------------------------------------------------------------ lists
$mineView = !$hr || !empty($_GET['mine']);
if ($mineView) {
    $rows = $me ? db_rows('SELECT t.*, ua.name AS assigned_name FROM hr_tickets t LEFT JOIN users ua ON ua.id = t.assigned_to WHERE t.employee_id = ? ORDER BY t.created_at DESC', [$me]) : [];
    layout_start('My HR requests', 'my_tickets');
    ?>
    <section class="page-head"><div><h1>My HR requests</h1><p class="muted">Certificates, verifications, loan or advance requests, data updates, documents and other HR concerns.</p></div>
      <div class="page-actions"><a class="btn btn--primary" href="hr_tickets.php?action=new" data-no-icon><?= icon('plus') ?>New request</a></div></section>
    <section class="panel"><?php if (!$rows): ?><p class="empty">No requests yet.</p><?php else: ?><div class="table-wrap"><table class="data" data-datatable data-order='[[3,"desc"]]'>
      <thead><tr><th scope="col">Ticket</th><th scope="col">Request</th><th scope="col">Status</th><th scope="col">Filed</th><th scope="col">Result</th></tr></thead>
      <tbody><?php foreach ($rows as $r): ?><tr><td><a class="mono strong" href="hr_tickets.php?id=<?= (int) $r['id'] ?>"><?= e($r['ticket_no']) ?></a></td><td><?= e($r['subject']) ?><span class="emp-no"><?= e(TICKET_TYPES[$r['ticket_type']] ?? '') ?></span></td>
        <td><?= hrx_chip(TICKET_STATUS, $r['status']) ?></td><td data-order="<?= e($r['created_at']) ?>"><?= e(fmt_date($r['created_at'])) ?></td>
        <td><?= $r['status'] === 'completed' && $r['output_file_path'] ? '<a href="hr_tickets.php?file=' . (int) $r['id'] . '&amp;kind=output">Download</a>' : '—' ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
    <?php
    layout_end();
    exit;
}

$status = isset(TICKET_STATUS[$_GET['status'] ?? '']) ? $_GET['status'] : '';
$type = isset(TICKET_TYPES[$_GET['type'] ?? '']) ? $_GET['type'] : '';
$w = [company_filter('t.company_id')]; $p = [];
if ($status) { $w[] = 't.status = ?'; $p[] = $status; } elseif (empty($_GET['all'])) { $w[] = "t.status NOT IN ('completed','rejected')"; }
if ($type) { $w[] = 't.ticket_type = ?'; $p[] = $type; }
if (!empty($_GET['assigned'])) { $w[] = 't.assigned_to = ?'; $p[] = $uid; }
$rows = db_rows('SELECT t.*, e.first_name, e.last_name, e.employee_no, ua.name AS assigned_name FROM hr_tickets t JOIN employees e ON e.id = t.employee_id LEFT JOIN users ua ON ua.id = t.assigned_to
                 WHERE ' . implode(' AND ', $w) . ' ORDER BY t.created_at DESC LIMIT 1000', $p);
$counts = [];
foreach (db_rows('SELECT status, COUNT(*) n FROM hr_tickets t WHERE ' . company_filter('t.company_id') . ' GROUP BY status') as $r) $counts[$r['status']] = (int) $r['n'];
layout_start('HR tickets', 'tickets');
?>
<section class="page-head"><div><h1>HR tickets</h1><p class="muted">Requests from employees. Open ones first; every status change notifies the employee.</p></div>
  <div class="page-actions"><a class="btn btn--ghost" href="hr_tickets.php?assigned=1">Assigned to me</a><?php if ($me): ?><a class="btn btn--ghost" href="hr_tickets.php?mine=1">My own requests</a><?php endif; ?></div></section>
<div class="kpis kpis--cards dl-kpis"><?php foreach (['submitted', 'received', 'under_review', 'for_approval', 'approved', 'completed'] as $s): ?>
  <a class="kpi<?= $s === 'submitted' ? ' kpi--warn' : '' ?>" href="hr_tickets.php?status=<?= $s ?>"><span class="kpi__label"><?= e(TICKET_STATUS[$s][0]) ?></span><span class="kpi__value"><?= $counts[$s] ?? 0 ?></span></a><?php endforeach; ?></div>
<section class="panel">
  <div class="panel__head"><h2><?= $status ? e(TICKET_STATUS[$status][0]) : (empty($_GET['all']) ? 'Open tickets' : 'All tickets') ?></h2>
    <form method="get" action="hr_tickets.php" class="filters"><select class="input" name="status" aria-label="Status" onchange="this.form.submit()"><?= ui_options(array_map(fn ($s) => $s[0], TICKET_STATUS), $status, 'Open tickets') ?></select>
      <select class="input" name="type" aria-label="Type" onchange="this.form.submit()"><?= ui_options(TICKET_TYPES, $type, 'All types') ?></select><a class="btn btn--ghost btn--sm" href="hr_tickets.php?all=1">All</a></form></div>
  <?php if (!$rows): ?><p class="empty">No tickets here.</p><?php else: ?><div class="table-wrap"><table class="data" data-datatable data-order='[[4,"asc"]]'>
    <thead><tr><th scope="col">Ticket</th><th scope="col">Employee</th><th scope="col">Request</th><th scope="col">Assigned</th><th scope="col">Filed</th><th scope="col">Status</th></tr></thead>
    <tbody><?php foreach ($rows as $r): $age = (int) floor((time() - strtotime($r['created_at'])) / 86400); ?>
      <tr><td><a class="mono strong" href="hr_tickets.php?id=<?= (int) $r['id'] ?>"><?= e($r['ticket_no']) ?></a></td><td><span class="emp-name"><?= e($r['last_name'] . ', ' . $r['first_name']) ?></span><span class="emp-no"><?= e($r['employee_no']) ?></span></td>
        <td><?= e($r['subject']) ?><span class="emp-no"><?= e(TICKET_TYPES[$r['ticket_type']] ?? '') ?></span></td><td><?= e($r['assigned_name'] ?? '—') ?></td>
        <td data-order="<?= e($r['created_at']) ?>"><?= e(fmt_date($r['created_at'])) ?><span class="emp-no<?= $age >= 3 && !in_array($r['status'], ['completed', 'rejected'], true) ? ' neg' : '' ?>"><?= $age ?> day(s)</span></td><td><?= hrx_chip(TICKET_STATUS, $r['status']) ?></td></tr>
    <?php endforeach; ?></tbody></table></div><?php endif; ?>
</section>
<?php layout_end();
