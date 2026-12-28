#!/bin/bash
# ===========================================
# deploy/lib-env.sh – env_set
# ===========================================
# Replaces and appends KEY=VALUE lines in a throwaway .env and checks the
# result: the content, a replaced file at 0600 with its owner kept, an appended
# line, no temp file left behind. The owner check needs root, so run it as root
# on Linux – on a Mac, inside a throwaway container:
#   docker run --rm -v "$PWD":/repo:ro debian:bookworm-slim /repo/tests/shell/lib-env.sh

set -uo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=../../deploy/lib-env.sh
. "$HERE/../../deploy/lib-env.sh"

WORK=$(mktemp -d "${TMPDIR:-/tmp}/nimisto-lib-env.XXXXXX")
trap 'rm -rf "$WORK"' EXIT
ENV="$WORK/.env"
FAILED=0

expect() {
    local what="$1"; shift
    if "$@"; then
        echo "PASS  $what"
    else
        echo "FAIL  $what"
        FAILED=$((FAILED + 1))
    fi
}

umask 022
printf 'A=1\nAPP_URL="https://203.0.113.7"\nB=x=y\n' > "$ENV"
# The mode an install had before v1.3.19, and an owner other than the caller.
chmod 644 "$ENV"
chown 1234:1234 "$ENV"

env_set "$ENV" APP_URL '"https://example.test"'
expect "the line is replaced" grep -qxF 'APP_URL="https://example.test"' "$ENV"
expect "the other lines are kept as they were" \
    test "$(grep -v '^APP_URL=' "$ENV")" = "$(printf 'A=1\nB=x=y')"
expect "a replaced .env is 0600" test "$(stat -c %a "$ENV")" = 600
expect "a replaced .env keeps its owner" test "$(stat -c %u:%g "$ENV")" = 1234:1234
expect "no temp file is left behind" test ! -e "$ENV.tmp"

env_set "$ENV" NET_DNS_BIND '192.0.2.1,2001:db8::1'
expect "a missing key is appended" test "$(tail -1 "$ENV")" = 'NET_DNS_BIND=192.0.2.1,2001:db8::1'
env_set "$ENV" NET_DNS_BIND ''
expect "an existing key can be emptied, once" test "$(grep -c '^NET_DNS_BIND=' "$ENV")" = 1
expect "an emptied key keeps its line" grep -qx 'NET_DNS_BIND=' "$ENV"

echo ""
if [ "$FAILED" -eq 0 ]; then
    echo "lib-env: all checks passed"
else
    echo "lib-env: $FAILED check(s) failed"
    exit 1
fi
