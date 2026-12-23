<?php
/**
 * payslip_settings.php — Payroll → Settings: pay rules and payslip layout per company (Dec 22, 2026).
 *
 * Pay rules (used when a payroll is computed; a released payroll never changes):
 *   builtin_ot_hours   Paid overtime included in each worked day (daily-paid employees), e.g. 1 hour for a 9-hour paid day.
 *                      Daily net rate = daily base (8 h) + these hours × hourly rate × the overtime rate of the day
 *                      (regular day 125%; rest day / holidays use their overtime rates from Pay rules).
 *   ic_tax_mode        Tax of independent contractors: 'compensation' (withholding tax table, as for employees — the earlier
 *                      behaviour), 'ewt' (expanded withholding: ic_ewt_rate % of the gross fee) or 'none' (Accounting handles it).
 *   restday_attendance Rest-day work is paid from attendance: rest-day premium (130%) on up to 8 hours and night differential
 *                      at the rest-day rate, without an overtime request. File overtime requests on rest days only for hours
 *                      beyond 8. Off = the earlier behaviour (rest-day work paid through overtime requests).
 * Payslip (printing only): paper, layout (2 employees per sheet: personal + company copy, or 1 per sheet), the daily overtime
 *   inside Basic pay (company format) or as Overtime, attendance line, note for workers without government contributions,
 *   copy labels, "Prepared by" / "Approved by" names on the company copy.
 * Defaults keep the earlier behaviour: nothing changes until HR saves different values. Additive only (new columns).
 */
declare(strict_types=1);

const PS_PAPERS = ['A4' => 'A4 bond (210 × 297 mm)', 'Letter' => 'Short bond / Letter (8.5 × 11 in)', 'Long' => 'Long bond (8.5 × 13 in)'];
/** Page size for print: [long side, short side]. */
const PS_PAPER_SIZE = ['A4' => ['297mm', '210mm'], 'Letter' => ['11in', '8.5in'], 'Long' => ['13in', '8.5in']];
const PS_LAYOUTS = ['2up' => '2 employees per sheet — personal copy and company copy of each', '1up' => '1 employee per sheet — personal copy and company copy'];
const PS_IC_TAX = ['compensation' => 'Withholding tax table for compensation (as for employees)', 'ewt' => 'Expanded withholding tax: a fixed % of the gross fee',
                   'none' => 'No tax deducted in payroll (Accounting handles it)'];
const PS_NOTE_DEFAULT = 'Independent contractors are not covered by mandatory government contributions and are responsible for their own SSS, PhilHealth and Pag-IBIG payments.';
const PS_COLUMNS = [
    'builtin_ot_hours'   => "DECIMAL(4,2) NOT NULL DEFAULT 0",
    'restday_attendance' => "TINYINT(1) NOT NULL DEFAULT 0",
    'ic_tax_mode'        => "VARCHAR(12) NOT NULL DEFAULT 'compensation'",
    'ic_ewt_rate'        => "DECIMAL(5,2) NOT NULL DEFAULT 0",
    'slip_paper'         => "VARCHAR(10) NOT NULL DEFAULT 'A4'",
    'slip_layout'        => "VARCHAR(4) NOT NULL DEFAULT '2up'",
    'slip_ot_in_basic'   => "TINYINT(1) NOT NULL DEFAULT 1",
    'slip_attendance'    => "TINYINT(1) NOT NULL DEFAULT 1",
    'slip_note'          => "TEXT NULL",
    'slip_label_personal'=> "VARCHAR(60) NULL",
    'slip_label_company' => "VARCHAR(60) NULL",
    'slip_prepared_by'   => "VARCHAR(120) NULL",
    'slip_approved_by'   => "VARCHAR(120) NULL",
];

function ps_schema(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    gov_schema();                                                   // creates payroll_settings when missing
    try {
        $have = array_column(db_rows("SELECT column_name AS c FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'payroll_settings'"), 'c');
        foreach (PS_COLUMNS as $col => $def) if (!in_array($col, $have, true)) db()->query("ALTER TABLE payroll_settings ADD COLUMN $col $def");
    } catch (Throwable $e) { error_log('ps_schema: ' . $e->getMessage()); }
}

/** Settings of a company with defaults (also when the company has no row yet). */
function ps_get(int $companyId): array
{
    ps_schema();
    $r = db_row('SELECT * FROM payroll_settings WHERE company_id = ?', [$companyId]) ?? [];
    return [
        'builtin_ot_hours'   => max(0.0, (float) ($r['builtin_ot_hours'] ?? 0)),
        'restday_attendance' => (bool) (int) ($r['restday_attendance'] ?? 0),
        'ic_tax_mode'        => isset(PS_IC_TAX[$r['ic_tax_mode'] ?? '']) ? $r['ic_tax_mode'] : 'compensation',
        'ic_ewt_rate'        => (float) ($r['ic_ewt_rate'] ?? 0),
        'slip_paper'         => isset(PS_PAPERS[$r['slip_paper'] ?? '']) ? $r['slip_paper'] : 'A4',
        'slip_layout'        => isset(PS_LAYOUTS[$r['slip_layout'] ?? '']) ? $r['slip_layout'] : '2up',
        'slip_ot_in_basic'   => (bool) (int) ($r['slip_ot_in_basic'] ?? 1),
        'slip_attendance'    => (bool) (int) ($r['slip_attendance'] ?? 1),
        'slip_note'          => trim((string) ($r['slip_note'] ?? '')) !== '' ? (string) $r['slip_note'] : PS_NOTE_DEFAULT,
        'slip_label_personal'=> trim((string) ($r['slip_label_personal'] ?? '')) ?: 'PERSONAL COPY',
        'slip_label_company' => trim((string) ($r['slip_label_company'] ?? '')) ?: 'COMPANY COPY (For Accounting)',
        'slip_prepared_by'   => trim((string) ($r['slip_prepared_by'] ?? '')),
        'slip_approved_by'   => trim((string) ($r['slip_approved_by'] ?? '')),
    ];
}

/** Saves the posted settings (validated). Returns [old, new] for the audit trail. */
function ps_save(int $companyId, array $in, int $userId): array
{
    $old = ps_get($companyId);
    $h = (float) str_replace(',', '.', (string) ($in['builtin_ot_hours'] ?? 0));
    $new = [
        'builtin_ot_hours'   => max(0, min(4, round($h * 4) / 4)),            // 0 to 4 hours, in quarter hours
        'restday_attendance' => !empty($in['restday_attendance']) ? 1 : 0,
        'ic_tax_mode'        => isset(PS_IC_TAX[$in['ic_tax_mode'] ?? '']) ? $in['ic_tax_mode'] : 'compensation',
        'ic_ewt_rate'        => max(0, min(35, round((float) str_replace(',', '.', (string) ($in['ic_ewt_rate'] ?? 0)), 2))),
        'slip_paper'         => isset(PS_PAPERS[$in['slip_paper'] ?? '']) ? $in['slip_paper'] : 'A4',
        'slip_layout'        => isset(PS_LAYOUTS[$in['slip_layout'] ?? '']) ? $in['slip_layout'] : '2up',
        'slip_ot_in_basic'   => !empty($in['slip_ot_in_basic']) ? 1 : 0,
        'slip_attendance'    => !empty($in['slip_attendance']) ? 1 : 0,
        'slip_note'          => limit_text(trim((string) ($in['slip_note'] ?? '')), 400),
        'slip_label_personal'=> limit_text(trim((string) ($in['slip_label_personal'] ?? '')), 60),
        'slip_label_company' => limit_text(trim((string) ($in['slip_label_company'] ?? '')), 60),
        'slip_prepared_by'   => limit_text(trim((string) ($in['slip_prepared_by'] ?? '')), 120),
        'slip_approved_by'   => limit_text(trim((string) ($in['slip_approved_by'] ?? '')), 120),
    ];
    if ($new['slip_note'] === PS_NOTE_DEFAULT) $new['slip_note'] = '';
    $cols = array_keys($new);
    db_exec('INSERT INTO payroll_settings (company_id, ' . implode(', ', $cols) . ', updated_by, updated_at) VALUES (?, ' . implode(', ', array_fill(0, count($cols), '?')) . ', ?, NOW())
             ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(fn ($c) => "$c = VALUES($c)", $cols)) . ', updated_by = VALUES(updated_by), updated_at = NOW()',
            array_merge([$companyId], array_values($new), [$userId]));
    return [$old, ps_get($companyId)];
}
