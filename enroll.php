<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/face_lib.php';

$user = require_login();
require_permission('face.enroll');

// ---------- Active employees the user may see, with consent + enrollment status ----------
$sql = "
    SELECT e.id, e.employee_no, e.first_name, e.last_name,
           p.title AS position, d.name AS dept, b.name AS branch,
           (SELECT DATE(MAX(c.consented_at)) FROM biometric_consents c
             WHERE c.employee_id = e.id AND c.consented = 1 AND c.revoked_at IS NULL) AS consent,
           (SELECT DATE(MAX(t.created_at)) FROM face_templates t
             WHERE t.employee_id = e.id AND t.is_active = 1) AS enrolled_active,
           (SELECT DATE(MAX(dd.created_at)) FROM employee_documents dd
              JOIN document_categories dc ON dc.id = dd.category_id
             WHERE dd.employee_id = e.id AND dc.name = ?
               AND dd.status = 'for_verification' AND dd.deleted_at IS NULL) AS photos_pending
    FROM employees e
    LEFT JOIN positions p ON p.id = e.position_id
    LEFT JOIN org_units d ON d.id = e.org_unit_id
    LEFT JOIN org_units b ON b.id = e.branch_id
    WHERE e.deleted_at IS NULL AND e.employment_status IN ('active','on_leave')
      AND " . company_filter('e.company_id') . "
    ORDER BY e.last_name, e.first_name";

$employees = [];
$loadError = null;
try {
    $category = FACE_DOC_CATEGORY;
    $stmt = db()->prepare($sql);
    $stmt->bind_param('s', $category);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $employees[] = [
            'id'       => (int) $row['id'],
            'no'       => $row['employee_no'],
            'name'     => trim($row['first_name'] . ' ' . $row['last_name']),
            'position' => $row['position'] ?? 'No position',
            'dept'     => $row['dept'] ?? 'No department',
            'branch'   => $row['branch'] ?? '-',
            'consent'  => $row['consent'],
            // Active face template wins; otherwise photos waiting for the face service
            'enrolled' => $row['enrolled_active'] ?? $row['photos_pending'],
            'pending'  => $row['enrolled_active'] === null && $row['photos_pending'] !== null,
        ];
    }
    $stmt->close();
} catch (Throwable $ex) {
    $loadError = DEBUG ? $ex->getMessage() : 'Could not load employees.';
}

// ?employee=101 (from the dashboard) preselects that employee
$preselect = filter_var($_GET['employee'] ?? null, FILTER_VALIDATE_INT) ?: null;

// Browsers allow the camera only on https:// pages (or on the server itself). When this page was opened with http://,
// offer the secure address: APP_URL from config.php when it is https://, otherwise the same address with https://.
$isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
$secureUrl = null;
$secureGuess = false;
if (!$isHttps) {
    $qs = $preselect ? '?employee=' . (int) $preselect : '';
    if (preg_match('#^https://[^\s"<>]+$#i', (string) APP_URL)) {
        $secureUrl = rtrim((string) APP_URL, '/') . '/enroll.php' . $qs;
    } else {
        $host = preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? ''));
        $dir = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/enroll.php'))), '/');
        if (preg_match('/^[A-Za-z0-9.-]+$/', (string) $host) && preg_match('#^[A-Za-z0-9/_.-]*$#', $dir)) {
            $secureUrl = 'https://' . $host . $dir . '/enroll.php' . $qs;
            $secureGuess = true;
        }
    }
}

$employeesJson = json_encode($employees, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
$configJson = json_encode(['mockApi' => false, 'enrollUrl' => 'save_enrollment.php', 'preselect' => $preselect,
                           'secureUrl' => $secureUrl, 'secureGuess' => $secureGuess,
                           // extra rounds of 5 photos are optional; the server and php.ini cap the total
                           'maxRounds' => max(1, min(intdiv(FACE_MAX_PHOTOS, 5), intdiv((int) (ini_get('max_file_uploads') ?: 20), 5)))], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

layout_start('Face enrollment', 'enroll', ['assets/styles.css'], 'shell--enroll');
?>
<div class="enroll-head">
  <h1>Face enrollment</h1>
  <span id="modeBadge" class="badge badge--mock" hidden>Test mode: no server</span>
  <?php if ($preselect && user_can('employees.view')): ?>
    <a class="btn btn--ghost btn--sm" href="register_employee.php?action=view&id=<?= (int) $preselect ?>">Back to employee profile</a>
  <?php endif; ?>
</div>
<?php if ($loadError): ?>
  <p class="load-error">Database error: <?= e($loadError) ?></p>
<?php endif; ?>

  <div class="layout">
    <!-- ============ Employee panel ============ -->
    <section class="panel employee" aria-labelledby="employeeHeading">
      <h2 id="employeeHeading" class="panel__title">Employee</h2>
      <p class="panel__hint">Pick the employee, check their consent, then take the five angles with the camera (or choose five photo files). More photos are optional.</p>

      <label class="field">
        <span class="field__label">Employee</span>
        <select id="employeeSelect" class="input">
          <option value="">Select an employee…</option>
        </select>
      </label>

      <div id="employeeCard" class="employee-card" hidden>
        <div class="employee-card__avatar" id="empInitials" aria-hidden="true"></div>
        <div>
          <p class="employee-card__name" id="empName"></p>
          <p class="employee-card__meta" id="empMeta"></p>
        </div>
        <dl class="employee-card__facts">
          <div><dt>Employee no.</dt><dd id="empNo"></dd></div>
          <div><dt>Branch</dt><dd id="empBranch"></dd></div>
          <div><dt>Current enrollment</dt><dd id="empEnrolled"></dd></div>
        </dl>
        <div id="consentStatus" class="consent"></div>
      </div>

      <label class="field">
        <span class="field__label">Camera</span>
        <select id="cameraSelect" class="input" disabled>
          <option>Start the camera to list devices</option>
        </select>
      </label>

      <div class="tips">
        <p class="tips__title">For a good enrollment</p>
        <ul>
          <li>Light from the front, no bright window behind the employee</li>
          <li>Remove cap and face mask; keep everyday glasses on</li>
          <li>Face about an arm's length from the camera</li>
        </ul>
      </div>
    </section>

    <!-- ============ Camera stage ============ -->
    <section class="stage" aria-labelledby="stageHeading">
      <h2 id="stageHeading" class="visually-hidden">Camera</h2>

      <div class="viewer" id="viewer" data-state="idle">
        <video id="video" playsinline muted autoplay></video>
        <img id="photoPreview" class="viewer__photo" alt="" hidden>
        <p id="photoEmpty" class="viewer__photoempty" hidden>Choose the photo for this pose</p>
        <canvas id="frameCanvas" hidden></canvas>

        <div class="viewer__mask" aria-hidden="true">
          <svg viewBox="0 0 400 300" preserveAspectRatio="xMidYMid slice">
            <defs>
              <mask id="ovalCut">
                <rect width="400" height="300" fill="white"/>
                <ellipse cx="200" cy="146" rx="78" ry="104" fill="black"/>
              </mask>
            </defs>
            <rect width="400" height="300" fill="rgba(16,24,32,0.55)" mask="url(#ovalCut)"/>
            <ellipse id="ovalRing" class="oval-ring" cx="200" cy="146" rx="78" ry="104"/>
          </svg>
        </div>

        <div class="viewer__direction" id="directionArrow" aria-hidden="true"></div>

        <div class="viewer__idle" id="idleOverlay">
          <p id="idleMessage">Camera is off</p>
          <div class="viewer__actions">
            <button id="startCameraBtn" class="btn btn--primary" type="button">Start camera</button>
            <a id="secureLink" class="btn btn--primary" href="#" hidden>Open the secure page</a>
            <button id="photosBtn" class="btn btn--ondark" type="button" data-no-icon>Use photo files instead</button>
          </div>
          <p id="idleHint" class="viewer__hint" hidden></p>
        </div>

        <div class="viewer__flash" id="flash" aria-hidden="true"></div>
      </div>

      <div class="instruction" aria-live="polite">
        <p class="instruction__step" id="stepLabel">Step 1 of 5</p>
        <p class="instruction__text" id="instructionText">Look straight at the camera</p>
      </div>

      <div class="meters" aria-label="Live photo quality">
        <div class="meter" id="meterLight">
          <span class="meter__label">Lighting</span>
          <span class="meter__bar"><span class="meter__fill"></span></span>
          <span class="meter__value">–</span>
        </div>
        <div class="meter" id="meterSharp">
          <span class="meter__label">Sharpness</span>
          <span class="meter__bar"><span class="meter__fill"></span></span>
          <span class="meter__value">–</span>
        </div>
      </div>

      <div class="stage__actions">
        <button id="captureBtn" class="btn btn--capture" type="button" disabled>
          <span class="btn--capture__dot" aria-hidden="true"></span>
          <span class="btn__label">Take photo</span>
        </button>
        <span class="kbd-hint" id="kbdHint">or press <kbd>Space</kbd></span>
        <button id="modeToggle" class="btn btn--ghost btn--sm" type="button" data-no-icon hidden>Use photo files instead</button>
        <input type="file" id="photoInput" accept="image/jpeg,image/png,image/webp" multiple hidden>
      </div>
      <p class="drop-hint" id="dropHint"><span aria-hidden="true">⇪</span> <strong>Drag &amp; drop:</strong> drop the 5 angle photos here or on the list
        (files named <em>front, left, right, up, down</em> go to their angle automatically), drop one photo on an angle to replace it,
        or drag a photo onto another angle to swap them.</p>
    </section>

    <!-- ============ Shots + save ============ -->
    <section class="panel shots" aria-labelledby="shotsHeading">
      <h2 id="shotsHeading" class="panel__title panel__title--sm">Photos <span id="shotCount" class="count">0 of 5</span></h2>
      <ol class="shot-list" id="shotList"></ol>
      <div class="rounds" id="roundsBox" hidden>
        <button id="addRoundBtn" class="btn btn--ghost btn--sm" type="button" data-no-icon>+ Add 5 more photos (optional)</button>
        <button id="removeRoundBtn" class="btn btn--ghost btn--sm" type="button" data-no-icon hidden>Remove the last 5</button>
        <p class="rounds__hint">5 photos are enough. Extra photos (another round of the 5 angles, e.g. different light or with/without glasses) make recognition steadier — useful for look-alikes.</p>
      </div>

      <div id="resultBox" class="result" hidden></div>

      <button id="saveBtn" class="btn btn--primary btn--block" type="button" disabled>Save enrollment</button>
      <button id="resetBtn" class="btn btn--ghost btn--block" type="button">Start over</button>
    </section>
  </div>

  <div id="toast" class="toast" role="status" aria-live="polite"></div>

<script>
  // Data and settings from PHP
  window.EMPLOYEES = <?= $employeesJson ?>;
  window.ENROLL_CONFIG = <?= $configJson ?>;
</script>
<?php layout_end(['assets/app.js']); ?>
