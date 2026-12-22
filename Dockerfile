# syntax=docker/dockerfile:1
ARG FRANKENPHP_VERSION=1.14.2-php8.6-trixie
ARG FRANKENPHP_RELEASE=1.14.2

# composer, pinned (Dependabot keeps the version current); only its binary is copied into the build stage
FROM composer:2.11.3 AS composer

# ---- base: FrankenPHP with the extensions and the production php.ini, running as a non-root user
FROM dunglas/frankenphp:${FRANKENPHP_VERSION} AS base
ARG FRANKENPHP_RELEASE
# shown on the page (the image does not export its own version to PHP)
ENV FRANKENPHP_VERSION=${FRANKENPHP_RELEASE}
# PHP 8.6 images have no PEAR/PECL: APCu is built from its tagged source (5.2.0 is the first release that supports PHP 8.6),
# checked against its hash; the other extensions come from the installer
ARG APCU_VERSION=5.2.0
ARG APCU_SHA256=e01d1d9398dfd3e156b8bde36da054711734ab8ee04e1bac9bdb84bf153c3a5c
RUN install-php-extensions mbstring opcache pdo_pgsql zip \
    && apt-get update && apt-get install -y --no-install-recommends ${PHPIZE_DEPS} \
    && curl -fsSL "https://github.com/krakjoe/apcu/archive/refs/tags/v${APCU_VERSION}.tar.gz" -o /tmp/apcu.tgz \
    && echo "${APCU_SHA256}  /tmp/apcu.tgz" | sha256sum -c - \
    && tar -xzf /tmp/apcu.tgz -C /tmp && cd /tmp/apcu-${APCU_VERSION} \
    && phpize && ./configure --enable-apcu && make -j"$(nproc)" && make install \
    && docker-php-ext-enable apcu \
    && cd / && rm -rf /tmp/apcu* \
    && apt-get purge -y --auto-remove ${PHPIZE_DEPS} && rm -rf /var/lib/apt/lists/*
COPY docker/php/prod.ini ${PHP_INI_DIR}/conf.d/zz-demo-prod.ini
# FrankenPHP listens on unprivileged ports (8080, 8443), so it needs no capabilities
RUN groupadd --gid 10001 app \
    && useradd --uid 10001 --gid app --no-create-home --shell /usr/sbin/nologin app \
    && setcap -r /usr/local/bin/frankenphp \
    && mkdir -p /data/caddy /config/caddy \
    && chown -R app:app /data /config

# ---- build: dependencies and the compiled container (warmup), done once at image build time
FROM base AS build
COPY --from=composer /usr/bin/composer /usr/bin/composer
WORKDIR /app
COPY composer.json composer.lock ./
# Packages are downloaded from GitHub, which limits anonymous API use per address: a busy network (or a CI runner that
# shares its address) then makes downloads time out. So the downloads are cached between builds, tried three times, and
# can use a token that is passed as a build secret (it is never written into the image):
#   COMPOSER_AUTH='{"github-oauth":{"github.com":"<token>"}}' docker compose build
ENV COMPOSER_MAX_PARALLEL_HTTP=4 COMPOSER_PROCESS_TIMEOUT=600 COMPOSER_CACHE_DIR=/composer-cache COMPOSER_NO_INTERACTION=1 COMPOSER_ALLOW_SUPERUSER=1
RUN --mount=type=secret,id=composer_auth,required=false \
    --mount=type=cache,target=/composer-cache \
    if [ -s /run/secrets/composer_auth ]; then export COMPOSER_AUTH="$(cat /run/secrets/composer_auth)"; fi; \
    for attempt in 1 2 3; do \
        composer install --no-dev --no-interaction --no-progress --no-scripts --classmap-authoritative && exit 0; \
        echo "composer install failed (attempt $attempt)"; sleep 5; \
    done; exit 1
COPY src ./src
COPY config ./config
COPY public ./public
COPY bin ./bin
COPY schema ./schema
RUN composer dump-autoload --no-dev --no-interaction --classmap-authoritative \
    && vendor/bin/slimfony warmup config/api/services.php config/api/routes.php var/cache/api \
    && vendor/bin/slimfony warmup config/idp/services.php config/idp/routes.php var/cache/idp \
    && vendor/bin/slimfony warmup config/relay/services.php config/relay/routes.php var/cache/relay \
    && vendor/bin/slimfony warmup config/importer/services.php config/importer/routes.php var/cache/importer
# The version the page shows, without anyone passing it: the latest release in the changelog, and `+dev` when the changelog
# lists changes that are not released yet (so a build of the main branch after a release does not call itself the release).
COPY CHANGELOG.md ./
RUN awk '/^## \[Unreleased\]/ {unreleased = 1; next} /^## \[[0-9]/ {if (!version) {match($0, /\[[^]]+\]/); version = substr($0, RSTART + 1, RLENGTH - 2)} unreleased = 0} unreleased && /^- / {dirty = 1} END {print version (dirty ? "+dev" : "")}' CHANGELOG.md > VERSION && rm CHANGELOG.md

# ---- runtime: only what is needed to run
FROM base AS runtime
WORKDIR /app
# a version given to the build wins over the one read from the changelog (`APP_VERSION=... docker compose build`)
ARG APP_VERSION=
ENV APP_VERSION=${APP_VERSION}
COPY --from=build /app /app
COPY ui /app/ui
COPY docker/Caddyfile /etc/frankenphp/Caddyfile
COPY docker/Caddyfile.idp /etc/frankenphp/Caddyfile.idp
USER app
# 8443/udp: HTTP/3
EXPOSE 8080 8443 8443/udp
# liveness of the web server (never touches a dependency); the command line services and the identity provider set their own in compose.yaml
HEALTHCHECK --interval=10s --timeout=3s --start-period=10s --retries=3 CMD ["curl", "-fsS", "-o", "/dev/null", "http://127.0.0.1:8080/healthz"]
