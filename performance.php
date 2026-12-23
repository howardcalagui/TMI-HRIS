<?php
/**
 * performance.php — Performance Management: KPI scorecards and the performance cycle.
 *   (no params)                 employees in scope with their KPIs, weighted score and review progress (&cycle=2026)
 *   ?employee=ID&cycle=2026     scorecard: KPI · target · actual · weight · score · remarks; reviews per phase
 *   ?employee=ID&review=PHASE   write a review (Goal setting, Q1, Mid-year, Q3, Year-end)
 *   ?mine=1                     the signed-in employee's scorecard and reviews, with acknowledgment
 * Who: performance.manage (HR: everyone) · performance.review (supervisors / management: their team) · the employee (own, read + acknowledge).
 * Score = achievement % (actual ÷ target, or target ÷ actual when lower is better), capped at 150; overall = weighted average.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/hrx_lib.php';

$user = require_login();
ensure_permissions();
hrx_schema();
$uid = (int) $user['id'];
$all = user_can('performance.manage');
$teamIds = (!$all && user_can('performance.review')) ? array_map('intval', team_employee_ids($user)) : [];
$me = my_employee_id();
$cycle = preg_match('/^\d{4}$/', (string) ($_GET['cycle'] ?? $_POST['cycle'] ?? '')) ? (string) ($_GET['cycle'] ?? $_POST['cycle']) : date('Y');

/** May the user review (edit) this employee? Never themselves. */
function pf_can_review(int $employeeId, bool $all, array $teamIds, int $me): bool
{
    if ($employeeId === $me) return false;
    return $all || in_array($employeeId, $teamIds, true);
}

function pf_score(array $k): ?float
{
    if ($k['actual'] === null || $k['target'] === null || (float) $k['target'] == 0.0) return null;
    $a = (float) $k['actual']; $t = (float) $k['target'];
    $s = ($k['direction'] ?? 'higher') === 'lower' ? ($a > 0 ? $t / $a * 100 : 150) : $a / $t * 100;
    return round(max(0, min(150, $s)), 2);
}

function pf_kpis(int $employeeId, string $cycle): array
{
    return db_rows('SELECT * FROM kpis WHERE employee_id = ? AND cycle = ? ORDER BY weight DESC, id', [$employeeId, $cycle]);
}

/** [weighted score or null, total weight] */
function pf_total(array $kpis): array
{
    $w = 0.0; $sum = 0.0; $sw = 0.0;
    foreach ($kpis as $k) { $w += (float) $k['weight']; if ($k['score'] !== null) { $sum += (float) $k['score'] * (float) $k['weight']; $sw += (float) $k['weight']; } }
    return [$sw > 0 ? round($sum / $sw, 2) : null, round($w, 2)];
}

function pf_reviews(int $employeeId, string $cycle): array
{
    $out = [];
    foreach (db_rows('SELECT r.*, u.name AS reviewer_name FROM performance_reviews r LEFT JOIN users u ON u.id = r.reviewer_id WHERE r.employee_id = ? AND r.cycle = ?', [$employeeId, $cycle]) as $r) $out[$r['phase']] = $r;
    return $out;
}

function pf_phase_chip(?array $r): string
{
    if (!$r) return '<span class="chip chip--muted chip--xs">Not started</span>';
    return match ($r['status']) {
        'acknowledged' => '<span class="chip chip--enrolled chip--xs">Acknowledged</span>',
        'submitted' => '<span class="chip chip--processing chip--xs">Waiting for employee</span>',
        default => '<span class="chip chip--consent chip--xs">Draft</span>',
    };
}

// ------------------------------------------------------------------ POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect('performance.php'); }
    $op = (string) ($_POST['op'] ?? '');
    $eid = post_id('employee_id') ?? 0;
    $emp = hrx_employee($eid);
    if (!$emp) { flash('bad', 'Employee not found.'); redirect('performance.php'); }
    $back = 'performance.php?employee=' . $eid . '&cycle=' . $cycle;

    if ($op === 'ack_review') {
        if ($eid !== $me) { flash('bad', 'Only the employee can acknowledge.'); redirect('performance.php?mine=1'); }
        $phase = (string) ($_POST['phase'] ?? '');
        $r = db_row("SELECT * FROM performance_reviews WHERE employee_id = ? AND cycle = ? AND phase = ? AND status = 'submitted'", [$eid, $cycle, $phase]);
        if ($r) {
            $c = trim(limit_text((string) ($_POST['employee_comments'] ?? ''), 2000)) ?: null;
            db_exec("UPDATE performance_reviews SET status = 'acknowledged', acknowledged_at = NOW(), employee_comments = ? WHERE id = ?", [$c, (int) $r['id']]);
            if ($phase === 'goal_setting') db_exec('UPDATE kpis SET employee_acknowledged_at = NOW() WHERE employee_id = ? AND cycle = ?', [$eid, $cycle]);
            audit((int) $emp['company_id'], $uid, 'performance_reviews', (int) $r['id'], 'acknowledged', ['phase' => $phase]);
            if ($r['reviewer_id']) notify_user((int) $r['reviewer_id'], (int) $emp['company_id'], 'performance', 'Acknowledged: ' . (PERF_PHASES[$phase] ?? $phase), $emp['first_name'] . ' ' . $emp['last_name'] . ' acknowledged it.', $back, 'pf_ack:' . (int) $r['id']);
            flash('ok', 'Thank you. Your acknowledgment was recorded.');
        }
        redirect('performance.php?mine=1&cycle=' . $cycle);
    }

    if (!pf_can_review($eid, $all, $teamIds, $me)) { flash('bad', 'You cannot change this employee\'s performance records.'); redirect('performance.php'); }

    if ($op === 'kpi_save') {
        $kid = post_id('kpi_id');
        if ($kid && !db_row('SELECT 1 FROM kpis WHERE id = ? AND employee_id = ?', [$kid, $eid])) { flash('bad', 'KPI not found.'); redirect($back); }
        $name = post_str('name', 200);
        $unit = post_str('unit', 30);
        $dir = ($_POST['direction'] ?? 'higher') === 'lower' ? 'lower' : 'higher';
        $num = function (string $k): array { $v = trim(str_replace(',', '', (string) ($_POST[$k] ?? ''))); if ($v === '') return [null, null]; return is_numeric($v) && abs((float) $v) < 1e12 ? [round((float) $v, 2), null] : [null, 'bad']; };
        [$target, $e1] = $num('target'); [$actual, $e2] = $num('actual'); [$weight, $e3] = $num('weight');
        $remarks = trim(limit_text((string) ($_POST['remarks'] ?? ''), 1000)) ?: null;
        if ($name === '' || $e1 || $e2 || $e3 || $weight === null || $weight < 0 || $weight > 100) { flash('bad', 'Enter the KPI name, numbers for target / actual, and a weight between 0 and 100.'); redirect($back . ($kid ? '&edit=' . $kid : '') . '#kpiForm'); }
        $others = (float) db_value('SELECT COALESCE(SUM(weight), 0) FROM kpis WHERE employee_id = ? AND cycle = ? AND id <> ?', [$eid, $cycle, $kid ?? 0]);
        if ($others + $weight > 100.001) { flash('bad', 'The weights would total ' . rtrim(rtrim(number_format($others + $weight, 2), '0'), '.') . '%. The total may not exceed 100%.'); redirect($back . ($kid ? '&edit=' . $kid : '') . '#kpiForm'); }
        $score = pf_score(['actual' => $actual, 'target' => $target, 'direction' => $dir]);
        if ($kid) {
            $old = db_row('SELECT name, target, weight, direction FROM kpis WHERE id = ?', [$kid]);
            $goalChanged = $old['name'] !== $name || (float) $old['target'] !== (float) $target || (float) $old['weight'] !== (float) $weight || $old['direction'] !== $dir;
            db_exec('UPDATE kpis SET name = ?, target = ?, actual = ?, unit = ?, weight = ?, score = ?, remarks = ?, direction = ?' . ($goalChanged ? ', employee_acknowledged_at = NULL' : '') . ' WHERE id = ?',
                    [$name, $target, $actual, $unit ?: null, $weight, $score, $remarks, $dir, $kid]);
        } else {
            db_exec('INSERT INTO kpis (company_id, employee_id, cycle, name, target, actual, unit, weight, score, remarks, direction, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [(int) $emp['company_id'], $eid, $cycle, $name, $target, $actual, $unit ?: null, $weight, $score, $remarks, $dir, $uid]);
            $kid = (int) db()->insert_id;
        }
        audit((int) $emp['company_id'], $uid, 'kpis', $kid, 'saved', ['cycle' => $cycle, 'name' => $name, 'target' => $target, 'actual' => $actual, 'weight' => $weight]);
        flash('ok', 'KPI saved.');
        redirect($back);
    }
    if ($op === 'kpi_delete') {
        $kid = post_id('kpi_id') ?? 0;
        if (db_exec('DELETE FROM kpis WHERE id = ? AND employee_id = ?', [$kid, $eid])) audit((int) $emp['company_id'], $uid, 'kpis', $kid, 'deleted', []);
        flash('ok', 'KPI removed.');
        redirect($back);
    }
    if ($op === 'review_save' || $op === 'review_submit') {
        $phase = (string) ($_POST['phase'] ?? '');
        if (!isset(PERF_PHASES[$phase])) redirect($back);
        $existing = db_row('SELECT * FROM performance_reviews WHERE employee_id = ? AND cycle = ? AND phase = ?', [$eid, $cycle, $phase]);
        if ($existing && $existing['status'] === 'acknowledged') { flash('bad', 'This review was already acknowledged and can no longer change.'); redirect($back); }
        $kpis = pf_kpis($eid, $cycle);
        [$score, $weight] = pf_total($kpis);
        if ($op === 'review_submit' && $phase === 'goal_setting' && (abs($weight - 100) > 0.01 || !$kpis)) { flash('bad', 'Goals can be submitted when the KPI weights total 100% (now ' . $weight . '%).'); redirect($back); }
        $rating = (int) ($_POST['rating'] ?? 0);
        $rating = isset(PERF_RATINGS[$rating]) ? $rating : null;
        if ($op === 'review_submit' && $phase !== 'goal_setting' && !$rating) { flash('bad', 'Choose the overall rating before submitting.'); redirect('performance.php?employee=' . $eid . '&cycle=' . $cycle . '&review=' . $phase); }
        $date = valid_date($_POST['review_date'] ?? '') ?? date('Y-m-d');
        $txt = fn ($k) => trim(limit_text((string) ($_POST[$k] ?? ''), 4000)) ?: null;
        $snap = json_encode(array_map(fn ($k) => ['name' => $k['name'], 'target' => $k['target'], 'actual' => $k['actual'], 'unit' => $k['unit'], 'weight' => $k['weight'], 'score' => $k['score']], $kpis));
        $status = $op === 'review_submit' ? 'submitted' : 'draft';
        if ($existing) {
            db_exec('UPDATE performance_reviews SET reviewer_id = ?, review_date = ?, kpi_score = ?, rating = ?, kpi_snapshot = ?, strengths = ?, improvements = ?, comments = ?, status = ?,
                     submitted_at = IF(? = \'submitted\', NOW(), submitted_at) WHERE id = ?',
                    [$uid, $date, $score, $rating, $snap, $txt('strengths'), $txt('improvements'), $txt('comments'), $status, $status, (int) $existing['id']]);
            $rid = (int) $existing['id'];
        } else {
            db_exec('INSERT INTO performance_reviews (company_id, employee_id, cycle, phase, reviewer_id, review_date, kpi_score, rating, kpi_snapshot, strengths, improvements, comments, status, submitted_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, IF(? = \'submitted\', NOW(), NULL))',
                    [(int) $emp['company_id'], $eid, $cycle, $phase, $uid, $date, $score, $rating, $snap, $txt('strengths'), $txt('improvements'), $txt('comments'), $status, $status]);
            $rid = (int) db()->insert_id;
        }
        audit((int) $emp['company_id'], $uid, 'performance_reviews', $rid, $status, ['phase' => $phase, 'cycle' => $cycle, 'kpi_score' => $score, 'rating' => $rating]);
        if ($status === 'submitted' && ($u = user_of_employee($eid))) {
            notify_user($u, (int) $emp['company_id'], 'performance', (PERF_PHASES[$phase] ?? $phase) . ' ' . $cycle . ' — please acknowledge',
                        $phase === 'goal_setting' ? 'Your KPIs for ' . $cycle . ' are set. Read and acknowledge them.' : 'Your review is ready. Read it and acknowledge.', 'performance.php?mine=1&cycle=' . $cycle, 'pf_sub:' . $rid . ':' . time());
        }
        flash('ok', $status === 'submitted' ? 'Submitted. The employee was asked to acknowledge it.' : 'Draft saved.');
        redirect($back);
    }
    redirect($back);
}

// ------------------------------------------------------------------ scorecard (one employee, or mine)
$mine = !empty($_GET['mine']);
$eid = $mine ? $me : (int) ($_GET['employee'] ?? 0);
if ($eid) {
    $emp = hrx_employee($eid);
    $canReview = $emp && pf_can_review($eid, $all, $teamIds, $me);
    if (!$emp || (!$canReview && $eid !== $me)) { flash('bad', 'Employee not found.'); redirect($mine ? home_page() : 'performance.php'); }
    $kpis = pf_kpis($eid, $cycle);
    [$total, $weight] = pf_total($kpis);
    $reviews = pf_reviews($eid, $cycle);
    $q = fn (array $o = []) => 'performance.php?' . http_build_query(array_merge($mine ? ['mine' => 1] : ['employee' => $eid], ['cycle' => $cycle], $o));
    $phase = (string) ($_GET['review'] ?? '');
    layout_start(($mine ? 'My performance' : 'Performance · ' . $emp['first_name'] . ' ' . $emp['last_name']), $mine ? 'my_performance' : 'performance');
    ?>
    <section class="page-head"><div>
      <?php if (!$mine): ?><p class="crumbs"><a href="performance.php?cycle=<?= e($cycle) ?>">Performance</a> / <?= e($emp['last_name'] . ', ' . $emp['first_name']) ?></p><?php endif; ?>
      <h1><?= $mine ? 'My performance' : e($emp['first_name'] . ' ' . $emp['last_name']) ?> · <?= e($cycle) ?></h1>
      <p class="muted"><?= e($emp['employee_no']) ?> · <?= e($emp['position'] ?? 'No position') ?> · <?= e($emp['dept'] ?? 'No department') ?></p></div>
      <div class="page-actions">
        <form method="get" action="performance.php" class="filters"><?php if ($mine): ?><input type="hidden" name="mine" value="1"><?php else: ?><input type="hidden" name="employee" value="<?= $eid ?>"><?php endif; ?>
          <select class="input" name="cycle" aria-label="Cycle" onchange="this.form.submit()"><?php for ($y = (int) date('Y') + 1; $y >= (int) date('Y') - 4; $y--): ?><option value="<?= $y ?>"<?= (string) $y === $cycle ? ' selected' : '' ?>><?= $y ?></option><?php endfor; ?></select></form>
        <button type="button" class="btn btn--ghost" onclick="window.print()" data-no-icon><?= icon('printer') ?>Print</button></div>
    </section>

    <?php if ($phase && isset(PERF_PHASES[$phase]) && $canReview):
        $r = $reviews[$phase] ?? null;
        $locked = $r && $r['status'] === 'acknowledged'; ?>
      <form method="post" action="performance.php" class="emp-form panel pf-review">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="employee_id" value="<?= $eid ?>"><input type="hidden" name="cycle" value="<?= e($cycle) ?>"><input type="hidden" name="phase" value="<?= e($phase) ?>">
        <div class="panel__head"><h2><?= e(PERF_PHASES[$phase]) ?></h2><?= pf_phase_chip($r) ?></div>
        <p class="muted small">KPI score now: <strong><?= $total !== null ? e(number_format($total, 1)) . '%' : '—' ?></strong> (weights <?= e((string) $weight) ?>%). A snapshot of the KPIs is saved with the review.</p>
        <div class="form-grid">
          <label class="field"><span class="field__label">Review date</span><input class="input" type="date" name="review_date" value="<?= e($r['review_date'] ?? date('Y-m-d')) ?>"></label>
          <?php if ($phase !== 'goal_setting'): ?><label class="field"><span class="field__label">Overall rating</span><select class="input" name="rating"><?php $ro = []; foreach (PERF_RATINGS as $rk => $rv) $ro[$rk] = "$rk · $rv"; ?><?= ui_options($ro, (string) ($r['rating'] ?? ''), 'Select') ?></select></label><?php endif; ?>
        </div>
        <?php foreach (($phase === 'goal_setting' ? ['comments' => 'Notes on the goals'] : ['strengths' => 'Strengths', 'improvements' => 'Areas for improvement', 'comments' => 'Comments and agreed actions']) as $k => $l): ?>
          <label class="field"><span class="field__label"><?= e($l) ?></span><textarea class="input" name="<?= $k ?>" rows="3" maxlength="4000"<?= $locked ? ' disabled' : '' ?>><?= e((string) ($r[$k] ?? '')) ?></textarea></label>
        <?php endforeach; ?>
        <div class="form-actions"><a class="btn btn--ghost" href="<?= e($q()) ?>">Back</a>
          <?php if (!$locked): ?><button class="btn btn--ghost" type="submit" name="op" value="review_save">Save draft</button>
            <button class="btn btn--primary" type="submit" name="op" value="review_submit" data-no-icon><?= icon('send') ?>Submit to employee</button><?php endif; ?></div>
      </form>
    <?php else: ?>

    <div class="kpis kpis--cards">
      <div class="kpi kpi--info"><span class="kpi__label">Weighted KPI score</span><span class="kpi__value"><?= $total !== null ? e(number_format($total, 1)) . '%' : '—' ?></span></div>
      <div class="kpi<?= abs($weight - 100) > 0.01 ? ' kpi--warn' : '' ?>"><span class="kpi__label">Total weight</span><span class="kpi__value"><?= e(rtrim(rtrim(number_format($weight, 2), '0'), '.')) ?>%</span></div>
      <div class="kpi"><span class="kpi__label">KPIs</span><span class="kpi__value"><?= count($kpis) ?></span></div>
      <?php $yr = $reviews['year_end'] ?? null; ?><div class="kpi kpi--violet"><span class="kpi__label">Year-end rating</span><span class="kpi__value"><?= $yr && $yr['rating'] ? (int) $yr['rating'] . ' · ' . e(PERF_RATINGS[(int) $yr['rating']]) : '—' ?></span></div>
    </div>

    <section class="panel">
      <div class="panel__head"><h2>KPI scorecard</h2><?php if (abs($weight - 100) > 0.01 && $kpis): ?><span class="chip chip--consent">Weights must total 100%</span><?php endif; ?></div>
      <?php if (!$kpis): ?><p class="empty">No KPIs for <?= e($cycle) ?> yet.<?= $canReview ? ' Add them below (Goal setting).' : '' ?></p><?php else: ?>
      <div class="table-wrap"><table class="data pf-table">
        <thead><tr><th scope="col">KPI</th><th scope="col" class="num">Target</th><th scope="col" class="num">Actual</th><th scope="col" class="num">Weight</th><th scope="col" class="num">Score</th><th scope="col" class="num">Weighted</th><th scope="col">Remarks</th><?php if ($canReview): ?><th scope="col"><span class="visually-hidden">Actions</span></th><?php endif; ?></tr></thead>
        <tbody><?php foreach ($kpis as $k): $s = $k['score'] !== null ? (float) $k['score'] : null; ?>
          <tr><td><span class="emp-name"><?= e($k['name']) ?></span><span class="emp-no"><?= $k['direction'] === 'lower' ? 'Lower is better' : 'Higher is better' ?><?= $k['employee_acknowledged_at'] ? ' · acknowledged' : '' ?></span></td>
            <td class="num"><?= $k['target'] !== null ? e(rtrim(rtrim(number_format((float) $k['target'], 2), '0'), '.')) . ' ' . e((string) $k['unit']) : '—' ?></td>
            <td class="num"><?= $k['actual'] !== null ? e(rtrim(rtrim(number_format((float) $k['actual'], 2), '0'), '.')) . ' ' . e((string) $k['unit']) : '—' ?></td>
            <td class="num"><?= e(rtrim(rtrim(number_format((float) $k['weight'], 2), '0'), '.')) ?>%</td>
            <td class="num"><?php if ($s !== null): ?><span class="pf-score pf-score--<?= $s >= 100 ? 'ok' : ($s >= 80 ? 'mid' : 'low') ?>"><?= e(number_format($s, 1)) ?>%</span><?php else: ?>—<?php endif; ?></td>
            <td class="num"><?= $s !== null ? e(number_format($s * (float) $k['weight'] / 100, 2)) : '—' ?></td>
            <td class="small"><?= e((string) $k['remarks']) ?></td>
            <?php if ($canReview): ?><td class="actions"><a class="btn btn--ghost btn--sm" href="<?= e($q(['edit' => (int) $k['id']])) ?>#kpiForm">Edit</a>
              <?= ui_post_button('performance.php', ['op' => 'kpi_delete', 'employee_id' => $eid, 'cycle' => $cycle, 'kpi_id' => (int) $k['id']], 'Delete', 'btn btn--ghost btn--sm', 'Remove this KPI?') ?></td><?php endif; ?></tr>
        <?php endforeach; ?></tbody>
        <tfoot><tr><th scope="row" colspan="3">Total</th><td class="num"><?= e(rtrim(rtrim(number_format($weight, 2), '0'), '.')) ?>%</td><td></td><td class="num strong"><?= $total !== null ? e(number_format($total, 2)) : '—' ?></td><td colspan="<?= $canReview ? 2 : 1 ?>"></td></tr></tfoot>
      </table></div><?php endif; ?>

      <?php if ($canReview):
          $edit = ($ek = get_id('edit')) ? db_row('SELECT * FROM kpis WHERE id = ? AND employee_id = ?', [$ek, $eid]) : null;
          $kv = $edit ?? ['name' => '', 'target' => '', 'actual' => '', 'unit' => '', 'weight' => max(0, 100 - $weight), 'remarks' => '', 'direction' => 'higher']; ?>
        <form method="post" action="performance.php" class="emp-form pf-kpi-form" id="kpiForm" novalidate>
          <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="kpi_save"><input type="hidden" name="employee_id" value="<?= $eid ?>"><input type="hidden" name="cycle" value="<?= e($cycle) ?>">
          <?php if ($edit): ?><input type="hidden" name="kpi_id" value="<?= (int) $edit['id'] ?>"><?php endif; ?>
          <h3><?= $edit ? 'Edit KPI' : 'Add a KPI' ?></h3>
          <div class="form-grid form-grid--4">
            <label class="field field--wide"><span class="field__label">KPI</span><input class="input" name="name" maxlength="200" required value="<?= e((string) $kv['name']) ?>" placeholder="e.g. Customer satisfaction score"></label>
            <label class="field"><span class="field__label">Target</span><input class="input" name="target" inputmode="decimal" value="<?= e((string) $kv['target']) ?>"></label>
            <label class="field"><span class="field__label">Actual</span><input class="input" name="actual" inputmode="decimal" value="<?= e((string) $kv['actual']) ?>"></label>
            <label class="field"><span class="field__label">Unit</span><input class="input" name="unit" maxlength="30" value="<?= e((string) $kv['unit']) ?>" placeholder="%, ₱, pcs"></label>
            <label class="field"><span class="field__label">Weight (%)</span><input class="input" name="weight" inputmode="decimal" value="<?= e((string) $kv['weight']) ?>"></label>
            <label class="field"><span class="field__label">Direction</span><select class="input" name="direction"><?= ui_options(['higher' => 'Higher is better', 'lower' => 'Lower is better'], $kv['direction']) ?></select></label>
            <label class="field field--wide"><span class="field__label">Remarks</span><input class="input" name="remarks" maxlength="1000" value="<?= e((string) $kv['remarks']) ?>"></label>
          </div>
          <div class="form-actions"><?php if ($edit): ?><a class="btn btn--ghost" href="<?= e($q()) ?>">Cancel</a><?php endif; ?><button class="btn btn--primary btn--sm" type="submit">Save KPI</button></div>
        </form>
      <?php endif; ?>
    </section>

    <section class="panel">
      <h2>Performance cycle <?= e($cycle) ?></h2>
      <ol class="pf-cycle">
        <?php foreach (PERF_PHASES as $ph => $label): $r = $reviews[$ph] ?? null; $visible = $r && ($canReview || in_array($r['status'], ['submitted', 'acknowledged'], true)); ?>
          <li class="pf-phase<?= $r ? ' is-' . e($r['status']) : '' ?>">
            <div class="pf-phase__head"><strong><?= e($label) ?></strong><?= $visible || $canReview ? pf_phase_chip($r) : pf_phase_chip(null) ?></div>
            <?php if ($visible): ?>
              <p class="small muted"><?= $r['review_date'] ? e(fmt_date($r['review_date'])) : '' ?><?= $r['reviewer_name'] ? ' · ' . e($r['reviewer_name']) : '' ?><?= $r['kpi_score'] !== null ? ' · KPI ' . e(number_format((float) $r['kpi_score'], 1)) . '%' : '' ?><?= $r['rating'] ? ' · rating ' . (int) $r['rating'] . ' (' . e(PERF_RATINGS[(int) $r['rating']]) . ')' : '' ?></p>
              <?php foreach (['strengths' => 'Strengths', 'improvements' => 'Improvement', 'comments' => 'Comments', 'employee_comments' => 'Employee comments'] as $k => $l): if (!$r[$k]) continue; ?>
                <p class="small"><strong><?= e($l) ?>:</strong> <?= nl2br(e($r[$k])) ?></p>
              <?php endforeach; ?>
              <?php if ($mine && $r['status'] === 'submitted'): ?>
                <form method="post" action="performance.php" class="pf-ack"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="ack_review">
                  <input type="hidden" name="employee_id" value="<?= $eid ?>"><input type="hidden" name="cycle" value="<?= e($cycle) ?>"><input type="hidden" name="phase" value="<?= e($ph) ?>">
                  <label class="field"><span class="field__label">Your comments (optional)</span><textarea class="input" name="employee_comments" rows="2" maxlength="2000"></textarea></label>
                  <button class="btn btn--primary btn--sm" type="submit" data-no-icon><?= icon('check') ?>I acknowledge this <?= $ph === 'goal_setting' ? 'goal setting' : 'review' ?></button></form>
              <?php endif; ?>
            <?php endif; ?>
            <?php if ($canReview && (!$r || $r['status'] !== 'acknowledged')): ?><a class="btn btn--ghost btn--sm" href="<?= e($q(['review' => $ph])) ?>"><?= $r ? 'Edit' : 'Start' ?></a><?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ol>
    </section>
    <?php endif;
    layout_end();
    exit;
}

// ------------------------------------------------------------------ list
if (!$all && !$teamIds) {
    if ($me) redirect('performance.php?mine=1');
    require_permission('performance.manage');
}
$emps = hrx_employees($all ? null : $teamIds);
$ids = array_map(fn ($e) => (int) $e['id'], $emps);
$sum = [];
if ($ids) {
    foreach (db_rows('SELECT employee_id, COUNT(*) n, SUM(weight) w, SUM(score * weight) / NULLIF(SUM(IF(score IS NULL, 0, weight)), 0) s FROM kpis WHERE cycle = ? AND employee_id IN (' . db_in(count($ids)) . ') GROUP BY employee_id',
                     array_merge([$cycle], $ids)) as $r) $sum[(int) $r['employee_id']] = $r;
    foreach (db_rows('SELECT employee_id, phase, status, rating FROM performance_reviews WHERE cycle = ? AND employee_id IN (' . db_in(count($ids)) . ')', array_merge([$cycle], $ids)) as $r) $sum[(int) $r['employee_id']]['rev'][$r['phase']] = $r;
}
layout_start('Performance', 'performance');
?>
<section class="page-head"><div><h1>Performance · <?= e($cycle) ?></h1><p class="muted"><?= $all ? 'Every employee' : 'Your team' ?>: KPIs, weighted scores and the review cycle (goal setting → Q1 → mid-year → Q3 → year-end).</p></div>
  <form method="get" action="performance.php" class="filters"><select class="input" name="cycle" aria-label="Cycle" onchange="this.form.submit()"><?php for ($y = (int) date('Y') + 1; $y >= (int) date('Y') - 4; $y--): ?><option value="<?= $y ?>"<?= (string) $y === $cycle ? ' selected' : '' ?>><?= $y ?></option><?php endfor; ?></select></form></section>
<section class="panel">
  <?php if (!$emps): ?><p class="empty">No employees in scope.</p><?php else: ?>
  <div class="table-wrap"><table class="data" data-datatable data-page-length="25">
    <thead><tr><th scope="col">Employee</th><th scope="col">Position · department</th><th scope="col" class="num">KPIs</th><th scope="col" class="num">Weight</th><th scope="col" class="num">Score</th>
      <?php foreach (PERF_PHASES as $ph => $l): ?><th scope="col" class="no-sort"><?= e(['goal_setting' => 'Goals', 'q1' => 'Q1', 'mid_year' => 'Mid', 'q3' => 'Q3', 'year_end' => 'Year-end'][$ph]) ?></th><?php endforeach; ?></tr></thead>
    <tbody><?php foreach ($emps as $e): $s = $sum[(int) $e['id']] ?? []; ?>
      <tr><td><a class="emp-name" href="performance.php?employee=<?= (int) $e['id'] ?>&amp;cycle=<?= e($cycle) ?>"><?= e($e['last_name'] . ', ' . $e['first_name']) ?></a><span class="emp-no"><?= e($e['employee_no']) ?></span></td>
        <td class="small"><?= e(trim(($e['position'] ?? '—') . ' · ' . ($e['dept'] ?? '—'))) ?></td>
        <td class="num"><?= (int) ($s['n'] ?? 0) ?></td>
        <td class="num<?= isset($s['w']) && abs((float) $s['w'] - 100) > 0.01 ? ' neg' : '' ?>"><?= isset($s['w']) ? e(rtrim(rtrim(number_format((float) $s['w'], 2), '0'), '.')) . '%' : '—' ?></td>
        <td class="num strong" data-order="<?= e((string) ($s['s'] ?? -1)) ?>"><?= isset($s['s']) && $s['s'] !== null ? e(number_format((float) $s['s'], 1)) . '%' : '—' ?></td>
        <?php foreach (PERF_PHASES as $ph => $l): ?><td><?= pf_phase_chip($s['rev'][$ph] ?? null) ?></td><?php endforeach; ?></tr>
    <?php endforeach; ?></tbody></table></div><?php endif; ?>
</section>
<?php layout_end();
