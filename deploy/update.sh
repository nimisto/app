#!/bin/bash
# ===========================================
# Nimisto – update
# ===========================================
# Moves an installation to another release. Run it inside tmux or screen: a dropped SSH session
# is survived (see "Signals and output"), but the rest of the output then only reaches the log.
#
# Usage:
#   ./update.sh v1.2.0               update to a release tag
#   ./update.sh v1.2.0 --no-backup   the same without a database dump
#   ./update.sh --rollback           go back to the version before the last update
#
# What an update does:
#   0. Refuses to start while another run holds .update.lock, while a one-off container of the
#      project (`docker compose run`) runs, or when tracked files of the clone were changed.
#      Makes this directory (0700), .env (0600), backups/ (0700) and every dump in it (0600) private
#   1. Records the version to go back to in .update-state
#   2. Checks out the tag and sets NIMISTO_VERSION in .env
#   3. Pulls the images, or builds them when NIMISTO_IMAGE_PREFIX is empty. The site is still up:
#      containers run from images, not from the clone
#   4. Turns maintenance mode on and dumps the database (unless --no-backup)
#   5. Recreates every container and waits for the start
#
# Exit status:
#   0  the new version runs: php finished its entrypoint (migrations, cache), every container
#      of the project is new, running and without restarts - checked twice, 5 s apart - and the
#      PHP workers can read the application
#   3  NOT confirmed and NOT rolled back: php is still starting at the hard cap, possibly in a
#      long migration. Maintenance mode stays on; the message says what to do
#   4  the update failed AND the automatic rollback failed; maintenance stays on
#   other  the update failed, with the status of the failing step (129/130/143 for a signal). The
#      previous version runs again, or was never stopped. .env keeps the operator's settings; only NIMISTO_VERSION goes
#      back. The database is never restored automatically; the message says how
#
# Signals and output: everything goes to the terminal and to backups/update-<timestamp>.log
# (rollback-<timestamp>.log) through one tee that outlives a dead reader. HUP, INT and TERM take
# the failure path; the recovery then ignores all three until it is done.
#
# Rollback:
#   Offers to replace the panel database (nimisto_panel only) with the newest complete pre-update
#   dump while only MySQL runs, and starts the previous version. Exit status: 0 done, 1 refused
#   (nothing touched), 3 still starting, 4 failed (maintenance on).
#
# Environment, for tests only:
#   NIMISTO_STARTUP_TIMEOUT  seconds after which a php start that is neither in a silent
#                            entrypoint phase nor growing its log counts as failed (default 600).
#                            The "not growing" window is a tenth of it (at least 3 s), the hard cap
#                            three times it

set -euo pipefail

INSTALL_DIR="$(cd "$(dirname "$0")" && pwd)"
REPO_DIR="$(dirname "$INSTALL_DIR")"
SELF_NAME="$(basename "$0")"

# shellcheck source=lib-env.sh
. "$INSTALL_DIR/lib-env.sh"

BACKUP_DIR="$INSTALL_DIR/backups"
ENV_FILE="$INSTALL_DIR/.env"
# The version to go back to: PREVIOUS_COMMIT= and PREVIOUS_VERSION=. Renamed into place whole.
STATE_FILE="$INSTALL_DIR/.update-state"
MAINTENANCE_DIR="$INSTALL_DIR/maintenance"
LOCK_FILE="$INSTALL_DIR/.update.lock"
TIMESTAMP=$(date +%Y%m%d_%H%M%S)
STARTUP_TIMEOUT="${NIMISTO_STARTUP_TIMEOUT:-600}"
case "$STARTUP_TIMEOUT" in
    ''|*[!0-9]*)
        echo "NIMISTO_STARTUP_TIMEOUT must be a whole number of seconds, got: $STARTUP_TIMEOUT" >&2
        exit 1
        ;;
esac
PROGRESS_WINDOW=$(( STARTUP_TIMEOUT / 10 ))
[ "$PROGRESS_WINDOW" -ge 3 ] || PROGRESS_WINDOW=3
STARTUP_HARD_CAP=$(( STARTUP_TIMEOUT * 3 ))
SETTLE_SECONDS=5
# Upper bound for one docker call while the start is judged: a hung daemon must
# not hang the wait (and with it the rollback) forever.
DOCKER_CALL_TIMEOUT=60

# The MySQL root password from .env. Callers hand it to `docker exec -e MYSQL_PWD`
# by name, through the environment: a value on the docker command line would be
# readable by every local account in /proc/<pid>/cmdline while the call runs.
mysql_root_pwd() { grep -m1 -E '^MYSQL_ROOT_PASSWORD=' "$ENV_FILE" | cut -d= -f2-; }

# Must match how docker/mysql/01-powerdns-schema.sql creates the panel database.
PANEL_RECREATE_SQL="DROP DATABASE IF EXISTS nimisto_panel; CREATE DATABASE nimisto_panel CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"

# Every container is described by one `docker inspect` line in this format:
# "<id> <compose one-off label> <running> <restart count> <name>".
INSPECT_FMT='{{.Id}} {{index .Config.Labels "com.docker.compose.oneoff"}} {{.State.Running}} {{.RestartCount}} {{.Name}}'

# How far the update got, read by the EXIT trap:
#   prepared - nothing has been changed yet
#   switched - the clone and .env name the new version; the old containers still run
#   started  - the old containers are gone or going
UPDATE_STAGE="prepared"
# Set at the start of an update:
START_COMMIT=""    # where the clone and .env stood
START_VERSION=""
UNCONFIRMED=0      # 1 when maintenance was already on: an earlier run did not end with a working site
GOOD_COMMIT=""     # the last version known to work, the target of the automatic rollback
GOOD_VERSION=""
ROLLBACK_ARMED=0   # 1 while a failure must be recovered from (see on_exit)
DB_BACKUP=""       # the complete pre-update dump, once it exists
DB_PARTIAL=""      # the dump while it is being written
LOG_FILE=""        # this run's log, once start_log has run
TEE_PID=""

# Colors
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
NC='\033[0m'

info()  { echo -e "${GREEN}[INFO]${NC} $*"; }
warn()  { echo -e "${YELLOW}[WARN]${NC} $*"; }
error() { echo -e "${RED}[ERROR]${NC} $*"; }

maintenance_on() {
    mkdir -p "$MAINTENANCE_DIR"
    touch "$MAINTENANCE_DIR/flag"
    info "Maintenance mode ON"
}
maintenance_off() {
    rm -f "$MAINTENANCE_DIR/flag"
    info "Maintenance mode OFF"
}

# ---- Lock and log ----

# One update or rollback at a time: two would snapshot, restore and recreate
# over each other. The lock lives as long as this process (fd 9).
take_lock() {
    if ! command -v flock >/dev/null 2>&1; then
        warn "flock is not installed: nothing prevents a second update or rollback from running at once"
        return 0
    fi
    exec 9>"$LOCK_FILE"
    if ! flock -n 9; then
        error "Another update or rollback is running in $INSTALL_DIR ($LOCK_FILE is locked). Nothing was changed."
        exit 1
    fi
}

# From here on everything goes to the terminal AND to $1, through one tee that
# ignores HUP, INT, TERM and PIPE and - with -p - carries on into the file when
# its own output is gone: an SSH session that dropped, or an operator's
# `| grep ...` or `| tee` that exited. This shell then never writes into a dead
# pipe, so a vanished reader can neither kill it by SIGPIPE (skipping every
# trap) nor cut the log short. PIPE is ignored here too, for anything written
# should the tee itself be gone. The tee does not hold the lock (fd 9).
start_log() {
    local tee_opts=(-a)
    LOG_FILE="$1"
    mkdir -p "$BACKUP_DIR"
    if tee -p -a /dev/null </dev/null >/dev/null 2>&1; then
        tee_opts=(-p -a)
    fi
    exec > >(exec 9>&-; trap '' HUP INT TERM PIPE; exec tee "${tee_opts[@]}" "$LOG_FILE") 2>&1
    TEE_PID=$!
    trap '' PIPE
    info "This run is also logged to $LOG_FILE"
}

# Lets the tee write out everything before the script's exit status is seen,
# so the terminal and the log both end with the last line.
close_log() {
    local i=0
    [ -n "$TEE_PID" ] || return 0
    exec >&- 2>&-
    if ! wait "$TEE_PID" 2>/dev/null; then
        while kill -0 "$TEE_PID" 2>/dev/null && [ "$i" -lt 50 ]; do
            sleep 0.1
            i=$((i + 1))
        done
    fi
    TEE_PID=""
}

# ---- The clone ----

# The clone may belong to another account than the one running this script (sudo); git refuses
# such a repository unless told otherwise.
repo_git() { git -c safe.directory="$REPO_DIR" -c advice.detachedHead=false -C "$REPO_DIR" "$@"; }

env_value() { grep -m1 -E "^$1=" "$ENV_FILE" | cut -d= -f2- || true; }

# Point the clone and .env at a commit and its version.
switch_to() {
    repo_git checkout -q --detach "$1" && env_set "$ENV_FILE" NIMISTO_VERSION "$2"
}

# Sets PREVIOUS_COMMIT and PREVIOUS_VERSION from the state file; fails when there is none or the
# commit is not in the clone.
read_state() {
    PREVIOUS_COMMIT=$(sed -n 's/^PREVIOUS_COMMIT=//p' "$STATE_FILE" 2>/dev/null) || true
    PREVIOUS_VERSION=$(sed -n 's/^PREVIOUS_VERSION=//p' "$STATE_FILE" 2>/dev/null) || true
    if [ -z "$PREVIOUS_COMMIT" ] || [ -z "$PREVIOUS_VERSION" ] \
        || ! repo_git cat-file -e "$PREVIOUS_COMMIT^{commit}" 2>/dev/null; then
        error "There is no earlier version to go back to ($STATE_FILE is missing or not usable)"
        return 1
    fi
}

# Tracked files are never edited by an installation; a changed one is the operator's, and a
# checkout would either refuse or lose it.
clone_is_clean() {
    local changed
    changed=$(repo_git status --short --untracked-files=no) || return 1
    [ -z "$changed" ] || { echo "$changed"; return 1; }
}

# Images of the version named in .env: pulled from the registry, or built from the clone. The
# database and Redis are always pulled, so that nothing is left to fetch once the stack is down.
get_images() {
    if [ -n "$(env_value NIMISTO_IMAGE_PREFIX)" ]; then
        docker compose pull
    else
        docker compose pull --ignore-buildable && docker compose build
    fi
}

# ---- Starting the stack and judging the start ----

# A docker call bounded by DOCKER_CALL_TIMEOUT, for the calls that judge a
# start: a daemon that stops answering fails the call instead of hanging.
dk() {
    timeout "$DOCKER_CALL_TIMEOUT" docker "$@"
}

# One INSPECT_FMT line per container of the Compose project, or of service $1 -
# one-off containers (`docker compose run`) included: they carry the project's
# labels, survive `down` and `up`, and `docker compose ps` lists them.
container_lines() {
    local ids
    ids=$(dk compose ps -a -q ${1:+"$1"} 2>/dev/null) || return 0
    [ -n "$ids" ] || return 0
    # shellcheck disable=SC2086 # one id per word
    dk inspect -f "$INSPECT_FMT" $ids 2>/dev/null || true
}

# The project's service containers, one id per line, sorted: never a one-off.
stack_ids() {
    container_lines | awk '$2 != "True" { print $1 }' | sort
}

# Names of the project's one-off containers that are running.
running_oneoffs() {
    container_lines | awk '$2 == "True" && $3 == "true" { sub(/^\//, "", $5); print $5 }'
}

# Is container id $1 one of the ids listed in $2?
is_listed() {
    case $'\n'"$2"$'\n' in
        *$'\n'"$1"$'\n'*) return 0 ;;
    esac
    return 1
}

show_container_logs() {
    echo "----- last 30 lines of the $2 container log -----"
    dk logs --tail 30 "$1" 2>&1 || true
    echo "---------------------------------------------------"
}

# Every service container of the project must be one created by this start
# (not in $1), running, and never restarted. Catches what php alone does not
# show - an nginx rejecting its config, say, in a restart loop.
check_stack() {
    local before="$1" lines id running restarts name bad=0
    lines=$(container_lines | awk '$2 != "True"')
    if [ -z "$lines" ]; then
        error "No containers are running"
        return 1
    fi
    while read -r id _ running restarts name; do
        if is_listed "$id" "$before"; then
            error "Container ${name#/} was not recreated by this start"
            bad=1
            continue
        fi
        if [ "$running" != "true" ] || [ "$restarts" != "0" ]; then
            error "Container ${name#/} is not running cleanly (running=$running, RestartCount=$restarts)"
            show_container_logs "$id" "${name#/}"
            bad=1
        fi
    done <<< "$lines"
    return "$bad"
}

# The entrypoint phases that may run long without a word: at its default
# verbosity `doctrine:migrations:migrate` prints nothing per migration, and
# neither does the cache warmup. $1 is the latest "[entrypoint]" line; the
# markers are docker/php/docker-entrypoint.sh's.
in_silent_phase() {
    case "$1" in
        *"[entrypoint] Running database migrations..."* \
        | *"[entrypoint] Syncing PowerDNS AXFR allow-list"* \
        | *"[entrypoint] Warming up cache..."*)
            return 0
            ;;
    esac
    return 1
}

# Judges a start that has just been made, with $1 the container ids that
# existed before it. Returns 0 once php has finished its entrypoint (it then
# logs "Starting supervisor..."), check_stack passes twice, SETTLE_SECONDS
# apart - the second pass catches a supervisord that dies right after the
# marker - and the workers can read the application (app_readable). Returns 1 on a failed start, 2 when php is still starting at the hard
# cap. Run from INSTALL_DIR. Time is measured with $SECONDS, docker calls are
# bounded by dk.
#
# Only a php container created by this start counts - never a one-off - and its
# log is read by container id, so neither the marker nor a clean RestartCount
# of an older generation (one left running because `down` failed) can pass for
# this start. A restart fails at once: the entrypoint runs under `set -e` and
# the service is `restart: unless-stopped`, so a failing migration is a restart
# loop. A slow start is not a failure: past STARTUP_TIMEOUT the wait goes on
# while php, running without restarts, is in a silent entrypoint phase
# (migrations, AXFR sync, cache warmup) or its log grew within the last
# PROGRESS_WINDOW seconds - up to STARTUP_HARD_CAP. At the cap such a php is
# left alone (return 2): it may be in the middle of a migration, and stopping
# it there is worse than waiting.
wait_for_startup() {
    local before="$1" start=$SECONDS elapsed=0 last_progress=0 lines=-1 n
    local line cid running restarts log phase
    info "Waiting for startup (failure if php is stuck outside a silent entrypoint phase after ${STARTUP_TIMEOUT}s; hard cap ${STARTUP_HARD_CAP}s)..."
    while :; do
        elapsed=$(( SECONDS - start ))
        cid=""
        running=""
        restarts=""
        phase=""
        line=$(set +o pipefail; container_lines php | awk '$2 != "True"' | head -1)
        read -r cid _ running restarts _ <<< "$line"
        if [ -n "$cid" ]; then
            if is_listed "$cid" "$before"; then
                echo ""
                error "The php container was not recreated ($cid predates this start); its state says nothing about this start"
                return 1
            fi
            if [ "$restarts" != "0" ]; then
                echo ""
                error "The php container restarted (RestartCount=$restarts): its entrypoint failed"
                show_container_logs "$cid" php
                return 1
            fi
            # Captured whole rather than piped into `grep -q`: an early exit
            # would SIGPIPE `docker logs`, and pipefail would hide the match.
            log=$(dk logs "$cid" 2>&1) || log=""
            n=$(printf '%s' "$log" | wc -l)
            if [ "$n" -gt "$lines" ]; then
                lines=$n
                last_progress=$elapsed
            fi
            phase=$(printf '%s\n' "$log" | grep -F '[entrypoint]' | tail -n 1) || phase=""
            case "$log" in
                *"Starting supervisor..."*)
                    if [ "$running" = "true" ]; then
                        echo ""
                        info "php finished its entrypoint; checking every container..."
                        check_stack "$before" || return 1
                        sleep "$SETTLE_SECONDS"
                        check_stack "$before" || return 1
                        if ! app_readable "$cid"; then
                            error "The PHP workers cannot read the application in the new php container: the image is faulty"
                            return 1
                        fi
                        info "Containers started successfully"
                        return 0
                    fi
                    ;;
            esac
        fi
        if [ "$elapsed" -ge "$STARTUP_HARD_CAP" ]; then
            echo ""
            if [ -n "$cid" ] && [ "$running" = "true" ] && [ "$restarts" = "0" ]; then
                warn "php is still starting after ${elapsed}s: running, no restarts, last at: ${phase:-no entrypoint line yet}"
                show_container_logs "$cid" php
                return 2
            fi
            error "php did not start within ${STARTUP_HARD_CAP}s"
            return 1
        fi
        if [ "$elapsed" -ge "$STARTUP_TIMEOUT" ] \
            && ! { [ "$running" = "true" ] && in_silent_phase "$phase"; } \
            && [ $(( elapsed - last_progress )) -ge "$PROGRESS_WINDOW" ]; then
            echo ""
            error "The php container did not finish initialization within ${STARTUP_TIMEOUT}s: it is not in a silent entrypoint phase (last: ${phase:-none}) and its log has not grown for $(( elapsed - last_progress ))s"
            [ -z "$cid" ] || show_container_logs "$cid" php
            return 1
        fi
        sleep 3
        printf "."
    done
}

# The one owner of "start the stack": every container is recreated
# (--force-recreate) and containers of services the compose file no longer has
# are removed, so nothing from before survives even when a preceding `down`
# failed; then the start is judged. Returns what wait_for_startup returns, or 1
# when `up` itself fails.
start_and_wait() {
    local before
    before=$(stack_ids) || before=""
    if ! docker compose up -d --force-recreate --remove-orphans; then
        error "docker compose up -d failed"
        return 1
    fi
    wait_for_startup "$before"
}

# $1 = "update" or "rollback": whose php is still starting, and what then.
print_still_starting() {
    echo ""
    echo "============================================="
    if [ "$1" = "rollback" ]; then
        echo -e "  ${YELLOW}Rollback NOT confirmed – the previous version's php is still starting after ${STARTUP_HARD_CAP}s${NC}"
    else
        echo -e "  ${YELLOW}Update NOT confirmed – the new version's php is still starting after ${STARTUP_HARD_CAP}s${NC}"
    fi
    echo "============================================="
    echo ""
    warn "php is running with no restarts and is still in its entrypoint: it may be in the middle of a"
    warn "long migration, so it was NOT stopped and nothing more was undone. Maintenance mode stays ON."
    echo "  cd $INSTALL_DIR"
    echo "  docker compose logs -f php        # wait for \"[entrypoint] Starting supervisor...\""
    echo "  docker compose ps                 # then: every container running, none restarting"
    echo "  rm maintenance/flag               # once both hold"
    if [ "$1" = "rollback" ]; then
        echo "  If it fails instead, the previous version cannot start either: find the cause in its log,"
        echo "  then run ./$SELF_NAME --rollback again."
    else
        echo "  ./$SELF_NAME --rollback     # instead, if it fails"
    fi
}

# ---- The panel database ----

# Complete = gzip reads back whole AND the last line is mysqldump's own trailer.
# `gunzip -t` alone proves nothing: a mysqldump cut short still makes valid gzip.
dump_is_complete() {
    local last
    last=$(gunzip -c "$1" 2>/dev/null | tail -n 1) || return 1
    case "$last" in
        "-- Dump completed"*) return 0 ;;
    esac
    return 1
}

# The one owner of "restore the panel database from a pre-update dump". It
# replaces nimisto_panel with the dump exactly: the database is dropped and
# recreated (PANEL_RECREATE_SQL, as at installation), then the
# --all-databases dump is fed through `mysql --one-database nimisto_panel`, which
# applies only the statements that run while nimisto_panel is the default
# database - so PowerDNS data, zones changed since the dump included, is never
# rewound. Migrations touch only the panel database. Grants live in mysql.db
# and survive the drop; the dump carries tables, data and triggers. Nothing is
# dropped unless dump_is_complete. Verified against a real mysql:8.4
# (tests/shell/verify-one-database.sh): a table created after the dump is
# gone, a trigger in the dump is back, the app user still connects, PowerDNS
# keeps its newer rows.
#
# Called only by --rollback, with php stopped and only MySQL running: dropping
# the panel database under live php and cron is never an option, so no
# pipeline for doing it by hand is ever printed. The root password goes to
# `docker exec -e MYSQL_PWD` by name from a subshell and never reaches output.
restore_db() {
    local dump="$1"
    if ! dump_is_complete "$dump"; then
        error "Refusing to restore from $dump: its last line is not mysqldump's"
        error "\"-- Dump completed\", so it may be cut short. Nothing was dropped."
        return 1
    fi
    # From the drop to the end of the import nothing may interrupt: a Ctrl-C or
    # kill there would leave the panel database dropped or half imported. The
    # docker calls inherit the ignored signals.
    local rc=0
    trap '' INT TERM
    (
        set -o pipefail
        MYSQL_PWD=$(mysql_root_pwd)
        export MYSQL_PWD
        docker exec -e MYSQL_PWD nimisto_mysql mysql -uroot -e "$PANEL_RECREATE_SQL" \
            && gunzip -c "$dump" | docker exec -i -e MYSQL_PWD nimisto_mysql mysql -uroot --one-database nimisto_panel
    ) || rc=$?
    trap - INT TERM
    return "$rc"
}

# The dump --rollback offers: the newest pre-update dump, else the newest other
# nimisto-db-*.sql.gz. A dump still being written, or cut short, is named
# *.sql.gz.partial and never matches.
pick_dump() {
    local d
    # shellcheck disable=SC2012 # newest by mtime; the names are ours, no odd characters
    d=$(set +o pipefail; ls -t "$BACKUP_DIR"/nimisto-db-pre-update-*.sql.gz 2>/dev/null | head -1)
    if [ -z "$d" ]; then
        # shellcheck disable=SC2012 # as above
        d=$(set +o pipefail; ls -t "$BACKUP_DIR"/nimisto-db-*.sql.gz 2>/dev/null | head -1)
    fi
    printf '%s' "$d"
}

# MySQL alone, healthy. `up --wait` where Compose has it (2.1.1+), else poll
# the healthcheck compose.yml defines.
start_mysql_alone() {
    local cid health
    if (set +o pipefail; docker compose up --help 2>/dev/null | grep -q -- '--wait'); then
        docker compose up -d --wait mysql
        return
    fi
    docker compose up -d mysql || return 1
    for _ in $(seq 1 60); do
        cid=$(docker compose ps -q mysql 2>/dev/null) || cid=""
        health=$(docker inspect -f '{{.State.Health.Status}}' "$cid" 2>/dev/null) || health=""
        [ "$health" = "healthy" ] && return 0
        sleep 3
    done
    error "MySQL did not become healthy within 180s"
    return 1
}

# --rollback only, after the code and configs are restored and before anything
# else starts: nothing writes while the dump is restored, and php starts on the
# restored schema.
offer_db_restore() {
    local dump answer=""
    dump=$(pick_dump)
    [ -n "$dump" ] || return 0
    read -rp "Replace the panel database (nimisto_panel) with $dump? Everything written since is lost; PowerDNS is left as is. [y/N] " answer || true
    case "$answer" in
        y|Y) ;;
        *)
            info "Database left as it is"
            return 0
            ;;
    esac
    info "Starting MySQL alone..."
    start_mysql_alone || return 1
    info "Restoring nimisto_panel from $dump..."
    if ! restore_db "$dump"; then
        error "Database restore failed"
        return 1
    fi
    info "Database restored"
}

print_db_notice() {
    echo ""
    if [ -z "$DB_BACKUP" ]; then
        warn "There is no pre-update dump (--no-backup): the database cannot be restored from this run."
        return 0
    fi
    warn "The database was NOT restored. The new version's migrations may have run, but the old"
    warn "containers kept writing until they were stopped, and a restore drops what they wrote."
    warn "Pre-update dump: $DB_BACKUP"
    warn "Only if the previous version cannot work with the database as it is, run"
    echo "  cd $INSTALL_DIR && ./$SELF_NAME --rollback"
    warn "and answer y: it stops the stack, replaces nimisto_panel with the newest pre-update dump"
    warn "while only MySQL runs (everything written to the panel since is lost; PowerDNS is left as"
    warn "is), then starts the previous version again. Never drop the panel database under running php."
}

# ---- Going back to the previous version ----

print_manual_recovery() {
    error "The previous version is NOT running. Maintenance mode stays ON. Next:"
    echo "  cd $INSTALL_DIR"
    echo "  docker compose logs --tail 100 php   # why it did not start"
    echo "  ./$SELF_NAME --rollback      # once the cause is fixed: the same restore again"
    echo "  docker compose ps                    # every container running, none restarting"
    echo "  By hand instead: git checkout ${PREVIOUS_COMMIT:-<commit>}, set NIMISTO_VERSION=${PREVIOUS_VERSION:-<version>} in .env,"
    echo "  docker compose up -d --force-recreate --remove-orphans, then rm maintenance/flag."
}

# The one owner of "go back to the previous version": the EXIT trap calls it with `auto`,
# --rollback with `manual`. Returns 0 once the previous version is running, with maintenance off;
# 2 when its php is still starting at the hard cap (left alone, maintenance ON); 1 otherwise, with
# maintenance left ON and the next steps printed. Always called as a condition, so `set -e` is off
# inside and every step checks its own status.
#
# `auto` goes back to the version this run found working (GOOD_*), `manual` to the one in the state
# file. They differ when an update to the running version, a repair, fails.
#
# The images of the previous version are normally still on this host; `up` pulls or builds them
# when they were pruned. The database is not restored here: the old containers kept writing
# between the dump and `down`. --rollback asks; the trap says how.
rollback_to_previous() {
    local mode="$1" rc

    if [ "$mode" = "auto" ]; then
        PREVIOUS_COMMIT="$GOOD_COMMIT"
        PREVIOUS_VERSION="$GOOD_VERSION"
    fi
    if ! cd "$INSTALL_DIR" || { [ "$mode" = "manual" ] && ! read_state; }; then
        print_manual_recovery
        return 1
    fi

    info "Stopping containers..."
    docker compose down || warn "docker compose down failed – continuing; the start below recreates every container"

    info "Switching back to $PREVIOUS_VERSION (.env keeps every other setting)..."
    if ! switch_to "$PREVIOUS_COMMIT" "$PREVIOUS_VERSION"; then
        error "Could not switch the clone back to $PREVIOUS_COMMIT"
        print_manual_recovery
        return 1
    fi

    if [ "$mode" = "manual" ] && ! offer_db_restore; then
        print_manual_recovery
        return 1
    fi

    info "Starting the previous version..."
    rc=0
    start_and_wait || rc=$?
    if [ "$rc" -eq 2 ]; then
        print_still_starting rollback
        return 2
    fi
    if [ "$rc" -ne 0 ]; then
        error "The previous version did not start either"
        print_manual_recovery
        return 1
    fi

    maintenance_off
    info "The previous version is running again"
    return 0
}

# What the EXIT trap does after a failure. Returns 0 when the site is back on the previous version,
# 2 when the previous version's php is still starting, 1 when the rollback failed.
recover_after_failure() {
    local rc="$1" rb=0

    echo ""
    if [ "$UPDATE_STAGE" != "started" ]; then
        # The containers are those this run found: only the clone and .env may have moved.
        error "Update failed (exit $rc) before anything was stopped."
        if [ "$UPDATE_STAGE" = "switched" ] && ! switch_to "$START_COMMIT" "$START_VERSION"; then
            error "The clone could not be switched back to $START_VERSION ($START_COMMIT)."
            error "Do that before any container is recreated: git checkout, and NIMISTO_VERSION in .env."
            return 1
        fi
        if [ "$UNCONFIRMED" = "1" ]; then
            warn "An earlier update or rollback had left maintenance mode on, so it stays on."
            warn "Check the stack: docker compose ps. Then update again, or run ./$SELF_NAME --rollback."
            return 0
        fi
        maintenance_off
        error "The site keeps running the PREVIOUS version. The update did not apply."
        return 0
    fi

    error "Update failed (exit $rc). Rolling back to the previous version..."
    rollback_to_previous auto || rb=$?
    echo ""
    case "$rb" in
        0)
            echo "============================================="
            echo -e "  ${RED}Update FAILED – the previous version is running${NC}"
            echo -e "  ${RED}(the database was NOT restored – see below)${NC}"
            echo "============================================="
            ;;
        2)
            ;;
        *)
            echo "============================================="
            echo -e "  ${RED}Update FAILED and the automatic rollback FAILED – the site is in maintenance mode${NC}"
            echo "============================================="
            ;;
    esac
    print_db_notice
    return "$rb"
}

# EXIT trap of both modes. When the update fails while ROLLBACK_ARMED, it
# recovers (see recover_after_failure); every time, it lets the log finish.
# Under `set -e` every step is a potential abort, and without this an operator
# was once left with an instance behind the maintenance page and a script that
# had already exited - an outage lasting until someone noticed. HUP, INT and
# TERM reach it through the traps set beside it, which turn them into a
# non-zero exit; without those, bash would run this trap with $? = 0 after a
# signal, and nothing would be undone.
#
# The recovery ignores HUP, INT and TERM: a dropped session, a second Ctrl-C or
# a kill must not cut a rollback in half. It runs in this shell, not in a
# pipeline, and its output reaches the log through start_log's tee.
#
# Exit status: the failing step's when the site is back on the previous
# version (1 instead of 3 or 4, which are reserved); 3 when the previous
# version's php is still starting; 4 when the rollback failed.
on_exit() {
    local rc=$? outcome=0
    if [ "$rc" -ne 0 ] && [ "$ROLLBACK_ARMED" = "1" ]; then
        ROLLBACK_ARMED=0
        set +e
        trap '' HUP INT TERM
        # What a failure, or a signal, leaves half-done: the dump being written,
        # the unpacked archive, the kept .env.local (app.bak/ has it too).
        [ -z "$DB_PARTIAL" ] || rm -f "$DB_PARTIAL"
        echo ""
        warn "Recovering from the failed update – do not interrupt: hang-ups, Ctrl-C and kill are ignored until it ends"
        recover_after_failure "$rc" || outcome=$?
        case "$outcome" in
            0) if [ "$rc" -eq 3 ] || [ "$rc" -eq 4 ]; then rc=1; fi ;;
            2) rc=3 ;;
            *) rc=4 ;;
        esac
    fi
    close_log
    exit "$rc"
}

# ---- Lock ----

take_lock

if [ ! -f "$ENV_FILE" ]; then
    error "$ENV_FILE not found: run ./install.sh first"
    exit 1
fi

# ---- Rollback mode ----

if [ "${1:-}" = "--rollback" ]; then
    start_log "$BACKUP_DIR/rollback-$TIMESTAMP.log"
    trap on_exit EXIT
    # A dropped session must not stop a rollback halfway. Ctrl-C and kill still
    # work, except while the panel database is being replaced (restore_db).
    trap '' HUP
    echo "============================================="
    echo "  Nimisto – Rollback"
    echo "============================================="
    echo ""

    # Nothing is touched, not even maintenance, for a backup that cannot be used.
    if ! read_state; then
        exit 1
    fi

    # On first, so a rollback that does not complete leaves the maintenance
    # page up, as the automatic one does.
    maintenance_on
    RB=0
    rollback_to_previous manual || RB=$?
    echo ""
    case "$RB" in
        0)
            info "Rollback complete. Check: docker compose ps"
            exit 0
            ;;
        2)
            exit 3
            ;;
        *)
            error "Rollback FAILED – the site is in maintenance mode"
            exit 4
            ;;
    esac
fi

# ---- Update mode ----

TAG="${1:-}"
NO_BACKUP="${2:-}"

if [ -z "$TAG" ] || { [ -n "$NO_BACKUP" ] && [ "$NO_BACKUP" != "--no-backup" ]; }; then
    echo "Usage:"
    echo "  $0 <tag>               update to a release, e.g. v1.2.0"
    echo "  $0 <tag> --no-backup   update without a database dump"
    echo "  $0 --rollback          go back to the previous version"
    exit 1
fi
if [[ ! "$TAG" =~ ^v[0-9]+\.[0-9]+\.[0-9]+([-.][0-9A-Za-z.-]+)?$ ]]; then
    error "Not a release tag: $TAG (expected something like v1.2.0)"
    exit 1
fi
VERSION="${TAG#v}"

# The log first, before any trap: every later line - the recovery's included - reaches the
# terminal and the log through the one signal-proof tee.
start_log "$BACKUP_DIR/update-$TIMESTAMP.log"
trap on_exit EXIT

echo "============================================="
echo "  Nimisto – Update to $TAG"
echo "============================================="
echo ""

cd "$INSTALL_DIR"

if ! clone_is_clean; then
    error "Git cannot read the clone, or tracked files were changed (listed above)."
    error "Settings belong in .env and compose.override.yml. Undo changes to other files, then update. Nothing was changed."
    exit 1
fi

if ! repo_git fetch --quiet --tags origin; then
    warn "Could not fetch from origin; looking for $TAG among the tags already here"
fi
if ! NEW_COMMIT=$(repo_git rev-parse --verify --quiet "refs/tags/$TAG^{commit}"); then
    error "There is no release $TAG. Nothing was changed."
    exit 1
fi

# A one-off container keeps running on the old image through `down` and `up`: refuse, before
# anything is changed, rather than update underneath it.
ONEOFFS=$(running_oneoffs)
if [ -n "$ONEOFFS" ]; then
    error "A one-off container of this project is running: $(echo "$ONEOFFS" | tr '\n' ' ')"
    error "It was started with \"docker compose run\" and would keep running through the update."
    error "Let it finish, or stop it (docker stop <name>), then run the update again. Nothing was changed."
    exit 1
fi

# From here a failure is recovered from (see on_exit); the signal traps make a hang-up, Ctrl-C or
# kill a failure too, with the conventional 128+n status.
ROLLBACK_ARMED=1
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM

# .env, the certificates' key and the dumps live here: no other account has any business in it.
chmod 700 "$INSTALL_DIR" "$BACKUP_DIR"
chmod 600 "$ENV_FILE"
find "$BACKUP_DIR/" -maxdepth 1 -type f -name 'nimisto-db-*' -exec chmod 600 {} +

# ---- Step 1: Remember the version that works ----

START_COMMIT=$(repo_git rev-parse HEAD)
START_VERSION=$(env_value NIMISTO_VERSION)
info "[1/5] Current version: $START_VERSION ($START_COMMIT)"
[ ! -e "$MAINTENANCE_DIR/flag" ] || UNCONFIRMED=1
if [ "$UNCONFIRMED" = "1" ] && read_state 2>/dev/null; then
    # The current version never proved itself: keep pointing at the one before it.
    warn "Maintenance mode is on: an earlier run did not end with a working site. Falling back to $PREVIOUS_VERSION if this one fails too"
    GOOD_COMMIT="$PREVIOUS_COMMIT"
    GOOD_VERSION="$PREVIOUS_VERSION"
else
    GOOD_COMMIT="$START_COMMIT"
    GOOD_VERSION="$START_VERSION"
    # An update to the running version is a repair; --rollback must still lead to the one before.
    if [ "$START_COMMIT" != "$NEW_COMMIT" ] || ! read_state 2>/dev/null; then
        printf 'PREVIOUS_COMMIT=%s\nPREVIOUS_VERSION=%s\n' "$START_COMMIT" "$START_VERSION" > "$STATE_FILE.new"
        mv "$STATE_FILE.new" "$STATE_FILE"
    fi
fi

# ---- Step 2: Switch the clone ----

info "[2/5] Switching to $TAG..."
UPDATE_STAGE="switched"
switch_to "$NEW_COMMIT" "$VERSION"

# ---- Step 3: Images ----

# Before anything stops: a pull or build that fails must be a no-op, not an outage.
info "[3/5] Getting the images..."
get_images

# ---- Step 4: Database dump ----

# Behind the maintenance page and as late as possible: what users write after the dump is lost
# when it is restored.
maintenance_on
if [ "$NO_BACKUP" != "--no-backup" ]; then
    info "[4/5] Creating database backup..."
    DUMP_FILE="$BACKUP_DIR/nimisto-db-pre-update-${TIMESTAMP}.sql.gz"

    # Written under a .partial name and renamed only once mysqldump AND gzip have
    # both succeeded (pipefail): a dump cut short must never carry the name that
    # --rollback and the "keep last 5" cleanup look for (nimisto-db-*.sql.gz).
    # on_exit deletes the partial file after a failure or a signal. Created 0600
    # first: the redirect below truncates it and keeps that mode, and so does mv.
    DB_PARTIAL="$DUMP_FILE.partial"
    install -m 600 /dev/null "$DB_PARTIAL"
    DUMP_RC=0
    MYSQL_PWD=$(mysql_root_pwd) docker exec -e MYSQL_PWD \
        nimisto_mysql mysqldump \
        -uroot --all-databases --single-transaction \
        2>/dev/null | gzip > "$DB_PARTIAL" || DUMP_RC=$?
    if [ "$DUMP_RC" -ne 0 ]; then
        rm -f "$DB_PARTIAL"
        error "Database backup failed (exit $DUMP_RC); no dump was kept"
        exit "$DUMP_RC"
    fi
    mv "$DB_PARTIAL" "$DUMP_FILE"
    DB_PARTIAL=""
    DB_BACKUP="$DUMP_FILE"

    DB_SIZE=$(du -sh "$DB_BACKUP" | cut -f1)
    info "Database backup saved: $DB_BACKUP ($DB_SIZE)"
else
    warn "[4/5] Skipping database backup (--no-backup)"
fi

# ---- Step 5: Restart ----

info "[5/5] Restarting containers..."
UPDATE_STAGE="started"
docker compose down

# A start that fails is a failed update, not a warning: exit non-zero and let
# on_exit roll back. A php still starting at the hard cap is neither: it is left
# running, un-rolled-back, with maintenance on (exit 3).
echo ""
START_RC=0
start_and_wait || START_RC=$?
if [ "$START_RC" -eq 2 ]; then
    ROLLBACK_ARMED=0
    trap - HUP INT TERM
    print_still_starting update
    exit 3
fi
if [ "$START_RC" -ne 0 ]; then
    error "The new version did not start"
    exit 1
fi

# The update has succeeded: disarm the recovery first, so nothing from here on
# - lifting maintenance included - can roll it back. The EXIT trap stays, to
# let the log finish.
ROLLBACK_ARMED=0
trap - HUP INT TERM
maintenance_off

# ---- Done ----

echo ""
echo "============================================="
echo -e "  ${GREEN}Update complete!${NC}"
echo "============================================="
echo ""
echo "  Verify:  docker compose ps"
echo "  Logs:    docker compose logs -f php"
echo "  Rollback: ./update.sh --rollback"
echo ""
# Clean up old backups (keep the last 5 of this script; other dumps are the operator's). `|| true`: with no dump in backups/ at all
# (an install only ever updated with --no-backup) ls fails, and pipefail would
# turn a finished update into a non-zero exit.
# shellcheck disable=SC2012 # the names are ours, no odd characters
BACKUP_COUNT=$( (ls -1 "$BACKUP_DIR"/nimisto-db-pre-update-*.sql.gz 2>/dev/null || true) | wc -l)
if [ "$BACKUP_COUNT" -gt 5 ]; then
    # shellcheck disable=SC2012 # as above
    ls -t "$BACKUP_DIR"/nimisto-db-pre-update-*.sql.gz | tail -n +6 | xargs rm -f
    info "Cleaned up old backups (kept last 5)"
fi
