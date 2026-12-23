<?php
/**
 * face_service.php — turns saved enrollment photos into face templates ("Processing" → "Enrolled").
 *   GET                      waiting enrollments, enrolled employees, recent rejections
 *   POST ?action=save (JSON) {employee_id, photos: {doc_id: {descriptor[128], score, faces} | {error}}, confirm_different?}
 *   POST action=reenroll      employee_id | all_flagged=1 — turn off templates so the person must enroll again
 * Enrollment check: every enrolled employee is tested against everyone else under the strict rules (face_lib.php).
 * The face model runs in this browser (assets/face.js); the server checks, averages, encrypts and stores.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/face_lib.php';

$user = require_login();
ensure_permissions();
require_permission('face.enroll');
$db = db();

if (($_GET['action'] ?? '') === 'save') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['ok' => false, 'message' => 'Use POST.'], 405);
    if (!csrf_valid($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) json_response(['ok' => false, 'message' => 'The page expired. Reload it.'], 419);
    $in = json_decode((string) file_get_contents('php://input'), true);
    $emp = is_array($in) ? find_employee_basic((int) ($in['employee_id'] ?? 0)) : null;
    if (!$emp || !in_array((int) $emp['company_id'], allowed_company_ids(), true)) json_response(['ok' => false, 'message' => 'Employee not found.'], 404);
    $pending = face_pending_photos((int) $emp['id']);
    if (!$pending) json_response(['ok' => false, 'message' => 'There are no photos waiting for this employee. Reload the page.'], 409);
    $photos = [];
    foreach ((array) ($in['photos'] ?? []) as $docId => $p) if (is_array($p)) $photos[(int) $docId] = $p;
    try {
        $res = face_build_template($emp, $pending, $photos, (int) $user['id'], !empty($in['confirm_different']));
        if (!$res['ok'] && empty($res['confirm'])) face_reject_batch($emp, $res['photos'], $res['message'], (int) $user['id']);
    } catch (Throwable $ex) {
        json_response(['ok' => false, 'message' => DEBUG ? 'Not saved: ' . $ex->getMessage() : 'Not saved. Try again.'], 500);
    }
    json_response($res);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'reprocess') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect('face_service.php#retake'); }
    $only = (int) ($_POST['employee_id'] ?? 0);
    $n = face_reprocess_rejected(allowed_company_ids(), $only ?: null, (int) $user['id']);
    flash($n ? 'ok' : 'bad', $n ? "$n registration" . ($n === 1 ? '' : 's') . ' moved back to "Waiting to process". Click Process all to check them with the current rules — the employees do not need to register again.'
                             : 'Nothing could be processed again (photo files missing, or fewer than ' . FACE_MIN_PHOTOS . ' photos). Those employees must register again.');
    redirect('face_service.php#fsPanel');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'datafix') {
    require_once __DIR__ . '/includes/face_audit_lib.php';
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect('face_service.php#audit'); }
    $code = (string) ($_POST['code'] ?? '');
    $codes = $code === 'safe' ? face_data_safe_codes() : [$code];
    $done = [];
    foreach ($codes as $c) { $n = face_data_fix($c, allowed_company_ids(), (int) $user['id']); if ($n) $done[] = $n; }
    flash($done ? 'ok' : 'bad', $done ? array_sum($done) . ' record(s) fixed. The audit below is up to date.' : 'Nothing to fix.');
    redirect('face_service.php#audit');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'threshold') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect('face_service.php#calibration'); }
    if (!is_super_admin()) { flash('bad', 'Only the Super Admin can change the match threshold.'); redirect('face_service.php#calibration'); }
    $v = face_set_threshold((float) ($_POST['threshold'] ?? 0.45), (int) $user['id'], (int) (allowed_company_ids()[0] ?? 0));
    flash('ok', 'Match threshold set to ' . number_format($v, 2) . '. It applies to enrollment, phone punches and the kiosk right away.');
    redirect('face_service.php#calibration');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'reenroll') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect('face_service.php'); }
    $check = face_enrollment_check(allowed_company_ids());
    $targets = [];
    if (!empty($_POST['all_flagged'])) {
        foreach ($check as $c) if (in_array($c['status'], ['clash', 'reenroll'], true)) $targets[$c['employee_id']] = $c;
    } else {
        foreach ($check as $c) if ($c['employee_id'] === (int) ($_POST['employee_id'] ?? 0)) $targets[$c['employee_id']] = $c;
    }
    $n = 0;
    foreach ($targets as $eid => $c) {
        if (face_require_reenroll($eid, (int) $user['id'], 'Enrollment check: ' . ($c['issues'] ? implode('; ', $c['issues']) : 'HR request'))) $n++;
    }
    flash($n ? 'ok' : 'bad', $n ? "$n employee" . ($n === 1 ? '' : 's') . ' must enroll again. Until then their punches are kept for HR review (selfie only).' : 'Nothing changed.');
    redirect('face_service.php#check');
}

// ---------------- Page ----------------
$cf = company_filter('e.company_id');
$cat = FACE_DOC_CATEGORY;
$waitingRows = db_rows("SELECT e.id, e.employee_no, e.first_name, e.last_name, p.title AS position_title, d.id AS doc_id, d.created_at, d.remarks
    FROM employee_documents d JOIN document_categories c ON c.id = d.category_id AND c.name = ?
    JOIN employees e ON e.id = d.employee_id LEFT JOIN positions p ON p.id = e.position_id
    WHERE d.status = 'for_verification' AND d.deleted_at IS NULL AND e.deleted_at IS NULL AND $cf
    ORDER BY d.created_at, d.id", [$cat]);
$waiting = [];
foreach ($waitingRows as $r) {
    $id = (int) $r['id'];
    $waiting[$id] ??= ['id' => $id, 'name' => $r['first_name'] . ' ' . $r['last_name'], 'no' => $r['employee_no'], 'position' => $r['position_title'], 'saved' => $r['created_at'], 'photos' => []];
    $pose = json_decode((string) $r['remarks'], true)['pose'] ?? null;
    $waiting[$id]['photos'][] = ['id' => (int) $r['doc_id'], 'pose' => is_string($pose) ? $pose : null];
}
$enrolled = face_enrollment_check(allowed_company_ids());
$byName = array_column(db_rows("SELECT t.id, u.name FROM face_templates t LEFT JOIN users u ON u.id = t.enrolled_by WHERE t.is_active = 1"), 'name', 'id');
$order = ['clash' => 0, 'reenroll' => 1, 'similar' => 2, 'ok' => 3];
usort($enrolled, fn ($a, $b) => [$order[$a['status']], $a['last_name']] <=> [$order[$b['status']], $b['last_name']]);
$counts = array_count_values(array_column($enrolled, 'status')) + ['ok' => 0, 'similar' => 0, 'reenroll' => 0, 'clash' => 0];
$flagged = $counts['clash'] + $counts['reenroll'];
$cal = face_calibration(allowed_company_ids());
require_once __DIR__ . '/includes/face_audit_lib.php';
$auditChecks = face_data_audit(allowed_company_ids());
$auditProblems = array_filter($auditChecks, fn ($c) => $c['rows'] && $c['severity'] !== 'info');
$unreadable = count(array_column($auditChecks, null, 'code')['undecryptable']['rows'] ?? []);
$activeTotal = (int) db_value('SELECT COUNT(DISTINCT t.employee_id) FROM face_templates t JOIN employees e ON e.id = t.employee_id WHERE t.is_active = 1 AND ' . $cf);
$safeCount = array_sum(array_map(fn ($c) => in_array($c['code'], face_data_safe_codes(), true) ? count($c['rows']) : 0, $auditChecks));
$pctf = fn ($x) => rtrim(rtrim(number_format($x * 100, 1), '0'), '.') . '%';
// Need a retake: the latest refused batch per employee (no newer template, nothing waiting), with its photos and reason
$rejRows = db_rows("SELECT e.id, e.employee_no, e.first_name, e.last_name, d.id AS doc_id, d.file_path, d.updated_at, d.remarks
    FROM employee_documents d JOIN document_categories c ON c.id = d.category_id AND c.name = ? JOIN employees e ON e.id = d.employee_id
    WHERE d.status = 'rejected' AND d.deleted_at IS NULL AND e.deleted_at IS NULL AND d.updated_at >= NOW() - INTERVAL 60 DAY AND $cf
      AND NOT EXISTS (SELECT 1 FROM face_templates t WHERE t.employee_id = e.id AND t.is_active = 1 AND t.created_at > d.updated_at)
      AND NOT EXISTS (SELECT 1 FROM employee_documents d2 WHERE d2.employee_id = e.id AND d2.category_id = d.category_id AND d2.status = 'for_verification' AND d2.deleted_at IS NULL)
    ORDER BY e.id, d.id DESC LIMIT 3000", [$cat]);
$rejected = [];
foreach ($rejRows as $r) {
    $id = (int) $r['id'];
    $rm = json_decode((string) $r['remarks'], true) ?: [];
    $batch = (string) ($rm['batch'] ?? substr((string) $r['updated_at'], 0, 16));
    if (!isset($rejected[$id])) $rejected[$id] = ['id' => $id, 'employee_no' => $r['employee_no'], 'name' => $r['first_name'] . ' ' . $r['last_name'],
        'last_name' => $r['last_name'], 'at' => $r['updated_at'], 'batch' => $batch, 'photos' => [], 'files_ok' => 0];
    if ($rejected[$id]['batch'] !== $batch) continue;           // older batches of the same employee
    $exists = is_file(rtrim(STORAGE_PATH, '/\\') . '/' . ltrim((string) $r['file_path'], '/\\'));
    $rejected[$id]['files_ok'] += $exists ? 1 : 0;
    array_unshift($rejected[$id]['photos'], ['id' => (int) $r['doc_id'], 'pose' => (string) ($rm['pose'] ?? ''), 'result' => (string) ($rm['face_result'] ?? ''), 'exists' => $exists]);
}
// Reason of the refusal: the latest audit entry for the employee (written since the first face release)
if ($rejected) {
    $ids = array_keys($rejected);
    foreach (db_rows("SELECT a.auditable_id, a.event, a.new_values FROM audit_logs a WHERE a.auditable_type = 'employees'
                      AND a.event IN ('face_enrollment_rejected', 'face_enroll_rejected') AND a.auditable_id IN (" . db_in(count($ids)) . ") ORDER BY a.id", $ids) as $a) {
        $v = json_decode((string) $a['new_values'], true) ?: [];
        $msg = (string) ($v['reason'] ?? $v['message'] ?? '');
        if ($msg !== '') $rejected[(int) $a['auditable_id']]['reason'] = $msg;
    }
}
usort($rejected, fn ($a, $b) => strcmp((string) $b['at'], (string) $a['at']));
$reprocessable = count(array_filter($rejected, fn ($r) => $r['files_ok'] >= FACE_MIN_PHOTOS));

layout_start('Face service', 'face_service');
?>
<section class="page-head"><div><h1>Face service</h1>
  <p class="muted">Turns the saved enrollment photos into a face template, so the employee can be recognized at check-in.</p></div>
  <div class="head-actions"><a class="btn btn--ghost" href="face_test.php" data-no-icon><?= icon('scan-face') ?>Accuracy test</a>
    <a class="btn btn--ghost" href="enroll.php">Enroll an employee</a></div></section>

<?php if ($unreadable): ?>
<div class="alert alert--bad mb-4" role="alert">
  <strong><?= $unreadable ?> of <?= $activeTotal ?> face registration<?= $activeTotal === 1 ? '' : 's' ?> cannot be read on this server.</strong>
  These employees cannot use face check-in. The encryption key file <code>storage/.face_key</code> is not the one they were registered with
  (new install, storage folder replaced, or database copied from another server). Copy the original <code>.face_key</code> from the old server or a backup
  into <code>storage/</code> — everything works again immediately. <a href="#audit">Details and options</a>
</div>
<?php endif; ?>
<div class="stat-grid stat-grid--6 mb-5">
  <a class="stat stat--link" href="#fsPanel"><span class="stat__icon bg-amber-50 text-amber-600"><?= icon('clock') ?></span><div><p class="stat__label">Waiting to process</p><p class="stat__value"><?= count($waiting) ?></p></div></a>
  <a class="stat stat--link" href="#check" data-check-filter="working"><span class="stat__icon bg-emerald-50 text-emerald-600"><?= icon('check-circle') ?></span><div><p class="stat__label">Enrolled (OK)</p><p class="stat__value"><?= $counts['ok'] + $counts['similar'] ?> <span class="muted small">of <?= $activeTotal ?></span></p></div></a>
  <a class="stat stat--link" href="#retake"><span class="stat__icon bg-red-50 text-red-600"><?= icon('x-circle') ?></span><div><p class="stat__label">Need a retake</p><p class="stat__value"><?= count($rejected) ?></p></div></a>
  <a class="stat stat--link" href="#check" data-check-filter="flagged"><span class="stat__icon bg-red-50 text-red-600"><?= icon('alert-triangle') ?></span><div><p class="stat__label">Enrollments to fix</p><p class="stat__value"><?= $flagged ?></p></div></a>
  <a class="stat stat--link" href="#audit"><span class="stat__icon bg-amber-50 text-amber-600"><?= icon('shield') ?></span><div><p class="stat__label">Data audit findings</p><p class="stat__value"><?= array_sum(array_map(fn ($c) => count($c['rows']), $auditProblems)) ?></p></div></a>
  <a class="stat stat--link" href="#calibration"><span class="stat__icon bg-blue-50 text-blue-600"><?= icon('sliders') ?></span><div><p class="stat__label">Match threshold (strict)</p><p class="stat__value"><?= e(number_format(face_threshold(), 2)) ?></p></div></a>
</div>

<section class="panel" id="fsPanel" data-csrf="<?= e(csrf_token()) ?>">
  <div class="panel__head"><h2>Waiting to process <span class="count"><?= count($waiting) ?></span></h2>
    <?php if ($waiting): ?><button type="button" class="btn btn--primary btn--sm" id="fsAll" data-no-icon><?= icon('play') ?><span class="btn__label">Process all</span></button><?php endif; ?></div>
  <p class="engine" id="fsEngine" role="status"><span class="engine__dot"></span><span id="fsEngineText">Face engine loads when you start processing (about 12 MB the first time).</span></p>
  <?php if (!$waiting): ?>
    <p class="empty">Nothing is waiting. New enrollments appear here after the photos are saved on the Face enrollment page.</p>
  <?php else: ?>
  <div class="grid gap-4">
    <?php foreach ($waiting as $w): ?>
    <article class="fs-item" data-employee="<?= $w['id'] ?>" data-photos='<?= e(json_encode(array_column($w['photos'], 'id'))) ?>'>
      <div class="fs-item__head">
        <div class="min-w-0"><p class="fs-item__name"><a href="employee_profile.php?id=<?= $w['id'] ?>"><?= e($w['name']) ?></a></p>
          <p class="fs-item__meta"><span class="mono"><?= e($w['no']) ?></span><?= $w['position'] ? ' · ' . e($w['position']) : '' ?> · saved <?= e(date('M j, Y g:i A', strtotime($w['saved']))) ?></p></div>
        <button type="button" class="btn btn--ghost btn--sm fs-run" data-no-icon><?= icon('play') ?><span class="btn__label">Process</span></button>
      </div>
      <ul class="fs-photos">
        <?php foreach ($w['photos'] as $i => $p): ?>
          <li class="fs-photo" data-doc="<?= $p['id'] ?>">
            <a href="private_file.php?doc=<?= $p['id'] ?>" target="_blank" rel="noopener"><img src="private_file.php?doc=<?= $p['id'] ?>" alt="Enrollment photo <?= $i + 1 ?>" loading="lazy"></a>
            <span class="fs-photo__label"><?= e($p['pose'] ? ucwords(str_replace('_', ' ', $p['pose'])) : 'Photo ' . ($i + 1)) ?></span>
            <span class="fs-photo__result">Waiting</span>
          </li>
        <?php endforeach; ?>
      </ul>
      <div class="fs-item__result" role="status" aria-live="polite"></div>
    </article>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</section>

<section class="panel" id="audit">
  <div class="panel__head"><h2>Enrollment data audit <span class="count"><?= array_sum(array_map(fn ($c) => count($c['rows']), $auditProblems)) ?></span></h2>
    <?php if ($safeCount): ?>
    <form method="post" action="face_service.php" class="js-confirm" data-confirm="Fix the <?= $safeCount ?> safe problem(s)? Templates of deleted/separated employees and extra copies are switched off, wrong companies corrected, and broken waiting batches closed. Nothing is deleted.">
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="datafix"><input type="hidden" name="code" value="safe">
      <button class="btn btn--primary btn--sm" data-no-icon>Fix all safe problems (<?= $safeCount ?>)</button></form>
    <?php endif; ?></div>
  <p class="muted small">Checks every face registration in the database: encryption key, duplicates, separated employees, company, consent,
    look-alikes, failed punches and stuck photos. Same report on the server: <code>php tools/face_audit.php</code>.</p>
  <ul class="audit-list">
    <?php foreach ($auditChecks as $c): $n = count($c['rows']); ?>
    <li class="audit-item audit-item--<?= $n ? e($c['severity']) : 'ok' ?>">
      <details<?= $n && $c['severity'] === 'bad' ? ' open' : '' ?>>
        <summary><span class="badge <?= !$n ? 'badge--ok' : ($c['severity'] === 'bad' ? 'badge--bad' : ($c['severity'] === 'warn' ? 'badge--warn' : '')) ?>"><?= $n ?: 'OK' ?></span>
          <?= e($c['title']) ?></summary>
        <?php if ($n): ?>
        <p class="small"><?= e($c['detail']) ?></p>
        <div class="table-wrap"><table class="data data--compact"><thead><tr><th scope="col">Employee</th><th scope="col">Finding</th></tr></thead><tbody>
          <?php foreach (array_slice($c['rows'], 0, 100) as $r): ?><tr><td><?php if ($r[0] > 0): ?><a class="emp-name" href="employee_profile.php?id=<?= (int) $r[0] ?>"><?= e($r[2]) ?></a><?php else: ?><span class="emp-name"><?= e($r[2]) ?></span><?php endif; ?><span class="emp-no"><?= e($r[1]) ?></span></td><td class="small"><?= e($r[3]) ?></td></tr><?php endforeach; ?>
        </tbody></table></div>
        <?php if ($n > 100): ?><p class="muted small">… and <?= $n - 100 ?> more (full list: <code>php tools/face_audit.php --csv=file.csv</code>).</p><?php endif; ?>
        <?php if ($c['fix']): ?>
        <form method="post" action="face_service.php" class="inline-form js-confirm" data-confirm="<?= e($c['fix']) ?> for <?= $n ?> employee(s)? Recorded in the audit log; nothing is deleted.">
          <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="datafix"><input type="hidden" name="code" value="<?= e($c['code']) ?>">
          <button class="btn btn--ghost btn--sm"><?= e($c['fix']) ?></button></form>
        <?php endif; ?>
        <?php endif; ?>
      </details>
    </li>
    <?php endforeach; ?>
  </ul>
</section>

<section class="panel" id="calibration">
  <h2>Accuracy calibration</h2>
  <?php if (!$cal): ?>
  <p class="muted small">Shown after at least 3 employees are registered with the current version (photos kept for the strict check). It measures how far apart the faces of
    <em>your</em> employees really are, and suggests the match threshold that fits them.</p>
  <?php else: $T = face_threshold(); ?>
  <p class="small">Measured from <strong><?= $cal['people'] ?> employees</strong> (<?= $cal['photos'] ?> enrollment photos). Distance: 0 = identical.</p>
  <dl class="kv small">
    <div><dt>Same person (photo vs own other photos)</dt><dd>usually <?= number_format($cal['same_median'], 2) ?>, 95% within <?= number_format($cal['same_p95'], 2) ?></dd></div>
    <div><dt>Different employees (photo vs nearest other)</dt><dd>usually <?= number_format($cal['other_median'], 2) ?>, closest 5% at <?= number_format($cal['other_p05'], 2) ?>, closest of all <?= number_format($cal['other_min'], 2) ?></dd></div>
    <div><dt>Current threshold <?= number_format($T, 2) ?></dt><dd><?= $pctf($cal['same_refused']) ?> of genuine photos would need a retry · <?= $pctf($cal['other_accepted']) ?> of other-person photos fall inside the threshold (still stopped by the "nobody else as close" rule)</dd></div>
    <div><dt>Recommended <?= number_format($cal['recommended'], 2) ?></dt><dd><?= $pctf($cal['same_refused_at_rec']) ?> retries · <?= $pctf($cal['other_accepted_at_rec']) ?> inside</dd></div>
  </dl>
  <?php if ($cal['overlap']): ?><p class="small text-amber-700">Some employees' faces are as close to each other as to themselves. Those show as "Similar face" below; the check-in rule
    "the claimed person must be clearly the closest" protects them, but they may need a retry. Re-enrolling them in good light helps.</p><?php endif; ?>
  <p class="muted small">Enrollment photos include turned and tilted poses, so real check-in selfies (facing the camera) do better than these numbers.</p>
  <?php if (is_super_admin()): ?>
  <form method="post" action="face_service.php" class="inline-form js-confirm" data-confirm="Change the match threshold? It applies to enrollment, phone punches and the kiosk right away.">
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="threshold">
    <label class="small">Match threshold <input class="input input--sm" type="number" name="threshold" min="0.38" max="0.55" step="0.01" value="<?= e(number_format($T, 2)) ?>" style="width: 6rem"></label>
    <button class="btn btn--ghost btn--sm">Save</button>
    <?php if (abs($cal['recommended'] - $T) >= 0.01): ?><button class="btn btn--primary btn--sm" name="threshold" value="<?= e(number_format($cal['recommended'], 2)) ?>">Use recommended <?= number_format($cal['recommended'], 2) ?></button><?php endif; ?>
    <span class="muted small">Lower = stricter. Range 0.38–0.55.</span>
  </form>
  <?php endif; ?>
  <?php endif; ?>
</section>

<section class="panel" id="check">
  <div class="panel__head"><h2>Enrollment check <span class="count"><?= count($enrolled) ?></span></h2>
    <?php if ($flagged): ?>
    <form method="post" action="face_service.php" class="js-confirm" data-confirm="Turn off the face template of the <?= $flagged ?> flagged employee<?= $flagged === 1 ? '' : 's' ?>? They must register again; until then their punches are kept for HR review.">
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="reenroll"><input type="hidden" name="all_flagged" value="1">
      <button class="btn btn--danger btn--sm" data-no-icon><?= icon('refresh') ?>Require re-enrollment for all <?= $flagged ?> flagged</button></form>
    <?php endif; ?></div>
  <p class="muted small">Every enrolled face is tested against everyone else in the company with the strict rules used at check-in.
    <strong>Recognized as someone else</strong> = some of this person's own photos would be accepted for another employee: re-enroll both.
    <strong>Re-enroll</strong> = old 5-photo enrollment (made before the strict update), too few or poor photos.
    <strong>Similar face</strong> = works; close to another employee, so each must be clearly closer to their own face at check-in.</p>
  <p class="chip-row mb-3" id="checkFilters">
    <button type="button" class="chip is-active" data-check-filter="all">All <?= count($enrolled) ?></button>
    <button type="button" class="chip chip--bad" data-check-filter="clash">Recognized as someone else <?= $counts['clash'] ?></button>
    <button type="button" class="chip chip--warn" data-check-filter="reenroll">Re-enroll <?= $counts['reenroll'] ?></button>
    <button type="button" class="chip" data-check-filter="similar">Similar face <?= $counts['similar'] ?></button>
    <button type="button" class="chip chip--ok" data-check-filter="ok">OK <?= $counts['ok'] ?></button></p>
  <?php if (!$enrolled): ?><p class="empty"><?= $unreadable ? "No registration can be read on this server — see the warning at the top." : "No one is enrolled yet." ?></p><?php else: ?>
  <div class="table-wrap"><table class="data" id="checkTable" data-datatable data-order='[]'>
    <thead><tr><th scope="col">Employee</th><th scope="col">Status</th><th scope="col">Template quality</th><th scope="col" class="col-opt">Photos</th>
      <th scope="col" class="col-opt">Nearest other employee</th><th scope="col">Enrolled</th><th scope="col" class="no-sort"><span class="sr-only">Actions</span></th></tr></thead>
    <tbody><?php foreach ($enrolled as $t): $q = (int) round($t['quality'] * 100);
      $badge = ['clash' => ['badge--bad', 'Recognized as someone else'], 'reenroll' => ['badge--warn', 'Re-enroll'], 'similar' => ['', 'Similar face'], 'ok' => ['badge--ok', 'OK']][$t['status']];
      $sep = $t['nearest'] ? (float) $t['nearest']['distance'] : null; ?><tr>
      <td><a class="emp-name" href="employee_profile.php?id=<?= $t['employee_id'] ?>"><?= e($t['last_name'] . ', ' . $t['first_name']) ?></a><span class="emp-no"><?= e($t['employee_no']) ?></span></td>
      <td data-order="<?= $order[$t['status']] ?>" data-search="st-<?= e($t['status']) ?><?= in_array($t['status'], ['clash', 'reenroll'], true) ? ' st-flagged' : '' ?><?= in_array($t['status'], ['ok', 'similar'], true) ? ' st-working' : '' ?> <?= e(implode(' ', $t['issues'])) ?>"><span class="badge <?= $badge[0] ?>"><?= e($badge[1]) ?></span>
        <?php if ($t['issues']): ?><span class="emp-no"><?= e(implode(' · ', $t['issues'])) ?></span><?php endif; ?></td>
      <td data-order="<?= $q ?>"><span class="meter-inline"><span style="width: <?= $q ?>%" class="<?= $q >= 75 ? 'is-good' : ($q >= 55 ? 'is-fair' : 'is-poor') ?>"></span></span> <?= $q ?>%</td>
      <td class="col-opt" data-order="<?= $t['samples'] ?>"><?= $t['samples'] ? $t['self_ok'] . ' of ' . $t['samples'] . ' pass' : 'Old (no photos kept)' ?></td>
      <td class="col-opt" data-order="<?= $sep ?? 9 ?>"><?php if ($t['nearest']): ?><a href="face_test.php?employee=<?= (int) $t['nearest']['employee_id'] ?>"><?= e($t['nearest']['name']) ?></a><span class="emp-no"><?= e($t['nearest']['employee_no']) ?> · distance <?= number_format($sep, 2) ?><?= $sep <= face_threshold() + FACE_GOOD_SEPARATION ? ' (too close)' : '' ?></span><?php else: ?>—<?php endif; ?></td>
      <td data-order="<?= e($t['created_at']) ?>"><?= e(date('M j, Y', strtotime($t['created_at']))) ?><span class="emp-no"><?= e($byName[$t['template_id']] ?? '') ?></span></td>
      <td class="row-actions"><a class="btn btn--ghost btn--sm" href="face_test.php?employee=<?= $t['employee_id'] ?>" data-no-icon><?= icon('scan-face') ?>Test</a>
        <a class="btn btn--ghost btn--sm" href="enroll.php?employee=<?= $t['employee_id'] ?>">Re-enroll</a>
        <?php if ($t['status'] !== 'ok'): ?>
        <form method="post" action="face_service.php" class="inline-form js-confirm" data-confirm="Turn off <?= e($t['name']) ?>'s face template? They must enroll again before face check-in works.">
          <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="reenroll"><input type="hidden" name="employee_id" value="<?= $t['employee_id'] ?>">
          <button class="btn btn--ghost btn--sm">Turn off</button></form>
        <?php endif; ?></td>
    </tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
</section>

<section class="panel" id="retake">
  <div class="panel__head"><h2>Need a retake <span class="count"><?= count($rejected) ?></span></h2>
    <?php if ($reprocessable): ?>
    <form method="post" action="face_service.php" class="js-confirm" data-confirm="Check the <?= $reprocessable ?> refused registration(s) again with the current rules? Their saved photos go back to &quot;Waiting to process&quot;; the employees do not need to register again.">
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="reprocess">
      <button class="btn btn--primary btn--sm" data-no-icon><?= icon('refresh') ?><span class="btn__label">Process again with current rules (<?= $reprocessable ?>)</span></button></form>
    <?php endif; ?></div>
  <?php if (!$rejected): ?><p class="empty">No refused registrations in the last 60 days.</p><?php else: ?>
  <p class="muted small">Registrations refused in the last 60 days. Click a name to see the photos and the reason.
    Refused by older, stricter rules? <strong>Process again</strong> re-checks the same photos; otherwise <strong>Register again</strong>.</p>
  <ul class="retake-list">
    <?php foreach ($rejected as $r): $canRe = $r['files_ok'] >= FACE_MIN_PHOTOS; ?>
    <li class="retake-item">
      <details>
        <summary><span class="emp-name"><?= e($r['name']) ?></span> <span class="emp-no"><?= e($r['employee_no']) ?></span>
          <span class="retake-item__why"><?= e(mb_strimwidth((string) ($r['reason'] ?? 'Photos not usable'), 0, 140, '…')) ?></span>
          <span class="muted small"><?= e(date('M j, g:i A', strtotime((string) $r['at']))) ?> · <?= count($r['photos']) ?> photos</span></summary>
        <?php if (!empty($r['reason'])): ?><p class="small"><strong>Reason:</strong> <?= e($r['reason']) ?></p><?php endif; ?>
        <ul class="fs-photos fs-photos--sm">
          <?php foreach ($r['photos'] as $i => $p): $ok = str_starts_with($p['result'], 'Batch rejected') || $p['result'] === ''; ?>
          <li class="fs-photo <?= $ok ? 'is-ok' : 'is-bad' ?>">
            <?php if ($p['exists']): ?><a href="private_file.php?doc=<?= $p['id'] ?>" target="_blank" rel="noopener"><img src="private_file.php?doc=<?= $p['id'] ?>" alt="<?= e($p['pose'] ?: 'Photo ' . ($i + 1)) ?>" loading="lazy"></a>
            <?php else: ?><span class="fs-photo__missing">File missing</span><?php endif; ?>
            <span class="fs-photo__label"><?= e($p['pose'] ?: 'Photo ' . ($i + 1)) ?></span>
            <span class="fs-photo__result"><?= e($ok ? 'Usable' : preg_replace('/^(Rejected|Not used): /', '', $p['result'])) ?></span>
          </li>
          <?php endforeach; ?>
        </ul>
        <div class="row-actions">
          <?php if ($canRe): ?>
          <form method="post" action="face_service.php" class="inline-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="reprocess"><input type="hidden" name="employee_id" value="<?= (int) $r['id'] ?>">
            <button class="btn btn--primary btn--sm" data-no-icon>Process again</button></form>
          <?php endif; ?>
          <a class="btn btn--ghost btn--sm" href="enroll.php?employee=<?= (int) $r['id'] ?>">Register again</a>
          <a class="btn btn--ghost btn--sm" href="employee_profile.php?id=<?= (int) $r['id'] ?>">Profile</a>
        </div>
      </details>
    </li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>
<?php layout_end(['assets/vendor/face-api/face-api.js', 'assets/face.js', 'assets/face_service.js']);
