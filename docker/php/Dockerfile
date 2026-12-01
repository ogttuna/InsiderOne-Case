# syntax=docker/dockerfile:1

# Development image for the Laravel app and the queue worker.
# The source tree is bind-mounted at runtime (see compose.yaml), so nothing is copied here.
FROM php:8.4-cli

ARG UID=1000
ARG GID=1000

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip \
    && rm -rf /var/lib/apt/lists/* \
    && install-php-extensions intl pcntl pdo_pgsql zip \
    && cp "$PHP_INI_DIR/php.ini-development" "$PHP_INI_DIR/php.ini"

# Run as the host user so files written to the bind mount (vendor/, storage/) stay editable on the host.
RUN (getent group "${GID}" >/dev/null || groupadd --gid "${GID}" app) \
    && useradd --uid "${UID}" --gid "${GID}" --create-home --shell /bin/bash app

COPY --chmod=755 entrypoint.sh /usr/local/bin/entrypoint

USER app
WORKDIR /var/www/html

EXPOSE 8000

ENTRYPOINT ["entrypoint"]
# --no-reload is required for PHP_CLI_SERVER_WORKERS (set in compose.yaml) to take effect.
CMD ["php", "artisan", "serve", "--host=0.0.0.0", "--port=8000", "--no-reload"]
