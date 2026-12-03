-- Add invoice_items.ordered_by, used by the visits, billing and consultation handlers.
-- Safe to re-run. Existing rows are not changed (new column is NULL).
ALTER TABLE invoice_items
  ADD COLUMN IF NOT EXISTS ordered_by INT(11) NULL DEFAULT NULL;
