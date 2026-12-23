#!/bin/bash
# Install Pete with its test packages and run the whole suite, against the EMPTY test database that
# the DB_* variables name. GitHub Actions runs this; see CLAUDE.md for running it in a container.
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."

# Pete's installer does the same: composer.json is generated, and Laravel 10 has open advisories.
cp composer_original.json composer.json
composer config policy.advisories.block false 2>/dev/null || true
composer install --ignore-platform-reqs --prefer-dist --no-scripts --no-interaction --no-progress

python3 -c 'import jinja2' 2>/dev/null || { echo "Install python3-jinja2: the firewall report needs it." >&2; exit 1; }
mkdir -p storage/framework/{cache/data,sessions,views} storage/logs bootstrap/cache
APP_KEY="base64:$(head -c 32 /dev/urandom | base64)"
export APP_KEY

php tests/prepare-database.php
php artisan migrate --force
vendor/bin/phpunit "$@"
