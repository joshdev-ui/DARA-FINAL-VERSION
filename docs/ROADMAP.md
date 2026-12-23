# DARA Roadmap — where we are, what's next

Plain-language plan for the whole project. Update the checkboxes as we go.
Daily details live in PROGRESS_LOG.txt.

## The goal
One website for two businesses — Dahab's Upholstery Shop and Aria Aeshia Rental
Service — that really works: real accounts, real bookings, real payments record,
real deliveries, real inventory, and SMS updates. The look must match Josh's
design demo exactly.

---

## DONE ✅

**The foundation (Sept 5)**
- [x] Database built from the team's schema v8 (20 tables, loaded into PostgreSQL)
- [x] Test accounts for every role + sample items and materials
- [x] Working back-end: log in/out, sign up, role-based access
- [x] Customer: browse catalog, reserve rentals, cancel while pending
- [x] Customer: book upholstery appointments, cancel while pending
- [x] Sales: approve/reject reservations (stock moves, bill is created)
- [x] Sales: record payments with receipt numbers; overpaying is blocked
- [x] Sales: schedule deliveries; complete returns with damage penalty
- [x] Inventory: adjust item stock and materials, everything logged
- [x] Delivery staff: run trips, mark orders delivered
- [x] Admin: dashboard, create accounts, deactivate (never delete)
- [x] SMS messages queued for the 4 required notification moments
- [x] Every flow tested live, end to end

**Team + design (Sept 21–29)**
- [x] Code safe on GitHub (Motty-1721/dara-app) — the password file stays out
- [x] Josh's design demo studied; his colors, fonts, header, footer, logo,
      photos, and icons copied into our app (the "frame" is his now)
- [x] RESKIN_PLAN.md written — the page-by-page guide for finishing the look
- [x] Catalog page rebuilt as Josh's photo card grid (this was the big one)

**The SMS sender (Oct 17)**
- [x] Queue reader built step-by-step in learning mode (the team types the code)
- [x] Real sending via Semaphore API v4 wired into send_notifications.php
- [x] Safe by default: with no API key it only previews, never sends
- [x] Messages auto-cleaned to cheap plain-text (no peso sign = no Unicode trap)

**The full reskin (Oct 17, evening) — the looks now match the demo**
- [x] Item detail page: photo gallery, price, status badge, breadcrumbs
- [x] Book-appointment page: his two-column booking layout
- [x] My Rentals + My Appointments: page titles + status badges
- [x] Customer dashboard: "Hello, {name}." greeting
- [x] Login + sign-up pages: centered card in his style
- [x] Staff dashboards wrapped in his page frame (tokens everywhere already)
- [x] Mobile slide-down menu (tiny plain-JS, no framework needed)
- [x] Public landing page: full demo home — living-room hero, service cards,
      featured products/rentals pulled live from the database, editorial band,
      how-it-works rows (guests see it; logged-in users go to their dashboard)

**The AI's history (Oct 18)**
- [x] 23 months of realistic past sales generated (Oct 2024 – Aug 2026):
      218 rental orders + 68 purchases, ₱5.45M revenue, seasonal patterns
      (Christmas double, fiesta/graduation bumps), growing trend,
      weekend-heavy events, occasional damage penalties
- [x] All history passes the database's own math rules (verified: 0 violations)
- [x] `monthly_item_demand` view ready as the AI's clean data source
- [x] History customers marked inactive (@history.dara.test) so they can't log in

**The AI module (Oct 18) — the thesis headline, done**
- [x] `ai/forecast.py`: XGBoost trained on the demand view (log target so
      small and big items share one model), honest 3-month backtest
      (MAE 1.8 pcs), predictions saved to `demand_forecasts`
- [x] Admin dashboard: forecast table w/ bars, restock advice, model meta,
      and a "Re-run forecast now" button that runs the AI live
- [x] History generator improved: `--redo` wipe/regenerate, always ends at
      the last completed month (no more fake "business collapse")

**POS + Reports (Oct 18)**
- [x] Walk-in sale screen: pick customer + product + payment → order, bill,
      receipt, stock deduction and SMS queue in one atomic save
- [x] Reports page (admin + sales): 12-month sales, low stock, damage
      penalties — printable (print CSS strips the site chrome)
- [x] Sales nav gains "New Sale" and "Reports"

**Matching the final paper (Nov 24) — Tier 1 gaps closed**
- [x] Schema v9 (additive): order statuses in_progress / ready_for_delivery /
      ready_for_pickup / failed; failure_reason on orders, deliveries,
      delivery_orders; role `upholstery_worker`
- [x] My Account page for everyone: change phone number (requires the current
      password), change password, deactivate (archive) own account — sole admin
      protected. Email is read-only for users; the admin changes it from Users.
- [x] Upholstery Worker role + Production Queue; failed job REQUIRES a
      reason and notifies the customer
- [x] Delivery failure REQUIRES a reason and notifies the customer
- [x] Reports: Inventory Staff access; rental / payment / appointment /
      inventory-movement / material-usage sections; CSV export per report
- [x] Admin + Sales can add and edit catalog items
- [x] Two pre-existing delivery-page crashes found by testing and fixed
- [x] Customer online product ordering (Ch.3): order form on product pages
      (qty + pickup/delivery), stock reserved with a 'sale' log, unpaid bill,
      confirmation SMS; "My Orders" tracking page (pipeline, delivery status,
      balance); worker "Ready" texts the customer; pickup orders complete on
      full payment; delivered purchases complete on the trip; failed jobs
      return stock (completed orders locked — hole found by testing)

**Security against the OWASP Top 10 (Dec 12) — capstone-sized**
- [x] Sign-up back to one form (the emailed code was beyond the paper)
- [x] Errors hidden on the hosted site; 30-minute idle sign-out; security
      events written to the server log
- [x] PayMongo webhook reads the signature keys PayMongo actually sends
- [x] Live database init can replace the demo passwords (`ROTATE_SEED_PASSWORDS=1`)
- [x] README: OWASP Top 10 → what DARA does (defense talking points)
- [x] Sales order page crash from the redesign fixed (a table nickname
      PostgreSQL reserves); 750 pages opened across all roles afterwards

## IN PROGRESS 🔄 — nothing right now!
Every page now wears the demo design. Optional polish lives in LATER.

## NEXT ⏳
- [ ] The AI module itself: Python + XGBoost service that reads
      monthly_item_demand and predicts next month's demand per item
- [x] ~~Walk-in purchases screen (POS)~~ → built
- [x] ~~Reports~~ → built, with CSV export
- [ ] Semaphore: key is in place; account is awaiting approval to send. Then
      request sender name "DARA" and run `php tools/test_sms.php <number>`

**Two-business separation (Nov 25) — paper requirements closed**
- [x] Rental down payment flow matches Ch. 3: the bill exists from reservation
      submission; customers pay 50% down (or full) by GCash while pending;
      approval no longer creates the bill, it flips statuses
- [x] My Orders + My Rentals show rental orders with GCash buttons
- [x] Sales Orders: business tabs (All / Dahab's / Aria Aeshia)
- [x] Sales report split per business with subtotals; CSV gains Business column
- [x] Inventory Items: business filter tabs
- [x] SMS messages name the shop (DARA – Aria Aeshia Rentals / Dahab's Upholstery)

**Online payments (Nov 24) — GCash through PayMongo**
- [x] PayMongo checkout for an order's balance ("Pay with GCash" on My Orders)
- [x] Payment recorded on return from PayMongo: receipt, balance, order status, SMS
- [x] Signed webhook endpoint (refuses missing/forged/tampered signatures)
- [ ] Webhook happy path: needs a public URL for PayMongo to call. Until then the
      return page confirms payments.

## LATER 🔭
- [ ] ~~Hosting~~ — deferred for now (decided Oct 18); laptop demo it is. Revisit if the panel wants a URL
- [ ] Item photos upload screen for staff
- [ ] Supplier role — not built; decide with the adviser
- [ ] Final testing + screenshots for Chapter 4

## Rules we follow
1. The system must keep working — looks change, behavior doesn't.
2. Form fields, CSRF tokens, and URLs never get renamed during reskin.
3. After styling any page, submit its form once to confirm nothing broke.
4. Every work day gets an entry in PROGRESS_LOG.txt.
