-- Face enrollment check for phpMyAdmin — READ ONLY (only SELECT; changes nothing).
-- phpMyAdmin → select your HRIS database (e.g. lphris) → SQL tab → paste all of this → Go.
-- Each result table is one check; an empty result = no problem. Send the results (or screenshots) to support.
-- The full check incl. encryption key, look-alikes and fixes: Face service → "Enrollment data audit",
-- or C:\xampp\php\php.exe C:\xampp\htdocs\hris-php\tools\face_audit.php

-- 0. Summary
SELECT '0. Summary' AS `check`,
       (SELECT COUNT(*) FROM face_templates WHERE is_active = 1) AS active_templates,
       (SELECT COUNT(DISTINCT employee_id) FROM face_templates WHERE is_active = 1) AS employees_with_face,
       (SELECT COUNT(*) FROM face_templates WHERE is_active = 1 AND samples IS NULL) AS old_registrations_without_photos,
       (SELECT MIN(created_at) FROM face_templates WHERE is_active = 1) AS first_registered,
       (SELECT MAX(created_at) FROM face_templates WHERE is_active = 1) AS last_registered,
       (SELECT COUNT(*) FROM employee_documents d JOIN document_categories c ON c.id = d.category_id
         WHERE c.name = 'Biometric enrollment' AND d.status = 'for_verification' AND d.deleted_at IS NULL) AS photos_waiting_in_face_service;

-- 1. More than one active template for the same employee (kiosk sees the person twice → "not sure who you are")
SELECT '1. Several active templates' AS `check`, e.employee_no, CONCAT(e.last_name, ', ', e.first_name) AS name,
       COUNT(*) AS active_templates, GROUP_CONCAT(t.id ORDER BY t.id) AS template_ids
FROM face_templates t JOIN employees e ON e.id = t.employee_id
WHERE t.is_active = 1 GROUP BY t.employee_id, e.employee_no, e.last_name, e.first_name HAVING COUNT(*) > 1;

-- 2. Face still active for deleted, separated or missing employees
SELECT '2. Separated/deleted but face active' AS `check`, t.id AS template_id, t.employee_id, e.employee_no,
       CONCAT(e.last_name, ', ', e.first_name) AS name, e.employment_status, e.separation_date, e.deleted_at
FROM face_templates t LEFT JOIN employees e ON e.id = t.employee_id
WHERE t.is_active = 1 AND (e.id IS NULL OR e.deleted_at IS NOT NULL OR (e.separation_date IS NOT NULL AND e.separation_date <= CURDATE())
      OR LOWER(e.employment_status) IN ('resigned', 'terminated', 'separated', 'inactive', 'retired', 'end_of_contract'));

-- 3. Template under another company than the employee (the kiosk never finds them)
SELECT '3. Wrong company' AS `check`, t.id AS template_id, e.employee_no, CONCAT(e.last_name, ', ', e.first_name) AS name,
       t.company_id AS template_company, e.company_id AS employee_company
FROM face_templates t JOIN employees e ON e.id = t.employee_id
WHERE t.is_active = 1 AND t.company_id <> e.company_id;

-- 4. Other face model (ignored: looks enrolled but is never recognized)
SELECT '4. Other face model' AS `check`, t.id AS template_id, e.employee_no, CONCAT(e.last_name, ', ', e.first_name) AS name, t.model_name
FROM face_templates t JOIN employees e ON e.id = t.employee_id
WHERE t.is_active = 1 AND t.model_name <> 'faceapi_resnet34_128';

-- 5. Damaged or unexpected template data (wrong format; an encryption-key mismatch is only detectable in the PHP audit)
SELECT '5. Damaged template data' AS `check`, t.id AS template_id, e.employee_no, CONCAT(e.last_name, ', ', e.first_name) AS name,
       LENGTH(t.embedding) AS bytes, HEX(LEFT(t.embedding, 1)) AS format_byte
FROM face_templates t JOIN employees e ON e.id = t.employee_id
WHERE t.is_active = 1 AND (t.embedding IS NULL OR LENGTH(t.embedding) <> 541 OR HEX(LEFT(t.embedding, 1)) <> '01');

-- 6. No valid biometric consent (missing or revoked)
SELECT '6. No valid consent' AS `check`, e.employee_no, CONCAT(e.last_name, ', ', e.first_name) AS name,
       (SELECT MAX(b.revoked_at) FROM biometric_consents b WHERE b.employee_id = e.id) AS consent_revoked_at
FROM face_templates t JOIN employees e ON e.id = t.employee_id
WHERE t.is_active = 1 AND NOT EXISTS (SELECT 1 FROM biometric_consents b WHERE b.employee_id = e.id AND b.consented = 1 AND b.revoked_at IS NULL)
GROUP BY e.id, e.employee_no, e.last_name, e.first_name;

-- 7. Old registrations without kept photos (made before the Dec 7 update) and low quality
SELECT '7. Old or weak registrations' AS `check`, e.employee_no, CONCAT(e.last_name, ', ', e.first_name) AS name,
       t.created_at AS registered, t.sample_count AS photos_used, ROUND(t.quality_score * 100) AS quality_pct,
       IF(t.samples IS NULL, 'old: register again (5 angles)', 'low quality: register again in good light') AS advice
FROM face_templates t JOIN employees e ON e.id = t.employee_id
WHERE t.is_active = 1 AND (t.samples IS NULL OR t.quality_score < 0.55)
ORDER BY t.samples IS NULL DESC, t.quality_score;

-- 8. Often not recognized at clock-in in the last 30 days (weak registration — or someone else using the account)
SELECT '8. Often not recognized' AS `check`, e.employee_no, CONCAT(e.last_name, ', ', e.first_name) AS name,
       SUM(p.verification_result = 'verified') AS verified, SUM(p.verification_result = 'no_match') AS not_matched,
       SUM(p.verification_result = 'no_face') AS no_face, SUM(p.verification_result = 'manual') AS selfie_only
FROM attendance_punches p JOIN employees e ON e.id = p.employee_id
WHERE p.punched_at >= NOW() - INTERVAL 30 DAY
GROUP BY p.employee_id, e.employee_no, e.last_name, e.first_name
HAVING SUM(p.verification_result IN ('no_match', 'no_face')) >= 3
   AND SUM(p.verification_result IN ('no_match', 'no_face')) >= 0.3 * SUM(p.verification_result IN ('verified', 'no_match', 'no_face'))
ORDER BY SUM(p.verification_result IN ('no_match', 'no_face')) DESC;

-- 9. Registration attempts refused in the last 30 days (reason and numbers) — written by the Dec 7 update
SELECT '9. Refused registrations' AS `check`, a.created_at, e.employee_no, CONCAT(e.last_name, ', ', e.first_name) AS name, a.new_values AS reason_and_numbers
FROM audit_logs a JOIN employees e ON e.id = a.auditable_id
WHERE a.event = 'face_enroll_rejected' AND a.auditable_type = 'employees' AND a.created_at >= NOW() - INTERVAL 30 DAY ORDER BY a.created_at DESC;

-- 10. Photos waiting in Face service (oldest first)
SELECT '10. Waiting to process' AS `check`, e.employee_no, CONCAT(e.last_name, ', ', e.first_name) AS name,
       COUNT(*) AS photos, MIN(d.created_at) AS saved_at
FROM employee_documents d JOIN document_categories c ON c.id = d.category_id JOIN employees e ON e.id = d.employee_id
WHERE c.name = 'Biometric enrollment' AND d.status = 'for_verification' AND d.deleted_at IS NULL
GROUP BY d.employee_id, e.employee_no, e.last_name, e.first_name ORDER BY saved_at;
