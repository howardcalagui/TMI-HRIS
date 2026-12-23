<?php
/** Small HTML helpers shared by the module pages. */

function ui_err(array $errors, string $key): string
{
    $id = 'err-' . preg_replace('/[^a-z0-9_-]/i', '-', $key);
    return isset($errors[$key]) ? '<span class="field__error" id="' . e($id) . '">' . e($errors[$key]) . '</span>' : '';
}

function ui_aria(array $errors, string $key): string
{
    $id = 'err-' . preg_replace('/[^a-z0-9_-]/i', '-', $key);
    return isset($errors[$key]) ? ' aria-invalid="true" aria-describedby="' . e($id) . '"' : '';
}

function ui_options(array $map, $selected, string $placeholder = ''): string
{
    $html = $placeholder !== '' ? '<option value="">' . e($placeholder) . '</option>' : '';
    foreach ($map as $value => $label) {
        $html .= '<option value="' . e((string) $value) . '"' . ((string) $selected === (string) $value ? ' selected' : '') . '>' . e((string) $label) . '</option>';
    }
    return $html;
}

/** Page sub-navigation (server-side tabs). $tabs = [key => [label, url, count?]] */
function ui_subnav(array $tabs, string $active): string
{
    $html = '<nav class="subnav" aria-label="Sections">';
    foreach ($tabs as $key => $t) {
        $count = isset($t[2]) && $t[2] ? ' <span class="subnav__count">' . (int) $t[2] . '</span>' : '';
        $html .= '<a href="' . e($t[1]) . '"' . ($key === $active ? ' aria-current="page"' : '') . '>' . e($t[0]) . $count . '</a>';
    }
    return $html . '</nav>';
}

const STATUS_CHIPS = [
    'pending' => 'processing', 'approved' => 'enrolled', 'rejected' => 'consent', 'cancelled' => 'muted',
    'draft' => 'muted', 'for_approval' => 'processing', 'for_signature' => 'processing', 'signed' => 'ready',
    'active' => 'enrolled', 'expiring' => 'consent', 'expired' => 'deleted', 'renewed' => 'muted', 'terminated' => 'deleted',
    'planned' => 'processing', 'ongoing' => 'ready', 'completed' => 'enrolled', 'failed' => 'deleted',
];

function ui_chip(string $status, ?string $label = null): string
{
    $cls = STATUS_CHIPS[$status] ?? 'muted';
    $label ??= ucwords(str_replace('_', ' ', $status));
    return '<span class="chip chip--' . e($cls) . '">' . e($label) . '</span>';
}

function fmt_date(?string $d, string $format = 'M j, Y'): string
{
    return $d ? date($format, strtotime($d)) : '—';
}

function fmt_minutes(int $m): string
{
    $h = intdiv($m, 60);
    $r = $m % 60;
    return ($h ? $h . 'h' : '') . ($h && $r ? ' ' : '') . ($r || !$h ? $r . 'm' : '');
}

/** A POST button in its own small form (delete, approve, ...). */
function ui_post_button(string $action, array $fields, string $label, string $class = 'btn btn--ghost btn--sm', ?string $confirm = null): string
{
    $html = '<form method="post" action="' . e($action) . '" class="inline-form' . ($confirm ? ' js-confirm' : '') . '"'
          . ($confirm ? ' data-confirm="' . e($confirm) . '"' : '') . '>'
          . '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
    foreach ($fields as $k => $v) {
        $html .= '<input type="hidden" name="' . e($k) . '" value="' . e((string) $v) . '">';
    }
    return $html . '<button type="submit" class="' . e($class) . '">' . e($label) . '</button></form>';
}

function post_str(string $key, int $max = 255): string
{
    return limit_text(trim((string) ($_POST[$key] ?? '')), $max);
}

function post_id(string $key): ?int
{
    $v = filter_var($_POST[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    return $v === false || $v === null ? null : (int) $v;
}

function get_id(string $key): ?int
{
    $v = filter_var($_GET[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    return $v === false || $v === null ? null : (int) $v;
}

/** Employees the user may pick (their companies), for selects. */
function employee_options(bool $activeOnly = true): array
{
    $sql = "SELECT id, CONCAT(last_name, ', ', first_name, ' (', employee_no, ')') AS name FROM employees
            WHERE deleted_at IS NULL" . ($activeOnly ? " AND employment_status IN ('active','on_leave')" : '') .
           ' AND ' . company_filter('company_id') . ' ORDER BY last_name, first_name';
    $out = [];
    foreach (db()->query($sql)->fetch_all(MYSQLI_ASSOC) as $r) $out[(int) $r['id']] = $r['name'];
    return $out;
}

/** Employee row if the user may see it (company scope), else null. */
function find_employee_basic(int $id): ?array
{
    $stmt = db()->prepare('SELECT e.*, CONCAT(e.first_name, " ", e.last_name) AS full_name FROM employees e
                           WHERE e.id = ? AND e.deleted_at IS NULL AND ' . company_filter('e.company_id'));
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}
