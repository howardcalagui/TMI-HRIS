<?php
/**
 * gov_rates.php — Government contribution rates (SSS, PhilHealth, Pag-IBIG) and payroll contribution settings.
 * Finance / HR: payroll.manage or payroll.approve. Every change is audited.
 *   - rates per agency with effective date and legal source; a new schedule = a new row (past payrolls keep their rates);
 *     rows already used by an approved / released payroll cannot be edited or deleted
 *   - payroll settings: daily factor (monthly equivalent of a daily rate) and how monthly contributions are split per pay period
 *   - employment types that carry contributions (Independent contractor: off by default)
 *   - calculator: monthly / semi-monthly / weekly amounts for a pay, to review before payroll
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/gov_rates_lib.php';

$user = require_login();
ensure_permissions();
if (!user_can('payroll.manage') && !user_can('payroll.approve')) require_permission('payroll.manage');
gov_schema();
$uid = (int) $user['id'];
$cid = (int) ($user['companies'][0] ?? 0);
if (($c = get_id('company')) && in_array($c, allowed_company_ids(), true)) $cid = $c;
$lastUsed = (string) (db_value("SELECT MAX(p.pay_date) FROM payroll_runs r JOIN payroll_periods p ON p.id = r.payroll_period_id WHERE r.status IN ('approved','finalized')") ?? '');
$locked = fn (array $r) => $lastUsed !== '' && $r['effective_from'] <= $lastUsed;    // used by a released payroll

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect('gov_rates.php'); }
    $op = (string) ($_POST['op'] ?? '');
    $num = function (string $k, float $min, float $max, bool $null = true): ?float {
        $v = trim((string) ($_POST[$k] ?? ''));
        if ($v === '') return $null ? null : $min;
        $v = str_replace([',', '%', '₱', 'P'], '', $v);
        if (!is_numeric($v)) throw new InvalidArgumentException("Check the value of “$k”.");
        $f = (float) $v;
        if ($f < $min || $f > $max) throw new InvalidArgumentException("“$k” must be between $min and $max.");
        return $f;
    };
    try {
        if ($op === 'rate_save') {
            $agency = (string) ($_POST['agency'] ?? '');
            if (!isset(GOV_AGENCIES[$agency])) throw new InvalidArgumentException('Choose the agency.');
            $eff = valid_date($_POST['effective_from'] ?? '');
            if (!$eff) throw new InvalidArgumentException('Enter the effective date.');
            $id = post_id('id');
            $old = $id ? db_row('SELECT * FROM gov_contribution_rates WHERE id = ?', [$id]) : null;
            if ($old && $locked($old)) throw new InvalidArgumentException('This schedule was used by a released payroll and cannot be changed. Add a new schedule with a later effective date.');
            if (!$old && $lastUsed !== '' && $eff <= $lastUsed) throw new InvalidArgumentException('The effective date must be after the last released payroll (' . date('M j, Y', strtotime($lastUsed)) . ').');
            $row = ['ee_rate' => $num('ee_rate', 0, 100, false) / 100, 'er_rate' => $num('er_rate', 0, 100, false) / 100,
                    'floor_amount' => $num('floor_amount', 0, 10000000), 'ceiling_amount' => $num('ceiling_amount', 0, 10000000), 'bracket_step' => $num('bracket_step', 1, 100000),
                    'ec_low' => $num('ec_low', 0, 100000), 'ec_high' => $num('ec_high', 0, 100000), 'ec_threshold' => $num('ec_threshold', 0, 10000000),
                    'low_threshold' => $num('low_threshold', 0, 10000000), 'low_ee_rate' => ($l = $num('low_ee_rate', 0, 100)) === null ? null : $l / 100,
                    'source' => trim(limit_text((string) ($_POST['source'] ?? ''), 300)) ?: null, 'notes' => trim(limit_text((string) ($_POST['notes'] ?? ''), 1000)) ?: null];
            if ($row['floor_amount'] !== null && $row['ceiling_amount'] !== null && $row['floor_amount'] > $row['ceiling_amount']) throw new InvalidArgumentException('The floor is higher than the ceiling.');
            if ($old) {
                db_exec('UPDATE gov_contribution_rates SET effective_from = ?, ee_rate = ?, er_rate = ?, floor_amount = ?, ceiling_amount = ?, bracket_step = ?, ec_low = ?, ec_high = ?, ec_threshold = ?, low_threshold = ?, low_ee_rate = ?, source = ?, notes = ? WHERE id = ?',
                        array_merge([$eff], array_values($row), [$id]));
            } else {
                if (db_value('SELECT 1 FROM gov_contribution_rates WHERE agency = ? AND effective_from = ?', [$agency, $eff])) throw new InvalidArgumentException('A schedule with that effective date exists; edit it instead.');
                db_exec('INSERT INTO gov_contribution_rates (agency, effective_from, ee_rate, er_rate, floor_amount, ceiling_amount, bracket_step, ec_low, ec_high, ec_threshold, low_threshold, low_ee_rate, source, notes, created_by)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', array_merge([$agency, $eff], array_values($row), [$uid]));
                $id = (int) db()->insert_id;
            }
            audit($cid ?: null, $uid, 'gov_contribution_rates', (int) $id, $old ? 'updated' : 'created', ['agency' => $agency, 'effective_from' => $eff] + $row, null, $old ?: null);
            flash('ok', GOV_AGENCIES[$agency] . ' rates saved, effective ' . fmt_date($eff) . '.');
        } elseif ($op === 'rate_delete') {
            $r = db_row('SELECT * FROM gov_contribution_rates WHERE id = ?', [post_id('id') ?? 0]);
            if (!$r || $locked($r)) throw new InvalidArgumentException('This schedule was used by a released payroll and cannot be deleted.');
            if ((int) db_value('SELECT COUNT(*) FROM gov_contribution_rates WHERE agency = ?', [$r['agency']]) < 2) throw new InvalidArgumentException('Keep at least one schedule per agency.');
            db_exec('DELETE FROM gov_contribution_rates WHERE id = ?', [(int) $r['id']]);
            audit($cid ?: null, $uid, 'gov_contribution_rates', (int) $r['id'], 'deleted', [], null, $r);
            flash('ok', 'Schedule deleted.');
        } elseif ($op === 'settings') {
            $factor = $num('daily_factor', 1, 31, false);
            $mode = ($_POST['split_mode'] ?? '') === 'last' ? 'last' : 'spread';
            db_exec('INSERT INTO payroll_settings (company_id, daily_factor, split_mode, updated_by, updated_at) VALUES (?, ?, ?, ?, NOW())
                     ON DUPLICATE KEY UPDATE daily_factor = VALUES(daily_factor), split_mode = VALUES(split_mode), updated_by = VALUES(updated_by), updated_at = NOW()', [$cid, $factor, $mode, $uid]);
            audit($cid, $uid, 'payroll_settings', $cid, 'updated', ['daily_factor' => $factor, 'split_mode' => $mode]);
            $types = array_map('strval', (array) ($_POST['gov_types'] ?? []));
            foreach (db_rows('SELECT id, code, gov_contributions FROM employment_types WHERE company_id = ?', [$cid]) as $t) {
                $on = in_array($t['code'], $types, true) ? 1 : 0;
                if ($on !== (int) $t['gov_contributions']) {
                    db_exec('UPDATE employment_types SET gov_contributions = ? WHERE id = ?', [$on, (int) $t['id']]);
                    audit($cid, $uid, 'employment_types', (int) $t['id'], 'gov_contributions', ['on' => (bool) $on]);
                }
            }
            flash('ok', 'Payroll contribution settings saved.');
        }
    } catch (InvalidArgumentException $e) {
        flash('bad', $e->getMessage());
    }
    redirect('gov_rates.php' . (isset($_POST['agency']) ? '#' . preg_replace('/[^a-z]/', '', (string) $_POST['agency']) : '#settings'));
}

$rows = db_rows('SELECT r.*, u.name AS by_name FROM gov_contribution_rates r LEFT JOIN users u ON u.id = r.created_by ORDER BY r.agency, r.effective_from DESC');
$by = [];
foreach ($rows as $r) $by[$r['agency']][] = $r;
$set = gov_settings($cid);
$types = db_rows('SELECT code, name, gov_contributions FROM employment_types WHERE company_id = ? AND is_active = 1 ORDER BY sort_order, name', [$cid]);
$editId = get_id('edit');
$pct = fn ($v) => $v === null ? '—' : rtrim(rtrim(number_format((float) $v * 100, 3), '0'), '.') . '%';
$peso = fn ($v) => $v === null ? '—' : '₱' . number_format((float) $v, 2);

// Calculator
$calcPay = is_numeric($_GET['pay'] ?? '') ? max(0, (float) $_GET['pay']) : null;
$calcBasis = ($_GET['basis'] ?? 'monthly') === 'daily' ? 'daily' : 'monthly';
$calc = null;
if ($calcPay !== null) {
    $monthlyEq = $calcBasis === 'daily' ? $calcPay * $set['daily_factor'] : $calcPay;
    $calc = ['monthly' => $monthlyEq, 'rows' => gov_monthly($monthlyEq, date('Y-m-d'))];
}

layout_start('Government contribution rates', 'gov_rates');
?>
<section class="page-head"><div><h1>Government contribution rates</h1>
  <p class="muted">SSS, PhilHealth and Pag-IBIG rates used by payroll. Add a new schedule when an agency issues one; payroll uses the schedule in effect on each pay date, and released payrolls keep theirs.</p></div></section>

<div class="note note--info"><?= icon('info') ?><span><strong>Compared with the old payroll workbook:</strong> it deducted a flat ₱250 (SSS) and ₱100 (Pag-IBIG) and used “daily rate × 13” for PhilHealth. The HRIS computes each person's contributions from their monthly compensation with the bracket, floor and ceiling rules below — review the amounts with the calculator before the first payroll.</span></div>

<?php foreach (GOV_AGENCIES as $ag => $label): $list = $by[$ag] ?? []; $cur = null; foreach ($list as $r) if ($r['effective_from'] <= date('Y-m-d')) { $cur = $r; break; } ?>
<section class="panel" id="<?= $ag ?>">
  <div class="panel__head"><h2><?= e($label) ?></h2><?php if ($cur): ?><span class="chip chip--enrolled chip--xs">In effect since <?= e(fmt_date($cur['effective_from'])) ?></span><?php endif; ?></div>
  <?php if ($cur): ?>
  <dl class="facts facts--grid">
    <div><dt>Employee share</dt><dd><strong><?= $pct($cur['ee_rate']) ?></strong><?= $cur['low_threshold'] !== null ? ' (' . $pct($cur['low_ee_rate']) . ' at ' . $peso($cur['low_threshold']) . ' or less)' : '' ?></dd></div>
    <div><dt>Employer share</dt><dd><strong><?= $pct($cur['er_rate']) ?></strong><?= $cur['ec_threshold'] !== null ? ' + EC ' . $peso($cur['ec_low']) . ' below ' . $peso($cur['ec_threshold']) . ' MSC, ' . $peso($cur['ec_high']) . ' at/above' : '' ?></dd></div>
    <?php if ($ag === 'sss'): ?><div><dt>Monthly Salary Credit</dt><dd><?= $peso($cur['floor_amount']) ?> to <?= $peso($cur['ceiling_amount']) ?>, in <?= $peso($cur['bracket_step']) ?> brackets · max employee share <?= $peso((float) $cur['ceiling_amount'] * (float) $cur['ee_rate']) ?>/month</dd></div>
    <?php elseif ($ag === 'philhealth'): ?><div><dt>Monthly basic salary</dt><dd>floor <?= $peso($cur['floor_amount']) ?>, ceiling <?= $peso($cur['ceiling_amount']) ?> · max employee share <?= $peso((float) $cur['ceiling_amount'] * (float) $cur['ee_rate']) ?>/month</dd></div>
    <?php else: ?><div><dt>Maximum Fund Salary</dt><dd><?= $peso($cur['ceiling_amount']) ?> · max employee share <?= $peso((float) $cur['ceiling_amount'] * (float) $cur['ee_rate']) ?>/month</dd></div><?php endif; ?>
    <div><dt>Source</dt><dd class="small"><?= e((string) $cur['source']) ?></dd></div>
  </dl>
  <?php if ($cur['notes']): ?><p class="small muted"><?= e($cur['notes']) ?></p><?php endif; ?>
  <?php endif; ?>
  <details class="jd-archive"<?= $editId && in_array($editId, array_map('intval', array_column($list, 'id')), true) ? ' open' : '' ?>><summary>Schedules (<?= count($list) ?>) · add a new schedule</summary>
    <div class="table-wrap"><table class="data"><thead><tr><th scope="col">Effective</th><th scope="col">Employee</th><th scope="col">Employer</th><th scope="col">Floor</th><th scope="col">Ceiling</th><th scope="col">Source</th><th scope="col"><span class="visually-hidden">Actions</span></th></tr></thead><tbody>
      <?php foreach ($list as $r): ?><tr><td><?= e(fmt_date($r['effective_from'])) ?></td><td><?= $pct($r['ee_rate']) ?></td><td><?= $pct($r['er_rate']) ?></td><td><?= $peso($r['floor_amount']) ?></td><td><?= $peso($r['ceiling_amount']) ?></td><td class="small"><?= e(limit_text((string) $r['source'], 70)) ?></td>
        <td class="actions"><?php if ($locked($r)): ?><span class="muted small">used by payroll</span><?php else: ?><a class="btn btn--ghost btn--sm" href="gov_rates.php?edit=<?= (int) $r['id'] ?>#<?= $ag ?>">Edit</a><?= ui_post_button('gov_rates.php', ['op' => 'rate_delete', 'id' => (int) $r['id'], 'agency' => $ag], 'Delete', 'btn btn--ghost btn--sm', 'Delete this schedule?') ?><?php endif; ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <?php $ed = null; foreach ($list as $r) if ((int) $r['id'] === (int) $editId && !$locked($r)) $ed = $r; $v = $ed ?? ($cur ?? []); ?>
    <form method="post" action="gov_rates.php" class="emp-form mt-3"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="rate_save"><input type="hidden" name="agency" value="<?= $ag ?>">
      <?php if ($ed): ?><input type="hidden" name="id" value="<?= (int) $ed['id'] ?>"><h3>Edit the schedule of <?= e(fmt_date($ed['effective_from'])) ?></h3><?php else: ?><h3>New <?= e($label) ?> schedule</h3><?php endif; ?>
      <div class="form-grid form-grid--4">
        <label class="field"><span class="field__label">Effective from</span><input class="input" type="date" name="effective_from" required value="<?= e($ed['effective_from'] ?? '') ?>"></label>
        <label class="field"><span class="field__label">Employee share (%)</span><input class="input" name="ee_rate" inputmode="decimal" required value="<?= isset($v['ee_rate']) ? e(rtrim(rtrim(number_format((float) $v['ee_rate'] * 100, 3), '0'), '.')) : '' ?>"></label>
        <label class="field"><span class="field__label">Employer share (%)</span><input class="input" name="er_rate" inputmode="decimal" required value="<?= isset($v['er_rate']) ? e(rtrim(rtrim(number_format((float) $v['er_rate'] * 100, 3), '0'), '.')) : '' ?>"></label>
        <?php if ($ag !== 'pagibig'): ?><label class="field"><span class="field__label"><?= $ag === 'sss' ? 'MSC floor (₱)' : 'Salary floor (₱)' ?></span><input class="input" name="floor_amount" inputmode="decimal" value="<?= e((string) ($v['floor_amount'] ?? '')) ?>"></label><?php endif; ?>
        <label class="field"><span class="field__label"><?= $ag === 'sss' ? 'MSC ceiling (₱)' : ($ag === 'pagibig' ? 'Maximum Fund Salary (₱)' : 'Salary ceiling (₱)') ?></span><input class="input" name="ceiling_amount" inputmode="decimal" value="<?= e((string) ($v['ceiling_amount'] ?? '')) ?>"></label>
        <?php if ($ag === 'sss'): ?>
          <label class="field"><span class="field__label">MSC bracket (₱)</span><input class="input" name="bracket_step" inputmode="decimal" value="<?= e((string) ($v['bracket_step'] ?? '500')) ?>"></label>
          <label class="field"><span class="field__label">EC below threshold (₱)</span><input class="input" name="ec_low" inputmode="decimal" value="<?= e((string) ($v['ec_low'] ?? '')) ?>"></label>
          <label class="field"><span class="field__label">EC at/above threshold (₱)</span><input class="input" name="ec_high" inputmode="decimal" value="<?= e((string) ($v['ec_high'] ?? '')) ?>"></label>
          <label class="field"><span class="field__label">EC threshold MSC (₱)</span><input class="input" name="ec_threshold" inputmode="decimal" value="<?= e((string) ($v['ec_threshold'] ?? '')) ?>"></label>
        <?php elseif ($ag === 'pagibig'): ?>
          <label class="field"><span class="field__label">Low-income threshold (₱)</span><input class="input" name="low_threshold" inputmode="decimal" value="<?= e((string) ($v['low_threshold'] ?? '')) ?>"></label>
          <label class="field"><span class="field__label">Employee share at/below it (%)</span><input class="input" name="low_ee_rate" inputmode="decimal" value="<?= isset($v['low_ee_rate']) && $v['low_ee_rate'] !== null ? e(rtrim(rtrim(number_format((float) $v['low_ee_rate'] * 100, 3), '0'), '.')) : '' ?>"></label>
        <?php endif; ?>
      </div>
      <label class="field"><span class="field__label">Legal source / circular</span><input class="input" name="source" maxlength="300" value="<?= e((string) ($v['source'] ?? '')) ?>"></label>
      <label class="field"><span class="field__label">Notes</span><textarea class="input" name="notes" rows="2" maxlength="1000"><?= e((string) ($v['notes'] ?? '')) ?></textarea></label>
      <div class="form-actions"><?php if ($ed): ?><a class="btn btn--ghost" href="gov_rates.php#<?= $ag ?>">Cancel</a><?php endif; ?><button class="btn btn--primary" type="submit"><?= $ed ? 'Save changes' : 'Add schedule' ?></button></div>
    </form>
  </details>
</section>
<?php endforeach; ?>

<form method="post" action="gov_rates.php" class="panel emp-form" id="settings"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="settings">
  <h2>Payroll contribution settings</h2>
  <div class="form-grid">
    <label class="field"><span class="field__label">Monthly equivalent of a daily rate (days)</span><input class="input" name="daily_factor" inputmode="decimal" value="<?= e(rtrim(rtrim(number_format($set['daily_factor'], 2), '0'), '.')) ?>">
      <span class="field__hint">Daily-paid workers: contributions use daily rate × this number (26 = 6-day work week; 21.75 = 5-day). Confirm with Finance.</span></label>
    <label class="field"><span class="field__label">Weekly / semi-monthly payrolls</span><select class="input" name="split_mode"><?= ui_options(['spread' => 'Split the month\'s contribution over its pay periods', 'last' => 'Deduct the whole month on the last pay period'], $set['split_mode']) ?></select>
      <span class="field__hint">With “split”, the last pay period of the month takes what is left, so the month always totals exactly (also in 5-week months).</span></label>
  </div>
  <fieldset class="field"><legend class="field__label">Employment types that carry SSS, PhilHealth and Pag-IBIG</legend>
    <div class="checks-row"><?php foreach ($types as $t): ?><label class="check"><input type="checkbox" name="gov_types[]" value="<?= e($t['code']) ?>"<?= (int) $t['gov_contributions'] ? ' checked' : '' ?>> <?= e($t['name']) ?></label><?php endforeach; ?></div>
    <span class="field__hint">Independent contractors are not covered by mandatory contributions and pay their own. Project-based and seasonal workers are employees and are normally covered — confirm with counsel before unticking them.</span></fieldset>
  <button class="btn btn--primary" type="submit">Save settings</button>
</form>

<section class="panel" id="calc"><h2>Calculator</h2>
  <form method="get" action="gov_rates.php#calc" class="filters">
    <input class="input" name="pay" inputmode="decimal" placeholder="Pay" aria-label="Pay" value="<?= $calcPay !== null ? e((string) $calcPay) : '' ?>" required>
    <select class="input" name="basis" aria-label="Basis"><?= ui_options(['monthly' => 'per month', 'daily' => 'per day'], $calcBasis) ?></select>
    <button class="btn btn--ghost btn--sm" type="submit">Compute</button></form>
  <?php if ($calc): ?>
    <p class="small muted mt-3">Monthly compensation basis: <strong><?= $peso($calc['monthly']) ?></strong><?= $calcBasis === 'daily' ? ' (' . $peso($calcPay) . ' × ' . rtrim(rtrim(number_format($set['daily_factor'], 2), '0'), '.') . ' days)' : '' ?> · rates in effect today</p>
    <div class="table-wrap"><table class="data"><thead><tr><th scope="col">Agency</th><th scope="col">Basis</th><th scope="col" class="num">Employee / month</th><th scope="col" class="num">Employer / month</th><th scope="col" class="num">Employee / semi-monthly</th><th scope="col" class="num">Employee / week (4 weeks)</th></tr></thead><tbody>
      <?php foreach (['SSS' => 'SSS', 'PHIC' => 'PhilHealth', 'HDMF' => 'Pag-IBIG'] as $k => $l): if (!isset($calc['rows'][$k])) continue; [$ee, $er, $note] = $calc['rows'][$k]; ?>
        <tr><td><?= e($l) ?></td><td class="small"><?= e($note) ?></td><td class="num"><?= number_format($ee, 2) ?></td><td class="num"><?= number_format($er, 2) ?></td><td class="num"><?= number_format($ee / 2, 2) ?></td><td class="num"><?= number_format($ee / 4, 2) ?></td></tr>
      <?php endforeach; ?></tbody></table></div>
    <p class="small muted">In 5-week months the weekly amount is the month ÷ 5, the last week taking what is left.</p>
  <?php endif; ?>
</section>
<?php layout_end();
