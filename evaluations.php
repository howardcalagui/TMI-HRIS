<?php
/**
 * evaluations.php — Probationary monitoring and evaluations (tables evaluations, evaluation_templates, evaluation_criteria, evaluation_scores).
 *   3rd month (probationary) · 5th month / regularization · quarterly (regular). Created automatically; reminders 30, 15, 7 days
 *   before, on the due date and weekly when overdue (ev_reminders).
 *   Form: a 1–5 score per criterion (Attendance, Work quality, Productivity, …), overall rating = weighted average, recommendation,
 *   strengths, training needs, development plan, comments.
 *   Workflow: 3rd month / quarterly — evaluator submits → employee acknowledges (Reviewed) → HR approves.
 *             5th month — evaluator (supervisor) submits → Department head → HR → Management (approval engine "regularization");
 *             on final approval the decision is applied (Regular / extended / non-regularization) and the employee is notified.
 *   (no params) monitoring dashboard · ?id=ID one evaluation · ?mine=1 own evaluations
 * Who: evaluations.manage (HR) · performance.review (supervisors / management: their team) · approvers in the chain · the employee.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/talent_lib.php';
require_once __DIR__ . '/includes/approvals.php';

$user = require_login();
ensure_permissions();
talent_schema();
evaluations_schedule();
ev_reminders();
$uid = (int) $user['id'];
$all = user_can('evaluations.manage');
$teamIds = (!$all && user_can('performance.review')) ? array_map('intval', team_employee_ids($user)) : [];
$me = my_employee_id();

function ev_find(int $id): ?array
{
    return db_row('SELECT v.*, e.first_name, e.last_name, e.employee_no, e.date_hired, e.employment_type, e.probation_end_date, e.org_unit_id, e.supervisor_id, ou.name AS dept, p.title AS position,
                          CONCAT(ev.first_name, CHAR(32), ev.last_name) AS evaluator, ua.name AS approved_by_name
                   FROM evaluations v JOIN employees e ON e.id = v.employee_id LEFT JOIN org_units ou ON ou.id = e.org_unit_id LEFT JOIN positions p ON p.id = e.position_id
                   LEFT JOIN employees ev ON ev.id = v.evaluator_id LEFT JOIN users ua ON ua.id = v.approved_by WHERE v.id = ? AND ' . company_filter('v.company_id'), [$id]);
}
function ev_can_edit(array $v, bool $all, array $teamIds, int $me): bool
{
    if ((int) $v['employee_id'] === $me) return false;      // nobody evaluates themselves
    return $all || in_array((int) $v['employee_id'], $teamIds, true) || ($me && (int) $v['evaluator_id'] === $me);
}
function ev_chip(string $s, string $type = ''): string
{
    $m = ['upcoming' => ['Upcoming', 'muted'], 'pending' => ['Pending', 'processing'], 'overdue' => ['Overdue', 'deleted'],
          'submitted' => [$type === 'probationary_5th' ? 'For approval' : 'Submitted', 'ready'], 'reviewed' => ['Reviewed', 'consent'], 'approved' => ['Approved', 'enrolled'], 'cancelled' => ['Cancelled', 'muted']];
    return hrx_chip($m, $s);
}
/** Probationary end: the recorded date, else 6 months after hiring (minus one day). */
function ev_prob_end(array $v): string
{
    return $v['probation_end_date'] ?: date('Y-m-d', strtotime($v['date_hired'] . ' +6 months -1 day'));
}

// ------------------------------------------------------------------ POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect('evaluations.php'); }
    $v = ev_find(post_id('id') ?? 0);
    if (!$v) { flash('bad', 'Evaluation not found.'); redirect('evaluations.php'); }
    $op = (string) ($_POST['op'] ?? '');
    $vid = (int) $v['id'];
    $back = 'evaluations.php?id=' . $vid;
    $isReg = $v['evaluation_type'] === 'probationary_5th';

    if ($op === 'ack') {
        $ackable = $isReg ? $v['status'] === 'approved' : $v['status'] === 'submitted';
        if ((int) $v['employee_id'] !== $me || !$ackable || $v['employee_acknowledged_at']) { flash('bad', 'Nothing to acknowledge.'); redirect('evaluations.php?mine=1'); }
        if ($isReg) db_exec('UPDATE evaluations SET employee_acknowledged_at = NOW() WHERE id = ?', [$vid]);
        else db_exec("UPDATE evaluations SET employee_acknowledged_at = NOW(), status = 'reviewed' WHERE id = ?", [$vid]);
        audit((int) $v['company_id'], $uid, 'evaluations', $vid, 'acknowledged', []);
        flash('ok', 'Thank you. Your acknowledgment was recorded.');
        redirect('evaluations.php?mine=1');
    }

    if ($op === 'decide' && $isReg) {
        $req = approval_for('regularization', $vid);
        if (!$req || $v['status'] !== 'submitted' || !approval_can_act($req, $user)) { flash('bad', 'This step is not yours to decide.'); redirect($back); }
        $dec = ($_POST['decision'] ?? '') === 'approve' ? 'approved' : 'rejected';
        $remarks = trim(limit_text((string) ($_POST['remarks'] ?? ''), 1000)) ?: null;
        if ($dec === 'rejected' && !$remarks) { flash('bad', 'Give the reason for returning it.'); redirect($back); }
        $eff = valid_date($_POST['effective_date'] ?? '') ?? date('Y-m-d', strtotime(ev_prob_end($v) . ' +1 day'));
        $status = approval_act((int) $req['id'], $user, $dec, $remarks);
        audit((int) $v['company_id'], $uid, 'evaluations', $vid, 'regularization_' . $dec, ['remarks' => $remarks]);
        if ($status === 'approved') {
            db_exec("UPDATE evaluations SET status = 'approved', approved_by = ?, approved_at = NOW(), decision_effective_date = ? WHERE id = ?", [$uid, $eff, $vid]);
            ev_apply_regularization($vid, $eff, $uid);
            flash('ok', 'Approved. The decision (' . (EVAL_RECOMMEND[$v['recommendation']] ?? '') . ') was applied effective ' . fmt_date($eff) . ' and the employee was notified.');
        } elseif ($status === 'rejected') {
            db_exec("UPDATE evaluations SET status = 'pending', return_remarks = ? WHERE id = ?", [$remarks, $vid]);
            if ($v['evaluator_id'] && ($u = user_of_employee((int) $v['evaluator_id']))) notify_user($u, (int) $v['company_id'], 'evaluation', 'Evaluation returned: ' . $v['first_name'] . ' ' . $v['last_name'], (string) $remarks, $back, 'ev_ret:' . $vid . ':' . time());
            flash('ok', 'Returned to the evaluator.');
        } else {
            flash('ok', 'Approved. It goes to the next step.');
        }
        redirect($back);
    }

    if ($op === 'hr_approve' && $all && !$isReg && in_array($v['status'], ['submitted', 'reviewed'], true)) {
        db_exec("UPDATE evaluations SET status = 'approved', approved_by = ?, approved_at = NOW() WHERE id = ?", [$uid, $vid]);
        audit((int) $v['company_id'], $uid, 'evaluations', $vid, 'approved', []);
        flash('ok', 'Evaluation approved.');
        redirect($back);
    }

    if (!ev_can_edit($v, $all, $teamIds, $me)) { flash('bad', 'You cannot evaluate this employee.'); redirect('evaluations.php'); }
    if (!in_array($v['status'], ['upcoming', 'pending', 'overdue'], true)) { flash('bad', 'This evaluation is no longer open for editing.'); redirect($back); }
    if ($op === 'cancel' && $all) {
        db_exec("UPDATE evaluations SET status = 'cancelled' WHERE id = ?", [$vid]);
        audit((int) $v['company_id'], $uid, 'evaluations', $vid, 'cancelled', []);
        flash('ok', 'Evaluation cancelled.');
        redirect('evaluations.php');
    }
    // Scores per criterion (1–5) → weighted overall rating
    $crit = ev_criteria((int) $v['template_id']);
    $scores = []; $sum = 0.0; $wsum = 0.0; $missing = 0;
    foreach ($crit as $c) {
        $s = (int) ($_POST['score'][$c['id']] ?? 0);
        $r = trim(limit_text((string) ($_POST['crit_remarks'][$c['id']] ?? ''), 500)) ?: null;
        if ($s < 1 || $s > 5) { $missing++; $s = null; }
        $scores[(int) $c['id']] = [$s, $r];
        if ($s) { $sum += $s * (float) $c['weight']; $wsum += (float) $c['weight']; }
    }
    $overall = $wsum > 0 ? round($sum / $wsum, 2) : null;
    $rec = (string) ($_POST['recommendation'] ?? '');
    $allowedRec = str_starts_with($v['evaluation_type'], 'probationary') ? ['regularize', 'extend', 'end_employment', 'continue'] : ['continue', 'promote', 'pip', 'end_employment'];
    if (!in_array($rec, $allowedRec, true)) $rec = '';
    $submit = $op === 'submit';
    if ($submit && ($missing || !$rec)) { flash('bad', 'Score every criterion (1–5) and choose the recommendation before submitting.'); redirect($back); }
    $txt = fn ($k) => trim(limit_text((string) ($_POST[$k] ?? ''), 4000)) ?: null;
    db()->begin_transaction();
    try {
        foreach ($scores as $cid => [$s, $r]) {
            if ($s === null) { db_exec('DELETE FROM evaluation_scores WHERE evaluation_id = ? AND criterion_id = ?', [$vid, $cid]); continue; }
            db_exec('INSERT INTO evaluation_scores (evaluation_id, criterion_id, score, remarks) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE score = VALUES(score), remarks = VALUES(remarks)', [$vid, $cid, $s, $r]);
        }
        $label = $overall !== null ? (PERF_RATINGS[(int) round($overall)] ?? null) : null;
        db_exec('UPDATE evaluations SET overall_rating = ?, rating_label = ?, recommendation = ?, strengths = ?, training_needs = ?, development_plan = ?, comments = ?, evaluator_id = COALESCE(evaluator_id, ?),
                 status = ?, submitted_at = IF(? = 1, NOW(), submitted_at), return_remarks = IF(? = 1, NULL, return_remarks) WHERE id = ?',
                [$overall, $label, $rec ?: null, $txt('strengths'), $txt('training_needs'), $txt('development_plan'), $txt('comments'), $me ?: null,
                 $submit ? 'submitted' : ($v['status'] === 'overdue' ? 'overdue' : 'pending'), (int) $submit, (int) $submit, $vid]);
        db()->commit();
    } catch (Throwable $ex) {
        db()->rollback();
        throw $ex;
    }
    audit((int) $v['company_id'], $uid, 'evaluations', $vid, $submit ? 'submitted' : 'draft', ['overall' => $overall, 'recommendation' => $rec]);
    if ($submit && $isReg) {
        $old = approval_for('regularization', $vid);
        if ($old && $old['status'] === 'pending') approval_cancel((int) $old['id'], 'Resubmitted');
        approval_start((int) $v['company_id'], 'regularization', $vid, $uid);
        $req = approval_for('regularization', $vid);
        if ($req && $req['status'] === 'approved') {                 // no approver configured at all: HR decides directly
            foreach (hr_user_ids((int) $v['company_id']) as $h) notify_user($h, (int) $v['company_id'], 'evaluation', 'Regularization decision needed: ' . $v['first_name'] . ' ' . $v['last_name'], 'No approver was found in the chain.', $back, 'ev_noappr:' . $vid);
        } elseif ($req && ($pa = approval_pending_action((int) $req['id']))) {
            $to = $pa['assigned_to'] !== null ? [(int) $pa['assigned_to']] : array_map('intval', array_column(db_rows('SELECT ur.user_id FROM user_roles ur JOIN users u ON u.id = ur.user_id WHERE ur.role_id = ? AND u.is_active = 1', [(int) $pa['role_id']]), 'user_id'));
            foreach ($to as $u) notify_user($u, (int) $v['company_id'], 'evaluation', 'Regularization for approval: ' . $v['first_name'] . ' ' . $v['last_name'], step_label($pa) . ' step.', $back, 'ev_step:' . $vid . ':' . (int) $pa['step_order']);
        }
        flash('ok', 'Submitted for approval: Department head → HR → Management.');
    } elseif ($submit) {
        if ($u = user_of_employee((int) $v['employee_id'])) notify_user($u, (int) $v['company_id'], 'evaluation', (EVAL_TYPES[$v['evaluation_type']] ?? 'Evaluation') . ' — please acknowledge', 'Your evaluation is ready.', 'evaluations.php?mine=1', 'ev_sub:' . $vid);
        flash('ok', 'Submitted. The employee was asked to acknowledge it.');
    } else {
        flash('ok', 'Draft saved.');
    }
    redirect($back);
}

// ------------------------------------------------------------------ one evaluation
if ($id = get_id('id')) {
    $v = ev_find($id);
    $own = $v && (int) $v['employee_id'] === $me;
    $isReg = $v && $v['evaluation_type'] === 'probationary_5th';
    $req = $isReg ? approval_for('regularization', (int) $v['id']) : null;
    $approver = $req && $v['status'] === 'submitted' && approval_can_act($req, $user);
    if (!$v || (!$own && !ev_can_edit($v, $all, $teamIds, $me) && !$approver && !($req && can_view_request('regularization', $v, $user, 'evaluations.manage')))) {
        flash('bad', 'Evaluation not found.'); redirect('evaluations.php' . ($me ? '?mine=1' : ''));
    }
    if ($own && !in_array($v['status'], $isReg ? ['approved'] : ['submitted', 'reviewed', 'approved'], true)) { flash('bad', 'Your evaluation is not ready yet.'); redirect('evaluations.php?mine=1'); }
    $edit = !$own && ev_can_edit($v, $all, $teamIds, $me) && in_array($v['status'], ['upcoming', 'pending', 'overdue'], true);
    $crit = ev_criteria((int) $v['template_id']);
    $sc = [];
    foreach (db_rows('SELECT * FROM evaluation_scores WHERE evaluation_id = ?', [(int) $v['id']]) as $s) $sc[(int) $s['criterion_id']] = $s;
    $kpi = $v['evaluation_type'] === 'quarterly' ? db_row('SELECT SUM(score * weight) / NULLIF(SUM(IF(score IS NULL, 0, weight)), 0) s FROM kpis WHERE employee_id = ? AND cycle = ?', [(int) $v['employee_id'], substr((string) $v['period_label'], 0, 4)]) : null;
    $recOpts = str_starts_with($v['evaluation_type'], 'probationary') ? array_intersect_key(EVAL_RECOMMEND, array_flip(['regularize', 'extend', 'end_employment', 'continue'])) : array_intersect_key(EVAL_RECOMMEND, array_flip(['continue', 'promote', 'pip', 'end_employment']));
    layout_start('Evaluation', $own ? 'my_evaluations' : 'evaluations');
    ?>
    <section class="page-head"><div><p class="crumbs"><a href="evaluations.php<?= $own ? '?mine=1' : '' ?>">Evaluations</a> / <?= e($v['last_name'] . ', ' . $v['first_name']) ?></p>
      <h1><?= e(EVAL_TYPES[$v['evaluation_type']] ?? $v['evaluation_type']) ?> <?= ev_chip($v['status'], $v['evaluation_type']) ?></h1>
      <p class="muted"><?= e($v['first_name'] . ' ' . $v['last_name']) ?> · <?= e($v['employee_no']) ?> · <?= e($v['position'] ?? '') ?> · <?= e($v['dept'] ?? '') ?> · hired <?= e(fmt_date($v['date_hired'])) ?>
        <?= str_starts_with($v['evaluation_type'], 'probationary') ? ' · probation ends ' . e(fmt_date(ev_prob_end($v))) : '' ?> · due <?= e(fmt_date($v['due_date'])) ?></p></div>
      <div class="page-actions"><button type="button" class="btn btn--ghost" onclick="window.print()" data-no-icon><?= icon('printer') ?>Print</button></div></section>
    <?php if ($v['return_remarks'] && $edit): ?><div class="note note--warn"><?= icon('alert-triangle') ?><span><strong>Returned:</strong> <?= e($v['return_remarks']) ?></span></div><?php endif; ?>

    <form method="post" action="evaluations.php" class="panel emp-form ev-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="id" value="<?= (int) $v['id'] ?>">
      <h2>Evaluation</h2>
      <div class="table-wrap"><table class="data ev-crit"><thead><tr><th scope="col">Criterion</th><th scope="col" class="num">Weight</th><th scope="col">Score (1 Poor – 5 Outstanding)</th><th scope="col">Remarks</th></tr></thead><tbody>
        <?php foreach ($crit as $c): $s = $sc[(int) $c['id']] ?? null; ?><tr><td class="emp-name"><?= e($c['name']) ?><?= $c['name'] === 'KPI achievement' && $kpi && $kpi['s'] !== null ? '<span class="emp-no">KPI score this year: ' . e(number_format((float) $kpi['s'], 1)) . '%</span>' : '' ?></td>
          <td class="num"><?= e(rtrim(rtrim(number_format((float) $c['weight'], 2), '0'), '.')) ?>%</td>
          <td><?php if ($edit): ?><div class="ev-scale" role="radiogroup" aria-label="<?= e($c['name']) ?>"><?php for ($i = 1; $i <= 5; $i++): ?><label><input type="radio" name="score[<?= (int) $c['id'] ?>]" value="<?= $i ?>"<?= $s && (int) $s['score'] === $i ? ' checked' : '' ?>><span><?= $i ?></span></label><?php endfor; ?></div>
              <?php else: ?><strong><?= $s ? (int) $s['score'] . ' · ' . e(PERF_RATINGS[(int) $s['score']] ?? '') : '—' ?></strong><?php endif; ?></td>
          <td><?php if ($edit): ?><input class="input" name="crit_remarks[<?= (int) $c['id'] ?>]" maxlength="500" value="<?= e((string) ($s['remarks'] ?? '')) ?>" aria-label="Remarks"><?php else: ?><?= e((string) ($s['remarks'] ?? '')) ?><?php endif; ?></td></tr>
        <?php endforeach; ?></tbody>
        <tfoot><tr><th scope="row" colspan="2">Overall rating (weighted)</th><td colspan="2"><strong id="evOverall"><?= $v['overall_rating'] !== null ? e(number_format((float) $v['overall_rating'], 2)) . ' · ' . e((string) $v['rating_label']) : '—' ?></strong></td></tr></tfoot></table></div>
      <?php if ($edit): ?>
        <label class="field"><span class="field__label">Recommendation</span><select class="input" name="recommendation"><?= ui_options($recOpts, (string) $v['recommendation'], 'Select') ?></select>
          <?php if ($isReg): ?><span class="field__hint">Goes to the Department head, HR and Management for approval. "Extend" only where lawful and agreed; "End employment" requires due process.</span><?php endif; ?></label>
        <?php foreach (['strengths' => 'Strengths', 'training_needs' => 'Training needs', 'development_plan' => 'Development plan', 'comments' => 'Comments'] as $k => $l): ?>
          <label class="field"><span class="field__label"><?= e($l) ?></span><textarea class="input" name="<?= $k ?>" rows="2" maxlength="4000"><?= e((string) $v[$k]) ?></textarea></label><?php endforeach; ?>
        <div class="form-actions"><?php if ($all): ?><button class="btn btn--ghost" type="submit" name="op" value="cancel" onclick="return confirm('Cancel this evaluation?')">Cancel evaluation</button><?php endif; ?>
          <button class="btn btn--ghost" type="submit" name="op" value="save">Save draft</button>
          <button class="btn btn--primary" type="submit" name="op" value="submit" data-no-icon><?= icon('send') ?><?= $isReg ? 'Submit for approval' : 'Submit to employee' ?></button></div>
      <?php else: ?>
        <dl class="facts">
          <div><dt>Recommendation</dt><dd><strong><?= e(EVAL_RECOMMEND[$v['recommendation']] ?? '—') ?></strong><?= $v['decision_effective_date'] ? ' · effective ' . e(fmt_date($v['decision_effective_date'])) : '' ?></dd></div>
          <?php foreach (['strengths' => 'Strengths', 'training_needs' => 'Training needs', 'development_plan' => 'Development plan', 'comments' => 'Comments'] as $k => $l): ?><div><dt><?= e($l) ?></dt><dd class="wrap"><?= $v[$k] ? nl2br(e($v[$k])) : '—' ?></dd></div><?php endforeach; ?>
          <div><dt>Evaluator</dt><dd><?= e((string) $v['evaluator']) ?><?= $v['submitted_at'] ? ' · submitted ' . e(fmt_date($v['submitted_at'])) : '' ?></dd></div>
          <div><dt>Approved</dt><dd><?= $v['approved_at'] ? e((string) $v['approved_by_name']) . ' · ' . e(fmt_date($v['approved_at'])) : '—' ?></dd></div>
          <div><dt>Acknowledged by the employee</dt><dd><?= $v['employee_acknowledged_at'] ? e(fmt_date($v['employee_acknowledged_at'], 'M j, Y g:i A')) : 'Not yet' ?></dd></div></dl>
      <?php endif; ?>
    </form>
    <?php if ($edit): ?><script>
      (() => { const w = <?= json_encode(array_map(fn ($c) => [(int) $c['id'], (float) $c['weight']], $crit)) ?>; const L = <?= json_encode(PERF_RATINGS) ?>;
        const f = document.querySelector(".ev-form"); f.addEventListener("change", () => { let s = 0, t = 0; for (const [id, wt] of w) { const r = f.querySelector(`input[name="score[${id}]"]:checked`); if (r) { s += r.value * wt; t += wt; } }
          document.getElementById("evOverall").textContent = t ? (s / t).toFixed(2) + " · " + (L[Math.round(s / t)] || "") : "—"; }); })();
    </script><?php endif; ?>

    <?php if ($isReg && $req): ?>
      <section class="panel"><h2>Approval</h2><p class="muted small">Supervisor → Department head → HR → Management</p>
        <?php render_trail(approval_trail((int) $req['id'])); ?>
        <?php if ($approver): ?>
          <form method="post" action="evaluations.php" class="emp-form mt-3"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="decide"><input type="hidden" name="id" value="<?= (int) $v['id'] ?>">
            <div class="form-grid"><label class="field"><span class="field__label">Effective date of the decision</span><input class="input" type="date" name="effective_date" value="<?= e(date('Y-m-d', strtotime(ev_prob_end($v) . ' +1 day'))) ?>"><span class="field__hint">Used when this is the final approval. Default: the day after the probation ends.</span></label>
              <label class="field"><span class="field__label">Remarks (required to return)</span><input class="input" name="remarks" maxlength="1000"></label></div>
            <div class="sa-decide__btns"><button class="btn btn--primary" type="submit" name="decision" value="approve" data-no-icon><?= icon('check') ?>Approve</button>
              <button class="btn btn--ghost" type="submit" name="decision" value="return">Return to evaluator</button></div></form>
        <?php endif; ?>
      </section>
    <?php endif; ?>
    <?php if ($all && !$isReg && in_array($v['status'], ['submitted', 'reviewed'], true)): ?>
      <section class="panel"><?= ui_post_button('evaluations.php', ['op' => 'hr_approve', 'id' => (int) $v['id']], 'Approve evaluation (HR)', 'btn btn--primary') ?></section>
    <?php endif; ?>
    <?php if ($own && !$v['employee_acknowledged_at'] && ($isReg ? $v['status'] === 'approved' : $v['status'] === 'submitted')): ?>
      <form method="post" action="evaluations.php" class="panel"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="ack"><input type="hidden" name="id" value="<?= (int) $v['id'] ?>">
        <button class="btn btn--primary" type="submit" data-no-icon><?= icon('check') ?>I acknowledge this evaluation</button></form>
    <?php endif;
    layout_end();
    exit;
}

// ------------------------------------------------------------------ mine
if (!empty($_GET['mine']) || (!$all && !$teamIds)) {
    $rows = $me ? db_rows("SELECT * FROM evaluations WHERE employee_id = ? AND (status IN ('reviewed','approved') OR (status = 'submitted' AND evaluation_type <> 'probationary_5th')) ORDER BY due_date DESC", [$me]) : [];
    layout_start('My evaluations', 'my_evaluations');
    ?>
    <section class="page-head"><div><h1>My evaluations</h1><p class="muted">Your probationary and periodic evaluations, with the development plan agreed with your supervisor.</p></div></section>
    <section class="panel"><?php if (!$rows): ?><p class="empty">No evaluations yet.</p><?php else: ?><ul class="line-list"><?php foreach ($rows as $r): ?>
      <li><a href="evaluations.php?id=<?= (int) $r['id'] ?>"><strong><?= e(EVAL_TYPES[$r['evaluation_type']] ?? '') ?></strong> · <?= e((string) $r['period_label']) ?></a> <?= ev_chip($r['status'], $r['evaluation_type']) ?>
        <br><span class="muted small">Rating <?= $r['overall_rating'] !== null ? e(number_format((float) $r['overall_rating'], 2)) . ' · ' . e((string) $r['rating_label']) : '—' ?><?= $r['development_plan'] ? ' · Development plan: ' . e(limit_text($r['development_plan'], 120)) : '' ?></span></li>
    <?php endforeach; ?></ul><?php endif; ?></section>
    <?php
    layout_end();
    exit;
}

// ------------------------------------------------------------------ monitoring dashboard
$w = [company_filter('v.company_id')]; $p = [];
if (!$all) { $w[] = 'v.employee_id IN (' . db_in(count($teamIds)) . ')'; $p = $teamIds; }
$show = in_array($_GET['show'] ?? '', ['done', 'probationary', 'quarterly'], true) ? $_GET['show'] : 'due';
if ($show === 'due') $w[] = "v.status IN ('upcoming','pending','overdue','submitted','reviewed')";
if ($show === 'probationary') $w[] = "v.evaluation_type LIKE 'probationary%'";
if ($show === 'quarterly') $w[] = "v.evaluation_type = 'quarterly'";
$rows = db_rows('SELECT v.*, e.first_name, e.last_name, e.employee_no, e.date_hired, e.probation_end_date, ou.name AS dept, CONCAT(ev.first_name, CHAR(32), ev.last_name) AS evaluator FROM evaluations v JOIN employees e ON e.id = v.employee_id
                 LEFT JOIN org_units ou ON ou.id = e.org_unit_id LEFT JOIN employees ev ON ev.id = v.evaluator_id WHERE ' . implode(' AND ', $w) . " ORDER BY FIELD(v.status,'overdue','pending','upcoming','submitted','reviewed','approved'), v.due_date", $p);
$cnt = array_fill_keys(['upcoming', 'pending', 'submitted', 'reviewed', 'approved', 'overdue'], 0);
foreach ($rows as $r) if (isset($cnt[$r['status']])) $cnt[$r['status']]++;
layout_start('Evaluations', 'evaluations');
?>
<section class="page-head"><div><h1>Evaluations</h1><p class="muted">Probationary monitoring (3rd month, 5th month / regularization) and quarterly evaluations of regular employees — created automatically, with reminders 30, 15 and 7 days before and on the due date.</p></div>
  <form method="get" action="evaluations.php" class="filters"><select class="input" name="show" aria-label="Show" onchange="this.form.submit()"><?= ui_options(['due' => 'Open (due and in progress)', 'probationary' => 'Probationary (all)', 'quarterly' => 'Quarterly (all)', 'done' => 'Everything'], $show) ?></select></form></section>
<div class="kpis kpis--cards dl-kpis">
  <?php foreach (['upcoming' => ['Upcoming', ''], 'pending' => ['Pending', 'kpi--warn'], 'submitted' => ['Submitted', 'kpi--info'], 'reviewed' => ['Reviewed', ''], 'approved' => ['Approved', 'kpi--violet'], 'overdue' => ['Overdue', 'kpi--bad']] as $k => [$l, $c]): ?>
    <div class="kpi <?= $c ?>"><span class="kpi__label"><?= e($l) ?></span><span class="kpi__value"><?= $cnt[$k] ?></span></div>
  <?php endforeach; ?>
</div>
<section class="panel"><?php if (!$rows): ?><p class="empty">No evaluations here.</p><?php else: ?><div class="table-wrap"><table class="data" data-datatable data-order='[]' data-page-length="50">
  <thead><tr><th scope="col">Employee</th><th scope="col">Evaluation</th><th scope="col">Date hired</th><th scope="col">Probation ends</th><th scope="col">Due</th><th scope="col" class="num">Days remaining</th><th scope="col">Supervisor</th><th scope="col">Rating</th><th scope="col">Recommendation</th><th scope="col">Status</th></tr></thead><tbody>
  <?php foreach ($rows as $r): $left = (int) floor((strtotime($r['due_date']) - strtotime(date('Y-m-d'))) / 86400); $open = in_array($r['status'], ['upcoming', 'pending', 'overdue'], true); ?>
    <tr><td><a class="emp-name" href="evaluations.php?id=<?= (int) $r['id'] ?>"><?= e($r['last_name'] . ', ' . $r['first_name']) ?></a><span class="emp-no"><?= e($r['employee_no'] . ($r['dept'] ? ' · ' . $r['dept'] : '')) ?></span></td>
      <td><?= e(EVAL_TYPES[$r['evaluation_type']] ?? '') ?><span class="emp-no"><?= e((string) $r['period_label']) ?></span></td>
      <td data-order="<?= e($r['date_hired']) ?>"><?= e(fmt_date($r['date_hired'])) ?></td>
      <td><?= str_starts_with($r['evaluation_type'], 'probationary') ? e(fmt_date(ev_prob_end($r))) : '—' ?></td>
      <td data-order="<?= e($r['due_date']) ?>" class="<?= $r['status'] === 'overdue' ? 'neg' : '' ?>"><?= e(fmt_date($r['due_date'])) ?></td>
      <td class="num <?= $open && $left < 0 ? 'neg' : ($open && $left <= 7 ? 'warn' : '') ?>" data-order="<?= $left ?>"><?= $open ? ($left < 0 ? 'overdue ' . -$left : $left) : '—' ?></td>
      <td><?= e($r['evaluator'] ?? 'HR') ?></td><td><?= $r['overall_rating'] !== null ? e(number_format((float) $r['overall_rating'], 2)) : '—' ?></td>
      <td><?= e(EVAL_RECOMMEND[$r['recommendation']] ?? '') ?></td><td><?= ev_chip($r['status'], $r['evaluation_type']) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
<?php layout_end();
