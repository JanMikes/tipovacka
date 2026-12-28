FROM ghcr.io/thedevs-cz/php:8.5

ENV APP_ENV="prod" \
    APP_DEBUG=0 \
    PHP_OPCACHE_VALIDATE_TIMESTAMPS=0

# No xdebug in production. The base image has renamed this ini before, so match any
# prefix and fail the build if the extension is still loaded.
RUN rm $PHP_INI_DIR/conf.d/*php-ext-xdebug.ini \
    && ! php -m | grep -qi xdebug

COPY --link --chmod=755 .docker/on-startup.sh /docker-entrypoint.d/

COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-dev --no-interaction --no-scripts

COPY . .

# composer install runs again to trigger scripts with application code present.
# var/ is made writable in the same layer that fills it: a chmod in a layer of its own would
# store the whole cache twice, and one at container start is slow (.docker/on-startup.sh).
RUN bin/console importmap:install \
    && bin/console tailwind:build \
    && bin/console asset-map:compile \
    && composer install --no-dev --no-interaction --classmap-authoritative \
    && chmod -R 777 var

ARG APP_VERSION
ENV SENTRY_RELEASE="${APP_VERSION}"
