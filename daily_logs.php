<?php
/**
 * daily_logs.php — Administrator / HR Head: live monitoring of one day's attendance.
 *   Who is in, late, on lunch, done, not yet in, absent, on leave · every punch with its selfie and source (kiosk or own device)
 *   ?date=YYYY-MM-DD&dept=ID · today refreshes itself every 60 seconds.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/attendance_lib.php';

$user = require_login();
ensure_permissions();
require_permission('reports.view');
$db = db();

$date = valid_date($_GET['date'] ?? '') ?? date('Y-m-d');
if ($date > date('Y-m-d')) $date = date('Y-m-d');
$isToday = $date === date('Y-m-d');
$dept = get_id('dept');
$emps = att_employees(null);
$depts = [];
$ids = implode(',', array_map(fn ($e) => (int) $e['org_unit_id'], array_filter($emps, fn ($e) => $e['org_unit_id']))) ?: '0';
foreach ($db->query("SELECT id, name FROM org_units WHERE id IN ($ids) ORDER BY name")->fetch_all(MYSQLI_ASSOC) as $d) $depts[(int) $d['id']] = $d['name'];
if ($dept) $emps = array_values(array_filter($emps, fn ($e) => (int) $e['org_unit_id'] === $dept));
$deptName = [];
foreach ($emps as $e) $deptName[(int) $e['id']] = $depts[(int) $e['org_unit_id']] ?? '';

$rows = att_days($emps, $date, $date, true);
// Devices (kiosks) for the "source" of each punch
$devices = [];
foreach ($db->query("SELECT id, name FROM devices WHERE " . company_filter('company_id'))->fetch_all(MYSQLI_ASSOC) as $d) $devices[(int) $d['id']] = $d['name'];

$live = function (array $r): string {
    if (!$r['punches']) return $r['status'];
    if ($r['final']) return $r['status'];
    return ATT_STATES[att_state_key(att_last_step($r['punches']))][0];
};
$k = ['scheduled' => 0, 'in' => 0, 'working' => 0, 'lunch' => 0, 'done' => 0, 'late' => 0, 'notyet' => 0, 'absent' => 0, 'leave' => 0, 'flagged' => 0];
$feed = [];
foreach ($rows as &$r) {
    $s = $r['schedule'];
    if ($s && !$s['rest']) $k['scheduled']++;
    $r['live'] = $live($r);
    if ($r['punches']) {
        $k['in']++;
        $last = att_last_step($r['punches']);
        if (!$r['final'] && in_array($last, [1, 3, 5], true)) $k['working']++;
        if (!$r['final'] && $last === 2) $k['lunch']++;
        if ($last >= 4) $k['done']++;
        foreach ($r['punches'] as $step => $p) {
            $feed[] = ['row' => $r, 'step' => $step, 'p' => $p];
            if ($p['status'] === 'flagged') $k['flagged']++;
        }
    }
    if ($r['calc']['late']) $k['late']++;
    if ($r['status'] === 'Not yet in') $k['notyet']++;
    if ($r['status'] === 'Absent') $k['absent']++;
    if ($r['status'] === 'On leave') $k['leave']++;
}
unset($r);
usort($feed, fn ($a, $b) => strcmp($b['p']['punched_at'], $a['p']['punched_at']));
// Order: problems first, then working, then the rest
$rank = ['Absent' => 0, 'Not yet in' => 1, 'Incomplete' => 2, 'Late' => 3, 'Late · Undertime' => 3, 'Half day' => 4, 'Undertime' => 4];
usort($rows, fn ($a, $b) => [($rank[$a['status']] ?? 9), $a['last_name']] <=> [($rank[$b['status']] ?? 9), $b['last_name']]);
$filter = (string) ($_GET['show'] ?? '');
$filters = ['' => 'Everyone', 'in' => 'Timed in', 'late' => 'Late', 'notyet' => 'Not yet in / absent', 'flagged' => 'For review'];
if (!isset($filters[$filter])) $filter = '';
$shown = array_values(array_filter($rows, fn ($r) => match ($filter) {
    'in' => (bool) $r['punches'],
    'late' => $r['calc']['late'] > 0,
    'notyet' => in_array($r['status'], ['Not yet in', 'Absent'], true),
    'flagged' => $r['flagged'],
    default => true,
}));
$q = fn (array $o) => 'daily_logs.php?' . http_build_query(array_filter(array_merge(['date' => $date, 'dept' => $dept, 'show' => $filter], $o), fn ($v) => $v !== null && $v !== ''));
$cell = function (?array $p): string {
    if (!$p) return '<span class="t-empty">—</span>';
    $t = e(date('g:i A', strtotime($p['punched_at'])));
    return '<span class="nowrap' . ($p['status'] === 'flagged' ? ' neg' : '') . '">' . $t . '</span>';
};
layout_start('Daily logs', 'daily_logs');
?>
<section class="page-head"><div>
  <h1>Daily logs</h1>
  <p class="muted"><?= e(fmt_date($date, 'l, F j, Y')) ?><?= $isToday ? ' · <span id="dlUpdated">updated ' . e(date('g:i:s A')) . '</span>' : '' ?></p></div>
  <form method="get" action="daily_logs.php" class="filters">
    <a class="btn btn--ghost btn--sm" href="<?= e($q(['date' => date('Y-m-d', strtotime("$date -1 day"))])) ?>" aria-label="Previous day" data-no-icon><?= icon('arrow-left') ?></a>
    <input class="input" type="date" name="date" value="<?= e($date) ?>" max="<?= date('Y-m-d') ?>" aria-label="Date" onchange="this.form.submit()">
    <?php if (!$isToday): ?><a class="btn btn--ghost btn--sm" href="<?= e($q(['date' => date('Y-m-d', strtotime("$date +1 day"))])) ?>" aria-label="Next day" data-no-icon><?= icon('arrow-right') ?></a>
      <a class="btn btn--ghost btn--sm" href="<?= e($q(['date' => date('Y-m-d')])) ?>">Today</a><?php endif; ?>
    <?php if ($depts): ?><select class="input" name="dept" aria-label="Department" onchange="this.form.submit()"><?= ui_options($depts, $dept ?? '', 'All departments') ?></select><?php endif; ?>
    <?php if ($filter): ?><input type="hidden" name="show" value="<?= e($filter) ?>"><?php endif; ?>
    <?php if ($isToday): ?><label class="check"><input type="checkbox" id="dlAuto" checked> Auto-refresh</label><?php endif; ?>
  </form>
</section>

<div class="kpis kpis--cards dl-kpis">
  <a class="kpi" href="<?= e($q(['show' => ''])) ?>"><span class="kpi__label">Scheduled</span><span class="kpi__value"><?= $k['scheduled'] ?></span></a>
  <a class="kpi kpi--info" href="<?= e($q(['show' => 'in'])) ?>"><span class="kpi__label">Timed in</span><span class="kpi__value"><?= $k['in'] ?></span></a>
  <?php if ($isToday): ?><div class="kpi"><span class="kpi__label">Working now · on lunch</span><span class="kpi__value"><?= $k['working'] ?> · <?= $k['lunch'] ?></span></div><?php endif; ?>
  <a class="kpi kpi--warn" href="<?= e($q(['show' => 'late'])) ?>"><span class="kpi__label">Late</span><span class="kpi__value"><?= $k['late'] ?></span></a>
  <a class="kpi kpi--bad" href="<?= e($q(['show' => 'notyet'])) ?>"><span class="kpi__label"><?= $isToday ? 'Not yet in' : 'Absent' ?></span><span class="kpi__value"><?= $isToday ? $k['notyet'] + $k['absent'] : $k['absent'] ?></span></a>
  <div class="kpi kpi--violet"><span class="kpi__label">On leave</span><span class="kpi__value"><?= $k['leave'] ?></span></div>
  <a class="kpi kpi--bad" href="<?= e($q(['show' => 'flagged'])) ?>"><span class="kpi__label">Punches for review</span><span class="kpi__value"><?= $k['flagged'] ?></span></a>
</div>

<div class="grid gap-5 xl:grid-cols-4">
  <section class="panel xl:col-span-3">
    <div class="panel__head"><h2><?= e($filters[$filter]) ?></h2><span class="muted small"><?= count($shown) ?> employee(s)</span></div>
    <?php if (!$shown): ?><p class="empty">Nobody to show.</p><?php else: ?>
    <div class="table-wrap"><table class="data data--log" data-datatable data-page-length="50" data-order='[]'>
      <thead><tr><th scope="col">Employee</th><th scope="col">Schedule</th><th scope="col">AM In</th><th scope="col">AM Out</th><th scope="col">PM In</th><th scope="col">PM Out</th><th scope="col">OT</th>
        <th scope="col" class="num">Late</th><th scope="col" class="num">Hours</th><th scope="col">Now</th></tr></thead>
      <tbody>
      <?php foreach ($shown as $r): $p = $r['punches']; $c = $r['calc']; ?>
        <tr><td data-order="<?= e($r['last_name']) ?>"><span class="emp-name"><?= e($r['last_name'] . ', ' . $r['first_name']) ?></span><span class="emp-no"><?= e($r['employee_no'] . ($deptName[$r['employee_id']] ? ' · ' . $deptName[$r['employee_id']] : '')) ?></span></td>
          <td class="nowrap small"><?= e(att_schedule_text($r['schedule'], true)) ?></td>
          <td><?= $cell($p[1] ?? null) ?></td><td><?= $cell($p[2] ?? null) ?></td><td><?= $cell($p[3] ?? null) ?></td><td><?= $cell($p[4] ?? null) ?></td>
          <td class="nowrap"><?= isset($p[5]) ? $cell($p[5]) . '–' . (isset($p[6]) ? $cell($p[6]) : '…') : '<span class="t-empty">—</span>' ?></td>
          <td class="num<?= $c['late'] ? ' neg' : '' ?>" data-order="<?= $c['late'] ?>"><?= e(att_hm($c['late'])) ?></td>
          <td class="num" data-order="<?= $c['total'] ?>"><?= e(att_hm($c['total'])) ?></td>
          <td><?= att_chip(isset(ATT_DAY_CHIPS[$r['live']]) ? $r['live'] : $r['status']) ?><?= isset(ATT_DAY_CHIPS[$r['live']]) ? '' : '<span class="emp-no">' . e($r['live']) . '</span>' ?><?= $r['flagged'] ? '<span class="emp-no neg">For review</span>' : '' ?></td></tr>
      <?php endforeach; ?>
      </tbody></table></div><?php endif; ?>
  </section>

  <section class="panel">
    <div class="panel__head"><h2>Live feed</h2><span class="muted small"><?= count($feed) ?> punch(es)</span></div>
    <?php if (!$feed): ?><p class="empty">No punches yet.</p><?php else: ?>
    <ul class="feed">
      <?php foreach (array_slice($feed, 0, 40) as $f): $p = $f['p']; $r = $f['row']; ?>
        <li class="feed__item<?= $p['status'] === 'flagged' ? ' is-flagged' : '' ?>">
          <?php if ($p['snapshot_path']): ?><a href="private_file.php?punch=<?= (int) $p['id'] ?>" target="_blank" rel="noopener"><img src="private_file.php?punch=<?= (int) $p['id'] ?>" alt="" loading="lazy" onerror="this.parentNode.replaceWith(Object.assign(document.createElement('span'),{className:'feed__noimg',textContent:'—'}))"></a><?php else: ?><span class="feed__noimg"><?= icon('camera') ?></span><?php endif; ?>
          <div><strong><?= e($r['first_name'] . ' ' . $r['last_name']) ?></strong>
            <span class="feed__what feed__what--<?= ATT_STEPS[$f['step']]['dir'] ?>"><?= e(ATT_STEPS[$f['step']]['label']) ?></span>
            <small><?= e($p['device_id'] && isset($devices[(int) $p['device_id']]) ? 'Kiosk · ' . $devices[(int) $p['device_id']] : 'Own device') ?>
              · <?= $p['verification_result'] === 'verified' ? 'face ✓' : e(str_replace('_', ' ', (string) $p['verification_result'])) ?><?= $p['status'] === 'flagged' ? ' · <span class="neg">for review</span>' : '' ?></small></div>
          <time datetime="<?= e(date('c', strtotime($p['punched_at']))) ?>"><?= e(date('g:i A', strtotime($p['punched_at']))) ?></time>
        </li>
      <?php endforeach; ?>
    </ul><?php endif; ?>
    <p class="small mt-3"><a href="reports.php?type=summary&amp;from=<?= e($date) ?>&amp;to=<?= e($date) ?>">Reports</a> · <a href="timelog.php?from=<?= e($date) ?>&amp;to=<?= e($date) ?>">Time log</a></p>
  </section>
</div>
<?php if ($isToday): ?>
<script>
(() => {
  // Refresh every 60 s while the page is visible (keeps the scroll position)
  const box = document.getElementById("dlAuto");
  const key = "hris-dl-auto";
  try { if (localStorage.getItem(key) === "0") box.checked = false; } catch (e) {}
  box.addEventListener("change", () => { try { localStorage.setItem(key, box.checked ? "1" : "0"); } catch (e) {} });
  setInterval(() => {
    if (!box.checked || document.hidden || document.activeElement?.matches("input, select, textarea")) return;
    try { sessionStorage.setItem("hris-dl-scroll", String(window.scrollY)); } catch (e) {}
    location.reload();
  }, 60000);
  try { const y = Number(sessionStorage.getItem("hris-dl-scroll")); if (y) { window.scrollTo(0, y); sessionStorage.removeItem("hris-dl-scroll"); } } catch (e) {}
})();
</script>
<?php endif;
layout_end();
