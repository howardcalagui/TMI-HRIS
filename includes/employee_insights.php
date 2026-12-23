<?php
/**
 * employee_insights.php — Employees → Summary and Dashboard tabs (register_employee.php?tab=summary|dashboard), Dec 21, 2026.
 *
 *  Summary: headcount tables by Branch × Status, Branch × Employment type, Position × Branch and Employment type × Status,
 *           with totals; every number links to the matching employee list. CSV export (recorded in the audit trail), print.
 *  Dashboard: tiles (current, active, on leave, inactive, separated, new hires this month, regular, probationary,
 *           face enrolled) and charts (branch by type, type, status, top positions, hires and separations per month),
 *           probation ending in the next 30 days, newest hires. Click a bar or slice to open the matching list.
 *
 * Read-only. Scope: the companies the signed-in user may view (company_filter), employees not deleted.
 * Both tabs follow the Branch filter of the list (active branches only).
 */
declare(strict_types=1);

/** Counts grouped by branch, employment type, position and status (one query; pivoted in PHP). */
function ei_counts(string $branch): array
{
    $where = 'e.deleted_at IS NULL AND ' . company_filter('e.company_id');
    $params = [];
    if ($branch === 'none') $where .= ' AND e.branch_id IS NULL';
    elseif ($branch !== '') { $where .= ' AND e.branch_id = ?'; $params[] = (int) $branch; }
    return db_rows("SELECT COALESCE(b.id, 0) AS bid, COALESCE(b.name, 'No branch') AS bname, e.employment_type AS etype,
                           COALESCE(p.id, 0) AS pid, COALESCE(p.title, 'No position') AS ptitle, e.employment_status AS status, COUNT(*) AS n
                    FROM employees e LEFT JOIN org_units b ON b.id = e.branch_id LEFT JOIN positions p ON p.id = e.position_id
                    WHERE $where GROUP BY bid, bname, etype, pid, ptitle, status", $params);
}

/**
 * Pivot: $rowKey / $colKey pick fields of each count row. Returns [rows => [key => [label, cells => [col => n], total]],
 * cols => [key => label], colTotals, total], rows sorted by total (largest first) unless $sortByLabel.
 */
function ei_pivot(array $counts, callable $row, callable $col, array $colOrder = [], bool $sortByLabel = false): array
{
    $rows = []; $cols = $colOrder; $colTotals = []; $total = 0;
    foreach ($counts as $c) {
        [$rk, $rl] = $row($c); [$ck, $cl] = $col($c);
        $n = (int) $c['n'];
        $rows[$rk] ??= ['label' => $rl, 'cells' => [], 'total' => 0];
        $rows[$rk]['cells'][$ck] = ($rows[$rk]['cells'][$ck] ?? 0) + $n;
        $rows[$rk]['total'] += $n;
        if (!isset($cols[$ck])) $cols[$ck] = $cl;
        $colTotals[$ck] = ($colTotals[$ck] ?? 0) + $n;
        $total += $n;
    }
    uasort($rows, $sortByLabel ? fn ($a, $b) => strcasecmp($a['label'], $b['label']) : fn ($a, $b) => [$b['total'], $a['label']] <=> [$a['total'], $b['label']]);
    // keep only the columns that have employees, in the given order
    $cols = array_filter($cols, fn ($k) => !empty($colTotals[$k]), ARRAY_FILTER_USE_KEY);
    return ['rows' => $rows, 'cols' => $cols, 'colTotals' => $colTotals, 'total' => $total];
}

/** The four summary tables. */
function ei_summary(array $counts): array
{
    $statuses = EMPLOYMENT_STATUSES;
    $types = employment_type_names();
    $branchRow = fn ($c) => [(string) $c['bid'], $c['bname']];
    $statusCol = fn ($c) => [$c['status'], $statuses[$c['status']] ?? ucfirst((string) $c['status'])];
    $typeKey   = fn ($c) => [$c['etype'], $types[$c['etype']] ?? ucfirst(str_replace('_', ' ', (string) $c['etype']))];
    $branchCols = [];
    foreach ($counts as $c) $branchCols[(string) $c['bid']] = $c['bname'];
    uasort($branchCols, fn ($a, $b) => $a === 'No branch' ? 1 : ($b === 'No branch' ? -1 : strcasecmp($a, $b)));
    $current = array_values(array_filter($counts, fn ($c) => in_array($c['status'], ['active', 'on_leave'], true)));
    return [   // [title, row dimension, column dimension, pivot, note]
        'branch_status'   => ['By branch and status', 'branch', 'status', ei_pivot($counts, $branchRow, $statusCol, $statuses, true), 'All employee records'],
        'branch_type'     => ['By branch and employment type', 'branch', 'type', ei_pivot($current, $branchRow, $typeKey, [], true), 'Current employees (active and on leave)'],
        'position_branch' => ['By position and branch', 'position', 'branch', ei_pivot($current, fn ($c) => [(string) $c['pid'], $c['ptitle']], $branchRow, $branchCols), 'Current employees (active and on leave)'],
        'type_status'     => ['By employment type and status', 'type', 'status', ei_pivot($counts, $typeKey, $statusCol, $statuses), 'All employee records'],
    ];
}

/** List-tab filter for one dimension value (branch 0 = no branch, position 0 = no position). */
function ei_filter(string $dim, string $key): array
{
    return match ($dim) {
        'branch'   => ['branch' => $key === '0' ? 'none' : $key],
        'position' => ['position' => $key === '0' ? 'none' : $key],
        'type'     => ['type' => $key],
        'status'   => ['status' => $key],
        default    => [],
    };
}

/** Data for the dashboard tab. */
function ei_dashboard(string $branch, array $counts): array
{
    $current = ['active', 'on_leave'];
    $types = employment_type_names();
    $k = ['current' => 0, 'active' => 0, 'on_leave' => 0, 'inactive' => 0, 'separated' => 0, 'regular' => 0, 'probationary' => 0];
    $byBranchType = []; $byType = []; $byStatus = []; $byPos = [];
    foreach ($counts as $c) {
        $n = (int) $c['n'];
        $k[$c['status']] = ($k[$c['status']] ?? 0) + $n;
        $byStatus[$c['status']] = ($byStatus[$c['status']] ?? 0) + $n;
        if (!in_array($c['status'], $current, true)) continue;
        $k['current'] += $n;
        if ($c['etype'] === 'regular') $k['regular'] += $n;
        if ($c['etype'] === 'probationary') $k['probationary'] += $n;
        $byBranchType[(string) $c['bid']]['label'] = $c['bname'];
        $byBranchType[(string) $c['bid']]['types'][$c['etype']] = ($byBranchType[(string) $c['bid']]['types'][$c['etype']] ?? 0) + $n;
        $byType[$c['etype']] = ($byType[$c['etype']] ?? 0) + $n;
        $byPos[(string) $c['pid']] ??= ['label' => $c['ptitle'], 'n' => 0];
        $byPos[(string) $c['pid']]['n'] += $n;
    }
    uasort($byPos, fn ($a, $b) => $b['n'] <=> $a['n']);
    uasort($byBranchType, fn ($a, $b) => array_sum($b['types']) <=> array_sum($a['types']));

    $where = 'e.deleted_at IS NULL AND ' . company_filter('e.company_id');
    $params = [];
    if ($branch === 'none') $where .= ' AND e.branch_id IS NULL';
    elseif ($branch !== '') { $where .= ' AND e.branch_id = ?'; $params[] = (int) $branch; }

    // hires and separations, last 12 months
    $start = date('Y-m-01', strtotime('-11 months'));
    $months = [];
    for ($i = 0; $i < 12; $i++) { $m = date('Y-m', strtotime("$start +$i months")); $months[$m] = ['label' => date('M Y', strtotime($m . '-01')), 'hires' => 0, 'separations' => 0]; }
    foreach (db_rows("SELECT DATE_FORMAT(e.date_hired, '%Y-%m') AS m, COUNT(*) AS n FROM employees e WHERE $where AND e.date_hired >= ? GROUP BY m", array_merge($params, [$start])) as $r)
        if (isset($months[$r['m']])) $months[$r['m']]['hires'] = (int) $r['n'];
    foreach (db_rows("SELECT DATE_FORMAT(e.separation_date, '%Y-%m') AS m, COUNT(*) AS n FROM employees e WHERE $where AND e.separation_date >= ? GROUP BY m", array_merge($params, [$start])) as $r)
        if (isset($months[$r['m']])) $months[$r['m']]['separations'] = (int) $r['n'];

    $k['new_month'] = (int) db_value("SELECT COUNT(*) FROM employees e WHERE $where AND e.date_hired >= ?", array_merge($params, [date('Y-m-01')]));
    $k['enrolled'] = (int) db_value("SELECT COUNT(*) FROM employees e WHERE $where AND e.employment_status IN ('active','on_leave')
                                      AND EXISTS (SELECT 1 FROM face_templates t WHERE t.employee_id = e.id AND t.is_active = 1)", $params);
    $probation = db_rows("SELECT e.id, e.first_name, e.last_name, e.employee_no, e.probation_end_date, p.title AS position, b.name AS branch
                          FROM employees e LEFT JOIN positions p ON p.id = e.position_id LEFT JOIN org_units b ON b.id = e.branch_id
                          WHERE $where AND e.employment_status IN ('active','on_leave') AND e.employment_type = 'probationary'
                            AND e.probation_end_date BETWEEN CURDATE() AND CURDATE() + INTERVAL 30 DAY ORDER BY e.probation_end_date LIMIT 10", $params);
    $recent = db_rows("SELECT e.id, e.first_name, e.last_name, e.employee_no, e.date_hired, e.employment_type, p.title AS position, b.name AS branch
                       FROM employees e LEFT JOIN positions p ON p.id = e.position_id LEFT JOIN org_units b ON b.id = e.branch_id
                       WHERE $where AND e.date_hired IS NOT NULL ORDER BY e.date_hired DESC, e.id DESC LIMIT 6", $params);

    $typeLabel = fn ($t) => $types[$t] ?? ucfirst(str_replace('_', ' ', (string) $t));
    $allTypes = array_keys($byType);
    return [
        'kpi' => $k, 'probation' => $probation, 'recent' => $recent, 'typeLabel' => $typeLabel,
        'chart' => [
            'branches' => array_map(fn ($id, $b) => ['key' => (string) $id, 'label' => $b['label']], array_keys($byBranchType), $byBranchType),
            'branchTypes' => array_map(fn ($t) => ['key' => $t, 'label' => $typeLabel($t), 'data' => array_map(fn ($b) => (int) ($b['types'][$t] ?? 0), array_values($byBranchType))], $allTypes),
            'types' => array_map(fn ($t, $n) => ['key' => $t, 'label' => $typeLabel($t), 'n' => $n], array_keys($byType), $byType),
            'statuses' => array_values(array_map(fn ($s) => ['key' => $s, 'label' => EMPLOYMENT_STATUSES[$s] ?? $s, 'n' => (int) ($byStatus[$s] ?? 0)], array_keys(array_filter(EMPLOYMENT_STATUSES, fn ($l, $s) => !empty($byStatus[$s]), ARRAY_FILTER_USE_BOTH)))),
            'positions' => array_slice(array_map(fn ($id, $p) => ['key' => (string) $id, 'label' => $p['label'], 'n' => $p['n']], array_keys($byPos), $byPos), 0, 10),
            'months' => array_values($months),
        ],
    ];
}

/** Tabs under Employees: List · Summary · Dashboard (the Branch filter is kept when switching). */
function emp_tabs_nav(string $active, string $branch): void
{
    $b = $branch !== '' ? ['branch' => $branch] : [];
    $tabs = ['list' => ['Employee list', []], 'summary' => ['Summary report', ['tab' => 'summary']], 'dashboard' => ['Dashboard', ['tab' => 'dashboard']]];
    echo '<nav class="subnav emp-tabs" aria-label="Employees">';
    foreach ($tabs as $k => [$label, $qp]) {
        $href = 'register_employee.php' . (($qp + $b) ? '?' . http_build_query($qp + $b) : '');
        echo '<a href="' . e($href) . '"' . ($k === $active ? ' aria-current="page"' : '') . '>' . e($label) . '</a>';
    }
    echo '</nav>';
}

