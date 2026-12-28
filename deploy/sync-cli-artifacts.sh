#!/usr/bin/env bash
#
# Publish one CLI release into the artifacts directory this instance serves.
#
# `get.<domain>/cli` hands the caller a script that runs unconditionally on their
# machine, and the binary that script fetches is the payload it exists to
# install. Both therefore come from the instance the reader chose, not from a
# third party: a download host the caller cannot reach turns the first command a
# new customer runs into a failure, and one they can reach but we do not control
# is a trust boundary we never agreed to.
#
# The directory is outside the images, so an update does not touch it.
#
# What lands where:
#   <dir>/cli/vX.Y.Z/nimisto_X.Y.Z_<os>_<arch>.tar.gz   the archives
#   <dir>/cli/vX.Y.Z/checksums.txt                     written last, see below
#
# checksums.txt is copied in last, after every archive it lists has been verified
# against it. `get.<domain>/cli/latest` only counts a directory that has one, so
# an interrupted run leaves a version that is invisible rather than one that is
# half-downloadable.
#
# Idempotent: a version already published is left alone unless --force is given,
# and a --force re-publish is assembled beside the live directory and swapped in,
# so a client that read /cli/latest mid-run never meets a half-written version.
# Nothing is ever removed.
#
# Usage:
#   ./sync-cli-artifacts.sh v1.0.1
#   ./sync-cli-artifacts.sh 1.0.1 --force
#   ./sync-cli-artifacts.sh v1.0.1 --dir /srv/artifacts
# CLI_REPO names the GitHub repository with the releases, owner/name.
#
set -euo pipefail

REPO="${CLI_REPO:?set CLI_REPO to the GitHub repository of the CLI, owner/name}"

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

DIR="$ROOT/artifacts"
FORCE=0
VERSION=""

while [ $# -gt 0 ]; do
    case "$1" in
        --dir)   DIR="$2"; shift 2 ;;
        --dir=*) DIR="${1#--dir=}"; shift ;;
        --force) FORCE=1; shift ;;
        -h|--help)
            sed -n '2,40p' "$0" | sed 's/^# \{0,1\}//'
            exit 0
            ;;
        -*)
            echo "error: unknown option: $1" >&2
            exit 1
            ;;
        *)
            VERSION="$1"; shift ;;
    esac
done

if [ -z "$VERSION" ]; then
    echo "usage: $(basename "$0") <version> [--dir <artifacts-dir>] [--force]" >&2
    exit 1
fi

# Accept 1.0.1 and v1.0.1; the tag and the directory name carry the v, the
# archive names do not.
TAG="v${VERSION#v}"
BARE="${TAG#v}"

# Stable releases only. get.<domain>/cli/latest recognises nothing else, so
# publishing a prerelease or a build-tagged version here would put files on disk
# that no installer would ever ask for - and if that rule were relaxed, a
# prerelease left in the directory would silently become the download every
# customer gets.
if ! printf '%s' "$BARE" | grep -Eq '^[0-9]+\.[0-9]+\.[0-9]+$'; then
    echo "error: '$VERSION' is not a stable MAJOR.MINOR.PATCH version" >&2
    echo "       get.<domain>/cli/latest serves stable releases only." >&2
    exit 1
fi

command -v curl >/dev/null 2>&1 || { echo "error: curl is required" >&2; exit 1; }

# sha256sum is the GNU spelling (the servers), shasum the BSD/macOS one. A run
# that cannot verify must stop, not publish unverified archives.
if command -v sha256sum >/dev/null 2>&1; then
    verify_checksums() { sha256sum -c --quiet checksums.txt; }
elif command -v shasum >/dev/null 2>&1; then
    verify_checksums() { shasum -a 256 -c --status checksums.txt; }
else
    echo "error: neither sha256sum nor shasum is available" >&2
    exit 1
fi

TARGET="$DIR/cli/$TAG"
RELEASE="https://github.com/$REPO/releases/download/$TAG"

if [ -f "$TARGET/checksums.txt" ] && [ "$FORCE" -eq 0 ]; then
    echo "$TAG is already published in $DIR (pass --force to replace it)."
    exit 0
fi

STAGE=$(mktemp -d)
INCOMING="$DIR/cli/.incoming-$TAG.$$"
OUTGOING="$DIR/cli/.outgoing-$TAG.$$"

# $OUTGOING is where the previously published release is parked during the swap,
# and between the two renames it is the ONLY copy of it - $TARGET does not exist
# at that moment. So the cleanup restores it rather than deleting it, and only
# discards it once $TARGET is back. A plain `rm -rf` here would have made the
# crash window destroy the working release instead of preserving it, which is
# the opposite of what staging the swap is for.
cleanup() {
    rm -rf "$STAGE" "$INCOMING"

    if [ -d "$OUTGOING" ]; then
        if [ -d "$TARGET" ]; then
            rm -rf "$OUTGOING"
        else
            mv "$OUTGOING" "$TARGET"
        fi
    fi
}
trap cleanup EXIT

echo "==> Fetching checksums.txt for $TAG"
curl -fsSL "$RELEASE/checksums.txt" -o "$STAGE/checksums.txt"

if [ ! -s "$STAGE/checksums.txt" ]; then
    echo "error: checksums.txt is empty - nothing to verify against" >&2
    exit 1
fi

# The manifest is the list of what to publish: fetching exactly what it names
# means nothing can reach the served directory unverified.
while read -r _sum name; do
    [ -n "${name:-}" ] || continue
    # The name becomes a path here, and this may run as root.
    if ! printf '%s' "$name" | grep -Eq "^nimisto_${BARE//./\\.}_[a-z0-9]+_[a-z0-9]+\.(tar\.gz|zip)$"; then
        echo "error: unexpected file name in checksums.txt: $name" >&2
        exit 1
    fi
    echo "==> Fetching $name"
    curl -fsSL "$RELEASE/$name" -o "$STAGE/$name"
done < "$STAGE/checksums.txt"

echo "==> Verifying"
( cd "$STAGE" && verify_checksums )

echo "==> Publishing $TAG into $DIR"
mkdir -p "$DIR/cli" "$INCOMING"

# Assembled beside the live directory, never inside it. Emptying $TARGET in
# place would have left a --force window in which /cli/latest still named the
# version while its archives were gone, and the installer's next request is the
# archive - so a client that started a second earlier would fail on a download
# rather than on the manifest. Two renames instead: a reader sees either the
# whole old version or the whole new one, and during the gap between them
# /cli/latest falls back to the previous release, which is complete.
#
# Assembling from scratch is also what drops an archive the new manifest no
# longer lists, which a re-publish over the old contents would have kept.
for f in "$STAGE"/*; do
    if [ "$(basename "$f")" != checksums.txt ]; then
        install -m 0644 "$f" "$INCOMING/$(basename "$f")"
    fi
done
# checksums.txt last, for the same reason it is last in the served directory.
install -m 0644 "$STAGE/checksums.txt" "$INCOMING/checksums.txt"
chmod 755 "$INCOMING"

if [ -d "$TARGET" ]; then
    mv "$TARGET" "$OUTGOING"
fi
mv "$INCOMING" "$TARGET"
# The old copy is discarded by cleanup(), which is also what puts it back if the
# rename above never happened. Removing it here as well would duplicate the one
# decision that has to be made in exactly one place.

chmod 755 "$DIR" "$DIR/cli"

echo "    published:"
ls -1 "$TARGET" | sed 's/^/      /'

echo
echo "Done."
echo
echo "Verify from outside:"
echo "    curl -s https://get.<domain>/cli/latest"
echo "    curl -sL https://get.<domain>/cli | sh"
