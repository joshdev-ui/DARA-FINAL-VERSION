-- =====================================================================
-- DARA schema v12  (additive change on top of v11)
-- Run AFTER schema_v11.sql. Nothing is removed or renamed.
--
-- Changelog v11 -> v12 (ERB Data Privacy & Withdrawal Safeguards):
--   1. users.privacy_accepted_at: timestamp when the user accepted the
--      DARA Data Privacy Notice during account registration.
--   2. users.anonymized_at: timestamp when a withdrawn participant or
--      expired test account had its personal data scrubbed while
--      preserving referential integrity on historical records.
-- =====================================================================

ALTER TABLE users ADD COLUMN IF NOT EXISTS privacy_accepted_at TIMESTAMPTZ;
ALTER TABLE users ADD COLUMN IF NOT EXISTS anonymized_at       TIMESTAMPTZ;
