# DARA Data Privacy & Ethical Research Safeguards (`ERB-2026-205`)

This document maps the technical privacy, security, testing, and data-disposal safeguards implemented in `dara-app` to the recommendations of the **Holy Name University – Ethics Review Board (ERB-2026-205)**.

---

## 1. Informed Consent & In-App Privacy Notice
- **Bilingual Privacy Notice (`privacy.php`):** Publicly accessible in **English** (`/privacy.php?lang=en`) and **Cebuano** (`/privacy.php?lang=ceb`), linked from the storefront footer, staff footer, sign-up form, Account Settings, and Testing Mode banner.
- **Required Disclosures Covered:** Data collected, minimal risks (time/inconvenience, feedback discomfort, confidentiality/privacy), access controls, retention and disposal procedures, voluntary participation and non-coercion, right to withdraw without penalty, and contact details for both the Principal Investigator and the **HNU Ethics Review Board**.
- **Explicit Sign-Up Consent (`register.php`, `db/schema_v12.sql`):** New customer accounts must explicitly check the Data Privacy Notice consent box before registration completes. The acceptance timestamp is recorded in `users.privacy_accepted_at`.

## 2. Preventing Unauthorized Disclosure During System Testing
- **Testing / Sandbox Mode (`DARA_TESTING_MODE` in `config.php` / `config.example.php`):**
  - When enabled (`true`), `lib/mailer.php` suppresses all outbound Brevo emails (returning preview-only status) while still recording workflow notifications in the `notifications` table.
  - `tools/send_notifications.php` automatically forces `--dry` mode so Semaphore SMS cannot send messages to real phone numbers.
  - `partials/head.php` displays a visible **"Testing Mode — Synthetic Data Only"** banner on every page reminding participants not to enter real customer or payment data.
- **Synthetic Test Data (`db/seed.sql`):** System testing uses synthetic `@dara.test` role accounts rather than live customer or business records.
- **Payment Sandbox (`config.php`):** PayMongo uses test credentials (`sk_test_...`); card and GCash credentials are handled externally by PayMongo and are never stored in DARA's database.
- **Error Trace Suppression (`DARA_DEBUG = false`):** During participant testing and deployment, detailed PHP/SQL errors are logged privately on the server rather than displayed on screen.

## 3. Access Control, Storage & Confidentiality
- **Role-Based Access Control (`lib/auth.php`):** `require_role()` restricts every workspace to authorized roles (`admin`, `sales_staff`, `inventory_staff`, `delivery_staff`, `upholstery_worker`, `customer`).
- **Authentication & Session Protection (`lib/auth.php`, `register.php`, `profile.php`):**
  - Bcrypt password hashing (`PASSWORD_BCRYPT`), 8-character minimum password, CSRF token verification, and rate limiting on sign-up, bookings, orders, and payments.
  - `HttpOnly` + `SameSite=Lax` session cookies, `Cache-Control: no-store` on authenticated pages, and automatic logout after **30 minutes of inactivity** (`SESSION_IDLE_SECONDS = 1800`).
- **Security Log (`security_events`, `admin/security.php`):** Log ins, wrong passwords, blocked attempts and account changes are stored with the account, time and IP address. Only the Admin can read it. Entries are deleted after **90 days**, and the IP address is removed when a user withdraws.
- **Private File Storage (`storage/damage_photos/`, `damage_photo.php`):** Post-rental damage photos are stored outside public web paths and served only to authenticated DARA staff.
- **Credential Isolation (`.gitignore`, `config.php`):** Local secrets and private uploads are excluded from version control.

## 4. Data Retention, Withdrawal & Secure Disposal
- **Right to Withdraw & Anonymize (`profile.php`, `db/schema_v12.sql`):**
  - Signed-in users can permanently withdraw and anonymize their personal information at any time (with password confirmation) without penalty or loss of benefits.
  - Anonymization scrubs `users` (`first_name`, `last_name`, `email`, `phone`, `password_hash`, `is_active = FALSE`, `anonymized_at = now()`), deletes the user's `notifications`, and scrubs recipient PII in `delivery_orders` while keeping financial/order referential integrity intact.
- **Automated Damage Photo Purge (`lib/cleanup_damage_photos.php`, `tools/cleanup_damage_photos.php`):** Post-rental damage photos older than **365 days** are automatically purged.
- **Post-Study Test Data Disposal (`tools/dispose_test_data.php`):**
  - CLI-only disposal utility (safe `--dry` preview by default; `--execute` to commit) that anonymizes synthetic evaluation accounts (`*@dara.test` or any specified `--domain`), deletes their notification logs, scrubs delivery recipient PII, and optionally purges expired damage photos inside a database transaction with a `security_log` audit entry.

## 5. Quick Checklist Before Running Participant Testing
1. Apply the additive schema migration: `psql -h localhost -U dara -d dara -f db/schema_v12.sql`
2. In `config.php`, set `DARA_TESTING_MODE` to `true` and `DARA_DEBUG` to `false`.
3. Verify PayMongo is using `sk_test_...` and participants only log in with synthetic `@dara.test` accounts.
4. After evaluation and the study retention window, run `php tools/dispose_test_data.php` (preview), then `php tools/dispose_test_data.php --execute` (commit), and set `DARA_TESTING_MODE` back to `false` for live deployment.
