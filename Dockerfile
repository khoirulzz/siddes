# PHP2Shell patch: gunakan tag major-minor (1-php8.3) agar selalu ambil PHP 8.3.36+
# CVE-2026-109618 & CVE-2026-109619 — patched sejak PHP 8.3.36 (rilis 21 Okt 2026)
FROM dunglas/frankenphp:1-php8.3-alpine

COPY docker/php-upload.ini /usr/local/etc/php/conf.d/99-siddes-upload.ini

# Install system dependencies and PHP extensions
RUN apk add --no-cache \
    nss-tools \
    git \
    unzip \
    ca-certificates \
    && update-ca-certificates

# Copy Aiven MySQL CA certificate for SSL connection
COPY ca.pem /etc/ssl/certs/aiven-ca.pem

RUN install-php-extensions \
    pdo_mysql \
    pdo_pgsql \
    gd \
    zip \
    opcache \
    bcmath

# Fail the image build if either database driver required during migration is missing.
RUN php -r 'if (!extension_loaded("pdo_mysql") || !extension_loaded("pdo_pgsql")) { fwrite(STDERR, "Required PDO database driver missing\n"); exit(1); }'

# Remove file capabilities from frankenphp so it can run as non-root on Render
RUN apk add --no-cache libcap && setcap -r /usr/local/bin/frankenphp

# Copy Composer from official image
COPY --from=composer:2.8 /usr/bin/composer /usr/bin/composer

WORKDIR /app

# Set environment variables for build
ENV PORT=10000
ENV COMPOSER_ALLOW_SUPERUSER=1
ENV APP_ENV=production
ENV APP_DEBUG=false

# Copy application code
COPY . /app

# Install Composer dependencies (production only)
RUN composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist

# Install Node, build assets, then remove Node to reduce image size
RUN apk add --no-cache nodejs npm \
    && npm install \
    && npm run build \
    && apk del nodejs npm

# Set write permissions for Laravel storage and cache directories
RUN chown -R www-data:www-data /app/storage /app/bootstrap/cache \
    && chmod -R 775 /app/storage /app/bootstrap/cache

# Cache configurations should run at runtime, not build time
# to ensure it picks up the correct Render environment variables

# Expose the web server port
EXPOSE 10000

# Run optimizations, migrations and start FrankenPHP
CMD sh -c "if [ \"\$RENDER_GIT_BRANCH\" = \"migration/siddes-staging\" ] || [ \"\$STAGING_ACCESS_REQUIRED\" = \"true\" ]; then exec sh /app/scripts/render-staging-start.sh; fi; php artisan config:cache && php artisan route:cache && php artisan view:cache && php artisan storage:link --force && if [ \"\$RUN_MIGRATIONS\" = \"true\" ]; then php artisan migrate --force --no-interaction; fi && exec frankenphp php-server --root public/ --listen :\$PORT"
