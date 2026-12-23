# DARA — Page Contract Sheet (v1)

**What this is:** every page the back-end provides, what data it shows, and what each form submits.
The front-end teammate replaces the look of these pages without touching the database logic.
The ugly pages prove the flows work; the front-end makes them pretty.

**Rules that never change (agreed contract):**
1. URLs and HTTP methods below are stable. You can rename files only if you update the links everywhere.
2. Every POST form must include the CSRF hidden field: `<?= csrf_field() ?>`.
3. After every POST the user is redirected (PRG pattern) and sees a flash message — keep that.
4. Money is `NUMERIC(10,2)` from PostgreSQL — always comes back as a string; use `money()` to print.
5. Roles: `admin`, `sales_staff`, `inventory_staff`, `delivery_staff`, `customer`.
6. Login is required everywhere **except**: `customer/catalog.php`, `customer/item.php`, `login.php`, `register.php`.

Legend: **shows** = data the page needs; **submits** = POST fields the back-end reads.

---

## Shared

| Page | URL | Access | Shows | Submits |
|---|---|---|---|---|
| Landing/router | `/index.php` | all | nothing — redirects by role | — |
| Log in | `/login.php` | guest | form | `email`, `password` |
| Sign up (customer) | `/register.php` | guest | form | `first_name`, `last_name`, `email`, `phone` (11-digit, optional), `password`, `password2` |
| Log out | `/logout.php` | all | nothing — redirects | — |

Sign-up is one form and sends no email: the customer is signed in as soon as the account is created. A user who does nothing for 30 minutes is signed out.

---

## Customer

| Page | URL | Access | Shows | Submits |
|---|---|---|---|---|
| Dashboard | `/customer/dashboard.php` | customer | upcoming appointments, my 5 latest reservations (dates, status, total), catalog link | — |
| Catalog | `/customer/catalog.php` | **public** | all available items: name, category, business, type, price or per-day rate, stock | — |
| Item detail | `/customer/item.php?id={item}` | **public** | one item + reserve form (rentals only). If the item has `model_path` and the file exists: a Photo / **View in 3D** switch above the photo. The 3D library (Three.js) and the model are fetched only when the customer opens the 3D tab; if either fails the page returns to the photo. | — |
| Reserve (action) | `/customer/reserve.php` | customer | redirect + flash | `item_id`, `start_date`, `end_date` (both `Y-m-d`, start ≥ today, end ≥ start), `quantity` (1..stock) |
| My reservations | `/customer/reservations.php` | customer | my reservations grouped w/ lines (item, qty, rate, returned, damaged), status, total, damage notes | **cancel** (own + pending only): `reservation_id` |
| Order a product | form on `/customer/item.php` (products) → posts to `/customer/place_order.php` | customer | — | `item_id`, `quantity`, `fulfillment` = pickup\|delivery — reserves stock (`sale` log), creates order (pending, purchase) + items + unpaid transaction, queues `booking_confirmed` SMS |
| My orders | `/customer/orders.php` | customer | my purchase orders: items, status badge + pipeline (Placed → In production → Ready), failure reason, delivery status, total/balance/paid | — |
| Book appointment | `/customer/book.php` | customer | form | `customer_request` (≥5 chars), `appointment_date` (datetime-local, future) |
| My appointments | `/customer/appointments.php` | customer | my appointments: date, my request, shop's assessment, handler, status | **cancel** (own + pending only): `appointment_id` |

Business rules: total = qty × rate × days (inclusive of both dates). Reservation starts `pending`. Queues an SMS `booking_confirmed` notification.

---

## Sales Staff

| Page | URL | Access | Shows | Submits |
|---|---|---|---|---|
| Dashboard | `/sales/dashboard.php` | sales_staff | pending reservations **and appointments**, today's payments total, transaction/payment status table, approved order count | — |
| Reservations | `/sales/reservations.php[?status=]` | sales_staff | all reservations (filter by status) | — |
| Reservation detail | `/sales/reservation.php?id={res}` | sales_staff | customer info, dates, total, line items w/ current stock, linked order | see below |
| Appointments | `/sales/appointments.php[?status=]` | sales_staff | all upholstery appointments (filter by status) | — |
| Appointment detail | `/sales/appointment.php?id={appt}` | sales_staff | customer info, requested date, customer's request, assessment | see below |

Actions on reservation detail (all POST to the same URL with `action` field):

| Action | When | Fields | What the back-end does |
|---|---|---|---|
| `approve` | status = pending | `fulfillment` = `pickup`\|`delivery` | deducts stock (atomic), writes `inventory_logs` (`rental_out`), creates `orders` + `order_items` + `transactions` (unpaid), sets reservation `approved`, queues SMS `reservation_approved`, redirects to the new order |
| `reject` | status = pending | — | sets reservation `cancelled` |
| `complete` | status = approved | `returned[line_id]`, `damaged[line_id]` (per line, sum ≤ qty), `penalty` (₱ ≥ 0), `note` | restocks good units + `inventory_logs` (`return`), records damage per line, sets reservation `completed` + order `returned`, adds penalty to `transactions.balance_due` |

| Action | Fields | What the back-end does |
|---|---|---|
| `approve` | — | pending → `approved`, sets `handled_by` |
| `complete` | `service_details` (≥5 chars — staff's physical assessment / work done) | approved → `completed`, saves assessment, sets `handled_by` |
| `cancel` | — | pending/approved → `cancelled` |

| Page | URL | Access | Shows | Submits |
|---|---|---|---|---|
| Orders | `/sales/orders.php` | sales_staff | all orders: customer, type, fulfillment, status, total due (+penalty), paid, balance, payment status, delivery flag | — |
| Walk-in sale (POS) | `/sales/pos.php` | sales_staff | customer + in-stock products w/ prices | `customer_id`, `item_id`, `quantity`, `amount` (blank = full), `method`, `note` — creates order + items + transaction + payment w/ receipt, deducts stock (`sale` log), queues SMS when fully paid, redirects to the order page |
| Reports | `/admin/reports.php` | admin, sales_staff | monthly sales (12 mo), low stock, damage penalties; printable | — (print button only) |
| Order detail | `/sales/order.php?id={order}` | sales_staff | order info, items, transaction row, payments w/ receipt numbers, delivery state | see below |

Actions on order detail:

| Action | Fields | What the back-end does |
|---|---|---|
| `pay` | `amount` (> 0, ≤ balance), `method` = cash/gcash/maya/card, `payment_type` = full/down_payment/balance/penalty, `note` | inserts `payments` (cash path: gateway `none`, status `succeeded`, generated `receipt_number` RCP-YYMMDD-XXXXXX, processed_by = me), updates `transactions` (amount_paid ↑, balance_due ↓, payment_status unpaid→partial→paid), queues SMS `transaction_completed` when fully paid |
| `deliver` | `recipient_name`, `address`, `nearest_landmark?`, `contact_number` (11-digit), `contact_person?`, `scheduled_date?`, `delivered_by` (delivery staff user), `note?` | creates `deliveries` (trip) + `delivery_orders` (recipient details) + `delivery_items` (all order lines) — only if none exists yet |

---

## Inventory Staff

| Page | URL | Access | Shows | Submits |
|---|---|---|---|---|
| Dashboard | `/inventory/dashboard.php` | inventory_staff | item/material counts, low-stock lists (at/below reorder level) | — |
| Items | `/inventory/items.php` | inventory_staff | all items w/ category, price/rate, stock, reorder level, low-stock highlighted | — |
| Item adjust | `/inventory/item.php?id={item}` | inventory_staff | item info, recent 20 `inventory_logs` | **adjust**: `change_type` = restock/sale/adjustment, `quantity` (sign auto per type; adjustment signed), `note` · **reorder**: `reorder_level` |
| Materials | `/inventory/materials.php` | inventory_staff | materials w/ unit, stock, reorder level | — |
| Material adjust | `/inventory/material.php?id={mat}` | inventory_staff | material info, recent 20 `material_logs` | `change_type` = restock/used_in_service/waste/adjustment, `quantity` (decimal, positive), `usage_item_id?` + `usage_appointment_id?` (≥1 required when used_in_service → creates `material_usages` row), `note` |

Business rules: stock can never go negative (DB CHECK + validation). Every change writes an append-only log row naming who changed it.

---

## Delivery Staff

| Page | URL | Access | Shows | Submits |
|---|---|---|---|---|
| Dashboard | `/delivery/dashboard.php` | delivery_staff | trips by status counts, active trips w/ order count | — |
| All trips | `/delivery/deliveries.php` | delivery_staff | every trip | — |
| Trip detail | `/delivery/delivery.php?id={trip}` | delivery_staff | trip info + each order: recipient, address, landmark, contact, line items, per-order status, delivered_at | **trip status**: `action=trip`, `status` = pending/scheduled/out_for_delivery/delivered/failed · **per-order status**: `action=order`, `delivery_order_id`, `status` (delivered sets `delivered_at`, purchase orders become `complete`, queues SMS `order_status_updated`) |

---

## Admin

| Page | URL | Access | Shows | Submits |
|---|---|---|---|---|
| Dashboard | `/admin/dashboard.php` | admin | totals: accounts by role, pending reservations, outstanding balance, low stock, queued SMS | — |
| Users | `/admin/users.php` | admin | all accounts w/ role, editable email, order count, active state | **create**: `role`, `first_name`, `last_name`, `email`, `phone?` (no password field: the system generates one and emails it) · **edit_email**: `user_id`, `email` (must be valid and unused; the admin is the only one who can change an email) · **toggle**: `user_id` (cannot deactivate yourself; accounts are never deleted) |

## Shared (logged-in)

| Page | URL | Access | Shows | Submits |
|---|---|---|---|---|
| My Account | `/profile.php` | any logged-in user | names + email (both read-only here), phone, change-password form, deactivate | **profile**: `phone`, `current_password` (required; email is ignored even if posted) · **password**: `current_password`, `new_password`, `new_password2` · **deactivate**: — |

---

## Still to build (not in this milestone)

- ~~Walk-in purchases (POS)~~ → **built** (`sales/pos.php`)
- ~~Reports~~ → **built** (`admin/reports.php`, with CSV export)
- ~~SMS sending~~ → **built** (`send_notifications.php`); live sending waits on Semaphore account approval
- ~~PayMongo GCash path~~ → **built** (see "GCash payments" below)
- ~~Profile edit / change password~~ → **built** (`profile.php`)
- **Item images** upload (`item_images`, `damage_images`) — path-based. Seeded only.
- **Supplier role** — described in the paper; deliberately not built (no supplier table in the schema).
- **Public webhook URL**: the signed webhook is built and its signature gate is tested, but
  PayMongo cannot reach `localhost`. Until the app is hosted, payments are confirmed by the
  return page re-checking the session.

## GCash payments (PayMongo)

| Piece | URL / file | What it does |
|---|---|---|
| Start checkout | POST `/customer/pay.php` (`order_id`) | Creates a PayMongo checkout session for the order's balance and stores a `payments` row (`gateway='paymongo'`, `status='pending'`, `gateway_intent_id` = session id). If a pending checkout already exists for the bill, reuses it. Redirects to PayMongo. |
| Pay with GCash button | `/customer/orders.php` | Shown on orders with a balance when a PayMongo key is configured; "Resume GCash payment" link when a checkout is pending. |
| Return from PayMongo | GET `/customer/checkout_return.php?order=…&session=…` | Re-fetches the session (payments expanded). If paid: marks the payment `succeeded`, issues a receipt, updates the transaction balance, completes pickup purchases, queues the SMS. Works whether or not the visitor is logged in. |
| Webhook | POST `/webhook_paymongo.php` | Refuses calls without a valid `Paymongo-Signature`. Needs a public URL and `PAYMONGO_WEBHOOK_SECRET`. |

Rules: a PayMongo checkout session stays `active` after payment; only its payments turn `paid`,
and the payments list is empty unless requested with `?expand[]=payments`. Finalizing is
idempotent, so the return page and the webhook cannot both count one payment.

## Notes for the front-end teammate

- Start by replacing `style.css` and the two partials (`partials/head.php`, `partials/foot.php`) — that alone reskins every page.
- Keep the `<?php ?>` blocks intact; move HTML around them. If a `<?= ... ?>` disappears, data disappears.
- Add Bootstrap/Tailwind by editing only the partials — no page needs to know.
- Confirm dialogs (`onsubmit="return confirm(...)"`) are on destructive actions — keep them.
