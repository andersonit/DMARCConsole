#!/bin/bash
# DMARCConsole container entrypoint.
#
# When the database credentials AND a first-admin password are supplied
# via the environment, the install is completed headlessly by
# docker/install.php (schema/seed import into an empty database, first
# super_admin creation, bootstrap configs, setup lock) — the stack comes
# up ready to sign in. Without them, nothing is materialized and the web
# setup wizard at /setup/ remains available, exactly like a regular
# install.
set -e
APP=/var/www/html

if [ -n "$DMARC_DB_HOST" ] && [ -n "$DMARC_ADMIN_PASSWORD" ]; then
    php "$APP/docker/install.php"
    # Mirror environment-provided instance settings into admin_settings
    # so table-direct readers agree with the resolver (which prefers the
    # environment at runtime). Never fatal: a failed sync leaves the
    # runtime behaviour unchanged.
    php "$APP/docker/sync_env_settings.php" \
        || echo "entrypoint: environment settings sync failed (continuing; the environment still wins at runtime)"
fi

# The GeoIP databases are downloaded artifacts (not baked into the
# image). Fetch them on first start if missing; the nightly cron job
# keeps them current afterwards.
if [ ! -f "$APP/backend/GeoLite2-City.mmdb" ]; then
    mkdir -p "$APP/logs"
    echo "[$(date -u '+%Y-%m-%d %H:%M:%S UTC')] entrypoint: GeoIP databases missing, downloading" >> "$APP/logs/geoip.log"
    (cd "$APP" && php backend/update_geoip_databases.php --quiet) >> "$APP/logs/geoip.log" 2>&1 \
        || echo "entrypoint: GeoIP download failed (continuing; it retries nightly and can be run from the panel)" | tee -a "$APP/logs/geoip.log"
fi

exec /usr/bin/supervisord -c /etc/supervisor/dmarcconsole.conf
