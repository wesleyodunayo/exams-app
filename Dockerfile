# --- Stage 1: build frontend assets ---
FROM node:22 AS assets
WORKDIR /app
COPY package*.json ./
RUN npm ci
COPY . .
RUN npm run build

# --- Stage 2: PHP app ---
FROM php:8.4-apache

RUN apt-get update && apt-get install -y git unzip libpq-dev libzip-dev libpng-dev libjpeg62-turbo-dev \
    && docker-php-ext-configure gd --with-jpeg \
    && docker-php-ext-install pdo pdo_pgsql pdo_mysql zip gd opcache \
    && a2enmod rewrite

# Keep compiled PHP in memory. Without this every request re-reads and recompiles Laravel,
# which on a small server costs more than the request itself. Files never change in the image.
# Uploads up to 64 MB, for a backup restored on System settings (the app limits other uploads itself).
RUN { \
        echo 'opcache.enable=1'; \
        echo 'opcache.memory_consumption=96'; \
        echo 'opcache.interned_strings_buffer=16'; \
        echo 'opcache.max_accelerated_files=20000'; \
        echo 'opcache.validate_timestamps=0'; \
        echo 'realpath_cache_size=4096K'; \
        echo 'realpath_cache_ttl=600'; \
        echo 'upload_max_filesize=64M'; \
        echo 'post_max_size=64M'; \
    } > /usr/local/etc/php/conf.d/opcache-production.ini

# Few PHP workers: each takes 30-40 MB, and the free server has 512 MB and a small share of a CPU.
# Extra requests wait their turn instead of starting workers that run out of memory.
RUN { \
        echo '<IfModule mpm_prefork_module>'; \
        echo '    StartServers 3'; \
        echo '    MinSpareServers 2'; \
        echo '    MaxSpareServers 4'; \
        echo '    MaxRequestWorkers 8'; \
        echo '    MaxConnectionsPerChild 1000'; \
        echo '</IfModule>'; \
    } > /etc/apache2/mods-available/mpm_prefork.conf

ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' \
    /etc/apache2/sites-available/*.conf /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html
COPY . .
COPY --from=assets /app/public/build ./public/build

RUN composer install --no-dev --optimize-autoloader --no-interaction \
    && chown -R www-data:www-data storage bootstrap/cache

CMD ["sh", "-c", "php artisan optimize && php artisan migrate --force && php artisan db:seed --force && (php artisan exams:load-test --boot || true) && apache2-foreground"]
