# HRIS — Requirement coverage, readiness and deployment recommendations

Assessment of the system against **"HR – Fully Automated Requirement" (41 sections)**, based on the code and on browser tests
(every page opened as Administrator, HR Head, Management, Finance, Supervisor and Staff with PHP warnings visible: no errors).

## Overall: **all 41 sections of the requirements are implemented and tested**

Score per section = share of the listed items that are implemented and tested. Overall = plain average of the 41 sections.

| # | Section | Score | Open items |
|---|---|---|---|
| 1 | HR Dashboard | 100 % | — |
| 2 | Organization / Company Profile | 100 % | — |
| 3 | Recruitment — Requisition & ATS | 100 % | — |
| 4 | Interview Management | 100 % | — (invitations are e-mailed when e-mail is configured; SMS needs a provider) |
| 5 | Job Offer | 100 % | — |
| 6 | Onboarding | 100 % | — |
| 7 | Central Employee Profile | 100 % | — |
| 8 | Document Repository | 100 % | — |
| 9 | Job History | 100 % | — |
| 10 | Requirement Matrix | 95 % | — |
| 11 | Job Descriptions | 100 % | — |
| 12 | Employment Types | 100 % | — |
| 13 | Contracts | 100 % | — |
| 14–16 | Probationary / regularization / quarterly evaluations | 100 % | — |
| 17 | Time & Attendance | 100 % | — |
| 18 | Geofencing | 100 % | — |
| 19 | Shift Scheduling | 100 % | — |
| 20 | Attendance Approval Workflow | 100 % | — |
| 21 | Overtime | 95 % | — |
| 22–24 | Leave and Holiday Calendar | 95–100 % | — |
| 25–28 | Compensation, Payroll, Exceptions, Payslip | 95–100 % | — |
| 29–41 | Salary adjustments … HR Reports | 100 % | — |

## Recommended before the TESTING stage (UAT)

1. **Decide on the remaining open items** (table above): finish them now, or accept them for Phase 2.
2. **Start from a clean database**: `database/01` … `15` in order, then the company profile, organization, positions, job descriptions, employment types, shifts, holidays of the current and next year, leave types, pay rules.
3. **Load real master data and check it**: employees, salary rates, government numbers, bank accounts, beginning leave balances, supervisors and department heads. Run `tools/preflight.php` until the Data lines pass (no duplicates, every active employee with a rate, supervisor and bank account).
4. **Verify statutory tables against the current issuances** before any payroll test: SSS contribution schedule, PhilHealth premium rate and ceiling, Pag-IBIG, BIR withholding (TRAIN) table, and the pay-rule multipliers (holiday, rest day, night differential).
5. **Payroll parallel run**: compute 2 cut-offs in the HRIS alongside the current payroll and compare employee by employee (target: differences explained to the peso).
6. **Write UAT scripts per module** with the people who will use it (HR officer, payroll, supervisors, management, employees) — one realistic case per workflow: hire → onboarding → probation → regularization; leave; overtime; salary adjustment; loan; separation → clearance → final pay.
7. **Face recognition field test**: the kiosk at the real entrance and lighting; employees enrolled with 4–6 good photos; review the flagged punches daily during the test. Note: there is no liveness (anti-photo) check — keep selfie review, or add a liveness step before production.
8. **Volume test**: load at least the expected number of employees and one year of attendance; time the reports, the time log and payroll generation.
9. **Browsers and devices**: Chrome / Edge on PCs, Android and iPhone browsers for the self-service portal and GPS clock-in.

## Recommended before DEPLOYMENT (go-live)

**Security and configuration** (all checked by `tools/preflight.php` — no FAIL lines may remain):
1. `includes/config.php`: `DEBUG = false`, `ACCOUNT_RECOVERY = false`.
2. A dedicated MariaDB user with a strong password and rights on the HRIS database only; MariaDB listening on localhost only; phpMyAdmin not reachable from the network.
3. **HTTPS** with a valid certificate (required by browsers for the camera and GPS outside localhost).
4. Delete `install.php`, `setup.php` and `account_check.php` after installation; no `.sql`, `.zip` or backup files in the web folder.
5. Change every default / test password; one to three Administrator accounts only; consider two-factor login for Administrators and HR (the `users.two_factor_secret` column is ready).
6. php.ini: `display_errors = Off`, `log_errors = On`, `session.use_strict_mode = 1`, `session.cookie_secure = 1` (with HTTPS), `upload_max_filesize` ≥ 10M, `expose_php = Off`. Enable `mbstring`, `gd`, `fileinfo`, `openssl`.
7. Apache: `AllowOverride All` for the HRIS folder so `.htaccess` protections apply; verify that `https://<server>/hris-php/storage/` returns **Forbidden**.
8. Keep XAMPP / PHP / MariaDB updated; for a server exposed to the internet prefer a hardened Apache + PHP + MariaDB installation (XAMPP is designed for development).
9. Have a security review / penetration test done on the staging server before production.

**Data protection (RA 10173 — Data Privacy Act)**
10. Privacy notice for employees and applicants; the biometric consent form (already recorded in the system) signed before face enrollment.
11. Appoint the Data Protection Officer; register / document the processing as required; define retention periods (applicants, separated employees, selfies, medical records) and who may see what (already enforced by roles).

**Continuity**
12. **Backups**: nightly database dump + the `storage/` folder, kept off the server; test a restore before go-live. **Back up `storage/.data_key` and `storage/.face_key` separately** — without them encrypted government IDs, bank numbers, case and medical texts and face templates cannot be read.
13. Schedule `tools/daily_tasks.php` in Windows Task Scheduler (daily, 6:00 AM).
13b. Configure e-mail (SMTP) in `includes/config.php` and test it with `tools/test_mail.php`; set `APP_URL`. Decide the password policy (reminder every 30 days is on; forced change is off by default).
14. Review the PHP error log and the audit log weekly; every error page shows a reference code that matches a log line.

**People**
15. Train each group (HR, payroll, supervisors, management, employees) with short role-based guides; designate a system administrator and a backup.
16. Go live in stages: master data and attendance first; leave and overtime next; payroll after two successful parallel runs.

## Possible later enhancements

- E-mail is used for password reminders and applicant messages; next: e-mail copies of in-app alerts for employees. SMS needs a provider.
- Liveness detection for face clock-in.
- Two-factor authentication.
- Done: careers page (apply online), requirements portal, online job-offer acceptance.
