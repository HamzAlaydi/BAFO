# BAFO API production image (AWS ECS Fargate, linux/arm64). One image for every role, chosen at
# run time by ROLE: api | reverb | horizon | scheduler | migrate | artisan (see entrypoint.sh and
# infra/aws/ENV_CONTRACT.md). Build context: apps/api.
#
#   scripts/aws/remote-build.sh api            # CodeBuild, no local Docker needed
#   docker build -f docker/production/Dockerfile .   # from apps/api, where Docker exists
#
# The hosted demo (Render/Railway) keeps using apps/api/Dockerfile + docker/start.sh.
# Base images come from the ECR Public mirror of Docker Hub, never from Docker Hub directly.

ARG PHP_IMAGE=public.ecr.aws/docker/library/php:8.5-fpm-bookworm
ARG COMPOSER_IMAGE=public.ecr.aws/docker/library/composer:2

# --- Composer binary (copied into the build stage only) ------------------------------------------
FROM ${COMPOSER_IMAGE} AS composer-bin

# --- PHP extensions, compiled once; compilers and -dev headers never reach the final image ------
FROM ${PHP_IMAGE} AS php-ext
# ext-ev (libev, bundled in the extension: no runtime library). Without it ReactPHP, and so
# Reverb, falls back to stream_select, which cannot watch a descriptor above FD_SETSIZE (1024):
# the single Reverb task would exit at about 1000 open WebSockets and crash-loop at peak load.
# 1.2.3 is the first release that compiles with PHP 8.5.2+.
ARG EV_VERSION=1.2.3
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        libpq-dev libicu-dev libzip-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev libwebp-dev; \
    docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp; \
    docker-php-ext-install -j"$(nproc)" pdo_pgsql intl zip gd bcmath pcntl; \
    pecl install --configureoptions 'enable-ev-debug="no"' "ev-${EV_VERSION}"; \
    docker-php-ext-enable ev; \
    rm -rf /var/lib/apt/lists/* /tmp/pear

# --- Runtime: php-fpm + nginx + supervisord, runtime libraries only ------------------------------
FROM ${PHP_IMAGE} AS runtime
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        nginx supervisor tini \
        libpq5 libicu72 libzip4 libpng16-16 libjpeg62-turbo libfreetype6 libwebp7; \
    # The php base image keeps its phpize toolchain (gcc, make, ...); nothing needs it at run time.
    apt-get purge -y --auto-remove $PHPIZE_DEPS; \
    rm -rf /var/lib/apt/lists/* /etc/nginx/sites-enabled /etc/nginx/sites-available /etc/nginx/conf.d \
        /etc/supervisor/conf.d /usr/local/etc/php-fpm.d/*; \
    # Runtime state lives in /run/bafo (pids, php-fpm socket) and /tmp/nginx (request bodies):
    # writable by www-data, so nginx, php-fpm and supervisord all run unprivileged.
    mkdir -p /run/bafo /tmp/nginx; \
    chown www-data:www-data /run/bafo /tmp/nginx

COPY --from=php-ext /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
COPY --from=php-ext /usr/local/etc/php/conf.d/ /usr/local/etc/php/conf.d/
COPY docker/production/php.ini /usr/local/etc/php/conf.d/zz-bafo.ini
COPY docker/production/php-fpm.conf /usr/local/etc/php-fpm.conf
COPY docker/production/nginx.conf /etc/nginx/nginx.conf
COPY docker/production/nginx-php.conf /etc/nginx/bafo-php.conf
COPY docker/production/supervisord.conf /etc/supervisor/supervisord.conf
COPY docker/production/supervisor-watchdog.sh /usr/local/bin/bafo-supervisor-watchdog
COPY docker/production/entrypoint.sh /usr/local/bin/bafo-entrypoint
RUN set -eux; \
    cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"; \
    chmod 0755 /usr/local/bin/bafo-entrypoint /usr/local/bin/bafo-supervisor-watchdog

# php-fpm pool size for a 1 GB task (~60-80 MB per worker); override per service when needed.
ENV PHP_FPM_PM_MAX_CHILDREN=10 \
    PHP_FPM_PM_START_SERVERS=3 \
    PHP_FPM_PM_MIN_SPARE_SERVERS=2 \
    PHP_FPM_PM_MAX_SPARE_SERVERS=5 \
    PHP_FPM_PM_MAX_REQUESTS=500

# --- Composer dependencies (no dev packages) and the optimized autoloader ------------------------
FROM runtime AS vendor
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends git unzip; \
    rm -rf /var/lib/apt/lists/*
COPY --from=composer-bin /usr/bin/composer /usr/local/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_MEMORY_LIMIT=-1 \
    COMPOSER_NO_INTERACTION=1
WORKDIR /app
COPY composer.json composer.lock ./
RUN set -eux; \
    composer validate --no-check-publish --no-check-all --no-check-version; \
    composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-progress
COPY . .
# Package discovery and asset publishing run in the final stage (they boot the application).
RUN set -eux; \
    composer dump-autoload --no-dev --optimize --no-scripts; \
    # Same extensions as the final image: every non-dev platform requirement must be met.
    composer check-platform-reqs --no-dev; \
    rm -rf docker Dockerfile bootstrap/cache/*.php bootstrap/cache/filament \
        public/css/filament public/js/filament public/fonts/filament public/storage public/hot

# --- Final image ---------------------------------------------------------------------------------
FROM runtime
LABEL org.opencontainers.image.title="bafo-api" \
      org.opencontainers.image.description="BAFO API (Laravel): api, reverb, horizon, scheduler, migrate, artisan"
WORKDIR /app
COPY --from=vendor /app /app

RUN set -eux; \
    php artisan package:discover --no-ansi; \
    # Filament's CSS, JS and fonts (not committed): served by nginx from public/.
    php artisan filament:assets --no-ansi; \
    mkdir -p storage/app/private storage/app/public storage/framework/cache/data \
        storage/framework/sessions storage/framework/views storage/framework/testing storage/logs \
        bootstrap/cache; \
    # Code stays root-owned (read-only for the app); only runtime state is writable.
    chown -R www-data:www-data storage bootstrap/cache; \
    chmod -R u+rwX,g+rwX storage bootstrap/cache

# Build-time checks (build-checks.sh): extensions and their libraries, php.ini, nginx -t,
# php-fpm -t, artisan without a real environment, the entrypoint's env checks, an end-to-end
# ROLE=api smoke test (supervisord, nginx -> php-fpm -> Laravel GET /up, headers, dotfiles) and
# the supervisord watchdog. It leaves no caches or runtime state behind.
COPY docker/production/build-checks.sh /tmp/build-checks.sh
RUN bash /tmp/build-checks.sh && rm -f /tmp/build-checks.sh

USER www-data
EXPOSE 8080
# tini forwards SIGTERM to the role's process (exec'd by the entrypoint) and reaps orphans
# (schedule:work and Horizon start child processes).
ENTRYPOINT ["/usr/bin/tini", "-s", "--", "/usr/local/bin/bafo-entrypoint"]
CMD []
# No HEALTHCHECK: the ALB target groups check the api (GET /up) and reverb services, and the
# horizon/scheduler/migrate roles have no HTTP port.
