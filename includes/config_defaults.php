<?php
/**
 * Built-in defaults for settings (Dec 21, 2026).
 *
 * Updates never replace includes/config.php or the storage/ folder. So a setting added by a later update
 * must still work when it is not in your config.php: it gets its default here. A value you set in
 * includes/config.php always wins — this file only fills in what is missing. Database settings (DB_*) have
 * no default: they must be in includes/config.php.
 *
 * Also: on a new installation (no storage/ folder yet) the folder is created here with its "deny all" .htaccess.
 * An existing storage/ folder is never written to by this file or by any update; the main .htaccess blocks it too.
 */

$hrisDefaults = [
    'STORAGE_PATH'               => __DIR__ . '/../storage',
    'MAX_PHOTO_BYTES'            => 4 * 1024 * 1024,
    'DEBUG'                      => false,          // safer default; set true in config.php only while testing
    'ACCOUNT_RECOVERY'           => true,
    'MAIL_ENABLED'               => false,
    'SMTP_HOST'                  => '',
    'SMTP_PORT'                  => 587,
    'SMTP_SECURE'                => 'tls',
    'SMTP_USER'                  => '',
    'SMTP_PASS'                  => '',
    'MAIL_FROM'                  => '',
    'MAIL_FROM_NAME'             => 'HRIS',
    'APP_URL'                    => '',
    'PASSWORD_MAX_AGE_DAYS'      => 30,
    'PASSWORD_REMIND_EVERY_DAYS' => 7,
    'PASSWORD_FORCE_CHANGE'      => false,
    'PASSWORD_GRACE_DAYS'        => 7,
];
foreach ($hrisDefaults as $hrisName => $hrisValue) {
    if (!defined($hrisName)) define($hrisName, $hrisValue);
}
unset($hrisDefaults, $hrisName, $hrisValue);

/** New installation only: creates storage/ with its "deny all" .htaccess. Does nothing when storage/ exists. */
function storage_protect(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    $dir = rtrim(STORAGE_PATH, '/\\');
    if (is_dir($dir)) return;                       // an existing storage/ folder is never touched (registered faces, keys, uploads)
    if (!@mkdir($dir, 0750, true)) return;
    $ht = $dir . '/.htaccess';
    @file_put_contents($ht, "# HRIS — this folder is never served by the web server (code, database files, private data, server tools, documents).\n"
        . "# Pages read what they need on the server; private files are served only by private_file.php after a permission check.\n"
        . "Require all denied\n", LOCK_EX);
}
storage_protect();
