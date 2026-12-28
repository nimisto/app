# syntax=docker/dockerfile:1
#
# The panel images. Build context: the repository root.
#   base   PHP with its extensions, supervisor and supercronic, no code
#   php    base plus the application, its production dependencies and the built CSS
#   nginx  the web server with public/ and the virtual hosts
#
# Base images are pinned to the patch release: a security update is a diff, not an accident of
# somebody's build cache.

FROM php:8.4.28-fpm-alpine AS base

RUN apk add --no-cache \
    git bash su-exec supervisor \
    libzip-dev libpng-dev libjpeg-turbo-dev freetype-dev \
    libxml2-dev gettext-dev icu-dev oniguruma-dev curl-dev gmp-dev

# The Redis extension is built from the tarball beside this file: pecl.php.net is not reachable
# from everywhere, and `pecl install` would take whatever version is current that day.
# One layer for all extensions: the compiler is fetched once and leaves the image again.
COPY docker/php/redis-6.3.0.tgz /tmp/redis.tgz
RUN echo "0d5141f634bd1db6c1ddcda053d25ecf2c4fc1c395430d534fd3f8d51dd7f0b5  /tmp/redis.tgz" | sha256sum -c - && \
    apk add --no-cache --virtual .build-deps $PHPIZE_DEPS linux-headers && \
    docker-php-ext-configure gd --with-freetype --with-jpeg && \
    docker-php-ext-install \
    mysqli pdo pdo_mysql gd zip xml curl \
    bcmath intl mbstring gettext pcntl gmp opcache && \
    mkdir -p /tmp/redis && tar xzf /tmp/redis.tgz -C /tmp/redis --strip-components=1 && \
    cd /tmp/redis && phpize && ./configure && make -j"$(nproc)" && make install && \
    docker-php-ext-enable redis && \
    cd / && rm -rf /tmp/redis /tmp/redis.tgz && \
    apk del .build-deps

COPY --from=composer:2.9 /usr/bin/composer /usr/local/bin/composer

# Supercronic runs the cron jobs as www-data.
ARG TARGETARCH
RUN case "$TARGETARCH" in \
        amd64) sum=bb6da5af8d5547c9a5cbb4cf58d9f5541f0433df2188bfe4f1a54b04ad253db6 ;; \
        arm64) sum=c0f21174f7bb3c80a9b33567ba0cfbeb3e51e765fe9808267ba72a1ac88c3dba ;; \
        *) echo "unsupported architecture: $TARGETARCH" >&2; exit 1 ;; \
    esac && \
    wget -q "https://github.com/aptible/supercronic/releases/download/v0.2.45/supercronic-linux-$TARGETARCH" -O /usr/local/bin/supercronic && \
    echo "$sum  /usr/local/bin/supercronic" | sha256sum -c - && \
    chmod +x /usr/local/bin/supercronic

RUN { \
    echo "opcache.enable=1"; \
    echo "opcache.memory_consumption=256"; \
    echo "opcache.max_accelerated_files=20000"; \
    echo "opcache.validate_timestamps=0"; \
} >> /usr/local/etc/php/conf.d/opcache.ini

# A socket on a volume shared with nginx, not a port: FastCGI has no authentication, and every
# account of the host reaches the ports of a container on its bridge address.
RUN { \
    echo '[global]'; \
    echo 'daemonize = no'; \
    echo '[www]'; \
    echo 'user = www-data'; \
    echo 'group = www-data'; \
    echo 'listen = /run/php/fpm.sock'; \
    echo 'listen.mode = 0666'; \
} > /usr/local/etc/php-fpm.d/zz-nimisto.conf

COPY --chmod=0644 docker/php/php.ini /usr/local/etc/php/php.ini
COPY --chmod=0644 docker/php/supervisord.conf /etc/supervisord.conf
COPY --chmod=0755 docker/php/docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN mkdir -p /var/log/supervisor /run/php /etc/nimisto

WORKDIR /var/www/html/nimisto

CMD ["docker-entrypoint.sh"]


FROM node:24-alpine AS assets

WORKDIR /build
COPY package.json package-lock.json ./
RUN PLAYWRIGHT_SKIP_BROWSER_DOWNLOAD=1 npm ci --no-audit --no-fund
COPY . .
RUN npm run build


FROM base AS php

ENV APP_ENV=prod APP_DEBUG=0 COMPOSER_ALLOW_SUPERUSER=1

COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --no-progress

# Readable by the workers whatever umask the clone was made under. Not by a symbolic `COPY --chmod`:
# builders disagree about its X, and one left every directory without the search bit, so that
# php-fpm found no file. vendor/ is skipped, composer wrote it in this image.
COPY . .
RUN find . -path ./vendor -prune -o -type d ! -perm -0755 -exec chmod 0755 {} + && \
    find . -path ./vendor -prune -o -type f ! -perm -0644 -exec chmod u+rw,go+r {} +
COPY --from=assets /build/public/assets/css/compiled.css public/assets/css/compiled.css
# Directories are made before a COPY puts a file into them: a builder may give a directory that
# COPY creates the mode of the file.
RUN mkdir -p /etc/nimisto
COPY --chmod=0644 docker/php/crontab.prod /etc/nimisto/crontab.prod
# As the user that runs it: a file it cannot read would leave the panel without cron jobs, silently.
RUN su-exec www-data supercronic -test /etc/nimisto/crontab.prod
RUN composer dump-autoload --no-dev --classmap-authoritative && \
    APP_SECRET=image-build php bin/console assets:install public --no-debug && \
    rm -rf var && mkdir -p var/cache var/log && chown -R www-data:www-data var


FROM nginx:1.30.7-alpine AS nginx

# The directories first, see the php stage.
RUN rm /etc/nginx/conf.d/default.conf && \
    mkdir -p /etc/nginx/certs /etc/nginx/templates /etc/nginx/snippets /var/www/html/nimisto
# Only variables with this prefix are filled into the template; nginx's own $uri and the like stay.
ENV NGINX_ENVSUBST_FILTER=^NIMISTO_

COPY --chmod=0644 docker/nginx/nginx.conf /etc/nginx/nginx.conf
COPY --chmod=0644 docker/nginx/panel.conf.template /etc/nginx/templates/panel.conf.template
COPY docker/nginx/snippets/ /etc/nginx/snippets/
COPY --chmod=0644 docker/nginx/maintenance.html /var/www/maintenance.html
RUN chmod 0755 /var/www /etc/nginx/snippets /etc/nginx/templates && chmod 0644 /etc/nginx/snippets/*
COPY --from=php /var/www/html/nimisto/public /var/www/html/nimisto/public
