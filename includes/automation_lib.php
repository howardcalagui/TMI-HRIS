<?php
/**
 * Daily automation — reminders and status changes that depend on the date.
 * Runs once a day: on the first page visit of the day (automation_maybe_run(), called by the layout), or from Windows
 * Task Scheduler with   php C:\xampp\htdocs\hris-php\tools\daily_tasks.php   (recommended, e.g. every day at 6:00 AM).
 * Every notification has a dedupe key, so running twice never sends the same alert twice.
 *
 *  Contracts       90, 60, 30, 15, 7 days before the end date and on expiry → HR, supervisor, department head (independent contractors labelled)
 *                  status Active/Signed → Expiring (≤ 30 days) → Expired (after the end date)
 *  Documents / IDs 90, 60, 30, 15 days before expiry and on expiry → HR and the employee
 *  Requirements    201-file requirements expiring (30, 15, 7, 0 days) → employee, HR, supervisor, department head;
 *                  missing required items → employee and HR, weekly (Mondays)
 *  Job offers      sent offers expiring in 3 / 1 / 0 days → HR; past the expiry date → Expired
 *  Interviews      scheduled interviews tomorrow → the interviewer
 *  Evaluations     scheduling, overdue status, 30 / 15 / 7 / 0-day and overdue reminders, due regularizations (talent_lib)
 *  Salary          approved adjustments whose effective date has come (salary_lib)
 */

require_once __DIR__ . '/hrx_lib.php';
require_once __DIR__ . '/talent_lib.php';
require_once __DIR__ . '/salary_lib.php';
require_once __DIR__ . '/report_lib.php';

const AUTO_CONTRACT_DAYS = [90, 60, 30, 15, 7, 0];
const AUTO_DOC_DAYS = [90, 60, 30, 15, 0];
const AUTO_REQ_DAYS = [30, 15, 7, 0];

/** Runs the daily tasks if they have not run today (cheap check; never breaks the page). */
function automation_maybe_run(): void
{
    $stamp = rtrim(STORAGE_PATH, '/\\') . '/.automation-' . date('Y-m-d');
    if (is_file($stamp)) return;
    if (@file_put_contents($stamp, (string) time(), LOCK_EX) === false) return;
    foreach (glob(rtrim(STORAGE_PATH, '/\\') . '/.automation-*') ?: [] as $old) if ($old !== $stamp) @unlink($old);
    try { automation_run(); } catch (Throwable $e) { error_log('automation: ' . $e->getMessage()); }
}

/** All daily tasks; returns counts per task. */
function automation_run(): array
{
    $out = [];
    foreach (['contracts' => 'auto_contracts', 'documents' => 'auto_documents', 'requirements' => 'auto_requirements', 'offers' => 'auto_offers', 'interviews' => 'auto_interviews'] as $k => $fn) {
        try { $out[$k] = $fn(); } catch (Throwable $e) { error_log("automation $k: " . $e->getMessage()); $out[$k] = 'error'; }
    }
    try { $out['evaluations'] = evaluations_schedule() . ' created, ' . ev_reminders() . ' reminders'; } catch (Throwable $e) { error_log('automation evaluations: ' . $e->getMessage()); }
    try { require_once __DIR__ . '/exceptions_lib.php'; $out['attendance_exceptions'] = exc_detect(); } catch (Throwable $e) { error_log('automation exceptions: ' . $e->getMessage()); }
    try { require_once __DIR__ . '/password_policy.php'; [$a, $b, $c] = pp_send_reminders(); $out['password_reminders'] = "$a in-app, $b e-mailed" . ($c ? ", $c not e-mailed" : ''); } catch (Throwable $e) { error_log('automation passwords: ' . $e->getMessage()); }
    try { $out['salary'] = sa_apply_due(true); } catch (Throwable $e) { error_log('automation salary: ' . $e->getMessage()); }
    return $out;
}

/** HR users, the employee's supervisor and department head (user ids). */
function auto_people(array $emp, bool $withEmployee = false): array
{
    $to = hr_user_ids((int) $emp['company_id']);
    if (!empty($emp['supervisor_id']) && ($u = user_of_employee((int) $emp['supervisor_id']))) $to[] = $u;
    $head = !empty($emp['org_unit_id']) ? db_value('SELECT head_employee_id FROM org_units WHERE id = ?', [(int) $emp['org_unit_id']]) : null;
    if ($head && (int) $head !== (int) $emp['id'] && ($u = user_of_employee((int) $head))) $to[] = $u;
    if ($withEmployee && ($u = user_of_employee((int) $emp['id']))) $to[] = $u;
    return array_values(array_unique(array_map('intval', $to)));
}

function auto_days_left(string $date): int
{
    return (int) floor((strtotime($date) - strtotime(date('Y-m-d'))) / 86400);
}

function auto_contracts(): int
{
    db_exec("UPDATE employment_contracts SET status = 'expiring' WHERE status IN ('active','signed') AND end_date IS NOT NULL AND end_date BETWEEN CURDATE() AND CURDATE() + INTERVAL 30 DAY");
    db_exec("UPDATE employment_contracts SET status = 'expired' WHERE status IN ('active','signed','expiring') AND end_date IS NOT NULL AND end_date < CURDATE()");
    $n = 0;
    foreach (db_rows("SELECT c.id, c.contract_no, c.end_date, c.employment_type, e.id, e.company_id, e.first_name, e.last_name, e.supervisor_id, e.org_unit_id, c.id AS cid
                      FROM employment_contracts c JOIN employees e ON e.id = c.employee_id
                      WHERE c.status IN ('active','signed','expiring','expired') AND c.end_date IS NOT NULL AND c.end_date BETWEEN CURDATE() - INTERVAL 1 DAY AND CURDATE() + INTERVAL 90 DAY
                        AND e.deleted_at IS NULL AND e.employment_status IN ('active','on_leave')
                        AND NOT EXISTS (SELECT 1 FROM employment_contracts n WHERE n.renewed_from_id = c.id)") as $c) {
        $d = auto_days_left($c['end_date']);
        if (!in_array($d, AUTO_CONTRACT_DAYS, true) && $d !== -1) continue;
        $ic = $c['employment_type'] === 'independent_contractor' ? 'Independent contractor contract' : 'Contract';
        $title = $d < 0 ? "$ic expired: " : "$ic ending in $d day(s): ";
        if ($d === 0) $title = "$ic ends today: ";
        foreach (auto_people($c) as $u) {
            notify_user($u, (int) $c['company_id'], 'contract', $title . $c['first_name'] . ' ' . $c['last_name'], $c['contract_no'] . ' · end date ' . date('M j, Y', strtotime($c['end_date'])) . '. Renew, regularize or plan the end of engagement.',
                        'contracts.php?action=view&id=' . (int) $c['cid'], 'ct_alert:' . (int) $c['cid'] . ':' . $d);
            $n++;
        }
    }
    return $n;
}

function auto_documents(): int
{
    $n = 0;
    $rows = db_rows("SELECT d.id, d.title, d.expiry_date, 'doc' AS kind, e.id, e.company_id, e.first_name, e.last_name, e.supervisor_id, e.org_unit_id, d.id AS ref
                     FROM employee_documents d JOIN employees e ON e.id = d.employee_id
                     WHERE d.deleted_at IS NULL AND d.expiry_date IS NOT NULL AND d.expiry_date BETWEEN CURDATE() - INTERVAL 1 DAY AND CURDATE() + INTERVAL 90 DAY
                       AND e.deleted_at IS NULL AND e.employment_status IN ('active','on_leave')");
    foreach (db_rows("SELECT g.id_type AS title, g.expiry_date, 'id' AS kind, e.id, e.company_id, e.first_name, e.last_name, e.supervisor_id, e.org_unit_id, g.id AS ref
                      FROM employee_government_ids g JOIN employees e ON e.id = g.employee_id
                      WHERE g.expiry_date IS NOT NULL AND g.expiry_date BETWEEN CURDATE() - INTERVAL 1 DAY AND CURDATE() + INTERVAL 90 DAY
                        AND e.deleted_at IS NULL AND e.employment_status IN ('active','on_leave')") as $g) { $g['title'] = strtoupper(str_replace('_', ' ', $g['title'])); $rows[] = $g; }
    foreach ($rows as $r) {
        $d = auto_days_left($r['expiry_date']);
        if (!in_array($d, AUTO_DOC_DAYS, true) && $d !== -1) continue;
        $title = ($d < 0 ? 'Expired: ' : ($d === 0 ? 'Expires today: ' : "Expires in $d day(s): ")) . $r['title'];
        $to = hr_user_ids((int) $r['company_id']);
        if ($u = user_of_employee((int) $r['id'])) $to[] = $u;
        foreach (array_unique($to) as $u) {
            notify_user((int) $u, (int) $r['company_id'], 'document', $title, $r['first_name'] . ' ' . $r['last_name'] . ' · expiry ' . date('M j, Y', strtotime($r['expiry_date'])) . '. Submit a renewed copy to HR.',
                        $r['kind'] === 'doc' ? 'employee_profile.php?id=' . (int) $r['id'] . '&tab=documents' : 'employee_ids.php?employee=' . (int) $r['id'], 'doc_alert:' . $r['kind'] . ':' . (int) $r['ref'] . ':' . $d);
            $n++;
        }
    }
    return $n;
}

function auto_requirements(): int
{
    $n = 0;
    foreach (db_rows("SELECT er.id AS ref, er.expiry_date, r.name, e.id, e.company_id, e.first_name, e.last_name, e.supervisor_id, e.org_unit_id
                      FROM employee_requirements er JOIN requirements r ON r.id = er.requirement_id JOIN employees e ON e.id = er.employee_id
                      WHERE er.status IN ('verified','expiring') AND er.expiry_date IS NOT NULL AND er.expiry_date BETWEEN CURDATE() - INTERVAL 1 DAY AND CURDATE() + INTERVAL 30 DAY
                        AND e.deleted_at IS NULL AND e.employment_status IN ('active','on_leave')") as $r) {
        $d = auto_days_left($r['expiry_date']);
        if (!in_array($d, AUTO_REQ_DAYS, true) && $d !== -1) continue;
        if ($d < 0) db_exec("UPDATE employee_requirements SET status = 'expired' WHERE id = ?", [(int) $r['ref']]);
        else db_exec("UPDATE employee_requirements SET status = 'expiring' WHERE id = ? AND status = 'verified'", [(int) $r['ref']]);
        foreach (auto_people($r, true) as $u) {
            notify_user($u, (int) $r['company_id'], 'requirement', ($d < 0 ? 'Requirement expired: ' : "Requirement expiring in $d day(s): ") . $r['name'], $r['first_name'] . ' ' . $r['last_name'] . '. Submit the renewed requirement to HR.',
                        'requirements.php?employee=' . (int) $r['id'], 'req_exp:' . (int) $r['ref'] . ':' . $d);
            $n++;
        }
    }
    // Weekly (Mondays): missing required requirements → the employee and HR
    if (date('N') === '1') {
        foreach (allowed_or_all_company_ids() as $cid) {
            $emps = db_rows("SELECT id, company_id, first_name, last_name, position_id FROM employees WHERE company_id = ? AND deleted_at IS NULL AND employment_status IN ('active','on_leave')", [$cid]);
            $map = req_status_map(array_map(fn ($e) => (int) $e['id'], $emps));
            foreach ($emps as $e) {
                $missing = [];
                foreach (req_master_for($e) as $m) {
                    if (!(int) $m['is_required']) continue;
                    $st = $map[(int) $e['id']][(int) $m['id']]['status'] ?? 'pending';
                    if (!in_array($st, ['verified', 'submitted', 'for_verification', 'expiring'], true)) $missing[] = $m['name'];
                }
                if (!$missing) continue;
                $to = hr_user_ids($cid);
                if ($u = user_of_employee((int) $e['id'])) $to[] = $u;
                foreach (array_unique($to) as $u) {
                    notify_user((int) $u, $cid, 'requirement', count($missing) . ' missing 201 requirement(s): ' . $e['first_name'] . ' ' . $e['last_name'], implode(', ', array_slice($missing, 0, 6)) . (count($missing) > 6 ? '…' : ''),
                                'requirements.php?employee=' . (int) $e['id'], 'req_missing:' . (int) $e['id'] . ':' . date('o-W'));
                    $n++;
                }
            }
        }
    }
    return $n;
}

/** Company ids for scheduled tasks: all companies (CLI / first visit of the day). */
function allowed_or_all_company_ids(): array
{
    return array_map('intval', array_column(db_rows('SELECT id FROM companies'), 'id'));
}

function auto_offers(): int
{
    $n = 0;
    db_exec("UPDATE job_offers SET status = 'expired' WHERE status IN ('sent','approved') AND expires_at IS NOT NULL AND expires_at < CURDATE()");
    foreach (db_rows("SELECT o.id, o.expires_at, ap.first_name, ap.last_name, ap.company_id, a.id AS app_id FROM job_offers o JOIN applications a ON a.id = o.application_id JOIN applicants ap ON ap.id = a.applicant_id
                      WHERE o.status IN ('sent','approved') AND o.expires_at BETWEEN CURDATE() AND CURDATE() + INTERVAL 3 DAY") as $o) {
        $d = auto_days_left($o['expires_at']);
        if (!in_array($d, [3, 1, 0], true)) continue;
        foreach (hr_user_ids((int) $o['company_id']) as $u) {
            notify_user($u, (int) $o['company_id'], 'recruitment', 'Job offer expires ' . ($d ? "in $d day(s)" : 'today') . ': ' . $o['first_name'] . ' ' . $o['last_name'], 'Follow up with the applicant.', 'recruitment.php?app=' . (int) $o['app_id'], 'offer_exp:' . (int) $o['id'] . ':' . $d);
            $n++;
        }
    }
    return $n;
}

function auto_interviews(): int
{
    $n = 0;
    foreach (db_rows("SELECT i.id, i.scheduled_at, i.mode, i.location_or_link, i.interviewer_id, ap.first_name, ap.last_name, ap.company_id, a.id AS app_id
                      FROM interviews i JOIN applications a ON a.id = i.application_id JOIN applicants ap ON ap.id = a.applicant_id
                      WHERE i.status IN ('scheduled','rescheduled') AND DATE(i.scheduled_at) = CURDATE() + INTERVAL 1 DAY") as $i) {
        $to = $i['interviewer_id'] && ($u = user_of_employee((int) $i['interviewer_id'])) ? [$u] : hr_user_ids((int) $i['company_id']);
        foreach ($to as $u) {
            notify_user((int) $u, (int) $i['company_id'], 'recruitment', 'Interview tomorrow: ' . $i['first_name'] . ' ' . $i['last_name'],
                        date('g:i A', strtotime($i['scheduled_at'])) . ' · ' . ($i['mode'] === 'online' ? 'online' : 'face to face') . ($i['location_or_link'] ? ' · ' . $i['location_or_link'] : ''), 'recruitment.php?app=' . (int) $i['app_id'], 'iv_rem:' . (int) $i['id'] . ':' . substr($i['scheduled_at'], 0, 10));
            $n++;
        }
    }
    return $n;
}
