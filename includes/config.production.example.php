<?php
/**
 * PRODUCTION configuration template.
 * Copy this file to includes/config.php on the production server, fill in every <…> value, and keep the file private
 * (only the system administrator and the web server may read it). Then run tools/preflight.php: zero FAIL lines.
 * See the Deployment and Go-Live Guide, sections 3 and 4.
 */

// ---- Database: a dedicated account with rights on this database only (never root), reachable only from this server
define('DB_HOST', '127.0.0.1');
define('DB_PORT', 3306);
define('DB_NAME', 'hris');
define('DB_USER', 'hris_app');
define('DB_PASS', '<long random password>');          // 20+ characters; not used anywhere else

// ---- Files: uploaded documents, photos and the two encryption keys (back the keys up offline, separately)
define('STORAGE_PATH', __DIR__ . '/../storage');
define('MAX_PHOTO_BYTES', 4 * 1024 * 1024);

// ---- Must be false in production
define('DEBUG', false);                 // true shows technical error details — development only
define('ACCOUNT_RECOVERY', false);      // true opens account_check.php — installation only; delete that file afterwards

// ---- E-mail (SMTP). Test with: C:\xampp\php\php.exe C:\xampp\htdocs\hris-php\tools\test_mail.php you@yourcompany.com
define('MAIL_ENABLED', true);
define('SMTP_HOST', '<smtp.office365.com | smtp.gmail.com | your mail server>');
define('SMTP_PORT', 587);               // 587 with 'tls', or 465 with 'ssl'
define('SMTP_SECURE', 'tls');           // encryption is required
define('SMTP_USER', '<hris@yourcompany.com>');
define('SMTP_PASS', '<mailbox app password>');
define('MAIL_FROM', '<hris@yourcompany.com>');
define('MAIL_FROM_NAME', 'HRIS');
define('APP_URL', 'https://<hris.yourcompany.com>/hris-php');   // HTTPS only; used in e-mails and links

// ---- Password policy (reminders on; forced change off unless company policy requires it)
define('PASSWORD_MAX_AGE_DAYS', 30);
define('PASSWORD_REMIND_EVERY_DAYS', 7);
define('PASSWORD_FORCE_CHANGE', false);
define('PASSWORD_GRACE_DAYS', 7);

// ---- Two-factor sign-in (authenticator app). The POLICY is chosen by the Super Admin in Administration → Company →
// Two-factor sign-in: Off / Optional (Yes / No pop-up after sign-in, the default) / Required for selected access levels.
// This list is only the access levels pre-ticked when "Required" is chosen for the first time.
define('TWO_FACTOR_REQUIRED_ROLES', ['super_admin', 'hr_head', 'finance', 'management']);

// ---- Face liveness (anti-photo) at clock-in: 'flag' = unconfirmed punches are saved but flagged for HR review (default);
// 'block' = refused until the person passes the challenge; 'off' = no challenge. Start with 'flag' during the field test.
define('LIVENESS_MODE', 'flag');
