<?php
/** about.php — what the system does and who to ask. */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
$user = require_login();
ensure_permissions();
layout_start('About', 'about');
?>
<section class="panel max-w-3xl">
  <h1 class="m-0 text-2xl font-semibold">HRIS</h1>
  <p class="muted">Human resource information system: recruitment to separation, attendance with face recognition and geofencing, payroll, performance and reports.</p>
  <h2 class="mt-6">Access levels</h2>
  <dl class="facts">
    <?php foreach (['super_admin' => 'Everything, including company setup, user accounts and every approval step.',
                    'hr_head' => 'All HR modules: employees, recruitment, onboarding, attendance, leave, overtime, payroll, benefits, loans, evaluations, training, employee relations, offboarding, reports.',
                    'management' => 'Every HR report (read only), employee profiles, and the management approvals: requisitions, job offers, payroll, salary adjustments, regularization, separations, loans.',
                    'finance' => 'Payroll and loan approvals, budget approval of requisitions, salary adjustments (finance step), finance clearance and final pay.',
                    'it_admin' => 'IT / Admin approval of separations, account deactivation and IT / property clearance.',
                    'supervisor' => 'Team dashboard, team attendance, approvals and evaluations for their team, plus their own records.',
                    'staff' => 'Clock in and out (face and GPS), own attendance, leave, overtime, payslips, benefits, loans, evaluations, documents, requests and profile.'] as $r => $d): ?>
      <div><dt><?= e(ROLE_LABELS[$r]) ?></dt><dd class="wrap font-normal!"><?= e($d) ?></dd></div>
    <?php endforeach; ?>
  </dl>
  <h2 class="mt-6">Attendance and privacy</h2>
  <p class="m-0 text-sm text-slate-600">When you check in or out, the system saves the time from the server, your selfie and your phone's location.
    Selfies are visible only to you, your supervisor and HR. Entries without location, far from the work site, or with poor GPS accuracy are marked for review.</p>
  <p class="mt-6 mb-0 text-sm text-slate-500">You are signed in as <strong><?= e($user['name']) ?></strong> (<?= e(role_label($user['roles'])) ?>). For questions about your records, contact HR.</p>
</section>
<?php layout_end();
