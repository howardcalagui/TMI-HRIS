-- 06_master_file_schedules.sql — schedules with an AM / PM split, and a default shift.
SET NAMES utf8mb4;
-- Safe to run more than once. (The app also adds the two columns by itself the first time Schedules or attendance is used.)
--
-- shifts.break_start / break_end = AM out / PM in of the shift:
--   start_time = AM in · break_start = AM out · break_end = PM in · end_time = PM out
-- Everything else is in your original schema: employee_schedules (per-date assignment), attendance_memos (tardiness memo),
-- employee_family_members, employee_bank_accounts, employee_government_ids, employees.photo_path / id_photo_path, devices (kiosks).

ALTER TABLE shifts ADD COLUMN IF NOT EXISTS break_start TIME NULL AFTER end_time;
ALTER TABLE shifts ADD COLUMN IF NOT EXISTS break_end   TIME NULL AFTER break_start;

-- Company default: everyone without an assigned schedule works 8:00–12:00 and 1:00–5:00 (5-minute grace).
-- Change the times in Time & Attendance → Schedules → Shifts.
INSERT INTO shifts (company_id, code, name, start_time, end_time, break_start, break_end, break_minutes, grace_period_min, required_hours, ot_min_minutes, is_flexible)
SELECT c.id, 'DEFAULT', 'Regular 8-5', '08:00', '17:00', '12:00', '13:00', 60, 5, 8, 30, 0
FROM companies c WHERE NOT EXISTS (SELECT 1 FROM shifts s WHERE s.company_id = c.id AND s.code = 'DEFAULT');

-- Example flexible schedule (7:30–11:30 · 12:30–4:30), assign it in Schedules → Assign schedule:
-- INSERT INTO shifts (company_id, code, name, start_time, end_time, break_start, break_end, break_minutes, grace_period_min, required_hours, ot_min_minutes, is_flexible)
-- VALUES (1, 'FLX-0730', 'Flexible 7:30-4:30', '07:30', '16:30', '11:30', '12:30', 60, 0, 8, 30, 1);
