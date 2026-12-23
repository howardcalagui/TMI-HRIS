<?php
/**
 * Employee master file: the shared profile header and tabs, plus family, bank and photo data.
 *   Overview (register_employee.php?action=view) · Family & dependents · Government IDs (employee_ids.php)
 *   · Banking · Photos (employee_profile.php)
 * Tables from your schema: employees (photo_path, id_photo_path), employee_family_members, employee_bank_accounts,
 * employee_government_ids. Bank account numbers are encrypted (includes/crypto.php).
 */

require_once __DIR__ . '/crypto.php';

const FAMILY_RELATIONSHIPS = ['spouse' => 'Spouse', 'child' => 'Child', 'parent' => 'Parent', 'sibling' => 'Sibling', 'other' => 'Other'];
const BANK_STATUSES = ['active' => 'Active', 'pending' => 'Pending', 'closed' => 'Closed'];
const PH_BANKS = ['BDO Unibank', 'Bank of the Philippine Islands (BPI)', 'Metrobank', 'Land Bank of the Philippines', 'Philippine National Bank (PNB)',
                  'Security Bank', 'UnionBank', 'China Bank', 'RCBC', 'EastWest Bank', 'Development Bank of the Philippines (DBP)', 'PSBank',
                  'AUB', 'Maybank', 'GCash', 'Maya'];

/** Whole years between birth date and today (or $at). */
function employee_age(?string $birth, ?string $at = null): ?int
{
    if (!$birth) return null;
    try { return (new DateTime($birth))->diff(new DateTime($at ?? 'today'))->y; } catch (Throwable $e) { return null; }
}

/** Employee with company, position, department, branch and supervisor names (company scope checked), or null. */
function profile_load(int $id): ?array
{
    $stmt = db()->prepare("SELECT e.*, CONCAT(e.first_name, ' ', e.last_name) AS full_name, c.name AS company_name, p.title AS position,
                                  ou.name AS dept, br.name AS branch, CONCAT(s.first_name, ' ', s.last_name) AS supervisor
                           FROM employees e JOIN companies c ON c.id = e.company_id LEFT JOIN positions p ON p.id = e.position_id
                           LEFT JOIN org_units ou ON ou.id = e.org_unit_id LEFT JOIN org_units br ON br.id = e.branch_id
                           LEFT JOIN employees s ON s.id = e.supervisor_id
                           WHERE e.id = ? AND e.deleted_at IS NULL AND " . company_filter('e.company_id'));
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $r = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$r) return null;
    $r['age'] = employee_age($r['birth_date']);
    return $r;
}

function profile_family(int $empId): array
{
    return db()->query("SELECT * FROM employee_family_members WHERE employee_id = $empId
                        ORDER BY is_emergency_contact DESC, FIELD(relationship, 'spouse', 'child', 'parent', 'sibling', 'other'), birth_date, full_name")->fetch_all(MYSQLI_ASSOC);
}

function profile_banks(int $empId): array
{
    $rows = db()->query("SELECT * FROM employee_bank_accounts WHERE employee_id = $empId ORDER BY is_payroll DESC, FIELD(status, 'active', 'pending', 'closed'), id DESC")->fetch_all(MYSQLI_ASSOC);
    foreach ($rows as &$r) $r['account_number'] = dec_value($r['account_number']);
    return $rows;
}

/** Counts for the tab badges. */
function profile_counts(int $empId): array
{
    $one = fn (string $sql) => (int) db()->query($sql)->fetch_row()[0];
    return [
        'family' => $one("SELECT COUNT(*) FROM employee_family_members WHERE employee_id = $empId"),
        'ids'    => $one("SELECT COUNT(*) FROM employee_government_ids WHERE employee_id = $empId"),
        'bank'   => $one("SELECT COUNT(*) FROM employee_bank_accounts WHERE employee_id = $empId AND status <> 'closed'"),
        'photos' => 0,
    ];
}

/** <img> or initial for an employee photo. $kind: profile | id */
function employee_photo_html(array $emp, string $class, string $kind = 'profile'): string
{
    $col = $kind === 'id' ? 'id_photo_path' : 'photo_path';
    if (!empty($emp[$col])) {
        $v = substr(md5((string) $emp[$col]), 0, 8);
        // A missing file falls back to the initial (same look as when there is no photo)
        $ini = json_encode(initial_letter($emp['first_name']), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
        return '<img class="' . e($class) . '" src="private_file.php?photo=' . (int) $emp['id'] . ($kind === 'id' ? '&amp;kind=id' : '') . '&amp;v=' . $v . '" alt="' . e(($kind === 'id' ? 'ID picture of ' : 'Photo of ') . $emp['first_name']) . '"'
             . ' onerror="var s=document.createElement(\'span\');s.className=this.className;s.textContent=' . e($ini) . ';this.replaceWith(s)">';
    }
    return '<span class="' . e($class) . '" aria-hidden="true">' . e(initial_letter($emp['first_name'])) . '</span>';
}

/** The header and tab bar shown on every page of an employee's master file. */
function profile_header(array $emp, string $active): void
{
    $id = (int) $emp['id'];
    $counts = profile_counts($id);
    $missing = (!$emp['photo_path'] ? 1 : 0) + (!$emp['id_photo_path'] ? 1 : 0);
    $tabs = ['overview' => ['Overview', 'register_employee.php?action=view&id=' . $id, 'user', null]];
    if (user_can('documents.manage') || user_can('reports.all')) $tabs['documents'] = ['Documents', 'documents.php?employee=' . $id, 'file-text', null];
    $tabs['history'] = ['Job history', 'employee_profile.php?id=' . $id . '&tab=history', 'history', null];
    $tabs['family'] = ['Family & dependents', 'employee_profile.php?id=' . $id . '&tab=family', 'heart', $counts['family']];
    if (user_can('documents.manage')) $tabs['ids'] = ['Government IDs', 'employee_ids.php?employee=' . $id, 'id-card', $counts['ids']];
    $tabs['bank'] = ['Banking', 'employee_profile.php?id=' . $id . '&tab=bank', 'landmark', $counts['bank']];
    if (user_can('benefits.manage')) $tabs['benefits'] = ['Benefits', 'benefits.php?employee=' . $id, 'heart', null];
    if (user_can('assets.manage')) $tabs['property'] = ['Property', 'property.php?employee=' . $id, 'key', null];
    $tabs['photos'] = ['Photos', 'employee_profile.php?id=' . $id . '&tab=photos', 'image', $missing ? '!' : null];
    $status = $emp['employment_status'];
    ?>
    <section class="panel profile-head">
      <?= employee_photo_html($emp, 'profile-head__photo') ?>
      <div class="profile-head__main">
        <p class="crumbs"><a href="register_employee.php">Employees</a> / Master file</p>
        <h1><?= e(trim($emp['first_name'] . ' ' . ($emp['middle_name'] ? $emp['middle_name'][0] . '. ' : '') . $emp['last_name'] . ' ' . ($emp['suffix'] ?? ''))) ?></h1>
        <p><?= e(implode(' · ', array_filter([$emp['position'] ?? null, $emp['dept'] ?? null, $emp['branch'] ?? null]))) ?: 'No position yet' ?></p>
        <div class="profile-head__chips">
          <span class="chip chip--muted mono"><?= e($emp['employee_no']) ?></span>
          <span class="chip chip--st-<?= e($status) ?>"><?= e(ucwords(str_replace('_', ' ', $status))) ?></span>
          <span class="chip chip--muted"><?= e(ucwords(str_replace('_', ' ', $emp['employment_type']))) ?></span>
          <?php if ($emp['age'] !== null && $emp['age'] >= 60):
              $svc = $emp['date_hired'] ? (time() - strtotime($emp['date_hired'])) / 31557600 : 0; ?>
            <span class="chip chip--consent" title="60 years old and over (RA 9994)">Senior citizen</span>
            <?php if ($emp['age'] >= 65): ?><span class="chip chip--deleted" title="RA 7641">Compulsory retirement age</span>
            <?php elseif ($svc >= 5): ?><span class="chip chip--processing" title="60+ with at least 5 years of service (RA 7641)">Optional retirement eligible</span><?php endif; ?>
          <?php endif; ?>
          <?php if (!empty($emp['preferred_name'])): ?><span class="chip chip--ready">“<?= e($emp['preferred_name']) ?>”</span><?php endif; ?>
        </div>
      </div>
      <dl class="profile-head__facts">
        <div><dt><span>Age</span></dt><dd><strong><?= $emp['age'] !== null ? (int) $emp['age'] . ' yrs' : '—' ?></strong></dd></div>
        <div><dt><span>Date hired</span></dt><dd><strong><?= e(fmt_date($emp['date_hired'])) ?></strong></dd></div>
        <div><dt><span>Mobile</span></dt><dd><strong><?= e($emp['mobile_no'] ?: '—') ?></strong></dd></div>
        <div><dt><span>Supervisor</span></dt><dd><strong><?= e($emp['supervisor'] ?: '—') ?></strong></dd></div>
      </dl>
    </section>
    <nav class="profile-tabs" aria-label="Master file">
      <?php foreach ($tabs as $k => [$label, $href, $ic, $count]): ?>
        <a href="<?= e($href) ?>"<?= $k === $active ? ' aria-current="page"' : '' ?>><?= icon($ic) ?><?= e($label) ?><?= $count !== null && $count !== 0 ? '<span class="count">' . e((string) $count) . '</span>' : '' ?></a>
      <?php endforeach; ?>
    </nav>
    <?php
}
