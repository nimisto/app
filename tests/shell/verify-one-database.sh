#!/bin/bash
# ===========================================
# Verify update.sh's panel database restore on a real MySQL
# ===========================================
# update.sh restores a pre-update dump into nimisto_panel ONLY (restore_db): it
# drops and recreates nimisto_panel, then pipes the --all-databases dump through
# `mysql --one-database nimisto_panel`. This runs the same statements, with the
# same `docker exec -e MYSQL_PWD` form, against a throwaway mysql:8.4 started
# like production (--log-bin-trust-function-creators=1) and set up like
# docker/mysql/init.sql, and checks that the panel database is rewound exactly -
# rows, a table added after the dump, a trigger - while the app user keeps its
# grants and PowerDNS and the mysql system database are left as they are now.
# It also checks what restore_db's refusal rests on: a complete dump ends with
# mysqldump's "-- Dump completed" line, and one cut short is still valid gzip.
#
# Needs Docker and nothing beyond the mysql:8.4 image; the container publishes
# no port, has a unique name and is removed with its volume on exit. It only
# ever talks to the container it starts, never to a running stack.
#
# Usage: tests/update-sh/verify-one-database.sh

set -euo pipefail

NAME="nimisto-onedb-verify-$$"
ROOT_PW="verify-root-pw"
APP_PW="verify-app-pw"
WORK=$(mktemp -d "${TMPDIR:-/tmp}/nimisto-onedb.XXXXXX")
DUMP="$WORK/dump.sql.gz"
# Must stay identical to the statement in update.sh's restore_db_command.
RECREATE_SQL="DROP DATABASE IF EXISTS nimisto_panel; CREATE DATABASE nimisto_panel CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"

# shellcheck disable=SC2329 # invoked by the EXIT trap
cleanup() {
    # -v: the image declares /var/lib/mysql a volume; without it every run
    # would leave an anonymous volume behind.
    docker rm -fv "$NAME" >/dev/null 2>&1 || true
    rm -rf "$WORK"
}
trap cleanup EXIT

root() { docker exec -i -e MYSQL_PWD="$ROOT_PW" "$NAME" mysql -uroot -N -B "$@"; }
app()  { docker exec -i -e MYSQL_PWD="$APP_PW" "$NAME" mysql -unimisto_panel -N -B nimisto_panel "$@"; }

echo "Starting a throwaway mysql:8.4 container ($NAME)..."
docker run -d --name "$NAME" -e MYSQL_ROOT_PASSWORD="$ROOT_PW" mysql:8.4 \
    --log-bin-trust-function-creators=1 >/dev/null

# The image first runs a temporary server (port 0) to initialise, then the real
# one on port 3306; only the second is ready.
for _ in $(seq 1 90); do
    if (set +o pipefail; docker logs "$NAME" 2>&1 | grep -q 'ready for connections.*port: 3306'); then
        break
    fi
    sleep 2
done
root -e 'SELECT 1' >/dev/null
echo "MySQL: $(root -e 'SELECT VERSION()')"

# As docker/mysql/init.sql sets it up.
root <<SQL
CREATE DATABASE powerdns CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE nimisto_panel CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'nimisto_panel'@'%' IDENTIFIED BY '$APP_PW';
GRANT ALL PRIVILEGES ON \`nimisto_panel\`.* TO 'nimisto_panel'@'%';
CREATE TABLE powerdns.records (id INT PRIMARY KEY, content VARCHAR(20));
INSERT INTO powerdns.records VALUES (1, 'before');
SQL

# As the app creates its schema: tables, rows, and an append-only trigger like
# the ledger's, created by the app user.
app <<'SQL'
CREATE TABLE accounts (id INT PRIMARY KEY, state VARCHAR(20));
INSERT INTO accounts VALUES (1, 'before');
CREATE TABLE ledger (id INT PRIMARY KEY, amount INT);
INSERT INTO ledger VALUES (1, 100);
CREATE TRIGGER trg_ledger_append_only BEFORE UPDATE ON ledger FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'ledger is append-only';
SQL

# Dump exactly as update.sh step 1 does.
docker exec -e MYSQL_PWD="$ROOT_PW" "$NAME" mysqldump -uroot --all-databases --single-transaction \
    2>/dev/null | gzip > "$DUMP"
# shellcheck disable=SC2016 # the backticks are literal SQL quoting in the dump
echo "Dump: $(gunzip -c "$DUMP" | wc -l | tr -d ' ') lines; databases in it:" \
    "$(gunzip -c "$DUMP" | sed -n 's/^USE `\(.*\)`;$/\1/p' | tr '\n' ' ')"

# restore_db refuses a dump whose last line is not mysqldump's trailer, because
# a dump cut short is still valid gzip. Both halves of that, on a real dump.
LAST_LINE=$(gunzip -c "$DUMP" | tail -n 1)
(set +o pipefail; gunzip -c "$DUMP" | head -n 200 | gzip > "$WORK/truncated.sql.gz")
TRUNC_GZIP_OK=$(gunzip -t "$WORK/truncated.sql.gz" 2>/dev/null && echo yes || echo no)
TRUNC_LAST=$(gunzip -c "$WORK/truncated.sql.gz" | tail -n 1)

# What happens after the dump: the panel changes (new rows, a migration adds a
# table and drops the trigger), PowerDNS gets new zones, an operator adds a user.
app <<'SQL'
UPDATE accounts SET state = 'after';
INSERT INTO accounts VALUES (2, 'after');
CREATE TABLE added_by_migration (id INT);
DROP TRIGGER trg_ledger_append_only;
SQL
root <<'SQL'
UPDATE powerdns.records SET content = 'after';
INSERT INTO powerdns.records VALUES (2, 'new-zone');
CREATE USER 'created_after_dump'@'%' IDENTIFIED BY 'x';
SQL

# Restore exactly as restore_db does: require the trailer, drop and recreate
# the panel database, import with --one-database; the password goes to docker
# by name from an exported variable in a subshell.
(
    case "$(gunzip -c "$DUMP" | tail -n 1)" in "-- Dump completed"*) ;; *) exit 1 ;; esac
    export MYSQL_PWD="$ROOT_PW"
    docker exec -e MYSQL_PWD "$NAME" mysql -uroot -e "$RECREATE_SQL"
    gunzip -c "$DUMP" | docker exec -i -e MYSQL_PWD "$NAME" mysql -uroot --one-database nimisto_panel
)

PANEL=$(root -e "SELECT GROUP_CONCAT(CONCAT(id, ':', state) ORDER BY id) FROM nimisto_panel.accounts")
ADDED=$(root -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'nimisto_panel' AND table_name = 'added_by_migration'")
TRIGGER=$(root -e "SELECT CONCAT(TRIGGER_NAME, ' definer=', DEFINER) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = 'nimisto_panel'")
BLOCKED=$(app -e "UPDATE ledger SET amount = 1 WHERE id = 1" 2>&1 || true)
CHARSET=$(root -e "SELECT CONCAT(DEFAULT_CHARACTER_SET_NAME, ' ', DEFAULT_COLLATION_NAME) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = 'nimisto_panel'")
APP_SELECT=$(app -e "SELECT COUNT(*) FROM accounts" 2>&1 || true)
PDNS=$(root -e "SELECT GROUP_CONCAT(CONCAT(id, ':', content) ORDER BY id) FROM powerdns.records")
LATE_USER=$(root -e "SELECT COUNT(*) FROM mysql.user WHERE user = 'created_after_dump'")

echo "dump's last line:                 $LAST_LINE (expected -- Dump completed ...)"
echo "dump cut after 200 lines:         gzip valid=$TRUNC_GZIP_OK, last line '${TRUNC_LAST:0:40}' (expected valid, no trailer)"
echo "nimisto_panel.accounts:            $PANEL (expected 1:before)"
echo "added_by_migration:               $([ "$ADDED" = 0 ] && echo gone || echo 'still present') (expected gone)"
echo "trigger:                          ${TRIGGER:-none} (expected trg_ledger_append_only)"
echo "app user UPDATE on ledger:        ${BLOCKED:-allowed} (expected append-only error)"
echo "nimisto_panel charset/collation:   $CHARSET (expected utf8mb4 utf8mb4_unicode_ci)"
echo "app user SELECT after restore:    $APP_SELECT row(s) (expected 1)"
echo "powerdns.records:                 $PDNS (expected 1:after,2:new-zone)"
echo "user created after the dump:      $([ "$LATE_USER" = 1 ] && echo 'still there' || echo gone) (expected still there)"

FAIL=0
case "$LAST_LINE" in "-- Dump completed"*) ;; *) echo "FAIL: mysqldump's last line is not its trailer"; FAIL=1 ;; esac
[ "$TRUNC_GZIP_OK" = yes ] || { echo "FAIL: the truncated dump is not valid gzip - the premise is wrong"; FAIL=1; }
case "$TRUNC_LAST" in "-- Dump completed"*) echo "FAIL: the truncated dump still ends with the trailer"; FAIL=1 ;; esac
[ "$PANEL" = "1:before" ] || { echo "FAIL: nimisto_panel rows were not rewound"; FAIL=1; }
[ "$ADDED" = "0" ] || { echo "FAIL: a table created after the dump survived"; FAIL=1; }
case "$TRIGGER" in trg_ledger_append_only*) ;; *) echo "FAIL: the trigger in the dump is not back"; FAIL=1 ;; esac
case "$BLOCKED" in *"ledger is append-only"*) ;; *) echo "FAIL: the restored trigger does not fire"; FAIL=1 ;; esac
[ "$CHARSET" = "utf8mb4 utf8mb4_unicode_ci" ] || { echo "FAIL: charset/collation differ from init.sql"; FAIL=1; }
[ "$APP_SELECT" = "1" ] || { echo "FAIL: the app user lost access"; FAIL=1; }
[ "$PDNS" = "1:after,2:new-zone" ] || { echo "FAIL: powerdns was touched"; FAIL=1; }
[ "$LATE_USER" = "1" ] || { echo "FAIL: the mysql system database was touched"; FAIL=1; }
if [ "$FAIL" -eq 0 ]; then
    echo "PASS: a complete dump ends with the trailer, a cut one does not but is valid gzip;"
    echo "      nimisto_panel replaced exactly by the dump; grants, PowerDNS and mysql untouched"
fi
exit "$FAIL"
