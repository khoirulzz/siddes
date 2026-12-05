#!/bin/sh
set -eu

# Accept a password supplied through Render's environment without printing it or
# putting it in command arguments. Caddy receives only the bcrypt hash.
if [ -z "${STAGING_BASIC_HASH:-}" ] && [ -n "${STAGING_BASIC_PASSWORD:-}" ]; then
    LC_ALL=C; export LC_ALL
    if [ "${#STAGING_BASIC_PASSWORD}" -lt 16 ] || [ "${#STAGING_BASIC_PASSWORD}" -gt 72 ]; then
        echo 'Staging password must contain between 16 and 72 bytes.' >&2
        exit 1
    fi
    STAGING_BASIC_HASH=$(printf '%s' "$STAGING_BASIC_PASSWORD" | php -r '$hash = password_hash(stream_get_contents(STDIN), PASSWORD_BCRYPT); if ($hash === false) { exit(1); } echo $hash;')
    export STAGING_BASIC_HASH
fi
unset STAGING_BASIC_PASSWORD

# Refuse to start an internet-facing staging server without an access gate.
if [ -z "${STAGING_BASIC_USER:-}" ] || [ -z "${STAGING_BASIC_HASH:-}" ]; then
    echo 'Staging access credentials are required.' >&2
    exit 1
fi
if ! printf '%s' "$STAGING_BASIC_USER" | LC_ALL=C grep -Eq '^[A-Za-z0-9_.-]{1,64}$'; then
    echo 'Staging username format is invalid.' >&2
    exit 1
fi
if ! printf '%s' "$STAGING_BASIC_HASH" | LC_ALL=C grep -Eq '^\$2[aby]\$[0-9]{2}\$[./A-Za-z0-9]{53}$'; then
    echo 'Staging password hash must be bcrypt.' >&2
    exit 1
fi

# Keep staging external integrations and automatic migration disabled.
export APP_ENV=staging APP_DEBUG=false RUN_MIGRATIONS=false
export MESSAGING_ENABLED=false CLOUDINARY_ENABLED=false MAIL_MAILER=array QUEUE_CONNECTION=null
export AI_WRITER_ENABLED=false GEMINI_ENABLED=false FILESYSTEM_DISK=local
export GROQ_API_KEY= GEMINI_API_KEY= OPENROUTER_API_KEY=
export PORT="${PORT:-10000}"

php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan storage:link >/dev/null 2>&1 || true

exec frankenphp run --config /app/docker/staging/Caddyfile --adapter caddyfile
