<?php
require_once __DIR__ . '/brand.php';
require_once __DIR__ . '/payslip_settings.php';
/**
 * Payslip in the company format (Dec 22, 2026 layout, from the Tuguegarao Memorial Inc. weekly payslip):
 *   company name and PAY PERIOD · NAME / AREA / DESIGNATION · DAILY NET RATE = Daily base pay (8 hours) + Daily OT pay (1 hour)
 *   EARNINGS (Basic pay … Adjustment) and DEDUCTIONS (Late … Rice) with a dash for zero · TOTAL EARNINGS / TOTAL DEDUCTIONS ·
 *   NET PAY · CA BALANCE · attendance basis (days, rest days, late, undertime, night hours) · mode of payment · note for workers
 *   without government contributions · copy label. The company copy carries "Received by" and "Prepared / Approved by".
 * One template for every place a payslip is shown or printed: payroll.php?slip= (HR, DRAFT until released),
 * payroll.php?slips= (a whole run on A4 / Letter / Legal: 2 employees per sheet, personal and company copy of each, or 1 per sheet)
 * and payroll_history.php (the employee, after release). Settings: Payroll → Settings (payslip_settings.php).
 * The totals are the sums of the rounded lines, so the net pay always equals the saved net pay.
 */

/** [earnings rows, deduction rows] — label => amount — from payroll_items. $otInBasic: daily overtime of the rate inside Basic pay. */
function payslip_rows(array $items, bool $otInBasic = true): array
{
    $loanType = [];
    $ids = array_values(array_unique(array_map(fn ($i) => (int) $i['source_id'], array_filter($items, fn ($i) => $i['code'] === 'LOAN' && $i['source_id']))));
    if ($ids) foreach (db_rows('SELECT id, loan_type FROM loans WHERE id IN (' . db_in(count($ids)) . ')', $ids) as $l) $loanType[(int) $l['id']] = $l['loan_type'];
    $earn = ['Basic pay' => 0.0, 'De minimis' => 0.0, 'Overtime' => 0.0, 'Holiday pay' => 0.0, 'SP HO pay' => 0.0, 'SP HO RD pay' => 0.0, 'OT HP pay' => 0.0,
             'RD OT pay' => 0.0, 'Night diff pay' => 0.0, 'Paid leave' => 0.0, 'Adjustment (+/−)' => 0.0];
    $ded = ['Late' => 0.0, 'Undertime' => 0.0, 'SSS contribution' => 0.0, 'PHIC contribution' => 0.0, 'HDMF contribution' => 0.0, 'Withholding tax' => 0.0,
            'HDMF loan' => 0.0, 'SSS loan' => 0.0, 'Cash advance' => 0.0, 'Rice' => 0.0, 'Other deductions' => 0.0];
    $extraE = []; $extraD = [];
    foreach ($items as $i) {
        $a = (float) $i['amount'];
        switch ($i['item_type']) {
            case 'earning':
                $k = match ($i['code']) {
                    'BASIC' => 'Basic pay', 'OT_DAILY' => $otInBasic ? 'Basic pay' : 'Overtime', 'OT' => 'Overtime',
                    'HOLIDAY', 'HOLIDAY_PAY' => 'Holiday pay', 'SPHOLIDAY' => 'SP HO pay', 'SPHOL_RD' => 'SP HO RD pay', 'OT_HOL' => 'OT HP pay',
                    'OT_RD', 'RESTDAY' => 'RD OT pay', 'NIGHT_DIFF' => 'Night diff pay', 'LEAVE_PAY' => 'Paid leave', 'ADJ' => 'Adjustment (+/−)',
                    'ALLOW' => (int) $i['is_taxable'] ? 'Allowances' : 'De minimis', default => 'Other earnings',
                };
                if (isset($earn[$k])) $earn[$k] += $a; else $extraE[$k] = ($extraE[$k] ?? 0) + $a;
                break;
            case 'deduction':
                if ($i['code'] === 'ADJ') { $earn['Adjustment (+/−)'] -= $a; break; }      // negative adjustment shown in the adjustment line
                $k = match ($i['code']) {
                    'LATE' => 'Late', 'UNDERTIME' => 'Undertime', 'ABSENT' => 'Absences', 'LWOP' => 'Leave without pay', 'RICE' => 'Rice',
                    'LOAN' => match ($loanType[(int) $i['source_id']] ?? '') { 'pagibig_loan' => 'HDMF loan', 'sss_loan' => 'SSS loan', 'salary_advance', 'cash_advance' => 'Cash advance', 'rice' => 'Rice', default => 'Other deductions' },
                    default => 'Other deductions',
                };
                if (isset($ded[$k])) $ded[$k] += $a; else $extraD[$k] = ($extraD[$k] ?? 0) + $a;
                break;
            case 'contribution_ee':
                $k = ['SSS_EE' => 'SSS contribution', 'PHIC_EE' => 'PHIC contribution', 'HDMF_EE' => 'HDMF contribution'][$i['code']] ?? 'Other deductions';
                $ded[$k] += $a;
                break;
            case 'tax':
                $ded['Withholding tax'] += $a;
                break;
        }
    }
    if (abs($ded['Other deductions']) < 0.005) unset($ded['Other deductions']);     // not in the company format; shown only when used
    // extra rows (only when not zero): earnings before the adjustment line, deductions at the end
    $extraE = array_filter($extraE, fn ($v) => abs($v) >= 0.005);
    $extraD = array_filter($extraD, fn ($v) => abs($v) >= 0.005);
    $out = [];
    foreach ($earn as $k => $v) { if ($k === 'Adjustment (+/−)') $out += $extraE; $out[$k] = $v; }
    return [$out, $ded + $extraD];
}

/** "DEC. 10-16, 2026" / "NOV. 26 - DEC. 2, 2026" / "DEC. 26, 2026 - JAN. 1, 2027" */
function payslip_period(string $from, string $to): string
{
    $a = strtotime($from); $b = strtotime($to);
    $m = fn ($t) => strtoupper(date('M', $t)) . (date('n', $t) == 5 ? '' : '.');
    if (date('Y-m', $a) === date('Y-m', $b)) return $m($a) . ' ' . date('j', $a) . '-' . date('j', $b) . ', ' . date('Y', $b);
    if (date('Y', $a) === date('Y', $b)) return $m($a) . ' ' . date('j', $a) . ' - ' . $m($b) . ' ' . date('j', $b) . ', ' . date('Y', $b);
    return $m($a) . ' ' . date('j, Y', $a) . ' - ' . $m($b) . ' ' . date('j, Y', $b);
}

/** "Last, First Middle Suffix" of the payslip's employee. */
function payslip_name(array $pe, array $snap): string
{
    static $cache = [];
    $id = (int) ($pe['employee_id'] ?? 0);
    if ($id && !isset($cache[$id])) $cache[$id] = db_row('SELECT last_name, first_name, middle_name, suffix FROM employees WHERE id = ?', [$id]) ?: [];
    $n = $id ? $cache[$id] : [];
    if (!$n) return (string) ($snap['name'] ?? '');
    return trim($n['last_name'] . ', ' . $n['first_name'] . ' ' . ($n['middle_name'] ?? '') . ' ' . ($n['suffix'] ?? ''));
}

/**
 * Renders one payslip. $pe: payroll_employees row joined with run / period / company (company_name, company_id, period_start,
 * period_end, run status as run_status, snapshot JSON); $items: its payroll_items (employer shares are ignored).
 * $copy: 'Personal copy' or 'Company copy' (printed labels come from Payroll → Settings).
 */
function render_payslip(array $pe, array $items, string $copy = 'Personal copy', ?array $ps = null): void
{
    $ps ??= ps_get((int) $pe['company_id']);
    $isCompany = stripos($copy, 'company') !== false;
    $snap = json_decode((string) ($pe['snapshot'] ?? ''), true) ?: [];
    $items = array_values(array_filter($items, fn ($i) => $i['item_type'] !== 'contribution_er' && $i['item_type'] !== 'info'));
    [$earn, $ded] = payslip_rows($items, $ps['slip_ot_in_basic']);
    $te = round(array_sum(array_map(fn ($v) => round($v, 2), $earn)), 2);
    $td = round(array_sum(array_map(fn ($v) => round($v, 2), $ded)), 2);
    $net = round($te - $td, 2);
    $released = ($pe['run_status'] ?? 'finalized') === 'finalized';
    $rate = $snap['rate'] ?? [];
    $daily = (float) ($rate['daily'] ?? 0); $hourly = (float) ($rate['hourly'] ?? 0);
    $bh = (float) ($snap['builtin_ot_hours'] ?? 0);
    $f = fn ($v) => abs((float) $v) < 0.005 ? '–' : number_format((float) $v, 2);
    $hrs = fn ($h) => rtrim(rtrim(number_format((float) $h, 2), '0'), '.');
    $noGov = in_array($snap['employment_type'] ?? '', ['independent_contractor'], true)
          || !array_filter($items, fn ($i) => $i['item_type'] === 'contribution_ee');
    // rate block: daily-paid with overtime in the rate (company format) / daily-paid / monthly-paid
    if ($bh > 0) {
        $rates = [['DAILY NET RATE', (float) ($snap['daily_net'] ?? $daily + (float) ($snap['ot_day'] ?? 0)), true],
                  ['Daily Base Pay (8 hours)', $daily, false], ['Daily OT Pay (' . $hrs($bh) . ' hour' . ($bh == 1 ? '' : 's') . ')', (float) ($snap['ot_day'] ?? 0), false]];
    } elseif (($snap['pay_basis'] ?? 'monthly') === 'daily') {
        $rates = [['DAILY RATE', $daily, true], ['Hourly rate', $hourly, false], ['OT pay (1 hour)', (float) ($snap['ot_hour'] ?? $hourly * 1.25), false]];
    } else {
        $rates = [['MONTHLY RATE', (float) ($rate['monthly'] ?? 0), true], ['Daily rate', $daily, false], ['Hourly rate', $hourly, false]];
    }
    $att = $snap['attendance'] ?? [];
    $attBits = array_values(array_filter([
        ($snap['pay_basis'] ?? '') === 'daily' ? $hrs($snap['days_worked'] ?? 0) . ' day(s) worked' : null,
        ($snap['pay_basis'] ?? '') !== 'daily' && !empty($att['absent_days']) ? $att['absent_days'] . ' day(s) absent' : null,
        !empty($snap['restdays_worked']) ? $snap['restdays_worked'] . ' rest day(s) worked' : null,
        'late ' . (int) ($att['late_min'] ?? 0) . ' min',
        'undertime ' . (int) ($att['undertime_min'] ?? 0) . ' min',
        !empty($snap['nd_hours']) ? 'night ' . $hrs($snap['nd_hours']) . ' h' : null,
    ]));
    $label = $isCompany ? $ps['slip_label_company'] : $ps['slip_label_personal'];
    $lp = (string) db_value('SELECT logo_path FROM companies WHERE id = ?', [(int) $pe['company_id']]);
    $logo = $lp !== '' && is_file(rtrim(STORAGE_PATH, '/\\') . '/' . $lp);          // only when the logo file really exists
    $pad = max(count($earn), count($ded));
    ?>
    <article class="pslip<?= $isCompany ? ' pslip--company' : '' ?>">
      <header class="pslip__head">
        <?php if ($logo): ?><img class="pslip__logo" src="<?= e(brand_logo_url((int) $pe['company_id'])) ?>" alt=""><?php endif; ?>
        <div class="pslip__co"><strong><?= e(mb_strtoupper_safe((string) $pe['company_name'])) ?></strong><span>PAY PERIOD: <?= e(payslip_period($pe['period_start'], $pe['period_end'])) ?></span></div>
        <?php if (!$released): ?><span class="pslip__tag pslip__tag--draft" title="Not released yet">DRAFT</span><?php endif; ?>
      </header>
      <div class="pslip__id">
        <dl class="pslip__kv pslip__who">
          <div><dt>NAME</dt><dd class="pslip__name"><?= e(payslip_name($pe, $snap)) ?></dd></div>
          <div><dt>AREA</dt><dd><?= e(((string) (($snap['area'] ?? '') ?: ($snap['department'] ?? ''))) ?: '—') ?></dd></div>
          <div><dt>DESIGNATION</dt><dd><?= e(((string) ($snap['position'] ?? '')) ?: '—') ?></dd></div>
        </dl>
        <dl class="pslip__kv pslip__rates">
          <?php foreach ($rates as [$rl, $rv, $strong]): ?><div<?= $strong ? ' class="is-strong"' : '' ?>><dt><?= e($rl) ?></dt><dd>₱ <?= number_format($rv, 2) ?></dd></div><?php endforeach; ?>
        </dl>
      </div>
      <div class="pslip__lines">
        <div class="pslip__col">
          <h3 class="pslip__h">EARNINGS</h3>
          <dl class="pslip__kv"><?php foreach ($earn as $k => $v): ?><div><dt><?= e(mb_strtoupper_safe($k)) ?></dt><dd><?= $f($v) ?></dd></div><?php endforeach; ?>
            <?php for ($i = count($earn); $i < $pad; $i++): ?><div class="pslip__pad" aria-hidden="true"><dt>&nbsp;</dt><dd></dd></div><?php endfor; ?></dl>
          <div class="pslip__total"><span>TOTAL EARNINGS</span><strong><?= number_format($te, 2) ?></strong></div>
          <div class="pslip__net"><span>NET PAY</span><strong>₱<?= number_format($net, 2) ?></strong></div>
        </div>
        <div class="pslip__col">
          <h3 class="pslip__h pslip__h--ded">DEDUCTIONS</h3>
          <dl class="pslip__kv"><?php foreach ($ded as $k => $v): ?><div><dt><?= e(mb_strtoupper_safe($k)) ?></dt><dd><?= $f($v) ?></dd></div><?php endforeach; ?>
            <?php for ($i = count($ded); $i < $pad; $i++): ?><div class="pslip__pad" aria-hidden="true"><dt>&nbsp;</dt><dd></dd></div><?php endfor; ?></dl>
          <div class="pslip__total pslip__total--ded"><span>TOTAL DEDUCTIONS</span><strong><?= number_format($td, 2) ?></strong></div>
          <div class="pslip__ca"><span>CA BALANCE</span><strong>₱<?= number_format((float) ($snap['ca_balance'] ?? 0), 2) ?></strong></div>
        </div>
      </div>
      <?php if (abs($net - (float) $pe['net_pay']) >= 0.01): ?><p class="pslip__warn no-print">Check: the saved net pay is ₱<?= number_format((float) $pe['net_pay'], 2) ?>.</p><?php endif; ?>
      <?php if ($ps['slip_attendance'] && $attBits): ?><p class="pslip__att">Attendance basis: <?= e(implode(' · ', $attBits)) ?></p><?php endif; ?>
      <div class="pslip__bottom">
        <p class="pslip__mode">Mode of payment: <span>☐ Cash</span> <span>☐ ATM</span> <span>☐ Cheque</span> <span>☐ Others: ________</span></p>
        <?php if ($isCompany): ?>
          <div class="pslip__sign">
            <div><span class="pslip__line"></span>Received by (signature over printed name)</div>
            <div><span class="pslip__line"></span>Date received</div>
          </div>
          <?php if ($ps['slip_prepared_by'] !== '' || $ps['slip_approved_by'] !== ''): ?>
          <p class="pslip__by"><?php if ($ps['slip_prepared_by'] !== ''): ?><span>Prepared by: <strong><?= e($ps['slip_prepared_by']) ?></strong></span><?php endif; ?>
            <?php if ($ps['slip_approved_by'] !== ''): ?><span>Approved by: <strong><?= e($ps['slip_approved_by']) ?></strong></span><?php endif; ?></p>
          <?php endif; ?>
        <?php else: ?>
          <div class="pslip__sign pslip__sign--one"><div><span class="pslip__line"></span>Employee signature</div></div>
        <?php endif; ?>
      </div>
      <footer class="pslip__foot">
        <p class="pslip__note"><?php
          $ref = 'Employee no. ' . ($snap['employee_no'] ?? '') . ($isCompany ? ' · Payroll run #' . (int) ($pe['payroll_run_id'] ?? 0) . (!empty($pe['pay_date']) ? ' · pay date ' . date('M j, Y', strtotime($pe['pay_date'])) : '') : ' · Please keep this payslip.');
          echo $noGov ? e($ps['slip_note']) . '<br>' . e($ref) : e($ref); ?></p>
        <p class="pslip__copy"><?= e($label) ?></p>
      </footer>
    </article>
    <?php
}

/**
 * Prints payslips on sheets. 2up: 2 employees per sheet (columns), personal copy on top and company copy below (cut along the
 * dashed lines); 1up: one employee per sheet, personal copy on top and company copy below. $rows: list of [pe row, items].
 */
function render_payslip_sheets(array $rows, array $ps): void
{
    $per = $ps['slip_layout'] === '1up' ? 1 : 2;
    echo '<div class="pslip-sheets pslip-sheets--' . e($ps['slip_layout']) . ' pslip-paper--' . e(strtolower($ps['slip_paper'])) . '">';
    foreach (array_chunk($rows, $per) as $n => $chunk) {
        echo '<section class="pslip-sheet" aria-label="Sheet ' . ($n + 1) . '">';
        foreach (['Personal copy', 'Company copy'] as $copy) {
            foreach ($chunk as [$pe, $items]) { echo '<div class="pslip-cell">'; render_payslip($pe, $items, $copy, $ps); echo '</div>'; }
            if ($per === 2 && count($chunk) === 1) echo '<div class="pslip-cell pslip-cell--empty"></div>';
        }
        echo '</section>';
    }
    echo '</div>';
}

if (!function_exists('mb_strtoupper_safe')) {
    function mb_strtoupper_safe(string $s): string { return function_exists('mb_strtoupper') ? mb_strtoupper($s, 'UTF-8') : strtoupper($s); }
}
