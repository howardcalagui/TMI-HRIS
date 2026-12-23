<?php
/**
 * live_map.php — Live map (Monitoring & reports): today's attendance on a map.
 *   Work sites with their geofence (zone) and optional project route · each employee at the place of their LATEST punch
 *   today, coloured by status: checked in · late · on break · checked out · a red ring when the punch was outside the site
 *   or flagged. Counts, a list, filters (department, site, date up to 31 days back), refresh every 60 seconds.
 *   ?data=1&…  the same data as JSON for the refresh (same permission checks)
 * Privacy: the HRIS records a location only when someone clocks in or out — there is no continuous tracking; the map shows
 * where each person last punched. HR sees everyone (attendance.manage); supervisors see their own team; every page view is
 * audited. Map: Leaflet (assets/vendor/leaflet), tiles © OpenStreetMap contributors (includes/map_lib.php).
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/attendance_lib.php';
require_once __DIR__ . '/includes/map_lib.php';

$user = require_login();
ensure_permissions();
map_schema();
$isHr = user_can('attendance.manage');
$teamIds = (!$isHr && user_can('team.view')) ? array_map('intval', team_employee_ids($user)) : [];
if (!$isHr && !$teamIds) require_permission('attendance.manage');

$date = valid_date($_GET['date'] ?? '') ?? date('Y-m-d');
if ($date > date('Y-m-d') || $date < date('Y-m-d', strtotime('-31 days'))) $date = date('Y-m-d');
$dept = get_id('dept');
$site = get_id('site');

/** Employees, sites and counts for the map. Only what the map needs is returned. */
function lm_data(string $date, ?int $dept, ?int $site, bool $isHr, array $teamIds): array
{
    $w = ["deleted_at IS NULL", "employment_status IN ('active','on_leave')", company_filter('company_id')]; $p = [];
    if (!$isHr) { $w[] = 'id IN (' . db_in(count($teamIds)) . ')'; $p = $teamIds; }
    if ($dept) { $w[] = 'org_unit_id = ?'; $p[] = $dept; }
    $ids = array_map('intval', array_column(db_rows('SELECT id FROM employees WHERE ' . implode(' AND ', $w), $p), 'id'));
    $sites = [];
    foreach (db_rows('SELECT id, name, latitude, longitude, geofence_radius_m, route_path FROM work_locations WHERE is_active = 1 AND ' . company_filter('company_id') . ' ORDER BY name') as $s) {
        $route = json_decode((string) $s['route_path'], true);
        $sites[(int) $s['id']] = ['id' => (int) $s['id'], 'name' => $s['name'], 'lat' => $s['latitude'] !== null ? (float) $s['latitude'] : null,
                                  'lng' => $s['longitude'] !== null ? (float) $s['longitude'] : null, 'radius' => (int) $s['geofence_radius_m'], 'route' => is_array($route) ? $route : []];
    }
    $count = ['in' => 0, 'late' => 0, 'break' => 0, 'out' => 0, 'outside' => 0, 'not_in' => 0, 'off' => 0];
    $people = [];
    $emps = $ids ? att_employees($ids) : [];
    $byId = array_column($emps, null, 'id');
    $depts = [];
    foreach (db_rows('SELECT id, name FROM org_units WHERE ' . company_filter('company_id')) as $o) $depts[(int) $o['id']] = $o['name'];
    foreach ($emps ? att_days($emps, $date, $date, true) : [] as $d) {
        $e = $byId[(int) $d['employee_id']] ?? null;
        if (!$d['punches']) {
            if (in_array($d['status'], ['On leave', 'Rest day', 'Holiday', 'No schedule'], true)) $count['off']++; else $count['not_in']++;
            continue;
        }
        $steps = array_keys($d['punches']);
        $last = max($steps);
        $pu = $d['punches'][$last];
        if ($site && (int) $pu['work_location_id'] !== $site) continue;
        $status = in_array($last, [4, 6], true) ? 'out' : ($last === 2 ? 'break' : (((int) $d['calc']['late']) > 0 ? 'late' : 'in'));
        $outside = (isset($pu['within_geofence']) && $pu['within_geofence'] !== null && !(int) $pu['within_geofence']) || ($pu['status'] ?? '') === 'flagged';
        $count[$status]++;
        if ($outside) $count['outside']++;
        $lat = $pu['latitude'] !== null ? (float) $pu['latitude'] : null;
        $lng = $pu['longitude'] !== null ? (float) $pu['longitude'] : null;
        $at = $pu['work_location_id'] ? ($sites[(int) $pu['work_location_id']] ?? null) : null;
        $approx = false;
        if (($lat === null || $lng === null) && $at && $at['lat'] !== null) { $lat = $at['lat']; $lng = $at['lng']; $approx = true; }   // kiosk punch: shown at its site
        $people[] = ['name' => $d['last_name'] . ', ' . $d['first_name'], 'no' => $e['employee_no'] ?? '', 'dept' => $depts[(int) ($e['org_unit_id'] ?? 0)] ?? '',
                     'status' => $status, 'outside' => $outside, 'punch' => ATT_STEPS[$last]['label'] ?? 'Punch', 'time' => date('g:i A', strtotime($pu['punched_at'])),
                     'site' => $at['name'] ?? '', 'lat' => $lat, 'lng' => $lng, 'approx' => $approx,
                     'distance' => $pu['distance_from_site_m'] !== null ? (int) round((float) $pu['distance_from_site_m']) : null,
                     'accuracy' => $pu['gps_accuracy_m'] !== null ? (int) round((float) $pu['gps_accuracy_m']) : null];
    }
    usort($people, fn ($a, $b) => strcmp($a['name'], $b['name']));
    return ['date' => $date, 'asOf' => date('g:i:s A'), 'sites' => array_values($site ? array_intersect_key($sites, [$site => 1]) : $sites), 'people' => $people, 'count' => $count];
}

if (!empty($_GET['data'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if (!rate_limit('livemap:' . (int) $user['id'], 30, 60)) { http_response_code(429); echo json_encode(['error' => 'Too many refreshes.']); exit; }
    echo json_encode(lm_data($date, $dept, $site, $isHr, $teamIds));
    exit;
}

map_tiles_csp();
$data = lm_data($date, $dept, $site, $isHr, $teamIds);
audit((int) ($user['companies'][0] ?? 0) ?: null, (int) $user['id'], 'attendance_punches', 0, 'live_map_viewed', ['date' => $date, 'dept' => $dept, 'site' => $site, 'scope' => $isHr ? 'all' : 'team']);
$deptOpts = [];
foreach (db_rows("SELECT id, name FROM org_units WHERE unit_type = 'department' AND is_active = 1 AND " . company_filter('company_id') . ' ORDER BY name') as $o) $deptOpts[(int) $o['id']] = $o['name'];
$siteOpts = [];
foreach ($data['sites'] ?: db_rows('SELECT id, name FROM work_locations WHERE is_active = 1 AND ' . company_filter('company_id')) as $s) $siteOpts[(int) $s['id']] = $s['name'];
if ($site) foreach (db_rows('SELECT id, name FROM work_locations WHERE is_active = 1 AND ' . company_filter('company_id')) as $s) $siteOpts[(int) $s['id']] = $s['name'];
$v = '?v=' . (int) @filemtime(__DIR__ . '/assets/vendor/leaflet/leaflet.js');
layout_start('Live map', 'live_map', ['assets/vendor/leaflet/leaflet.css' . $v]);
?>
<section class="page-head"><div><h1>Live map</h1><p class="muted"><?= $isHr ? 'Everyone' : 'Your team' ?> on <?= e(fmt_date($date, 'l, F j, Y')) ?>, at the place of each person's latest clock punch. <span id="lmAsOf">Updated <?= e($data['asOf']) ?></span><?= $date === date('Y-m-d') ? ' · refreshes every minute' : '' ?>.</p></div>
  <form method="get" action="live_map.php" class="filters">
    <input class="input" type="date" name="date" value="<?= e($date) ?>" max="<?= e(date('Y-m-d')) ?>" min="<?= e(date('Y-m-d', strtotime('-31 days'))) ?>" aria-label="Date" onchange="this.form.submit()">
    <select class="input" name="dept" aria-label="Department" onchange="this.form.submit()"><?= ui_options($deptOpts, (string) $dept, 'All departments') ?></select>
    <select class="input" name="site" aria-label="Work site" onchange="this.form.submit()"><?= ui_options($siteOpts, (string) $site, 'All work sites') ?></select>
  </form></section>

<div class="kpis kpis--cards dl-kpis" id="lmKpis">
  <?php foreach (['in' => ['Checked in', 'kpi--ok'], 'late' => ['Late', 'kpi--warn'], 'break' => ['On break', 'kpi--info'], 'out' => ['Checked out', ''], 'outside' => ['Outside site', 'kpi--bad'], 'not_in' => ['Not in yet / absent', ''], 'off' => ['Off today', '']] as $k => [$l, $c]): ?>
    <div class="kpi <?= $c ?>"><span class="kpi__label"><?= e($l) ?></span><span class="kpi__value" data-count="<?= $k ?>"><?= (int) $data['count'][$k] ?></span></div>
  <?php endforeach; ?>
</div>

<section class="panel">
  <div class="panel__head"><h2 class="flex items-center gap-2"><?= icon('map-pin') ?>Live project map</h2></div>
  <div id="liveMap" class="live-map" role="region" aria-label="Map of work sites and employees' latest punches"></div>
  <ul class="live-map__legend" aria-label="Legend">
    <li><i class="lg lg--route"></i>Route</li><li><i class="lg lg--zone"></i>Zone (geofence)</li><li><i class="lg lg--in"></i>Checked in</li>
    <li><i class="lg lg--late"></i>Late</li><li><i class="lg lg--break"></i>On break</li><li><i class="lg lg--out"></i>Checked out</li><li><i class="lg lg--outside"></i>Outside site / flagged</li>
  </ul>
  <p class="muted small">Locations are recorded only at clock-in and clock-out — there is no continuous tracking. Kiosk punches are shown at the kiosk's site. Every view of this page is recorded in the audit log.</p>
</section>

<section class="panel"><h2>People on the map</h2>
  <div class="table-wrap"><table class="data" id="lmTable"><thead><tr><th scope="col">Employee</th><th scope="col">Status</th><th scope="col">Latest punch</th><th scope="col">Work site</th><th scope="col" class="num">Distance from site</th></tr></thead><tbody></tbody></table></div>
  <p class="empty" id="lmEmpty" hidden>No one has clocked in<?= $dept || $site ? ' for this selection' : '' ?> on this day.</p>
</section>

<script src="assets/vendor/leaflet/leaflet.js<?= $v ?>"></script>
<script>
(() => {
  const TILE = <?= json_encode(MAP_TILE_URL) ?>, ATTR = <?= json_encode(MAP_ATTRIBUTION) ?>;
  const LABEL = { in: "Checked in", late: "Late", break: "On break", out: "Checked out" };
  const COLOR = { in: "#16a34a", late: "#f59e0b", break: "#0ea5e9", out: "#6b7280" };
  const live = <?= json_encode($date === date('Y-m-d')) ?>, qs = new URLSearchParams(location.search);
  const map = L.map("liveMap", { scrollWheelZoom: false }).setView([17.6132, 121.727], 14);   // Tuguegarao until data loads
  L.tileLayer(TILE, { maxZoom: 19, attribution: ATTR }).addTo(map);
  const layer = L.layerGroup().addTo(map);
  let fitted = false;
  const el = (tag, text, cls) => { const x = document.createElement(tag); if (text != null) x.textContent = text; if (cls) x.className = cls; return x; };   // text only, never HTML
  const popup = (p) => {
    const box = el("div", null, "lm-pop");
    box.append(el("strong", p.name), el("div", (p.no ? p.no + " · " : "") + (p.dept || ""), "lm-pop__muted"));
    box.append(el("div", LABEL[p.status] + " — " + p.punch + " at " + p.time));
    if (p.site) box.append(el("div", "Site: " + p.site + (p.approx ? " (kiosk)" : "")));
    if (p.distance != null) box.append(el("div", p.distance + " m from the site" + (p.accuracy != null ? " · GPS ±" + p.accuracy + " m" : ""), "lm-pop__muted"));
    if (p.outside) box.append(el("div", "Outside the site or flagged — see Attendance exceptions", "lm-pop__bad"));
    return box;
  };
  const render = (d) => {
    layer.clearLayers();
    const pts = [];
    d.sites.forEach((s) => {
      if (s.route && s.route.length > 1) { L.polyline(s.route, { color: "#dc2626", weight: 4, opacity: .8 }).addTo(layer); s.route.forEach((r) => pts.push(r)); }
      if (s.lat == null) return;
      L.circle([s.lat, s.lng], { radius: s.radius, color: "#2563eb", weight: 1.5, fillOpacity: .08 }).addTo(layer).bindTooltip(s.name + " · " + s.radius + " m zone");
      pts.push([s.lat, s.lng]);
    });
    d.people.forEach((p) => {
      if (p.lat == null) return;
      L.circleMarker([p.lat, p.lng], { radius: 8, color: p.outside ? "#dc2626" : "#ffffff", weight: p.outside ? 3 : 2, fillColor: COLOR[p.status], fillOpacity: 1 })
        .addTo(layer).bindPopup(popup(p));
      pts.push([p.lat, p.lng]);
    });
    if (!fitted && pts.length) { map.fitBounds(pts, { padding: [36, 36], maxZoom: 17 }); fitted = true; }
    Object.entries(d.count).forEach(([k, n]) => { const x = document.querySelector('[data-count="' + k + '"]'); if (x) x.textContent = n; });
    const tb = document.querySelector("#lmTable tbody"); tb.textContent = "";
    d.people.forEach((p) => {
      const tr = document.createElement("tr");
      const who = el("td"); who.append(el("span", p.name, "emp-name"), el("span", (p.no || "") + (p.dept ? " · " + p.dept : ""), "emp-no"));
      const st = el("td"); st.append(el("span", LABEL[p.status], "chip chip--xs lm-chip lm-chip--" + p.status)); if (p.outside) st.append(el("span", " outside site", "neg small"));
      tr.append(who, st, el("td", p.punch + " · " + p.time), el("td", (p.site || "—") + (p.approx ? " (kiosk)" : "")), el("td", p.distance != null ? p.distance + " m" : "—", "num"));
      tb.append(tr);
    });
    document.getElementById("lmEmpty").hidden = d.people.length > 0;
    document.getElementById("lmAsOf").textContent = "Updated " + d.asOf;
  };
  render(<?= json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>);
  if (live) setInterval(async () => {
    if (document.hidden) return;                                   // no refresh while the tab is in the background
    qs.set("data", "1");
    try { const r = await fetch("live_map.php?" + qs.toString(), { credentials: "same-origin" }); if (r.ok) render(await r.json()); } catch (e) { /* keep the last view */ }
  }, 60000);
})();
</script>
<?php layout_end();
