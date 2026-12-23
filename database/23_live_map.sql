-- 23_live_map.sql — optional project route per work location, drawn on the Live map. Safe to run more than once
-- (also applied automatically).
ALTER TABLE work_locations ADD COLUMN IF NOT EXISTS route_path TEXT NULL;   -- JSON [[latitude, longitude], …], in order
