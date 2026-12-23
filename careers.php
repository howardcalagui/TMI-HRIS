<?php
/**
 * careers.php — public job openings and online application (no account needed).
 *   (no params)      posted vacancies of every company
 *   ?job=ID          one vacancy: posting, qualifications, required documents, application form
 * The application creates (or reuses, by e-mail) the applicant and a new application of the requisition (status New); the résumé
 * is stored with the application; HR is notified. A public application never changes an existing applicant's details.
 * Security: rate limits per IP, CSRF token, hidden honeypot field and a signed time check (bots), PDF résumé checked by content,
 * Data Privacy Act consent required, duplicate applications refused, never cached or framed.
 */
declare(strict_types=1);
define('ALLOW_INDEXING', true);   // public job posts may appear in search engines and link previews
require_once __DIR__ . '/includes/portal_lib.php';
require_once __DIR__ . '/includes/brand.php';
require_once __DIR__ . '/includes/talent_lib.php';
require_once __DIR__ . '/includes/recruit_lib.php';
require_once __DIR__ . '/includes/uploads.php';

require_once __DIR__ . '/includes/edition.php';
app_module_guard();                                   // turned off in the Payroll + FaceBio edition
start_session();
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store, private');
portal_schema();
$ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
if (!rate_limit('careers:' . $ip, 60, 60)) { http_response_code(429); exit('Too many requests. Please wait a minute.'); }

$jobs = db_rows("SELECT r.id, r.requisition_no, r.vacancies, r.employment_type, r.schedule, r.posting_text, r.min_qualifications, r.preferred_qualifications, r.required_documents,
                        r.required_start_date, p.title, ou.name AS dept, wl.name AS location, c.name AS company, c.id AS company_id
                 FROM job_requisitions r JOIN positions p ON p.id = r.position_id JOIN companies c ON c.id = r.company_id
                 LEFT JOIN org_units ou ON ou.id = r.department_id LEFT JOIN work_locations wl ON wl.id = r.work_location_id
                 WHERE r.status = 'posted' ORDER BY r.posted_at DESC, r.id DESC");
$byId = array_column($jobs, null, 'id');
$job = isset($byId[(int) ($_GET['job'] ?? 0)]) ? $byId[(int) $_GET['job']] : null;
$done = null; $err = []; $v = [];

/** Signed form time (bots submit instantly; forms older than 2 hours are refused). */
$formStamp = function (): string { $t = (string) time(); return $t . '.' . hash_hmac('sha256', $t, session_id() . 'careers'); };
$stampOk = function (string $s): bool {
    [$t, $mac] = array_pad(explode('.', $s, 2), 2, '');
    if (!ctype_digit($t) || !hash_equals(hash_hmac('sha256', $t, session_id() . 'careers'), $mac)) return false;
    $age = time() - (int) $t;
    return $age >= 3 && $age <= 7200;
};

if ($job && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $v = ['first' => trim(limit_text((string) ($_POST['first_name'] ?? ''), 100)), 'last' => trim(limit_text((string) ($_POST['last_name'] ?? ''), 100)),
          'email' => trim(limit_text((string) ($_POST['email'] ?? ''), 150)), 'mobile' => trim(limit_text((string) ($_POST['mobile_no'] ?? ''), 30)),
          'address' => trim(limit_text((string) ($_POST['address'] ?? ''), 300)), 'source' => (string) ($_POST['source'] ?? 'website'),
          'referred' => trim(limit_text((string) ($_POST['referred_by'] ?? ''), 150))];
    if (!csrf_valid($_POST['csrf_token'] ?? null) || !$stampOk((string) ($_POST['ts'] ?? '')) || (string) ($_POST['website'] ?? '') !== '') {
        $err['form'] = 'The form expired. Please try again.';
    } elseif (!rate_limit('careers-apply:' . $ip, 5, 3600)) {
        $err['form'] = 'Too many applications from this network. Please try again later.';
    } else {
        if ($v['first'] === '' || $v['last'] === '') $err['name'] = 'Enter your first and last name.';
        if (!filter_var($v['email'], FILTER_VALIDATE_EMAIL)) $err['email'] = 'Enter a valid e-mail address.';
        if (!preg_match('/^[0-9 +()\-]{7,30}$/', $v['mobile'])) $err['mobile'] = 'Enter your mobile number.';
        if (!in_array($v['source'], ['website', 'facebook', 'job_portal', 'referral', 'other'], true)) $v['source'] = 'website';
        if (empty($_POST['consent'])) $err['consent'] = 'Please agree to the processing of your personal data to apply.';
        [$tmp, $ext, $size, $upErr] = check_upload('resume', ['pdf'], null, 5 * 1024 * 1024);
        if ($upErr || !$tmp) $err['resume'] = $upErr ?: 'Attach your résumé (PDF, up to 5 MB).';
    }
    if (!$err) {
        $cid = (int) $job['company_id'];
        $existing = db_row('SELECT id FROM applicants WHERE company_id = ? AND email = ?', [$cid, $v['email']]);
        if ($existing && db_value('SELECT 1 FROM applications WHERE applicant_id = ? AND requisition_id = ?', [(int) $existing['id'], (int) $job['id']])) {
            $err['form'] = 'You have already applied for this position. HR will contact you.';
        }
    }
    if (!$err) {
        $moved = [];
        db()->begin_transaction();
        try {
            if ($existing) $apId = (int) $existing['id'];   // existing applicant: their record is not changed by a public form
            else {
                db_exec('INSERT INTO applicants (company_id, applicant_no, first_name, last_name, email, mobile_no, address, source, profile) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                        [$cid, talent_next_no('applicants', 'applicant_no', 'APL'), $v['first'], $v['last'], $v['email'], $v['mobile'], $v['address'] ?: null, $v['source'],
                         json_encode(['consent' => ['given_at' => date('c'), 'ip' => $ip, 'text' => 'Data Privacy Act consent on the careers page'], 'referred_by' => $v['referred']], JSON_UNESCAPED_UNICODE)]);
                $apId = (int) db()->insert_id;
            }
            db_exec("INSERT INTO applications (applicant_id, requisition_id, applied_at, status, notes) VALUES (?, ?, CURDATE(), 'new', ?)",
                    [$apId, (int) $job['id'], 'Applied online' . ($v['referred'] ? ' · referred by ' . $v['referred'] : '') . ($existing ? ' · returning applicant (details not changed)' : '')]);
            $appId = (int) db()->insert_id;
            db_exec("INSERT INTO application_status_history (application_id, from_status, to_status, changed_by) VALUES (?, NULL, 'new', NULL)", [$appId]);
            $rel = save_upload($tmp, $ext, 'recruitment/applications/' . $appId, 'resume', $moved);
            db_exec("INSERT INTO applicant_documents (application_id, doc_type, file_path, original_name, mime_type, file_size) VALUES (?, 'resume', ?, ?, 'application/pdf', ?)",
                    [$appId, $rel, limit_text((string) ($_FILES['resume']['name'] ?? 'resume.pdf'), 200), $size]);
            if (!$existing) db_exec('UPDATE applicants SET resume_path = ? WHERE id = ?', [$rel, $apId]);
            db()->commit();
        } catch (Throwable $ex) {
            db()->rollback(); foreach ($moved as $m) @unlink($m);
            error_log('careers apply: ' . $ex->getMessage());
            $err['form'] = 'Your application could not be saved. Please try again.';
        }
        if (!$err) {
            $ref = db_value('SELECT applicant_no FROM applicants WHERE id = ?', [$apId]);
            comm_log($apId, $appId, 'other', 'in', 'Applied online for ' . $job['title'] . ' (' . $job['requisition_no'] . ').', null);
            foreach (hr_user_ids($cid) as $u) notify_user($u, $cid, 'recruitment', 'New online applicant: ' . $v['first'] . ' ' . $v['last'], $job['title'] . ' · ' . $job['requisition_no'], 'recruitment.php?app=' . $appId, 'rc_online:' . $appId);
            audit($cid, null, 'applications', $appId, 'applied_online', ['ip' => $ip, 'returning' => (bool) $existing]);
            applicant_mail(['email' => $v['email'], 'applicant_id' => $apId, 'app_id' => $appId], 'We received your application — ' . $job['title'],
                           "Dear {$v['first']},\n\nThank you for applying for {$job['title']} at " . rtrim($job['company'], '.') . ". Your reference number is $ref.\n\n"
                           . "Our HR team will review your application and contact you if you are shortlisted.\n\n— " . rtrim($job['company'], '.') . ' Human Resources', 'application_received', null);
            $done = ['ref' => $ref, 'title' => $job['title']];
        }
    }
}
$company = $jobs[0]['company'] ?? (string) db_value('SELECT name FROM companies ORDER BY id LIMIT 1');
$types = []; foreach (db_rows('SELECT code, name FROM employment_types') as $t) $types[$t['code']] = $t['name'];
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $job ? e($job['title']) . ' · ' : '' ?>Careers · <?= e($company) ?></title>
<?php $ogDesc = $job ? mb_strimwidth(trim(preg_replace('/\s+/', ' ', strip_tags((string) ($job['posting_text'] ?: $job['min_qualifications'] ?: '')))) ?: ('Apply online for ' . $job['title'] . ' at ' . rtrim($company, '.') . '.'), 0, 180, '…')
                         : 'Open positions at ' . rtrim($company, '.') . '. View the qualifications and apply online.'; ?>
<?= brand_head($ogDesc, ['title' => ($job ? $job['title'] . ' · ' : '') . 'Careers · ' . $company, 'description' => $ogDesc,
                         'path' => 'careers.php' . ($job ? '?job=' . (int) $job['id'] : '')]) ?>
<?= theme_head(false) ?>
</head>
<body class="offer-page">
<main class="offer-wrap">
  <header class="careers-head"><a href="careers.php"><img class="careers-logo" src="<?= e(brand_logo_url(isset($jobs[0]) ? (int) $jobs[0]['company_id'] : null)) ?>" alt=""><strong><?= e($company) ?></strong> · Careers</a></header>
<?php if ($done): ?>
  <section class="panel"><h1>Thank you for applying!</h1><p>Your application for <strong><?= e($done['title']) ?></strong> was received. Your reference number is <strong class="mono"><?= e((string) $done['ref']) ?></strong>.</p>
    <p class="muted">Our HR team will review it and contact you if you are shortlisted. <a href="careers.php">See other openings</a></p></section>
<?php elseif ($job): ?>
  <p class="crumbs"><a href="careers.php">All openings</a></p>
  <section class="panel"><h1><?= e($job['title']) ?></h1>
    <p class="muted"><?= e(implode(' · ', array_filter([$job['company'], $job['dept'], $job['location'], $types[$job['employment_type']] ?? ucwords(str_replace('_', ' ', (string) $job['employment_type'])), $job['schedule']]))) ?></p>
    <?php if ($job['posting_text']): ?><div class="wrap"><?= nl2br(e($job['posting_text'])) ?></div><?php endif; ?>
    <?php foreach (['min_qualifications' => 'Qualifications', 'preferred_qualifications' => 'Preferred', 'required_documents' => 'Documents to prepare'] as $k => $l): if (!$job[$k]) continue; ?>
      <h3 class="mt-3"><?= e($l) ?></h3><p class="wrap"><?= nl2br(e($job[$k])) ?></p><?php endforeach; ?>
  </section>
  <?php if (!empty($err['form'])): ?><div class="note note--warn" role="alert"><?= e($err['form']) ?></div><?php endif; ?>
  <form method="post" action="careers.php?job=<?= (int) $job['id'] ?>" enctype="multipart/form-data" class="panel emp-form" novalidate>
    <h2>Apply for this position</h2>
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="ts" value="<?= e($formStamp()) ?>">
    <div class="hp" aria-hidden="true"><label>Website <input name="website" tabindex="-1" autocomplete="off"></label></div>
    <div class="form-grid"><label class="field"><span class="field__label">First name</span><input class="input" name="first_name" maxlength="100" required autocomplete="given-name" value="<?= e($v['first'] ?? '') ?>"></label>
      <label class="field"><span class="field__label">Last name</span><input class="input" name="last_name" maxlength="100" required autocomplete="family-name" value="<?= e($v['last'] ?? '') ?>"></label></div>
    <?php if (!empty($err['name'])): ?><p class="field__error"><?= e($err['name']) ?></p><?php endif; ?>
    <div class="form-grid"><label class="field"><span class="field__label">E-mail</span><input class="input" type="email" name="email" maxlength="150" required autocomplete="email" value="<?= e($v['email'] ?? '') ?>"><?= !empty($err['email']) ? '<span class="field__error">' . e($err['email']) . '</span>' : '' ?></label>
      <label class="field"><span class="field__label">Mobile number</span><input class="input" type="tel" name="mobile_no" maxlength="30" required autocomplete="tel" value="<?= e($v['mobile'] ?? '') ?>"><?= !empty($err['mobile']) ? '<span class="field__error">' . e($err['mobile']) . '</span>' : '' ?></label></div>
    <label class="field"><span class="field__label">Address</span><input class="input" name="address" maxlength="300" autocomplete="street-address" value="<?= e($v['address'] ?? '') ?>"></label>
    <div class="form-grid"><label class="field"><span class="field__label">Where did you hear about us?</span><select class="input" name="source"><?= ui_options(['website' => 'Company website', 'facebook' => 'Facebook', 'job_portal' => 'Job portal', 'referral' => 'Referred by an employee', 'other' => 'Other'], $v['source'] ?? 'website') ?></select></label>
      <label class="field"><span class="field__label">Referred by (if any)</span><input class="input" name="referred_by" maxlength="150" value="<?= e($v['referred'] ?? '') ?>"></label></div>
    <label class="field"><span class="field__label">Résumé / CV (PDF, up to 5 MB)</span><input class="input" type="file" name="resume" accept="application/pdf" required><?= !empty($err['resume']) ? '<span class="field__error">' . e($err['resume']) . '</span>' : '' ?></label>
    <label class="check"><input type="checkbox" name="consent" value="1" required> I agree that <?= e($company) ?> collects and processes my personal data for this application, in accordance with the Data Privacy Act of 2012 (RA 10173). My data will be kept only as long as needed for recruitment.</label>
    <?php if (!empty($err['consent'])): ?><p class="field__error"><?= e($err['consent']) ?></p><?php endif; ?>
    <button class="btn btn--primary" type="submit">Submit application</button>
  </form>
<?php else: ?>
  <section class="panel"><h1>Job openings</h1>
    <?php if (!$jobs): ?><p class="empty">There are no openings right now. Please check again soon.</p><?php else: ?>
    <ul class="careers-list"><?php foreach ($jobs as $j): ?>
      <li><a href="careers.php?job=<?= (int) $j['id'] ?>"><strong><?= e($j['title']) ?></strong>
        <span class="muted small"><?= e(implode(' · ', array_filter([$j['company'], $j['dept'], $j['location'], $types[$j['employment_type']] ?? '']))) ?><?= (int) $j['vacancies'] > 1 ? ' · ' . (int) $j['vacancies'] . ' openings' : '' ?></span></a></li>
    <?php endforeach; ?></ul><?php endif; ?></section>
<?php endif; ?>
</main>
</body>
</html>
