-- =====================================================================
-- DARA schema v11  (additive change on top of v10)
-- Run AFTER schema_v10.sql. Nothing is removed or renamed.
--
-- Changelog v10 -> v11:
--   1. items.is_preview: marks a Dahab's Upholstery product as a
--      showcase / preview-only piece (displayed in the storefront with a
--      "Book an assessment" CTA instead of online/POS checkout).
-- =====================================================================

ALTER TABLE items ADD COLUMN IF NOT EXISTS is_preview BOOLEAN NOT NULL DEFAULT FALSE;
