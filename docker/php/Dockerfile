# PHP 8.3 FPM на Alpine: маленький образ, усе потрібне для API та воркера.
FROM php:8.3-fpm-alpine

# pdo_mysql — доступ до MySQL; curl та simplexml вже є в офіційному образі.
RUN docker-php-ext-install pdo_mysql opcache

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY docker/php/fpm-pool.conf /usr/local/etc/php-fpm.d/zz-app.conf
COPY docker/php/entrypoint.sh /usr/local/bin/app-entrypoint
RUN chmod +x /usr/local/bin/app-entrypoint

WORKDIR /var/www/app

# Спершу лише composer.json — шар із залежностями кешується між збірками.
COPY app/composer.json ./
RUN composer install --no-interaction --no-progress --prefer-dist --no-autoloader

COPY app/ ./
RUN composer dump-autoload --optimize

ENTRYPOINT ["app-entrypoint"]
CMD ["php-fpm"]
