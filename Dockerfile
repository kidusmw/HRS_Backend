FROM php:8.2-fpm

# Set working directory
WORKDIR /var/www/html

# Install system dependencies and PHP extensions
RUN apt-get update && apt-get install -y --no-install-recommends \
    ca-certificates git unzip zip libzip-dev libonig-dev libxml2-dev \
    nginx supervisor \
 && docker-php-ext-install pdo_mysql mbstring zip \
 && docker-php-ext-enable opcache \
 && rm -rf /var/lib/apt/lists/*

# Only nginx in this container talks to PHP-FPM. The zzz- prefix makes this
# override the base image's zz-docker.conf.
RUN printf '[www]\nlisten = 127.0.0.1:9000\n' > /usr/local/etc/php-fpm.d/zzz-listen.conf

# Code is baked into the image, so OPcache never needs to re-check file timestamps.
RUN printf 'opcache.validate_timestamps=0\nopcache.max_accelerated_files=20000\n' \
    > /usr/local/etc/php/conf.d/zz-opcache.ini

# Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Install PHP dependencies first so this layer is reused until the lock file changes
COPY composer.json composer.lock ./
RUN composer install --no-dev --prefer-dist --no-interaction --no-scripts --no-autoloader

# Copy application code
COPY . .
COPY docker/mysql-ca/aiven-ca.pem /var/www/html/aiven-ca.pem

# Build the autoloader and run Laravel package discovery
RUN composer dump-autoload --no-dev --optimize --no-interaction

# --- CRITICAL: Create Laravel required cache directories ---
RUN mkdir -p \
    storage/framework/cache \
    storage/framework/sessions \
    storage/framework/views \
    bootstrap/cache \
 && chown -R www-data:www-data storage bootstrap/cache \
 && chmod -R 775 storage bootstrap/cache

# Copy nginx and supervisor configs
COPY ./docker/nginx.conf /etc/nginx/sites-available/default
COPY ./docker/supervisord.conf /etc/supervisor/conf.d/supervisord.conf

# Expose HTTP only
EXPOSE 80

# Start supervisord (nginx + php-fpm)
CMD ["/usr/bin/supervisord", "-n", "-c", "/etc/supervisor/conf.d/supervisord.conf"]
