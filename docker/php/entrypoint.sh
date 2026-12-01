#!/bin/sh
# Bootstraps the bind-mounted Laravel app so that a fresh clone works with a single `docker compose up`.
# Every step is idempotent; it is cheap to run on each container start.
set -eu

# PHP dependencies: install on a fresh clone and whenever composer.lock changes.
if [ ! -f vendor/autoload.php ] || [ composer.lock -nt vendor/composer/installed.json ]; then
    composer install --no-interaction --prefer-dist --no-progress
fi

# Environment file and application key.
if [ ! -f .env ]; then
    cp .env.example .env
fi
if ! grep -Eq '^APP_KEY=.+' .env; then
    php artisan key:generate --force --no-interaction
fi

# Database setup (migrations, seed) is not done here: only the `app` service command does it (compose.yaml).

exec "$@"
