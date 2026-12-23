<?php
/**
 * leave_admin.php — Leave setup (permission leave.admin).
 *   ?tab=types (leave types master) · ?tab=credits (balances + ledger) · ?tab=blackouts · ?tab=holidays
 *   ?company=ID picks the company when the user manages more than one.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/leave_lib.php';

const CREDIT_FILTERS = ['dept' => 'org_unit_id', 'branch' => 'branch_id', 'location' => 'work_location_id', 'cost' => 'cost_center_id', 'etype' => 'employment_type'];

/** Filter values of the Leave credits tab (from GET or POST). */
function credit_filter(array $src): array
{
    $f = [];
    foreach (CREDIT_FILTERS as $k => $col) {
        $v = trim((string) ($src[$k] ?? ''));
        if ($v === '') continue;
        if ($k === 'etype') { if (preg_match('/^[a-z0-9_]{1,40}$/', $v)) $f[$k] = $v; }
        elseif (ctype_digit($v)) $f[$k] = (int) $v;
    }
    $q = trim((string) ($src['q'] ?? ''));
    if ($q !== '') $f['q'] = limit_text($q, 60);
    return $f;
}

/** Active employees of the company matching the filter (department, branch, work location, cost center, employment type, name). */
function credit_employees(int $cid, array $f): array
{
    $sql = "SELECT e.id, e.company_id, e.employee_no, e.first_name, e.last_name, e.sex, e.date_hired, e.employment_type, e.org_unit_id, e.branch_id,
                   d.name AS dept, b.name AS branch
            FROM employees e LEFT JOIN org_units d ON d.id = e.org_unit_id LEFT JOIN org_units b ON b.id = e.branch_id
            WHERE e.company_id = ? AND e.deleted_at IS NULL AND e.employment_status IN ('active','on_leave')";
    $p = [$cid];
    foreach (CREDIT_FILTERS as $k => $col) if (isset($f[$k])) { $sql .= " AND e.$col = ?"; $p[] = $f[$k]; }
    if (isset($f['q'])) { $sql .= " AND CONCAT_WS(' ', e.first_name, e.last_name, e.employee_no) LIKE ?"; $p[] = '%' . $f['q'] . '%'; }
    return db_rows($sql . ' ORDER BY e.last_name, e.first_name LIMIT 500', $p);
}

$user = require_login();
ensure_permissions();
require_permission('leave.admin');
$db = db();

$companies = [];
foreach ($db->query('SELECT id, name FROM companies WHERE ' . company_filter('id') . ' ORDER BY name')->fetch_all(MYSQLI_ASSOC) as $c) $companies[(int) $c['id']] = $c['name'];
if (!$companies) { flash('bad', 'Add a company first.'); redirect('company.php'); }
$cid = (int) ($_POST['company_id'] ?? $_GET['company'] ?? array_key_first($companies));
if (!isset($companies[$cid])) $cid = (int) array_key_first($companies);
$tab = (string) ($_GET['tab'] ?? $_POST['tab'] ?? 'types');
if (!in_array($tab, ['types', 'credits', 'blackouts', 'holidays'], true)) $tab = 'types';
$base = 'leave_admin.php?company=' . $cid . '&tab=';

const LEDGER_MANUAL = ['beginning' => 'Beginning balance', 'earned' => 'Earned', 'adjustment' => 'Adjustment (+/−)',
                       'expired' => 'Expired (deduct)', 'converted' => 'Converted to cash (deduct)'];
const HOLIDAY_TYPES = ['regular' => 'Regular holiday', 'special_non_working' => 'Special non-working', 'special_working' => 'Special working (no premium)',
                       'company' => 'Company holiday', 'local' => 'Local holiday'];

/** Easter Sunday (Gregorian), without the calendar extension. */
function easter_sunday(int $y): string
{
    $a = $y % 19; $b = intdiv($y, 100); $c = $y % 100; $d = intdiv($b, 4); $e = $b % 4;
    $f = intdiv($b + 8, 25); $g = intdiv($b - $f + 1, 3); $h = (19 * $a + $b - $d - $g + 15) % 30;
    $i = intdiv($c, 4); $k = $c % 4; $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7; $m = intdiv($a + 11 * $h + 22 * $l, 451);
    $month = intdiv($h + $l - 7 * $m + 114, 31); $day = (($h + $l - 7 * $m + 114) % 31) + 1;
    return sprintf('%04d-%02d-%02d', $y, $month, $day);
}

/** Philippine holidays with a rule-based date. Movable Islamic holidays and Chinese New Year are proclaimed yearly, add them by hand. */
function ph_holidays(int $y): array
{
    $easter = easter_sunday($y);
    $rel = fn (int $days) => date('Y-m-d', strtotime("$easter $days days"));
    return [
        ["$y-01-01", "New Year's Day", 'regular'], [$rel(-3), 'Maundy Thursday', 'regular'], [$rel(-2), 'Good Friday', 'regular'],
        [$rel(-1), 'Black Saturday', 'special_non_working'], ["$y-04-09", 'Araw ng Kagitingan', 'regular'], ["$y-05-01", 'Labor Day', 'regular'],
        ["$y-06-12", 'Independence Day', 'regular'], ["$y-08-21", 'Ninoy Aquino Day', 'special_non_working'],
        [date('Y-m-d', strtotime("last monday of august $y")), 'National Heroes Day', 'regular'],
        ["$y-11-01", "All Saints' Day", 'special_non_working'], ["$y-11-02", "All Souls' Day", 'special_non_working'],
        ["$y-11-30", 'Bonifacio Day', 'regular'], ["$y-12-08", 'Feast of the Immaculate Conception', 'special_non_working'],
        ["$y-12-24", 'Christmas Eve', 'special_non_working'], ["$y-12-25", 'Christmas Day', 'regular'], ["$y-12-30", 'Rizal Day', 'regular'],
        ["$y-12-31", 'Last Day of the Year', 'special_non_working'],
    ];
}

/** Departments/branches of the company, for blackout and holiday scope. */
function org_options(int $companyId): array
{
    $out = [];
    foreach (db()->query('SELECT id, name, unit_type FROM org_units WHERE company_id = ' . $companyId . ' AND is_active = 1 ORDER BY unit_type, name')->fetch_all(MYSQLI_ASSOC) as $o) {
        $out[(int) $o['id']] = $o['name'] . ' (' . str_replace('_', ' ', $o['unit_type']) . ')';
    }
    return $out;
}

function dec_or_null(string $key, float $min, float $max, array &$errors, string $msg): ?float
{
    $v = trim((string) ($_POST[$key] ?? ''));
    if ($v === '') return null;
    if (!is_numeric($v) || (float) $v < $min || (float) $v > $max) { $errors[$key] = $msg; return null; }
    return (float) $v;
}

$errors = [];
$form = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The form expired. Please try again.'); redirect($base . $tab); }
    $op = (string) ($_POST['op'] ?? '');

    // ===== Leave types =====
    if ($op === 'type_save') {
        $id = post_id('id');
        $existing = $id ? leave_type($id) : null;
        if ($id && (!$existing || (int) $existing['company_id'] !== $cid)) { flash('bad', 'Leave type not found.'); redirect($base . 'types'); }
        $form = ['id' => $id, 'code' => strtoupper(post_str('code', 20)), 'name' => post_str('name', 100),
                 'is_paid' => (int) !empty($_POST['is_paid']), 'is_statutory' => (int) !empty($_POST['is_statutory']),
                 'is_convertible' => (int) !empty($_POST['is_convertible']), 'accrual_method' => post_str('accrual_method', 20),
                 'gender_restriction' => post_str('gender_restriction', 10) ?: null, 'min_service_months' => (int) ($_POST['min_service_months'] ?? 0)];
        $form['annual_credits'] = dec_or_null('annual_credits', 0, 366, $errors, 'Enter 0 to 366 days, or leave blank.');
        $form['requires_attachment_after_days'] = dec_or_null('requires_attachment_after_days', 0, 366, $errors, 'Enter 0 to 366, or leave blank.');
        $form['max_days_per_filing'] = dec_or_null('max_days_per_filing', 0.5, 366, $errors, 'Enter 0.5 to 366, or leave blank.');
        $form['carry_over_max'] = dec_or_null('carry_over_max', 0, 366, $errors, 'Enter 0 to 366, or leave blank.');
        if (!preg_match('/^[A-Z0-9_-]{1,20}$/', $form['code'])) $errors['code'] = 'Use letters, numbers, - or _ (e.g. VL).';
        if ($form['name'] === '') $errors['name'] = 'Enter the name.';
        if (!in_array($form['accrual_method'], ['annual', 'monthly', 'none'], true)) $errors['accrual_method'] = 'Choose how credits are earned.';
        if ($form['gender_restriction'] !== null && !in_array($form['gender_restriction'], ['male', 'female'], true)) $errors['gender_restriction'] = 'Choose who can file.';
        if ($form['min_service_months'] < 0 || $form['min_service_months'] > 600) $errors['min_service_months'] = 'Enter 0 to 600 months.';
        if (!$errors && $form['accrual_method'] !== 'none' && $form['annual_credits'] === null) $errors['annual_credits'] = 'Enter the yearly credits, or set "Earned" to per occurrence.';
        if (!$errors && $form['accrual_method'] === 'none') $form['annual_credits'] = null;
        if (!$errors) {
            $stmt = $db->prepare('SELECT id FROM leave_types WHERE company_id = ? AND code = ? AND id <> ?');
            $ex = $id ?? 0;
            $stmt->bind_param('isi', $cid, $form['code'], $ex);
            $stmt->execute();
            if ($stmt->get_result()->fetch_row()) $errors['code'] = 'This code is already used.';
            $stmt->close();
        }
        if (!$errors) {
            $f = $form;
            if ($existing) {
                $stmt = $db->prepare('UPDATE leave_types SET code=?, name=?, is_paid=?, is_statutory=?, annual_credits=?, accrual_method=?,
                    requires_attachment_after_days=?, max_days_per_filing=?, min_service_months=?, is_convertible=?, carry_over_max=?, gender_restriction=? WHERE id=?');
                $stmt->bind_param('ssiidsddiidsi', $f['code'], $f['name'], $f['is_paid'], $f['is_statutory'], $f['annual_credits'], $f['accrual_method'],
                    $f['requires_attachment_after_days'], $f['max_days_per_filing'], $f['min_service_months'], $f['is_convertible'], $f['carry_over_max'], $f['gender_restriction'], $id);
            } else {
                $stmt = $db->prepare('INSERT INTO leave_types (company_id, code, name, is_paid, is_statutory, annual_credits, accrual_method,
                    requires_attachment_after_days, max_days_per_filing, min_service_months, is_convertible, carry_over_max, gender_restriction)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
                $stmt->bind_param('issiidsddiids', $cid, $f['code'], $f['name'], $f['is_paid'], $f['is_statutory'], $f['annual_credits'], $f['accrual_method'],
                    $f['requires_attachment_after_days'], $f['max_days_per_filing'], $f['min_service_months'], $f['is_convertible'], $f['carry_over_max'], $f['gender_restriction']);
            }
            $stmt->execute();
            $newId = $existing ? $id : (int) $db->insert_id;
            $stmt->close();
            audit($cid, $user['id'], 'leave_types', $newId, $existing ? 'updated' : 'created', $f, null, $existing);
            flash('ok', 'Leave type "' . $f['name'] . '" saved.');
            redirect($base . 'types');
        }
        $_GET['edit'] = $id ?: 'new';
    }
    if ($op === 'type_delete') {
        $id = (int) post_id('id');
        $t = leave_type($id);
        if (!$t || (int) $t['company_id'] !== $cid) { flash('bad', 'Leave type not found.'); redirect($base . 'types'); }
        $used = (int) $db->query("SELECT (SELECT COUNT(*) FROM leave_applications WHERE leave_type_id = $id) + (SELECT COUNT(*) FROM leave_ledger WHERE leave_type_id = $id)")->fetch_row()[0];
        if ($used) flash('bad', '"' . $t['name'] . '" has applications or credits, so it cannot be deleted.');
        else {
            $db->query("DELETE FROM leave_types WHERE id = $id");
            audit($cid, $user['id'], 'leave_types', $id, 'deleted', ['code' => $t['code']]);
            flash('ok', 'Leave type deleted.');
        }
        redirect($base . 'types');
    }
    if ($op === 'type_seed') {
        $n = seed_leave_types($cid);
        flash('ok', $n ? "$n Philippine default leave type(s) added." : 'All default leave types are already there.');
        redirect($base . 'types');
    }

    // ===== Credits =====
    if ($op === 'ledger_add') {
        $emp = find_employee_basic((int) post_id('employee_id'));
        $type = leave_type((int) post_id('leave_type_id'));
        $year = (int) ($_POST['leave_year'] ?? 0);
        $entry = post_str('entry_type', 20);
        $daysRaw = trim((string) ($_POST['days'] ?? ''));
        $remarks = post_str('remarks', 500);
        $back = $base . 'credits&employee=' . ($emp['id'] ?? '') . '&year=' . $year;
        $msg = null;
        if (!$emp || (int) $emp['company_id'] !== $cid) $msg = 'Choose the employee.';
        elseif (!$type || (int) $type['company_id'] !== $cid) $msg = 'Choose the leave type.';
        elseif ($year < 2000 || $year > 2100) $msg = 'Enter the year.';
        elseif (!isset(LEDGER_MANUAL[$entry])) $msg = 'Choose the entry type.';
        elseif (!is_numeric($daysRaw) || (float) $daysRaw == 0.0 || abs((float) $daysRaw) > 366 || fmod(abs((float) $daysRaw) * 2, 1) != 0.0) $msg = 'Enter days in half-day steps (e.g. 1.5), not zero.';
        elseif ($entry !== 'adjustment' && (float) $daysRaw < 0) $msg = 'Enter a positive number; ' . strtolower(LEDGER_MANUAL[$entry]) . ' sets the sign.';
        elseif ($entry === 'adjustment' && $remarks === '') $msg = 'Give a reason for the adjustment.';
        if (!$msg && $entry === 'beginning') {
            $has = $db->query("SELECT 1 FROM leave_ledger WHERE employee_id = {$emp['id']} AND leave_type_id = {$type['id']} AND leave_year = $year AND entry_type = 'beginning'")->fetch_row();
            if ($has) $msg = 'There is already a beginning balance for this type and year. Use an adjustment instead.';
        }
        if ($msg) { flash('bad', $msg); redirect($back); }
        $days = (float) $daysRaw * (in_array($entry, ['expired', 'converted'], true) ? -1 : 1);
        $bal = leave_balance((int) $emp['id'], $type, $year);
        if ($days < 0 && $bal['ending'] + $days < -0.0001) { flash('bad', 'That would make the ending balance negative (' . fmt_days($bal['ending'] + $days) . ').'); redirect($back); }
        $eid = (int) $emp['id'];
        $tid = (int) $type['id'];
        $uid = (int) $user['id'];
        $rem = $remarks ?: null;
        $stmt = $db->prepare('INSERT INTO leave_ledger (company_id, employee_id, leave_type_id, leave_year, entry_type, days, remarks, created_by) VALUES (?,?,?,?,?,?,?,?)');
        $stmt->bind_param('iiiisdsi', $cid, $eid, $tid, $year, $entry, $days, $rem, $uid);
        $stmt->execute();
        audit($cid, $uid, 'leave_ledger', (int) $db->insert_id, 'created', ['employee' => $eid, 'type' => $type['code'], 'year' => $year, 'entry' => $entry, 'days' => $days]);
        $stmt->close();
        flash('ok', LEDGER_MANUAL[$entry] . ' of ' . fmt_days($days) . ' day(s) posted to ' . $type['name'] . '.');
        redirect($back);
    }
    if ($op === 'ledger_delete') {
        $id = (int) post_id('id');
        $row = $db->query("SELECT * FROM leave_ledger WHERE id = $id AND company_id = $cid")->fetch_assoc();
        $back = $base . 'credits&employee=' . ($row['employee_id'] ?? '') . '&year=' . ($row['leave_year'] ?? '');
        if (!$row || $row['leave_application_id'] !== null || !isset(LEDGER_MANUAL[$row['entry_type']])) {
            flash('bad', 'Only manual entries can be removed. Entries from leave applications change when the leave is cancelled.');
        } else {
            $db->query("DELETE FROM leave_ledger WHERE id = $id");
            audit($cid, $user['id'], 'leave_ledger', $id, 'deleted', null, null, $row);
            flash('ok', 'Entry removed.');
        }
        redirect($back);
    }
    if ($op === 'grant') {
        $year = (int) ($_POST['leave_year'] ?? 0);
        if ($year < 2000 || $year > 2100) { flash('bad', 'Enter the year.'); redirect($base . 'credits'); }
        // Everyone, or only the employees matching the filters on the Leave credits tab
        $f = credit_filter($_POST);
        $only = $f ? array_map(fn ($e) => (int) $e['id'], credit_employees($cid, $f)) : null;
        $n = $only === [] ? 0 : grant_annual_credits($cid, $year, (int) $user['id'], $only);
        audit($cid, $user['id'], 'leave_ledger', 0, 'annual_grant', ['year' => $year, 'entries' => $n, 'filter' => $f, 'employees' => $only === null ? 'all' : count($only)]);
        flash('ok', $n ? "Credits for $year posted: $n entr" . ($n === 1 ? 'y' : 'ies') . '.' : "Everyone eligible" . ($f ? ' in this group' : '') . " already has their $year credits up to date.");
        redirect($base . 'credits&year=' . $year . ($f ? '&' . http_build_query($f) : ''));
    }

    // ===== Blackout periods =====
    if ($op === 'blackout_save') {
        $id = post_id('id');
        $form = ['id' => $id, 'date_from' => valid_date(post_str('date_from', 10)), 'date_to' => valid_date(post_str('date_to', 10)),
                 'org_unit_id' => post_id('org_unit_id'), 'reason' => post_str('reason', 200)];
        if (!$form['date_from']) $errors['date_from'] = 'Enter the first date.';
        if (!$form['date_to']) $errors['date_to'] = 'Enter the last date.';
        if ($form['date_from'] && $form['date_to'] && $form['date_to'] < $form['date_from']) $errors['date_to'] = 'The last date cannot be before the first.';
        if ($form['org_unit_id'] && !isset(org_options($cid)[$form['org_unit_id']])) $errors['org_unit_id'] = 'Choose a unit of this company.';
        if ($form['reason'] === '') $errors['reason'] = 'Say why (e.g. year-end inventory).';
        if (!$errors) {
            if ($id) {
                $stmt = $db->prepare('UPDATE leave_blackout_periods SET date_from=?, date_to=?, org_unit_id=?, reason=? WHERE id=? AND company_id=?');
                $stmt->bind_param('ssisii', $form['date_from'], $form['date_to'], $form['org_unit_id'], $form['reason'], $id, $cid);
            } else {
                $stmt = $db->prepare('INSERT INTO leave_blackout_periods (company_id, org_unit_id, date_from, date_to, reason) VALUES (?,?,?,?,?)');
                $stmt->bind_param('iisss', $cid, $form['org_unit_id'], $form['date_from'], $form['date_to'], $form['reason']);
            }
            $stmt->execute();
            audit($cid, $user['id'], 'leave_blackout_periods', (int) ($id ?: $db->insert_id), $id ? 'updated' : 'created', $form);
            $stmt->close();
            $pending = (int) db_value("SELECT COUNT(*) FROM leave_applications WHERE company_id = ? AND status = 'pending' AND date_from <= ? AND date_to >= ?",
                                      [(int) $cid, $form['date_to'], $form['date_from']]);
            flash('ok', 'Blackout period saved.' . ($pending ? " $pending pending application(s) fall inside it; review them before approving." : ''));
            redirect($base . 'blackouts');
        }
        $_GET['edit'] = $id ?: 'new';
    }
    if ($op === 'blackout_delete') {
        $id = (int) post_id('id');
        $db->query("DELETE FROM leave_blackout_periods WHERE id = $id AND company_id = $cid");
        if ($db->affected_rows) audit($cid, $user['id'], 'leave_blackout_periods', $id, 'deleted');
        flash('ok', 'Blackout period removed.');
        redirect($base . 'blackouts');
    }

    // ===== Holidays =====
    if ($op === 'holiday_save') {
        $id = post_id('id');
        $scope = post_str('scope', 20);
        $form = ['id' => $id, 'holiday_date' => valid_date(post_str('holiday_date', 10)), 'name' => post_str('name', 150),
                 'holiday_type' => post_str('holiday_type', 30), 'scope' => $scope, 'org_unit_id' => post_id('org_unit_id')];
        if ($id) {
            $old = $db->query("SELECT * FROM holidays WHERE id = $id")->fetch_assoc();
            if (!$old || ($old['company_id'] === null ? !is_super_admin() : (int) $old['company_id'] !== $cid)) { flash('bad', 'Holiday not found.'); redirect($base . 'holidays'); }
        }
        if (!$form['holiday_date']) $errors['holiday_date'] = 'Enter the date.';
        if ($form['name'] === '') $errors['name'] = 'Enter the name.';
        if (!isset(HOLIDAY_TYPES[$form['holiday_type']])) $errors['holiday_type'] = 'Choose the type.';
        if ($scope === 'national' && !is_super_admin()) $errors['scope'] = 'Only an administrator can add national holidays.';
        if (!in_array($scope, ['national', 'company', 'unit'], true)) $errors['scope'] = 'Choose where it applies.';
        if ($scope === 'unit' && (!$form['org_unit_id'] || !isset(org_options($cid)[$form['org_unit_id']]))) $errors['org_unit_id'] = 'Choose the branch or department.';
        if (!$errors) {
            $hc = $scope === 'national' ? null : $cid;
            $ho = $scope === 'unit' ? $form['org_unit_id'] : null;
            if ($id) {
                $stmt = $db->prepare('UPDATE holidays SET company_id=?, org_unit_id=?, holiday_date=?, name=?, holiday_type=? WHERE id=?');
                $stmt->bind_param('iisssi', $hc, $ho, $form['holiday_date'], $form['name'], $form['holiday_type'], $id);
            } else {
                $stmt = $db->prepare('INSERT INTO holidays (company_id, org_unit_id, holiday_date, name, holiday_type) VALUES (?,?,?,?,?)');
                $stmt->bind_param('iisss', $hc, $ho, $form['holiday_date'], $form['name'], $form['holiday_type']);
            }
            $stmt->execute();
            audit($cid, $user['id'], 'holidays', (int) ($id ?: $db->insert_id), $id ? 'updated' : 'created', $form);
            $stmt->close();
            flash('ok', 'Holiday saved.');
            redirect($base . 'holidays&year=' . substr($form['holiday_date'], 0, 4));
        }
        $_GET['edit'] = $id ?: 'new';
    }
    if ($op === 'holiday_delete') {
        $id = (int) post_id('id');
        $old = $db->query("SELECT * FROM holidays WHERE id = $id")->fetch_assoc();
        if ($old && ($old['company_id'] === null ? is_super_admin() : (int) $old['company_id'] === $cid)) {
            $db->query("DELETE FROM holidays WHERE id = $id");
            audit($cid, $user['id'], 'holidays', $id, 'deleted', null, null, $old);
            flash('ok', 'Holiday removed.');
        } else flash('bad', 'Holiday not found.');
        redirect($base . 'holidays&year=' . substr($old['holiday_date'] ?? date('Y'), 0, 4));
    }
    if ($op === 'holiday_seed') {
        $year = (int) ($_POST['year'] ?? 0);
        if ($year < 2000 || $year > 2100) { flash('bad', 'Enter the year.'); redirect($base . 'holidays'); }
        $national = is_super_admin();
        $n = 0;
        foreach (ph_holidays($year) as [$date, $name, $type]) {
            $exists = $db->prepare('SELECT 1 FROM holidays WHERE holiday_date = ? AND name = ? AND (company_id IS NULL OR company_id = ?)');
            $exists->bind_param('ssi', $date, $name, $cid);
            $exists->execute();
            $has = (bool) $exists->get_result()->fetch_row();
            $exists->close();
            if ($has) continue;
            $hc = $national ? null : $cid;
            $stmt = $db->prepare('INSERT INTO holidays (company_id, holiday_date, name, holiday_type) VALUES (?,?,?,?)');
            $stmt->bind_param('isss', $hc, $date, $name, $type);
            $stmt->execute();
            $stmt->close();
            $n++;
        }
        audit($cid, $user['id'], 'holidays', 0, 'seeded', ['year' => $year, 'added' => $n]);
        flash('ok', $n ? "$n holiday(s) added for $year. Check them against the year's presidential proclamation, and add Eid'l Fitr, Eid'l Adha and Chinese New Year by hand." : "The $year holidays are already there.");
        redirect($base . 'holidays&year=' . $year);
    }
}

$edit = $_GET['edit'] ?? null;
$tabs = ['types' => ['Leave types', $base . 'types'], 'credits' => ['Leave credits', $base . 'credits'],
         'blackouts' => ['Blackout periods', $base . 'blackouts'], 'holidays' => ['Holidays', $base . 'holidays']];

layout_start('Leave setup', 'leave_admin');
?>
<section class="page-head"><div><p class="crumbs"><a href="leave.php">Leave</a> / Setup</p><h1>Leave setup</h1></div>
  <?php if (count($companies) > 1): ?><form method="get" action="leave_admin.php" class="filters"><input type="hidden" name="tab" value="<?= e($tab) ?>">
    <select class="input" name="company" aria-label="Company" onchange="this.form.submit()"><?= ui_options($companies, $cid) ?></select></form><?php endif; ?></section>
<?= ui_subnav($tabs, $tab) ?>
<?php if ($errors): ?><div class="alert alert--bad" role="alert">Check the highlighted fields.</div><?php endif; ?>

<?php
// ======================= TYPES =======================
if ($tab === 'types'):
    $types = leave_types_for($cid);
    if ($edit !== null):
        $row = $edit === 'new' ? null : leave_type((int) $edit);
        if ($row && (int) $row['company_id'] !== $cid) $row = null;
        $v = $form ?? ($row ?? ['code' => '', 'name' => '', 'is_paid' => 1, 'is_statutory' => 0, 'annual_credits' => '', 'accrual_method' => 'annual',
                                'requires_attachment_after_days' => '', 'max_days_per_filing' => '', 'min_service_months' => 0, 'is_convertible' => 0,
                                'carry_over_max' => '', 'gender_restriction' => null]);
        $num = fn ($x) => $x === null || $x === '' ? '' : fmt_days((float) $x);
        $err = $errors; ?>
  <form method="post" action="leave_admin.php" class="emp-form" novalidate>
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="type_save"><input type="hidden" name="tab" value="types">
    <input type="hidden" name="company_id" value="<?= $cid ?>"><?php if ($row): ?><input type="hidden" name="id" value="<?= (int) $row['id'] ?>"><?php endif; ?>
    <fieldset class="panel form-section"><legend><?= $row ? 'Edit leave type' : 'New leave type' ?></legend><div class="form-grid form-grid--4">
      <label class="field"><span class="field__label">Code</span><input class="input mono" name="code" maxlength="20" value="<?= e((string) $v['code']) ?>"<?= ui_aria($err, 'code') ?>><?= ui_err($err, 'code') ?></label>
      <label class="field field--wide"><span class="field__label">Name</span><input class="input" name="name" maxlength="100" value="<?= e((string) $v['name']) ?>"<?= ui_aria($err, 'name') ?>><?= ui_err($err, 'name') ?></label>
      <label class="field"><span class="field__label">Who can file</span><select class="input" name="gender_restriction"<?= ui_aria($err, 'gender_restriction') ?>><?= ui_options(['female' => 'Female employees', 'male' => 'Male employees'], $v['gender_restriction'] ?? '', 'Everyone') ?></select><?= ui_err($err, 'gender_restriction') ?></label>
      <label class="field"><span class="field__label">Earned</span><select class="input" name="accrual_method"<?= ui_aria($err, 'accrual_method') ?>><?= ui_options(['annual' => 'Yearly', 'monthly' => 'Monthly (yearly ÷ 12)', 'none' => 'Per occurrence (no credits)'], $v['accrual_method']) ?></select><?= ui_err($err, 'accrual_method') ?></label>
      <label class="field"><span class="field__label">Credits per year</span><input class="input" type="number" step="0.5" min="0" name="annual_credits" value="<?= e($num($v['annual_credits'])) ?>"<?= ui_aria($err, 'annual_credits') ?>><?= ui_err($err, 'annual_credits') ?></label>
      <label class="field"><span class="field__label">Max days per filing</span><input class="input" type="number" step="0.5" min="0.5" name="max_days_per_filing" value="<?= e($num($v['max_days_per_filing'])) ?>"<?= ui_aria($err, 'max_days_per_filing') ?>><span class="field__hint">Blank = no limit</span><?= ui_err($err, 'max_days_per_filing') ?></label>
      <label class="field"><span class="field__label">Attachment needed after</span><input class="input" type="number" step="0.5" min="0" name="requires_attachment_after_days" value="<?= e($num($v['requires_attachment_after_days'])) ?>"<?= ui_aria($err, 'requires_attachment_after_days') ?>><span class="field__hint">Days. 0 = always, blank = never</span><?= ui_err($err, 'requires_attachment_after_days') ?></label>
      <label class="field"><span class="field__label">Minimum service (months)</span><input class="input" type="number" min="0" name="min_service_months" value="<?= (int) $v['min_service_months'] ?>"<?= ui_aria($err, 'min_service_months') ?>><?= ui_err($err, 'min_service_months') ?></label>
      <label class="field"><span class="field__label">Carry-over limit</span><input class="input" type="number" step="0.5" min="0" name="carry_over_max" value="<?= e($num($v['carry_over_max'])) ?>"<?= ui_aria($err, 'carry_over_max') ?>><span class="field__hint">Blank = none</span><?= ui_err($err, 'carry_over_max') ?></label>
      <div class="checks-row field--wide">
        <label class="check"><input type="checkbox" name="is_paid" value="1"<?= (int) $v['is_paid'] ? ' checked' : '' ?>> Paid</label>
        <label class="check"><input type="checkbox" name="is_statutory" value="1"<?= (int) $v['is_statutory'] ? ' checked' : '' ?>> Required by law (not blocked by blackouts)</label>
        <label class="check"><input type="checkbox" name="is_convertible" value="1"<?= (int) $v['is_convertible'] ? ' checked' : '' ?>> Unused days convertible to cash</label>
      </div>
    </div></fieldset>
    <div class="form-actions"><a class="btn btn--ghost" href="<?= e($base . 'types') ?>">Cancel</a><button class="btn btn--primary" type="submit">Save leave type</button></div>
  </form>
    <?php else: ?>
  <section class="panel"><div class="panel__head"><h2>Leave types</h2><div class="head-actions">
      <?= ui_post_button('leave_admin.php', ['op' => 'type_seed', 'company_id' => $cid, 'tab' => 'types'], 'Add missing PH defaults') ?>
      <a class="btn btn--primary btn--sm" href="<?= e($base . 'types&edit=new') ?>">Add leave type</a></div></div>
    <div class="table-wrap"><table class="data"><thead><tr><th scope="col">Code</th><th scope="col">Name</th><th scope="col">Credits</th><th scope="col" class="col-opt">Max / filing</th>
      <th scope="col" class="col-opt">Attachment</th><th scope="col" class="col-opt">Rules</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead><tbody>
    <?php foreach ($types as $t): ?><tr>
      <td class="mono"><?= e($t['code']) ?></td>
      <td><?= e($t['name']) ?><?= $t['is_paid'] ? '' : ' <span class="chip chip--muted chip--xs">Unpaid</span>' ?><?= $t['is_statutory'] ? ' <span class="chip chip--ready chip--xs">Statutory</span>' : '' ?></td>
      <td><?= $t['annual_credits'] === null ? '<span class="muted">Per occurrence</span>' : e(fmt_days((float) $t['annual_credits'])) . ($t['accrual_method'] === 'monthly' ? ' /yr, monthly' : ' /yr') ?></td>
      <td class="col-opt"><?= $t['max_days_per_filing'] === null ? '—' : e(fmt_days((float) $t['max_days_per_filing'])) ?></td>
      <td class="col-opt"><?= $t['requires_attachment_after_days'] === null ? '—' : ((float) $t['requires_attachment_after_days'] == 0.0 ? 'Always' : 'After ' . e(fmt_days((float) $t['requires_attachment_after_days'])) . ' day(s)') ?></td>
      <td class="col-opt small"><?= e(implode(', ', array_filter([$t['gender_restriction'] ? ucfirst($t['gender_restriction']) . ' only' : null,
          (int) $t['min_service_months'] ? $t['min_service_months'] . ' mo. service' : null, $t['is_convertible'] ? 'Convertible' : null]))) ?: '—' ?></td>
      <td class="row-actions"><a class="btn btn--ghost btn--sm" href="<?= e($base . 'types&edit=' . (int) $t['id']) ?>">Edit</a>
        <?= ui_post_button('leave_admin.php', ['op' => 'type_delete', 'id' => (int) $t['id'], 'company_id' => $cid, 'tab' => 'types'], 'Delete', 'btn btn--danger-ghost btn--sm', 'Delete the leave type "' . $t['name'] . '"?') ?></td>
    </tr><?php endforeach; ?></tbody></table></div>
    <p class="field__hint">The defaults follow Philippine law and common practice (VL/SL are company policy; SIL is 5 days after one year under the Labor Code). Review them for your company.</p>
  </section>
    <?php endif;

// ======================= CREDITS =======================
elseif ($tab === 'credits'):
    $year = (int) ($_GET['year'] ?? date('Y'));
    if ($year < 2000 || $year > 2100) $year = (int) date('Y');
    $cf = credit_filter($_GET);
    $list = credit_employees($cid, $cf);
    $empOpts = [];
    foreach ($list as $r) $empOpts[(int) $r['id']] = $r['last_name'] . ', ' . $r['first_name'] . ' (' . $r['employee_no'] . ')';
    $empId = get_id('employee');
    $emp = $empId && db_value('SELECT 1 FROM employees WHERE id = ? AND company_id = ? AND deleted_at IS NULL', [$empId, $cid]) ? find_employee_basic($empId) : null;
    $years = range((int) date('Y') + 1, (int) date('Y') - 4);
    $fDept = org_unit_names($cid, 'dept', false);
    $fBranch = org_unit_names($cid, 'branch', false);
    $fLoc = array_column(db_rows('SELECT id, name FROM work_locations WHERE company_id = ? ORDER BY name', [$cid]), 'name', 'id');
    $fCost = array_column(db_rows('SELECT id, CONCAT(code, " – ", name) n FROM cost_centers WHERE company_id = ? ORDER BY code', [$cid]), 'n', 'id');
    $etypes = org_employment_types($cid);
    $fType = array_map(fn ($t) => $t['name'], $etypes);
    $keep = array_merge(['company' => $cid, 'tab' => 'credits', 'year' => $year], $cf);
    $filterLabel = implode(' · ', array_filter([isset($cf['dept']) ? ($fDept[$cf['dept']] ?? '') : null, isset($cf['branch']) ? ($fBranch[$cf['branch']] ?? '') : null,
        isset($cf['location']) ? ($fLoc[$cf['location']] ?? '') : null, isset($cf['cost']) ? ($fCost[$cf['cost']] ?? '') : null, isset($cf['etype']) ? ($fType[$cf['etype']] ?? '') : null,
        isset($cf['q']) ? '"' . $cf['q'] . '"' : null])); ?>
  <section class="panel">
    <form method="get" action="leave_admin.php" class="filters filters--wrap credit-filters">
      <input type="hidden" name="company" value="<?= $cid ?>"><input type="hidden" name="tab" value="credits">
      <label class="field"><span class="field__label">Year</span><select class="input" name="year"><?= ui_options(array_combine($years, $years), $year) ?></select></label>
      <label class="field"><span class="field__label">Department</span><select class="input" name="dept"><?= ui_options($fDept, $cf['dept'] ?? '', 'All') ?></select></label>
      <label class="field"><span class="field__label">Branch</span><select class="input" name="branch"><?= ui_options($fBranch, $cf['branch'] ?? '', 'All') ?></select></label>
      <label class="field"><span class="field__label">Work location</span><select class="input" name="location"><?= ui_options($fLoc, $cf['location'] ?? '', 'All') ?></select></label>
      <label class="field"><span class="field__label">Cost center</span><select class="input" name="cost"><?= ui_options($fCost, $cf['cost'] ?? '', 'All') ?></select></label>
      <label class="field"><span class="field__label">Employment type</span><select class="input" name="etype"><?= ui_options($fType, $cf['etype'] ?? '', 'All') ?></select></label>
      <label class="field"><span class="field__label">Name or ID</span><input class="input" type="search" name="q" value="<?= e($cf['q'] ?? '') ?>" placeholder="Search"></label>
      <div class="filters__go"><button class="btn btn--primary" type="submit" data-no-icon><?= icon('filter') ?>Show</button>
        <?php if ($cf): ?><a class="btn btn--ghost" href="leave_admin.php?company=<?= $cid ?>&amp;tab=credits&amp;year=<?= $year ?>">Clear</a><?php endif; ?></div>
    </form>
    <form method="post" action="leave_admin.php" class="credit-grant js-confirm" data-confirm="Post <?= $year ?> yearly credits to <?= $cf ? 'the ' . count($list) . ' employee(s) shown' : 'every eligible active employee' ?> who do not have them yet?">
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="grant"><input type="hidden" name="company_id" value="<?= $cid ?>">
      <input type="hidden" name="tab" value="credits"><input type="hidden" name="leave_year" value="<?= $year ?>">
      <?php foreach ($cf as $k => $val): ?><input type="hidden" name="<?= e($k) ?>" value="<?= e((string) $val) ?>"><?php endforeach; ?>
      <button class="btn btn--ghost btn--sm" type="submit" data-no-icon><?= icon('calendar-plus') ?>Grant <?= $year ?> yearly credits to <?= $cf ? 'these ' . count($list) . ' employees' : 'all employees' ?></button>
      <span class="field__hint">Follows each employment type's leave rule (Job descriptions → Employment types), the gender and service rules, and skips credits already posted.</span>
    </form>
  </section>
  <?php if ($emp):
      $rows = [];
      foreach (leave_types_for($cid) as $t) if (leave_type_applies($t, $emp)) $rows[] = ['type' => $t, 'b' => leave_balance((int) $emp['id'], $t, $year)];
      $ledger = $db->query("SELECT l.*, t.name AS type_name, u.email AS by_email FROM leave_ledger l JOIN leave_types t ON t.id = l.leave_type_id
                            LEFT JOIN users u ON u.id = l.created_by WHERE l.employee_id = {$emp['id']} AND l.leave_year = $year ORDER BY l.created_at, l.id")->fetch_all(MYSQLI_ASSOC); ?>
  <?php $rule = leave_employment_rule(db_row('SELECT company_id, employment_type FROM employees WHERE id = ?', [(int) $emp['id']])); ?>
  <section class="panel"><div class="panel__head"><h2><?= e($emp['full_name']) ?> · <?= $year ?> credits</h2>
    <a class="btn btn--ghost btn--sm" href="leave_admin.php?<?= e(http_build_query($keep)) ?>" data-no-icon><?= icon('arrow-left') ?>All employees</a></div>
    <p class="muted small"><?= e($rule['name']) ?> · <?= $rule['eligible'] && $rule['rate'] > 0 ? 'earns ' . e(rtrim(rtrim(number_format($rule['rate'], 2), '0'), '.')) . '% of the yearly credits' : '<span class="neg">earns no leave credits</span>' ?></p>
    <div class="table-wrap"><table class="data data--num"><thead><tr><th scope="col">Leave type</th>
      <?php foreach (['Beginning', 'Earned', 'Used', 'Adjustment', 'Pending', 'Approved', 'Ending', 'Available'] as $h): ?><th scope="col" class="num"><?= $h ?></th><?php endforeach; ?></tr></thead><tbody>
      <?php foreach ($rows as $r): $b = $r['b']; ?><tr><th scope="row"><?= e($r['type']['name']) ?></th>
        <?php foreach (['beginning', 'earned', 'used', 'adjustment', 'pending', 'approved', 'ending', 'available'] as $k): ?>
          <td class="num<?= $k === 'available' ? ($b[$k] < 0 ? ' neg' : ' strong') : '' ?>"><?= !$b['tracked'] && !in_array($k, ['used', 'pending', 'approved'], true) ? '<span class="muted">—</span>' : e(fmt_days((float) $b[$k])) ?></td>
        <?php endforeach; ?></tr><?php endforeach; ?></tbody></table></div>
    <p class="field__hint">Ending = beginning + earned − used + adjustment − expired − converted. Available = ending − pending. Expired and converted show in the ledger below.</p>
  </section>
  <div class="detail-grid">
    <section class="panel"><h2>Post an entry</h2>
      <form method="post" action="leave_admin.php" class="form-grid" novalidate>
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="ledger_add"><input type="hidden" name="tab" value="credits">
        <input type="hidden" name="company_id" value="<?= $cid ?>"><input type="hidden" name="employee_id" value="<?= (int) $emp['id'] ?>"><input type="hidden" name="leave_year" value="<?= $year ?>">
        <label class="field"><span class="field__label">Leave type</span><select class="input" name="leave_type_id" required><?= ui_options(array_combine(array_map(fn ($r) => (int) $r['type']['id'], $rows), array_map(fn ($r) => $r['type']['name'], $rows)), '', 'Select') ?></select></label>
        <label class="field"><span class="field__label">Entry</span><select class="input" name="entry_type" required><?= ui_options(LEDGER_MANUAL, 'beginning') ?></select></label>
        <label class="field"><span class="field__label">Days</span><input class="input" type="number" name="days" step="0.5" required><span class="field__hint">Adjustments may be negative</span></label>
        <label class="field"><span class="field__label">Remarks</span><input class="input" name="remarks" maxlength="500" placeholder="Required for adjustments"></label>
        <div class="form-actions field--wide"><button class="btn btn--primary btn--sm" type="submit">Post entry</button></div>
      </form></section>
    <section class="panel"><h2>Ledger <?= $year ?></h2>
      <?php if (!$ledger): ?><p class="muted">No entries yet.</p><?php else: ?><div class="table-wrap"><table class="data"><thead><tr><th scope="col">Date</th><th scope="col">Type</th><th scope="col">Entry</th><th scope="col" class="num">Days</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead><tbody>
        <?php foreach ($ledger as $l): ?><tr><td><?= e(fmt_date($l['created_at'], 'M j')) ?></td><td><?= e($l['type_name']) ?></td>
          <td><?= e(ucfirst($l['entry_type'])) ?><?php if ($l['remarks']): ?><span class="emp-no"><?= e(limit_text($l['remarks'], 60)) ?></span><?php endif; ?>
            <?php if ($l['leave_application_id']): ?><a class="emp-no" href="leave.php?action=view&id=<?= (int) $l['leave_application_id'] ?>">Application #<?= (int) $l['leave_application_id'] ?></a><?php endif; ?></td>
          <td class="num<?= (float) $l['days'] < 0 ? ' neg' : '' ?>"><?= ((float) $l['days'] > 0 ? '+' : '') . e(fmt_days((float) $l['days'])) ?></td>
          <td class="row-actions"><?php if ($l['leave_application_id'] === null && isset(LEDGER_MANUAL[$l['entry_type']])): ?>
            <?= ui_post_button('leave_admin.php', ['op' => 'ledger_delete', 'id' => (int) $l['id'], 'company_id' => $cid, 'tab' => 'credits'], 'Remove', 'btn btn--danger-ghost btn--sm', 'Remove this ledger entry?') ?><?php endif; ?></td></tr>
        <?php endforeach; ?></tbody></table></div><?php endif; ?>
    </section>
  </div>
  <?php else:
      $tracked = array_values(array_filter(leave_types_for($cid), fn ($t) => $t['annual_credits'] !== null && $t['accrual_method'] !== 'none'));
      $shown = array_slice($list, 0, 300); ?>
  <section class="panel">
    <div class="panel__head"><h2>Available credits <?= $year ?><?= $filterLabel ? ' · ' . e($filterLabel) : '' ?></h2><span class="muted small"><?= count($list) ?> employee(s)<?= count($list) > 300 ? ' · first 300 shown' : '' ?></span></div>
    <?php if (!$list): ?><p class="empty">No active employees match these filters.</p>
    <?php elseif (!$tracked): ?><p class="empty">No leave type with yearly credits yet. Add them in the Leave types tab.</p><?php else: ?>
    <div class="table-wrap"><table class="data data--num" data-datatable data-page-length="50">
      <thead><tr><th scope="col">Employee</th><th scope="col">Employment type</th>
        <?php foreach ($tracked as $t): ?><th scope="col" class="num" title="<?= e($t['name']) ?>"><?= e($t['code']) ?></th><?php endforeach; ?>
        <th scope="col"><span class="visually-hidden">Open</span></th></tr></thead>
      <tbody>
      <?php foreach ($shown as $r): $rule = leave_employment_rule($r); ?>
        <tr><td data-order="<?= e($r['last_name'] . ' ' . $r['first_name']) ?>"><span class="emp-name"><?= e($r['last_name'] . ', ' . $r['first_name']) ?></span>
              <span class="emp-no"><?= e(implode(' · ', array_filter([$r['employee_no'], $r['dept'], $r['branch']]))) ?></span></td>
          <td><?= e($rule['name']) ?><span class="emp-no<?= !$rule['eligible'] || $rule['rate'] <= 0 ? ' neg' : '' ?>"><?= !$rule['eligible'] || $rule['rate'] <= 0 ? 'no credits' : e(rtrim(rtrim(number_format($rule['rate'], 2), '0'), '.')) . '% credits' ?></span></td>
          <?php foreach ($tracked as $t):
              if (!leave_type_applies($t, $r)) { echo '<td class="num"><span class="muted">n/a</span></td>'; continue; }
              $b = leave_balance((int) $r['id'], $t, $year); ?>
            <td class="num<?= $b['available'] < 0 ? ' neg' : '' ?>" data-order="<?= e((string) $b['available']) ?>"><?= ($b['beginning'] + $b['earned'] + $b['adjustment']) ? e(fmt_days((float) $b['available'])) : '<span class="muted">—</span>' ?></td>
          <?php endforeach; ?>
          <td class="actions"><a class="btn btn--ghost btn--sm" href="leave_admin.php?<?= e(http_build_query($keep + ['employee' => (int) $r['id']])) ?>">Ledger</a></td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
    <p class="field__hint">Days available (after pending applications). "—" = no credits posted yet for <?= $year ?>; "n/a" = the leave type does not apply (gender rule). Columns: <?= e(implode(' · ', array_map(fn ($t) => $t['code'] . ' = ' . $t['name'], $tracked))) ?>.</p>
    <?php endif; ?>
  </section>
  <?php endif;

// ======================= BLACKOUTS =======================
elseif ($tab === 'blackouts'):
    $orgs = org_options($cid);
    if ($edit !== null):
        $row = $edit === 'new' ? null : $db->query('SELECT * FROM leave_blackout_periods WHERE id = ' . (int) $edit . " AND company_id = $cid")->fetch_assoc();
        $v = $form ?? ($row ?? ['date_from' => '', 'date_to' => '', 'org_unit_id' => null, 'reason' => '']);
        $err = $errors; ?>
  <form method="post" action="leave_admin.php" class="emp-form" novalidate>
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="blackout_save"><input type="hidden" name="tab" value="blackouts">
    <input type="hidden" name="company_id" value="<?= $cid ?>"><?php if ($row): ?><input type="hidden" name="id" value="<?= (int) $row['id'] ?>"><?php endif; ?>
    <fieldset class="panel form-section"><legend><?= $row ? 'Edit blackout period' : 'New blackout period' ?></legend><div class="form-grid form-grid--4">
      <label class="field"><span class="field__label">From</span><input class="input" type="date" name="date_from" value="<?= e((string) $v['date_from']) ?>"<?= ui_aria($err, 'date_from') ?>><?= ui_err($err, 'date_from') ?></label>
      <label class="field"><span class="field__label">To</span><input class="input" type="date" name="date_to" value="<?= e((string) $v['date_to']) ?>"<?= ui_aria($err, 'date_to') ?>><?= ui_err($err, 'date_to') ?></label>
      <label class="field field--wide"><span class="field__label">Applies to</span><select class="input" name="org_unit_id"<?= ui_aria($err, 'org_unit_id') ?>><?= ui_options($orgs, $v['org_unit_id'] ?? '', 'Whole company') ?></select><?= ui_err($err, 'org_unit_id') ?></label>
      <label class="field field--wide"><span class="field__label">Reason</span><input class="input" name="reason" maxlength="200" value="<?= e((string) $v['reason']) ?>"<?= ui_aria($err, 'reason') ?>><?= ui_err($err, 'reason') ?></label>
    </div><p class="field__hint">Sick leave, emergency leave and statutory leave can still be filed during a blackout.</p></fieldset>
    <div class="form-actions"><a class="btn btn--ghost" href="<?= e($base . 'blackouts') ?>">Cancel</a><button class="btn btn--primary" type="submit">Save</button></div>
  </form>
    <?php else:
        $rows = $db->query("SELECT b.*, o.name AS org_name FROM leave_blackout_periods b LEFT JOIN org_units o ON o.id = b.org_unit_id
                            WHERE b.company_id = $cid ORDER BY b.date_to < CURDATE(), b.date_from")->fetch_all(MYSQLI_ASSOC); ?>
  <section class="panel"><div class="panel__head"><h2>Blackout periods</h2><a class="btn btn--primary btn--sm" href="<?= e($base . 'blackouts&edit=new') ?>">Add blackout period</a></div>
    <?php if (!$rows): ?><p class="empty">No blackout periods.</p><?php else: ?>
    <div class="table-wrap"><table class="data"><thead><tr><th scope="col">Dates</th><th scope="col">Applies to</th><th scope="col">Reason</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead><tbody>
    <?php foreach ($rows as $b): $past = $b['date_to'] < date('Y-m-d'); ?><tr<?= $past ? ' class="row--muted"' : '' ?>>
      <td><?= e(fmt_date($b['date_from'])) ?> – <?= e(fmt_date($b['date_to'])) ?><?= $past ? ' <span class="chip chip--muted chip--xs">Past</span>' : '' ?></td>
      <td><?= e($b['org_name'] ?? 'Whole company') ?></td><td><?= e($b['reason'] ?? '') ?></td>
      <td class="row-actions"><a class="btn btn--ghost btn--sm" href="<?= e($base . 'blackouts&edit=' . (int) $b['id']) ?>">Edit</a>
        <?= ui_post_button('leave_admin.php', ['op' => 'blackout_delete', 'id' => (int) $b['id'], 'company_id' => $cid, 'tab' => 'blackouts'], 'Delete', 'btn btn--danger-ghost btn--sm', 'Delete this blackout period?') ?></td></tr>
    <?php endforeach; ?></tbody></table></div><?php endif; ?>
  </section>
    <?php endif;

// ======================= HOLIDAYS =======================
else:
    $orgs = org_options($cid);
    $year = (int) ($_GET['year'] ?? date('Y'));
    if ($year < 2000 || $year > 2100) $year = (int) date('Y');
    if ($edit !== null):
        $row = $edit === 'new' ? null : $db->query('SELECT * FROM holidays WHERE id = ' . (int) $edit . " AND (company_id IS NULL OR company_id = $cid)")->fetch_assoc();
        $v = $form ?? ($row ? $row + ['scope' => $row['company_id'] === null ? 'national' : ($row['org_unit_id'] ? 'unit' : 'company')]
                            : ['holiday_date' => '', 'name' => '', 'holiday_type' => 'regular', 'scope' => is_super_admin() ? 'national' : 'company', 'org_unit_id' => null]);
        $scopes = ['company' => 'This company only', 'unit' => 'One branch or department'];
        if (is_super_admin()) $scopes = ['national' => 'National (all companies)'] + $scopes;
        $err = $errors; ?>
  <form method="post" action="leave_admin.php" class="emp-form" novalidate>
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="holiday_save"><input type="hidden" name="tab" value="holidays">
    <input type="hidden" name="company_id" value="<?= $cid ?>"><?php if ($row): ?><input type="hidden" name="id" value="<?= (int) $row['id'] ?>"><?php endif; ?>
    <fieldset class="panel form-section"><legend><?= $row ? 'Edit holiday' : 'New holiday' ?></legend><div class="form-grid form-grid--4">
      <label class="field"><span class="field__label">Date</span><input class="input" type="date" name="holiday_date" value="<?= e((string) $v['holiday_date']) ?>"<?= ui_aria($err, 'holiday_date') ?>><?= ui_err($err, 'holiday_date') ?></label>
      <label class="field field--wide"><span class="field__label">Name</span><input class="input" name="name" maxlength="150" value="<?= e((string) $v['name']) ?>"<?= ui_aria($err, 'name') ?>><?= ui_err($err, 'name') ?></label>
      <label class="field"><span class="field__label">Type</span><select class="input" name="holiday_type"<?= ui_aria($err, 'holiday_type') ?>><?= ui_options(HOLIDAY_TYPES, $v['holiday_type']) ?></select><?= ui_err($err, 'holiday_type') ?></label>
      <label class="field"><span class="field__label">Applies to</span><select class="input" name="scope"<?= ui_aria($err, 'scope') ?>><?= ui_options($scopes, $v['scope']) ?></select><?= ui_err($err, 'scope') ?></label>
      <label class="field field--wide"><span class="field__label">Branch or department</span><select class="input" name="org_unit_id"<?= ui_aria($err, 'org_unit_id') ?>><?= ui_options($orgs, $v['org_unit_id'] ?? '', '—') ?></select>
        <span class="field__hint">Only when "Applies to" is one branch or department.</span><?= ui_err($err, 'org_unit_id') ?></label>
    </div><p class="field__hint">Holidays are not counted as leave days, and overtime on them uses holiday rates. Special working days have no premium and still count as leave days.</p></fieldset>
    <div class="form-actions"><a class="btn btn--ghost" href="<?= e($base . 'holidays&year=' . $year) ?>">Cancel</a><button class="btn btn--primary" type="submit">Save holiday</button></div>
  </form>
    <?php else:
        $rows = $db->query("SELECT h.*, o.name AS org_name FROM holidays h LEFT JOIN org_units o ON o.id = h.org_unit_id
                            WHERE YEAR(h.holiday_date) = $year AND (h.company_id IS NULL OR h.company_id = $cid) ORDER BY h.holiday_date, h.name")->fetch_all(MYSQLI_ASSOC);
        $years = range((int) date('Y') + 1, (int) date('Y') - 3); ?>
  <section class="panel"><div class="panel__head"><h2>Holidays <?= $year ?></h2><div class="head-actions">
      <form method="get" action="leave_admin.php" class="filters"><input type="hidden" name="company" value="<?= $cid ?>"><input type="hidden" name="tab" value="holidays">
        <select class="input" name="year" aria-label="Year" onchange="this.form.submit()"><?= ui_options(array_combine($years, $years), $year) ?></select></form>
      <?= ui_post_button('leave_admin.php', ['op' => 'holiday_seed', 'company_id' => $cid, 'tab' => 'holidays', 'year' => $year], 'Add PH holidays for ' . $year, 'btn btn--ghost btn--sm',
            'Add the Philippine holidays with fixed or Easter-based dates for ' . $year . '? Check them against the presidential proclamation afterwards.') ?>
      <a class="btn btn--primary btn--sm" href="<?= e($base . 'holidays&edit=new&year=' . $year) ?>">Add holiday</a></div></div>
    <?php if (!$rows): ?><p class="empty">No holidays for <?= $year ?>.</p><?php else: ?>
    <div class="table-wrap"><table class="data"><thead><tr><th scope="col">Date</th><th scope="col">Name</th><th scope="col">Type</th><th scope="col">Applies to</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead><tbody>
    <?php foreach ($rows as $h): $mine = $h['company_id'] !== null || is_super_admin(); ?><tr>
      <td><?= e(fmt_date($h['holiday_date'], 'D, M j')) ?></td><td><?= e($h['name']) ?></td><td><?= e(HOLIDAY_TYPES[$h['holiday_type']] ?? $h['holiday_type']) ?></td>
      <td><?= $h['company_id'] === null ? 'National' : e($h['org_name'] ?? 'Company') ?></td>
      <td class="row-actions"><?php if ($mine): ?><a class="btn btn--ghost btn--sm" href="<?= e($base . 'holidays&edit=' . (int) $h['id'] . '&year=' . $year) ?>">Edit</a>
        <?= ui_post_button('leave_admin.php', ['op' => 'holiday_delete', 'id' => (int) $h['id'], 'company_id' => $cid, 'tab' => 'holidays'], 'Delete', 'btn btn--danger-ghost btn--sm', 'Delete ' . $h['name'] . '?') ?><?php endif; ?></td></tr>
    <?php endforeach; ?></tbody></table></div><?php endif; ?>
    <p class="field__hint">The PH button adds holidays with rule-based dates only. Eid'l Fitr, Eid'l Adha and Chinese New Year change every year; add them from the proclamation.</p>
  </section>
    <?php endif;
endif;
layout_end(['assets/employees.js']);
