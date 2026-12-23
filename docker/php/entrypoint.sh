#!/bin/sh
set -e

cd /app/backend

# Runtime dir must be writable by Apache (www-data), also when the code is bind-mounted from a Linux host.
mkdir -p runtime/logs runtime/cache
chmod -R 0777 runtime

# No-op when vendor is already up to date; picks up composer.json changes otherwise.
composer install --no-interaction --prefer-dist --no-progress

# DB is already healthy (depends_on: service_healthy).
php yii migrate --interactive=0
php yii seed --interactive=0

exec "$@"
