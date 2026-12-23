<?php
/**
 * kiosks.php — HR: attendance kiosks (table devices, device_type 'kiosk').
 * Open this page on the shared tablet / PC, register it, then it opens kiosk.php — no sign-in needed there afterwards.
 * Dec 2026: edit name / site, Online–Offline (heartbeat), today's punches per kiosk, who registered it, HTTPS warning, and
 * "Who can manage kiosks" (access levels with kiosk.manage) — changeable by the Super Admin and the HR Supervisor only.
 * Nothing here deletes data: kiosks are disabled, never removed; their punches always stay.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/kiosk_lib.php';

$user = require_login();
ensure_permissions();
require_permission('kiosk.manage');
$db = db();
$companies = [];
foreach ($db->query('SELECT id, name FROM companies WHERE ' . company_filter('id') . ' ORDER BY name')->fetch_all(MYSQLI_ASSOC) as $c) $companies[(int) $c['id']] = $c['name'];
if (!$companies) { flash('bad', 'Add a company first.'); redirect('company.php'); }
$locations = [];
foreach ($db->query('SELECT id, company_id, name FROM work_locations WHERE is_active = 1 AND ' . company_filter('company_id') . ' ORDER BY name')->fetch_all(MYSQLI_ASSOC) as $l) $locations[(int) $l['id']] = $l;
$here = kiosk_device();
$err = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect('kiosks.php'); }
    $op = (string) ($_POST['op'] ?? '');
    if ($op === 'register') {
        $name = post_str('name', 100);
        $cid = (int) ($_POST['company_id'] ?? 0);
        $loc = post_id('work_location_id');
        if ($name === '') $err['name'] = 'Give the kiosk a name, e.g. "Main entrance".';
        if (!isset($companies[$cid])) $err['company_id'] = 'Select the company.';
        if ($loc && (!isset($locations[$loc]) || (int) $locations[$loc]['company_id'] !== $cid)) $err['work_location_id'] = 'Select a work site of this company.';
        if (!$err) {
            if ($here) $db->query('UPDATE devices SET is_active = 0 WHERE id = ' . (int) $here['id']);   // one key per browser
            $id = kiosk_register($cid, $name, $loc);
            audit($cid, (int) $user['id'], 'devices', $id, 'kiosk_registered', ['name' => $name, 'work_location_id' => $loc]);
            flash('ok', "This browser is now the kiosk \"$name\".");
            redirect('kiosk.php');
        }
    }
    if (in_array($op, ['disable', 'enable'], true)) {
        $id = post_id('id') ?? 0;
        $d = $db->query("SELECT * FROM devices WHERE id = $id AND device_type = 'kiosk' AND " . company_filter('company_id'))->fetch_assoc();
        if ($d) {
            $db->query('UPDATE devices SET is_active = ' . ($op === 'enable' ? 1 : 0) . " WHERE id = $id");
            audit((int) $d['company_id'], (int) $user['id'], 'devices', $id, 'kiosk_' . $op . 'd', []);
            flash('ok', 'Kiosk "' . $d['name'] . '" ' . ($op === 'enable' ? 'enabled.' : 'disabled. It can no longer record attendance.'));
        }
        redirect('kiosks.php');
    }
    if ($op === 'edit') {
        $id = post_id('id') ?? 0;
        $d = $db->query("SELECT * FROM devices WHERE id = $id AND device_type = 'kiosk' AND " . company_filter('company_id'))->fetch_assoc();
        $name = post_str('name', 100);
        $loc = post_id('work_location_id');
        if (!$d) { flash('bad', 'Kiosk not found.'); redirect('kiosks.php'); }
        if ($name === '') { flash('bad', 'The kiosk name cannot be empty.'); redirect('kiosks.php#k' . $id); }
        if ($loc && (!isset($locations[$loc]) || (int) $locations[$loc]['company_id'] !== (int) $d['company_id'])) { flash('bad', 'Select a work site of the kiosk\'s company.'); redirect('kiosks.php#k' . $id); }
        kiosk_update($id, $name, $loc, (int) $user['id']);
        flash('ok', 'Kiosk "' . $name . '" saved. Earlier punches keep the site they were recorded at.');
        redirect('kiosks.php#k' . $id);
    }
    if ($op === 'access') {
        if (!kiosk_access_editor()) { flash('bad', 'Only the Super Admin and the HR Supervisor can change who manages kiosks.'); redirect('kiosks.php'); }
        $wanted = array_map('strval', (array) ($_POST['roles'] ?? []));
        [$added, $removed] = kiosk_access_save($wanted, (int) $user['id'], (int) array_key_first($companies));
        flash('ok', ($added || $removed) ? 'Saved.' . ($added ? ' Can now manage kiosks: ' . implode(', ', $added) . '.' : '') . ($removed ? ' No longer: ' . implode(', ', $removed) . '.' : '')
                                         : 'No change.');
        redirect('kiosks.php#access');
    }
    if ($op === 'forget') {
        kiosk_forget_cookie();
        flash('ok', 'This browser is no longer a kiosk.');
        redirect('kiosks.php');
    }
}

$devices = $db->query("SELECT d.*, wl.name AS site, c.name AS company,
                              (SELECT COUNT(*) FROM attendance_punches p WHERE p.device_id = d.id AND p.punched_at >= CURDATE()) AS today,
                              (SELECT COUNT(*) FROM attendance_punches p WHERE p.device_id = d.id AND p.punched_at >= CURDATE()
                                 AND (p.status = 'flagged' OR p.verification_result IN ('no_match', 'no_face', 'spoof_detected', 'low_quality') OR p.liveness_result IN ('failed', 'missing'))) AS flagged,
                              (SELECT MAX(p.punched_at) FROM attendance_punches p WHERE p.device_id = d.id) AS last_punch,
                              (SELECT CONCAT(COALESCE(u.name, 'System'), '|', a.created_at) FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id
                                WHERE a.auditable_type = 'devices' AND a.auditable_id = d.id AND a.event = 'kiosk_registered' ORDER BY a.id LIMIT 1) AS registered
                       FROM devices d LEFT JOIN work_locations wl ON wl.id = d.work_location_id JOIN companies c ON c.id = d.company_id
                       WHERE d.device_type = 'kiosk' AND " . company_filter('d.company_id') . ' ORDER BY d.is_active DESC, d.name')->fetch_all(MYSQLI_ASSOC);
$cid0 = (int) ($_POST['company_id'] ?? array_key_first($companies));
$active = array_values(array_filter($devices, fn ($d) => (int) $d['is_active']));
$disabled = array_values(array_filter($devices, fn ($d) => !(int) $d['is_active']));
$showAll = !empty($_GET['all']);
// Today's punches per kiosk (for the fold-out list), newest first, at most 30 each
$todayList = [];
if ($active) {
    $ids = array_map(fn ($d) => (int) $d['id'], $active);
    foreach (db_rows('SELECT p.device_id, p.punch_type, p.punched_at, p.verification_result, p.status, p.liveness_result, e.first_name, e.last_name, e.employee_no
                      FROM attendance_punches p JOIN employees e ON e.id = p.employee_id
                      WHERE p.punched_at >= CURDATE() AND p.device_id IN (' . db_in(count($ids)) . ') ORDER BY p.punched_at DESC', $ids) as $p) {
        if (count($todayList[(int) $p['device_id']] ?? []) < 30) $todayList[(int) $p['device_id']][] = $p;
    }
}
$punchWords = ['in' => 'Time in', 'break_out' => 'Out (break)', 'break_in' => 'In (after break)', 'out' => 'Time out'];
$accessEditor = kiosk_access_editor();
$matrix = kiosk_access_matrix();
// Camera only works on https:// (or http://localhost): warn before a kiosk is registered on plain http
$hostOnly = strtolower(preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
$insecure = !kiosk_secure() && !in_array($hostOnly, ['localhost', '127.0.0.1', '[::1]'], true);
layout_start('Kiosk devices', 'kiosks');
?>
<section class="page-head"><div>
  <h1>Attendance kiosks</h1>
  <p class="muted">One shared screen at the entrance where every employee times in and out by face — no sign-in, no phone needed.</p></div>
  <?php if ($here): ?><div class="page-actions"><a class="btn btn--primary" href="kiosk.php" data-no-icon><?= icon('maximize') ?>Open kiosk</a></div><?php endif; ?>
</section>

<?php if ($insecure): ?>
<div class="alert alert--bad mb-4" role="alert"><strong>This page is open on http://, where the camera does not work.</strong>
  Register and open kiosks over https:// (for example <code>https://<?= e($hostOnly) ?>/…</code>), or on the kiosk PC itself at <code>http://localhost/…</code>.</div>
<?php endif; ?>

<div class="grid gap-5 xl:grid-cols-5">
  <section class="panel xl:col-span-2">
    <?php if ($here): ?>
      <div class="note note--ok"><?= icon('check-circle') ?><span>This browser is the kiosk <strong><?= e($here['name']) ?></strong><?= $here['site_name'] ? ' at ' . e($here['site_name']) : '' ?>.</span></div>
      <form method="post" action="kiosks.php" class="js-confirm mt-3" data-confirm="Stop using this browser as a kiosk?">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="forget">
        <button class="btn btn--ghost btn--sm" type="submit">Stop using this browser as a kiosk</button></form>
      <h2 class="mt-5">Replace with a new kiosk</h2>
    <?php else: ?><h2>Register this browser as a kiosk</h2><?php endif; ?>
    <ol class="steps-list">
      <li>Use the tablet or PC with a camera that will stay at the entrance.</li>
      <li>Register it here. The browser keeps a secret kiosk key.</li>
      <li>Open the kiosk, press <em>Full screen</em> and sign out of your HR account if you wish — the kiosk keeps working.</li>
    </ol>
    <p class="small muted">To rename a kiosk or change its work site, use <strong>Edit</strong> in the list — no need to register it again.</p>
    <form method="post" action="kiosks.php" class="emp-form" novalidate>
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="register">
      <label class="field"><span class="field__label">Kiosk name</span><input class="input" name="name" maxlength="100" placeholder="Main entrance" value="<?= e(post_str('name', 100)) ?>"<?= ui_aria($err, 'name') ?>><?= ui_err($err, 'name') ?></label>
      <?php if (count($companies) > 1): ?><label class="field"><span class="field__label">Company</span><select class="input" name="company_id"<?= ui_aria($err, 'company_id') ?>><?= ui_options($companies, $cid0) ?></select><?= ui_err($err, 'company_id') ?></label>
      <?php else: ?><input type="hidden" name="company_id" value="<?= $cid0 ?>"><?php endif; ?>
      <label class="field"><span class="field__label">Work site</span><select class="input" name="work_location_id"<?= ui_aria($err, 'work_location_id') ?>>
        <?= ui_options(array_map(fn ($l) => $l['name'], $locations), post_id('work_location_id') ?? (count($locations) === 1 ? array_key_first($locations) : ''), 'Not set') ?></select>
        <span class="field__hint">Punches at the kiosk are recorded at this site (no GPS needed).</span><?= ui_err($err, 'work_location_id') ?></label>
      <div class="form-actions"><button class="btn btn--primary" type="submit" data-no-icon<?= $insecure ? ' disabled title="Open this page over https:// first"' : '' ?>><?= icon('monitor') ?>Register and open kiosk</button></div>
    </form>
  </section>

  <section class="panel xl:col-span-3"><div class="panel__head"><h2>Kiosks</h2>
      <span class="muted small"><?= count($active) ?> active<?= $disabled ? ' · ' . count($disabled) . ' disabled' : '' ?></span></div>
    <?php $list = $showAll ? $devices : $active; ?>
    <?php if (!$devices): ?><p class="empty">No kiosks yet.</p><?php elseif (!$list): ?><p class="empty">No active kiosk.</p><?php else: ?>
    <ul class="kiosk-list">
      <?php foreach ($list as $d): $st = kiosk_status($d); $id = (int) $d['id']; [$regBy, $regAt] = array_pad(explode('|', (string) $d['registered']), 2, null); ?>
      <li class="kiosk-item kiosk-item--<?= e($st['key']) ?>" id="k<?= $id ?>">
        <div class="kiosk-item__main">
          <div class="kiosk-item__name"><strong><?= e($d['name']) ?></strong>
            <?= $here && (int) $here['id'] === $id ? '<span class="chip chip--ready chip--xs">This browser</span>' : '' ?>
            <span class="chip <?= e($st['chip']) ?> chip--xs"><?= e($st['label']) ?></span></div>
          <div class="kiosk-item__meta"><?= e($d['site'] ?? 'No work site') ?><?= count($companies) > 1 ? ' · ' . e($d['company']) : '' ?>
            · last seen <?= $d['last_seen_at'] ? e(fmt_date($d['last_seen_at'], 'M j, g:i A')) : 'never' ?>
            <?php if ($regAt): ?> · registered <?= e(fmt_date($regAt, 'M j, Y')) ?> by <?= e($regBy) ?><?php endif; ?></div>
        </div>
        <dl class="kiosk-item__stats">
          <div><dt>Today</dt><dd><?= (int) $d['today'] ?></dd></div>
          <div><dt>For review</dt><dd class="<?= (int) $d['flagged'] ? 'neg' : '' ?>"><?= (int) $d['flagged'] ?></dd></div>
          <div><dt>Last punch</dt><dd><?= $d['last_punch'] ? e(fmt_date($d['last_punch'], date('Y-m-d', strtotime((string) $d['last_punch'])) === date('Y-m-d') ? 'g:i A' : 'M j')) : '—' ?></dd></div>
        </dl>
        <div class="kiosk-item__actions">
          <?= ui_post_button('kiosks.php', ['op' => (int) $d['is_active'] ? 'disable' : 'enable', 'id' => $id], (int) $d['is_active'] ? 'Disable' : 'Enable', 'btn btn--ghost btn--sm',
                             (int) $d['is_active'] ? 'Disable kiosk "' . $d['name'] . '"? It stops recording attendance right away. Its punches stay.' : null) ?>
        </div>
        <details class="kiosk-item__more">
          <summary>Edit<?= (int) $d['is_active'] ? ' · Today at this kiosk (' . count($todayList[$id] ?? []) . ')' : '' ?></summary>
          <form method="post" action="kiosks.php" class="kiosk-edit">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="edit"><input type="hidden" name="id" value="<?= $id ?>">
            <label class="field"><span class="field__label">Kiosk name</span><input class="input" name="name" maxlength="100" required value="<?= e($d['name']) ?>"></label>
            <label class="field"><span class="field__label">Work site</span><select class="input" name="work_location_id">
              <?= ui_options(array_map(fn ($l) => $l['name'], array_filter($locations, fn ($l) => (int) $l['company_id'] === (int) $d['company_id'])), $d['work_location_id'] ? (int) $d['work_location_id'] : '', 'Not set') ?></select></label>
            <button class="btn btn--primary btn--sm" type="submit">Save</button>
          </form>
          <?php if ((int) $d['is_active']): ?>
            <?php if (empty($todayList[$id])): ?><p class="muted small">No punches at this kiosk today.</p><?php else: ?>
            <div class="table-wrap"><table class="data data--compact"><thead><tr><th scope="col">Time</th><th scope="col">Employee</th><th scope="col">Step</th><th scope="col">Check</th></tr></thead><tbody>
            <?php foreach ($todayList[$id] as $p): $bad = $p['status'] === 'flagged' || in_array($p['verification_result'], ['no_match', 'no_face', 'spoof_detected', 'low_quality'], true) || in_array((string) $p['liveness_result'], ['failed', 'missing'], true); ?>
              <tr><td><?= e(date('g:i A', strtotime((string) $p['punched_at']))) ?></td><td><?= e($p['last_name'] . ', ' . $p['first_name']) ?> <span class="emp-no"><?= e($p['employee_no']) ?></span></td>
                <td><?= e($punchWords[$p['punch_type']] ?? $p['punch_type']) ?></td>
                <td><?= $bad ? '<span class="chip chip--deleted chip--xs">For review</span>' : '<span class="chip chip--enrolled chip--xs">Verified</span>' ?></td></tr>
            <?php endforeach; ?></tbody></table></div><?php endif; ?>
          <?php endif; ?>
        </details>
      </li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
    <?php if ($disabled): ?><p class="small mt-3"><a href="kiosks.php<?= $showAll ? '' : '?all=1' ?>"><?= $showAll ? 'Hide disabled kiosks' : 'Show ' . count($disabled) . ' disabled kiosk' . (count($disabled) === 1 ? '' : 's') ?></a></p><?php endif; ?>
    <p class="muted small mt-3">Online = heard from in the last <?= KIOSK_ONLINE_MIN ?> minutes (an open kiosk checks in every 2 minutes). Offline during work hours = switched off, asleep or no network.</p>
  </section>
</div>

<section class="panel mt-5" id="access">
  <div class="panel__head"><h2>Who can manage kiosks</h2>
    <span class="muted small"><?= $accessEditor ? 'You can change this' : 'Set by the Super Admin or HR Supervisor' ?></span></div>
  <p class="small muted">Access levels ticked here can open this page: register, edit, enable and disable kiosks. Only the Super Admin and the
    HR Supervisor can change the list; both always keep access, so nobody can be locked out. Other permissions of each level do not change.</p>
  <form method="post" action="kiosks.php" class="kiosk-access js-confirm" data-confirm="Save who can manage kiosks? People with these access levels get or lose the Kiosk devices page right away.">
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="access">
    <ul class="kiosk-access__list">
      <?php foreach ($matrix as $code => $m): ?>
      <li><label class="check"><input type="checkbox" name="roles[]" value="<?= e($code) ?>"<?= $m['on'] ? ' checked' : '' ?><?= ($m['locked'] || !$accessEditor) ? ' disabled' : '' ?>>
        <span><?= e($m['label']) ?></span></label>
        <span class="muted small"><?= (int) $m['users'] ?> account<?= (int) $m['users'] === 1 ? '' : 's' ?><?= $m['locked'] ? ' · always' : '' ?></span></li>
      <?php endforeach; ?>
    </ul>
    <?php if ($accessEditor): ?><button class="btn btn--primary btn--sm" type="submit">Save access</button><?php endif; ?>
  </form>
</section>
<?php layout_end();
