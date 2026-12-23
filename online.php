<?php
/**
 * online.php — Who's online (Administration): users signed in now, for the Super Admin (Owner) and HR Supervisor
 * (permission users.online; other levels when the Owner ticks it in Access levels).
 *   Online / Idle · name, Employee ID, department, position, access level · current page · last activity · signed in at,
 *   duration · device (browser, system) and IP · today's sign-ins with how each session ended · counts per department.
 *   End session: the person is signed out on their next click (same rules as managing that account; audited).
 * Scope: the Super Admin sees everyone; others see users of the companies they may view.
 * Auto-refresh every 30 s only while the page is visible and the viewer is active (so it never keeps an idle session alive).
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/accounts.php';
require_once __DIR__ . '/includes/presence_lib.php';

$user = require_login();
ensure_permissions();
require_permission('users.online');
presence_schema();
presence_sweep();
$myKey = hash('sha256', (string) ($_SESSION['presence_key'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect('online.php'); }
    if (($_POST['op'] ?? '') === 'end') {
        $sid = post_id('session') ?? 0;
        $s = db_row('SELECT s.*, u.employee_id FROM user_sessions s JOIN users u ON u.id = s.user_id WHERE s.id = ? AND s.ended_at IS NULL', [$sid]);
        $acct = $s && $s['employee_id'] ? account_for_employee((int) $s['employee_id']) : null;
        if (!$s) flash('bad', 'That session already ended.');
        elseif ($s['session_key'] === $myKey || (int) $s['user_id'] === (int) $user['id']) flash('bad', 'Use Sign out for your own session.');
        elseif (!$acct || !can_manage_account($acct) || (!is_super_admin() && !array_intersect(array_map('intval', array_column(db_rows('SELECT company_id FROM user_roles WHERE user_id = ?', [(int) $s['user_id']]), 'company_id')), allowed_company_ids()))) {
            flash('bad', 'You may not end this person\'s session.');
        } else {
            db_exec("UPDATE user_sessions SET ended_at = NOW(), ended_reason = 'ended_by_admin', ended_by = ? WHERE id = ? AND ended_at IS NULL", [(int) $user['id'], $sid]);
            audit(null, (int) $user['id'], 'users', (int) $s['user_id'], 'session_ended_by_admin', ['session' => $sid, 'ip' => $s['ip_address']]);
            flash('ok', 'Session ended. ' . ($acct['name'] ?? 'The person') . ' is signed out on their next click.');
        }
    }
    redirect('online.php' . (($_POST['back'] ?? '') !== '' && preg_match('/^\?[A-Za-z0-9_=&%.\-]*$/', (string) $_POST['back']) ? $_POST['back'] : ''));
}

/** Sessions the viewer may see: the Super Admin everyone; others the users of their companies. $todayOnly: sessions started today. */
function online_sessions(bool $todayOnly): array
{
    return db_rows('SELECT s.*, u.name AS user_name, e.employee_no, e.first_name, e.last_name, ou.name AS dept, p.title AS position, e.org_unit_id
                    FROM user_sessions s JOIN users u ON u.id = s.user_id LEFT JOIN employees e ON e.id = u.employee_id
                    LEFT JOIN org_units ou ON ou.id = e.org_unit_id LEFT JOIN positions p ON p.id = e.position_id
                    WHERE (' . (is_super_admin() ? '1 = 1' : 's.user_id IN (SELECT ur.user_id FROM user_roles ur WHERE ' . company_filter('ur.company_id') . ')') . ')
                      AND ' . ($todayOnly ? 's.started_at >= CURDATE() ORDER BY s.started_at DESC LIMIT 300' : 's.ended_at IS NULL ORDER BY s.last_seen_at DESC'));
}
$dept = get_id('dept');
$status = in_array($_GET['status'] ?? '', ['online', 'idle'], true) ? $_GET['status'] : '';
$q = trim(limit_text((string) ($_GET['q'] ?? ''), 60));
$active = online_sessions(false);
$today = online_sessions(true);
$levels = role_labels();
$roleOf = [];
foreach (db_rows('SELECT ur.user_id, r.name FROM user_roles ur JOIN roles r ON r.id = ur.role_id') as $r) $roleOf[(int) $r['user_id']][] = $r['name'];
$now = time();
$state = fn (array $s) => ($now - strtotime($s['last_seen_at'])) <= PRESENCE_ONLINE_MINUTES * 60 ? 'online' : 'idle';
$ago = function (string $t) use ($now): string { $m = intdiv(max(0, $now - strtotime($t)), 60); return $m < 1 ? 'just now' : ($m < 60 ? "$m min ago" : intdiv($m, 60) . ' h ' . ($m % 60) . ' min ago'); };
$dur = function (string $a, ?string $b = null) use ($now): string { $m = intdiv(max(0, ($b ? strtotime($b) : $now) - strtotime($a)), 60); return $m < 60 ? "$m min" : intdiv($m, 60) . ' h ' . ($m % 60) . ' min'; };
$name = fn (array $s) => $s['first_name'] ? $s['first_name'] . ' ' . $s['last_name'] : (string) $s['user_name'];
$shown = array_values(array_filter($active, fn ($s) => (!$dept || (int) $s['org_unit_id'] === $dept) && (!$status || $state($s) === $status)
                                                        && ($q === '' || stripos($name($s) . ' ' . $s['employee_no'], $q) !== false)));
// counts are PEOPLE (one person may have several sessions, e.g. a PC and a phone); online wins over idle
$best = []; $deptOf = [];
foreach ($active as $s) {
    $u = (int) $s['user_id']; $st = $state($s);
    if (!isset($best[$u]) || $st === 'online') $best[$u] = $st;
    $deptOf[$u] = $s['dept'] ?: 'No department';
}
$cnt = ['online' => count(array_keys($best, 'online', true)), 'idle' => count(array_keys($best, 'idle', true))];
$byDept = array_count_values($deptOf);
arsort($byDept);
$todayUsers = count(array_unique(array_column($today, 'user_id')));
$endedAdmin = count(array_filter($today, fn ($s) => $s['ended_reason'] === 'ended_by_admin'));
$deptOpts = [];
foreach (db_rows("SELECT id, name FROM org_units WHERE unit_type = 'department' AND is_active = 1 AND " . company_filter('company_id') . ' ORDER BY name') as $o) $deptOpts[(int) $o['id']] = $o['name'];
$back = '?' . http_build_query(array_filter(['dept' => $dept, 'status' => $status, 'q' => $q]));
/** May the viewer end this session? (same rules as the End action above) */
$canEnd = function (array $s) use ($user, $myKey): bool {
    if ($s['session_key'] === $myKey || (int) $s['user_id'] === (int) $user['id']) return false;
    $eid = (int) db_value('SELECT employee_id FROM users WHERE id = ?', [(int) $s['user_id']]);
    $acct = $eid ? account_for_employee($eid) : null;
    return $acct && can_manage_account($acct);
};

layout_start("Who's online", 'online');
?>
<section class="page-head"><div><h1>Who's online</h1>
  <p class="muted"><?= is_super_admin() ? 'Everyone signed in to the HRIS' : 'People of your companies signed in to the HRIS' ?> · online = active in the last <?= PRESENCE_ONLINE_MINUTES ?> minutes; idle sessions end after <?= SESSION_IDLE_MINUTES ?> minutes · <span id="olUpdated">updated <?= e(date('g:i:s A')) ?></span></p></div>
  <form method="get" action="online.php" class="filters">
    <input class="input" type="search" name="q" value="<?= e($q) ?>" placeholder="Name or Employee ID" aria-label="Search">
    <select class="input" name="dept" aria-label="Department" onchange="this.form.submit()"><?= ui_options($deptOpts, (string) $dept, 'All departments') ?></select>
    <select class="input" name="status" aria-label="Status" onchange="this.form.submit()"><?= ui_options(['online' => 'Online', 'idle' => 'Idle'], $status, 'Online and idle') ?></select>
  </form></section>

<div id="olLive">
<div class="kpis kpis--cards dl-kpis">
  <div class="kpi kpi--ok"><span class="kpi__label">Online now (people)</span><span class="kpi__value"><?= (int) $cnt['online'] ?></span><span class="kpi__sub"><?= count($active) ?> open session(s)</span></div>
  <div class="kpi kpi--warn"><span class="kpi__label">Idle</span><span class="kpi__value"><?= (int) $cnt['idle'] ?></span></div>
  <div class="kpi kpi--info"><span class="kpi__label">Signed in today</span><span class="kpi__value"><?= (int) $todayUsers ?></span></div>
  <div class="kpi"><span class="kpi__label">Sessions ended by an administrator today</span><span class="kpi__value"><?= (int) $endedAdmin ?></span></div>
</div>
<?php if ($byDept): ?><p class="ol-depts"><?php foreach ($byDept as $d => $n): ?><span class="chip chip--muted chip--xs"><?= e($d) ?> · <?= (int) $n ?></span> <?php endforeach; ?></p><?php endif; ?>

<section class="panel"><h2>Signed in now</h2>
  <?php if (!$shown): ?><p class="empty">Nobody<?= $dept || $status || $q !== '' ? ' matching these filters' : ' else' ?> is signed in right now.</p><?php else: ?>
  <div class="table-wrap"><table class="data"><thead><tr><th scope="col">Person</th><th scope="col">Department</th><th scope="col">Access level</th><th scope="col">Status</th><th scope="col">Now on</th><th scope="col">Signed in</th><th scope="col">Device</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead><tbody>
  <?php foreach ($shown as $s): $st = $state($s); $mine = $s['session_key'] === $myKey; ?>
    <tr<?= $mine ? ' class="ol-me"' : '' ?>>
      <td><span class="emp-name"><span class="ol-dot ol-dot--<?= $st ?>" aria-hidden="true"></span><?= e($name($s)) ?><?= $mine ? ' <span class="chip chip--ready chip--xs">You</span>' : '' ?></span><span class="emp-no"><?= e((string) ($s['employee_no'] ?? '')) ?><?= $s['position'] ? ' · ' . e($s['position']) : '' ?></span></td>
      <td><?= e((string) ($s['dept'] ?: '—')) ?></td>
      <td class="small"><?= e(implode(', ', array_map(fn ($r) => $levels[$r] ?? $r, array_unique($roleOf[(int) $s['user_id']] ?? [])))) ?></td>
      <td><?= $st === 'online' ? ui_chip('active', 'Online') : ui_chip('pending', 'Idle') ?><span class="emp-no"><?= e($ago($s['last_seen_at'])) ?></span></td>
      <td><?= e((string) ($s['last_title'] ?: $s['last_page'] ?: '—')) ?></td>
      <td><?= e(date('g:i A', strtotime($s['started_at']))) ?><span class="emp-no"><?= e($dur($s['started_at'])) ?></span></td>
      <td class="small"><?= e(presence_device($s['user_agent'])) ?><span class="emp-no mono"><?= e((string) $s['ip_address']) ?></span></td>
      <td class="actions"><?php if ($canEnd($s)): ?><?= ui_post_button('online.php', ['op' => 'end', 'session' => (int) $s['id'], 'back' => $back], 'End session', 'btn btn--ghost btn--sm', 'End this session? ' . $name($s) . ' will be signed out on their next click.') ?><?php endif; ?></td>
    </tr>
  <?php endforeach; ?></tbody></table></div><?php endif; ?>
</section>

<section class="panel"><h2>Today's sign-ins</h2>
  <?php if (!$today): ?><p class="empty">No sign-ins today yet.</p><?php else: ?>
  <div class="table-wrap"><table class="data"><thead><tr><th scope="col">Person</th><th scope="col">Department</th><th scope="col">Signed in</th><th scope="col">Ended</th><th scope="col">Duration</th><th scope="col">Device</th></tr></thead><tbody>
  <?php foreach ($today as $s): ?>
    <tr><td><span class="emp-name"><?= e($name($s)) ?></span><span class="emp-no"><?= e((string) ($s['employee_no'] ?? '')) ?></span></td><td><?= e((string) ($s['dept'] ?: '—')) ?></td>
      <td><?= e(date('g:i A', strtotime($s['started_at']))) ?></td>
      <td><?= $s['ended_at'] ? e(date('g:i A', strtotime($s['ended_at']))) . '<span class="emp-no">' . e(PRESENCE_ENDED[$s['ended_reason']] ?? (string) $s['ended_reason']) . '</span>' : ui_chip('active', 'Still signed in') ?></td>
      <td><?= e($dur($s['started_at'], $s['ended_at'])) ?></td>
      <td class="small"><?= e(presence_device($s['user_agent'])) ?><span class="emp-no mono"><?= e((string) $s['ip_address']) ?></span></td></tr>
  <?php endforeach; ?></tbody></table></div><?php endif; ?>
</section>
</div>
<script>
(() => {
  // Refresh every 30 s while the page is visible and the viewer has been active recently (never keeps an idle session alive)
  let last = Date.now();
  ["mousemove", "keydown", "click", "touchstart", "scroll"].forEach((ev) => addEventListener(ev, () => { last = Date.now(); }, { passive: true }));
  const idleLimit = (<?= (int) SESSION_IDLE_MINUTES ?> - 2) * 60 * 1000;
  setInterval(async () => {
    if (document.hidden || Date.now() - last > idleLimit) return;
    try {
      const r = await fetch(location.href, { credentials: "same-origin", headers: { Accept: "text/html" } });
      if (!r.ok || r.redirected) return;
      const doc = new DOMParser().parseFromString(await r.text(), "text/html");
      const fresh = doc.getElementById("olLive"), up = doc.getElementById("olUpdated");
      if (fresh) document.getElementById("olLive").replaceWith(fresh);
      if (up) document.getElementById("olUpdated").textContent = up.textContent;
    } catch (e) { /* keep the last view */ }
  }, 30000);
})();
</script>
<?php layout_end();
