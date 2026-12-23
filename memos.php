<?php
/**
 * memos.php — tardiness memos (table attendance_memos).
 *   memos.php                 HR: every memo, by month (memos.manage)
 *   memos.php?id=5            the memo itself, printable; the employee acknowledges receipt here
 * A memo is created automatically when an employee's late minutes in a month reach ATT_MEMO_LATE_MINUTES (default 100).
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/attendance_lib.php';

$user = require_login();
ensure_permissions();
$db = db();
$manage = user_can('memos.manage');

function memo_find(int $id): ?array
{
    $r = db()->query("SELECT m.*, e.first_name, e.last_name, e.middle_name, e.employee_no, e.company_id AS emp_company, e.supervisor_id, e.org_unit_id,
                             ou.name AS dept, p.title AS position, c.name AS company_name, c.id AS cid
                      FROM attendance_memos m JOIN employees e ON e.id = m.employee_id
                      LEFT JOIN org_units ou ON ou.id = e.org_unit_id LEFT JOIN positions p ON p.id = e.position_id
                      LEFT JOIN companies c ON c.id = m.company_id WHERE m.id = $id")->fetch_assoc();
    return $r ?: null;
}

function memo_can_view(array $m, array $user, bool $manage): bool
{
    if ((int) ($user['employee_id'] ?? 0) === (int) $m['employee_id']) return true;
    if ($manage && in_array((int) $m['company_id'], allowed_company_ids(), true)) return true;
    return user_can('team.view') && in_array((int) $m['employee_id'], team_employee_ids($user), true);
}

// ------------------------------------------------------------------ POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect('memos.php'); }
    $op = (string) ($_POST['op'] ?? '');
    if ($op === 'ack') {
        $m = memo_find(post_id('id') ?? 0);
        if (!$m || (int) ($user['employee_id'] ?? 0) !== (int) $m['employee_id']) { flash('bad', 'Only the employee can acknowledge this memo.'); redirect('memos.php'); }
        if (!$m['acknowledged_at']) {
            $db->query('UPDATE attendance_memos SET acknowledged_at = NOW() WHERE id = ' . (int) $m['id']);
            audit((int) $m['company_id'], (int) $user['id'], 'attendance_memos', (int) $m['id'], 'acknowledged', []);
            foreach (hr_user_ids((int) $m['company_id']) as $uid) {
                notify_user($uid, (int) $m['company_id'], 'attendance_memo_ack', 'Memo acknowledged: ' . $m['first_name'] . ' ' . $m['last_name'],
                            'Tardiness memo for ' . date('F Y', strtotime($m['period_month'])) . ' was acknowledged.', 'memos.php?id=' . (int) $m['id'], 'memo_ack:' . (int) $m['id']);
            }
            flash('ok', 'Thank you. Your acknowledgement was recorded.');
        }
        redirect('memos.php?id=' . (int) $m['id']);
    }
    if ($op === 'recheck' && $manage) {
        $month = valid_date(($_POST['month'] ?? '') . '-01') ?? date('Y-m-01');
        $n = 0;
        foreach (att_employees(null) as $e) {
            $countSql = "SELECT COUNT(*) FROM attendance_memos WHERE employee_id = ? AND period_month = ? AND memo_type = 'tardiness'";
            $before = (int) db_value($countSql, [(int) $e['id'], $month]);
            att_memo_check($e, $month);
            $n += (int) db_value($countSql, [(int) $e['id'], $month]) - $before;
        }
        flash('ok', $n ? "$n new memo(s) created." : 'Checked: no new memos. Totals are up to date.');
        redirect('memos.php?month=' . substr($month, 0, 7));
    }
    redirect('memos.php');
}

// ------------------------------------------------------------------ one memo
if ($id = get_id('id')) {
    $m = memo_find($id);
    if (!$m || !memo_can_view($m, $user, $manage)) { flash('bad', 'Memo not found.'); redirect($manage ? 'memos.php' : home_page()); }
    $emp = att_employee((int) $m['employee_id']);
    $first = $m['period_month'];
    $last = min(date('Y-m-t', strtotime($first)), date('Y-m-d'));
    $days = array_values(array_filter(att_days([$emp], $first, $last, false), fn ($r) => $r['calc']['late'] > 0));
    usort($days, fn ($a, $b) => $a['work_date'] <=> $b['work_date']);
    $total = array_sum(array_map(fn ($r) => $r['calc']['late'], $days));
    $mine = (int) ($user['employee_id'] ?? 0) === (int) $m['employee_id'];
    $logo = $db->query('SELECT logo_path FROM companies WHERE id = ' . (int) $m['company_id'])->fetch_row()[0] ?? null;
    if ($logo && !is_file(rtrim(STORAGE_PATH, '/\\') . '/' . $logo)) $logo = null;
    $name = trim($m['first_name'] . ' ' . ($m['middle_name'] ? $m['middle_name'][0] . '. ' : '') . $m['last_name']);
    layout_start('Tardiness memo', $manage ? 'memos' : 'attendance');
    ?>
    <section class="page-head no-print"><div>
      <p class="crumbs"><?php if ($manage): ?><a href="memos.php">Memos</a> / <?php endif; ?><?= e($m['first_name'] . ' ' . $m['last_name']) ?></p>
      <h1>Tardiness memo — <?= e(date('F Y', strtotime($first))) ?></h1></div>
      <div class="page-actions"><button type="button" class="btn btn--ghost" onclick="window.print()" data-no-icon><?= icon('printer') ?>Print</button></div>
    </section>
    <?php if ($mine && !$m['acknowledged_at']): ?>
      <div class="note note--warn no-print"><?= icon('alert-triangle') ?><span>Please read the memo below and acknowledge that you received it.</span></div>
    <?php endif; ?>
    <article class="memo panel">
      <header class="memo__head">
        <img class="memo__logo" src="<?= e(brand_logo_url((int) $m['company_id'])) ?>" alt="">
        <div><strong class="memo__company"><?= e((string) $m['company_name']) ?></strong><span>Human Resources Department</span></div>
      </header>
      <h2 class="memo__title">Memorandum</h2>
      <dl class="memo__meta">
        <div><dt>To</dt><dd><?= e($name) ?> <span class="muted">(<?= e($m['employee_no']) ?><?= $m['position'] ? ' · ' . e($m['position']) : '' ?><?= $m['dept'] ? ' · ' . e($m['dept']) : '' ?>)</span></dd></div>
        <div><dt>From</dt><dd>Human Resources Department</dd></div>
        <div><dt>Date</dt><dd><?= e(fmt_date($m['created_at'], 'F j, Y')) ?></dd></div>
        <div><dt>Subject</dt><dd><strong>Excessive tardiness — <?= e(date('F Y', strtotime($first))) ?></strong></dd></div>
      </dl>
      <div class="memo__body">
        <p>Our attendance records show that you incurred a total of <strong><?= (int) $m['total_minutes'] ?> minutes</strong> of tardiness in
          <?= e(date('F Y', strtotime($first))) ?>, which is beyond the allowed limit of <strong><?= (int) $m['threshold_minutes'] ?> minutes</strong> per month.
          Late minutes are counted from your scheduled time-in in the morning and after the lunch break.</p>
        <div class="memo__scroll"><table class="memo__table">
          <thead><tr><th scope="col">Date</th><th scope="col">Scheduled in</th><th scope="col">Actual in</th><th scope="col">After lunch (sched / actual)</th><th scope="col" class="num">Late (min)</th></tr></thead>
          <tbody>
          <?php foreach ($days as $r): $s = $r['schedule']; $p = $r['punches']; ?>
            <tr><td><?= e(fmt_date($r['work_date'], 'D, M j')) ?></td>
              <td><?= $s && !$s['rest'] ? e(date('g:i A', strtotime($s['am_in']))) : '—' ?></td>
              <td><?= isset($p[1]) ? e(date('g:i A', strtotime($p[1]['punched_at']))) : '—' ?></td>
              <td><?= $s && !$s['rest'] ? e(date('g:i A', strtotime($s['pm_in']))) : '—' ?> / <?= isset($p[3]) ? e(date('g:i A', strtotime($p[3]['punched_at']))) : '—' ?></td>
              <td class="num"><?= (int) $r['calc']['late'] ?></td></tr>
          <?php endforeach; ?>
          <?php if (!$days): ?><tr><td colspan="5" class="muted">The late days were corrected after this memo was issued.</td></tr><?php endif; ?>
          </tbody>
          <tfoot><tr><th scope="row" colspan="4">Total</th><td class="num"><strong><?= (int) $total ?></strong></td></tr></tfoot>
        </table></div>
        <p>Punctuality is part of your responsibility to your co-workers and to the company. You are reminded to observe your work schedule.
          You may submit a written explanation to the HR Department within five (5) working days from receipt of this memo.
          A copy of this memo will be kept in your 201 file.</p>
      </div>
      <footer class="memo__sign">
        <div><span class="memo__line"></span><span>Human Resources Department</span></div>
        <div><span class="memo__line"><?= $m['acknowledged_at'] ? 'Acknowledged electronically ' . e(fmt_date($m['acknowledged_at'], 'M j, Y g:i A')) : '' ?></span><span>Received by: <?= e($name) ?></span></div>
      </footer>
    </article>
    <?php if ($mine && !$m['acknowledged_at']): ?>
      <form method="post" action="memos.php" class="form-actions no-print">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="ack"><input type="hidden" name="id" value="<?= (int) $m['id'] ?>">
        <button class="btn btn--primary" type="submit" data-no-icon><?= icon('check') ?>I received this memo</button></form>
    <?php endif; ?>
    <?php
    layout_end();
    exit;
}

// ------------------------------------------------------------------ list (HR)
if (!$manage) {
    $mine = $user['employee_id'] ? $db->query('SELECT id FROM attendance_memos WHERE employee_id = ' . (int) $user['employee_id'] . ' ORDER BY period_month DESC LIMIT 1')->fetch_row() : null;
    if ($mine) redirect('memos.php?id=' . (int) $mine[0]);
    require_permission('memos.manage');
}
$month = (string) ($_GET['month'] ?? '');
if ($month !== '' && !preg_match('/^\d{4}-\d{2}$/', $month)) $month = '';
$where = company_filter('m.company_id') . ($month ? " AND m.period_month = '$month-01'" : '');
$rows = $db->query("SELECT m.*, e.first_name, e.last_name, e.employee_no, ou.name AS dept FROM attendance_memos m JOIN employees e ON e.id = m.employee_id
                    LEFT JOIN org_units ou ON ou.id = e.org_unit_id WHERE $where ORDER BY m.period_month DESC, m.total_minutes DESC LIMIT 1000")->fetch_all(MYSQLI_ASSOC);
$months = [];
for ($i = 0; $i < 12; $i++) { $k = date('Y-m', strtotime("first day of -$i month")); $months[$k] = date('F Y', strtotime("$k-01")); }
$pending = count(array_filter($rows, fn ($r) => !$r['acknowledged_at']));
layout_start('Tardiness memos', 'memos');
?>
<section class="page-head"><div>
  <h1>Tardiness memos</h1>
  <p class="muted">Issued automatically when an employee reaches <?= att_memo_threshold() ?> late minutes in a month. The employee and HR are notified.</p></div>
  <form method="post" action="memos.php" class="page-actions">
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="recheck"><input type="hidden" name="month" value="<?= e($month ?: date('Y-m')) ?>">
    <button class="btn btn--ghost" type="submit" data-no-icon><?= icon('refresh') ?>Recheck <?= e($months[$month ?: date('Y-m')] ?? '') ?></button></form>
</section>
<section class="panel">
  <div class="panel__head"><h2><?= $month ? e($months[$month] ?? $month) : 'All months' ?></h2>
    <form method="get" action="memos.php" class="filters"><select class="input" name="month" aria-label="Month" onchange="this.form.submit()"><?= ui_options($months, $month, 'All months') ?></select></form></div>
  <?php if ($pending): ?><p class="muted small"><?= $pending ?> not yet acknowledged by the employee.</p><?php endif; ?>
  <?php if (!$rows): ?><p class="empty">No tardiness memos<?= $month ? ' for this month' : '' ?>.</p><?php else: ?>
  <div class="table-wrap"><table class="data" data-datatable data-order='[[1,"desc"]]'>
    <thead><tr><th scope="col">Employee</th><th scope="col">Month</th><th scope="col" class="num">Late minutes</th><th scope="col" class="num">Limit</th><th scope="col">Issued</th><th scope="col">Acknowledged</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr><td><span class="emp-name"><?= e($r['last_name'] . ', ' . $r['first_name']) ?></span><span class="emp-no"><?= e($r['employee_no'] . ($r['dept'] ? ' · ' . $r['dept'] : '')) ?></span></td>
        <td data-order="<?= e($r['period_month']) ?>"><?= e(date('F Y', strtotime($r['period_month']))) ?></td>
        <td class="num neg strong"><?= (int) $r['total_minutes'] ?></td><td class="num"><?= (int) $r['threshold_minutes'] ?></td>
        <td data-order="<?= e($r['created_at']) ?>"><?= e(fmt_date($r['created_at'])) ?></td>
        <td><?= $r['acknowledged_at'] ? '<span class="chip chip--enrolled">' . e(fmt_date($r['acknowledged_at'])) . '</span>' : '<span class="chip chip--consent">Waiting</span>' ?></td>
        <td class="actions"><a class="btn btn--ghost btn--sm" href="memos.php?id=<?= (int) $r['id'] ?>">Open</a></td></tr>
    <?php endforeach; ?>
    </tbody></table></div><?php endif; ?>
</section>
<?php layout_end();
