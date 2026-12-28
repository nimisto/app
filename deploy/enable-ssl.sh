#!/bin/bash
# ===========================================
# Nimisto – Enable SSL (promote IP-bootstrap → Let's Encrypt)
# ===========================================
# Run this after install.sh completed in IP-bootstrap mode AND the domain
# now resolves to this server. It:
#
#   1. Verifies the domain points to this server's public IP
#   2. Obtains a Let's Encrypt certificate for the panel, API, and get subdomains
#   3. Replaces the self-signed cert in certs/
#   4. Updates APP_URL in .env from https://<IP> to https://<domain>
#   5. Reloads Nginx (no downtime for already-served requests)
#   6. Installs the cert auto-renewal cron entry
#   7. Removes the .ip-bootstrap marker
#
# Usage:
#   ./enable-ssl.sh                 – interactive, reads state from .ip-bootstrap
#   ./enable-ssl.sh --yes           – non-interactive
#   ./enable-ssl.sh --no-cron-renewal  – skip the auto-renewal cron entry
#   ./enable-ssl.sh --force         – skip the "domain resolves here" pre-check
#                                     (use only if you're certain DNS is correct
#                                     but resolvers are slow to update)

set -euo pipefail

# On production this script ships at the archive root (alongside .env and
# docker/), so INSTALL_DIR is its own directory.
INSTALL_DIR="$(cd "$(dirname "$0")" && pwd)"

# env_set
if [ -f "$INSTALL_DIR/lib-env.sh" ]; then
    # shellcheck source=lib-env.sh
    . "$INSTALL_DIR/lib-env.sh"
else
    echo "Error: lib-env.sh not found next to enable-ssl.sh" >&2
    exit 1
fi

RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
CYAN='\033[0;36m'
BOLD='\033[1m'
NC='\033[0m'

info()   { echo -e "${GREEN}[INFO]${NC} $*"; }
warn()   { echo -e "${YELLOW}[WARN]${NC} $*"; }
error()  { echo -e "${RED}[ERROR]${NC} $*"; }
header() { echo -e "\n${CYAN}${BOLD}$*${NC}"; }

ASSUME_YES=0
SKIP_CRON=0
FORCE=0

while [ $# -gt 0 ]; do
    case "$1" in
        -y|--yes)          ASSUME_YES=1; shift ;;
        --no-cron-renewal) SKIP_CRON=1; shift ;;
        --force)           FORCE=1; shift ;;
        -h|--help)
            sed -n '2,24p' "$0" | sed 's/^# \{0,1\}//'
            exit 0
            ;;
        *)
            error "Unknown argument: $1"
            exit 1
            ;;
    esac
done

cd "$INSTALL_DIR"

if [ "$(id -u)" -eq 0 ]; then
    SUDO=""
else
    SUDO="sudo"
fi

# ===========================================
# Preconditions
# ===========================================

if [ ! -f .ip-bootstrap ]; then
    error "No .ip-bootstrap marker found in $INSTALL_DIR."
    echo "  enable-ssl.sh is meant for installs that ran in IP-bootstrap mode."
    echo "  If you already have a Let's Encrypt cert, nothing to do."
    echo "  If you installed with --no-ssl, supply your own certs in certs/."
    exit 1
fi

if [ ! -f .env ]; then
    error ".env not found in $INSTALL_DIR – was install.sh run?"
    exit 1
fi

# shellcheck disable=SC1091
. .ip-bootstrap

if [ -z "${DOMAIN:-}" ] || [ -z "${ADMIN_EMAIL:-}" ] || [ -z "${SERVER_PUBLIC_IP:-}" ]; then
    error ".ip-bootstrap is missing required values (DOMAIN, ADMIN_EMAIL, SERVER_PUBLIC_IP)."
    exit 1
fi

# ===========================================
# DNS resolution check
# ===========================================

header "Verifying DNS for ${DOMAIN}..."

resolve_a() {
    local d="$1"
    if command -v dig &>/dev/null; then
        dig +short +time=3 +tries=1 @1.1.1.1 "$d" A 2>/dev/null | grep -E '^[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+$' | head -n1
    elif command -v host &>/dev/null; then
        host -t A "$d" 1.1.1.1 2>/dev/null | awk '/has address/ {print $NF; exit}'
    elif command -v getent &>/dev/null; then
        getent ahostsv4 "$d" 2>/dev/null | awk 'NR==1 {print $1}'
    fi
}

dns_ok=1
for sub in "" "api." "get."; do
    fqdn="${sub}${DOMAIN}"
    got=$(resolve_a "$fqdn" || true)
    if [ -z "$got" ]; then
        warn "${fqdn} does not have an A record yet."
        dns_ok=0
    elif [ "$got" != "$SERVER_PUBLIC_IP" ]; then
        warn "${fqdn} resolves to ${got}, but this server is ${SERVER_PUBLIC_IP}."
        dns_ok=0
    else
        info "${fqdn} → ${got} ✓"
    fi
done

if [ $dns_ok -eq 0 ] && [ $FORCE -eq 0 ]; then
    error "DNS is not fully in place. Fix the records above (or wait for propagation),"
    error "then re-run. To bypass this check entirely, pass --force."
    exit 1
fi

# ===========================================
# certbot
# ===========================================

header "Obtaining Let's Encrypt certificate..."

if ! command -v certbot &>/dev/null; then
    info "Installing certbot..."
    ${SUDO:+sudo }apt-get update -qq
    ${SUDO:+sudo }apt-get install -y -qq certbot
fi

# certbot --standalone needs port 80 free. Stop nginx for the brief duration
# of the challenge, then restart it. The self-signed cert continues to serve
# traffic on 443 until nginx restart.
header "Pausing Nginx for HTTP-01 challenge..."
docker compose stop nginx >/dev/null 2>&1 || true

CERTBOT_OK=0
# --expand so re-running on an existing install picks up a newly added name
# instead of certbot reusing the narrower certificate.
if ${SUDO:+sudo }certbot certonly --standalone --non-interactive --expand \
    --agree-tos --email "$ADMIN_EMAIL" \
    -d "$DOMAIN" -d "api.${DOMAIN}" -d "get.${DOMAIN}"; then
    CERTBOT_OK=1
fi

if [ $CERTBOT_OK -eq 0 ]; then
    warn "certbot failed; restarting Nginx with the existing self-signed cert."
    docker compose start nginx >/dev/null 2>&1 || true
    error "Failed to obtain SSL certificate. The self-signed cert remains in place."
    echo "  Common causes:"
    echo "    - DNS not fully propagated (wait, then re-run; or use --force)"
    echo "    - Port 80 blocked by firewall (check ufw / cloud security groups)"
    echo "    - Let's Encrypt rate limit exceeded (try later, or use --staging)"
    exit 1
fi

CERT_DIR="/etc/letsencrypt/live/${DOMAIN}"
${SUDO:+sudo }cp "${CERT_DIR}/fullchain.pem" certs/
${SUDO:+sudo }cp "${CERT_DIR}/privkey.pem" certs/
${SUDO:+sudo }chown "$(id -u):$(id -g)" certs/*.pem
info "Let's Encrypt certificate installed"

# ===========================================
# Update APP_URL
# ===========================================

header "Updating APP_URL in .env..."

if grep -qE '^APP_URL=' .env; then
    env_set .env APP_URL "https://${DOMAIN}"
    info "APP_URL set to https://${DOMAIN}"
else
    env_set .env APP_URL "https://${DOMAIN}"
    warn "APP_URL was missing from .env; appended it."
fi

# ===========================================
# Restart Nginx + clear Symfony cache
# ===========================================

header "Restarting with the new certificate and address..."
# nginx reads the certificate at start; php takes APP_URL from its environment and is recreated.
docker compose up -d >/dev/null
docker compose restart nginx >/dev/null
info "The panel is back up on https://${DOMAIN}."

# ===========================================
# Auto-renewal cron
# ===========================================

if [ $SKIP_CRON -eq 0 ]; then
    header "Configuring certificate auto-renewal..."

    # certbot runs any executable in /etc/letsencrypt/renewal-hooks/{pre,post,deploy}
    # on EVERY `certbot renew` (our cron, the apt-shipped certbot timer, a manual run,
    # or --dry-run), not just one specific cron line. The standalone authenticator
    # needs port 80, which the nginx container holds, so:
    #   pre    stop nginx to free port 80 for the HTTP-01 challenge
    #   deploy copy the renewed cert into the nginx cert mount (only on success)
    #   post   start nginx again (runs even if renewal failed, so nginx always returns)
    # This makes renewal correct for any invocation, so the cron line stays bare.
    HOOK_DIR=/etc/letsencrypt/renewal-hooks
    ${SUDO:+sudo }mkdir -p "$HOOK_DIR/pre" "$HOOK_DIR/post" "$HOOK_DIR/deploy"

    ${SUDO:+sudo }tee "$HOOK_DIR/pre/nimisto-stop-nginx.sh" >/dev/null << 'HOOKEOF'
#!/bin/bash
docker stop nimisto_nginx
HOOKEOF

    ${SUDO:+sudo }tee "$HOOK_DIR/post/nimisto-start-nginx.sh" >/dev/null << 'HOOKEOF'
#!/bin/bash
docker start nimisto_nginx
HOOKEOF

    ${SUDO:+sudo }tee "$HOOK_DIR/deploy/nimisto-install-cert.sh" >/dev/null << HOOKEOF
#!/bin/bash
cp /etc/letsencrypt/live/${DOMAIN}/fullchain.pem "${INSTALL_DIR}/certs/"
cp /etc/letsencrypt/live/${DOMAIN}/privkey.pem  "${INSTALL_DIR}/certs/"
HOOKEOF

    ${SUDO:+sudo }chmod +x "$HOOK_DIR/pre/nimisto-stop-nginx.sh" \
                          "$HOOK_DIR/post/nimisto-start-nginx.sh" \
                          "$HOOK_DIR/deploy/nimisto-install-cert.sh"

    CRON_LINE="0 3,15 * * * certbot renew --quiet"
    # `crontab -l` exits 1 when the user has no crontab at all, which is the normal
    # state of a fresh server. Without the `|| true`, set -e kills the subshell
    # before the echo, so `crontab -` installs an empty crontab and pipefail then
    # aborts the script - leaving the certificate with no renewal schedule and the
    # .ip-bootstrap marker in place.
    if ! ${SUDO:+sudo }crontab -l 2>/dev/null | grep -qF "certbot renew"; then
        (${SUDO:+sudo }crontab -l 2>/dev/null || true; echo "$CRON_LINE") | ${SUDO:+sudo }crontab -
        info "Certificate auto-renewal cron added (twice daily)"
    else
        info "Certificate auto-renewal cron already exists"
    fi
fi

# ===========================================
# Cleanup marker
# ===========================================

rm -f .ip-bootstrap
info "Removed .ip-bootstrap marker."

echo ""
echo "============================================="
echo -e "  ${GREEN}${BOLD}SSL enabled. Nimisto is now live at https://${DOMAIN}${NC}"
echo "============================================="
echo ""
echo "  Verify:"
echo "    curl -sI https://${DOMAIN}     – should return 200 with HSTS"
echo "    curl -sI https://api.${DOMAIN} – should return a valid API response"
echo ""
