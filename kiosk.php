<?php
/**
 * kiosk.php — the single attendance window. Every employee walks up, looks at the camera and their next step
 * (Time In AM, Time Out AM, Time In PM, Time Out PM, overtime) is recorded. No sign-in: the device is registered in kiosks.php.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/kiosk_lib.php';
require_once __DIR__ . '/includes/liveness_lib.php';   // shows "Liveness detection enabled/off" on the scanning screen

header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
$dev = kiosk_device();
$signedIn = (bool) current_user();
$liveOn = liveness_enabled();
$appMode = ($_GET['app'] ?? '') === '1';   // opened by HRIS-Kiosk.exe (full screen, no address bar): no HR buttons
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex">
<?php // favicon + home-screen icon (kiosk tablets) ?><link rel="icon" type="image/png" href="assets/brand/favicon.png"><link rel="apple-touch-icon" href="assets/brand/logo-round.png">
<title>Attendance kiosk<?= $dev ? ' · ' . e($dev['name']) : '' ?></title>
<?= theme_head(false) ?>
</head>
<body class="kiosk-body">
<?php if (!$dev): ?>
  <main class="kiosk-setup">
    <div class="kiosk-setup__card">
      <span class="kiosk-setup__icon"><?= icon('monitor') ?></span>
      <h1>This device is not a kiosk yet</h1>
      <p>An HR Head or Administrator registers it once. After that, employees can time in and out here by face without signing in.</p>
      <?php if ($appMode): ?>
      <p><strong>HR:</strong> press <kbd>Alt</kbd>+<kbd>F4</kbd>, choose <strong>Cancel</strong>, then open <strong>Kiosk Setup</strong> in the HRIS-Kiosk folder on this PC.</p>
      <?php else: ?>
      <a class="btn btn--primary btn--xl" href="<?= $signedIn ? 'kiosks.php' : 'login.php?next=' . rawurlencode('kiosks.php') ?>" data-no-icon><?= icon('log-in') ?><?= $signedIn ? 'Register this device' : 'Sign in to register' ?></a>
      <?php endif; ?>
    </div>
  </main>
<?php else: ?>
  <main class="kiosk" id="kiosk" data-now="<?= (int) round(microtime(true) * 1000) ?>" data-tz="<?= e(date_default_timezone_get()) ?>" data-site="<?= e((string) ($dev['site_name'] ?? $dev['name'])) ?>" data-scan="idle">
    <header class="kiosk__top">
      <div class="kiosk__brand">
        <img src="kiosk_logo.php" alt="" class="kiosk__logo" onerror="this.remove()">
        <div><strong><?= e($dev['company_name']) ?></strong><span><?= e($dev['site_name'] ?? $dev['name']) ?></span></div>
      </div>
      <div class="kiosk__tools"<?= $appMode ? ' hidden' : '' ?>>
        <button type="button" class="kiosk__tool" id="kFull" title="Full screen" aria-label="Full screen" data-no-icon><?= icon('maximize') ?></button>
        <a class="kiosk__tool" href="kiosks.php" title="Kiosk settings (HR)" aria-label="Kiosk settings"><?= icon('settings') ?></a>
      </div>
    </header>

    <!-- Face scanning (design Dec 21, 2026): clock · date · hint · round camera · title · status · camera/liveness -->
    <section class="kiosk__stage kscan" aria-label="Face scanning">
      <div class="kscan__clock">
        <p class="kscan__time"><span id="kClock"><?= e(date('h:i:s')) ?></span> <small id="kAmPm"><?= e(date('A')) ?></small></p>
        <p class="kscan__date" id="kDate"><?= e(date('l, F j, Y')) ?></p>
        <p class="kscan__hint" id="kHint">Please position your face in front of the camera</p>
      </div>
      <div class="kiosk__cam kscan__cam" id="kCam" title="Tap to scan again">
        <span class="kscan__mask"><video id="kVideo" autoplay playsinline muted></video><span class="kscan__line" aria-hidden="true"></span></span>
        <svg class="kscan__arc" viewBox="0 0 100 100" aria-hidden="true"><circle cx="50" cy="50" r="48.5" pathLength="100"/></svg>
        <div class="kiosk__ring" id="kRing" aria-hidden="true"></div>
      </div>
      <h1 class="kscan__title" id="kTitle">Face scanning</h1>
      <p class="kiosk__camMsg kscan__pill" id="kCamMsg" role="status">Starting camera…</p>
      <p class="kiosk__engine kscan__foot" id="kEngine"><span class="dot"></span><span id="kEngineTxt">Starting camera…</span><span class="kscan__sep" aria-hidden="true">•</span><span id="kLive" class="<?= $liveOn ? 'is-on' : 'is-off' ?>">Liveness detection <?= $liveOn ? 'enabled' : 'off' ?></span></p>
    </section>

    <section class="kiosk__panel" aria-live="polite">
      <!-- idle -->
      <div class="kpane" id="kIdle">
        <h2 class="kpane__title">How it works</h2>
        <p class="kpane__sub">Stand about an arm's length away. Your face is recognized and your next time record is shown.</p>
        <ol class="kiosk-steps"><li><span>1</span>Time In – AM</li><li><span>2</span>Time Out – AM</li><li><span>3</span>Time In – PM</li><li><span>4</span>Time Out – PM</li><li class="is-opt"><span>5–6</span>Overtime in / out</li></ol>
        <div class="kiosk-recent" id="kRecentWrap" hidden><h2>Recent</h2><ul id="kRecent"></ul></div>
      </div>
      <!-- identified -->
      <div class="kpane" id="kMatch" hidden>
        <div class="kperson"><span class="kperson__avatar" id="kAvatar"></span>
          <div><p class="kperson__hello" id="kHello">Hello</p><h1 class="kperson__name" id="kName"></h1><p class="kperson__meta" id="kMeta"></p></div></div>
        <p class="kperson__sched" id="kSched"></p>
        <ul class="kperson__today" id="kToday"></ul>
        <div class="kactions" id="kActions"></div>
        <p class="kcount" id="kCount" hidden>Recording in <strong id="kCountN">3</strong>…</p>
        <button type="button" class="btn btn--ghost btn--block" id="kNotMe" data-no-icon>Not me / cancel</button>
      </div>
      <!-- result -->
      <div class="kpane kpane--result" id="kResult" hidden>
        <span class="kresult__icon" id="kResIcon"></span>
        <!-- who was recorded: photo, name, TIME IN / TIME OUT, date and time (filled after a successful punch) -->
        <div class="kresult__who" id="kResWho" hidden>
          <span class="kresult__avatar" id="kResAvatar"></span>
          <div><strong class="kresult__name" id="kResName"></strong><span class="kresult__badge" id="kResBadge"></span></div>
        </div>
        <h1 class="kresult__title" id="kResTitle"></h1>
        <p class="kresult__when" id="kResWhen" hidden></p>
        <p class="kresult__greet" id="kResGreet" hidden></p>
        <p class="kresult__msg" id="kResMsg"></p>
      </div>
    </section>
    <canvas id="kCanvas" hidden></canvas>
  </main>
  <script src="assets/vendor/face-api/face-api.js"></script>
  <script src="assets/face.js?v=<?= @filemtime(__DIR__ . '/assets/face.js') ?>"></script>
  <script src="assets/kiosk.js?v=<?= @filemtime(__DIR__ . '/assets/kiosk.js') ?>"></script>
<?php endif; ?>
</body>
</html>
