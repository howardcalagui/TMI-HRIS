# HRIS — plain PHP + mysqli (no framework)

Employees, compensation, face enrollment, company profile, government IDs, employment contracts,
trainings, overtime, leave, and approvals. Built on your `hris_schema_mysql.sql`; the extra tables it needs
are in `database/03`, `04` and `05` and are created by **install.php**.
Tested end to end on MariaDB 10.11 (what XAMPP uses).

## Data safety first — updating safely

> **PRIMARY DIRECTIVE: SYSTEM ENHANCEMENT MUST NEVER COMPROMISE EXISTING HRIS DATA. DATA PRESERVATION, SYSTEM
> STABILITY, SECURITY, AND BUSINESS CONTINUITY SHALL ALWAYS TAKE PRIORITY OVER THE IMPLEMENTATION OF NEW FEATURES.**

Every update follows `docs/DATA_SAFETY_POLICY.md` (rules for developers and AI assistants: `CLAUDE.md`). Releases only
add tables and columns; nothing is dropped, renamed or mass-deleted (`tools/update_guard.php --scan` checks this before
each release). To install an update on a server:

1. `tools\backup_hris.bat` → must end with OK; key files `storage\.face_key` and `storage\.data_key` safe offline.
2. `C:\xampp\php\php.exe C:\xampp\htdocs\hris-php\tools\update_guard.php --before --backup-dir=D:\HRIS-Backups` → must say **GO**
   (refuses without a backup from the last 24 hours, or when a key file is missing or does not open the stored data).
3. Copy the new files over the old ones. Releases **do not contain `includes/config.php` or the `storage/` folder**, so your
   settings, uploads and keys are never replaced. Updates never write into an existing `storage/` folder (registered faces,
   keys, uploads stay untouched). (New installation only: copy `includes/config.example.php` to `includes/config.php`.)
4. Open the HRIS once as the Super Admin (new tables and columns are added automatically).
5. `…\tools\update_guard.php --after` → must say **PASS** (no table, column or record lost; keys still open the data).
6. Anything else → put the previous folder back and restore the backup from step 1.

## Where the data goes

| What | Table / place |
| --- | --- |
| 5 photo files | `storage/face-enrollments/{employee_id}/{batch}/pose-1.jpg` … `pose-5.jpg` |
| 1 row per photo (5 rows) | `employee_documents`, category **Biometric enrollment** (restricted), `status = for_verification` |
| Pose, batch, camera, brightness, sharpness | `employee_documents.remarks` (JSON) |
| Who did what, when | `audit_logs` (`auditable_type = employees`, `event = face_photos_captured`) |
| Face embedding | `face_templates` — written later by the face service, not by this page |

Re-enrolling replaces a batch that has not been processed yet (the old rows get `deleted_at`).

## Folder layout

```
hris/
├── index.php              → dashboard (or Leave for employees without dashboard access)
├── install.php            → database check: lists missing tables, creates them in the right order
├── account_check.php      → (this computer only) shows why an account cannot sign in and fixes it
├── setup.php              → first run only: creates the first administrator
├── login.php / logout.php → sign in with Employee ID / sign out
├── dashboard.php          → admin dashboard
├── register_employee.php  → employees; profile has HR records links and the Login account panel
├── company.php            → company profile CRUD with logo + HR policy (rest days, OT limits, night diff…)
├── employee_ids.php       → government IDs per employee, with front/back scans
├── contracts.php          → employment contracts: draft → approval → signature → active, renewals
├── trainings.php          → training records, catalog, compliance
├── overtime.php           → file overtime, approve, computation, alerts
├── leave.php              → apply for leave, credits, approve, cancel
├── leave_admin.php        → Leave setup: leave types, credits ledger, blackout periods, holidays
├── approvals.php          → one inbox for everything waiting for your decision
├── users.php              → user accounts: create for registered employees (username = Employee ID), access levels
├── attendance.php         → Staff dashboard: 6-punch time clock with selfie, face check + GPS, hours today, month charts
├── attendance_punch.php   → saves one punch of the cycle (JSON)
├── attendance_history.php → my attendance history with selfies
├── attendance_records.php → everyone's (HR) or my team's (Supervisor) attendance
├── team.php               → Supervisor dashboard
├── my_profile.php / settings.php / about.php → account pages for every level
├── enroll.php / save_enrollment.php → face registration (the 5 angles; extra rounds of 5 optional, up to 20)
├── face_service.php       → builds face templates from enrollment photos
├── face_test.php          → face accuracy test (saved photos, live camera, uploads)
├── schedules.php          → shifts, assign shifting / flexible schedules, weekly roster
├── timelog.php            → HR time log (scheduled vs actual, late, undertime, overtime, CSV)
├── memos.php              → tardiness memos (100 late minutes a month), acknowledgement
├── kiosk.php / kiosk_api.php / kiosks.php → one-window face attendance kiosk and its devices
├── employee_profile.php   → master file tabs: family & dependents, banking, photos
├── notifications.php      → in-app notifications
├── daily_logs.php / reports.php → daily monitoring and reports (summary, late, absences, overtime, DTR)
├── payroll_history.php    → employee payslips (released payroll runs)
├── organization.php       → departments, branches, work locations, cost centers, employment types
├── salary_adjustments.php → salary adjustment log: requests, 4-step approval, automatic effectivity, salary history
├── ess.php / my_documents.php → employee self-service portal and documents
├── requests.php           → my requests; schedule change and time correction (with approval that applies them)
├── announcements.php      → announcements with read / acknowledgment and signature
├── hr_tickets.php         → HR request tickets and printable certificates
├── benefits.php / loans.php → benefits profile and plans; loans / advances with payroll deductions
├── performance.php / training_needs.php → KPIs and review cycle; training needs and My trainings
├── employee_relations.php → disciplinary cases (confidential, encrypted)
├── property.php           → company property and employee accountabilities
├── separations.php / final_pay.php → separation, exit checklist, clearance, final pay
├── dashboard.php          → HR dashboard (management and HR officers)
├── recruitment.php / onboarding.php → requisitions to hiring; new hires' onboarding
├── offer.php              → public job-offer acceptance page (secure one-time link; no login)
├── careers.php / portal.php → public careers page and online application; applicant requirements portal
├── attendance_exceptions.php → attendance exceptions: geofencing workflow, supervisor approval, corrections with audit trail
├── org_chart.php          → organization chart, department / position hierarchy, designated approvers
├── live_map.php           → live map: work-site zones and routes, employees at their latest punch (Monitoring & reports)
├── gov_rates.php          → government contribution rates (SSS, PhilHealth, Pag-IBIG), payroll contribution settings, calculator
├── brand_logo.php         → the company logo (public), default Tuguegarao Memorial Park logo in assets/brand/
├── login_2fa.php          → second sign-in step (authenticator code or recovery code)
├── positions_api.php      → positions from the employee form (add, rename, delete / deactivate, restore)
├── online.php             → Who's online: signed-in users, department, page, device; end a session
├── problem_reports.php    → problem reports sent from the account menu (Report a problem, Ctrl+B)
├── report_problem.php     → receives a problem report (JSON)
├── documents.php          → employee document repository (categories, versions, verification, access levels, audit trail)
├── payroll.php            → payroll processing (periods, generate, approve, release)
├── evaluations.php / medical.php → scheduled evaluations; medical examinations
├── hr_reports.php         → HR Reports (45 reports in 8 categories; CSV and print)
├── requirements.php       → 201-file requirements (list, position matrix, employee checklists)
├── tools/daily_tasks.php  → daily automation (Task Scheduler; command line only)
├── tools/preflight.php    → pre-deployment readiness check (command line only)
├── tools/test_mail.php    → sends a test e-mail with the SMTP settings (command line only)
├── tools/backup_hris.bat  → nightly backup: database + storage (keys excluded), 30-day retention (Task Scheduler)
├── tools/load_test_clockin.php → morning-rush clock-in load test (test copy only; cleans up after itself)
├── tools/twofa_check.php  → two-factor diagnosis (clock / old app entry / key) and emergency reset (command line only)
├── tools/reset_employees.php → fresh start: remove all employees except Administrators (dry run first; backs up)
├── tools/start_kiosk.bat  → opens the attendance kiosk full screen on a desktop with a webcam
├── tools/seed_payroll_demo.php → demo employees, attendance and weekly / 15-day payrolls for testing
├── includes/edition.php   → Payroll + FaceBio / Full HRIS edition switch
├── includes/config.production.example.php → production configuration template
├── docs/                  → requirement coverage, readiness and deployment recommendations
├── job_descriptions.php   → job descriptions: create, edit, approve, versions, archive, print, acknowledgment; positions; salary grades
├── tools/sql_audit.php    → SQL injection check (command line)
├── private_file.php       → serves logos, scans, contracts, attachments to permitted users only
├── assets/                → theme.css (layout, themes, responsive), admin.css, tailwind.css (built from assets/src/tailwind.css),
│                            ui.js, attendance.js, face.js, face_service.js, face_test.js,
│                            vendor/ (jQuery, DataTables, Chart.js, face-api + models)
├── includes/              → config, db, auth, layout, ui, uploads, worktime (pay rules), approvals,
│                            leave_lib, overtime_lib, accounts, compensation, attendance_lib, face_lib,
│                            kiosk_lib, profile_lib, crypto, notify                     [blocked from web]
├── storage/               → uploaded files                                                [blocked from web]
└── database/              → SQL files                                                     [blocked from web]
```

## Employees (register_employee.php)

| Action | How |
| --- | --- |
| List / search | **Employees** in the sidebar. Search by name, employee no. or email; filter by status or **Deleted** |
| Register | **Register employee**. Employee no. is suggested (e.g. EMP-2026-0104); you can change it |
| View | Click a name: details, face enrollment status and photos, consent, job history |
| Edit | **Edit** on the profile or list. Warns if someone else saved the same employee meanwhile |
| Delete / restore | **Delete** sets `deleted_at` (soft delete). Restore from the **Deleted** filter |

**Registration → face enrollment:** tick *"I received the employee's signed biometric consent form"*
(optionally attach the signed form). The button becomes **Register and enroll face**, and after saving
you land on the enrollment page with the new employee already selected. Without consent you go to
their profile instead; record consent later with **Edit**, which also sends you to enrollment.

**Updating face photos:** **Update face photos** on the profile (or **Face** in the list) opens enrollment
for that employee. A new set replaces photos the face service has not processed yet.

**Revoking consent** (Edit → "Employee withdrew consent") turns off the face template and withdraws
unprocessed face photos, as required when consent is withdrawn.

Rows written: `employees`, `biometric_consents` (+ file in `storage/consents/`), `employee_movements`
(a *hired* record), and `audit_logs` (with old and new values for every edit).

### Audit trail — log trail monitoring (Administration → Audit trail), Dec 21, 2026
The HRIS already recorded important actions in `audit_logs`; this page shows them (it did not exist before).
- **Who did what, when and from where:** date and time, user (click to see only that user), action, record (link to the
  employee / account / kiosk / payroll run; click the record number for that record's full history), the values before
  and after (open the summary), reason, IP address (click for everything from that IP) and device.
- **Filters:** date range (Today / Last 7 days / Last 30 days / This month; up to 366 days), user, action, record type,
  text search (IP, name, employee no., record ID, values), and categories with counts: Sign-ins & security, Changes,
  Views & exports, Face & kiosk.
- **Summary:** entries, sign-ins, failed sign-ins, changes, users, IP addresses. **Needs attention:** 3+ failed sign-ins
  from one IP, deletions, exports and prints. The sidebar badge shows today's failed sign-ins.
- **Live:** refreshes the newest entries every 30 s while the tab is visible and you are active (page 1; remembered per browser).
- **Export CSV** of the current filters (up to 20,000 rows); every export is itself recorded in the trail.
- **Read-only:** entries cannot be changed or deleted here. Passwords, keys, tokens, account numbers and face data are
  never shown or exported.
- **Access:** permission `audit.view` — Super Admin, and the HR Supervisor by default; the Owner can tick it for other
  levels (e.g. IT / Admin) in Access levels. Others see entries of the companies they may view.
- One index is added to `audit_logs` (`created_at`, built without locking the table) so date filters stay fast. No data changes.

### Payslip in the company format, and Payroll → Settings (Dec 22, 2026)
**Payslip** (payroll.php?slips=RUN, the single payslip and My payslips use the same template): company name and PAY PERIOD;
NAME (highlighted) / AREA / DESIGNATION; DAILY NET RATE = Daily Base Pay (8 hours) + Daily OT Pay (1 hour); EARNINGS — basic
pay, de minimis, overtime, holiday pay, SP HO pay, SP HO RD pay, OT HP pay, RD OT pay, night diff pay, paid leave, adjustment;
DEDUCTIONS — late, undertime, SSS / PHIC / HDMF contributions, withholding tax, HDMF loan, SSS loan, cash advance, rice;
a dash for zero; TOTAL EARNINGS / TOTAL DEDUCTIONS; NET PAY; CA BALANCE; the attendance basis (days worked, rest days
worked, late and undertime minutes, night hours); mode of payment; the company copy has "Received by", "Date received",
"Prepared by" and "Approved by". Totals are sums of the printed lines, so the net pay always equals the payroll.
**Printing:** 2 employees per sheet — each employee in a column, personal copy on top, company copy below, dashed cut
lines — on A4, short bond (Letter) or long bond (8.5 × 13 in); or 1 employee per sheet. In the print window: that paper,
scale 100%, background graphics on.

**Payroll → Settings** (edit: `payroll.manage`; every change in the audit trail):
- *Paid overtime included in each worked day (hours)* — e.g. 1 for a 9-hour paid day: paid for each full day worked at the
  regular overtime rate (125%); on a rest day or holiday the overtime rate of that day applies. 0 = off (earlier behaviour).
- *Pay rest-day work from attendance* — 30% rest-day premium on up to 8 hours and night differential at the rest-day rate,
  from the time records (no overtime request needed; file overtime only for hours beyond 8). Off = earlier behaviour.
- Payslip: paper, layout, daily overtime inside BASIC PAY or on the OVERTIME line, attendance line, copy labels,
  Prepared / Approved by, the note printed when no government contribution is deducted.
Defaults keep the earlier computation: recomputing a payroll with the defaults gives the same lines as before.
New loan type "Rice" feeds the RICE line. New columns on `payroll_settings` only (additive).

### HR Dashboard: Classic view and New dashboard (Dec 21, 2026)
A button on the dashboard switches between **Classic view** (unchanged) and the **New dashboard**. The choice is saved to
each person's profile (`users.ui_dashboard`, default Classic), so it follows them to every device; nobody's dashboard changes
until they switch.
- **New dashboard:** six headline cards (active employees, attendance rate today with a ring, your approvals, leave
  pending, next pay day, compliance alerts); **Needs attention** — only the checks that have something due, most urgent
  first ("Show all checks" lists every check); attendance today (chart, 7-day "timed in" chart), workforce (chart),
  face biometrics (enrollment progress), payroll schedules, recruitment funnel, leave, quick actions. Every number, slice
  and bar opens the page behind it (only when the person may open it). **Customize:** hide cards; the chevron collapses a
  card (remembered in that browser). Phones and tablets: one column with Needs attention first.
- **Faster for both views:** the numbers are worked out once and kept for 60 seconds in the person's session.
  "Updated … · Refresh" recalculates at once, and anything the person saves anywhere clears it, so their own changes show
  immediately; other people's changes show within a minute. Charts (New dashboard only) load only on that view and draw
  when scrolled into sight. One index on `attendance_punches(punched_at)` (added once, without locking the table) makes
  the punch counts fast on a long history: with 358,400 punches the page took 149 ms on the server before and about
  30–45 ms now.
- Additive only: one column and one index; no data changes.

### Employees: List · Summary report · Dashboard tabs (Dec 21, 2026)
Tabs under Employees → Employee list (same access as the list: `employees.view`). The Branch filter is kept when switching tabs.
- **Employee list:** choose 10, 25, 50 or 100 rows per page (default 10), "Showing 1–10 of N", numbered pages; every filter is kept.
  The Branch filter lists **active branches only**. New status choices: "Active & on leave" and "All statuses";
  a Position filter (used by Summary links; remove it with ×).
- **Summary report:** headcount tables with totals — by branch and status, by branch and employment type, by position and
  branch, by employment type and status. Tables by type and by position count current employees (active and on leave);
  the others count all records. **Click any number** to open exactly those employees. Export CSV (recorded in the audit
  trail) and Print. Employees of a branch that is no longer active are still counted under that branch's name.
- **Dashboard:** tiles (current, active, on leave, inactive, separated, new hires this month, regular, probationary, face
  enrolled) and charts — current employees by branch and type, employment type, status, top positions, hires and
  separations in the last 12 months; probation ending in the next 30 days; newest hires. Click a tile, bar or slice to
  open those employees.
- Read-only: nothing in the database changes.

### Employee list: branch and identification filters (Dec 21, 2026)
- **Branch** column in the list; click a branch name to show only that branch.
- **Branch** filter: all branches of the companies you may see (inactive ones only while they still have employees),
  plus "No branch assigned". Works together with search, status, type and identification. Address: `?branch=ID` / `?branch=none`.
- **Identification** control: face recognition status counts for the employees listed — Enrolled, Processing,
  Ready to enroll, Needs consent. Click a count (or use the Identification filter) to list only those employees; click it
  again to show all. Address: `?face=enrolled|processing|ready|consent`. The column formerly titled "Face" is now "Identification".
- Read-only: nothing in the database changes.


### Withholding tax fixes (Dec 22, 2026)

- **Weekly table.** When Payroll → Tax tables has no rows, the built-in BIR (TRAIN 2023+) tables are used. Before, a weekly
  payroll fell back to the semi-monthly table, so no tax was withheld up to ₱10,417 a week. A weekly table is now built in
  (no tax up to ₱4,808 a week). Semi-monthly and monthly runs are unchanged except where noted below.
- **Bracket start.** From the 3rd bracket on, tax is now on the excess over the bracket's own start (e.g. 16,667), as in
  the BIR table, not over the previous limit (16,666). The difference is at most ₱0.35.
- **Independent contractors.** Payroll → Settings → "Tax of independent contractors": withholding tax table (default, as
  before), expanded withholding at a % of the gross fee, or none (Accounting handles it). Confirm the rate with your accountant.
- **Semi-Monthly allowances on weekly payroll.** A weekly run paid a full month of a "Semi-Monthly" allowance every week.
  It now pays the weekly share (₱1,000 per 15 days → ₱461.54 a week, i.e. ₱2,000 × 12 ÷ 52). 15-day and monthly runs are unchanged.
- Loading the BIR tables into Payroll → Tax tables still takes priority over all of the above. Released runs are not recomputed.

## Salary Rate, Allowances and Deductions (tabs on the employee form)

The register and edit forms have four tabs: **Register Employee**, **Salary Rate**, **Allowances**, **Deductions**.
Everything is saved together with one button. A red number on a tab shows how many fields there need fixing.
Only users with the `compensation.manage` permission (administrators and HR officers) see the last three tabs.

| Tab | Table | Notes |
| --- | --- | --- |
| Salary Rate | `Employee_Compensation` | **Compute rates** fills monthly/daily/hourly from the basic salary (261, 313 or 365 working days; hours per day). Optional at registration. A change with a later effective date adds a new row and sets the old one to `IsActive = 0`; the same date corrects the current row. History shows on the tab and profile |
| Allowances | `Employee_Allowances` | Add any number. Type, name, amount, Monthly / Semi-Monthly / Daily, taxable. Shows the monthly total. Removing one sets `IsActive = 0` |
| Deductions | `Employee_Deductions` | SSS, PhilHealth, Pag-IBIG (Statutory) and Withholding Tax (Tax) are on by default; blank amount = computed by payroll from the official tables; untick if not applicable. Plus other authorized deductions (Other) with a fixed amount or a percentage |

The tables come from `database/04_compensation_tables.sql` (your design converted to MySQL; install.php creates them).
Your schema's older `employee_allowances` table is renamed to `employee_allowances_legacy` with its data,
because on Windows its name clashes with `Employee_Allowances`.

## Access levels and user accounts

### Creating an account (users.php)
1. **Register the employee first** — Employees → Register employee. The system assigns the next Employee ID (e.g. `EMP-2026-0107`).
2. **Create the account** — User accounts → *Create an account*: pick the registered employee (only active employees
   without an account are listed). The **username is the Employee ID**, shown read-only. Choose the access level and a password
   (at least 8 characters, letters and numbers). Email is optional; without one the account gets `emp-…@hris.local`.
3. **Sign in and test** — the employee signs in with the Employee ID and lands on the dashboard of their access level.

Edit an account (access level, password reset, disable) from the list or from the employee's profile.
A new access level applies the next time that person signs in.

### Access levels

| Access level | Lands on | Modules |
| --- | --- | --- |
| **Administrator** (`super_admin`) | Dashboard | Everything, all companies: Company setup, all accounts (any level) |
| **HR Head** (`hr_head`) | Dashboard | Employees, User accounts (Staff and Supervisor only), Attendance records, Leave/Overtime requests, Contracts, Trainings, Face enrollment, Leave setup, Approvals, own attendance. Not Company |
| **Supervisor** (`supervisor`) | Team dashboard | Team today (check-in selfies, late, on leave), Team attendance, Approvals for their team, own attendance / leave / overtime |
| **Staff** (`staff`) | Attendance | Check in / out with selfie, My History, My Leaves, My Overtime, My Profile, My payslips, My job description, Settings, About |
| **Finance** (`finance`) | Attendance | Staff modules + Salary adjustments (Finance approval step) and Salary history |
| **Management** (`management`) | HR dashboard | Staff modules + **every HR report (read only)**, employee list and profiles (salary rates, full bank and government numbers stay hidden), approvals: salary adjustments, requisitions, payroll, loans, separations, final pay |

A supervisor's team = employees whose **Supervisor** is them + everyone in departments they **head** (`org_units.head_employee_id`).
The sidebar shows only the modules of the signed-in level, and every page also checks the permission (others get *Access denied*).
Only Administrators give or change Administrator, HR Head, Finance and Management accounts.

Roles from earlier versions are renamed automatically and keep their accounts and approval steps:
`hr_officer` → `hr_head`, `employee` → `staff`.

Security: bcrypt passwords, CSRF tokens on every form, new session id at sign-in, sign-out after 30 minutes idle,
lockout of the one account after 5 wrong passwords for 15 minutes (other accounts unaffected; an administrator can unlock it), data filtered to the user's companies, everything logged in `audit_logs`.

## Face recognition

Enrollment has two stages. An employee is **enrolled** only after stage 2.

1. **Enroll faces** (`enroll.php`): the **5 angles** (front, slight left, slight right, chin up, chin down) are required.
   **Add 5 more photos (optional)** adds another round of the 5 angles, up to 4 rounds (20 photos; capped lower if
   php.ini `max_file_uploads` is below 20). Extra rounds in different light or with/without glasses make recognition
   steadier, mainly fewer kiosk retries. Photos go to `employee_documents` (category "Biometric enrollment", status
   `for_verification`). There is no limit on registrations: a new one replaces the photos still waiting from the last.
   With photo files instead of the camera, every round needs *different* files.
   **Drag & drop** (computer browsers): drop the photo files on the camera area or the photo list — files named
   *front, left, right, up, down* (also *harap, kaliwa, kanan, taas, baba*) go to their angle automatically, others fill
   the open angles in file-name order; drop one file on an angle to put it there (or replace it); drag a photo onto
   another angle to swap the two. Every dropped photo gets the same lighting/sharpness check as a chosen file. The dashboard shows them as **Processing**.
2. **Face service** (`face_service.php`, menu *Face recognition*): click **Process** or **Process all**.
   The browser reads each photo with face-api (vendored in `assets/vendor/face-api/`, about 12 MB loaded once).
   The server then builds the template:
   - 4 of 5 photos (with extra rounds: 70%) must show exactly one clear face (detector confidence ≥ 0.85);
   - every photo must look like the others (distance ≤ 0.52 from their average; the worst photo is dropped first);
   - with extra rounds, the first and later rounds must describe the same face (averages ≤ 0.30 apart);
   - at least 60% of the photos must pass against a template made from the other photos (self-test);
   - **looks like someone already enrolled** (averages ≤ 0.30 apart, or most photos taken for that person) → stopped,
     and HR sees both people's photos side by side: same person under two records → do not continue;
     different people (siblings) → *They are different people — enroll* (recorded in the audit log);
   - a mere look-alike does **not** stop enrollment (it is marked "Similar face"): at check-in each person must
     still be clearly closer to their own face than to anyone else's.
   - every refused attempt is written to the audit log (`face_enroll_rejected`) with its distances.

   The template (average, 128 numbers) **and the photo descriptors** ("samples") are stored **encrypted**
   (AES-256-GCM) in `face_templates`. Used photos become `verified`; the reason for each unused photo is saved in `remarks`.



### Web quality checklist (December 8, 2026)

| Item | Status |
| --- | --- |
| Data Privacy Notice / Terms of Use | `privacy.php`, `terms.php`, linked at sign-in; editable by the Super Admin |
| API keys in the front-end | none: SMTP and database passwords stay in `includes/config.php` (blocked from the web) |
| Force HTTPS | automatic: once a host name has been opened over HTTPS, plain HTTP for it is redirected (301) to that HTTPS port (e.g. 8443); HSTS on HTTPS; localhost untouched. `define('FORCE_HTTPS', false)` turns it off, `true` also redirects new hosts to 443 |
| Cookie banner | not needed: only the essential sign-in cookie (no tracking/analytics); explained in the Privacy Notice |
| Meta title / description | sign-in, terms, privacy, careers; internal pages send `X-Robots-Tag: noindex` |
| Social preview | careers pages: Open Graph tags + `assets/brand/social.jpg` (1200×630) |
| Favicon | on every page (incl. kiosk, careers, setup) + home-screen icon |
| robots.txt / sitemap | not used: the HRIS lives in a sub-folder where robots.txt is ignored, so internal pages send `noindex`; only careers may be indexed |
| Alt text | axe-core: no missing alt text; missing photo files show a placeholder |
| Images | brand PNGs compressed 115→49 KB, 81→33 KB, 14→4 KB (no visible change) |
| Load speed | fonts self-hosted (no Google request; works offline); gzip + browser caching (`.htaccess`); pages ready in ~0.1–0.3 s, ~25 KB on repeat visits |
| Colour contrast | WCAG AA in light and dark mode on all tested pages (axe-core); link colour per colour theme; Sunset/Teal buttons darkened |
| Responsive | 146 pages checked at 375 px and 768 px: no sideways scrolling |
| 404 page | `404.php` / `not_found()`; also for blocked files (`ErrorDocument`, path `/hris-php/`) |
| Broken links | 140 pages / 397 links crawled: none broken |

### Terms of Use and Data Privacy Notice

The sign-in page says *"By signing in, you agree to the Terms of Use and acknowledge the Data Privacy Notice"*, linking to
`terms.php` and `privacy.php`. Both open without signing in. The standard text is written for the Data Privacy Act of 2012
(RA 10173) and uses the company name; the **Super Admin** clicks **Edit** on either page to change it (format: `## Heading`,
`- item`, `**bold**`), or **Restore default**. The "Last updated" date changes on save; edits are audited (`legal_updated`).
Have the final text reviewed by your Data Protection Officer or counsel.

### Strict matching (December 2026 update)

Added after wrong-person matches in production. A face is accepted only when **all** of these hold:

| Rule | Where |
| --- | --- |
| Distance to the person's average ≤ **0.45** (was 0.55) | phone punch, kiosk, accuracy test |
| The person's 3 closest own enrollment photos average within threshold + 0.12 | same (old templates without photos: average must be ≤ threshold − 0.04) |
| The claimed person is clearly the closest: any other enrolled employee within 0.05 of that distance = refused | phone punch, kiosk confirm, accuracy test |
| Kiosk: 3 consecutive camera frames all name the same person, each ≥ 0.10 ahead of the runner-up (was 1 frame, 0.06) | kiosk |
| A phone punch whose face does not pass is **refused** ("try again"); before, it was saved and flagged | phone punch |

**Enrollment check** (Face service, replaces the "Enrolled employees" list) tests every enrolled face against everyone else:

| Status | Meaning | What to do |
| --- | --- | --- |
| Recognized as someone else | most of this person's photos pass as another employee, or the averages are ≤ 0.30 apart | compare photos; re-enroll both, or remove a duplicate record |
| Re-enroll | enrollment from before Dec 7 (photos not kept for the strict check), under 60% of own photos passing, low quality | register again (5 angles) |
| Similar face | works; another employee's average is within the threshold, or 3+ photos are close to them | normal; they may need a retry now and then |
| OK | — | — |

**Require re-enrollment for all flagged** (or **Turn off** on one row) switches off those templates. Until the person
enrolls again, punches still work but are saved as "Not enrolled — selfie kept for review". Each action is audited.

**Accuracy test** (`face_test.php`): compares saved photos, the live camera, or uploaded photos with the template,
using the same strict decision as a real punch, and shows why a face was not accepted.

| Shown | Meaning |
| --- | --- |
| Distance | 0 = identical. The same person is usually 0.20–0.45; other people 0.55 or more |
| Score | 0–100 made from the distance; **60 or more** at the threshold (distance ≤ 0.45) |
| Own enrollment photos agreeing | e.g. 7 of 10 within threshold + 0.12 (the 3 closest decide) |
| Best match (1:N) | who the system thinks it is among all enrolled employees |

For a fair test: 10 photos of the employee (different light, glasses, angles), then 10 of other people — especially
look-alikes and relatives. All of the employee's should match and none of the others. Every test is written to `audit_logs`.

**Face service page — everything is clickable:** the cards jump to their list (Enrolled / Enrollments to fix also filter the
Enrollment check), the chips above the Enrollment check filter it by status, employee names open the profile, the
"nearest other employee" opens the accuracy test, and photos open full size. A red banner appears when face registrations
cannot be read on this server (wrong `storage/.face_key`).

**Need a retake** lists refused registrations of the last 60 days with their photos, the reason for each photo, and the
reason for the refusal. **Process again with current rules** moves the saved photos back to *Waiting to process* (when at
least 5 photo files still exist), so employees refused by older, stricter rules do not need to register again; audited
`face_batch_reprocess`.

**Enrollment data audit** (Face service, top panel; same report on the server with
`C:\xampp\php\php.exe C:\xampp\htdocs\hris-php\tools\face_audit.php`) checks the registrations already in the database:

| Check | Fix (nothing is deleted; audited `face_audit_fix`) |
| --- | --- |
| Templates that cannot be read — `storage/.face_key` differs from the one used at registration (new install, storage folder replaced, database copied from another server) | copy the original key back; only if lost: turn them off (register again) |
| More than one active template for an employee (made the kiosk see the person twice and ask for retries) | keep the newest — *safe* |
| Face still active for deleted / separated employees | turn off — *safe* |
| Template filed under another company than the employee (kiosk never finds them) | move to the employee's company — *safe* |
| Template from another face model (ignored) | turn off — *safe* |
| No valid biometric consent (missing or revoked) | record the consent, or turn off |
| Recognized as another employee / old registrations / weak registrations | compare photos; register again |
| Look-alikes, often not recognized at clock-in (30 days), waiting > 3 days, consent signed but not registered | information |
| Waiting registrations whose photo files are missing | close the batch — *safe* |

*Fix all safe problems* (page) or `tools/face_audit.php --fix=safe` applies the *safe* ones; `--fix=clash,legacy` etc. the others;
`--csv=C:\face_audit.csv` writes the full list for Excel.
Without PHP access on the server: paste `tools/face_audit_phpmyadmin.sql` into phpMyAdmin → SQL tab (read-only; same checks except the encryption key and look-alikes).

**Accuracy calibration** (Face service, after 3+ employees are registered with this version): measures how far apart
*your* employees' faces are — same person vs nearest other employee — shows how many genuine photos would need a retry
and how many other-person photos fall inside the threshold, and recommends a threshold. The Super Admin can set it
there (0.38–0.55, saved in `app_settings`, audited `face_threshold_changed`); it overrides `FACE_MATCH_THRESHOLD`.

**Settings** (optional, `includes/config.php`):
```php
define('FACE_MATCH_THRESHOLD', 0.45);   // lower = stricter (0.30–0.60). If genuine employees often need 3+ tries, 0.48 is the most to use
define('FACE_BLOCK_MISMATCH', true);    // default true = refuse a punch whose face does not pass; false = save it, flagged for HR
define('FACE_TEMPLATE_KEY', '');        // base64 32-byte key; empty = storage/.face_key (created automatically)
```
If your `config.php` sets `FACE_MATCH_THRESHOLD` to 0.55 from an earlier version, remove that line (or set 0.45).

**Back up `storage/.face_key`.** Without it, the templates cannot be read and everyone must re-enroll.

**Limits:** the liveness challenge (blink / turn) makes a printed photo harder to use but is not certified anti-spoofing; identical twins may still be confused (they appear as "Recognized as someone else" or "Similar face" in the Enrollment check); selfies are kept for review.
Face analysis runs in the browser and the comparison on the server.

## Attendance: the 6-punch cycle (attendance.php)

| Step | Button | Stored `punch_type` |
| --- | --- | --- |
| 1 | Time In – AM | `in` |
| 2 | Time Out – AM | `break_out` |
| 3 | Time In – PM | `break_in` |
| 4 | Time Out – PM | `out` |
| 5 | Time In – Overtime (optional) | `in` |
| 6 | Time Out – Overtime | `out` |

The button always shows the next step. Every punch saves a selfie, the location and the **server's time**.
- **Face check:** if the employee is enrolled, the face is checked: `verified`, `no_match` (flagged) or `no_face` (flagged). Without enrollment the punch is `manual` and a person reviews it.
- **Flags:** a punch is also flagged when it is outside the geofence, has no GPS, or the GPS accuracy is worse than 500 m.
- **Half day:** when Time In AM and Time Out AM are both empty and the morning is over, the first punch is **Time In – PM (half day)**. The morning ends at the scheduled AM out; without a schedule it ends at 12:00 noon (`ATT_NOON_CUTOFF` in config.php).
- **Double punches:** a second punch within 60 seconds is refused (`ATT_MIN_GAP_SECONDS` in config.php).

## Schedules, late and undertime (schedules.php)

HR Head → **Time & Attendance → Schedules**. Every schedule has four times: **AM in · AM out · PM in · PM out**, plus a grace period.

| Tab | What it does |
| --- | --- |
| Roster | Week view: who works which shift. Dashed = company DEFAULT, "Rest" = rest day, orange "—" = no schedule |
| Assign schedule | Pick employees (search / department), then **Shifting** (a shift from the list) or **Flexible** (the employee's own four times, e.g. 7:30–11:30 · 12:30–4:30), a date range and the working days. Other days become rest days |
| Shifts | Create and edit shifts. The shift with code **DEFAULT** applies to everyone without an assigned schedule on working days (company rest days from the HR policy) |

Assignments are saved per date in `employee_schedules`. Changing a schedule recomputes the saved time records for those dates. Approved and payroll-locked days never change.

**The rules** (`includes/attendance_lib.php`, `att_compute`). Each half of the day is checked on its own:

```
Late AM        = Time In AM  − scheduled AM in    (only when later than the grace period; then counted in full)
Undertime AM   = scheduled AM out − Time Out AM
Late PM        = Time In PM  − scheduled PM in    (a long lunch break is late in the afternoon)
Undertime PM   = scheduled PM out − Time Out PM
Half day       = a half with no punches counts as undertime for that whole half
AM / PM hours  = time worked INSIDE the scheduled half (arriving early or staying late is not regular time)
Regular        = AM + PM          Overtime = OT out − OT in          Total = Regular + Overtime
```

A day with only Time In AM and Time Out PM (no lunch punches) is counted as one stretch across both halves.

Example: a flexible schedule of 7:30–11:30 · 12:30–4:30 with no grace.

| Punches | Late | Undertime | Regular | Status |
| --- | --- | --- | --- | --- |
| 7:28 · 11:31 · 12:29 · 4:35 | 0 | 0 | 8h | Present |
| 8:12 · 12:00 · 1:10 · 5:00 (+ OT 5:30–7:45) | 42 + 40 = 82 min | 0 | 6h 38m (+ 2h 15m OT = 8h 53m) | Late |
| 7:30 · 11:10 · 12:30 · 4:00 | 0 | 20 + 30 = 50 min | 7h 10m | Undertime |
| — · — · 12:25 · 4:30 | 0 | 4h (no morning) | 4h | Half day |
| 7:30 · 11:30 · 12:30 · (none) | 0 | 0 | 4h | Incomplete (missing log) |
| no punches on a working day | | | | Absent |

Other statuses: Rest day, On leave (approved leave), Holiday, In progress (today), Not yet in, No schedule.
`daily_time_records` stores worked (regular), late, undertime and overtime (up to the approved overtime request), plus `has_missing_log`.

## Time log (timelog.php)

One line per employee and day: **Date · Employee · Scheduled In · Actual In · Scheduled Out · Actual Out · Late · Undertime · Overtime · Total Hours · Status**.
- **Details:** lunch times are shown under the in/out times, and AM/PM late under Late.
- **Filters:** dates (up to 3 months), department, employee, status ("Late, undertime, absent or incomplete" shows only problems).
- **Output:** **Export CSV** (opens in Excel) and **Print**.
- **Tardiness watch:** each employee's late minutes this month against the memo limit.
- **Access:** HR sees everyone; a supervisor sees their team.

## Tardiness memo (memos.php)

When an employee's late minutes in a month reach **100** (`ATT_MEMO_LATE_MINUTES` in config.php), a memo is created automatically in `attendance_memos`:
- **Who is notified:** HR (Administrator and HR Head), the supervisor and the employee, through the mail icon in the top bar (notifications.php).
- **Employee:** sees a red banner and a "late minutes this month" meter on their dashboard, opens the memo (printable, with every late day) and clicks **I received this memo**.
- **HR:** Time & Attendance → Tardiness memos lists all memos and whether they were acknowledged. **Recheck** creates any memo that is due after time corrections.

## Attendance kiosk — one window for everyone (kiosk.php)

A shared tablet or PC with a camera at the entrance. Employees walk up and look at the camera:
1. The face is recognized (compared with every enrolled employee of the company). The best match must be within the threshold **and** clearly better than the second best, otherwise "Not sure who you are".
2. The name, today's schedule and the **next step** are shown. It is recorded automatically after 3 seconds (overtime needs a tap); **Not me** cancels.
3. A fresh photo is taken and must match the same employee again before anything is saved. The punch is recorded at the kiosk's work site (no GPS needed) with its device id.

**Setup:**
1. Open **Time & Attendance → Kiosk devices** on that device, signed in as HR Head or Administrator.
2. Enter a name and a work site, then click **Register and open kiosk**.
3. Press the full-screen button. You can sign out of HR; the kiosk keeps working.
4. To stop a kiosk, click **Disable** on that page.

The browser keeps a secret kiosk key in a cookie, and `devices.device_uid` stores only its hash.
The kiosk clock shows the server's time. The camera needs **http://localhost** or **https://**.

### Kiosk devices page (kiosks.php) — Dec 21, 2026
- Each kiosk shows a status: **Online** (heard from in the last 5 minutes), **Offline**, **Not opened yet** or **Disabled**. An open kiosk screen sends a small "still here" signal every 2 minutes, so an idle kiosk still shows Online.
- Each kiosk shows today's punches, how many need review (flagged punch, no face match, failed liveness) and the time of the last punch. Open **Edit · Today at this kiosk** to rename it, change its work site, or see today's list.
- Disabled kiosks are hidden; use **Show disabled kiosks** to see and re-enable them. Nothing is deleted.
- Over plain http the page warns that the camera needs HTTPS and the Register button is off.
- **Who can manage kiosks**: tick the access levels that may open this page. Only the Super Admin (Owner) and the HR Supervisor can change the list; both always keep access (cannot be unticked), so nobody can be locked out. Saving changes only the `kiosk.manage` permission of each level, and every change goes to the audit log (`kiosk_access_changed`). Renames go to the audit log as `kiosk_updated`.

### Face scanning screen (kiosk.php) — Dec 21, 2026
The kiosk shows a centered scanning screen: the time with seconds, the date in capitals, "Please position your face in
front of the camera", the live camera in a circle, the title **FACE SCANNING**, a status pill ("Waiting for employee")
and "Camera ready • Liveness detection enabled" (or "off", from `LIVENESS_MODE`). It reacts at every step:

| Step | Circle | Title / status |
| --- | --- | --- |
| Nobody in front | blue, slow "breathing" glow | FACE SCANNING · Waiting for employee |
| Face found | blue, scan line moves, ring fills as the 3 frames are taken | FACE SCANNING · Hold still… / Come a little closer |
| Checking with the server | amber, faster scan line, full ring | VERIFYING · Checking… |
| Liveness challenge | purple, pulsing pill | LIVENESS CHECK · the instruction |
| Recognized | green | HELLO, (name)! · Recognized |
| Saved | green | ATTENDANCE RECORDED · Thank you! |
| Not recognized / error | red, short shake | NOT RECOGNIZED · the reason |

Touch and keys: tap the circle after "Not recognized" to scan again at once; **Esc** = "Not me / cancel".
Landscape screens show the scanning screen and the panel side by side; tablets and phones stack them and scroll to the
panel when a person is recognized. Motion is reduced when the device asks for it. Recognition, liveness and saving work
exactly as before.

### Kiosk program for Windows (HRIS-Kiosk.exe) — Dec 21, 2026
`HRIS-Kiosk.zip` (separate download) holds **HRIS-Kiosk.exe**, `kiosk.ini`, "Kiosk Setup", "Start with Windows - ON/OFF"
and `HOW TO USE.txt`. Copy the folder to the kiosk PC, set `Url=` in kiosk.ini, run **Kiosk Setup** once (HR registers
the PC and allows the camera), then **HRIS-Kiosk.exe** opens the kiosk full screen (Edge kiosk mode, or Chrome) with its
own browser profile. Closing it (Alt+F4) reopens it after 10 s unless HR presses Cancel; "Start with Windows - ON" opens
it at sign-in. For a self-signed server certificate, Setup shows the fingerprint and, only after HR and Windows confirm,
trusts that one certificate. The program opens `kiosk.php?app=1`, which hides the HR buttons. Nothing is installed and no
HRIS data is kept on the PC. Source and build steps: `tools/kiosk_launcher/`.

### Confirmation on the kiosk after a punch
After a successful punch the kiosk shows the employee's photo (or initial), full name, a **TIME IN** / **TIME OUT** badge, the date and time recorded, and a short personal message (e.g. "Good morning, Albert!"). The photo is loaded with the kiosk header, so it now appears on the kiosk (before, it was blocked).

### Lateness this year (ESS)
"My portal" and the Time logs page show how many times and how many minutes the employee was late from January 1 to today, beside the monthly figures.

## Daily logs (daily_logs.php)

Administrator / HR Head → **Monitoring & reports → Daily logs**. One day at a time; today refreshes itself every 60 seconds.
- **Counts:** scheduled, timed in, working now / on lunch, late, not yet in (absent for past days), on leave, punches for review. Click a count to filter the list.
- **The list:** every employee with schedule, AM in / AM out / PM in / PM out / overtime, late minutes, hours and current state. Problems are listed first.
- **Live feed:** every punch with its selfie, kiosk name or "own device", face result, and the for-review flag.

## Reports (reports.php)

Administrator / HR Head → **Monitoring & reports → Reports**. Choose a period (up to 3 months; quick ranges include this month and the payroll cut-offs 1–15 / 16–end), a department or one employee. Then **Generate**, **Export CSV** (Excel) or **Print / PDF**.

| Report | Contents |
| --- | --- |
| Attendance summary | Per employee: scheduled days, present, absent, half days, incomplete, on leave, late days and minutes, undertime, regular, overtime (rendered / approved), total hours |
| Late and undertime | Each day with late or undertime: the four times, late AM / PM, undertime AM / PM |
| Absences and missing logs | Absent days, half days, days with a missing time-out |
| Overtime | Overtime in / out, rendered vs approved hours |
| Daily Time Record (DTR) | Printable per employee: A.M. / P.M. arrival and departure, overtime, late, undertime, hours, remarks, certification and signature lines. One page per employee |

## Payroll history (payroll_history.php)

Every employee sees **Payroll history** on their dashboard (the latest three payslips) and in **My account → My payslips**.
- **List:** a list per year, with year-to-date gross, deductions and net.
- **Payslip:** earnings, deductions, government contributions (employee share) and withholding tax. Employees can print it and click **I received this payslip** (`payroll_employees.acknowledged_at`).
- **Source:** payslips come from `payroll_employees` / `payroll_items` of payroll runs whose status is **approved** or **finalized**. A payroll computation module (or an import) fills those tables; drafts are never shown to employees.
- **HR access:** HR with compensation.manage can open any employee's history with `payroll_history.php?employee=ID`.

## Job descriptions (job_descriptions.php)

Sidebar → **Job descriptions**: All job descriptions · For approval · Positions · Salary grades · My job description.

**Fields of a JD:**
- **From the position** (Positions tab): position title, position code, department, reports to, salary grade.
- **On the JD:** supervises (blank = the positions that report to this one), job purpose, duties and responsibilities, key result areas, performance indicators, qualifications, education, experience, skills, competencies, physical requirements, working conditions, schedule.
- **Set by the system:** version number, status, approval date, approved by, prepared by.

List fields take one item per line and print as bullet lists.

**Workflow:**

| Step | Who | What happens |
| --- | --- | --- |
| Create JD | HR (jd.manage) | **Create JD** on a position without one → draft version 1 |
| Edit JD | HR | Only drafts can be edited. **Save draft** or **Save and submit for approval** (required sections must be filled) |
| Approve JD | Approver (jd.approve) | **Approve** or **Return to draft** with remarks. Nobody approves their own submission, except the Administrator |
| Version control | HR | On an approved JD, **Create version N+1** copies it into a new draft. Approving the new version archives the old one automatically. **Version history** lists every version with its notes; **Compare** shows added / removed lines per section |
| Archive JD | HR | **Archive this version** with a reason (e.g. position abolished) |
| Print JD | Everyone who can open it | **Print** opens a clean page with signature lines (prepared by, approved by, employee conforme); from the acknowledgment list it prints with the employee's name |
| Employee acknowledgment | Employee | On approval, everyone holding the position is notified and sees a banner on their dashboard. **My job description** → tick "I have read and understood" → **Acknowledge**. A new version asks again. HR sees who acknowledged (x of y) |

Access: HR Head has jd.manage and jd.approve; the Administrator can do everything. Employees see only the current JD of their own position.
Database: `database/07_job_descriptions.sql` adds qualifications, change notes, review remarks, created / submitted by and archive columns. The app also adds them by itself.

## Organization setup (organization.php)

Sidebar → **Job descriptions** → Departments · Branches · Work locations · Cost centers · Employment types (permission org.manage: HR Head, Administrator). Every tab: **create**, **edit**, **activate / deactivate**, and **delete**. Delete works only when nothing uses the record; otherwise deactivate it, which hides it from new entries and keeps history intact.

| Tab | Table | Fields |
| --- | --- | --- |
| Departments | org_units (department, section) | Code, name, type, parent department (sections), department head |
| Branches | org_units (branch, property, business unit) | Code, name, type, parent, head |
| Work locations | work_locations | Name, branch, address, latitude / longitude, geofence radius (used by attendance and kiosks) |
| Cost centers | cost_centers (+ description, is_active) | Code, name, description |
| Employment types | employment_types (new) | Code, name, description, earns leave credits, credit rate %, counts as regular, probation months, contract required |

Employment types start with the standard Philippine list: Regular, Probationary (6 months), Part-time (50% credits), Project-based, Seasonal, Casual, Independent contractor, Other. You can add your own (e.g. Fixed-term). The employee form, contracts and filters use this list. The fixed list on `employees.employment_type` is removed so new types can be saved.

**Leave credits integration** (Leave → Leave setup → Leave credits):
- **Filters:** department, branch, work location, cost center and employment type.
- **Grant yearly credits:** follows each employee's employment type. Types that do not earn credits are skipped; others get their credit rate (e.g. 75% → 7.5 of 10 VL days, rounded to half days). The ledger remark says why.
- **Credit cards:** each employee's card shows their type's rule.

Database: `database/08_organization.sql` (the app also applies it automatically on first use).

## Salary Adjustment Log (salary_adjustments.php)

Its own module in the sidebar → **Compensation**: Salary adjustments · New salary request · Salary history. It is separate from payroll; payroll only reads the result.

**Request** (HR Head, permission salary.request) — also from the employee page (Compensation → *Salary adjustment*):

| Field | Source |
| --- | --- |
| Employee | Active employees with a salary rate (others are listed but disabled, with the reason) |
| Current salary | The employee's active basic salary (Employee_Compensation) |
| Proposed salary | Monthly basic salary |
| Difference / Percentage increase | Computed live while typing, and saved (salary_adjustments.difference / percent_increase) |
| Effective date | After the current rate's effective date, at most one year ahead. A date in the past is marked *Retroactive* |
| Reason | Promotion · Regularization · Merit increase · Cost-of-living adjustment · Position change · Market adjustment · Management decision |
| Remarks | Justification |
| Supporting documents | Up to 5 PDF / JPG / PNG files of 5 MB (stored as employee documents, category "Salary adjustment") |
| Requested by / Approved by | The signed-in user / the final approver |

The page also shows the position's salary grade range and warns when the proposed salary is outside it. Only one request per employee can wait for approval at a time.

**Approval workflow — HR → Department head → Finance → Management:**
- **HR:** when HR files the request, the HR step is recorded as "Prepared and endorsed by HR".
- **Department head:** the head of the employee's department (Job descriptions → Departments → Head). The step is skipped, with the reason recorded, when there is none or it is the employee.
- **Finance and Management:** users with the **Finance** and **Management** roles. Create them in User accounts as Administrator. The Administrator can act on any step.
- **Notifications and inbox:** each approver is notified, and the request appears in their **Approvals** inbox.
- **Rejecting:** needs a reason, and the requester is notified. The requester can withdraw a waiting request.
- **Rules:** nobody approves their own salary or their own request. The employee does not see the deliberation.

**Automatic payroll integration (once the last step approves):**
1. **New rate:** a new salary rate row is added to Employee_Compensation with the new basic salary. Monthly, daily and hourly rates change by the same percentage.
2. **Effective date:** on the effective date it becomes the **active** rate automatically (status *Applied*), and the employee is notified. Before that the status is *Approved · scheduled*.
3. **Payroll:** `salary_rate_on($employeeId, $date)` (includes/salary_lib.php) returns the rate in force on any date. A pay period before the effective date gets the old rate, and one after gets the new rate.
4. **History:** the previous rate is kept and shown in the employee's Compensation history.

**Salary history** (Compensation → Salary history; employees' pages link to it). It shows **Effective date · Previous salary · New salary · Difference / % · Reason · Approved by · Status**:
- **Filters:** employee, department, reason and effective-date range.
- **Output:** Export CSV, or Print / PDF.

Database: `database/09_salary_adjustments.sql` (also applied automatically).

## Sidebar arrangement

| Group | Entries |
| --- | --- |
| Compensation & Benefits | Salary adjustments · New salary request · Benefits · Loans & advances · Salary history |
| Performance & Development | KPIs & reviews · Trainings · Training needs |
| Employee Relations | Disciplinary cases (confidential) · Company property |
| My records (every employee) | My payslips · My benefits · My loans · My performance · My trainings · My property · My job description |

Each person sees only the entries their access level allows.

## Benefits management (benefits.php)

**Employee Benefits Profile** (Benefits → open an employee, or the **Benefits** tab of the master file):
- **Benefit types:** SSS, PhilHealth, Pag-IBIG, health insurance, HMO, life insurance, company allowances, meal, transportation and other company benefits.
- **What is monitored:** eligibility date (blank = date hired + the plan's eligibility months), enrollment date, expiration, dependents covered (chosen from the master file's family members), contribution, company share and employee share.
- **Existing data:** company allowances are read from the Compensation tab, so they are not entered twice. SSS, PhilHealth and Pag-IBIG numbers come from Government IDs.
- **Security:** card and member numbers are encrypted.

**Plans** — provider, eligibility months and default shares. SSS, PhilHealth and Pag-IBIG plans are created automatically.

**Alerts:**
- enrollments expiring within 30 days;
- enrollments that expired in the last 60 days;
- employees eligible but not enrolled. For SSS, PhilHealth and Pag-IBIG, an employee with that government ID on file counts as enrolled.

Expired enrollments change to *Expired* by themselves. Employees see **My benefits**, read-only and with numbers masked.

## Employee loans / advances (loans.php)

Loan database fields: employee, loan type (salary advance, cash advance, company loan, SSS loan, Pag-IBIG loan, other authorized loan), reference no., principal, total payable (with interest or fees), date granted, number of installments, monthly deduction (computed; can be changed), balance, start date, end date (computed) and purpose.

- **Approval:** a new loan is *For approval*. Finance, Management or the Administrator approve it, but never the person who filed it or the borrower. Nothing is deducted before approval.
- **Payroll integration:** an active loan deducts **one monthly installment per month** from its start date, never more than the balance. A month is never deducted twice. A loan whose balance reaches zero becomes *Fully paid*.
  - The payroll module calls `loan_deductions_for($employeeId, $payDate)` and `loan_post_deductions($payDate, $userId, $runId)` in includes/loans_lib.php.
  - Until it does, use **Loans → Payroll deductions**: choose the pay date, check the preview, then click **Post deductions**.
- **Other actions:** each loan shows its installment schedule (deducted / not deducted) and payment history. HR can also record cash, final-pay or adjustment payments, cancel a loan that has no payments, and write off a balance with a reason.
- **Employees:** see **My loans**: outstanding balance, monthly deduction and schedule.

## Performance management (performance.php)

**KPI scorecard** per employee and year: employee, position and department, KPI, target, actual, unit, weight, score and remarks.
- **Score:** the achievement %, which is actual ÷ target (or target ÷ actual when *lower is better*), capped at 150%.
- **Overall:** the weighted average. The weights may not total more than 100%, and goals can be submitted only when they total exactly 100%.

**Performance cycle:** Goal setting → Q1 quarterly review → Mid-year review → Q3 quarterly review → Year-end review.
- **Each review:** saves a snapshot of the KPIs and the weighted score, a 1–5 rating (Poor … Outstanding), strengths, areas for improvement and comments.
- **Employee acknowledgment:** submitting a review notifies the employee, who acknowledges it with their own comments in **My performance**. Acknowledging the goal setting marks every KPI as acknowledged. Changing a goal afterwards asks for a new acknowledgment.
- **Who:** HR (performance.manage) sees everyone. Supervisors and Management (performance.review) see their team. Nobody reviews themselves.

## Training & development (trainings.php, training_needs.php)

- **Training database** (Trainings → Records / Catalog): training title, employee, provider, date, duration, cost, certificate (upload) and expiration date (computed from the training's validity when left blank).
- **Training needs:** identified skill gap, required training, priority, target date and completion status. **Schedule** creates the planned training record. When that record is completed, the need completes itself. Supervisors can add needs for their team.
- **Alerts** (Trainings → Compliance; Training needs): training due within 14 days, certifications expiring within 60 days, mandatory training not completed, and needs past their target date.
- **Employees:** see **My trainings**: records, certificates and development needs.

## Disciplinary / employee relations (employee_relations.php) — confidential

**Case management:**
- **Case details:** employee, case number (ER-2026-0001), date, incident, policy or rule involved, and the incident report document.
- **Timeline:** Notice to Explain (response due at least **5 calendar days** later), employee response, investigation notes, administrative hearing, decision with corrective action (none, verbal or written warning, suspension, termination, other) and notice of decision. Each timeline step can carry a document.
- **Status:** each step moves the case along: Reported → Under investigation → NTE issued → Response received → For decision → Resolved → Closed.
- **Due process:** a corrective action needs an NTE, and is recorded only after the employee responded or the response period ended. Overdue responses are flagged.

**Confidential access:**
- **Who:** only er.manage (HR Head, Administrator) and er.view (Management, read only). The employee, supervisors and everyone else get *Access denied*.
- **Encryption:** the incident, policy, decision and every timeline entry are encrypted in the database. Documents are stored under storage/er-cases (blocked from the web).
- **Logging:** every opening of the list, a case or a document is written to audit_logs. Pages are sent with `Cache-Control: no-store`.

## Company property / accountability (property.php)

- **Inventory:** laptop, phone, uniform, keys, tools, equipment, company ID, other. Each item has a serial number, asset tag, custodian (responsible department), condition and cost.
- **Issued items:** item, serial number, date issued, condition, employee, custodian, and whether the employee acknowledged receipt.
- **Rules:** an item cannot be issued twice. **Receive back** records the return date and the condition upon return. An item returned as *lost* is retired from the inventory.
- **Clearance:** open an employee's accountabilities (also the **Property** tab of the master file) to see what is not yet returned.
- **Employees:** see **My property** and click **I received this** for each item.

Database for these modules: `database/10_hr_programs.sql` (also applied automatically).

## Employee Self-Service portal (ess.php)

Every employee lands on **My portal** after signing in (HR, supervisors and managers find it at the top of their menu).

| Area | Where |
| --- | --- |
| Dashboard | My portal: action needed (memos, announcements, job description, reviews, property to acknowledge), today's status and next punch, attendance this month, leave balances, latest payslip, open requests, KPI score, next 7 days of schedule, announcements |
| My Profile | My profile: personal and contact information, emergency contact, family, government IDs and payroll account (masked) |
| My Documents | My documents: contracts, payslips, certificates (training certificates and certificates released by HR), HR documents (memos, job description, documents in employee / HR categories) |
| My Attendance | Time clock, My history (time logs and summary), schedule (portal), My overtime |
| My Leave | My leaves (balance and history), Apply for leave |
| My Payroll | My payslips; **Salary history** tab — only adjustments already in effect. Access policy: `define('ESS_SHOW_SALARY_HISTORY', false);` in config.php hides it from employees |
| My Performance | My performance (KPIs, reviews, acknowledgment); development plan = My trainings (training needs) |
| My Requests | All my requests: leave, overtime, schedule change, time correction, certificate and other HR requests in one list, with Withdraw for waiting ones |

## Schedule changes and time corrections (requests.php)

**Schedule change:** another shift (or a rest day) on a date up to 90 days ahead, or a swap with a colleague for one day.

**Time correction:**
- **What:** a missing time-in or time-out, a wrong time, or no punch at all, for any of the 6 steps, within the last 30 days.
- **Not allowed:** future times, approved or locked days, and duplicate waiting requests.

**Approval:** the employee's supervisor or HR (attendance.manage), under Time & Attendance → **Schedule & time requests**. Nobody approves their own. Approving **applies** the change right away:
- **Schedule change:** the schedule of the date is replaced. For a swap, both employees' schedules change.
- **Time correction:** the wrong punch is voided (kept for the audit trail), and the correct one is added as a manual log. The daily time record is created or updated, and late, undertime and hours are recomputed.

## Announcements (announcements.php)

HR (announcements.manage) → **HR Service Desk → Announcements**.
- **Fields:** title, message (plain text), target employees (all, or departments, branches and / or specific people), publish date and optional end date, priority (Important = pinned), attachment (PDF / JPG / PNG) and *Acknowledgment required*.
- **Notifications:** everyone in the audience is notified when it is published.
- **Monitoring:** for each announcement, who **read** it (opening it counts) and who **acknowledged** it, with date/time, typed name and drawn **signature**. Export to CSV.
- **Employees:** see them under **My requests → Announcements** and on the portal. To acknowledge, they tick "I have read and understood", type their full name and sign on the signature pad (saved as a validated PNG; the IP address is kept).
- **Access:** employees outside the target cannot open the announcement, its attachment or anyone's signature.

## HR request tickets (hr_tickets.php)

Employees (**My requests → HR requests**) can submit:
- Certificate of Employment
- Certificate of Compensation
- Employment verification
- Salary advance
- Loan request
- Personal data update
- Document submission
- Other HR concern

Timekeeping corrections, leave and overtime link to their own forms, which update the records directly once approved.

- **Ticket numbers:** TKT-2026-00001.
- **Status flow:** Submitted → Received → Under review → For approval → Approved / Rejected → Completed. HR can only move a ticket along the allowed steps; a rejection needs a reason.
- **Notifications:** every change notifies the employee.
- **HR** (tickets.manage, under HR Service Desk → HR tickets):
  - **Queue:** with open counts and age in days; **Assigned to me**.
  - **Messages:** to the employee, or **internal notes** they never see.
  - **Certificates:** **Print certificate** fills the COE, Certificate of Compensation (with the current salary and allowances) or employment verification from the records. Print it, sign it, attach the scan as the result and mark it **Completed**; the employee can download the result only then.
  - **Loan or advance tickets:** have a *Create the loan* shortcut.

## Separation / offboarding (separations.php)

Sidebar → **Offboarding → Separations**. Employees can also file their own resignation (**My records → Resignation**).

- **Separation types:** resignation, retirement, end of contract, non-regularization, termination, death, other.
- **Approval workflow:** HR → Department head → Finance → IT / Admin → Management, through the same approval engine as salary adjustments.
  - When HR files the separation, the HR step is HR's own endorsement.
  - Steps without a person are skipped with the reason recorded.
  - Nobody acts on their own separation; the Administrator acts on such steps.
  - Each approver is notified and sees it in **Approvals**.
- **Exit checklist:** resignation letter (upload), clearance, company property return, ID return, keys return, account deactivation, final payroll, final pay documents, certificate of employment and exit interview. Items tick themselves when their record is done: property returned, clearance complete, final pay released.
  - **Account deactivation** (IT / Admin or HR) disables the sign-in.
  - The **Certificate of Employment** prints from the separation.
  - The **exit interview** is a short form kept with the separation.
- **Completion:** when the final pay is released and every checklist item is done, the separation is *Completed*. The employee's status becomes *Separated* and their account is deactivated.

## Final pay / clearance (separations.php, final_pay.php)

**Clearance:** when the separation is approved, clearance items are created per department: HR, Finance, Accounting, IT, Operations, Property custodian and Department head.
- **Generated items:** the employee's open loans and cash advances (with their balance), the company property still issued (equipment, uniform, keys, ID), documents and other accountabilities. HR can add more items.
- **Signing:** each department signs only its own items: Cleared, With accountability (with an amount due) or Waived. Department heads sign their department's items; Finance signs finance and accounting; IT / Admin signs IT and property.
- **Self-clearing:** returned property and paid loans clear themselves.
- **Sign-off list:** signatories see their pending items under **Offboarding → Clearance to sign**.

**Final pay computation** (Offboarding → Final pay) uses only approved data:

| Source | What is used |
| --- | --- |
| Salary | The rate in force on the last working day (includes approved salary adjustments) |
| Attendance | Regular hours and approved overtime after the last released payroll, up to the last working day |
| Leave | Approved paid leave in that period, and unused credits of convertible leave types × daily rate |
| 13th month | Basic salary earned this year ÷ 12, less 13th month already paid |
| Loans | Balances of active loans and advances (settled automatically on release) |
| Clearance | Accountabilities with an amount due |
| Manual lines | Other earnings or deductions and the tax refund / tax due, with remarks |

**Workflow:**
1. **Compute:** HR (finalpay.manage) computes the final pay and can start before clearance ends.
2. **Submit:** HR submits it **only when every clearance item is resolved**.
3. **Approve:** Finance or Management (finalpay.approve) approves, never someone approving the computation they prepared.
4. **Release:** HR releases it, and the statement prints with the employee's quitclaim line.

**Roles:** the **IT / Admin** role (Administrator gives it in User accounts) approves the IT / Admin step and signs IT and property clearance. Finance and Management also approve final pay.
Database: `database/12_offboarding.sql` (also applied automatically).

## HR Dashboard (dashboard.php)

The home page of the Administrator, HR Head and Management. Each person sees only the numbers their access level allows; every number links to its page.

| Section | Contents |
| --- | --- |
| Quick actions | Add employee · Create job requisition · Post vacancy · Approve leave · Approve overtime · Generate payroll · Generate report |
| Workforce | Total employees · Active · Probationary · Regular · Independent contractors · Inactive / separated |
| Attendance today | Present · Late · Absent · On leave · Undertime · Overtime (approved hours this month) · Missing time log (last 7 days) |
| Leave | Requests pending · Approved and rejected this month · Remaining leave credits per leave type (all employees, this year) |
| Payroll | Current payroll period and its status · Runs pending approval · Adjustments to approve · Payroll exceptions |
| Recruitment | Open positions (vacancies) · Applicants · For interview · For assessment · Job offers |
| New hires | This month · This week · Pending onboarding |
| Compliance alerts (due within 30 days or overdue) | Expiring employee documents · Expiring contracts · Expiring IDs · Clearances pending · Medical examinations due · Training / certification expiring |
| Notifications | **HR tasks** (open tickets, separations, overdue onboarding tasks, overtime to approve) · **Management approvals** (yours, requisitions, payroll runs, salary adjustments, job descriptions, loans) · **Employee alerts** (probationary evaluations — 3rd and 5th month, quarterly evaluations of regular employees, overdue evaluations, independent contractors' contracts expiring soon and expired, tardiness memos) |

Every check is always listed; a zero is shown muted (the check ran, nothing is due).

## Recruitment (recruitment.php)

Job requisition → approval → vacancy posting → applicants → interviews / assessment → job offer → hire.
- **Requisition:** position, department, vacancies, salary range, reason, needed by, qualifications. HR files it (recruitment.manage). Management or the Administrator approve it (recruitment.approve), never the person who filed it. HR then **posts the vacancy**.
- **Applicants:** name, contact, source, résumé (PDF / JPG / PNG, checked by content, served only after a permission check). The pipeline shows every application by stage.
- **Interviews and assessments:** type, date and time, face-to-face or online, interviewer. The interviewer is an employee with a sign-in account and is notified. The result is recorded with a rating and recommendation.
- **Job offer:** salary, start date, conditions, and the applicant's answer (accepted / declined).
- **Hire:** creates the employee record (probationary), the starting salary rate, and the onboarding checklist. The applicant links to the new employee.

## New hires and onboarding (onboarding.php)

New hires this month and this week, and every new hire's onboarding checklist with progress.
- **Self-completing tasks:** tasks the system can see tick themselves: government IDs, payroll bank account, user account, face enrollment, company ID, job description acknowledged, contract.
- **Other tasks:** HR ticks them. Overdue tasks appear on the dashboard.

## Payroll processing (payroll.php)

Pay periods → **Generate payroll** → review exceptions → submit → approve → release. Payslips appear to employees (**My payslips**) only after release.
- **Computed from approved records** (includes/payroll_lib.php):
  - **Pay:** basic pay at the rate in force (with approved salary adjustments).
  - **Attendance deductions:** absences, late / undertime, leave without pay.
  - **Additions:** approved overtime (Philippine multipliers), allowances and approved one-time adjustments.
  - **Contributions and tax:** SSS / PhilHealth / Pag-IBIG employee and employer shares, and withholding tax (TRAIN table).
  - **Other deductions:** approved loan installments and benefit employee shares.
- **Exceptions:** missing time logs, missing bank account or government numbers, negative net pay. Each must be resolved with a note; a negative net pay blocks approval.
- **Who:** HR (payroll.manage) creates periods, generates, enters adjustments and releases. Finance or Management (payroll.approve) approve, never their own run.
- **Exports:** the payroll register (CSV) and the bank file (account numbers; restricted and audited).

## Evaluations (evaluations.php)

Created automatically:
- **Probationary employees:** the 3rd-month and 5th-month evaluations (before the 6-month regularization deadline). They appear 30 days ahead.
- **Regular employees:** quarterly.

Each evaluation is assigned to the employee's supervisor. After its due date it becomes **overdue**.
- **The form:** overall rating (1–5), recommendation (probationary: regularize, extend or end employment; regular: continue, promote, PIP or end employment), strengths, training needs, development plan and comments.
- **After submitting:** the employee is notified and acknowledges it (**My evaluations**). A recommendation to regularize notifies HR.
- **Who:** HR (evaluations.manage) sees everyone; supervisors see their team; nobody evaluates themselves.

## Medical examinations (medical.php)

Pre-employment, annual physical examination, drug test, fit-to-work and X-ray.
- **Fields:** exam date, clinic, result, findings, next due date and the result document.
- **Sensitive data:** only medical.manage (HR) can open records. Findings are **encrypted**, and every view is audited.
- **Alerts:** examinations due within 30 days appear on the dashboard.
- **Employees:** see their own records (**My medical records**).

Database for these modules: `database/13_talent_payroll.sql` (also applied automatically).

## HR Reports (hr_reports.php)

Sidebar → **HR Reports**: All reports, then one entry per category. Each person sees only the categories and reports their access allows.
**Management and HR Head see every report** through the read-only permission `reports.all`. It opens the reports only; it does not let anyone approve leave, edit records or open medical files.
- **Every report:** filters (period, date, month or year, department, employment type, status), totals, **Export CSV** and **Print / PDF**. Every view and export is recorded in the audit log.

| Category | Reports | Who |
| --- | --- | --- |
| Employee | Master employee list · Active employees · Separated employees · New hires · Employee movement · Department headcount (by employment type and sex) · Employment type | employees.view |
| Attendance | Daily attendance · Monthly attendance · Late · Absence · Undertime · Overtime (rendered vs approved) · Missing logs · Attendance exceptions (flagged punches) · Daily Time Record (DTR) | reports.view / attendance.manage |
| Leave | Leave balance · Leave utilization · Leave history · Pending leave | leave.manage / leave.admin |
| Payroll | Payroll register · Payslips · Salary summary · Overtime summary · Allowance summary · Deduction summary · Government contributions (SSS, PhilHealth, Pag-IBIG EE / ER per month) | payroll.manage / payroll.approve |
| Recruitment | Vacancies · Applicant pipeline · Hiring time · Hiring source · Applicant status · Cost per hire | recruitment.manage / recruitment.approve |
| Performance | Evaluation status · Performance summary · Training needs · KPI results | evaluations.manage / performance.manage |
| Compliance | Expiring documents · Expired documents · Contract expiry · Medical examination status (medical.manage only; findings never shown) · Training certification · Employee requirement completion | documents.manage / employees.view |
| Monitoring | Cash advance monitoring (balance, liquidation due, aging) · Employee tracking (status now, last punch, site, device) · Senior tagging | loans / attendance / employees |

**How the reports get their data:**
- **Attendance** reports use the same computation as the Time log, so the numbers always agree.
- **Payroll** summaries count released (finalized) payrolls only. Government numbers are masked; the full numbers stay on the Government IDs page.
- **Employee tracking** shows work-site names, never raw GPS coordinates.
- **Senior tagging:** senior citizen at 60 (RA 9994); optional retirement at 60 with 5 years of service, compulsory at 65 (RA 7641). The tags also show on the employee's profile.
- **Cost per hire:** record costs on each requisition (Recruitment → requisition → **Recruitment costs**: advertising, agency, assessment, medical, travel, referral, other).
- **Requirement completion:** set up in **Employees → 201 requirements** (requirements.php).
  - The **requirement list** starts with common Philippine 201-file items: PSA birth certificate, NBI / police / barangay clearances, SSS, PhilHealth, Pag-IBIG, TIN, BIR 2316, medical and others. Items with a validity expire and must be renewed.
  - Each employee's **checklist** marks items submitted, verified or rejected, with a scanned copy.
  - Employees see theirs in **My records → My 201 requirements**.

**Security:**
- **Filters:** every value is checked against a whitelist or strict format.
- **Date ranges:** at most 92 days for attendance and one year otherwise.
- **Queries:** parameterized and limited to the user's companies.
- **Access:** each report checks its own permission.
- **CSV:** exports cannot start spreadsheet formulas.

Database: `database/14_reports.sql` (recruitment costs; also applied automatically).

## Automation (daily tasks)

Date-driven reminders and status changes run **once a day** automatically, on the first page visit of the day. For reliability, also schedule them in **Windows Task Scheduler**:
- **When:** daily, e.g. 6:00 AM.
- **Program:** `C:\xampp\php\php.exe`
- **Arguments:** `C:\xampp\htdocs\hris-php\tools\daily_tasks.php`

The script runs from the command line only; the tools folder is blocked from the web. Every alert has a dedupe key, so running it twice never sends anything twice.

| Task | When | Who is notified |
| --- | --- | --- |
| Contract expiry (independent contractors labelled) | 90, 60, 30, 15, 7 days before, on the end date, expired; status → Expiring (≤ 30 days) → Expired | HR, supervisor, department head |
| Employee documents and government IDs | 90, 60, 30, 15 days before, on expiry, expired | HR, the employee |
| 201 requirements expiring | 30, 15, 7 days before, on expiry; status → Expiring / Expired | Employee, HR, supervisor, department head |
| Missing required 201 requirements | Weekly (Mondays) | Employee, HR |
| Evaluations (probationary 3rd / 5th month, quarterly) | Created automatically; 30, 15, 7 days before, due date, weekly when overdue | Evaluator (supervisor), HR |
| Regularization | Applied on the approved effective date | (employee notified at approval) |
| Salary adjustments | Applied on the effective date | Employee |
| Job offers | 3 days, 1 day, due date; past due → Expired | HR |
| Interviews | The day before | Interviewer (else HR) |

## Probationary monitoring and evaluations (evaluations.php)

**Monitoring dashboard columns:** employee, evaluation, date hired, probationary end date, evaluation due date, days remaining, supervisor, rating, recommendation, status. The statuses are Upcoming, Pending, Submitted, Reviewed, Approved and Overdue.

**Evaluation form:** a 1–5 score per criterion, with remarks. The overall rating is the weighted average.
- **Probationary (3rd and 5th month):** Attendance, Work quality, Productivity, Work attitude, Teamwork, Professionalism, Customer service, Job knowledge, Initiative, Dependability.
- **Quarterly (regular employees, Q1–Q4):** Attendance, Productivity, Quality, Customer service, Teamwork, Initiative, Work attitude, Professionalism, Leadership, Compliance, KPI achievement. The employee's KPI score is shown next to KPI achievement.
- **Also on the form:** recommendation, strengths, training needs, development plan, comments.

**Workflow:**
- **3rd month and quarterly:** the evaluator submits → the employee acknowledges (Reviewed) → HR approves.
- **5th month / regularization:** Supervisor → Department head → HR → Management (Approvals inbox).
  - Any step can return it to the evaluator with remarks.
  - On final approval the decision is applied on the **effective date** (default: the day after the probation ends).
  - **Regularize:** employment type becomes Regular, and a "Regularized" entry is added to job history.
  - **Extend:** recorded as a status change, only where lawful and agreed.
  - **End employment:** HR is asked to open a Non-regularization separation; due process applies.
  - The employee is notified of the evaluation completed, the decision and the effective date, and acknowledges.
- **Rules:** nobody evaluates themselves, and the person who submitted cannot give the final approval.

## Employee job history (employee_profile.php → Job history)

**Current assignment:** date hired, position, department, branch, employment type, salary (only for users who manage compensation) and supervisor.

**Timeline** (newest first, filter by type), for example:
`2026-09-01 → Hired · Kitchen`, `2027-02-01 → Regularized`, `2026-10-14 → Salary adjusted from ₱15,000.00 to ₱16,500.00`.

Each entry shows the effective date, the before → after values, the reason, who recorded it, and any supporting document. Entries are recorded automatically:

| Event | Movement |
| --- | --- |
| Registration | Hired |
| Position change in the employee record | Promotion / demotion (by salary grade) or transfer |
| Department, branch, supervisor or work location change | Transfer |
| Employment type or status change | Status change (Probationary → Regular = Regularized) |
| Approved 5th-month evaluation | Regularized |
| Approved salary adjustment | Salary adjustment |
| Contract renewal | Contract renewal |
| Completed separation | Separated |

## Requirement matrix (requirements.php)

- **Required or optional:** each requirement is marked one or the other.
- **By position:** a requirement can be limited to positions (e.g. Food Handler Health Card for kitchen positions only). With no position ticked, it applies to every employee.
- **Checklist:** each employee's checklist shows only the requirements for their position. Completion counts the required items; an expiring item still counts as complete but is flagged.
- **Dashboard:** Complete, Incomplete, With expiring items, With expired items.

## Payroll additions

- **Holiday / rest-day premium** (`HOLIDAY`): on regular hours worked on a regular holiday, special day, rest day or their combinations, paid at (multiplier − 1) × hourly rate. The basic monthly pay already covers the 100%, and multipliers come from the pay rules (200%, 130%, 260%, …).
- **Night differential** (`NIGHT_DIFF`): on regular hours inside the policy night window (default 22:00–06:00), at 10% × the day's rate. Overtime keeps its own premium and night differential.
- **Attendance lock:** submitting a payroll locks the time records of its cut-off, so corrections and manual logs are refused. Returning or cancelling the run unlocks them.
- **More exceptions:**
  - negative leave balance;
  - excessive overtime (over 40 approved hours in a cut-off);
  - leave not yet approved;
  - possible duplicate employee (same TIN / SSS, or same name and birth date — this one blocks approval);
  - approved salary change not yet applied;
  - unusual change in net pay (over 30%);
  - manual adjustments.

Database: `database/15_automation_history.sql` (also applied automatically).

## Pre-deployment check (tools/preflight.php)

Run on the server before testing with real data and again before going live:
`C:\xampp\php\php.exe C:\xampp\htdocs\hris-php\tools\preflight.php`

It checks the following, and prints PASS / WARN / FAIL with what to fix (exit code 1 while anything FAILs):
- **PHP:** version and extensions.
- **Configuration:** DEBUG, account recovery, database user and password.
- **Files:** keys present (back them up), storage protection, leftover install files.
- **Accounts:** default or test passwords; Administrator and approver roles.
- **Master data:** employees without a salary rate, supervisor or bank account; departments without a head; duplicate employees; the year's holidays; work locations.
- **Automation:** whether the daily tasks are scheduled.

It reads only and changes nothing; command line only. The full readiness assessment and recommendations are in `docs/SYSTEM_STATUS_AND_DEPLOYMENT.md`.

## Recruitment workflow (recruitment.php, offer.php)

**Job requisition**
- **Fields:** auto-numbered; requesting department, position, vacancies, reason (new position, replacement, additional manpower, seasonal), employment type, proposed salary range, work location, schedule, required start date, job description (the approved JD of the position), minimum and preferred qualifications, **required documents**.
- **Approval:** Department head → HR → Management → Budget (Finance), through the approval engine. Each approver can approve, return for revision or reject, with remarks. When HR prepared the requisition, the HR step is recorded as HR's endorsement.
  - Department heads see the requisitions waiting for them in **Approvals** and can open them, even without recruitment rights.
- **After approval:** **Post vacancy** (text ready to copy to job portals) → applicants.

**Applicant tracking**
- **Applicant record:** number, contact, address, résumé (checked by content, served only after a permission check), source (website, Facebook, job portal, referral, walk-in), applied position, the 16 statuses of the requirements, status history.
- **Applicant profile:** birth date, sex, civil status, education, employment history, skills, certifications / licenses, character references.
- **Communication history:** calls, e-mails, SMS, messages, meetings and letters, in and out. Invitations, reschedules, no-shows, offers and the applicant's answers are logged automatically.

**Interview management**
- **Scheduling:** type (initial, technical, assessment, final, panel), date and time, online / face to face, place or link, interviewer (notified, and reminded the day before by the daily tasks).
- **Questions:** a default set per type, editable when scheduling.
- **Invitation:** a ready-made message with **Copy**, **Open in e-mail** and **Open in SMS**, plus **Mark as sent**.
- **Rescheduling:** with a reason; the count is kept.
- **Evaluation form:** a 1–5 score and a note per question. The rating is their average, with a recommendation / next step (proceed, hold, reject) and comments.
- **Automatic applicant status:** for interview / assessment / final interview when scheduled; interviewed, passed or failed assessment, or disqualified after the result. Two no-shows withdraw the application.

**Job offer**
- **Terms:** position, department, employment type, basic salary, allowances, benefits, work schedule, start date, probationary period (0–6 months), conditions of employment, validity date.
- **Approval:** HR → Management. Then **Send offer** creates a **secure one-time acceptance link**, shown to HR once; send it by e-mail or SMS.
- **Applicant side (offer.php):** the applicant opens the link (no account needed), reads the offer letter, types their full name, **draws a signature** and accepts, or declines with a reason. HR is notified, the application status changes, and the signature is stored privately.
- **Link security:**
  - 32 random bytes, of which only the SHA-256 hash is stored;
  - valid only while the offer is sent and not expired, and cleared when answered (a used link shows "no longer valid");
  - the page is rate limited, CSRF-protected, never cached or framed, and sends no Referer;
  - any bad link gets the same generic message.
- **Other paths:** a printable **offer letter** (print / save as PDF) with signature lines. Offers answered on paper can still be recorded by HR. Offer expiry reminders and automatic expiry run in the daily tasks.
- **Hire:** creates the employee, the starting salary and the onboarding checklist, and records **Hired** in the job history.

Database: `database/16_recruitment.sql` (also applied automatically).

## Attendance exceptions (attendance_exceptions.php) — geofencing and supervisor approval

Sidebar → **Time & Attendance → Attendance exceptions** (HR: everyone; supervisors: their team). Employees: **My records → My attendance exceptions**, and a banner on their dashboard when an explanation is requested.

**Detected automatically** every day (and when the page opens) from the time records of finished days:

| Type | When |
| --- | --- |
| Location / verification (geofencing) | Clock-in or clock-out outside the approved work location, GPS disabled / no location, poor GPS accuracy, face not matched or not detected (the punch is flagged) |
| Missing time log | No time-out (incomplete record) |
| Late / Undertime | Late or undertime minutes against the schedule |
| Absence | Absent or half day on a working day without approved leave |
| Unapproved overtime | Overtime rendered beyond the approved hours (over 30 min) |
| Schedule discrepancy | Punches on a rest day or on a day without a schedule |

**Geofencing exception workflow (section 18):**
1. The employee is asked at once to explain.
2. The supervisor reviews: endorse, or recommend rejecting.
3. **HR approves or rejects.** Approved → the punch counts. Rejected → the punch is marked rejected and no longer counts in the hours, and the day is recomputed.

**Supervisor actions (section 20):**
- **Approve** (accept / excuse) and **Reject** (with a reason).
- **Request explanation:** the employee is notified and answers on the page.
- **Correct time / Add manual log:** choose the punch and the correct time, and give a reason.
- **Escalate to HR:** HR decides.

**Audit trail of every manual adjustment:** each correction writes a `time_corrections` row (original time, revised time, reason, requested by, approved by, date/time) plus an audit-log entry, and shows on the exception page. Payroll-locked days cannot be corrected. Nobody acts on their own exceptions.

Database: `database/17_attendance_exceptions.sql` (also applied automatically).

## Shift scheduling additions (schedules.php)

- **Drag-and-drop roster** (Roster tab):
  - Drag a shift, **Rest** or **Clear** from the palette onto a day, or drag one day onto another to copy it.
  - Each drop is saved at once and the cell redraws.
  - **Keyboard:** focus a chip or day, press **C** to pick it, then focus a day and press **V**.
  - **Checks:** each drop is checked like a form (schedules.manage, CSRF token, employee and shift of the company, date within about a year, rate limit). It is audited, and days locked by payroll are refused.
- **Copy previous schedule:** under the roster, copy the week shown (all employees or the selected department) to the next 1–8 weeks. Days already scheduled are kept unless you tick *overwrite*.
- **Schedule templates** (Schedule templates tab):
  - A named weekly pattern: a shift or rest day per weekday, or *leave unchanged*.
  - **Apply** it to chosen employees for a date range (at most one year).
- **Already in place:** shift master (start / end, AM out / PM in break, grace period, overtime minimum, flexible shifts), bulk scheduling (Assign schedule tab), shift swapping and shift / schedule change requests with supervisor approval (Schedule & time requests).
- **Recompute:** days in the past are recomputed after any change.

Database: `database/18_scheduling.sql` (also applied automatically).

## Employee document repository (documents.php)

Sidebar → **Employees → Document repository** (HR and Management), the **Documents** tab of each master file, and **My documents** for employees (an employee sees only their own repository, without restricted categories, and cannot upload or change it).

- **Categories:** Personal Documents, Government IDs, Employment Documents, Contracts, Medical Records, Clearances, Training Certificates, Licenses, Performance Evaluations, Disciplinary Records, Company Issuances, Payroll Documents, Separation Documents.
- **Document interface:** upload (PDF / JPG / PNG, up to 10 MB, checked by content), view, download, **replace**, and the **version history** (every version kept and viewable). Each version shows the date uploaded and by whom, the issue and expiration dates, and who verified it and when (verify / reject with remarks; an HR officer cannot verify their own documents). HR can delete a document with a reason (soft delete, kept for the audit trail).
- **Automated alerts:** documents expiring in 90, 60, 30 and 15 days, and expired, to HR and the employee (daily tasks). The overview counts documents for verification, expiring and expired.
- **Security — enforced for every file, everywhere** (private_file.php):

  | Category level | Who may open |
  | --- | --- |
  | Employee | The employee, HR, Management |
  | HR | The employee and HR |
  | Management | HR and Management |
  | Restricted (e.g. medical, disciplinary) | HR document managers and the Administrator only |

  Module files keep their own rules: training certificates (training managers), face enrollment photos (face enrollment), salary-adjustment and disciplinary attachments (their modules). Files are never cached by the browser (`no-store`).
- **Audit trail:** every upload, view, download, replacement, verification and deletion, with user, time and IP, shown on the document page.

Database: `database/19_documents.sql` (categories; also applied automatically).

- **Replace:** a replacement becomes the next version and keeps the previous issued and expiry dates unless new ones are entered (a renewal), so expiry alerts never stop by accident.

## E-mail and password policy

**E-mail (SMTP).** The HRIS can send e-mail through your company mailbox (PHPMailer 6.9.3, included unmodified in `includes/vendor/phpmailer`, folder blocked from the web).
- **It is OFF until configured:** in `includes/config.php` set `MAIL_ENABLED` to `true` and fill in:
  - `SMTP_HOST` — e.g. `smtp.office365.com` (Microsoft 365) or `smtp.gmail.com` (Google Workspace, with an app password);
  - `SMTP_PORT` and `SMTP_SECURE` — 587 + `tls`, or 465 + `ssl`;
  - `SMTP_USER` / `SMTP_PASS`, `MAIL_FROM`, `MAIL_FROM_NAME`;
  - `APP_URL` — the HRIS address people use, shown in e-mails.
- **Test it:** `C:\xampp\php\php.exe C:\xampp\htdocs\hris-php\tools\test_mail.php you@yourcompany.com`.
- **Security:**
  - encryption is required (except for a relay on the same computer);
  - addresses are validated and headers are built by PHPMailer (no header injection);
  - every send is logged in `email_log` (sent / failed / skipped, never the message body);
  - e-mails never contain passwords or sign-in tokens.

**Password policy** (settings in `config.php`):

| Setting | Default | Effect |
| --- | --- | --- |
| `PASSWORD_MAX_AGE_DAYS` | 30 | When a password is this old, the user gets a reminder — **in-app and by e-mail** (when e-mail is configured) |
| `PASSWORD_REMIND_EVERY_DAYS` | 7 | The reminder repeats until the password is changed |
| `PASSWORD_FORCE_CHANGE` | false | When true, a password older than MAX_AGE + GRACE days must be changed at sign-in before any other page opens |
| `PASSWORD_GRACE_DAYS` | 7 | Grace period for the forced change |

- **Passwords set by someone else:** independent of age, a password set by HR or an administrator (new account, reset) must be changed by the employee at the next sign-in.
- **Status:** Settings → Password shows how old the password is.
- **Delivery:** reminders are sent by the daily tasks (`tools/daily_tasks.php`).

Note: NIST SP 800-63B advises against *forced* periodic changes (they lead to predictable passwords). That is why forcing is off by default while reminders are on; strong passwords and two-factor sign-in protect better.

Database: `database/19_password_policy_email.sql` (also applied automatically).

## Organization chart and approvers (org_chart.php)

Sidebar → **Job descriptions → Organization chart** (everyone who can view employees) and **Approvers** (org.manage).

| Tab | Shows |
| --- | --- |
| Reporting line | The organizational chart by **immediate supervisor**, filterable by department; each card shows photo, name, position, department and team size. Employees without a supervisor and circular reporting lines are listed for HR |
| Departments | The **department hierarchy** (parent departments, sections) with the **department head** and headcount |
| Positions | The **position hierarchy** ("reports to") with the people in each position |
| Approvers | Who approves what in each company: the immediate supervisor and department head (from the records), plus the designated **HR approver**, **payroll approver** and **final management approver** |

**Designated approvers:**
- **Effect on chains:** when set, the matching role step of every approval chain (leave, overtime, salary adjustments, requisitions, job offers, regularization, separations…) is assigned to that person instead of to everyone holding the role.
- **Payroll:** only the designated payroll approver (or the Administrator) can approve or return payroll runs.
- **Who can be chosen:** only an active user of the company with the matching role (HR Head / Finance / Management) or the Administrator. The choice is checked on the server and audited.
- **Waiting requests:** keep their current approver.
- **HR's own filings:** when the designated HR approver files a request, their filing is recorded as HR's endorsement. This never applies to the final management step, or to requests about themselves.
- **Not set:** everyone holding the role decides, as before.

The org chart prints (Print button). Edit reporting lines in each employee's record, departments and heads in Departments, and "reports to" in Job descriptions → Positions.

Database: `database/20_org_approvers.sql` (also applied automatically).

## Careers page and applicant portal (careers.php, portal.php)

**Public careers page** — `https://<your server>/hris-php/careers.php` (link it from your website / Facebook page; Recruitment has a *Public careers page* button).
- **Shows:** every **posted** requisition with its posting text, qualifications and documents to prepare.
- **Applicants enter:** name, e-mail, mobile, address, source (website, Facebook, job portal, referral) and a PDF résumé, and must give **Data Privacy Act (RA 10173) consent**.
- **Result:** an application (status *New*) with a reference number. HR is notified, and the applicant gets a confirmation e-mail when e-mail is configured.
- **Protection:**
  - rate limits per network;
  - CSRF token, plus a hidden field and a signed time check that stop bots;
  - the résumé checked to be a real PDF;
  - duplicate applications refused;
  - never cached or framed.
- **Returning applicants:** a public form never changes an existing applicant's details (the new résumé is kept with the new application).

**Applicant requirements portal (pre-employment onboarding):**
1. On the application page, **Send the requirements link** creates a secure link valid **30 days**. It is e-mailed when e-mail is configured; otherwise it is shown once to copy. A new link replaces the old one.
2. The applicant opens it (no account), sees the requirements of the position (required / optional), and uploads each one (PDF / JPG / PNG, 5 MB, checked by content).
3. HR is notified, and **verifies** or **rejects with a reason** (the applicant sees the reason and uploads again). Verified items are locked.
4. **On hire**, the uploads move to the employee's **201 file** and **requirement checklist**, and the link stops working.

**Link security:** 32 random bytes; only the SHA-256 hash is stored; expiry, revocation and last-opened time are kept; no Referer, never cached. Applicant files are stored outside the web folder and opened only by recruitment staff (audited).

**E-mail to applicants** (when e-mail is configured): application confirmation, interview invitation (*Send by e-mail*), job offer link (sent automatically), requirements link, re-upload request. Each is logged in the communication history.

Database: `database/21_applicant_portal.sql` (also applied automatically).

## Layout and colour theme (Settings)

Each user chooses, in **Settings**, how the HRIS looks; the choice is **saved to their profile** and follows them to every device.

- **Layout:**
  - **Sidebar:** vertical menu on the left (default).
  - **Top Tabs:** horizontal menu on top. Each module opens as a dropdown. Whatever does not fit on one row moves into a **More** menu, laid out in columns, which adjusts when the window is resized. Phones and small tablets (under 1025 px) always use the slide-in menu.
- **Color Theme:** Navy Blue, Royal Purple, Forest Green, Sunset Orange, Crimson Red, Slate Dark, Ocean Teal, Rose Pink. It colours the menu, buttons, links and highlights, in light and dark mode. It applies at once and replaces the earlier per-browser accent colour.
- **Unchanged per-browser options:** light / dark / system theme, light sidebar, density and text size.
- **Saving:** the choice is saved instantly (with the page's CSRF token, so a forged request is refused) and applied on the server, with no flash of the wrong colours.

Database: `database/22_ui_preferences.sql` (also applied automatically).

## Live map (live_map.php)

Sidebar → **Monitoring & reports → Live map**. HR (attendance.manage) sees everyone; supervisors see their own team; others cannot open it.

- **Work sites:** each site's **zone** (its geofence circle) and an optional **project route** (red line). Enter the route in **Organization → Work locations → Project route**, one `latitude, longitude` per line, in order (at most 500 points).
- **Employees:** shown at the place of their **latest clock punch** of the day, coloured by status:
  - **Checked in** — green; **Late** — amber (first time-in was late); **On break** — blue (AM out, PM in not yet); **Checked out** — grey;
  - a **red ring** when that punch was outside the site or flagged (see Attendance exceptions);
  - kiosk punches are shown at the kiosk's site.
- **Counts:** checked in, late, on break, checked out, outside site, not in yet / absent, off today (leave, rest day, holiday).
- **Also:** a list of the people on the map, and filters by department, site and date (up to 31 days back).
- **Refresh:** today's map updates every minute while the tab is open.

**Privacy:**
- The HRIS records a location **only when someone clocks in or out** — there is no continuous tracking, and the map does not add any.
- Every view of the page is written to the audit log.
- The data sent to the browser holds only what the map needs (no selfies), and names are inserted as text, never as HTML.

**Map technology:**
- **Library:** Leaflet 1.9.4, bundled in `assets/vendor/leaflet` (BSD licence; checked against the npm registry integrity hash).
- **Tiles:** map images come from OpenStreetMap (© OpenStreetMap contributors). Only this page may load them; every other page keeps the strict image policy.
- **Heavy use:** the public OSM tile server suits light use. For heavy use, set a tile provider in `includes/map_lib.php` (`MAP_TILE_URL` and `MAP_TILE_HOST`).

Database: `database/23_live_map.sql` (also applied automatically).

## Two-factor sign-in (authenticator app)

**Policy — set by the System Administrator** in **Administration → Company → Two-factor sign-in** (audited):

| Setting | At sign-in |
| --- | --- |
| **Off** | No code is asked, even from people who set it up; their set-ups are kept and work again when it is turned back on |
| **Optional** (default) | Users without two-factor get a pop-up: *Protect your account with two-factor sign-in?* **Yes** opens the set-up (QR code); **No, not now** returns to the page and asks again after 30 days. People who set it up enter their code. |
| **Required for selected access levels** | The ticked access levels must set it up before using the system (the description below) |

`database/28_two_factor_policy.sql` adds the setting (Optional) and the answer column.


**Required** for Administrator, HR Head, Finance and Management (`TWO_FACTOR_REQUIRED_ROLES` in `includes/config.php`); **optional** for everyone else (Settings → Two-factor sign-in).

**Setting it up (about two minutes):**
1. Install Google Authenticator or Microsoft Authenticator on the phone.
2. In **Settings → Two-factor sign-in → Set up**, scan the QR code (or type the key).
3. Enter the 6-digit code.
4. Save the **10 recovery codes**, which are shown once — print them or keep them away from the phone.

People in a required role are taken to this page after their password and cannot open anything else until it is done.

**Signing in:** Employee ID + password, then the 6-digit code from the app (`login_2fa.php`). A recovery code can be used instead; each works once.

**Lost phone:** an Administrator (or HR for the accounts they manage) opens the employee → Account → **Reset two-factor (lost phone)**. The employee sets it up again after their next password sign-in.

**Security details:**
- Standard TOTP (RFC 6238, verified against the RFC's test vectors): 6 digits, 30 seconds, ±30 seconds allowed for clock drift.
- The 160-bit secret is stored **encrypted** (AES-256-GCM with `storage/.data_key`).
- Each code is accepted **once** (replay blocked).
- Recovery codes are stored only as password hashes.
- **Limits:** 5 wrong codes start the sign-in over; the code step must follow the password within 5 minutes; attempts are rate limited per IP.
- Every enable, disable, reset, failure and success is in the audit log.
- `tools/preflight.php` lists required accounts that have not set it up.
- QR code drawn in the browser with qrcode-generator 1.4.4 (MIT, bundled in `assets/vendor/qrcode`, verified against the npm registry hash) — the secret never leaves the HRIS.

Database: `database/24_two_factor.sql` (also applied automatically).

## Clock-in load test (tools/load_test_clockin.php)

Confirms the morning rush: **every clock-in answered in under 2 seconds** when all staff clock in within 15 minutes.

**Run it on a TEST COPY of the HRIS** (same server, a copy of the database) — never on the live system:

```
C:\xampp\php\php.exe C:\xampp\htdocs\hris-php\tools\load_test_clockin.php --url=http://localhost/hris-php --employees=150 --window=15 --confirm-test-copy
```

Set `--employees` to your real headcount. Optional: `--target=2`, `--company=ID`, `--insecure` (self-signed HTTPS on a test server), `--keep`.

**What it does:**
1. Creates test employees `LT-…` with staff logins and enrolled face templates.
2. Signs each in over HTTP.
3. During the window, sends **real clock-in requests** to `attendance_punch.php` — selfie (44 KB, 640×480), GPS and face descriptor, exactly like a phone — with arrivals peaking mid-window like a real rush.
4. Prints the average, 95th-percentile and slowest time, errors, peak concurrency and **PASS / FAIL**, and writes a CSV with every punch (`tools/load_test_results_<run>.csv`).
5. **Deletes everything it created**, even after an error. Dependent records are found through the database's foreign keys; audit-log entries are kept, with the test user detached.

Enter the three times in the *Load test* sheet of the HRIS_Clock-in_Load_Test workbook. A FAIL usually means the server needs more PHP worker processes (Apache `ThreadsPerChild`), a faster disk for the selfies, or more memory for MariaDB — fix it, then run again.

### Two-factor troubleshooting — "every code is refused"

The sign-in and set-up screens now say **why** a code was refused: already used, the clocks differ (by minutes or hours), or an old app entry. On the server, run:

```
C:\xampp\php\php.exe C:\xampp\htdocs\hris-php\tools\twofa_check.php EMP-2026-0101 123456
```

(Use the account's Employee ID and the code the app shows right now.) It reports the server time, whether the saved secret can be read, and whether the code matches at another time.

| It says | Fix |
| --- | --- |
| Clocks differ by **hours** | The server PC's **time zone** is wrong (often a hand-set clock): Windows → Settings → Time & language → Date & time → time zone **(UTC+08:00)** and **Set time automatically** ON. No reset needed. |
| Clocks differ by **minutes** | Turn on automatic date & time on the phone and on the server PC. No reset needed. |
| Does not match at any time | The app entry is from an older set-up. Delete the old "HRIS" entries in the app, reset, and set up again. |
| Secret cannot be decrypted | `storage/.data_key` was replaced (reinstall): restore it from the key backup, or reset. |

**Full report** (send it to IT / support if the cause is not clear):

```
C:\xampp\php\php.exe C:\xampp\htdocs\hris-php\tools\twofa_check.php EMP-2026-0101 --diagnose
```

It shows the PHP build and a self-test of the code calculation, the server clock, sign-in lockouts, the two-factor state, the session settings, and the **codes the server accepts right now** — compare them with the app.

**Emergency access** — sign in with the password only for 24 hours while the cause is fixed (audited; ends as soon as two-factor is set up again):

```
C:\xampp\php\php.exe C:\xampp\htdocs\hris-php\tools\twofa_check.php EMP-2026-0101 --reset --grace=24
```

**Locked out** (no working code, no recovery codes):

```
C:\xampp\php\php.exe C:\xampp\htdocs\hris-php\tools\twofa_check.php EMP-2026-0101 --reset
```

This turns two-factor off for that account (audited). Sign in with the password, then set it up again — scan the new QR code after deleting old entries.

## Face liveness — anti-photo check at clock-in

For employees with a face template, every clock-in — on their phone (Time clock) and at the **kiosk** — includes a short **live challenge chosen by the server**: **blink** ("close your eyes for a moment, then open them") or **turn** ("turn your head slowly to one side, then back").

**How it works:**
- **On the device:** it follows the face (68 landmarks) for up to 7 seconds and measures the eye ratio and the head-turn ratio (nose offset ÷ distance between the eyes).
  - A printed photo or a phone screen cannot blink.
  - Tilting or rotating a flat picture shrinks every distance in proportion, so the head-turn ratio does not change — it fails.
- **On the server:** it re-checks the measurements with its own rules, never trusting a "passed" flag from the device. It also checks that the challenge is for this employee (and this kiosk), unexpired (2 minutes) and used once:
  - personal clock-in: challenge kept in the session;
  - kiosk: HMAC-signed challenge, with single use recorded in `liveness_used`.
- **Evidence:** one frame from the moment of the action is saved with the punch, beside the selfie. HR opens it from the attendance exception ("liveness frame"), with the same access rule as the selfie.

**`LIVENESS_MODE` in includes/config.php:**

| Mode | Unconfirmed punch |
| --- | --- |
| `flag` (default) | Saved, **flagged** "liveness not confirmed" → Attendance exceptions (employee explanation → supervisor → HR) |
| `block` | Refused; the person repeats the challenge (Retake) |
| `off` | No challenge |

**Recommendation:** run `flag` during the field test, check that real people pass at every entrance and on the phones in use, then decide on `block`. Thresholds are constants in `includes/liveness_lib.php` (`LIVENESS_BLINK_RATIO`, `LIVENESS_TURN_MIN`) if calibration is needed.

**Limits:**
- This stops photos and screens held up to the camera. It cannot fully stop someone who modifies the page itself or plays a video of the employee performing the action.
- The evidence frame, the selfie and HR review are the safeguard for those cases.
- Employees without a face template are not challenged (their selfie is reviewed by HR as before).

Database: `database/25_liveness.sql` (also applied automatically).

## Fresh start — remove all employees (tools/reset_employees.php)

Use this once before go-live to remove the test employees and start registering the real ones. It **keeps** every Administrator account (so you can still sign in), anyone named with `--keep`, and the whole setup: company, departments, positions, job descriptions, shifts, holidays, leave types, pay rules, requirement list, work locations, kiosks and settings.

It **removes** all other employees and everything linked to them, found through the database's foreign keys: accounts, attendance and selfies, schedules, leave, overtime, payroll lines, salary history, loans, evaluations, documents, face enrollments, cases, property, separations, notifications… plus their uploaded files. The audit log is kept, with the people detached.

```
C:\xampp\php\php.exe C:\xampp\htdocs\hris-php\tools\reset_employees.php
```
**Dry run:** shows exactly what would be removed; nothing changes.

```
C:\xampp\php\php.exe C:\xampp\htdocs\hris-php\tools\reset_employees.php --execute
```
**Real run:** backs up the database to `storage\backups\hris-before-reset-<date>.sql` first, then removes.

**Options:**
- `--keep=EMP-2026-0107,EMP-2026-0108` — also keep these employees.
- `--include-recruitment` — also remove requisitions, applicants, interviews and offers.
- `--include-payroll` — also remove payroll periods and runs.

**Safety:**
- It refuses to run if no Administrator would remain.
- Everything happens in one database transaction (all or nothing).
- Files are deleted only from inside `storage\`.

**To undo:** `C:\xampp\mysql\bin\mysql.exe -u root -p hris < storage\backups\hris-before-reset-<date>.sql`. Then move the backup off the server: it contains personal data.

## Desktop kiosk with a webcam (tools/start_kiosk.bat)

A desktop PC with a webcam and a monitor at the entrance works as the attendance kiosk. Employees walk up, look at the camera, follow the liveness prompt, and their next punch is recorded — no sign-in.

1. **Camera:** browsers allow it only on **HTTPS or localhost**. If XAMPP runs **on this same PC**, `http://localhost/hris-php/kiosk.php` works as is. Otherwise use the server's `https://` address and edit `KIOSK_URL` in the .bat file.
2. **Register the PC:** in Edge (normal window), sign in as HR → **Time & Attendance → Kiosk devices** → register this PC, and click **Allow** for the camera. The page opens the kiosk.
3. **Enroll faces:** **Face recognition → Enroll faces** for each employee (the kiosk recognises enrolled faces only).
4. **Run full screen:** double-click `tools\start_kiosk.bat`. It opens the kiosk full screen in Microsoft Edge (exit with Alt+F4) and keeps the screen from sleeping.
5. **Start automatically:** press Win+R → `shell:startup` → put a shortcut to `start_kiosk.bat` in that folder.

Tips: mount the webcam at face height, with light falling **on** the faces (not a window behind them), at 50–80 cm.

## Government contributions and payslips (gov_rates.php, payslips)

**Government contribution rates** — Compensation & Benefits → *Government contribution rates* (Finance: payroll.approve; HR: payroll.manage). Every change is audited.

| Agency | Rule (2026 schedule, seeded from the Finance/HR review sheet) | Source |
| --- | --- | --- |
| SSS | Employee 5%, employer 10% of the **Monthly Salary Credit**, + EC ₱10 below ₱15,000 MSC / ₱30 at or above. MSC ₱5,000–₱35,000 in ₱500 brackets (max employee ₱1,750/month) | RA 11199; SSS 2026 schedule |
| PhilHealth | 2.5% employee + 2.5% employer of the monthly basic, floor ₱10,000, ceiling ₱100,000 | RA 11223 |
| Pag-IBIG | Employee 2% (1% at ₱1,500 or less), employer 2%, Maximum Fund Salary ₱10,000 (max employee ₱200/month) | RA 9679; HDMF Circular 460 |

**Maintaining the rates:**
- **New schedule:** when an agency issues new rates, add a schedule with its effective date. Payroll uses the schedule in effect on each pay date.
- **Locked schedules:** schedules already used by an approved or released payroll cannot be edited or deleted.
- **Calculator:** shows monthly, semi-monthly and weekly amounts for any pay. Use it to review before the first payroll.

**Payroll settings (same page):**
- **Monthly equivalent of a daily rate:** default **26 days** (6-day week; 21.75 for a 5-day week). Daily-paid workers' contributions use daily rate × this.
- **Weekly / semi-monthly payrolls:** *split* the month's contribution over its pay periods (default) — the month ÷ the number of paydays in that month (4 or 5 for weekly), the last one taking the rounding remainder, so the month always totals exactly — or deduct the *whole month on the last pay period*.
- **Employment types that carry contributions:** Independent contractor is off by default. Independent contractors with a salary rate are now included in payroll, without contributions.

**Pay basis** (employee → Salary Rate → *Pay basis*):
- **Monthly-paid:** fixed salary per period — semi-monthly ½, weekly 12/52 of the month.
- **Daily-paid:** basic pay = **days worked × daily rate** (half day 0.5), plus:
  - paid leave days;
  - unworked regular holidays (100% of the daily rate when present or on paid leave the working day before).
- Approved salary adjustments keep the person's pay basis.

**Payslip format (company payslip):**
- **Layout:** logo, company name, pay period, DRAFT until released.
- **Header:** Name / Area / Designation / Days worked, and Daily net rate / Daily base (8 hrs) / Daily OT (1 hr) / CA balance.
- **EARNINGS:** Basic pay, De minimis, Overtime, Holiday pay, SP HO pay, OT HP pay, RD OT pay, Night diff pay, Paid leave, Adjustment (+/−).
- **DEDUCTIONS:** Late, Undertime, SSS, PHIC, HDMF contribution, Withholding tax, HDMF loan, SSS loan, Cash advance, Other deductions.
- **Footer:** net pay bar, mode of payment, signature and date lines, copy label.
- **Extra rows:** absences, taxable allowances and similar appear only when not zero; the totals always equal the saved net pay.

**Where it appears:**
- One payslip: Payroll → employee (HR; the computation details with employer shares stay below).
- **Print payslips** for a whole run: two per row, *Personal*, *Company* or *both* copies, A4 landscape.
- The employee's **My payslips**, with "I received this payslip".

Database: `database/26_gov_contributions_payslip.sql` (also applied automatically).

## Company logo and branding

**Default logo:** Tuguegarao Memorial Park (`assets/brand/`):
- `logo.png` — the logo, trimmed;
- `logo-round.png` — the whole logo fitted inside a circle, for the sign-in page;
- `favicon.png` — the tree, for the browser tab.

To use another logo, upload it in **Administration → Company**; it replaces the default everywhere automatically. Without an upload, the default logo is used.

**Where the logo appears:**
- **Sign-in and two-factor pages:** round, centred at the top of the form, above the company name.
- **Every printed page:** an automatic **print letterhead** (logo, company name, address, contact) appears at the top **only on paper** — reports, time log, DTR, schedules, job descriptions, evaluations, cases, property forms, loans, separations, org chart and so on.
- **Documents with their own header carry the logo in it** (no second letterhead): tardiness memo, Certificate of Employment, final pay statement, job offer letter (HR and the applicant's page), payslips.
- **Public pages:** careers page, requirements portal, job offer.
- **Kiosk:** the default logo when the company has not uploaded one.

`brand_logo.php?c=ID` serves the company logo publicly (logos are not confidential): only JPEG / PNG / WebP image files from inside `storage/` are served; anything else falls back to the default logo.

## Payroll + FaceBio edition, pay frequency, weekly and 15-day payrolls

**Edition** — Administration → Company → **System modules** (Administrator only):
- **Payroll + FaceBio:** face enrollment and clock-in (kiosk / phone, liveness), schedules, time log / DTR, attendance exceptions, memos, live map, leave and overtime, approvals, salary rates, government contributions, loans, salary adjustments, benefits, payroll, payslips, reports, and the setup pages.
- **Full HRIS:** everything.

Modules outside the edition are hidden from the menu and their pages answer "This module is turned off"; their data and code stay. The system is the **Full HRIS** by default (after a new install and after upgrading); Payroll + FaceBio is chosen by the Super Admin only. In this edition, employees land on the Time clock after signing in.

**HR Dashboard** — the Payroll card lists each pay schedule in use (weekly, 15-day, monthly): employees on it, the current period and pay date, and the payroll status (linked to the run). A **Face biometrics** card shows faces enrolled out of active employees, punches today, flagged punches and liveness failures in the last 7 days, and registered kiosks. In Payroll + FaceBio, cards, quick actions and alerts of turned-off modules are hidden. The Team dashboard and My portal needed no change.

**Pay frequency per employee** — Salary rate → *Pay frequency*: weekly, semi-monthly (15-day cut-off) or monthly. Each payroll run includes only the employees of its period's frequency; the message after *Generate payroll* says how many are paid in another payroll. Approved salary adjustments keep the frequency and the pay basis.

**Pay periods** — Payroll → Pay periods → *Create a month of periods*:
- **Weekly:** start day (default Thursday) and pay date N days after the cut-off (default 3). Weeks continue from the last weekly period.
- **Semi-monthly:** 1–15 and 16–end of month (offset 0).

Weekly and 15-day periods may overlap in dates; only periods of the same frequency may not.

**Demo data** — `tools/seed_payroll_demo.php --confirm [--month=YYYY-MM]` creates seven DEMO- employees (four weekly daily-paid including an independent contractor, three 15-day monthly-paid including a cash advance), a month of attendance, and the month's weekly and 15-day payrolls, computed. The demo login password is printed. Run again to replace; remove with `tools/reset_employees.php --execute`.

The **Payroll + FaceBio — Setup, Testing and Update Guide** (shared document) has the install steps, the module flow, a test script with expected results and the list of updates.

## Access levels (User accounts → Access levels) and positions on the employee form

**Default access levels:**

| Level | Can use |
| --- | --- |
| Super Admin (Owner) | Every module in **every company**; adds users and chooses each person's **viewable companies** (account → Viewable companies); resets any password; manages access levels |
| HR Supervisor | All HR modules for the assigned company, **including 201 files**, user accounts |
| HR Staff (Coordinator) | **DTR** (attendance summary & DTR, daily logs) and **adding new users** (Employee / Staff level only); no 201 files |
| Finance | **Payroll** (view and approve runs, payslips, contribution rates); no 201 files |
| Employee / Staff | **Biometrics**: face clock-in and own attendance history |
| Management, IT / Admin, Supervisor | As before |

**Access levels tab** (Super Admin only):
- **Levels:** create, rename and delete access levels. Custom levels can be deleted when nobody has them; built-in levels are changed by unticking.
- **The checklist:** every module with its sub-modules — e.g. *Payroll → Prepare payroll / View and approve payroll*, *Employees and 201 files → 201 files: documents, government IDs, requirements*. The ticks are the permissions every page checks, so an unticked sub-module is **closed**, not only hidden.
- **Changes apply at once,** also to people already signed in. Defaults are applied only when a level or a new permission is first created; the Owner's choices are never re-added.
- **Super Admin (Owner)** always has everything, so the Owner can never be locked out.

**Positions on the employee form** — Register / edit employee → Position → **+ Add / manage** (positions permission):
- **Add a position:** it is selected at once.
- **Rename** a position.
- **Delete or deactivate:** **delete** one nobody uses; a position in use is **deactivated** instead.
- **Restore** a deactivated position.

Reports-to, salary grade and level stay in Job descriptions → Positions.

Database: `database/29_access_levels.sql` (also applied automatically).

## Upgrading from the October 7, 2026 version

This package contains everything of the October 7 version (company logo, print letterhead, printing fix, payslip format, government contribution rates, daily-paid and weekly payroll) plus every later update. Upgrading an October 7 installation — tested on a database built exactly as October 7 left it:

1. **Back up first:** the database (`mysqldump -u root hris > before-update.sql`), `storage\.data_key`, `storage\.face_key` and `includes\config.php`.
2. **Copy files:** copy all files over the project. Releases do not contain `includes\config.php` or `storage\`, so yours are kept.
3. **Run SQL:** in phpMyAdmin, run `database\27_payroll_facebio_edition.sql`, `28_two_factor_policy.sql` and `29_access_levels.sql`, in that order. Files `01`–`26` were part of earlier installs; all files from `03` on are safe to run again.
4. **Reload:** press **Ctrl+F5**, then sign in as the Super Admin.

If step 3 is forgotten, the system still upgrades itself on the first page: new columns and tables, the HR Staff (Coordinator) level, the new Finance (payroll only) and Employee / Staff (biometrics only) definitions. It stays the **Full HRIS** (every October 7 module) with **Optional** two-factor; running files 27–29 does not change that.

**After upgrading, review two things:**
- **Access levels:** User accounts → **Access levels** → tick back any module your employees should keep (e.g. *My records* or *File my own leave* for Employee / Staff).
- **System modules:** Administration → Company → **System modules** stays **Full HRIS**; choose Payroll + FaceBio there only if you want the focused edition. Also check **Two-factor sign-in**.

**New installation:** import `database\01` … `29` in number order (both `19_` files, in name order), then open `setup.php`.

## Who's online (Administration → Who's online)

For the **Super Admin (Owner)** and **HR Supervisor** (sub-module *Who's online* in Access levels; the Owner can give it to other levels).

**What it shows:**
- **For each signed-in person:** name, Employee ID, **department**, position, access level; **Online** (active in the last 5 minutes) or **Idle**; the **page they are on**; last activity; signed-in time and duration; **device** (browser, system, phone) and IP address.
- **Tiles:** people online now, idle, signed in today, sessions ended by an administrator; people per department.
- **Today's sign-ins:** who signed in and how each session ended — *signed out*, *timed out*, *ended by an administrator*, *account disabled*. Each session is listed, so two devices at once are visible.
- **Refresh:** every 30 seconds while the page is open and the viewer is active, so it never keeps an idle session alive.

**End session:** signs the person out on their **next click**, with the message "An administrator ended your session". It follows the same rules as managing that account (HR cannot end the Super Admin's session) and is recorded in the audit log.

**Scope:** the Super Admin sees everyone; others see the users of the companies they may view.

Database: `database/30_user_sessions.sql` (also applied automatically). Ended sessions are kept 90 days.

## Account menu (top bar, every user)

Click your **picture / initial** at the top right (like a social-media account menu).

**The panel:**
- **Profile card:** photo or initial, name, access level and department (→ My profile); the companies you can view, with their logo; *See all companies* for the Super Admin.
- **Settings & privacy ›** — Settings (appearance, layout, colour theme), My profile, Change password, Two-factor sign-in, **Where you're signed in**, Notifications.
- **Help & support ›** — About the HRIS, Keyboard shortcuts, Contact HR (when the HR service desk is on), Report a problem.
- **Report a problem** (**Ctrl+B** anywhere) — a short form. The page you are on is attached (page name only). It goes to Administration → **Problem reports** (Super Admin and IT / Admin, sub-module *Problem reports*), who are notified; the reporter is notified when it is resolved. At most 10 reports an hour per person.
- **Display & accessibility ›** — Dark mode (off / on / automatic), Compact mode, Text size, Layout (sidebar / top tabs), Colour theme. These are the same settings as Settings.
- **Log out.**

**Also in the top bar:**
- **Apps** (⋮⋮⋮, **Ctrl+K**) — every module your access level may open, with search (Enter opens the first match).
- **Bell** — your notifications.
- **Checklist icon** — items waiting for your approval.

**Where you're signed in** (Settings): your open sessions with device, address and times. Sign out of one other device, or of **all other devices**; that device then sees "You signed out of this device from another device".

**For everyone:**
- It shows only what the person's access level and the edition allow.
- On phones the panels open full width under the top bar.
- Esc closes; Tab moves through the items.
- Works in the sidebar and top-tabs layouts and in dark mode.

Database: `database/31_problem_reports.sql` (also applied automatically).

Strict face recognition: `database/32_face_strict.sql` (adds `face_templates.samples`; also applied automatically).

## Charts (all graphs)

Every chart follows one standard, `assets/chart-defaults.js`, loaded automatically right after Chart.js on any page that draws charts (current and future ones):

- **Large, readable text:** 14 px for axes, legend, tooltips and titles; **16 px** when the person chose *Text size: Large* (account menu → Display & accessibility); 13 px on narrow phones so labels do not collide.
- **Responsive:** charts fill their box and redraw when the window changes or a phone rotates.
  - **Box:** 260–380 px tall depending on the screen.
  - **Placement:** side by side only when each gets at least 300 px, otherwise stacked full width (phones).
- **Live:** changing text size, dark mode or colour theme updates every chart at once, without reloading.

To add a chart: load `assets/vendor/chart.umd.min.js` in the page's scripts and create it with `new Chart(...)` — the standard applies by itself.

## Face enrollment (enroll.php): when the camera cannot start

Browsers allow the camera only on **https://** pages (or on the server PC itself, `http://localhost`). When the enrollment page is opened with an **http://** address:

- **Clear message:** the page now says so in plain words, instead of a developer message.
- **Open the secure page:** a button goes to the https:// address — `APP_URL` from `includes/config.php` when it is https://, otherwise the same address with https://. Set `APP_URL` (e.g. `https://58.69.200.6:8443/hris-php`) so the button also gets the port right.

**Use photo files instead** (always available, also after a camera error or with no webcam):

- **Choose one photo per pose,** or select all five at once; they fill the poses in order. On a phone, the file chooser offers the phone's own camera, which works even on an http:// page.
- **Same checks as the camera:** lighting and sharpness, per photo. JPG / PNG / WebP up to 15 MB, at least 360 px on each side; photos are converted to JPEG (rotation from the phone is kept).
- **Switch anytime:** *Use the camera instead* / *Use photo files instead* under the photo button.
- **Recorded:** the enrollment's audit entry shows **"Photo files (no live camera)"** (or "camera + photo files"), so HR can tell how the face was enrolled. Face service processing is unchanged.

## Security

- **Self-service:** every self-service page shows only the signed-in employee's own records. Restricted document categories (salary adjustment papers, biometric photos) are never served to the employee, even for their own record.
- **Uploads and signatures:** uploads and signatures are validated by content.
- **Rate limits:** ticket and request filing is rate-limited.

## Security

| Threat | Protection |
| --- | --- |
| SQL injection | Request data goes into SQL only through prepared statements (`db_rows`, `db_row`, `db_value`, `db_exec` in includes/db.php, or `bind_param`). Numbers placed in SQL text are cast with `(int)` first. Run `php tools/sql_audit.php` after changes; it must print "OK" |
| Cross-site scripting (XSS) | All output passes through `e()` (htmlspecialchars); scripts build text with `textContent` / `esc()`. Content-Security-Policy allows scripts only from this site |
| Cross-site request forgery | Every form and JSON call carries a CSRF token. Sign-out is POST-only. The kiosk API needs its own header and a SameSite=Strict cookie |
| Password guessing | **5 wrong passwords for one Employee ID lock only that account** for 15 minutes (counted since its last successful sign-in; other accounts on the same computer keep working). An administrator can **Unlock now** on the account. Safety net: 30 failed sign-ins from one computer across many accounts block that computer for 15 minutes. Passwords are stored as bcrypt hashes. Timing does not reveal whether an Employee ID exists |
| Session theft | HttpOnly + SameSite cookie, strict mode, new session id at sign-in, 30-minute idle timeout, 8-hour maximum, and a session used from another browser is ended |
| Clickjacking, sniffing | X-Frame-Options, frame-ancestors, X-Content-Type-Options, Referrer-Policy, Permissions-Policy (camera / location only on this site), HSTS on https |
| Access control | Every page checks the permission of the access level and the company; employees see only their own records, supervisors only their team |
| Files | Uploads are checked by content (real JPEG / PNG / PDF) and size, renamed, and stored in storage/ (blocked from the web). Files are served only through private_file.php after a permission check |
| Abuse of endpoints | Rate limits on the kiosk (90 / minute), punches (10 / minute) and face tests (120 / minute) |
| Sensitive data | Face templates, government ID numbers and bank account numbers are encrypted (AES-256-GCM); keys in storage/.face_key and storage/.data_key |
| Error pages | An unexpected error shows a plain page with a reference code; the details go only to the PHP error log (shown on screen only while DEBUG is true) |
| Information leaks | `.htaccess` blocks directory listing, hidden files, .sql / .log / .md / backup files, includes/, database/, storage/, tools/. install.php answers only on the server computer once the database is complete. CSV exports cannot contain spreadsheet formulas |
| Audit trail | Sign-ins, failed sign-ins, punches, approvals, schedule changes, exports and every change to employee data are in `audit_logs` |

**Before going live** (in `includes/config.php`):
- set `DEBUG` to **false** (otherwise error details are shown);
- set `ACCOUNT_RECOVERY` to **false**;
- give MySQL a password and a database user with access only to the `hris` database;
- use **https** (needed for cameras on other computers);
- back up `storage/.face_key` and `storage/.data_key`.

## Employee master file

Open an employee from the list. The header shows the photo, age, status, hire date, mobile and supervisor. The tabs are:

| Tab | Contents | Who can change it |
| --- | --- | --- |
| Overview | Personal information (Employee ID, full and preferred name, birth date, age, sex, civil status, nationality, addresses, contact number, email), emergency contact, employment, IDs and payroll account (masked), job history, login account, compensation | employees.update |
| Family & dependents | Spouse, children, parents and others, with birth dates, contact numbers, **Dependent** and **Emergency contact** flags | employees.update |
| Government IDs | TIN, SSS, PhilHealth, Pag-IBIG and other IDs with scans | documents.manage |
| Banking | Bank, account name, account number, status (active / pending / closed), payroll account | compensation.manage (others see masked numbers) |
| Photos | Profile picture (dashboard, kiosk, team pages) and ID picture | employees.update |

**Encryption:** government ID numbers and bank account numbers are stored **encrypted** (AES-256-GCM, `includes/crypto.php`). The key is `DATA_ENCRYPTION_KEY` in config.php, otherwise `storage/.data_key` (created automatically). Numbers saved before this version are still read and are encrypted the next time they are saved.

**My Profile** shows employees their own master file (read-only, numbers masked).

> **Back up `storage/.face_key` and `storage/.data_key`.** Without them, face templates (everyone must re-enroll)
> and the encrypted ID and bank numbers cannot be read.

**Database:** run `database/06_master_file_schedules.sql` once (phpMyAdmin → SQL). It adds `shifts.break_start` / `break_end` (AM out / PM in) and a DEFAULT 8–5 shift. The app also adds the two columns by itself if they are missing.

## Layout, menu and appearance

- **Sidebar:** modules are grouped in dropdowns (Time & Attendance, Face recognition, Leave, Overtime, Employees,
  Administration, My account). Each person sees only the groups their access level allows.
  Open groups are remembered; the arrow button collapses the sidebar to icons.
- **Screen sizes:** at 1024 px or narrower, the sidebar becomes a slide-out menu (☰ button).
  Wide tables scroll inside their own box, so the page never scrolls sideways.
- **Appearance** (*My account → Settings & appearance*): Light / Dark / System mode, accent color,
  dark or light sidebar, density and text size. The choice is saved in that browser.
  The sun/moon button in the top bar switches between light and dark.
  The styles are in `assets/theme.css`.

## Front-end stack: Tailwind CSS v4, DataTables 3, modern CSS

Everything is vendored in `assets/` — no CDN, works offline on XAMPP.

**DataTables 3.1.3** (`assets/vendor/dataTables.min.js` + `dataTables.dataTables.min.css`, MIT):
- **Setup:** dependency-free; jQuery has been removed from the app, so every page loads about 87 KB less JavaScript.
- **Usage:** any `<table class="data" data-datatable>` becomes searchable, sortable and paged (assets/ui.js). The options are data attributes: `data-order='[[1,"desc"]]'`, `data-page-length="25"`, and `<th class="no-sort">`.
- **Styling:** it uses DataTables 3's CSS variables (`--dt-*`, in theme.css). Tables follow the accent color and switch to dark with the app (`html[data-theme="dark"]`).
- **Upgrading:** replace the two files in assets/vendor. If you write DataTables code yourself, note the v3 changes. Callbacks get a `DataTable.Dom` object instead of jQuery, `columns().search()` searches the selected columns together, and the `.cache()` methods were removed.

**Tailwind CSS v4.3.3**, with CSS-first configuration in `assets/src/tailwind.css` (there is no tailwind.config.js):
- **Theme tokens:** `@theme inline` maps the app's tokens to utilities. `bg-accent`, `text-ink`, `text-ink-soft`, `bg-surface`, `border-line`, `text-ok / text-warn / text-bad`, `rounded-card` and `shadow-card` follow the appearance settings, including the accent color and dark mode, without a rebuild.
- **Dark variant:** `@custom-variant dark` ties `dark:` to the app's theme switch.
- **Utilities:** `glass` (frosted surface), `lift` (hover lift) and `cq` (container-query container).
- **Rebuilding:** run `npm install` once in the project folder, then `npm run build:css` (or `npm run watch:css` while editing). Node.js is only needed for this build step, not to run the app.

**Modern CSS (2026)**, all progressive: browsers without a feature keep the normal behaviour.

| Feature | Where |
| --- | --- |
| Cross-document view transitions (`@view-transition`) | Page changes cross-fade; sidebar and top bar stay still |
| Scroll-driven animation (`animation-timeline: scroll()`) | The top bar gains a shadow as the page scrolls |
| Container queries (`container: panel`) | Panels adapt to their own width (e.g. optional columns hide in narrow panels) |
| `@starting-style` | Messages, notes and kiosk panels fade in when they appear |
| `::details-content` + `interpolate-size` | Expanding sections animate their height |
| `field-sizing: content` | Text areas grow with their text |
| `text-wrap: balance / pretty` | Even headings, no single word on the last line |
| `accent-color`, `color-scheme`, `color-mix()` | Brand-colored native controls; correct dark scrollbars and date pickers |
| `prefers-reduced-motion` | All motion is switched off for people who ask for it |

## HR modules

### Company (company.php)
CRUD on `companies` with a logo (JPG/PNG, max 2 MB, content checked) and the company's **HR policy**
(`hr_policies`): rest days, regular hours per day, overtime minimum and daily/weekly/monthly limits,
prior approval, late-filing days, night-differential window, days from which leave needs final approval,
and hours after which an approval counts as overdue. A new company gets the default policy, PH pay rules
and leave types. A company with employees is deactivated instead of deleted.

### Government IDs (employee_ids.php?employee=ID)
TIN, SSS, PhilHealth, Pag-IBIG, UMID, passport, driver's license, PRC and other IDs, with a format check
per type. Front and back scans (JPG, PNG or PDF) are stored as `employee_documents` (category *Government IDs*)
and linked through `employee_government_id_documents`. Numbers are masked in the list.

### Contracts (contracts.php)
Status flow **draft → for approval → approved → for signature → signed → active → terminated**;
*signed* needs the uploaded contract. Contracts ending within 30 days show as expiring, then expired.
**Renew** creates a new draft linked by `renewed_from_id` and logs an `employee_movements` row.
Overlapping contracts are refused; probation is at most 6 months.

### Trainings (trainings.php)
Records (with certificate upload and expiry computed from the course's validity), the course catalog
(mandatory flag, validity in months), and a compliance view: due in 14 days, certificates expiring
within 60 days, and mandatory training not completed.

### Overtime (overtime.php)
Employee request: date, start, end (an earlier end means past midnight), hours (shown live), reason,
work performed, supporting document.
Checks: minimum minutes, at most 16 hours, no overlap, not on a day of approved leave, not before hire date,
up to 31 days ahead, late filing only within the policy's days (HR can file late for anyone).

Approval: **immediate supervisor → department head → HR/Payroll**. Steps with nobody to approve
(no supervisor login, the approver is the requester, already approved by the same person) are skipped
and the reason is shown in the trail. HR can approve fewer hours than requested.

Automatic calculation (`overtime_computations`), using the day type of the date the overtime starts:

| Day | First 8 h | Beyond 8 h |
| --- | --- | --- |
| Ordinary working day (OT) | — | 125% |
| Rest day | 130% | 169% |
| Special non-working day | 130% | 169% |
| Special day on a rest day | 150% | 195% |
| Regular holiday | 200% | 260% |
| Regular holiday on a rest day | 260% | 338% |
| Double holiday | 300% | 390% |
| Double holiday on a rest day | 390% | 507% |
| Night differential (22:00–06:00) | +10% of the hourly rate | |

Rates come from `pay_rules` per company, so you can change them there. The estimated amount uses the
employee's salary rate on that date; final pay is computed in payroll.

**Alerts** tab: excessive OT (over the policy limits), unapproved OT (attendance past schedule with no approved OT),
OT without prior authorization (filed after it started), missing approval (overdue or date passed).

### Leave (leave.php, leave_admin.php)
**Leave types** (Leave setup → Leave types): PH defaults — Vacation, Sick, Emergency, Service Incentive (5 days after 1 year),
Maternity (105 days), Paternity (7), Solo Parent (7), Special Leave for Women (60), VAWC (10), Company-specific.
Each type sets credits per year (yearly, monthly, or per occurrence), max days per filing, when an attachment
is required, minimum service, gender, convertible, carry-over limit.

**Credits** come from `leave_ledger`, one row per movement:

| Shown as | From |
| --- | --- |
| Beginning | `beginning` entries (posted by HR) |
| Earned | `earned` entries (Grant yearly credits; monthly types are prorated and topped up) |
| Used | `used` entries posted when a leave is fully approved, minus `reversal` when HR cancels it |
| Adjustment | `adjustment` entries (+/−, reason required) |
| Pending / Approved | days in pending / approved applications |
| Ending | sum of all ledger entries |
| Available | ending − pending |

**Application**: leave type, dates, days (rest days and holidays inside the range are not counted and are listed),
half day, reason, attachment; the form shows the remaining balance and any problem while you type.
Automatic validation: insufficient balance, overlapping leave, rest day / holiday only, blackout period
(sick, emergency and statutory leave are allowed), required attachment, max days per filing, minimum service, gender.

Workflow: **employee → immediate supervisor → HR → final approval** (final only from the policy's number of days,
5 by default). Balance is checked again when approving.

**Holidays** tab: national, company or branch/department holidays. *Add PH holidays for a year* fills in
fixed and Easter-based dates (Holy Week, last Monday of August). Check them against the year's
proclamation and add Eid'l Fitr, Eid'l Adha and Chinese New Year by hand.

### How the new tables relate (database/05_hr_modules.sql)

```
companies 1──1 hr_policies
companies 1──n leave_types 1──n leave_applications 1──n leave_application_days
                         └──n leave_ledger n──1 leave_applications (used / reversal)
companies 1──n leave_blackout_periods n──1 org_units
companies 1──n holidays (company_id NULL = national) n──1 org_units
employees 1──n overtime_requests 1──1 overtime_computations n──1 holidays, Employee_Compensation
employees 1──n employee_government_ids 1──n employee_government_id_documents n──1 employee_documents
employees 1──n employment_contracts (renewed_from_id → employment_contracts)
trainings 1──n employee_trainings n──1 employee_documents (certificate)
approval_workflows 1──n approval_workflow_steps 1──1 approval_step_rules (min days for "final")
approval_requests (overtime_requests | leave_applications) 1──n approval_actions n──1 users
```

## Icons (includes/icons.php)

Every button and button-style link gets an icon automatically, chosen from its label
(Save → save, Delete → trash, Approve → check, Reject → x, Edit → pencil, Add/New → plus, Sign out → log-out, …).
The sidebar has one icon per module. Icons are inline SVG, so they work without internet.

* New buttons need no extra code: give them a clear label. To pick an icon yourself, put `<?= icon('name') ?>`
  inside the button (names are in `ICON_PATHS`); to have none, add `data-no-icon` to the button.
* To change which label gets which icon, edit the rules in `button_icon_for()`.
* If JavaScript changes a button's text, change `.btn__label` inside it, not the button itself, or the icon is lost.

## Cannot sign in? (account_check.php)

Open **http://localhost/hris/account_check.php** on the computer running XAMPP (the login page also
links to it there). For every account it shows the problem and lets you fix it:

| Problem shown | Cause |
| --- | --- |
| Password saved as plain text | The account was typed into phpMyAdmin. Passwords must be stored with `password_hash`, so set it again on this page |
| Not linked to an employee | `users.employee_id` is empty, so no Employee ID can sign in |
| No role | No row in `user_roles`, so pages say Access denied. Tick **Make administrator** |
| Locked out | 5 wrong passwords for this account in 15 minutes (only this account). Wait 15 minutes, or an administrator opens the account → Unlock now |

Do not add accounts in phpMyAdmin: use setup.php (first account) or this page.
The page refuses other computers, and turns off when `ACCOUNT_RECOVERY` is `false` in `includes/config.php`.
Set it to `false` on a live server.

## Database check (install.php)

Every page first checks that the required tables exist. If any are missing, or the database cannot
be reached, you are sent to **install.php**, which shows what is wrong:

| What install.php shows | What to do |
| --- | --- |
| Only **User accounts and permissions** missing | Click **Create account tables**. It runs `database/03_account_tables.sql` (users, roles, permissions, role_permissions, user_roles, audit_logs — same definitions as your schema). Existing data is not touched. Then setup.php opens |
| Other tables missing | Import `database/01_hris_schema_mysql.sql` into an empty database |
| Cannot connect / Unknown database | Start MySQL in XAMPP, create the database, check `includes/config.php` |

You can also run `database/03_account_tables.sql` yourself in phpMyAdmin; it is safe to run more than once.

## Setup with XAMPP (Windows)

1. Install XAMPP, open the **XAMPP Control Panel**, and start **Apache** and **MySQL**.
2. Rename this folder to `hris` and copy it to `C:\xampp\htdocs\hris`.
3. Open http://localhost/phpmyadmin
   - Click **New**, name the database `hris`, collation `utf8mb4_unicode_ci`, click **Create**.
   - Select `hris` → **Import** → choose `database/01_hris_schema_mysql.sql` → **Import**.
   - **Import** again → `database/02_sample_data.sql` (3 sample employees).
4. Copy `includes/config.example.php` to `includes/config.php` (new installation only — updates never include this file).
   XAMPP's default (user `root`, empty password) is already set. The `storage/` folder is created by the system on first use.
5. Open **http://localhost/hris**. The first time, it opens **setup.php**: enter your **Employee ID**,
   email and a password (8+ characters). Use an existing number (e.g. `EMP-2026-0101`) to link
   that employee, or a new one (e.g. `ADM-0001`) plus your name to create your employee record.
   This creates the administrator account and signs you in.
6. On the dashboard, click **Enroll** next to Maria Santos, allow the camera, take the 5 angles
   and click **Save enrollment**. Back on the dashboard, Maria shows **Processing**.

To edit in VS Code: File → Open Folder → `C:\xampp\htdocs\hris`.
Edit files there and refresh the browser; no Live Server needed (Apache serves PHP).

## Check what was saved

In phpMyAdmin → `hris` → **SQL** tab:

```sql
SELECT id, employee_id, title, file_path, file_size, status, created_at
FROM employee_documents
WHERE deleted_at IS NULL
ORDER BY id DESC;

SELECT auditable_type, auditable_id, event, reason, created_at
FROM audit_logs ORDER BY id DESC;
```

Expected after one save: 5 document rows (`Face enrollment: Front` … `Chin down`, status `for_verification`),
1 audit row, and 5 photos (more with extra rounds) in `htdocs\hris\storage\face-enrollments\101\<date_time>\`.
The page then shows **Current enrollment: Photos saved (date), processing**.

## Troubleshooting

| What you see | Fix |
| --- | --- |
| Red "Database error: Access denied" | Wrong user/password in `includes/config.php` |
| "Too many failed attempts" | Wait 15 minutes, or delete the rows with `event = 'login_failed'` from `audit_logs` |
| "Employee ID or password is incorrect" with the right password | Your account is not linked to an employee: run the `UPDATE users SET employee_id …` above |
| "This account is disabled" | The employee is inactive, separated or deleted, or `users.is_active = 0` |
| Forgot the admin password | In phpMyAdmin, delete your row from `user_roles` and `users`, then open setup.php again |
| "Access denied" page | Your user has no role: add a row to `user_roles` (role + company) and sign in again |
| "Database error: Unknown database 'hris'" | Create the `hris` database (step 3) |
| "Table 'hris.employees' doesn't exist" | Import `01_hris_schema_mysql.sql` |
| Employee list empty, no error | Import `02_sample_data.sql` |
| "Session expired. Reload the page." | Reload; the page token is tied to your PHP session |
| "Upload too large" | In `C:\xampp\php\php.ini` set `upload_max_filesize = 8M`, `post_max_size = 40M`, restart Apache |
| "Cannot create folder" | The `storage` folder must be writable by Apache |
| Camera blocked | Use `http://localhost/...`. Another device by IP address needs HTTPS |
| Other server error | `C:\xampp\apache\logs\error.log` |

## Security notes before going live

- Set `DEBUG` to `false` in `includes/config.php` (hides database details from users).
- Add a login check at the top of `enroll.php` and `save_enrollment.php` (only HR should enroll).
- The `.htaccess` files block `includes/`, `storage/` and `database/` on Apache. On other servers
  (Nginx, `php -S`) move `storage/` outside the web folder and update `STORAGE_PATH`.
- Every query uses prepared statements (`bind_param`), so input cannot inject SQL.

## Official business (OB) — Time & Attendance → Official business (OB) (Dec 22, 2026)

For employees out on official business: they time in (Time In – AM) and time out (Time Out – PM) but cannot punch
Time Out – AM and Time In – PM. Without those the day is a "Half day" or "Incomplete" and payroll deducts the afternoon.

- **Who:** permission `attendance.ob` — HR Supervisor and Finance (HR Accounting) by default. The Super Admin can give it
  to other access levels in Users → Access levels. Nobody can file or cancel an OB on their own time record.
- **File OB:** choose one or more employees and a date or range (up to 31 days, today or earlier), the times (each
  employee's scheduled lunch, or typed times), the reason, destination, OB slip / travel order no., who authorized it,
  and a justification (at least 15 characters). **Preview** shows every day before and after; **Apply** saves only
  the days that passed. If the form changes after the preview, it must be previewed again.
- **The kiosk asks for punches in order**, so an OB employee's return punch is often saved as "Time Out – AM". When that
  punch is after the OB Time In – PM, it is counted as Time Out – PM (the original stays, voided).
- **Filed in advance** (the same day, after the employee timed in): the kiosk then asks for Time Out – PM.
- **Safety:** existing punches are kept unless "Replace existing" is ticked (replaced punches are voided, not deleted).
  Approved or payroll-locked days are refused. Each punch is an approved row in time_corrections (original, revised,
  reason, filed by), plus an audit-trail entry, and the employee gets a notification. Open attendance exceptions that
  the OB resolves (missing log, half day, undertime) are marked corrected.
- **OB records:** list by date, employee and status, with each OB's details, the day's punches and the corrections.
  **Cancel** (with a reason) voids the OB's punches, brings back the punches it replaced, and reopens the exceptions it closed.
- OB punches show "Official business" in Attendance records and the time log instead of "No GPS".
- New tables (additive): `official_business`, `official_business_punches` (database/33_official_business.sql; also
  created automatically).
