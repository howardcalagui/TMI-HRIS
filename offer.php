<?php
/**
 * offer.php?t=TOKEN — the applicant reads the job offer and accepts (typed full name + drawn signature) or declines it.
 * No account needed. Security: the link is 64 hex characters (32 random bytes); only its SHA-256 hash is stored; it is valid
 * only while the offer is "sent" and not past its expiry, and it is cleared when the applicant answers (single use).
 * The page is rate limited per IP, protected by a CSRF token, never cached, never framed, and sends no Referer (the token
 * cannot leak to other sites). Any invalid / used / expired link gets the same message.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/hrx_lib.php';
require_once __DIR__ . '/includes/recruit_lib.php';
require_once __DIR__ . '/includes/brand.php';

require_once __DIR__ . '/includes/edition.php';
app_module_guard();                                   // turned off in the Payroll + FaceBio edition
start_session();
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
$ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
if (!rate_limit('offer:' . $ip, 30, 60)) { http_response_code(429); exit('Too many requests. Please wait a minute.'); }

$token = (string) ($_GET['t'] ?? $_POST['t'] ?? '');
$o = offer_by_token($token);
$done = null;
$err = '';

if ($o && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) {
        $err = 'The page expired. Please try again.';
    } elseif (!rate_limit('offer-answer:' . $ip, 5, 600)) {
        $err = 'Too many attempts. Please wait a few minutes.';
    } elseif (($_POST['answer'] ?? '') === 'accept') {
        $name = trim(limit_text((string) ($_POST['signed_name'] ?? ''), 150));
        $sig = (string) ($_POST['signature'] ?? '');
        $png = str_starts_with($sig, 'data:image/png;base64,') ? base64_decode(substr($sig, 22), true) : false;
        $info = $png ? @getimagesizefromstring($png) : false;
        if (mb_strlen_safe($name) < 4) $err = 'Type your full name.';
        elseif (empty($_POST['agree'])) $err = 'Tick the box to confirm that you accept the terms.';
        elseif (!$png || strlen($png) > 400000 || !$info || $info[2] !== IMAGETYPE_PNG || $info[0] > 1600 || $info[1] > 800) $err = 'Draw your signature in the box.';
        else {
            $dir = rtrim(STORAGE_PATH, '/\\') . '/offers/' . (int) $o['id'];
            if (!is_dir($dir)) @mkdir($dir, 0750, true);
            $rel = 'offers/' . (int) $o['id'] . '/signature-' . bin2hex(random_bytes(6)) . '.png';
            if (@file_put_contents(rtrim(STORAGE_PATH, '/\\') . '/' . $rel, $png) === false) $err = 'Your answer could not be saved. Please try again.';
            else {
                $ok = db_exec("UPDATE job_offers SET status = 'accepted', responded_at = NOW(), signed_name = ?, signature_path = ?, response_ip = ?, accept_token_hash = NULL
                               WHERE id = ? AND status = 'sent' AND accept_token_hash IS NOT NULL", [$name, $rel, $ip, (int) $o['id']]);
                if ($ok) {
                    app_status_public((int) $o['app_id'], 'accepted');
                    comm_log((int) $o['applicant_id'], (int) $o['app_id'], 'other', 'in', "Applicant accepted the job offer online and signed as \"$name\".", null);
                    foreach (hr_user_ids((int) $o['company_id']) as $u) notify_user($u, (int) $o['company_id'], 'recruitment', 'Job offer accepted: ' . $o['first_name'] . ' ' . $o['last_name'], 'Signed online. You can hire the applicant now.', 'recruitment.php?app=' . (int) $o['app_id'] . '#offer', 'of_acc:' . (int) $o['id']);
                    audit((int) $o['company_id'], null, 'job_offers', (int) $o['id'], 'accepted_online', ['ip' => $ip]);
                    $done = 'accepted';
                }
            }
        }
    } elseif (($_POST['answer'] ?? '') === 'decline') {
        $why = trim(limit_text((string) ($_POST['reason'] ?? ''), 500)) ?: null;
        if (db_exec("UPDATE job_offers SET status = 'declined', responded_at = NOW(), decline_reason = ?, response_ip = ?, accept_token_hash = NULL WHERE id = ? AND status = 'sent' AND accept_token_hash IS NOT NULL",
                    [$why, $ip, (int) $o['id']])) {
            app_status_public((int) $o['app_id'], 'declined');
            comm_log((int) $o['applicant_id'], (int) $o['app_id'], 'other', 'in', 'Applicant declined the job offer online.' . ($why ? " Reason: $why" : ''), null);
            foreach (hr_user_ids((int) $o['company_id']) as $u) notify_user($u, (int) $o['company_id'], 'recruitment', 'Job offer declined: ' . $o['first_name'] . ' ' . $o['last_name'], (string) $why, 'recruitment.php?app=' . (int) $o['app_id'] . '#offer', 'of_dec:' . (int) $o['id']);
            audit((int) $o['company_id'], null, 'job_offers', (int) $o['id'], 'declined_online', ['ip' => $ip]);
            $done = 'declined';
        }
    }
}

/** Application status change made by the applicant (no user). */
function app_status_public(int $appId, string $to): void
{
    $from = db_value('SELECT status FROM applications WHERE id = ?', [$appId]);
    db_exec('UPDATE applications SET status = ? WHERE id = ?', [$to, $appId]);
    db_exec('INSERT INTO application_status_history (application_id, from_status, to_status, changed_by) VALUES (?, ?, ?, NULL)', [$appId, $from, $to]);
}

$types = $o ? array_column(db_rows('SELECT code, name FROM employment_types WHERE company_id = ?', [(int) $o['company_id']]), 'name', 'code') : [];
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">
<title>Job offer</title>
<?= brand_head() ?>
<?= theme_head(false) ?>
</head>
<body class="offer-page">
<main class="offer-wrap">
<?php if ($done === 'accepted'): ?>
  <section class="panel"><h1>Thank you!</h1><p>Your acceptance and signature were received. Human Resources will contact you about your pre-employment requirements and your first day.</p></section>
<?php elseif ($done === 'declined'): ?>
  <section class="panel"><h1>Thank you for letting us know</h1><p>Your answer was received. We wish you all the best.</p></section>
<?php elseif (!$o): ?>
  <section class="panel"><h1>This link is no longer valid</h1><p>The offer may have been answered already, or the link has expired. Please contact the Human Resources office that sent it to you.</p></section>
<?php else: ?>
  <section class="panel memo"><header class="memo__head"><img class="memo__logo" src="<?= e(brand_logo_url((int) $o['company_id'])) ?>" alt=""><strong><?= e($o['company_name']) ?></strong><span class="muted small">Job offer</span></header>
    <?= offer_letter_html($o, $types) ?></section>
  <?php if ($err): ?><div class="note note--warn" role="alert"><?= e($err) ?></div><?php endif; ?>
  <form method="post" class="panel emp-form" id="acceptForm">
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="t" value="<?= e($token) ?>"><input type="hidden" name="answer" value="accept"><input type="hidden" name="signature" id="sigData">
    <h2>Accept the offer</h2>
    <label class="field"><span class="field__label">Your full name</span><input class="input" name="signed_name" maxlength="150" required autocomplete="name" value="<?= e(trim($o['first_name'] . ' ' . $o['last_name'])) ?>"></label>
    <div class="field"><span class="field__label">Your signature</span><canvas class="sig-pad" id="sigPad" width="600" height="180" aria-label="Signature box: draw your signature"></canvas>
      <button type="button" class="btn btn--ghost btn--sm" id="sigClear">Clear</button></div>
    <label class="check"><input type="checkbox" name="agree" value="1" required> I have read the offer and I accept the terms above.</label>
    <button class="btn btn--primary" type="submit">Accept and sign</button>
  </form>
  <form method="post" class="panel emp-form">
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="t" value="<?= e($token) ?>"><input type="hidden" name="answer" value="decline">
    <details><summary>Decline the offer</summary>
      <label class="field"><span class="field__label">Reason (optional)</span><input class="input" name="reason" maxlength="500"></label>
      <button class="btn btn--ghost" type="submit" onclick="return confirm('Decline this job offer?')">Decline</button></details>
  </form>
  <script>
  (() => {
    const c = document.getElementById("sigPad"), x = c.getContext("2d"); let drawing = false, drawn = false;
    x.lineWidth = 2.4; x.lineCap = "round"; x.strokeStyle = "#111";
    const pos = (e) => { const r = c.getBoundingClientRect(); const t = e.touches ? e.touches[0] : e; return [(t.clientX - r.left) * c.width / r.width, (t.clientY - r.top) * c.height / r.height]; };
    const start = (e) => { drawing = true; const [a, b] = pos(e); x.beginPath(); x.moveTo(a, b); e.preventDefault(); };
    const move = (e) => { if (!drawing) return; const [a, b] = pos(e); x.lineTo(a, b); x.stroke(); drawn = true; e.preventDefault(); };
    const end = () => { drawing = false; };
    c.addEventListener("mousedown", start); c.addEventListener("mousemove", move); window.addEventListener("mouseup", end);
    c.addEventListener("touchstart", start, { passive: false }); c.addEventListener("touchmove", move, { passive: false }); c.addEventListener("touchend", end);
    document.getElementById("sigClear").addEventListener("click", () => { x.clearRect(0, 0, c.width, c.height); drawn = false; });
    document.getElementById("acceptForm").addEventListener("submit", (e) => {
      if (!drawn) { e.preventDefault(); alert("Please draw your signature in the box."); return; }
      document.getElementById("sigData").value = c.toDataURL("image/png");
    });
  })();
  </script>
<?php endif; ?>
</main>
</body>
</html>
