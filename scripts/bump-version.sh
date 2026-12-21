#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
VERSION_FILE="$ROOT/VERSION"

if [ "$#" -lt 1 ] || [ -z "$1" ]; then
    echo "Usage: bash scripts/bump-version.sh <new-version>"
    echo "Example: bash scripts/bump-version.sh X.Y.Z"
    echo "Current version: $(tr -d '\n' < "$VERSION_FILE")"
    exit 1
fi

NEW_VERSION="$1"
OLD_VERSION="$(tr -d '\n' < "$VERSION_FILE")"

if [ "$OLD_VERSION" = "$NEW_VERSION" ]; then
    echo "Version is already $NEW_VERSION"
    exit 0
fi

echo "Bumping version: $OLD_VERSION -> $NEW_VERSION"
printf '%s\n' "$NEW_VERSION" > "$VERSION_FILE"

python3 - "$NEW_VERSION" "$ROOT/backend/pyproject.toml" <<'PY_BUMP'
import re
import sys
from pathlib import Path

new_v = sys.argv[1]
pyp = Path(sys.argv[2])
text = pyp.read_text(encoding="utf-8")
updated, count = re.subn(r'(?m)^version = "[^"]+"', f'version = "{new_v}"', text, count=1)
if count != 1:
    raise SystemExit(f"Expected 1 version line in {pyp}, found {count}")
pyp.write_text(updated, encoding="utf-8")
PY_BUMP

echo "Done. Updated VERSION and backend/pyproject.toml."
