#!/bin/bash
# ===========================================
# deploy/configure-network.sh, deploy/sync-cli-artifacts.sh
# ===========================================
# Works on a throwaway copy of deploy/, with a fake curl; Docker is not needed. On a Mac:
#   docker run --rm -v "$PWD":/repo:ro debian:bookworm-slim /repo/tests/shell/deploy-scripts.sh

set -uo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
WORK=$(mktemp -d "${TMPDIR:-/tmp}/nimisto-deploy.XXXXXX")
trap 'rm -rf "$WORK"' EXIT
D="$WORK/deploy"
mkdir "$D"
cp "$HERE"/../../deploy/*.sh "$D/"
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

# --- configure-network.sh: "no" changes nothing, "yes" writes both files
printf 'NET_DNS_BIND=\nNET_PANEL_BIND=\n' > "$D/.env"
bind() { "$D/configure-network.sh" --dns-ipv4 192.0.2.1 --dns-ipv6 2001:db8::1 --force --no-apply "$@" >/dev/null 2>&1; }

echo n | bind
expect "a declined binding writes no override" test ! -e "$D/compose.override.yml"
expect "a declined binding leaves .env alone" grep -qx 'NET_DNS_BIND=' "$D/.env"

bind --yes
expect "an accepted binding publishes the address" grep -qF '"192.0.2.1:53:53/udp"' "$D/compose.override.yml"
expect "an accepted binding is recorded" grep -qx 'NET_DNS_BIND=192.0.2.1,2001:db8::1' "$D/.env"

echo n | "$D/configure-network.sh" --reset --no-apply >/dev/null 2>&1
expect "a declined reset keeps the override" test -s "$D/compose.override.yml"
"$D/configure-network.sh" --reset --no-apply --yes >/dev/null 2>&1
expect "a reset removes the override" test ! -e "$D/compose.override.yml"
expect "a reset is recorded" grep -qx 'NET_DNS_BIND=' "$D/.env"

# --- sync-cli-artifacts.sh: only archives of this release, by name
mkdir "$WORK/bin" "$WORK/release"
cat > "$WORK/bin/curl" <<'CURL'
#!/bin/bash
# curl -fsSL <url> -o <file>
cp "$RELEASE_DIR/$(basename "$2")" "$4"
CURL
chmod +x "$WORK/bin/curl"
echo archive > "$WORK/release/nimisto_1.2.3_linux_amd64.tar.gz"
echo archive > "$WORK/release/nimisto_1.2.3_windows_amd64.zip"
echo payload > "$WORK/release/evil"
( cd "$WORK/release" && sha256sum nimisto_* > checksums.txt )
sync_cli() { PATH="$WORK/bin:$PATH" RELEASE_DIR="$WORK/release" CLI_REPO=example/cli "$D/sync-cli-artifacts.sh" 1.2.3 --dir "$WORK/artifacts" "$@" >/dev/null 2>&1; }

expect "a release is published" sync_cli
expect "with its archives" test -s "$WORK/artifacts/cli/v1.2.3/nimisto_1.2.3_windows_amd64.zip"
echo "$(sha256sum "$WORK/release/evil" | cut -d' ' -f1)  ../../evil" >> "$WORK/release/checksums.txt"
expect "a name that leaves the directory is refused" eval '! sync_cli --force'
expect "and nothing is written there" test -z "$(find "$WORK" -name evil -not -path "$WORK/release/*")"

echo ""
if [ "$FAILED" -eq 0 ]; then
    echo "deploy-scripts: all checks passed"
else
    echo "deploy-scripts: $FAILED check(s) failed"
    exit 1
fi
