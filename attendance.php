<?php
/**
 * attendance.php — the employee's attendance dashboard.
 *   The daily cycle: Time In – AM, Time Out – AM, Time In – PM, Time Out – PM, then optional Time In / Time Out – Overtime.
 *   Each step: selfie + location (+ face check when enrolled), saved by attendance_punch.php.
 *   Hours are computed automatically and shown here: AM, PM, regular, overtime, total rendered.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/attendance_lib.php';
require_once __DIR__ . '/includes/leave_lib.php';
require_once __DIR__ . '/includes/face_lib.php';
require_once __DIR__ . '/includes/payroll_view.php';
require_once __DIR__ . '/includes/jd_lib.php';

$user = require_login();
ensure_permissions();
require_permission('self.attendance');
if (!$user['employee_id']) { flash('bad', 'Your account is not linked to an employee record, so there is no attendance to show.'); redirect(home_page()); }
$emp = att_employee((int) $user['employee_id']);
if (!$emp) { flash('bad', 'Employee record not found.'); redirect(home_page()); }

$ses = att_session($emp);
$c = $ses['calc'];
$p = $ses['punches'];
$sch = $ses['schedule'];
$enrolled = (bool) face_template((int) $emp['id']);
$last = $p ? end($p) : null;
$lastLoc = null;
if ($last) {
    $site = $last['work_location_id'] ? db()->query('SELECT * FROM work_locations WHERE id = ' . (int) $last['work_location_id'])->fetch_assoc() : null;
    $lastLoc = att_location_label($site, $last['distance_from_site_m'] !== null ? (float) $last['distance_from_site_m'] : null,
                                  $last['latitude'] !== null ? (float) $last['latitude'] : null, $last['longitude'] !== null ? (float) $last['longitude'] : null);
    if ($last['device_id']) {
        $kiosk = db()->query('SELECT name FROM devices WHERE id = ' . (int) $last['device_id'])->fetch_row();
        $lastLoc = ($site['name'] ?? 'Kiosk') . ' · kiosk' . ($kiosk ? ' "' . $kiosk[0] . '"' : '');
    }
}
$onLeave = (bool) db()->query("SELECT 1 FROM leave_application_days d JOIN leave_applications a ON a.id = d.leave_application_id
                                WHERE d.employee_id = {$emp['id']} AND a.status = 'approved' AND d.leave_date = CURDATE() LIMIT 1")->fetch_row();
$otApproved = att_ot_approved((int) $emp['id'], $ses['work_date']);
$sum = att_month_summary($emp);
$dist = $sum['distribution'];
[$stateText, $stateChip] = ATT_STATES[$ses['state']];
$next = $ses['next'];
$hour = (int) date('G');
$greet = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');
$h = fn (int $m) => $m > 0 ? fmt_minutes($m) : '0h';
$memos = db()->query("SELECT id, period_month, total_minutes FROM attendance_memos WHERE employee_id = {$emp['id']} AND acknowledged_at IS NULL ORDER BY period_month DESC")->fetch_all(MYSQLI_ASSOC);
$payslips = payslips_of((int) $emp['id'], null, 3);
$jdPending = jd_pending_for_employee((int) $emp['id']);
require_once __DIR__ . '/includes/exceptions_lib.php';
exc_schema();
$excAsk = (int) db_value("SELECT COUNT(*) FROM attendance_exceptions WHERE employee_id = ? AND status = 'explanation_requested'", [(int) $emp['id']]);
$schedKeys = [1 => 'am_in', 2 => 'am_out', 3 => 'pm_in', 4 => 'pm_out'];

/** One time slot of the record. */
function slot(int $step, array $p, ?int $next, ?array $sch, array $c): string
{
    $s = ATT_STEPS[$step];
    $row = $p[$step] ?? null;
    $cls = $row ? 'is-done' : ($next === $step ? 'is-next' : '');
    $key = [1 => 'am_in', 2 => 'am_out', 3 => 'pm_in', 4 => 'pm_out'][$step] ?? null;
    $planned = ($key && $sch && !$sch['rest'] && $sch[$key]) ? ' <small class="tl-slot__sched">sched ' . e(date('g:i A', strtotime($sch[$key]))) . '</small>' : '';
    $out = '<li class="tl-slot ' . $cls . ' tl-slot--' . $s['dir'] . '"><span class="tl-slot__label">' . e($s['short']) . $planned . '</span>';
    if ($row) {
        $out .= '<span class="tl-slot__time">' . e(date('g:i A', strtotime($row['punched_at']))) . '</span>';
        $out .= '<span class="tl-slot__meta">';
        if ($row['snapshot_path']) $out .= '<a href="private_file.php?punch=' . (int) $row['id'] . '" target="_blank" rel="noopener"><img src="private_file.php?punch=' . (int) $row['id'] . '" alt="' . e($s['label']) . ' selfie" loading="lazy"></a>';
        $badge = match ($row['verification_result']) {
            'verified' => '<span class="badge badge--ok">' . icon('check-circle') . 'Face ' . (int) round((float) $row['face_match_score'] * 100) . '</span>',
            'no_match' => '<span class="badge badge--bad">Face mismatch</span>',
            'no_face' => '<span class="badge badge--bad">No face</span>',
            default => '',
        };
        if ($row['status'] === 'flagged' && $row['verification_result'] !== 'no_match' && $row['verification_result'] !== 'no_face') $badge .= '<span class="badge badge--warn">For review</span>';
        $dev = [1 => ['late_am', 'Late'], 2 => ['ut_am', 'Undertime'], 3 => ['late_pm', 'Late'], 4 => ['ut_pm', 'Undertime']][$step] ?? null;
        if ($dev && $c[$dev[0]] && !($step === 4 && $c['half'] === 'pm')) $badge .= '<span class="badge badge--warn">' . $dev[1] . ' ' . e(fmt_minutes($c[$dev[0]])) . '</span>';
        $out .= $badge . '</span>';
    } else {
        $out .= '<span class="tl-slot__time tl-slot__time--empty">' . ($next === $step ? 'Next' : '--:--') . '</span>';
    }
    return $out . '</li>';
}

layout_start('Attendance', 'attendance');
?>
<?php
  // The running half counts only inside its scheduled window (same rule as the server)
  $clip = ['', ''];
  if ($c['running'] && $sch && !$sch['rest'] && $sch['am_in'] && $c['running'] !== 'ot') {
      $clip = $c['running'] === 'am' ? [$sch['am_in'], $sch['am_out']] : [$sch['pm_in'], $sch['pm_out']];
      $clip = [date('c', strtotime($clip[0])), date('c', strtotime($clip[1]))];
  }
?>
<div class="att" id="att" data-now="<?= (int) round(microtime(true) * 1000) ?>" data-clip-from="<?= e($clip[0]) ?>" data-clip-to="<?= e($clip[1]) ?>" data-next="<?= (int) $next ?>" data-enrolled="<?= $enrolled ? 1 : 0 ?>"
     data-running="<?= e((string) $c['running']) ?>" data-open-since="<?= e((string) $c['open_since']) ?>"
     data-base='<?= e(json_encode(['am' => $c['am'], 'pm' => $c['pm'], 'ot' => $c['ot']])) ?>'>

  <!-- Welcome + next action -->
  <section class="card att__hero" aria-labelledby="welcome">
    <div class="att__who">
      <?php if (!empty($emp['photo_path'])): ?><img class="avatar avatar--xl avatar--photo" src="private_file.php?photo=<?= (int) $emp['id'] ?>" alt="" onerror="var s=document.createElement('span');s.className='avatar avatar--xl';s.textContent=<?= e(json_encode(initial_letter($emp['first_name']), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)) ?>;this.replaceWith(s)"><?php else: ?><span class="avatar avatar--xl" aria-hidden="true"><?= e(initial_letter($emp['first_name'])) ?></span><?php endif; ?>
      <div class="min-w-0">
        <p class="att__greet"><?= e($greet) ?>,</p>
        <h1 id="welcome" class="att__name"><?= e($emp['first_name'] . ' ' . $emp['last_name']) ?></h1>
        <div class="att__chips">
          <?= ui_chip($stateChip, $stateText) ?>
          <span class="chip chip--muted mono"><?= e($emp['employee_no']) ?></span>
          <?php if ($enrolled): ?><span class="chip chip--enrolled"><?= icon('scan-face') ?>Face ID on</span>
          <?php else: ?><span class="chip chip--muted" title="Ask HR to enroll your face"><?= icon('scan-face') ?>Face ID not set up</span><?php endif; ?>
        </div>
      </div>
    </div>
    <?php if ($excAsk): ?>
      <a class="memo-alert memo-alert--info" href="attendance_exceptions.php?mine=1"><?= icon('alert-triangle') ?><span><strong><?= $excAsk ?> attendance item(s) need your explanation</strong>
        Late, absence, missing log or a punch outside the work site — tell your supervisor what happened.</span><?= icon('arrow-right') ?></a>
    <?php endif; ?>
    <?php if ($jdPending): ?>
      <a class="memo-alert memo-alert--info" href="job_descriptions.php?mine=1"><?= icon('file-text') ?><span><strong>Job description — <?= e($jdPending['title']) ?> (version <?= (int) $jdPending['version_no'] ?>)</strong>
        Please read your job description and acknowledge it.</span><?= icon('arrow-right') ?></a>
    <?php endif; ?>
    <?php foreach ($memos as $m): ?>
      <a class="memo-alert" href="memos.php?id=<?= (int) $m['id'] ?>"><?= icon('alert-triangle') ?><span><strong>Tardiness memo — <?= e(date('F Y', strtotime($m['period_month']))) ?></strong>
        You were late <?= e(fmt_minutes((int) $m['total_minutes'])) ?> that month. Read and acknowledge it.</span><?= icon('arrow-right') ?></a>
    <?php endforeach; ?>
    <?php if ($onLeave): ?><p class="note note--warn mt-4">You are on approved leave today.</p><?php endif; ?>
    <?php if ($sch && !$sch['rest'] && $sch['scheduled_in']): ?>
      <p class="att__sched"><?= icon('clock') ?><span>Schedule <?= e(att_schedule_text($sch)) ?><?= $sch['grace'] ? ' · ' . (int) $sch['grace'] . '-min grace' : '' ?>
        <small><?= e(($sch['flexible'] ? 'Flexible · ' : '') . ($sch['name'] ?? '')) ?></small></span></p>
    <?php elseif ($sch && $sch['rest']): ?><p class="att__sched"><?= icon('calendar') ?>Rest day</p>
    <?php else: ?><p class="att__sched att__sched--none"><?= icon('clock') ?>No schedule assigned — late and undertime are not computed. Ask HR.</p><?php endif; ?>

    <div class="att__action">
      <?php if ($next === null): ?>
        <div class="done-box"><?= icon('check-circle') ?><div><strong>Your time record is complete.</strong><span>Total rendered today: <?= e($h($c['total'])) ?></span></div></div>
      <?php elseif ($next === 5): ?>
        <div class="done-box"><?= icon('check-circle') ?><div><strong>Regular day complete — <?= e($h($c['regular'])) ?>.</strong><span>Rendering overtime? Time in for overtime below.</span></div></div>
        <button type="button" id="attStart" class="btn btn--block btn--xl btn--outline-in" data-step="5" data-no-icon><?= icon('camera') ?><span class="btn__label">Time In – Overtime</span></button>
        <p class="att__hint"><?= $otApproved ? 'Approved overtime today: ' . e(fmt_minutes($otApproved)) . '.' : 'Overtime counts for pay up to your approved overtime request. <a href="overtime.php?action=file">File a request</a>.' ?></p>
      <?php else: $st = ATT_STEPS[$next]; ?>
        <button type="button" id="attStart" class="btn btn--block btn--xl <?= $st['dir'] === 'in' ? 'btn--in' : 'btn--out' ?>" data-step="<?= $next ?>" data-no-icon>
          <?= icon('camera') ?><span class="btn__label"><?= e(att_step_label($next, $ses['last'])) ?></span></button>
        <p class="att__hint"><?php if ($next === 3 && $ses['last'] === 0): ?>The morning has passed, so today starts in the afternoon — the morning counts as a half day.
          <?php else: ?>Step <?= $next <= 4 ? $next . ' of 4' : ($next - 4) . ' of 2 (overtime)' ?> · selfie<?= $enrolled ? ' with face check' : '' ?> and location<?php endif; ?></p>
      <?php endif; ?>
    </div>

    <!-- Camera -->
    <div id="camPanel" class="cam" hidden>
      <div class="cam__frame">
        <video id="camVideo" autoplay playsinline muted></video>
        <img id="camShot" alt="Your selfie" hidden>
        <div class="cam__guide" id="camGuide" aria-hidden="true"></div>
        <p id="camMsg" class="cam__msg">Starting camera…</p>
      </div>
      <div class="cam__checks">
        <p id="geoMsg" class="cam__check"><?= icon('map-pin') ?><span>Getting your location…</span></p>
        <p id="faceMsg" class="cam__check"<?= $enrolled ? '' : ' hidden' ?>><?= icon('scan-face') ?><span>Face check runs when you take the selfie</span></p>
      </div>
      <div class="cam__buttons">
        <button type="button" class="btn btn--ghost" id="camCancel">Cancel</button>
        <button type="button" class="btn btn--ghost" id="camRetake" hidden>Retake</button>
        <button type="button" class="btn btn--primary" id="camCapture" disabled data-no-icon><?= icon('camera') ?><span class="btn__label">Take selfie</span></button>
        <button type="button" class="btn btn--primary" id="camConfirm" hidden data-no-icon><?= icon('check') ?><span class="btn__label">Confirm</span></button>
      </div>
      <canvas id="camCanvas" hidden></canvas>
    </div>
    <div id="attResult" role="status" aria-live="polite"></div>
  </section>

  <!-- Today's status -->
  <section class="card att__status" aria-labelledby="todayH">
    <h2 id="todayH" class="card__title"><?= icon('clock') ?>Today's status</h2>
    <div class="clock">
      <p id="liveClock" class="clock__time"><?= e(date('H:i:s')) ?></p>
      <p class="clock__date"><?= e(date('l, F j, Y')) ?><?= $ses['work_date'] !== date('Y-m-d') ? ' · work day ' . e(fmt_date($ses['work_date'])) : '' ?></p>
    </div>
    <div class="total">
      <span class="total__label">Total rendered today</span>
      <span class="total__value" id="totalNow"><?= e($h($c['total'])) ?></span>
      <span class="total__sub"><span id="regNow"><?= e($h($c['regular'])) ?></span> regular · <span id="otNow"><?= e($h($c['ot'])) ?></span> overtime</span>
    </div>
    <dl class="kv">
      <div><dt><?= icon('map-pin') ?>Location</dt><dd><?= e($lastLoc ?? 'Shown after your first time-in') ?>
        <?php if ($last && $last['gps_accuracy_m'] !== null): ?><small class="<?= (float) $last['gps_accuracy_m'] > 100 ? 'neg' : '' ?>">Accuracy <?= (int) round((float) $last['gps_accuracy_m']) ?> m</small><?php endif; ?></dd></div>
      <?php if ($c['late'] || $c['undertime']): ?>
      <div><dt><?= icon('clock') ?>Deductions</dt><dd>
        <?= $c['late_am'] ? '<span class="badge badge--warn">Late AM ' . e(fmt_minutes($c['late_am'])) . '</span>' : '' ?>
        <?= $c['late_pm'] ? '<span class="badge badge--warn">Late PM ' . e(fmt_minutes($c['late_pm'])) . '</span>' : '' ?>
        <?= $c['half'] === 'am' ? '<span class="badge badge--warn">Half day (no AM)</span>' : ($c['ut_am'] ? '<span class="badge badge--warn">Undertime AM ' . e(fmt_minutes($c['ut_am'])) . '</span>' : '') ?>
        <?= $c['ut_pm'] ? '<span class="badge badge--warn">Undertime PM ' . e(fmt_minutes($c['ut_pm'])) . '</span>' : '' ?></dd></div>
      <?php endif; ?>
    </dl>
  </section>

  <!-- Today's time record -->
  <section class="card att__record" aria-labelledby="recH">
    <div class="card__head"><h2 id="recH" class="card__title"><?= icon('list-checks') ?>Today's time record</h2>
      <a class="link-more" href="attendance_history.php">My history <?= icon('arrow-right') ?></a></div>
    <div class="tl">
      <?php foreach ([['Morning', [1, 2], 'am'], ['Afternoon', [3, 4], 'pm'], ['Overtime', [5, 6], 'ot']] as [$title, $steps, $k]): ?>
        <div class="tl-group<?= $k === 'ot' && !isset($p[5]) ? ' tl-group--optional' : '' ?>">
          <div class="tl-group__head"><span><?= e($title) ?><?= $k === 'ot' ? ' <small>optional</small>' : '' ?></span>
            <strong id="seg-<?= $k ?>"><?= e($h($c[$k])) ?></strong></div>
          <ol class="tl-slots"><?= slot($steps[0], $p, $next, $sch, $c) ?><?= slot($steps[1], $p, $next, $sch, $c) ?></ol>
        </div>
      <?php endforeach; ?>
    </div>
    <div class="sums">
      <div><span>Regular hours</span><strong id="sumReg"><?= e($h($c['regular'])) ?></strong><small>AM + PM</small></div>
      <div><span>Overtime</span><strong id="sumOt"><?= e($h($c['ot'])) ?></strong><small><?= $otApproved ? 'approved ' . e(fmt_minutes($otApproved)) : 'no approved request' ?></small></div>
      <div class="sums__total"><span>Total rendered</span><strong id="sumTot"><?= e($h($c['total'])) ?></strong><small>regular + overtime</small></div>
    </div>
  </section>

  <!-- This month -->
  <section class="card att__month" aria-labelledby="monthH">
    <h2 id="monthH" class="card__title"><?= icon('pie-chart') ?>This month <span class="card__sub"><?= e(date('F Y')) ?></span></h2>
    <div class="kpis">
      <?php foreach ([['Days present', (string) ($dist['On time'] + $dist['Late']), ''], ['Late days', (string) $dist['Late'], 'kpi--warn'],
                      ['Absent', (string) $dist['Absent'], 'kpi--bad'], ['Regular hours', $h($sum['regular_minutes']), 'kpi--info'], ['Overtime', $h($sum['ot_minutes']), 'kpi--violet']] as [$l, $v, $cls]): ?>
        <div class="kpi <?= $cls ?>"><span class="kpi__label"><?= e($l) ?></span><span class="kpi__value"><?= e($v) ?></span></div>
      <?php endforeach; ?>
    </div>
    <?php $pct = min(100, (int) round($sum['late_minutes'] * 100 / $sum['memo_limit'])); ?>
    <div class="late-meter<?= $sum['late_minutes'] >= $sum['memo_limit'] ? ' is-over' : ($pct >= 70 ? ' is-near' : '') ?>">
      <div class="late-meter__head"><span>Late minutes this month</span><strong><?= (int) $sum['late_minutes'] ?> / <?= (int) $sum['memo_limit'] ?> min</strong></div>
      <div class="late-meter__bar" role="progressbar" aria-valuemin="0" aria-valuemax="<?= (int) $sum['memo_limit'] ?>" aria-valuenow="<?= (int) $sum['late_minutes'] ?>" aria-label="Late minutes this month"><span style="width: <?= $pct ?>%"></span></div>
      <small><?= $sum['late_minutes'] >= $sum['memo_limit'] ? 'The limit was reached: HR issues a tardiness memo.' : 'A tardiness memo is issued at ' . (int) $sum['memo_limit'] . ' late minutes in a month.' ?><?= $sum['undertime_minutes'] ? ' Undertime this month: ' . e(fmt_minutes($sum['undertime_minutes'])) . '.' : '' ?></small>
    </div>
    <div class="charts">
      <figure><figcaption>Attendance</figcaption><div class="chart chart--donut"><canvas id="chartDist" role="img" aria-label="Attendance this month"></canvas></div></figure>
      <figure><figcaption>Last 7 days · hours</figcaption><div class="chart"><canvas id="chartWeek" role="img" aria-label="Hours in the last 7 days"></canvas></div></figure>
    </div>
    <div class="pay-card">
      <div class="card__head"><h3 class="card__title"><?= icon('landmark') ?>Payroll history</h3><a class="link-more" href="payroll_history.php">All payslips <?= icon('arrow-right') ?></a></div>
      <?php if (!$payslips): ?><p class="muted small">No released payslips yet. They appear here once HR approves the payroll.</p>
      <?php else: ?><ul class="pay-mini"><?php foreach ($payslips as $ps): ?>
        <li><a href="payroll_history.php?id=<?= (int) $ps['id'] ?>"><span><?= e(fmt_date($ps['period_start'], 'M j')) ?> – <?= e(fmt_date($ps['period_end'], 'M j, Y')) ?></span>
          <small>Paid <?= e(fmt_date($ps['pay_date'])) ?><?= $ps['acknowledged_at'] ? '' : ' · not yet acknowledged' ?></small><strong>₱<?= e(number_format((float) $ps['net_pay'], 2)) ?></strong></a></li>
      <?php endforeach; ?></ul><?php endif; ?>
    </div>
    <script type="application/json" id="attData"><?= json_encode(['dist' => $dist, 'week' => $sum['week']], JSON_HEX_TAG) ?></script>
  </section>
</div>
<?php
$js = ['assets/vendor/chart.umd.min.js'];
if ($enrolled && $next !== null) array_push($js, 'assets/vendor/face-api/face-api.js', 'assets/face.js');
$js[] = 'assets/attendance.js';
layout_end($js);
