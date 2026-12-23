<?php
/**
 * Top-bar account menu (like a social-media account menu), for every signed-in user:
 *   ⋮⋮⋮ Apps       every module this person may open (from the same menu as the sidebar: access level + edition), with search
 *   🔔 Notifications
 *   (avatar)      profile card (photo / initial, name, access level, department) · the companies they can view
 *                 Settings & privacy ›  · Help & support ›  · Report a problem (Ctrl+B) · Display & accessibility ›  · Log out
 * The sub-menus slide in with a Back arrow; Esc closes; Ctrl+B opens Report a problem; Ctrl+K opens Apps.
 * Display & accessibility changes the same settings as Settings (dark mode, compact, text size: this browser;
 * layout: the profile). Phones: the panels open full width.
 */

function account_menu_apps(array $menu): array
{
    $apps = [];
    foreach ($menu as $it) {
        if ($it[0] === 'link') $apps[] = ['label' => $it[3], 'href' => $it[2], 'icon' => $it[4] ?: 'grid', 'group' => ''];
        elseif (!empty($it[4])) foreach ($it[4] as [$k, $h, $l]) $apps[] = ['label' => $l, 'href' => $h, 'icon' => $it[3] ?: 'grid', 'group' => $it[2]];
    }
    return $apps;
}

function render_account_menu(array $user, ?array $company, array $menu, int $unread): void
{
    require_once __DIR__ . '/access_lib.php';
    require_once __DIR__ . '/brand.php';
    $levels = role_labels();
    $role = role_label([primary_role($user['roles'] ?? [])]);
    $emp = !empty($user['employee_id']) ? db_row('SELECT e.id, e.photo_path, e.first_name, e.last_name, ou.name AS dept, p.title AS position FROM employees e
                                                   LEFT JOIN org_units ou ON ou.id = e.org_unit_id LEFT JOIN positions p ON p.id = e.position_id WHERE e.id = ?', [(int) $user['employee_id']]) : null;
    $name = $emp ? trim($emp['first_name'] . ' ' . $emp['last_name']) : (string) $user['name'];
    $photo = $emp && $emp['photo_path'] ? 'private_file.php?photo=' . (int) $emp['id'] : null;
    $coIds = array_values(array_map('intval', $user['companies'] ?? []));
    $phList = $coIds ? db_in(count($coIds)) : '';              // ?, ?, … placeholders; the ids are bound
    $companies = $coIds ? db_rows("SELECT id, name FROM companies WHERE id IN ($phList) ORDER BY name", $coIds) : [];
    $apps = account_menu_apps($menu);
    $csrf = e(csrf_token());
    $tickets = user_can('tickets.manage') || app_module_allowed('hr_tickets.php');
    $avatar = fn (string $cls) => $photo ? '<img class="' . $cls . ' acct-photo" src="' . e($photo) . '" alt="">' : '<span class="' . $cls . '" aria-hidden="true">' . e(initial_letter($name)) . '</span>';
    ?>
    <div class="acct-bar">
      <button type="button" class="topbar__btn" id="appsBtn" aria-label="Apps" aria-haspopup="true" aria-expanded="false" aria-controls="appsPanel" title="Apps (Ctrl+K)" data-no-icon><?= icon('layout-grid') ?></button>
      <a class="topbar__btn" href="notifications.php" aria-label="Notifications<?= $unread ? ", $unread new" : '' ?>" title="Notifications"><?= icon('bell') ?><?php if ($unread): ?><span class="topbar__dot"><?= $unread > 99 ? '99+' : $unread ?></span><?php endif; ?></a>
      <button type="button" class="acct-me" id="acctBtn" aria-label="Your account: <?= e($name) ?>" aria-haspopup="true" aria-expanded="false" aria-controls="acctPanel" data-no-icon>
        <?= $avatar('avatar avatar--sm') ?><span class="acct-me__chev" aria-hidden="true"><?= icon('chevron-down') ?></span></button>

      <div class="acct-panel acct-panel--apps" id="appsPanel" role="dialog" aria-label="Apps" hidden>
        <div class="acct-panel__head"><h2>Apps</h2></div>
        <input class="input acct-search" type="search" id="appsSearch" placeholder="Search modules" aria-label="Search modules" autocomplete="off">
        <div class="acct-apps" id="appsGrid">
          <?php foreach ($apps as $a): ?><a class="acct-app" href="<?= e($a['href']) ?>" data-search="<?= e(mb_strtolower($a['label'] . ' ' . $a['group'])) ?>"><span class="acct-app__icon"><?= icon($a['icon']) ?></span><span class="acct-app__label"><?= e($a['label']) ?></span><?php if ($a['group']): ?><span class="acct-app__group"><?= e($a['group']) ?></span><?php endif; ?></a><?php endforeach; ?>
        </div>
        <p class="muted small acct-empty" id="appsNone" hidden>No module matches.</p>
      </div>

      <div class="acct-panel" id="acctPanel" role="dialog" aria-label="Your account" hidden>
        <!-- main -->
        <div class="acct-view" data-view="main">
          <div class="acct-card">
            <a class="acct-row acct-row--me" href="<?= $emp ? 'my_profile.php' : 'settings.php' ?>"><?= $avatar('avatar avatar--md') ?><span><strong><?= e($name) ?></strong><small><?= e($role) ?><?= $emp && $emp['dept'] ? ' · ' . e($emp['dept']) : '' ?></small></span></a>
            <?php foreach (array_slice($companies, 0, 3) as $co): ?>
              <hr class="acct-sep"><div class="acct-row acct-row--co"><img class="acct-co-logo" src="<?= e(brand_logo_url((int) $co['id'])) ?>" alt=""><span><strong><?= e($co['name']) ?></strong><small><?= count($companies) > 1 ? 'Company you can view' : 'Your company' ?></small></span></div>
            <?php endforeach; ?>
            <?php if (is_super_admin() || count($companies) > 3): ?><a class="acct-all" href="company.php"><?= icon('building') ?>See all companies</a><?php endif; ?>
          </div>
          <nav class="acct-list" aria-label="Account">
            <button type="button" class="acct-item" data-go="settings"><span class="acct-ico"><?= icon('settings') ?></span><span>Settings &amp; privacy</span><span class="acct-arrow"><?= icon('chevron-right') ?></span></button>
            <button type="button" class="acct-item" data-go="help"><span class="acct-ico"><?= icon('help-circle') ?></span><span>Help &amp; support</span><span class="acct-arrow"><?= icon('chevron-right') ?></span></button>
            <button type="button" class="acct-item" data-report><span class="acct-ico"><?= icon('alert-triangle') ?></span><span>Report a problem<small>Ctrl B</small></span></button>
            <button type="button" class="acct-item" data-go="display"><span class="acct-ico"><?= icon('moon') ?></span><span>Display &amp; accessibility</span><span class="acct-arrow"><?= icon('chevron-right') ?></span></button>
            <form method="post" action="logout.php"><input type="hidden" name="csrf_token" value="<?= $csrf ?>"><button type="submit" class="acct-item" data-no-icon><span class="acct-ico"><?= icon('log-out') ?></span><span>Log out</span></button></form>
          </nav>
          <p class="acct-foot"><a href="about.php">About</a> · <a href="settings.php#tfH">Privacy &amp; security</a> · <?= e((string) ($companies[0]['name'] ?? brand_company()['name'])) ?> HRIS</p>
        </div>
        <!-- settings & privacy -->
        <div class="acct-view" data-view="settings" hidden>
          <div class="acct-sub"><button type="button" class="acct-back" data-go="main" aria-label="Back"><?= icon('arrow-left') ?></button><h2>Settings &amp; privacy</h2></div>
          <nav class="acct-list">
            <a class="acct-item" href="settings.php"><span class="acct-ico"><?= icon('settings') ?></span><span>Settings<small>Appearance, layout, colour theme</small></span></a>
            <?php if ($emp): ?><a class="acct-item" href="my_profile.php"><span class="acct-ico"><?= icon('user') ?></span><span>My profile</span></a><?php endif; ?>
            <a class="acct-item" href="settings.php#pwH"><span class="acct-ico"><?= icon('key') ?></span><span>Change password</span></a>
            <a class="acct-item" href="settings.php#twofa"><span class="acct-ico"><?= icon('shield') ?></span><span>Two-factor sign-in</span></a>
            <a class="acct-item" href="settings.php#sessions"><span class="acct-ico"><?= icon('monitor') ?></span><span>Where you're signed in<small>Your devices; sign out of the others</small></span></a>
            <a class="acct-item" href="notifications.php"><span class="acct-ico"><?= icon('bell') ?></span><span>Notifications</span></a>
          </nav>
        </div>
        <!-- help & support -->
        <div class="acct-view" data-view="help" hidden>
          <div class="acct-sub"><button type="button" class="acct-back" data-go="main" aria-label="Back"><?= icon('arrow-left') ?></button><h2>Help &amp; support</h2></div>
          <nav class="acct-list">
            <a class="acct-item" href="about.php"><span class="acct-ico"><?= icon('info') ?></span><span>About the HRIS<small>Modules and access levels</small></span></a>
            <button type="button" class="acct-item" data-shortcuts><span class="acct-ico"><?= icon('command') ?></span><span>Keyboard shortcuts</span></button>
            <?php if ($tickets): ?><a class="acct-item" href="hr_tickets.php?action=create"><span class="acct-ico"><?= icon('mail') ?></span><span>Contact HR<small>Send a request to the HR service desk</small></span></a><?php endif; ?>
            <button type="button" class="acct-item" data-report><span class="acct-ico"><?= icon('alert-triangle') ?></span><span>Report a problem<small>Something isn't working</small></span></button>
          </nav>
        </div>
        <!-- display & accessibility -->
        <div class="acct-view" data-view="display" hidden>
          <div class="acct-sub"><button type="button" class="acct-back" data-go="main" aria-label="Back"><?= icon('arrow-left') ?></button><h2>Display &amp; accessibility</h2></div>
          <div class="acct-opt"><span class="acct-ico"><?= icon('moon') ?></span><div><strong>Dark mode</strong><small>Easier on the eyes at night.</small>
            <?php foreach (['light' => 'Off', 'dark' => 'On', 'system' => 'Automatic (follow the device)'] as $k => $l): ?><label class="acct-radio"><span><?= e($l) ?></span><input type="radio" name="am_mode" value="<?= $k ?>"></label><?php endforeach; ?></div></div>
          <div class="acct-opt"><span class="acct-ico"><?= icon('list') ?></span><div><strong>Compact mode</strong><small>Smaller spacing, so more fits on the screen.</small>
            <?php foreach (['comfortable' => 'Off', 'compact' => 'On'] as $k => $l): ?><label class="acct-radio"><span><?= e($l) ?></span><input type="radio" name="am_density" value="<?= $k ?>"></label><?php endforeach; ?></div></div>
          <div class="acct-opt"><span class="acct-ico"><?= icon('type') ?></span><div><strong>Text size</strong><small>Larger text for easier reading.</small>
            <?php foreach (['normal' => 'Normal', 'large' => 'Large'] as $k => $l): ?><label class="acct-radio"><span><?= e($l) ?></span><input type="radio" name="am_text" value="<?= $k ?>"></label><?php endforeach; ?></div></div>
          <div class="acct-opt"><span class="acct-ico"><?= icon('layout-grid') ?></span><div><strong>Layout</strong><small>Menu on the left, or as tabs on top (saved to your profile).</small>
            <?php foreach (['sidebar' => 'Sidebar', 'tabs' => 'Top tabs'] as $k => $l): ?><label class="acct-radio"><span><?= e($l) ?></span><input type="radio" name="am_layout" value="<?= $k ?>"></label><?php endforeach; ?></div></div>
          <a class="acct-item" href="settings.php#paletteH"><span class="acct-ico"><?= icon('palette') ?></span><span>Colour theme<small>Navy, purple, green and more</small></span><span class="acct-arrow"><?= icon('chevron-right') ?></span></a>
        </div>
      </div>
    </div>

    <dialog class="acct-dlg" id="reportDlg" aria-labelledby="reportH">
      <form id="reportForm">
        <h2 id="reportH">Report a problem</h2>
        <p class="muted small">Tell us what went wrong. The page you are on is sent with your report, to the system administrator.</p>
        <input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="page" id="reportPage">
        <label class="field"><span class="field__label">What were you trying to do?</span><input class="input" name="title" maxlength="150" required placeholder="e.g. Print the payslips of the weekly payroll"></label>
        <label class="field"><span class="field__label">What happened?</span><textarea class="input" name="details" rows="4" maxlength="3000" required placeholder="What you saw, any error message, and the steps to get there."></textarea></label>
        <p class="small" id="reportMsg" role="status"></p>
        <div class="acct-dlg__btns"><button type="button" class="btn btn--ghost" data-close>Cancel</button><button type="submit" class="btn btn--primary">Send report</button></div>
      </form>
    </dialog>
    <dialog class="acct-dlg" id="shortcutsDlg" aria-labelledby="scH">
      <h2 id="scH">Keyboard shortcuts</h2>
      <table class="data"><tbody>
        <tr><td><kbd>Ctrl</kbd> + <kbd>B</kbd></td><td>Report a problem</td></tr>
        <tr><td><kbd>Ctrl</kbd> + <kbd>K</kbd></td><td>Apps: jump to any module</td></tr>
        <tr><td><kbd>Esc</kbd></td><td>Close a menu or window</td></tr>
        <tr><td><kbd>Tab</kbd> / <kbd>Shift</kbd> + <kbd>Tab</kbd></td><td>Move between links and buttons</td></tr>
      </tbody></table>
      <div class="acct-dlg__btns"><button type="button" class="btn btn--primary" data-close>Close</button></div>
    </dialog>
    <?php
}
