<?php
/**
 * hr_reports.php — HR Reports module.
 *   (no params) / ?cat=employees   report catalog (only the reports the user may run)
 *   ?r=KEY&…filters                one report: filters, table, totals; &export=csv downloads it; Print / PDF
 * Reports, their permissions and builders: includes/report_lib.php. Every view and export is audited.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/report_lib.php';
require_once __DIR__ . '/includes/payroll_view.php';

$user = require_login();
ensure_permissions();
rp_schema();
$reg = hr_report_registry();
$mine = hr_report_categories_for_user();
if (!$mine) require_permission('reports.view');

// ------------------------------------------------------------------ catalog
$key = (string) ($_GET['r'] ?? '');
if (!isset($reg[$key])) {
    $cat = isset(REPORT_CATEGORIES[$_GET['cat'] ?? '']) && isset($mine[$_GET['cat']]) ? $_GET['cat'] : null;
    layout_start('HR Reports', $cat ? 'rpt_' . $cat : 'rpt_all');
    ?>
    <section class="page-head"><div><h1><?= $cat ? e(REPORT_CATEGORIES[$cat][0]) : 'HR Reports' ?></h1>
      <p class="muted"><?= $cat ? e(REPORT_CATEGORIES[$cat][2]) : 'Choose a report. Every report can be filtered, exported to CSV and printed.' ?></p></div></section>
    <?php foreach (REPORT_CATEGORIES as $c => [$label, $ic, $desc]): if (!isset($mine[$c]) || ($cat && $cat !== $c)) continue; ?>
      <section class="rp-cat">
        <?php if (!$cat): ?><h2 class="rp-cat__title"><?= icon($ic) ?><a href="hr_reports.php?cat=<?= e($c) ?>"><?= e($label) ?></a></h2><?php endif; ?>
        <div class="rp-grid">
          <?php foreach ($mine[$c] as $k): [, $t, $d] = $reg[$k]; ?>
            <a class="rp-card panel" href="hr_reports.php?r=<?= e($k) ?>"><strong><?= e($t) ?></strong><span><?= e($d) ?></span></a>
          <?php endforeach; ?>
          <?php if ($c === 'attendance' && user_can('reports.view')): ?>
            <a class="rp-card panel" href="reports.php?type=dtr"><strong>Daily Time Record (DTR)</strong><span>Printable time record per employee with A.M. / P.M. arrival and departure and signature lines.</span></a>
          <?php endif; ?>
        </div>
      </section>
    <?php endforeach;
    layout_end();
    exit;
}

// ------------------------------------------------------------------ one report
$def = $reg[$key];
[$cat, $title, $desc, , $filters, $builder] = $def;
if (!hr_report_allowed($def)) require_permission($def[3][0]);

// Filters: every value is checked against a whitelist or a strict format before it reaches a builder
$depts = rp_dept_names();
$types = rp_type_names();
$attCap = $cat === 'attendance';
$f = ['from' => valid_date($_GET['from'] ?? '') ?? date('Y-m-01'), 'to' => valid_date($_GET['to'] ?? '') ?? date('Y-m-d')];
if ($f['to'] < $f['from']) [$f['from'], $f['to']] = [$f['to'], $f['from']];
$maxDays = $attCap ? 92 : 366;
$capped = (strtotime($f['to']) - strtotime($f['from'])) / 86400 > $maxDays;
if ($capped) $f['to'] = date('Y-m-d', strtotime($f['from'] . " +$maxDays day"));
if ($attCap && $f['to'] > date('Y-m-d')) $f['to'] = date('Y-m-d');
$f['date'] = valid_date($_GET['date'] ?? '') ?? date('Y-m-d');
if ($f['date'] > date('Y-m-d')) $f['date'] = date('Y-m-d');
$f['month'] = preg_match('/^(20\d{2})-(0[1-9]|1[0-2])$/', (string) ($_GET['month'] ?? '')) ? $_GET['month'] : date('Y-m');
$f['year'] = (int) ($_GET['year'] ?? date('Y'));
if ($f['year'] < 2000 || $f['year'] > 2100) $f['year'] = (int) date('Y');
$f['dept'] = isset($depts[(int) ($_GET['dept'] ?? 0)]) ? (int) $_GET['dept'] : null;
$f['etype'] = isset($types[$_GET['etype'] ?? '']) ? (string) $_GET['etype'] : '';
$f['days'] = max(7, min(365, (int) ($_GET['days'] ?? 60)));
$statusOptions = match ($key) {
    'master' => ['active' => 'Active', 'on_leave' => 'On leave', 'suspended' => 'Suspended', 'separated' => 'Separated'],
    'lv_history' => array_map(fn ($s) => $s[0], RP_LEAVE_STATUS),
    'rc_status' => ['new' => 'New', 'initial_screening' => 'Initial screening', 'qualified' => 'Qualified', 'disqualified' => 'Disqualified', 'for_interview' => 'For interview', 'interviewed' => 'Interviewed',
                    'for_assessment' => 'For assessment', 'passed_assessment' => 'Passed assessment', 'failed_assessment' => 'Failed assessment', 'for_final_interview' => 'For final interview',
                    'for_reference_check' => 'For reference check', 'for_job_offer' => 'For job offer', 'accepted' => 'Accepted', 'declined' => 'Declined', 'hired' => 'Hired', 'withdrawn' => 'Withdrawn'],
    'pf_evals' => ['upcoming' => 'Upcoming', 'pending' => 'Pending', 'overdue' => 'Overdue', 'submitted' => 'Submitted', 'reviewed' => 'Acknowledged', 'cancelled' => 'Cancelled'],
    'pf_needs' => array_map(fn ($s) => $s[0], NEED_STATUS),
    'mn_cash' => ['active' => 'Active', 'pending' => 'For approval', 'paid' => 'Fully paid', 'written_off' => 'Written off', 'all' => 'All'],
    default => [],
};
$f['status'] = isset($statusOptions[$_GET['status'] ?? '']) ? (string) $_GET['status'] : '';
$tagOptions = ['approaching' => 'Approaching 60 (55–59)', 'senior' => 'Senior citizens (60+)', 'optional' => 'Optional retirement eligible', 'compulsory' => 'Compulsory retirement age (65+)'];
$f['tag'] = isset($tagOptions[$_GET['tag'] ?? '']) ? (string) $_GET['tag'] : '';
$runs = in_array('run', $filters, true) ? rp_runs() : [];
$f['run'] = isset($runs[(int) ($_GET['run'] ?? 0)]) ? (int) $_GET['run'] : (int) (array_key_first($runs) ?? 0);

$out = $builder($f);
$cols = $out['cols'];
$rows = $out['rows'];
$cellText = function ($v, string $type): string {
    if (is_array($v)) return (string) ($v['text'] ?? '');
    if ($v === null || $v === '') return '';
    return match ($type) {
        'date' => fmt_date((string) $v, 'M j, Y'),
        'datetime' => fmt_date((string) $v, 'M j, Y g:i A'),
        'money' => number_format((float) $v, 2),
        'dec' => is_numeric($v) ? rtrim(rtrim(number_format((float) $v, 2), '0'), '.') : (string) $v,
        'pct' => is_numeric($v) ? rtrim(rtrim(number_format((float) $v, 1), '0'), '.') . '%' : (string) $v,
        default => (string) $v,
    };
};
$params = array_filter(['r' => $key, 'from' => in_array('range', $filters, true) ? $f['from'] : null, 'to' => in_array('range', $filters, true) ? $f['to'] : null,
                        'date' => in_array('date', $filters, true) ? $f['date'] : null, 'month' => in_array('month', $filters, true) ? $f['month'] : null,
                        'year' => in_array('year', $filters, true) ? $f['year'] : null, 'dept' => $f['dept'], 'etype' => $f['etype'] ?: null, 'status' => $f['status'] ?: null,
                        'run' => in_array('run', $filters, true) ? $f['run'] : null, 'days' => in_array('days', $filters, true) ? $f['days'] : null, 'tag' => $f['tag'] ?: null], fn ($v) => $v !== null && $v !== '');

// ------------------------------------------------------------------ CSV
if (($_GET['export'] ?? '') === 'csv') {
    audit(null, (int) $user['id'], 'reports', 0, 'report_export', ['report' => $key, 'filters' => $params, 'rows' => count($rows)]);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $key . '_' . date('Ymd_His') . '.csv"');
    header('Cache-Control: private, no-store');
    $fh = fopen('php://output', 'w');
    fwrite($fh, "\xEF\xBB\xBF");
    fputcsv($fh, [$title]);
    if (!empty($out['note'])) fputcsv($fh, [$out['note']]);
    fputcsv($fh, array_map(fn ($c) => $c[0], $cols));
    foreach ($rows as $r) fputcsv($fh, array_map('csv_safe', array_map(fn ($k) => in_array($cols[$k][1], ['money', 'dec', 'num', 'pct'], true) && !is_array($r[$k] ?? null) ? ($r[$k] ?? '') : $cellText($r[$k] ?? null, $cols[$k][1]), array_keys($cols))));
    if (!empty($out['totals'])) fputcsv($fh, array_map('csv_safe', array_map(fn ($k) => (string) ($out['totals'][$k] ?? ''), array_keys($cols))));
    fclose($fh);
    exit;
}
audit(null, (int) $user['id'], 'reports', 0, 'report_view', ['report' => $key, 'filters' => $params]);
$company = db_value('SELECT name FROM companies WHERE ' . company_filter('id') . ' ORDER BY id LIMIT 1') ?? '';

layout_start($title, 'rpt_' . $cat);
?>
<section class="page-head no-print"><div>
  <p class="crumbs"><a href="hr_reports.php">HR Reports</a> / <a href="hr_reports.php?cat=<?= e($cat) ?>"><?= e(REPORT_CATEGORIES[$cat][0]) ?></a></p>
  <h1><?= e($title) ?></h1><p class="muted"><?= e($desc) ?></p></div>
  <div class="page-actions"><a class="btn btn--ghost" href="hr_reports.php?<?= e(http_build_query($params + ['export' => 'csv'])) ?>" data-no-icon><?= icon('download') ?>Export CSV</a>
    <button type="button" class="btn btn--primary" onclick="window.print()" data-no-icon><?= icon('printer') ?>Print / PDF</button></div>
</section>
<nav class="report-types no-print" aria-label="Reports in this category">
  <?php foreach ($mine[$cat] as $k): ?><a href="hr_reports.php?r=<?= e($k) ?>"<?= $k === $key ? ' aria-current="page"' : '' ?>><?= e($reg[$k][1]) ?></a><?php endforeach; ?>
</nav>
<?php if (array_diff($filters, [])): ?>
<section class="panel no-print">
  <form method="get" action="hr_reports.php" class="filters filters--wrap"><input type="hidden" name="r" value="<?= e($key) ?>">
    <?php if (in_array('range', $filters, true)): ?>
      <label class="field"><span class="field__label">From</span><input class="input" type="date" name="from" value="<?= e($f['from']) ?>"></label>
      <label class="field"><span class="field__label">To</span><input class="input" type="date" name="to" value="<?= e($f['to']) ?>"></label><?php endif; ?>
    <?php if (in_array('date', $filters, true)): ?><label class="field"><span class="field__label">Date</span><input class="input" type="date" name="date" max="<?= date('Y-m-d') ?>" value="<?= e($f['date']) ?>"></label><?php endif; ?>
    <?php if (in_array('month', $filters, true)): ?><label class="field"><span class="field__label">Month</span><input class="input" type="month" name="month" value="<?= e($f['month']) ?>"></label><?php endif; ?>
    <?php if (in_array('year', $filters, true)): ?><label class="field"><span class="field__label">Year</span><select class="input" name="year"><?php for ($y = (int) date('Y') + 1; $y >= (int) date('Y') - 5; $y--): ?><option value="<?= $y ?>"<?= $y === $f['year'] ? ' selected' : '' ?>><?= $y ?></option><?php endfor; ?></select></label><?php endif; ?>
    <?php if (in_array('run', $filters, true)): ?><label class="field rp-wide"><span class="field__label">Payroll run</span><select class="input" name="run"><?= ui_options($runs, $f['run'] ?: '', $runs ? '' : 'No payroll runs yet') ?></select></label><?php endif; ?>
    <?php if (in_array('days', $filters, true)): ?><label class="field"><span class="field__label">Within (days)</span><select class="input" name="days"><?= ui_options([15 => '15', 30 => '30', 60 => '60', 90 => '90', 180 => '180', 365 => '365'], $f['days']) ?></select></label><?php endif; ?>
    <?php if (in_array('dept', $filters, true)): ?><label class="field"><span class="field__label">Department</span><select class="input" name="dept"><?= ui_options($depts, $f['dept'] ?? '', 'All') ?></select></label><?php endif; ?>
    <?php if (in_array('etype', $filters, true)): ?><label class="field"><span class="field__label">Employment type</span><select class="input" name="etype"><?= ui_options($types, $f['etype'], 'All') ?></select></label><?php endif; ?>
    <?php if (in_array('status', $filters, true) && $statusOptions): ?><label class="field"><span class="field__label">Status</span><select class="input" name="status"><?= ui_options($statusOptions, $f['status'], $key === 'mn_cash' ? '' : 'All') ?></select></label><?php endif; ?>
    <?php if (in_array('tag', $filters, true)): ?><label class="field"><span class="field__label">Tag</span><select class="input" name="tag"><?= ui_options($tagOptions, $f['tag'], 'All (55 and over)') ?></select></label><?php endif; ?>
    <div class="filters__go"><button class="btn btn--primary" type="submit" data-no-icon><?= icon('filter') ?>Generate</button></div>
  </form>
  <?php if ($capped): ?><p class="note note--warn"><?= icon('info') ?>At most <?= $maxDays ?> days at a time — the report ends on <?= e(fmt_date($f['to'])) ?>.</p><?php endif; ?>
</section>
<?php endif; ?>

<section class="panel report">
  <header class="report__head"><strong><?= e((string) $company) ?></strong><h2><?= e($title) ?></h2>
    <p class="muted"><?php
      $bits = [];
      if (in_array('range', $filters, true)) $bits[] = fmt_date($f['from'], 'M j, Y') . ' – ' . fmt_date($f['to'], 'M j, Y');
      if (in_array('date', $filters, true)) $bits[] = fmt_date($f['date'], 'l, F j, Y');
      if (in_array('month', $filters, true)) $bits[] = date('F Y', strtotime($f['month'] . '-01'));
      if (in_array('year', $filters, true)) $bits[] = (string) $f['year'];
      if ($f['dept']) $bits[] = $depts[$f['dept']];
      if ($f['etype']) $bits[] = $types[$f['etype']];
      if ($f['status']) $bits[] = $statusOptions[$f['status']] ?? '';
      $bits[] = 'generated ' . date('M j, Y g:i A') . ' by ' . ($user['name'] ?? 'HR');
      echo e(implode(' · ', array_filter($bits))); ?></p></header>
  <?php if (!empty($out['note'])): ?><p class="muted small"><?= e($out['note']) ?></p><?php endif; ?>
  <?php if (!$rows): ?><p class="empty">Nothing to report for these filters.</p><?php else: ?>
  <div class="table-wrap"><table class="data data--log rp-table" data-datatable data-page-length="50" data-order='[]'>
    <thead><tr><?php foreach ($cols as $k => [$l, $t]): ?><th scope="col"<?= in_array($t, ['num', 'dec', 'money', 'pct'], true) ? ' class="num"' : '' ?>><?= e($l) ?></th><?php endforeach; ?></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?><tr>
      <?php foreach ($cols as $k => [$l, $t]): $v = $r[$k] ?? null; $num = in_array($t, ['num', 'dec', 'money', 'pct'], true); ?>
        <td<?= $num ? ' class="num"' : '' ?><?= $num && is_numeric($v) ? ' data-order="' . e((string) $v) . '"' : (in_array($t, ['date', 'datetime'], true) && $v ? ' data-order="' . e((string) $v) . '"' : '') ?>><?php
          if ($t === 'chip' && is_array($v)) echo '<span class="chip chip--' . e($v['tone'] ?? 'muted') . '">' . e($v['text']) . '</span>';
          elseif (is_array($v) && isset($v['href'])) echo '<a href="' . e($v['href']) . '">' . e($v['text']) . '</a>';
          else echo e($cellText($v, $t));
        ?></td>
      <?php endforeach; ?></tr>
    <?php endforeach; ?>
    </tbody>
    <?php if (!empty($out['totals'])): ?><tfoot><tr><?php foreach ($cols as $k => [$l, $t]): $v = $out['totals'][$k] ?? null; ?><td class="<?= in_array($t, ['num', 'dec', 'money', 'pct'], true) ? 'num ' : '' ?>strong"><?= e(is_numeric($v) ? $cellText($v, $t) : (string) $v) ?></td><?php endforeach; ?></tr></tfoot><?php endif; ?>
  </table></div>
  <p class="muted small"><?= count($rows) ?> line(s)</p><?php endif; ?>
</section>
<?php layout_end();
