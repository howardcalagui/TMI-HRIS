<?php
// TEMPLATE for a NEW installation only: copy this file to includes/config.php and set the database settings.
// Updates never include includes/config.php, so your own settings are never replaced.
// ============================================================
//  Settings — edit these for your computer
// ============================================================

// MySQL / MariaDB (XAMPP default: user root, empty password)
define('DB_HOST', '127.0.0.1');
define('DB_PORT', 3306);
define('DB_NAME', 'hris');
define('DB_USER', 'root');
define('DB_PASS', '');

// Where enrollment photos are saved (folder is blocked from the web by .htaccess)
define('STORAGE_PATH', __DIR__ . '/../storage');

// Largest photo accepted, in bytes (4 MB)
define('MAX_PHOTO_BYTES', 4 * 1024 * 1024);

// true while developing: shows the real error message in the page.
// Set to false on a live server.
define('DEBUG', true);

// account_check.php (fix accounts that cannot sign in) works only from this computer
// (localhost) and only while this is true. Set to false on a live server.
define('ACCOUNT_RECOVERY', true);

// ---- E-mail (SMTP) — OFF until you fill these in and set MAIL_ENABLED to true. Test with tools/test_mail.php.
define('MAIL_ENABLED', false);
define('SMTP_HOST', '');                 // e.g. smtp.office365.com (Microsoft 365), smtp.gmail.com (Google Workspace), or your host's mail server
define('SMTP_PORT', 587);                // 587 with 'tls' (STARTTLS) or 465 with 'ssl'
define('SMTP_SECURE', 'tls');            // 'tls' or 'ssl' — encryption is required ('none' only for a relay on this same computer)
define('SMTP_USER', '');                 // the sending mailbox, e.g. hris@yourcompany.com
define('SMTP_PASS', '');                 // its password / app password (keep this file private)
define('MAIL_FROM', '');                 // usually the same as SMTP_USER
define('MAIL_FROM_NAME', 'HRIS');
define('APP_URL', '');                   // the HRIS address people use, e.g. https://hris.yourcompany.com/hris-php (shown in e-mails)

// ---- Password policy
define('PASSWORD_MAX_AGE_DAYS', 30);     // remind users (e-mail + in-app) when the password is this old
define('PASSWORD_REMIND_EVERY_DAYS', 7); // repeat the reminder until it is changed
define('PASSWORD_FORCE_CHANGE', false);  // true: require the change at sign-in after MAX_AGE + GRACE days
define('PASSWORD_GRACE_DAYS', 7);

date_default_timezone_set('Asia/Manila');
