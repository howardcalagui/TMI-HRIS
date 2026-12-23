-- 32_face_strict.sql — strict face recognition (December 2026, after wrong-person matches in production).
-- Safe to run more than once (also applied automatically by includes/face_lib.php on first use).
--   face_templates.samples: the enrollment photos' descriptors (AES-256-GCM encrypted, like `embedding`), so every match
--   is also checked against the person's own photos, not only their average.
-- Templates made before this update have no samples: they still work with a stricter distance, and the Face service
-- "Enrollment check" lists them as "Re-enroll" (10 photos: the 5 poses, twice).
ALTER TABLE face_templates ADD COLUMN IF NOT EXISTS samples MEDIUMBLOB NULL AFTER embedding;
