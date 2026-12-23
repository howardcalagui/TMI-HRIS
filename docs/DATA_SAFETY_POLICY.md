# HRIS Data Safety Policy — rules for every update

> **PRIMARY DIRECTIVE: SYSTEM ENHANCEMENT MUST NEVER COMPROMISE EXISTING HRIS DATA. DATA PRESERVATION, SYSTEM
> STABILITY, SECURITY, AND BUSINESS CONTINUITY SHALL ALWAYS TAKE PRIORITY OVER THE IMPLEMENTATION OF NEW FEATURES.**
>
> Adopted December 21, 2026 by Tuguegarao Memorial Inc. It applies to every update of this HRIS, whoever makes it
> (staff, contractor or AI assistant). When a feature conflicts with these rules, the feature waits.

## 1. Rules for anyone changing the system

| # | Rule | In practice |
| --- | --- | --- |
| 1 | **Additive database changes only** | New tables and columns are added (`CREATE TABLE IF NOT EXISTS`, `ADD COLUMN IF NOT EXISTS`, nullable or with a default). Columns are only widened, never narrowed. No `DROP`, `TRUNCATE`, `RENAME`, or `DELETE` without `WHERE` in an update. An unused column or table stays in place. |
| 2 | **Nothing is deleted to make a feature work** | Records are switched off or archived (`is_active = 0`, `deleted_at`, status), never removed by an update. Data clean-ups are separate, approved, backed-up tasks — never part of a release. |
| 3 | **Re-runnable updates** | Every migration can run twice with the same result. Automatic schema checks in the code only add what is missing. |
| 4 | **`includes/config.php` and the `storage/` folder are never changed by an update** | A release does not contain `includes/config.php` or any part of the `storage/` folder (uploads, photos, encryption keys `storage/.face_key` / `storage/.data_key`, snapshots, its `.htaccess`). Copying a release over the old folder therefore cannot replace your settings or files. New settings get a built-in default (`includes/config_defaults.php`), so no update needs a change in `config.php`; a value you set there always wins. A new installation copies `includes/config.example.php` to `includes/config.php`. An update also never writes into your existing `storage/` folder, where the registered face photos and templates are kept: only daily use (new registrations, punches, uploads) writes there. If a key file is missing while encrypted data exists, the system refuses to make a new key and asks for your backup copy. *(TMI instructions, Dec 21, 2026 — apply to all updates.)* |
| 5 | **Existing behaviour stays unless HR approves the change** | A new feature does not change how attendance, payroll, leave or face check-in behave today unless that change is the purpose of the update and is announced. Risky features start switched off or in "flag" mode. |
| 6 | **Security is never weakened** | No feature removes a check (sign-in, permissions, CSRF, encryption, audit log). |
| 7 | **Every update can be rolled back** | Keep the previous release folder and the backup taken just before the update. |
| 8 | **Tested before release** | Syntax check, SQL safety check (`tools/sql_audit.php`), release scan (`tools/update_guard.php --scan`) and a browser test of the changed pages on a copy — never first on production. |
| 9 | **Recorded** | Each release lists what changed, which database files were added, and anything HR must do. |

## 2. Update procedure (production)

1. **Back up** — run `tools\backup_hris.bat` (database + uploaded files) and confirm it ended with `OK`. Make sure the two key files `storage\.face_key` and `storage\.data_key` are in their offline copies.
2. **Pre-update check** — `C:\xampp\php\php.exe C:\xampp\htdocs\hris-php\tools\update_guard.php --before --backup-dir=D:\HRIS-Backups`
   It must end with **GO**. It refuses when no backup newer than 24 hours exists, the key files are missing, or the database cannot be read; it saves a snapshot (tables, columns, record counts, key fingerprints) in `tools/update-snapshots/` — nothing is written into `storage/`.
3. **Copy the new files** over the old folder. The release has no `includes/config.php` and no `storage/` folder, so yours stay exactly as they are.
4. **Open the HRIS once** as the Super Admin (missing tables and columns are added automatically; the new `database/NN_*.sql` files may also be imported in phpMyAdmin — all are re-runnable).
5. **Post-update check** — `…\tools\update_guard.php --after`
   It must end with **PASS**: no table or column missing, no record count lower than before (except short-lived tables such as sessions and sign-in attempts), key files unchanged.
6. **If anything fails** — put the previous folder back and restore the database backup from step 1; report the output of `--after`.

## 3. What the tools check

| Tool | When | Stops the update when |
| --- | --- | --- |
| `tools/backup_hris.bat` | nightly + before each update | the database dump is missing or tiny |
| `tools/update_guard.php --before` | before copying files | no recent backup, keys missing, database unreadable |
| `tools/update_guard.php --after` | after the update | a table/column is gone, records were lost, a key file changed |
| `tools/update_guard.php --scan` | before a release is packaged | a migration or code drops, truncates, renames or mass-deletes data |
| `tools/sql_audit.php` | before a release is packaged | SQL is built from unchecked input |
| `tools/preflight.php` | after installing | the server is not set up safely |
