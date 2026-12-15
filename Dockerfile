# .php-version is the single source of truth for PHP: CI passes it in as
# --build-arg PHP_VERSION=$(cat .php-version), and setup-php reads the same
# file. There is deliberately no default, so a build that skips the arg fails
# instead of quietly using another version. Because the tag is built from an
# ARG, Dependabot does not bump it; PHP upgrades are a .php-version change.
ARG PHP_VERSION

FROM aquarion/pdfbox:3.0@sha256:704ccd1f31a8684cb3e21d8e71018ff8533d44f92a163d068b89e795844b4e31 AS pdfbox-libs

FROM node:26-alpine AS node-build
WORKDIR /var/www/html
COPY package.json package-lock.json ./
RUN npm ci
COPY . .
ARG APP_ENV=production
ARG APP_NAME=Thalium
ARG APP_VERSION=dev
ARG APP_PR_NUMBER=
ARG APP_BRANCH=
# Browser error reporting (resources/js/app.js). Empty disables it; CI sets it for staging and production.
ARG VITE_OTEL_EXPORTER_OTLP_ENDPOINT=
RUN VITE_APP_NAME=$APP_NAME VITE_APP_VERSION=$APP_VERSION VITE_APP_ENV=$APP_ENV VITE_APP_PR_NUMBER=$APP_PR_NUMBER VITE_APP_BRANCH=$APP_BRANCH VITE_OTEL_EXPORTER_OTLP_ENDPOINT=$VITE_OTEL_EXPORTER_OTLP_ENDPOINT npm run build

FROM dunglas/frankenphp:1-php${PHP_VERSION}-alpine
WORKDIR /var/www/html

ARG APP_ENV=production

# System dependencies
RUN apk add --no-cache \
    bash \
    git \
    unzip \
    curl \
    jq \
    openjdk21-jre-headless \
    imagemagick \
    ghostscript \
    ghostscript-fonts \
    && apk add --no-cache --virtual .build-deps \
        imagemagick-dev \
    && install-php-extensions \
        imagick \
        intl \
        pdo_mysql \
        pdo_sqlite \
        redis \
        pcntl \
        opcache \
        zip \
        opentelemetry \
    && apk del .build-deps

# ImageMagick policy to allow PDF processing
COPY docker/imagemagic_policy.xml /tmp/imagemagick-policy.xml
RUN for dir in /etc/ImageMagick-6 /etc/ImageMagick-7; do \
      mkdir -p "$dir" && cp /tmp/imagemagick-policy.xml "$dir/policy.xml"; \
    done && rm /tmp/imagemagick-policy.xml

# PDFBox jars (from aquarion/pdfbox image: PDFBox + image format plugins)
COPY --from=pdfbox-libs /opt/pdfbox /usr/share/java/pdfbox
RUN find /usr/share/java/pdfbox -maxdepth 1 -name '*.jar' | grep -q . \
    || (echo "ERROR: no PDFBox JARs found under /usr/share/java/pdfbox" >&2 && exit 1)

COPY --from=composer:2.9 /usr/bin/composer /usr/bin/composer

# Create all directories Laravel needs before any PHP/composer commands run
RUN mkdir -p \
    bootstrap/cache \
    database/seeds \
    database/factories \
    storage/framework/cache \
    storage/framework/sessions \
    storage/framework/views \
    storage/logs \
    storage/app/public \
    storage/app/thumbnails

# PHP dependencies
COPY composer.json composer.lock ./
RUN composer install --no-dev --optimize-autoloader --no-scripts --no-interaction

COPY . .
COPY --from=node-build /var/www/html/public/build public/build
RUN cp .env.example .env \
    && php artisan key:generate --force \
    && composer dump-autoload --optimize \
    && php artisan package:discover --ansi \
    && rm .env

# Permissions
# database/ is chowned non-recursively so PHP files (migrations/seeds/factories)
# stay root-owned and non-writable; only the dir + sqlite file need www-data access.
RUN chown -R www-data:www-data storage bootstrap/cache public \
    && chmod -R 775 storage bootstrap/cache \
    && chown www-data:www-data database \
    && chmod 775 database \
    && touch database/database.sqlite \
    && chown www-data:www-data database/database.sqlite \
    && chmod 664 database/database.sqlite

COPY docker/entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh

USER www-data

ENV OCTANE_PORT=8000

# The container user's HOME isn't writable; point PsySH (artisan tinker) and
# other XDG-aware tools at a writable directory.
ENV XDG_CONFIG_HOME=/tmp

# Must exceed the Horizon worker timeout (1800s in config/horizon.php), or
# long-running jobs get re-queued while still running.
ENV REDIS_QUEUE_RETRY_AFTER=1860
EXPOSE ${OCTANE_PORT}

ARG APP_VERSION=dev
ARG APP_PR_NUMBER=
ARG APP_BRANCH=
ARG APP_NAME=Thalium

ENV APP_VERSION=$APP_VERSION
ENV APP_PR_NUMBER=$APP_PR_NUMBER
ENV APP_BRANCH=$APP_BRANCH

ENV OTEL_RESOURCE_ATTRIBUTES="service.version=$APP_VERSION,deployment.environment=$APP_ENV,service.environment=$APP_ENV,service.name=$APP_NAME,service.revision=$APP_PR_NUMBER,service.branch=$APP_BRANCH"

LABEL org.opencontainers.image.version=$APP_VERSION \
      org.opencontainers.image.revision=$APP_PR_NUMBER \
      org.opencontainers.image.ref.name=$APP_BRANCH

ENTRYPOINT ["/entrypoint.sh"]
