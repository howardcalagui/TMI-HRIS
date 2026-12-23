<?php
/**
 * employee_relations.php — Disciplinary / Employee Relations case management. CONFIDENTIAL.
 *   (no params)     cases (status, employee, case number; no details in the list)
 *   ?action=new     open a case (er.manage)
 *   ?id=7           the case: incident, policy / rule, timeline (incident report, NTE, employee response, investigation, hearing,
 *                   decision, notice of decision) with documents, decision and corrective action, status
 *   ?file=EVENT_ID  an event's document
 * Access: er.manage (HR) and er.view (Management, read only) — nobody else, including the employee's other pages.
 * Incident, policy, decision and event details are encrypted in the database; every opening of a case is audited.
 * NTE: the response is due at least 5 calendar days after service (twin-notice rule); overdue responses are flagged.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/hrx_lib.php';

$user = require_login();
ensure_permissions();
hrx_schema();
$uid = (int) $user['id'];
$manage = user_can('er.manage');
if (!$manage && !user_can('er.view')) require_permission('er.manage');
header('Cache-Control: private, no-store');          // never cached by the browser or a proxy

function er_find(int $id): ?array
{
    $c = db_row('SELECT c.*, e.first_name, e.last_name, e.employee_no, e.company_id AS emp_company, ou.name AS dept, p.title AS position, ur.name AS reported_by_name
                 FROM disciplinary_cases c JOIN employees e ON e.id = c.employee_id LEFT JOIN org_units ou ON ou.id = e.org_unit_id
                 LEFT JOIN positions p ON p.id = e.position_id LEFT JOIN users ur ON ur.id = c.reported_by
                 WHERE c.id = ? AND ' . company_filter('c.company_id'), [$id]);
    if (!$c) return null;
    foreach (['incident', 'policy_violated', 'decision'] as $f) $c[$f] = dec_value($c[$f]);
    return $c;
}

function er_events(int $caseId): array
{
    $rows = db_rows('SELECT ev.*, u.name AS by_name FROM disciplinary_case_events ev LEFT JOIN users u ON u.id = ev.created_by WHERE ev.case_id = ? ORDER BY ev.event_date, ev.id', [$caseId]);
    foreach ($rows as &$r) $r['details'] = dec_value($r['details']);
    return $rows;
}

function er_next_no(): string
{
    $y = date('Y');
    $n = (int) db_value("SELECT COUNT(*) FROM disciplinary_cases WHERE case_no LIKE ?", ["ER-$y-%"]) + 1;
    do { $no = sprintf('ER-%s-%04d', $y, $n++); } while (db_value('SELECT 1 FROM disciplinary_cases WHERE case_no = ?', [$no]));
    return $no;
}

// ------------------------------------------------------------------ document of an event
if ($fid = get_id('file')) {
    $ev = db_row('SELECT ev.*, c.company_id FROM disciplinary_case_events ev JOIN disciplinary_cases c ON c.id = ev.case_id WHERE ev.id = ? AND ' . company_filter('c.company_id'), [$fid]);
    if (!$ev || !$ev['document_path']) { not_found('file'); }
    audit((int) $ev['company_id'], $uid, 'disciplinary_cases', (int) $ev['case_id'], 'document_viewed', ['event' => (int) $ev['id']]);
    hrx_send_file($ev['document_path'], 'case-' . (int) $ev['case_id'] . '-' . $ev['event_type'] . '.' . pathinfo($ev['document_path'], PATHINFO_EXTENSION));
}

// ------------------------------------------------------------------ POST
$err = [];
$form = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect('employee_relations.php'); }
    if (!$manage) require_permission('er.manage');
    $op = (string) ($_POST['op'] ?? '');

    if ($op === 'create') {
        $form = ['employee_id' => post_id('employee_id'), 'incident_date' => (string) ($_POST['incident_date'] ?? ''), 'incident' => trim(limit_text((string) ($_POST['incident'] ?? ''), 8000)),
                 'policy' => trim(limit_text((string) ($_POST['policy'] ?? ''), 2000))];
        $emp = $form['employee_id'] ? hrx_employee($form['employee_id']) : null;
        if (!$emp) $err['employee_id'] = 'Select the employee.';
        elseif ((int) $emp['id'] === my_employee_id()) $err['employee_id'] = 'You cannot open a case about yourself.';
        $d = valid_date($form['incident_date']);
        if (!$d) $err['incident_date'] = 'Enter the date of the incident.';
        elseif ($d > date('Y-m-d')) $err['incident_date'] = 'The incident date is in the future.';
        if (mb_strlen_safe($form['incident']) < 10) $err['incident'] = 'Describe the incident (what, where, who, witnesses).';
        if (!$err) {
            $moved = [];
            db()->begin_transaction();
            try {
                $no = er_next_no();
                db_exec("INSERT INTO disciplinary_cases (company_id, case_no, employee_id, incident_date, incident, policy_violated, reported_by, status, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, 'reported', ?)",
                        [(int) $emp['company_id'], $no, (int) $emp['id'], $d, enc_value($form['incident']), $form['policy'] !== '' ? enc_value($form['policy']) : null, $uid, $uid]);
                $cid = (int) db()->insert_id;
                $files = hrx_save_files('docs', 'er-cases/' . $cid, $moved, 1);
                db_exec("INSERT INTO disciplinary_case_events (case_id, event_type, event_date, details, document_path, created_by) VALUES (?, 'incident_report', ?, ?, ?, ?)",
                        [$cid, $d, enc_value('Incident reported.'), $files[0][0] ?? null, $uid]);
                db()->commit();
            } catch (InvalidArgumentException $ex) {
                db()->rollback(); foreach ($moved as $m) @unlink($m);
                $err['docs'] = $ex->getMessage();
            } catch (Throwable $ex) {
                db()->rollback(); foreach ($moved as $m) @unlink($m);
                flash('bad', 'Not saved: ' . (DEBUG ? $ex->getMessage() : 'please try again.'));
                redirect('employee_relations.php?action=new');
            }
            if (!$err) {
                audit((int) $emp['company_id'], $uid, 'disciplinary_cases', $cid, 'opened', ['case_no' => $no, 'employee_id' => (int) $emp['id']]);
                flash('ok', "Case $no opened.");
                redirect('employee_relations.php?id=' . $cid);
            }
        }
    }

    if (in_array($op, ['event', 'decision', 'status'], true)) {
        $id = post_id('id') ?? 0;
        $c = er_find($id);
        if (!$c) { flash('bad', 'Case not found.'); redirect('employee_relations.php'); }
        if ($c['status'] === 'closed' && $op !== 'status') { flash('bad', 'The case is closed. Reopen it first.'); redirect('employee_relations.php?id=' . $id); }
        if ($op === 'event') {
            $type = (string) ($_POST['event_type'] ?? '');
            $date = valid_date($_POST['event_date'] ?? '');
            $details = trim(limit_text((string) ($_POST['details'] ?? ''), 8000));
            if (!isset(ER_EVENTS[$type]) || in_array($type, ['decision'], true) || !$date || $details === '') { flash('bad', 'Choose the step, its date and the details.'); redirect('employee_relations.php?id=' . $id . '#erEvent'); }
            $due = null;
            if ($type === 'nte') {
                $due = valid_date($_POST['response_due_date'] ?? '') ?? date('Y-m-d', strtotime("$date +5 day"));
                if ($due < date('Y-m-d', strtotime("$date +5 day"))) { flash('bad', 'Give the employee at least 5 calendar days to explain (response due on or after ' . fmt_date(date('Y-m-d', strtotime("$date +5 day"))) . ').'); redirect('employee_relations.php?id=' . $id . '#erEvent'); }
            }
            $moved = [];
            try {
                $files = hrx_save_files('doc', 'er-cases/' . $id, $moved, 1);
            } catch (InvalidArgumentException $ex) {
                flash('bad', $ex->getMessage()); redirect('employee_relations.php?id=' . $id . '#erEvent');
            }
            db_exec('INSERT INTO disciplinary_case_events (case_id, event_type, event_date, details, document_path, response_due_date, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [$id, $type, $date, enc_value($details), $files[0][0] ?? null, $due, $uid]);
            $new = ER_EVENT_STATUS[$type] ?? $c['status'];
            db_exec('UPDATE disciplinary_cases SET status = ? WHERE id = ?', [$new, $id]);
            audit((int) $c['company_id'], $uid, 'disciplinary_cases', $id, 'event_' . $type, ['status' => $new]);
            flash('ok', ER_EVENTS[$type] . ' recorded.');
        } elseif ($op === 'decision') {
            $decision = trim(limit_text((string) ($_POST['decision'] ?? ''), 8000));
            $action = (string) ($_POST['corrective_action'] ?? '');
            $date = valid_date($_POST['decision_date'] ?? '') ?? date('Y-m-d');
            if ($decision === '' || !isset(ER_ACTIONS[$action])) { flash('bad', 'Write the decision and choose the corrective action.'); redirect('employee_relations.php?id=' . $id . '#erDecision'); }
            if (!db_value("SELECT 1 FROM disciplinary_case_events WHERE case_id = ? AND event_type = 'nte'", [$id]) && $action !== 'none') {
                flash('bad', 'Issue a Notice to Explain and give the employee the chance to respond before a corrective action (due process).'); redirect('employee_relations.php?id=' . $id . '#erDecision');
            }
            // Due process: wait for the employee's response, or for the response period to end
            $due = db_value("SELECT MAX(response_due_date) FROM disciplinary_case_events WHERE case_id = ? AND event_type = 'nte'", [$id]);
            $answered = db_value("SELECT 1 FROM disciplinary_case_events WHERE case_id = ? AND event_type = 'employee_response'", [$id]);
            if ($action !== 'none' && $due && !$answered && $due >= date('Y-m-d')) {
                flash('bad', 'The employee may still respond until ' . fmt_date($due) . '. Record the response, or decide after that date.'); redirect('employee_relations.php?id=' . $id . '#erDecision');
            }
            db_exec("UPDATE disciplinary_cases SET decision = ?, corrective_action = ?, decision_date = ?, status = 'resolved' WHERE id = ?", [enc_value($decision), $action, $date, $id]);
            db_exec("INSERT INTO disciplinary_case_events (case_id, event_type, event_date, details, created_by) VALUES (?, 'decision', ?, ?, ?)",
                    [$id, $date, enc_value('Corrective action: ' . ER_ACTIONS[$action] . "\n" . $decision), $uid]);
            audit((int) $c['company_id'], $uid, 'disciplinary_cases', $id, 'decided', ['corrective_action' => $action]);
            flash('ok', 'Decision recorded. Serve the Notice of Decision and record it in the timeline.');
        } else {
            $to = (string) ($_POST['status'] ?? '');
            if (!isset(ER_STATUS[$to])) redirect('employee_relations.php?id=' . $id);
            db_exec('UPDATE disciplinary_cases SET status = ?, closed_at = IF(? = \'closed\', NOW(), NULL) WHERE id = ?', [$to, $to, $id]);
            audit((int) $c['company_id'], $uid, 'disciplinary_cases', $id, 'status', ['from' => $c['status'], 'to' => $to]);
            flash('ok', 'Status changed to ' . ER_STATUS[$to][0] . '.');
        }
        redirect('employee_relations.php?id=' . $id);
    }
    if (!$err) redirect('employee_relations.php');
}


// ------------------------------------------------------------------ one case
if ($id = get_id('id')) {
    $c = er_find($id);
    if (!$c) { flash('bad', 'Case not found.'); redirect('employee_relations.php'); }
    audit((int) $c['company_id'], $uid, 'disciplinary_cases', $id, 'viewed', []);   // confidential: every view is logged
    $events = er_events($id);
    $nte = array_values(array_filter($events, fn ($e) => $e['event_type'] === 'nte'));
    $resp = array_filter($events, fn ($e) => $e['event_type'] === 'employee_response');
    $lastNte = $nte ? end($nte) : null;
    $overdue = $lastNte && !$resp && $lastNte['response_due_date'] && $lastNte['response_due_date'] < date('Y-m-d');
    $history = db_rows('SELECT id, case_no, incident_date, status, corrective_action FROM disciplinary_cases WHERE employee_id = ? AND id <> ? ORDER BY incident_date DESC', [(int) $c['employee_id'], $id]);
    layout_start('Case ' . $c['case_no'], 'er');
    ?>
    <div class="er-banner no-print" role="note"><?= icon('shield') ?><span><strong>Confidential.</strong> Only authorized HR and Management users can see this case. Your access is logged.</span></div>
    <section class="page-head"><div>
      <p class="crumbs"><a href="employee_relations.php">Employee relations</a> / <?= e($c['case_no']) ?></p>
      <h1><?= e($c['case_no']) ?> · <?= e($c['first_name'] . ' ' . $c['last_name']) ?> <?= hrx_chip(ER_STATUS, $c['status']) ?></h1>
      <p class="muted"><?= e($c['employee_no']) ?><?= $c['position'] ? ' · ' . e($c['position']) : '' ?><?= $c['dept'] ? ' · ' . e($c['dept']) : '' ?></p></div>
      <div class="page-actions"><button type="button" class="btn btn--ghost" onclick="window.print()" data-no-icon><?= icon('printer') ?>Print</button></div>
    </section>
    <?php if ($overdue): ?><div class="note note--warn"><?= icon('alert-triangle') ?><span>The employee's response to the NTE was due <?= e(fmt_date($lastNte['response_due_date'])) ?> and has not been recorded.</span></div><?php endif; ?>
    <ol class="er-steps" aria-label="Case status">
      <?php $order = array_keys(ER_STATUS); $at = array_search($c['status'], $order, true);
      foreach (ER_STATUS as $k => [$l]): $i = array_search($k, $order, true); ?><li class="<?= $i < $at ? 'is-done' : ($i === $at ? 'is-current' : '') ?>"><?= e($l) ?></li><?php endforeach; ?>
    </ol>
    <div class="grid gap-5 xl:grid-cols-3">
      <div class="grid gap-5 content-start xl:col-span-2">
        <section class="panel"><h2>Incident</h2>
          <dl class="facts">
            <div><dt>Case number</dt><dd class="mono"><?= e($c['case_no']) ?></dd></div>
            <div><dt>Date of incident</dt><dd><?= e(fmt_date($c['incident_date'], 'F j, Y')) ?></dd></div>
            <div><dt>Reported by</dt><dd><?= e((string) $c['reported_by_name']) ?> · <?= e(fmt_date($c['created_at'])) ?></dd></div>
            <div><dt>Incident</dt><dd class="wrap"><?= nl2br(e($c['incident'])) ?></dd></div>
            <div><dt>Policy / rule involved</dt><dd class="wrap"><?= $c['policy_violated'] ? nl2br(e($c['policy_violated'])) : '—' ?></dd></div>
            <?php if ($c['decision']): ?><div><dt>Decision</dt><dd class="wrap"><?= nl2br(e($c['decision'])) ?><br><span class="muted small"><?= $c['decision_date'] ? e(fmt_date($c['decision_date'])) : '' ?></span></dd></div>
              <div><dt>Corrective action</dt><dd><strong><?= e(ER_ACTIONS[$c['corrective_action']] ?? '—') ?></strong></dd></div><?php endif; ?>
          </dl>
        </section>
        <section class="panel"><h2>Timeline</h2>
          <ol class="er-timeline">
            <?php foreach ($events as $ev): ?>
              <li class="er-ev er-ev--<?= e($ev['event_type']) ?>">
                <div class="er-ev__head"><strong><?= e(ER_EVENTS[$ev['event_type']] ?? $ev['event_type']) ?></strong><span class="muted small"><?= e(fmt_date($ev['event_date'], 'M j, Y')) ?> · <?= e((string) $ev['by_name']) ?></span></div>
                <p class="wrap"><?= nl2br(e($ev['details'])) ?></p>
                <?php if ($ev['response_due_date']): ?><p class="small <?= $ev === $lastNte && $overdue ? 'neg' : 'muted' ?>">Response due <?= e(fmt_date($ev['response_due_date'])) ?></p><?php endif; ?>
                <?php if ($ev['document_path']): ?><a class="small" href="employee_relations.php?file=<?= (int) $ev['id'] ?>" target="_blank" rel="noopener"><?= icon('file-text') ?>Document</a><?php endif; ?>
              </li>
            <?php endforeach; ?>
          </ol>
        </section>
      </div>
      <div class="grid gap-5 content-start">
        <?php if ($manage && $c['status'] !== 'closed'): ?>
          <form method="post" action="employee_relations.php" enctype="multipart/form-data" class="panel emp-form" id="erEvent">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="event"><input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
            <h2>Add to the timeline</h2>
            <label class="field"><span class="field__label">Step</span><select class="input" name="event_type" id="erType"><?= ui_options(array_diff_key(ER_EVENTS, ['decision' => 1, 'incident_report' => 1]), $lastNte ? ($resp ? 'investigation_note' : 'employee_response') : 'nte') ?></select></label>
            <label class="field"><span class="field__label">Date</span><input class="input" type="date" name="event_date" value="<?= date('Y-m-d') ?>" required></label>
            <label class="field" id="erDue"><span class="field__label">Response due (NTE)</span><input class="input" type="date" name="response_due_date" value="<?= date('Y-m-d', strtotime('+5 day')) ?>"><span class="field__hint">At least 5 calendar days after the NTE is served.</span></label>
            <label class="field"><span class="field__label">Details</span><textarea class="input" name="details" rows="4" maxlength="8000" required></textarea></label>
            <label class="field"><span class="field__label">Document (PDF, JPG, PNG)</span><input class="input" type="file" name="doc[]" accept="application/pdf,image/jpeg,image/png"></label>
            <button class="btn btn--primary btn--sm" type="submit">Record</button>
          </form>
          <script>(() => { const t = document.getElementById("erType"), d = document.getElementById("erDue"); const f = () => { d.hidden = t.value !== "nte"; }; t.addEventListener("change", f); f(); })();</script>
          <form method="post" action="employee_relations.php" class="panel emp-form" id="erDecision">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="decision"><input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
            <h2>Decision</h2>
            <label class="field"><span class="field__label">Corrective action</span><select class="input" name="corrective_action"><?= ui_options(ER_ACTIONS, (string) ($c['corrective_action'] ?? ''), 'Select') ?></select></label>
            <label class="field"><span class="field__label">Decision date</span><input class="input" type="date" name="decision_date" value="<?= e($c['decision_date'] ?? date('Y-m-d')) ?>"></label>
            <label class="field"><span class="field__label">Decision and basis</span><textarea class="input" name="decision" rows="4" maxlength="8000"><?= e((string) $c['decision']) ?></textarea></label>
            <button class="btn btn--primary btn--sm" type="submit">Record decision</button>
          </form>
        <?php endif; ?>
        <?php if ($manage): ?>
          <form method="post" action="employee_relations.php" class="panel emp-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="status"><input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
            <h2>Status</h2><select class="input" name="status" aria-label="Status"><?= ui_options(array_map(fn ($s) => $s[0], ER_STATUS), $c['status']) ?></select>
            <button class="btn btn--ghost btn--sm mt-3" type="submit">Change status</button></form>
        <?php endif; ?>
        <section class="panel"><h2>Earlier cases of this employee <span class="count"><?= count($history) ?></span></h2>
          <?php if (!$history): ?><p class="muted small">None.</p><?php else: ?><ul class="line-list"><?php foreach ($history as $h): ?><li><a href="employee_relations.php?id=<?= (int) $h['id'] ?>"><?= e($h['case_no']) ?></a> <span class="muted small"><?= e(fmt_date($h['incident_date'])) ?> · <?= e(ER_STATUS[$h['status']][0] ?? $h['status']) ?><?= $h['corrective_action'] ? ' · ' . e(ER_ACTIONS[$h['corrective_action']] ?? '') : '' ?></span></li><?php endforeach; ?></ul><?php endif; ?>
        </section>
      </div>
    </div>
    <?php
    layout_end();
    exit;
}

// ------------------------------------------------------------------ new case
if (($_GET['action'] ?? '') === 'new' || $form) {
    if (!$manage) require_permission('er.manage');
    $v = $form ?? ['employee_id' => '', 'incident_date' => date('Y-m-d'), 'incident' => '', 'policy' => ''];
    layout_start('New case', 'er_new');
    ?>
    <div class="er-banner" role="note"><?= icon('shield') ?><span><strong>Confidential.</strong> The incident and all case details are stored encrypted and visible only to authorized HR and Management users.</span></div>
    <section class="page-head"><div><p class="crumbs"><a href="employee_relations.php">Employee relations</a> / New case</p><h1>Open a case</h1></div></section>
    <form method="post" action="employee_relations.php" enctype="multipart/form-data" class="emp-form" novalidate>
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="create">
      <fieldset class="panel form-section"><legend>Incident report</legend>
        <div class="form-grid">
          <label class="field"><span class="field__label">Employee</span><select class="input" name="employee_id"<?= ui_aria($err, 'employee_id') ?>><?= ui_options(hrx_emp_options(hrx_employees()), $v['employee_id'], 'Select the employee') ?></select><?= ui_err($err, 'employee_id') ?></label>
          <label class="field"><span class="field__label">Date of incident</span><input class="input" type="date" name="incident_date" max="<?= date('Y-m-d') ?>" value="<?= e($v['incident_date']) ?>"<?= ui_aria($err, 'incident_date') ?>><?= ui_err($err, 'incident_date') ?></label>
        </div>
        <label class="field"><span class="field__label">Incident</span><textarea class="input" name="incident" rows="6" maxlength="8000" placeholder="What happened, where, when, who was involved, witnesses."<?= ui_aria($err, 'incident') ?>><?= e($v['incident']) ?></textarea><?= ui_err($err, 'incident') ?></label>
        <label class="field"><span class="field__label">Policy / rule involved</span><textarea class="input" name="policy" rows="2" maxlength="2000" placeholder="e.g. Code of Conduct, Section 4.2 — Tardiness"><?= e($v['policy']) ?></textarea></label>
        <label class="field"><span class="field__label">Incident report (document)</span><input class="input" type="file" name="docs[]" accept="application/pdf,image/jpeg,image/png"<?= ui_aria($err, 'docs') ?>><?= ui_err($err, 'docs') ?></label>
      </fieldset>
      <div class="form-actions"><a class="btn btn--ghost" href="employee_relations.php">Cancel</a><button class="btn btn--primary" type="submit">Open case</button></div>
    </form>
    <?php
    layout_end();
    exit;
}

// ------------------------------------------------------------------ list
$status = isset(ER_STATUS[$_GET['status'] ?? '']) ? $_GET['status'] : '';
$w = [company_filter('c.company_id')]; $p = [];
if ($status) { $w[] = 'c.status = ?'; $p[] = $status; } elseif (empty($_GET['all'])) { $w[] = "c.status <> 'closed'"; }
$rows = db_rows('SELECT c.id, c.case_no, c.incident_date, c.status, c.corrective_action, c.created_at, e.first_name, e.last_name, e.employee_no, ou.name AS dept,
                        (SELECT MAX(ev.response_due_date) FROM disciplinary_case_events ev WHERE ev.case_id = c.id AND ev.event_type = \'nte\') AS nte_due,
                        (SELECT COUNT(*) FROM disciplinary_case_events ev WHERE ev.case_id = c.id AND ev.event_type = \'employee_response\') AS responses
                 FROM disciplinary_cases c JOIN employees e ON e.id = c.employee_id LEFT JOIN org_units ou ON ou.id = e.org_unit_id
                 WHERE ' . implode(' AND ', $w) . ' ORDER BY c.created_at DESC', $p);
$counts = [];
foreach (db_rows('SELECT status, COUNT(*) n FROM disciplinary_cases c WHERE ' . company_filter('c.company_id') . ' GROUP BY status') as $r) $counts[$r['status']] = (int) $r['n'];
audit(null, $uid, 'disciplinary_cases', 0, 'list_viewed', ['status' => $status]);
layout_start('Employee relations', 'er');
?>
<div class="er-banner" role="note"><?= icon('shield') ?><span><strong>Confidential.</strong> Disciplinary and employee-relations records. Access is limited to authorized HR and Management users and is logged.</span></div>
<section class="page-head"><div><h1>Employee relations</h1><p class="muted">Disciplinary cases with due process: incident report → Notice to Explain → employee response → investigation → decision.</p></div>
  <?php if ($manage): ?><div class="page-actions"><a class="btn btn--primary" href="employee_relations.php?action=new" data-no-icon><?= icon('plus') ?>Open a case</a></div><?php endif; ?></section>
<div class="kpis kpis--cards dl-kpis">
  <?php foreach (['reported', 'under_investigation', 'nte_issued', 'response_received', 'for_decision', 'resolved'] as $s): ?>
    <a class="kpi<?= in_array($s, ['nte_issued', 'for_decision'], true) ? ' kpi--warn' : '' ?>" href="employee_relations.php?status=<?= $s ?>"><span class="kpi__label"><?= e(ER_STATUS[$s][0]) ?></span><span class="kpi__value"><?= $counts[$s] ?? 0 ?></span></a>
  <?php endforeach; ?>
</div>
<section class="panel">
  <div class="panel__head"><h2><?= $status ? e(ER_STATUS[$status][0]) : (empty($_GET['all']) ? 'Open cases' : 'All cases') ?></h2>
    <form method="get" action="employee_relations.php" class="filters"><select class="input" name="status" aria-label="Status" onchange="this.form.submit()"><?= ui_options(array_map(fn ($s) => $s[0], ER_STATUS), $status, 'Open cases') ?></select>
      <a class="btn btn--ghost btn--sm" href="employee_relations.php?all=1">All, including closed</a></form></div>
  <?php if (!$rows): ?><p class="empty">No cases.</p><?php else: ?>
  <div class="table-wrap"><table class="data" data-datatable data-order='[[2,"desc"]]'>
    <thead><tr><th scope="col">Case no.</th><th scope="col">Employee</th><th scope="col">Incident date</th><th scope="col">NTE response</th><th scope="col">Corrective action</th><th scope="col">Status</th></tr></thead>
    <tbody><?php foreach ($rows as $r): $late = $r['nte_due'] && !(int) $r['responses'] && $r['nte_due'] < date('Y-m-d'); ?>
      <tr><td><a class="mono strong" href="employee_relations.php?id=<?= (int) $r['id'] ?>"><?= e($r['case_no']) ?></a></td>
        <td><span class="emp-name"><?= e($r['last_name'] . ', ' . $r['first_name']) ?></span><span class="emp-no"><?= e($r['employee_no'] . ($r['dept'] ? ' · ' . $r['dept'] : '')) ?></span></td>
        <td data-order="<?= e($r['incident_date']) ?>"><?= e(fmt_date($r['incident_date'])) ?></td>
        <td class="<?= $late ? 'neg' : '' ?>"><?= $r['nte_due'] ? ((int) $r['responses'] ? 'Received' : 'Due ' . e(fmt_date($r['nte_due'])) . ($late ? ' · overdue' : '')) : '—' ?></td>
        <td><?= $r['corrective_action'] ? e(ER_ACTIONS[$r['corrective_action']] ?? $r['corrective_action']) : '—' ?></td><td><?= hrx_chip(ER_STATUS, $r['status']) ?></td></tr>
    <?php endforeach; ?></tbody></table></div><?php endif; ?>
</section>
<?php layout_end();
