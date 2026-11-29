#!/bin/bash
# Duhok Forum - Apache entrypoint
# Render sets $PORT (e.g. 10000); make Apache listen on it.
set -e

PORT="${PORT:-8080}"

# Rewrite Apache listen port (replace default ports.conf to avoid :80 conflict)
printf 'Listen %s\n' "${PORT}" > /etc/apache2/ports.conf
# Catch-all vhost so any Listen port (Render injects $PORT) is served
sed -ri "s/<VirtualHost \*:80>/<VirtualHost *>/" \
    /etc/apache2/sites-available/000-default.conf 2>/dev/null || true
if [ -L /etc/apache2/sites-enabled/000-default.conf ]; then
    sed -ri "s/<VirtualHost \*:80>/<VirtualHost *>/" \
        /etc/apache2/sites-enabled/000-default.conf 2>/dev/null || true
fi
# Also fix ServerName warnings
echo "ServerName localhost" > /etc/apache2/conf-available/duhok-servername.conf
a2enconf duhok-servername >/dev/null 2>&1 || true

# Run pending PostgreSQL auto-install when DB is reachable (optional, no-op otherwise)
if [ -n "${DATABASE_URL:-}" ] && [ "${DF_AUTO_INSTALL:-0}" = "1" ]; then
    echo "DF_AUTO_INSTALL=1 set; forum install must be completed via /install once."
fi

echo "Duhok Forum starting on port ${PORT} (db driver: ${DB_DRIVER:-from DATABASE_URL/mysql default})"
exec apache2-foreground
