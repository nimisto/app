#!/bin/bash
# ===========================================
# Nimisto – Network Binding Configuration
# ===========================================
# Binds the DNS server (PowerDNS) and/or the panel/web (nginx) to specific host
# IP addresses instead of every interface. Dual-stack: each service can take one
# IPv4 and one IPv6. Use this on a server with more than one IP to make the
# authoritative DNS answer on a dedicated address, separate from the panel.
#
# How it works: it writes a compose.override.yml with `ports: !override`
# listing the exact host publishes, and records the effective binding in .env as
# NET_DNS_BIND / NET_PANEL_BIND (read only by the panel for a status card). The
# container listeners stay on 0.0.0.0/:: inside their namespace; which host IP is
# exposed is chosen by the Docker publish. Changes are applied by recreating the
# affected containers (docker compose up -d).
#
# Usage:
#   ./configure-network.sh                                  # interactive
#   ./configure-network.sh --dns-ipv4 203.0.113.10 \
#                          --dns-ipv6 2001:db8::10 \
#                          --panel-ipv4 203.0.113.9 \
#                          --panel-ipv6 2001:db8::9 --yes
#   ./configure-network.sh --dns-ip 203.0.113.10            # single IP (v4 or v6)
#   ./configure-network.sh --reset                          # back to all interfaces
#   ./configure-network.sh --no-apply                       # write files, don't restart
#
# Flags:
#   --dns-ipv4 IP / --dns-ipv6 IP     host IPs the DNS server (53) listens on
#   --panel-ipv4 IP / --panel-ipv6 IP host IPs the panel/web (80/443) listens on
#   --dns-ip IP / --panel-ip IP       shorthand, routed to v4/v6 by the address
#   --reset       revert DNS and panel to all interfaces (remove the override)
#   --force       skip the "IP exists on this host" safety check
#   --no-apply    write files but do not run docker compose up -d
#   --yes         non-interactive; needs at least one --*-ip* flag or --reset
#
# Run from the install directory (where .env and compose.yml live).
# After changing the DNS IP, open the new address on the host and provider
# firewall for 53/tcp+udp (both IPv4 and IPv6), point secondary NS servers and the
# NS/glue A+AAAA records at it. IPv6 publishing needs the Docker daemon's
# ip6tables support (install.sh host preparation enables it).

set -euo pipefail

# --- Colours / helpers ---
if [ -t 1 ]; then
    RED=$'\033[0;31m'; GREEN=$'\033[0;32m'; YELLOW=$'\033[0;33m'; BOLD=$'\033[1m'; NC=$'\033[0m'
else
    RED=''; GREEN=''; YELLOW=''; BOLD=''; NC=''
fi
info()  { echo "${GREEN}[+]${NC} $*"; }
warn()  { echo "${YELLOW}[!]${NC} $*"; }
err()   { echo "${RED}[x]${NC} $*" >&2; }
header(){ echo; echo "${BOLD}=== $* ===${NC}"; }

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"

# Shared binding helpers
if [ -f "$SCRIPT_DIR/lib-netbind.sh" ]; then
    # shellcheck source=lib-netbind.sh
    . "$SCRIPT_DIR/lib-netbind.sh"
else
    err "lib-netbind.sh not found next to this script."; exit 1
fi
# env_set (ships alongside this script, like lib-netbind.sh).
if [ -f "$SCRIPT_DIR/lib-env.sh" ]; then
    # shellcheck source=lib-env.sh
    . "$SCRIPT_DIR/lib-env.sh"
else
    err "lib-env.sh not found next to this script."; exit 1
fi

# --- Parse args (before locating the install dir, so --help works anywhere) ---
DNS_V4=""; DNS_V6=""; PANEL_V4=""; PANEL_V6=""
DO_RESET=0; FORCE=0; NO_APPLY=0; ASSUME_YES=0; ANY_FLAG=0

# Route a bare --dns-ip/--panel-ip value into the right family slot.
route_ip() { # $1=which(dns|panel) $2=ip
    local fam; fam=$(nb_ip_family "$2")
    case "$1:$fam" in
        dns:4)   DNS_V4="$2" ;;
        dns:6)   DNS_V6="$2" ;;
        panel:4) PANEL_V4="$2" ;;
        panel:6) PANEL_V6="$2" ;;
        *) err "'$2' does not look like an IPv4 or IPv6 address."; exit 1 ;;
    esac
}

while [ $# -gt 0 ]; do
    case "$1" in
        --dns-ipv4)   DNS_V4="${2:-}";   ANY_FLAG=1; shift 2 ;;
        --dns-ipv6)   DNS_V6="${2:-}";   ANY_FLAG=1; shift 2 ;;
        --panel-ipv4) PANEL_V4="${2:-}"; ANY_FLAG=1; shift 2 ;;
        --panel-ipv6) PANEL_V6="${2:-}"; ANY_FLAG=1; shift 2 ;;
        --dns-ip)     route_ip dns "${2:-}";   ANY_FLAG=1; shift 2 ;;
        --panel-ip)   route_ip panel "${2:-}"; ANY_FLAG=1; shift 2 ;;
        --reset)      DO_RESET=1; shift ;;
        --force)      FORCE=1; shift ;;
        --no-apply)   NO_APPLY=1; shift ;;
        --yes|-y)     ASSUME_YES=1; shift ;;
        -h|--help)    sed -n '2,45p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
        *) err "Unknown argument: $1"; exit 1 ;;
    esac
done

# --- Locate the install directory (where .env + compose file live) ---
INSTALL_DIR="$SCRIPT_DIR"
if [ ! -f "$INSTALL_DIR/.env" ]; then
    err "$INSTALL_DIR/.env not found: run ./install.sh first."
    exit 1
fi
ENV_FILE="$INSTALL_DIR/.env"


show_current() {
    header "Current binding (from .env)"
    local dns panel
    dns=$(grep -E '^NET_DNS_BIND=' "$ENV_FILE" | cut -d= -f2- || true)
    panel=$(grep -E '^NET_PANEL_BIND=' "$ENV_FILE" | cut -d= -f2- || true)
    echo "  DNS server : ${dns:-all interfaces (0.0.0.0, ::)}"
    echo "  Panel/web  : ${panel:-all interfaces (0.0.0.0, ::)}"
}

validate_ip_choice() {
    local ip="$1" what="$2"
    [ -z "$ip" ] && return 0
    if [ -z "$(nb_ip_family "$ip")" ]; then
        err "'$ip' ($what) does not look like an IP address."; exit 1
    fi
    if [ "$FORCE" -ne 1 ] && ! nb_ip_on_host "$ip"; then
        err "IP $ip ($what) is not assigned to this host."
        warn "Assigned addresses:"; nb_list_host_ips | sed 's/^/      /'
        warn "Add it to an interface first, or pass --force to override."
        exit 1
    fi
}

# ============================================================
header "Nimisto network binding"
echo "Install dir: $INSTALL_DIR"
show_current

# --- Interactive prompts ---
if [ "$DO_RESET" -eq 0 ] && [ "$ASSUME_YES" -eq 0 ] && [ "$ANY_FLAG" -eq 0 ]; then
    echo
    echo "Detected host IP addresses:"
    nb_list_host_ips | sed 's/^/  - /'
    echo
    echo "Leave a field blank to use all interfaces for that family."
    DEF_D4=$(nb_list_host_ips | grep -E '^[0-9]+\.' | head -n1 || true)
    read -rp "DNS server IPv4 [${DEF_D4}]: " DNS_V4; DNS_V4="${DNS_V4:-$DEF_D4}"
    read -rp "DNS server IPv6 (blank = none): " DNS_V6
    read -rp "Panel/web IPv4 (blank = all interfaces): " PANEL_V4
    read -rp "Panel/web IPv6 (blank = none): " PANEL_V6
fi

if [ "$ASSUME_YES" -eq 1 ] && [ "$DO_RESET" -eq 0 ] && [ "$ANY_FLAG" -eq 0 ]; then
    err "--yes needs at least one --*-ip/--*-ipv4/--*-ipv6 flag, or --reset."; exit 1
fi

if [ "$DO_RESET" -eq 1 ]; then
    DNS_V4=""; DNS_V6=""; PANEL_V4=""; PANEL_V6=""
else
    validate_ip_choice "$DNS_V4" "DNS IPv4"
    validate_ip_choice "$DNS_V6" "DNS IPv6"
    validate_ip_choice "$PANEL_V4" "panel IPv4"
    validate_ip_choice "$PANEL_V6" "panel IPv6"

    # Warn if IPv6 was requested but Docker IPv6 publishing looks disabled.
    if { [ -n "$DNS_V6" ] || [ -n "$PANEL_V6" ]; } && ! nb_ipv6_publish_enabled; then
        warn "Docker IPv6 published ports appear disabled (ip6tables:false in /etc/docker/daemon.json)."
        warn "The IPv6 bindings will not work until it is enabled (re-run install.sh host prep, or set"
        warn '  "ip6tables": true in /etc/docker/daemon.json and restart docker).'
        if [ "$ASSUME_YES" -eq 0 ]; then
            read -rp "Continue anyway? [y/N]: " C
            case "$C" in [yY]|[yY][eE][sS]) ;; *) err "Aborted."; exit 0 ;; esac
        fi
    fi
fi

# --- Effective binding strings; nothing is written before the confirmation ---
nb_effective_binding "$DNS_V4" "$DNS_V6" "$PANEL_V4" "$PANEL_V6"

header "New binding"
echo "  DNS server : ${NB_DNS_BIND:-all interfaces (0.0.0.0, ::)}"
echo "  Panel/web  : ${NB_PANEL_BIND:-all interfaces (0.0.0.0, ::)}"

if [ "$ASSUME_YES" -eq 0 ]; then
    echo
    read -rp "Apply this binding and restart containers? [y/N]: " CONFIRM
    case "$CONFIRM" in [yY]|[yY][eE][sS]) ;; *) warn "Aborted. No changes applied."; exit 0 ;; esac
fi

# --- Back up .env and record the effective binding for the panel card ---
BACKUP="$ENV_FILE.bak.$(date -u +%Y%m%d%H%M%S)"
# Same owner as .env, and 0600 whatever mode .env has: it is a copy of every secret.
cp -p "$ENV_FILE" "$BACKUP"
chmod 600 "$BACKUP"
info "Backed up .env → $(basename "$BACKUP")"
env_set "$ENV_FILE" NET_DNS_BIND "$NB_DNS_BIND"
env_set "$ENV_FILE" NET_PANEL_BIND "$NB_PANEL_BIND"
nb_write_override "$INSTALL_DIR" "$DNS_V4" "$DNS_V6" "$PANEL_V4" "$PANEL_V6"
info "Updated .env + compose.override.yml"

# --- Apply ---
if [ "$NO_APPLY" -eq 1 ]; then
    warn "--no-apply: files written, containers NOT restarted."
    warn "Apply later with: cd $INSTALL_DIR && docker compose up -d"
    exit 0
fi

header "Applying (docker compose up -d)"
cd "$INSTALL_DIR"
# php is recreated too so the panel's read-only "network binding" card reflects
# the new NET_* values immediately.
if docker compose up -d nginx powerdns php; then
    info "Containers updated."
else
    err "docker compose failed. Your previous .env is at $(basename "$BACKUP")."
    err "Remove compose.override.yml to fall back to all-interfaces."
    exit 1
fi

header "Done"
cat <<NOTE
DNS server publishes on : ${NB_DNS_BIND:-all interfaces}
Panel/web publishes on  : ${NB_PANEL_BIND:-all interfaces}

Next, for each DNS IP (IPv4 and IPv6):
  - Firewall (host ufw + provider): open 53/tcp AND 53/udp. 53/tcp is mandatory
    for AXFR to your secondary NS servers.
  - Secondary NS servers: their primary/AXFR source must point at the DNS IP(s).
  - NS / glue records must resolve to the DNS IP(s): A for IPv4, AAAA for IPv6.
Revert anytime with: ./configure-network.sh --reset
NOTE
