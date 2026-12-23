<?php
/**
 * announcements.php — HR announcements and employee acknowledgment.
 *   HR (announcements.manage):  list · ?action=new / ?edit=ID · ?id=ID (who read / acknowledged, signatures) · &export=csv
 *   Employees:                  feed (?mine=1, the default without the permission) · ?id=ID opens (= read) and acknowledges
 *   ?file=ID   attachment · ?sig=ANN_ID&emp=EMP_ID  signature image (HR, or the employee's own)
 * Target: all employees, or departments, branches and / or specific employees. The message is plain text (never HTML).
 * Acknowledgment: typed full name + drawn signature (PNG, validated) + "I have read and understood"; date/time and IP are kept.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/ess_lib.php';

$user = require_login();
ensure_permissions();
ess_schema();
$uid = (int) $user['id'];
$manage = user_can('announcements.manage');
$me = my_employee_id();
$meRow = $me ? db_row('SELECT id, company_id, org_unit_id, branch_id, first_name, last_name, middle_name FROM employees WHERE id = ?', [$me]) : null;

function ann_find(int $id): ?array
{
    return db_row('SELECT a.*, u.name AS by_name FROM announcements a LEFT JOIN users u ON u.id = a.created_by WHERE a.id = ? AND ' . company_filter('a.company_id'), [$id]);
}

/** Can the signed-in employee see this announcement? */
function ann_visible(?array $a, ?array $meRow): bool
{
    return $a && $meRow && !(int) $a['is_archived'] && strtotime($a['publish_at']) <= time() && (!$a['expires_at'] || strtotime($a['expires_at']) > time()) && ann_targets($a, $meRow);
}

// ------------------------------------------------------------------ files
if ($fid = get_id('file')) {
    $a = db_row('SELECT * FROM announcements WHERE id = ?', [$fid]);
    $ok = $a && $a['attachment_path'] && (($manage && in_array((int) $a['company_id'], allowed_company_ids(), true)) || ann_visible($a, $meRow));
    if (!$ok) { not_found('file'); }
    hrx_send_file($a['attachment_path'], (string) ($a['attachment_name'] ?: 'attachment.' . pathinfo($a['attachment_path'], PATHINFO_EXTENSION)));
}
if ($sid = get_id('sig')) {
    $eid = get_id('emp') ?? 0;
    $r = db_row('SELECT r.signature_path, a.company_id FROM announcement_reads r JOIN announcements a ON a.id = r.announcement_id WHERE r.announcement_id = ? AND r.employee_id = ?', [$sid, $eid]);
    $ok = $r && $r['signature_path'] && (($manage && in_array((int) $r['company_id'], allowed_company_ids(), true)) || $eid === $me);
    if (!$ok) { not_found('file'); }
    hrx_send_file($r['signature_path'], 'signature.png');
}

// ------------------------------------------------------------------ POST
$err = [];
$form = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect('announcements.php'); }
    $op = (string) ($_POST['op'] ?? '');

    if ($op === 'ack') {
        $a = db_row('SELECT * FROM announcements WHERE id = ?', [post_id('id') ?? 0]);
        if (!ann_visible($a, $meRow) || !(int) $a['requires_ack']) { flash('bad', 'Announcement not found.'); redirect('announcements.php?mine=1'); }
        $done = db_row('SELECT acknowledged_at FROM announcement_reads WHERE announcement_id = ? AND employee_id = ?', [(int) $a['id'], $me]);
        if ($done && $done['acknowledged_at']) redirect('announcements.php?id=' . (int) $a['id']);
        $name = post_str('signed_name', 200);
        $expected = trim($meRow['first_name'] . ' ' . $meRow['last_name']);
        $norm = fn ($s) => strtolower(preg_replace('/[^a-z]/i', '', $s));
        if (empty($_POST['agree']) || $name === '' || $norm($name) === '' || !str_contains($norm($name), $norm($meRow['last_name']))) {
            flash('bad', 'Tick "I have read and understood" and type your full name (' . $expected . ').'); redirect('announcements.php?id=' . (int) $a['id'] . '#ack');
        }
        try {
            $sig = ess_save_signature((string) ($_POST['signature'] ?? ''), 'announcements/' . (int) $a['id'], 'sig_' . $me);
        } catch (Throwable $ex) {
            flash('bad', $ex->getMessage()); redirect('announcements.php?id=' . (int) $a['id'] . '#ack');
        }
        if (!$sig) { flash('bad', 'Please sign in the signature box.'); redirect('announcements.php?id=' . (int) $a['id'] . '#ack'); }
        $ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
        db_exec('INSERT INTO announcement_reads (announcement_id, employee_id, read_at, acknowledged_at, signature_path, signed_name, ack_ip) VALUES (?, ?, NOW(), NOW(), ?, ?, ?)
                 ON DUPLICATE KEY UPDATE read_at = COALESCE(read_at, NOW()), acknowledged_at = NOW(), signature_path = VALUES(signature_path), signed_name = VALUES(signed_name), ack_ip = VALUES(ack_ip)',
                [(int) $a['id'], $me, $sig, $name, $ip]);
        audit((int) $a['company_id'], $uid, 'announcements', (int) $a['id'], 'acknowledged', ['signed_name' => $name]);
        flash('ok', 'Thank you. Your acknowledgment and signature were recorded.');
        redirect('announcements.php?id=' . (int) $a['id']);
    }

    if (!$manage) require_permission('announcements.manage');
    if ($op === 'save') {
        $id = post_id('id');
        $row = $id ? ann_find($id) : null;
        if ($id && !$row) { flash('bad', 'Announcement not found.'); redirect('announcements.php'); }
        $cid = $row ? (int) $row['company_id'] : (int) (allowed_company_ids()[0] ?? 0);
        $form = ['title' => post_str('title', 200), 'body' => trim(limit_text((string) ($_POST['body'] ?? ''), 20000)), 'target' => (string) ($_POST['target'] ?? 'all'),
                 'org' => array_map('intval', (array) ($_POST['org_unit_ids'] ?? [])), 'branch' => array_map('intval', (array) ($_POST['branch_ids'] ?? [])),
                 'emps' => array_map('intval', (array) ($_POST['employee_ids'] ?? [])), 'publish_at' => (string) ($_POST['publish_at'] ?? ''), 'expires_at' => (string) ($_POST['expires_at'] ?? ''),
                 'requires_ack' => !empty($_POST['requires_ack']) ? 1 : 0, 'priority' => ($_POST['priority'] ?? '') === 'high' ? 'high' : 'normal'];
        if ($form['title'] === '') $err['title'] = 'Enter the title.';
        if ($form['body'] === '') $err['body'] = 'Write the announcement.';
        $pub = $form['publish_at'] === '' ? date('Y-m-d H:i:s') : (strtotime($form['publish_at']) ? date('Y-m-d H:i:s', strtotime($form['publish_at'])) : null);
        if (!$pub) $err['publish_at'] = 'Enter a valid date and time.';
        $exp = $form['expires_at'] === '' ? null : (strtotime($form['expires_at']) ? date('Y-m-d H:i:s', strtotime($form['expires_at'])) : false);
        if ($exp === false) $err['expires_at'] = 'Enter a valid date and time.';
        elseif ($exp && $pub && $exp <= $pub) $err['expires_at'] = 'The end must be after the publish date.';
        // Only ids of this company are kept
        $keep = fn (array $ids, string $sql) => $ids ? array_map('intval', array_column(db_rows($sql . ' AND id IN (' . db_in(count($ids)) . ')', array_merge([$cid], $ids)), 'id')) : [];
        if ($form['target'] === 'all') $target = ['all' => true];
        else {
            $target = ['org_unit_ids' => $keep($form['org'], "SELECT id FROM org_units WHERE company_id = ? AND unit_type IN ('department','section')"),
                       'branch_ids' => $keep($form['branch'], "SELECT id FROM org_units WHERE company_id = ? AND unit_type = 'branch'"),
                       'employee_ids' => $keep($form['emps'], 'SELECT id FROM employees WHERE company_id = ? AND deleted_at IS NULL')];
            if (!$target['org_unit_ids'] && !$target['branch_ids'] && !$target['employee_ids']) $err['target'] = 'Choose at least one department, branch or employee — or "All employees".';
        }
        $moved = [];
        $file = null;
        if (!$err) {
            try { $file = hrx_save_files('attachment', 'announcements/files', $moved, 1)[0] ?? null; }
            catch (InvalidArgumentException $ex) { $err['attachment'] = $ex->getMessage(); }
        }
        if (!$err) {
            if ($row) {
                db_exec('UPDATE announcements SET title = ?, body = ?, target = ?, requires_ack = ?, publish_at = ?, expires_at = ?, priority = ?' . ($file ? ', attachment_path = ?, attachment_name = ?' : '') . ' WHERE id = ?',
                        array_merge([$form['title'], $form['body'], json_encode($target), $form['requires_ack'], $pub, $exp ?: null, $form['priority']], $file ? [$file[0], $file[1]] : [], [$id]));
                if ($file && $row['attachment_path']) { require_once __DIR__ . '/includes/uploads.php'; delete_stored_file($row['attachment_path']); }
            } else {
                db_exec('INSERT INTO announcements (company_id, title, body, attachment_path, attachment_name, target, requires_ack, publish_at, expires_at, priority, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                        [$cid, $form['title'], $form['body'], $file[0] ?? null, $file[1] ?? null, json_encode($target), $form['requires_ack'], $pub, $exp ?: null, $form['priority'], $uid]);
                $id = (int) db()->insert_id;
            }
            audit($cid, $uid, 'announcements', $id, $row ? 'updated' : 'published', ['title' => $form['title'], 'target' => $target, 'requires_ack' => $form['requires_ack']]);
            $a = ann_find($id);
            $n = 0;
            if (strtotime($a['publish_at']) <= time()) {
                foreach (ann_audience($a) as $e) {
                    if ($u = user_of_employee((int) $e['id'])) { notify_user($u, $cid, 'announcement', ($a['priority'] === 'high' ? 'Important: ' : '') . $a['title'], (int) $a['requires_ack'] ? 'Please read and acknowledge.' : 'New announcement from HR.', 'announcements.php?id=' . $id, 'ann:' . $id); $n++; }
                }
            }
            flash('ok', 'Announcement saved.' . ($n ? " $n employee(s) notified." : (strtotime($a['publish_at']) > time() ? ' It appears on ' . fmt_date($a['publish_at'], 'M j, Y g:i A') . '.' : '')));
            redirect('announcements.php?id=' . $id);
        }
        foreach ($moved as $m) @unlink($m);
    }
    if ($op === 'archive') {
        $a = ann_find(post_id('id') ?? 0);
        if ($a) { db_exec('UPDATE announcements SET is_archived = 1 - is_archived WHERE id = ?', [(int) $a['id']]); audit((int) $a['company_id'], $uid, 'announcements', (int) $a['id'], (int) $a['is_archived'] ? 'restored' : 'archived', []); }
        flash('ok', $a && (int) $a['is_archived'] ? 'Announcement restored.' : 'Announcement archived.');
        redirect('announcements.php');
    }
    if (!$err) redirect('announcements.php');
}

// ------------------------------------------------------------------ one announcement
if ($id = get_id('id')) {
    $a = $manage ? ann_find($id) : null;          // HR: announcements of their own companies
    $asEmployee = !$a;
    if (!$a) {                                     // everyone else: only announcements addressed to them
        $a = db_row('SELECT a.*, u.name AS by_name FROM announcements a LEFT JOIN users u ON u.id = a.created_by WHERE a.id = ?', [$id]);
        if (!ann_visible($a, $meRow)) { flash('bad', 'Announcement not found.'); redirect('announcements.php?mine=1'); }
    }
    $mine = $meRow && ann_visible($a, $meRow) ? db_row('SELECT * FROM announcement_reads WHERE announcement_id = ? AND employee_id = ?', [$id, $me]) : null;
    if ($meRow && ann_visible($a, $meRow) && (!$mine || !$mine['read_at'])) {
        db_exec('INSERT INTO announcement_reads (announcement_id, employee_id, read_at) VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE read_at = COALESCE(read_at, NOW())', [$id, $me]);
        $mine = db_row('SELECT * FROM announcement_reads WHERE announcement_id = ? AND employee_id = ?', [$id, $me]);
    }
    $stats = null;
    if ($manage && !$asEmployee) {
        $aud = ann_audience($a);
        $reads = [];
        foreach (db_rows('SELECT * FROM announcement_reads WHERE announcement_id = ?', [$id]) as $r) $reads[(int) $r['employee_id']] = $r;
        if (($_GET['export'] ?? '') === 'csv') {
            audit((int) $a['company_id'], $uid, 'announcements', $id, 'ack_export', []);
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="announcement-' . $id . '-acknowledgments.csv"');
            $out = fopen('php://output', 'w'); fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Employee ID', 'Employee', 'Read', 'Acknowledged', 'Signed name']);
            foreach ($aud as $e) { $r = $reads[(int) $e['id']] ?? null; fputcsv($out, array_map('csv_safe', [$e['employee_no'], $e['last_name'] . ', ' . $e['first_name'], $r['read_at'] ?? '', $r['acknowledged_at'] ?? '', $r['signed_name'] ?? ''])); }
            fclose($out); exit;
        }
        $stats = ['aud' => $aud, 'reads' => $reads, 'read' => count(array_filter($aud, fn ($e) => !empty($reads[(int) $e['id']]['read_at']))), 'ack' => count(array_filter($aud, fn ($e) => !empty($reads[(int) $e['id']]['acknowledged_at'])))];
    }
    $t = json_decode((string) $a['target'], true) ?: ['all' => true];
    $names = function (array $ids, string $table) { if (!$ids) return []; return array_column(db_rows("SELECT name FROM org_units WHERE id IN (" . db_in(count($ids)) . ')', array_map('intval', $ids)), 'name'); };
    $targetText = !empty($t['all']) ? 'All employees' : implode(' · ', array_filter([
        ($d = $names($t['org_unit_ids'] ?? [], 'org')) ? 'Departments: ' . implode(', ', $d) : null,
        ($b = $names($t['branch_ids'] ?? [], 'org')) ? 'Branches: ' . implode(', ', $b) : null,
        !empty($t['employee_ids']) ? count($t['employee_ids']) . ' selected employee(s)' : null]));
    layout_start($a['title'], $manage ? 'announcements' : 'my_announcements');
    ?>
    <section class="page-head"><div>
      <p class="crumbs"><a href="announcements.php<?= $manage ? '' : '?mine=1' ?>">Announcements</a> / <?= e(fmt_date($a['publish_at'])) ?></p>
      <h1><?= e($a['title']) ?> <?= $a['priority'] === 'high' ? '<span class="chip chip--deleted">Important</span>' : '' ?><?= (int) $a['is_archived'] ? ' <span class="chip chip--muted">Archived</span>' : '' ?></h1>
      <p class="muted">From HR<?= $a['by_name'] ? ' · ' . e($a['by_name']) : '' ?> · <?= e(fmt_date($a['publish_at'], 'F j, Y g:i A')) ?><?= $manage ? ' · ' . e($targetText) : '' ?></p></div>
      <div class="page-actions"><?php if ($manage): ?><a class="btn btn--ghost" href="announcements.php?edit=<?= $id ?>">Edit</a><?php endif; ?><button type="button" class="btn btn--ghost" onclick="window.print()" data-no-icon><?= icon('printer') ?>Print</button></div>
    </section>
    <div class="grid gap-5 <?= $stats ? 'xl:grid-cols-5' : '' ?>">
      <div class="grid gap-5 content-start <?= $stats ? 'xl:col-span-3' : '' ?>">
        <article class="panel ann-body"><div class="ann-text"><?= nl2br(e($a['body'])) ?></div>
          <?php if ($a['attachment_path']): ?><a class="ann-file" href="announcements.php?file=<?= $id ?>" target="_blank" rel="noopener"><?= icon('file-text') ?><?= e($a['attachment_name'] ?: 'Attachment') ?></a><?php endif; ?>
        </article>
        <?php if ($mine && (int) $a['requires_ack']): ?>
          <?php if ($mine['acknowledged_at']): ?>
            <section class="panel ann-ack is-done"><h2><?= icon('check-circle') ?> Acknowledged</h2>
              <p>Signed by <strong><?= e((string) $mine['signed_name']) ?></strong> on <?= e(fmt_date($mine['acknowledged_at'], 'F j, Y g:i A')) ?>.</p>
              <?php if ($mine['signature_path']): ?><img class="ann-sig" src="announcements.php?sig=<?= $id ?>&amp;emp=<?= $me ?>" alt="Your signature"><?php endif; ?></section>
          <?php else: ?>
            <form method="post" action="announcements.php" class="panel ann-ack emp-form" id="ack">
              <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="ack"><input type="hidden" name="id" value="<?= $id ?>">
              <input type="hidden" name="signature" id="sigData">
              <h2>Acknowledgment required</h2>
              <label class="check"><input type="checkbox" name="agree" value="1" required> I have read and understood this announcement.</label>
              <label class="field"><span class="field__label">Full name</span><input class="input" name="signed_name" maxlength="200" required autocomplete="name" value="<?= e(trim($meRow['first_name'] . ' ' . $meRow['last_name'])) ?>"></label>
              <div class="field"><span class="field__label">Signature</span>
                <canvas class="sig-pad" id="sigPad" width="600" height="180" aria-label="Signature box: draw your signature"></canvas>
                <button type="button" class="btn btn--ghost btn--sm" id="sigClear" data-no-icon>Clear</button></div>
              <button class="btn btn--primary" type="submit" data-no-icon><?= icon('check') ?>Acknowledge</button>
            </form>
            <script>
            (() => {
              const c = document.getElementById("sigPad"), ctx = c.getContext("2d"), out = document.getElementById("sigData");
              let drawing = false, drawn = false;
              ctx.lineWidth = 2.4; ctx.lineCap = "round"; ctx.strokeStyle = "#111827";
              const pos = (e) => { const r = c.getBoundingClientRect(); return [(e.clientX - r.left) * c.width / r.width, (e.clientY - r.top) * c.height / r.height]; };
              c.addEventListener("pointerdown", (e) => { drawing = true; c.setPointerCapture(e.pointerId); ctx.beginPath(); ctx.moveTo(...pos(e)); });
              c.addEventListener("pointermove", (e) => { if (!drawing) return; ctx.lineTo(...pos(e)); ctx.stroke(); drawn = true; });
              const end = () => { if (drawing && drawn) out.value = c.toDataURL("image/png"); drawing = false; };
              c.addEventListener("pointerup", end); c.addEventListener("pointerleave", end);
              document.getElementById("sigClear").addEventListener("click", () => { ctx.clearRect(0, 0, c.width, c.height); drawn = false; out.value = ""; });
              document.getElementById("ack").addEventListener("submit", (e) => { if (!out.value) { e.preventDefault(); alert("Please sign in the signature box."); } });
            })();
            </script>
          <?php endif; ?>
        <?php endif; ?>
      </div>
      <?php if ($stats): ?>
      <section class="panel xl:col-span-2"><div class="panel__head"><h2>Read and acknowledged</h2><a class="btn btn--ghost btn--sm" href="announcements.php?id=<?= $id ?>&amp;export=csv" data-no-icon><?= icon('download') ?>CSV</a></div>
        <div class="kpis kpis--cards ann-kpis"><div class="kpi"><span class="kpi__label">Audience</span><span class="kpi__value"><?= count($stats['aud']) ?></span></div>
          <div class="kpi kpi--info"><span class="kpi__label">Read</span><span class="kpi__value"><?= $stats['read'] ?></span></div>
          <?php if ((int) $a['requires_ack']): ?><div class="kpi kpi--violet"><span class="kpi__label">Acknowledged</span><span class="kpi__value"><?= $stats['ack'] ?></span></div><?php endif; ?></div>
        <div class="table-wrap"><table class="data" data-datatable data-page-length="25" data-order='[]'>
          <thead><tr><th scope="col">Employee</th><th scope="col">Read</th><?php if ((int) $a['requires_ack']): ?><th scope="col">Acknowledged</th><th scope="col" class="no-sort">Signature</th><?php endif; ?></tr></thead>
          <tbody><?php foreach ($stats['aud'] as $e): $r = $stats['reads'][(int) $e['id']] ?? null; ?>
            <tr><td><span class="emp-name"><?= e($e['last_name'] . ', ' . $e['first_name']) ?></span><span class="emp-no"><?= e($e['employee_no']) ?></span></td>
              <td data-order="<?= e($r['read_at'] ?? '') ?>"><?= !empty($r['read_at']) ? e(fmt_date($r['read_at'], 'M j, g:i A')) : '<span class="t-empty">—</span>' ?></td>
              <?php if ((int) $a['requires_ack']): ?><td data-order="<?= e($r['acknowledged_at'] ?? '') ?>"><?= !empty($r['acknowledged_at']) ? '<span class="chip chip--enrolled chip--xs">' . e(fmt_date($r['acknowledged_at'], 'M j, g:i A')) . '</span><span class="emp-no">' . e((string) $r['signed_name']) . '</span>' : '<span class="chip chip--consent chip--xs">Waiting</span>' ?></td>
              <td><?= !empty($r['signature_path']) ? '<img class="ann-sig ann-sig--sm" loading="lazy" src="announcements.php?sig=' . $id . '&amp;emp=' . (int) $e['id'] . '" alt="Signature of ' . e($e['first_name']) . '">' : '' ?></td><?php endif; ?></tr>
          <?php endforeach; ?></tbody></table></div>
      </section>
      <?php endif; ?>
    </div>
    <?php
    layout_end();
    exit;
}

// ------------------------------------------------------------------ form (HR)
if ($manage && (($_GET['action'] ?? '') === 'new' || get_id('edit') || $form)) {
    $row = ($ed = get_id('edit')) ? ann_find($ed) : null;
    $t = $row ? (json_decode((string) $row['target'], true) ?: ['all' => true]) : ['all' => true];
    $v = $form ?? ($row ? ['title' => $row['title'], 'body' => $row['body'], 'target' => !empty($t['all']) ? 'all' : 'some', 'org' => $t['org_unit_ids'] ?? [], 'branch' => $t['branch_ids'] ?? [],
                           'emps' => $t['employee_ids'] ?? [], 'publish_at' => date('Y-m-d\TH:i', strtotime($row['publish_at'])), 'expires_at' => $row['expires_at'] ? date('Y-m-d\TH:i', strtotime($row['expires_at'])) : '',
                           'requires_ack' => (int) $row['requires_ack'], 'priority' => $row['priority']]
                        : ['title' => '', 'body' => '', 'target' => 'all', 'org' => [], 'branch' => [], 'emps' => [], 'publish_at' => date('Y-m-d\TH:i'), 'expires_at' => '', 'requires_ack' => 0, 'priority' => 'normal']);
    $units = db_rows('SELECT id, name, unit_type FROM org_units WHERE is_active = 1 AND ' . company_filter('company_id') . ' ORDER BY name');
    $emps = hrx_employees();
    layout_start($row ? 'Edit announcement' : 'New announcement', 'announcements_new');
    ?>
    <section class="page-head"><div><p class="crumbs"><a href="announcements.php">Announcements</a> / <?= $row ? 'Edit' : 'New' ?></p><h1><?= $row ? 'Edit announcement' : 'New announcement' ?></h1></div></section>
    <form method="post" action="announcements.php" enctype="multipart/form-data" class="emp-form" id="annForm" novalidate>
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="save"><?php if ($row): ?><input type="hidden" name="id" value="<?= (int) $row['id'] ?>"><?php endif; ?>
      <div class="grid gap-5 xl:grid-cols-3">
        <fieldset class="panel form-section xl:col-span-2"><legend>Announcement</legend>
          <label class="field"><span class="field__label">Title</span><input class="input" name="title" maxlength="200" value="<?= e($v['title']) ?>"<?= ui_aria($err, 'title') ?>><?= ui_err($err, 'title') ?></label>
          <label class="field"><span class="field__label">Message</span><textarea class="input" name="body" rows="10" maxlength="20000"<?= ui_aria($err, 'body') ?>><?= e($v['body']) ?></textarea><span class="field__hint">Plain text; line breaks are kept.</span><?= ui_err($err, 'body') ?></label>
          <label class="field"><span class="field__label">Attachment (PDF, JPG, PNG, up to 5 MB)</span><input class="input" type="file" name="attachment[]" accept="application/pdf,image/jpeg,image/png"<?= ui_aria($err, 'attachment') ?>>
            <?php if ($row && $row['attachment_path']): ?><span class="field__hint">Current: <?= e($row['attachment_name'] ?: 'attachment') ?> (choose a file to replace it)</span><?php endif; ?><?= ui_err($err, 'attachment') ?></label>
        </fieldset>
        <div class="grid gap-5 content-start">
          <fieldset class="panel form-section"><legend>Target employees</legend>
            <div class="seg-choice"><label class="choice-card"><input type="radio" name="target" value="all"<?= $v['target'] === 'all' ? ' checked' : '' ?>><span><strong>All employees</strong></span></label>
              <label class="choice-card"><input type="radio" name="target" value="some"<?= $v['target'] !== 'all' ? ' checked' : '' ?>><span><strong>Selected</strong></span></label></div>
            <div id="annSome"<?= $v['target'] === 'all' ? ' hidden' : '' ?>>
              <?php foreach (['department' => ['Departments', 'org_unit_ids', 'org'], 'branch' => ['Branches', 'branch_ids', 'branch']] as $ut => [$lab, $field, $key]): $list = array_filter($units, fn ($u) => $ut === 'department' ? in_array($u['unit_type'], ['department', 'section'], true) : $u['unit_type'] === 'branch'); if (!$list) continue; ?>
                <p class="field__label"><?= e($lab) ?></p><div class="checks-row"><?php foreach ($list as $u): ?><label class="check"><input type="checkbox" name="<?= $field ?>[]" value="<?= (int) $u['id'] ?>"<?= in_array((int) $u['id'], array_map('intval', $v[$key]), true) ? ' checked' : '' ?>> <?= e($u['name']) ?></label><?php endforeach; ?></div>
              <?php endforeach; ?>
              <p class="field__label">Specific employees</p>
              <select class="input" name="employee_ids[]" multiple size="6" aria-label="Specific employees"><?php foreach ($emps as $e): ?><option value="<?= (int) $e['id'] ?>"<?= in_array((int) $e['id'], array_map('intval', $v['emps']), true) ? ' selected' : '' ?>><?= e($e['last_name'] . ', ' . $e['first_name'] . ' (' . $e['employee_no'] . ')') ?></option><?php endforeach; ?></select>
              <span class="field__hint">Ctrl / Cmd + click to choose several. Employees in any chosen department, branch or list receive it.</span>
            </div><?= ui_err($err, 'target') ?>
          </fieldset>
          <fieldset class="panel form-section"><legend>Date and options</legend>
            <label class="field"><span class="field__label">Publish</span><input class="input" type="datetime-local" name="publish_at" value="<?= e($v['publish_at']) ?>"<?= ui_aria($err, 'publish_at') ?>><?= ui_err($err, 'publish_at') ?></label>
            <label class="field"><span class="field__label">Show until (optional)</span><input class="input" type="datetime-local" name="expires_at" value="<?= e((string) $v['expires_at']) ?>"<?= ui_aria($err, 'expires_at') ?>><?= ui_err($err, 'expires_at') ?></label>
            <label class="field"><span class="field__label">Priority</span><select class="input" name="priority"><?= ui_options(['normal' => 'Normal', 'high' => 'Important (pinned on top)'], $v['priority']) ?></select></label>
            <label class="check"><input type="checkbox" name="requires_ack" value="1"<?= (int) $v['requires_ack'] ? ' checked' : '' ?>> Acknowledgment required (name and signature)</label>
          </fieldset>
          <div class="form-actions"><a class="btn btn--ghost" href="announcements.php">Cancel</a><button class="btn btn--primary" type="submit" data-no-icon><?= icon('send') ?>Publish</button></div>
        </div>
      </div>
    </form>
    <script>(() => { const f = document.getElementById("annForm"), s = document.getElementById("annSome"); f.querySelectorAll('input[name="target"]').forEach((r) => r.addEventListener("change", () => { s.hidden = f.querySelector('input[name="target"]:checked').value === "all"; })); })();</script>
    <?php
    layout_end();
    exit;
}

// ------------------------------------------------------------------ employee feed
if (!$manage || !empty($_GET['mine'])) {
    if (!$meRow) { flash('bad', 'Your account is not linked to an employee record.'); redirect(home_page()); }
    $list = ann_for_employee($meRow);
    layout_start('Announcements', 'my_announcements');
    ?>
    <section class="page-head"><div><h1>Announcements</h1><p class="muted">News and memos from HR. Those marked "Acknowledge" need your name and signature.</p></div></section>
    <section class="panel"><?php if (!$list): ?><p class="empty">No announcements.</p><?php else: ?><ul class="ann-feed">
      <?php foreach ($list as $a): $needs = (int) $a['requires_ack'] && !$a['acknowledged_at']; ?>
        <li class="ann-item<?= !$a['read_at'] ? ' is-new' : '' ?>"><a href="announcements.php?id=<?= (int) $a['id'] ?>">
          <span class="ann-item__top"><strong><?= e($a['title']) ?></strong><span class="ann-item__chips"><?= $a['priority'] === 'high' ? '<span class="chip chip--deleted chip--xs">Important</span>' : '' ?><?= !$a['read_at'] ? '<span class="chip chip--ready chip--xs">New</span>' : '' ?><?= $needs ? '<span class="chip chip--consent chip--xs">Acknowledge</span>' : ((int) $a['requires_ack'] ? '<span class="chip chip--enrolled chip--xs">Acknowledged</span>' : '') ?></span></span>
          <span class="ann-item__snip"><?= e(limit_text(preg_replace('/\s+/', ' ', $a['body']), 180)) ?></span>
          <small><?= e(fmt_date($a['publish_at'], 'M j, Y g:i A')) ?><?= $a['attachment_path'] ? ' · attachment' : '' ?></small></a></li>
      <?php endforeach; ?></ul><?php endif; ?></section>
    <?php
    layout_end();
    exit;
}

// ------------------------------------------------------------------ HR list
$rows = db_rows('SELECT a.*, u.name AS by_name, (SELECT COUNT(*) FROM announcement_reads r WHERE r.announcement_id = a.id AND r.read_at IS NOT NULL) AS read_count,
                        (SELECT COUNT(*) FROM announcement_reads r WHERE r.announcement_id = a.id AND r.acknowledged_at IS NOT NULL) AS ack_count
                 FROM announcements a LEFT JOIN users u ON u.id = a.created_by WHERE ' . company_filter('a.company_id') . ' ORDER BY a.publish_at DESC LIMIT 500');
layout_start('Announcements', 'announcements');
?>
<section class="page-head"><div><h1>Announcements</h1><p class="muted">Publish to all employees or to departments, branches and specific people; see who read and acknowledged.</p></div>
  <div class="page-actions"><a class="btn btn--ghost" href="announcements.php?mine=1">My feed</a><a class="btn btn--primary" href="announcements.php?action=new" data-no-icon><?= icon('plus') ?>New announcement</a></div></section>
<section class="panel"><?php if (!$rows): ?><p class="empty">No announcements yet.</p><?php else: ?>
  <div class="table-wrap"><table class="data" data-datatable data-order='[[1,"desc"]]'>
    <thead><tr><th scope="col">Announcement</th><th scope="col">Date</th><th scope="col">Target</th><th scope="col" class="num">Read</th><th scope="col" class="num">Acknowledged</th><th scope="col">Status</th><th scope="col" class="no-sort"><span class="visually-hidden">Actions</span></th></tr></thead>
    <tbody><?php foreach ($rows as $a): $t = json_decode((string) $a['target'], true) ?: []; $aud = count(ann_audience($a)); ?>
      <tr><td><a class="emp-name" href="announcements.php?id=<?= (int) $a['id'] ?>"><?= e($a['title']) ?></a><span class="emp-no"><?= e((string) $a['by_name']) ?><?= $a['attachment_path'] ? ' · attachment' : '' ?></span></td>
        <td data-order="<?= e($a['publish_at']) ?>"><?= e(fmt_date($a['publish_at'], 'M j, Y g:i A')) ?></td>
        <td class="small"><?= !empty($t['all']) ? 'All employees' : e(implode(' · ', array_filter([!empty($t['org_unit_ids']) ? count($t['org_unit_ids']) . ' dept.' : null, !empty($t['branch_ids']) ? count($t['branch_ids']) . ' branch(es)' : null, !empty($t['employee_ids']) ? count($t['employee_ids']) . ' employee(s)' : null]))) ?><span class="emp-no"><?= $aud ?> people</span></td>
        <td class="num"><?= (int) $a['read_count'] ?> / <?= $aud ?></td><td class="num"><?= (int) $a['requires_ack'] ? (int) $a['ack_count'] . ' / ' . $aud : '<span class="t-empty">not required</span>' ?></td>
        <td><?= (int) $a['is_archived'] ? '<span class="chip chip--muted">Archived</span>' : (strtotime($a['publish_at']) > time() ? '<span class="chip chip--processing">Scheduled</span>' : ($a['expires_at'] && strtotime($a['expires_at']) < time() ? '<span class="chip chip--muted">Ended</span>' : '<span class="chip chip--enrolled">Published</span>')) ?><?= $a['priority'] === 'high' ? ' <span class="chip chip--deleted chip--xs">Important</span>' : '' ?></td>
        <td class="actions"><a class="btn btn--ghost btn--sm" href="announcements.php?edit=<?= (int) $a['id'] ?>">Edit</a><?= ui_post_button('announcements.php', ['op' => 'archive', 'id' => (int) $a['id']], (int) $a['is_archived'] ? 'Restore' : 'Archive', 'btn btn--ghost btn--sm') ?></td></tr>
    <?php endforeach; ?></tbody></table></div><?php endif; ?>
</section>
<?php layout_end();
