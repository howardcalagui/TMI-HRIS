<?php
/**
 * Payroll → Settings tab (included by payroll.php): pay rules and payslip layout per company. Saved by payroll.php (op=settings,
 * payroll.manage), recorded in the audit trail. Uses $manage, $user from payroll.php.
 */
declare(strict_types=1);
require_once __DIR__ . '/payslip_settings.php';
require_once __DIR__ . '/gov_rates_lib.php';

$cids = allowed_company_ids();
$scid = (int) ($_GET['company'] ?? 0);
if (!in_array($scid, $cids, true)) $scid = (int) ($cids[0] ?? 0);
$psv = ps_get($scid);
$govs = gov_settings($scid);
$coNames = $cids ? array_column(db_rows('SELECT id, name FROM companies WHERE id IN (' . db_in(count($cids)) . ') ORDER BY name', $cids), 'name', 'id') : [];
$dis = $manage ? '' : ' disabled';
$ot = pay_multiplier($scid, 'OT_REG', date('Y-m-d'));
?>
<?php if (count($coNames) > 1): ?>
<form method="get" action="payroll.php" class="filters mb-4"><input type="hidden" name="tab" value="settings">
  <label class="field__label" for="psCo">Company</label><select class="input" id="psCo" name="company" onchange="this.form.submit()"><?= ui_options($coNames, (string) $scid) ?></select></form>
<?php endif; ?>
<form method="post" action="payroll.php" class="emp-form ps-form">
  <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="settings"><input type="hidden" name="company_id" value="<?= $scid ?>">

  <section class="panel" id="pay">
    <h2>Pay rules</h2>
    <p class="muted">Used when a payroll is computed or recomputed. A released payroll never changes. Default values keep the earlier computation.</p>
    <div class="form-grid">
      <label class="field"><span class="field__label">Paid overtime included in each worked day (hours)</span>
        <input class="input" name="builtin_ot_hours" type="number" min="0" max="4" step="0.25" value="<?= e(rtrim(rtrim(number_format($psv['builtin_ot_hours'], 2), '0'), '.') ?: '0') ?>"<?= $dis ?>>
        <span class="field__hint">For daily-paid workers whose contract pays a fixed overtime with each day, e.g. <strong>1</strong> for a 9-hour paid day.
          Daily net rate = daily base (8 hours) + these hours × hourly rate × <?= e(rtrim(rtrim(number_format($ot * 100, 2), '0'), '.')) ?>% (regular day).
          On a rest day or holiday the overtime rate of that day applies (Pay rules). Paid only for full days actually worked. 0 = off.</span></label>
      <label class="field"><span class="field__label">Rest-day work</span>
        <span class="ps-check"><input type="checkbox" name="restday_attendance" value="1" id="psRd"<?= $psv['restday_attendance'] ? ' checked' : '' ?><?= $dis ?>>
          <label for="psRd">Pay rest-day work from attendance</label></span>
        <span class="field__hint">On: a rest day worked earns the rest-day premium (<?= e(rtrim(rtrim(number_format((pay_multiplier($scid, 'RD', date('Y-m-d')) - 1) * 100, 2), '0'), '.')) ?>% on up to 8 hours) and night differential at the rest-day rate,
          straight from the time records. File overtime requests on rest days only for hours beyond 8.
          Off: rest-day work is paid through overtime requests (earlier behaviour).</span></label>
    </div>
    <div class="form-grid">
      <label class="field"><span class="field__label">Tax of independent contractors</span>
        <select class="input" name="ic_tax_mode"<?= $dis ?>><?= ui_options(PS_IC_TAX, $psv['ic_tax_mode']) ?></select>
        <span class="field__hint">Contractors are paid fees, not compensation. Their tax is usually expanded withholding (BIR Form 2307), at the rate your accountant confirms.
          The first choice is the earlier behaviour.</span></label>
      <label class="field"><span class="field__label">Expanded withholding rate (%)</span>
        <input class="input" name="ic_ewt_rate" type="number" min="0" max="35" step="0.01" value="<?= e(rtrim(rtrim(number_format($psv['ic_ewt_rate'], 2), '0'), '.') ?: '0') ?>"<?= $dis ?>>
        <span class="field__hint">Used only with "Expanded withholding tax".</span></label>
    </div>
    <p class="field__hint ps-more">Also part of the pay rules: overtime, holiday, rest-day and night-differential rates (Pay rules, set from the Labor Code when the company is created), grace period and schedules (Shifts),
      government contribution rates, the monthly equivalent of a daily rate (now <?= e(rtrim(rtrim(number_format($govs['daily_factor'], 2), '0'), '.')) ?> days) and how a month's contribution is split over weekly payrolls (<a href="gov_rates.php#settings">Government rates</a>),
      and which employment types have government contributions (<a href="organization.php?tab=types">Employment types</a>).</p>
  </section>

  <section class="panel" id="payslip">
    <h2>Payslip</h2>
    <p class="muted">Printing only: these change how payslips look, never the amounts.</p>
    <div class="form-grid">
      <label class="field"><span class="field__label">Paper</span><select class="input" name="slip_paper"<?= $dis ?>><?= ui_options(PS_PAPERS, $psv['slip_paper']) ?></select></label>
      <label class="field"><span class="field__label">Layout</span><select class="input" name="slip_layout"<?= $dis ?>><?= ui_options(PS_LAYOUTS, $psv['slip_layout']) ?></select>
        <span class="field__hint">2 per sheet: each employee in a column, personal copy on top, company copy below — cut along the dashed lines.</span></label>
      <label class="field"><span class="field__label">Daily overtime in the rate</span>
        <select class="input" name="slip_ot_in_basic"<?= $dis ?>><?= ui_options(['1' => 'Inside BASIC PAY (company format)', '0' => 'On the OVERTIME line'], $psv['slip_ot_in_basic'] ? '1' : '0') ?></select></label>
      <label class="field"><span class="field__label">Attendance basis on the payslip</span>
        <span class="ps-check"><input type="checkbox" name="slip_attendance" value="1" id="psAtt"<?= $psv['slip_attendance'] ? ' checked' : '' ?><?= $dis ?>>
          <label for="psAtt">Show days worked, rest days, late, undertime and night hours</label></span></label>
      <label class="field"><span class="field__label">Label of the employee's copy</span><input class="input" name="slip_label_personal" maxlength="60" value="<?= e($psv['slip_label_personal']) ?>"<?= $dis ?>></label>
      <label class="field"><span class="field__label">Label of the company copy</span><input class="input" name="slip_label_company" maxlength="60" value="<?= e($psv['slip_label_company']) ?>"<?= $dis ?>></label>
      <label class="field"><span class="field__label">Prepared by (company copy)</span><input class="input" name="slip_prepared_by" maxlength="120" placeholder="Name, position" value="<?= e($psv['slip_prepared_by']) ?>"<?= $dis ?>></label>
      <label class="field"><span class="field__label">Approved by (company copy)</span><input class="input" name="slip_approved_by" maxlength="120" placeholder="Name, position" value="<?= e($psv['slip_approved_by']) ?>"<?= $dis ?>></label>
    </div>
    <label class="field"><span class="field__label">Note on payslips without government contributions</span>
      <textarea class="input" name="slip_note" rows="2" maxlength="400"<?= $dis ?>><?= e($psv['slip_note']) ?></textarea>
      <span class="field__hint">Shown only when no SSS, PhilHealth or Pag-IBIG is deducted. Project-based and other employees are covered by law; only true independent contractors are not — confirm the wording with your adviser.</span></label>
  </section>
  <?php if ($manage): ?><div class="form-actions"><button class="btn btn--primary" type="submit">Save settings</button></div>
  <?php else: ?><p class="muted">Only people who manage payroll can change these settings.</p><?php endif; ?>
</form>
