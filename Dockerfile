# syntax=docker/dockerfile:1
#
# OpenHDID container image: nginx mainline (with headers-more) + PHP-FPM + the
# application. One image serves every role; the command picks it:
#   web (nginx + PHP-FPM), worker [queue], scheduler, migrate, artisan <args>.
#
# Every base image is pinned by digest and every download by SHA-256. The
# maintainer script (platform.sh) updates the values below together. It pins a
# new nginx or curl tarball only when a pinned key signed it, and the build
# checks the curl signature against the pinned key again. headers-more and
# phpredis publish no signature: their SHA-256 comes from the first download.

ARG PHP_IMAGE=php:8.5.13-fpm-alpine3.25@sha256:cb7b14ce4f380d9c3785a6a5c88fb1624026bdf6c907c5620605809cc541adc5
ARG NODE_IMAGE=node:26.15.0-alpine3.25@sha256:86e5f875d14818ce8131f24a3e8936c20694140045b8f03b645e60534852424e
ARG COMPOSER_IMAGE=composer:2.11.3@sha256:7300b1d7254fa3d1db0d6b30f006f7898fc768f28db6720607cb66e59566032f
ARG ALPINE_IMAGE=alpine:3.25@sha256:69447917796609cfd4bc55d0e4989e311549510ca3c5ee4eb768e25dce5f78bc
ARG NGINX_VERSION=1.31.11
ARG NGINX_SHA256=70a9423c0adb82c6092ce2aed7b724c0fb5a50ca15749b1be36f5d76eb19915e
ARG HEADERS_MORE_VERSION=0.42
ARG HEADERS_MORE_SHA256=6f0e023e40149b19c8f9548a648ac53ac010e27829aee109abe88106609c041f
ARG PHPREDIS_VERSION=6.3.0
ARG PHPREDIS_SHA256=0d5141f634bd1db6c1ddcda053d25ecf2c4fc1c395430d534fd3f8d51dd7f0b5
ARG CURL_VERSION=8.23.0
ARG CURL_SHA256=8dadd7d2536a314f982ad05a651b713f426bf7d02cc2c76cffb9796f2218e6c5
# Daniel Stenberg's release-signing key (https://daniel.haxx.se/mykey.asc). Only this key goes from the
# downloaded key file into the keyring gpgv checks with: a key added beside it signs nothing.
ARG CURL_PGP_FINGERPRINT=27EDEAF22F3ABCEB50DB9A125CC908FDB71E12C2

FROM ${COMPOSER_IMAGE} AS composer

# --- nginx from source: only the modules the site uses, headers-more built in ---
FROM ${ALPINE_IMAGE} AS nginx
ARG NGINX_VERSION
ARG NGINX_SHA256
ARG HEADERS_MORE_VERSION
ARG HEADERS_MORE_SHA256
SHELL ["/bin/ash", "-eo", "pipefail", "-c"]
WORKDIR /src
RUN set -eux; \
    apk add --no-cache build-base linux-headers openssl-dev pcre2-dev zlib-dev; \
    wget -q -O nginx.tar.gz "https://nginx.org/download/nginx-${NGINX_VERSION}.tar.gz"; \
    echo "${NGINX_SHA256}  nginx.tar.gz" | sha256sum -c -; \
    wget -q -O headers-more.tar.gz "https://github.com/openresty/headers-more-nginx-module/archive/refs/tags/v${HEADERS_MORE_VERSION}.tar.gz"; \
    echo "${HEADERS_MORE_SHA256}  headers-more.tar.gz" | sha256sum -c -; \
    tar -xzf nginx.tar.gz; \
    tar -xzf headers-more.tar.gz
WORKDIR /src/nginx-${NGINX_VERSION}
RUN set -eux; \
    ./configure \
        --prefix=/etc/nginx \
        --sbin-path=/usr/sbin/nginx \
        --conf-path=/etc/nginx/nginx.conf \
        --pid-path=/tmp/openhdid/nginx/nginx.pid \
        --lock-path=/tmp/openhdid/nginx/nginx.lock \
        --error-log-path=stderr \
        --http-log-path=/dev/stdout \
        --http-client-body-temp-path=/tmp/openhdid/nginx/body \
        --http-fastcgi-temp-path=/tmp/openhdid/nginx/fastcgi \
        --with-threads \
        --with-file-aio \
        --with-pcre-jit \
        --with-http_ssl_module \
        --with-http_v2_module \
        --with-http_realip_module \
        --with-http_gzip_static_module \
        --without-http-cache \
        --without-http_autoindex_module \
        --without-http_browser_module \
        --without-http_empty_gif_module \
        --without-http_grpc_module \
        --without-http_memcached_module \
        --without-http_mirror_module \
        --without-http_proxy_module \
        --without-http_scgi_module \
        --without-http_split_clients_module \
        --without-http_ssi_module \
        --without-http_userid_module \
        --without-http_uwsgi_module \
        --add-module="/src/headers-more-nginx-module-${HEADERS_MORE_VERSION}" \
        --with-cc-opt='-O2 -fstack-protector-strong -D_FORTIFY_SOURCE=2 -fPIE -Wformat -Werror=format-security' \
        --with-ld-opt='-Wl,-z,relro -Wl,-z,now -pie'; \
    make -j"$(nproc)"; \
    make install; \
    strip /usr/sbin/nginx; \
    /usr/sbin/nginx -V

# --- libcurl from source: Alpine builds curl without NTLM, and Exchange (EWS) behind
# Windows authentication needs it. The version is at least the Alpine package's, so the
# PHP curl extension (linked against libcurl.so.4) finds every symbol and loads it
# unchanged from /usr/local/lib, which musl searches before /usr/lib. Only the shared
# library goes into the runtime image; the runtime stage asserts that PHP picked it up.
FROM ${ALPINE_IMAGE} AS libcurl
ARG CURL_VERSION
ARG CURL_SHA256
ARG CURL_PGP_FINGERPRINT
SHELL ["/bin/ash", "-eo", "pipefail", "-c"]
WORKDIR /src
# The signature is checked with gpgv against a keyring that holds the pinned key alone
# (a full 40-digit fingerprint: a short key id or an empty value would select other keys).
# The archive is decompressed to a file and untarred in a second step: busybox's
# built-in xz path (tar -J) runs the decompressor as a piped child, which now and
# then died with a silent exit code 1 on the GitHub runners (two of four release
# builds on 2026-10-23); two plain steps have no pipe to race on.
RUN set -eux; \
    apk add --no-cache build-base gnupg nghttp2-dev openssl-dev xz zlib-dev; \
    wget -q -O curl.tar.xz "https://curl.se/download/curl-${CURL_VERSION}.tar.xz"; \
    wget -q -O curl.tar.xz.asc "https://curl.se/download/curl-${CURL_VERSION}.tar.xz.asc"; \
    wget -q -O mykey.asc https://daniel.haxx.se/mykey.asc; \
    echo "${CURL_SHA256}  curl.tar.xz" | sha256sum -c -; \
    test "${#CURL_PGP_FINGERPRINT}" -eq 40; \
    test -z "$(printf '%s' "${CURL_PGP_FINGERPRINT}" | tr -d '0-9A-F')"; \
    GNUPGHOME="$(mktemp -d)"; export GNUPGHOME; \
    gpg --batch --quiet --import mykey.asc; \
    gpg --batch --export "${CURL_PGP_FINGERPRINT}" > pinned.gpg; \
    test -s pinned.gpg; \
    gpgv --keyring ./pinned.gpg curl.tar.xz.asc curl.tar.xz; \
    gpgconf --kill all; rm -rf "$GNUPGHOME" pinned.gpg mykey.asc curl.tar.xz.asc; \
    xz -d curl.tar.xz; \
    tar -xf curl.tar; \
    rm -f curl.tar; \
    test -d "curl-${CURL_VERSION}"
WORKDIR /src/curl-${CURL_VERSION}
RUN set -eux; \
    ./configure \
        --prefix=/usr/local \
        --disable-static \
        --with-openssl \
        --with-nghttp2 \
        --with-zlib \
        --with-ca-bundle=/etc/ssl/certs/ca-certificates.crt \
        --enable-ntlm \
        --enable-ipv6 \
        --disable-dict --disable-file --disable-ftp --disable-gopher --disable-imap --disable-ldap --disable-ldaps \
        --disable-mqtt --disable-pop3 --disable-rtsp --disable-smb --disable-smtp --disable-telnet --disable-tftp \
        --disable-manual --disable-docs \
        --without-brotli --without-libidn2 --without-libpsl --without-zstd; \
    make -j"$(nproc)"; \
    make install-strip DESTDIR=/out; \
    features="$(LD_LIBRARY_PATH=/out/usr/local/lib /out/usr/local/bin/curl -V)"; \
    case "$features" in *NTLM*) ;; *) echo "libcurl was built without NTLM" >&2; exit 1 ;; esac

# --- PHP with only the extensions the application needs ---
FROM ${PHP_IMAGE} AS php
ARG PHPREDIS_VERSION
ARG PHPREDIS_SHA256
# The release version is part of the cache key of the layer below: every release upgrades the
# packages again, where a layer cached by the previous release (the CI cache is shared between
# releases) would keep that release's packages.
ARG OPENHDID_VERSION
SHELL ["/bin/ash", "-eo", "pipefail", "-c"]
# The base image's own Alpine packages are brought up to the repository's fixed versions
# first, so a security fix does not wait for the official image to be rebuilt.
# The run-time libraries of the new extensions are listed one per word on purpose.
# hadolint ignore=SC2086
RUN set -eux; \
    apk upgrade --no-cache; \
    apk add --no-cache icu-data-full; \
    apk add --no-cache --virtual .build-deps $PHPIZE_DEPS icu-dev libxml2-dev libzip-dev linux-headers; \
    wget -q -O /tmp/redis.tgz "https://pecl.php.net/get/redis-${PHPREDIS_VERSION}.tgz"; \
    echo "${PHPREDIS_SHA256}  /tmp/redis.tgz" | sha256sum -c -; \
    docker-php-source extract; \
    mkdir -p /usr/src/php/ext/redis; \
    tar -xzf /tmp/redis.tgz -C /usr/src/php/ext/redis --strip-components=1; \
    docker-php-ext-install -j"$(nproc)" bcmath intl pcntl pdo_mysql redis soap zip; \
    docker-php-source delete; \
    runDeps="$( \
        scanelf --needed --nobanner --format '%n#p' --recursive /usr/local/lib/php/extensions \
            | tr ',' '\n' | sort -u \
            | awk 'system("[ -e /usr/local/lib/" $1 " ]") == 0 { next } { print "so:" $1 }' \
    )"; \
    apk add --no-cache $runDeps; \
    apk del --no-network .build-deps; \
    rm -rf /tmp/*

# --- Application code and production dependencies ---
FROM php AS app
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --no-scripts --no-autoloader
COPY artisan ./
COPY app ./app
COPY bootstrap ./bootstrap
COPY config ./config
COPY database ./database
COPY lang ./lang
COPY public ./public
COPY resources/views ./resources/views
COPY routes ./routes
# Build-time boot needs no database or cache; runtime caches are written at start.
ENV CACHE_STORE=array SESSION_DRIVER=array LOG_CHANNEL=stderr
RUN set -eux; \
    mkdir -p storage/app/public storage/app/private storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache; \
    composer dump-autoload --no-dev --classmap-authoritative --no-interaction; \
    php artisan filament:optimize --no-interaction; \
    rm -rf storage/framework/views/* bootstrap/cache/config.php bootstrap/cache/routes-*.php bootstrap/cache/events.php

# --- Front-end build (the Filament theme reads its sources from vendor/) ---
FROM ${NODE_IMAGE} AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --ignore-scripts --no-audit --no-fund
COPY vite.config.js ./
COPY resources ./resources
COPY --from=app /app/vendor/filament ./vendor/filament
COPY --from=app /app/app/Filament ./app/Filament
# The fonts plugin downloads the web font during the build; Node's default
# 250 ms happy-eyeballs attempt timeout fails with ETIMEDOUT on a slow link.
RUN set -eux; \
    NODE_OPTIONS=--network-family-autoselection-attempt-timeout=10000 npm run build; \
    find public/build -type f \( -name '*.js' -o -name '*.css' -o -name '*.svg' -o -name '*.json' \) -exec gzip -9 -k -n {} +

# --- Runtime image ---
FROM php AS runtime
SHELL ["/bin/ash", "-eo", "pipefail", "-c"]
ARG OPENHDID_VERSION=0.0.0-dev
ARG OPENHDID_SOURCE_URL=https://github.com/adamfhun/openhdid
RUN set -eux; \
    apk add --no-cache pcre2 tini; \
    apk del --no-network curl openssl tar xz; \
    rm -f /usr/src/php.tar.xz /usr/src/php.tar.xz.asc; \
    rm -f /usr/local/bin/docker-php-* /usr/local/bin/pear /usr/local/bin/peardev /usr/local/bin/pecl \
          /usr/local/bin/phpize /usr/local/bin/php-config /usr/local/bin/phar /usr/local/bin/phar.phar; \
    rm -rf /usr/local/include /usr/local/php /usr/local/etc/php-fpm.d/* /usr/local/etc/php/php.ini-*; \
    find /usr/local/lib/php -mindepth 1 -maxdepth 1 ! -name extensions -exec rm -rf {} +; \
    find / -xdev -perm /6000 -type f -exec chmod a-s {} + ; \
    mkdir -p /etc/nginx /usr/local/share/openhdid /etc/openhdid/tls /etc/openhdid/ca
COPY --from=nginx /usr/sbin/nginx /usr/sbin/nginx
COPY --from=nginx /etc/nginx/mime.types /etc/nginx/fastcgi_params /etc/nginx/
COPY --from=libcurl /out/usr/local/lib/libcurl.so.4* /usr/local/lib/
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-openhdid.ini
COPY docker/php-fpm.conf /usr/local/etc/php-fpm.d/openhdid.conf
COPY docker/runtime.php docker/error.html /usr/local/share/openhdid/
COPY --chmod=0755 docker/openhdid /usr/local/bin/openhdid
COPY --from=app /app /app
COPY --from=assets /app/public/build /app/public/build
COPY LICENSE /app/LICENSE
# The PHP snippet is single-quoted on purpose: $e is a PHP variable, not a shell one.
# hadolint ignore=SC2016
RUN set -eux; \
    find /app/public/css /app/public/js -type f \( -name '*.js' -o -name '*.css' \) -exec gzip -9 -k -n {} + 2>/dev/null || true; \
    ln -s ../storage/app/public /app/public/storage; \
    chown -R www-data:www-data /app/storage; \
    nginx -v; \
    php -r 'foreach (["intl", "redis", "pdo_mysql", "pcntl", "soap", "zip", "bcmath", "Zend OPcache"] as $e) { if (! extension_loaded($e)) { fwrite(STDERR, "missing PHP extension: $e\n"); exit(1); } }'; \
    php -r 'if (! (curl_version()["features"] & CURL_VERSION_NTLM)) { fwrite(STDERR, "the PHP curl extension did not pick up the NTLM-capable libcurl\n"); exit(1); }'

ENV HOME=/tmp \
    APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr \
    APP_CONFIG_CACHE=/tmp/openhdid/cache/config.php \
    APP_ROUTES_CACHE=/tmp/openhdid/cache/routes.php \
    APP_EVENTS_CACHE=/tmp/openhdid/cache/events.php \
    VIEW_COMPILED_PATH=/tmp/openhdid/views \
    PHP_INI_SCAN_DIR=/usr/local/etc/php/conf.d:/tmp/openhdid/php \
    OPENHDID_FPM_PM=dynamic \
    OPENHDID_FPM_MAX_CHILDREN=8 \
    OPENHDID_FPM_START_SERVERS=2 \
    OPENHDID_FPM_MIN_SPARE_SERVERS=2 \
    OPENHDID_FPM_MAX_SPARE_SERVERS=4 \
    OPENHDID_FPM_MEMORY_LIMIT=128M \
    OPENHDID_FPM_BACKLOG=64 \
    HDID_VERSION=${OPENHDID_VERSION} \
    HDID_SOURCE_URL=${OPENHDID_SOURCE_URL}/tree/v${OPENHDID_VERSION}

LABEL org.opencontainers.image.title="OpenHDID" \
      org.opencontainers.image.description="Caller identification for customer service desks: staff panel, client portal and call-center API." \
      org.opencontainers.image.version="${OPENHDID_VERSION}" \
      org.opencontainers.image.source="${OPENHDID_SOURCE_URL}" \
      org.opencontainers.image.url="${OPENHDID_SOURCE_URL}" \
      org.opencontainers.image.documentation="${OPENHDID_SOURCE_URL}/tree/v${OPENHDID_VERSION}/docs" \
      org.opencontainers.image.licenses="AGPL-3.0-or-later"

WORKDIR /app
USER 82:82
EXPOSE 8080 8443
HEALTHCHECK --interval=30s --timeout=5s --start-period=90s --retries=3 CMD ["/usr/local/bin/openhdid", "healthcheck"]
ENTRYPOINT ["/sbin/tini", "--", "/usr/local/bin/openhdid"]
CMD ["web"]
