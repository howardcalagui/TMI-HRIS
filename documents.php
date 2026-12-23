<?php
/**
 * documents.php — Employee document repository (section 8).
 *   (no params)     employees with their documents: total, for verification, expiring (90 days), expired
 *   ?employee=ID    one employee's repository by category: upload, view, download, replace (new version), verify / reject, delete
 *   ?doc=ID         one document: version history and audit trail
 * Who: HR (documents.manage) manages; Management and the employee see what the category's access level allows
 * (includes/documents_lib.php). Files are served by private_file.php after the same check; every access is audited.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/hrx_lib.php';
require_once __DIR__ . '/includes/documents_lib.php';
require_once __DIR__ . '/includes/uploads.php';
require_once __DIR__ . '/includes/profile_lib.php';

$user = require_login();
ensure_permissions();
doc_seed_categories();
$uid = (int) $user['id'];
$hr = doc_can_manage();
$mgmt = doc_is_management();
$me = (int) ($user['employee_id'] ?? 0);
$cats = db_rows('SELECT * FROM document_categories ORDER BY name');
$catById = array_column($cats, null, 'id');

function doc_find(int $id): ?array
{
    return db_row('SELECT d.*, c.name AS category, c.access_level, e.first_name, e.last_name, e.employee_no, uu.name AS uploaded_by_name, uv.name AS verified_by_name
                   FROM employee_documents d JOIN document_categories c ON c.id = d.category_id JOIN employees e ON e.id = d.employee_id
                   LEFT JOIN users uu ON uu.id = d.uploaded_by LEFT JOIN users uv ON uv.id = d.verified_by WHERE d.id = ? AND d.deleted_at IS NULL', [$id]);
}

/** Validates and stores an uploaded file; returns [rel path, mime, size] or an error string. */
function doc_store_upload(int $employeeId, array &$moved)
{
    [$tmp, $ext, $size, $err] = check_upload('file', ['pdf', 'jpg', 'png'], null, DOC_MAX_BYTES);
    if ($err) return $err;
    if (!$tmp) return 'Choose the file (PDF, JPG or PNG, up to 10 MB).';
    $rel = save_upload($tmp, $ext, 'documents/' . $employeeId, 'doc', $moved);
    return [$rel, $ext === 'pdf' ? 'application/pdf' : ($ext === 'png' ? 'image/png' : 'image/jpeg'), $size];
}

// ------------------------------------------------------------------ POST (HR only)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect('documents.php'); }
    if (!$hr) require_permission('documents.manage');
    $op = (string) ($_POST['op'] ?? '');
    $moved = [];

    if ($op === 'upload') {
        $eid = post_id('employee_id') ?? 0;
        $emp = db_row('SELECT id, company_id FROM employees WHERE id = ? AND deleted_at IS NULL AND ' . company_filter('company_id'), [$eid]);
        $cat = $catById[post_id('category_id') ?? 0] ?? null;
        $title = post_str('title', 200);
        $issued = ($_POST['issued_date'] ?? '') !== '' ? valid_date($_POST['issued_date']) : null;
        $expiry = ($_POST['expiry_date'] ?? '') !== '' ? valid_date($_POST['expiry_date']) : null;
        if (!$emp || !$cat || $title === '') { flash('bad', 'Choose the category and enter the title.'); redirect('documents.php?employee=' . $eid . '#upload'); }
        if ($issued && $expiry && $expiry < $issued) { flash('bad', 'The expiration is before the issue date.'); redirect('documents.php?employee=' . $eid . '#upload'); }
        $f = doc_store_upload($eid, $moved);
        if (!is_array($f)) { flash('bad', $f); redirect('documents.php?employee=' . $eid . '#upload'); }
        db_exec("INSERT INTO employee_documents (company_id, employee_id, category_id, title, file_path, mime_type, file_size, version, issued_date, expiry_date, status, remarks, uploaded_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?, 'for_verification', ?, ?)",
                [(int) $emp['company_id'], $eid, (int) $cat['id'], $title, $f[0], $f[1], $f[2], $issued, $expiry, trim(limit_text((string) ($_POST['remarks'] ?? ''), 1000)) ?: null, $uid]);
        $did = (int) db()->insert_id;
        audit((int) $emp['company_id'], $uid, 'employee_documents', $did, 'uploaded', ['category' => $cat['name'], 'title' => $title]);
        flash('ok', "\"$title\" uploaded. Verify it when checked.");
        redirect('documents.php?employee=' . $eid);
    }

    $d = doc_find(post_id('id') ?? 0);
    if (!$d || !in_array((int) $d['company_id'], allowed_company_ids(), true)) { flash('bad', 'Document not found.'); redirect('documents.php'); }
    $back = 'documents.php?doc=' . (int) $d['id'];
    if (db_value('SELECT 1 FROM employee_documents WHERE replaces_document_id = ? AND deleted_at IS NULL', [(int) $d['id']])) { flash('bad', 'This is an older version. Work on the current version.'); redirect($back); }

    if ($op === 'replace') {
        $f = doc_store_upload((int) $d['employee_id'], $moved);
        if (!is_array($f)) { flash('bad', $f); redirect($back . '#replace'); }
        $expiry = ($_POST['expiry_date'] ?? '') !== '' ? valid_date($_POST['expiry_date']) : null;
        $issued = ($_POST['issued_date'] ?? '') !== '' ? valid_date($_POST['issued_date']) : null;
        db_exec("INSERT INTO employee_documents (company_id, employee_id, category_id, requirement_id, title, file_path, mime_type, file_size, version, replaces_document_id, issued_date, expiry_date, status, remarks, uploaded_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'for_verification', ?, ?)",
                [(int) $d['company_id'], (int) $d['employee_id'], (int) $d['category_id'], $d['requirement_id'], $d['title'], $f[0], $f[1], $f[2], (int) $d['version'] + 1, (int) $d['id'],
                 $issued ?? $d['issued_date'], $expiry ?? $d['expiry_date'], trim(limit_text((string) ($_POST['remarks'] ?? ''), 1000)) ?: null, $uid]);
        $nid = (int) db()->insert_id;
        audit((int) $d['company_id'], $uid, 'employee_documents', $nid, 'replaced', ['previous' => (int) $d['id'], 'version' => (int) $d['version'] + 1]);
        flash('ok', 'New version ' . ((int) $d['version'] + 1) . ' uploaded. The previous version is kept in the history.');
        redirect('documents.php?doc=' . $nid);
    }
    if ($op === 'verify' || $op === 'reject') {
        if (!empty($user['employee_id']) && (int) $d['employee_id'] === (int) $user['employee_id'] && !is_super_admin()) { flash('bad', 'Another HR officer must verify your own documents.'); redirect($back); }
        if ((int) $d['employee_id'] === $me) { flash('bad', 'You cannot verify your own document.'); redirect($back); }
        $remarks = trim(limit_text((string) ($_POST['remarks'] ?? ''), 1000)) ?: null;
        if ($op === 'reject' && !$remarks) { flash('bad', 'Give the reason for rejecting.'); redirect($back); }
        db_exec('UPDATE employee_documents SET status = ?, verified_by = ?, verified_at = NOW(), remarks = COALESCE(?, remarks) WHERE id = ?', [$op === 'verify' ? 'verified' : 'rejected', $uid, $remarks, (int) $d['id']]);
        audit((int) $d['company_id'], $uid, 'employee_documents', (int) $d['id'], $op === 'verify' ? 'verified' : 'rejected', ['remarks' => $remarks]);
        flash('ok', $op === 'verify' ? 'Verified.' : 'Rejected. Ask the employee for a new copy.');
        redirect($back);
    }
    if ($op === 'delete') {
        $why = trim(limit_text((string) ($_POST['reason'] ?? ''), 300));
        if ($why === '') { flash('bad', 'Give the reason for deleting.'); redirect($back); }
        // Soft delete of the whole chain (all versions); files stay in storage for the audit trail
        foreach (doc_versions((int) $d['id']) as $v) db_exec('UPDATE employee_documents SET deleted_at = NOW() WHERE id = ?', [(int) $v['id']]);
        audit((int) $d['company_id'], $uid, 'employee_documents', (int) $d['id'], 'deleted', ['reason' => $why, 'title' => $d['title']]);
        flash('ok', 'Document deleted.');
        redirect('documents.php?employee=' . (int) $d['employee_id']);
    }
    redirect($back);
}

// ------------------------------------------------------------------ one document: versions + audit trail
if ($id = get_id('doc')) {
    $d = doc_find($id);
    if (!$d || !doc_can_view($d)) { flash('bad', 'Document not found.'); redirect('documents.php'); }
    $versions = doc_versions($id);
    $isCurrent = !db_value('SELECT 1 FROM employee_documents WHERE replaces_document_id = ? AND deleted_at IS NULL', [$id]);
    $ids = array_map(fn ($v) => (int) $v['id'], $versions);
    $trail = db_rows('SELECT a.*, u.name AS by_name FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id WHERE a.auditable_type = ? AND a.auditable_id IN (' . db_in(count($ids)) . ') ORDER BY a.id DESC LIMIT 200',
                     array_merge(['employee_documents'], $ids));
    $st = doc_expiry_state($d['expiry_date']);
    layout_start('Document · ' . $d['title'], 'documents');
    ?>
    <section class="page-head"><div><p class="crumbs"><a href="documents.php?employee=<?= (int) $d['employee_id'] ?>"><?= e($d['last_name'] . ', ' . $d['first_name']) ?> · documents</a> / <?= e($d['title']) ?></p>
      <h1><?= e($d['title']) ?> <span class="chip chip--muted">v<?= (int) $d['version'] ?></span> <?= hrx_chip(DOC_STATUS, $d['status']) ?></h1>
      <p class="muted"><?= e($d['category']) ?> · <?= e(DOC_ACCESS_LABELS[$d['access_level']] ?? $d['access_level']) ?><?= $st ? ' · ' . e($st[0]) : '' ?></p></div>
      <div class="page-actions"><a class="btn btn--ghost" href="private_file.php?doc=<?= $id ?>" target="_blank" rel="noopener">View</a><a class="btn btn--primary" href="private_file.php?doc=<?= $id ?>&amp;download=1" data-no-icon><?= icon('download') ?>Download</a></div></section>
    <?php if (!$isCurrent): ?><div class="note note--warn"><?= icon('info') ?><span>This is an older version. The current version is newer.</span></div><?php endif; ?>
    <div class="grid gap-5 xl:grid-cols-3">
      <div class="grid gap-5 content-start xl:col-span-2">
        <section class="panel"><h2>Version history</h2><div class="table-wrap"><table class="data"><thead><tr><th scope="col">Version</th><th scope="col">Uploaded</th><th scope="col">Issued</th><th scope="col">Expires</th><th scope="col">Verified</th><th scope="col">Status</th><th scope="col"><span class="visually-hidden">File</span></th></tr></thead><tbody>
          <?php foreach ($versions as $v): ?><tr<?= (int) $v['id'] === $id ? ' class="is-current"' : '' ?>><td>v<?= (int) $v['version'] ?><?= $v === $versions[0] && $isCurrent ? ' <span class="chip chip--ready chip--xs">current</span>' : '' ?></td>
            <td><?= e(fmt_date($v['created_at'], 'M j, Y g:i A')) ?><span class="emp-no"><?= e((string) $v['uploaded_by_name']) ?></span></td><td><?= $v['issued_date'] ? e(fmt_date($v['issued_date'])) : '—' ?></td>
            <td><?= $v['expiry_date'] ? e(fmt_date($v['expiry_date'])) : '—' ?></td><td><?= $v['verified_at'] ? e(fmt_date($v['verified_at'])) . '<span class="emp-no">' . e((string) $v['verified_by_name']) . '</span>' : '—' ?></td>
            <td><?= hrx_chip(DOC_STATUS, $v['status']) ?></td><td class="actions"><a class="btn btn--ghost btn--sm" href="private_file.php?doc=<?= (int) $v['id'] ?>" target="_blank" rel="noopener">View</a><a class="btn btn--ghost btn--sm" href="private_file.php?doc=<?= (int) $v['id'] ?>&amp;download=1">Download</a></td></tr><?php endforeach; ?>
        </tbody></table></div><?php if ($d['remarks']): ?><p class="small mt-3"><strong>Remarks:</strong> <?= e($d['remarks']) ?></p><?php endif; ?></section>
        <section class="panel"><h2>Audit trail</h2><?php if (!$trail): ?><p class="muted small">No entries.</p><?php else: ?><ul class="line-list"><?php foreach ($trail as $t): ?>
          <li><strong><?= e(ucfirst(str_replace('_', ' ', $t['event']))) ?></strong> <span class="muted small"><?= e(fmt_date($t['created_at'], 'M j, Y g:i A')) ?> · <?= e((string) ($t['by_name'] ?? 'system')) ?><?= $t['ip_address'] ?? null ? ' · ' . e($t['ip_address']) : '' ?></span></li><?php endforeach; ?></ul><?php endif; ?></section>
      </div>
      <?php if ($hr && $isCurrent): ?><div class="grid gap-5 content-start">
        <?php if ((int) $d['employee_id'] !== $me && $d['status'] !== 'verified'): ?><form method="post" action="documents.php" class="panel emp-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="id" value="<?= $id ?>">
          <h2>Verification</h2><label class="field"><span class="field__label">Remarks (required to reject)</span><input class="input" name="remarks" maxlength="1000"></label>
          <div class="sa-decide__btns"><button class="btn btn--primary btn--sm" type="submit" name="op" value="verify">Verify</button><button class="btn btn--danger btn--sm" type="submit" name="op" value="reject">Reject</button></div></form><?php endif; ?>
        <form method="post" action="documents.php" enctype="multipart/form-data" class="panel emp-form" id="replace"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="replace"><input type="hidden" name="id" value="<?= $id ?>">
          <h2>Replace (new version)</h2><input class="input" type="file" name="file" accept="application/pdf,image/jpeg,image/png" required aria-label="New file">
          <div class="form-grid"><label class="field"><span class="field__label">Issued</span><input class="input" type="date" name="issued_date"></label><label class="field"><span class="field__label">Expires</span><input class="input" type="date" name="expiry_date"></label></div>
          <label class="field"><span class="field__label">Remarks</span><input class="input" name="remarks" maxlength="1000"></label><button class="btn btn--primary btn--sm" type="submit">Upload version <?= (int) $d['version'] + 1 ?></button></form>
        <form method="post" action="documents.php" class="panel emp-form js-confirm" data-confirm="Delete this document and all its versions?"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="delete"><input type="hidden" name="id" value="<?= $id ?>">
          <h2>Delete</h2><input class="input" name="reason" maxlength="300" required placeholder="Reason" aria-label="Reason"><button class="btn btn--ghost btn--sm mt-3" type="submit">Delete document</button></form>
      </div><?php endif; ?>
    </div>
    <?php
    layout_end();
    exit;
}

// ------------------------------------------------------------------ one employee's repository
$eid = get_id('employee') ?? (!empty($_GET['mine']) ? $me : 0);
if ($eid) {
    $emp = db_row('SELECT e.*, ou.name AS dept FROM employees e LEFT JOIN org_units ou ON ou.id = e.org_unit_id WHERE e.id = ? AND e.deleted_at IS NULL AND ' . company_filter('e.company_id'), [$eid]);
    if (!$emp || (!$hr && !$mgmt && $eid !== $me)) { flash('bad', 'Employee not found.'); redirect($me ? 'documents.php?mine=1' : home_page()); }
    $docs = array_values(array_filter(doc_current($eid), fn ($d) => doc_can_view($d + ['company_id' => $emp['company_id']])));
    $byCat = [];
    foreach ($docs as $d) $byCat[$d['category']][] = $d;
    $vcount = [];
    foreach ($docs as $d) $vcount[(int) $d['id']] = (int) $d['version'];
    $own = $eid === $me && !$hr;
    layout_start($own ? 'My documents' : 'Documents · ' . $emp['first_name'] . ' ' . $emp['last_name'], $own ? 'my_documents' : 'documents');
    if (!$own && ($master = profile_load($eid))) profile_header($master, 'documents');
    else { ?><section class="page-head"><div><h1>My documents</h1><p class="muted">Documents HR keeps in your 201 file that you may see. Ask HR to update or replace any of them.</p></div></section><?php }
    ?>
    <section class="panel"><div class="panel__head"><h2>Documents <span class="count"><?= count($docs) ?></span></h2>
      <?php if ($hr): ?><a class="btn btn--primary btn--sm" href="#upload" data-no-icon><?= icon('upload') ?>Upload</a><?php endif; ?></div>
      <?php if (!$docs): ?><p class="empty">No documents yet.</p><?php endif; ?>
      <?php foreach ($byCat as $cat => $list): ?>
        <h3 class="doc-cat"><?= e($cat) ?> <span class="muted small"><?= e(DOC_ACCESS_LABELS[$list[0]['access_level']] ?? '') ?></span></h3>
        <div class="table-wrap"><table class="data"><thead><tr><th scope="col">Document</th><th scope="col">Uploaded</th><th scope="col">Expiration</th><th scope="col">Verification</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead><tbody>
          <?php foreach ($list as $d): $st = doc_expiry_state($d['expiry_date']); ?><tr>
            <td><a class="emp-name" href="documents.php?doc=<?= (int) $d['id'] ?>"><?= e($d['title']) ?></a><span class="emp-no">v<?= (int) $d['version'] ?><?= (int) $d['version'] > 1 ? ' · ' . ((int) $d['version'] - 1) . ' earlier version(s)' : '' ?></span></td>
            <td><?= e(fmt_date($d['created_at'])) ?><span class="emp-no"><?= e((string) $d['uploaded_by_name']) ?></span></td>
            <td><?= $d['expiry_date'] ? e(fmt_date($d['expiry_date'])) . ($st ? ' <span class="chip chip--' . $st[1] . ' chip--xs">' . e($st[0]) . '</span>' : '') : '—' ?></td>
            <td><?= hrx_chip(DOC_STATUS, $d['status']) ?><?= $d['verified_at'] ? '<span class="emp-no">' . e((string) $d['verified_by_name']) . ' · ' . e(fmt_date($d['verified_at'])) . '</span>' : '' ?></td>
            <td class="actions"><a class="btn btn--ghost btn--sm" href="private_file.php?doc=<?= (int) $d['id'] ?>" target="_blank" rel="noopener">View</a><a class="btn btn--ghost btn--sm" href="private_file.php?doc=<?= (int) $d['id'] ?>&amp;download=1">Download</a>
              <?php if ($hr): ?><a class="btn btn--ghost btn--sm" href="documents.php?doc=<?= (int) $d['id'] ?>#replace">Replace</a><?php endif; ?></td></tr><?php endforeach; ?>
        </tbody></table></div>
      <?php endforeach; ?>
    </section>
    <?php if ($hr): ?>
    <form method="post" action="documents.php" enctype="multipart/form-data" class="panel emp-form" id="upload"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="upload"><input type="hidden" name="employee_id" value="<?= $eid ?>">
      <h2>Upload a document</h2>
      <div class="form-grid form-grid--3">
        <label class="field"><span class="field__label">Category</span><select class="input" name="category_id" required><?php foreach ($cats as $c): ?><option value="<?= (int) $c['id'] ?>"><?= e($c['name']) ?> — <?= e(DOC_ACCESS_LABELS[$c['access_level']] ?? $c['access_level']) ?></option><?php endforeach; ?></select></label>
        <label class="field"><span class="field__label">Title</span><input class="input" name="title" maxlength="200" required placeholder="e.g. NBI clearance 2026"></label>
        <label class="field"><span class="field__label">File (PDF, JPG, PNG · max 10 MB)</span><input class="input" type="file" name="file" accept="application/pdf,image/jpeg,image/png" required></label>
        <label class="field"><span class="field__label">Issued</span><input class="input" type="date" name="issued_date"></label>
        <label class="field"><span class="field__label">Expires</span><input class="input" type="date" name="expiry_date"></label>
        <label class="field"><span class="field__label">Remarks</span><input class="input" name="remarks" maxlength="1000"></label></div>
      <p class="muted small">Expiring documents alert HR and the employee 90, 60, 30 and 15 days before and on expiry.</p>
      <button class="btn btn--primary btn--sm" type="submit">Upload</button></form>
    <?php endif;
    layout_end();
    exit;
}

// ------------------------------------------------------------------ overview
if (!$hr && !$mgmt) redirect('documents.php?mine=1');
$rows = db_rows("SELECT e.id, e.employee_no, e.first_name, e.last_name, ou.name AS dept,
                        COUNT(d.id) AS docs, SUM(d.status IN ('submitted','pending','for_verification')) AS waiting,
                        SUM(d.expiry_date BETWEEN CURDATE() AND CURDATE() + INTERVAL 90 DAY) AS expiring, SUM(d.expiry_date < CURDATE()) AS expired
                 FROM employees e LEFT JOIN org_units ou ON ou.id = e.org_unit_id
                 LEFT JOIN employee_documents d ON d.employee_id = e.id AND d.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM employee_documents n WHERE n.replaces_document_id = d.id AND n.deleted_at IS NULL)
                 WHERE e.deleted_at IS NULL AND e.employment_status IN ('active','on_leave') AND " . company_filter('e.company_id') . '
                 GROUP BY e.id, e.employee_no, e.first_name, e.last_name, ou.name ORDER BY e.last_name, e.first_name');
$tot = ['docs' => array_sum(array_column($rows, 'docs')), 'waiting' => array_sum(array_column($rows, 'waiting')), 'expiring' => array_sum(array_column($rows, 'expiring')), 'expired' => array_sum(array_column($rows, 'expired'))];
layout_start('Document repository', 'documents');
?>
<section class="page-head"><div><h1>Document repository</h1><p class="muted">Every employee's 201-file documents by category, with versions, verification, expiry alerts and an audit trail.</p></div>
  <div class="page-actions"><a class="btn btn--ghost" href="hr_reports.php?r=cp_expiring">Expiring report</a><a class="btn btn--ghost" href="hr_reports.php?r=cp_expired">Expired report</a></div></section>
<div class="kpis kpis--cards"><div class="kpi"><span class="kpi__label">Current documents</span><span class="kpi__value"><?= (int) $tot['docs'] ?></span></div>
  <div class="kpi kpi--info"><span class="kpi__label">For verification</span><span class="kpi__value"><?= (int) $tot['waiting'] ?></span></div>
  <div class="kpi kpi--warn"><span class="kpi__label">Expiring in 90 days</span><span class="kpi__value"><?= (int) $tot['expiring'] ?></span></div>
  <div class="kpi kpi--bad"><span class="kpi__label">Expired</span><span class="kpi__value"><?= (int) $tot['expired'] ?></span></div></div>
<section class="panel"><div class="table-wrap"><table class="data" data-datatable data-page-length="50">
  <thead><tr><th scope="col">Employee</th><th scope="col">Department</th><th scope="col" class="num">Documents</th><th scope="col" class="num">For verification</th><th scope="col" class="num">Expiring</th><th scope="col" class="num">Expired</th></tr></thead><tbody>
  <?php foreach ($rows as $r): ?><tr><td><a class="emp-name" href="documents.php?employee=<?= (int) $r['id'] ?>"><?= e($r['last_name'] . ', ' . $r['first_name']) ?></a><span class="emp-no"><?= e($r['employee_no']) ?></span></td>
    <td><?= e((string) $r['dept']) ?></td><td class="num"><?= (int) $r['docs'] ?></td><td class="num"><?= (int) $r['waiting'] ?></td>
    <td class="num<?= (int) $r['expiring'] ? ' warn' : '' ?>"><?= (int) $r['expiring'] ?></td><td class="num<?= (int) $r['expired'] ? ' neg' : '' ?>"><?= (int) $r['expired'] ?></td></tr><?php endforeach; ?>
</tbody></table></div></section>
<?php layout_end();
