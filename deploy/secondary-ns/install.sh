#!/usr/bin/env bash
#
# Nimisto – PowerDNS Secondary Server Installer
#
# Installs and configures PowerDNS Authoritative Server on a clean Linux server
# for use as a secondary DNS server managed by the Nimisto panel.
#
# Supported OS: Ubuntu 22.04+ LTS, Debian 11+, CentOS/RHEL 8+, AlmaLinux 8+, Rocky Linux 8+
# (the platforms repo.powerdns.com builds the PDNS_SERIES line for).
#
# Usage (copy it to the server first, see README.md):
#   chmod +x install.sh && sudo ./install.sh
#

set -euo pipefail

# ──────────────────────────────────────────────
# Constants
# ──────────────────────────────────────────────

# PowerDNS Authoritative release line, installed from repo.powerdns.com rather
# than the distribution: Ubuntu 24.04 ships 4.8.3, end of life and never patched.
# Known good with this panel: 5.1.8.
PDNS_SERIES="51"
# PowerDNS speaks plain HTTP only, so its API stays on the loopback; nginx serves it over TLS on API_TLS_PORT.
PDNS_API_PORT=8081
API_TLS_PORT=8443
API_TLS_CONF="/etc/nginx/nimisto-api.conf"
API_TLS_KEY="/etc/nginx/nimisto-api.key"
API_TLS_CERT="/etc/nginx/nimisto-api.crt"
API_TLS_UNIT="nimisto-api-tls"
PDNS_DNS_PORT=53
PDNS_DB_NAME="powerdns"
PDNS_DB_USER="powerdns"
# Where the packages read their configuration; detect_os moves it for RHEL.
PDNS_DIR="/etc/powerdns"

COLOR_RED='\033[0;31m'
COLOR_GREEN='\033[0;32m'
COLOR_YELLOW='\033[1;33m'
COLOR_BLUE='\033[0;34m'
COLOR_CYAN='\033[0;36m'
COLOR_BOLD='\033[1m'
COLOR_RESET='\033[0m'

# ──────────────────────────────────────────────
# Helper functions
# ──────────────────────────────────────────────

info()    { echo -e "${COLOR_BLUE}[INFO]${COLOR_RESET}  $*"; }
success() { echo -e "${COLOR_GREEN}[OK]${COLOR_RESET}    $*"; }
warn()    { echo -e "${COLOR_YELLOW}[WARN]${COLOR_RESET}  $*"; }
error()   { echo -e "${COLOR_RED}[ERROR]${COLOR_RESET} $*" >&2; }
fatal()   { error "$*"; exit 1; }

header() {
    echo ""
    echo -e "${COLOR_CYAN}━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━${COLOR_RESET}"
    echo -e "${COLOR_BOLD}  $*${COLOR_RESET}"
    echo -e "${COLOR_CYAN}━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━${COLOR_RESET}"
    echo ""
}

generate_password() {
    openssl rand -base64 32 | tr -d '/+=' | head -c 32
}

generate_api_key() {
    openssl rand -hex 32
}

detect_os() {
    if [ -f /etc/os-release ]; then
        . /etc/os-release
        OS_ID="${ID}"
        OS_VERSION="${VERSION_ID}"
        OS_CODENAME="${VERSION_CODENAME:-}"
        OS_NAME="${PRETTY_NAME}"
    else
        fatal "Cannot detect OS. /etc/os-release not found."
    fi

    case "${OS_ID}" in
        ubuntu|debian)
            OS_FAMILY="debian"
            ;;
        centos|rhel|almalinux|rocky)
            OS_FAMILY="rhel"
            PDNS_DIR="/etc/pdns"
            ;;
        *)
            fatal "Unsupported OS: ${OS_NAME}. Supported: Ubuntu 22.04+, Debian 11+, CentOS/RHEL/Alma/Rocky 8+"
            ;;
    esac

    PDNS_CONF="${PDNS_DIR}/pdns.conf"
    PDNS_GMYSQL_CONF="${PDNS_DIR}/pdns.d/gmysql.conf"
}

detect_ip() {
    # Try to detect the primary public IP
    local ip=""

    # Method 1: external service
    ip=$(curl -4 -s --connect-timeout 5 https://ifconfig.me 2>/dev/null || true)

    # Method 2: ip route
    if [ -z "${ip}" ]; then
        ip=$(ip -4 route get 1.1.1.1 2>/dev/null | grep -oP 'src \K\S+' || true)
    fi

    # Method 3: hostname
    if [ -z "${ip}" ]; then
        ip=$(hostname -I 2>/dev/null | awk '{print $1}' || true)
    fi

    echo "${ip}"
}

detect_ipv6() {
    # Try to detect the primary public IPv6 (best-effort; may be empty on
    # IPv4-only hosts).
    local ip=""

    # Method 1: external service
    ip=$(curl -6 -s --connect-timeout 5 https://ifconfig.co 2>/dev/null || true)

    # Method 2: ip route (skip link-local fe80::)
    if [ -z "${ip}" ]; then
        ip=$(ip -6 route get 2001:4860:4860::8888 2>/dev/null | grep -oP 'src \K\S+' || true)
    fi

    # Method 3: first locally-assigned global IPv6
    if [ -z "${ip}" ]; then
        ip=$(list_ipv6 | head -n1)
    fi

    # Reject anything that isn't a global IPv6 literal.
    case "${ip}" in
        *:*) ;;        # looks like IPv6, keep
        *) ip="" ;;
    esac

    echo "${ip}"
}

# List all global-scope IPv4 addresses assigned to this host (no netmasks).
# Used to "pull in" the server's real addresses so the operator can pick the
# public one instead of typing it by hand.
list_ipv4() {
    ip -o -4 addr show scope global 2>/dev/null | awk '{print $4}' | cut -d/ -f1 | sort -u
}

# List all global-scope IPv6 addresses assigned to this host, excluding
# link-local (fe80::) and ULA (fc00::/7) which are not publicly routable.
# An IPv4-only host has none, which is no error (grep would say so, and pipefail end the script).
list_ipv6() {
    ip -o -6 addr show scope global 2>/dev/null | awk '{print $4}' | cut -d/ -f1 \
        | { grep -viE '^(fe80|fc|fd)' || true; } | sort -u
}

check_port_available() {
    local port=$1
    if ss -tlnp | grep -q ":${port} "; then
        return 1
    fi
    return 0
}

prompt_value() {
    local prompt="$1"
    local default="${2:-}"
    local value=""

    if [ -n "${default}" ]; then
        read -rp "$(echo -e "${COLOR_BOLD}${prompt}${COLOR_RESET} [${default}]: ")" value
        echo "${value:-${default}}"
    else
        while [ -z "${value}" ]; do
            read -rp "$(echo -e "${COLOR_BOLD}${prompt}${COLOR_RESET}: ")" value
            if [ -z "${value}" ]; then
                warn "This field is required."
            fi
        done
        echo "${value}"
    fi
}

prompt_yes_no() {
    local prompt="$1"
    local default="${2:-y}"
    local value=""

    if [ "${default}" = "y" ]; then
        read -rp "$(echo -e "${COLOR_BOLD}${prompt}${COLOR_RESET} [Y/n]: ")" value
        value="${value:-y}"
    else
        read -rp "$(echo -e "${COLOR_BOLD}${prompt}${COLOR_RESET} [y/N]: ")" value
        value="${value:-n}"
    fi

    case "${value}" in
        [yY]|[yY][eE][sS]) return 0 ;;
        *) return 1 ;;
    esac
}

# ──────────────────────────────────────────────
# Pre-flight checks
# ──────────────────────────────────────────────

preflight() {
    header "Nimisto – PowerDNS Secondary Server Installer"

    # Must be root
    if [ "$(id -u)" -ne 0 ]; then
        fatal "This script must be run as root (use sudo)."
    fi

    # Detect OS
    detect_os
    info "Detected OS: ${OS_NAME} (family: ${OS_FAMILY})"

    # Check if PowerDNS is already installed
    if command -v pdns_server &>/dev/null; then
        warn "PowerDNS is already installed on this server."
        if ! prompt_yes_no "Continue and overwrite configuration?"; then
            info "Aborted."
            exit 0
        fi
    fi

    # Check port 53
    if ! check_port_available 53; then
        warn "Port 53 is already in use."
        echo ""
        info "Common cause: systemd-resolved. To disable it:"
        echo "  sudo systemctl disable --now systemd-resolved"
        echo "  sudo rm /etc/resolv.conf"
        echo "  echo 'nameserver 8.8.8.8' | sudo tee /etc/resolv.conf"
        echo ""
        if ! prompt_yes_no "Continue anyway (will attempt to resolve automatically)?"; then
            exit 1
        fi
        NEED_RESOLVE_FIX=true
    else
        NEED_RESOLVE_FIX=false
    fi
}

# ──────────────────────────────────────────────
# Interactive configuration
# ──────────────────────────────────────────────

collect_config() {
    header "Configuration"

    local detected_ip detected_ip6 v4_list v6_list
    # Enumerate the addresses actually assigned to this server (both stacks) so
    # the operator can pick the public ones. Fall back to external egress
    # detection for the default, then to the first locally-assigned address.
    v4_list=$(list_ipv4)
    v6_list=$(list_ipv6)
    detected_ip=$(detect_ip)
    [ -z "${detected_ip}" ] && detected_ip=$(echo "${v4_list}" | head -n1)
    detected_ip6=$(detect_ipv6)
    [ -z "${detected_ip6}" ] && detected_ip6=$(echo "${v6_list}" | head -n1)

    echo -e "The following information will be used to configure this DNS server."
    echo -e "After installation, you will enter these values in the Nimisto panel"
    echo -e "at ${COLOR_BOLD}/admin/ns-servers/create${COLOR_RESET}."
    echo ""

    # Show what is actually assigned to this server (dual-stack: one IPv4 + one
    # IPv6 are used for the nameserver's A / AAAA glue).
    echo -e "${COLOR_BOLD}Addresses detected on this server:${COLOR_RESET}"
    if [ -n "${v4_list}" ]; then
        echo -e "  IPv4:"; echo "${v4_list}" | sed 's/^/    /'
    else
        echo -e "  IPv4:  ${COLOR_YELLOW}(none found)${COLOR_RESET}"
    fi
    if [ -n "${v6_list}" ]; then
        echo -e "  IPv6:"; echo "${v6_list}" | sed 's/^/    /'
    else
        echo -e "  IPv6:  ${COLOR_YELLOW}(none found)${COLOR_RESET}"
    fi
    echo ""

    # Server IPv4 (pick from the list above, or accept the detected default)
    SERVER_IP=$(prompt_value "Server IPv4 address" "${detected_ip}")

    # Server IPv6 (optional – leave empty for IPv4-only servers)
    echo ""
    echo -e "If this server has a public IPv6 address, enter it to publish a dual-stack"
    echo -e "nameserver (AAAA glue). Leave empty for IPv4-only."
    read -rp "$(echo -e "${COLOR_BOLD}Server IPv6 address (optional)${COLOR_RESET} [${detected_ip6}]: ")" SERVER_IPV6
    SERVER_IPV6="${SERVER_IPV6:-${detected_ip6}}"
    SERVER_IPV6=$(echo "${SERVER_IPV6}" | xargs)

    # Light sanity check: an IPv6 must contain a colon (guards against a typo'd
    # IPv4 landing in the AAAA-glue field). Non-fatal – the operator confirms.
    if [ -n "${SERVER_IPV6}" ]; then
        case "${SERVER_IPV6}" in
            *:*) ;;
            *) warn "'${SERVER_IPV6}' does not look like an IPv6 address – it will be registered as AAAA glue as-is." ;;
        esac
    fi

    # Only listen on :: when an IPv6 was provided. Binding :: unconditionally
    # would fail to start PowerDNS on IPv4-only hosts that have IPv6 disabled
    # in the kernel.
    if [ -n "${SERVER_IPV6}" ]; then
        LOCAL_ADDRESS="0.0.0.0, ::"
    else
        LOCAL_ADDRESS="0.0.0.0"
    fi

    # Panel server IPv4s (for API access and AXFR)
    echo ""
    echo -e "Enter the IPv4 addresses of Nimisto panel servers that will manage this DNS server."
    echo -e "If you have multiple panel instances (e.g., RU and EU), enter all their IPs."
    echo ""
    PANEL_IP=$(prompt_value "Panel server IPv4(s), comma-separated")

    # Parse panel IPv4s into array
    IFS=',' read -ra PANEL_IPS <<< "${PANEL_IP}"
    # Trim whitespace
    for i in "${!PANEL_IPS[@]}"; do
        PANEL_IPS[$i]=$(echo "${PANEL_IPS[$i]}" | xargs)
    done

    # Panel server IPv6s (optional). Needed so the master can NOTIFY this slave
    # and the panel can reach its API over IPv6.
    echo ""
    echo -e "Optionally, enter the IPv6 address(es) of the panel server(s), comma-separated."
    read -rp "$(echo -e "${COLOR_BOLD}Panel server IPv6(s), comma-separated (optional)${COLOR_RESET}: ")" PANEL_IP6
    PANEL_IPS6=()
    if [ -n "${PANEL_IP6}" ]; then
        IFS=',' read -ra PANEL_IPS6 <<< "${PANEL_IP6}"
        for i in "${!PANEL_IPS6[@]}"; do
            PANEL_IPS6[$i]=$(echo "${PANEL_IPS6[$i]}" | xargs)
        done
    fi

    # Build a combined CIDR allow-list for PowerDNS config: IPv4 as /32, IPv6 as
    # /128. Used for allow-axfr-ips, allow-notify-from and the API allow list.
    PANEL_CIDR_LIST=""
    for ip in "${PANEL_IPS[@]}"; do
        if [ -n "${PANEL_CIDR_LIST}" ]; then
            PANEL_CIDR_LIST="${PANEL_CIDR_LIST},${ip}/32"
        else
            PANEL_CIDR_LIST="${ip}/32"
        fi
    done
    for ip in "${PANEL_IPS6[@]}"; do
        [ -z "${ip}" ] && continue
        if [ -n "${PANEL_CIDR_LIST}" ]; then
            PANEL_CIDR_LIST="${PANEL_CIDR_LIST},${ip}/128"
        else
            PANEL_CIDR_LIST="${ip}/128"
        fi
    done

    if [ ${#PANEL_IPS[@]} -gt 1 ]; then
        info "Configured ${#PANEL_IPS[@]} panel servers: ${PANEL_IPS[*]}"
    fi

    # API port
    API_PORT=$(prompt_value "API port (HTTPS)" "${API_TLS_PORT}")
    if [ "${API_PORT}" = "${PDNS_API_PORT}" ]; then
        fatal "Port ${PDNS_API_PORT} is taken by PowerDNS on the loopback; choose another one."
    fi

    # API key – auto-generate or manual
    echo ""
    if prompt_yes_no "Auto-generate API key?"; then
        API_KEY=$(generate_api_key)
        info "Generated API key: ${API_KEY}"
    else
        API_KEY=$(prompt_value "Enter API key (min 16 characters)")
        if [ ${#API_KEY} -lt 16 ]; then
            fatal "API key must be at least 16 characters."
        fi
    fi

    # MySQL password
    echo ""
    DB_PASSWORD=$(generate_password)
    info "Generated MySQL password for '${PDNS_DB_USER}' user."

    # Firewall
    echo ""
    if prompt_yes_no "Configure firewall (ufw/firewalld)?"; then
        CONFIGURE_FIREWALL=true
    else
        CONFIGURE_FIREWALL=false
    fi

    # Summary
    header "Configuration Summary"

    echo -e "  Server IPv4:      ${COLOR_GREEN}${SERVER_IP}${COLOR_RESET}"
    echo -e "  Server IPv6:      ${COLOR_GREEN}${SERVER_IPV6:-(none)}${COLOR_RESET}"
    echo -e "  Panel IPv4(s):    ${COLOR_GREEN}${PANEL_IPS[*]}${COLOR_RESET}"
    echo -e "  Panel IPv6(s):    ${COLOR_GREEN}${PANEL_IPS6[*]:-(none)}${COLOR_RESET}"
    echo -e "  API port:         ${COLOR_GREEN}${API_PORT}${COLOR_RESET}"
    echo -e "  API key:          ${COLOR_GREEN}${API_KEY}${COLOR_RESET}"
    echo -e "  DB name:          ${COLOR_GREEN}${PDNS_DB_NAME}${COLOR_RESET}"
    echo -e "  DB user:          ${COLOR_GREEN}${PDNS_DB_USER}${COLOR_RESET}"
    echo -e "  Firewall:         ${COLOR_GREEN}${CONFIGURE_FIREWALL}${COLOR_RESET}"
    echo ""

    if ! prompt_yes_no "Proceed with installation?"; then
        info "Aborted."
        exit 0
    fi
}

# ──────────────────────────────────────────────
# Fix systemd-resolved (if needed)
# ──────────────────────────────────────────────

fix_systemd_resolved() {
    if [ "${NEED_RESOLVE_FIX}" != "true" ]; then
        return
    fi

    info "Disabling systemd-resolved to free port 53..."

    if systemctl is-active --quiet systemd-resolved 2>/dev/null; then
        systemctl disable --now systemd-resolved

        # Preserve DNS resolution
        rm -f /etc/resolv.conf
        cat > /etc/resolv.conf <<RESOLV
nameserver 8.8.8.8
nameserver 1.1.1.1
RESOLV
        success "systemd-resolved disabled."
    else
        warn "systemd-resolved is not running; skipping."
    fi
}

# ──────────────────────────────────────────────
# Install packages (Debian/Ubuntu)
# ──────────────────────────────────────────────

install_debian() {
    info "Updating package index..."
    apt-get update -qq

    info "Installing MariaDB server..."
    DEBIAN_FRONTEND=noninteractive apt-get install -y -qq mariadb-server mariadb-client > /dev/null

    info "Adding the PowerDNS auth-${PDNS_SERIES} repository..."
    DEBIAN_FRONTEND=noninteractive apt-get install -y -qq curl ca-certificates > /dev/null
    [ -n "${OS_CODENAME}" ] || fatal "VERSION_CODENAME missing from /etc/os-release; cannot pick the PowerDNS repository."
    # Ask before writing anything: a source for a codename with no build (an
    # interim Ubuntu release, say) would fail every later apt-get update.
    curl -fsI "http://repo.powerdns.com/${OS_ID}/dists/${OS_CODENAME}-auth-${PDNS_SERIES}/Release" > /dev/null \
        || fatal "repo.powerdns.com has no auth-${PDNS_SERIES} build for ${OS_ID} ${OS_CODENAME}."
    install -d /etc/apt/keyrings
    curl -fsSL https://repo.powerdns.com/FD380FBB-pub.asc -o "/etc/apt/keyrings/auth-${PDNS_SERIES}-pub.asc"
    echo "deb [signed-by=/etc/apt/keyrings/auth-${PDNS_SERIES}-pub.asc] http://repo.powerdns.com/${OS_ID} ${OS_CODENAME}-auth-${PDNS_SERIES} main" \
        > /etc/apt/sources.list.d/pdns.list
    # Prefer the PowerDNS packages over the distribution's of the same name.
    printf 'Package: pdns-*\nPin: origin repo.powerdns.com\nPin-Priority: 600\n' \
        > "/etc/apt/preferences.d/auth-${PDNS_SERIES}"
    apt-get update -qq
    # Not `grep -q`: under pipefail its early exit SIGPIPEs apt-cache and fails the check.
    apt-cache policy pdns-server | grep 'repo.powerdns.com' > /dev/null \
        || fatal "repo.powerdns.com has no auth-${PDNS_SERIES} build for ${OS_ID} ${OS_CODENAME}."

    info "Installing PowerDNS and MySQL backend..."
    # No recommends: pdns-server recommends the bind backend, which this server does not use.
    DEBIAN_FRONTEND=noninteractive apt-get install -y -qq --no-install-recommends pdns-server pdns-backend-mysql > /dev/null

    success "Packages installed."
}

# ──────────────────────────────────────────────
# Install packages (RHEL/CentOS/Alma/Rocky)
# ──────────────────────────────────────────────

install_rhel() {
    info "Installing EPEL repository..."
    dnf install -y -q epel-release > /dev/null 2>&1 || true

    info "Installing MariaDB server..."
    dnf install -y -q mariadb-server mariadb > /dev/null

    info "Starting MariaDB..."
    systemctl enable --now mariadb

    info "Adding the PowerDNS auth-${PDNS_SERIES} repository..."
    curl -fsSL "https://repo.powerdns.com/repo-files/el-auth-${PDNS_SERIES}.repo" \
        -o "/etc/yum.repos.d/powerdns-auth-${PDNS_SERIES}.repo"

    info "Installing PowerDNS and MySQL backend..."
    dnf install -y -q pdns pdns-backend-mysql > /dev/null

    success "Packages installed."
}

# ──────────────────────────────────────────────
# Configure MariaDB
# ──────────────────────────────────────────────

configure_database() {
    header "Configuring Database"

    info "Starting MariaDB..."
    systemctl enable --now mariadb

    info "Creating database and user..."
    mysql -e "CREATE DATABASE IF NOT EXISTS \`${PDNS_DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
    # On standard input: arguments are visible to every user of the server
    mysql <<<"CREATE USER IF NOT EXISTS '${PDNS_DB_USER}'@'127.0.0.1' IDENTIFIED BY '${DB_PASSWORD}';
        ALTER USER '${PDNS_DB_USER}'@'127.0.0.1' IDENTIFIED BY '${DB_PASSWORD}';"
    mysql -e "GRANT ALL PRIVILEGES ON \`${PDNS_DB_NAME}\`.* TO '${PDNS_DB_USER}'@'127.0.0.1';"
    mysql -e "FLUSH PRIVILEGES;"

    info "Creating PowerDNS schema..."
    mysql "${PDNS_DB_NAME}" <<'SCHEMA'
CREATE TABLE IF NOT EXISTS `domains` (
  `id`              INT AUTO_INCREMENT PRIMARY KEY,
  `name`            VARCHAR(255) NOT NULL,
  `master`          VARCHAR(128) DEFAULT NULL,
  `last_check`      INT DEFAULT NULL,
  `type`            VARCHAR(8) NOT NULL DEFAULT 'NATIVE',
  `notified_serial` INT UNSIGNED DEFAULT NULL,
  `account`         VARCHAR(40) DEFAULT NULL,
  `options`         TEXT DEFAULT NULL,
  `catalog`         VARCHAR(255) DEFAULT NULL,
  UNIQUE KEY `name_index` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `records` (
  `id`          BIGINT AUTO_INCREMENT PRIMARY KEY,
  `domain_id`   INT DEFAULT NULL,
  `name`        VARCHAR(255) DEFAULT NULL,
  `type`        VARCHAR(10) DEFAULT NULL,
  `content`     TEXT DEFAULT NULL,
  `ttl`         INT DEFAULT NULL,
  `prio`        INT DEFAULT NULL,
  `disabled`    TINYINT(1) DEFAULT 0,
  `ordername`   VARCHAR(255) BINARY DEFAULT NULL,
  `auth`        TINYINT(1) DEFAULT 1,
  KEY `nametype_index` (`name`, `type`),
  KEY `domain_id` (`domain_id`),
  KEY `ordername` (`ordername`),
  CONSTRAINT `records_domain_id_ibfk` FOREIGN KEY (`domain_id`) REFERENCES `domains` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `supermasters` (
  `ip`          VARCHAR(64) NOT NULL,
  `nameserver`  VARCHAR(255) NOT NULL,
  `account`     VARCHAR(40) DEFAULT NULL,
  PRIMARY KEY (`ip`, `nameserver`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `comments` (
  `id`          INT AUTO_INCREMENT PRIMARY KEY,
  `domain_id`   INT NOT NULL,
  `name`        VARCHAR(255) NOT NULL,
  `type`        VARCHAR(10) NOT NULL,
  `modified_at` INT NOT NULL,
  `account`     VARCHAR(40) DEFAULT NULL,
  `comment`     TEXT NOT NULL,
  KEY `comments_name_type_idx` (`name`, `type`),
  KEY `comments_order_idx` (`domain_id`, `modified_at`),
  CONSTRAINT `comments_domain_id_ibfk` FOREIGN KEY (`domain_id`) REFERENCES `domains` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `domainmetadata` (
  `id`          INT AUTO_INCREMENT PRIMARY KEY,
  `domain_id`   INT NOT NULL,
  `kind`        VARCHAR(32),
  `content`     TEXT,
  KEY `domainmetadata_idx` (`domain_id`, `kind`),
  CONSTRAINT `domainmetadata_domain_id_ibfk` FOREIGN KEY (`domain_id`) REFERENCES `domains` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cryptokeys` (
  `id`          INT AUTO_INCREMENT PRIMARY KEY,
  `domain_id`   INT NOT NULL,
  `flags`       INT NOT NULL DEFAULT 0,
  `active`      BOOL,
  `published`   BOOL DEFAULT 1,
  `content`     TEXT,
  KEY `domainidindex` (`domain_id`),
  CONSTRAINT `cryptokeys_domain_id_ibfk` FOREIGN KEY (`domain_id`) REFERENCES `domains` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `tsigkeys` (
  `id`          INT AUTO_INCREMENT PRIMARY KEY,
  `name`        VARCHAR(255),
  `algorithm`   VARCHAR(50),
  `secret`      VARCHAR(255),
  UNIQUE KEY `namealgoindex` (`name`, `algorithm`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
SCHEMA

    success "Database configured."
}

# ──────────────────────────────────────────────
# Configure PowerDNS
# ──────────────────────────────────────────────

configure_powerdns() {
    header "Configuring PowerDNS"

    # Stop PowerDNS if running
    systemctl stop pdns 2>/dev/null || true

    # Remove default config backends that might conflict
    if [ "${OS_FAMILY}" = "debian" ]; then
        rm -f /etc/powerdns/pdns.d/bind.conf
        rm -f /etc/powerdns/pdns.d/pdns.simplebind.conf
    fi

    # Ensure config directory exists
    mkdir -p "${PDNS_DIR}/pdns.d"

    # ALIAS records are looked up here, not on the panel server.
    local resolver alias_config
    resolver=$(awk '$1 == "nameserver" && $2 !~ /%/ { print $2; exit }' /etc/resolv.conf)
    if [ -n "${resolver}" ]; then
        alias_config="expand-alias=yes
resolver=${resolver}"
    else
        alias_config="expand-alias=no"
        warn "No nameserver in /etc/resolv.conf: ALIAS records will not be answered."
    fi

    # Write main config
    info "Writing PowerDNS configuration..."
    install -m 640 /dev/null "${PDNS_CONF}"
    cat > "${PDNS_CONF}" <<PDNSCONF
# Nimisto PowerDNS Secondary Server Configuration
# Generated by nimisto install script on $(date -u +"%Y-%m-%d %H:%M:%S UTC")

# ── General ──
setuid=pdns
setgid=pdns
guardian=yes
daemon=yes

# ── Network ──
# Listen on both stacks (0.0.0.0, ::) when an IPv6 was configured, else IPv4
# only, so this slave answers and AXFRs over every stack it actually has.
local-address=${LOCAL_ADDRESS}
local-port=${PDNS_DNS_PORT}

# ── Backend ──
launch=gmysql
include-dir=${PDNS_DIR}/pdns.d

# ── Slave mode ──
secondary=yes
autosecondary=no
xfr-cycle-interval=60

# Allow AXFR from master (panel servers)
allow-axfr-ips=${PANEL_CIDR_LIST}
allow-notify-from=${PANEL_CIDR_LIST}

# ── ALIAS and DNAME records ──
${alias_config}
dname-processing=yes

# ── API ──
# Loopback only: this port has no encryption. ${API_TLS_UNIT} serves it over TLS.
webserver=yes
webserver-address=127.0.0.1
webserver-port=${PDNS_API_PORT}
webserver-allow-from=127.0.0.1/32
webserver-loglevel=none

api=yes
api-key=${API_KEY}

# ── Logging ──
loglevel=4
log-dns-queries=no
log-dns-details=no

# ── Security ──
server-id=disabled
version-string=anonymous
disable-syslog=no
PDNSCONF

    # Write MySQL backend config
    install -m 640 /dev/null "${PDNS_GMYSQL_CONF}"
    cat > "${PDNS_GMYSQL_CONF}" <<GMYSQLCONF
# PowerDNS MySQL backend configuration
gmysql-host=127.0.0.1
gmysql-port=3306
gmysql-dbname=${PDNS_DB_NAME}
gmysql-user=${PDNS_DB_USER}
gmysql-password=${DB_PASSWORD}
gmysql-dnssec=yes
GMYSQLCONF

    # Secure config files
    chmod 640 "${PDNS_CONF}"
    chmod 640 "${PDNS_GMYSQL_CONF}"
    chown root:pdns "${PDNS_CONF}" 2>/dev/null || true
    chown root:pdns "${PDNS_GMYSQL_CONF}" 2>/dev/null || true

    success "PowerDNS configured."
}

# ──────────────────────────────────────────────
# Serve the API over TLS
# ──────────────────────────────────────────────

# An nginx of its own in front of the API, so the key never crosses the network in clear.
# The certificate is self-signed: the panel trusts exactly this public key, by its pin.
configure_api_tls() {
    header "Configuring TLS for the API"

    local had_nginx=true
    command -v nginx &>/dev/null || had_nginx=false

    # The package starts its default site on port 80, which is not needed and cannot even start where IPv6 is
    # disabled. Masked, it stays down; an nginx that was here before is left alone.
    if [ "${had_nginx}" = "false" ]; then
        systemctl mask nginx > /dev/null 2>&1 || true
    fi

    info "Installing nginx..."
    if [ "${OS_FAMILY}" = "debian" ]; then
        DEBIAN_FRONTEND=noninteractive apt-get install -y -qq nginx openssl > /dev/null
    else
        dnf install -y -q nginx openssl > /dev/null
    fi
    if [ "${had_nginx}" = "false" ]; then
        systemctl unmask nginx > /dev/null 2>&1 || true
        systemctl disable nginx > /dev/null 2>&1 || true
    fi

    # A second run keeps the key, and with it the pin the panels already know.
    if [ ! -s "${API_TLS_KEY}" ] || [ ! -s "${API_TLS_CERT}" ]; then
        install -m 600 /dev/null "${API_TLS_KEY}"
        openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 3650 \
            -subj "/CN=nimisto-powerdns-api" -keyout "${API_TLS_KEY}" -out "${API_TLS_CERT}" 2>/dev/null
    fi
    chmod 600 "${API_TLS_KEY}"
    API_TLS_PIN=$(openssl x509 -in "${API_TLS_CERT}" -pubkey -noout \
        | openssl pkey -pubin -outform der | openssl dgst -sha256 -binary | openssl base64)

    local nginx_user="www-data" listen_v6="" allow_rules="" ip
    id "${nginx_user}" &>/dev/null || nginx_user="nginx"
    [ -n "${SERVER_IPV6}" ] && listen_v6="listen [::]:${API_PORT} ssl;"
    for ip in "${PANEL_IPS[@]}" "${PANEL_IPS6[@]}"; do
        [ -z "${ip}" ] && continue
        allow_rules="${allow_rules}        allow ${ip};"$'\n'
    done

    cat > "${API_TLS_CONF}" <<NGINXCONF
# Written by the Nimisto secondary nameserver installer; run by ${API_TLS_UNIT}.service.
user ${nginx_user};
worker_processes 1;
pid /run/${API_TLS_UNIT}.pid;
error_log stderr;

events {
    worker_connections 256;
}

http {
    access_log off;
    server_tokens off;
    client_max_body_size 64m;

    server {
        listen 0.0.0.0:${API_PORT} ssl;
        ${listen_v6}
        ssl_certificate ${API_TLS_CERT};
        ssl_certificate_key ${API_TLS_KEY};
        ssl_protocols TLSv1.2 TLSv1.3;

        # The panel servers and this host
${allow_rules}        allow 127.0.0.1;
        deny all;

        location / {
            proxy_pass http://127.0.0.1:${PDNS_API_PORT};
            proxy_http_version 1.1;
        }
    }
}
NGINXCONF

    cat > "/etc/systemd/system/${API_TLS_UNIT}.service" <<UNIT
[Unit]
Description=TLS for the PowerDNS API (Nimisto)
Wants=network-online.target
After=network-online.target pdns.service

[Service]
# "nginx -t" leaves a pid file with a label SELinux does not let the service open
ExecStartPre=/bin/rm -f /run/${API_TLS_UNIT}.pid
ExecStart=$(command -v nginx) -c ${API_TLS_CONF} -g 'daemon off;'
ExecReload=/bin/kill -HUP \$MAINPID
Restart=on-failure
RestartSec=2

[Install]
WantedBy=multi-user.target
UNIT

    # SELinux keeps nginx from opening connections, and from every port not labelled for HTTP, unless told otherwise
    if command -v getenforce &>/dev/null && [ "$(getenforce)" != "Disabled" ]; then
        setsebool -P httpd_can_network_connect on || warn "Could not set the SELinux boolean httpd_can_network_connect."
        if [ "${API_PORT}" != "8443" ]; then
            dnf install -y -q policycoreutils-python-utils > /dev/null || true
            semanage port -a -t http_port_t -p tcp "${API_PORT}" 2>/dev/null \
                || semanage port -m -t http_port_t -p tcp "${API_PORT}" \
                || warn "Could not label port ${API_PORT} for SELinux; nginx may not be able to open it."
        fi
        command -v restorecon &>/dev/null && restorecon -F "${API_TLS_CONF}" "${API_TLS_KEY}" "${API_TLS_CERT}"
    fi

    nginx -t -q -c "${API_TLS_CONF}" || fatal "nginx rejected ${API_TLS_CONF}."
    systemctl daemon-reload

    success "TLS configured."
}

# ──────────────────────────────────────────────
# Configure firewall
# ──────────────────────────────────────────────

configure_firewall() {
    if [ "${CONFIGURE_FIREWALL}" != "true" ]; then
        return
    fi

    header "Configuring Firewall"

    # UFW (Ubuntu/Debian)
    if command -v ufw &>/dev/null; then
        info "Configuring UFW..."

        ufw allow 53/tcp comment "DNS TCP" > /dev/null
        ufw allow 53/udp comment "DNS UDP" > /dev/null

        # ufw applies these to both IPv4 and IPv6 when the source is an IPv6
        # literal, so panel IPv4 and IPv6 addresses are handled the same way.
        for ip in "${PANEL_IPS[@]}" "${PANEL_IPS6[@]}"; do
            [ -z "${ip}" ] && continue
            ufw allow from "${ip}" to any port "${API_PORT}" proto tcp comment "PowerDNS API from Nimisto panel (${ip})" > /dev/null
        done

        # Reload if active
        if ufw status | grep -q "Status: active"; then
            ufw reload > /dev/null
            success "UFW rules added."
        else
            success "UFW rules added."
            warn "UFW is currently INACTIVE – the rules above are stored but not enforced."
            warn "To enable: ensure SSH (port 22) is allowed first, then run 'ufw enable'."
        fi

    # firewalld (RHEL/CentOS)
    elif command -v firewall-cmd &>/dev/null; then
        info "Configuring firewalld..."

        firewall-cmd --permanent --add-service=dns > /dev/null

        for ip in "${PANEL_IPS[@]}"; do
            firewall-cmd --permanent --add-rich-rule="rule family=ipv4 source address=${ip} port port=${API_PORT} protocol=tcp accept" > /dev/null
        done

        for ip in "${PANEL_IPS6[@]}"; do
            [ -z "${ip}" ] && continue
            firewall-cmd --permanent --add-rich-rule="rule family=ipv6 source address=${ip} port port=${API_PORT} protocol=tcp accept" > /dev/null
        done

        firewall-cmd --reload > /dev/null

        success "firewalld rules added."
    else
        warn "No supported firewall found (ufw/firewalld). Configure manually:"
        echo "  - Allow TCP/UDP port 53 from anywhere (DNS, IPv4 + IPv6)"
        echo "  - Allow TCP port ${API_PORT} from panel IPs only (API): ${PANEL_IPS[*]} ${PANEL_IPS6[*]}"
    fi
}

# ──────────────────────────────────────────────
# Start and verify
# ──────────────────────────────────────────────

start_and_verify() {
    header "Starting PowerDNS"

    info "Enabling and starting PowerDNS..."
    systemctl enable pdns "${API_TLS_UNIT}"
    systemctl restart pdns "${API_TLS_UNIT}"

    # Wait for startup
    sleep 2

    if systemctl is-active --quiet pdns; then
        success "PowerDNS is running."
    else
        error "PowerDNS failed to start. Checking logs..."
        journalctl -u pdns --no-pager -n 20
        fatal "PowerDNS failed to start. Check the logs above."
    fi

    if ! systemctl is-active --quiet "${API_TLS_UNIT}"; then
        journalctl -u "${API_TLS_UNIT}" --no-pager -n 20
        fatal "The TLS front end of the API failed to start. Check the logs above."
    fi

    # Test API
    info "Testing API connectivity..."
    local api_test_url="https://127.0.0.1:${API_PORT}/api/v1/servers/localhost"
    local http_code="" attempt
    for attempt in 1 2 3 4 5 6 7 8 9 10; do
        http_code=$(curl -sk --pinnedpubkey "sha256//${API_TLS_PIN}" -o /dev/null -w "%{http_code}" \
            -H @- "${api_test_url}" 2>/dev/null <<<"X-API-Key: ${API_KEY}" || true)
        [ "${http_code}" = "200" ] && break
        sleep 1
    done

    if [ "${http_code}" = "200" ]; then
        success "API is responding (HTTP 200)."
    else
        journalctl -u pdns -u "${API_TLS_UNIT}" --no-pager -n 20
        fatal "The API answers with HTTP ${http_code} instead of 200. Check the logs above."
    fi

    # Test DNS port
    if ss -tlnp | grep -q ":53 "; then
        success "DNS port 53 is listening."
    else
        warn "DNS port 53 does not appear to be listening."
    fi
}

# ──────────────────────────────────────────────
# Print results
# ──────────────────────────────────────────────

print_results() {
    header "Installation Complete"

    echo -e "${COLOR_GREEN}PowerDNS secondary server has been installed and configured.${COLOR_RESET}"
    echo ""
    echo -e "Enter the following values in the Nimisto panel at:"
    echo -e "${COLOR_BOLD}  /admin/ns-servers/create${COLOR_RESET}"
    echo ""

    if [ ${#PANEL_IPS[@]} -gt 1 ]; then
        echo -e "${COLOR_YELLOW}NOTE: ${#PANEL_IPS[@]} panel servers configured. Register this server in ALL panels.${COLOR_RESET}"
        echo ""
    fi

    echo -e "${COLOR_CYAN}┌─────────────────────────────────────────────────────────────────┐${COLOR_RESET}"
    echo -e "${COLOR_CYAN}│${COLOR_RESET}  ${COLOR_BOLD}PowerDNS API Connection Details${COLOR_RESET}                                ${COLOR_CYAN}│${COLOR_RESET}"
    echo -e "${COLOR_CYAN}├─────────────────────────────────────────────────────────────────┤${COLOR_RESET}"
    echo -e "${COLOR_CYAN}│${COLOR_RESET}                                                                 ${COLOR_CYAN}│${COLOR_RESET}"
    echo -e "${COLOR_CYAN}│${COLOR_RESET}  IPv4 Address: ${COLOR_GREEN}${SERVER_IP}${COLOR_RESET}"
    echo -e "${COLOR_CYAN}│${COLOR_RESET}  IPv6 Address: ${COLOR_GREEN}${SERVER_IPV6:-(none)}${COLOR_RESET}"
    echo -e "${COLOR_CYAN}│${COLOR_RESET}  API URL:     ${COLOR_GREEN}https://${SERVER_IP}:${API_PORT}${COLOR_RESET}"
    echo -e "${COLOR_CYAN}│${COLOR_RESET}  Certificate pin: ${COLOR_GREEN}${API_TLS_PIN}${COLOR_RESET}"
    echo -e "${COLOR_CYAN}│${COLOR_RESET}  API Key:     ${COLOR_GREEN}${API_KEY}${COLOR_RESET}"
    echo -e "${COLOR_CYAN}│${COLOR_RESET}  Panel IPs:   ${COLOR_GREEN}${PANEL_IPS[*]} ${PANEL_IPS6[*]}${COLOR_RESET}"
    echo -e "${COLOR_CYAN}│${COLOR_RESET}                                                                 ${COLOR_CYAN}│${COLOR_RESET}"
    echo -e "${COLOR_CYAN}└─────────────────────────────────────────────────────────────────┘${COLOR_RESET}"
    echo ""
    echo -e "${COLOR_BOLD}Service management:${COLOR_RESET}"
    echo "  systemctl status pdns       – check status"
    echo "  systemctl status ${API_TLS_UNIT}  – the TLS front end of the API"
    echo "  systemctl restart pdns      – restart"
    echo "  journalctl -u pdns -f       – follow logs"
    echo ""
    echo -e "${COLOR_BOLD}Configuration files:${COLOR_RESET}"
    echo "  ${PDNS_CONF}"
    echo "  ${PDNS_GMYSQL_CONF}"
    echo ""
    echo -e "${COLOR_BOLD}Database credentials:${COLOR_RESET}"
    echo "  Database: ${PDNS_DB_NAME}"
    echo "  User:     ${PDNS_DB_USER}"
    echo "  Password: ${DB_PASSWORD}"
    echo ""
    echo -e "${COLOR_BOLD}Test API from panel server:${COLOR_RESET}"
    echo "  curl -sk --pinnedpubkey 'sha256//${API_TLS_PIN}' -H 'X-API-Key: ${API_KEY}' https://${SERVER_IP}:${API_PORT}/api/v1/servers/localhost | python3 -m json.tool"
    echo ""
    echo -e "${COLOR_YELLOW}If the panel reports a connection timeout to port ${API_PORT}:${COLOR_RESET}"
    echo -e "${COLOR_YELLOW}  Many VPS/cloud providers run an EXTERNAL firewall in their control panel${COLOR_RESET}"
    echo -e "${COLOR_YELLOW}  that this script cannot configure. Open TCP ${API_PORT} from the panel IP(s)${COLOR_RESET}"
    echo -e "${COLOR_YELLOW}  there as well: ${PANEL_IPS[*]}${COLOR_RESET}"
    echo -e "${COLOR_YELLOW}  A 'connection timed out' (vs 'connection refused') means packets are${COLOR_RESET}"
    echo -e "${COLOR_YELLOW}  being dropped by a firewall, not that PowerDNS is down.${COLOR_RESET}"
    echo ""
    echo -e "${COLOR_YELLOW}IMPORTANT: Save the API key and database password securely.${COLOR_RESET}"
    echo -e "${COLOR_YELLOW}They are stored in ${PDNS_GMYSQL_CONF} on this server.${COLOR_RESET}"
    echo ""

    # Save credentials to a file
    local creds_file="/root/.nimisto-powerdns-credentials"
    install -m 600 /dev/null "${creds_file}"
    cat > "${creds_file}" <<CREDS
# Nimisto PowerDNS Secondary Server Credentials
# Generated on $(date -u +"%Y-%m-%d %H:%M:%S UTC")
#
# Enter these values at /admin/ns-servers/create in EACH Nimisto panel instance.

SERVER_IP=${SERVER_IP}
SERVER_IPV6=${SERVER_IPV6}
API_URL=https://${SERVER_IP}:${API_PORT}
API_TLS_PIN=${API_TLS_PIN}
API_KEY=${API_KEY}
PANEL_IPS=${PANEL_IPS[*]}
PANEL_IPS6=${PANEL_IPS6[*]}

DB_NAME=${PDNS_DB_NAME}
DB_USER=${PDNS_DB_USER}
DB_PASSWORD=${DB_PASSWORD}
CREDS
    chmod 600 "${creds_file}"
    info "Credentials saved to ${creds_file}"
}

# ──────────────────────────────────────────────
# Main
# ──────────────────────────────────────────────

main() {
    preflight
    collect_config
    fix_systemd_resolved

    header "Installing Packages"

    case "${OS_FAMILY}" in
        debian) install_debian ;;
        rhel)   install_rhel ;;
    esac

    configure_database
    configure_powerdns
    configure_api_tls
    configure_firewall
    start_and_verify
    print_results
}

main "$@"
