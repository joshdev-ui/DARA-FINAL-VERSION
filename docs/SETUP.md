# DARA (dara-app) — plain PHP + PostgreSQL

Centralized web system for Dahab's Upholstery Shop and Aria Aeshia Rental Services.
This is the working back-end build on schema **v9** (v8 + additive v9 changes). See `CONTRACT_SHEET.md`
for every page and form, and the "still to build" list.

## Run it with Docker (easiest)

Install [Docker Desktop](https://www.docker.com/products/docker-desktop/), open this folder in PowerShell, then:

```powershell
docker compose up -d --build
docker compose exec web bash db/init_all.sh
```

The second line is only for the first time. It creates the tables, the test accounts and the sample data.
Open http://localhost:8081 and log in with an account from the list below.

**API keys are optional.** Without them the site works, but online payment, Ask AI with Gemini, emails
and texts stay off. To turn them on:

1. `Copy-Item .env.example .env`
2. Open `.env` and paste the keys.
3. `docker compose up -d`

`.env` and `config.php` are private and ignored by Git. Never put a real key in `.env.example`,
`docker-compose.yml` or `config.example.php`, because those are uploaded to GitHub.

## Requirements (without Docker)

- PHP 8.2+ with `pdo_pgsql` (we run 8.5 at `C:\php85`)
- PostgreSQL 13+ (we run 18)

## First-time setup

1. Create the database and role (as postgres superuser, one time):
   ```
   psql -U postgres -f ZCodeProject/dara_create_db.sql
   ```
2. Load the schema + seed data (as the `dara` user):
   ```
   psql -h localhost -U dara -d dara -f db/schema_v8.sql
   psql -h localhost -U dara -d dara -f db/schema_v9.sql
   psql -h localhost -U dara -d dara -f db/schema_v10.sql
   psql -h localhost -U dara -d dara -f db/schema_v11.sql
   psql -h localhost -U dara -d dara -f db/schema_v12.sql
   psql -h localhost -U dara -d dara -f db/schema_v13.sql
   psql -h localhost -U dara -d dara -f db/seed.sql
   psql -h localhost -U dara -d dara -f db/seed_images.sql
   ```
3. Copy `config.example.php` to `config.php` if it doesn't exist yet, and
   check the DB credentials match yours.

## Run it (local dev)

```
cd C:\Users\acer\ZCodeProject\dara-app
C:\php85\php.exe -S localhost:8000
```

Open http://localhost:8000 — log in with any test account:

| Email | Role | Password |
|---|---|---|
| admin@dara.test | Admin | password |
| sales@dara.test | Sales Staff | password |
| inventory@dara.test | Inventory Staff | password |
| delivery@dara.test | Delivery Staff | password |
| worker@dara.test | Upholstery Worker | password |
| juan@dara.test | Customer | password |
| maria@dara.test | Customer | password |

(With XAMPP instead: copy this folder to `htdocs/dara-app` and set
`BASE_URL` to `'/dara-app'` in `config.php`.)

## The happy path to demo

1. **juan@dara.test** → Catalog → Monoblock Chair → pick dates → Reserve.
2. **sales@dara.test** → Dashboard → review the pending reservation → Approve
   (delivery or pickup). Order + transaction created; stock deducted.
3. Still as sales → order page → Record payment (cash) → receipt number issued.
4. Still as sales → Schedule delivery (pick Dom Driver).
5. **delivery@dara.test** → open the trip → Start delivery → Delivered.
   If the customer still has to pay, choose "I received the cash" and the payment is saved.
6. **juan@dara.test** → My Appointments → Book (e.g. "re-upholster 4 chairs") →
   **sales** → Appointments → Approve → Complete with an assessment note.
7. **inventory@dara.test** → Materials → mark fabric "used in service" (can be
   linked to that appointment).
8. **admin@dara.test** → Dashboard → see the queued SMS notifications pile up.

## Sending SMS notifications

The four customer notifications are queued in the `notifications` table as things
happen (reservation received/approved, delivery, full payment). Deliver them:

```
php tools/send_notifications.php --dry    # preview what would be sent (default without API key)
php tools/send_notifications.php          # send for real via Semaphore
```

To go live: create a free account at semaphore.co, request sender name **DARA**
(approval takes up to 5 business days), then paste your API key into
`config.php` (`SEMAPHORE_API_KEY`). Cost: ₱0.56 per message. Messages are
auto-cleaned to plain text so the peso-sign/Unicode billing trap can't hit us.

## The AI module (demand forecasting)

`ai/forecast.py` (Python + XGBoost) reads the `monthly_item_demand` view,
learns each item's seasonality and trend, and predicts the current month's
demand per item into the `demand_forecasts` table. The admin dashboard shows
the forecast with restock advice and a "Re-run forecast now" button.

```
python ai/forecast.py                 # run by hand
php tools/generate_history.php        # (re)generate the 2-year sales history the AI trains on
```

Packages: `pip install xgboost pandas scikit-learn psycopg2-binary`
(versions in VERSIONS.md). Credentials are read from config.php.

## Shop motion and hero video

- `assets/motion/storefront.css` centers the shop pages and sets the plain bold font
  (visitors and customers only; staff pages are unchanged).
- `assets/motion/storefront.js` runs Lenis smooth scroll, the GSAP scroll animations,
  the hero video and the live catalog filters.
- `assets/motion/chair.js` draws the 3D armchair on the Upholstery page (Three.js).
- GSAP, Lenis, Three.js and the font are stored in `assets/motion`, so they work offline.
- **Hero video:** save any clip as `assets/motion/hero.mp4` and the home page uses it.
  Without that file it streams "Carpenter marking a piece of wood" from Mixkit
  (Mixkit Stock Video Free License), which needs internet.

## 3D product viewer

A product can have an optional 3D model. Set `items.model_path` to a `.glb`
file under `assets/models/` (the column comes from `db/schema_v10.sql`). The
product page then shows a Photo / View in 3D switch; items without a model are
unchanged.

- `assets/model-viewer-tabs.js` handles the switch (plain script, ~2 KB).
- `assets/model-viewer.js` is the viewer, using Three.js from jsDelivr. It is
  fetched, along with the model, only when the customer opens the 3D tab.
- `assets/model-viewer.css` styles the switch and viewer.
- The product page carries an import map; Three.js's loader imports the core by
  the bare name `three`, which browsers cannot resolve without it.

If the library or model cannot be loaded, the page falls back to the photo.
Keep models small (a few MB at most). To prepare one, see the scripts in
`../model-work/` (`shrink_textures.py`, `validate_glb.py`).

## Where things live

```
config.php          DB credentials (gitignored — keep it that way)
docs/               project docs (ROADMAP.md, CONTRACT_SHEET.md, VERSIONS.md, SECURITY_CHANGES.md, etc.)
tools/              CLI scripts (send_notifications.php, generate_history.php, expire_pending.php)
assets/             CSS (dara.css, style.css), JS, images, and 3D models
lib/db.php          PDO connection
lib/auth.php        session auth + role guards (require_role)
lib/helpers.php     CSRF, flash messages, money/date formatting
lib/mailer.php      Brevo email sender (credentials email; safe without key)
lib/notify.php      queue_notification() — writes the notifications table
partials/           head (nav) + foot — replace these to reskin everything
customer/ sales/ inventory/ delivery/ worker/ admin/   one folder per role
db/                 schema_v8.sql + schema_v9.sql + schema_v10.sql + seed.sql + seed_images.sql
```

## Security features already in (panel-defense talking points)

Mapped to the [OWASP Top 10:2025](https://owasp.org/Top10/2025/), the list of the ten most common web security risks.

| OWASP category | What DARA does about it | Where |
|---|---|---|
| A01 Broken Access Control | Every protected page checks the role before any work. Customers reach only their own orders, reservations, appointments and payments, drivers only their own trips. A deactivated account is rejected on every request. The server calls only fixed addresses (PayMongo, Brevo, Semaphore, Gemini), never one typed by a user. | `lib/auth.php`, `customer/*.php`, `delivery/delivery.php` |
| A02 Security Misconfiguration | Browser rules (Content-Security-Policy and others) on every page. Error details are off by default. Internal folders and files are blocked from the web. Only GET and POST requests are accepted. The database port is open only to the same computer. | `lib/security.php`, `.htaccess`, `docker-compose.yml` |
| A03 Software Supply Chain Failures | All scripts and fonts are files in this project, nothing is loaded from other websites except the home page video. The main versions are fixed and recorded. | `assets/motion/vendor`, `docs/VERSIONS.md`, `Dockerfile` |
| A04 Cryptographic Failures | Passwords are hashed with bcrypt (cost 12), never stored plain. The session cookie is HttpOnly, SameSite=Lax and Secure on HTTPS, with HSTS. API keys live in the private `.env` file. | `lib/security.php`, `lib/auth.php`, `.env.example` |
| A05 Injection | Every query is a real prepared statement. Output goes through `e()`, and only scripts with the page's random code can run. Photo uploads accept JPG, PNG and WebP only (real file type checked) under random names. Report exports neutralise spreadsheet formulas. | `lib/db.php`, `lib/helpers.php`, `lib/security.php`, `inventory/item_edit.php` |
| A06 Insecure Design | Money and stock rules are enforced by the database. Overpaying is blocked. Prices always come from the database, never from the form. Sign ups, bookings, orders and payments have limits. The last active admin cannot be deactivated. | `db/schema_v8.sql`, `sales/*.php`, `customer/*.php` |
| A07 Authentication Failures | Limits per device, per account and per address. Easy passwords are refused. The same message and the same waiting time whether or not the email exists. New session ID at log in, signed out after 30 minutes idle or 12 hours. A password change logs out all other devices. | `login.php`, `lib/auth.php`, `lib/security.php` |
| A08 Software or Data Integrity Failures | The PayMongo webhook accepts a call only when its signature and time check out, then confirms the payment with PayMongo again. Every form has a CSRF token, and forms sent from other websites are blocked. Every stock change is logged. | `webhook_paymongo.php`, `lib/helpers.php` |
| A09 Security Logging and Alerting Failures | Log ins, wrong passwords, blocked attempts and account changes are saved, never a password. The admin reads them on the Security page, and the menu shows the warnings of the last 24 hours. | `admin/security.php`, `lib/security.php` |
| A10 Mishandling of Exceptional Conditions | Money and stock changes are saved completely or not at all (transactions). Unexpected errors show one plain page and the details go to the server log. | `lib/security.php`, `sales/*.php` |

**Not built:** two-factor log in, CAPTCHA, and a separate database user with fewer rights.
