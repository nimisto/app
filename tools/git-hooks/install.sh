#!/usr/bin/env bash
# Install Nimisto git hooks for the app repo.
#
# Symlinks each script in this directory (except install.sh itself and
# README.md) into ../../.git/hooks/, backing up any existing hook first.
#
# Idempotent – safe to run repeatedly.

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
APP_DIR="$(cd "$SCRIPT_DIR/../.." && pwd)"
HOOK_DIR="$APP_DIR/.git/hooks"

if [ ! -d "$HOOK_DIR" ]; then
  echo "error: $HOOK_DIR does not exist – run this from inside the app repo" >&2
  exit 1
fi

installed=0
for src in "$SCRIPT_DIR"/*; do
  name=$(basename "$src")
  case "$name" in
    install.sh|*.md) continue ;;
  esac
  if [ ! -f "$src" ]; then
    continue
  fi

  chmod +x "$src"
  dest="$HOOK_DIR/$name"

  if [ -e "$dest" ] && [ ! -L "$dest" ]; then
    backup="$dest.backup.$(date +%s)"
    mv "$dest" "$backup"
    echo "backup: existing $name moved to $(basename "$backup")"
  fi

  # Symlink using a relative path so the hook keeps working if the repo
  # is cloned into a different location.
  ln -sf "../../tools/git-hooks/$name" "$dest"
  installed=$((installed+1))
  echo "installed: $name"
done

if [ "$installed" -eq 0 ]; then
  echo "no hooks installed – nothing to do"
  exit 0
fi

echo ""
echo "done. Hooks active on next git commit."
echo "bypass with: git commit --no-verify (discouraged)"
