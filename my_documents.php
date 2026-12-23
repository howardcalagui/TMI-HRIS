<?php
/**
 * my_documents.php — the signed-in employee's documents in one place:
 *   Contracts (employment_contracts) · Payslips (released payroll) · Certificates (training certificates, certificates released
 *   through HR tickets) · HR documents (employee documents in categories open to employees / HR, memos, job description).
 * Only the employee's own records; restricted categories (e.g. salary adjustment papers, biometric photos) are never listed.
 * Files open through private_file.php / hr_tickets.php, which check ownership again.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/ess_lib.php';
require_once __DIR__ . '/includes/payroll_view.php';

$user = require_login();
require_permission('self.payslips');                                    // My records (access level)
ensure_permissions();
ess_schema();
$me = my_employee_id();
if (!$me) { flash('bad', 'Your account is not linked to an employee record.'); redirect(home_page()); }

$contracts = db_rows("SELECT id, contract_no, employment_type, start_date, end_date, status, file_path FROM employment_contracts WHERE employee_id = ? AND status <> 'draft' ORDER BY start_date DESC", [$me]);
$slips = payslips_of($me, null, 24);
$certs = db_rows("SELECT et.id, t.title, et.date_to, et.expiry_date, et.certificate_document_id FROM employee_trainings et JOIN trainings t ON t.id = et.training_id
                  WHERE et.employee_id = ? AND et.certificate_document_id IS NOT NULL ORDER BY et.date_to DESC", [$me]);
$released = db_rows("SELECT id, ticket_no, ticket_type, subject, completed_at, output_name FROM hr_tickets WHERE employee_id = ? AND status = 'completed' AND output_file_path IS NOT NULL ORDER BY completed_at DESC", [$me]);
$docs = db_rows("SELECT d.id, d.title, d.created_at, d.expiry_date, d.status, c.name AS category FROM employee_documents d JOIN document_categories c ON c.id = d.category_id
                 WHERE d.employee_id = ? AND d.deleted_at IS NULL AND c.access_level IN ('employee','hr') AND c.name NOT IN ('Training Certificates') AND NOT EXISTS (SELECT 1 FROM employee_documents n WHERE n.replaces_document_id = d.id AND n.deleted_at IS NULL)
                 ORDER BY d.created_at DESC", [$me]);
$memos = db_rows('SELECT id, period_month, acknowledged_at FROM attendance_memos WHERE employee_id = ? ORDER BY period_month DESC', [$me]);
$count = count($contracts) + count($slips) + count($certs) + count($released) + count($docs) + count($memos);
layout_start('My documents', 'my_documents');
?>
<section class="page-head"><div><h1>My documents</h1><p class="muted">Your contracts, payslips, certificates and HR documents. Need a certificate? <a href="hr_tickets.php?action=new&amp;type=coe">Request one</a>.</p></div></section>
<div class="kpis kpis--cards"><div class="kpi"><span class="kpi__label">Documents</span><span class="kpi__value"><?= $count ?></span></div></div>
<div class="grid gap-5 xl:grid-cols-2">
  <section class="panel"><h2><?= icon('file-text') ?> Contracts <span class="count"><?= count($contracts) ?></span></h2>
    <?php if (!$contracts): ?><p class="empty">No contracts on file.</p><?php else: ?><ul class="doc-list"><?php foreach ($contracts as $c): ?>
      <li><div><strong><?= e($c['contract_no']) ?></strong><small><?= e(ucwords(str_replace('_', ' ', $c['employment_type']))) ?> · <?= e(fmt_date($c['start_date'])) ?><?= $c['end_date'] ? ' – ' . e(fmt_date($c['end_date'])) : '' ?> · <?= e(ucfirst($c['status'])) ?></small></div>
        <?= $c['file_path'] ? '<a class="btn btn--ghost btn--sm" href="private_file.php?contract=' . (int) $c['id'] . '" target="_blank" rel="noopener">Open</a>' : '<span class="muted small">No file</span>' ?></li><?php endforeach; ?></ul><?php endif; ?></section>

  <section class="panel"><h2><?= icon('landmark') ?> Payslips <span class="count"><?= count($slips) ?></span></h2>
    <?php if (!$slips): ?><p class="empty">No released payslips yet.</p><?php else: ?><ul class="doc-list"><?php foreach (array_slice($slips, 0, 6) as $s): ?>
      <li><div><strong><?= e(fmt_date($s['period_start'], 'M j')) ?> – <?= e(fmt_date($s['period_end'], 'M j, Y')) ?></strong><small>Paid <?= e(fmt_date($s['pay_date'])) ?> · net ₱<?= e(number_format((float) $s['net_pay'], 2)) ?></small></div>
        <a class="btn btn--ghost btn--sm" href="payroll_history.php?id=<?= (int) $s['id'] ?>">Open</a></li><?php endforeach; ?></ul>
      <a class="link-more" href="payroll_history.php">All payslips <?= icon('arrow-right') ?></a><?php endif; ?></section>

  <section class="panel"><h2><?= icon('graduation') ?> Certificates <span class="count"><?= count($certs) + count($released) ?></span></h2>
    <?php if (!$certs && !$released): ?><p class="empty">No certificates yet.</p><?php else: ?><ul class="doc-list">
      <?php foreach ($released as $r): ?><li><div><strong><?= e(TICKET_TYPES[$r['ticket_type']] ?? $r['subject']) ?></strong><small><?= e($r['ticket_no']) ?> · released <?= e(fmt_date($r['completed_at'])) ?></small></div>
        <a class="btn btn--ghost btn--sm" href="hr_tickets.php?file=<?= (int) $r['id'] ?>&amp;kind=output" target="_blank" rel="noopener">Download</a></li><?php endforeach; ?>
      <?php foreach ($certs as $c): ?><li><div><strong><?= e($c['title']) ?></strong><small>Training certificate<?= $c['date_to'] ? ' · ' . e(fmt_date($c['date_to'])) : '' ?><?= $c['expiry_date'] ? ' · expires ' . e(fmt_date($c['expiry_date'])) : '' ?></small></div>
        <a class="btn btn--ghost btn--sm" href="private_file.php?doc=<?= (int) $c['certificate_document_id'] ?>" target="_blank" rel="noopener">Open</a></li><?php endforeach; ?>
    </ul><?php endif; ?></section>

  <section class="panel"><h2><?= icon('id-card') ?> HR documents <span class="count"><?= count($docs) + count($memos) + 1 ?></span></h2>
    <ul class="doc-list">
      <li><div><strong>Job description</strong><small>Your position's current, approved job description</small></div><a class="btn btn--ghost btn--sm" href="job_descriptions.php?mine=1">Open</a></li>
      <?php foreach ($memos as $m): ?><li><div><strong>Tardiness memo — <?= e(date('F Y', strtotime($m['period_month']))) ?></strong><small><?= $m['acknowledged_at'] ? 'Acknowledged ' . e(fmt_date($m['acknowledged_at'])) : 'Not yet acknowledged' ?></small></div><a class="btn btn--ghost btn--sm" href="memos.php?id=<?= (int) $m['id'] ?>">Open</a></li><?php endforeach; ?>
      <?php foreach ($docs as $d): ?><li><div><strong><?= e($d['title']) ?></strong><small><?= e($d['category']) ?> · <?= e(fmt_date($d['created_at'])) ?><?= $d['expiry_date'] ? ' · expires ' . e(fmt_date($d['expiry_date'])) : '' ?></small></div>
        <a class="btn btn--ghost btn--sm" href="private_file.php?doc=<?= (int) $d['id'] ?>" target="_blank" rel="noopener">Open</a></li><?php endforeach; ?>
    </ul>
    <p class="small"><a href="hr_tickets.php?action=new&amp;type=document_submission">Submit a document to HR</a></p></section>
</div>
<?php layout_end();
