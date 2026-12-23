<?php
/**
 * Sends a test e-mail with the SMTP settings of includes/config.php. Command line only:
 *     C:\xampp\php\php.exe C:\xampp\htdocs\hris-php\tools\test_mail.php you@yourcompany.com
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
require __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/config_defaults.php';
require __DIR__ . '/../includes/mail_lib.php';
$to = $argv[1] ?? '';
if (!filter_var($to, FILTER_VALIDATE_EMAIL)) { echo "Usage: php tools/test_mail.php you@yourcompany.com\n"; exit(2); }
if (!mail_configured()) { echo "E-mail is not configured: set MAIL_ENABLED = true and the SMTP_* / MAIL_FROM settings in includes/config.php.\n"; exit(1); }
[$ok, $err] = send_mail($to, 'HRIS test e-mail', "This is a test e-mail from the HRIS.\nIf you received it, the SMTP settings work.\n\nSent " . date('Y-m-d H:i:s'), null, 'test');
echo $ok ? "Sent to $to. Check the inbox (and the spam folder).\n" : "Not sent: $err\n";
exit($ok ? 0 : 1);
