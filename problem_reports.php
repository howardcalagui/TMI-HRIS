<?php
/**
 * problem_reports.php — Administration → Problem reports: what users sent with "Report a problem" (account menu, Ctrl+B).
 * Super Admin and IT / Admin (permission support.manage). Status open / in progress / resolved, a note; the reporter is
 * notified when the report is resolved. Every change is audited.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/notify.php';
require_once __DIR__ . '/includes/support_lib.php';

$user = require_login();
ensure_permissions();
require_permission('support.manage');
support_schema();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect('problem_reports.php'); }
    $id = post_id('id') ?? 0;
    $r = db_row('SELECT * FROM problem_reports WHERE id = ?', [$id]);
    $status = (string) ($_POST['status'] ?? '');
    if ($r && isset(PROBLEM_STATUS[$status])) {
        $note = trim(limit_text((string) ($_POST['admin_note'] ?? ''), 1000));
        db_exec('UPDATE problem_reports SET status = ?, admin_note = ?, resolved_by = ?, resolved_at = ? WHERE id = ?',
                [$status, $note ?: null, $status === 'resolved' ? (int) $user['id'] : null, $status === 'resolved' ? date('Y-m-d H:i:s') : null, $id]);
        audit($r['company_id'] !== null ? (int) $r['company_id'] : null, (int) $user['id'], 'problem_reports', $id, 'updated', ['status' => $status, 'note' => $note], null, ['status' => $r['status']]);
        if ($status === 'resolved' && $r['status'] !== 'resolved') {
            notify_user((int) $r['user_id'], $r['company_id'] !== null ? (int) $r['company_id'] : null, 'problem_resolved', 'Your problem report was resolved: ' . $r['title'], $note ?: null, null);
        }
        flash('ok', 'Report no. ' . $id . ' saved.');
    }
    redirect('problem_reports.php' . (($_POST['back'] ?? '') === 'all' ? '?show=all' : ''));
}

$all = ($_GET['show'] ?? '') === 'all';
$rows = $all
    ? db_rows("SELECT r.*, u.name AS reporter, e.employee_no, ou.name AS dept, rb.name AS resolver FROM problem_reports r JOIN users u ON u.id = r.user_id
               LEFT JOIN employees e ON e.id = u.employee_id LEFT JOIN org_units ou ON ou.id = e.org_unit_id LEFT JOIN users rb ON rb.id = r.resolved_by
               ORDER BY r.status = 'resolved', r.id DESC LIMIT 300")
    : db_rows("SELECT r.*, u.name AS reporter, e.employee_no, ou.name AS dept, rb.name AS resolver FROM problem_reports r JOIN users u ON u.id = r.user_id
               LEFT JOIN employees e ON e.id = u.employee_id LEFT JOIN org_units ou ON ou.id = e.org_unit_id LEFT JOIN users rb ON rb.id = r.resolved_by
               WHERE r.status <> 'resolved' ORDER BY r.id DESC LIMIT 300");
$open = (int) db_value("SELECT COUNT(*) FROM problem_reports WHERE status <> 'resolved'");
$focus = get_id('id');
layout_start('Problem reports', 'problem_reports');
?>
<section class="page-head"><div><h1>Problem reports</h1><p class="muted">Sent by users with <em>Report a problem</em> (account menu or Ctrl+B), with the page they were on. <?= $open ?> open.</p></div>
  <div class="page-actions"><a class="btn btn--ghost" href="problem_reports.php<?= $all ? '' : '?show=all' ?>"><?= $all ? 'Open only' : 'Show resolved too' ?></a></div></section>
<?php if (!$rows): ?><section class="panel"><p class="empty">No <?= $all ? '' : 'open ' ?>problem reports.</p></section><?php endif; ?>
<?php foreach ($rows as $r): ?>
  <section class="panel pr-card<?= (int) $r['id'] === (int) $focus ? ' pr-card--focus' : '' ?>" id="r<?= (int) $r['id'] ?>">
    <div class="panel__head"><h2>No. <?= (int) $r['id'] ?> · <?= e($r['title']) ?></h2><?= ui_chip($r['status'] === 'resolved' ? 'active' : ($r['status'] === 'in_progress' ? 'pending' : 'deleted'), PROBLEM_STATUS[$r['status']] ?? $r['status']) ?></div>
    <dl class="facts facts--grid">
      <div><dt>From</dt><dd><?= e((string) $r['reporter']) ?><?= $r['employee_no'] ? ' · ' . e($r['employee_no']) : '' ?><?= $r['dept'] ? ' · ' . e($r['dept']) : '' ?></dd></div>
      <div><dt>Sent</dt><dd><?= e(fmt_date($r['created_at'], 'M j, Y g:i A')) ?></dd></div>
      <div><dt>Page</dt><dd class="mono small"><?php $pg = (string) $r['page']; ?><?= $pg === '' ? '—' : (preg_match('/^[a-z0-9_]+\.php(\?[A-Za-z0-9_=&%.\-]*)?$/', $pg) ? '<a href="' . e($pg) . '">' . e($pg) . '</a>' : e($pg)) ?></dd></div>
      <div><dt>Browser</dt><dd class="small"><?= e(presence_device($r['user_agent'])) ?></dd></div>
    </dl>
    <p class="pr-text"><?= nl2br(e((string) $r['details'])) ?></p>
    <form method="post" action="problem_reports.php" class="inline-row"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><input type="hidden" name="back" value="<?= $all ? 'all' : '' ?>">
      <select class="input" name="status" aria-label="Status"><?= ui_options(PROBLEM_STATUS, (string) $r['status']) ?></select>
      <input class="input" name="admin_note" maxlength="1000" placeholder="Note to the reporter (sent when resolved)" value="<?= e((string) $r['admin_note']) ?>" aria-label="Note">
      <button class="btn btn--primary btn--sm" type="submit">Save</button></form>
    <?php if ($r['resolved_at']): ?><p class="muted small">Resolved <?= e(fmt_date($r['resolved_at'], 'M j, Y g:i A')) ?> by <?= e((string) $r['resolver']) ?></p><?php endif; ?>
  </section>
<?php endforeach; ?>
<?php layout_end();
