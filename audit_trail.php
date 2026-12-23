<?php
/**
 * audit_trail.php — Audit trail (Administration): log trail monitoring of everything the HRIS records in audit_logs.
 *   Who did what, to which record, when, from which IP address and device, with the values before and after.
 *   Filters: date range, category (sign-ins & security / changes / views & exports / face & kiosk), user, action,
 *   record type, one record's history, text search. Summary tiles, "needs attention" (repeated failed sign-ins,
 *   deletions, exports), live refresh every 30 s, CSV export (itself recorded).
 * Permission audit.view (Super Admin; HR Supervisor by default; the Owner may tick other levels in Access levels).
 * Read-only: no entry can be changed or deleted here. Secret values (passwords, tokens, account numbers, face data)
 * are never shown or exported.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/presence_lib.php';
require_once __DIR__ . '/includes/audit_trail_lib.php';

$user = require_login();
ensure_permissions();
require_permission('audit.view');
audit_trail_schema();

const AT_PAGE = 50;
const AT_EXPORT_MAX = 20000;
const AT_MAX_DAYS = 366;

// ---------- filters (every value checked; only ? placeholders reach SQL) ----------
$date = fn (string $k, string $def) => (($v = (string) ($_GET[$k] ?? '')) !== '' && ($d = DateTime::createFromFormat('!Y-m-d', $v)) && $d->format('Y-m-d') === $v) ? $v : $def;
$to   = $date('to', date('Y-m-d'));
$from = $date('from', date('Y-m-d', strtotime($to . ' -6 days')));
if ($from > $to) [$from, $to] = [$to, $from];
if ((strtotime($to) - strtotime($from)) / 86400 > AT_MAX_DAYS) $from = date('Y-m-d', strtotime($to . ' -' . AT_MAX_DAYS . ' days'));
$cat   = isset(AUDIT_CATEGORIES[$_GET['cat'] ?? '']) ? (string) $_GET['cat'] : '';
$uid   = get_id('user');
$event = preg_match('/^[a-z0-9_]{2,30}$/', (string) ($_GET['event'] ?? '')) ? (string) $_GET['event'] : '';
$type  = preg_match('/^[a-z0-9_]{2,150}$/', (string) ($_GET['type'] ?? '')) ? (string) $_GET['type'] : '';
$rid   = $type !== '' ? get_id('rid') : null;
$q     = trim(limit_text((string) ($_GET['q'] ?? ''), 80));
$page  = max(1, (int) ($_GET['page'] ?? 1));

$where  = [audit_scope_sql(), 'a.created_at >= ?', 'a.created_at < ?'];
$params = [$from . ' 00:00:00', date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00'];
if ($uid)          { $where[] = 'a.user_id = ?'; $params[] = $uid; }
if ($event !== '') { $where[] = 'a.event = ?'; $params[] = $event; }
if ($type !== '')  { $where[] = 'a.auditable_type = ?'; $params[] = $type; }
if ($rid)          { $where[] = 'a.auditable_id = ?'; $params[] = $rid; }
if ($q !== '') {
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
    $or = ['a.ip_address LIKE ?', 'a.event LIKE ?', 'a.auditable_type LIKE ?', 'a.reason LIKE ?', 'a.new_values LIKE ?', 'a.old_values LIKE ?',
           'u.name LIKE ?', 'e.employee_no LIKE ?'];
    array_push($params, $like, $like, $like, $like, $like, $like, $like, $like);
    if (ctype_digit($q)) { $or[] = 'a.auditable_id = ?'; $params[] = (int) $q; }
    $where[] = '(' . implode(' OR ', $or) . ')';
}
$fromSql = 'FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id LEFT JOIN employees e ON e.id = u.employee_id';
$baseWhere = implode(' AND ', $where);                    // all filters except the category
$listWhere = $baseWhere . ($cat !== '' ? ' AND ' . AUDIT_CAT_SQL . ' = ?' : '');
$listParams = $cat !== '' ? array_merge($params, [$cat]) : $params;

$filters = ['from' => $from, 'to' => $to, 'cat' => $cat, 'user' => $uid, 'event' => $event, 'type' => $type, 'rid' => $rid, 'q' => $q];
$qs = fn (array $over = []) => 'audit_trail.php?' . http_build_query(array_filter(array_merge($filters, ['page' => $page], $over), fn ($v) => $v !== '' && $v !== null && $v !== 1));

// ---------- CSV export (current filters, newest first; recorded in the audit trail) ----------
if (($_GET['export'] ?? '') === 'csv') {
    $rows = db_rows("SELECT a.*, u.name AS user_name, e.employee_no, " . AUDIT_CAT_SQL . " AS cat $fromSql WHERE $listWhere ORDER BY a.id DESC LIMIT " . AT_EXPORT_MAX, $listParams);
    audit(null, (int) $user['id'], 'audit_logs', 0, 'audit_trail_exported', array_filter($filters, fn ($v) => $v !== '' && $v !== null) + ['rows' => count($rows)]);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="audit-trail_' . $from . '_to_' . $to . '.csv"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Date and time', 'User', 'Employee no.', 'Action', 'Category', 'Record', 'Record ID', 'Before', 'After', 'Reason', 'IP address', 'Device']);
    $flat = fn (array $v) => implode('; ', array_map(fn ($k, $x) => "$k: $x", array_keys($v), $v));
    foreach ($rows as $r) {
        fputcsv($out, array_map('csv_safe', [
            $r['created_at'], $r['user_name'] ?? 'System', $r['employee_no'] ?? '', audit_event_label($r['event']), AUDIT_CATEGORIES[$r['cat']] ?? '',
            audit_type_label($r['auditable_type']), (string) $r['auditable_id'], $flat(audit_values($r['old_values'])), $flat(audit_values($r['new_values'])),
            (string) ($r['reason'] ?? ''), (string) ($r['ip_address'] ?? ''), presence_device($r['user_agent']),
        ]));
    }
    fclose($out);
    exit;
}

// ---------- summary, categories, attention ----------
$sum = db_row("SELECT COUNT(*) AS total, SUM(a.event = 'login') AS logins, SUM(a.event = 'login_failed') AS failed,
                      SUM(" . AUDIT_CAT_SQL . " = 'changes') AS changes, COUNT(DISTINCT a.user_id) AS users, COUNT(DISTINCT a.ip_address) AS ips
               $fromSql WHERE $baseWhere", $params) ?? [];
$catCounts = array_column(db_rows("SELECT " . AUDIT_CAT_SQL . " AS cat, COUNT(*) AS n $fromSql WHERE $baseWhere GROUP BY cat", $params), 'n', 'cat');
$failedIps = db_rows("SELECT a.ip_address, COUNT(*) AS n, MAX(a.created_at) AS last_at $fromSql WHERE $baseWhere AND a.event = 'login_failed'
                      GROUP BY a.ip_address HAVING n >= 3 ORDER BY n DESC LIMIT 5", $params);
$deletions = (int) db_value("SELECT COUNT(*) $fromSql WHERE $baseWhere AND a.event IN ('deleted','access_level_deleted')", $params);
$exports   = (int) db_value("SELECT COUNT(*) $fromSql WHERE $baseWhere AND (a.event LIKE '%export%' OR a.event LIKE '%printed')", $params);

// ---------- the list ----------
$total = (int) db_value("SELECT COUNT(*) $fromSql WHERE $listWhere", $listParams);
$pages = max(1, (int) ceil($total / AT_PAGE));
$page  = min($page, $pages);
$offset = ($page - 1) * AT_PAGE;
$list = db_rows("SELECT a.*, u.name AS user_name, e.employee_no, ru.employee_id AS rec_employee_id, " . AUDIT_CAT_SQL . " AS cat
                 $fromSql LEFT JOIN users ru ON a.auditable_type = 'users' AND ru.id = a.auditable_id
                 WHERE $listWhere ORDER BY a.id DESC LIMIT " . AT_PAGE . " OFFSET $offset", $listParams);

// ---------- choices for the filters (only what occurs in the date range the viewer may see) ----------
$rangeWhere = audit_scope_sql() . ' AND a.created_at >= ? AND a.created_at < ?';
$rangeParams = array_slice($params, 0, 2);
$userOpts = [];
foreach (db_rows("SELECT DISTINCT a.user_id, u.name, e.employee_no FROM audit_logs a JOIN users u ON u.id = a.user_id LEFT JOIN employees e ON e.id = u.employee_id
                  WHERE $rangeWhere ORDER BY u.name LIMIT 500", $rangeParams) as $o) $userOpts[(string) $o['user_id']] = $o['name'] . ($o['employee_no'] ? ' (' . $o['employee_no'] . ')' : '');
if ($uid && !isset($userOpts[(string) $uid])) $userOpts[(string) $uid] = (string) (db_value('SELECT name FROM users WHERE id = ?', [$uid]) ?? 'User #' . $uid);
$eventOpts = [];
foreach (db_rows("SELECT DISTINCT a.event FROM audit_logs a WHERE $rangeWhere LIMIT 400", $rangeParams) as $o) $eventOpts[$o['event']] = audit_event_label($o['event']);
if ($event !== '') $eventOpts[$event] = audit_event_label($event);
asort($eventOpts);
$typeOpts = [];
foreach (db_rows("SELECT DISTINCT a.auditable_type FROM audit_logs a WHERE $rangeWhere LIMIT 400", $rangeParams) as $o) $typeOpts[$o['auditable_type']] = audit_type_label($o['auditable_type']);
if ($type !== '') $typeOpts[$type] = audit_type_label($type);
asort($typeOpts);

$filtered = $cat !== '' || $uid || $event !== '' || $type !== '' || $q !== '' || isset($_GET['from']) || isset($_GET['to']);
$fmtRange = date('M j, Y', strtotime($from)) . ($from === $to ? '' : ' – ' . date('M j, Y', strtotime($to)));

layout_start('Audit trail', 'audit_trail');
?>
<section class="page-head">
  <div>
    <h1>Audit trail</h1>
    <p class="muted">Who did what in the HRIS, when and from where · <?= e($fmtRange) ?><?= $rid ? ' · history of ' . e(audit_type_label($type)) . ' #' . (int) $rid : '' ?></p>
  </div>
  <a class="btn btn--ghost" href="<?= e($qs(['export' => 'csv', 'page' => null])) ?>" data-no-live>Export CSV</a>
</section>

<section class="panel mb-5">
  <form class="filters at-filters" method="get" action="audit_trail.php" role="search">
    <label class="at-field"><span>From</span><input class="input" type="date" name="from" value="<?= e($from) ?>" max="<?= e(date('Y-m-d')) ?>"></label>
    <label class="at-field"><span>To</span><input class="input" type="date" name="to" value="<?= e($to) ?>" max="<?= e(date('Y-m-d')) ?>"></label>
    <label class="at-field"><span>User</span><select class="input" name="user" onchange="this.form.submit()"><option value="">Everyone</option><?= ui_options($userOpts, $uid ? (string) $uid : '') ?></select></label>
    <label class="at-field"><span>Action</span><select class="input" name="event" onchange="this.form.submit()"><option value="">All actions</option><?= ui_options($eventOpts, $event) ?></select></label>
    <label class="at-field"><span>Record</span><select class="input" name="type" onchange="this.form.submit()"><option value="">All records</option><?= ui_options($typeOpts, $type) ?></select></label>
    <label class="at-field at-field--grow"><span>Search</span><input class="input" type="search" name="q" value="<?= e($q) ?>" placeholder="IP address, name, employee no., record ID, value"></label>
    <?php if ($cat !== ''): ?><input type="hidden" name="cat" value="<?= e($cat) ?>"><?php endif; ?>
    <?php if ($rid): ?><input type="hidden" name="rid" value="<?= (int) $rid ?>"><?php endif; ?>
    <button class="btn btn--primary btn--sm" type="submit">Show</button>
    <?php if ($filtered): ?><a href="audit_trail.php">Clear</a><?php endif; ?>
  </form>
  <p class="at-quick">
    <a href="<?= e($qs(['from' => date('Y-m-d'), 'to' => date('Y-m-d'), 'page' => null])) ?>">Today</a>
    <a href="<?= e($qs(['from' => date('Y-m-d', strtotime('-6 days')), 'to' => date('Y-m-d'), 'page' => null])) ?>">Last 7 days</a>
    <a href="<?= e($qs(['from' => date('Y-m-d', strtotime('-29 days')), 'to' => date('Y-m-d'), 'page' => null])) ?>">Last 30 days</a>
    <a href="<?= e($qs(['from' => date('Y-m-01'), 'to' => date('Y-m-d'), 'page' => null])) ?>">This month</a>
  </p>
</section>

<div id="atLive">
<div class="kpis kpis--cards mb-5">
  <div class="kpi"><span class="kpi__label">Entries</span><span class="kpi__value"><?= number_format((int) ($sum['total'] ?? 0)) ?></span></div>
  <div class="kpi kpi--info"><span class="kpi__label">Sign-ins</span><span class="kpi__value"><?= number_format((int) ($sum['logins'] ?? 0)) ?></span></div>
  <div class="kpi kpi--<?= (int) ($sum['failed'] ?? 0) ? 'bad' : 'ok' ?>"><span class="kpi__label">Failed sign-ins</span><span class="kpi__value"><?= number_format((int) ($sum['failed'] ?? 0)) ?></span></div>
  <div class="kpi kpi--violet"><span class="kpi__label">Changes</span><span class="kpi__value"><?= number_format((int) ($sum['changes'] ?? 0)) ?></span></div>
  <div class="kpi"><span class="kpi__label">Users</span><span class="kpi__value"><?= number_format((int) ($sum['users'] ?? 0)) ?></span></div>
  <div class="kpi"><span class="kpi__label">IP addresses</span><span class="kpi__value"><?= number_format((int) ($sum['ips'] ?? 0)) ?></span></div>
</div>

<?php if ($failedIps || $deletions || $exports): ?>
<section class="panel at-attention" aria-label="Needs attention">
  <h2 class="at-attention__title">Needs attention</h2>
  <ul>
    <?php foreach ($failedIps as $f): ?>
      <li class="is-bad"><strong><?= (int) $f['n'] ?> failed sign-ins</strong> from <?= e($f['ip_address'] ?: 'unknown IP') ?> (last <?= e(date('M j, g:i A', strtotime($f['last_at']))) ?>) ·
        <a href="<?= e($qs(['event' => 'login_failed', 'q' => (string) $f['ip_address'], 'cat' => '', 'page' => null])) ?>">see attempts</a></li>
    <?php endforeach; ?>
    <?php if ($deletions): ?><li class="is-warn"><strong><?= $deletions ?> deletion<?= $deletions === 1 ? '' : 's' ?></strong> in this period · <a href="<?= e($qs(['event' => 'deleted', 'cat' => '', 'page' => null])) ?>">see them</a></li><?php endif; ?>
    <?php if ($exports): ?><li><strong><?= $exports ?> export<?= $exports === 1 ? '' : 's' ?> or print<?= $exports === 1 ? '' : 's' ?></strong> of data · <a href="<?= e($qs(['cat' => 'views', 'q' => 'export', 'page' => null])) ?>">see exports</a></li><?php endif; ?>
  </ul>
</section>
<?php endif; ?>

<section class="panel">
  <nav class="at-cats" aria-label="Category">
    <a class="at-cat<?= $cat === '' ? ' is-on' : '' ?>" href="<?= e($qs(['cat' => '', 'page' => null])) ?>"<?= $cat === '' ? ' aria-current="true"' : '' ?>>All <strong><?= number_format((int) ($sum['total'] ?? 0)) ?></strong></a>
    <?php foreach (AUDIT_CATEGORIES as $ck => $cl): ?>
      <a class="at-cat at-cat--<?= $ck ?><?= $cat === $ck ? ' is-on' : '' ?>" href="<?= e($qs(['cat' => $ck, 'page' => null])) ?>"<?= $cat === $ck ? ' aria-current="true"' : '' ?>><?= e($cl) ?> <strong><?= number_format((int) ($catCounts[$ck] ?? 0)) ?></strong></a>
    <?php endforeach; ?>
    <label class="at-live"><input type="checkbox" id="atLiveToggle"<?= $page > 1 ? ' disabled' : '' ?>> Live <span class="muted" id="atUpdated">· updated <?= e(date('g:i:s A')) ?></span></label>
  </nav>

  <?php if (!$list): ?>
    <p class="empty"><?= $filtered ? 'No entries match these filters.' : 'No entries in this period.' ?></p>
  <?php else: ?>
  <div class="table-wrap">
    <table class="data at-table">
      <thead><tr><th scope="col">When</th><th scope="col">User</th><th scope="col">Action</th><th scope="col">Record</th><th scope="col">Details</th><th scope="col" class="col-opt">IP address · device</th></tr></thead>
      <tbody>
      <?php foreach ($list as $r):
          $old = audit_values($r['old_values']); $new = audit_values($r['new_values']);
          $summary = audit_summary($new, $old, $r['reason']);
          $link = audit_record_link($r);
          $rowCls = $r['event'] === 'login_failed' ? 'at-row--bad' : (in_array($r['event'], ['deleted', 'access_level_deleted'], true) ? 'at-row--warn' : ''); ?>
        <tr class="<?= $rowCls ?>">
          <td class="at-when"><span><?= e(date('M j, Y', strtotime($r['created_at']))) ?></span><span class="muted"><?= e(date('g:i:s A', strtotime($r['created_at']))) ?></span></td>
          <td><?php if ($r['user_id']): ?><a class="at-user" href="<?= e($qs(['user' => (int) $r['user_id'], 'page' => null])) ?>" title="Only this user"><?= e($r['user_name'] ?? 'User #' . (int) $r['user_id']) ?></a><?php if ($r['employee_no']): ?><span class="emp-no"><?= e($r['employee_no']) ?></span><?php endif; ?>
              <?php else: ?><span class="muted"><?= $r['event'] === 'login_failed' ? 'Not signed in' : 'System / kiosk' ?></span><?php endif; ?></td>
          <td><span class="chip at-chip--<?= e($r['cat']) ?>"><?= e(audit_event_label($r['event'])) ?></span></td>
          <td><?= $link ? '<a href="' . e($link) . '">' . e(audit_type_label($r['auditable_type'])) . '</a>' : e(audit_type_label($r['auditable_type'])) ?>
              <?php if ((int) $r['auditable_id']): ?><a class="at-rid" href="<?= e($qs(['type' => $r['auditable_type'], 'rid' => (int) $r['auditable_id'], 'page' => null])) ?>" title="History of this record">#<?= (int) $r['auditable_id'] ?></a><?php endif; ?></td>
          <td class="at-details">
            <?php if ($old || $new || ($r['reason'] ?? '') !== ''): ?>
              <details><summary><?= e($summary !== '' ? $summary : 'Details') ?></summary>
                <table class="at-diff"><thead><tr><th scope="col">Field</th><?php if ($old): ?><th scope="col">Before</th><?php endif; ?><th scope="col"><?= $old ? 'After' : 'Value' ?></th></tr></thead><tbody>
                <?php foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $k): $o = $old[$k] ?? null; $n = $new[$k] ?? null; ?>
                  <tr class="<?= $old && $o !== $n ? 'is-changed' : '' ?>"><th scope="row"><?= e(str_replace('_', ' ', (string) $k)) ?></th><?php if ($old): ?><td><?= e((string) ($o ?? '—')) ?></td><?php endif; ?><td><?= e((string) ($n ?? '—')) ?></td></tr>
                <?php endforeach; ?>
                <?php if (($r['reason'] ?? '') !== ''): ?><tr><th scope="row">reason</th><td colspan="<?= $old ? 2 : 1 ?>"><?= e((string) $r['reason']) ?></td></tr><?php endif; ?>
                </tbody></table>
              </details>
            <?php else: ?><span class="muted">—</span><?php endif; ?>
          </td>
          <td class="col-opt at-where"><?php if ($r['ip_address']): ?><a href="<?= e($qs(['q' => (string) $r['ip_address'], 'page' => null])) ?>" title="Everything from this IP"><?= e((string) $r['ip_address']) ?></a><?php else: ?><span class="muted">—</span><?php endif; ?>
              <span class="muted"><?= e(presence_device($r['user_agent'])) ?></span></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php if ($pages > 1): ?>
    <nav class="pager" aria-label="Pages">
      <?php if ($page > 1): ?><a class="btn btn--ghost btn--sm" href="<?= e($qs(['page' => $page - 1])) ?>">Newer</a><?php endif; ?>
      <span class="muted">Page <?= $page ?> of <?= $pages ?> · <?= number_format($total) ?> entries</span>
      <?php if ($page < $pages): ?><a class="btn btn--ghost btn--sm" href="<?= e($qs(['page' => $page + 1])) ?>">Older</a><?php endif; ?>
    </nav>
  <?php endif; ?>
  <?php endif; ?>
  <p class="muted at-note">Entries cannot be changed or deleted. Passwords, keys, account numbers and face data are never shown.</p>
</section>
</div>
<script>
(() => {
  // Live: refresh the summary and the newest entries every 30 s while this tab is visible and the viewer is active
  // (never keeps an idle session alive). Only on page 1; the choice is remembered in this browser.
  const box = document.getElementById("atLiveToggle");
  if (!box || box.disabled) return;
  let on = false; try { on = localStorage.getItem("hris.auditLive") === "1"; } catch (e) {}
  box.checked = on;
  box.addEventListener("change", () => { on = box.checked; try { localStorage.setItem("hris.auditLive", on ? "1" : "0"); } catch (e) {} });
  let last = Date.now();
  ["mousemove", "keydown", "click", "touchstart", "scroll"].forEach((ev) => addEventListener(ev, () => { last = Date.now(); }, { passive: true }));
  const idleLimit = (<?= (int) SESSION_IDLE_MINUTES ?> - 2) * 60 * 1000;
  setInterval(async () => {
    if (!on || document.hidden || Date.now() - last > idleLimit) return;
    if (document.querySelector("#atLive details[open]")) return;          // do not close what the viewer is reading
    try {
      const r = await fetch(location.href, { credentials: "same-origin", headers: { Accept: "text/html" } });
      if (!r.ok || r.redirected) return;
      const doc = new DOMParser().parseFromString(await r.text(), "text/html");
      const fresh = doc.getElementById("atLive");
      if (!fresh) return;
      fresh.querySelector("#atLiveToggle")?.replaceWith(box);
      document.getElementById("atLive").replaceWith(fresh);
    } catch (e) { /* keep the last view */ }
  }, 30000);
})();
</script>
<?php layout_end();
