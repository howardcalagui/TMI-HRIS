<?php
/** my_profile.php — the signed-in employee's own record (read-only) and account. Changes go through HR. */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/leave_lib.php';
require_once __DIR__ . '/includes/profile_lib.php';

$user = require_login();
ensure_permissions();
if (!$user['employee_id']) { flash('bad', 'Your account is not linked to an employee record.'); redirect('settings.php'); }
$eid = (int) $user['employee_id'];
$e = db()->query("SELECT e.*, c.name AS company_name, p.title AS position_title, o.name AS dept_name, b.name AS branch_name,
                         CONCAT(s.first_name, ' ', s.last_name) AS supervisor_name, wl.name AS site_name
                  FROM employees e JOIN companies c ON c.id = e.company_id LEFT JOIN positions p ON p.id = e.position_id
                  LEFT JOIN org_units o ON o.id = e.org_unit_id LEFT JOIN org_units b ON b.id = e.branch_id
                  LEFT JOIN employees s ON s.id = e.supervisor_id LEFT JOIN work_locations wl ON wl.id = e.work_location_id WHERE e.id = $eid")->fetch_assoc();
$acct = db()->query('SELECT email, last_login_at, created_at FROM users WHERE id = ' . (int) $user['id'])->fetch_assoc();
$d = fn ($v) => $v ? date('M j, Y', strtotime($v)) : '—';
$t = fn ($v) => ($v === null || $v === '') ? '—' : $v;
$role = primary_role($user['roles']);
$family = profile_family($eid);
$gov = [];
foreach (db()->query("SELECT id_type, id_number FROM employee_government_ids WHERE employee_id = $eid")->fetch_all(MYSQLI_ASSOC) as $g) $gov[$g['id_type']] = mask_value(dec_value($g['id_number']));
$banks = array_values(array_filter(profile_banks($eid), fn ($b) => $b['status'] !== 'closed'));
$age = employee_age($e['birth_date']);

layout_start('My Profile', 'profile');
?>
<section class="mb-5 flex flex-wrap items-center gap-5 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
  <?= employee_photo_html($e, 'profile-head__photo') ?>
  <div class="min-w-0 flex-1">
    <h1 class="m-0 text-2xl font-semibold"><?= e($e['first_name'] . ' ' . $e['last_name']) ?></h1>
    <p class="m-0 text-slate-500"><?= e($t($e['position_title'])) ?> · <?= e($t($e['dept_name'])) ?></p>
    <p class="m-0 mt-2 flex flex-wrap gap-2 text-xs"><span class="rounded-md bg-blue-100 px-2 py-0.5 font-bold tracking-wide text-blue-800 uppercase"><?= e(ROLE_LABELS[$role] ?? $role) ?></span>
      <span class="rounded-md bg-slate-100 px-2 py-0.5 font-mono text-slate-700"><?= e($e['employee_no']) ?></span></p>
  </div>
  <a class="btn btn--ghost" href="settings.php" data-no-icon><?= icon('key') ?>Change password</a>
</section>
<div class="detail-grid">
  <section class="panel"><h2>Employment</h2><dl class="facts">
    <div><dt>Employee ID / username</dt><dd class="mono"><?= e($e['employee_no']) ?></dd></div>
    <div><dt>Company</dt><dd><?= e($e['company_name']) ?></dd></div>
    <div><dt>Branch</dt><dd><?= e($t($e['branch_name'])) ?></dd></div>
    <div><dt>Work site</dt><dd><?= e($t($e['site_name'])) ?></dd></div>
    <div><dt>Supervisor</dt><dd><?= e($t($e['supervisor_name'])) ?></dd></div>
    <div><dt>Date hired</dt><dd><?= e($d($e['date_hired'])) ?></dd></div>
    <div><dt>Employment type</dt><dd><?= e(ucwords(str_replace('_', ' ', $e['employment_type']))) ?></dd></div>
  </dl></section>
  <section class="panel"><h2>Personal and contact</h2><dl class="facts">
    <div><dt>Preferred name</dt><dd><?= e($t($e['preferred_name'])) ?></dd></div>
    <div><dt>Birth date</dt><dd><?= e($d($e['birth_date'])) ?><?= $age !== null ? ' (' . $age . ' yrs)' : '' ?></dd></div>
    <div><dt>Sex</dt><dd><?= e($e['sex'] ? ucfirst($e['sex']) : '—') ?></dd></div>
    <div><dt>Civil status</dt><dd><?= e($e['civil_status'] ? ucfirst($e['civil_status']) : '—') ?></dd></div>
    <div><dt>Nationality</dt><dd><?= e($t($e['nationality'])) ?></dd></div>
    <div><dt>Mobile</dt><dd><?= e($t($e['mobile_no'])) ?></dd></div>
    <div><dt>Email</dt><dd><?= e($t($e['email'])) ?></dd></div>
    <div><dt>Present address</dt><dd class="wrap"><?= e($t($e['present_address'])) ?></dd></div>
    <div><dt>Permanent address</dt><dd class="wrap"><?= e($t($e['permanent_address'])) ?></dd></div>
  </dl><p class="field__hint mt-3">To correct your details, ask HR. Changes are made on your employee record.</p></section>
  <section class="panel"><h2>Family &amp; emergency contact</h2>
    <?php if (!$family): ?><p class="muted">No family members on file. Give HR your emergency contact.</p><?php else: ?><dl class="facts">
      <?php foreach ($family as $f): ?><div><dt><?= e(FAMILY_RELATIONSHIPS[$f['relationship']] ?? $f['relationship']) ?><?= (int) $f['is_emergency_contact'] ? ' · emergency' : '' ?><?= (int) $f['is_dependent'] ? ' · dependent' : '' ?></dt>
        <dd><?= e($f['full_name']) ?><?= $f['birth_date'] ? ' · ' . e($d($f['birth_date'])) : '' ?><?= $f['contact_number'] ? ' · ' . e($f['contact_number']) : '' ?></dd></div><?php endforeach; ?>
    </dl><?php endif; ?></section>
  <section class="panel"><h2>Government IDs &amp; payroll account</h2><dl class="facts">
    <?php foreach (['tin' => 'TIN', 'sss' => 'SSS', 'philhealth' => 'PhilHealth', 'pagibig' => 'Pag-IBIG'] as $k => $l): ?>
      <div><dt><?= $l ?></dt><dd class="mono"><?= e($gov[$k] ?? '—') ?></dd></div><?php endforeach; ?>
    <?php foreach ($banks as $b): ?><div><dt><?= (int) $b['is_payroll'] ? 'Payroll account' : 'Bank account' ?></dt><dd><?= e($b['bank_name']) ?> · <span class="mono"><?= e(mask_value($b['account_number'])) ?></span> · <?= e(BANK_STATUSES[$b['status']] ?? $b['status']) ?></dd></div><?php endforeach; ?>
    <?php if (!$banks): ?><div><dt>Payroll account</dt><dd>—</dd></div><?php endif; ?>
  </dl><p class="field__hint mt-3">Numbers are partly hidden for your security.</p></section>
  <section class="panel"><h2>Account</h2><dl class="facts">
    <div><dt>Access level</dt><dd><?= e(role_label($user['roles'])) ?></dd></div>
    <div><dt>Account email</dt><dd><?= e($acct['email']) ?></dd></div>
    <div><dt>Account created</dt><dd><?= e($d($acct['created_at'])) ?></dd></div>
    <div><dt>Last sign-in</dt><dd><?= $acct['last_login_at'] ? e(date('M j, Y g:i A', strtotime($acct['last_login_at']))) : '—' ?></dd></div>
  </dl></section>
</div>
<?php layout_end();
