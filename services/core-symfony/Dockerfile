# syntax=docker/dockerfile:1
# Production image of core-symfony: PHP-FPM on :9000 (nginx talks FastCGI to it),
# OPcache with preload and no timestamp checks, no dev dependencies, no test code,
# no JWT keys (mounted at runtime from ./secrets/jwt, see docker-compose.yml).
# The same image runs the HTTP API (php-fpm) and every worker (bin/console ...).

# ------------------------------------------------------------------ base
FROM php:8.3-fpm-alpine AS base

# pdo_pgsql: PostgreSQL; amqp: Messenger RabbitMQ transport;
# pcntl: graceful SIGTERM handling in messenger:consume; apcu/opcache: hot caches;
# fcgi: cgi-fcgi for the FPM health check.
RUN apk add --no-cache icu-libs libpq rabbitmq-c fcgi \
 && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS icu-dev libpq-dev rabbitmq-c-dev linux-headers \
 && docker-php-ext-install -j"$(nproc)" intl pdo_pgsql opcache pcntl \
 && pecl install amqp apcu \
 && docker-php-ext-enable amqp apcu \
 && apk del .build-deps \
 && rm -rf /tmp/pear

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# ------------------------------------------------------------------ prod
FROM base AS prod

ENV APP_ENV=prod APP_DEBUG=0 PHP_FPM_MAX_CHILDREN=32

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
 && { \
      echo 'expose_php=0'; \
      echo 'memory_limit=256M'; \
      echo 'max_execution_time=30'; \
      echo 'opcache.enable=1'; \
      echo 'opcache.preload=/var/www/html/config/preload.php'; \
      echo 'opcache.preload_user=www-data'; \
      echo 'opcache.validate_timestamps=0'; \
      echo 'opcache.memory_consumption=256'; \
      echo 'opcache.interned_strings_buffer=32'; \
      echo 'opcache.max_accelerated_files=20000'; \
      echo 'realpath_cache_size=4096K'; \
      echo 'realpath_cache_ttl=600'; \
    } > "$PHP_INI_DIR/conf.d/zz-prod.ini"

# FPM pool: fixed worker count (no fork storms during a flash sale; tune with
# PHP_FPM_MAX_CHILDREN), ping for the health check (FastCGI only, nginx never routes
# to it), slow-request log to stderr, env passed through to PHP.
RUN { \
      echo '[www]'; \
      echo 'pm = static'; \
      echo 'pm.max_children = ${PHP_FPM_MAX_CHILDREN}'; \
      echo 'pm.max_requests = 5000'; \
      echo 'ping.path = /fpm-ping'; \
      echo 'request_terminate_timeout = 35s'; \
      echo 'request_slowlog_timeout = 5s'; \
      echo 'slowlog = /proc/self/fd/2'; \
      echo 'catch_workers_output = yes'; \
      echo 'decorate_workers_output = no'; \
      echo 'clear_env = no'; \
    } > /usr/local/etc/php-fpm.d/zz-prod.conf

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-progress --no-interaction \
 && composer clear-cache

COPY . .
RUN composer dump-autoload --no-dev --classmap-authoritative \
 && php bin/console cache:warmup \
 && chown -R www-data:www-data var

HEALTHCHECK --interval=10s --timeout=3s --start-period=20s --retries=5 \
  CMD SCRIPT_NAME=/fpm-ping SCRIPT_FILENAME=/fpm-ping REQUEST_METHOD=GET cgi-fcgi -bind -connect 127.0.0.1:9000 | grep -q pong || exit 1

EXPOSE 9000
CMD ["php-fpm"]
