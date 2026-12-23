<?php
/**
 * face_test.php — test how accurately the saved face template recognizes the employee.
 *   GET  ?employee=ID                          choose an enrolled employee
 *   POST ?action=compare (JSON) {employee_id, descriptor[128], source}
 *        → 1:1 verification against that employee + 1:N ranking against everyone enrolled in the company
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/face_lib.php';

$user = require_login();
ensure_permissions();
require_permission('face.enroll');
$db = db();

if (($_GET['action'] ?? '') === 'compare') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['ok' => false, 'message' => 'Use POST.'], 405);
    if (!csrf_valid($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) json_response(['ok' => false, 'message' => 'The page expired. Reload it.'], 419);
    if (!rate_limit('facetest:' . (int) current_user()['id'], 120, 60)) json_response(['ok' => false, 'message' => 'Too many tests at once. Wait a minute.'], 429);
    $in = json_decode((string) file_get_contents('php://input'), true);
    $emp = is_array($in) ? find_employee_basic((int) ($in['employee_id'] ?? 0)) : null;
    if (!$emp || !in_array((int) $emp['company_id'], allowed_company_ids(), true)) json_response(['ok' => false, 'message' => 'Employee not found.'], 404);
    $tpl = face_template((int) $emp['id']);
    if (!$tpl) json_response(['ok' => false, 'message' => 'This employee has no face template yet. Process the enrollment in Face service first.'], 409);
    $desc = face_clean_descriptor($in['descriptor'] ?? null);
    if (!$desc) json_response(['ok' => false, 'message' => 'No usable face in the image.'], 422);
    // Same decision as a real punch (strict rules: average, own photos, nobody else as close)
    $v = face_verify_punch((int) $emp['id'], $desc);
    $c = face_compare($desc, $tpl);
    $d = $c['distance'];
    $ranking = face_rank($desc, face_all_templates([(int) $emp['company_id']]), 5);
    $top = $ranking[0] ?? null;
    $source = in_array($in['source'] ?? '', ['saved', 'camera', 'upload'], true) ? $in['source'] : 'upload';
    $res = ['ok' => true, 'distance' => round($d, 4), 'score' => face_score($d), 'match' => $v['result'] === 'verified', 'threshold' => face_threshold(),
            'why' => $v['result'] === 'verified' ? null : $v['reason'], 'own_photos' => $c['samples'] ? $c['near'] . ' of ' . $c['samples'] : null,
            'ranking' => $ranking, 'identified' => $top && $top['match'] ? $top : null,
            'identified_correct' => $top && $top['match'] && $top['employee_id'] === (int) $emp['id']];
    audit((int) $emp['company_id'], (int) $user['id'], 'face_templates', (int) $tpl['id'], 'face_test',
          ['employee_id' => (int) $emp['id'], 'source' => $source, 'distance' => $res['distance'], 'score' => $res['score'], 'match' => $res['match'],
           'top' => $top ? $top['employee_no'] : null]);
    json_response($res);
}

$cf = company_filter('e.company_id');
$options = [];
foreach (db_rows("SELECT e.id, e.employee_no, e.first_name, e.last_name FROM face_templates t JOIN employees e ON e.id = t.employee_id
                  WHERE t.is_active = 1 AND t.model_name = ? AND e.deleted_at IS NULL AND $cf ORDER BY e.last_name, e.first_name", [FACE_MODEL]) as $r) {
    $options[(int) $r['id']] = $r['last_name'] . ', ' . $r['first_name'] . ' (' . $r['employee_no'] . ')';
}
$empId = (int) get_id('employee');
if (!isset($options[$empId])) $empId = 0;
$emp = $empId ? find_employee_basic($empId) : null;
$tpl = $emp ? face_template($empId) : null;
$saved = [];
if ($tpl) {
    $saved = db_rows("SELECT d.id, d.remarks FROM employee_documents d JOIN document_categories c ON c.id = d.category_id AND c.name = ?
                      WHERE d.employee_id = ? AND d.deleted_at IS NULL AND JSON_UNQUOTE(JSON_EXTRACT(d.remarks, '$.face_result')) = ? ORDER BY d.id",
                     [FACE_DOC_CATEGORY, (int) $empId, 'Used in face template #' . (int) $tpl['id']]);
}

layout_start('Face accuracy test', 'face_test');
?>
<section class="page-head"><div><p class="crumbs"><a href="face_service.php">Face service</a> / Accuracy test</p><h1>Face accuracy test</h1>
  <p class="muted">Check how well the saved face template recognizes the employee — and that it rejects other people.</p></div></section>

<?php if (!$options): ?>
  <section class="panel"><p class="empty">No one is enrolled yet. Process the saved enrollments in <a href="face_service.php">Face service</a> first.</p></section>
<?php layout_end(); exit; endif; ?>

<div class="grid gap-5 xl:grid-cols-3">
  <section class="panel xl:col-span-1">
    <h2>Employee</h2>
    <form method="get" action="face_test.php">
      <label class="field"><span class="field__label">Enrolled employee</span>
        <select class="input" name="employee" onchange="this.form.submit()"><?= ui_options($options, $empId ?: '', 'Choose an employee') ?></select></label>
      <noscript><button class="btn btn--ghost btn--sm" type="submit">Open</button></noscript>
    </form>
    <?php if ($tpl): ?>
      <dl class="facts mt-3">
        <div><dt>Template quality</dt><dd><?= (int) round((float) $tpl['quality_score'] * 100) ?>%</dd></div>
        <div><dt>Photos in template</dt><dd><?= (int) $tpl['sample_count'] ?></dd></div>
        <div><dt>Enrolled</dt><dd><?= e(date('M j, Y g:i A', strtotime($tpl['created_at']))) ?></dd></div>
        <div><dt>Match when</dt><dd>score 60 or more (distance ≤ <?= e(number_format(face_threshold(), 2)) ?>), at least half of the own enrollment photos agree, and nobody else is as close</dd></div>
      </dl>
      <?php if ($saved): ?><div class="ft-thumbs mt-3"><?php foreach ($saved as $s): ?><img src="private_file.php?doc=<?= (int) $s['id'] ?>" alt="Saved enrollment photo" loading="lazy"><?php endforeach; ?></div><?php endif; ?>
    <?php endif; ?>
    <div class="ft-help mt-4">
      <p class="m-0 font-semibold">How to read the result</p>
      <ul class="m-0 mt-1 pl-5">
        <li><strong>Score</strong> 0–100: 60 or more is a match.</li>
        <li><strong>Distance</strong>: how different the faces are (0 = identical). Same person usually 0.30–0.50.</li>
        <li><strong>Best match</strong>: who the system thinks it is among everyone enrolled.</li>
        <li>For a fair test, try the employee 10 times (different light, glasses, angles) <em>and</em> other people 10 times. Other people must <strong>not</strong> match.</li>
      </ul>
    </div>
  </section>

  <section class="panel xl:col-span-2" id="ftPanel" data-employee="<?= $empId ?>" data-csrf="<?= e(csrf_token()) ?>" data-name="<?= e($emp ? $emp['first_name'] . ' ' . $emp['last_name'] : '') ?>">
    <?php if (!$tpl): ?>
      <p class="empty">Choose an enrolled employee to start testing.</p>
    <?php else: ?>
    <div class="panel__head"><h2>Run a test</h2>
      <p class="engine m-0" id="ftEngine" role="status"><span class="engine__dot"></span><span id="ftEngineText">Face engine not loaded</span></p></div>
    <div class="seg" role="tablist" aria-label="Test method">
      <button type="button" role="tab" class="seg__btn" aria-selected="true" data-mode="saved" data-no-icon><?= icon('file-text') ?>Saved photos</button>
      <button type="button" role="tab" class="seg__btn" aria-selected="false" data-mode="camera" data-no-icon><?= icon('camera') ?>Live camera</button>
      <button type="button" role="tab" class="seg__btn" aria-selected="false" data-mode="upload" data-no-icon><?= icon('upload') ?>Upload photos</button>
    </div>

    <div class="ft-mode" data-mode="saved">
      <p class="muted">Re-checks each saved enrollment photo against the template. All of them should match with a high score.</p>
      <button type="button" class="btn btn--primary" id="ftSaved" data-photos='<?= e(json_encode(array_map(fn ($s) => (int) $s['id'], $saved))) ?>' data-no-icon><?= icon('play') ?><span class="btn__label">Test <?= count($saved) ?> saved photos</span></button>
    </div>
    <div class="ft-mode" data-mode="camera" hidden>
      <div class="ft-cam"><video id="ftVideo" autoplay playsinline muted></video><p id="ftCamMsg">Camera off</p></div>
      <div class="mt-3 flex flex-wrap gap-2">
        <button type="button" class="btn btn--ghost" id="ftCamStart" data-no-icon><?= icon('camera') ?><span class="btn__label">Start camera</span></button>
        <button type="button" class="btn btn--primary" id="ftCamTest" disabled data-no-icon><?= icon('scan-face') ?><span class="btn__label">Verify face</span></button>
      </div>
    </div>
    <div class="ft-mode" data-mode="upload" hidden>
      <label class="field"><span class="field__label">Photos (JPG or PNG, one face each)</span>
        <input class="input" type="file" id="ftFiles" accept="image/jpeg,image/png" multiple></label>
      <p class="field__hint">Tip: include photos of other people to check that they are rejected.</p>
    </div>

    <div id="ftLast" class="ft-last" hidden aria-live="polite"></div>

    <div class="ft-summary" id="ftSummary" hidden>
      <div><span>Tests</span><strong id="sumN">0</strong></div>
      <div><span>Matched</span><strong id="sumMatch">0</strong></div>
      <div><span>Average score</span><strong id="sumAvg">—</strong></div>
      <div><span>Best / worst distance</span><strong id="sumRange">—</strong></div>
    </div>
    <div class="table-wrap" id="ftLogWrap" hidden><table class="data"><thead><tr><th scope="col">#</th><th scope="col">Source</th><th scope="col">Score</th><th scope="col">Distance</th><th scope="col">Result</th><th scope="col" class="col-opt">Best match (1:N)</th></tr></thead><tbody id="ftLog"></tbody></table></div>
    <?php endif; ?>
  </section>
</div>
<?php layout_end(['assets/vendor/face-api/face-api.js', 'assets/face.js', 'assets/face_test.js']);
