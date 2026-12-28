#!/bin/bash
# ===========================================
# update.sh – failure and rollback scenarios, no real Docker
# ===========================================
# Builds a throwaway origin repository with the tags v1.0.0, v2.0.0 and v3.0.0 and a clone on
# v1.0.0 that runs, puts tests/shell/fake-docker first on PATH as `docker`, and takes
# deploy/update.sh through each scenario. Each one asserts the exit status, which version the
# clone, .env and the containers are on, that .env and the certificates are never rolled back,
# the private modes, the log and the maintenance flag.
#
# Usage: tests/shell/update.sh          (KEEP_WORK=1 keeps the work directory)
# Needs bash, coreutils and git; no container is started. update.sh targets Linux, so on a Mac
# run it in a throwaway container:
#   docker run --rm -v "$PWD":/repo:ro debian:bookworm-slim \
#     sh -c 'apt-get update -qq && apt-get install -yqq git >/dev/null && /repo/tests/shell/update.sh'

set -uo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
REPO="$(cd "$HERE/../.." && pwd)"
WORK=$(mktemp -d "${TMPDIR:-/tmp}/nimisto-update-sh.XXXXXX")
ORIGIN="$WORK/origin"
ORIG="$WORK/clone"

FAILED=0
PASSED=0

mkdir -p "$WORK/bin"
cp "$HERE/fake-docker" "$WORK/bin/docker"
chmod +x "$WORK/bin/docker"
export PATH="$WORK/bin:$PATH"
for v in $(env | sed -n 's/^\(FAKE_[A-Z_]*\)=.*/\1/p'); do unset "$v"; done
unset NIMISTO_STARTUP_TIMEOUT
export GIT_CONFIG_GLOBAL=/dev/null GIT_AUTHOR_NAME=t GIT_AUTHOR_EMAIL=t@example.com GIT_COMMITTER_NAME=t GIT_COMMITTER_EMAIL=t@example.com

# ---- Fixture ----

release() {
    local extra=""
    [ "$1" = 1.0.0 ] || extra='  extra:\n    image: busybox\n'
    echo "$1" > "$ORIGIN/VERSION"
    # shellcheck disable=SC2059 # the newlines of $extra are meant
    printf "# release: $1\nservices:\n  php:\n    image: nimisto-php\n  nginx:\n    image: nimisto-nginx\n  mysql:\n    image: mysql:8.4\n$extra" \
        > "$ORIGIN/deploy/compose.yml"
    # Every release shifts the lines of update.sh: bash reads a script while it runs, and a
    # checkout that overwrote the file in place would continue in the wrong line.
    { head -1 "$REPO/deploy/update.sh"; seq "${1%%.*}00" | sed 's/^/# /'; tail -n +2 "$REPO/deploy/update.sh"; } > "$ORIGIN/deploy/update.sh"
    chmod +x "$ORIGIN/deploy/update.sh"
    git -C "$ORIGIN" add -A
    git -C "$ORIGIN" commit -q -m "$1"
    git -C "$ORIGIN" tag "v$1"
}

mkdir -p "$ORIGIN/deploy"
git -c init.defaultBranch=main init -q "$ORIGIN"
cp "$REPO/deploy/lib-env.sh" "$REPO/deploy/.gitignore" "$ORIGIN/deploy/"
for d in certs backups maintenance; do
    mkdir "$ORIGIN/deploy/$d"
    cp "$REPO/deploy/$d/.gitignore" "$ORIGIN/deploy/$d/"
done
release 1.0.0
git clone -q "$ORIGIN" "$ORIG"
release 2.0.0
release 3.0.0

echo "certificate of the installation" > "$ORIG/deploy/certs/x.pem"
chmod 600 "$ORIG/deploy/certs/x.pem"
printf 'NIMISTO_VERSION=1.0.0\nNIMISTO_IMAGE_PREFIX=\nMYSQL_ROOT_PASSWORD=fixture-root-pw\nAPP_URL=https://dns.example.com\n' > "$ORIG/deploy/.env"
chmod 644 "$ORIG/deploy/.env"
chmod 755 "$ORIG/deploy"

# ---- Helpers ----

SCEN=""
SCEN_FAIL=0
SDIR=""
INST=""
OUT=""
RC=0
SECONDS_TAKEN=0
BG_PID=""
BG_START=0
RESTORE_SQL="DROP DATABASE IF EXISTS nimisto_panel; CREATE DATABASE nimisto_panel CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"

begin() {
    SCEN="$1"
    SCEN_FAIL=0
    SDIR="$WORK/$2"
    mkdir -p "$SDIR/state"
    cp -a "$ORIG" "$SDIR/clone"
    INST="$SDIR/clone/deploy"
    OUT="$SDIR/out.log"
    export FAKE_STATE="$SDIR/state"
    ( cd "$INST" && docker compose up -d )
    rm -rf "$FAKE_STATE/n"
    : > "$FAKE_STATE/calls.log"
}

# run_update [args...] – run the installed update.sh from a neutral directory,
# with whatever FAKE_* / NIMISTO_* variables the caller exported.
run_update() {
    local start
    start=$(date +%s)
    ( cd "$WORK" && "$INST/update.sh" "$@" ) > "$OUT" 2>&1 < "${STDIN_FILE:-/dev/null}"
    RC=$?
    SECONDS_TAKEN=$(( $(date +%s) - start ))
}

# The same in the background, so a signal can be sent to update.sh itself.
run_update_bg() {
    BG_START=$(date +%s)
    ( cd "$WORK" && exec "$INST/update.sh" "$@" ) > "$OUT" 2>&1 < "${STDIN_FILE:-/dev/null}" &
    BG_PID=$!
}

# The same with a reader that goes away once it has seen the extended regex $1
# - an ssh client killed, `| head`, `| grep -m1`: every later write by the
# script hits a broken pipe. $OUT only has what the reader saw; the log has it
# all.
run_update_piped() {
    local pat="$1" start
    shift
    start=$(date +%s)
    ( cd "$WORK" && "$INST/update.sh" "$@" ) 2>&1 < /dev/null \
        | sed -n "p; /$pat/q" > "$OUT"
    RC=${PIPESTATUS[0]}
    SECONDS_TAKEN=$(( $(date +%s) - start ))
}

# A one-off container of php (`docker compose run php ...`), running or not;
# the fake lists it before the service's own container.
add_oneoff() {
    mkdir -p "$FAKE_STATE/c"
    printf 'id=fakeoneoff%064d\nservice=php\noneoff=True\nrunning=%s\nmode=oneoff\n' 1 "$1" \
        > "$FAKE_STATE/c/0oneoff-1"
}

wait_bg() {
    wait "$BG_PID"
    RC=$?
    SECONDS_TAKEN=$(( $(date +%s) - BG_START ))
}

# Poll (up to 30 s) until the command succeeds.
wait_until() {
    local _
    for _ in $(seq 1 150); do
        "$@" && return 0
        sleep 0.2
    done
    return 1
}

expect() {
    local desc="$1"
    shift
    if ! "$@"; then
        echo "    FAIL: $desc"
        SCEN_FAIL=1
    fi
}

finish() {
    if [ "$SCEN_FAIL" -eq 0 ]; then
        echo "PASS  $SCEN (exit $RC, ${SECONDS_TAKEN}s)"
        PASSED=$((PASSED + 1))
    else
        echo "FAIL  $SCEN (exit $RC, ${SECONDS_TAKEN}s) – output: $OUT"
        FAILED=$((FAILED + 1))
    fi
}

nonzero()      { [ "$RC" -ne 0 ]; }
zero()         { [ "$RC" -eq 0 ]; }
rc_is()        { [ "$RC" -eq "$1" ]; }
rc_not_reserved() { [ "$RC" -ne 0 ] && [ "$RC" -ne 3 ] && [ "$RC" -ne 4 ]; }
# The clone is exactly on the tag, with nothing changed, and .env names the same version.
version_is() {
    [ "$(git -C "$INST" rev-parse HEAD)" = "$(git -C "$ORIGIN" rev-parse "v$1^{commit}")" ] \
        && [ -z "$(git -C "$INST" status --porcelain)" ] \
        && env_has "NIMISTO_VERSION=$1"
}
flag_absent()  { [ ! -e "$INST/maintenance/flag" ]; }
flag_present() { [ -e "$INST/maintenance/flag" ]; }
out_has()      { grep -qF -- "$1" "$OUT"; }
out_lacks()    { ! grep -qF -- "$1" "$OUT"; }
calls_has()    { grep -qF -- "$1" "$FAKE_STATE/calls.log"; }
calls_lack()   { ! grep -qF -- "$1" "$FAKE_STATE/calls.log"; }
calls_count()  { [ "$(grep -cF -- "$2" "$FAKE_STATE/calls.log")" -eq "$1" ]; }
nothing_dropped() { [ ! -e "$FAKE_STATE/mysql-e.sql" ]; }
env_has()      { grep -qxF -- "$1" "$INST/.env"; }
goes_back_to() { grep -qxF "PREVIOUS_VERSION=$1" "$INST/.update-state"; }
no_state()     { [ ! -e "$INST/.update-state" ]; }
container_is() { grep -qx -- "$2=$3" "$FAKE_STATE/c/$1" 2>/dev/null; }
no_container() { [ ! -e "$FAKE_STATE/c/$1" ]; }
# The containers made by begin() were never replaced.
never_stopped() { calls_lack "compose down" && calls_lack "compose up" && container_is php version 1.0.0; }
partial_exists() { ls "$INST"/backups/*.partial >/dev/null 2>&1; }
oneoff_present() { [ -e "$FAKE_STATE/c/0oneoff-1" ]; }
cert_kept()    { cmp -s "$ORIG/deploy/certs/x.pem" "$INST/certs/x.pem" && [ "$(perms "$INST/certs/x.pem")" = "-rw-------" ]; }
# shellcheck disable=SC2012 # the mode column of one known path
perms()        { ls -ld "$1" | cut -c1-10; }
secrets_private() {
    [ "$(perms "$INST")" = "drwx------" ] \
        && [ "$(perms "$INST/.env")" = "-rw-------" ] \
        && [ "$(perms "$INST/backups")" = "drwx------" ] \
        && [ -z "$(find "$INST/backups" -name 'nimisto-db-*' ! -perm 600)" ]
}
# A refused run: nothing changed, not even the modes.
untouched() {
    version_is 1.0.0 && cmp -s "$ORIG/deploy/.env" "$INST/.env" && no_state && flag_absent \
        && [ "$(perms "$INST/.env")" = "-rw-r--r--" ] && never_stopped
}
# Line number of the last call matching an extended regex.
call_line()    { grep -nE -- "$1" "$FAKE_STATE/calls.log" | tail -1 | cut -d: -f1; }

mysql_before_php() {
    local mysql php
    mysql=$(call_line 'compose up -d (--wait )?mysql$')
    php=$(call_line 'compose up -d --force-recreate --remove-orphans$')
    [ -n "$mysql" ] && [ -n "$php" ] && [ "$mysql" -lt "$php" ]
}

drop_before_import() {
    local drop import
    drop=$(call_line 'mysql -uroot -e DROP DATABASE IF EXISTS nimisto_panel')
    import=$(call_line 'mysql -uroot --one-database nimisto_panel$')
    [ -n "$drop" ] && [ -n "$import" ] && [ "$drop" -lt "$import" ]
}

no_dump_left() {
    local f
    for f in "$INST"/backups/nimisto-db-*.sql.gz "$INST"/backups/nimisto-db-*.sql.gz.partial; do
        [ ! -e "$f" ] || return 1
    done
}

all_pwds_from_env() {
    [ -s "$FAKE_STATE/mysql.pwd" ] && ! grep -vqx -- "fixture-root-pw" "$FAKE_STATE/mysql.pwd"
}

log_has() {
    local f
    for f in "$INST"/backups/update-*.log; do
        [ -e "$f" ] && grep -qF -- "$1" "$f" && return 0
    done
    return 1
}

rollback_log_has() {
    local f
    for f in "$INST"/backups/rollback-*.log; do
        [ -e "$f" ] && grep -qF -- "$1" "$f" && return 0
    done
    return 1
}

# After a failure before anything was stopped.
kept_running() {
    expect "exit status is the failing step's (non-zero, not 3 or 4)" rc_not_reserved
    expect "the clone and .env are on 1.0.0" version_is 1.0.0
    expect "the running containers were never touched" never_stopped
    expect "maintenance flag is gone" flag_absent
    expect "no container was started or stopped" calls_lack "compose up"
    expect "says the site keeps running" log_has "The site keeps running the PREVIOUS version"
    expect "never claims success" out_lacks "Update complete!"
}

# After a failure once the old containers were stopped.
rolled_back() {
    expect "exit status is the failing step's (non-zero, not 3 or 4)" rc_not_reserved
    expect "the clone and .env are on 1.0.0 again" version_is 1.0.0
    expect "the certificate is untouched" cert_kept
    expect "the private modes are not rolled back" secrets_private
    expect "maintenance flag is gone" flag_absent
    expect "the banner says the previous version runs" out_has "Update FAILED – the previous version is running"
    expect "the banner says the database was not restored" out_has "(the database was NOT restored – see below)"
    expect "every container was recreated" calls_has "compose up -d --force-recreate --remove-orphans"
    expect "the live php container is a 1.0.0 one" container_is php version 1.0.0
    expect "the container of the service 2.0.0 added is gone" no_container extra
    expect "the recovery is in the log too" log_has "Rolling back to the previous version"
    expect "never claims success" out_lacks "Update complete!"
}

db_notice() {
    expect "names the pre-update dump" out_has "Pre-update dump: $INST/backups/nimisto-db-pre-update-"
    expect "sends the restore through --rollback" out_has "&& ./update.sh --rollback"
    expect "prints no pipeline that drops the database" out_lacks "DROP DATABASE"
}

# ---- Scenarios ----

echo "update.sh harness – work dir: $WORK"
echo ""

begin "01 success, twice, then a rollback one step back" s01
run_update v2.0.0
expect "exit status is 0" zero
expect "the clone and .env are on 2.0.0" version_is 2.0.0
expect "maintenance flag is gone" flag_absent
expect "prints Update complete!" out_has "Update complete!"
expect "the images were built" calls_has "docker compose build"
expect "the live php container is a 2.0.0 one" container_is php version 2.0.0
expect "every container was checked" out_has "Containers started successfully"
expect "the run is logged" log_has "Update complete!"
expect "the certificate is untouched" cert_kept
expect "directory, .env, backups/ and dumps are private" secrets_private
expect "the root password is on no docker command line" calls_lack "fixture-root-pw"
expect "the dump got the root password" all_pwds_from_env
expect "the database images were pulled before the stop" calls_has "compose pull --ignore-buildable"
expect "a rollback would lead to 1.0.0" goes_back_to 1.0.0
for i in 1 2 3 4 5 6 7; do echo daily | gzip > "$INST/backups/nimisto-db-2099010$i.sql.gz"; done
run_update v3.0.0
expect "the second update exits 0" zero
expect "a rollback would lead to 2.0.0" goes_back_to 2.0.0
run_update v3.0.0
expect "updating to the running version exits 0" zero
expect "it does not forget the version before" goes_back_to 2.0.0
expect "the operator's daily dumps survive" [ "$(ls "$INST"/backups/nimisto-db-2099* | wc -l)" -eq 7 ]
run_update --rollback
expect "the rollback exits 0" zero
expect "the clone and .env are on 2.0.0 again" version_is 2.0.0
finish

begin "02 images from a registry are pulled, not built" s02
sed -i 's#^NIMISTO_IMAGE_PREFIX=.*#NIMISTO_IMAGE_PREFIX=registry.example.com/nimisto/#' "$INST/.env"
run_update v2.0.0
expect "exit status is 0" zero
expect "pulled" calls_has "docker compose pull"
expect "not built" calls_lack "docker compose build"
finish

begin "03 the build fails: the site never stops" s03
export FAKE_BUILD_FAILS_FOR=2.0.0 FAKE_EDIT_ON_BUILD_FOR=2.0.0
run_update v2.0.0
unset FAKE_BUILD_FAILS_FOR FAKE_EDIT_ON_BUILD_FOR
kept_running
expect "an edit of .env made meanwhile survives" env_has "OPERATOR_EDIT=after-snapshot"
expect "a certificate renewed meanwhile survives" grep -q "renewed after" "$INST/certs/x.pem"
finish

begin "04 php restarts: a failing migration" s04
export FAKE_PHP_RESTARTS_FOR=2.0.0 NIMISTO_STARTUP_TIMEOUT=60
run_update v2.0.0
unset FAKE_PHP_RESTARTS_FOR NIMISTO_STARTUP_TIMEOUT
rolled_back
expect "fails fast (took ${SECONDS_TAKEN}s)" [ "$SECONDS_TAKEN" -lt 25 ]
expect "names the restart" out_has "The php container restarted (RestartCount=1)"
expect "prints the php log" out_has "FAKE-MIGRATION-ERROR"
expect "the previous version was not rebuilt" calls_count 1 "compose build"
db_notice
finish

begin "05 php never gets ready" s05
export FAKE_PHP_HANGS_FOR=2.0.0 NIMISTO_STARTUP_TIMEOUT=6
run_update v2.0.0
unset FAKE_PHP_HANGS_FOR NIMISTO_STARTUP_TIMEOUT
rolled_back
expect "names the timeout" out_has "did not finish initialization within 6s"
finish

begin "06 the rollback fails too" s06
export FAKE_PHP_RESTARTS_FOR=2.0.0 FAKE_UP_FAILS_FOR=1.0.0
run_update v2.0.0
unset FAKE_PHP_RESTARTS_FOR FAKE_UP_FAILS_FOR
expect "exit status is 4" rc_is 4
expect "maintenance flag stays on" flag_present
expect "the banner says the rollback failed" out_has "automatic rollback FAILED"
expect "prints the next steps" out_has "./update.sh --rollback"
expect "names the version for doing it by hand" out_has "set NIMISTO_VERSION=1.0.0"
expect "never claims the previous version runs" out_lacks "the previous version is running"
finish

begin "07 manual --rollback, database left alone" s07
run_update v2.0.0
expect "the update before it succeeded" zero
echo "OPERATOR_EDIT=weeks-later" >> "$INST/.env"
: > "$FAKE_STATE/calls.log"
STDIN_FILE="$SDIR/answer"
echo "N" > "$STDIN_FILE"
run_update --rollback
unset STDIN_FILE
expect "exit status is 0" zero
expect "the clone and .env are on 1.0.0" version_is 1.0.0
expect "the operator's .env edit survives" env_has "OPERATOR_EDIT=weeks-later"
expect "maintenance flag is gone" flag_absent
expect "the live php container is a 1.0.0 one" container_is php version 1.0.0
expect "the database was left alone" calls_lack "nimisto_mysql mysql"
expect "the rollback is logged" rollback_log_has "Rollback complete"
finish

begin "08 manual --rollback with the database" s08
run_update v2.0.0
expect "the update before it succeeded" zero
printf 'cron dump\n' | gzip > "$INST/backups/nimisto-db-20990101.sql.gz"
: > "$INST/backups/nimisto-db-pre-update-99999999_999999.sql.gz.partial"
: > "$FAKE_STATE/calls.log"
STDIN_FILE="$SDIR/answer"
echo "y" > "$STDIN_FILE"
run_update --rollback
unset STDIN_FILE
expect "exit status is 0" zero
expect "the clone and .env are on 1.0.0" version_is 1.0.0
expect "nimisto_panel was dropped and recreated" grep -qxF -- "$RESTORE_SQL" "$FAKE_STATE/mysql-e.sql"
expect "only nimisto_panel was imported" grep -qF -- "--one-database nimisto_panel" "$FAKE_STATE/restore.args"
expect "the drop ran before the import" drop_before_import
expect "the import got the pre-update dump" grep -qF -- "-- fake all-databases dump" "$FAKE_STATE/restore.sql"
expect "MySQL ran before the rest of the stack" mysql_before_php
expect "every mysql call got the root password from .env" all_pwds_from_env
expect "the root password is on no docker command line" calls_lack "fixture-root-pw"
expect "nor in the output" out_lacks "fixture-root-pw"
finish

begin "09 the dump fails" s09
export FAKE_DUMP_FAILS=1
run_update v2.0.0
unset FAKE_DUMP_FAILS
kept_running
expect "no dump is left" no_dump_left
expect "says the dump failed" out_has "Database backup failed (exit 2); no dump was kept"
finish

begin "10 --no-backup and a failure" s10
export FAKE_PHP_RESTARTS_FOR=2.0.0
run_update v2.0.0 --no-backup
unset FAKE_PHP_RESTARTS_FOR
rolled_back
expect "says there is no dump" out_has "There is no pre-update dump (--no-backup)"
finish

begin "11 a signal during the dump" s11
export FAKE_DUMP_SLOW=2
run_update_bg v2.0.0
unset FAKE_DUMP_SLOW
expect "the dump began" wait_until partial_exists
kill -HUP "$BG_PID"
wait_bg
expect "exit status is 129" rc_is 129
kept_running
expect "no dump is left" no_dump_left
finish

begin "12 a signal while php starts, and the rollback's down fails" s12
export FAKE_DOWN_FAILS_FROM=2
run_update_bg v2.0.0
unset FAKE_DOWN_FAILS_FROM
expect "php of 2.0.0 became ready" wait_until out_has "php finished its entrypoint"
kill -TERM "$BG_PID"
wait_bg
expect "exit status is 143" rc_is 143
rolled_back
expect "went on after the failed down" out_has "docker compose down failed – continuing"
finish

begin "13 a slow but healthy start" s13
export FAKE_PHP_SLOW_FOR=2.0.0 FAKE_PHP_SLOW_READY_AFTER=5 NIMISTO_STARTUP_TIMEOUT=6
run_update v2.0.0
unset FAKE_PHP_SLOW_FOR FAKE_PHP_SLOW_READY_AFTER NIMISTO_STARTUP_TIMEOUT
expect "exit status is 0" zero
expect "the clone and .env are on 2.0.0" version_is 2.0.0
expect "waited past the timeout (took ${SECONDS_TAKEN}s)" [ "$SECONDS_TAKEN" -ge 9 ]
expect "stopped once" calls_count 1 "compose down"
finish

begin "14 still starting at the hard cap: left alone" s14
export FAKE_PHP_SLOW_FOR=2.0.0 NIMISTO_STARTUP_TIMEOUT=6
run_update v2.0.0
unset FAKE_PHP_SLOW_FOR NIMISTO_STARTUP_TIMEOUT
expect "exit status is 3" rc_is 3
expect "the clone and .env stay on 2.0.0" version_is 2.0.0
expect "the 2.0.0 php is left running" container_is php version 2.0.0
expect "stopped once" calls_count 1 "compose down"
expect "maintenance flag stays on" flag_present
expect "says what to do" out_has "rm maintenance/flag"
expect "never claims success" out_lacks "Update complete!"
finish

begin "15 nginx in a restart loop" s15
export FAKE_NGINX_RESTARTS_FOR=2.0.0
run_update v2.0.0
unset FAKE_NGINX_RESTARTS_FOR
rolled_back
expect "names nginx" out_has "Container nimisto_nginx is not running cleanly (running=false, RestartCount=4)"
finish

begin "15b the workers cannot read the application" s15b
export FAKE_APP_UNREADABLE_FOR=2.0.0
run_update v2.0.0
unset FAKE_APP_UNREADABLE_FOR
rolled_back
expect "says why" out_has "The PHP workers cannot read the application in the new php container"
finish

begin "16 --rollback refuses a truncated dump (Compose without --wait)" s16
run_update v2.0.0
expect "the update before it succeeded" zero
sleep 1
printf -- '-- MySQL dump (fake), all databases\n-- part of a dump\n' | gzip > "$INST/backups/nimisto-db-pre-update-99999999_999999.sql.gz"
export FAKE_COMPOSE_NO_WAIT=1
STDIN_FILE="$SDIR/answer"
echo "y" > "$STDIN_FILE"
run_update --rollback
unset STDIN_FILE FAKE_COMPOSE_NO_WAIT
expect "exit status is 4" rc_is 4
expect "refuses the dump" out_has "Refusing to restore from $INST/backups/nimisto-db-pre-update-99999999_999999.sql.gz"
expect "nothing was dropped" nothing_dropped
expect "MySQL's health check was polled" calls_has "{{.State.Health.Status}}"
expect "maintenance flag stays on" flag_present
finish

begin "17 --rollback without an earlier update" s17
run_update --rollback
expect "exit status is 1" rc_is 1
expect "says there is nothing to go back to" out_has "There is no earlier version to go back to"
expect "nothing changed" untouched
finish

begin "18 changed tracked files refuse the update" s18
echo "# mine" >> "$INST/compose.yml"
run_update v2.0.0
expect "exit status is 1" rc_is 1
expect "names the file" out_has "deploy/compose.yml"
expect "the change is still there" grep -q "# mine" "$INST/compose.yml"
expect "nothing was stopped" never_stopped
finish

begin "19 a tag that does not exist, and one that is not a tag" s19
run_update v9.9.9
expect "exit status is 1" rc_is 1
expect "says so" out_has "There is no release v9.9.9"
expect "nothing changed" untouched
run_update main
expect "a branch is refused" rc_is 1
expect "nothing changed" untouched
finish

begin "20 the output reader goes away during the wait; php never ready" s20
export FAKE_PHP_HANGS_FOR=2.0.0 NIMISTO_STARTUP_TIMEOUT=6
run_update_piped "Waiting for startup" v2.0.0
unset FAKE_PHP_HANGS_FOR NIMISTO_STARTUP_TIMEOUT
expect "exit status is the failing step's" rc_not_reserved
expect "the clone and .env are on 1.0.0" version_is 1.0.0
expect "maintenance flag is gone" flag_absent
expect "the log has the whole recovery" log_has "Update FAILED – the previous version is running"
expect "the reader really left early" out_lacks "Update FAILED"
finish

begin "21 the output reader goes away at step 1" s21
run_update_piped '\[1\/5\]' v2.0.0
expect "exit status is 0" zero
expect "the clone and .env are on 2.0.0" version_is 2.0.0
expect "the log ends with the success" log_has "Update complete!"
expect "the reader really left at step 1" out_lacks "[2/5]"
finish

begin "22 the rollback's php is still starting at the hard cap" s22
export FAKE_PHP_RESTARTS_FOR=2.0.0 FAKE_PHP_SLOW_FOR=1.0.0 NIMISTO_STARTUP_TIMEOUT=6
run_update v2.0.0
unset FAKE_PHP_RESTARTS_FOR FAKE_PHP_SLOW_FOR NIMISTO_STARTUP_TIMEOUT
expect "exit status is 3" rc_is 3
expect "the clone and .env are on 1.0.0" version_is 1.0.0
expect "maintenance flag stays on" flag_present
expect "says the ROLLBACK is not confirmed" out_has "Rollback NOT confirmed – the previous version's php is still starting after 18s"
finish

begin "22a a failed repair of the running version stays on it" s22a
run_update v2.0.0
expect "the update before it succeeded" zero
export FAKE_BUILD_FAILS_FOR=2.0.0
run_update v2.0.0
unset FAKE_BUILD_FAILS_FOR
expect "the failed build is reported" rc_not_reserved
expect "the clone and .env are on 2.0.0" version_is 2.0.0
expect "the live php container is a 2.0.0 one" container_is php version 2.0.0
export FAKE_NGINX_RESTARTS_FOR=2.0.0
run_update v2.0.0
unset FAKE_NGINX_RESTARTS_FOR
expect "a failed start does not go back to 1.0.0" version_is 2.0.0
expect "a rollback by hand still leads to 1.0.0" goes_back_to 1.0.0
finish

begin "22b an early failure after a failed rollback leaves maintenance on" s22b
export FAKE_PHP_RESTARTS_FOR=2.0.0 FAKE_UP_FAILS_FOR=1.0.0
run_update v2.0.0
unset FAKE_PHP_RESTARTS_FOR FAKE_UP_FAILS_FOR
expect "the update before it failed with 4" rc_is 4
export FAKE_BUILD_FAILS_FOR=3.0.0
run_update v3.0.0
unset FAKE_BUILD_FAILS_FOR
expect "exit status is the failing step's" rc_not_reserved
expect "maintenance flag stays on" flag_present
expect "does not claim that the site runs" out_lacks "keeps running"
run_update v3.0.0
expect "a good version then brings the site back" zero
expect "maintenance flag is gone" flag_absent
expect "a rollback would lead to 1.0.0" goes_back_to 1.0.0
finish

begin "22c an update from a version still starting falls back to the one that worked" s22c
export FAKE_PHP_SLOW_FOR=2.0.0 NIMISTO_STARTUP_TIMEOUT=6
run_update v2.0.0
unset FAKE_PHP_SLOW_FOR NIMISTO_STARTUP_TIMEOUT
expect "the update before it ended with 3" rc_is 3
export FAKE_PHP_RESTARTS_FOR=3.0.0
run_update v3.0.0
unset FAKE_PHP_RESTARTS_FOR
expect "exit status is the failing step's" rc_not_reserved
expect "the clone and .env are on 1.0.0" version_is 1.0.0
expect "the live php container is a 1.0.0 one" container_is php version 1.0.0
expect "maintenance flag is gone" flag_absent
expect "a rollback would still lead to 1.0.0" goes_back_to 1.0.0
finish

# ---- Signals to the whole process group, twice ----

set -m 2>/dev/null

signal_twice() {
    local sig="$1"
    export FAKE_PHP_HANGS_FOR=2.0.0 FAKE_PHP_SLOW_FOR=1.0.0 FAKE_PHP_SLOW_READY_AFTER=4 NIMISTO_STARTUP_TIMEOUT=60
    run_update_bg v2.0.0
    unset FAKE_PHP_HANGS_FOR FAKE_PHP_SLOW_FOR FAKE_PHP_SLOW_READY_AFTER NIMISTO_STARTUP_TIMEOUT
    expect "the startup wait began" wait_until calls_has "docker logs "
    kill "-$sig" -- -"$BG_PID"
    expect "the rollback began" wait_until out_has "Starting the previous version"
    kill "-$sig" -- -"$BG_PID" 2>/dev/null
    wait_bg
}

n=23
for s in HUP:129 INT:130 TERM:143; do
    begin "$n ${s%:*} to the group in the wait, and again during the rollback" "s$n"
    signal_twice "${s%:*}"
    expect "exit status is ${s#*:}" rc_is "${s#*:}"
    rolled_back
    finish
    n=$((n + 1))
done

begin "26 --rollback: hang-up and Ctrl-C during the database import" s26
run_update v2.0.0
expect "the update before it succeeded" zero
STDIN_FILE="$SDIR/answer"
echo "y" > "$STDIN_FILE"
export FAKE_IMPORT_SLOW=3
run_update_bg --rollback
unset FAKE_IMPORT_SLOW STDIN_FILE
expect "the import began" wait_until calls_has "--one-database nimisto_panel"
kill -HUP -- -"$BG_PID"
kill -INT -- -"$BG_PID"
wait_bg
expect "exit status is 0" zero
expect "the clone and .env are on 1.0.0" version_is 1.0.0
expect "the import completed" grep -qF -- "-- Dump completed on" "$FAKE_STATE/restore.sql"
expect "maintenance flag is gone" flag_absent
finish

set +m 2>/dev/null

# ---- One-off containers and the lock ----

begin "27 a running one-off container refuses the update" s27
add_oneoff true
run_update v2.0.0
expect "exit status is 1" rc_is 1
expect "names it" out_has "A one-off container of this project is running: nimisto-php-run-0oneoff-1"
expect "nothing changed" untouched
finish

begin "28 a stopped one-off container is not taken for php" s28
add_oneoff false
run_update v2.0.0
expect "exit status is 0" zero
expect "it was left alone" oneoff_present
finish

begin "29 a second run while one holds the lock" s29
flock "$INST/.update.lock" sleep 4 &
HOLDER=$!
sleep 0.5
run_update v2.0.0
wait "$HOLDER"
expect "exit status is 1" rc_is 1
expect "says another run holds the lock" out_has "Another update or rollback is running"
expect "nothing changed" untouched
finish

echo ""
echo "Passed: $PASSED  Failed: $FAILED"
if [ "$FAILED" -eq 0 ] && [ -z "${KEEP_WORK:-}" ]; then
    rm -rf "$WORK"
else
    echo "Work dir kept: $WORK"
fi
[ "$FAILED" -eq 0 ]
