-- 18_scheduling.sql — schedule templates, copy previous schedule, drag-and-drop roster. Safe to run more than once
-- (also applied automatically). schedule_templates is in your original schema; the app only adds created_by.
ALTER TABLE schedule_templates ADD COLUMN IF NOT EXISTS created_by BIGINT UNSIGNED NULL;
-- pattern (JSON): {"mon": <shift id> | "rest" | null, "tue": …, "sun": …}  (null = leave that weekday unchanged)
