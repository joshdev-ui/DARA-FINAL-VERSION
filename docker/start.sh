#!/usr/bin/env bash
set -euo pipefail

# Railway / Render inject $PORT dynamically (default 8080).
APP_PORT="${PORT:-8080}"

sed -i -E "s/^Listen [0-9]+/Listen ${APP_PORT}/g" /etc/apache2/ports.conf
sed -i -E "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${APP_PORT}>/g" /etc/apache2/sites-available/000-default.conf

# Ensure only mpm_prefork is loaded (required by mod_php)
rm -f /etc/apache2/mods-enabled/mpm_event.* /etc/apache2/mods-enabled/mpm_worker.*
a2enmod mpm_prefork >/dev/null 2>&1 || true

# Ensure persistent upload and private damage-photo directories exist and are writable by Apache
mkdir -p /var/www/html/assets/images/uploads /var/www/html/storage/damage_photos
chown -R www-data:www-data /var/www/html/assets/images/uploads /var/www/html/storage/damage_photos || true

exec apache2-foreground
