# Deploying & Running DARA with Docker

DARA runs as a single Docker container (`PHP 8.3 + Apache + Python 3 XGBoost`) connected to a PostgreSQL database.

---

## Option A: Run Locally with Docker Compose

Requires [Docker Desktop](https://www.docker.com/products/docker-desktop/).

1. **Build and start the app + PostgreSQL:**
   ```powershell
   docker compose up -d --build
   ```
   *(Postgres is exposed on host port `5433` so it won't clash with a local Postgres on `5432`.)*

2. **Initialize the database (first time only):**
   ```powershell
   docker compose exec web bash db/init_all.sh
   ```
   This loads `schema_v8.sql` through `schema_v13.sql`, seeds accounts/items/images, generates 2-year history (`tools/generate_history.php`), and runs the initial XGBoost forecast (`ai/forecast.py`).

3. **Open the app:**
   Go to `http://localhost:8081` and log in with any seeded account (e.g. `admin@dara.test` / `password`).

4. **Useful commands:**
   ```powershell
   docker compose logs -f web                   # view PHP/Apache logs
   docker compose exec web php tools/send_notifications.php --dry
   docker compose exec web /opt/venv/bin/python ai/forecast.py
   docker compose down                          # stop containers (keeps DB data)
   docker compose down -v                       # stop and wipe DB + uploads volumes
   ```

---

## Option B: Deploy Online on Railway

### Step 1: Push Your Code to GitHub
```powershell
git add .
git commit -m "Update Docker setup for deployment"
git push
```
> `config.php` is gitignored and excluded in `.dockerignore`, so local secrets are never pushed.

### Step 2: Create the Web Service & PostgreSQL on Railway
1. Go to [railway.app](https://railway.app) → **New Project** → **Deploy from GitHub repo** → select your repo.
   - Railway automatically detects `Dockerfile` and builds the container.
2. On the same project canvas, click **+ Create** → **Database** → **Add PostgreSQL**.

### Step 3: Set Environment Variables
Open your web service → **Variables** tab and add:

```env
DATABASE_URL=${{Postgres.DATABASE_URL}}
DB_SSLMODE=prefer
TRUST_PROXY=1
BASE_URL=
APP_ORIGIN=https://your-railway-domain.up.railway.app
PAYMONGO_SECRET_KEY=sk_test_your_key_here
PAYMONGO_WEBHOOK_SECRET=whsec_your_secret_here
GEMINI_API_KEY=your_gemini_key_here
BREVO_API_KEY=your_brevo_key_here
BREVO_SENDER_EMAIL=your_verified_sender@example.com
BREVO_SENDER_NAME=DARA
SEMAPHORE_API_KEY=your_semaphore_key_here
SEMAPHORE_SENDER_NAME=DARA
```

*(Any API key you don't have yet can be left blank and added later.)*

### Step 4: Mount Persistent Volumes
Attach a Railway Volume for uploaded files:
- Product photos: `/var/www/html/assets/images/uploads`
- Private damage photos (optional second volume): `/var/www/html/storage/damage_photos`

### Step 5: Generate Public Domain & Initialize the Database
1. Web service → **Settings** → **Networking** → **Generate Domain** (port `8080`).
2. Copy the HTTPS URL into `APP_ORIGIN` in Step 3.
3. Open a shell inside the container via Railway CLI (`railway ssh`) and run once:
   ```bash
   ROTATE_SEED_PASSWORDS=1 bash db/init_all.sh
   ```
   *(Omit `ROTATE_SEED_PASSWORDS=1` if you want to keep the default `password` demo logins.)*

### Step 6: Optional Webhooks & Scheduled Jobs
- **PayMongo Webhook:** point to `https://<your-domain>/webhook_paymongo.php` for `checkout_session.payment.paid`.
- **Cron jobs** (run inside the container):
  - SMS queue: `php /var/www/html/tools/send_notifications.php`
  - Pending reservation expiry: `php /var/www/html/tools/expire_pending.php`
  - Damage photo retention cleanup: `php /var/www/html/tools/cleanup_damage_photos.php`

---

## Option C: Deploy Online on Render

1. Create a **PostgreSQL** database in Render and copy its **Internal Database URL**.
2. Click **New → Web Service → Docker** and connect your GitHub repo.
3. Add the environment variables from Step 3 above (`DATABASE_URL` = Internal Database URL, `DB_SSLMODE=require`).
4. Under **Disks**, mount a Persistent Disk at `/var/www/html/assets/images/uploads`.
5. Once live, open Render's **Shell** tab and run `bash db/init_all.sh`.

---

## Seeded Test Accounts

| Email | Role | Password |
|---|---|---|
| `admin@dara.test` | Admin | `password` |
| `sales@dara.test` | Sales Staff | `password` |
| `inventory@dara.test` | Inventory Staff | `password` |
| `delivery@dara.test` | Delivery Staff | `password` |
| `worker@dara.test` | Upholstery Worker | `password` |
| `juan@dara.test` | Customer | `password` |
| `maria@dara.test` | Customer | `password` |
