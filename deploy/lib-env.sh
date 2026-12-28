#!/bin/bash
# ===========================================
# Nimisto – .env helpers (shared)
# ===========================================
# Sourced by install.sh, update.sh, enable-ssl.sh and configure-network.sh. Functions only – sourcing
# has no side effects. Linux only (GNU coreutils), like the scripts using it. Also the two checks
# that a started stack serves the panel: app_readable and panel_answers.

# app_readable CONTAINER – 0 when the user the php-fpm workers run as can read the application in
# the php container CONTAINER and boot it. Every container can be running while the panel answers
# nothing but "File not found": an image whose directories lacked the search bit did exactly that.
# Works in maintenance mode, which nginx answers by itself.
app_readable() {
    timeout 60 docker exec -u www-data "$1" sh -c 'test -r public/index.php && php bin/console list --quiet' >/dev/null 2>&1
}

# panel_answers – 0 when the login page comes back through nginx and php-fpm, asked inside the
# nginx container, so that neither DNS nor a firewall is part of the answer. Tried for half a
# minute. Run from the directory of compose.yml, with maintenance mode off.
panel_answers() {
    local i
    for i in 1 2 3 4 5 6 7 8 9 10; do
        timeout 20 docker compose exec -T nginx wget -q -O /dev/null --no-check-certificate https://127.0.0.1/login \
            >/dev/null 2>&1 && return 0
        sleep 3
    done
    return 1
}

# env_set FILE KEY VALUE – replace the KEY= line in FILE with KEY=VALUE, or
# append that line when there is none. FILE holds every secret of the install,
# so a replaced FILE is 0600 and keeps its owner: the temp file that mv puts in
# its place gets both before anything is written into it. The owner matters on
# an install run without root (install.sh --skip-prep), where these scripts may
# still be started with sudo.
env_set() {
    local file="$1" key="$2" value="$3"
    local tmp="$file.tmp"
    if grep -qE "^${key}=" "$file"; then
        install -m 600 /dev/null "$tmp"
        chown --reference="$file" "$tmp"
        awk -v k="$key" -v v="$value" 'BEGIN{FS=OFS="="}
            $1==k{print k"="v; next}{print}' "$file" > "$tmp"
        mv "$tmp" "$file"
    else
        printf '%s=%s\n' "$key" "$value" >> "$file"
    fi
}
