# Working on this HRIS — read first

**PRIMARY DIRECTIVE: SYSTEM ENHANCEMENT MUST NEVER COMPROMISE EXISTING HRIS DATA. DATA PRESERVATION, SYSTEM STABILITY,
SECURITY, AND BUSINESS CONTINUITY SHALL ALWAYS TAKE PRIORITY OVER THE IMPLEMENTATION OF NEW FEATURES.**
(Tuguegarao Memorial Inc., December 21, 2026 — full rules: `docs/DATA_SAFETY_POLICY.md`.)

This system is in production. For every change, whoever makes it (developer or AI assistant):

1. **Database changes are additive only**: `CREATE TABLE IF NOT EXISTS`, `ADD COLUMN IF NOT EXISTS` (nullable or with a
   default), widen a column but never narrow it. Never `DROP` a table or column, `TRUNCATE`, `RENAME`, or run `DELETE` /
   `UPDATE` without `WHERE` in a release. New migrations go in a new `database/NN_name.sql` that can run twice safely.
2. **No feature deletes or rewrites existing records.** Switch off or archive (`is_active`, `deleted_at`, status).
3. **Updates never touch `includes/config.php` or the `storage/` folder** (TMI instruction, Dec 21, 2026 — all updates):
   - the release zip contains **no `includes/config.php`** and **no `storage/` folder at all** (no keys, `.htaccess`,
     `.gitkeep`, snapshots, uploads). A new installation copies `includes/config.example.php` to `includes/config.php`;
     `includes/config_defaults.php` creates `storage/` and its `.htaccess` when missing (never overwrites).
   - a new setting must work **without** a line in `config.php`: give it a default in `includes/config_defaults.php` or
     `if (!defined('X')) define('X', …);` in its library. Never ask HR to edit `config.php` for an update to work.
   - new folders under `storage/` are created by the code when needed (`mkdir`), never shipped.
   - **an existing `storage/` folder is never written to by an update or a check** (TMI, Dec 21, 2026: registered
     face photos and templates live there). Only daily use writes there (new registrations, punches, uploads).
     `tools/update_guard.php` keeps its snapshots in `tools/update-snapshots/`; `config_defaults.php` creates
     `storage/` only when it does not exist; the main `.htaccess` also blocks `storage/`.
   - a missing `.face_key` / `.data_key` is never replaced by a new key while encrypted data exists (the code refuses
     and asks for the backup copy) — keep it that way.
4. **Keep existing behaviour** of attendance, payroll, leave and face check-in unless changing it is the stated goal;
   new risky behaviour starts off or in "flag" mode.
5. **Never weaken security** (sign-in, permissions, CSRF, encryption, audit log).
6. **Before packaging a release, all must pass**:
   - `php -l` on every changed PHP file, `node --check` on changed JS
   - `php tools/sql_audit.php` → OK
   - `php tools/update_guard.php --scan` → CLEAN
   - a browser test of every changed page (and its mobile width)
   - the zip has 8 `.htaccess` files, no `includes/config.php`, no `storage/` entry, no key, snapshot or uploaded file:
     `zip -qr hris-php.zip hris-php -x "hris-php/storage/*" "hris-php/storage" "hris-php/includes/config.php" "hris-php/tools/update-snapshots/*" "hris-php/tools/update-snapshots"`
7. **Tell HR** what changed, which `database/` files are new, and what they must do; recommend
   `tools/update_guard.php --before` / `--after` around the update (README → Updating safely).
8. When a request conflicts with these rules, say so and propose a safe alternative instead of implementing it.
