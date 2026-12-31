#!/usr/bin/env bash
set -euo pipefail

export APP_URL="${APP_URL:-${RENDER_EXTERNAL_URL:-}}"
: "${APP_URL:?Set APP_URL to the public HTTPS URL}"
: "${APP_KEY:?Set APP_KEY to a persistent Laravel key}"
: "${DB_URL:?Set DB_URL to the database connection string}"

# Render generates 32 random bytes in Base64. Laravel expects a prefix.
if [[ "$APP_KEY" =~ ^[A-Za-z0-9+/]{43}=$ ]]; then
    export APP_KEY="base64:$APP_KEY"
fi

php artisan config:cache
php artisan migrate --force --no-interaction
php artisan db:seed --class=AdminSeeder --force --no-interaction
unset ADMIN_USERNAME ADMIN_EMAIL ADMIN_PASSWORD
php artisan route:cache
php artisan view:cache

# Restart the optional engine independently. PHP can play while it warms up.
if [[ -n "${GAME_ENGINE_SOCKET:-}" ]]; then
    (
        while true; do
            node --optimize-for-size scripts/board-engines.cjs || true
            sleep 5
        done
    ) &
fi

# Tini forwards signals to the group.
php artisan schedule:work --no-interaction &
apache2-foreground &
wait -n
