# syntax=docker/dockerfile:1

# Inferno Forum in one image: nginx, PHP-FPM and the background tasks.
# How to run it: docs/CONTAINER.md. Build it with
#
#   docker build -t inferno-forum .

ARG PHP_VERSION=8.6

FROM php:${PHP_VERSION}-fpm-trixie

# nginx, tini (a small init that passes signals on), and the PHP extensions the
# board needs beyond those of the official image. The extensions are built from
# the PHP sources in that image; the -dev packages go again, their libraries stay.
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends nginx tini; \
    savedAptMark="$(apt-mark showmanual)"; \
    apt-get install -y --no-install-recommends \
        libavif-dev libfreetype-dev libicu-dev libjpeg62-turbo-dev libonig-dev \
        libpng-dev libpq-dev libwebp-dev libzip-dev; \
    docker-php-ext-configure gd --with-avif --with-freetype --with-jpeg --with-webp; \
    docker-php-ext-install -j"$(nproc)" exif gd intl mbstring pcntl pdo_mysql pdo_pgsql zip; \
    apt-mark auto '.*' > /dev/null; \
    apt-mark manual $savedAptMark > /dev/null; \
    find /usr/local -type f -executable -exec ldd '{}' ';' \
        | awk '/=>/ { so = $(NF-1); if (index(so, "/usr/local/") == 1) { next }; gsub("^/(usr/)?", "", so); printf "*%s\n", so }' \
        | sort -u \
        | xargs -r dpkg-query --search \
        | awk 'sub(":$", "", $1) { print $1 }' \
        | sort -u \
        | xargs -r apt-mark manual > /dev/null; \
    apt-get purge -y --auto-remove -o APT::AutoRemove::RecommendsImportant=false; \
    rm -rf /var/lib/apt/lists/* /etc/nginx/sites-available /etc/nginx/sites-enabled /etc/nginx/conf.d /var/www/html; \
    for extension in ctype curl dom exif fileinfo gd intl mbstring openssl pcntl PDO pdo_mysql pdo_pgsql pdo_sqlite sodium uri zip 'Zend OPcache'; do \
        php -m | grep -qx "$extension"; \
    done; \
    php -r 'exit(count(array_intersect(["JPEG Support", "WebP Support", "AVIF Support"], array_keys(array_filter(gd_info())))) === 3 ? 0 : 1);'

# PHP: the production defaults with the board's settings (deploy/php.ini), and a
# PHP-FPM pool of its own in place of the image's.
RUN set -eux; \
    cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"; \
    rm -f /usr/local/etc/php-fpm.d/*.conf
COPY deploy/php.ini $PHP_INI_DIR/conf.d/90-inferno.ini
COPY deploy/docker/php-fpm.conf /usr/local/etc/php-fpm.d/inferno.conf
COPY deploy/docker/nginx.conf /etc/nginx/nginx.conf
COPY deploy/docker/fastcgi.conf /etc/nginx/inferno-fastcgi.conf
COPY --chmod=755 deploy/docker/entrypoint.sh /usr/local/bin/inferno-entrypoint
COPY --chmod=755 deploy/docker/healthcheck.sh /usr/local/bin/inferno-healthcheck

# The board: only what it runs on, never config/local.php or data (.dockerignore).
WORKDIR /srv/inferno
COPY bin/ bin/
COPY config/ config/
COPY database/ database/
COPY public/ public/
COPY resources/ resources/
COPY src/ src/
COPY extensions/README.md extensions/
COPY LICENSE ./
RUN set -eux; \
    # A fingerprint of the board's files: the entrypoint renews storage/cache
    # when the image that last used the volume had other files.
    find bin config database public resources src -type f -print0 | LC_ALL=C sort -z | xargs -0 sha256sum | sha256sum | cut -c1-32 > .image-build; \
    printf '#!/bin/sh\nexec php /srv/inferno/bin/inferno "$@"\n' > /usr/local/bin/inferno; \
    chmod 755 /usr/local/bin/inferno bin/inferno; \
    mkdir -p storage/attachments storage/cache storage/config storage/logs storage/mail public/data/avatars public/data/appearance; \
    chown -R www-data:www-data storage public/data; \
    chmod 750 storage/config

# The installer writes config/local.php here, in the data volume, instead of into the image.
ENV INFERNO_LOCAL_CONFIG=/srv/inferno/storage/config/local.php \
    INFERNO_PHP_WORKERS=8 \
    INFERNO_CRON=on \
    INFERNO_CRON_INTERVAL=300 \
    INFERNO_ACCESS_LOG=off

VOLUME ["/srv/inferno/storage", "/srv/inferno/public/data"]
EXPOSE 8080
USER www-data

HEALTHCHECK --interval=30s --timeout=5s --start-period=30s --retries=3 CMD ["/usr/local/bin/inferno-healthcheck"]
# The base image stops PHP-FPM alone with SIGQUIT, which the shell of the
# entrypoint ignores; on SIGTERM it ends nginx, PHP-FPM and cron gracefully.
STOPSIGNAL SIGTERM
ENTRYPOINT ["/usr/bin/tini", "--", "/usr/local/bin/inferno-entrypoint"]
CMD ["web"]

LABEL org.opencontainers.image.title="Inferno Forum" \
      org.opencontainers.image.description="Community forum software for PHP 8.6: nginx, PHP-FPM and the background tasks in one image." \
      org.opencontainers.image.source="https://github.com/rWin-exe/inferno-forum" \
      org.opencontainers.image.documentation="https://github.com/rWin-exe/inferno-forum/blob/main/docs/CONTAINER.md" \
      org.opencontainers.image.licenses="MPL-2.0"
