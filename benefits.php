<?php
/**
 * benefits.php — Benefits Management.
 *   (no params)        enrollments of all employees (filter by type, status)
 *   ?employee=ID       Employee Benefits Profile: SSS, PhilHealth, Pag-IBIG, health insurance, HMO, company allowances, meal,
 *                      transportation, other — with eligibility, enrollment, expiration, dependents, contribution, company / employee share
 *   ?tab=plans         benefit plans (provider, eligibility months, default shares)
 *   ?tab=alerts        expiring / expired enrollments, eligible but not enrolled
 *   ?mine=1            the signed-in employee's own benefits (read only)
 * Company allowances come from the employee's Compensation tab (Employee_Allowances), so they are not entered twice.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/hrx_lib.php';
require_once __DIR__ . '/includes/profile_lib.php';

$user = require_login();
ensure_permissions();
hrx_schema();
$uid = (int) $user['id'];
$manage = user_can('benefits.manage');
// Enrollments whose expiry date has passed are expired
db_exec("UPDATE employee_benefits SET status = 'expired' WHERE status = 'active' AND expiry_date IS NOT NULL AND expiry_date < CURDATE()");

function bn_plans(?int $companyId = null, bool $activeOnly = false): array
{
    $w = [$companyId ? 'company_id = ' . (int) $companyId : company_filter('company_id')];
    if ($activeOnly) $w[] = 'is_active = 1';
    return db_rows('SELECT * FROM benefit_plans WHERE ' . implode(' AND ', $w) . " ORDER BY FIELD(benefit_type,'sss','philhealth','pagibig','health_insurance','hmo','life_insurance','allowance','meal','transportation','other'), name");
}

function bn_enrollments(int $employeeId): array
{
    $rows = db_rows('SELECT b.*, p.name AS plan_name, p.benefit_type, p.provider FROM employee_benefits b JOIN benefit_plans p ON p.id = b.benefit_plan_id
                     WHERE b.employee_id = ? ORDER BY FIELD(b.status, \'active\', \'pending\', \'expired\', \'cancelled\'), b.enrollment_date DESC', [$employeeId]);
    foreach ($rows as &$r) $r['membership_no'] = dec_value($r['membership_no']);
    return $rows;
}

/** The profile (cards grouped by benefit type). */
function bn_profile(array $emp, bool $canEdit, ?int $editId = null, array $err = [], ?array $form = null): void
{
    $eid = (int) $emp['id'];
    $rows = bn_enrollments($eid);
    $family = db_rows('SELECT id, full_name, relationship, birth_date, is_dependent FROM employee_family_members WHERE employee_id = ? ORDER BY is_dependent DESC, full_name', [$eid]);
    $famName = array_column($family, 'full_name', 'id');
    $gov = [];
    foreach (db_rows('SELECT id_type, id_number FROM employee_government_ids WHERE employee_id = ?', [$eid]) as $g) $gov[$g['id_type']] = dec_value($g['id_number']);
    $allow = [];
    try { $allow = db_rows('SELECT AllowanceType, AllowanceName, Amount, Frequency, IsTaxable FROM Employee_Allowances WHERE EmployeeID = ? AND IsActive = 1 ORDER BY AllowanceID', [$eid]); } catch (Throwable $e) {}
    $byType = [];
    foreach ($rows as $r) $byType[$r['benefit_type']][] = $r;
    $active = array_filter($rows, fn ($r) => $r['status'] === 'active');
    $ee = array_sum(array_map(fn ($r) => (float) $r['employee_share'], $active));
    $er = array_sum(array_map(fn ($r) => (float) $r['company_share'], $active));
    $mask = fn (string $n) => $canEdit ? $n : mask_value($n);
    ?>
    <div class="kpis kpis--cards">
      <div class="kpi"><span class="kpi__label">Active benefits</span><span class="kpi__value"><?= count($active) ?></span></div>
      <div class="kpi kpi--warn"><span class="kpi__label">Employee share / month</span><span class="kpi__value"><?= e(hrx_peso($ee)) ?></span></div>
      <div class="kpi kpi--info"><span class="kpi__label">Company share / month</span><span class="kpi__value"><?= e(hrx_peso($er)) ?></span></div>
      <div class="kpi kpi--violet"><span class="kpi__label">Allowances (payroll)</span><span class="kpi__value"><?= count($allow) ?></span></div>
    </div>
    <div class="bn-grid">
      <?php foreach (BENEFIT_TYPES as $type => $label):
          $list = $byType[$type] ?? [];
          $statutory = in_array($type, ['sss', 'philhealth', 'pagibig'], true);
          if (!$list && !$statutory && !($type === 'allowance' && $allow) && !in_array($type, ['hmo', 'health_insurance'], true)) continue; ?>
        <section class="panel bn-card bn-card--<?= e($type) ?>">
          <div class="panel__head"><h2><?= e($label) ?></h2>
            <?php if ($statutory && isset($gov[$type])): ?><span class="mono small" title="From Government IDs"><?= e($mask($gov[$type])) ?></span><?php endif; ?></div>
          <?php if ($type === 'allowance' && $allow): ?>
            <ul class="bn-allow"><?php foreach ($allow as $a): ?><li><span><?= e($a['AllowanceName'] ?: $a['AllowanceType']) ?><small><?= e(ucfirst(strtolower((string) $a['Frequency']))) ?><?= (int) $a['IsTaxable'] ? ' · taxable' : ' · non-taxable' ?></small></span><strong><?= e(hrx_peso($a['Amount'])) ?></strong></li><?php endforeach; ?></ul>
            <p class="muted small">From the Compensation tab (paid through payroll).</p>
          <?php endif; ?>
          <?php if (!$list && !($type === 'allowance' && $allow)): ?><p class="empty">Not enrolled.</p><?php endif; ?>
          <?php foreach ($list as $r): $deps = array_filter(array_map(fn ($i) => $famName[(int) $i] ?? null, json_decode((string) $r['dependents'], true) ?: [])); ?>
            <div class="bn-item">
              <div class="bn-item__head"><strong><?= e($r['plan_name']) ?></strong><?= hrx_chip(BENEFIT_STATUS, $r['status']) ?></div>
              <dl class="bn-facts">
                <?php if ($r['provider']): ?><div><dt>Provider</dt><dd><?= e($r['provider']) ?></dd></div><?php endif; ?>
                <?php if ($r['membership_no']): ?><div><dt>Member / card no.</dt><dd class="mono"><?= e($mask($r['membership_no'])) ?></dd></div><?php endif; ?>
                <div><dt>Eligibility</dt><dd><?= $r['eligibility_date'] ? e(fmt_date($r['eligibility_date'])) : '—' ?></dd></div>
                <div><dt>Enrolled</dt><dd><?= $r['enrollment_date'] ? e(fmt_date($r['enrollment_date'])) : '—' ?></dd></div>
                <div><dt>Expiration</dt><dd class="<?= $r['expiry_date'] && $r['expiry_date'] <= date('Y-m-d', strtotime('+30 day')) ? 'neg' : '' ?>"><?= $r['expiry_date'] ? e(fmt_date($r['expiry_date'])) : 'None' ?></dd></div>
                <div><dt>Contribution / month</dt><dd><?= e(hrx_peso($r['contribution'])) ?></dd></div>
                <div><dt>Company share</dt><dd><?= e(hrx_peso($r['company_share'])) ?></dd></div>
                <div><dt>Employee share</dt><dd><?= e(hrx_peso($r['employee_share'])) ?></dd></div>
                <div class="bn-facts__wide"><dt>Dependents</dt><dd><?= $deps ? e(implode(', ', $deps)) : 'None' ?></dd></div>
                <?php if ($r['remarks']): ?><div class="bn-facts__wide"><dt>Remarks</dt><dd><?= e($r['remarks']) ?></dd></div><?php endif; ?>
              </dl>
              <?php if ($canEdit): ?><div class="bn-item__actions"><a class="btn btn--ghost btn--sm" href="benefits.php?employee=<?= $eid ?>&amp;edit=<?= (int) $r['id'] ?>#bnForm">Edit</a></div><?php endif; ?>
            </div>
          <?php endforeach; ?>
        </section>
      <?php endforeach; ?>
    </div>
    <?php if ($canEdit):
        $plans = bn_plans((int) $emp['company_id'], true);
        $edit = null;
        if ($editId) foreach ($rows as $r) if ((int) $r['id'] === $editId) $edit = $r;
        $v = $form ?? ($edit ? ['plan' => $edit['benefit_plan_id'], 'membership_no' => $edit['membership_no'], 'eligibility_date' => $edit['eligibility_date'], 'enrollment_date' => $edit['enrollment_date'],
                               'expiry_date' => $edit['expiry_date'], 'contribution' => $edit['contribution'], 'company_share' => $edit['company_share'], 'employee_share' => $edit['employee_share'],
                               'status' => $edit['status'], 'remarks' => $edit['remarks'], 'dependents' => array_map('intval', json_decode((string) $edit['dependents'], true) ?: [])]
                            : ['plan' => '', 'membership_no' => '', 'eligibility_date' => '', 'enrollment_date' => date('Y-m-d'), 'expiry_date' => '', 'contribution' => '', 'company_share' => '',
                               'employee_share' => '', 'status' => 'active', 'remarks' => '', 'dependents' => []]);
        $planOpts = [];
        foreach ($plans as $p) $planOpts[(int) $p['id']] = (BENEFIT_TYPES[$p['benefit_type']] ?? $p['benefit_type']) . ' · ' . $p['name'];
    ?>
    <form method="post" action="benefits.php" class="emp-form" id="bnForm" novalidate>
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="enroll_save"><input type="hidden" name="employee_id" value="<?= $eid ?>">
      <?php if ($edit || ($form && post_id('id'))): ?><input type="hidden" name="id" value="<?= (int) ($edit['id'] ?? post_id('id')) ?>"><?php endif; ?>
      <fieldset class="panel form-section"><legend><?= $edit ? 'Edit enrollment' : 'Enroll in a benefit' ?></legend>
        <div class="form-grid form-grid--3">
          <label class="field"><span class="field__label">Benefit plan</span><select class="input" name="plan" id="bnPlan"<?= ui_aria($err, 'plan') ?>><?= ui_options($planOpts, $v['plan'], 'Select a plan') ?></select>
            <span class="field__hint"><a href="benefits.php?tab=plans">Manage plans</a></span><?= ui_err($err, 'plan') ?></label>
          <label class="field"><span class="field__label">Member / card number</span><input class="input mono" name="membership_no" maxlength="60" autocomplete="off" value="<?= e((string) $v['membership_no']) ?>"><span class="field__hint">Stored encrypted.</span></label>
          <label class="field"><span class="field__label">Status</span><select class="input" name="status"><?= ui_options(array_map(fn ($s) => $s[0], BENEFIT_STATUS), $v['status']) ?></select></label>
          <label class="field"><span class="field__label">Eligibility date</span><input class="input" type="date" name="eligibility_date" value="<?= e((string) $v['eligibility_date']) ?>"<?= ui_aria($err, 'eligibility_date') ?>><span class="field__hint">Blank = date hired + the plan's eligibility months.</span><?= ui_err($err, 'eligibility_date') ?></label>
          <label class="field"><span class="field__label">Enrollment date</span><input class="input" type="date" name="enrollment_date" value="<?= e((string) $v['enrollment_date']) ?>"<?= ui_aria($err, 'enrollment_date') ?>><?= ui_err($err, 'enrollment_date') ?></label>
          <label class="field"><span class="field__label">Expiration</span><input class="input" type="date" name="expiry_date" value="<?= e((string) $v['expiry_date']) ?>"<?= ui_aria($err, 'expiry_date') ?>><?= ui_err($err, 'expiry_date') ?></label>
          <label class="field"><span class="field__label">Contribution / month (₱)</span><input class="input" name="contribution" inputmode="decimal" value="<?= e((string) $v['contribution']) ?>"<?= ui_aria($err, 'contribution') ?>><span class="field__hint">Blank = company + employee share.</span><?= ui_err($err, 'contribution') ?></label>
          <label class="field"><span class="field__label">Company share (₱)</span><input class="input" name="company_share" inputmode="decimal" value="<?= e((string) $v['company_share']) ?>"<?= ui_aria($err, 'company_share') ?>><?= ui_err($err, 'company_share') ?></label>
          <label class="field"><span class="field__label">Employee share (₱)</span><input class="input" name="employee_share" inputmode="decimal" value="<?= e((string) $v['employee_share']) ?>"<?= ui_aria($err, 'employee_share') ?>><?= ui_err($err, 'employee_share') ?></label>
        </div>
        <div class="field"><span class="field__label">Dependents covered</span>
          <?php if (!$family): ?><p class="muted small">No family members on file. <a href="employee_profile.php?id=<?= $eid ?>&amp;tab=family">Add them in the master file</a>.</p>
          <?php else: ?><div class="checks-row"><?php foreach ($family as $f): ?><label class="check"><input type="checkbox" name="dependents[]" value="<?= (int) $f['id'] ?>"<?= in_array((int) $f['id'], $v['dependents'], true) ? ' checked' : '' ?>> <?= e($f['full_name']) ?> <span class="muted small">(<?= e($f['relationship']) ?>)</span></label><?php endforeach; ?></div><?php endif; ?>
        </div>
        <label class="field"><span class="field__label">Remarks</span><input class="input" name="remarks" maxlength="500" value="<?= e((string) $v['remarks']) ?>"></label>
      </fieldset>
      <div class="form-actions"><?php if ($edit): ?><a class="btn btn--ghost" href="benefits.php?employee=<?= $eid ?>">Cancel</a><?php endif; ?><button class="btn btn--primary" type="submit">Save</button></div>
    </form>
    <?php endif;
}

// ------------------------------------------------------------------ POST
$err = [];
$form = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect('benefits.php'); }
    if (!$manage) require_permission('benefits.manage');
    $op = (string) ($_POST['op'] ?? '');
    if ($op === 'plan_save') {
        $id = post_id('id');
        $cid = (int) ($_POST['company_id'] ?? 0);
        $f = ['name' => post_str('name', 150), 'type' => (string) ($_POST['benefit_type'] ?? ''), 'provider' => post_str('provider', 150),
              'months' => (int) ($_POST['eligibility_months'] ?? 0), 'description' => trim(limit_text((string) ($_POST['description'] ?? ''), 1000))];
        [$dee, $e1] = hrx_money($_POST['default_employee_share'] ?? '');
        [$der, $e2] = hrx_money($_POST['default_company_share'] ?? '');
        if (!in_array($cid, allowed_company_ids(), true)) $cid = allowed_company_ids()[0] ?? 0;
        if ($f['name'] === '' || !isset(BENEFIT_TYPES[$f['type']]) || $f['months'] < 0 || $f['months'] > 120 || $e1 || $e2) {
            flash('bad', 'Check the plan: name, type, eligibility months (0–120) and amounts are required to be valid.');
            redirect('benefits.php?tab=plans' . ($id ? '&edit=' . $id : ''));
        }
        if ($id) {
            $row = db_row('SELECT company_id FROM benefit_plans WHERE id = ? AND ' . company_filter('company_id'), [$id]);
            if (!$row) { flash('bad', 'Plan not found.'); redirect('benefits.php?tab=plans'); }
            db_exec('UPDATE benefit_plans SET name = ?, benefit_type = ?, provider = ?, eligibility_months = ?, description = ?, default_employee_share = ?, default_company_share = ? WHERE id = ?',
                    [$f['name'], $f['type'], $f['provider'] ?: null, $f['months'], $f['description'] ?: null, $dee, $der, $id]);
        } else {
            db_exec('INSERT INTO benefit_plans (company_id, name, benefit_type, provider, eligibility_months, description, default_employee_share, default_company_share) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    [$cid, $f['name'], $f['type'], $f['provider'] ?: null, $f['months'], $f['description'] ?: null, $dee, $der]);
            $id = (int) db()->insert_id;
        }
        audit($cid ?: null, $uid, 'benefit_plans', $id, 'saved', $f);
        flash('ok', 'Plan ' . $f['name'] . ' saved.');
        redirect('benefits.php?tab=plans');
    }
    if ($op === 'plan_toggle') {
        $id = post_id('id') ?? 0;
        $row = db_row('SELECT * FROM benefit_plans WHERE id = ? AND ' . company_filter('company_id'), [$id]);
        if ($row) {
            db_exec('UPDATE benefit_plans SET is_active = 1 - is_active WHERE id = ?', [$id]);
            audit((int) $row['company_id'], $uid, 'benefit_plans', $id, (int) $row['is_active'] ? 'deactivated' : 'activated', []);
            flash('ok', 'Plan ' . $row['name'] . ((int) $row['is_active'] ? ' deactivated.' : ' activated.'));
        }
        redirect('benefits.php?tab=plans');
    }
    if ($op === 'enroll_save') {
        $eid = post_id('employee_id') ?? 0;
        $emp = hrx_employee($eid);
        if (!$emp) { flash('bad', 'Employee not found.'); redirect('benefits.php'); }
        $id = post_id('id');
        if ($id && !db_row('SELECT 1 FROM employee_benefits WHERE id = ? AND employee_id = ?', [$id, $eid])) { flash('bad', 'Enrollment not found.'); redirect('benefits.php?employee=' . $eid); }
        $plan = post_id('plan') ? db_row('SELECT * FROM benefit_plans WHERE id = ? AND company_id = ?', [post_id('plan'), (int) $emp['company_id']]) : null;
        $form = ['plan' => post_id('plan'), 'membership_no' => post_str('membership_no', 60), 'eligibility_date' => (string) ($_POST['eligibility_date'] ?? ''),
                 'enrollment_date' => (string) ($_POST['enrollment_date'] ?? ''), 'expiry_date' => (string) ($_POST['expiry_date'] ?? ''),
                 'contribution' => (string) ($_POST['contribution'] ?? ''), 'company_share' => (string) ($_POST['company_share'] ?? ''), 'employee_share' => (string) ($_POST['employee_share'] ?? ''),
                 'status' => (string) ($_POST['status'] ?? 'active'), 'remarks' => post_str('remarks', 500), 'dependents' => array_map('intval', (array) ($_POST['dependents'] ?? []))];
        if (!$plan) $err['plan'] = 'Select a benefit plan.';
        if (!isset(BENEFIT_STATUS[$form['status']])) $form['status'] = 'active';
        $dates = [];
        foreach (['eligibility_date', 'enrollment_date', 'expiry_date'] as $k) {
            $dates[$k] = $form[$k] === '' ? null : valid_date($form[$k]);
            if ($form[$k] !== '' && !$dates[$k]) $err[$k] = 'Enter a valid date.';
        }
        if ($plan && !$dates['eligibility_date']) $dates['eligibility_date'] = date('Y-m-d', strtotime($emp['date_hired'] . ' +' . (int) $plan['eligibility_months'] . ' months'));
        if ($dates['expiry_date'] && $dates['enrollment_date'] && $dates['expiry_date'] < $dates['enrollment_date']) $err['expiry_date'] = 'The expiration is before the enrollment date.';
        $m = [];
        foreach (['contribution', 'company_share', 'employee_share'] as $k) { [$m[$k], $er] = hrx_money($form[$k]); if ($er) $err[$k] = $er; }
        if ($plan && $m['employee_share'] === null && $plan['default_employee_share'] !== null) $m['employee_share'] = (float) $plan['default_employee_share'];
        if ($plan && $m['company_share'] === null && $plan['default_company_share'] !== null) $m['company_share'] = (float) $plan['default_company_share'];
        if ($m['contribution'] === null && ($m['company_share'] !== null || $m['employee_share'] !== null)) $m['contribution'] = round((float) $m['company_share'] + (float) $m['employee_share'], 2);
        // Dependents must be this employee's family members
        $fam = array_map('intval', array_column(db_rows('SELECT id FROM employee_family_members WHERE employee_id = ?', [$eid]), 'id'));
        $deps = array_values(array_intersect($form['dependents'], $fam));
        if ($plan && !$id && db_value("SELECT 1 FROM employee_benefits WHERE employee_id = ? AND benefit_plan_id = ? AND status IN ('active','pending')", [$eid, (int) $plan['id']])) {
            $err['plan'] = 'The employee is already enrolled in this plan. Edit that enrollment instead.';
        }
        if (!$err) {
            $vals = [(int) $plan['id'], $dates['eligibility_date'], $dates['enrollment_date'], $dates['expiry_date'], $m['employee_share'] ?? 0, $m['company_share'] ?? 0, $m['contribution'],
                     json_encode($deps), $form['status'], $form['membership_no'] !== '' ? enc_value($form['membership_no']) : null, $form['remarks'] ?: null];
            if ($id) {
                db_exec('UPDATE employee_benefits SET benefit_plan_id = ?, eligibility_date = ?, enrollment_date = ?, expiry_date = ?, employee_share = ?, company_share = ?, contribution = ?,
                         dependents = ?, status = ?, membership_no = ?, remarks = ? WHERE id = ?', array_merge($vals, [$id]));
            } else {
                db_exec('INSERT INTO employee_benefits (benefit_plan_id, eligibility_date, enrollment_date, expiry_date, employee_share, company_share, contribution, dependents, status, membership_no, remarks, employee_id, created_by)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', array_merge($vals, [$eid, $uid]));
                $id = (int) db()->insert_id;
            }
            audit((int) $emp['company_id'], $uid, 'employee_benefits', $id, 'saved', ['plan' => $plan['name'], 'status' => $form['status'], 'dependents' => count($deps)]);
            flash('ok', $plan['name'] . ' saved for ' . $emp['first_name'] . ' ' . $emp['last_name'] . '.');
            redirect('benefits.php?employee=' . $eid);
        }
        $_GET['employee'] = (string) $eid;
    }
    if (!$err) redirect('benefits.php');
}

// ------------------------------------------------------------------ my benefits / one employee
$mine = !empty($_GET['mine']);
if ($mine) require_permission('self.payslips');                         // My records (access level)
$empId = $mine ? my_employee_id() : (int) ($_GET['employee'] ?? 0);
if ($mine || $empId) {
    if (!$mine && !$manage) require_permission('benefits.manage');
    $emp = $empId ? hrx_employee($empId) : null;
    if (!$emp) { flash('bad', $mine ? 'Your account is not linked to an employee record.' : 'Employee not found.'); redirect($mine ? home_page() : 'benefits.php'); }
    $master = $mine ? null : profile_load($empId);
    layout_start($mine ? 'My benefits' : 'Benefits · ' . $emp['first_name'] . ' ' . $emp['last_name'], $mine ? 'my_benefits' : 'benefits');
    if ($master) profile_header($master, 'benefits');
    else { ?><section class="page-head"><div><h1>My benefits</h1><p class="muted">Your government memberships, health coverage and company benefits. Ask HR to correct anything.</p></div></section><?php }
    bn_profile($emp, $manage && !$mine, get_id('edit'), $err, $form);
    layout_end();
    exit;
}
if (!$manage) require_permission('benefits.manage');

// ------------------------------------------------------------------ plans
$tab = (string) ($_GET['tab'] ?? 'enrollments');
if (!in_array($tab, ['enrollments', 'plans', 'alerts'], true)) $tab = 'enrollments';
$alerts = [
    'expiring' => db_rows("SELECT b.*, p.name AS plan_name, p.benefit_type, e.first_name, e.last_name, e.employee_no FROM employee_benefits b JOIN benefit_plans p ON p.id = b.benefit_plan_id
                           JOIN employees e ON e.id = b.employee_id WHERE b.status = 'active' AND b.expiry_date BETWEEN CURDATE() AND CURDATE() + INTERVAL 30 DAY AND " . company_filter('p.company_id') . ' ORDER BY b.expiry_date'),
    'expired' => db_rows("SELECT b.*, p.name AS plan_name, p.benefit_type, e.first_name, e.last_name, e.employee_no FROM employee_benefits b JOIN benefit_plans p ON p.id = b.benefit_plan_id
                          JOIN employees e ON e.id = b.employee_id WHERE b.status = 'expired' AND b.expiry_date >= CURDATE() - INTERVAL 60 DAY AND e.employment_status IN ('active','on_leave') AND " . company_filter('p.company_id') . ' ORDER BY b.expiry_date DESC'),
    'eligible' => db_rows("SELECT e.id, e.first_name, e.last_name, e.employee_no, p.name AS plan_name, p.benefit_type, DATE_ADD(e.date_hired, INTERVAL p.eligibility_months MONTH) AS eligible_on
                           FROM benefit_plans p JOIN employees e ON e.company_id = p.company_id AND e.deleted_at IS NULL AND e.employment_status IN ('active','on_leave')
                           WHERE p.is_active = 1 AND p.benefit_type IN ('hmo','health_insurance','life_insurance','sss','philhealth','pagibig')
                             AND DATE_ADD(e.date_hired, INTERVAL p.eligibility_months MONTH) <= CURDATE() AND " . company_filter('p.company_id') . "
                             AND NOT EXISTS (SELECT 1 FROM employee_benefits b WHERE b.employee_id = e.id AND b.benefit_plan_id = p.id AND b.status IN ('active','pending'))
                             AND NOT (p.benefit_type IN ('sss','philhealth','pagibig') AND EXISTS (SELECT 1 FROM employee_government_ids g WHERE g.employee_id = e.id AND g.id_type = p.benefit_type))
                           ORDER BY e.last_name, p.name"),
];
$alertCount = count($alerts['expiring']) + count($alerts['expired']) + count($alerts['eligible']);
layout_start('Benefits', $tab === 'plans' ? 'benefit_plans' : 'benefits');
?>
<section class="page-head"><div><h1>Benefits</h1><p class="muted">Government memberships, health coverage and company benefits of every employee, with eligibility, expiration and shares.</p></div></section>
<?= ui_subnav(['enrollments' => ['Enrollments', 'benefits.php'], 'plans' => ['Plans', 'benefits.php?tab=plans'], 'alerts' => ['Alerts', 'benefits.php?tab=alerts', $alertCount ?: null]], $tab) ?>

<?php if ($tab === 'plans'):
    $plans = bn_plans();
    $edit = ($e = get_id('edit')) ? db_row('SELECT * FROM benefit_plans WHERE id = ? AND ' . company_filter('company_id'), [$e]) : null;
    $v = $edit ?? ['name' => '', 'benefit_type' => 'hmo', 'provider' => '', 'eligibility_months' => 0, 'description' => '', 'default_employee_share' => '', 'default_company_share' => '', 'company_id' => allowed_company_ids()[0] ?? 0];
    $used = [];
    foreach (db_rows("SELECT benefit_plan_id, COUNT(*) n FROM employee_benefits WHERE status IN ('active','pending') GROUP BY benefit_plan_id") as $u) $used[(int) $u['benefit_plan_id']] = (int) $u['n'];
?>
<div class="grid gap-5 xl:grid-cols-5">
  <form method="post" action="benefits.php" class="emp-form xl:col-span-2" novalidate>
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="plan_save"><input type="hidden" name="company_id" value="<?= (int) $v['company_id'] ?>">
    <?php if ($edit): ?><input type="hidden" name="id" value="<?= (int) $edit['id'] ?>"><?php endif; ?>
    <fieldset class="panel form-section"><legend><?= $edit ? 'Edit plan' : 'New benefit plan' ?></legend>
      <div class="form-grid">
        <label class="field"><span class="field__label">Name</span><input class="input" name="name" maxlength="150" required value="<?= e((string) $v['name']) ?>" placeholder="e.g. Maxicare Gold"></label>
        <label class="field"><span class="field__label">Type</span><select class="input" name="benefit_type"><?= ui_options(BENEFIT_TYPES, $v['benefit_type']) ?></select></label>
        <label class="field"><span class="field__label">Provider</span><input class="input" name="provider" maxlength="150" value="<?= e((string) $v['provider']) ?>"></label>
        <label class="field"><span class="field__label">Eligible after (months of service)</span><input class="input" type="number" min="0" max="120" name="eligibility_months" value="<?= (int) $v['eligibility_months'] ?>"></label>
        <label class="field"><span class="field__label">Default employee share (₱/month)</span><input class="input" name="default_employee_share" inputmode="decimal" value="<?= e((string) $v['default_employee_share']) ?>"></label>
        <label class="field"><span class="field__label">Default company share (₱/month)</span><input class="input" name="default_company_share" inputmode="decimal" value="<?= e((string) $v['default_company_share']) ?>"></label>
      </div>
      <label class="field"><span class="field__label">Coverage / description</span><textarea class="input" name="description" rows="3" maxlength="1000"><?= e((string) $v['description']) ?></textarea></label>
    </fieldset>
    <div class="form-actions"><?php if ($edit): ?><a class="btn btn--ghost" href="benefits.php?tab=plans">Cancel</a><?php endif; ?><button class="btn btn--primary" type="submit">Save plan</button></div>
  </form>
  <section class="panel xl:col-span-3"><div class="panel__head"><h2>Plans</h2><span class="muted small"><?= count($plans) ?></span></div>
    <div class="table-wrap"><table class="data" data-datatable data-order='[]'>
      <thead><tr><th scope="col">Plan</th><th scope="col">Type</th><th scope="col" class="num">Eligible after</th><th scope="col" class="num">Default shares</th><th scope="col" class="num">Enrolled</th><th scope="col" class="no-sort"><span class="visually-hidden">Actions</span></th></tr></thead>
      <tbody><?php foreach ($plans as $p): ?>
        <tr<?= (int) $p['is_active'] ? '' : ' class="is-muted"' ?>><td><span class="emp-name"><?= e($p['name']) ?></span><span class="emp-no"><?= e((string) $p['provider']) ?><?= (int) $p['is_active'] ? '' : ' · inactive' ?></span></td>
          <td><?= e(BENEFIT_TYPES[$p['benefit_type']] ?? $p['benefit_type']) ?></td><td class="num"><?= (int) $p['eligibility_months'] ?> mo</td>
          <td class="num small">EE <?= e(hrx_peso($p['default_employee_share'])) ?><br>ER <?= e(hrx_peso($p['default_company_share'])) ?></td><td class="num"><?= $used[(int) $p['id']] ?? 0 ?></td>
          <td class="actions"><a class="btn btn--ghost btn--sm" href="benefits.php?tab=plans&amp;edit=<?= (int) $p['id'] ?>">Edit</a><?= ui_post_button('benefits.php', ['op' => 'plan_toggle', 'id' => (int) $p['id']], (int) $p['is_active'] ? 'Deactivate' : 'Activate', 'btn btn--ghost btn--sm') ?></td></tr>
      <?php endforeach; ?></tbody></table></div>
  </section>
</div>

<?php elseif ($tab === 'alerts'): ?>
<div class="grid gap-5 xl:grid-cols-3">
  <?php foreach (['expiring' => 'Expiring in 30 days', 'expired' => 'Expired (last 60 days)', 'eligible' => 'Eligible but not enrolled'] as $k => $title): ?>
    <section class="panel"><h2><?= e($title) ?> <span class="count"><?= count($alerts[$k]) ?></span></h2>
      <?php if (!$alerts[$k]): ?><p class="empty">None.</p><?php else: ?><ul class="line-list">
        <?php foreach ($alerts[$k] as $a): ?><li><a href="benefits.php?employee=<?= (int) ($a['employee_id'] ?? $a['id']) ?>"><strong><?= e($a['last_name'] . ', ' . $a['first_name']) ?></strong></a>
          <span class="muted small"><?= e($a['plan_name']) ?> · <?= $k === 'eligible' ? 'eligible since ' . e(fmt_date($a['eligible_on'])) : e(fmt_date($a['expiry_date'])) ?></span></li><?php endforeach; ?>
      </ul><?php endif; ?></section>
  <?php endforeach; ?>
</div>

<?php else:
    $type = isset(BENEFIT_TYPES[$_GET['type'] ?? '']) ? $_GET['type'] : '';
    $status = isset(BENEFIT_STATUS[$_GET['status'] ?? '']) ? $_GET['status'] : 'active';
    $w = [company_filter('p.company_id'), 'b.status = ?'];
    $p = [$status];
    if ($type) { $w[] = 'p.benefit_type = ?'; $p[] = $type; }
    $rows = db_rows('SELECT b.*, p.name AS plan_name, p.benefit_type, e.first_name, e.last_name, e.employee_no, ou.name AS dept FROM employee_benefits b
                     JOIN benefit_plans p ON p.id = b.benefit_plan_id JOIN employees e ON e.id = b.employee_id LEFT JOIN org_units ou ON ou.id = e.org_unit_id
                     WHERE ' . implode(' AND ', $w) . ' ORDER BY e.last_name, e.first_name, p.name', $p);
    $emps = hrx_employees();
?>
<section class="panel">
  <div class="panel__head"><h2>Enrollments</h2>
    <form method="get" action="benefits.php" class="filters">
      <select class="input" name="type" aria-label="Type" onchange="this.form.submit()"><?= ui_options(BENEFIT_TYPES, $type, 'All types') ?></select>
      <select class="input" name="status" aria-label="Status" onchange="this.form.submit()"><?= ui_options(array_map(fn ($s) => $s[0], BENEFIT_STATUS), $status) ?></select></form>
    <form method="get" action="benefits.php" class="filters"><select class="input" name="employee" aria-label="Open an employee's benefits profile" onchange="this.form.submit()"><?= ui_options(hrx_emp_options($emps), '', 'Open employee profile…') ?></select></form>
  </div>
  <?php if (!$rows): ?><p class="empty">No enrollments for these filters. Open an employee profile to enroll them.</p><?php else: ?>
  <div class="table-wrap"><table class="data" data-datatable data-page-length="25">
    <thead><tr><th scope="col">Employee</th><th scope="col">Benefit</th><th scope="col">Eligibility</th><th scope="col">Enrolled</th><th scope="col">Expiration</th><th scope="col" class="num">Contribution</th><th scope="col" class="num">Company</th><th scope="col" class="num">Employee</th><th scope="col" class="num">Dependents</th></tr></thead>
    <tbody><?php foreach ($rows as $r): ?>
      <tr><td><a class="emp-name" href="benefits.php?employee=<?= (int) $r['employee_id'] ?>"><?= e($r['last_name'] . ', ' . $r['first_name']) ?></a><span class="emp-no"><?= e($r['employee_no'] . ($r['dept'] ? ' · ' . $r['dept'] : '')) ?></span></td>
        <td><?= e($r['plan_name']) ?><span class="emp-no"><?= e(BENEFIT_TYPES[$r['benefit_type']] ?? $r['benefit_type']) ?></span></td>
        <td data-order="<?= e((string) $r['eligibility_date']) ?>"><?= $r['eligibility_date'] ? e(fmt_date($r['eligibility_date'])) : '—' ?></td>
        <td data-order="<?= e((string) $r['enrollment_date']) ?>"><?= $r['enrollment_date'] ? e(fmt_date($r['enrollment_date'])) : '—' ?></td>
        <td data-order="<?= e((string) $r['expiry_date']) ?>" class="<?= $r['expiry_date'] && $r['expiry_date'] <= date('Y-m-d', strtotime('+30 day')) ? 'neg' : '' ?>"><?= $r['expiry_date'] ? e(fmt_date($r['expiry_date'])) : '—' ?></td>
        <td class="num"><?= e(hrx_peso($r['contribution'])) ?></td><td class="num"><?= e(hrx_peso($r['company_share'])) ?></td><td class="num"><?= e(hrx_peso($r['employee_share'])) ?></td>
        <td class="num"><?= count(json_decode((string) $r['dependents'], true) ?: []) ?></td></tr>
    <?php endforeach; ?></tbody></table></div><?php endif; ?>
</section>
<?php endif;
layout_end();
