-- Add the visit cancellation columns used by handlers/patients/visits.php.
-- Safe to re-run. Existing rows are not changed (new columns are NULL).
ALTER TABLE visits
  ADD COLUMN IF NOT EXISTS cancelled_by INT(11) NULL DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS cancelled_at TIMESTAMP NULL DEFAULT NULL;
