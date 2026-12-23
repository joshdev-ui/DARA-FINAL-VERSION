-- =====================================================================
-- DARA schema v9  (additive changes on top of v8)
-- Run AFTER schema_v8.sql. Nothing is removed or renamed — v8 data
-- stays valid.
--
-- Changelog v8 -> v9:
--   1. order_status gains the production stages the Upholstery Worker
--      uses: in_progress, ready_for_delivery, ready_for_pickup, failed.
--   2. orders.failure_reason: required when an order is marked failed,
--      so the customer notification can say why.
--   3. deliveries.failure_reason / delivery_orders.failure_reason:
--      required when a delivery is marked failed.
--   4. user_role gains 'upholstery_worker' (production staff).
-- =====================================================================

ALTER TYPE order_status ADD VALUE IF NOT EXISTS 'in_progress' AFTER 'approved';
ALTER TYPE order_status ADD VALUE IF NOT EXISTS 'ready_for_delivery' AFTER 'in_progress';
ALTER TYPE order_status ADD VALUE IF NOT EXISTS 'ready_for_pickup' AFTER 'ready_for_delivery';
ALTER TYPE order_status ADD VALUE IF NOT EXISTS 'failed' BEFORE 'cancelled';

ALTER TABLE orders ADD COLUMN IF NOT EXISTS failure_reason TEXT;
ALTER TABLE deliveries ADD COLUMN IF NOT EXISTS failure_reason TEXT;
ALTER TABLE delivery_orders ADD COLUMN IF NOT EXISTS failure_reason TEXT;

ALTER TYPE user_role ADD VALUE IF NOT EXISTS 'upholstery_worker' AFTER 'delivery_staff';
