#!/bin/sh
set -e

APP_DIR="/var/www/html/nimisto"

# ── Root-only setup ──────────────────────────────────────────────

# The production image carries its crontab. The dev stack mounts the source tree over an image
# without one and gets docker/crontab.
CRONTAB_DST="/etc/nimisto/crontab.prod"
if [ ! -f "$CRONTAB_DST" ]; then
    mkdir -p /etc/nimisto
    cp "$APP_DIR/docker/crontab" "$CRONTAB_DST"
fi

# Wait for MySQL to be ready.
# DATABASE_URL is a Symfony/DBAL URL (mysql://user:pass@host:port/db?opts)
# which PDO cannot parse directly – PDO expects "mysql:host=...;dbname=..."
# DSN form. We parse_url() the env value and reassemble.
DB_PROBE='
$url = getenv("DATABASE_URL");
if (!$url) { fwrite(STDERR, "DATABASE_URL not set\n"); exit(1); }
$p = parse_url($url);
if (!$p || empty($p["host"])) { fwrite(STDERR, "DATABASE_URL is not a valid URL\n"); exit(1); }
$dsn = sprintf("mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4",
    $p["host"], $p["port"] ?? 3306, ltrim($p["path"] ?? "", "/"));
try {
    new PDO($dsn, $p["user"] ?? null, isset($p["pass"]) ? rawurldecode($p["pass"]) : null,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3]);
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
'

echo "[entrypoint] Waiting for MySQL..."
MAX_TRIES=30
TRIES=0
while [ $TRIES -lt $MAX_TRIES ]; do
    if php -r "$DB_PROBE" 2>/dev/null; then
        break
    fi
    TRIES=$((TRIES + 1))
    echo "[entrypoint] MySQL not ready, attempt $TRIES/$MAX_TRIES..."
    sleep 3
done
if [ $TRIES -eq $MAX_TRIES ]; then
    echo "[entrypoint] ERROR: MySQL did not become ready in time. Last error:"
    php -r "$DB_PROBE" || true
    exit 1
fi
echo "[entrypoint] MySQL is ready"

# Run migrations
echo "[entrypoint] Running database migrations..."
cd "$APP_DIR" && php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration

# Regenerate the PowerDNS AXFR allow-list from the NS servers in the database.
# Without this, a fresh deploy (or any restart before an NS-server change is
# made in the panel) leaves /shared/axfr-ips.conf absent, so the PowerDNS
# container falls back to allow-axfr-ips=127.0.0.1 and REFUSES zone transfers
# to every slave NS server – zones never propagate. The command is idempotent
# (no-op when already in sync) and safe to run on every boot.
echo "[entrypoint] Syncing PowerDNS AXFR allow-list from NS servers..."
# Make the shared dir www-data-owned so php-fpm (www-data) can rewrite the file
# later when NS servers change in the panel; we generate it here as root.
chown www-data:www-data /shared 2>/dev/null || true
cd "$APP_DIR" && php bin/console app:pdns:sync-axfr || echo "[entrypoint] WARN: AXFR sync failed (continuing)"
chown www-data:www-data /shared/axfr-ips.conf 2>/dev/null || true

# Clear and warm up cache
echo "[entrypoint] Warming up cache..."
cd "$APP_DIR" && php bin/console cache:clear --env="${APP_ENV:-prod}"

# Fix permissions – ensure www-data owns writable dirs
chown -R www-data:www-data "$APP_DIR/var" 2>/dev/null || true
chown -R www-data:www-data /var/log/supervisor 2>/dev/null || true
chown -R www-data:www-data /var/log/nimisto-cron.log 2>/dev/null || true
touch /var/log/nimisto-cron.log && chown www-data:www-data /var/log/nimisto-cron.log

# ── Start services ───────────────────────────────────────────────
# supervisord stays as root (PID 1, process manager) so that opening
# /dev/stdout for child processes works reliably; each [program] block
# in supervisord.conf has its own `user=www-data` line so the actual
# php-fpm and cron processes still run as www-data (non-root).

echo "[entrypoint] Starting supervisor..."
exec supervisord -c /etc/supervisord.conf
