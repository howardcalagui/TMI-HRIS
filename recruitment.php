<?php
/**
 * recruitment.php — Recruitment: job requisitions → vacancies → applicants → interviews / assessment → job offer → hire.
 *   (no params)            requisitions (open positions)          ?action=new / ?edit=ID   requisition form
 *   ?req=ID                one requisition: details, posting, pipeline board, add applicant
 *   ?tab=pipeline          every active application by stage       ?tab=interviews   upcoming interviews / assessments
 *   ?app=ID                one application: status, interviews, job offer, hire
 *   ?resume=APPLICANT_ID   the applicant's résumé (same access)
 * Who: recruitment.manage (HR) · recruitment.approve (Management / Administrator — never their own requisition).
 * Hire creates the employee record, the starting salary (Employee_Compensation) and the onboarding checklist.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/talent_lib.php';
require_once __DIR__ . '/includes/uploads.php';
require_once __DIR__ . '/includes/report_lib.php';
require_once __DIR__ . '/includes/recruit_lib.php';
require_once __DIR__ . '/includes/portal_lib.php';

$user = require_login();
ensure_permissions();
talent_schema();
recruit_schema();
portal_schema();
$uid = (int) $user['id'];
$manage = user_can('recruitment.manage');
$approve = user_can('recruitment.approve');
if (!$manage && !$approve) {
    // Approvers in a requisition / job-offer chain (e.g. a department head) may open that record and decide — nothing else
    $chainOk = false;
    if (($rq = get_id('req')) && ($ar = approval_for('requisition', $rq))) $chainOk = approval_can_act($ar, $user) || db_value('SELECT 1 FROM approval_actions WHERE approval_request_id = ? AND acted_by = ?', [(int) $ar['id'], $uid]);
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['op'] ?? '', ['req_decide', 'offer_decide'], true)) $chainOk = true;   // checked again with approval_can_act
    if (!$chainOk) require_permission('recruitment.manage');
}

function rq_find(int $id): ?array
{
    return db_row('SELECT r.*, ou.name AS dept, p.title AS position, p.code AS position_code, wl.name AS site, uc.name AS created_by_name, ua.name AS approved_by_name,
                          (SELECT COUNT(*) FROM applications a WHERE a.requisition_id = r.id AND a.status = \'hired\') AS hired
                   FROM job_requisitions r JOIN org_units ou ON ou.id = r.department_id JOIN positions p ON p.id = r.position_id
                   LEFT JOIN work_locations wl ON wl.id = r.work_location_id LEFT JOIN users uc ON uc.id = r.created_by LEFT JOIN users ua ON ua.id = r.approved_by
                   WHERE r.id = ? AND ' . company_filter('r.company_id'), [$id]);
}

function ap_find(int $id): ?array
{
    return db_row('SELECT a.*, ap.applicant_no, ap.first_name, ap.last_name, ap.email, ap.mobile_no, ap.address, ap.resume_path, ap.source, ap.converted_employee_id, ap.company_id, ap.profile,
                          r.requisition_no, r.position_id, r.department_id, r.employment_type, r.salary_min, r.salary_max, r.status AS req_status, r.vacancies, p.title AS position, ou.name AS dept
                   FROM applications a JOIN applicants ap ON ap.id = a.applicant_id JOIN job_requisitions r ON r.id = a.requisition_id
                   JOIN positions p ON p.id = r.position_id JOIN org_units ou ON ou.id = r.department_id WHERE a.id = ? AND ' . company_filter('r.company_id'), [$id]);
}

function emp_types(int $cid): array
{
    $o = [];
    foreach (db_rows('SELECT code, name FROM employment_types WHERE company_id = ? AND is_active = 1 ORDER BY sort_order, name', [$cid]) as $t) $o[$t['code']] = $t['name'];
    return $o ?: ['probationary' => 'Probationary', 'regular' => 'Regular', 'contractual' => 'Contractual', 'project_based' => 'Project-based', 'independent_contractor' => 'Independent contractor'];
}

// ------------------------------------------------------------------ résumé
if ($aid = get_id('resume')) {
    $ap = db_row('SELECT resume_path FROM applicants WHERE id = ? AND ' . company_filter('company_id'), [$aid]);
    if (!$ap || !$ap['resume_path']) { not_found('file'); }
    audit(null, $uid, 'applicants', $aid, 'resume_viewed', []);
    hrx_send_file($ap['resume_path'], 'resume-' . $aid . '.' . pathinfo($ap['resume_path'], PATHINFO_EXTENSION));
}

// ------------------------------------------------------------------ offer letter (print / save as PDF) and the applicant's signature
if ($oid = get_id('offer_letter')) {
    $o = db_row('SELECT o.*, ap.first_name, ap.last_name, ap.company_id, a.id AS app_id, p.title AS position, ou.name AS dept, c.name AS company_name, c.address AS company_address
                 FROM job_offers o JOIN applications a ON a.id = o.application_id JOIN applicants ap ON ap.id = a.applicant_id JOIN positions p ON p.id = o.position_id
                 LEFT JOIN org_units ou ON ou.id = o.department_id JOIN companies c ON c.id = ap.company_id WHERE o.id = ? AND ' . company_filter('ap.company_id'), [$oid]);
    $inChain = $o && ($r0 = approval_for('job_offer', $oid)) && (approval_can_act($r0, $user) || db_value('SELECT 1 FROM approval_actions WHERE approval_request_id = ? AND acted_by = ?', [(int) $r0['id'], $uid]));
    if (!$o || (!$manage && !$approve && !$inChain)) { not_found('file'); }
    audit((int) $o['company_id'], $uid, 'job_offers', $oid, 'letter_viewed', []);
    layout_start('Job offer · ' . $o['first_name'] . ' ' . $o['last_name'], 'rec_pipeline', [], 'is-print');
    ?>
    <section class="panel memo"><header class="memo__head"><img class="memo__logo" src="<?= e(brand_logo_url((int) $o['company_id'])) ?>" alt=""><div><strong><?= e($o['company_name']) ?></strong><br><span class="muted small"><?= e((string) $o['company_address']) ?></span></div><div class="muted small"><?= e(date('F j, Y', strtotime($o['sent_at'] ?? $o['created_at']))) ?></div></header>
      <h1 class="memo__title">Job offer</h1><?= offer_letter_html($o, emp_types((int) $o['company_id'])) ?>
      <div class="jd-sign memo__sign"><div><p class="sig-line"></p>Human Resources</div><div><p class="sig-line"><?= !empty($o['signed_name']) ? e($o['signed_name']) . ' · ' . e(fmt_date($o['responded_at'])) : '' ?></p>Conforme: <?= e($o['first_name'] . ' ' . $o['last_name']) ?></div></div>
      <p class="no-print mt-3"><button type="button" class="btn btn--primary" onclick="window.print()" data-no-icon><?= icon('printer') ?>Print / save as PDF</button> <a class="btn btn--ghost" href="recruitment.php?app=<?= (int) $o['app_id'] ?>#offer">Back</a></p></section>
    <?php
    layout_end();
    exit;
}
if ($did = get_id('adoc')) {
    $d = db_row('SELECT d.*, ap.company_id FROM applicant_documents d JOIN applications a ON a.id = d.application_id JOIN applicants ap ON ap.id = a.applicant_id
                 WHERE d.id = ? AND ' . company_filter('ap.company_id'), [$did]);
    if (!$d || (!$manage && !$approve)) { not_found('file'); }
    audit((int) $d['company_id'], $uid, 'applicant_documents', $did, 'viewed', []);
    hrx_send_file($d['file_path'], preg_replace('/[^A-Za-z0-9._-]/', '_', (string) ($d['original_name'] ?: 'document')));
}
if ($oid = get_id('offer_signature')) {
    $o = db_row('SELECT o.signature_path, ap.company_id FROM job_offers o JOIN applications a ON a.id = o.application_id JOIN applicants ap ON ap.id = a.applicant_id WHERE o.id = ? AND ' . company_filter('ap.company_id'), [$oid]);
    if (!$o || !$o['signature_path'] || (!$manage && !$approve)) { not_found('file'); }
    audit((int) $o['company_id'], $uid, 'job_offers', $oid, 'signature_viewed', []);
    hrx_send_file($o['signature_path'], 'offer-signature-' . $oid . '.png');
}

// ------------------------------------------------------------------ POST
$err = [];
$form = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) { flash('bad', 'The page expired. Try again.'); redirect('recruitment.php'); }
    $op = (string) ($_POST['op'] ?? '');

    // Recruitment costs (for the cost-per-hire report)
    if ($op === 'cost_add' || $op === 'cost_delete') {
        if (!$manage) require_permission('recruitment.manage');
        rp_schema();
        $rid = post_id('requisition_id') ?? 0;
        $r = rq_find($rid);
        if (!$r) { flash('bad', 'Requisition not found.'); redirect('recruitment.php'); }
        if ($op === 'cost_add') {
            $type = (string) ($_POST['cost_type'] ?? '');
            [$amt, $aerr] = hrx_money($_POST['amount'] ?? '', true);
            $date = valid_date($_POST['cost_date'] ?? '');
            if (!isset(RECRUIT_COST_TYPES[$type]) || $aerr || !$amt || $amt <= 0 || !$date || $date > date('Y-m-d')) { flash('bad', 'Choose the type and enter the amount and a date (not in the future).'); redirect('recruitment.php?req=' . $rid . '#costs'); }
            db_exec('INSERT INTO recruitment_costs (requisition_id, cost_type, amount, cost_date, description, created_by) VALUES (?, ?, ?, ?, ?, ?)',
                    [$rid, $type, $amt, $date, post_str('description', 300) ?: null, (int) $user['id']]);
            audit((int) $r['company_id'], (int) $user['id'], 'recruitment_costs', (int) db()->insert_id, 'created', ['requisition_id' => $rid, 'type' => $type, 'amount' => $amt]);
            flash('ok', 'Cost recorded.');
        } else {
            $cid = post_id('cost_id') ?? 0;
            if (db_exec('DELETE FROM recruitment_costs WHERE id = ? AND requisition_id = ?', [$cid, $rid])) audit((int) $r['company_id'], (int) $user['id'], 'recruitment_costs', $cid, 'deleted', ['requisition_id' => $rid]);
            flash('ok', 'Cost removed.');
        }
        redirect('recruitment.php?req=' . $rid . '#costs');
    }

    if ($op === 'req_save') {
        if (!$manage) require_permission('recruitment.manage');
        $id = post_id('id');
        $row = $id ? rq_find($id) : null;
        if ($id && (!$row || !in_array($row['status'], ['draft', 'returned'], true))) { flash('bad', 'Only draft or returned requisitions can be edited.'); redirect('recruitment.php'); }
        $cid = $row ? (int) $row['company_id'] : (int) (allowed_company_ids()[0] ?? 0);
        $f = ['department_id' => post_id('department_id'), 'position_id' => post_id('position_id'), 'vacancies' => (int) ($_POST['vacancies'] ?? 1), 'hiring_reason' => (string) ($_POST['hiring_reason'] ?? ''),
              'employment_type' => (string) ($_POST['employment_type'] ?? ''), 'work_location_id' => post_id('work_location_id'), 'schedule' => post_str('schedule', 150),
              'required_start_date' => (string) ($_POST['required_start_date'] ?? ''), 'min_q' => trim(limit_text((string) ($_POST['min_qualifications'] ?? ''), 4000)),
              'pref_q' => trim(limit_text((string) ($_POST['preferred_qualifications'] ?? ''), 4000)),
              'req_docs' => trim(limit_text((string) ($_POST['required_documents'] ?? ''), 2000))];
        [$smin, $e1] = hrx_money($_POST['salary_min'] ?? ''); [$smax, $e2] = hrx_money($_POST['salary_max'] ?? '');
        if (!$f['department_id'] || !db_value("SELECT 1 FROM org_units WHERE id = ? AND company_id = ? AND unit_type IN ('department','section')", [$f['department_id'], $cid])) $err['department_id'] = 'Select the department.';
        if (!$f['position_id'] || !db_value('SELECT 1 FROM positions WHERE id = ? AND company_id = ?', [$f['position_id'], $cid])) $err['position_id'] = 'Select the position.';
        if ($f['vacancies'] < 1 || $f['vacancies'] > 500) $err['vacancies'] = 'Between 1 and 500.';
        if (!isset(HIRING_REASONS[$f['hiring_reason']])) $err['hiring_reason'] = 'Select the reason.';
        if (!isset(emp_types($cid)[$f['employment_type']])) $err['employment_type'] = 'Select the employment type.';
        if ($e1) $err['salary_min'] = $e1;
        if ($e2) $err['salary_max'] = $e2;
        if ($smin !== null && $smax !== null && $smax < $smin) $err['salary_max'] = 'The maximum is below the minimum.';
        $start = $f['required_start_date'] !== '' ? valid_date($f['required_start_date']) : null;
        if ($f['required_start_date'] !== '' && !$start) $err['required_start_date'] = 'Enter a valid date.';
        if ($f['work_location_id'] && !db_value('SELECT 1 FROM work_locations WHERE id = ? AND company_id = ?', [$f['work_location_id'], $cid])) $f['work_location_id'] = null;
        if (!$err) {
            $jd = db_value("SELECT id FROM job_descriptions WHERE position_id = ? AND status = 'approved' ORDER BY version_no DESC LIMIT 1", [$f['position_id']]);
            $vals = [$f['department_id'], $f['position_id'], $f['vacancies'], $f['hiring_reason'], $f['employment_type'], $smin, $smax, $f['work_location_id'], $f['schedule'] ?: null,
                     $start, $jd ? (int) $jd : null, $f['min_q'] ?: null, $f['pref_q'] ?: null, $f['req_docs'] ?: null];
            if ($row) db_exec('UPDATE job_requisitions SET department_id = ?, position_id = ?, vacancies = ?, hiring_reason = ?, employment_type = ?, salary_min = ?, salary_max = ?, work_location_id = ?,
                               schedule = ?, required_start_date = ?, job_description_id = ?, min_qualifications = ?, preferred_qualifications = ?, required_documents = ?, status = \'draft\' WHERE id = ?', array_merge($vals, [$id]));
            else {
                db_exec('INSERT INTO job_requisitions (department_id, position_id, vacancies, hiring_reason, employment_type, salary_min, salary_max, work_location_id, schedule, required_start_date,
                         job_description_id, min_qualifications, preferred_qualifications, required_documents, company_id, requisition_no, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                        array_merge($vals, [$cid, talent_next_no('job_requisitions', 'requisition_no', 'RQ'), $uid]));
                $id = (int) db()->insert_id;
            }
            audit($cid, $uid, 'job_requisitions', $id, $row ? 'updated' : 'created', ['vacancies' => $f['vacancies']]);
            flash('ok', 'Requisition saved as draft. Submit it for approval when ready.');
            redirect('recruitment.php?req=' . $id);
        }
    }

    // Requisition approval chain: Department head → HR → Management → Budget (approval engine)
    if ($op === 'req_submit' || $op === 'req_decide') {
        $id = post_id('id') ?? 0;
        $r = rq_find($id);
        if (!$r) { flash('bad', 'Requisition not found.'); redirect('recruitment.php'); }
        $back = 'recruitment.php?req=' . $id;
        $finish = function (string $st) use ($r, $id, $uid) {
            if ($st === 'approved') {
                db_exec("UPDATE job_requisitions SET status = 'approved', approved_by = ?, approved_at = NOW() WHERE id = ?", [$uid, $id]);
                if ($r['created_by']) notify_user((int) $r['created_by'], (int) $r['company_id'], 'recruitment', 'Requisition approved: ' . $r['position'], 'Post the vacancy.', 'recruitment.php?req=' . $id, 'rq_ok:' . $id);
            }
        };
        if ($op === 'req_submit') {
            if (!$manage || !in_array($r['status'], ['draft', 'returned'], true)) { flash('bad', 'Only draft or returned requisitions can be submitted.'); redirect($back); }
            $old = approval_for('requisition', $id);
            if ($old && $old['status'] === 'pending') approval_cancel((int) $old['id'], 'Resubmitted');
            db_exec("UPDATE job_requisitions SET status = 'for_approval' WHERE id = ?", [$id]);
            approval_start((int) $r['company_id'], 'requisition', $id, (int) ($r['created_by'] ?: $uid));
            $req = approval_for('requisition', $id);
            $st = recruit_auto_hr((int) $req['id'], (int) ($r['created_by'] ?: $uid));
            $finish($st);
            if ($st === 'pending') recruit_notify_next((int) $req['id'], (int) $r['company_id'], 'Requisition for approval: ' . $r['position'], $r['requisition_no'] . ' · ' . (int) $r['vacancies'] . ' vacancy(ies) · ' . $r['dept'], $back);
            audit((int) $r['company_id'], $uid, 'job_requisitions', $id, 'submitted', []);
            flash('ok', $st === 'approved' ? 'Approved (no approver was needed).' : 'Submitted for approval: Department head → HR → Management → Budget.');
            redirect($back);
        }
        $req = approval_for('requisition', $id);
        if (!$req || $r['status'] !== 'for_approval' || !approval_can_act($req, $user)) { flash('bad', 'This step is not yours to decide.'); redirect($back); }
        $dec = (string) ($_POST['decision'] ?? '');
        $remarks = trim(limit_text((string) ($_POST['remarks'] ?? ''), 1000)) ?: null;
        if (!in_array($dec, ['approve', 'return', 'reject'], true)) redirect($back);
        if ($dec !== 'approve' && !$remarks) { flash('bad', 'Give the reason.'); redirect($back); }
        $st = approval_act((int) $req['id'], $user, $dec === 'approve' ? 'approved' : 'rejected', $remarks);
        if ($st === 'pending') $st = recruit_auto_hr((int) $req['id'], (int) $r['created_by']);
        audit((int) $r['company_id'], $uid, 'job_requisitions', $id, 'decision_' . $dec, ['remarks' => $remarks]);
        if ($st === 'approved') { $finish('approved'); flash('ok', 'Approved by all. The vacancy can be posted.'); }
        elseif ($st === 'rejected') {
            $to = $dec === 'return' ? 'returned' : 'rejected';
            db_exec('UPDATE job_requisitions SET status = ?, remarks = CONCAT_WS(\'\n\', remarks, ?) WHERE id = ?', [$to, $remarks, $id]);
            if ($r['created_by']) notify_user((int) $r['created_by'], (int) $r['company_id'], 'recruitment', 'Requisition ' . $to . ': ' . $r['position'], (string) $remarks, $back, 'rq_dec:' . $id . ':' . $to . ':' . time());
            flash('ok', $to === 'returned' ? 'Returned for revision.' : 'Rejected.');
        } else {
            recruit_notify_next((int) $req['id'], (int) $r['company_id'], 'Requisition for approval: ' . $r['position'], $r['requisition_no'], $back);
            flash('ok', 'Approved. It goes to the next step.');
        }
        redirect($back);
    }

    if (in_array($op, ['req_post', 'req_cancel', 'req_filled'], true)) {
        $id = post_id('id') ?? 0;
        $r = rq_find($id);
        if (!$r) { flash('bad', 'Requisition not found.'); redirect('recruitment.php'); }
        $remarks = trim(limit_text((string) ($_POST['remarks'] ?? ''), 1000)) ?: null;
        $to = null;
        if ($op === 'req_submit' && $manage && in_array($r['status'], ['draft', 'returned'], true)) $to = 'for_approval';
        if (in_array($op, ['req_approve', 'req_reject', 'req_return'], true)) {
            if (!$approve) require_permission('recruitment.approve');
            if ($r['status'] !== 'for_approval') { flash('bad', 'It is not waiting for approval.'); redirect('recruitment.php?req=' . $id); }
            if ((int) $r['created_by'] === $uid && !is_super_admin()) { flash('bad', 'Someone else must approve a requisition you prepared.'); redirect('recruitment.php?req=' . $id); }
            if ($op !== 'req_approve' && !$remarks) { flash('bad', 'Give the reason.'); redirect('recruitment.php?req=' . $id); }
            $to = ['req_approve' => 'approved', 'req_reject' => 'rejected', 'req_return' => 'returned'][$op];
        }
        if ($op === 'req_post' && $manage && $r['status'] === 'approved') $to = 'posted';
        if ($op === 'req_cancel' && $manage && !in_array($r['status'], ['filled', 'cancelled'], true)) $to = 'cancelled';
        if ($op === 'req_filled' && $manage && $r['status'] === 'posted') $to = 'filled';
        if (!$to) { flash('bad', 'That action is not possible now.'); redirect('recruitment.php?req=' . $id); }
        $extra = '';
        $p = [$to];
        if ($to === 'approved') { $extra = ', approved_by = ?, approved_at = NOW()'; $p[] = $uid; }
        if ($to === 'posted') { $extra = ', posted_at = NOW(), posting_text = ?'; $p[] = trim(limit_text((string) ($_POST['posting_text'] ?? ''), 8000)) ?: null; }
        if ($remarks) { $extra .= ', remarks = CONCAT_WS(\'\n\', remarks, ?)'; $p[] = $remarks; }
        $p[] = $id;
        db_exec("UPDATE job_requisitions SET status = ?$extra WHERE id = ?", $p);
        audit((int) $r['company_id'], $uid, 'job_requisitions', $id, $to, ['remarks' => $remarks]);
        if ($to === 'for_approval') foreach (users_with_permission_any('recruitment.approve', (int) $r['company_id']) as $u) if ($u !== $uid) notify_user($u, (int) $r['company_id'], 'recruitment', 'Requisition for approval: ' . $r['position'], $r['requisition_no'] . ' · ' . (int) $r['vacancies'] . ' vacancy(ies) · ' . $r['dept'], 'recruitment.php?req=' . $id, 'rq_sub:' . $id . ':' . date('YmdHi'));
        if (in_array($to, ['approved', 'rejected', 'returned'], true) && $r['created_by']) notify_user((int) $r['created_by'], (int) $r['company_id'], 'recruitment', 'Requisition ' . JOBREQ_STATUS[$to][0] . ': ' . $r['position'], (string) $remarks, 'recruitment.php?req=' . $id, 'rq_dec:' . $id . ':' . $to);
        flash('ok', 'Requisition ' . strtolower(JOBREQ_STATUS[$to][0]) . '.');
        redirect('recruitment.php?req=' . $id);
    }

    if (!$manage && $op !== 'offer_decide') require_permission('recruitment.manage');   // offer decisions are checked by the approval engine below

    if ($op === 'applicant_add') {
        $rid = post_id('requisition_id') ?? 0;
        $r = rq_find($rid);
        if (!$r || $r['status'] !== 'posted') { flash('bad', 'Applicants are added to posted requisitions.'); redirect('recruitment.php' . ($r ? '?req=' . $rid : '')); }
        $f = ['first' => post_str('first_name', 100), 'last' => post_str('last_name', 100), 'email' => post_str('email', 150), 'mobile' => post_str('mobile_no', 30), 'source' => (string) ($_POST['source'] ?? 'other')];
        if ($f['first'] === '' || $f['last'] === '') { flash('bad', 'Enter the applicant\'s name.'); redirect('recruitment.php?req=' . $rid . '#addApplicant'); }
        if ($f['email'] !== '' && !filter_var($f['email'], FILTER_VALIDATE_EMAIL)) { flash('bad', 'Enter a valid e-mail address.'); redirect('recruitment.php?req=' . $rid . '#addApplicant'); }
        if (!isset(APP_SOURCES[$f['source']])) $f['source'] = 'other';
        // Same person again (e-mail) = same applicant record
        $existing = $f['email'] !== '' ? db_row('SELECT id FROM applicants WHERE company_id = ? AND email = ?', [(int) $r['company_id'], $f['email']]) : null;
        $moved = [];
        db()->begin_transaction();
        try {
            if ($existing) $apId = (int) $existing['id'];
            else {
                db_exec('INSERT INTO applicants (company_id, applicant_no, first_name, last_name, email, mobile_no, source) VALUES (?, ?, ?, ?, ?, ?, ?)',
                        [(int) $r['company_id'], talent_next_no('applicants', 'applicant_no', 'APL'), $f['first'], $f['last'], $f['email'] ?: null, $f['mobile'] ?: null, $f['source']]);
                $apId = (int) db()->insert_id;
            }
            $files = hrx_save_files('resume', 'recruitment/' . $apId, $moved, 1);
            if ($files) db_exec('UPDATE applicants SET resume_path = ? WHERE id = ?', [$files[0][0], $apId]);
            if (db_value('SELECT 1 FROM applications WHERE applicant_id = ? AND requisition_id = ?', [$apId, $rid])) throw new InvalidArgumentException('This applicant already applied to this requisition.');
            db_exec("INSERT INTO applications (applicant_id, requisition_id, applied_at, status) VALUES (?, ?, CURDATE(), 'new')", [$apId, $rid]);
            $appId = (int) db()->insert_id;
            db_exec("INSERT INTO application_status_history (application_id, from_status, to_status, changed_by) VALUES (?, NULL, 'new', ?)", [$appId, $uid]);
            db()->commit();
        } catch (InvalidArgumentException $ex) {
            db()->rollback(); foreach ($moved as $m) @unlink($m);
            flash('bad', $ex->getMessage()); redirect('recruitment.php?req=' . $rid . '#addApplicant');
        }
        audit((int) $r['company_id'], $uid, 'applications', $appId, 'created', ['requisition' => $r['requisition_no']]);
        flash('ok', $f['first'] . ' ' . $f['last'] . ' added.');
        redirect('recruitment.php?app=' . $appId);
    }

    if (in_array($op, ['app_status', 'interview_add', 'interview_result', 'interview_reschedule', 'interview_invited', 'profile_save', 'comm_add',
                       'offer_make', 'offer_decide', 'offer_send', 'offer_response', 'hire', 'portal_link', 'appdoc_review', 'interview_email'], true)) {
        if ($op !== 'offer_decide' && !$manage) require_permission('recruitment.manage');
        $appId = post_id('app') ?? 0;
        $a = ap_find($appId);
        if (!$a) { flash('bad', 'Application not found.'); redirect('recruitment.php?tab=pipeline'); }
        $back = 'recruitment.php?app=' . $appId;
        if ($a['status'] === 'hired') { flash('bad', 'This applicant is already hired.'); redirect($back); }
        if ($op === 'profile_save') {
            // Applicant profile: personal information, education, employment history, skills, certifications, references (JSON)
            $rowsOf = function (string $k, array $fields, int $max = 10): array {
                $out = [];
                foreach ((array) ($_POST[$k] ?? []) as $r) {
                    if (!is_array($r)) continue;
                    $row = [];
                    foreach ($fields as $f) $row[$f] = limit_text(trim((string) ($r[$f] ?? '')), 200);
                    if (implode('', $row) !== '') $out[] = $row;
                    if (count($out) >= $max) break;
                }
                return $out;
            };
            $prof = ['birth_date' => valid_date($_POST['birth_date'] ?? '') ?? '', 'sex' => in_array($_POST['sex'] ?? '', ['male', 'female'], true) ? $_POST['sex'] : '',
                     'civil_status' => post_str('civil_status', 30), 'skills' => trim(limit_text((string) ($_POST['skills'] ?? ''), 2000)),
                     'education' => $rowsOf('education', ['level', 'school', 'course', 'year']), 'employment' => $rowsOf('employment', ['company', 'position', 'from', 'to', 'reason']),
                     'certifications' => $rowsOf('certifications', ['name', 'issuer', 'year']), 'references' => $rowsOf('references', ['name', 'relationship', 'contact'], 5)];
            db_exec('UPDATE applicants SET profile = ?, address = ? WHERE id = ?', [json_encode($prof, JSON_UNESCAPED_UNICODE), trim(limit_text((string) ($_POST['address'] ?? ''), 500)) ?: null, (int) $a['applicant_id']]);
            audit((int) $a['company_id'], $uid, 'applicants', (int) $a['applicant_id'], 'profile_updated', []);
            flash('ok', 'Applicant profile saved.');
            redirect($back . '#profile');
        } elseif ($op === 'comm_add') {
            $sum = trim(limit_text((string) ($_POST['summary'] ?? ''), 2000));
            if ($sum === '') { flash('bad', 'Write what was said or sent.'); redirect($back . '#comms'); }
            comm_log((int) $a['applicant_id'], $appId, (string) ($_POST['channel'] ?? 'other'), (string) ($_POST['direction'] ?? 'out'), $sum, $uid);
            flash('ok', 'Communication recorded.');
            redirect($back . '#comms');
        } elseif ($op === 'interview_reschedule') {
            $ivId = post_id('interview_id') ?? 0;
            $ivr = db_row("SELECT * FROM interviews WHERE id = ? AND application_id = ? AND status IN ('scheduled','rescheduled')", [$ivId, $appId]);
            $ts = strtotime((string) ($_POST['scheduled_at'] ?? ''));
            $why = post_str('reason', 300);
            if (!$ivr || !$ts || $why === '') { flash('bad', 'Enter the new date and time and the reason.'); redirect($back . '#interviews'); }
            db_exec("UPDATE interviews SET scheduled_at = ?, status = 'rescheduled', reschedule_count = reschedule_count + 1, reschedule_reason = ?, invitation_sent_at = NULL WHERE id = ?", [date('Y-m-d H:i:s', $ts), $why, $ivId]);
            comm_log((int) $a['applicant_id'], $appId, 'other', 'out', 'Interview rescheduled to ' . date('M j, Y g:i A', $ts) . ': ' . $why, $uid);
            if ($ivr['interviewer_id'] && ($ivUser = user_of_employee((int) $ivr['interviewer_id']))) notify_user($ivUser, (int) $a['company_id'], 'recruitment', 'Interview moved: ' . $a['first_name'] . ' ' . $a['last_name'], 'New time ' . date('M j, g:i A', $ts) . '. ' . $why, $back, 'iv_resched:' . $ivId . ':' . $ts);
            flash('ok', 'Interview rescheduled. Send the applicant the new invitation.');
            redirect($back . '#interviews');
        } elseif ($op === 'portal_link') {
            // Pre-employment requirements link (30 days; a new link replaces the old one)
            $link = portal_issue_link($appId, $uid);
            $mailed = applicant_mail($a + ['applicant_id' => (int) $a['applicant_id'], 'app_id' => $appId], 'Your pre-employment requirements — ' . $a['position'],
                "Dear {$a['first_name']},\n\nPlease upload your pre-employment requirements for the position of {$a['position']} using this secure link (valid for " . PORTAL_LINK_DAYS . " days):\n\n$link\n\n"
                . "Do not share this link. If you have questions, reply to this e-mail or call our HR office.\n\n— Human Resources", 'portal_link', $uid);
            if (!$mailed) $_SESSION['portal_link'][$appId] = $link;      // shown once on the page
            comm_log((int) $a['applicant_id'], $appId, $mailed ? 'email' : 'other', 'out', 'Requirements link created (valid ' . PORTAL_LINK_DAYS . ' days)' . ($mailed ? ' and e-mailed.' : '.'), $uid);
            audit((int) $a['company_id'], $uid, 'applications', $appId, 'portal_link', ['mailed' => $mailed]);
            flash('ok', $mailed ? 'The requirements link was e-mailed to the applicant.' : 'Requirements link created — copy it below and send it to the applicant (shown only once).');
            redirect($back . '#requirements');
        } elseif ($op === 'appdoc_review') {
            $did = post_id('doc_id') ?? 0;
            $d = db_row('SELECT * FROM applicant_documents WHERE id = ? AND application_id = ?', [$did, $appId]);
            $dec = ($_POST['decision'] ?? '') === 'verify' ? 'verified' : 'rejected';
            $remarks = trim(limit_text((string) ($_POST['remarks'] ?? ''), 500)) ?: null;
            if (!$d || ($dec === 'rejected' && !$remarks)) { flash('bad', 'Give the reason for rejecting (the applicant sees it).'); redirect($back . '#requirements'); }
            db_exec('UPDATE applicant_documents SET status = ?, remarks = ?, reviewed_by = ?, reviewed_at = NOW() WHERE id = ?', [$dec, $remarks, $uid, $did]);
            audit((int) $a['company_id'], $uid, 'applicant_documents', $did, $dec, ['remarks' => $remarks]);
            if ($dec === 'rejected') applicant_mail($a + ['applicant_id' => (int) $a['applicant_id'], 'app_id' => $appId], 'Please upload a requirement again',
                "Dear {$a['first_name']},\n\nOne of your pre-employment documents needs to be uploaded again: $remarks\n\nUse the same link we sent you. If it expired, contact our HR office.\n\n— Human Resources", 'portal_reject', $uid);
            flash('ok', $dec === 'verified' ? 'Verified.' : 'Rejected. The applicant sees the reason on the portal.');
            redirect($back . '#requirements');
        } elseif ($op === 'interview_email') {
            $ivId = post_id('interview_id') ?? 0;
            $ivr = db_row('SELECT * FROM interviews WHERE id = ? AND application_id = ?', [$ivId, $appId]);
            $company = (string) db_value('SELECT name FROM companies WHERE id = ?', [(int) $a['company_id']]);
            if (!$ivr || !applicant_mail($a + ['applicant_id' => (int) $a['applicant_id'], 'app_id' => $appId], 'Interview invitation — ' . $a['position'], interview_invitation($ivr, $a, $company), 'interview_invitation', $uid)) {
                flash('bad', 'The invitation could not be e-mailed (check the applicant\'s e-mail address and the e-mail settings).'); redirect($back . '#interviews');
            }
            db_exec('UPDATE interviews SET invitation_sent_at = NOW() WHERE id = ?', [$ivId]);
            flash('ok', 'Invitation e-mailed to ' . $a['email'] . '.');
            redirect($back . '#interviews');
        } elseif ($op === 'interview_invited') {
            $ivId = post_id('interview_id') ?? 0;
            $ivr = db_row('SELECT * FROM interviews WHERE id = ? AND application_id = ?', [$ivId, $appId]);
            $ch = in_array($_POST['channel'] ?? '', ['email', 'sms', 'call', 'message'], true) ? $_POST['channel'] : 'email';
            if ($ivr) {
                db_exec('UPDATE interviews SET invitation_sent_at = NOW() WHERE id = ?', [$ivId]);
                comm_log((int) $a['applicant_id'], $appId, $ch, 'out', 'Invitation sent: ' . (INTERVIEW_TYPES[$ivr['interview_type']] ?? 'interview') . ' on ' . date('M j, Y g:i A', strtotime($ivr['scheduled_at'])), $uid);
            }
            flash('ok', 'Invitation recorded in the communication history.');
            redirect($back . '#interviews');
        } elseif ($op === 'app_status') {
            $to = (string) ($_POST['status'] ?? '');
            if (!isset(APP_STATUS[$to]) || in_array($to, ['hired', 'accepted', 'declined'], true)) { flash('bad', 'Choose a status (offers and hiring use their own buttons).'); redirect($back); }
            app_set_status($appId, $to, $uid, trim(limit_text((string) ($_POST['notes'] ?? ''), 1000)) ?: null);
            audit((int) $a['company_id'], $uid, 'applications', $appId, 'status', ['to' => $to]);
            flash('ok', 'Status changed to ' . APP_STATUS[$to] . '.');
        } elseif ($op === 'interview_add') {
            $type = (string) ($_POST['interview_type'] ?? '');
            $at = (string) ($_POST['scheduled_at'] ?? '');
            $ts = strtotime($at);
            $mode = ($_POST['mode'] ?? '') === 'online' ? 'online' : 'face_to_face';
            if (!isset(INTERVIEW_TYPES[$type]) || !$ts) { flash('bad', 'Choose the type and the date and time.'); redirect($back . '#interviews'); }
            // The interviewer is an employee (interviews.interviewer_id → employees) of the same company with an active account
            $iv = post_id('interviewer_id');
            if ($iv && !db_value("SELECT 1 FROM employees e JOIN users u ON u.employee_id = e.id AND u.is_active = 1
                                  WHERE e.id = ? AND e.company_id = ? AND e.deleted_at IS NULL AND e.employment_status IN ('active','on_leave')", [$iv, (int) $a['company_id']])) {
                flash('bad', 'Choose an interviewer from the list.'); redirect($back . '#interviews');
            }
            $qs = array_values(array_filter(array_map(fn ($q) => limit_text(trim($q), 300), preg_split('/\R/', (string) ($_POST['questions'] ?? ''))), fn ($q) => $q !== ''));
            if (!$qs) $qs = INTERVIEW_QUESTIONS[$type];
            $answers = json_encode(array_map(fn ($q) => ['q' => $q, 'score' => null, 'note' => ''], array_slice($qs, 0, 15)), JSON_UNESCAPED_UNICODE);
            db_exec("INSERT INTO interviews (application_id, interview_type, mode, scheduled_at, location_or_link, interviewer_id, answers, status) VALUES (?, ?, ?, ?, ?, ?, ?, 'scheduled')",
                    [$appId, $type, $mode, date('Y-m-d H:i:s', $ts), post_str('location_or_link', 500) ?: null, $iv, $answers]);
            app_set_status($appId, $type === 'assessment' ? 'for_assessment' : ($type === 'final' ? 'for_final_interview' : 'for_interview'), $uid);
            if ($iv && ($ivUser = user_of_employee($iv))) notify_user($ivUser, (int) $a['company_id'], 'recruitment', INTERVIEW_TYPES[$type] . ': ' . $a['first_name'] . ' ' . $a['last_name'], $a['position'] . ' · ' . date('M j, g:i A', $ts), $back, 'iv:' . $appId . ':' . $ts);
            flash('ok', INTERVIEW_TYPES[$type] . ' scheduled.');
        } elseif ($op === 'interview_result') {
            $ivId = post_id('interview_id') ?? 0;
            $ivr = db_row('SELECT * FROM interviews WHERE id = ? AND application_id = ?', [$ivId, $appId]);
            $rec = (string) ($_POST['recommendation'] ?? '');
            $st = in_array($_POST['istatus'] ?? '', ['completed', 'no_show', 'cancelled'], true) ? $_POST['istatus'] : 'completed';
            if (!$ivr || ($st === 'completed' && !in_array($rec, ['proceed', 'hold', 'reject'], true))) { flash('bad', 'Choose the recommendation.'); redirect($back . '#interviews'); }
            // Evaluation form: a 1–5 score and a note per question → rating = average (1–5)
            $qs = interview_questions($ivr); $sum = 0; $n = 0;
            foreach ($qs as $k => &$q) {
                $sc = (int) ($_POST['qscore'][$k] ?? 0);
                $q['score'] = $sc >= 1 && $sc <= 5 ? $sc : null;
                $q['note'] = limit_text(trim((string) ($_POST['qnote'][$k] ?? '')), 500);
                if ($q['score']) { $sum += $q['score']; $n++; }
            }
            unset($q);
            if ($st === 'completed' && $n < count($qs)) { flash('bad', 'Score every question (1–5) to complete the interview evaluation.'); redirect($back . '#interviews'); }
            $rating = $n ? round($sum / $n, 2) : null;
            db_exec('UPDATE interviews SET status = ?, rating = ?, recommendation = ?, comments = ?, answers = ? WHERE id = ?',
                    [$st, $st === 'completed' ? $rating : null, $st === 'completed' ? $rec : null, trim(limit_text((string) ($_POST['comments'] ?? ''), 4000)) ?: null, json_encode($qs, JSON_UNESCAPED_UNICODE), $ivId]);
            if ($st === 'no_show') {
                $ns = (int) db_value("SELECT COUNT(*) FROM interviews WHERE application_id = ? AND status = 'no_show'", [$appId]);
                comm_log((int) $a['applicant_id'], $appId, 'other', 'in', 'No-show: ' . (INTERVIEW_TYPES[$ivr['interview_type']] ?? 'interview') . ' on ' . date('M j, Y g:i A', strtotime($ivr['scheduled_at'])) . " ($ns no-show(s))", $uid);
                if ($ns >= MAX_NO_SHOWS) { app_set_status($appId, 'withdrawn', $uid, "Withdrawn automatically after $ns no-shows"); flash('ok', "No-show recorded. The application was withdrawn after $ns no-shows."); redirect($back . '#interviews'); }
            }
            if ($st === 'completed') {
                $next = $ivr['interview_type'] === 'assessment' ? ($rec === 'reject' ? 'failed_assessment' : 'passed_assessment') : ($rec === 'reject' ? 'disqualified' : 'interviewed');
                app_set_status($appId, $next, $uid);
            }
            flash('ok', 'Result recorded.');
        } elseif ($op === 'offer_make') {
            [$sal, $e] = hrx_money($_POST['basic_salary'] ?? '', true);
            $start = valid_date($_POST['start_date'] ?? '');
            $exp = valid_date($_POST['expires_at'] ?? '');
            $prob = (int) ($_POST['probation_months'] ?? 6);
            $type = (string) ($_POST['employment_type'] ?? $a['employment_type']);
            if ($e || !$sal || !$start || $prob < 0 || $prob > 6 || !isset(emp_types((int) $a['company_id'])[$type])) { flash('bad', 'Enter the salary, start date, employment type and probation (0–6 months, Labor Code).'); redirect($back . '#offer'); }
            if (db_value("SELECT 1 FROM job_offers WHERE application_id = ? AND status IN ('sent','accepted')", [$appId])) { flash('bad', 'An offer is already out.'); redirect($back . '#offer'); }
            $allow = [];
            foreach ((array) ($_POST['allow_name'] ?? []) as $k => $nm) {
                $nm = limit_text(trim((string) $nm), 60); [$amt] = hrx_money($_POST['allow_amount'][$k] ?? '');
                if ($nm !== '' && $amt) $allow[$nm] = $amt;
            }
            db_exec("INSERT INTO job_offers (application_id, position_id, department_id, employment_type, basic_salary, benefits, work_schedule, start_date, probation_months, conditions, expires_at, status, created_by, allowances)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'for_approval', ?, ?)",
                    [$appId, (int) $a['position_id'], (int) $a['department_id'], $type, $sal, post_str('benefits', 1000) ?: null, post_str('work_schedule', 150) ?: null, $start, $prob,
                     trim(limit_text((string) ($_POST['conditions'] ?? ''), 2000)) ?: null, $exp, $uid, $allow ? json_encode($allow, JSON_UNESCAPED_UNICODE) : null]);
            $oid = (int) db()->insert_id;
            app_set_status($appId, 'for_job_offer', $uid);
            audit((int) $a['company_id'], $uid, 'job_offers', $oid, 'for_approval', ['salary' => $sal]);
            approval_start((int) $a['company_id'], 'job_offer', $oid, $uid);
            $req = approval_for('job_offer', $oid);
            $st = recruit_auto_hr((int) $req['id'], $uid);
            if ($st === 'approved') db_exec("UPDATE job_offers SET status = 'approved', approved_by = ?, approved_at = NOW() WHERE id = ?", [$uid, $oid]);
            else recruit_notify_next((int) $req['id'], (int) $a['company_id'], 'Job offer for approval: ' . $a['first_name'] . ' ' . $a['last_name'], $a['position'] . ' · ' . hrx_peso($sal) . ' / month', $back . '#offer');
            flash('ok', $st === 'approved' ? 'Job offer approved. Send it to the applicant.' : 'Job offer submitted for approval (HR → Management).');
        } elseif ($op === 'offer_decide') {
            $o = db_row("SELECT * FROM job_offers WHERE application_id = ? AND status = 'for_approval' ORDER BY id DESC LIMIT 1", [$appId]);
            $req = $o ? approval_for('job_offer', (int) $o['id']) : null;
            if (!$o || !$req || !approval_can_act($req, $user)) { flash('bad', 'This step is not yours to decide.'); redirect($back . '#offer'); }
            $ok = ($_POST['decision'] ?? '') === 'approve';
            $remarks = trim(limit_text((string) ($_POST['remarks'] ?? ''), 1000)) ?: null;
            if (!$ok && !$remarks) { flash('bad', 'Give the reason.'); redirect($back . '#offer'); }
            $st = approval_act((int) $req['id'], $user, $ok ? 'approved' : 'rejected', $remarks);
            if ($st === 'pending') $st = recruit_auto_hr((int) $req['id'], (int) $o['created_by']);
            audit((int) $a['company_id'], $uid, 'job_offers', (int) $o['id'], $ok ? 'step_approved' : 'returned', ['remarks' => $remarks]);
            if ($st === 'approved') {
                db_exec("UPDATE job_offers SET status = 'approved', approved_by = ?, approved_at = NOW() WHERE id = ?", [$uid, (int) $o['id']]);
                if ($o['created_by']) notify_user((int) $o['created_by'], (int) $a['company_id'], 'recruitment', 'Job offer approved: ' . $a['first_name'] . ' ' . $a['last_name'], 'Send it to the applicant.', $back . '#offer', 'of_ok:' . (int) $o['id']);
                flash('ok', 'Job offer approved. HR can send it now.');
            } elseif ($st === 'rejected') {
                db_exec("UPDATE job_offers SET status = 'draft' WHERE id = ?", [(int) $o['id']]);
                if ($o['created_by']) notify_user((int) $o['created_by'], (int) $a['company_id'], 'recruitment', 'Job offer returned: ' . $a['first_name'] . ' ' . $a['last_name'], (string) $remarks, $back . '#offer', 'of_ret:' . (int) $o['id'] . ':' . time());
                flash('ok', 'Returned to HR.');
            } else {
                recruit_notify_next((int) $req['id'], (int) $a['company_id'], 'Job offer for approval: ' . $a['first_name'] . ' ' . $a['last_name'], $a['position'], $back . '#offer');
                flash('ok', 'Approved. It goes to the next step.');
            }
        } elseif ($op === 'offer_send') {
            $o = db_row("SELECT * FROM job_offers WHERE application_id = ? AND status = 'approved' ORDER BY id DESC LIMIT 1", [$appId]);
            if (!$o) { flash('bad', 'Only an approved offer can be sent.'); redirect($back . '#offer'); }
            $token = offer_issue_token((int) $o['id'], $o['expires_at']);
            db_exec("UPDATE job_offers SET status = 'sent', sent_at = NOW() WHERE id = ?", [(int) $o['id']]);
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $link = $scheme . '://' . preg_replace('/[^A-Za-z0-9.:\-\[\]]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost')) . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\') . '/offer.php?t=' . $token;
            $_SESSION['offer_link'][(int) $o['id']] = $link;      // shown once on the page, never stored in plain text
            if (applicant_mail($a + ['applicant_id' => (int) $a['applicant_id'], 'app_id' => $appId], 'Job offer — ' . $a['position'],
                "Dear {$a['first_name']},\n\nWe are pleased to offer you the position of {$a['position']}. Read the offer and accept or decline it here (the link works once, until " . ($o['expires_at'] ? fmt_date($o['expires_at'], 'F j, Y') : 'the offer expires') . "):\n\n$link\n\nDo not share this link.\n\n— Human Resources", 'job_offer', $uid)) {
                unset($_SESSION['offer_link'][(int) $o['id']]);
                flash('ok', 'Offer sent: the acceptance link was e-mailed to ' . $a['email'] . '.'); redirect($back . '#offer');
            }
            comm_log((int) $a['applicant_id'], $appId, in_array($_POST['channel'] ?? '', ['email', 'sms', 'message'], true) ? $_POST['channel'] : 'email', 'out', 'Job offer sent with a secure acceptance link (valid until ' . ($o['expires_at'] ? fmt_date($o['expires_at']) : '14 days') . ').', $uid);
            audit((int) $a['company_id'], $uid, 'job_offers', (int) $o['id'], 'sent', []);
            flash('ok', 'Offer sent. Copy the acceptance link below and send it to the applicant — it is shown only once.');
        } elseif ($op === 'offer_response') {
            $o = db_row("SELECT * FROM job_offers WHERE application_id = ? AND status = 'sent' ORDER BY id DESC LIMIT 1", [$appId]);
            $ans = ($_POST['answer'] ?? '') === 'accepted' ? 'accepted' : 'declined';
            if (!$o) { flash('bad', 'No offer is waiting for an answer.'); redirect($back . '#offer'); }
            db_exec('UPDATE job_offers SET status = ?, responded_at = NOW(), accept_token_hash = NULL WHERE id = ?', [$ans, (int) $o['id']]);
            comm_log((int) $a['applicant_id'], $appId, 'other', 'in', 'Applicant ' . $ans . ' the job offer (recorded by HR).', $uid);
            app_set_status($appId, $ans, $uid);
            flash('ok', $ans === 'accepted' ? 'Offer accepted. You can hire the applicant now.' : 'Offer declined.');
        } elseif ($op === 'hire') {
            $o = db_row("SELECT * FROM job_offers WHERE application_id = ? AND status = 'accepted' ORDER BY id DESC LIMIT 1", [$appId]);
            if (!$o) { flash('bad', 'Hire after the job offer is accepted.'); redirect($back . '#offer'); }
            $cid = (int) $a['company_id'];
            db()->begin_transaction();
            try {
                $no = talent_next_employee_no($cid);
                db_exec("INSERT INTO employees (company_id, employee_no, first_name, last_name, email, mobile_no, position_id, org_unit_id, employment_type, employment_status, date_hired)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', ?)",
                        [$cid, $no, $a['first_name'], $a['last_name'], $a['email'], $a['mobile_no'], (int) $o['position_id'], $o['department_id'] ? (int) $o['department_id'] : null, $o['employment_type'], $o['start_date']]);
                $eid = (int) db()->insert_id;
                $basic = (float) $o['basic_salary'];
                db_exec('INSERT INTO Employee_Compensation (EmployeeID, BasicSalary, MonthlyRate, DailyRate, HourlyRate, EffectiveDate, IsActive) VALUES (?, ?, ?, ?, ?, ?, 1)',
                        [$eid, $basic, $basic, round($basic * 12 / 261, 2), round($basic * 12 / 261 / 8, 2), $o['start_date']]);
                db_exec('UPDATE job_offers SET employee_id = ? WHERE id = ?', [$eid, (int) $o['id']]);
                db_exec('UPDATE applicants SET converted_employee_id = ? WHERE id = ?', [$eid, (int) $a['applicant_id']]);
                app_set_status($appId, 'hired', $uid);
                onboarding_create($eid, $o['start_date']);
                portal_import_on_hire($appId, $eid, $cid, $uid);        // the applicant's uploaded requirements move to the 201 file
                require_once __DIR__ . '/includes/history_lib.php';
                job_history_record($cid, $eid, 'hired', $o['start_date'], [], ['position_id' => (int) $o['position_id'], 'org_unit_id' => $o['department_id'] ? (int) $o['department_id'] : null, 'employment_type' => $o['employment_type']],
                                   'Hired through recruitment (' . $a['requisition_no'] . ')', $uid);
                $hired = (int) db_value("SELECT COUNT(*) FROM applications WHERE requisition_id = ? AND status = 'hired'", [(int) $a['requisition_id']]);
                if ($hired >= (int) $a['vacancies']) db_exec("UPDATE job_requisitions SET status = 'filled' WHERE id = ? AND status = 'posted'", [(int) $a['requisition_id']]);
                db()->commit();
            } catch (Throwable $ex) {
                db()->rollback();
                flash('bad', 'Not hired: ' . (DEBUG ? $ex->getMessage() : 'please try again.'));
                redirect($back);
            }
            audit($cid, $uid, 'employees', $eid, 'hired_from_recruitment', ['application' => $appId, 'employee_no' => $no]);
            flash('ok', $a['first_name'] . ' ' . $a['last_name'] . ' hired as ' . $no . '. Complete the employee record and the onboarding checklist.');
            redirect('onboarding.php?employee=' . $eid);
        }
        redirect($back);
    }
    if (!$err) redirect('recruitment.php');
}

/** Users holding a permission in the company (active). */
function users_with_permission_any(string $perm, int $companyId): array
{
    return array_map(fn ($r) => (int) $r['id'], db_rows("SELECT DISTINCT u.id FROM users u JOIN user_roles ur ON ur.user_id = u.id JOIN role_permissions rp ON rp.role_id = ur.role_id
                     JOIN permissions p ON p.id = rp.permission_id WHERE u.is_active = 1 AND p.name = ? AND (ur.company_id IS NULL OR ur.company_id = ?)", [$perm, $companyId]));
}

$cid0 = (int) (allowed_company_ids()[0] ?? 0);

// ------------------------------------------------------------------ requisition form
if (($_GET['action'] ?? '') === 'new' || get_id('edit') || $form || ($err && ($_POST['op'] ?? '') === 'req_save')) {
    if (!$manage) require_permission('recruitment.manage');
    $row = ($e = get_id('edit') ?? post_id('id')) ? rq_find($e) : null;
    $v = $_SERVER['REQUEST_METHOD'] === 'POST' ? array_merge($_POST, ['salary_min' => $_POST['salary_min'] ?? '', 'salary_max' => $_POST['salary_max'] ?? ''])
         : ($row ?? ['department_id' => '', 'position_id' => get_id('position') ?? '', 'vacancies' => 1, 'hiring_reason' => 'additional', 'employment_type' => 'probationary', 'salary_min' => '', 'salary_max' => '',
                     'work_location_id' => '', 'schedule' => '', 'required_start_date' => '', 'min_qualifications' => '', 'preferred_qualifications' => '']);
    $depts = []; foreach (db_rows("SELECT id, name FROM org_units WHERE unit_type IN ('department','section') AND is_active = 1 AND company_id = ? ORDER BY name", [$cid0]) as $d) $depts[(int) $d['id']] = $d['name'];
    $poss = []; foreach (db_rows('SELECT id, code, title FROM positions WHERE is_active = 1 AND company_id = ? ORDER BY title', [$cid0]) as $p) $poss[(int) $p['id']] = $p['title'] . ' (' . $p['code'] . ')';
    $sites = []; foreach (db_rows('SELECT id, name FROM work_locations WHERE is_active = 1 AND company_id = ? ORDER BY name', [$cid0]) as $w) $sites[(int) $w['id']] = $w['name'];
    layout_start($row ? 'Edit requisition' : 'New job requisition', 'rec_new');
    ?>
    <section class="page-head"><div><p class="crumbs"><a href="recruitment.php">Recruitment</a> / <?= $row ? e($row['requisition_no']) : 'New requisition' ?></p><h1><?= $row ? 'Edit requisition' : 'New job requisition' ?></h1>
      <p class="muted">After approval it can be posted as a vacancy and applicants can be added.</p></div></section>
    <form method="post" action="recruitment.php" class="emp-form" novalidate>
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="req_save"><?php if ($row): ?><input type="hidden" name="id" value="<?= (int) $row['id'] ?>"><?php endif; ?>
      <fieldset class="panel form-section"><legend>Position</legend><div class="form-grid form-grid--3">
        <label class="field"><span class="field__label">Department</span><select class="input" name="department_id"<?= ui_aria($err, 'department_id') ?>><?= ui_options($depts, $v['department_id'] ?? '', 'Select') ?></select><?= ui_err($err, 'department_id') ?></label>
        <label class="field"><span class="field__label">Position</span><select class="input" name="position_id"<?= ui_aria($err, 'position_id') ?>><?= ui_options($poss, $v['position_id'] ?? '', 'Select') ?></select><span class="field__hint"><a href="job_descriptions.php?tab=positions">Positions</a> · its approved job description is linked</span><?= ui_err($err, 'position_id') ?></label>
        <label class="field"><span class="field__label">Vacancies</span><input class="input" type="number" min="1" max="500" name="vacancies" value="<?= (int) ($v['vacancies'] ?? 1) ?>"<?= ui_aria($err, 'vacancies') ?>><?= ui_err($err, 'vacancies') ?></label>
        <label class="field"><span class="field__label">Hiring reason</span><select class="input" name="hiring_reason"><?= ui_options(HIRING_REASONS, $v['hiring_reason'] ?? '') ?></select><?= ui_err($err, 'hiring_reason') ?></label>
        <label class="field"><span class="field__label">Employment type</span><select class="input" name="employment_type"><?= ui_options(emp_types($cid0), $v['employment_type'] ?? '') ?></select><?= ui_err($err, 'employment_type') ?></label>
        <label class="field"><span class="field__label">Required start date</span><input class="input" type="date" name="required_start_date" value="<?= e((string) ($v['required_start_date'] ?? '')) ?>"><?= ui_err($err, 'required_start_date') ?></label>
        <label class="field"><span class="field__label">Salary minimum (₱)</span><input class="input" name="salary_min" inputmode="decimal" value="<?= e((string) ($v['salary_min'] ?? '')) ?>"><?= ui_err($err, 'salary_min') ?></label>
        <label class="field"><span class="field__label">Salary maximum (₱)</span><input class="input" name="salary_max" inputmode="decimal" value="<?= e((string) ($v['salary_max'] ?? '')) ?>"><?= ui_err($err, 'salary_max') ?></label>
        <label class="field"><span class="field__label">Work site</span><select class="input" name="work_location_id"><?= ui_options($sites, $v['work_location_id'] ?? '', 'Not set') ?></select></label>
      </div>
      <label class="field"><span class="field__label">Schedule</span><input class="input" name="schedule" maxlength="150" value="<?= e((string) ($v['schedule'] ?? '')) ?>" placeholder="e.g. Mon–Sat, 8:00 AM–5:00 PM"></label>
      <label class="field"><span class="field__label">Minimum qualifications</span><textarea class="input" name="min_qualifications" rows="3" maxlength="4000"><?= e((string) ($v['min_qualifications'] ?? '')) ?></textarea></label>
      <label class="field"><span class="field__label">Preferred qualifications</span><textarea class="input" name="preferred_qualifications" rows="2" maxlength="4000"><?= e((string) ($v['preferred_qualifications'] ?? '')) ?></textarea></label>
      <label class="field"><span class="field__label">Required documents</span><textarea class="input" name="required_documents" rows="2" maxlength="2000" placeholder="e.g. Résumé, transcript of records, NBI clearance, certificate of employment"><?= e((string) ($v['required_documents'] ?? '')) ?></textarea></label>
      </fieldset>
      <div class="form-actions"><a class="btn btn--ghost" href="recruitment.php">Cancel</a><button class="btn btn--primary" type="submit">Save draft</button></div>
    </form>
    <?php
    layout_end();
    exit;
}

// ------------------------------------------------------------------ one application
if ($appId = get_id('app')) {
    $a = ap_find($appId);
    if (!$a) { flash('bad', 'Application not found.'); redirect('recruitment.php?tab=pipeline'); }
    $hist = db_rows('SELECT h.*, u.name AS by_name FROM application_status_history h LEFT JOIN users u ON u.id = h.changed_by WHERE h.application_id = ? ORDER BY h.id', [$appId]);
    $ivs = db_rows("SELECT i.*, CONCAT(ie.first_name, ' ', ie.last_name) AS interviewer FROM interviews i LEFT JOIN employees ie ON ie.id = i.interviewer_id WHERE i.application_id = ? ORDER BY i.scheduled_at", [$appId]);
    $offer = db_row('SELECT * FROM job_offers WHERE application_id = ? ORDER BY id DESC LIMIT 1', [$appId]);
    $others = db_rows('SELECT a.id, a.status, r.requisition_no, p.title FROM applications a JOIN job_requisitions r ON r.id = a.requisition_id JOIN positions p ON p.id = r.position_id WHERE a.applicant_id = ? AND a.id <> ?', [(int) $a['applicant_id'], $appId]);
    $users = []; foreach (db_rows("SELECT e.id, e.first_name, e.last_name FROM employees e JOIN users u ON u.employee_id = e.id AND u.is_active = 1
                                   WHERE e.company_id = ? AND e.deleted_at IS NULL AND e.employment_status IN ('active','on_leave') ORDER BY e.last_name, e.first_name", [(int) $a['company_id']]) as $u) $users[(int) $u['id']] = $u['last_name'] . ', ' . $u['first_name'];
    $open = !in_array($a['status'], ['hired', 'disqualified', 'failed_assessment', 'declined', 'withdrawn'], true);
    layout_start('Applicant · ' . $a['first_name'] . ' ' . $a['last_name'], 'rec_pipeline');
    ?>
    <section class="page-head"><div><p class="crumbs"><a href="recruitment.php?req=<?= (int) $a['requisition_id'] ?>"><?= e($a['requisition_no']) ?> · <?= e($a['position']) ?></a> / <?= e($a['applicant_no']) ?></p>
      <h1><?= e($a['first_name'] . ' ' . $a['last_name']) ?> <span class="chip chip--ready"><?= e(APP_STATUS[$a['status']] ?? $a['status']) ?></span></h1>
      <p class="muted"><?= e($a['position']) ?> · <?= e($a['dept']) ?> · applied <?= e(fmt_date($a['applied_at'])) ?> · source <?= e(APP_SOURCES[$a['source']] ?? '—') ?></p></div>
      <?php if ($a['converted_employee_id']): ?><div class="page-actions"><a class="btn btn--primary" href="register_employee.php?action=view&amp;id=<?= (int) $a['converted_employee_id'] ?>">Open employee record</a></div><?php endif; ?></section>
    <ol class="er-steps" aria-label="Stage"><?php $cur = app_stage($a['status']); foreach (array_slice(APP_STAGES, 0, 5, true) as $k => [$l]): $ks = array_keys(APP_STAGES); ?>
      <li class="<?= array_search($k, $ks, true) < array_search($cur, $ks, true) ? 'is-done' : ($k === $cur ? 'is-current' : '') ?>"><?= e($l) ?></li><?php endforeach; ?></ol>
    <div class="grid gap-5 xl:grid-cols-3">
      <div class="grid gap-5 content-start xl:col-span-2">
        <section class="panel"><h2>Applicant</h2><dl class="facts">
          <div><dt>Applicant no.</dt><dd class="mono"><?= e($a['applicant_no']) ?></dd></div>
          <div><dt>E-mail</dt><dd><?= e($a['email'] ?: '—') ?></dd></div><div><dt>Mobile</dt><dd><?= e($a['mobile_no'] ?: '—') ?></dd></div>
          <div><dt>Résumé</dt><dd><?= $a['resume_path'] ? '<a href="recruitment.php?resume=' . (int) $a['applicant_id'] . '" target="_blank" rel="noopener">Open</a>' : '—' ?></dd></div>
          <?php if ($others): ?><div><dt>Other applications</dt><dd><?php foreach ($others as $o): ?><a href="recruitment.php?app=<?= (int) $o['id'] ?>"><?= e($o['requisition_no'] . ' · ' . $o['title']) ?></a> (<?= e(APP_STATUS[$o['status']] ?? '') ?>)<br><?php endforeach; ?></dd></div><?php endif; ?>
        </dl></section>
        <?php $prof = applicant_profile($a['profile'] ?? null); $comms = db_rows('SELECT c.*, u.name AS by_name FROM applicant_communications c LEFT JOIN users u ON u.id = c.created_by WHERE c.applicant_id = ? ORDER BY c.id DESC LIMIT 100', [(int) $a['applicant_id']]);
              $company = (string) db_value('SELECT name FROM companies WHERE id = ?', [(int) $a['company_id']]); ?>
        <section class="panel" id="profile"><div class="panel__head"><h2>Applicant profile</h2></div>
          <dl class="facts facts--grid">
            <div><dt>Birth date</dt><dd><?= $prof['birth_date'] ? e(fmt_date($prof['birth_date'])) : '—' ?></dd></div><div><dt>Sex</dt><dd><?= e(ucfirst($prof['sex']) ?: '—') ?></dd></div>
            <div><dt>Civil status</dt><dd><?= e($prof['civil_status'] ?: '—') ?></dd></div><div><dt>Address</dt><dd><?= e((string) ($a['address'] ?: '—')) ?></dd></div></dl>
          <?php foreach (['education' => ['Education', ['level' => 'Level', 'school' => 'School', 'course' => 'Course', 'year' => 'Year']],
                          'employment' => ['Employment history', ['company' => 'Company', 'position' => 'Position', 'from' => 'From', 'to' => 'To', 'reason' => 'Reason for leaving']],
                          'certifications' => ['Certifications / licenses', ['name' => 'Certification', 'issuer' => 'Issued by', 'year' => 'Year']],
                          'references' => ['Character references', ['name' => 'Name', 'relationship' => 'Relationship', 'contact' => 'Contact']]] as $k => [$label, $cols]): ?>
            <h3 class="mt-3"><?= e($label) ?></h3>
            <?php if (!$prof[$k]): ?><p class="muted small">None recorded.</p><?php else: ?><div class="table-wrap"><table class="data"><thead><tr><?php foreach ($cols as $c): ?><th scope="col"><?= e($c) ?></th><?php endforeach; ?></tr></thead><tbody>
              <?php foreach ($prof[$k] as $row): ?><tr><?php foreach (array_keys($cols) as $c): ?><td><?= e((string) ($row[$c] ?? '')) ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
          <?php endforeach; ?>
          <h3 class="mt-3">Skills</h3><p class="wrap"><?= $prof['skills'] ? nl2br(e($prof['skills'])) : '<span class="muted small">None recorded.</span>' ?></p>
          <?php if ($manage): ?><details class="jd-archive mt-3"><summary>Edit the applicant profile</summary>
            <form method="post" action="recruitment.php" class="emp-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="profile_save"><input type="hidden" name="app" value="<?= $appId ?>">
              <div class="form-grid form-grid--4"><label class="field"><span class="field__label">Birth date</span><input class="input" type="date" name="birth_date" value="<?= e($prof['birth_date']) ?>"></label>
                <label class="field"><span class="field__label">Sex</span><select class="input" name="sex"><?= ui_options(['male' => 'Male', 'female' => 'Female'], $prof['sex'], '—') ?></select></label>
                <label class="field"><span class="field__label">Civil status</span><input class="input" name="civil_status" maxlength="30" value="<?= e($prof['civil_status']) ?>"></label>
                <label class="field"><span class="field__label">Address</span><input class="input" name="address" maxlength="500" value="<?= e((string) $a['address']) ?>"></label></div>
              <?php foreach (['education' => [['level', 'Level'], ['school', 'School'], ['course', 'Course / degree'], ['year', 'Year graduated']],
                              'employment' => [['company', 'Company'], ['position', 'Position'], ['from', 'From'], ['to', 'To'], ['reason', 'Reason for leaving']],
                              'certifications' => [['name', 'Certification / license'], ['issuer', 'Issued by'], ['year', 'Year']],
                              'references' => [['name', 'Name'], ['relationship', 'Relationship'], ['contact', 'Contact number / e-mail']]] as $k => $fields):
                  $rowsV = $prof[$k]; $rowsV[] = []; $rowsV[] = []; ?>
                <fieldset class="field"><legend class="field__label"><?= e(['education' => 'Education', 'employment' => 'Employment history', 'certifications' => 'Certifications', 'references' => 'References'][$k]) ?> <span class="muted">(blank rows are ignored)</span></legend>
                  <?php foreach ($rowsV as $ri => $rv): ?><div class="form-grid form-grid--<?= count($fields) > 4 ? 4 : count($fields) ?> rc-row"><?php foreach ($fields as [$f, $fl]): ?>
                    <input class="input" name="<?= $k ?>[<?= $ri ?>][<?= $f ?>]" maxlength="200" placeholder="<?= e($fl) ?>" aria-label="<?= e($fl) ?>" value="<?= e((string) ($rv[$f] ?? '')) ?>"><?php endforeach; ?></div><?php endforeach; ?></fieldset>
              <?php endforeach; ?>
              <label class="field"><span class="field__label">Skills</span><textarea class="input" name="skills" rows="2" maxlength="2000"><?= e($prof['skills']) ?></textarea></label>
              <button class="btn btn--primary btn--sm" type="submit">Save profile</button></form></details><?php endif; ?>
        </section>
        <section class="panel" id="interviews"><h2>Interviews &amp; assessment</h2>
          <?php if (!$ivs): ?><p class="empty">None scheduled.</p><?php else: ?><ul class="line-list rc-ivs"><?php foreach ($ivs as $i): $qs = interview_questions($i); $live = in_array($i['status'], ['scheduled', 'rescheduled'], true); ?>
            <li><strong><?= e(INTERVIEW_TYPES[$i['interview_type']] ?? '') ?></strong> · <?= e(fmt_date($i['scheduled_at'], 'M j, Y g:i A')) ?> · <?= e($i['mode'] === 'online' ? 'Online' : 'Face to face') ?><?= $i['interviewer'] ? ' · ' . e($i['interviewer']) : '' ?>
              <span class="chip chip--<?= $i['status'] === 'completed' ? 'enrolled' : ($i['status'] === 'no_show' ? 'deleted' : 'processing') ?> chip--xs"><?= e(ucfirst(str_replace('_', ' ', $i['status']))) ?></span>
              <?php if ((int) ($i['reschedule_count'] ?? 0)): ?><span class="muted small"> · rescheduled <?= (int) $i['reschedule_count'] ?>×<?= $i['reschedule_reason'] ? ' (' . e($i['reschedule_reason']) . ')' : '' ?></span><?php endif; ?>
              <?php if ($i['status'] === 'completed'): ?><br><span class="small">Rating <strong><?= e((string) $i['rating']) ?> / 5</strong> · <?= e(ucfirst((string) $i['recommendation'])) ?><?= $i['comments'] ? ' · ' . e($i['comments']) : '' ?></span>
                <ul class="small muted rc-q"><?php foreach ($qs as $q): ?><li><?= e($q['q']) ?> — <strong><?= $q['score'] ? (int) $q['score'] : '—' ?></strong><?= $q['note'] ? ' · ' . e($q['note']) : '' ?></li><?php endforeach; ?></ul>
              <?php elseif ($live && $open && $manage): ?>
                <details class="jd-archive"><summary>Invitation<?= $i['invitation_sent_at'] ? ' (sent ' . e(fmt_date($i['invitation_sent_at'], 'M j')) . ')' : '' ?></summary>
                  <?php $msg = interview_invitation($i, $a, $company); ?><textarea class="input rc-invite" rows="7" readonly aria-label="Invitation message"><?= e($msg) ?></textarea>
                  <div class="sa-decide__btns mt-3"><button type="button" class="btn btn--ghost btn--sm" data-copy-prev>Copy</button>
                    <?php if ($a['email']): ?><a class="btn btn--ghost btn--sm" href="mailto:<?= e(rawurlencode((string) $a['email'])) ?>?subject=<?= e(rawurlencode('Interview invitation — ' . $a['position'])) ?>&amp;body=<?= e(rawurlencode($msg)) ?>">Open in e-mail</a><?php endif; ?>
                    <?php if ($a['mobile_no']): ?><a class="btn btn--ghost btn--sm" href="sms:<?= e(preg_replace('/[^0-9+]/', '', (string) $a['mobile_no'])) ?>?body=<?= e(rawurlencode($msg)) ?>">Open in SMS</a><?php endif; ?>
                    <?php if (mail_configured() && $a['email']): ?><form method="post" action="recruitment.php"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="interview_email"><input type="hidden" name="app" value="<?= $appId ?>"><input type="hidden" name="interview_id" value="<?= (int) $i['id'] ?>">
                      <button class="btn btn--primary btn--sm" type="submit" data-no-icon><?= icon('send') ?>Send by e-mail</button></form><?php endif; ?>
                    <form method="post" action="recruitment.php"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="interview_invited"><input type="hidden" name="app" value="<?= $appId ?>"><input type="hidden" name="interview_id" value="<?= (int) $i['id'] ?>">
                      <select class="input input--sm" name="channel" aria-label="Sent by"><?= ui_options(['email' => 'E-mail', 'sms' => 'SMS', 'call' => 'Phone call', 'message' => 'Messenger'], 'email') ?></select><button class="btn btn--primary btn--sm" type="submit">Mark as sent</button></form></div></details>
                <details class="jd-archive"><summary>Reschedule</summary><form method="post" action="recruitment.php" class="emp-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="interview_reschedule"><input type="hidden" name="app" value="<?= $appId ?>"><input type="hidden" name="interview_id" value="<?= (int) $i['id'] ?>">
                  <div class="form-grid"><label class="field"><span class="field__label">New date and time</span><input class="input" type="datetime-local" name="scheduled_at" required></label><label class="field"><span class="field__label">Reason</span><input class="input" name="reason" maxlength="300" required></label></div>
                  <button class="btn btn--primary btn--sm" type="submit">Reschedule</button></form></details>
                <details class="jd-archive"><summary>Interview evaluation / result</summary><form method="post" action="recruitment.php" class="emp-form">
                  <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="interview_result"><input type="hidden" name="app" value="<?= $appId ?>"><input type="hidden" name="interview_id" value="<?= (int) $i['id'] ?>">
                  <div class="table-wrap"><table class="data"><thead><tr><th scope="col">Question / criterion</th><th scope="col">Score (1–5)</th><th scope="col">Notes</th></tr></thead><tbody>
                    <?php foreach ($qs as $k => $q): ?><tr><td><?= e($q['q']) ?></td><td><div class="ev-scale" role="radiogroup" aria-label="Score"><?php for ($n = 1; $n <= 5; $n++): ?><label><input type="radio" name="qscore[<?= $k ?>]" value="<?= $n ?>"><span><?= $n ?></span></label><?php endfor; ?></div></td>
                      <td><input class="input" name="qnote[<?= $k ?>]" maxlength="500" aria-label="Notes"></td></tr><?php endforeach; ?></tbody></table></div>
                  <div class="form-grid"><label class="field"><span class="field__label">Outcome</span><select class="input" name="istatus"><?= ui_options(['completed' => 'Completed', 'no_show' => 'No show', 'cancelled' => 'Cancelled'], 'completed') ?></select></label>
                    <label class="field"><span class="field__label">Recommendation / next step</span><select class="input" name="recommendation"><?= ui_options(['proceed' => 'Proceed to the next step', 'hold' => 'Hold', 'reject' => 'Reject'], 'proceed') ?></select></label></div>
                  <label class="field"><span class="field__label">Interviewer comments</span><textarea class="input" name="comments" rows="2" maxlength="4000"></textarea></label><button class="btn btn--primary btn--sm" type="submit">Save result</button></form></details>
              <?php endif; ?></li>
          <?php endforeach; ?></ul><?php endif; ?>
          <?php if ($open && $manage): ?><details class="jd-archive mt-3"><summary>Schedule an interview or assessment</summary><form method="post" action="recruitment.php" class="emp-form">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="interview_add"><input type="hidden" name="app" value="<?= $appId ?>">
            <div class="form-grid form-grid--3"><label class="field"><span class="field__label">Type</span><select class="input" name="interview_type" id="ivType"><?= ui_options(INTERVIEW_TYPES, 'initial') ?></select></label>
              <label class="field"><span class="field__label">Date and time</span><input class="input" type="datetime-local" name="scheduled_at" required></label>
              <label class="field"><span class="field__label">Mode</span><select class="input" name="mode"><?= ui_options(['face_to_face' => 'Face to face', 'online' => 'Online'], 'face_to_face') ?></select></label>
              <label class="field"><span class="field__label">Interviewer</span><select class="input" name="interviewer_id"><?= ui_options($users, '', 'Not set') ?></select></label>
              <label class="field field--wide"><span class="field__label">Place or meeting link</span><input class="input" name="location_or_link" maxlength="500"></label></div>
            <label class="field"><span class="field__label">Interview questions (one per line)</span><textarea class="input" name="questions" id="ivQs" rows="5" maxlength="4000"><?= e(implode("\n", INTERVIEW_QUESTIONS['initial'])) ?></textarea></label>
            <button class="btn btn--primary btn--sm" type="submit">Schedule</button></form></details>
            <script>(() => { const Q = <?= json_encode(INTERVIEW_QUESTIONS, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>; const t = document.getElementById("ivType"), q = document.getElementById("ivQs"); t && t.addEventListener("change", () => { q.value = (Q[t.value] || []).join("\n"); }); })();</script><?php endif; ?>
        </section>
        <section class="panel" id="offer"><h2>Job offer</h2>
          <?php $offReq = $offer ? approval_for('job_offer', (int) $offer['id']) : null; $offLink = $offer ? ($_SESSION['offer_link'][(int) $offer['id']] ?? null) : null; if ($offLink) unset($_SESSION['offer_link'][(int) $offer['id']]); ?>
          <?php if ($offer): ?><dl class="facts"><div><dt>Status</dt><dd><?= hrx_chip(OFFER_STATUS, $offer['status']) ?> <a class="small" href="recruitment.php?offer_letter=<?= (int) $offer['id'] ?>" target="_blank" rel="noopener">Offer letter (print / PDF)</a></dd></div>
            <div><dt>Basic salary</dt><dd><?= e(hrx_peso($offer['basic_salary'])) ?> / month</dd></div>
            <?php $al = json_decode((string) $offer['allowances'], true) ?: []; if ($al): ?><div><dt>Allowances</dt><dd><?= e(implode('; ', array_map(fn ($k, $v) => $k . ' ' . hrx_peso($v), array_keys($al), $al))) ?></dd></div><?php endif; ?>
            <div><dt>Start date</dt><dd><?= e(fmt_date($offer['start_date'])) ?></dd></div><div><dt>Employment type · probation</dt><dd><?= e(emp_types((int) $a['company_id'])[$offer['employment_type']] ?? $offer['employment_type']) ?> · <?= (int) $offer['probation_months'] ?> month(s)</dd></div>
            <?php if ($offer['expires_at']): ?><div><dt>Offer valid until</dt><dd><?= e(fmt_date($offer['expires_at'])) ?></dd></div><?php endif; ?>
            <?php if (!empty($offer['signed_name'])): ?><div><dt>Accepted / signed</dt><dd><?= e($offer['signed_name']) ?> · <?= e(fmt_date($offer['responded_at'], 'M j, Y g:i A')) ?><?= $offer['signature_path'] ? ' · <a href="recruitment.php?offer_signature=' . (int) $offer['id'] . '" target="_blank" rel="noopener">signature</a>' : '' ?></dd></div><?php endif; ?>
            <?php if (!empty($offer['decline_reason'])): ?><div><dt>Reason for declining</dt><dd><?= e($offer['decline_reason']) ?></dd></div><?php endif; ?>
            <?php if ($offer['conditions']): ?><div><dt>Conditions</dt><dd class="wrap"><?= nl2br(e($offer['conditions'])) ?></dd></div><?php endif; ?></dl><?php endif; ?>
          <?php if ($offReq): ?><p class="muted small mt-3">Approval: HR → Management</p><?php render_trail(approval_trail((int) $offReq['id'])); ?><?php endif; ?>
          <?php if ($offer && $offer['status'] === 'for_approval' && $offReq && approval_can_act($offReq, $user)): ?>
            <form method="post" action="recruitment.php" class="emp-form mt-3"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="offer_decide"><input type="hidden" name="app" value="<?= $appId ?>">
              <label class="field"><span class="field__label">Remarks (required to return)</span><input class="input" name="remarks" maxlength="1000"></label>
              <div class="sa-decide__btns"><button class="btn btn--primary" type="submit" name="decision" value="approve" data-no-icon><?= icon('check') ?>Approve offer</button><button class="btn btn--ghost" type="submit" name="decision" value="return">Return to HR</button></div></form>
          <?php endif; ?>
          <?php if ($offLink): ?><div class="note note--ok mt-3"><?= icon('check-circle') ?><span>Acceptance link (shown only once — copy it now and send it to the applicant):<br><input class="input mono rc-link" readonly value="<?= e($offLink) ?>" aria-label="Acceptance link"> <button type="button" class="btn btn--ghost btn--sm" data-copy-prev>Copy</button></span></div><?php endif; ?>
          <?php if ($manage && $offer && $offer['status'] === 'approved'): ?>
            <form method="post" action="recruitment.php" class="sa-decide__btns mt-3"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="offer_send"><input type="hidden" name="app" value="<?= $appId ?>">
              <select class="input input--sm" name="channel" aria-label="Send by"><?= ui_options(['email' => 'E-mail', 'sms' => 'SMS', 'message' => 'Messenger'], 'email') ?></select>
              <button class="btn btn--primary btn--sm" type="submit" data-no-icon><?= icon('send') ?>Send offer (create the acceptance link)</button></form>
          <?php elseif ($manage && $offer && $offer['status'] === 'sent'): ?>
            <p class="muted small mt-3">Waiting for the applicant's answer through the link<?= $offer['token_expires_at'] ? ' (valid until ' . e(fmt_date($offer['token_expires_at'], 'M j, Y')) . ')' : '' ?>. If they answer on paper, record it:</p>
            <form method="post" action="recruitment.php" class="sa-decide__btns"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="offer_response"><input type="hidden" name="app" value="<?= $appId ?>">
              <button class="btn btn--ghost btn--sm" type="submit" name="answer" value="accepted">Applicant accepted</button><button class="btn btn--ghost btn--sm" type="submit" name="answer" value="declined">Applicant declined</button></form>
          <?php elseif ($manage && $offer && $offer['status'] === 'accepted' && $a['status'] !== 'hired'): ?>
            <form method="post" action="recruitment.php" class="mt-3 js-confirm" data-confirm="Create the employee record of <?= e($a['first_name'] . ' ' . $a['last_name']) ?>?"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="hire"><input type="hidden" name="app" value="<?= $appId ?>">
              <button class="btn btn--primary" type="submit" data-no-icon><?= icon('user-plus') ?>Hire — create the employee record</button></form>
          <?php elseif ($manage && $open && (!$offer || in_array($offer['status'], ['declined', 'expired', 'draft'], true))): ?>
            <form method="post" action="recruitment.php" class="emp-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="offer_make"><input type="hidden" name="app" value="<?= $appId ?>">
              <div class="form-grid form-grid--3">
                <label class="field"><span class="field__label">Basic salary (₱/month)</span><input class="input" name="basic_salary" inputmode="decimal" required value="<?= e((string) ($offer['basic_salary'] ?? $a['salary_min'] ?? '')) ?>"><?php if ($a['salary_min'] || $a['salary_max']): ?><span class="field__hint">Budget <?= e(hrx_peso($a['salary_min'])) ?> – <?= e(hrx_peso($a['salary_max'])) ?></span><?php endif; ?></label>
                <label class="field"><span class="field__label">Start date</span><input class="input" type="date" name="start_date" required></label>
                <label class="field"><span class="field__label">Employment type</span><select class="input" name="employment_type"><?= ui_options(emp_types((int) $a['company_id']), $a['employment_type']) ?></select></label>
                <label class="field"><span class="field__label">Probation (months)</span><input class="input" type="number" min="0" max="6" name="probation_months" value="6"></label>
                <label class="field"><span class="field__label">Offer valid until</span><input class="input" type="date" name="expires_at" value="<?= date('Y-m-d', strtotime('+7 day')) ?>"></label>
                <label class="field"><span class="field__label">Work schedule</span><input class="input" name="work_schedule" maxlength="150"></label></div>
              <fieldset class="field"><legend class="field__label">Allowances (per month)</legend><?php for ($k = 0; $k < 3; $k++): ?><div class="form-grid rc-row"><input class="input" name="allow_name[<?= $k ?>]" maxlength="60" placeholder="e.g. Meal" aria-label="Allowance"><input class="input" name="allow_amount[<?= $k ?>]" inputmode="decimal" placeholder="Amount" aria-label="Amount"></div><?php endfor; ?></fieldset>
              <label class="field"><span class="field__label">Benefits</span><input class="input" name="benefits" maxlength="1000" placeholder="e.g. HMO after regularization"></label>
              <label class="field"><span class="field__label">Conditions of employment</span><textarea class="input" name="conditions" rows="2" maxlength="2000" placeholder="e.g. subject to complete pre-employment requirements"></textarea></label>
              <button class="btn btn--primary btn--sm" type="submit">Submit the job offer for approval</button></form>
          <?php elseif (!$offer): ?><p class="empty">No offer yet.</p><?php endif; ?>
        </section>
        <?php $pReqs = portal_requirements(['company_id' => (int) $a['company_id'], 'position_id' => (int) $a['position_id']]); $pUp = portal_uploads($appId);
              $pResume = db_rows("SELECT * FROM applicant_documents WHERE application_id = ? AND doc_type = 'resume' ORDER BY id DESC", [$appId]);
              $pTok = db_row('SELECT * FROM applicant_portal_tokens WHERE application_id = ? AND revoked_at IS NULL AND expires_at > NOW() ORDER BY id DESC LIMIT 1', [$appId]);
              $pLink = $_SESSION['portal_link'][$appId] ?? null; if ($pLink) unset($_SESSION['portal_link'][$appId]); ?>
        <section class="panel" id="requirements"><div class="panel__head"><h2>Pre-employment requirements</h2>
          <span class="muted small"><?= $pTok ? 'Link active until ' . e(fmt_date($pTok['expires_at'])) . ($pTok['last_used_at'] ? ' · opened ' . e(fmt_date($pTok['last_used_at'], 'M j g:i A')) : ' · not opened yet') : 'No active link' ?></span></div>
          <?php if ($pResume): ?><p class="small">Résumé submitted online: <?php foreach ($pResume as $rs): ?><a href="recruitment.php?adoc=<?= (int) $rs['id'] ?>" target="_blank" rel="noopener"><?= e((string) $rs['original_name']) ?></a> <span class="muted">(<?= e(fmt_date($rs['uploaded_at'])) ?>)</span> <?php endforeach; ?></p><?php endif; ?>
          <?php if ($pLink): ?><div class="note note--ok"><?= icon('check-circle') ?><span>Requirements link (shown only once — send it to the applicant):<br><input class="input mono rc-link" readonly value="<?= e($pLink) ?>" aria-label="Requirements link"> <button type="button" class="btn btn--ghost btn--sm" data-copy-prev>Copy</button></span></div><?php endif; ?>
          <?php if (!$pReqs): ?><p class="empty">No requirements are set up for this position (Employees → 201 requirements).</p><?php else: ?>
          <div class="table-wrap"><table class="data"><thead><tr><th scope="col">Requirement</th><th scope="col">Upload</th><th scope="col">Status</th><?php if ($manage): ?><th scope="col">Review</th><?php endif; ?></tr></thead><tbody>
            <?php foreach ($pReqs as $rq): $u = $pUp[(int) $rq['id']] ?? null; ?><tr>
              <td><span class="emp-name"><?= e($rq['name']) ?></span><span class="emp-no"><?= (int) $rq['is_required'] ? 'Required' : 'Optional' ?></span></td>
              <td><?= $u ? '<a href="recruitment.php?adoc=' . (int) $u['id'] . '" target="_blank" rel="noopener">View</a> <span class="muted small">' . e(fmt_date($u['uploaded_at'], 'M j')) . '</span>' : '<span class="muted">—</span>' ?></td>
              <td><?= $u ? hrx_chip(APPDOC_STATUS, $u['status']) . ($u['remarks'] ? '<span class="emp-no">' . e($u['remarks']) . '</span>' : '') : '<span class="chip chip--consent chip--xs">Missing</span>' ?></td>
              <?php if ($manage): ?><td><?php if ($u && $u['status'] === 'submitted'): ?><form method="post" action="recruitment.php" class="sa-decide__btns"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="appdoc_review"><input type="hidden" name="app" value="<?= $appId ?>"><input type="hidden" name="doc_id" value="<?= (int) $u['id'] ?>">
                <input class="input input--sm" name="remarks" maxlength="500" placeholder="Reason (to reject)" aria-label="Remarks"><button class="btn btn--primary btn--sm" type="submit" name="decision" value="verify">Verify</button><button class="btn btn--ghost btn--sm" type="submit" name="decision" value="reject">Reject</button></form><?php endif; ?></td><?php endif; ?>
            </tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
          <?php if ($manage && $open || ($manage && $offer && $offer['status'] === 'accepted' && $a['status'] !== 'hired')): ?>
            <form method="post" action="recruitment.php" class="mt-3"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="portal_link"><input type="hidden" name="app" value="<?= $appId ?>">
              <button class="btn btn--ghost btn--sm" type="submit" data-no-icon><?= icon('send') ?><?= $pTok ? 'Send a new requirements link' : 'Send the requirements link' ?><?= mail_configured() && $a['email'] ? ' by e-mail' : '' ?></button>
              <span class="muted small">The applicant uploads the documents through a secure link (<?= PORTAL_LINK_DAYS ?> days). On hire, the uploads move to the 201 file.</span></form>
          <?php endif; ?>
        </section>
        <section class="panel" id="comms"><h2>Communication history <span class="count"><?= count($comms) ?></span></h2>
          <?php if (!$comms): ?><p class="empty">Nothing recorded yet.</p><?php else: ?><ul class="line-list"><?php foreach ($comms as $c): ?>
            <li><span class="chip chip--<?= $c['direction'] === 'in' ? 'consent' : 'ready' ?> chip--xs"><?= $c['direction'] === 'in' ? 'From applicant' : 'To applicant' ?></span> <strong><?= e(COMM_CHANNELS[$c['channel']] ?? $c['channel']) ?></strong>
              <span class="muted small"><?= e(fmt_date($c['created_at'], 'M j, Y g:i A')) ?><?= $c['by_name'] ? ' · ' . e($c['by_name']) : '' ?></span><br><span class="small wrap"><?= nl2br(e((string) $c['summary'])) ?></span></li><?php endforeach; ?></ul><?php endif; ?>
          <?php if ($manage): ?><form method="post" action="recruitment.php" class="emp-form mt-3"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="comm_add"><input type="hidden" name="app" value="<?= $appId ?>">
            <div class="form-grid"><label class="field"><span class="field__label">Channel</span><select class="input" name="channel"><?= ui_options(COMM_CHANNELS, 'call') ?></select></label>
              <label class="field"><span class="field__label">Direction</span><select class="input" name="direction"><?= ui_options(['out' => 'To the applicant', 'in' => 'From the applicant'], 'out') ?></select></label></div>
            <label class="field"><span class="field__label">What was said or sent</span><textarea class="input" name="summary" rows="2" maxlength="2000" required></textarea></label><button class="btn btn--ghost btn--sm" type="submit">Record</button></form><?php endif; ?>
        </section>
      </div>
      <div class="grid gap-5 content-start">
        <?php if ($manage && $open): ?><form method="post" action="recruitment.php" class="panel emp-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="app_status"><input type="hidden" name="app" value="<?= $appId ?>">
          <h2>Status</h2><select class="input" name="status" aria-label="Status"><?= ui_options(array_diff_key(APP_STATUS, ['hired' => 1, 'accepted' => 1, 'declined' => 1]), $a['status']) ?></select>
          <label class="field"><span class="field__label">Notes</span><textarea class="input" name="notes" rows="2" maxlength="1000"></textarea></label><button class="btn btn--ghost btn--sm" type="submit">Change status</button></form><?php endif; ?>
        <section class="panel"><h2>History</h2><ul class="line-list"><?php foreach (array_reverse($hist) as $h): ?><li><strong><?= e(APP_STATUS[$h['to_status']] ?? $h['to_status']) ?></strong> <span class="muted small"><?= e(fmt_date($h['created_at'], 'M j, g:i A')) ?> · <?= e((string) $h['by_name']) ?></span></li><?php endforeach; ?></ul>
          <?php if ($a['notes']): ?><p class="small wrap mt-3"><?= nl2br(e($a['notes'])) ?></p><?php endif; ?></section>
      </div>
    </div>
    <?php
    layout_end();
    exit;
}

// ------------------------------------------------------------------ one requisition
if ($rid = get_id('req')) {
    $r = rq_find($rid);
    if (!$r) { flash('bad', 'Requisition not found.'); redirect('recruitment.php'); }
    $apps = db_rows('SELECT a.*, ap.first_name, ap.last_name, ap.applicant_no, ap.source FROM applications a JOIN applicants ap ON ap.id = a.applicant_id WHERE a.requisition_id = ? ORDER BY a.applied_at DESC, a.id DESC', [$rid]);
    $board = array_fill_keys(array_keys(APP_STAGES), []);
    foreach ($apps as $ap) $board[app_stage($ap['status'])][] = $ap;
    $jd = $r['job_description_id'] ? db_row('SELECT id, job_purpose, duties FROM job_descriptions WHERE id = ?', [(int) $r['job_description_id']]) : null;
    $posting = $r['posting_text'] ?? ("We are hiring: " . $r['position'] . " (" . $r['dept'] . ")\n\n" . ($jd['job_purpose'] ?? '') . "\n\nQualifications:\n" . ($r['min_qualifications'] ?? '') . ($r['schedule'] ? "\n\nSchedule: " . $r['schedule'] : '') . ($r['site'] ? "\nLocation: " . $r['site'] : ''));
    layout_start('Requisition ' . $r['requisition_no'], 'recruitment');
    ?>
    <section class="page-head"><div><p class="crumbs"><a href="recruitment.php">Recruitment</a> / <?= e($r['requisition_no']) ?></p>
      <h1><?= e($r['position']) ?> <?= hrx_chip(JOBREQ_STATUS, $r['status']) ?></h1>
      <p class="muted"><?= e($r['requisition_no']) ?> · <?= e($r['dept']) ?> · <?= (int) $r['vacancies'] ?> vacancy(ies), <?= (int) $r['hired'] ?> hired · <?= e(HIRING_REASONS[$r['hiring_reason']] ?? '') ?></p></div>
      <div class="page-actions"><?php if ($manage && in_array($r['status'], ['draft', 'returned'], true)): ?><a class="btn btn--ghost" href="recruitment.php?edit=<?= $rid ?>">Edit</a>
        <?= ui_post_button('recruitment.php', ['op' => 'req_submit', 'id' => $rid], 'Submit for approval', 'btn btn--primary') ?><?php endif; ?>
        <?php if ($manage && !in_array($r['status'], ['filled', 'cancelled'], true)): ?><?= ui_post_button('recruitment.php', ['op' => 'req_cancel', 'id' => $rid], 'Cancel', 'btn btn--ghost', 'Cancel this requisition?') ?><?php endif; ?>
        <?php if ($manage && $r['status'] === 'posted'): ?><?= ui_post_button('recruitment.php', ['op' => 'req_filled', 'id' => $rid], 'Mark filled', 'btn btn--ghost', 'Close this vacancy as filled?') ?><?php endif; ?></div></section>
    <?php $rqReq = approval_for('requisition', $rid); ?>
    <?php if ($rqReq): ?>
      <section class="panel"><h2>Approval</h2><p class="muted small">Department head → HR → Management → Budget (Finance)</p>
        <?php render_trail(approval_trail((int) $rqReq['id'])); ?>
        <?php if ($r['status'] === 'for_approval' && approval_can_act($rqReq, $user)): ?>
          <form method="post" action="recruitment.php" class="emp-form mt-3"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="req_decide"><input type="hidden" name="id" value="<?= $rid ?>">
            <label class="field"><span class="field__label">Remarks (required to return or reject)</span><input class="input" name="remarks" maxlength="1000"></label>
            <div class="sa-decide__btns"><button class="btn btn--primary" type="submit" name="decision" value="approve" data-no-icon><?= icon('check') ?>Approve</button>
              <button class="btn btn--ghost" type="submit" name="decision" value="return">Return for revision</button><button class="btn btn--danger" type="submit" name="decision" value="reject">Reject</button></div></form>
        <?php endif; ?></section>
    <?php endif; ?>
    <div class="grid gap-5 xl:grid-cols-3">
      <section class="panel xl:col-span-2"><h2>Requisition</h2><dl class="facts">
        <div><dt>Employment type</dt><dd><?= e(emp_types((int) $r['company_id'])[$r['employment_type']] ?? $r['employment_type']) ?></dd></div>
        <div><dt>Salary range</dt><dd><?= e(hrx_peso($r['salary_min'])) ?> – <?= e(hrx_peso($r['salary_max'])) ?></dd></div>
        <div><dt>Start date · site</dt><dd><?= $r['required_start_date'] ? e(fmt_date($r['required_start_date'])) : '—' ?> · <?= e($r['site'] ?? '—') ?></dd></div>
        <div><dt>Schedule</dt><dd><?= e($r['schedule'] ?: '—') ?></dd></div>
        <div><dt>Job description</dt><dd><?= $jd ? '<a href="job_descriptions.php?id=' . (int) $jd['id'] . '">Approved JD</a>' : 'None approved yet' ?></dd></div>
        <div><dt>Minimum qualifications</dt><dd class="wrap"><?= nl2br(e((string) $r['min_qualifications'])) ?: '—' ?></dd></div>
        <div><dt>Preferred qualifications</dt><dd class="wrap"><?= nl2br(e((string) $r['preferred_qualifications'])) ?: '—' ?></dd></div>
        <div><dt>Required documents</dt><dd class="wrap"><?= nl2br(e((string) ($r['required_documents'] ?? ''))) ?: '—' ?></dd></div>
        <div><dt>Prepared · approved</dt><dd><?= e((string) $r['created_by_name']) ?> · <?= $r['approved_by_name'] ? e($r['approved_by_name']) . ' ' . e(fmt_date($r['approved_at'])) : '—' ?></dd></div>
        <?php if ($r['remarks']): ?><div><dt>Remarks</dt><dd class="wrap"><?= nl2br(e($r['remarks'])) ?></dd></div><?php endif; ?></dl></section>
      <section class="panel"><h2>Vacancy posting</h2>
        <?php if ($r['status'] === 'approved' && $manage): ?><form method="post" action="recruitment.php" class="emp-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="req_post"><input type="hidden" name="id" value="<?= $rid ?>">
          <textarea class="input" name="posting_text" rows="10" maxlength="8000" aria-label="Posting text"><?= e($posting) ?></textarea><button class="btn btn--primary btn--sm mt-3" type="submit" data-no-icon><?= icon('send') ?>Post vacancy</button></form>
        <?php elseif ($r['posting_text']): ?><pre class="rq-posting"><?= e($r['posting_text']) ?></pre><p class="muted small">Posted <?= e(fmt_date($r['posted_at'])) ?>. Copy it to the job portal or social media.</p>
        <?php else: ?><p class="muted small">Posting becomes available after approval.</p><?php endif; ?></section>
    </div>
    <section class="panel"><div class="panel__head"><h2>Applicants <span class="count"><?= count($apps) ?></span></h2></div>
      <div class="rq-board"><?php foreach (APP_STAGES as $k => [$label]): ?><div class="rq-col rq-col--<?= $k ?>"><h3><?= e($label) ?> <span class="count"><?= count($board[$k]) ?></span></h3>
        <?php foreach ($board[$k] as $ap): ?><a class="rq-card" href="recruitment.php?app=<?= (int) $ap['id'] ?>"><strong><?= e($ap['first_name'] . ' ' . $ap['last_name']) ?></strong><span><?= e(APP_STATUS[$ap['status']] ?? '') ?> · <?= e(fmt_date($ap['applied_at'], 'M j')) ?></span></a><?php endforeach; ?></div><?php endforeach; ?></div>
      <?php if ($manage && $r['status'] === 'posted'): ?>
        <form method="post" action="recruitment.php" enctype="multipart/form-data" class="emp-form mt-5" id="addApplicant"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="applicant_add"><input type="hidden" name="requisition_id" value="<?= $rid ?>">
          <h3>Add an applicant</h3><div class="form-grid form-grid--3">
            <label class="field"><span class="field__label">First name</span><input class="input" name="first_name" maxlength="100" required></label>
            <label class="field"><span class="field__label">Last name</span><input class="input" name="last_name" maxlength="100" required></label>
            <label class="field"><span class="field__label">Source</span><select class="input" name="source"><?= ui_options(APP_SOURCES, 'walk_in') ?></select></label>
            <label class="field"><span class="field__label">E-mail</span><input class="input" type="email" name="email" maxlength="150"></label>
            <label class="field"><span class="field__label">Mobile</span><input class="input" type="tel" name="mobile_no" maxlength="30"></label>
            <label class="field"><span class="field__label">Résumé (PDF, JPG, PNG)</span><input class="input" type="file" name="resume[]" accept="application/pdf,image/jpeg,image/png"></label></div>
          <button class="btn btn--primary btn--sm" type="submit">Add applicant</button></form><?php endif; ?>
    </section>
    <?php rp_schema(); $costs = db_rows('SELECT c.*, u.name AS by_name FROM recruitment_costs c LEFT JOIN users u ON u.id = c.created_by WHERE c.requisition_id = ? ORDER BY c.cost_date', [$rid]);
          $costTotal = array_sum(array_map(fn ($c) => (float) $c['amount'], $costs)); $hiredN = count(array_filter($apps, fn ($a) => $a['status'] === 'hired')); ?>
    <section class="panel" id="costs"><div class="panel__head"><h2>Recruitment costs</h2>
      <span class="muted small">Total <?= e(hrx_peso($costTotal)) ?><?= $hiredN ? ' · cost per hire ' . e(hrx_peso($costTotal / $hiredN)) : '' ?></span></div>
      <?php if (!$costs): ?><p class="empty">No costs recorded.</p><?php else: ?><div class="table-wrap"><table class="data"><thead><tr><th scope="col">Date</th><th scope="col">Type</th><th scope="col">Description</th><th scope="col" class="num">Amount</th><?php if ($manage): ?><th scope="col"><span class="visually-hidden">Actions</span></th><?php endif; ?></tr></thead><tbody>
        <?php foreach ($costs as $c): ?><tr><td><?= e(fmt_date($c['cost_date'])) ?></td><td><?= e(RECRUIT_COST_TYPES[$c['cost_type']] ?? $c['cost_type']) ?></td><td><?= e((string) $c['description']) ?></td><td class="num"><?= e(hrx_peso($c['amount'])) ?></td>
          <?php if ($manage): ?><td class="actions"><?= ui_post_button('recruitment.php', ['op' => 'cost_delete', 'requisition_id' => $rid, 'cost_id' => (int) $c['id']], 'Remove', 'btn btn--ghost btn--sm', 'Remove this cost?') ?></td><?php endif; ?></tr><?php endforeach; ?>
      </tbody></table></div><?php endif; ?>
      <?php if ($manage): ?><form method="post" action="recruitment.php" class="emp-form mt-3"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="cost_add"><input type="hidden" name="requisition_id" value="<?= $rid ?>">
        <div class="form-grid form-grid--4"><label class="field"><span class="field__label">Type</span><select class="input" name="cost_type"><?= ui_options(RECRUIT_COST_TYPES, 'advertising') ?></select></label>
          <label class="field"><span class="field__label">Amount (₱)</span><input class="input" name="amount" inputmode="decimal" required></label>
          <label class="field"><span class="field__label">Date</span><input class="input" type="date" name="cost_date" max="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>" required></label>
          <label class="field"><span class="field__label">Description</span><input class="input" name="description" maxlength="300"></label></div>
        <button class="btn btn--primary btn--sm" type="submit">Add cost</button></form><?php endif; ?>
    </section>
    <?php
    layout_end();
    exit;
}

// ------------------------------------------------------------------ lists
$tab = in_array($_GET['tab'] ?? '', ['pipeline', 'interviews'], true) ? $_GET['tab'] : 'requisitions';
$k = db_row("SELECT SUM(status = 'posted') open, SUM(status = 'for_approval') pending, COALESCE(SUM(IF(status = 'posted', vacancies, 0)), 0) vac FROM job_requisitions WHERE " . company_filter('company_id'));
$stageCount = array_fill_keys(array_keys(APP_STAGES), 0);
foreach (db_rows('SELECT a.status, COUNT(*) n FROM applications a JOIN job_requisitions r ON r.id = a.requisition_id WHERE r.status = \'posted\' AND ' . company_filter('r.company_id') . ' GROUP BY a.status') as $s) $stageCount[app_stage($s['status'])] += (int) $s['n'];
layout_start('Recruitment', $tab === 'pipeline' ? 'rec_pipeline' : ($tab === 'interviews' ? 'rec_interviews' : 'recruitment'));
?>
<section class="page-head"><div><h1>Recruitment</h1><p class="muted">Job requisitions, vacancies, applicants, interviews, assessments and job offers.</p></div>
  <?php if ($manage): ?><div class="page-actions"><a class="btn btn--ghost" href="careers.php" target="_blank" rel="noopener" data-no-icon><?= icon('external-link') ?>Public careers page</a><a class="btn btn--primary" href="recruitment.php?action=new" data-no-icon><?= icon('plus') ?>Create job requisition</a></div><?php endif; ?></section>
<div class="kpis kpis--cards dl-kpis">
  <a class="kpi kpi--info" href="recruitment.php"><span class="kpi__label">Open positions</span><span class="kpi__value"><?= (int) $k['open'] ?> <small class="muted">(<?= (int) $k['vac'] ?> vacancies)</small></span></a>
  <a class="kpi" href="recruitment.php?tab=pipeline"><span class="kpi__label">Applicants</span><span class="kpi__value"><?= $stageCount['applied'] ?></span></a>
  <a class="kpi kpi--warn" href="recruitment.php?tab=pipeline"><span class="kpi__label">For interview</span><span class="kpi__value"><?= $stageCount['interview'] ?></span></a>
  <a class="kpi kpi--warn" href="recruitment.php?tab=pipeline"><span class="kpi__label">For assessment</span><span class="kpi__value"><?= $stageCount['assessment'] ?></span></a>
  <a class="kpi kpi--violet" href="recruitment.php?tab=pipeline"><span class="kpi__label">Job offers</span><span class="kpi__value"><?= $stageCount['offer'] ?></span></a>
  <div class="kpi kpi--bad"><span class="kpi__label">Requisitions for approval</span><span class="kpi__value"><?= (int) $k['pending'] ?></span></div>
</div>
<?= ui_subnav(['requisitions' => ['Requisitions', 'recruitment.php'], 'pipeline' => ['Applicants', 'recruitment.php?tab=pipeline'], 'interviews' => ['Interviews', 'recruitment.php?tab=interviews']], $tab) ?>
<?php if ($tab === 'pipeline'):
    $rows = db_rows("SELECT a.*, ap.first_name, ap.last_name, ap.applicant_no, r.requisition_no, p.title FROM applications a JOIN applicants ap ON ap.id = a.applicant_id JOIN job_requisitions r ON r.id = a.requisition_id
                     JOIN positions p ON p.id = r.position_id WHERE r.status = 'posted' AND " . company_filter('r.company_id') . ' ORDER BY a.applied_at DESC'); ?>
  <section class="panel"><?php if (!$rows): ?><p class="empty">No applicants for open positions.</p><?php else: ?><div class="table-wrap"><table class="data" data-datatable data-order='[[3,"desc"]]'>
    <thead><tr><th scope="col">Applicant</th><th scope="col">Position</th><th scope="col">Stage</th><th scope="col">Applied</th></tr></thead><tbody>
    <?php foreach ($rows as $r): ?><tr><td><a class="emp-name" href="recruitment.php?app=<?= (int) $r['id'] ?>"><?= e($r['last_name'] . ', ' . $r['first_name']) ?></a><span class="emp-no"><?= e($r['applicant_no']) ?></span></td>
      <td><?= e($r['title']) ?><span class="emp-no"><?= e($r['requisition_no']) ?></span></td><td><?= e(APP_STAGES[app_stage($r['status'])][0]) ?><span class="emp-no"><?= e(APP_STATUS[$r['status']] ?? '') ?></span></td>
      <td data-order="<?= e($r['applied_at']) ?>"><?= e(fmt_date($r['applied_at'])) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
<?php elseif ($tab === 'interviews'):
    $rows = db_rows("SELECT i.*, ap.first_name, ap.last_name, p.title, a.id AS app_id, CONCAT(ie.first_name, ' ', ie.last_name) AS interviewer FROM interviews i JOIN applications a ON a.id = i.application_id JOIN applicants ap ON ap.id = a.applicant_id
                     JOIN job_requisitions r ON r.id = a.requisition_id JOIN positions p ON p.id = r.position_id LEFT JOIN employees ie ON ie.id = i.interviewer_id
                     WHERE i.status IN ('scheduled','rescheduled') AND " . company_filter('r.company_id') . ' ORDER BY i.scheduled_at'); ?>
  <section class="panel"><?php if (!$rows): ?><p class="empty">No upcoming interviews.</p><?php else: ?><ul class="line-list"><?php foreach ($rows as $i): ?>
    <li><strong><?= e(fmt_date($i['scheduled_at'], 'D, M j · g:i A')) ?></strong> — <a href="recruitment.php?app=<?= (int) $i['app_id'] ?>#interviews"><?= e($i['first_name'] . ' ' . $i['last_name']) ?></a> · <?= e($i['title']) ?> · <?= e(INTERVIEW_TYPES[$i['interview_type']] ?? '') ?><?= $i['interviewer'] ? ' · ' . e($i['interviewer']) : '' ?></li>
  <?php endforeach; ?></ul><?php endif; ?></section>
<?php else:
    $rows = db_rows('SELECT r.*, ou.name AS dept, p.title, (SELECT COUNT(*) FROM applications a WHERE a.requisition_id = r.id) AS apps, (SELECT COUNT(*) FROM applications a WHERE a.requisition_id = r.id AND a.status = \'hired\') AS hired
                     FROM job_requisitions r JOIN org_units ou ON ou.id = r.department_id JOIN positions p ON p.id = r.position_id WHERE ' . company_filter('r.company_id') . ' ORDER BY FIELD(r.status, \'for_approval\', \'posted\', \'approved\', \'draft\', \'returned\'), r.created_at DESC'); ?>
  <section class="panel"><?php if (!$rows): ?><p class="empty">No requisitions yet.</p><?php else: ?><div class="table-wrap"><table class="data" data-datatable data-order='[]'>
    <thead><tr><th scope="col">Requisition</th><th scope="col">Position</th><th scope="col">Department</th><th scope="col" class="num">Vacancies</th><th scope="col" class="num">Applicants</th><th scope="col" class="num">Hired</th><th scope="col">Status</th></tr></thead><tbody>
    <?php foreach ($rows as $r): ?><tr><td><a class="mono strong" href="recruitment.php?req=<?= (int) $r['id'] ?>"><?= e($r['requisition_no']) ?></a></td><td><?= e($r['title']) ?></td><td><?= e($r['dept']) ?></td>
      <td class="num"><?= (int) $r['vacancies'] ?></td><td class="num"><?= (int) $r['apps'] ?></td><td class="num"><?= (int) $r['hired'] ?></td><td><?= hrx_chip(JOBREQ_STATUS, $r['status']) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
<?php endif;
layout_end();
