<?php
/**
 * Field encryption for sensitive numbers (government ID numbers, bank account numbers) — AES-256-GCM.
 * Stored as "enc1:" + base64(iv 12 | tag 16 | ciphertext). Values saved before encryption existed (plain text)
 * are still read as they are, and are encrypted the next time they are saved.
 * Key: DATA_ENCRYPTION_KEY in includes/config.php (base64 of 32 bytes), else storage/.data_key (created once).
 * BACK UP storage/.data_key — without it the encrypted numbers cannot be read.
 */

const ENC_PREFIX = 'enc1:';
/** Columns that may hold values locked with storage/.data_key (fixed names, not user input). */
const ENC_KEY_COLUMNS = [
    'employee_government_ids'  => ['id_number'],
    'employee_bank_accounts'   => ['account_number'],
    'employee_benefits'        => ['membership_no'],
    'disciplinary_cases'       => ['incident', 'policy', 'decision'],
    'disciplinary_case_events' => ['details'],
    'medical_exams'            => ['findings'],
    'users'                    => ['two_factor_secret'],
];

function data_key(): string
{
    static $key = null;
    if ($key !== null) return $key;
    if (defined('DATA_ENCRYPTION_KEY') && DATA_ENCRYPTION_KEY !== '') {
        $k = base64_decode((string) DATA_ENCRYPTION_KEY, true);
        if ($k === false || strlen($k) !== 32) throw new RuntimeException('DATA_ENCRYPTION_KEY must be base64 of 32 bytes.');
        return $key = $k;
    }
    $file = rtrim(STORAGE_PATH, '/\\') . '/.data_key';
    if (is_file($file)) {
        $k = base64_decode(trim((string) file_get_contents($file)), true);
        if ($k === false || strlen($k) !== 32) throw new RuntimeException('storage/.data_key is damaged.');
        return $key = $k;
    }
    // Values locked with the old key exist → never make a new key (they could no longer be read); restore the old file.
    foreach (ENC_KEY_COLUMNS as $t => $cols) {
        foreach ($cols as $c) {
            $hit = null;
            try { $hit = db_rows("SELECT 1 FROM `$t` WHERE `$c` LIKE 'enc1:%' LIMIT 1"); } catch (Throwable $e) { $hit = null; }
            if ($hit) throw new RuntimeException('storage/.data_key is missing, but encrypted records exist. Restore storage/.data_key from your backup. No new key was made, so the records are kept.');
        }
    }
    if (!is_dir(dirname($file))) mkdir(dirname($file), 0750, true);
    $k = random_bytes(32);
    if (file_put_contents($file, base64_encode($k), LOCK_EX) === false) throw new RuntimeException('Cannot write storage/.data_key.');
    @chmod($file, 0600);
    return $key = $k;
}

function enc_value(?string $plain): ?string
{
    if ($plain === null || $plain === '') return $plain;
    if (!function_exists('openssl_encrypt')) throw new RuntimeException('The PHP openssl extension is needed to encrypt ID and bank numbers.');
    $iv = random_bytes(12);
    $tag = '';
    $ct = openssl_encrypt($plain, 'aes-256-gcm', data_key(), OPENSSL_RAW_DATA, $iv, $tag);
    if ($ct === false) throw new RuntimeException('Could not encrypt the value.');
    return ENC_PREFIX . base64_encode($iv . $tag . $ct);
}

/** Plain text of a stored value; older unencrypted values come back unchanged; unreadable values give "". */
function dec_value(?string $stored): string
{
    if ($stored === null || $stored === '') return '';
    if (!str_starts_with($stored, ENC_PREFIX)) return $stored;
    $raw = base64_decode(substr($stored, strlen(ENC_PREFIX)), true);
    if ($raw === false || strlen($raw) < 29) return '';
    $pt = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', data_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $pt === false ? '' : $pt;
}

/** "•••••••6789" */
function mask_value(string $n, int $show = 4): string
{
    $n = preg_replace('/\s+/', '', $n);
    return strlen($n) <= $show ? $n : str_repeat('•', min(8, strlen($n) - $show)) . substr($n, -$show);
}
