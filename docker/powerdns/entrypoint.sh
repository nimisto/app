#!/bin/sh
# PowerDNS entrypoint with auto-reload on AXFR config changes
#
# AXFR allowed IPs are read from (in priority order):
#   1. /shared/axfr-ips.conf  – written by the app when NS servers change
#   2. PDNS_AXFR_IPS env var  – fallback for manual override
#   3. 127.0.0.1              – default (no external AXFR)

: "${POWERDNS_DB_PASSWORD:?}" "${PDNS_API_KEY:?}"

SHARED_FILE="/shared/axfr-ips.conf"
CONFIG_TPL="/etc/powerdns/pdns.conf.tpl"
CONFIG="/etc/powerdns/pdns.conf"

get_axfr_ips() {
    if [ -f "$SHARED_FILE" ] && [ -s "$SHARED_FILE" ]; then
        cat "$SHARED_FILE"
    elif [ -n "$PDNS_AXFR_IPS" ]; then
        echo "$PDNS_AXFR_IPS"
    else
        echo "127.0.0.1"
    fi
}

# The resolver that looks up ALIAS targets: PDNS_RESOLVER, else the one of the container.
get_resolver() {
    if [ -n "$PDNS_RESOLVER" ]; then
        echo "$PDNS_RESOLVER"
    else
        awk '$1 == "nameserver" { print $2; exit }' /etc/resolv.conf
    fi
}

# The addresses to notify of a changed zone. PowerDNS by itself notifies the names in the NS records only,
# and those reach nobody as long as they have no address in DNS: the secondaries would then wait for the
# refresh interval of the zone. Networks and the loopback default are for transfers, not for notifying.
get_notify_ips() {
    echo "$1" | tr ',' '\n' | tr -d ' ' | grep -v -e '/' -e '^127\.' -e '^::1$' -e '^$' | paste -sd, -
}

generate_config() {
    AXFR_IPS=$(get_axfr_ips)
    NOTIFY_IPS=$(get_notify_ips "$AXFR_IPS")
    RESOLVER=$(get_resolver)
    cp "$CONFIG_TPL" "$CONFIG"
    {
        echo "gmysql-password=${POWERDNS_DB_PASSWORD}"
        echo "api-key=${PDNS_API_KEY}"
        echo "allow-axfr-ips=${AXFR_IPS}"
        if [ -n "$NOTIFY_IPS" ]; then
            echo "also-notify=${NOTIFY_IPS}"
        fi
        if [ -n "$RESOLVER" ]; then
            echo "resolver=${RESOLVER}"
            echo "expand-alias=yes"
        fi
    } >> "$CONFIG"
    echo "[entrypoint] allow-axfr-ips=${AXFR_IPS}"
}

file_hash() {
    if [ -f "$SHARED_FILE" ]; then
        md5sum "$SHARED_FILE" 2>/dev/null | cut -d' ' -f1
    else
        echo "none"
    fi
}

# Initial config generation and start
generate_config
pdns_server --guardian=no --daemon=no &
PDNS_PID=$!
LAST_HASH=$(file_hash)

# Watch for config changes and auto-restart
while kill -0 $PDNS_PID 2>/dev/null; do
    sleep 10
    CURRENT_HASH=$(file_hash)
    if [ "$CURRENT_HASH" != "$LAST_HASH" ]; then
        echo "[entrypoint] AXFR config changed, restarting PowerDNS..."
        generate_config
        kill $PDNS_PID
        wait $PDNS_PID 2>/dev/null
        pdns_server --guardian=no --daemon=no &
        PDNS_PID=$!
        LAST_HASH=$CURRENT_HASH
    fi
done

# If pdns_server exited, propagate exit code
wait $PDNS_PID
exit $?
