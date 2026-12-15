# syntax=docker/dockerfile:1

# =============================================================================
# صَبّة — production image
#
# One image containing the whole product: Laravel serves the built React app, so
# there is a single process, a single origin and no CORS.
#
# Portable on purpose — Railway, Render and Fly.io all build a Dockerfile, so
# this is not tied to one host.
# =============================================================================


# -----------------------------------------------------------------------------
# Stage 1 — build the frontend
#
# Node is only needed here. It is not carried into the final image, which keeps
# the runtime small and removes the whole npm dependency tree from production.
# -----------------------------------------------------------------------------
FROM node:22-alpine AS frontend

WORKDIR /build

# Copy manifests first so this layer is cached unless dependencies change.
COPY frontend/package.json frontend/package-lock.json ./
RUN npm ci

COPY frontend/ ./
# vite.config.js writes to ../backend/public/app, so give it that path to write to.
RUN mkdir -p /backend/public && npm run build


# -----------------------------------------------------------------------------
# Stage 2 — runtime
#
# FrankenPHP is a real application server (unlike `php artisan serve`, which is
# single-threaded and explicitly not for production). It serves from
# /app/public, which is exactly Laravel's document root.
# -----------------------------------------------------------------------------
FROM dunglas/frankenphp:1-php8.4

WORKDIR /app

# pdo_sqlite for local/simple deployments, pdo_pgsql for hosts without a
# persistent disk — there the database must live elsewhere (Neon, Supabase),
# or the brew log resets every time the container restarts and the
# personalisation feature quietly stops working.
# intl and zip are expected by parts of the framework.
RUN install-php-extensions pdo_sqlite pdo_pgsql intl zip opcache

# Strip the Linux file capability from the FrankenPHP binary.
#
# The image ships it with cap_net_bind_service so it can bind port 80 as a
# non-root user. Hardened runtimes — Render, and anything running with
# no-new-privileges or dropped capabilities — refuse to exec a file carrying
# capabilities, and the container dies with:
#     exec: frankenphp: Operation not permitted   (exit 126)
#
# We listen on a high port assigned by $PORT, so the capability buys nothing.
# `cp` does not preserve file capabilities, which removes them without needing
# libcap installed in the image.
RUN cp /usr/local/bin/frankenphp /tmp/frankenphp \
    && mv -f /tmp/frankenphp /usr/local/bin/frankenphp \
    && chmod +x /usr/local/bin/frankenphp

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Dependencies first, again for layer caching. --no-scripts because artisan
# cannot run before the application code is present.
COPY backend/composer.json backend/composer.lock ./
RUN composer install \
      --no-dev \
      --no-scripts \
      --no-interaction \
      --prefer-dist \
      --optimize-autoloader

COPY backend/ ./

# The frontend build, dropped into Laravel's public directory.
COPY --from=frontend /backend/public/app ./public/app

RUN composer dump-autoload --optimize --classmap-authoritative \
    && mkdir -p storage/framework/{cache,sessions,views} storage/logs database \
    && chown -R www-data:www-data storage bootstrap/cache database

# Log to the container's output, which is what the host shows and keeps. A file
# in the container is unreadable from outside and lost on every deploy.
ENV LOG_STACK=stderr

# The port is decided at runtime by the entrypoint, which honours $PORT so the
# image works on hosts that assign one. 8080 is only the fallback.
EXPOSE 8080

# Migrations run at boot rather than at build time: the database does not exist
# during the build, and a fresh volume needs its schema on first start.
COPY docker-entrypoint.sh /usr/local/bin/
RUN chmod +x /usr/local/bin/docker-entrypoint.sh

ENTRYPOINT ["docker-entrypoint.sh"]
