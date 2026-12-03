-- ID type chosen on registration / Edit patient. Safe to re-run. Existing patients stay NULL (type is inferred from national_id).
ALTER TABLE patients
  ADD COLUMN IF NOT EXISTS id_type ENUM('national_id','passport','none') NULL DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS no_id_reason VARCHAR(60) NULL DEFAULT NULL;
