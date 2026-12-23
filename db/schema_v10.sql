-- =====================================================================
-- DARA schema v10  (additive change on top of v9)
-- Run AFTER schema_v9.sql. Nothing is removed or renamed.
--
-- Changelog v9 -> v10:
--   1. items.model_path: optional path to a 3D model file (.glb) shown in an
--      interactive viewer on the product page. NULL for items that have
--      only a photo. Stored as a path like item_images.image_path.
-- =====================================================================

ALTER TABLE items ADD COLUMN IF NOT EXISTS model_path TEXT;
