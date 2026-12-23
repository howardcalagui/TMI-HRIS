<?php
/**
 * Per-user interface preferences, saved to the user's profile (users.ui_layout, users.ui_palette) so they follow the person
 * to every device:
 *   layout   sidebar (vertical menu on the left) | tabs (horizontal menu on top; phones and tablets keep the slide-in menu)
 *   palette  one of UI_PALETTES (colours of the menu, buttons, links and highlights); '' = the browser's accent setting
 * Applied on the <html> element by layout_start(): data-layout, data-palette (CSS in assets/theme.css).
 */

require_once __DIR__ . '/db.php';

const UI_LAYOUTS = ['sidebar' => ['Sidebar', 'Vertical menu on the left'], 'tabs' => ['Top Tabs', 'Horizontal tabs on top']];
/** key => [label, five swatch colours shown on the card: menu dark, menu, accent strong, accent, accent light] */
const UI_PALETTES = [
    'navy'    => ['Navy Blue',     ['#0b1530', '#12224a', '#1d4ed8', '#2563eb', '#60a5fa']],
    'purple'  => ['Royal Purple',  ['#2e1065', '#4c1d95', '#6d28d9', '#7c3aed', '#a78bfa']],
    'forest'  => ['Forest Green',  ['#052e16', '#14532d', '#166534', '#15803d', '#4ade80']],
    'sunset'  => ['Sunset Orange', ['#431407', '#7c2d12', '#c2410c', '#ea580c', '#fb923c']],
    'crimson' => ['Crimson Red',   ['#450a0a', '#7f1d1d', '#b91c1c', '#dc2626', '#f87171']],
    'slate'   => ['Slate Dark',    ['#0f172a', '#1e293b', '#334155', '#475569', '#94a3b8']],
    'teal'    => ['Ocean Teal',    ['#042f2e', '#134e4a', '#0f766e', '#0d9488', '#2dd4bf']],
    'rose'    => ['Rose Pink',     ['#500724', '#831843', '#be185d', '#db2777', '#f472b6']],
];

function ui_prefs_schema(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $have = array_column(db()->query('SHOW COLUMNS FROM users')->fetch_all(MYSQLI_ASSOC), 'Field');
        if (!in_array('ui_layout', $have, true)) db()->query("ALTER TABLE users ADD COLUMN ui_layout VARCHAR(10) NOT NULL DEFAULT 'sidebar', ADD COLUMN ui_palette VARCHAR(20) NOT NULL DEFAULT ''");
    } catch (Throwable $e) {
        error_log('ui_prefs_schema: ' . $e->getMessage());
    }
}

/** ['layout' => 'sidebar'|'tabs', 'palette' => key|''] for a user; safe defaults on any problem. */
function ui_prefs(int $userId): array
{
    ui_prefs_schema();
    $r = null;
    try { $r = db_row('SELECT ui_layout, ui_palette FROM users WHERE id = ?', [$userId]); } catch (Throwable $e) { error_log('ui_prefs: ' . $e->getMessage()); }
    $layout = isset(UI_LAYOUTS[$r['ui_layout'] ?? '']) ? $r['ui_layout'] : 'sidebar';
    $palette = isset(UI_PALETTES[$r['ui_palette'] ?? '']) ? $r['ui_palette'] : '';
    return ['layout' => $layout, 'palette' => $palette];
}

/** Saves one or both preferences (unknown values are ignored). Returns the saved preferences. */
function ui_prefs_save(int $userId, ?string $layout, ?string $palette): array
{
    ui_prefs_schema();
    if ($layout !== null && isset(UI_LAYOUTS[$layout])) db_exec('UPDATE users SET ui_layout = ? WHERE id = ?', [$layout, $userId]);
    if ($palette !== null && ($palette === '' || isset(UI_PALETTES[$palette]))) db_exec('UPDATE users SET ui_palette = ? WHERE id = ?', [$palette, $userId]);
    return ui_prefs($userId);
}
