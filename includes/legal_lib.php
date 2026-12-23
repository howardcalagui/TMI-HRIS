<?php
declare(strict_types=1);

/**
 * Terms of Use and Data Privacy Notice shown at sign-in (terms.php, privacy.php).
 * The default text is a starting point written for the Data Privacy Act of 2012 (RA 10173); the Super Admin edits it
 * on the page itself (Edit), and it should be reviewed by the company's Data Protection Officer or counsel.
 * Stored in app_settings: legal_terms / legal_privacy (text) and legal_terms_updated / legal_privacy_updated (date).
 * Text format: "## Heading", "- list item", blank line between paragraphs, **bold**.
 */

require_once __DIR__ . '/edition.php';

const LEGAL_DOCS = ['terms' => 'Terms of Use', 'privacy' => 'Data Privacy Notice'];

function legal_default(string $key): string
{
    $co = brand_company()['name'] ?? 'the Company';
    if ($key === 'terms') return <<<TXT
These Terms of Use apply to everyone who signs in to the {$co} Human Resource Information System ("HRIS"). By signing in, you agree to them.

## 1. Who may use the HRIS
The HRIS is for employees and authorized personnel of {$co} only. Your account is personal: do not share your Employee ID, password or two-factor codes, and do not let anyone else use your account.

## 2. Proper use
- Use the HRIS only for work-related purposes and only for the functions your role allows.
- Enter true and complete information (attendance, leave, overtime, personal data, documents).
- Do not try to view, change or delete records you are not authorized to access, or to get around the system's security.
- Do not record your attendance for someone else, or let someone else record yours. Face check-in must be done by the employee in person.

## 3. Your account and security
You are responsible for actions done with your account. Change your password if you think someone else knows it, and report any suspected misuse to HR or the system administrator right away. Accounts are locked after repeated wrong passwords.

## 4. Monitoring and records
Sign-ins and important actions are recorded in an audit log for security, compliance and investigation. Attendance punches may include your location, a selfie and a face check, as explained in the Data Privacy Notice.

## 5. Company property
The HRIS, its records and reports are the property of {$co}. Do not copy, download or share records except as your work requires.

## 6. Violations
Misuse of the HRIS, including falsified attendance, may lead to disciplinary action under the company's Code of Conduct and applicable law.

## 7. Changes
{$co} may update these Terms. The date of the latest version is shown on this page; continued use after an update means you accept it.

## 8. Questions
Contact the Human Resources office or the system administrator.
TXT;
    return <<<TXT
{$co} ("we") respects your privacy and processes your personal data in accordance with the Data Privacy Act of 2012 (Republic Act No. 10173), its Implementing Rules and Regulations, and issuances of the National Privacy Commission.

## 1. Personal data we process
- Identification and contact details: name, employee number, birth date, address, contact numbers, email, government ID numbers (SSS, PhilHealth, Pag-IBIG, TIN).
- Employment records: position, department, branch, schedules, salary and payroll data, leave, overtime, performance and disciplinary records, documents you submit.
- Attendance data: time punches, device used, and — where enabled — your location at the time of the punch and a selfie.
- Biometric data (sensitive personal information): a face template made from your enrollment photos, used only to verify your identity at clock-in, and only after you sign the biometric consent form.
- System data: sign-in history, IP address, and actions recorded in the audit log.

## 2. Why we process it
- To manage your employment: attendance, scheduling, leave, payroll, benefits and government contributions.
- To comply with labor, tax and social security laws and with lawful orders of government agencies.
- To verify that attendance is recorded by the right person and to prevent fraud.
- To keep the HRIS secure and to investigate incidents.

## 3. Legal basis
Processing is necessary for your employment contract and for compliance with legal obligations of the employer. Biometric data is processed on the basis of your written consent, which you may withdraw at any time through HR; attendance is then recorded by other means.

## 4. Who can see it
Only authorized personnel, according to their role (e.g. HR, payroll, your supervisor for your team's attendance). We share data only with government agencies as required by law (SSS, PhilHealth, Pag-IBIG, BIR, DOLE), banks for payroll, and service providers bound by confidentiality and data-sharing agreements.

## 5. How we protect it
Access by role and password, optional two-factor authentication, encrypted connections, encrypted face templates, audit logs, and backups. Face templates cannot be turned back into a photo.

## 6. How long we keep it
Employment and payroll records are kept for as long as required by law and company policy. Face templates are switched off when you leave the company or withdraw your consent. Selfies taken at clock-in are kept only as long as needed to review attendance.

## 7. Your rights
You have the right to be informed, to access your data, to object, to correct inaccurate data, to erasure or blocking where allowed by law, to data portability, to damages, and to file a complaint with the National Privacy Commission. Many of your records are visible in "My portal".

## 8. Cookies and browser storage
The HRIS uses one cookie, which keeps you signed in and ends when you close the browser; it is needed for the system to work. Your display preferences (light or dark mode, collapsed menu) are kept only in your own browser. We use no advertising or tracking cookies and no third-party analytics.

## 9. Contact
For questions, requests or complaints about your personal data, contact our Data Protection Officer through the Human Resources office.
TXT;
}

/** ['title', 'text', 'updated' (Y-m-d or null), 'custom' (bool)] */
function legal_doc(string $key): array
{
    if (!isset(LEGAL_DOCS[$key])) throw new InvalidArgumentException('Unknown document');
    $text = $updated = null;
    try {
        app_settings_schema();
        $rows = db_rows("SELECT name, value FROM app_settings WHERE name IN (?, ?)", ['legal_' . $key, 'legal_' . $key . '_updated']);
        foreach ($rows as $r) {
            if ($r['name'] === 'legal_' . $key) $text = (string) $r['value'];
            else $updated = (string) $r['value'];
        }
    } catch (Throwable $e) { /* not installed yet: defaults */ }
    $custom = $text !== null && trim($text) !== '';
    return ['title' => LEGAL_DOCS[$key], 'text' => $custom ? $text : legal_default($key), 'updated' => $custom ? $updated : null, 'custom' => $custom];
}

function legal_save(string $key, ?string $text, int $userId): void
{
    if (!isset(LEGAL_DOCS[$key])) throw new InvalidArgumentException('Unknown document');
    app_settings_schema();
    $set = fn (string $name, string $value) => db_exec("INSERT INTO app_settings (name, value, updated_by, updated_at) VALUES (?, ?, ?, NOW())
                                                        ON DUPLICATE KEY UPDATE value = VALUES(value), updated_by = VALUES(updated_by), updated_at = NOW()", [$name, $value, $userId]);
    $set('legal_' . $key, $text === null ? '' : str_replace("\r\n", "\n", trim($text)));
    $set('legal_' . $key . '_updated', date('Y-m-d'));
    audit(null, $userId, 'app_settings', 0, $text === null ? 'legal_restored_default' : 'legal_updated', ['document' => $key, 'length' => strlen((string) $text)]);
}

/** Renders the simple text format as safe HTML (everything escaped first). */
function legal_render(string $text): string
{
    $html = '';
    $list = false;
    $inline = fn (string $s) => preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', e($s));
    foreach (preg_split('/\n{2,}/', trim(str_replace("\r\n", "\n", $text))) as $block) {
        $lines = explode("\n", $block);
        if (str_starts_with($lines[0], '## ')) {
            $html .= '<h2>' . $inline(substr(array_shift($lines), 3)) . '</h2>';
            if (!$lines) continue;
        }
        if ($lines && str_starts_with(ltrim($lines[0]), '- ')) {
            $html .= '<ul>';
            foreach ($lines as $l) {
                if (str_starts_with(ltrim($l), '- ')) $html .= '<li>' . $inline(substr(ltrim($l), 2)) . '</li>';
                elseif (trim($l) !== '') $html = substr($html, 0, -5) . ' ' . $inline(trim($l)) . '</li>';
            }
            $html .= '</ul>';
        } elseif ($lines) {
            $html .= '<p>' . implode('<br>', array_map($inline, $lines)) . '</p>';
        }
    }
    return $html;
}
