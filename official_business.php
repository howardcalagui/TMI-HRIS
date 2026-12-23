<?php
/**
 * official_business.php — Official business (OB), Dec 22, 2026. Permission attendance.ob (HR Supervisor and Finance /
 * HR Accounting by default; the Super Admin can give it to other access levels in Users → Access levels).
 *
 * Employees out on official business time in and time out but do not punch Time Out – AM and Time In – PM. HR fills
 * those two punches in here, with a reason and a justification, so the day has its four punches and is not a half day.
 *   ?tab=file      File OB: employees, dates, times (the scheduled lunch or typed times), reason, justification → Preview → Apply
 *   ?tab=records   OB records: filters, list; ?id=ID one OB with its punches and audit trail; Cancel (restores the day)
 * Nothing is deleted: replaced punches are voided and come back if the OB is cancelled. See includes/ob_lib.php.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/ob_lib.php';

$user = require_login();
ensure_permissions();
require_permission('attendance.ob');
ob_schema();
exc_schema();
$uid = (int) $user['id'];
$me = (int) ($user['employee_id'] ?? 0);
$tab = ($_GET['tab'] ?? '') === 'records' || isset($_GET['id']) ? 'records' : 'file';

/** Form values from POST (or defaults). */
function ob_form(): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['employees'] ?? [])), fn ($i) => $i > 0)));
    $from = valid_date((string) ($_POST['date_from'] ?? '')) ?? date('Y-m-d');
    $to = valid_date((string) ($_POST['date_to'] ?? '')) ?? $from;
    if ($to < $from) [$from, $to] = [$to, $from];
    $hm = fn (string $k, string $d) => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) ($_POST[$k] ?? '')) ? $_POST[$k] : $d;
    return [
        'employees' => $ids, 'date_from' => $from, 'date_to' => $to,
        'use_schedule' => !empty($_POST['use_schedule']), 'am_out' => $hm('am_out', '12:00'), 'pm_in' => $hm('pm_in', '13:00'),
        'replace' => !empty($_POST['replace']),
        'reason' => isset(OB_REASONS[$_POST['reason'] ?? '']) ? $_POST['reason'] : '',
        'destination' => post_str('destination', 200), 'justification' => trim(limit_text((string) ($_POST['justification'] ?? ''), 2000)),
        'reference_no' => post_str('reference_no', 60), 'authorized_by' => post_str('authorized_by', 120),
    ];
}

/** Checks the form; returns [errors, rows (employee × date)]. */
function ob_validate(array $v, int $me): array
{
    $err = [];
    if (!$v['employees']) $err['employees'] = 'Choose at least one employee.';
    if (in_array($me, $v['employees'], true)) $err['employees'] = 'You cannot file an OB for your own time record. Ask another HR officer.';
    $days = (int) ((strtotime($v['date_to']) - strtotime($v['date_from'])) / 86400) + 1;
    if ($days > OB_MAX_DAYS) $err['date_to'] = 'One filing covers at most ' . OB_MAX_DAYS . ' days.';
    if ($v['date_from'] > date('Y-m-d')) $err['date_from'] = 'File the OB on the day itself, after the employee has timed in.';
    if (!$v['reason']) $err['reason'] = 'Choose the reason.';
    if (mb_strlen_safe($v['justification']) < OB_MIN_JUSTIFICATION) $err['justification'] = 'Write the justification (at least ' . OB_MIN_JUSTIFICATION . ' characters): what the employee did and where.';
    if ($v['reason'] === 'other' && !$v['destination']) $err['destination'] = 'Write where the employee went.';
    if (count($v['employees']) * $days > OB_MAX_ROWS) $err['employees'] = 'Too many days at once (' . count($v['employees']) * $days . '). The limit is ' . OB_MAX_ROWS . ' employee-days.';
    $rows = [];
    if (!$err) {
        foreach ($v['employees'] as $id) {
            $emp = find_employee_basic($id);
            if (!$emp) { $err['employees'] = 'An employee is not in your companies.'; return [$err, []]; }
            for ($d = $v['date_from']; $d <= $v['date_to']; $d = date('Y-m-d', strtotime("$d +1 day"))) $rows[] = [$emp, $d];
        }
    }
    return [$err, $rows];
}

function ob_hash(array $v): string
{
    return hash_hmac('sha256', json_encode($v), session_id() . 'ob');
}

$v = null; $err = []; $preview = null;

// ------------------------------------------------------------------ POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect('official_business.php'); }
    $op = (string) ($_POST['op'] ?? '');

    if ($op === 'cancel') {
        $ob = ob_find(post_id('id') ?? 0);
        if (!$ob) { flash('bad', 'OB not found.'); redirect('official_business.php?tab=records'); }
        $why = trim(limit_text((string) ($_POST['cancel_reason'] ?? ''), 500));
        if ((int) $ob['employee_id'] === $me) { flash('bad', 'You cannot cancel an OB on your own time record.'); redirect('official_business.php?id=' . (int) $ob['id']); }
        if (mb_strlen_safe($why) < 5) { flash('bad', 'Write why the OB is cancelled.'); redirect('official_business.php?id=' . (int) $ob['id'] . '#cancel'); }
        try {
            ob_cancel($ob, $why, $uid);
            flash('ok', 'OB cancelled. Its punches were voided and the day was restored and recomputed.');
        } catch (Throwable $e) {
            flash('bad', $e instanceof RuntimeException ? $e->getMessage() : 'Not cancelled.');
            if (!$e instanceof RuntimeException) error_log('ob_cancel: ' . $e->getMessage());
        }
        redirect('official_business.php?id=' . (int) $ob['id']);
    }

    if ($op === 'preview' || $op === 'apply') {
        $v = ob_form();
        [$err, $rows] = ob_validate($v, $me);
        if (!$err) {
            $preview = [];
            foreach ($rows as [$emp, $d]) $preview[] = ['emp' => $emp, 'plan' => ob_plan($emp, $d, $v, $v['use_schedule'], $v['replace'])];
            if ($op === 'apply' && !hash_equals(ob_hash($v), (string) ($_POST['preview_hash'] ?? ''))) {
                flash('bad', 'The form changed after the preview. Check the preview again, then apply.');
                $op = 'preview';
            }
            if ($op === 'apply') {
                $done = 0; $failed = [];
                foreach ($preview as $r) {
                    if (!$r['plan']['ok']) continue;
                    try {
                        ob_apply($r['emp'], $r['plan'], $v, $uid);
                        $done++;
                    } catch (Throwable $e) {
                        $failed[] = $r['emp']['employee_no'] . ' ' . fmt_date($r['plan']['date'], 'M j') . ': ' . ($e instanceof RuntimeException ? $e->getMessage() : 'error');
                        if (!$e instanceof RuntimeException) error_log('ob_apply: ' . $e->getMessage());
                    }
                }
                $skipped = count(array_filter($preview, fn ($r) => !$r['plan']['ok']));
                if ($done) flash('ok', "Official business recorded for $done day(s). The days were recomputed" . ($skipped ? "; $skipped day(s) skipped (see the preview reasons)" : '') . '.');
                if ($failed) flash('bad', 'Not applied: ' . implode('; ', array_slice($failed, 0, 5)));
                if (!$done && !$failed) flash('bad', 'Nothing to apply: every day was skipped.');
                redirect($done ? 'official_business.php?tab=records&from=' . $v['date_from'] . '&to=' . $v['date_to'] : 'official_business.php');
            }
        }
    }
}

$v ??= ob_form() + [];
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { $v['use_schedule'] = true; $v['employees'] = array_filter([get_id('employee') ?? 0]); $v['date_from'] = $v['date_to'] = valid_date((string) ($_GET['date'] ?? '')) ?? date('Y-m-d'); }

$monthN = (int) db_value("SELECT COUNT(*) FROM official_business WHERE status = 'applied' AND work_date >= ? AND " . company_filter('company_id'), [date('Y-m-01')]);
layout_start('Official business (OB)', 'official_business');
?>
<section class="page-head"><div><h1>Official business (OB)</h1>
  <p class="muted">For employees out on official business who time in and time out but cannot punch Time Out – AM and Time In – PM.
    Fill those two punches in with a reason and a justification, so the day has its four punches and is paid in full.</p></div></section>
<?= ui_subnav(['file' => ['File OB', 'official_business.php'], 'records' => ['OB records', 'official_business.php?tab=records', $monthN]], $tab) ?>

<?php if ($tab === 'file'): ?>
<form method="post" action="official_business.php" class="panel emp-form" id="obform" novalidate>
  <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
  <h2>Who and when</h2>
  <div class="form-grid">
    <label class="field"><span class="field__label">Employees</span>
      <select class="input ob-emps" name="employees[]" multiple size="8"<?= ui_aria($err, 'employees') ?>>
        <?php foreach (employee_options() as $id => $name): if ($id === $me) continue; ?>
          <option value="<?= (int) $id ?>"<?= in_array($id, $v['employees'], true) ? ' selected' : '' ?>><?= e($name) ?></option>
        <?php endforeach; ?></select>
      <span class="field__hint">Hold Ctrl (⌘ on Mac) to choose several. Your own record is not listed.</span><?= ui_err($err, 'employees') ?></label>
    <div>
      <div class="form-grid">
        <label class="field"><span class="field__label">From</span><input class="input" type="date" name="date_from" max="<?= e(date('Y-m-d')) ?>" value="<?= e($v['date_from']) ?>"<?= ui_aria($err, 'date_from') ?>><?= ui_err($err, 'date_from') ?></label>
        <label class="field"><span class="field__label">To</span><input class="input" type="date" name="date_to" max="<?= e(date('Y-m-d')) ?>" value="<?= e($v['date_to']) ?>"<?= ui_aria($err, 'date_to') ?>><?= ui_err($err, 'date_to') ?></label>
      </div>
      <label class="check"><input type="checkbox" name="use_schedule" value="1"<?= $v['use_schedule'] ? ' checked' : '' ?>> Use each employee's scheduled lunch break</label>
      <div class="form-grid">
        <label class="field"><span class="field__label">Time Out – AM</span><input class="input" type="time" name="am_out" value="<?= e($v['am_out']) ?>"></label>
        <label class="field"><span class="field__label">Time In – PM</span><input class="input" type="time" name="pm_in" value="<?= e($v['pm_in']) ?>"></label>
      </div>
      <span class="field__hint">The typed times are used when the box above is not ticked, or the day has no schedule.</span>
      <label class="check"><input type="checkbox" name="replace" value="1"<?= $v['replace'] ? ' checked' : '' ?>> Replace existing Time Out – AM / Time In – PM</label>
      <span class="field__hint">Off: punches already there are kept. On: they are voided (kept for audit) and replaced.</span>
    </div>
  </div>
  <h2 class="mt-3">Reason and justification</h2>
  <div class="form-grid">
    <label class="field"><span class="field__label">Reason</span><select class="input" name="reason"<?= ui_aria($err, 'reason') ?>><?= ui_options(OB_REASONS, $v['reason'], 'Choose') ?></select><?= ui_err($err, 'reason') ?></label>
    <label class="field"><span class="field__label">Destination / place</span><input class="input" name="destination" maxlength="200" value="<?= e($v['destination']) ?>" placeholder="e.g. BIR Tuguegarao, client site in Peñablanca"<?= ui_aria($err, 'destination') ?>><?= ui_err($err, 'destination') ?></label>
    <label class="field"><span class="field__label">OB slip / travel order no. <span class="muted">(optional)</span></span><input class="input" name="reference_no" maxlength="60" value="<?= e($v['reference_no']) ?>"></label>
    <label class="field"><span class="field__label">Authorized by <span class="muted">(optional)</span></span><input class="input" name="authorized_by" maxlength="120" value="<?= e($v['authorized_by']) ?>" placeholder="Supervisor who sent the employee"></label>
  </div>
  <label class="field"><span class="field__label">Justification</span>
    <textarea class="input" name="justification" rows="3" maxlength="2000"<?= ui_aria($err, 'justification') ?> placeholder="What the employee did, and why Time Out – AM / Time In – PM could not be punched"><?= e($v['justification']) ?></textarea><?= ui_err($err, 'justification') ?></label>
  <div class="form-actions"><button class="btn btn--primary" type="submit" name="op" value="preview">Preview</button>
    <span class="muted small">Nothing is saved until you apply the preview.</span></div>
</form>

<?php if ($preview !== null):
    $okN = count(array_filter($preview, fn ($r) => $r['plan']['ok'])); ?>
<section class="panel" id="preview">
  <div class="panel__head"><h2>Preview</h2><span class="muted small"><?= $okN ?> of <?= count($preview) ?> day(s) can be filled in</span></div>
  <div class="table-wrap"><table class="data ob-preview">
    <thead><tr><th scope="col">Employee</th><th scope="col">Date</th><th scope="col">AM In</th><th scope="col">AM Out</th><th scope="col">PM In</th><th scope="col">PM Out</th><th scope="col">Status now → after</th><th scope="col">Notes</th></tr></thead>
    <tbody>
    <?php foreach ($preview as $r): $pl = $r['plan']; $b = $pl['before']['punches']; $a = $pl['after']['punches'] ?? $b;
        $cell = function (int $s) use ($b, $a, $pl) {
            $old = $b[$s]['punched_at'] ?? null; $new = $a[$s]['punched_at'] ?? null;
            if (!$pl['ok'] || $old === $new && (($b[$s]['id'] ?? 0) === ($a[$s]['id'] ?? 0))) return '<td>' . e(ob_t($old)) . '</td>';
            return '<td class="ob-new">' . ($old && $old !== $new ? '<s class="muted">' . e(ob_t($old)) . '</s> ' : '') . '<strong>' . e(ob_t($new)) . '</strong>' . ($old === $new ? ' <span class="emp-no">moved</span>' : '') . '</td>';
        }; ?>
      <tr class="<?= $pl['ok'] ? '' : 'ob-skip' ?>">
        <td><span class="emp-name"><?= e($r['emp']['last_name'] . ', ' . $r['emp']['first_name']) ?></span><span class="emp-no"><?= e($r['emp']['employee_no']) ?></span></td>
        <td class="nowrap"><?= e(fmt_date($pl['date'], 'D, M j')) ?><span class="emp-no"><?= e($pl['schedule'] && empty($pl['schedule']['rest']) ? att_schedule_text($pl['schedule'], true) : ($pl['schedule'] ? 'Rest day' : 'No schedule')) ?></span></td>
        <?php foreach ([1, 2, 3, 4] as $s) echo $cell($s); ?>
        <td class="nowrap"><?= att_chip($pl['before']['status']) ?><?php if ($pl['ok']): ?> → <?= att_chip($pl['after']['status']) ?><?php endif; ?></td>
        <td class="small"><?php if (!$pl['ok']): ?><span class="neg"><?= e($pl['errors'][0] ?? 'Skipped') ?></span><?php else: ?><?= e(implode(' ', $pl['notes'])) ?: '<span class="muted">—</span>' ?><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <?php if ($okN): ?>
  <div class="form-actions mt-3">
    <input type="hidden" name="preview_hash" value="<?= e(ob_hash($v)) ?>" form="obform">
    <button class="btn btn--primary" type="submit" name="op" value="apply" form="obform">Apply to <?= $okN ?> day(s)</button>
    <span class="muted small">Each punch is recorded as an approved time correction with your name, the reason and the justification, and in the audit trail.</span>
  </div>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php elseif (($id = get_id('id')) !== null):
    $ob = ob_find($id);
    if (!$ob): ?><section class="panel"><p class="empty">OB not found.</p></section><?php else:
    $ch = json_decode((string) $ob['changes'], true) ?: [];
    $cids = array_map('intval', $ch['corrections'] ?? []);
    $corr = $cids ? db_rows('SELECT * FROM time_corrections WHERE id IN (' . db_in(count($cids)) . ') ORDER BY id', $cids) : [];
    $emp = att_employee((int) $ob['employee_id']);
    $rec = att_record((int) $ob['employee_id'], $ob['work_date']);
    $p = $rec && $rec['actual_in'] ? att_day_punches((int) $ob['employee_id'], $rec['actual_in']) : [];
    $locked = $rec && in_array($rec['status'], ['approved', 'locked'], true); ?>
<p><a href="official_business.php?tab=records">← OB records</a></p>
<div class="grid-2">
  <section class="panel"><div class="panel__head"><h2><?= e($ob['last_name'] . ', ' . $ob['first_name']) ?> · <?= e(fmt_date($ob['work_date'], 'D, M j, Y')) ?></h2>
      <?= $ob['status'] === 'applied' ? ui_chip('approved', 'Applied') : ui_chip('cancelled', 'Cancelled') ?></div>
    <dl class="facts">
      <div><dt>Employee no.</dt><dd><?= e($ob['employee_no']) ?></dd></div>
      <div><dt>Reason</dt><dd><?= e(OB_REASONS[$ob['reason']] ?? $ob['reason']) ?></dd></div>
      <div><dt>Destination / place</dt><dd><?= e($ob['destination'] ?: '—') ?></dd></div>
      <div><dt>Time Out – AM filled in</dt><dd><?= e(ob_t($ob['am_out'])) ?></dd></div>
      <div><dt>Time In – PM filled in</dt><dd><?= e(ob_t($ob['pm_in'])) ?></dd></div>
      <?php if ($ob['pm_out_moved']): ?><div><dt>Counted as Time Out – PM</dt><dd><?= e(ob_t($ob['pm_out_moved'])) ?> <span class="muted small">(was recorded as Time Out – AM)</span></dd></div><?php endif; ?>
      <div><dt>OB slip / travel order</dt><dd><?= e($ob['reference_no'] ?: '—') ?></dd></div>
      <div><dt>Authorized by</dt><dd><?= e($ob['authorized_by'] ?: '—') ?></dd></div>
      <div><dt>Filed by</dt><dd><?= e($ob['filed_name'] ?? '—') ?> · <?= e(fmt_date($ob['filed_at'], 'M j, Y g:i A')) ?></dd></div>
      <?php if ($ob['status'] === 'cancelled'): ?><div><dt>Cancelled by</dt><dd><?= e($ob['cancelled_name'] ?? '—') ?> · <?= e(fmt_date($ob['cancelled_at'], 'M j, Y g:i A')) ?></dd></div>
      <div><dt>Why cancelled</dt><dd><?= e($ob['cancel_reason']) ?></dd></div><?php endif; ?>
    </dl>
    <h3 class="mt-3">Justification</h3><p class="prewrap"><?= e($ob['justification']) ?></p>
  </section>
  <section class="panel"><h2>The day now</h2>
    <dl class="facts"><?php foreach ([1, 2, 3, 4] as $s): ?><div><dt><?= e(ATT_STEPS[$s]['label']) ?></dt><dd><?= isset($p[$s]) ? att_punch_cell($p[$s]) : '<span class="t-empty">—</span>' ?></dd></div><?php endforeach; ?>
      <?php $sch = att_schedule($emp, $ob['work_date']); $fin = att_is_final($ob['work_date'], $sch, time()); $cc = att_compute($p, $sch, time(), $fin); ?>
      <div><dt>Status</dt><dd><?= att_chip(att_status($cc, $sch, $p, $fin, false, false)) ?> <span class="muted small"><?= e(att_hm((int) $cc['regular'])) ?> regular<?= $locked ? ' · locked for payroll' : '' ?></span></dd></div></dl>
    <?php if ($corr): ?><h3 class="mt-3">Audit trail (time corrections)</h3>
    <div class="table-wrap"><table class="data"><thead><tr><th scope="col">Punch</th><th scope="col">Original</th><th scope="col">Revised</th><th scope="col">Recorded</th></tr></thead><tbody>
      <?php foreach ($corr as $c): ?><tr><td><?= e(ATT_STEPS[(int) $c['punch_step']]['label'] ?? '—') ?></td><td><?= e($c['original_time'] ? ob_t($c['original_time']) : 'None') ?></td><td><?= e(ob_t($c['revised_time'])) ?></td><td class="small"><?= e(fmt_date($c['created_at'], 'M j g:i A')) ?></td></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?>
    <?php if ($ob['status'] === 'applied'): ?>
      <?php if ($locked): ?><p class="muted small mt-3">The day is approved or locked for payroll, so this OB can no longer be cancelled.</p>
      <?php elseif ((int) $ob['employee_id'] !== $me): ?>
      <form method="post" action="official_business.php" class="mt-3 js-confirm" id="cancel" data-confirm="Cancel this OB? Its punches are voided and the day goes back to how it was.">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="cancel"><input type="hidden" name="id" value="<?= (int) $ob['id'] ?>">
        <label class="field"><span class="field__label">Cancel this OB — reason</span><input class="input" name="cancel_reason" maxlength="500" required placeholder="e.g. Filed for the wrong date"></label>
        <button class="btn btn--ghost btn--sm" type="submit">Cancel OB and restore the day</button></form>
      <?php endif; ?>
    <?php endif; ?>
  </section>
</div>
<?php endif; ?>

<?php else:
    $from = valid_date((string) ($_GET['from'] ?? '')) ?? date('Y-m-01');
    $to = valid_date((string) ($_GET['to'] ?? '')) ?? date('Y-m-t');
    if ($to < $from) [$from, $to] = [$to, $from];
    $empF = get_id('employee');
    $st = in_array($_GET['status'] ?? '', ['applied', 'cancelled'], true) ? $_GET['status'] : '';
    $where = 'o.work_date BETWEEN ? AND ? AND ' . company_filter('o.company_id'); $args = [$from, $to];
    if ($empF) { $where .= ' AND o.employee_id = ?'; $args[] = $empF; }
    if ($st) { $where .= ' AND o.status = ?'; $args[] = $st; }
    $list = db_rows("SELECT o.*, e.first_name, e.last_name, e.employee_no, u.name AS filed_name FROM official_business o JOIN employees e ON e.id = o.employee_id
                     LEFT JOIN users u ON u.id = o.filed_by WHERE $where ORDER BY o.work_date DESC, e.last_name LIMIT 2000", $args); ?>
<form method="get" class="filters panel filters--panel">
  <input type="hidden" name="tab" value="records">
  <label class="field"><span class="field__label">From</span><input class="input" type="date" name="from" value="<?= e($from) ?>"></label>
  <label class="field"><span class="field__label">To</span><input class="input" type="date" name="to" value="<?= e($to) ?>"></label>
  <label class="field"><span class="field__label">Employee</span><select class="input" name="employee"><?= ui_options(employee_options(false), $empF ?? '', 'All') ?></select></label>
  <label class="field"><span class="field__label">Status</span><select class="input" name="status"><?= ui_options(['applied' => 'Applied', 'cancelled' => 'Cancelled'], $st, 'All') ?></select></label>
  <button class="btn btn--primary btn--sm" type="submit">Show</button>
</form>
<section class="panel">
  <div class="panel__head"><h2><?= e(fmt_date($from)) ?> – <?= e(fmt_date($to)) ?></h2><span class="muted small"><?= count($list) ?> OB(s)</span></div>
  <?php if (!$list): ?><p class="empty">No official business in these dates.</p><?php else: ?>
  <div class="table-wrap"><table class="data" data-datatable data-order='[[0,"desc"]]' data-page-length="25">
    <thead><tr><th scope="col">Date</th><th scope="col">Employee</th><th scope="col">AM Out</th><th scope="col">PM In</th><th scope="col">Reason</th><th scope="col">Justification</th><th scope="col">Filed by</th><th scope="col">Status</th></tr></thead>
    <tbody><?php foreach ($list as $o): ?>
      <tr><td data-order="<?= e($o['work_date']) ?>"><a href="official_business.php?id=<?= (int) $o['id'] ?>"><?= e(fmt_date($o['work_date'], 'D, M j, Y')) ?></a></td>
        <td><span class="emp-name"><?= e($o['last_name'] . ', ' . $o['first_name']) ?></span><span class="emp-no"><?= e($o['employee_no']) ?></span></td>
        <td><?= e(ob_t($o['am_out'])) ?></td><td><?= e(ob_t($o['pm_in'])) ?><?= $o['pm_out_moved'] ? '<span class="emp-no">PM out ' . e(ob_t($o['pm_out_moved'])) . ' moved</span>' : '' ?></td>
        <td><?= e(OB_REASONS[$o['reason']] ?? $o['reason']) ?><?= $o['destination'] ? '<span class="emp-no">' . e($o['destination']) . '</span>' : '' ?><?= $o['reference_no'] ? '<span class="emp-no">Ref. ' . e($o['reference_no']) . '</span>' : '' ?></td>
        <td class="small" title="<?= e($o['justification']) ?>"><?= e(limit_text($o['justification'], 90)) ?></td>
        <td class="small"><?= e($o['filed_name'] ?? '—') ?><span class="emp-no"><?= e(fmt_date($o['filed_at'], 'M j g:i A')) ?></span></td>
        <td><?= $o['status'] === 'applied' ? ui_chip('approved', 'Applied') : ui_chip('cancelled', 'Cancelled') ?></td></tr>
    <?php endforeach; ?></tbody></table></div>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php layout_end();
