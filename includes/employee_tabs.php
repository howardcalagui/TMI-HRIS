<?php
/**
 * employee_tabs.php — renders the Summary and Dashboard tabs of register_employee.php (included from there, after the
 * filters were checked: $tab, $branch, $branchList, $branchNames, $multiCompany, $user). Read-only. See employee_insights.php.
 */
declare(strict_types=1);

$counts = ei_counts($branch);
$branchLabel = $branch === 'none' ? 'Employees without a branch' : ($branch !== '' ? (string) ($branchNames[(int) $branch] ?? '') : 'All branches');
$asOf = date('F j, Y');
// link to the employee list with the given filters (the tab's Branch filter is kept unless the link sets one)
$listUrl = function (array $f) use ($branch): string {
    if ($branch !== '' && !isset($f['branch'])) $f['branch'] = $branch;
    return 'register_employee.php?' . http_build_query(array_filter($f, fn ($v) => $v !== '' && $v !== null));
};

// ---------- Summary: CSV export ----------
if ($tab === 'summary' && ($_GET['export'] ?? '') === 'csv') {
    $sum = ei_summary($counts);
    audit(null, (int) $user['id'], 'reports', 0, 'report_export', ['report' => 'employee_summary', 'branch' => $branchLabel]);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="employee-summary_' . date('Y-m-d') . '.csv"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, array_map('csv_safe', ['Employee summary report', $branchLabel, 'As of ' . $asOf]));
    foreach ($sum as [$title, $rd, $cd, $pv, $note]) {
        fputcsv($out, []);
        fputcsv($out, array_map('csv_safe', [$title . ' — ' . $note]));
        fputcsv($out, array_map('csv_safe', array_merge([ucfirst($rd)], array_values($pv['cols']), ['Total'])));
        foreach ($pv['rows'] as $row) fputcsv($out, array_map('csv_safe', array_merge([$row['label']], array_map(fn ($ck) => (int) ($row['cells'][$ck] ?? 0), array_keys($pv['cols'])), [$row['total']])));
        fputcsv($out, array_merge(['Total'], array_map(fn ($ck) => (int) ($pv['colTotals'][$ck] ?? 0), array_keys($pv['cols'])), [$pv['total']]));
    }
    fclose($out);
    exit;
}

$title = $tab === 'summary' ? 'Employee summary' : 'Employee dashboard';
layout_start($title, 'employees');
?>
<section class="page-head">
  <div>
    <h1>Employees</h1>
    <p class="muted"><?= $tab === 'summary' ? 'Summary report' : 'Dashboard' ?> · <?= e($branchLabel) ?> · as of <?= e($asOf) ?></p>
  </div>
  <?php if ($tab === 'summary'): ?>
  <div class="page-actions no-print">
    <a class="btn btn--ghost" href="<?= e('register_employee.php?' . http_build_query(array_filter(['tab' => 'summary', 'branch' => $branch, 'export' => 'csv']))) ?>">Export CSV</a>
    <button class="btn btn--ghost" type="button" onclick="window.print()">Print</button>
  </div>
  <?php endif; ?>
</section>
<?php emp_tabs_nav($tab, $branch); ?>

<section class="panel no-print emp-tabfilter">
  <form class="filters" method="get" action="register_employee.php">
    <input type="hidden" name="tab" value="<?= e($tab) ?>">
    <label for="tbranch" class="emp-tabfilter__label">Branch</label>
    <select class="input" id="tbranch" name="branch" onchange="this.form.submit()">
      <option value="">All branches</option>
      <?php foreach ($branchList as $b): ?>
        <option value="<?= (int) $b['id'] ?>"<?= $branch === (string) $b['id'] ? ' selected' : '' ?>><?= e($b['name'] . ($multiCompany ? ' — ' . $b['company_name'] : '')) ?></option>
      <?php endforeach; ?>
      <?php if (!empty($branchSelectedOld)): ?><option value="<?= (int) $branchSelectedOld['id'] ?>" selected><?= e($branchSelectedOld['name']) ?></option><?php endif; ?>
      <option value="none"<?= $branch === 'none' ? ' selected' : '' ?>>No branch assigned</option>
    </select>
    <noscript><button class="btn btn--ghost btn--sm" type="submit">Show</button></noscript>
  </form>
</section>

<?php if ($tab === 'summary'):
    $sum = ei_summary($counts);
    $all = $sum['branch_status'][3]['total'];
    $cur = $sum['branch_type'][3]['total']; ?>
<div class="kpis kpis--cards mb-5">
  <div class="kpi"><span class="kpi__label">Employee records</span><span class="kpi__value"><?= $all ?></span></div>
  <div class="kpi kpi--info"><span class="kpi__label">Current (active, on leave)</span><span class="kpi__value"><?= $cur ?></span></div>
  <div class="kpi"><span class="kpi__label">Branches</span><span class="kpi__value"><?= count(array_filter(array_keys($sum['branch_status'][3]['rows']), fn ($k) => (string) $k !== '0')) ?></span></div>
  <div class="kpi kpi--violet"><span class="kpi__label">Positions filled</span><span class="kpi__value"><?= count(array_filter(array_keys($sum['position_branch'][3]['rows']), fn ($k) => (string) $k !== '0')) ?></span></div>
  <div class="kpi"><span class="kpi__label">Employment types</span><span class="kpi__value"><?= count($sum['type_status'][3]['rows']) ?></span></div>
</div>
  <?php if (!$all): ?>
    <section class="panel"><p class="empty">No employees<?= $branch !== '' ? ' in this branch' : '' ?> yet.</p></section>
  <?php endif; ?>
<div class="emp-sum-grid">
<?php foreach ($sum as $key => [$stitle, $rd, $cd, $pv, $note]):
    if (!$pv['total']) continue;
    $currentOnly = str_starts_with($note, 'Current');
    $link = function (array $f) use ($listUrl, $currentOnly): string {
        if (!isset($f['status'])) $f['status'] = $currentOnly ? 'current' : 'all';   // the list shows exactly what the table counted
        return $listUrl($f);
    }; ?>
  <section class="panel emp-sum emp-sum--<?= e($key) ?>">
    <header class="emp-sum__head"><h2><?= e($stitle) ?></h2><span class="muted"><?= e($note) ?></span></header>
    <div class="table-wrap">
      <table class="data emp-sum__table">
        <thead><tr><th scope="col"><?= e(ucfirst($rd === 'type' ? 'employment type' : $rd)) ?></th>
          <?php foreach ($pv['cols'] as $ck => $cl): ?><th scope="col" class="num"><?= e($cl) ?></th><?php endforeach; ?>
          <th scope="col" class="num">Total</th></tr></thead>
        <tbody>
        <?php foreach ($pv['rows'] as $rk => $row): $rf = ei_filter($rd, (string) $rk); ?>
          <tr>
            <th scope="row"><?= e($row['label']) ?></th>
            <?php foreach ($pv['cols'] as $ck => $cl): $n = (int) ($row['cells'][$ck] ?? 0); ?>
              <td class="num"><?= $n ? '<a href="' . e($link($rf + ei_filter($cd, (string) $ck))) . '" title="' . e($row['label'] . ' · ' . $cl) . '">' . $n . '</a>' : '<span class="muted">—</span>' ?></td>
            <?php endforeach; ?>
            <td class="num emp-sum__total"><a href="<?= e($link($rf)) ?>"><?= (int) $row['total'] ?></a></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr><th scope="row">Total</th>
          <?php foreach ($pv['cols'] as $ck => $cl): ?><td class="num"><a href="<?= e($link(ei_filter($cd, (string) $ck))) ?>"><?= (int) ($pv['colTotals'][$ck] ?? 0) ?></a></td><?php endforeach; ?>
          <td class="num emp-sum__total"><a href="<?= e($link([])) ?>"><?= (int) $pv['total'] ?></a></td></tr></tfoot>
      </table>
    </div>
  </section>
<?php endforeach; ?>
</div>
<p class="muted emp-sum-note">Click a number to see those employees. Deleted records are not counted. Report generated <?= e(date('F j, Y g:i A')) ?> by <?= e((string) ($user['name'] ?? '')) ?>.</p>

<?php else:   // ---------- Dashboard ----------
    $d = ei_dashboard($branch, $counts);
    $k = $d['kpi'];
    $pct = $k['current'] ? round($k['enrolled'] * 100 / $k['current']) : 0;
    $tile = fn (string $label, $value, string $href, string $mod = '') => '<a class="kpi emp-kpi' . ($mod ? ' kpi--' . $mod : '') . '" href="' . e($href) . '"><span class="kpi__label">' . e($label) . '</span><span class="kpi__value">' . $value . '</span></a>';
?>
<div class="kpis kpis--cards mb-5 emp-kpis">
  <?= $tile('Current employees', $k['current'], $listUrl(['status' => 'current'])) ?>
  <?= $tile('Active', (int) ($k['active'] ?? 0), $listUrl(['status' => 'active']), 'ok') ?>
  <?= $tile('On leave', (int) ($k['on_leave'] ?? 0), $listUrl(['status' => 'on_leave']), 'info') ?>
  <?= $tile('Inactive', (int) ($k['inactive'] ?? 0), $listUrl(['status' => 'inactive']), 'warn') ?>
  <?= $tile('Separated', (int) ($k['separated'] ?? 0), $listUrl(['status' => 'separated']), 'bad') ?>
  <?= $tile('New hires this month', $k['new_month'], '#empRecent', 'violet') ?>
  <?= $tile('Regular', $k['regular'], $listUrl(['type' => 'regular', 'status' => 'current'])) ?>
  <?= $tile('Probationary', $k['probationary'], $listUrl(['type' => 'probationary', 'status' => 'current']), 'warn') ?>
  <?= $tile('Face enrolled', $k['enrolled'] . ' <small>(' . $pct . '%)</small>', $listUrl(['face' => 'enrolled', 'status' => 'current']), 'ok') ?>
</div>

<?php if (!$k['current'] && !array_sum(array_column($d['chart']['statuses'], 'n'))): ?>
  <section class="panel"><p class="empty">No employees<?= $branch !== '' ? ' in this branch' : '' ?> yet.</p></section>
<?php else: ?>
<section class="panel">
  <div class="charts emp-charts">
    <figure class="emp-chart--wide"><figcaption>Current employees by branch and type</figcaption><div class="chart"><canvas id="empBranch" role="img" aria-label="Current employees by branch and employment type"></canvas></div></figure>
    <figure><figcaption>Employment type</figcaption><div class="chart chart--donut"><canvas id="empType" role="img" aria-label="Current employees by employment type"></canvas></div></figure>
    <figure><figcaption>Status (all records)</figcaption><div class="chart chart--donut"><canvas id="empStatus" role="img" aria-label="Employee records by status"></canvas></div></figure>
    <figure><figcaption>Top positions</figcaption><div class="chart"><canvas id="empPos" role="img" aria-label="Current employees in the top positions"></canvas></div></figure>
    <figure class="emp-chart--wide"><figcaption>Hires and separations · last 12 months</figcaption><div class="chart"><canvas id="empTrend" role="img" aria-label="Hires and separations per month"></canvas></div></figure>
  </div>
  <p class="muted emp-sum-note">Click a bar or a slice to see those employees.</p>
</section>
<?php endif; ?>

<div class="emp-lists">
  <section class="panel">
    <h2 class="emp-list__title">Probation ending in the next 30 days</h2>
    <?php if (!$d['probation']): ?><p class="muted">None.</p><?php else: ?>
    <ul class="emp-list">
      <?php foreach ($d['probation'] as $r): ?>
        <li><a href="register_employee.php?action=view&id=<?= (int) $r['id'] ?>"><?= e($r['last_name'] . ', ' . $r['first_name']) ?></a>
          <span class="muted"><?= e(($r['position'] ?? 'No position') . ' · ' . ($r['branch'] ?? 'No branch')) ?></span>
          <span class="chip chip--consent"><?= e(date('M j', strtotime($r['probation_end_date']))) ?></span></li>
      <?php endforeach; ?>
    </ul><?php endif; ?>
  </section>
  <section class="panel" id="empRecent">
    <h2 class="emp-list__title">Newest hires</h2>
    <?php if (!$d['recent']): ?><p class="muted">None.</p><?php else: ?>
    <ul class="emp-list">
      <?php foreach ($d['recent'] as $r): ?>
        <li><a href="register_employee.php?action=view&id=<?= (int) $r['id'] ?>"><?= e($r['last_name'] . ', ' . $r['first_name']) ?></a>
          <span class="muted"><?= e(($r['position'] ?? 'No position') . ' · ' . ($r['branch'] ?? 'No branch') . ' · ' . ($d['typeLabel'])($r['employment_type'])) ?></span>
          <span class="chip chip--ready"><?= e(date('M j, Y', strtotime($r['date_hired']))) ?></span></li>
      <?php endforeach; ?>
    </ul><?php endif; ?>
  </section>
</div>
<script type="application/json" id="empDashData"><?= json_encode($d['chart'] + ['branch' => $branch], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<?php endif; ?>
<?php layout_end($tab === 'dashboard' ? ['assets/vendor/chart.umd.min.js', 'assets/employee_insights.js'] : []);
