#!/usr/bin/env bash
set -euo pipefail

export SHIPPER_PROVIDER_ROOT="$(cd "$(dirname "$0")/.." && pwd)"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
git clone --quiet --depth 1 --branch 4.3.0 https://github.com/vitodeploy/vito.git "$work/vito"
cd "$work/vito"
test "$(git rev-parse HEAD)" = f5eaa88f67bc0de49742b317a43baab212445441
composer install --no-scripts --no-plugins --no-interaction --no-progress --prefer-dist
touch .env storage/database-test.sqlite
cp "$SHIPPER_PROVIDER_ROOT/integration/ShipperTest.php" tests/Feature/API/
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=database-test.sqlite \
    vendor/bin/pest tests/Feature/API/DeploymentsTest.php tests/Feature/API/ShipperTest.php
