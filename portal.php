<?php
/**
 * portal.php?t=TOKEN — the applicant uploads the pre-employment requirements of their position (no account needed).
 * Shows each requirement (required / optional) with the status of the upload; verified items cannot be replaced; a rejected
 * item shows HR's remark and can be uploaded again. HR is notified of every upload.
 * Security: see includes/portal_lib.php (hashed 30-day link, rate limits, CSRF, content-checked uploads, no cache / framing / Referer).
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/portal_lib.php';
require_once __DIR__ . '/includes/brand.php';
require_once __DIR__ . '/includes/recruit_lib.php';
require_once __DIR__ . '/includes/uploads.php';

require_once __DIR__ . '/includes/edition.php';
app_module_guard();                                   // turned off in the Payroll + FaceBio edition
start_session();
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
$ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
if (!rate_limit('portal:' . $ip, 60, 60)) { http_response_code(429); exit('Too many requests. Please wait a minute.'); }

$token = (string) ($_GET['t'] ?? $_POST['t'] ?? '');
$app = portal_by_token($token);
$msg = null; $bad = null;

if ($app && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $rid = (int) ($_POST['requirement_id'] ?? 0);
    $reqs = array_column(portal_requirements($app), null, 'id');
    $up = portal_uploads((int) $app['id']);
    if (!csrf_valid($_POST['csrf_token'] ?? null)) $bad = 'The page expired. Please try again.';
    elseif (!rate_limit('portal-up:' . $ip, 30, 3600)) $bad = 'Too many uploads. Please try again later.';
    elseif (!isset($reqs[$rid])) $bad = 'Unknown requirement.';
    elseif (($up[$rid]['status'] ?? '') === 'verified') $bad = 'This requirement is already verified.';
    else {
        [$tmp, $ext, $size, $upErr] = check_upload('file', ['pdf', 'jpg', 'png'], null, 5 * 1024 * 1024);
        if ($upErr || !$tmp) $bad = $upErr ?: 'Choose the file to upload (PDF, JPG or PNG, up to 5 MB).';
        else {
            $moved = [];
            try {
                $rel = save_upload($tmp, $ext, 'recruitment/applications/' . (int) $app['id'], 'req-' . $rid, $moved);
                db_exec('INSERT INTO applicant_documents (application_id, requirement_id, doc_type, file_path, original_name, mime_type, file_size) VALUES (?, ?, \'requirement\', ?, ?, ?, ?)',
                        [(int) $app['id'], $rid, $rel, limit_text((string) ($_FILES['file']['name'] ?? 'file'), 200), $ext === 'pdf' ? 'application/pdf' : ($ext === 'png' ? 'image/png' : 'image/jpeg'), $size]);
                comm_log((int) $app['applicant_id'], (int) $app['id'], 'other', 'in', 'Uploaded a requirement through the portal: ' . $reqs[$rid]['name'] . '.', null);
                foreach (hr_user_ids((int) $app['company_id']) as $u) notify_user($u, (int) $app['company_id'], 'recruitment', 'Requirement uploaded: ' . $app['first_name'] . ' ' . $app['last_name'], $reqs[$rid]['name'], 'recruitment.php?app=' . (int) $app['id'] . '#requirements', 'pt_up:' . (int) $app['id'] . ':' . $rid . ':' . date('YmdH'));
                audit((int) $app['company_id'], null, 'applicant_documents', (int) db()->insert_id, 'uploaded_by_applicant', ['requirement' => $reqs[$rid]['name'], 'ip' => $ip]);
                $msg = $reqs[$rid]['name'] . ' uploaded. HR will check it.';
            } catch (Throwable $ex) {
                foreach ($moved as $m) @unlink($m);
                error_log('portal upload: ' . $ex->getMessage());
                $bad = 'The file could not be saved. Please try again.';
            }
        }
    }
}
$reqs = $app ? portal_requirements($app) : [];
$up = $app ? portal_uploads((int) $app['id']) : [];
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">
<title>Pre-employment requirements</title>
<?= brand_head() ?>
<?= theme_head(false) ?>
</head>
<body class="offer-page">
<main class="offer-wrap">
<?php if (!$app): ?>
  <section class="panel"><h1>This link is no longer valid</h1><p>It may have expired or been replaced by a newer link. Please contact the Human Resources office that sent it.</p></section>
<?php else: $done = count(array_filter($reqs, fn ($r) => (int) $r['is_required'] && isset($up[(int) $r['id']]) && $up[(int) $r['id']]['status'] !== 'rejected')); $need = count(array_filter($reqs, fn ($r) => (int) $r['is_required'])); ?>
  <section class="panel"><img class="portal-logo" src="<?= e(brand_logo_url((int) $app['company_id'])) ?>" alt=""><h1>Pre-employment requirements</h1>
    <p><?= e($app['first_name'] . ' ' . $app['last_name']) ?> · <?= e($app['position']) ?> · <?= e($app['company_name']) ?></p>
    <p class="muted small">Upload a clear scan or photo of each document (PDF, JPG or PNG, up to 5 MB). This link works until <?= e(date('F j, Y', strtotime($app['token_expires_at']))) ?>.</p>
    <div class="late-meter"><div class="late-meter__head"><span>Required documents submitted</span><strong><?= $done ?> of <?= $need ?></strong></div><div class="late-meter__bar"><span style="width: <?= $need ? (int) round($done / $need * 100) : 100 ?>%"></span></div></div>
  </section>
  <?php if ($msg): ?><div class="note note--ok" role="status"><?= e($msg) ?></div><?php endif; ?>
  <?php if ($bad): ?><div class="note note--warn" role="alert"><?= e($bad) ?></div><?php endif; ?>
  <section class="panel"><ul class="portal-reqs">
    <?php foreach ($reqs as $r): $u = $up[(int) $r['id']] ?? null; $st = $u['status'] ?? null; ?>
      <li><div><strong><?= e($r['name']) ?></strong> <span class="muted small"><?= (int) $r['is_required'] ? 'Required' : 'Optional' ?> · <?= e($r['category']) ?></span>
        <?php if ($u): ?><br><span class="chip chip--<?= APPDOC_STATUS[$st][1] ?? 'muted' ?> chip--xs"><?= e(APPDOC_STATUS[$st][0] ?? $st) ?></span> <span class="muted small"><?= e(date('M j, Y', strtotime($u['uploaded_at']))) ?></span><?= $st === 'rejected' && $u['remarks'] ? '<br><span class="small neg">' . e($u['remarks']) . '</span>' : '' ?><?php endif; ?></div>
        <?php if ($st !== 'verified'): ?>
          <form method="post" action="portal.php" enctype="multipart/form-data" class="portal-up"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="t" value="<?= e($token) ?>"><input type="hidden" name="requirement_id" value="<?= (int) $r['id'] ?>">
            <input class="input" type="file" name="file" accept="application/pdf,image/jpeg,image/png" required aria-label="File for <?= e($r['name']) ?>"><button class="btn btn--primary btn--sm" type="submit"><?= $u ? 'Replace' : 'Upload' ?></button></form>
        <?php endif; ?></li>
    <?php endforeach; ?>
  </ul></section>
<?php endif; ?>
</main>
</body>
</html>
