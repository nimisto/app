#!/bin/bash
# ===========================================
# Nimisto – Installer
# ===========================================
# One command to bring up a fresh Nimisto instance on a clean Ubuntu/Debian
# server: it prepares the host (installs Docker + certbot + ufw, frees port 53,
# opens the firewall, enables Docker IPv6) and then configures and starts the
# stack. Host preparation needs root; the installer re-execs itself under sudo
# when run unprivileged. Works in two modes:
#
#   Interactive  (default)            – asks for domain, email, password, etc.
#   Non-interactive (--yes)           – all params via flags, suitable for CI
#                                       or cloud-init. Missing optional params
#                                       are auto-generated; missing required
#                                       ones cause a clean error.
#
# Usage:
#   ./install.sh                                                       interactive
#   ./install.sh --domain=dns.example.com --email=admin@... --yes      non-interactive
#   ./install.sh --skip-prep                                           skip host prep (Docker ready)
#
# Required when --yes is set:
#   --domain=DOMAIN
#   --email=EMAIL
#
# Optional flags:
#   --password=PASS         visible in the process list; NIMISTO_ADMIN_PASSWORD in the environment
#                           is not. Admin password (>= 10 chars, mixed case + digit + special).
#                           If omitted with --yes, a strong password is generated and
#                           printed at the end.
#   --smtp-host=HOST        SMTP server. If omitted, MAILER_DSN=null:// (configure later in UI).
#   --smtp-port=PORT        default 587
#   --smtp-user=USER
#   --smtp-pass=PASS        or NIMISTO_SMTP_PASS in the environment
#   --dns-ipv4=IP           bind the DNS server (port 53) to a dedicated host IPv4
#   --dns-ipv6=IP           and/or IPv6 (dual-stack), instead of all interfaces.
#   --panel-ipv4=IP         bind the panel/web (80/443) to a dedicated host IPv4
#   --panel-ipv6=IP         and/or IPv6.
#   --dns-ip=IP             shorthand: one IP, routed to v4/v6 by the address.
#   --panel-ip=IP           Written to compose.override.yml + .env before
#                           first start; change later with ./configure-network.sh.
#                           Interactive installs are prompted when >1 host IP is
#                           detected. IPv6 needs Docker ip6tables (host prep sets it).
#   --image-prefix=PREFIX   registry the images are pulled from, with a trailing slash. If
#                           omitted, they are built from this clone (a few minutes).
#   --no-ssl                skip Let's Encrypt AND skip self-signed cert (admin
#                           will drop their own certs into certs/).
#   --ip-bootstrap          force IP-bootstrap mode: skip Let's Encrypt, install
#                           a self-signed cert valid for the server's public IP
#                           + domain, and write APP_URL=https://<IP>. The panel
#                           is then reachable at https://<server-ip>/ via the
#                           self-signed cert (browser warning expected) until
#                           DNS is configured. Run ./enable-ssl.sh once the
#                           domain resolves to this server to promote to a real
#                           Let's Encrypt cert and switch APP_URL to the domain.
#                           Auto-enabled when the domain does not yet resolve
#                           to this server's public IP.
#   --no-cron-renewal       skip cron entry for cert auto-renewal
#   --skip-prep             skip host preparation (Docker/certbot/ufw/port 53);
#                           use on hosts that already have Docker set up.
#   --yes, -y               assume "yes" for all confirmations

set -euo pipefail

INSTALL_DIR="$(cd "$(dirname "$0")" && pwd)"

# Shared network-binding helpers (nb_* functions).
. "$INSTALL_DIR/lib-netbind.sh"
# app_readable and panel_answers.
. "$INSTALL_DIR/lib-env.sh"

# Colors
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

generate_secret() {
    openssl rand -hex "$1"
}

# Percent-encode $1 for use inside a URL, byte by byte.
urlencode() {
    local LC_ALL=C i c out=""
    for (( i = 0; i < ${#1}; i++ )); do
        c="${1:i:1}"
        case "$c" in
            [a-zA-Z0-9._~-]) out+="$c" ;;
            # A byte above 127 comes out negative on some versions of bash.
            *) printf -v c '%d' "'$c"; printf -v c '%%%02X' $(( c & 255 )); out+="$c" ;;
        esac
    done
    printf '%s' "$out"
}

# Generate a password that passes ValidationHelper::validatePasswordStrength
# (>=10 chars, lower + upper + digit + special, not on common-list).
generate_password() {
    # 32 hex chars + a forced uppercase letter + digit + special. Random enough,
    # cheap to produce, no dependency on /dev/urandom-only tools.
    local base
    base=$(openssl rand -hex 16)
    echo "Nm-${base}!"
}

# Best-effort public IP detection.
# Tries external services first (correct from behind NAT); falls back to the
# host's primary outbound interface. Returns empty string if nothing works.
detect_public_ip() {
    local ip=""
    for url in "https://api.ipify.org" "https://ifconfig.me" "https://icanhazip.com"; do
        ip=$(curl -fsS --max-time 5 "$url" 2>/dev/null | tr -d '[:space:]') || ip=""
        if echo "$ip" | grep -qE '^[0-9]{1,3}(\.[0-9]{1,3}){3}$'; then
            echo "$ip"
            return 0
        fi
    done
    # Fallback: primary interface (works when no NAT is in front)
    ip=$(ip -4 route get 1.1.1.1 2>/dev/null | awk '{for(i=1;i<=NF;i++) if($i=="src"){print $(i+1); exit}}' || true)
    if echo "$ip" | grep -qE '^[0-9]{1,3}(\.[0-9]{1,3}){3}$'; then
        echo "$ip"
        return 0
    fi
    echo ""
    return 1
}

# Resolve $1 (domain) to an A record using public resolvers (not /etc/hosts,
# which a fresh installer host won't have entries for). Echoes the first A
# record or empty.
resolve_domain() {
    local domain="$1"
    local result=""
    if command -v dig &>/dev/null; then
        result=$(dig +short +time=3 +tries=1 @1.1.1.1 "$domain" A 2>/dev/null | grep -E '^[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+$' | head -n1)
    elif command -v host &>/dev/null; then
        result=$(host -t A "$domain" 1.1.1.1 2>/dev/null | awk '/has address/ {print $NF; exit}')
    elif command -v getent &>/dev/null; then
        result=$(getent ahostsv4 "$domain" 2>/dev/null | awk 'NR==1 {print $1}')
    fi
    echo "$result"
}

# Generate a self-signed cert valid for both the server's public IP and the
# domain (+ api.<domain>, get.<domain>). 10-year validity – this cert is a
# bootstrap stopgap until enable-ssl.sh swaps in Let's Encrypt; it doesn't
# need to be short-lived.
generate_self_signed_cert() {
    local cert_dir="$1"
    local domain="$2"
    local ip="$3"
    local san="DNS:${domain},DNS:api.${domain},DNS:get.${domain}"
    if [ -n "$ip" ]; then
        san="${san},IP:${ip}"
    fi
    mkdir -p "$cert_dir"
    openssl req -x509 -nodes -newkey rsa:2048 \
        -keyout "${cert_dir}/privkey.pem" \
        -out "${cert_dir}/fullchain.pem" \
        -days 3650 \
        -subj "/CN=${domain}" \
        -addext "subjectAltName=${san}" \
        -addext "basicConstraints=CA:FALSE" \
        -addext "keyUsage=digitalSignature,keyEncipherment" \
        -addext "extendedKeyUsage=serverAuth" \
        2>/dev/null
}

# ===========================================
# Parse args
# ===========================================

DOMAIN=""
ADMIN_EMAIL=""
IMAGE_PREFIX=""
ADMIN_PASSWORD="${NIMISTO_ADMIN_PASSWORD:-}"
SMTP_HOST=""
SMTP_PORT="587"
SMTP_USER=""
SMTP_PASS="${NIMISTO_SMTP_PASS:-}"
SKIP_SSL=0
SKIP_CRON=0
SKIP_PREP=0
ASSUME_YES=0
IP_BOOTSTRAP=0
IP_BOOTSTRAP_FORCED=0
DNS_V4=""
DNS_V6=""
PANEL_V4=""
PANEL_V6=""

# Original CLI args, captured so prepare_host() can re-exec the whole installer
# under sudo when host preparation needs root.
ORIG_ARGS=("$@")

# Route a bare --dns-ip/--panel-ip value into the right family slot.
route_bind_ip() { # $1=dns|panel  $2=ip
    local fam; fam=$(nb_ip_family "$2")
    case "$1:$fam" in
        dns:4)   DNS_V4="$2" ;;
        dns:6)   DNS_V6="$2" ;;
        panel:4) PANEL_V4="$2" ;;
        panel:6) PANEL_V6="$2" ;;
        *) echo "Error: '$2' is not a valid IPv4/IPv6 address" >&2; exit 1 ;;
    esac
}

while [ $# -gt 0 ]; do
    case "$1" in
        --domain=*)       DOMAIN="${1#*=}"; shift ;;
        --domain)         DOMAIN="$2"; shift 2 ;;
        --email=*)        ADMIN_EMAIL="${1#*=}"; shift ;;
        --email)          ADMIN_EMAIL="$2"; shift 2 ;;
        --password=*)     ADMIN_PASSWORD="${1#*=}"; shift ;;
        --password)       ADMIN_PASSWORD="$2"; shift 2 ;;
        --smtp-host=*)    SMTP_HOST="${1#*=}"; shift ;;
        --smtp-host)      SMTP_HOST="$2"; shift 2 ;;
        --smtp-port=*)    SMTP_PORT="${1#*=}"; shift ;;
        --smtp-port)      SMTP_PORT="$2"; shift 2 ;;
        --smtp-user=*)    SMTP_USER="${1#*=}"; shift ;;
        --smtp-user)      SMTP_USER="$2"; shift 2 ;;
        --smtp-pass=*)    SMTP_PASS="${1#*=}"; shift ;;
        --smtp-pass)      SMTP_PASS="$2"; shift 2 ;;
        --dns-ipv4=*)     DNS_V4="${1#*=}"; shift ;;
        --dns-ipv4)       DNS_V4="$2"; shift 2 ;;
        --dns-ipv6=*)     DNS_V6="${1#*=}"; shift ;;
        --dns-ipv6)       DNS_V6="$2"; shift 2 ;;
        --panel-ipv4=*)   PANEL_V4="${1#*=}"; shift ;;
        --panel-ipv4)     PANEL_V4="$2"; shift 2 ;;
        --panel-ipv6=*)   PANEL_V6="${1#*=}"; shift ;;
        --panel-ipv6)     PANEL_V6="$2"; shift 2 ;;
        --dns-ip=*)       route_bind_ip dns "${1#*=}"; shift ;;
        --dns-ip)         route_bind_ip dns "$2"; shift 2 ;;
        --panel-ip=*)     route_bind_ip panel "${1#*=}"; shift ;;
        --panel-ip)       route_bind_ip panel "$2"; shift 2 ;;
        --image-prefix=*) IMAGE_PREFIX="${1#*=}"; shift ;;
        --image-prefix)   IMAGE_PREFIX="$2"; shift 2 ;;
        --no-ssl)         SKIP_SSL=1; shift ;;
        --ip-bootstrap)   IP_BOOTSTRAP=1; IP_BOOTSTRAP_FORCED=1; shift ;;
        --no-cron-renewal) SKIP_CRON=1; shift ;;
        --skip-prep)      SKIP_PREP=1; shift ;;
        -y|--yes)         ASSUME_YES=1; shift ;;
        -h|--help)
            sed -n '2,/^set -euo/{/^#/p;}' "$0" | sed 's/^# \{0,1\}//'
            exit 0
            ;;
        *)
            error "Unknown argument: $1 (use --help)"
            exit 1
            ;;
    esac
done

# Auto-generated password is printed at the end so the operator can capture it.
PASSWORD_AUTOGEN=0
if [ -z "$ADMIN_PASSWORD" ] && [ $ASSUME_YES -eq 1 ]; then
    ADMIN_PASSWORD=$(generate_password)
    PASSWORD_AUTOGEN=1
fi

# ===========================================
# Pre-flight: prepare the host + check prerequisites
# ===========================================

if [ -f "$INSTALL_DIR/.env" ]; then
    error "Nimisto is already configured (.env exists)."
    echo "  To reinstall: remove .env first ('rm $INSTALL_DIR/.env') – note this loses generated secrets."
    echo "  For a normal update, use ./update.sh <tag>."
    exit 1
fi

# Prepare the host: install Docker + certbot + ufw + jq, enable IPv6 published
# ports, free port 53 from systemd-resolved, open the firewall. Idempotent and
# safe to re-run. Needs root, so the whole installer re-execs under sudo when
# invoked unprivileged. Skip with --skip-prep on hosts that already have Docker
# set up (managed images, or a second install run).
prepare_host() {
    if [ "$(id -u)" -ne 0 ]; then
        info "Host preparation needs root – elevating with sudo..."
        # sudo logs its command line, so the passwords travel in the environment.
        local args=() skip=0 a
        for a in "${ORIG_ARGS[@]}"; do
            if [ "$skip" -eq 1 ]; then skip=0; continue; fi
            case "$a" in
                --password|--smtp-pass) skip=1 ;;
                --password=*|--smtp-pass=*) ;;
                *) args+=("$a") ;;
            esac
        done
        # A generated password is generated again there: only that run can print it.
        [ "$PASSWORD_AUTOGEN" -eq 1 ] || export NIMISTO_ADMIN_PASSWORD="$ADMIN_PASSWORD"
        export NIMISTO_SMTP_PASS="$SMTP_PASS"
        # By name: the sudo of newer Ubuntu releases (sudo-rs) ignores -E.
        exec sudo --preserve-env=NIMISTO_ADMIN_PASSWORD,NIMISTO_SMTP_PASS,SERVER_PUBLIC_IP,http_proxy,https_proxy,no_proxy \
            "$0" "${args[@]}"
    fi

    if [ ! -f /etc/os-release ]; then
        error "Cannot detect OS (no /etc/os-release). Only Ubuntu/Debian are supported."; exit 1
    fi
    # shellcheck disable=SC1091
    . /etc/os-release
    case "${ID:-}" in
        ubuntu) DOCKER_REPO=ubuntu ;;
        debian) DOCKER_REPO=debian ;;
        *) error "Unsupported distro: ${ID:-unknown}. This installer supports Ubuntu/Debian."; exit 1 ;;
    esac

    if [ $ASSUME_YES -eq 0 ]; then
        echo ""
        echo "Host preparation will (idempotent):"
        echo "  - apt update; install docker-ce, docker-compose-plugin, certbot, ufw, jq, openssl"
        echo "  - enable Docker + IPv6 published ports (ip6tables, when the host has IPv6)"
        echo "  - free port 53 from systemd-resolved if it is occupying it"
        echo "  - open ufw 22, 53, 80, 443 (offers to enable ufw)"
        echo "  Pass --skip-prep to skip this if Docker is already set up."
        read -rp "Proceed with host preparation? [Y/n] " PREP_OK
        case "${PREP_OK:-Y}" in
            [Nn]|[Nn][Oo]|[Нн]|[Нн][Ее][Тт])
                error "Host preparation declined. Re-run with --skip-prep once the host is ready."; exit 1 ;;
        esac
    fi

    export DEBIAN_FRONTEND=noninteractive
    header "Host prep: system packages..."
    apt-get update -qq
    apt-get install -y -qq ca-certificates curl gnupg lsb-release openssl jq
    info "Base packages installed"

    header "Host prep: Docker..."
    if command -v docker &>/dev/null && docker compose version &>/dev/null; then
        info "Docker already installed: $(docker --version)"
    else
        install -m 0755 -d /etc/apt/keyrings
        curl -fsSL "https://download.docker.com/linux/${DOCKER_REPO}/gpg" -o /etc/apt/keyrings/docker.asc
        chmod a+r /etc/apt/keyrings/docker.asc
        ARCH=$(dpkg --print-architecture)
        echo "deb [arch=${ARCH} signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/${DOCKER_REPO} ${VERSION_CODENAME} stable" \
            > /etc/apt/sources.list.d/docker.list
        apt-get update -qq
        apt-get install -y -qq docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
        info "Installed: $(docker --version)"
    fi
    systemctl enable --now docker

    # IPv6 published ports (ip6tables) so DNS/panel can bind IPv6 host addresses
    # (dual-stack – see configure-network.sh). Only when the host has a global
    # IPv6 address (enabling it on an IPv6-less host can stop the daemon), and
    # reverts if Docker fails to restart. Idempotent.
    if ip -6 addr show scope global 2>/dev/null | grep -q 'inet6'; then
        local dj=/etc/docker/daemon.json
        mkdir -p /etc/docker
        [ -f "$dj" ] || echo '{}' > "$dj"
        if [ "$(jq -r '.ip6tables // empty' "$dj" 2>/dev/null)" = "true" ]; then
            info "Docker IPv6 published ports already enabled (ip6tables:true)"
        else
            cp "$dj" "${dj}.bak.prep"
            local t; t=$(mktemp)
            if jq '. + {"ip6tables": true}' "$dj" > "$t" 2>/dev/null; then
                mv "$t" "$dj"
                info "Enabling Docker IPv6 published ports (ip6tables) – restarting docker"
                if systemctl restart docker && docker info >/dev/null 2>&1; then
                    info "Docker IPv6 published ports enabled"
                else
                    warn "Docker failed to start with ip6tables – reverting daemon.json"
                    mv "${dj}.bak.prep" "$dj"; systemctl restart docker || true
                fi
            else
                rm -f "$t"; warn "Could not update $dj automatically; set '\"ip6tables\": true' manually for IPv6 binding."
            fi
            rm -f "${dj}.bak.prep"
        fi
    else
        info "No global IPv6 on this host – leaving Docker ip6tables at default (IPv4-only)."
    fi

    header "Host prep: Let's Encrypt client..."
    if command -v certbot &>/dev/null; then
        info "certbot already installed: $(certbot --version 2>&1 | head -1)"
    else
        apt-get install -y -qq certbot; info "Installed: $(certbot --version 2>&1 | head -1)"
    fi

    header "Host prep: port 53 availability..."
    local busy=0
    ss -tlnp 2>/dev/null | grep -q ':53 ' && busy=1
    ss -ulnp 2>/dev/null | grep -q ':53 ' && busy=1
    if [ $busy -eq 1 ]; then
        if systemctl is-active --quiet systemd-resolved; then
            warn "systemd-resolved is using port 53 – disabling it"
            systemctl stop systemd-resolved; systemctl disable systemd-resolved
            if [ -L /etc/resolv.conf ]; then
                rm -f /etc/resolv.conf
                printf 'nameserver 1.1.1.1\nnameserver 8.8.8.8\n' > /etc/resolv.conf
            fi
            info "systemd-resolved disabled; /etc/resolv.conf -> 1.1.1.1, 8.8.8.8"
        else
            error "Port 53 is occupied by something other than systemd-resolved:"
            ss -tlnp | grep ':53 ' || true; ss -ulnp | grep ':53 ' || true
            exit 1
        fi
    else
        info "Port 53 is free"
    fi

    header "Host prep: firewall (ufw)..."
    command -v ufw &>/dev/null || apt-get install -y -qq ufw
    for RULE in "22/tcp" "53/tcp" "53/udp" "80/tcp" "443/tcp"; do
        ufw allow "$RULE" >/dev/null 2>&1 || true
    done
    if ufw status 2>/dev/null | grep -q "Status: active"; then
        info "ufw active; rules updated for 22, 53, 80, 443"
    elif [ $ASSUME_YES -eq 1 ]; then
        warn "ufw installed but inactive – rules staged. Enable later: sudo ufw enable"
    else
        read -rp "Enable ufw now? (activates firewall with the rules above) [y/N] " EN
        case "${EN:-N}" in
            [Yy]|[Yy][Ee][Ss]|[Дд]|[Дд][Аа]) ufw --force enable; info "ufw enabled" ;;
            *) warn "ufw left inactive; rules staged. Enable later: sudo ufw enable" ;;
        esac
    fi

    info "Host preparation complete."
}

if [ $SKIP_PREP -eq 0 ]; then
    prepare_host
else
    info "Skipping host preparation (--skip-prep)."
fi

# Root / sudo detection for the app phase (certbot, crontab). After prepare_host
# re-execs under sudo we are root and SUDO stays empty.
if [ "$(id -u)" -eq 0 ]; then
    SUDO=""
else
    SUDO="sudo"
fi

# Prerequisite sanity checks (must hold whether we prepped or skipped).
if ! command -v docker &>/dev/null; then
    error "Docker is not available. Re-run without --skip-prep, or install Docker first."
    exit 1
fi
if ! docker compose version &>/dev/null; then
    error "Docker Compose plugin is not available."
    exit 1
fi
if ! docker info &>/dev/null 2>&1; then
    error "Cannot connect to the Docker daemon."
    echo "  If you just installed Docker as a non-root user, run: newgrp docker"
    echo "  Or log out and log back in to refresh group membership."
    exit 1
fi

# Port availability
for PORT in 53 80 443; do
    if ss -tlnp 2>/dev/null | grep -q ":${PORT} " || ss -ulnp 2>/dev/null | grep -q ":${PORT} "; then
        error "Port $PORT is already in use."
        if [ "$PORT" -eq 53 ]; then
            echo "  systemd-resolved often occupies port 53. Host preparation disables it;"
            echo "  re-run without --skip-prep, or free it manually."
        fi
        exit 1
    fi
done

# ===========================================
# Collect / validate parameters
# ===========================================

echo ""
echo "============================================="
echo "  Nimisto – Installation"
echo "============================================="

validate_domain() {
    echo "$1" | grep -qE '^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$'
}

validate_email() {
    echo "$1" | grep -qE '^[^@[:space:]]+@[^@[:space:]]+\.[^@[:space:]]+$'
}

validate_password() {
    local pw="$1"
    [ "${#pw}" -ge 10 ] && \
        echo "$pw" | grep -q '[a-z]' && \
        echo "$pw" | grep -q '[A-Z]' && \
        echo "$pw" | grep -q '[0-9]' && \
        echo "$pw" | grep -q '[^a-zA-Z0-9]'
}

# Domain
if [ -z "$DOMAIN" ]; then
    if [ $ASSUME_YES -eq 1 ]; then
        error "--domain is required in --yes mode"
        exit 1
    fi
    header "Step 1: Configuration"
    while true; do
        read -rp "Domain name (e.g., dns.example.com): " DOMAIN
        DOMAIN=$(echo "$DOMAIN" | tr -d '[:space:]' | tr '[:upper:]' '[:lower:]')
        validate_domain "$DOMAIN" && break
        error "Invalid domain: $DOMAIN"
    done
else
    DOMAIN=$(echo "$DOMAIN" | tr -d '[:space:]' | tr '[:upper:]' '[:lower:]')
    if ! validate_domain "$DOMAIN"; then
        error "Invalid domain: $DOMAIN"
        exit 1
    fi
fi

# Admin email
if [ -z "$ADMIN_EMAIL" ]; then
    if [ $ASSUME_YES -eq 1 ]; then
        error "--email is required in --yes mode"
        exit 1
    fi
    while true; do
        read -rp "Admin email (also used for Let's Encrypt): " ADMIN_EMAIL
        ADMIN_EMAIL=$(echo "$ADMIN_EMAIL" | tr -d '[:space:]')
        validate_email "$ADMIN_EMAIL" && break
        error "Invalid email: $ADMIN_EMAIL"
    done
else
    ADMIN_EMAIL=$(echo "$ADMIN_EMAIL" | tr -d '[:space:]')
    if ! validate_email "$ADMIN_EMAIL"; then
        error "Invalid email: $ADMIN_EMAIL"
        exit 1
    fi
fi

# Admin password
if [ -z "$ADMIN_PASSWORD" ]; then
    while true; do
        read -rsp "Admin password (>=10 chars, mixed case + digit + special): " ADMIN_PASSWORD
        echo ""
        if ! validate_password "$ADMIN_PASSWORD"; then
            error "Password must be >=10 chars and contain lowercase, uppercase, digit, and special character."
            continue
        fi
        read -rsp "Confirm password: " PW_CONFIRM
        echo ""
        [ "$ADMIN_PASSWORD" = "$PW_CONFIRM" ] && break
        error "Passwords do not match"
    done
elif ! validate_password "$ADMIN_PASSWORD"; then
    error "Password does not meet requirements (>=10 chars, mixed case + digit + special)."
    exit 1
fi

# SMTP – optional
if [ -z "$SMTP_HOST" ] && [ $ASSUME_YES -eq 0 ]; then
    echo ""
    read -rp "SMTP server (leave empty to configure later): " SMTP_HOST
    if [ -n "$SMTP_HOST" ]; then
        read -rp "SMTP port [587]: " SMTP_PORT_IN
        SMTP_PORT="${SMTP_PORT_IN:-587}"
        read -rp "SMTP username: " SMTP_USER
        read -rsp "SMTP password: " SMTP_PASS
        echo ""
    fi
fi

if [ -n "$SMTP_HOST" ]; then
    # The credentials become part of a URL. Never without TLS: 465 speaks it from the start,
    # any other port must offer STARTTLS. A relay without TLS is set up in the panel.
    SMTP_LOGIN=""
    [ -z "$SMTP_USER" ] || SMTP_LOGIN="$(urlencode "$SMTP_USER"):$(urlencode "$SMTP_PASS")@"
    if [ "$SMTP_PORT" = 465 ]; then
        MAILER_DSN="smtps://${SMTP_LOGIN}${SMTP_HOST}:465"
    else
        MAILER_DSN="smtp://${SMTP_LOGIN}${SMTP_HOST}:${SMTP_PORT}?require_tls=true"
    fi
else
    MAILER_DSN="null://null"
fi

# ===========================================
# Network binding (multi-IP hosts)
# ===========================================
# By default the panel (80/443) and the DNS server (53) are published on all
# interfaces, so on a single-IP host they share the same address. On a host with
# more than one IP the operator can bind the DNS server (and optionally the
# panel) to a dedicated address – dual-stack: one IPv4 and one IPv6 per service.
# The choice is written to compose.override.yml + .env before the first
# container start; changeable later with ./configure-network.sh.
HOST_IPS=$(nb_list_host_ips)
HOST_IP_COUNT=$(echo "$HOST_IPS" | grep -c . || true)

if [ -z "$DNS_V4$DNS_V6$PANEL_V4$PANEL_V6" ] && [ $ASSUME_YES -eq 0 ] && [ "${HOST_IP_COUNT:-0}" -gt 1 ]; then
    echo ""
    info "This server has multiple IP addresses:"
    echo "$HOST_IPS" | sed 's/^/    /'
    read -rp "Bind the DNS server to dedicated IP(s), separate from the panel? [y/N] " BIND_Q
    case "$BIND_Q" in
        [yY]|[yY][eE][sS])
            echo "  Leave a field blank to use all interfaces for that family."
            DEF_D4=$(echo "$HOST_IPS" | grep -E '^[0-9]+\.' | head -n1)
            read -rp "  DNS server IPv4 [${DEF_D4}]: " DNS_V4; DNS_V4="${DNS_V4:-$DEF_D4}"
            read -rp "  DNS server IPv6 (blank = none): " DNS_V6
            read -rp "  Panel/web IPv4 (blank = all interfaces): " PANEL_V4
            read -rp "  Panel/web IPv6 (blank = none): " PANEL_V6
            ;;
    esac
fi

# Validate each chosen bind IP is actually assigned to this host.
for pair in "DNS IPv4:$DNS_V4" "DNS IPv6:$DNS_V6" "panel IPv4:$PANEL_V4" "panel IPv6:$PANEL_V6"; do
    what="${pair%%:*}"; bind_ip="${pair#*:}"
    [ -z "$bind_ip" ] && continue
    if ! echo "$HOST_IPS" | grep -qxF "$bind_ip"; then
        if [ $ASSUME_YES -eq 1 ]; then
            error "$what bind IP $bind_ip is not assigned to this host."
            exit 1
        fi
        warn "$what bind IP $bind_ip is not among this host's addresses:"
        echo "$HOST_IPS" | sed 's/^/    /'
        read -rp "  Use it anyway? [y/N] " USE_ANYWAY
        case "$USE_ANYWAY" in [yY]|[yY][eE][sS]) ;; *) error "Aborting; re-run with a valid IP."; exit 1 ;; esac
    fi
done

# If IPv6 bindings were requested, make sure Docker can publish on IPv6.
if [ -n "$DNS_V6$PANEL_V6" ] && ! nb_ipv6_publish_enabled; then
    warn "Docker IPv6 published ports appear disabled (ip6tables:false in /etc/docker/daemon.json)."
    warn "The IPv6 bindings will not work until it is enabled. Re-run the installer without --skip-prep (host prep sets it)."
    if [ $ASSUME_YES -eq 1 ]; then
        error "Refusing to write non-functional IPv6 bindings in --yes mode."
        exit 1
    fi
    read -rp "  Continue anyway? [y/N] " C6
    case "$C6" in [yY]|[yY][eE][sS]) ;; *) error "Aborting; enable Docker IPv6 first."; exit 1 ;; esac
fi

# The effective binding strings for the summary and .env (NB_DNS_BIND / NB_PANEL_BIND).
nb_effective_binding "$DNS_V4" "$DNS_V6" "$PANEL_V4" "$PANEL_V6"

# ===========================================
# IP-bootstrap detection
# ===========================================
# Nimisto is a DNS-hosting service; on a fresh install the domain typically
# does not yet resolve to this server (the operator can't set NS records to
# this service before it is reachable). Detect that case and fall back to a
# self-signed cert on the server's public IP so the panel is reachable
# immediately. Skipped when --no-ssl (admin brings own certs) or
# --ip-bootstrap (already requested explicitly).
#
# SERVER_PUBLIC_IP can be preset in the environment to bypass detection
# (useful behind a load balancer or in cloud-init).
if [ -z "${SERVER_PUBLIC_IP:-}" ]; then
    SERVER_PUBLIC_IP=$(detect_public_ip || true)
fi

if [ $SKIP_SSL -eq 0 ] && [ $IP_BOOTSTRAP -eq 0 ]; then
    if [ -z "$SERVER_PUBLIC_IP" ]; then
        warn "Could not detect this server's public IP – falling back to IP-bootstrap is disabled."
        warn "Proceeding with Let's Encrypt path; if the domain does not resolve here, certbot will fail."
    else
        info "Detected public IP: ${SERVER_PUBLIC_IP}"
        DOMAIN_IP=$(resolve_domain "$DOMAIN" || true)
        if [ -z "$DOMAIN_IP" ]; then
            warn "${DOMAIN} does not have a public A record yet."
            IP_BOOTSTRAP=1
        elif [ "$DOMAIN_IP" != "$SERVER_PUBLIC_IP" ]; then
            warn "${DOMAIN} resolves to ${DOMAIN_IP}, but this server is ${SERVER_PUBLIC_IP}."
            IP_BOOTSTRAP=1
        else
            info "${DOMAIN} already points to this server – proceeding with Let's Encrypt."
        fi
        if [ $IP_BOOTSTRAP -eq 1 ]; then
            info "Switching to IP-bootstrap mode: self-signed cert on https://${SERVER_PUBLIC_IP}/"
            info "Run ./enable-ssl.sh after DNS is configured to upgrade to Let's Encrypt."
        fi
    fi
fi

# IP-bootstrap requires a detected public IP – otherwise we can't issue a
# meaningful self-signed cert or print a usable URL.
if [ $IP_BOOTSTRAP -eq 1 ] && [ -z "$SERVER_PUBLIC_IP" ]; then
    if [ $IP_BOOTSTRAP_FORCED -eq 1 ]; then
        error "--ip-bootstrap requested but server public IP could not be detected."
        error "Set it manually: SERVER_PUBLIC_IP=1.2.3.4 ./install.sh --ip-bootstrap ..."
        exit 1
    fi
    # Auto-promotion couldn't get an IP – fall back to plain Let's Encrypt and
    # let certbot produce the canonical error message if DNS is also wrong.
    IP_BOOTSTRAP=0
fi

# Confirmation
echo ""
header "Configuration summary"
echo "  Domain:      $DOMAIN  (+ api.$DOMAIN, get.$DOMAIN)"
echo "  Admin email: $ADMIN_EMAIL"
echo "  SMTP:        $([ "$MAILER_DSN" = "null://null" ] && echo "not configured (set MAILER_DSN later)" || echo "$SMTP_HOST:$SMTP_PORT")"
if [ -n "${NB_DNS_BIND:-}${NB_PANEL_BIND:-}" ]; then
    echo "  DNS bind:    ${NB_DNS_BIND:-all interfaces}"
    echo "  Panel bind:  ${NB_PANEL_BIND:-all interfaces}"
    if [ -n "${NB_PANEL_BIND:-}" ] && [ $IP_BOOTSTRAP -eq 1 ] \
       && [ -n "${SERVER_PUBLIC_IP:-}" ] && ! echo "$NB_PANEL_BIND" | tr ',' '\n' | grep -qxF "$SERVER_PUBLIC_IP"; then
        warn "Panel bound to $NB_PANEL_BIND but IP-bootstrap cert/URL use ${SERVER_PUBLIC_IP}; the panel may be unreachable at that URL."
    fi
else
    echo "  Network:     DNS + panel on all interfaces (bind later with ./configure-network.sh)"
fi
if [ $SKIP_SSL -eq 1 ]; then
    SSL_SUMMARY="skipped (--no-ssl) – drop your own certs into certs/"
elif [ $IP_BOOTSTRAP -eq 1 ]; then
    SSL_SUMMARY="self-signed (IP-bootstrap on https://${SERVER_PUBLIC_IP}/) – run ./enable-ssl.sh after DNS is set"
else
    SSL_SUMMARY="Let's Encrypt for $DOMAIN, api.$DOMAIN, get.$DOMAIN"
fi
echo "  SSL:         $SSL_SUMMARY"
echo "  Password:    $([ $PASSWORD_AUTOGEN -eq 1 ] && echo "auto-generated (will be shown at end)" || echo "provided")"
echo ""

if [ $ASSUME_YES -eq 0 ]; then
    read -rp "Proceed with installation? [Y/n] " CONFIRM
    case "${CONFIRM:-Y}" in
        [Nn]|[Nn][Oo]|[Нн]|[Нн][Ее][Тт]) echo "Cancelled."; exit 0 ;;
    esac
fi

# compose.override.yml, before the first start.
nb_write_override "$INSTALL_DIR" "$DNS_V4" "$DNS_V6" "$PANEL_V4" "$PANEL_V6"

# ===========================================
# Generate secrets
# ===========================================

header "Generating secrets..."

# APP_URL points to the address the user will actually reach. In IP-bootstrap
# mode that's the public IP (domain isn't routed yet); enable-ssl.sh switches
# it to the domain when Let's Encrypt is provisioned.
if [ $IP_BOOTSTRAP -eq 1 ]; then
    APP_URL_INITIAL="https://${SERVER_PUBLIC_IP}"
else
    APP_URL_INITIAL="https://${DOMAIN}"
fi

VERSION=$(tr -d '[:space:]' < "$INSTALL_DIR/../VERSION")
APP_SECRET=$(generate_secret 32)
MYSQL_ROOT_PASSWORD=$(generate_secret 16)
PANEL_DB_PASSWORD=$(generate_secret 16)
POWERDNS_DB_PASSWORD=$(generate_secret 16)
POWERDNS_RO_PASSWORD=$(generate_secret 16)
PDNS_API_KEY=$(generate_secret 24)
REDIS_PASSWORD=$(generate_secret 16)
PUBLIC_ID_SALT=$(generate_secret 32)

info "All secrets generated"

# ===========================================
# Configure files
# ===========================================

header "Configuring..."

cd "$INSTALL_DIR"

# Private from the start: this directory holds .env, the key of the certificate and the database
# dumps of update.sh. .env is created 0600 before anything is written into it.
chmod 700 "$INSTALL_DIR"
install -m 600 /dev/null .env
cat > .env << ENVEOF
# Nimisto production settings, generated by install.sh on $(date -u +%Y-%m-%d).
# Every setting is described in .env.example.

NIMISTO_VERSION=${VERSION}
NIMISTO_IMAGE_PREFIX=${IMAGE_PREFIX}

NIMISTO_DOMAIN=${DOMAIN}
APP_URL=${APP_URL_INITIAL}

APP_SECRET=${APP_SECRET}
PUBLIC_ID_SALT=${PUBLIC_ID_SALT}
MYSQL_ROOT_PASSWORD=${MYSQL_ROOT_PASSWORD}
PANEL_DB_PASSWORD=${PANEL_DB_PASSWORD}
POWERDNS_DB_PASSWORD=${POWERDNS_DB_PASSWORD}
POWERDNS_RO_PASSWORD=${POWERDNS_RO_PASSWORD}
PDNS_API_KEY=${PDNS_API_KEY}
REDIS_PASSWORD=${REDIS_PASSWORD}

# Single quotes: a password may contain a dollar sign.
MAILER_DSN='${MAILER_DSN}'
MAIL_FROM=noreply@${DOMAIN}

NET_DNS_BIND=${NB_DNS_BIND:-}
NET_PANEL_BIND=${NB_PANEL_BIND:-}
ENVEOF

info "Created .env"

# MySQL and nginx read these as their own users; a clone made under umask 077 would hide them.
chmod -R a+rX "$INSTALL_DIR/../docker/mysql" "$INSTALL_DIR/artifacts" "$INSTALL_DIR/maintenance"

# ===========================================
# SSL certificate
# ===========================================

if [ $SKIP_SSL -eq 1 ]; then
    header "SSL: skipped (--no-ssl)"
    warn "Nginx will fail to start without certs in certs/."
    warn "Place fullchain.pem + privkey.pem there before 'docker compose up'."
elif [ $IP_BOOTSTRAP -eq 1 ]; then
    header "SSL: self-signed (IP-bootstrap mode)"
    info "Generating self-signed certificate for ${DOMAIN} + IP ${SERVER_PUBLIC_IP}..."
    if generate_self_signed_cert "$INSTALL_DIR/certs" "$DOMAIN" "$SERVER_PUBLIC_IP"; then
        info "Self-signed certificate installed in certs/"
        info "Browsers will show a certificate warning until ./enable-ssl.sh runs."
        # Persist state for enable-ssl.sh to pick up later.
        cat > "$INSTALL_DIR/.ip-bootstrap" << BOOTEOF
# IP-bootstrap state – sourced by enable-ssl.sh to upgrade to Let's Encrypt.
# Do not edit by hand; ./enable-ssl.sh removes this file on success.
SERVER_PUBLIC_IP=$(printf %q "$SERVER_PUBLIC_IP")
DOMAIN=$(printf %q "$DOMAIN")
ADMIN_EMAIL=$(printf %q "$ADMIN_EMAIL")
CREATED_AT=$(date -u +%Y-%m-%dT%H:%M:%SZ)
BOOTEOF
    else
        error "Failed to generate self-signed certificate (openssl error)."
        rm -f .env
        exit 1
    fi
else
    header "Obtaining SSL certificate..."

    if ! command -v certbot &>/dev/null; then
        info "Installing certbot..."
        ${SUDO:+sudo }apt-get update -qq
        ${SUDO:+sudo }apt-get install -y -qq certbot
    fi

    info "Requesting certificate for ${DOMAIN}, api.${DOMAIN}, get.${DOMAIN}..."
    if ${SUDO:+sudo }certbot certonly --standalone --non-interactive --expand \
        --agree-tos --email "$ADMIN_EMAIL" \
        -d "$DOMAIN" -d "api.${DOMAIN}" -d "get.${DOMAIN}"; then

        CERT_DIR="/etc/letsencrypt/live/${DOMAIN}"
        ${SUDO:+sudo }cp "${CERT_DIR}/fullchain.pem" certs/
        ${SUDO:+sudo }cp "${CERT_DIR}/privkey.pem" certs/
        ${SUDO:+sudo }chown "$(id -u):$(id -g)" certs/*.pem
        info "SSL certificate obtained and installed"
    else
        error "Failed to obtain SSL certificate."
        echo "  Common causes:"
        echo "    - Domain DNS not pointing to this server"
        echo "    - Port 80 blocked by firewall"
        echo "    - Let's Encrypt rate limit exceeded"
        echo ""
        echo "  Tip: re-run with --ip-bootstrap to install a self-signed cert"
        echo "       on the server's public IP, then run ./enable-ssl.sh once"
        echo "       the domain resolves here."
        echo ""
        if [ $ASSUME_YES -eq 1 ]; then
            error "Aborting (--yes mode does not continue without SSL)."
            rm -f .env
            exit 1
        fi
        read -rp "Continue without SSL? (Nginx will not start) [y/N] " SKIP_SSL_NOW
        case "${SKIP_SSL_NOW:-N}" in [Yy]|[Yy][Ee][Ss]|[Дд]|[Дд][Аа]) SKIP_SSL_NOW=y ;; *) SKIP_SSL_NOW=n ;; esac
        if [ "$SKIP_SSL_NOW" != "y" ]; then
            echo "Installation paused. Fix DNS/firewall, then re-run install.sh."
            rm -f .env
            exit 1
        fi
        SKIP_SSL=1
    fi
fi

# ===========================================
# Cert auto-renewal
# ===========================================

if [ $SKIP_CRON -eq 0 ] && [ $SKIP_SSL -eq 0 ] && [ $IP_BOOTSTRAP -eq 0 ]; then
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
    # aborts the installer - leaving the certificate with no renewal schedule.
    if ! ${SUDO:+sudo }crontab -l 2>/dev/null | grep -qF "certbot renew"; then
        (${SUDO:+sudo }crontab -l 2>/dev/null || true; echo "$CRON_LINE") | ${SUDO:+sudo }crontab -
        info "Certificate auto-renewal cron added (twice daily)"
    else
        info "Certificate auto-renewal cron already exists"
    fi
fi

# ===========================================
# Start Docker stack
# ===========================================

header "Starting Nimisto..."

IMAGES_OK=1
if [ -n "$IMAGE_PREFIX" ]; then
    docker compose pull || IMAGES_OK=0
else
    info "Building the images from this clone; the first build takes several minutes..."
    docker compose build || IMAGES_OK=0
fi
if [ $IMAGES_OK -eq 0 ]; then
    # Nothing uses the generated secrets yet, and a left-over .env would refuse the next run.
    rm -f .env
    error "Could not get the images. Fix the cause shown above, then run the installer again."
    exit 1
fi
docker compose up -d

info "Waiting for initialization (migrations, cache warmup)..."

TIMEOUT=240
ELAPSED=0
while [ $ELAPSED -lt $TIMEOUT ]; do
    if docker compose logs php 2>&1 | grep -q "Starting supervisor..."; then
        echo ""
        break
    fi
    sleep 3
    ELAPSED=$((ELAPSED + 3))
    printf "."
done

if [ $ELAPSED -ge $TIMEOUT ]; then
    warn "PHP container did not finish initialization within ${TIMEOUT}s"
    warn "Check logs: docker compose logs -f php"
else
    info "All containers started successfully"
    # Running containers are not a working panel yet: ask it.
    if ! app_readable "$(docker compose ps -q php)"; then
        error "The containers run, but the PHP workers cannot read the application inside the php container."
        echo "  The image is faulty. Build it from this clone instead: remove NIMISTO_IMAGE_PREFIX from .env,"
        echo "  then run: docker compose build && docker compose up -d"
        exit 1
    fi
    if [ $SKIP_SSL -eq 0 ] && ! panel_answers; then
        error "The containers run, but the panel does not answer on its login page."
        echo "  Check: docker compose logs nginx php"
        exit 1
    fi
    info "The panel answers"
fi

# ===========================================
# Create admin account
# ===========================================

header "Creating admin account..."

# Retry once if the first attempt happens to race the entrypoint
CREATE_OK=0
for attempt in 1 2; do
    if docker compose exec -T php php bin/console app:user:create \
        --email="$ADMIN_EMAIL" \
        --password=- \
        --role=admin \
        --no-interaction 2>&1 <<< "$ADMIN_PASSWORD"; then
        CREATE_OK=1
        break
    fi
    if [ $attempt -eq 1 ]; then
        warn "First attempt failed; waiting 10s and retrying..."
        sleep 10
    fi
done

if [ $CREATE_OK -eq 1 ]; then
    info "Admin account created: $ADMIN_EMAIL"
else
    warn "Could not create admin account automatically. Create it manually:"
    echo "    docker compose exec php php bin/console app:user:create \\"
    echo "      --email=${ADMIN_EMAIL} --password=... --role=admin"
fi

# ===========================================
# Done
# ===========================================

echo ""
echo "============================================="
echo -e "  ${GREEN}${BOLD}Nimisto installed successfully!${NC}"
echo "============================================="
echo ""
if [ $IP_BOOTSTRAP -eq 1 ]; then
    echo -e "  ${BOLD}Access:${NC}  https://${SERVER_PUBLIC_IP}/"
    echo "             (self-signed cert – your browser will warn; accept once)"
    echo "  Domain:  ${DOMAIN}  (not yet reachable – DNS not configured)"
    echo "  API:     api.${DOMAIN}  (reachable via domain only)"
else
    echo "  Panel:   https://${DOMAIN}"
    echo "  API:     https://api.${DOMAIN}"
fi
echo "  Admin:   ${ADMIN_EMAIL}"
if [ $PASSWORD_AUTOGEN -eq 1 ]; then
    echo -e "  ${BOLD}Password (auto-generated, save it now):${NC}"
    echo -e "    ${YELLOW}${ADMIN_PASSWORD}${NC}"
fi
echo ""
echo "  Useful commands:"
echo "    docker compose ps              – container status"
echo "    docker compose logs -f         – view logs"
echo "    ./update.sh <tag>              – update to a new version"
if [ $IP_BOOTSTRAP -eq 1 ]; then
    echo "    ./enable-ssl.sh                – promote to Let's Encrypt once DNS is set"
fi
echo ""
echo "  Next steps:"
if [ $IP_BOOTSTRAP -eq 1 ]; then
    echo "    1. Log in at https://${SERVER_PUBLIC_IP}/"
    echo "    2. In the Admin panel, configure NS groups and servers"
    echo "    3. At your registrar, point ${DOMAIN} (A record) to ${SERVER_PUBLIC_IP}"
    echo "       and set NS records to the NS hosts you just configured"
    echo "    4. Wait for DNS to propagate (verify: dig +short ${DOMAIN})"
    echo "    5. Run ./enable-ssl.sh – installs a Let's Encrypt cert and"
    echo "       switches APP_URL to https://${DOMAIN}"
else
    echo "    1. Log in at https://${DOMAIN}"
    echo "    2. Configure NS groups and servers in Admin panel"
fi
echo ""
