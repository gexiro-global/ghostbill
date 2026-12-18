#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
VERSION_FILE="$ROOT/VERSION"

if [ "$#" -lt 1 ] || [ -z "$1" ]; then
    echo "Usage: bash scripts/bump-version.sh <new-version>"
    echo "Example: bash scripts/bump-version.sh 1.3.0"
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

for f in "$ROOT/.env.example" "$ROOT/.env.test.example" "$ROOT/.env"; do
    if [ -f "$f" ]; then
        python3 -c '
import sys
from pathlib import Path
p = Path(sys.argv[1])
p.write_text(p.read_text(encoding="utf-8").replace(f"APP_VERSION={sys.argv[2]}", f"APP_VERSION={sys.argv[3]}"), encoding="utf-8")
' "$f" "$OLD_VERSION" "$NEW_VERSION"
    fi
done

python3 - "$OLD_VERSION" "$NEW_VERSION" "$ROOT/backend/app/config.py" "$ROOT/backend/pyproject.toml" <<'PY'
import sys
from pathlib import Path
old_v, new_v = sys.argv[1], sys.argv[2]
cfg = Path(sys.argv[3])
cfg.write_text(cfg.read_text(encoding="utf-8").replace(f'app_version: str = "{old_v}"', f'app_version: str = "{new_v}"'), encoding="utf-8")
pyp = Path(sys.argv[4])
pyp.write_text(pyp.read_text(encoding="utf-8").replace(f'version = "{old_v}"', f'version = "{new_v}"'), encoding="utf-8")
PY

echo "Done. Updated VERSION, .env*.example, backend/app/config.py, backend/pyproject.toml."
