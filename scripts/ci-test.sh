#!/usr/bin/env bash
# =============================================================================
# GhostBill - Local CI Test Runner
# =============================================================================
# Mirrors the GitHub Actions pipeline for local verification.
# Run from repo root: ./scripts/ci-test.sh
# =============================================================================
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT_DIR"

COMPOSE="docker compose -p ghostbill-ci -f docker-compose.test.yml"
PASSED=true

cleanup() {
    echo ""
    echo "=== Cleanup ==="
    $COMPOSE down -v --remove-orphans 2>/dev/null || true
}
trap cleanup EXIT

echo "=== GhostBill CI Test Runner ==="
echo "Started: $(date)"
echo ""

echo "=== Step 1: Environment ==="
if [ ! -f .env.test ]; then
    cp .env.test.example .env.test
    echo "Created .env.test from .env.test.example"
fi

echo ""
echo "=== Step 2: Lint & Format ==="
if command -v ruff &>/dev/null; then
    ruff check --config backend/pyproject.toml backend/app/ cli/ tests/conftest.py tests/wave5/
    ruff format --check --config backend/pyproject.toml backend/app/ cli/ tests/conftest.py tests/wave5/
    ruff check --config ghostbill-python/pyproject.toml ghostbill-python/src/ ghostbill-python/tests/
    ruff format --check --config ghostbill-python/pyproject.toml ghostbill-python/src/ ghostbill-python/tests/
    echo "ruff check + format: PASSED"
else
    echo "WARNING: ruff not installed, skipping lint/format"
fi

echo ""
echo "=== Step 3: Bandit Security Scan ==="
if command -v bandit &>/dev/null; then
    bandit -q -ll -r backend/app cli ghostbill-python/src
    echo "bandit: PASSED"
else
    echo "WARNING: bandit not installed, skipping static security scan"
fi

echo ""
echo "=== Step 4: Python SDK Tests ==="
if python3 -m pytest --version &>/dev/null; then
    PYTHONPATH="$ROOT_DIR/ghostbill-python/src" python3 -m pytest ghostbill-python/tests -v --tb=short || PASSED=false
else
    echo "WARNING: pytest not installed on host, skipping SDK tests"
fi

echo ""
echo ""
echo "=== Step 4b: Node.js SDK & PHP Integration Tests ==="
if command -v npm &>/dev/null; then
    npm --prefix "$ROOT_DIR/ghostbill-node" test || PASSED=false
    node --check "$ROOT_DIR/examples/node_webhook_receiver.mjs" || PASSED=false
fi
if command -v php &>/dev/null; then
    find "$ROOT_DIR/integrations/woocommerce" "$ROOT_DIR/integrations/whmcs" -name "*.php" -exec php -l {} +
    php "$ROOT_DIR/integrations/woocommerce/tests/run_tests.php" || PASSED=false
    php "$ROOT_DIR/integrations/whmcs/tests/run_tests.php" || PASSED=false
fi

echo "=== Step 5: Build containers ==="
$COMPOSE build --no-cache backend
echo "Build: PASSED"

echo ""
echo "=== Step 6: Start PostgreSQL + Redis ==="
$COMPOSE up -d postgres redis
sleep 5

echo ""
echo "=== Step 7: Start backend + migrate ==="
$COMPOSE up -d backend
for i in $(seq 1 30); do
    if $COMPOSE exec backend curl -sf http://localhost:8000/health >/dev/null 2>&1; then
        echo "Backend healthy after ${i}s"
        break
    fi
    if [ "$i" -eq 30 ]; then
        echo "ERROR: Backend failed to start"
        $COMPOSE logs backend | tail -30
        exit 1
    fi
    sleep 1
done

echo ""
echo "=== Step 8: Service-level pytest ==="
$COMPOSE exec backend python3 -m pytest tests/wave5 -v --tb=short || PASSED=false

echo ""
echo "=== CI Complete ==="
echo "Finished: $(date)"
if [ "$PASSED" = true ]; then
    echo "RESULT: ALL CHECKS PASSED"
    exit 0
else
    echo "RESULT: TESTS FAILED"
    exit 1
fi
