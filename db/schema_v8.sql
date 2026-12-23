-- =====================================================================
-- DARA: Centralized Web-Based System  (schema v8)
-- Dahab's Upholstery Shop and Aria Aeshia Rental Service
-- PostgreSQL relational schema
-- =====================================================================
-- Design rules:
--   - UUID PKs via gen_random_uuid() (built-in PG13+, pgcrypto kept for safety)
--   - NUMERIC(10,2) for all money fields
--   - TIMESTAMPTZ for all timestamps; DATE for date-only fields
--   - ENUM types for all constrained/categorical fields
--   - TEXT for genuinely free-form fields (notes, descriptions, addresses)
--   - CHAR(11) for Philippine mobile numbers (preserves leading zero)
--   - business ENUM column on items, orders, appointments
--   - Single source of truth for finances: transactions (order-level) + payments
-- =====================================================================
-- Changelog v7 -> v8:
--   1. Split finances: `transactions` redefined as order-level record
--      (1:1 with orders, UNIQUE). New `payments` table for individual
--      payment events. CHECK enforces balance math (no more drift).
--   2. Removed reservations.down_payment/balance_due and
--      orders.total_amount/damage_penalty (now authoritative in
--      transactions). Single source of truth on finances.
--   3. Added PayMongo gateway fields on payments: gateway_intent_id,
--      gateway_charge_id, gateway_response (JSONB), checkout_url.
--      Cash payments use gateway='none', status='succeeded' at creation.
--   4. Added `material_usages` link table: when material_logs.change_type
--      = 'used_in_service', a usage row records which item/appointment
--      consumed the material (cost-of-goods traceability).
--   5. items.category_id now NOT NULL + ON DELETE RESTRICT. Every item
--      must belong to a category.
--   6. Added image tables (path-based, not blobs):
--        item_images   - catalog photos per item
--        damage_images - damage evidence per reservation line item
--   7. Restructured deliveries into three tables:
--        deliveries      = the TRIP (a driver going out)
--        delivery_orders = each order on the trip + recipient details
--        delivery_items  = line-level items (enables partial delivery)
--      Supports the chair-then-sofa case and multi-order batching.
--   8. New ENUMs: transaction_status, payment_method, payment_gateway,
--      payment_event_status.
--   NOTE: business_type ENUM is KEPT (fixed two-business system; a
--   master table would be over-engineering for a non-changing set).
--   CASCADE kept on line items and logs (children with no meaning
--   apart from their parent). RESTRICT where financial/audit history
--   must survive.
-- =====================================================================

CREATE EXTENSION IF NOT EXISTS "pgcrypto";

-- =====================================================================
-- ENUM TYPES
-- =====================================================================

-- Actors
CREATE TYPE user_role           AS ENUM ('admin', 'inventory_staff', 'sales_staff', 'delivery_staff', 'customer');

-- Business ownership
CREATE TYPE business_type       AS ENUM ('upholstery', 'rental');

-- Catalog
CREATE TYPE item_kind           AS ENUM ('product', 'rental');
CREATE TYPE material_unit       AS ENUM ('yard', 'meter', 'roll', 'piece');

-- Booking / order lifecycle
CREATE TYPE booking_status      AS ENUM ('pending', 'approved', 'completed', 'cancelled');
CREATE TYPE order_kind          AS ENUM ('purchase', 'rental');
CREATE TYPE order_status        AS ENUM ('pending', 'approved', 'complete', 'returned', 'cancelled');
CREATE TYPE fulfillment_method  AS ENUM ('pickup', 'delivery');
CREATE TYPE delivery_status     AS ENUM ('pending', 'scheduled', 'out_for_delivery', 'delivered', 'failed');

-- Inventory/material audit
CREATE TYPE mat_change_type     AS ENUM ('restock', 'used_in_service', 'adjustment', 'waste');
CREATE TYPE inv_change_type     AS ENUM ('restock', 'sale', 'rental_out', 'return', 'adjustment');

-- Finances
CREATE TYPE payment_kind        AS ENUM ('full', 'down_payment', 'balance', 'penalty');
CREATE TYPE transaction_status  AS ENUM ('unpaid', 'partial', 'paid');
CREATE TYPE payment_method      AS ENUM ('cash', 'gcash', 'maya', 'card');
CREATE TYPE payment_gateway     AS ENUM ('none', 'paymongo');
CREATE TYPE payment_event_status AS ENUM ('pending', 'succeeded', 'failed', 'refunded');

-- Notifications
CREATE TYPE notif_type          AS ENUM ('booking_confirmed', 'reservation_approved', 'order_status_updated', 'transaction_completed');
CREATE TYPE notif_channel       AS ENUM ('sms', 'email', 'in_app');
CREATE TYPE notif_status        AS ENUM ('pending', 'sent', 'failed');

-- =====================================================================
-- USERS
-- Never hard-delete users with financial history — set is_active FALSE.
-- =====================================================================
CREATE TABLE users (
    id            UUID        PRIMARY KEY DEFAULT gen_random_uuid(),
    role          user_role   NOT NULL,
    first_name    VARCHAR(50) NOT NULL,
    last_name     VARCHAR(50) NOT NULL,
    email         VARCHAR(255) NOT NULL UNIQUE,
    phone         CHAR(11),
    password_hash VARCHAR(100) NOT NULL,
    is_active     BOOLEAN     NOT NULL DEFAULT TRUE,
    created_at    TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at    TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX idx_users_role ON users (role);

-- =====================================================================
-- CATEGORIES
-- No created_at/updated_at — static reference data.
-- A category with items cannot be deleted (RESTRICT); reassign first.
-- =====================================================================
CREATE TABLE categories (
    id          UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
    name        VARCHAR(100) NOT NULL UNIQUE,
    description TEXT
);

-- =====================================================================
-- MATERIALS
-- Raw upholstery stock consumed by service jobs; never sold or rented.
-- Decimal quantities because materials are measured in fractional units
-- (yards, meters). reorder_level drives restocking recommendations.
-- =====================================================================
CREATE TABLE materials (
    id             UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
    name           VARCHAR(100)  NOT NULL,
    unit           material_unit NOT NULL,
    stock_quantity NUMERIC(10,2) NOT NULL DEFAULT 0 CHECK (stock_quantity >= 0),
    reorder_level  NUMERIC(10,2) NOT NULL DEFAULT 0 CHECK (reorder_level >= 0),
    is_active      BOOLEAN       NOT NULL DEFAULT TRUE,
    created_at     TIMESTAMPTZ   NOT NULL DEFAULT now(),
    updated_at     TIMESTAMPTZ   NOT NULL DEFAULT now()
);

-- =====================================================================
-- APPOINTMENTS  (Dahab's upholstery service requests)
--   customer_request: written by customer at booking time
--   service_details:  written by staff after physical assessment
--   business defaults to 'upholstery' (appointments are upholstery-only).
--   customer_id RESTRICT: booking history survives; deactivate the
--   account instead of deleting it.
-- =====================================================================
CREATE TABLE appointments (
    id               UUID           PRIMARY KEY DEFAULT gen_random_uuid(),
    customer_id      UUID           NOT NULL REFERENCES users (id) ON DELETE RESTRICT,
    handled_by       UUID           REFERENCES users (id) ON DELETE SET NULL,
    business         business_type  NOT NULL DEFAULT 'upholstery',
    customer_request TEXT           NOT NULL,
    service_details  TEXT,
    appointment_date TIMESTAMPTZ    NOT NULL,
    status           booking_status NOT NULL DEFAULT 'pending',
    created_at       TIMESTAMPTZ    NOT NULL DEFAULT now(),
    updated_at       TIMESTAMPTZ    NOT NULL DEFAULT now()
);

CREATE INDEX idx_appointments_customer ON appointments (customer_id);
CREATE INDEX idx_appointments_status   ON appointments (status, appointment_date);
CREATE INDEX idx_appointments_business ON appointments (business);

-- =====================================================================
-- RESERVATIONS  (Aria Aeshia's rental bookings)
--   Financial fields (down_payment, balance_due) REMOVED in v8 —
--   see the linked order's `transactions` row for authoritative totals.
--   total_cost: the quoted rental total (snapshot at booking).
--   damage_notes: physical description of damage on return.
--   customer_id RESTRICT: rental history survives.
-- =====================================================================
CREATE TABLE reservations (
    id           UUID           PRIMARY KEY DEFAULT gen_random_uuid(),
    customer_id  UUID           NOT NULL REFERENCES users (id) ON DELETE RESTRICT,
    handled_by   UUID           REFERENCES users (id) ON DELETE SET NULL,
    start_date   DATE           NOT NULL,
    end_date     DATE           NOT NULL,
    status       booking_status NOT NULL DEFAULT 'pending',
    total_cost   NUMERIC(10,2)  NOT NULL DEFAULT 0 CHECK (total_cost >= 0),
    damage_notes TEXT,
    created_at   TIMESTAMPTZ    NOT NULL DEFAULT now(),
    updated_at   TIMESTAMPTZ    NOT NULL DEFAULT now(),
    CONSTRAINT chk_reservation_dates CHECK (end_date >= start_date)
);

CREATE INDEX idx_reservations_customer ON reservations (customer_id);
CREATE INDEX idx_reservations_status   ON reservations (status, start_date);

-- =====================================================================
-- ITEMS  (unified catalog for both businesses)
-- category_id is MANDATORY (NOT NULL + RESTRICT).
-- chk_item_pricing: rental must have rental_cost; product must have price.
-- business ENUM marks which company owns the item.
-- =====================================================================
CREATE TABLE items (
    id             UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
    category_id    UUID          NOT NULL REFERENCES categories (id) ON DELETE RESTRICT,
    business       business_type NOT NULL,
    item_type      item_kind     NOT NULL,
    name           VARCHAR(100)  NOT NULL,
    description    TEXT,
    price          NUMERIC(10,2) CHECK (price >= 0),
    rental_cost    NUMERIC(10,2) CHECK (rental_cost >= 0),
    stock_quantity INTEGER       NOT NULL DEFAULT 0 CHECK (stock_quantity >= 0),
    reorder_level  INTEGER       NOT NULL DEFAULT 0 CHECK (reorder_level >= 0),
    is_available   BOOLEAN       NOT NULL DEFAULT TRUE,
    created_at     TIMESTAMPTZ   NOT NULL DEFAULT now(),
    updated_at     TIMESTAMPTZ   NOT NULL DEFAULT now(),
    CONSTRAINT chk_item_pricing CHECK (
        (item_type = 'rental'  AND rental_cost IS NOT NULL) OR
        (item_type = 'product' AND price IS NOT NULL)
    )
);

CREATE INDEX idx_items_category ON items (category_id);
CREATE INDEX idx_items_type     ON items (item_type);
CREATE INDEX idx_items_business ON items (business);

-- =====================================================================
-- RESERVATION_ITEMS
--   quantity_returned: good returns, logged back to stock.
--   quantity_damaged:  damaged returns, never logged back.
--   unit_cost: the per-day rental rate locked at reservation time.
--   CASCADE kept: line items die with their reservation.
-- =====================================================================
CREATE TABLE reservation_items (
    id                UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
    reservation_id    UUID          NOT NULL REFERENCES reservations (id) ON DELETE CASCADE,
    item_id           UUID          NOT NULL REFERENCES items (id),
    quantity          INTEGER       NOT NULL CHECK (quantity > 0),
    quantity_returned INTEGER       NOT NULL DEFAULT 0 CHECK (quantity_returned >= 0),
    quantity_damaged  INTEGER       NOT NULL DEFAULT 0 CHECK (quantity_damaged  >= 0),
    unit_cost         NUMERIC(10,2) NOT NULL CHECK (unit_cost >= 0),
    UNIQUE (reservation_id, item_id),
    CONSTRAINT chk_return_counts CHECK (quantity_returned + quantity_damaged <= quantity)
);

CREATE INDEX idx_reservation_items_reservation ON reservation_items (reservation_id);
CREATE INDEX idx_reservation_items_item        ON reservation_items (item_id);

-- =====================================================================
-- ORDERS  (central fulfillment record for both businesses)
--   Financial totals (total_amount, damage_penalty) REMOVED in v8 —
--   they now live on the linked `transactions` row (1:1).
--   reservation_id UNIQUE: one reservation -> at most one rental order
--   (1 : 0..1). NULL for purchases; multiple NULLs allowed.
--   customer_id RESTRICT: financial records survive account removal.
--   business ENUM is the source of truth for cross-business reporting.
-- =====================================================================
CREATE TABLE orders (
    id                 UUID               PRIMARY KEY DEFAULT gen_random_uuid(),
    customer_id        UUID               NOT NULL REFERENCES users (id) ON DELETE RESTRICT,
    handled_by         UUID               REFERENCES users (id) ON DELETE SET NULL,
    reservation_id     UUID               UNIQUE REFERENCES reservations (id) ON DELETE SET NULL,
    business           business_type      NOT NULL,
    order_type         order_kind         NOT NULL,
    fulfillment_method fulfillment_method NOT NULL DEFAULT 'pickup',
    status             order_status       NOT NULL DEFAULT 'pending',
    created_at         TIMESTAMPTZ        NOT NULL DEFAULT now(),
    updated_at         TIMESTAMPTZ        NOT NULL DEFAULT now()
);

CREATE INDEX idx_orders_customer    ON orders (customer_id);
CREATE INDEX idx_orders_status      ON orders (status, created_at DESC);
CREATE INDEX idx_orders_business    ON orders (business);

-- =====================================================================
-- ITEM_IMAGES  (catalog photos per item)
--   Path-based storage (NOT blobs): the DB holds the reference; the
--   image file lives on disk/object storage. is_primary marks the
--   main display image; sort_order controls gallery ordering.
-- =====================================================================
CREATE TABLE item_images (
    id         UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
    item_id    UUID         NOT NULL REFERENCES items (id) ON DELETE CASCADE,
    image_path TEXT         NOT NULL,
    caption    TEXT,
    is_primary BOOLEAN      NOT NULL DEFAULT FALSE,
    sort_order INTEGER      NOT NULL DEFAULT 0,
    created_at TIMESTAMPTZ  NOT NULL DEFAULT now()
);

CREATE INDEX idx_item_images_item ON item_images (item_id);

-- =====================================================================
-- INVENTORY_LOGS  (append-only stock movement log for items)
--   Damaged rentals are written off by omission — no return entry is
--   logged (the damaged units are not added back to stock).
--   CASCADE kept: log entries have no meaning apart from their item.
-- =====================================================================
CREATE TABLE inventory_logs (
    id              UUID            PRIMARY KEY DEFAULT gen_random_uuid(),
    item_id         UUID            NOT NULL REFERENCES items (id) ON DELETE CASCADE,
    changed_by      UUID            REFERENCES users (id) ON DELETE SET NULL,
    change_type     inv_change_type NOT NULL,
    quantity_change INTEGER         NOT NULL,
    note            TEXT,
    created_at      TIMESTAMPTZ     NOT NULL DEFAULT now()
);

CREATE INDEX idx_inventory_logs_item ON inventory_logs (item_id, created_at DESC);

-- =====================================================================
-- MATERIAL_LOGS  (append-only audit trail for material stock changes)
--   When change_type = 'used_in_service', a material_usages row
--   records which item/appointment consumed it (see below).
--   CASCADE kept: log entries have no meaning apart from their material.
-- =====================================================================
CREATE TABLE material_logs (
    id              UUID             PRIMARY KEY DEFAULT gen_random_uuid(),
    material_id     UUID             NOT NULL REFERENCES materials (id) ON DELETE CASCADE,
    changed_by      UUID             REFERENCES users (id) ON DELETE SET NULL,
    change_type     mat_change_type  NOT NULL,
    quantity_change NUMERIC(10,2)    NOT NULL,
    note            TEXT,
    created_at      TIMESTAMPTZ      NOT NULL DEFAULT now()
);

CREATE INDEX idx_material_logs_material ON material_logs (material_id, created_at DESC);

-- =====================================================================
-- MATERIAL_USAGES  (material -> item/appointment traceability)
--   Links a 'used_in_service' material_log entry to the specific
--   item produced/repaired and/or the appointment (job) that consumed
--   it. Enables cost-of-goods analysis.
--   Either item_id or appointment_id SHOULD be set (app-enforced) —
--   material was consumed for an item and/or a job.
-- =====================================================================
CREATE TABLE material_usages (
    id              UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
    material_log_id UUID          NOT NULL REFERENCES material_logs (id) ON DELETE CASCADE,
    item_id         UUID          REFERENCES items (id),
    appointment_id  UUID          REFERENCES appointments (id),
    quantity_used   NUMERIC(10,2) NOT NULL CHECK (quantity_used > 0),
    note            TEXT,
    created_at      TIMESTAMPTZ   NOT NULL DEFAULT now()
);

CREATE INDEX idx_material_usages_log         ON material_usages (material_log_id);
CREATE INDEX idx_material_usages_item        ON material_usages (item_id);
CREATE INDEX idx_material_usages_appointment ON material_usages (appointment_id);

-- =====================================================================
-- DELIVERIES  (the TRIP — a driver going out, possibly multi-order)
--   Recipient/address details moved to delivery_orders (per order).
--   Multi-order batching: one deliveries row -> many delivery_orders.
--   delivered_by: the delivery staff member handling the run.
-- =====================================================================
CREATE TABLE deliveries (
    id             UUID            PRIMARY KEY DEFAULT gen_random_uuid(),
    delivered_by   UUID            REFERENCES users (id) ON DELETE SET NULL,
    scheduled_date DATE,
    status         delivery_status NOT NULL DEFAULT 'pending',
    note           TEXT,
    created_at     TIMESTAMPTZ     NOT NULL DEFAULT now(),
    updated_at     TIMESTAMPTZ     NOT NULL DEFAULT now()
);

CREATE INDEX idx_deliveries_status       ON deliveries (status, scheduled_date);
CREATE INDEX idx_deliveries_delivered_by ON deliveries (delivered_by);

-- =====================================================================
-- DELIVERY_ORDERS  (each order on a trip + recipient details)
--   UNIQUE (delivery_id, order_id): an order appears at most once per
--   trip. A single order can appear on multiple trips across time
--   (the partial-delivery case — chair now, sofa later).
--   status is per-order-on-trip (some orders on a batched trip may be
--   delivered before others).
--   order_id RESTRICT: never silently lose a delivered order.
-- =====================================================================
CREATE TABLE delivery_orders (
    id               UUID            PRIMARY KEY DEFAULT gen_random_uuid(),
    delivery_id      UUID            NOT NULL REFERENCES deliveries (id) ON DELETE CASCADE,
    order_id         UUID            NOT NULL REFERENCES orders (id) ON DELETE RESTRICT,
    recipient_name   VARCHAR(50)     NOT NULL,
    address          TEXT            NOT NULL,
    nearest_landmark VARCHAR(100),
    contact_number   CHAR(11)        NOT NULL,
    contact_person   VARCHAR(100),
    status           delivery_status NOT NULL DEFAULT 'pending',
    delivered_at     TIMESTAMPTZ,
    created_at       TIMESTAMPTZ     NOT NULL DEFAULT now(),
    updated_at       TIMESTAMPTZ     NOT NULL DEFAULT now(),
    UNIQUE (delivery_id, order_id)
);

CREATE INDEX idx_delivery_orders_delivery ON delivery_orders (delivery_id);
CREATE INDEX idx_delivery_orders_order    ON delivery_orders (order_id);
CREATE INDEX idx_delivery_orders_status   ON delivery_orders (status);

-- =====================================================================
-- ORDER_ITEMS
--   unit_price locked at order time, independent of future price changes.
--   subtotal stored for fast receipts/reports.
--   CASCADE kept: line items die with their order.
--   No ON DELETE on item_id -> NO ACTION (cannot delete a catalog item
--   referenced by any order).
-- =====================================================================
CREATE TABLE order_items (
    id         UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
    order_id   UUID          NOT NULL REFERENCES orders (id) ON DELETE CASCADE,
    item_id    UUID          NOT NULL REFERENCES items (id),
    quantity   INTEGER       NOT NULL CHECK (quantity > 0),
    unit_price NUMERIC(10,2) NOT NULL CHECK (unit_price >= 0),
    subtotal   NUMERIC(10,2) NOT NULL CHECK (subtotal   >= 0),
    UNIQUE (order_id, item_id),
    CONSTRAINT chk_order_item_subtotal CHECK (subtotal = quantity * unit_price)
);

CREATE INDEX idx_order_items_order ON order_items (order_id);
CREATE INDEX idx_order_items_item  ON order_items (item_id);

-- =====================================================================
-- TRANSACTIONS  (order-level financial record, 1:1 with orders)
--   SINGLE SOURCE OF TRUTH for money in v8.
--   chk_txn_balance: amount_paid + balance_due must equal the total
--   owed (total_due + damage_penalty). Prevents drift between the
--   stored snapshot and the sum of payments.
--   payment_status: unpaid -> partial -> paid (app-driven from the
--   underlying payments rows).
-- =====================================================================
CREATE TABLE transactions (
    id             UUID               PRIMARY KEY DEFAULT gen_random_uuid(),
    order_id       UUID               NOT NULL UNIQUE REFERENCES orders (id) ON DELETE RESTRICT,
    total_due      NUMERIC(10,2)      NOT NULL DEFAULT 0 CHECK (total_due >= 0),
    damage_penalty NUMERIC(10,2)      NOT NULL DEFAULT 0 CHECK (damage_penalty >= 0),
    amount_paid    NUMERIC(10,2)      NOT NULL DEFAULT 0 CHECK (amount_paid >= 0),
    balance_due    NUMERIC(10,2)      NOT NULL DEFAULT 0 CHECK (balance_due >= 0),
    payment_status transaction_status NOT NULL DEFAULT 'unpaid',
    created_at     TIMESTAMPTZ        NOT NULL DEFAULT now(),
    updated_at     TIMESTAMPTZ        NOT NULL DEFAULT now(),
    CONSTRAINT chk_txn_balance CHECK (amount_paid + balance_due = total_due + damage_penalty)
);

CREATE INDEX idx_transactions_order   ON transactions (order_id);
CREATE INDEX idx_transactions_status  ON transactions (payment_status);

-- =====================================================================
-- DAMAGE_IMAGES  (damage evidence per reservation line item)
--   Attached to reservation_items (the specific line that came back
--   damaged). Evidence for the damage_penalty charge on the order's
--   transaction. Path-based storage.
-- =====================================================================
CREATE TABLE damage_images (
    id                  UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
    reservation_item_id UUID         NOT NULL REFERENCES reservation_items (id) ON DELETE CASCADE,
    image_path          TEXT         NOT NULL,
    note                TEXT,
    created_at          TIMESTAMPTZ  NOT NULL DEFAULT now()
);

CREATE INDEX idx_damage_images_reservation_item ON damage_images (reservation_item_id);

-- =====================================================================
-- NOTIFICATIONS  (SMS-primary; four trigger events per Chapter 2)
--   Source record FKs are nullable — notification survives if source
--   is deleted (ON DELETE SET NULL). The type<->FK match (e.g.
--   notification_type='reservation_approved' implies reservation_id
--   is set) is enforced in the app, not the DB, because a CHECK
--   tying type to FK would conflict with SET NULL (nulling the FK
--   would violate the CHECK and block the source delete).
-- =====================================================================
CREATE TABLE notifications (
    id                UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
    user_id           UUID         NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    appointment_id    UUID         REFERENCES appointments (id) ON DELETE SET NULL,
    reservation_id    UUID         REFERENCES reservations (id) ON DELETE SET NULL,
    order_id          UUID         REFERENCES orders (id) ON DELETE SET NULL,
    transaction_id    UUID         REFERENCES transactions (id) ON DELETE SET NULL,
    notification_type notif_type   NOT NULL,
    channel           notif_channel NOT NULL DEFAULT 'sms',
    message           TEXT         NOT NULL,
    status            notif_status NOT NULL DEFAULT 'pending',
    sent_at           TIMESTAMPTZ,
    created_at        TIMESTAMPTZ  NOT NULL DEFAULT now()
);

CREATE INDEX idx_notifications_user ON notifications (user_id, created_at DESC);

-- =====================================================================
-- PAYMENTS  (individual payment events; many per transaction)
--   Cash: gateway='none', status='succeeded' at creation, processed_by
--         points to the staff member.
--   PayMongo: gateway='paymongo', status starts 'pending', updated to
--         'succeeded' via webhook. gateway_response (JSONB) stores the
--         raw webhook payload for audit. processed_by is NULL (system).
--   receipt_number UNIQUE across both paths.
--   updated_at REQUIRED — gateway status mutates via webhook.
-- =====================================================================
CREATE TABLE payments (
    id                UUID                 PRIMARY KEY DEFAULT gen_random_uuid(),
    transaction_id    UUID                 NOT NULL REFERENCES transactions (id) ON DELETE RESTRICT,
    payment_type      payment_kind         NOT NULL,
    payment_method    payment_method       NOT NULL,
    amount            NUMERIC(10,2)        NOT NULL CHECK (amount >= 0),
    gateway           payment_gateway      NOT NULL DEFAULT 'none',
    gateway_intent_id VARCHAR(100),                       -- PayMongo payment intent / session
    gateway_charge_id VARCHAR(100),                       -- confirmed charge id
    gateway_response  JSONB,                              -- raw webhook payload (audit)
    checkout_url      TEXT,                               -- redirect URL for the customer
    status            payment_event_status NOT NULL DEFAULT 'succeeded',
    processed_by      UUID                 REFERENCES users (id) ON DELETE SET NULL,
    receipt_number    VARCHAR(50)          UNIQUE,
    paid_at           TIMESTAMPTZ          NOT NULL DEFAULT now(),
    note              TEXT,
    created_at        TIMESTAMPTZ          NOT NULL DEFAULT now(),
    updated_at        TIMESTAMPTZ          NOT NULL DEFAULT now()
);

CREATE INDEX idx_payments_transaction ON payments (transaction_id);
CREATE INDEX idx_payments_gateway     ON payments (gateway, status);
CREATE INDEX idx_payments_status      ON payments (status);

-- =====================================================================
-- DELIVERY_ITEMS  (line-level items on a delivery; partial-delivery key)
--   The same order_item can appear on multiple deliveries if the order
--   is split across trips. App must enforce that the sum of quantities
--   across delivery_items for an order_item does not exceed the
--   ordered quantity.
--   order_item_id RESTRICT: never silently lose a delivered line item.
-- =====================================================================
CREATE TABLE delivery_items (
    id                UUID      PRIMARY KEY DEFAULT gen_random_uuid(),
    delivery_order_id UUID      NOT NULL REFERENCES delivery_orders (id) ON DELETE CASCADE,
    order_item_id     UUID      NOT NULL REFERENCES order_items (id) ON DELETE RESTRICT,
    quantity          INTEGER   NOT NULL CHECK (quantity > 0),
    created_at        TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX idx_delivery_items_delivery_order ON delivery_items (delivery_order_id);
CREATE INDEX idx_delivery_items_order_item     ON delivery_items (order_item_id);
