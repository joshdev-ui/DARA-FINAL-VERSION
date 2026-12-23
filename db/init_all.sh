#!/usr/bin/env bash
# One-command database bootstrap for a fresh PostgreSQL instance.
# Usage (inside Railway/Render shell or locally with DATABASE_URL set):
#   bash db/init_all.sh
set -euo pipefail

if [[ -z "${DATABASE_URL:-}" ]]; then
    echo "Error: DATABASE_URL is not set." >&2
    exit 1
fi

echo "==> Loading schema v8, v9, v10, v11, v12, v13..."
psql "$DATABASE_URL" -v ON_ERROR_STOP=1 -f db/schema_v8.sql
psql "$DATABASE_URL" -v ON_ERROR_STOP=1 -f db/schema_v9.sql
psql "$DATABASE_URL" -v ON_ERROR_STOP=1 -f db/schema_v10.sql
psql "$DATABASE_URL" -v ON_ERROR_STOP=1 -f db/schema_v11.sql
psql "$DATABASE_URL" -v ON_ERROR_STOP=1 -f db/schema_v12.sql
psql "$DATABASE_URL" -v ON_ERROR_STOP=1 -f db/schema_v13.sql

echo "==> Loading seed accounts, items, and images..."
psql "$DATABASE_URL" -v ON_ERROR_STOP=1 -f db/seed.sql
psql "$DATABASE_URL" -v ON_ERROR_STOP=1 -f db/seed_images.sql

echo "==> Generating 2-year historical orders for AI forecasting..."
php tools/generate_history.php

echo "==> Running initial XGBoost demand forecast..."
"${PYTHON_BIN:-python3}" ai/forecast.py

# On a public site, also replace the seeded demo passwords (all "password").
if [[ "${ROTATE_SEED_PASSWORDS:-}" == "1" ]]; then
    echo "==> Replacing seeded passwords (each is shown once - save them now)..."
    php db/rotate_seed_passwords.php
fi

echo "==> Done! DARA database is initialized and ready."
