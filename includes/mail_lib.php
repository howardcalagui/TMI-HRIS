<?php
/**
 * E-mail through SMTP (PHPMailer 6.9, vendored in includes/vendor/phpmailer — LGPL 2.1).
 * Settings (add to includes/config.php; safe defaults below keep e-mail OFF until configured):
 *   define('MAIL_ENABLED', true);
 *   define('SMTP_HOST', 'smtp.office365.com');   // Microsoft 365; Google Workspace: smtp.gmail.com; or your host's server
 *   define('SMTP_PORT', 587);                    // 587 with 'tls' (STARTTLS) or 465 with 'ssl'
 *   define('SMTP_SECURE', 'tls');
 *   define('SMTP_USER', 'hris@yourcompany.com');
 *   define('SMTP_PASS', 'the mailbox / app password');
 *   define('MAIL_FROM', 'hris@yourcompany.com');
 *   define('MAIL_FROM_NAME', 'HRIS');
 *   define('APP_URL', 'https://hris.yourcompany.com/hris-php');   // used for links in e-mails
 * Security: TLS is required (certificates are verified); recipient addresses are validated; headers are built by PHPMailer
 * (no header injection); every send is logged in email_log WITHOUT the message body; e-mails never contain passwords.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';

defined('MAIL_ENABLED') || define('MAIL_ENABLED', false);
defined('SMTP_HOST') || define('SMTP_HOST', '');
defined('SMTP_PORT') || define('SMTP_PORT', 587);
defined('SMTP_SECURE') || define('SMTP_SECURE', 'tls');
defined('SMTP_USER') || define('SMTP_USER', '');
defined('SMTP_PASS') || define('SMTP_PASS', '');
defined('MAIL_FROM') || define('MAIL_FROM', '');
defined('MAIL_FROM_NAME') || define('MAIL_FROM_NAME', 'HRIS');
defined('APP_URL') || define('APP_URL', '');

function mail_schema(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    db()->query("CREATE TABLE IF NOT EXISTS email_log (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id BIGINT UNSIGNED NULL, to_address VARCHAR(255) NOT NULL, subject VARCHAR(255) NOT NULL,
        purpose VARCHAR(40) NOT NULL, status VARCHAR(10) NOT NULL, error VARCHAR(500) NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX (user_id, purpose, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function mail_configured(): bool
{
    return MAIL_ENABLED && SMTP_HOST !== '' && MAIL_FROM !== '' && filter_var(MAIL_FROM, FILTER_VALIDATE_EMAIL);
}

/**
 * Sends one e-mail (plain text, plus optional HTML). Returns [ok, error]. Logged in email_log (no body).
 * $purpose: short code, e.g. 'password_reminder', 'test'.
 */
function send_mail(string $to, string $subject, string $text, ?string $html = null, string $purpose = 'general', ?int $userId = null): array
{
    mail_schema();
    $to = trim($to);
    $log = function (string $status, ?string $err) use ($to, $subject, $purpose, $userId) {
        db_exec('INSERT INTO email_log (user_id, to_address, subject, purpose, status, error) VALUES (?, ?, ?, ?, ?, ?)',
                [$userId, limit_text($to, 255), limit_text($subject, 255), $purpose, $status, $err ? limit_text($err, 500) : null]);
    };
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) { $log('skipped', 'invalid address'); return [false, 'Invalid e-mail address.']; }
    if (!mail_configured()) { $log('skipped', 'e-mail not configured'); return [false, 'E-mail is not configured (MAIL_ENABLED / SMTP settings in includes/config.php).']; }
    // PHPMailer is loaded only when an e-mail is actually sent (not on every page)
    require_once __DIR__ . '/vendor/phpmailer/Exception.php';
    require_once __DIR__ . '/vendor/phpmailer/PHPMailer.php';
    require_once __DIR__ . '/vendor/phpmailer/SMTP.php';
    $m = new PHPMailer\PHPMailer\PHPMailer(true);
    try {
        $m->isSMTP();
        $m->Host = SMTP_HOST;
        $m->Port = (int) SMTP_PORT;
        if (SMTP_SECURE === 'none' && in_array(SMTP_HOST, ['127.0.0.1', 'localhost', '::1'], true)) {
            $m->SMTPSecure = ''; $m->SMTPAutoTLS = false;          // only a mail relay on this same computer may skip TLS
        } else {
            $m->SMTPSecure = SMTP_SECURE === 'ssl' ? PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS : PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
            $m->SMTPAutoTLS = true;
        }
        $m->SMTPAuth = SMTP_USER !== '';
        $m->Username = SMTP_USER;
        $m->Password = SMTP_PASS;
        $m->Timeout = 20;
        $m->CharSet = 'UTF-8';
        $m->setFrom(MAIL_FROM, MAIL_FROM_NAME);
        $m->addAddress($to);
        $m->Subject = $subject;
        if ($html !== null) { $m->isHTML(true); $m->Body = $html; $m->AltBody = $text; }
        else { $m->Body = $text; }
        $m->send();
        $log('sent', null);
        return [true, null];
    } catch (Throwable $e) {
        $err = $m->ErrorInfo ?: $e->getMessage();
        $log('failed', $err);
        error_log('send_mail: ' . $err);
        return [false, $err];
    }
}
