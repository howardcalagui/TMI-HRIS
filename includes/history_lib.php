<?php
/**
 * Employee job history (table employee_movements): one dated entry for every change of a person's job.
 *   hired · regularized · promotion · demotion · transfer · salary_adjustment · status_change · contract_renewal · separated
 * Recorded automatically by: registration (hired), employee record edits (job_history_from_change), approved salary adjustments,
 * approved regularization, contracts, and completed separations. Shown as a timeline on the profile (employee_profile.php?tab=history).
 */

require_once __DIR__ . '/db.php';

const MOVEMENT_LABELS = ['hired' => 'Hired', 'regularized' => 'Regularized', 'promotion' => 'Promoted', 'demotion' => 'Demoted', 'transfer' => 'Transferred',
                         'salary_adjustment' => 'Salary adjusted', 'status_change' => 'Status changed', 'contract_renewal' => 'Contract renewed', 'separated' => 'Separated'];

function job_history_record(int $companyId, int $employeeId, string $type, string $date, array $from, array $to, ?string $reason, ?int $userId, ?string $doc = null): void
{
    if (!isset(MOVEMENT_LABELS[$type])) return;
    db_exec('INSERT INTO employee_movements (company_id, employee_id, movement_type, effective_date, from_values, to_values, reason, supporting_doc_path, approved_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$companyId, $employeeId, $type, $date, $from ? json_encode($from) : null, $to ? json_encode($to) : null, $reason, $doc, $userId]);
}

/**
 * Records the movements implied by an edit of the employee record. $old / $new hold only the changed columns.
 * Position: promotion / demotion by salary grade (higher / lower minimum salary), otherwise transfer.
 */
function job_history_from_change(array $employee, array $old, array $new, ?int $userId, ?string $date = null, ?string $reason = null): int
{
    $cid = (int) $employee['company_id']; $eid = (int) $employee['id'];
    $date ??= date('Y-m-d');
    $n = 0;
    if (array_key_exists('position_id', $new)) {
        $g = fn ($pid) => $pid ? db_value('SELECT sg.min_salary FROM positions p LEFT JOIN salary_grades sg ON sg.id = p.salary_grade_id WHERE p.id = ?', [(int) $pid]) : null;
        $a = $g($old['position_id'] ?? null); $b = $g($new['position_id']);
        $type = ($a !== null && $b !== null && (float) $b > (float) $a) ? 'promotion' : (($a !== null && $b !== null && (float) $b < (float) $a) ? 'demotion' : 'transfer');
        job_history_record($cid, $eid, $type, $date, ['position_id' => $old['position_id'] ?? null], ['position_id' => $new['position_id']], $reason ?? 'Position changed in the employee record', $userId);
        $n++;
    }
    $moveKeys = array_intersect(array_keys($new), ['org_unit_id', 'branch_id', 'supervisor_id', 'work_location_id']);
    if ($moveKeys) {
        job_history_record($cid, $eid, 'transfer', $date, array_intersect_key($old, array_flip($moveKeys)), array_intersect_key($new, array_flip($moveKeys)), $reason ?? 'Assignment changed in the employee record', $userId);
        $n++;
    }
    if (array_key_exists('employment_type', $new)) {
        $type = ($old['employment_type'] ?? '') === 'probationary' && $new['employment_type'] === 'regular' ? 'regularized' : 'status_change';
        job_history_record($cid, $eid, $type, $date, ['employment_type' => $old['employment_type'] ?? null], ['employment_type' => $new['employment_type']], $reason ?? 'Employment type changed', $userId);
        $n++;
    }
    if (array_key_exists('employment_status', $new) && $new['employment_status'] !== 'separated') {
        job_history_record($cid, $eid, 'status_change', $date, ['employment_status' => $old['employment_status'] ?? null], ['employment_status' => $new['employment_status']], $reason ?? 'Employment status changed', $userId);
        $n++;
    }
    return $n;
}

/** Readable names for ids in movement values. */
function job_history_describe(?string $json): array
{
    $a = json_decode((string) $json, true);
    if (!is_array($a)) return [];
    $out = [];
    foreach ($a as $k => $v) {
        if ($v === null || $v === '' || is_array($v)) continue;
        $label = match ($k) {
            'position_id' => ['Position', db_value('SELECT title FROM positions WHERE id = ?', [(int) $v])],
            'org_unit_id' => ['Department', db_value('SELECT name FROM org_units WHERE id = ?', [(int) $v])],
            'branch_id' => ['Branch', db_value('SELECT name FROM org_units WHERE id = ?', [(int) $v])],
            'work_location_id' => ['Work location', db_value('SELECT name FROM work_locations WHERE id = ?', [(int) $v])],
            'supervisor_id' => ['Supervisor', db_value("SELECT CONCAT(first_name, ' ', last_name) FROM employees WHERE id = ?", [(int) $v])],
            'salary' => ['Salary', '₱' . number_format((float) $v, 2)],
            default => [ucwords(str_replace('_', ' ', (string) $k)), ucwords(str_replace('_', ' ', (string) $v))],
        };
        if ($label[1] !== null) $out[$label[0]] = (string) $label[1];
    }
    return $out;
}

/** Timeline rows, newest first: date, type, label, sentence, from / to (readable), reason, by, document. */
function job_history_timeline(int $employeeId): array
{
    $rows = [];
    foreach (db_rows('SELECT m.*, u.name AS by_name FROM employee_movements m LEFT JOIN users u ON u.id = m.approved_by WHERE m.employee_id = ? ORDER BY m.effective_date DESC, m.id DESC', [$employeeId]) as $m) {
        $from = job_history_describe($m['from_values']); $to = job_history_describe($m['to_values']);
        $what = MOVEMENT_LABELS[$m['movement_type']] ?? ucfirst($m['movement_type']);
        $sentence = match ($m['movement_type']) {
            'hired' => 'Hired' . (isset($to['Position']) ? ' as ' . $to['Position'] : '') . (isset($to['Department']) ? ' · ' . $to['Department'] : ''),
            'promotion', 'demotion', 'transfer' => $what . (isset($to['Position']) ? ' to ' . $to['Position'] : (isset($to['Department']) ? ' to ' . $to['Department'] : '')),
            'salary_adjustment' => 'Salary adjusted' . (isset($from['Salary'], $to['Salary']) ? ' from ' . $from['Salary'] . ' to ' . $to['Salary'] : ''),
            'regularized' => 'Regularized',
            'separated' => 'Separated' . (isset($to['Separation Type']) ? ' (' . strtolower($to['Separation Type']) . ')' : ''),
            default => $what,
        };
        $rows[] = ['date' => $m['effective_date'], 'type' => $m['movement_type'], 'label' => $what, 'sentence' => $sentence, 'from' => $from, 'to' => $to,
                   'reason' => (string) $m['reason'], 'by' => (string) $m['by_name'], 'doc' => $m['supporting_doc_path'], 'id' => (int) $m['id']];
    }
    return $rows;
}
