# DARA Reskin Plan — porting Josh's demo design into the PHP app

> **STATUS (Oct 17, 2026): COMPLETE.** All customer pages, login/register,
> staff dashboards, and the mobile menu are done. This file stays as the
> reference for future design work (e.g., the optional landing page).

**Mandate:** the PHP application must look **exactly the same** as the demo at
`github.com/JoshDev1207/DARA` (run it with `pnpm dev` → http://127.0.0.1:3000 and
keep it open next to http://localhost:8080 while working).

**Method:** the demo's entire look lives in hand-written CSS (no Tailwind needed
for it). That CSS has been copied verbatim into `assets/dara.css`. To make a PHP
page look like a demo page: **use the same HTML structure and the same class
names** as the demo component. Where the demo uses Tailwind utility classes
inside a component, translate them to small rules in `style.css`.

---

## Already done (don't redo)

| Piece | Where |
|---|---|
| Demo CSS (globals + mobile), verbatim | `assets/dara.css` (3,849 lines) |
| Logo, social icons, favicon, all photos | `assets/brand/`, `assets/images/` |
| Inline SVG icon functions (lucide, exact paths) | `partials/icons.php` — e.g. `<?= icon_map_pin(16) ?>` |
| Site header + footer, demo markup, role-aware | `partials/head.php`, `partials/foot.php` |
| Back-end utilities re-skinned with demo tokens | `style.css` (buttons, tables, cards, forms, flash) |

**Every page already wears the demo header/footer/colors/fonts as of this commit.**
The remaining work is the page *content* markup, below.

## Design tokens (from the demo's `globals.css`)

| Token | Value |
|---|---|
| Background | `#fcfbf8` · Card `#fff` · Sand `#f1ede5` · Secondary `#f0ece5` |
| Text | ink `#3d3d35` · muted `#777269` |
| Primary (buttons, links) | `#8b7155` (hover `#967b5e`) |
| Destructive | `#a44334` · Focus ring `#9c8062` |
| Borders | `#e3ded5` |
| Headings | Georgia serif, weight 400, letter-spacing −0.035em |
| Body | Arial 16px / 1.6 |
| Radius | 2 / 4 / 6 / 8 px (sharp, not rounded) |

## Key demo classes to reuse

`.page-container` (centered column) · `.page-title` (+ its `h1` sizing) ·
`.eyebrow` (small caps label) · `.section` · `.breadcrumbs` ·
`.catalog-grid` / `.card-image` / `.card-title` / `.card-meta` (product cards) ·
`.detail-grid` / `.detail-info` / `.detail-price` / `.specs` ·
`.booking-layout` / `.booking-form` / `.booking-aside` ·
`.account-layout` / `.account-nav` / `.account-links` · `.badge` · `.button` ·
`.field` / `.field-label` · `.choice-trigger` · `.empty-state` · `.footer-*`

---

## Page-by-page mapping

| Demo route (component) | PHP page | What to mirror | Notes |
|---|---|---|---|
| `/` home — hero, intro, 4 service cards | *(none yet — `index.php` redirects by role)* | `LivingRoomHero`, `service-intro` | Optional Phase 3: public landing page. Hero image: `assets/images/…` |
| `/products`, `/rentals` (`catalog.tsx`) | `customer/catalog.php` | `.page-title`, `.catalog-toolbar`, card grid | Ask back-end for `?type=rental\|product` filter (one-line change). Demo's filter dropdowns can be plain `<form method="get">` selects |
| `/products/[id]`, `/rentals/[id]` (`item-detail.tsx`) | `customer/item.php` | `.breadcrumbs`, `.detail-grid`, `.eyebrow`, `.detail-price`, `.badge`, `.specs` | **Reserve form keeps field names:** `item_id, start_date, end_date, quantity` + `csrf_token`. Demo's pickup/delivery choice → future field; skip for now |
| `/rentals/[id]` request flow (`rental-flow.tsx`) | the form on `customer/item.php` → posts to `customer/reserve.php` | steps summary feel (dates, qty, total preview) | Total preview needs JS or accept server-computed flash; simplest: keep server-computed |
| `/appointments` (`appointment-booking.tsx`) | `customer/book.php` | `.booking-layout`, `.booking-form`, `.booking-aside` (info panel) | **Keep field names:** `customer_request, appointment_date` |
| `/my-rentals` | `customer/reservations.php` | `.account-*` list styling, `.badge` statuses | Cancel button stays a POST with `reservation_id` + confirm |
| `/my-appointments` | `customer/appointments.php` | same list styling | Cancel POST with `appointment_id` |
| `/account` (`customer.tsx`) | `customer/dashboard.php` | `.account-layout`, `.account-nav`, `.customer-tabs` | Cards → `.card` with `.num`/`.lbl` |
| `/orders` | *(no customer orders page yet)* | — | Reservations cover rentals; revisit with POS |
| `/about`, `/contact` | *(none)* | `story-pages.tsx` | Optional static pages; footer links can wait |
| `/cart`, `/checkout` | **none — out of scope** | — | Purchases happen in-store (POS is the future back-end item). Do not build |
| Staff: sales / inventory / delivery / admin, login, register | all files in those folders | no demo counterpart | Stay in the demo's *language*: `.page-container`, `.eyebrow`, `.card`, `.button`, muted tables. Free rein within tokens |

## Rules that keep the system working (the contract)

1. Never rename or remove: `name="…"` attributes, `action=…` hidden inputs,
   `<?= csrf_field() ?>`, `<?php ?>` blocks, `money()` outputs, confirm dialogs.
2. Forms keep `method="post"` and their URLs; buttons keep `type="submit"`.
3. PHP echo shortcuts (`<?= e(...) ?>`) must survive — data disappears with them.
4. Tables may become card lists only if every column's data still renders.
5. Test after each page: submit its form once. If the flash confirms and the DB
   row changes, the reskin is safe.

## Demo interactivity NOT ported (needs JS we don't have yet)

Search modal · cart icon + badge · mobile slide-in menu (nav currently wraps on
mobile as a fallback — building the real Sheet is welcome) · GSAP scroll reveals
(CSS `@keyframes` fade-ins are a fine substitute) · FAQ/modal buttons in footer ·
newsletter box (no back-end) · toast (we use flash messages; restyle those).

Icons: need another lucide glyph? Add its name in `tools/gen-icons.mjs` and run
it from the demo folder (see file header).

## Suggested order

1. `customer/catalog.php` (biggest visual win) → 2. `customer/item.php` →
3. `customer/book.php` → 4. `customer/reservations.php` + `appointments.php` →
5. `customer/dashboard.php` → 6. login/register → 7. staff pages →
8. optional landing page.
