<?php
/**
 * Job Description Management — tables from your schema: positions, salary_grades, job_descriptions, jd_acknowledgments.
 * job_descriptions gets a few more columns (database/07_job_descriptions.sql; also added automatically):
 *   qualifications, change_notes, review_remarks, created_by, submitted_by, submitted_at, archived_at, archive_reason.
 *
 * Workflow per position:  draft → for_approval → approved  (→ archived)
 *   - Only a draft can be edited. "New version" copies the latest version into a new draft (version_no + 1).
 *   - Approving a version makes it the current JD; the previous approved version is archived (superseded).
 *   - Nobody approves a version they submitted, except the Administrator.
 *   - Employees in the position acknowledge the current version (jd_acknowledgments).
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/ui.php';
require_once __DIR__ . '/notify.php';

const JD_STATUS = ['draft' => ['Draft', 'muted'], 'for_approval' => ['For approval', 'processing'], 'approved' => ['Approved', 'enrolled'], 'archived' => ['Archived', 'deleted']];

/** Sections of a JD: column => [label, kind (text | list), hint, group]. */
const JD_SECTIONS = [
    'job_purpose'            => ['Job purpose', 'text', 'Why the position exists, in one or two sentences.', 'purpose'],
    'duties'                 => ['Duties and responsibilities', 'list', 'One duty per line, starting with a verb (e.g. "Prepares the daily cash report").', 'duties'],
    'key_result_areas'       => ['Key result areas', 'list', 'The main areas the position is accountable for, one per line.', 'duties'],
    'performance_indicators' => ['Performance indicators', 'list', 'Measurable targets, one per line (e.g. "Cash variance below ₱100 per shift").', 'duties'],
    'qualifications'         => ['Qualifications', 'list', 'Licenses, certifications and other requirements, one per line.', 'qualifications'],
    'education'              => ['Education', 'list', 'Required degree or level, one per line.', 'qualifications'],
    'experience'             => ['Experience', 'list', 'Years and kind of experience, one per line.', 'qualifications'],
    'skills'                 => ['Skills', 'list', 'Technical and practical skills, one per line.', 'qualifications'],
    'competencies'           => ['Competencies', 'list', 'Behaviors expected (e.g. "Customer focus"), one per line.', 'qualifications'],
    'physical_requirements'  => ['Physical requirements', 'list', 'E.g. "Can stand for long periods", "Can lift up to 20 kg".', 'work'],
    'working_conditions'     => ['Working conditions', 'list', 'Place, environment, travel, risks, one per line.', 'work'],
    'supervises'             => ['Supervises', 'list', 'Positions or teams supervised. Leave blank to use the positions that report to this one.', 'position'],
];
const JD_GROUPS = ['position' => 'Position', 'purpose' => 'Job purpose', 'duties' => 'Duties, results and indicators', 'qualifications' => 'Qualifications', 'work' => 'Work environment and schedule'];
/** Needed before a JD can be submitted for approval. */
const JD_REQUIRED = ['job_purpose', 'duties', 'key_result_areas', 'performance_indicators', 'education', 'experience', 'skills', 'competencies'];

/** Adds the extra job_descriptions columns when missing (database/07_job_descriptions.sql does the same). */
function jd_columns(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $have = array_column(db()->query('SHOW COLUMNS FROM job_descriptions')->fetch_all(MYSQLI_ASSOC), 'Field');
        $want = ['qualifications' => 'TEXT NULL AFTER performance_indicators', 'change_notes' => 'TEXT NULL', 'review_remarks' => 'TEXT NULL',
                 'created_by' => 'BIGINT UNSIGNED NULL', 'submitted_by' => 'BIGINT UNSIGNED NULL', 'submitted_at' => 'DATETIME NULL',
                 'archived_at' => 'DATETIME NULL', 'archive_reason' => 'VARCHAR(300) NULL'];
        $add = [];
        foreach ($want as $col => $def) if (!in_array($col, $have, true)) $add[] = "ADD COLUMN $col $def";
        if ($add) db()->query('ALTER TABLE job_descriptions ' . implode(', ', $add));
    } catch (Throwable $e) {
        // shown on the page through the missing-column error; nothing else to do here
    }
}

/** Lines of a list field ("- item", "1. item", "• item" all become "item"). */
function jd_lines(?string $text): array
{
    $out = [];
    foreach (preg_split('/\r\n|\r|\n/', (string) $text) as $l) {
        $l = trim(preg_replace('/^\s*(?:[-*•▪◦]+|\d+[.)])\s*/u', '', $l));
        if ($l !== '') $out[] = $l;
    }
    return $out;
}

/** HTML of a section value. */
function jd_html(string $col, ?string $value): string
{
    if (trim((string) $value) === '') return '<p class="jd-empty">Not specified</p>';
    if (JD_SECTIONS[$col][1] === 'text') return '<p>' . nl2br(e(trim($value))) . '</p>';
    $items = jd_lines($value);
    return count($items) === 1 ? '<p>' . e($items[0]) . '</p>' : '<ul>' . implode('', array_map(fn ($i) => '<li>' . e($i) . '</li>', $items)) . '</ul>';
}

/** Positions of the user's companies with department, reports-to, grade and their current / open JD. */
function jd_positions(?int $companyId = null): array
{
    $where = $companyId ? 'p.company_id = ' . (int) $companyId : company_filter('p.company_id');
    $rows = db()->query("SELECT p.*, ou.name AS dept, rp.title AS reports_to, sg.grade, sg.step, sg.min_salary, sg.max_salary, c.name AS company_name,
               (SELECT COUNT(*) FROM employees e WHERE e.position_id = p.id AND e.deleted_at IS NULL AND e.employment_status IN ('active','on_leave')) AS headcount
        FROM positions p JOIN companies c ON c.id = p.company_id LEFT JOIN org_units ou ON ou.id = p.department_id
        LEFT JOIN positions rp ON rp.id = p.reports_to_position_id LEFT JOIN salary_grades sg ON sg.id = p.salary_grade_id
        WHERE $where ORDER BY p.is_active DESC, ou.name, p.title")->fetch_all(MYSQLI_ASSOC);
    if (!$rows) return [];
    $ids = implode(',', array_map(fn ($r) => (int) $r['id'], $rows));
    $jds = [];
    foreach (db()->query("SELECT id, position_id, version_no, status, approved_at FROM job_descriptions WHERE position_id IN ($ids) ORDER BY version_no")->fetch_all(MYSQLI_ASSOC) as $j) {
        $pid = (int) $j['position_id'];
        if ($j['status'] === 'approved') $jds[$pid]['current'] = $j;
        if (in_array($j['status'], ['draft', 'for_approval'], true)) $jds[$pid]['open'] = $j;
        $jds[$pid]['versions'] = ($jds[$pid]['versions'] ?? 0) + 1;
    }
    foreach ($rows as &$r) {
        $j = $jds[(int) $r['id']] ?? [];
        $r['current'] = $j['current'] ?? null;
        $r['open'] = $j['open'] ?? null;
        $r['versions'] = $j['versions'] ?? 0;
        $r['acks'] = $r['current'] ? (int) db_value('SELECT COUNT(*) FROM jd_acknowledgments a JOIN employees e ON e.id = a.employee_id
                                                     WHERE a.job_description_id = ? AND e.position_id = ? AND e.deleted_at IS NULL', [(int) $r['current']['id'], (int) $r['id']]) : 0;
    }
    return $rows;
}

/** One position (company scope checked) or null. */
function jd_position(int $id): ?array
{
    $r = db_row('SELECT p.*, ou.name AS dept, rp.title AS reports_to, rp.code AS reports_to_code, sg.grade, sg.step, sg.min_salary, sg.max_salary, c.name AS company_name, c.id AS cid
                 FROM positions p JOIN companies c ON c.id = p.company_id LEFT JOIN org_units ou ON ou.id = p.department_id
                 LEFT JOIN positions rp ON rp.id = p.reports_to_position_id LEFT JOIN salary_grades sg ON sg.id = p.salary_grade_id
                 WHERE p.id = ? AND ' . company_filter('p.company_id'), [$id]);
    return $r ?: null;
}

/** One JD version with its position (company scope checked) or null. */
function jd_find(int $id): ?array
{
    jd_columns();
    $j = db_row('SELECT j.*, ua.name AS approved_by_name, uc.name AS created_by_name, us.name AS submitted_by_name
                 FROM job_descriptions j LEFT JOIN users ua ON ua.id = j.approved_by LEFT JOIN users uc ON uc.id = j.created_by
                 LEFT JOIN users us ON us.id = j.submitted_by WHERE j.id = ? AND ' . company_filter('j.company_id'), [$id]);
    if (!$j) return null;
    $j['position'] = jd_position((int) $j['position_id']);
    return $j['position'] ? $j : null;
}

function jd_versions(int $positionId): array
{
    return db_rows('SELECT j.id, j.version_no, j.status, j.approved_at, j.created_at, j.updated_at, j.change_notes, j.archived_at, ua.name AS approved_by_name
                    FROM job_descriptions j LEFT JOIN users ua ON ua.id = j.approved_by WHERE j.position_id = ? ORDER BY j.version_no DESC', [$positionId]);
}

/** The approved (current) JD of a position, or null. */
function jd_current(int $positionId): ?array
{
    $id = db_value("SELECT id FROM job_descriptions WHERE position_id = ? AND status = 'approved' ORDER BY version_no DESC LIMIT 1", [$positionId]);
    return $id ? jd_find((int) $id) : null;
}

/** "Supervises" when the JD leaves it blank: the positions that report to this one. */
function jd_reporting_positions(int $positionId): array
{
    return array_column(db_rows('SELECT title FROM positions WHERE reports_to_position_id = ? AND is_active = 1 ORDER BY title', [$positionId]), 'title');
}

/** Missing required sections (for submitting). */
function jd_missing(array $j): array
{
    $m = [];
    foreach (JD_REQUIRED as $c) if (trim((string) ($j[$c] ?? '')) === '') $m[] = JD_SECTIONS[$c][0];
    return $m;
}

/** Employees in the position with the date they acknowledged JD $jdId (null = not yet). */
function jd_ack_list(int $positionId, int $jdId): array
{
    return db_rows("SELECT e.id, e.employee_no, e.first_name, e.last_name, a.acknowledged_at
                    FROM employees e LEFT JOIN jd_acknowledgments a ON a.employee_id = e.id AND a.job_description_id = ?
                    WHERE e.position_id = ? AND e.deleted_at IS NULL AND e.employment_status IN ('active','on_leave')
                    ORDER BY a.acknowledged_at IS NULL DESC, e.last_name, e.first_name", [$jdId, $positionId]);
}

/** The current JD the employee still has to acknowledge, or null. */
function jd_pending_for_employee(int $employeeId): ?array
{
    $r = db_row("SELECT j.id, j.version_no, p.title FROM employees e JOIN positions p ON p.id = e.position_id
                 JOIN job_descriptions j ON j.position_id = p.id AND j.status = 'approved'
                 LEFT JOIN jd_acknowledgments a ON a.job_description_id = j.id AND a.employee_id = e.id
                 WHERE e.id = ? AND a.id IS NULL ORDER BY j.version_no DESC LIMIT 1", [$employeeId]);
    return $r ?: null;
}

/** Line-by-line comparison: [['same'|'add'|'del', text], …] (longest common subsequence). */
function jd_diff(array $a, array $b): array
{
    $n = count($a); $m = count($b);
    $L = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
    for ($i = $n - 1; $i >= 0; $i--) for ($j = $m - 1; $j >= 0; $j--)
        $L[$i][$j] = $a[$i] === $b[$j] ? $L[$i + 1][$j + 1] + 1 : max($L[$i + 1][$j], $L[$i][$j + 1]);
    $out = []; $i = 0; $j = 0;
    while ($i < $n && $j < $m) {
        if ($a[$i] === $b[$j]) { $out[] = ['same', $a[$i]]; $i++; $j++; }
        elseif ($L[$i + 1][$j] >= $L[$i][$j + 1]) { $out[] = ['del', $a[$i++]]; }
        else { $out[] = ['add', $b[$j++]]; }
    }
    while ($i < $n) $out[] = ['del', $a[$i++]];
    while ($j < $m) $out[] = ['add', $b[$j++]];
    return $out;
}

function jd_chip(string $status): string
{
    [$l, $c] = JD_STATUS[$status] ?? [$status, 'muted'];
    return '<span class="chip chip--' . $c . '">' . e($l) . '</span>';
}

/** Lets employees in the position know a new JD version needs their acknowledgment. */
function jd_notify_position(array $jd): void
{
    $p = $jd['position'];
    foreach (db_rows("SELECT u.id FROM users u JOIN employees e ON e.id = u.employee_id
                      WHERE u.is_active = 1 AND e.position_id = ? AND e.deleted_at IS NULL AND e.employment_status IN ('active','on_leave')", [(int) $p['id']]) as $u) {
        notify_user((int) $u['id'], (int) $jd['company_id'], 'jd_acknowledge', 'Job description: ' . $p['title'] . ' (version ' . (int) $jd['version_no'] . ')',
                    'Your job description was approved. Please read it and acknowledge.', 'job_descriptions.php?mine=1', 'jd_ack:' . (int) $jd['id']);
    }
}
