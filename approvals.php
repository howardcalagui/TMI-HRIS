<?php
/**
 * approvals.php — Everything waiting for the signed-in user's decision (overtime, leave, salary adjustments), plus their recent decisions.
 * Decisions are made on each request's own page so the approver sees the full details first.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/leave_lib.php';

$user = require_login();
ensure_permissions();
$perms = ['self.leave', 'self.overtime', 'leave.manage', 'overtime.manage', 'salary.view', 'evaluations.manage', 'performance.review', 'recruitment.manage', 'recruitment.approve', 'team.view', 'clearance.sign'];
if (!array_filter($perms, 'user_can')) require_permission('self.leave');
$db = db();

/** One display row for an approval request. */
function approval_row(array $q): ?array
{
    $id = (int) $q['approvable_id'];
    if ($q['approvable_type'] === 'overtime_requests') {
        $r = db()->query("SELECT o.work_date, o.start_at, o.end_at, o.requested_minutes, o.is_pre_approved, e.first_name, e.last_name, e.employee_no
                          FROM overtime_requests o JOIN employees e ON e.id = o.employee_id WHERE o.id = $id")->fetch_assoc();
        if (!$r) return null;
        return ['kind' => 'Overtime', 'url' => "overtime.php?action=view&id=$id", 'name' => $r['last_name'] . ', ' . $r['first_name'], 'no' => $r['employee_no'],
                'what' => fmt_minutes((int) $r['requested_minutes']) . ' on ' . fmt_date($r['work_date'], 'D, M j') . ', '
                        . date('g:i A', strtotime($r['start_at'])) . '–' . date('g:i A', strtotime($r['end_at'])),
                'flag' => (int) $r['is_pre_approved'] ? null : 'Filed late'];
    }
    if ($q['approvable_type'] === 'job_requisitions') {
        $r = db_row('SELECT r.requisition_no, r.vacancies, p.title, ou.name AS dept FROM job_requisitions r JOIN positions p ON p.id = r.position_id LEFT JOIN org_units ou ON ou.id = r.department_id WHERE r.id = ?', [$id]);
        if (!$r) return null;
        return ['kind' => 'Job requisition', 'url' => "recruitment.php?req=$id", 'name' => $r['title'], 'no' => $r['requisition_no'], 'what' => (int) $r['vacancies'] . ' vacancy(ies) · ' . $r['dept'], 'flag' => null];
    }
    if ($q['approvable_type'] === 'job_offers') {
        $r = db_row('SELECT o.basic_salary, o.application_id, ap.first_name, ap.last_name, ap.applicant_no, p.title FROM job_offers o JOIN applications a ON a.id = o.application_id JOIN applicants ap ON ap.id = a.applicant_id JOIN positions p ON p.id = o.position_id WHERE o.id = ?', [$id]);
        if (!$r) return null;
        return ['kind' => 'Job offer', 'url' => 'recruitment.php?app=' . (int) $r['application_id'] . '#offer', 'name' => $r['last_name'] . ', ' . $r['first_name'], 'no' => $r['applicant_no'],
                'what' => $r['title'] . ' · ₱' . number_format((float) $r['basic_salary'], 2) . ' / month', 'flag' => null];
    }
    if ($q['approvable_type'] === 'evaluations') {
        $r = db_row('SELECT v.recommendation, v.overall_rating, e.first_name, e.last_name, e.employee_no FROM evaluations v JOIN employees e ON e.id = v.employee_id WHERE v.id = ?', [$id]);
        if (!$r) return null;
        return ['kind' => 'Regularization', 'url' => "evaluations.php?id=$id", 'name' => $r['last_name'] . ', ' . $r['first_name'], 'no' => $r['employee_no'],
                'what' => '5th-month evaluation · rating ' . ($r['overall_rating'] !== null ? number_format((float) $r['overall_rating'], 2) : '—') . ' · recommends ' . str_replace('_', ' ', (string) $r['recommendation']), 'flag' => null];
    }
    if ($q['approvable_type'] === 'separations') {
        $r = db_row('SELECT s.separation_type, s.last_working_day, e.first_name, e.last_name, e.employee_no FROM separations s JOIN employees e ON e.id = s.employee_id WHERE s.id = ?', [$id]);
        if (!$r) return null;
        return ['kind' => 'Separation', 'url' => "separations.php?id=$id", 'name' => $r['last_name'] . ', ' . $r['first_name'], 'no' => $r['employee_no'],
                'what' => ucwords(str_replace('_', ' ', $r['separation_type'])) . ' · last working day ' . fmt_date($r['last_working_day'], 'M j, Y'), 'flag' => null];
    }
    if ($q['approvable_type'] === 'salary_adjustments') {
        $r = db_row('SELECT s.current_salary, s.proposed_salary, s.percent_increase, s.effective_date, s.reason, e.first_name, e.last_name, e.employee_no
                     FROM salary_adjustments s JOIN employees e ON e.id = s.employee_id WHERE s.id = ?', [$id]);
        if (!$r) return null;
        $pct = rtrim(rtrim(number_format((float) $r['percent_increase'], 2), '0'), '.');
        return ['kind' => 'Salary adjustment', 'url' => "salary_adjustments.php?id=$id", 'name' => $r['last_name'] . ', ' . $r['first_name'], 'no' => $r['employee_no'],
                'what' => '₱' . number_format((float) $r['current_salary'], 2) . ' → ₱' . number_format((float) $r['proposed_salary'], 2) . " ($pct%) from " . fmt_date($r['effective_date'], 'M j, Y'),
                'flag' => null];
    }
    if ($q['approvable_type'] !== 'leave_applications') return null;
    $r = db()->query("SELECT a.date_from, a.date_to, a.days_requested, t.name AS type_name, e.first_name, e.last_name, e.employee_no
                      FROM leave_applications a JOIN leave_types t ON t.id = a.leave_type_id JOIN employees e ON e.id = a.employee_id WHERE a.id = $id")->fetch_assoc();
    if (!$r) return null;
    return ['kind' => 'Leave', 'url' => "leave.php?action=view&id=$id", 'name' => $r['last_name'] . ', ' . $r['first_name'], 'no' => $r['employee_no'],
            'what' => $r['type_name'] . ', ' . fmt_days((float) $r['days_requested']) . ' day(s) · ' . fmt_date($r['date_from'], 'M j')
                    . ($r['date_to'] !== $r['date_from'] ? '–' . fmt_date($r['date_to'], 'M j') : ''),
            'flag' => null];
}

$inbox = approval_inbox($user);
$stepNames = [];
foreach ($inbox as $q) {
    $pa = approval_pending_action((int) $q['id']);
    $stepNames[(int) $q['id']] = $pa ? ['label' => step_label($pa), 'since' => $pa['created_at']] : ['label' => null, 'since' => $q['created_at']];
}
$uid = (int) $user['id'];
$recent = $db->query("SELECT q.*, a.action, a.acted_at, a.remarks FROM approval_actions a JOIN approval_requests q ON q.id = a.approval_request_id
                      WHERE a.acted_by = $uid AND a.action IN ('approved','rejected') ORDER BY a.acted_at DESC LIMIT 20")->fetch_all(MYSQLI_ASSOC);

layout_start('Approvals', 'approvals');
?>
<section class="page-head"><div><h1>Approvals</h1><p class="muted">Open a request to see its details and decide.</p></div></section>
<section class="panel"><h2>Waiting for you <span class="count"><?= count($inbox) ?></span></h2>
  <?php if (!$inbox): ?><p class="empty">Nothing is waiting for your approval.</p><?php else: ?>
  <div class="table-wrap"><table class="data"><thead><tr><th scope="col">Request</th><th scope="col">Employee</th><th scope="col">Details</th><th scope="col" class="col-opt">Your step</th><th scope="col">Waiting</th></tr></thead><tbody>
  <?php foreach ($inbox as $q): $r = approval_row($q); if (!$r) continue; $s = $stepNames[(int) $q['id']];
      $hours = (int) floor((time() - strtotime($s['since'])) / 3600); ?>
    <tr><td><a class="emp-name" href="<?= e($r['url']) ?>"><?= e($r['kind']) ?></a></td>
      <td><?= e($r['name']) ?><span class="emp-no"><?= e($r['no']) ?></span></td>
      <td><?= e($r['what']) ?><?= $r['flag'] ? ' <span class="chip chip--consent chip--xs">' . e($r['flag']) . '</span>' : '' ?></td>
      <td class="col-opt"><?= e($s['label'] ?? '—') ?></td>
      <td<?= $hours >= 48 ? ' class="neg"' : '' ?>><?= $hours < 1 ? 'Just now' : ($hours < 48 ? $hours . 'h' : intdiv($hours, 24) . ' days') ?></td></tr>
  <?php endforeach; ?></tbody></table></div><?php endif; ?>
</section>
<section class="panel"><h2>Your recent decisions</h2>
  <?php if (!$recent): ?><p class="muted">None yet.</p><?php else: ?>
  <ul class="line-list"><?php foreach ($recent as $q): $r = approval_row($q); if (!$r) continue; ?>
    <li><span><?= ui_chip($q['action']) ?> <strong><?= e($r['kind']) ?></strong> · <?= e($r['name']) ?> · <?= e($r['what']) ?>
      <span class="muted small">· <?= e(date('M j, g:i A', strtotime($q['acted_at']))) ?></span></span><a href="<?= e($r['url']) ?>">Open</a></li>
  <?php endforeach; ?></ul><?php endif; ?>
</section>
<?php layout_end();
