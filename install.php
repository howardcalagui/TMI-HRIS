<?php
/**
 * install.php — database check.
 * Shows which required tables are missing. If only the account tables
 * (users, roles, permissions, role_permissions, user_roles, audit_logs) are
 * missing, it can create them from database/03_account_tables.sql.
 * Does nothing once every table exists.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/schema_check.php';

start_session();
// Database details are shown only on the computer running the server (or while tables are still missing)
$local = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
$status = schema_status();
if (!$local && !$status['error'] && !$status['missing']) { http_response_code(404); header('Content-Type: text/plain'); echo 'Not found.'; exit; }
$message = null;
$messageType = 'info';

// Missing groups this page can create by itself (account tables, compensation tables)
$autoMissing = $status['error'] ? [] : array_intersect_key($status['missing'], AUTO_CREATE_GROUPS);
$canCreate = $autoMissing && !isset($status['missing']['core']);
$renamedLegacy = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['op'] ?? '') === 'create_tables') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) {
        $message = 'The form expired. Try again.';
        $messageType = 'bad';
    } elseif (!$canCreate) {
        $message = 'Nothing to create here. Follow the steps shown below.';
        $messageType = 'bad';
    } else {
        try {
            foreach (array_keys(array_intersect_key(AUTO_CREATE_GROUPS, $autoMissing)) as $group) {   // dependency order
                if ($group === 'compensation') {
                    $renamedLegacy = rename_legacy_allowances_table();
                }
                run_sql_file(AUTO_CREATE_GROUPS[$group]);
            }
            $status = schema_status(true);
            $stillMissing = array_intersect_key($status['missing'], AUTO_CREATE_GROUPS);
            if (!$stillMissing) {
                $names = ['account' => 'account', 'compensation' => 'salary, allowance and deduction', 'hr_modules' => 'leave, overtime and HR'];
                $created = implode(', ', array_map(fn ($g) => $names[$g], array_keys($autoMissing)));
                $note = $renamedLegacy ? ' The older employee_allowances table was renamed to employee_allowances_legacy (its data is kept).' : '';
                $noUsers = (int) db()->query('SELECT COUNT(*) FROM users')->fetch_row()[0] === 0;
                flash('ok', "Created the $created tables.$note" . ($noUsers ? ' Now create the administrator account.' : ''));
                header('Location: ' . ($status['ok'] ? ($noUsers ? 'setup.php' : 'login.php') : 'install.php'));
                exit;
            }
            $message = 'Some tables could not be created: ' . implode(', ', array_merge(...array_values($stillMissing)));
            $messageType = 'bad';
        } catch (Throwable $ex) {
            $message = 'Could not create the tables: ' . $ex->getMessage();
            $messageType = 'bad';
        }
        $autoMissing = $status['error'] ? [] : array_intersect_key($status['missing'], AUTO_CREATE_GROUPS);
        $canCreate = $autoMissing && !isset($status['missing']['core']);
    }
}

$labels = [
    'core'         => 'Company, employees and documents',
    'account'      => 'User accounts and permissions',
    'attendance'   => 'Attendance, leave and overtime',
    'compensation' => 'Salary rate, allowances and deductions',
    'hr_modules'   => 'Leave, overtime, contracts, trainings and IDs',
];
$onlyAutoMissing = $canCreate && !array_diff_key($status['missing'], AUTO_CREATE_GROUPS);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Database check · HRIS Attendance</title>
  <link rel="icon" type="image/png" href="assets/brand/favicon.png"><link rel="apple-touch-icon" href="assets/brand/logo-round.png">
  <?= theme_head(false) ?>
</head>
<body>
  <main class="auth">
    <div class="auth__card auth__card--wide">
      <div class="auth__brand"><span class="brand-mark" aria-hidden="true"></span>HRIS Attendance</div>
      <h1>Database check</h1>

      <?php foreach (take_flash() as $f): ?>
        <div class="alert alert--<?= $f['type'] === 'bad' ? 'bad' : 'ok' ?>"><?= e($f['message']) ?></div>
      <?php endforeach; ?>
      <?php if ($message): ?>
        <div class="alert alert--<?= $messageType ?>" role="alert"><?= e($message) ?></div>
      <?php endif; ?>

      <?php if ($status['error']): ?>
        <p class="auth__lead">The app cannot connect to the database.</p>
        <div class="alert alert--bad" role="alert"><?= e($status['error']) ?></div>
        <ol class="steps">
          <li>In the XAMPP Control Panel, make sure <strong>MySQL</strong> is running.</li>
          <li>In phpMyAdmin, check that the database <code><?= e(DB_NAME) ?></code> exists. If not, create it.</li>
          <li>Check the user and password in <code>includes/config.php</code>.</li>
          <li>Reload this page.</li>
        </ol>

      <?php elseif ($status['ok']): ?>
        <p class="auth__lead">Every required table is in <code><?= e(DB_NAME) ?></code>.</p>
        <ul class="checklist">
          <?php foreach ($labels as $group => $label): ?>
            <li class="is-ok"><?= e($label) ?></li>
          <?php endforeach; ?>
        </ul>
        <a class="btn btn--primary btn--block" href="login.php">Continue to sign in</a>

      <?php else: ?>
        <p class="auth__lead">Some tables are missing from <code><?= e(DB_NAME) ?></code>.</p>
        <ul class="checklist">
          <?php foreach ($labels as $group => $label): $gone = $status['missing'][$group] ?? []; ?>
            <li class="<?= $gone ? 'is-missing' : 'is-ok' ?>">
              <?= e($label) ?>
              <?php if ($gone): ?><span class="checklist__detail">Missing: <?= e(implode(', ', $gone)) ?></span><?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ul>

        <?php if ($onlyAutoMissing): ?>
          <p class="install-note">These tables can be created now, using the definitions in
            <?= implode(' and ', array_map(fn ($f) => '<code>' . e(basename($f)) . '</code>', array_intersect_key(AUTO_CREATE_GROUPS, $autoMissing))) ?>.
            Existing data is not touched.<?php if (isset($autoMissing['compensation'])): ?> If the older <code>employee_allowances</code> table exists,
            it is renamed to <code>employee_allowances_legacy</code> first, because on Windows its name clashes with <code>Employee_Allowances</code>.<?php endif; ?></p>
          <form method="post" action="install.php">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="op" value="create_tables">
            <button type="submit" class="btn btn--primary btn--block">Create missing tables</button>
          </form>
        <?php else: ?>
          <p class="install-note">Import the full schema to add the missing tables:</p>
          <ol class="steps">
            <li>Open <strong>phpMyAdmin</strong> and select the <code><?= e(DB_NAME) ?></code> database.</li>
            <li>Go to <strong>Import</strong>, choose <code>database/01_hris_schema_mysql.sql</code>, and click <strong>Import</strong>.
              <?php if (!isset($status['missing']['core'])): ?><br><span class="muted">Your database already has some tables, so the import will stop at the first one that exists.
              In that case, create a new empty database, import into it, and set its name in <code>includes/config.php</code>.</span><?php endif; ?></li>
            <li>Import <code>database/02_sample_data.sql</code> if you want the sample employees.</li>
            <li>Reload this page.</li>
          </ol>
          <?php if ($canCreate): ?>
            <form method="post" action="install.php">
              <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="op" value="create_tables">
              <button type="submit" class="btn btn--ghost btn--block">Create only the <?= e(implode(' and ', array_map(fn ($g) => strtolower($labels[$g]), array_keys($autoMissing)))) ?> tables for now</button>
            </form>
          <?php endif; ?>
        <?php endif; ?>
        <p class="auth__foot"><a href="install.php">Check again</a></p>
      <?php endif; ?>
    </div>
  </main>
</body>
</html>
