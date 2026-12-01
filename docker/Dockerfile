# Vulpload: one build, two runtime images (targets: fpm, web). Context is the repository root.
#   docker buildx bake -f docker/docker-bake.hcl
# Environment is runtime configuration only (env vars / mounted Secret); nothing secret is baked in.
# Uploaded files live on a volume mounted at /var/www/html/storage/app/uploads (same volume in both containers) and are NOT in the image.
ARG PHP_IMAGE=php:8.5-fpm-trixie
ARG NODE_IMAGE=node:24-trixie-slim

FROM --platform=$BUILDPLATFORM ${PHP_IMAGE} AS php-base-build
COPY --from=ghcr.io/mlocati/php-extension-installer:latest /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions bcmath exif gd intl opcache pcntl pdo_pgsql redis zip \
 && rm -rf /var/lib/apt/lists/* /tmp/*

FROM ${PHP_IMAGE} AS php-base
COPY --from=ghcr.io/mlocati/php-extension-installer:latest /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions bcmath exif gd intl opcache pcntl pdo_pgsql redis zip \
 && apt-get update && apt-get install -y --no-install-recommends ffmpeg \
 && rm -rf /var/lib/apt/lists/* /tmp/*

FROM --platform=$BUILDPLATFORM ${NODE_IMAGE} AS node-bin
FROM --platform=$BUILDPLATFORM composer:2 AS composer-bin

# ---------------------------------------------------------------------------------------------------------
FROM php-base-build AS build
ENV COMPOSER_ALLOW_SUPERUSER=1 CI=true
COPY --from=composer-bin /usr/bin/composer /usr/local/bin/composer
COPY --from=node-bin /usr/local/bin/node /usr/local/bin/node
COPY --from=node-bin /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
 && npm install -g pnpm@12 \
 && apt-get update && apt-get install -y --no-install-recommends git unzip \
 && rm -rf /var/lib/apt/lists/*
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist
COPY package.json pnpm-lock.yaml pnpm-workspace.yaml ./
RUN pnpm install --frozen-lockfile
COPY . .
RUN composer dump-autoload --optimize --no-dev --no-scripts
# dummy env only so artisan can boot while building; no config:cache/optimize, the real env is injected at runtime
RUN APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= APP_ENV=production \
    sh -c 'php artisan package:discover --ansi && pnpm run build'

# runtime tree: everything the app needs at runtime, minus node tooling and tests
RUN mkdir /runtime && cp -a /app/. /runtime/ \
 && rm -rf /runtime/node_modules /runtime/tests /runtime/tests /runtime/.git /runtime/.env /runtime/storage/*.key /runtime/public/storage

# ---------------------------------------------------------------------------------------------------------
FROM php-base AS fpm
RUN { echo "memory_limit = 256M"; echo "expose_php = Off"; \
      echo "upload_max_filesize = 100M"; echo "post_max_size = 104M"; \
      echo "opcache.enable=1"; echo "opcache.validate_timestamps=0"; echo "opcache.memory_consumption=96"; \
      echo "opcache.max_accelerated_files=20000"; } > /usr/local/etc/php/conf.d/99-app.ini
COPY docker/www.conf /usr/local/etc/php-fpm.d/zz-app.conf
WORKDIR /var/www/html
COPY --from=build --chown=www-data:www-data /runtime/ ./
RUN mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs storage/app/uploads bootstrap/cache \
 && chown -R www-data:www-data storage bootstrap/cache
VOLUME /var/www/html/storage/app/uploads
USER www-data
EXPOSE 9000
HEALTHCHECK NONE

# ---------------------------------------------------------------------------------------------------------
FROM nginx:1-alpine-slim AS web
# static assets + index.php only; PHP runs in the fpm container of the same pod (same absolute paths).
# storage/app/uploads is the same uploads volume as in the fpm container, mounted read-only here and served on i.<domain>.
COPY --from=build /runtime/public /var/www/html/public
COPY docker/nginx.conf /etc/nginx/conf.d/default.conf
RUN mkdir -p /var/www/html/storage/app/uploads
EXPOSE 8080
# Unprivileged-friendly web container (listens on 8080); PHP via the fpm container in the same pod.
