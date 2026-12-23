-- 22_ui_preferences.sql — layout (sidebar / top tabs) and colour theme saved to each user's profile (Settings).
-- Safe to run more than once (also applied automatically).
ALTER TABLE users ADD COLUMN IF NOT EXISTS ui_layout VARCHAR(10) NOT NULL DEFAULT 'sidebar';   -- sidebar, tabs
ALTER TABLE users ADD COLUMN IF NOT EXISTS ui_palette VARCHAR(20) NOT NULL DEFAULT '';         -- navy, purple, forest, sunset, crimson, slate, teal, rose ('' = default)
