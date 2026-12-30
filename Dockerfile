# syntax=docker/dockerfile:1

# The production image (docs/deployment.md): FrankenPHP, Caddy and PHP in one process, serving the
# application over HTTPS. The same image runs the Messenger worker and the periodic commands
# (compose.prod.yaml). Development keeps the Symfony CLI on the host (docs/getting-started.md).

ARG PHP_VERSION=8.4
ARG FRANKENPHP_VERSION=1

# FrankenPHP built again with xcaddy, to add Caddy modules the official binary lacks: the DNS
# provider's, for a wildcard certificate through Let's Encrypt's DNS challenge (docs/deployment.md,
# "TLS"). CADDY_MODULES lists them, one `--with <module>` each; DuckDNS's by default.
FROM dunglas/frankenphp:${FRANKENPHP_VERSION}-builder-php${PHP_VERSION}-trixie AS frankenphp-builder

ARG CADDY_MODULES="--with github.com/caddy-dns/duckdns"

COPY --from=caddy:builder /usr/bin/xcaddy /usr/bin/xcaddy

# caddy-cbrotli: the `br` of `encode` (docker/frankenphp/Caddyfile); mercure: the hub of the open
# pages (the same file). Vulcain, in the official binary, is left out: the application doesn't use it.
RUN CGO_ENABLED=1 \
    XCADDY_GO_BUILD_FLAGS="-ldflags='-w -s' -tags=nobadger,nomysql,nopgx" \
    CGO_CFLAGS=$(php-config --includes) \
    CGO_LDFLAGS="$(php-config --ldflags) $(php-config --libs)" \
    xcaddy build \
        --output /usr/local/bin/frankenphp \
        --with github.com/dunglas/frankenphp=./ \
        --with github.com/dunglas/frankenphp/caddy=./caddy/ \
        --with github.com/dunglas/caddy-cbrotli \
        --with github.com/dunglas/mercure/caddy \
        ${CADDY_MODULES}


FROM dunglas/frankenphp:${FRANKENPHP_VERSION}-php${PHP_VERSION}-trixie AS base

WORKDIR /app

COPY --from=frankenphp-builder /usr/local/bin/frankenphp /usr/local/bin/frankenphp

# libcap2-bin: setcap, for the web server to bind ports 80 and 443 without root.
RUN apt-get update \
    && apt-get install -y --no-install-recommends libcap2-bin unzip \
    && rm -rf /var/lib/apt/lists/*

# pdo_pgsql: the database; redis: the queue, the sessions and the locks; gd and exif: the
# thumbnails, the photos and the branding (imagine/imagine); intl: the formats and the workspaces'
# international domains; pcntl: the worker stops cleanly on SIGTERM. redis is pinned: 6.4.0 fails
# to build here (install-php-extensions asks for its phpser serializer, whose header is missing).
RUN install-php-extensions apcu exif gd intl opcache pcntl pdo_pgsql redis-6.3.0 zip

# supercronic runs the periodic commands (docker/crontab) in the cron container, with the
# container's environment, which cron would drop.
ARG SUPERCRONIC_VERSION=v0.2.52
ARG TARGETARCH
RUN set -eux; \
    case "${TARGETARCH:-amd64}" in \
        amd64) sha1=ceb24d8f00dd413eae87e7ff0b3b10d065acbf98 ;; \
        arm64) sha1=142ec4bf0bbea1aef833ff03a2e720734d3e6d3f ;; \
        *) echo "No supercronic checksum for ${TARGETARCH}" >&2; exit 1 ;; \
    esac; \
    curl -fsSLo /usr/local/bin/supercronic \
        "https://github.com/aptible/supercronic/releases/download/${SUPERCRONIC_VERSION}/supercronic-linux-${TARGETARCH:-amd64}"; \
    echo "${sha1}  /usr/local/bin/supercronic" | sha1sum -c -; \
    chmod +x /usr/local/bin/supercronic

COPY --from=composer/composer:2-bin /composer /usr/local/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1

COPY docker/php/conf.d/10-app.ini $PHP_INI_DIR/conf.d/
COPY docker/frankenphp/Caddyfile /etc/frankenphp/Caddyfile
COPY docker/crontab /etc/crontab
COPY --chmod=755 docker/docker-entrypoint.sh /usr/local/bin/docker-entrypoint
# For the public image's own stack (docker/standalone/compose.yaml), which finds here its secrets.
COPY --chmod=755 docker/standalone/telaium docker/standalone/telaium-env docker/standalone/telaium-setup /usr/local/bin/
RUN mkdir -p /secrets /setup/database && chown -R www-data:www-data /secrets /setup && chmod 700 /secrets

ENTRYPOINT ["docker-entrypoint"]
CMD ["frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile", "--adapter", "caddyfile"]


FROM base AS prod

ENV APP_ENV=prod

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/php/conf.d/20-app.prod.ini $PHP_INI_DIR/conf.d/

# The dependencies first, in a layer of their own: a change of the code alone does not install
# them again.
COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-progress --no-interaction

COPY . ./

# The auto-scripts (cache:clear, assets:install, importmap:install), then the styles and the
# compiled assets, served by the web server from public/assets. With more memory than at run time, for
# this step alone (docker/php/build/memory.ini).
RUN set -eux; \
    export PHP_INI_SCAN_DIR="$PHP_INI_DIR/conf.d:/app/docker/php/build"; \
    mkdir -p var/cache var/log var/imports var/storage/files var/storage/photos var/storage/branding; \
    composer dump-autoload --classmap-authoritative --no-dev; \
    composer dump-env prod; \
    composer run-script --no-dev post-install-cmd; \
    php bin/console sass:build; \
    php bin/console asset-map:compile; \
    chown -R www-data:www-data var

# Not root: the web server keeps the right to bind ports 80 and 443, and its certificates (/data)
# and configuration (/config) are www-data's.
RUN setcap CAP_NET_BIND_SERVICE=+eip /usr/local/bin/frankenphp \
    && chown -R www-data:www-data /data/caddy /config/caddy

# The commit it is built from (make stack-up), shown with the version (docs/releasing.md). Last, so
# that another commit alone builds none of the above again.
ARG APP_COMMIT=""
ENV APP_COMMIT=${APP_COMMIT}
ARG APP_VERSION=""
LABEL org.opencontainers.image.title="Telaium" \
    org.opencontainers.image.source="https://github.com/fedale/metadata-driven" \
    org.opencontainers.image.licenses="MIT" \
    org.opencontainers.image.version="${APP_VERSION}" \
    org.opencontainers.image.revision="${APP_COMMIT}"

USER www-data
