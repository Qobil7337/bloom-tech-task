FROM php:8.3-apache

RUN apt-get update \
 && apt-get install -y --no-install-recommends git unzip libicu-dev libzip-dev \
 && docker-php-ext-install pdo_mysql intl zip opcache \
 && a2enmod rewrite \
 && echo "ServerName localhost" > /etc/apache2/conf-available/servername.conf && a2enconf servername \
 && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY docker/php/vhost.conf /etc/apache2/sites-available/000-default.conf
COPY docker/php/entrypoint.sh /usr/local/bin/app-entrypoint
# Strip CRLF in case the repo was checked out on Windows with autocrlf.
RUN sed -i 's/\r$//' /usr/local/bin/app-entrypoint && chmod +x /usr/local/bin/app-entrypoint

WORKDIR /app/backend

# Pre-install dependencies into the image; they seed the "vendor" volume on first start.
COPY backend/composer.json backend/composer.lock* ./
RUN composer install --no-interaction --prefer-dist --no-progress --no-scripts

ENTRYPOINT ["app-entrypoint"]
CMD ["apache2-foreground"]
